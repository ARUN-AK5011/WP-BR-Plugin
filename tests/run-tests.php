<?php
/**
 * Core test suite for the backup engine.
 *
 * Run it with:
 *
 *     wp eval-file wp-content/plugins/wp-backup-manager/tests/run-tests.php
 *
 * It runs inside a booted WordPress, so it exercises the real classes with the
 * real WordPress functions they depend on. No Composer or PHPUnit install is
 * needed; the assertions below are the small subset those tests use.
 *
 * @package WP_Backup_Manager
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput -- This harness prints plain text section headers to a terminal; escaping them would only obscure the output.
// phpcs:disable WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize, WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- The URL-rewrite tests have to build raw serialized payloads to prove the rewriter keeps them intact; maybe_serialize() would change what is being tested.

$GLOBALS['wbm_tests'] = array(
	'pass' => 0,
	'fail' => 0,
);

/**
 * Assert a condition.
 *
 * @param bool   $condition Condition.
 * @param string $message   What the assertion proves.
 */
function wbm_assert( bool $condition, string $message ): void {
	if ( $condition ) {
		++$GLOBALS['wbm_tests']['pass'];
		echo '  ok   ' . $message . "\n";

		return;
	}

	++$GLOBALS['wbm_tests']['fail'];
	echo '  FAIL ' . $message . "\n";
}

/**
 * Assert that a callable throws.
 *
 * @param callable $callback Callback expected to throw.
 * @param string   $message  What the assertion proves.
 */
function wbm_assert_throws( callable $callback, string $message ): void {
	try {
		$callback();
	} catch ( Throwable $error ) {
		wbm_assert( true, $message . ' (' . $error->getMessage() . ')' );

		return;
	}

	wbm_assert( false, $message . ' — nothing was thrown' );
}

$wbm_storage = WBM_Storage::instance();
$wbm_storage->initialize();
$wbm_scratch = $wbm_storage->workspace( 'tests-' . wp_generate_password( 6, false, false ) );
wp_mkdir_p( $wbm_scratch );

echo "\nArchive and manifest\n";

$wbm_file_a = $wbm_scratch . '/hello.txt';
$wbm_file_b = $wbm_scratch . '/nested/notes.md';
wp_mkdir_p( dirname( $wbm_file_b ) );
file_put_contents( $wbm_file_a, str_repeat( "hello backup world\n", 100 ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
file_put_contents( $wbm_file_b, "restore me\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents

$wbm_archive  = $wbm_storage->archive_path( 'backup-tests-' . wp_generate_password( 6, false, false ) . '.zip' );
$wbm_files    = array(
	'wp-content/uploads/hello.txt'      => $wbm_file_a,
	'wp-content/themes/nested/notes.md' => $wbm_file_b,
);
$wbm_manifest = array(
	'format_version'    => WBM_Archive::FORMAT_VERSION,
	'wordpress_version' => get_bloginfo( 'version' ),
	'plugin_version'    => WBM_VERSION,
	'site_url'          => home_url( '/' ),
	'method'            => 'zip',
	'files'             => array(
		'wp-content/uploads/hello.txt'      => hash_file( 'sha256', $wbm_file_a ),
		'wp-content/themes/nested/notes.md' => hash_file( 'sha256', $wbm_file_b ),
	),
);

WBM_Archive::add_batch( $wbm_archive, $wbm_files, true );
WBM_Archive::add_manifest( $wbm_archive, $wbm_manifest );

wbm_assert( is_file( $wbm_archive ), 'The archive is written to the protected directory' );
wbm_assert( (bool) preg_match( '#/backups/#', str_replace( '\\', '/', $wbm_archive ) ), 'Archives live under wp-content/uploads/backups' );

$wbm_read = WBM_Archive::read_manifest( $wbm_archive );
wbm_assert( WBM_Archive::FORMAT_VERSION === (int) $wbm_read['format_version'], 'Manifest declares its format version' );
wbm_assert( ! empty( $wbm_read['wordpress_version'] ), 'Manifest records the WordPress version' );
wbm_assert( ! empty( $wbm_read['plugin_version'] ), 'Manifest records the plugin version' );
wbm_assert( ! empty( $wbm_read['site_url'] ), 'Manifest records the site URL' );
wbm_assert( 'zip' === $wbm_read['method'], 'Manifest records the compression method' );
wbm_assert( 2 === count( (array) $wbm_read['files'] ), 'Manifest carries a checksum per file' );

$wbm_verified = WBM_Archive::verify( $wbm_archive );
wbm_assert( 2 === count( (array) $wbm_verified['files'] ), 'verify() accepts an intact archive' );

echo "\nChecksum failure\n";

$wbm_bad_manifest = $wbm_manifest;
$wbm_bad_manifest['files']['wp-content/uploads/hello.txt'] = hash( 'sha256', 'something else entirely' );
$wbm_bad = $wbm_storage->archive_path( 'backup-tampered-' . wp_generate_password( 6, false, false ) . '.zip' );
WBM_Archive::add_batch( $wbm_bad, $wbm_files, true );
WBM_Archive::add_manifest( $wbm_bad, $wbm_bad_manifest );

wbm_assert_throws(
	static function () use ( $wbm_bad ): void {
		WBM_Archive::verify( $wbm_bad );
	},
	'verify() rejects an archive whose checksum does not match'
);

wbm_assert_throws(
	static function () use ( $wbm_archive ): void {
		WBM_Archive::extract_entry( $wbm_archive, 'wp-content/uploads/missing.txt', sys_get_temp_dir() . '/wbm-missing.txt' );
	},
	'extract_entry() rejects an entry that is not in the archive'
);

echo "\nPath safety\n";

wbm_assert( null === $wbm_storage->safe_archive_path( '../../../wp-config.php' ), 'Traversal in an archive name is refused' );
wbm_assert( null === $wbm_storage->safe_archive_path( 'backup-20260101-000000-abcdef.zip/../../x' ), 'Nested traversal is refused' );
wbm_assert( null === $wbm_storage->safe_archive_path( 'not-a-backup.zip' ), 'Foreign filenames are refused' );
wbm_assert( null !== $wbm_storage->safe_archive_path( basename( $wbm_archive ) ), 'A real archive name resolves' );

echo "\nExclusion matching\n";

wbm_assert( WBM_Inventory::excluded( 'wp-content/cache/page.html', array() ), 'Built-in rule skips wp-content/cache' );
wbm_assert( WBM_Inventory::excluded( 'wp-content/debug.log', array() ), 'Built-in rule skips log files' );
wbm_assert( WBM_Inventory::excluded( 'wp-content/plugins/akismet/vendor/x.php', array( 'akismet/vendor/' ) ), 'A custom exclude pattern matches' );
wbm_assert( ! WBM_Inventory::excluded( 'wp-content/themes/astra/style.css', array() ), 'Theme files are kept' );
wbm_assert( WBM_Inventory::excluded( 'wp-content/uploads/backups/backup-a.zip', array() ), 'The backup directory never backs itself up' );

echo "\nSQL import parser\n";

$wbm_sql = "INSERT INTO `wp_options` (`option_id`, `option_name`, `option_value`, `autoload`) VALUES\n"
	. "(1,'siteurl','http://example.test','yes'),\n"
	. "(2,'note','it''s a \\'quoted\\' value','no'),\n"
	. "(3,'nothing',NULL,'auto');";

$wbm_parsed = WBM_Sql_Import::parse_insert( $wbm_sql );
wbm_assert( is_array( $wbm_parsed ), 'parse_insert() recognizes a multi-row INSERT' );
wbm_assert( 'wp_options' === $wbm_parsed['table'], 'parse_insert() reads the table name' );
wbm_assert( array( 'option_id', 'option_name', 'option_value', 'autoload' ) === $wbm_parsed['columns'], 'parse_insert() reads the column list' );
wbm_assert( 3 === count( $wbm_parsed['rows'] ), 'parse_insert() reads every row' );
wbm_assert( null === $wbm_parsed['rows'][2][2], 'A NULL literal stays null' );
wbm_assert( false !== strpos( (string) $wbm_parsed['rows'][1][2], 'quoted' ), 'Escaped quotes survive parsing' );
wbm_assert( WBM_Sql_Import::is_structural( 'CREATE TABLE `x` (`id` int);' ), 'DDL is classified as structural' );
wbm_assert( null === WBM_Sql_Import::parse_insert( 'CREATE TABLE `x` (`id` int);' ), 'DDL is never parsed as an INSERT' );

echo "\nURL and serialized data rewriting\n";

$wbm_map    = array( 'http://old.test' => 'https://new.example.com' );
$wbm_plain  = WBM_Url_Rewrite::rewrite( 'see http://old.test/about', $wbm_map );
$wbm_ser    = serialize(
	array(
		'home'   => 'http://old.test',
		'nested' => array( 'img' => 'http://old.test/a.jpg' ),
	)
); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
$wbm_sernew = WBM_Url_Rewrite::rewrite( $wbm_ser, $wbm_map );
$wbm_dec    = unserialize( $wbm_sernew ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize
$wbm_object = WBM_Url_Rewrite::rewrite( serialize( (object) array( 'url' => 'http://old.test/x' ) ), $wbm_map ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize

wbm_assert( false !== strpos( $wbm_plain, 'https://new.example.com/about' ), 'Plain values are rewritten' );
wbm_assert( is_array( $wbm_dec ), 'Serialized data still unserializes after rewriting' );
wbm_assert( 'https://new.example.com' === $wbm_dec['home'], 'Serialized strings are rewritten' );
wbm_assert( 'https://new.example.com/a.jpg' === $wbm_dec['nested']['img'], 'Nested serialized strings are rewritten' );
wbm_assert( false !== unserialize( $wbm_object ), 'Serialized objects survive the rewrite' );
wbm_assert( 'b:0;' === WBM_Url_Rewrite::rewrite( 'b:0;', $wbm_map ), 'A serialized false is not damaged' );

echo "\nRegistry\n";

$wbm_rows = WBM_Backups_Repository::all();
wbm_assert( is_array( $wbm_rows ), 'The registry returns rows' );
wbm_assert( null === WBM_Backups_Repository::find( 'bkp-does-not-exist' ), 'find() returns null for an unknown ID' );

if ( ! empty( $wbm_rows[0]['id'] ) ) {
	wbm_assert( null !== WBM_Backups_Repository::find( (string) $wbm_rows[0]['id'] ), 'find() resolves a stored ID' );
}

echo "\nCleanup\n";

@unlink( $wbm_archive ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
@unlink( $wbm_bad ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
$wbm_storage->remove_tree( $wbm_scratch );

wbm_assert( ! is_file( $wbm_archive ), 'Test archives are removed' );

$wbm_totals = $GLOBALS['wbm_tests'];

printf( "\n%d passed, %d failed\n", (int) $wbm_totals['pass'], (int) $wbm_totals['fail'] );

if ( $wbm_totals['fail'] > 0 ) {
	WP_CLI::error( 'Test suite failed.' );
}

WP_CLI::success( 'Test suite passed.' );
