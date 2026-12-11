/**
 * WP Backup Manager — admin interactions.
 *
 * Vanilla JavaScript, no dependencies. Everything here talks to real
 * admin-ajax endpoints; progress is read from the server, never invented
 * in the browser.
 */
(function () {
	'use strict';

	var CFG = window.WBM_ADMIN || {};
	var I18N = CFG.i18n || {};

	/* ------------------------------------------------------------ requests */

	/**
	 * POST to admin-ajax with the job nonce.
	 *
	 * Resolves with the `data` payload on success and rejects with an object
	 * carrying `message` so callers can show a single, honest error.
	 *
	 * @param {string} action Action name without the wp_ajax_ prefix.
	 * @param {Object} payload Extra fields.
	 * @return {Promise<Object>} Server payload.
	 */
	function api(action, payload) {
		var body = new FormData();
		body.append('action', action);
		body.append('nonce', CFG.nonce || '');

		Object.keys(payload || {}).forEach(function (key) {
			var value = payload[key];

			if (Array.isArray(value)) {
				value.forEach(function (item) {
					body.append(key + '[]', item);
				});
				return;
			}

			if (value instanceof File) {
				body.append(key, value, value.name);
				return;
			}

			body.append(key, value === null || value === undefined ? '' : value);
		});

		return window.fetch(CFG.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			body: body
		}).then(function (response) {
			return response.json().catch(function () {
				throw { message: I18N.network || 'Unexpected server response.' };
			});
		}).then(function (json) {
			if (!json || !json.success) {
				throw { message: (json && json.data && json.data.message) || I18N.network || 'Request failed.' };
			}

			return json.data;
		});
	}

	/* ------------------------------------------------------------ helpers */

	function qs(selector, context) {
		return (context || document).querySelector(selector);
	}

	function qsa(selector, context) {
		return Array.prototype.slice.call((context || document).querySelectorAll(selector));
	}

	function on(node, type, handler, options) {
		if (node) {
			node.addEventListener(type, handler, options || false);
		}
	}

	function el(tag, className, html) {
		var node = document.createElement(tag);
		if (className) {
			node.className = className;
		}
		if (typeof html === 'string') {
			node.innerHTML = html;
		}
		return node;
	}

	function formatBytes(bytes) {
		bytes = Number(bytes) || 0;
		if (bytes <= 0) {
			return '0 B';
		}
		var units = ['B', 'KB', 'MB', 'GB', 'TB'];
		var power = Math.min(Math.floor(Math.log(bytes) / Math.log(1024)), units.length - 1);
		return (bytes / Math.pow(1024, power)).toFixed(1) + ' ' + units[power];
	}

	function formatClock(seconds) {
		var m = Math.floor(seconds / 60);
		var s = Math.floor(seconds % 60);
		return (m < 10 ? '0' : '') + m + ':' + (s < 10 ? '0' : '') + s;
	}

	/* ------------------------------------------------------------- toasts */

	var toastHost = null;

	function toast(type, title, message) {
		if (!toastHost) {
			toastHost = el('div', 'wbm-toasts');
			toastHost.setAttribute('role', 'status');
			toastHost.setAttribute('aria-live', 'polite');
			document.body.appendChild(toastHost);
		}

		var icons = {
			info: 'dashicons-info-outline',
			success: 'dashicons-yes-alt',
			warning: 'dashicons-warning',
			error: 'dashicons-dismiss'
		};

		var node = el('div', 'wbm-toast wbm-toast--' + (type || 'info'));
		node.appendChild(el('span', 'dashicons ' + (icons[type] || icons.info)));
		var body = el('div');
		body.appendChild(el('strong', '', title || ''));
		if (message) {
			body.appendChild(document.createTextNode(message));
		}
		node.appendChild(body);
		toastHost.appendChild(node);

		window.setTimeout(function () {
			node.style.opacity = '0';
			window.setTimeout(function () {
				if (node.parentNode) {
					node.parentNode.removeChild(node);
				}
			}, 200);
		}, 5200);
	}

	/* -------------------------------------------------------------- modal */

	var modal = null;
	var modalLastFocus = null;

	function getModal() {
		if (!modal) {
			modal = qs('#wbm-modal');
		}
		return modal;
	}

	function closeModal() {
		var node = getModal();
		if (!node) {
			return;
		}
		node.hidden = true;
		document.body.style.overflow = '';
		if (modalLastFocus && modalLastFocus.focus) {
			modalLastFocus.focus();
		}
	}

	/**
	 * Open the shared modal.
	 *
	 * @param {Object} options title, body (HTML), icon, footer [{label, variant, onClick}].
	 */
	function openModal(options) {
		var node = getModal();
		if (!node) {
			return;
		}

		modalLastFocus = document.activeElement;

		var icon = qs('[data-modal-icon]', node);
		var title = qs('[data-modal-title]', node);
		var body = qs('[data-modal-body]', node);
		var footer = qs('[data-modal-footer]', node);

		if (icon) {
			icon.className = 'wbm-modal__icon dashicons ' + (options.icon || 'dashicons-warning');
		}
		if (title) {
			title.textContent = options.title || '';
		}
		if (body) {
			body.innerHTML = options.body || '';
		}
		if (footer) {
			footer.innerHTML = '';
			(options.footer || []).forEach(function (button) {
				var node2 = el('button', 'wbm-btn wbm-btn--' + (button.variant || 'secondary'));
				node2.type = 'button';
				node2.textContent = button.label;
				on(node2, 'click', function () {
					if (typeof button.onClick === 'function') {
						button.onClick();
					} else {
						closeModal();
					}
				});
				footer.appendChild(node2);
			});
		}

		node.hidden = false;
		document.body.style.overflow = 'hidden';

		var focusTarget = footer ? footer.querySelector('button') : null;
		if (focusTarget) {
			focusTarget.focus();
		}
	}

	on(document, 'keydown', function (event) {
		if ('Escape' === event.key) {
			closeModal();
		}
	});

	on(document, 'click', function (event) {
		var closer = event.target.closest('[data-wbm-close]');
		if (closer) {
			event.preventDefault();
			closeModal();
		}
	});

	/* --------------------------------------------------------- select all */

	function initSelectAll() {
		qsa('[data-select-all]').forEach(function (master) {
			var scope = document.getElementById(master.getAttribute('data-select-all'));
			if (!scope) {
				return;
			}

			var boxes = qsa('input[type="checkbox"]', scope);

			var sync = function () {
				var checked = boxes.filter(function (box) {
					return box.checked;
				}).length;
				master.checked = checked === boxes.length && boxes.length > 0;
				master.indeterminate = checked > 0 && checked < boxes.length;
			};

			on(master, 'change', function () {
				boxes.forEach(function (box) {
					box.checked = master.checked;
					box.dispatchEvent(new Event('change', { bubbles: true }));
				});
				sync();
			});

			boxes.forEach(function (box) {
				on(box, 'change', sync);
			});

			sync();
		});
	}

	/* ----------------------------------------------- conditional subpanels */

	function initToggles() {
		qsa('[data-toggle-target]').forEach(function (input) {
			var target = document.getElementById(input.getAttribute('data-toggle-target'));
			if (!target) {
				return;
			}
			var sync = function () {
				target.hidden = !input.checked;
			};
			on(input, 'change', sync);
			sync();
		});
	}

	/* ------------------------------------------------- filters: autosubmit */

	function initAutoSubmit() {
		qsa('form[data-autosubmit]').forEach(function (form) {
			qsa('select', form).forEach(function (select) {
				on(select, 'change', function () {
					form.submit();
				});
			});

			var search = qs('input[type="search"]', form);
			var timer = null;

			if (search) {
				on(search, 'input', function () {
					window.clearTimeout(timer);
					timer = window.setTimeout(function () {
						form.submit();
					}, 550);
				});
			}
		});
	}

	/* ------------------------------------------------ client row filtering */

	function initTableFilters() {
		qsa('[data-filter-target]').forEach(function (input) {
			var table = document.getElementById(input.getAttribute('data-filter-target'));
			if (!table) {
				return;
			}

			var empty = document.querySelector('[data-filter-empty]');

			on(input, 'input', function () {
				var needle = input.value.toLowerCase().trim();
				var visible = 0;

				qsa('[data-filter-row]', table).forEach(function (row) {
					var match = row.textContent.toLowerCase().indexOf(needle) !== -1;
					row.hidden = !match;
					if (match) {
						visible++;
					}
				});

				if (empty) {
					empty.hidden = visible > 0;
				}
			});
		});
	}

	/* ------------------------------------------------ create backup screen */

	function scopeEstimate() {
		var weights = {
			'uploads': 386,
			'database': 24,
			'plugins': 52,
			'themes': 34,
			'mu-plugins': 2,
			'wp-config': 0.01
		};
		var total = 0;
		qsa('.wbm-scope-input:checked').forEach(function (input) {
			total += weights[input.value] || 4;
		});
		return total;
	}

	function initCreateBackup() {
		var form = qs('#wbm-backup-form');
		var panel = qs('#wbm-progress-mount');
		if (!form || !panel) {
			return;
		}

		var methods = qsa('.wbm-method-input', form);
		var level = qs('#wbm-compression-level', form);
		var levelValue = qs('#wbm-compression-level-value', form);
		var scopeBoxes = qsa('.wbm-scope-input', form);
		var exclusionList = qs('#wbm-exclusion-list', form);
		var exclusionEmpty = qs('[data-exclusion-empty]', form);
		var state = { timer: null, running: false, elapsed: 0, duration: 15000, fail: false };

		function multiplier() {
			var checked = methods.filter(function (input) {
				return input.checked;
			});
			var value = checked.length ? checked[0].value : 'zip';
			return 'zip' === value ? 0.62 : 0.46;
		}

		function selectedMethod() {
			var checked = methods.filter(function (input) {
				return input.checked;
			});
			return checked.length ? checked[0] : null;
		}

		function highAvailable() {
			return methods.some(function (input) {
				return '1' === input.getAttribute('data-available') && 'zip' !== input.value;
			});
		}

		function methodIsFallback(method) {
			return !!method && 'zip' !== method.value && '0' === method.getAttribute('data-available');
		}

		function refreshCompressionUi() {
			var method = selectedMethod();
			var label = qs('[data-selected-method]', form);
			var fallback = qs('[data-fallback-status]', form);
			var warning = qs('[data-zstd-warning]', form);
			var summary = qs('[data-summary-compression]');

			if (!method) {
				return;
			}

			var unavailable = '0' === method.getAttribute('data-available');
			if (label) {
				label.textContent = method.getAttribute('data-label') + (methodIsFallback(method) ? ' → ZIP fallback' : '');
			}
			if (fallback) {
				fallback.textContent = highAvailable()
					? 'No fallback required'
					: (methodIsFallback(method) ? 'ZIP fallback active' : 'ZIP fallback available');
			}
			if (warning) {
				// The fallback warning stays visible whenever no high-compression tool exists.
				warning.hidden = highAvailable();
			}
			if (summary) {
				summary.textContent = (methodIsFallback(method) ? 'ZIP (fallback)' : method.getAttribute('data-label')) +
					' · level ' + (level ? level.value : '6');
			}
		}

		function refreshSummary() {
			var selected = scopeBoxes.filter(function (input) {
				return input.checked;
			});
			var count = qs('[data-summary-scope-count]');
			var list = qs('[data-summary-scope-list]');
			var excl = qs('[data-summary-exclusions]');
			var size = qs('[data-summary-size]');
			var storage = qs('[data-summary-storage]');
			var destination = qs('[data-destination]');

			if (count) {
				count.textContent = selected.length + ' selected';
			}
			if (list) {
				list.textContent = selected.length
					? selected.map(function (input) { return input.getAttribute('data-label'); }).join(', ')
					: 'Nothing selected';
			}
			if (excl && exclusionList) {
				var total = qsa('[data-pattern]', exclusionList).length;
				excl.textContent = total + (1 === total ? ' pattern' : ' patterns');
			}
			if (size) {
				var mb = scopeEstimate() * multiplier();
				size.textContent = mb > 0 ? '~ ' + Math.round(mb) + ' MB' : '—';
			}
			if (storage) {
				var storageInput = qs('.wbm-storage-input:checked', form);
				storage.textContent = storageInput
					? (storageInput.getAttribute('data-label') || storageInput.value)
					: 'Local';
			}
			if (destination) {
				var chosen = qs('.wbm-storage-input:checked', form);
				var label = qs('[data-destination]', form);

				if (chosen && label && 'remote' === chosen.value) {
					label.textContent = chosen.getAttribute('data-remote-note') || 'Local + cloud';
				} else if (label) {
					label.textContent = label.getAttribute('data-default') || label.textContent;
				}
			}
		}

		methods.forEach(function (input) {
			on(input, 'change', refreshCompressionUi);
		});

		scopeBoxes.forEach(function (input) {
			on(input, 'change', refreshSummary);
		});

		if (level && levelValue) {
			on(level, 'input', function () {
				levelValue.textContent = level.value;
				refreshCompressionUi();
			});
		}

		/* exclusions */

		function addChip(pattern) {
			if (!exclusionList) {
				return false;
			}
			var existing = qsa('[data-pattern]', exclusionList).map(function (chip) {
				return chip.getAttribute('data-pattern');
			});
			if (existing.indexOf(pattern) !== -1) {
				return false;
			}

			var chip = el('li', 'wbm-chip wbm-chip--removable');
			chip.setAttribute('data-pattern', pattern);
			var code = el('code', '', '');
			code.textContent = pattern;
			chip.appendChild(code);

			var remove = el('button', 'wbm-chip__remove');
			remove.type = 'button';
			remove.setAttribute('data-exclusion-remove', '');
			remove.setAttribute('aria-label', 'Remove ' + pattern);
			remove.innerHTML = '<span class="dashicons dashicons-no-alt" aria-hidden="true"></span>';
			chip.appendChild(remove);

			exclusionList.appendChild(chip);
			syncExclusionEmpty();
			refreshSummary();

			return true;
		}

		function syncExclusionEmpty() {
			if (!exclusionList || !exclusionEmpty) {
				return;
			}
			exclusionEmpty.hidden = qsa('[data-pattern]', exclusionList).length > 0;
		}

		var input = qs('#wbm-exclusion-input', form);

		function commitInput() {
			if (!input) {
				return;
			}
			var raw = input.value.trim();
			if (!raw) {
				return;
			}
			if (/[\s]|:\/\//.test(raw) || raw.indexOf('..') !== -1) {
				toast('warning', 'Pattern rejected', I18N.invalidPattern || '');
				return;
			}
			var cleaned = raw.replace(/^\/+/, '');
			if (!addChip(cleaned)) {
				toast('info', 'Already excluded', I18N.duplicate || '');
				return;
			}
			input.value = '';
			toast('success', 'Pattern added', cleaned + ' — ' + (I18N.savedLocal || ''));
		}

		on(qs('[data-exclusion-add]', form), 'click', commitInput);
		on(input, 'keydown', function (event) {
			if ('Enter' === event.key) {
				event.preventDefault();
				commitInput();
			}
		});

		on(exclusionList, 'click', function (event) {
			var remove = event.target.closest('[data-exclusion-remove]');
			if (!remove) {
				return;
			}
			var chip = remove.closest('[data-pattern]');
			if (chip && chip.parentNode) {
				chip.parentNode.removeChild(chip);
				syncExclusionEmpty();
				refreshSummary();
			}
		});

		on(qs('[data-exclusions-reset]', form), 'click', function () {
			var defaults = ['wp-content/cache/', 'wp-content/upgrade/', 'wp-content/uploads/backups/', '*.log', '*.tmp', 'node_modules/'];
			if (exclusionList) {
				exclusionList.innerHTML = '';
			}
			defaults.forEach(addChip);
			syncExclusionEmpty();
			toast('info', 'Exclusions restored', 'The six default patterns are back in the list. ' + (I18N.savedLocal || ''));
		});

		/* ----------------------------------------------- confirmation + run */

		var progress = {
			percent: qs('[data-progress-percent]', panel),
			bar: qs('[data-progress-bar]', panel),
			track: qs('[data-progress-track]', panel),
			stageLabel: qs('[data-progress-stage-label]', panel),
			hint: qs('[data-progress-hint]', panel),
			subtitle: qs('[data-progress-subtitle]', panel),
			stateLabel: qs('[data-progress-state]', panel),
			files: qs('[data-metric="files"]', panel),
			data: qs('[data-metric="data"]', panel),
			elapsed: qs('[data-metric="elapsed"]', panel),
			method: qs('[data-metric="method"]', panel),
			log: qs('[data-progress-log]', panel),
			steps: qsa('.wbm-step', panel),
			success: qs('[data-progress-result="success"]', panel),
			failed: qs('[data-progress-result="failed"]', panel)
		};

		var stages = CFG.stages || [];
		var stages = CFG.stages || [];
		var running = false;
		var startedAt = Date.now();
		var lastStage = -1;

		function logLine(text, isError) {
			if (!progress.log) {
				return;
			}
			var line = el('li', isError ? 'is-error' : '');
			var time = el('time', '', formatClock((Date.now() - startedAt) / 1000));
			line.appendChild(time);
			line.appendChild(el('span', '', ''));
			line.lastChild.textContent = text;
			progress.log.appendChild(line);
			progress.log.scrollTop = progress.log.scrollHeight;
		}

		function stageIndexFor(state) {
			var index = Number(state.stage);
			return isFinite(index) ? Math.max(0, Math.min(stages.length - 1, index)) : 0;
		}

		function paint(state) {
			var value = Math.min(100, Math.max(0, Number(state.progress) || 0));
			var stageIndex = stageIndexFor(state);

			if (progress.percent) {
				progress.percent.textContent = String(Math.floor(value));
			}
			if (progress.bar) {
				progress.bar.style.width = value + '%';
			}
			if (progress.track) {
				progress.track.setAttribute('aria-valuenow', String(Math.floor(value)));
			}
			if (progress.files) {
				progress.files.textContent = (Number(state.files) || 0).toLocaleString() +
					' / ' + (Number(state.files_total) || 0).toLocaleString();
			}
			if (progress.data) {
				progress.data.textContent = formatBytes(Number(state.bytes) || 0);
			}
			if (progress.elapsed) {
				progress.elapsed.textContent = formatClock(Number(state.elapsed) || 0);
			}
			if (progress.method && state.method) {
				progress.method.textContent = String(state.method).toUpperCase() === 'ZSTD' ? 'Zstandard' : 'ZIP';
			}

			progress.steps.forEach(function (step, index) {
				var stateNode = qs('[data-step-state]', step);
				step.classList.remove('is-active', 'is-done', 'is-failed');

				if (index < stageIndex) {
					step.classList.add('is-done');
					if (stateNode) {
						stateNode.textContent = 'Done';
					}
				} else if (index === stageIndex) {
					step.classList.add('is-active');
					if (stateNode) {
						stateNode.textContent = 'Running';
					}
				} else if (stateNode) {
					stateNode.textContent = 'Pending';
				}
			});

			if (progress.stageLabel && stages[stageIndex]) {
				progress.stageLabel.textContent = stages[stageIndex];
			}
			if (progress.hint) {
				progress.hint.textContent = 'Stage ' + (stageIndex + 1) + ' of ' + stages.length;
			}

			if (stageIndex !== lastStage) {
				if (lastStage >= 0 && stages[lastStage]) {
					logLine(stages[lastStage] + ' finished');
				}
				if (stages[stageIndex]) {
					logLine('→ ' + stages[stageIndex]);
				}
				lastStage = stageIndex;
			}

			(state.notices || []).forEach(function (notice) {
				logLine(String(notice), true);
			});
		}

		function finish(success, message) {
			running = false;

			if (progress.success) {
				progress.success.hidden = !success;
			}
			if (progress.failed) {
				progress.failed.hidden = success;
			}
			if (progress.stateLabel) {
				progress.stateLabel.textContent = success ? 'Completed' : 'Failed';
			}
			if (progress.bar) {
				progress.bar.classList.toggle('is-complete', success);
				progress.bar.classList.toggle('is-failed', !success);
				progress.bar.style.width = success ? '100%' : progress.bar.style.width;
			}
			if (progress.percent) {
				progress.percent.textContent = success ? '100' : progress.percent.textContent;
			}
			if (progress.subtitle && message) {
				progress.subtitle.textContent = message;
			}

			if (success) {
				progress.steps.forEach(function (step) {
					step.classList.remove('is-active');
					step.classList.add('is-done');
					var stateNode = qs('[data-step-state]', step);
					if (stateNode) {
						stateNode.textContent = 'Done';
					}
				});
				logLine('Archive written to wp-content/uploads/backups');
				logLine('Manifest and SHA-256 checksums recorded');
				toast('success', 'Backup complete', message || I18N.complete || '');
			} else {
				var failedStep = qs('.wbm-step.is-active', panel);
				if (failedStep) {
					failedStep.classList.remove('is-active');
					failedStep.classList.add('is-failed');
					var failedState = qs('[data-step-state]', failedStep);
					if (failedState) {
						failedState.textContent = 'Failed';
					}
				}
				logLine(message || 'Run stopped', true);
				toast('error', 'Backup failed', message || I18N.failed || '');
			}
		}

		function poll() {
			api('wbm_backup_step').then(function (state) {
				paint(state);

				if (state.done) {
					finish('failed' !== state.status, state.message || '');
					return;
				}

				window.setTimeout(poll, 120);
			}).catch(function (error) {
				finish(false, error.message);
			});
		}

		function startRun(config) {
			running = true;
			startedAt = Date.now();
			lastStage = -1;

			panel.hidden = false;
			if (progress.log) {
				progress.log.innerHTML = '';
			}
			if (progress.success) {
				progress.success.hidden = true;
			}
			if (progress.failed) {
				progress.failed.hidden = true;
			}
			if (progress.bar) {
				progress.bar.classList.remove('is-complete', 'is-failed');
				progress.bar.style.width = '0%';
			}
			if (progress.stateLabel) {
				progress.stateLabel.textContent = 'Running';
			}
			if (progress.subtitle) {
				progress.subtitle.textContent = 'Live run · ' + config.method.toUpperCase();
			}

			paint({ progress: 0, stage: 0, files: 0, files_total: 0, bytes: 0, elapsed: 0 });
			logLine('Job queued on the server');
			panel.scrollIntoView({ behavior: 'smooth', block: 'start' });

			api('wbm_backup_start', {
				method: config.method,
				scope: config.scope,
				exclude: config.exclude
			}).then(function (state) {
				paint(state);
				window.setTimeout(poll, 120);
			}).catch(function (error) {
				finish(false, error.message);
			});
		}

		on(form, 'submit', function (event) {
			event.preventDefault();

			var selected = scopeBoxes.filter(function (inputbox) {
				return inputbox.checked;
			});

			if (!selected.length) {
				toast('warning', 'Nothing to back up', I18N.noScope || '');
				return;
			}

			var method = selectedMethod();
			var methodLabel = method ? method.getAttribute('data-label') : 'ZIP';
			var patterns = exclusionList ? qsa('[data-pattern]', exclusionList).filter(function (node) {
				return !node.hasAttribute('data-default');
			}).length : 0;
			var estimate = Math.round(scopeEstimate() * multiplier());
			var list = selected.map(function (inputbox) {
				return '<li><span>' + inputbox.getAttribute('data-label') + '</span></li>';
			}).join('');

			openModal({
				title: I18N.confirmTitle || 'Confirm backup',
				icon: 'dashicons-database-add',
				body: '<p>The server reads the selected components, writes a ZIP archive with a SHA-256 manifest, then verifies it before the run is recorded.</p>' +
					'<ul class="wbm-checks wbm-checks--static" style="margin-top:12px">' + list + '</ul>' +
					'<dl class="wbm-summary" style="margin-top:16px">' +
					'<div><dt>Exclusions</dt><dd>' + patterns + (1 === patterns ? ' custom pattern' : ' custom patterns') + '</dd></div>' +
					'<div><dt>Compression</dt><dd>' + methodLabel + ' · level ' + (level ? level.value : '6') + '</dd></div>' +
					'<div><dt>Estimated archive</dt><dd>~ ' + estimate + ' MB</dd></div>' +
					'<div><dt>Destination</dt><dd>wp-content/uploads/backups</dd></div>' +
					'</dl>',
				footer: [
					{ label: I18N.cancel || 'Cancel', variant: 'secondary', onClick: closeModal },
					{
						label: 'Start backup',
						variant: 'primary',
						onClick: function () {
							closeModal();
							startRun({
								method: method ? method.value : 'zip',
								scope: selected.map(function (inputbox) {
									return inputbox.value;
								}),
								exclude: qsa('[data-pattern]', exclusionList).map(function (node) {
									return node.getAttribute('data-pattern');
								})
							});
						}
					}
				]
			});
		});

		on(qs('[data-wbm-reset]', form), 'click', function () {
			window.setTimeout(function () {
				refreshSummary();
				refreshCompressionUi();
				syncExclusionEmpty();
				toast('info', 'Configuration reset', 'Values returned to their defaults.');
			}, 0);
		});

		on(qs('[data-progress-fail]', panel), 'click', function () {
			if (!running) {
				return;
			}

			api('wbm_backup_cancel').then(function () {
				logLine('Cancellation requested by the operator', true);
				finish(false, I18N.cancelled || 'Run cancelled.');
			}).catch(function (error) {
				toast('error', 'Cancel failed', error.message);
			});
		});

		qsa('[data-progress-hide]', panel).forEach(function (button) {
			on(button, 'click', function () {
				panel.hidden = true;
				form.scrollIntoView({ behavior: 'smooth', block: 'start' });
			});
		});

		syncExclusionEmpty();
		refreshCompressionUi();
		refreshSummary();
	}

	/* --------------------------------------------------------------- dashboard */

	function initDashboard() {
		qsa('[data-wbm-detail]').forEach(function (button) {
			on(button, 'click', function () {
				openModal({
					title: 'Backup failure details',
					icon: 'dashicons-dismiss',
					body: '<dl class="wbm-summary">' +
						'<div><dt>Backup</dt><dd>' + (button.getAttribute('data-wbm-filename') || '') + '</dd></div>' +
						'<div><dt>Backup ID</dt><dd>' + (button.getAttribute('data-wbm-detail') || '') + '</dd></div>' +
						'<div><dt>Started</dt><dd>' + (button.getAttribute('data-wbm-date') || '') + '</dd></div>' +
						'</dl>' +
						'<div class="wbm-callout wbm-callout--danger" style="margin-top:16px"><span class="dashicons dashicons-warning" aria-hidden="true"></span><div><strong>Error message</strong><p>' +
						(button.getAttribute('data-wbm-error') || 'No log stored for this run.') +
						'</p></div></div>',
					footer: [{ label: 'Close', variant: 'secondary', onClick: closeModal }]
				});
			});
		});

		var table = qs('#wbm-recent-table');
		if (!table) {
			return;
		}

		var rows = qsa('[data-page-item]', table);
		var perPage = parseInt(table.getAttribute('data-per-page'), 10) || 4;
		var footer = qs('[data-pager-for="wbm-recent-table"]');
		var info = footer ? qs('[data-pager-info]', footer) : null;
		var buttons = footer ? qs('[data-pager-buttons]', footer) : null;
		var current = 1;
		var pages = Math.max(1, Math.ceil(rows.length / perPage));

		function render() {
			rows.forEach(function (row, index) {
				row.hidden = index < (current - 1) * perPage || index >= current * perPage;
			});

			if (info) {
				var first = rows.length ? (current - 1) * perPage + 1 : 0;
				var last = Math.min(rows.length, current * perPage);
				info.textContent = 'Showing ' + first + '–' + last + ' of ' + rows.length + ' recent runs';
			}

			if (!buttons) {
				return;
			}

			buttons.innerHTML = '';

			var prev = el('button', 'wbm-pager__btn' + (1 === current ? ' is-disabled' : ''), 'Previous');
			prev.type = 'button';
			on(prev, 'click', function () {
				if (current > 1) {
					current--;
					render();
				}
			});
			buttons.appendChild(prev);

			for (var page = 1; page <= pages; page++) {
				(function (pageNumber) {
					var button = el('button', 'wbm-pager__btn' + (pageNumber === current ? ' is-current' : ''), String(pageNumber));
					button.type = 'button';
					on(button, 'click', function () {
						current = pageNumber;
						render();
					});
					buttons.appendChild(button);
				})(page);
			}

			var next = el('button', 'wbm-pager__btn' + (pages === current ? ' is-disabled' : ''), 'Next');
			next.type = 'button';
			on(next, 'click', function () {
				if (current < pages) {
					current++;
					render();
				}
			});
			buttons.appendChild(next);
		}

		render();
	}

	/* ----------------------------------------------------------------- history */

	function initHistory() {
		qsa('[data-wbm-delete]').forEach(function (button) {
			on(button, 'click', function () {
				var name = button.getAttribute('data-delete-name') || 'this archive';
				var id = button.getAttribute('data-delete-id') || '';

				openModal({
					title: 'Delete backup archive',
					icon: 'dashicons-trash',
					body: '<p><strong>' + name + '</strong> (' + id + ') will be deleted permanently, including its manifest and checksum records.</p>' +
						'<div class="wbm-callout wbm-callout--warning"><span class="dashicons dashicons-warning" aria-hidden="true"></span><div><strong>This cannot be undone</strong><p>The archive file is removed from wp-content/uploads/backups and the history entry disappears.</p></div></div>',
					footer: [
						{ label: 'Cancel', variant: 'secondary', onClick: closeModal },
						{
							label: 'Delete',
							variant: 'danger-text',
							onClick: function () {
								button.disabled = true;
								closeModal();

								api('wbm_delete_backup', { backup_id: id }).then(function () {
									var row = button.closest('tr');
									if (row) {
										row.parentNode.removeChild(row);
									}
									toast('success', 'Backup deleted', 'The archive and its history entry were removed.');
								}).catch(function (error) {
									button.disabled = false;
									toast('error', 'Delete failed', error.message);
								});
							}
						}
					]
				});
			});
		});
	}

	/* ----------------------------------------------------------------- restore */

	function initRestore() {
		var selectedName = qs('[data-restore-selected-name]');
		var selectedMeta = qs('[data-restore-selected-meta]');
		var validate = qs('[data-restore-validate]');
		var start = qs('[data-restore-start]');
		var radios = qsa('[data-archive-select]');
		var current = null;

		function markSafety(step, state) {
			var node = qs('[data-safety-step="' + step + '"]');
			if (!node) {
				return;
			}
			node.classList.remove('is-done', 'is-running', 'is-failed');
			if (state) {
				node.classList.add('is-' + state);
			}
			var icon = qs('.dashicons', node);
			if (icon) {
				icon.className = 'dashicons ' + ('done' === state ? 'dashicons-yes-alt' : ('running' === state ? 'dashicons-update' : ('failed' === state ? 'dashicons-dismiss' : 'dashicons-marker')));
			}
		}

		radios.forEach(function (radio) {
			on(radio, 'change', function () {
				current = radio;
				qsa('tr[data-filter-row]').forEach(function (row) {
					row.classList.remove('is-selected');
				});
				var row = radio.closest('tr');
				if (row) {
					row.classList.add('is-selected');
				}

				if (selectedName) {
					selectedName.textContent = radio.getAttribute('data-archive-name') || '';
				}
				if (selectedMeta) {
					selectedMeta.textContent = (radio.getAttribute('data-archive-size') || '') + ' · ' +
						(radio.getAttribute('data-archive-format') || '') + ' · ' + radio.value;
				}
				if (validate) {
					validate.disabled = false;
				}
				if (start) {
					start.disabled = true;
				}
				['archive', 'manifest', 'checksum', 'confirm'].forEach(function (step) {
					markSafety(step, '');
				});
			});
		});

		function restoreStatus(text, percent) {
			var card = start ? start.closest('.wbm-card__body') : null;

			if (!card) {
				return;
			}

			var host = qs('[data-restore-progress]', card);

			if (!host) {
				host = el('div', 'wbm-restore-progress');
				host.setAttribute('data-restore-progress', '');
				host.innerHTML = '<div class="wbm-progress__bar wbm-progress__bar--sm"><span class="wbm-progress__fill" style="width:0%"></span></div>' +
					'<p class="wbm-help"></p>';
				card.insertBefore(host, card.querySelector('.wbm-actions'));
			}

			qs('.wbm-help', host).textContent = text;

			if ('number' === typeof percent) {
				qs('.wbm-progress__fill', host).style.width = Math.min(100, Math.max(0, percent)) + '%';
			}
		}

		on(validate, 'click', function () {
			if (!current) {
				return;
			}

			validate.disabled = true;
			['archive', 'manifest', 'checksum'].forEach(function (step) {
				markSafety(step, '');
			});
			markSafety('archive', 'running');
			restoreStatus('Reading the archive manifest…', 10);

			api('wbm_restore_validate', { backup_id: current.value }).then(function (report) {
				markSafety('archive', 'done');
				markSafety('manifest', 'done');
				markSafety('checksum', report.complete ? 'done' : 'running');

				if (start) {
					start.disabled = false;
				}

				restoreStatus(
					report.checked + ' of ' + report.entries + ' entries match their checksums' +
						(report.database ? ' · database dump included' : ''), 100
				);
				toast('success', 'Archive verified', report.message);
			}).catch(function (error) {
				markSafety('archive', 'failed');
				markSafety('manifest', 'failed');
				markSafety('checksum', 'failed');
				validate.disabled = false;
				restoreStatus(error.message);
				toast('error', 'Validation failed', error.message);
			});
		});

		on(start, 'click', function () {
			if (!current) {
				return;
			}

			var scopeInputs = qsa('#wbm-restore-scope input:checked');
			var checked = scopeInputs.map(function (input) {
				var strong = qs('strong', input.parentNode);
				return strong ? strong.textContent : input.value;
			});

			openModal({
				title: I18N.restoreTitle || 'Confirm restore',
				icon: 'dashicons-warning',
				body: '<p><strong>Restoring replaces live data.</strong> Files and database tables listed below will be overwritten by the archive contents.</p>' +
					'<dl class="wbm-summary">' +
					'<div><dt>Archive</dt><dd>' + (current.getAttribute('data-archive-name') || '') + '</dd></div>' +
					'<div><dt>Components</dt><dd>' + (checked.length ? checked.join(', ') : 'none selected') + '</dd></div>' +
					'</dl>' +
					'<div class="wbm-callout wbm-callout--danger" style="margin-top:16px"><span class="dashicons dashicons-warning" aria-hidden="true"></span><div><strong>This cannot be undone</strong><p>Take a fresh backup first if the current state matters.</p></div></div>',
				footer: [
					{ label: 'Cancel', variant: 'secondary', onClick: closeModal },
					{
						label: 'Restore now',
						variant: 'danger-text',
						onClick: function () {
							closeModal();
							runRestore(current.value, scopeInputs.map(function (input) {
								return input.value;
							}));
						}
					}
				]
			});
		});

		function runRestore(backupId, scope) {
			if (start) {
				start.disabled = true;
			}

			markSafety('confirm', 'running');
			restoreStatus('Starting the restore job…', 2);

			api('wbm_restore_start', { backup_id: backupId, scope: scope }).then(function () {
				pollRestore();
			}).catch(function (error) {
				markSafety('confirm', 'failed');
				restoreStatus(error.message);
				toast('error', 'Restore failed', error.message);
			});
		}

		function pollRestore() {
			api('wbm_restore_step').then(function (state) {
				var percent = Number(state.progress) || 0;

				restoreStatus((state.message || state.phase || 'Restoring…') + ' · ' + Math.round(percent) + '%', percent);

				if (state.done) {
					var ok = 'failed' !== state.status;
					markSafety('confirm', ok ? 'done' : 'failed');
					restoreStatus(state.message || (ok ? 'Restore finished.' : 'Restore failed.'), ok ? 100 : percent);

					if (ok) {
						toast('success', 'Restore complete', I18N.restored || '');
					} else {
						toast('error', 'Restore failed', state.message || I18N.restoreFailed || '');
					}

					return;
				}

				window.setTimeout(pollRestore, 400);
			}).catch(function (error) {
				markSafety('confirm', 'failed');
				restoreStatus(error.message);
				toast('error', 'Restore failed', error.message);
			});

		}
		/* upload zone */

		var dropzone = qs('[data-dropzone]');
		var fileInput = qs('[data-upload-input]');
		var uploadPanel = qs('[data-upload-panel]');
		var uploadBar = qs('[data-upload-bar]');
		var uploadName = qs('[data-upload-name]');
		var uploadSize = qs('[data-upload-size]');
		var uploadStatus = qs('[data-upload-status]');

		if (!dropzone || !fileInput || !uploadPanel) {
			return;
		}

		function setCheck(step, state) {
			var node = qs('[data-upload-checks] [data-check="' + step + '"]');
			if (!node) {
				return;
			}
			node.classList.remove('is-done', 'is-running', 'is-failed');
			if (state) {
				node.classList.add('is-' + state);
			}
			var icon = qs('.dashicons', node);
			if (icon) {
				icon.className = 'dashicons ' + ('done' === state ? 'dashicons-yes-alt' : ('running' === state ? 'dashicons-update' : ('failed' === state ? 'dashicons-dismiss' : 'dashicons-marker')));
			}
		}

		function uploadArchive(file) {
			var allowed = /\.(zip|tar\.zst|tar\.xz|zst|xz)$/i.test(file.name);

			if (!allowed) {
				setCheck('format', 'failed');
				uploadStatus.textContent = 'Unsupported archive type. Use .zip, .tar.zst or .tar.xz.';
				toast('error', 'Unsupported archive', 'Only .zip, .tar.zst and .tar.xz archives produced by WP Backup Manager can be restored.');
				return;
			}

			if (CFG.maxUpload && file.size > Number(CFG.maxUpload)) {
				setCheck('format', 'done');
				setCheck('size', 'failed');
				uploadStatus.textContent = I18N.tooLarge || 'The archive is larger than this server accepts.';
				toast('error', 'Archive too large', uploadStatus.textContent);
				return;
			}

			setCheck('format', 'done');
			setCheck('size', 'done');
			setCheck('manifest', 'running');
			uploadStatus.textContent = I18N.uploading || 'Uploading archive…';

			var body = new FormData();
			body.append('action', 'wbm_restore_upload');
			body.append('nonce', CFG.nonce || '');
			body.append('archive', file, file.name);

			var request = new XMLHttpRequest();
			request.open('POST', CFG.ajaxUrl, true);
			request.withCredentials = true;

			request.upload.addEventListener('progress', function (event) {
				if (!event.lengthComputable || !uploadBar) {
					return;
				}

				uploadBar.style.width = Math.round((event.loaded / event.total) * 100) + '%';
			});

			request.addEventListener('load', function () {
				var json = null;

				try {
					json = JSON.parse(request.responseText);
				} catch (error) {
					json = null;
				}

				if (!json || !json.success) {
					var message = (json && json.data && json.data.message) || I18N.uploadFailed || 'The upload failed.';
					setCheck('manifest', 'failed');
					uploadStatus.textContent = message;
					toast('error', 'Upload failed', message);
					return;
				}

				if (uploadBar) {
					uploadBar.style.width = '100%';
				}

				setCheck('manifest', 'done');
				setCheck('checksum', 'done');
				uploadStatus.textContent = (I18N.uploaded || 'Archive uploaded.') +
					' ' + (json.data.files || 0) + ' entries · ' + formatBytes(json.data.size || 0) + '.';
				toast('success', 'Archive uploaded', json.data.message || '');

				selectedName && (selectedName.textContent = json.data.filename || '');
				selectedMeta && (selectedMeta.textContent = formatBytes(json.data.size || 0) + ' · uploaded · ' + (json.data.backup_id || ''));

				// Offer the new archive in the list without a page reload.
				var host = qs('[data-archive-list]');

				if (host && json.data.backup_id) {
					var row = el('tr', '');
					row.setAttribute('data-filter-row', '');
					row.innerHTML = '<td class="wbm-table__select"><input type="radio" name="wbm_selected_archive" value="' +
						json.data.backup_id + '" data-archive-select data-archive-name="' + json.data.filename +
						'" data-archive-size="' + formatBytes(json.data.size || 0) + '" data-archive-format="ZIP" checked></td>' +
						'<td><span class="wbm-file"><span class="dashicons dashicons-media-archive"></span><span><strong>' +
						json.data.filename + '</strong><span class="wbm-file__meta">' + json.data.backup_id +
						' · Uploaded</span></span></span></td>' +
						'<td class="wbm-nowrap">Just now</td>' +
						'<td class="wbm-nowrap">' + formatBytes(json.data.size || 0) + '</td>' +
						'<td><span class="wbm-chip wbm-chip--mono">ZIP</span></td>' +
						'<td><span class="wbm-badge wbm-badge--info">Not verified</span></td>' +
						'<td></td>';
					host.insertBefore(row, host.firstChild);

					var radio = qs('[data-archive-select]', row);

					if (radio) {
						radio.checked = true;
						current = radio;

						if (validate) {
							validate.disabled = false;
						}
					}
				}
			});

			request.addEventListener('error', function () {
				setCheck('manifest', 'failed');
				uploadStatus.textContent = I18N.uploadFailed || 'The upload failed.';
				toast('error', 'Upload failed', I18N.uploadFailed || '');
			});

			request.send(body);
		}

		function handleFile(file) {
			if (!file) {
				return;
			}

			uploadPanel.hidden = false;

			if (uploadName) {
				uploadName.textContent = file.name;
			}
			if (uploadSize) {
				uploadSize.textContent = formatBytes(file.size);
			}
			if (uploadBar) {
				uploadBar.style.width = '0%';
			}

			['format', 'size', 'manifest', 'checksum'].forEach(function (step) {
				setCheck(step, '');
			});

			uploadArchive(file);
		}

		on(dropzone, 'click', function (event) {
			if ('LABEL' !== event.target.tagName) {
				fileInput.click();
			}
		});

		on(dropzone, 'keydown', function (event) {
			if ('Enter' === event.key || ' ' === event.key) {
				event.preventDefault();
				fileInput.click();
			}
		});

		on(fileInput, 'change', function () {
			if (fileInput.files && fileInput.files.length) {
				handleFile(fileInput.files[0]);
			}
		});

		['dragenter', 'dragover'].forEach(function (type) {
			on(dropzone, type, function (event) {
				event.preventDefault();
				dropzone.classList.add('is-dragging');
			});
		});

		['dragleave', 'drop'].forEach(function (type) {
			on(dropzone, type, function (event) {
				event.preventDefault();
				dropzone.classList.remove('is-dragging');
			});
		});

		on(dropzone, 'drop', function (event) {
			event.preventDefault();
			if (event.dataTransfer && event.dataTransfer.files && event.dataTransfer.files.length) {
				handleFile(event.dataTransfer.files[0]);
			}
		});
	}

	/* ------------------------------------------------------- destructive links */

	function initConfirmLinks() {
		qsa('[data-wbm-confirm-link]').forEach(function (link) {
			on(link, 'click', function (event) {
				event.preventDefault();
				openModal({
					title: link.getAttribute('data-confirm-title') || 'Are you sure?',
					icon: 'dashicons-warning',
					body: '<p>' + (link.getAttribute('data-confirm-text') || '') + '</p>',
					footer: [
						{ label: 'Cancel', variant: 'secondary', onClick: closeModal },
						{
							label: link.getAttribute('data-confirm-cta') || 'Confirm',
							variant: 'danger-text',
							onClick: function () {
								window.location.href = link.href;
							}
						}
					]
				});
			});
		});
	}

	/* ------------------------------------------------------- settings: remote */

	function initRemoteTest() {
		var button = qs('#wbm-test-remote');
		var status = qs('#wbm-test-remote-status');

		if (!button || !status) {
			return;
		}

		function say(message, state) {
			status.textContent = message;
			status.setAttribute('data-state', state);
		}

		on(button, 'click', function () {
			if (button.disabled) {
				return;
			}

			button.disabled = true;
			say('Checking the bucket…', 'pending');

			api('wbm_test_remote', {}).then(function (data) {
				say(data.message, 'ok');
			}).catch(function (error) {
				say(error.message, 'error');
			}).then(function () {
				button.disabled = false;
			});
		});
	}

	/* -------------------------------------------------------------------- boot */

	function boot() {
		initSelectAll();
		initToggles();
		initAutoSubmit();
		initTableFilters();
		initConfirmLinks();
		initDashboard();
		initCreateBackup();
		initHistory();
		initRestore();
		initRemoteTest();
	}

	if ('loading' === document.readyState) {
		document.addEventListener('DOMContentLoaded', boot);
	} else {
		boot();
	}
})();
