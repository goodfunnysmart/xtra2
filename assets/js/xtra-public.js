(function () {
	'use strict';

	function ready(fn) {
		if (document.readyState === 'loading') {
			document.addEventListener('DOMContentLoaded', fn);
		} else {
			fn();
		}
	}

	function formatAud(cents) {
		var n = (cents / 100).toFixed(2);
		return '$' + n.replace(/\B(?=(\d{3})+(?!\d))/g, ',');
	}

	function showError(root, message) {
		root.querySelectorAll('[data-error]').forEach(function (el) {
			el.hidden = !message;
			el.textContent = message || '';
		});
	}

	function track(name, detail) {
		var payload = detail || {};
		try {
			window.dispatchEvent(new CustomEvent(name, { detail: payload }));
		} catch (e) {
			// Ignore CustomEvent failures in very old browsers.
		}
		if (window.dataLayer && typeof window.dataLayer.push === 'function') {
			var row = { event: name };
			Object.keys(payload).forEach(function (key) {
				row[key] = payload[key];
			});
			window.dataLayer.push(row);
		}
	}

	ready(function () {
		var root = document.querySelector('.xtra');
		var cfg = window.xtraPublic;
		if (!cfg && root) {
			cfg = {
				restUrl: root.getAttribute('data-rest-url') || '',
				nonce: root.getAttribute('data-nonce') || '',
				positionId: parseInt(root.getAttribute('data-position'), 10) || 0,
				rateCents: parseInt(root.getAttribute('data-rate'), 10) || 0,
				configured: root.getAttribute('data-configured') === '1',
				returnUrl: root.getAttribute('data-return-url') || window.location.href.split('#')[0],
				termsUrl: root.getAttribute('data-terms-url') || '',
				dayNames: {},
				i18n: {
					hour: 'hour',
					hours: 'hours',
					error: 'Something went wrong. Please try again.',
					notConfigured: 'Payments are not configured yet. You can view and select hours, but checkout is unavailable.',
					impactEmpty: 'Each hour you choose funds that same weekly hour, billed once a month.',
					impactOne: '%s funds that hour every week, billed monthly at %s.',
					impactMany: 'These hours are funded every week: %s. Monthly total %s.'
				}
			};
		}
		if (!cfg || !root) {
			return;
		}

		var selected = {};
		var lockToken = '';
		var selectPanel = root.querySelector('[data-panel="select"]');
		var checkoutPanel = root.querySelector('[data-panel="checkout"]');
		var continueBtn = root.querySelector('[data-action="continue"]');
		var backBtn = root.querySelector('[data-action="back"]');
		var form = root.querySelector('[data-form="checkout"]');
		var countEl = root.querySelector('[data-count]');
		var countLabel = root.querySelector('[data-count-label]');
		var totalEl = root.querySelector('[data-total]');
		var summaryEl = root.querySelector('[data-checkout-summary]');
		var impactEl = root.querySelector('[data-impact-note]');
		var i18n = cfg.i18n || {};

		function selectedList() {
			return Object.keys(selected).map(function (key) {
				var parts = key.split('-');
				return { dow: parseInt(parts[0], 10), hour: parseInt(parts[1], 10) };
			});
		}

		function cellLabel(cell) {
			var days = cfg.dayNames || {};
			var day = days[cell.dow] || days[String(cell.dow)] || String(cell.dow);
			return day + ' ' + cell.hour + ':00';
		}

		function sprintf(template, a, b) {
			return String(template || '')
				.replace('%s', a)
				.replace('%s', b);
		}

		function updateImpact(list, cents) {
			if (!impactEl) {
				return;
			}
			if (!list.length) {
				impactEl.textContent = i18n.impactEmpty || 'Each hour you choose funds that same weekly hour, billed once a month.';
				return;
			}
			var labels = list.map(cellLabel).join(', ');
			if (list.length === 1) {
				impactEl.textContent = sprintf(i18n.impactOne, labels, formatAud(cents));
				return;
			}
			impactEl.textContent = sprintf(i18n.impactMany, labels, formatAud(cents));
		}

		function updateSidebar() {
			var list = selectedList();
			var n = list.length;
			var cents = n * (cfg.rateCents || 0);
			if (countEl) {
				countEl.textContent = String(n);
			}
			if (countLabel) {
				countLabel.textContent = n === 1 ? i18n.hour : i18n.hours;
			}
			if (totalEl) {
				totalEl.textContent = formatAud(cents);
			}
			if (continueBtn) {
				continueBtn.disabled = !cfg.configured || n === 0;
			}
			if (summaryEl) {
				summaryEl.textContent = n
					? n + ' ' + (n === 1 ? i18n.hour : i18n.hours) + ' · ' + formatAud(cents) + ' / mo'
					: '';
			}
			updateImpact(list, cents);
		}

		function rest(path, body) {
			return fetch(cfg.restUrl + path, {
				method: 'POST',
				credentials: 'same-origin',
				headers: {
					'Content-Type': 'application/json',
					'X-WP-Nonce': cfg.nonce
				},
				body: JSON.stringify(body)
			}).then(function (res) {
				return res.json().then(function (data) {
					if (!res.ok) {
						var msg = (data && (data.message || (data.data && data.data.message))) || i18n.error;
						throw new Error(msg);
					}
					return data;
				});
			});
		}

		function analyticsDetail(extra) {
			var list = selectedList();
			var detail = {
				position_id: cfg.positionId,
				hour_count: list.length,
				hours: list.map(cellLabel),
				amount_cents: list.length * (cfg.rateCents || 0)
			};
			if (extra) {
				Object.keys(extra).forEach(function (key) {
					detail[key] = extra[key];
				});
			}
			return detail;
		}

		track('xtra_grid_view', {
			position_id: cfg.positionId
		});
		if (cfg.completed) {
			track('xtra_checkout_completed', cfg.completed);
		}

		root.querySelectorAll('.xtra-cell-btn[data-status="available"]').forEach(function (btn) {
			btn.addEventListener('click', function () {
				var dow = btn.getAttribute('data-dow');
				var hour = btn.getAttribute('data-hour');
				var key = dow + '-' + hour;
				if (selected[key]) {
					delete selected[key];
					btn.setAttribute('aria-pressed', 'false');
					btn.closest('.xtra-cell').classList.remove('xtra-cell-selected');
				} else {
					selected[key] = true;
					btn.setAttribute('aria-pressed', 'true');
					btn.closest('.xtra-cell').classList.add('xtra-cell-selected');
				}
				showError(root, '');
				updateSidebar();
				track('xtra_hours_selected', analyticsDetail());
			});
		});

		if (continueBtn) {
			continueBtn.addEventListener('click', function () {
				if (!cfg.configured) {
					showError(selectPanel, i18n.notConfigured);
					return;
				}
				var cells = selectedList();
				if (!cells.length) {
					return;
				}
				continueBtn.disabled = true;
				showError(root, '');
				rest('lock', {
					position_id: cfg.positionId,
					cells: cells
				})
					.then(function (data) {
						lockToken = data.token;
						if (selectPanel) {
							selectPanel.hidden = true;
						}
						if (checkoutPanel) {
							checkoutPanel.hidden = false;
						}
						updateSidebar();
						track('xtra_checkout_started', analyticsDetail({
							amount_cents: data.amount_cents || analyticsDetail().amount_cents
						}));
					})
					.catch(function (err) {
						showError(selectPanel, err.message || i18n.error);
						continueBtn.disabled = false;
					});
			});
		}

		if (backBtn) {
			backBtn.addEventListener('click', function () {
				var token = lockToken;
				lockToken = '';
				if (checkoutPanel) {
					checkoutPanel.hidden = true;
				}
				if (selectPanel) {
					selectPanel.hidden = false;
				}
				updateSidebar();
				if (!token) {
					return;
				}
				rest('unlock', { token: token }).catch(function () {
					// Hours still expire on the pending window if unlock fails.
				});
			});
		}

		if (form) {
			form.addEventListener('submit', function (ev) {
				ev.preventDefault();
				if (!lockToken) {
					showError(checkoutPanel, i18n.error);
					return;
				}
				var fd = new FormData(form);
				if (!fd.get('terms')) {
					showError(checkoutPanel, i18n.error);
					return;
				}
				var submit = form.querySelector('button[type="submit"]');
				if (submit) {
					submit.disabled = true;
				}
				showError(root, '');
				rest('checkout', {
					token: lockToken,
					first_name: fd.get('first_name') || '',
					last_name: fd.get('last_name') || '',
					email: fd.get('email') || '',
					address: fd.get('address') || '',
					suburb: fd.get('suburb') || '',
					state: fd.get('state') || '',
					postcode: fd.get('postcode') || '',
					phone: fd.get('phone') || '',
					message: fd.get('message') || '',
					opt_in_news: fd.get('opt_in_news') ? 1 : 0,
					opt_in_hour_start: fd.get('opt_in_hour_start') ? 1 : 0,
					terms: true,
					return_url: cfg.returnUrl
				})
					.then(function (data) {
						if (data.url) {
							window.location.href = data.url;
							return;
						}
						throw new Error(i18n.error);
					})
					.catch(function (err) {
						showError(checkoutPanel, err.message || i18n.error);
						if (submit) {
							submit.disabled = false;
						}
					});
			});
		}

		updateSidebar();
	});
})();
