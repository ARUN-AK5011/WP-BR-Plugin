<?php
/**
 * WP-Cron integration.
 *
 * Each enabled schedule owns a single-event timer (`wbm_run_schedule`) pinned to
 * its configured time of day, rather than a recurring interval: that is what
 * makes "every Monday at 03:30" mean 03:30. The actual work then runs through
 * `wbm_job_tick`, which re-arms itself every 30 seconds until the run finishes,
 * so a backup larger than one request still completes without a browser open.
 *
 * @package WP_Backup_Manager
 */

defined( 'ABSPATH' ) || exit;

/**
 * Cron hooks and schedule synchronisation.
 */
final class WBM_Cron {

	/**
	 * Hook that starts a scheduled run.
	 */
	const HOOK_RUN = 'wbm_run_schedule';

	/**
	 * Hook that advances a running backup.
	 */
	const HOOK_TICK = 'wbm_job_tick';

	/**
	 * Hook that advances a running restore.
	 */
	const HOOK_RESTORE = 'wbm_restore_tick';

	/**
	 * Register hooks.
	 */
	public static function register(): void {
		add_action( self::HOOK_RUN, array( __CLASS__, 'run_schedule' ) );
		add_action( self::HOOK_TICK, array( __CLASS__, 'tick' ) );
		add_action( self::HOOK_RESTORE, array( __CLASS__, 'restore_tick' ) );
	}

	/**
	 * Align stored schedules with the cron queue.
	 *
	 * Called on activation, after a schedule is saved or deleted, and after every
	 * run, so the queue always reflects what the Schedules screen shows.
	 */
	public static function sync(): void {
		$schedules = WBM_Data::schedules();
		$keep      = array();
		$changed   = false;

		foreach ( $schedules as $index => $schedule ) {
			$id      = (string) ( $schedule['id'] ?? '' );
			$pending = wp_next_scheduled( self::HOOK_RUN, array( $id ) );

			if ( empty( $schedule['enabled'] ) ) {
				if ( $pending ) {
					wp_clear_scheduled_hook( self::HOOK_RUN, array( $id ) );
				}

				if ( ! empty( $schedule['next_run'] ) ) {
					$schedules[ $index ]['next_run'] = 0;
					$changed                         = true;
				}

				continue;
			}

			$keep[] = $id;

			if ( $pending ) {
				if ( (int) $schedule['next_run'] !== (int) $pending ) {
					$schedules[ $index ]['next_run'] = (int) $pending;
					$changed                         = true;
				}

				continue;
			}

			$when = (int) ( $schedule['next_run'] ?? 0 );

			if ( $when <= time() ) {
				$when = WBM_Schedules::next_run_for( (string) $schedule['frequency'], (string) $schedule['time'] );
			}

			$when = max( $when, time() + 60 );
			wp_schedule_single_event( $when, self::HOOK_RUN, array( $id ) );

			$schedules[ $index ]['next_run'] = $when;
			$changed                         = true;
		}

		// Remove timers for schedules that no longer exist.
		$cron = _get_cron_array();

		if ( is_array( $cron ) ) {
			foreach ( $cron as $hooks ) {
				if ( empty( $hooks[ self::HOOK_RUN ] ) ) {
					continue;
				}

				foreach ( (array) $hooks[ self::HOOK_RUN ] as $event ) {
					$args = (array) ( $event['args'] ?? array() );
					$id   = (string) ( $args[0] ?? '' );

					if ( '' !== $id && ! in_array( $id, $keep, true ) ) {
						wp_clear_scheduled_hook( self::HOOK_RUN, array( $id ) );
					}
				}
			}
		}

		if ( $changed ) {
			update_option( WBM_OPTION_SCHEDULES, array_values( $schedules ) );
		}
	}

	/**
	 * Cancel every timer belonging to a schedule.
	 *
	 * @param string $id Schedule ID.
	 */
	public static function unschedule( string $id ): void {
		wp_clear_scheduled_hook( self::HOOK_RUN, array( $id ) );
	}

	/**
	 * Remove all plugin timers, used on deactivation.
	 */
	public static function unschedule_all(): void {
		foreach ( WBM_Data::schedules() as $schedule ) {
			self::unschedule( (string) ( $schedule['id'] ?? '' ) );
		}

		wp_clear_scheduled_hook( self::HOOK_TICK );
		wp_clear_scheduled_hook( self::HOOK_RESTORE );
	}

	/**
	 * Run one schedule: start a backup and arm the worker.
	 *
	 * @param string $id Schedule ID.
	 */
	public static function run_schedule( $id = '' ): void {
		$id        = (string) $id;
		$schedules = WBM_Data::schedules();

		foreach ( $schedules as $index => $schedule ) {
			if ( (string) $schedule['id'] !== $id ) {
				continue;
			}

			if ( empty( $schedule['enabled'] ) ) {
				return;
			}

			if ( WBM_Backup_Job::is_running() || null !== WBM_Restore_Job::active() ) {
				// Busy: try again shortly instead of stacking runs.
				wp_schedule_single_event( time() + 300, self::HOOK_RUN, array( $id ) );

				return;
			}

			try {
				$job = new WBM_Backup_Job();
				$job->start(
					array(
						'method'    => (string) $schedule['compression'],
						'scope'     => (array) $schedule['scope'],
						'type'      => 'scheduled',
						'label'     => (string) $schedule['label'],
						'retention' => (int) ( $schedule['retention'] ?? 0 ),
						'storage'   => 'remote' === ( $schedule['destination'] ?? 'local' ) ? 'remote' : 'local',
					)
				);

				$schedules[ $index ]['last_run'] = time();
				update_option( WBM_OPTION_SCHEDULES, array_values( $schedules ) );

				wp_schedule_single_event( time() + 5, self::HOOK_TICK );
			} catch ( Throwable $error ) {
				WBM_Notices::add( 'error', sprintf( 'Scheduled backup "%1$s" could not start: %2$s', (string) $schedule['label'], $error->getMessage() ) );
				update_option(
					'wbm_last_cron_error',
					array(
						'time'    => time(),
						'label'   => (string) $schedule['label'],
						'message' => sanitize_text_field( $error->getMessage() ),
					),
					false
				);
			}

			break;
		}

		self::sync();
	}

	/**
	 * Advance the running backup until it finishes.
	 */
	public static function tick(): void {
		if ( ! WBM_Backup_Job::is_running() ) {
			return;
		}

		try {
			$job    = new WBM_Backup_Job();
			$result = $job->step();

			if ( empty( $result['done'] ) ) {
				wp_schedule_single_event( time() + 30, self::HOOK_TICK );
			}
		} catch ( Throwable $error ) {
			update_option(
				'wbm_last_cron_error',
				array(
					'time'    => time(),
					'label'   => 'worker',
					'message' => sanitize_text_field( $error->getMessage() ),
				),
				false
			);
		}
	}

	/**
	 * Advance the running restore until it finishes.
	 */
	public static function restore_tick(): void {
		if ( null === WBM_Restore_Job::active() ) {
			return;
		}

		try {
			$job    = new WBM_Restore_Job();
			$result = $job->step();

			if ( empty( $result['done'] ) ) {
				wp_schedule_single_event( time() + 30, self::HOOK_RESTORE );
			}
		} catch ( Throwable $error ) {
			update_option(
				'wbm_last_cron_error',
				array(
					'time'    => time(),
					'label'   => 'restore',
					'message' => sanitize_text_field( $error->getMessage() ),
				),
				false
			);
		}
	}

	/**
	 * Human-readable state of the cron queue for the Schedules screen.
	 *
	 * @return array<string,mixed>
	 */
	public static function status(): array {
		$disabled = defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON;
		$events   = 0;
		$hooks    = array( self::HOOK_RUN, self::HOOK_TICK, self::HOOK_RESTORE );
		$cron     = _get_cron_array();

		foreach ( is_array( $cron ) ? $cron : array() as $entry ) {
			foreach ( $hooks as $hook ) {
				if ( ! empty( $entry[ $hook ] ) ) {
					$events += count( $entry[ $hook ] );
				}
			}
		}

		return array(
			'disabled_by_constant' => (bool) $disabled,
			'pending_events'       => $events,
			'last_error'           => get_option( 'wbm_last_cron_error', array() ),
		);
	}
}
