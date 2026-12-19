(function () {
	'use strict';
	function expandHex(value) {
		var v = String(value || '').trim();
		if (!v) {
			return '';
		}
		if (v.charAt(0) !== '#') {
			v = '#' + v;
		}
		if (/^#[0-9a-fA-F]{3}$/.test(v)) {
			v = '#' + v.charAt(1) + v.charAt(1) + v.charAt(2) + v.charAt(2) + v.charAt(3) + v.charAt(3);
		}
		if (/^#[0-9a-fA-F]{6}$/.test(v)) {
			return v.toLowerCase();
		}
		return '';
	}

	document.querySelectorAll('.xtra-colour-field').forEach(function (wrap) {
		var picker = wrap.querySelector('.xtra-colour-picker');
		var hex = wrap.querySelector('.xtra-colour-hex');
		if (!picker || !hex) {
			return;
		}
		picker.addEventListener('input', function () {
			hex.value = picker.value;
		});
		hex.addEventListener('input', function () {
			var next = expandHex(hex.value);
			if (next) {
				picker.value = next;
			}
		});
		hex.addEventListener('blur', function () {
			var next = expandHex(hex.value);
			if (next) {
				hex.value = next;
				picker.value = next;
			} else {
				hex.value = picker.value;
			}
		});
	});
})();

(function () {
	'use strict';
	// Donation summaries: select-all checkbox.
	var all = document.getElementById('xtra-summaries-select-all');
	if (!all) {
		return;
	}
	var boxes = function () {
		return document.querySelectorAll('.xtra-summary-cb');
	};
	all.addEventListener('change', function () {
		boxes().forEach(function (cb) {
			cb.checked = all.checked;
		});
	});
	document.addEventListener('change', function (ev) {
		if (!ev.target.classList || !ev.target.classList.contains('xtra-summary-cb')) {
			return;
		}
		var list = boxes();
		var checked = 0;
		list.forEach(function (cb) {
			if (cb.checked) {
				checked++;
			}
		});
		all.checked = list.length > 0 && checked === list.length;
		all.indeterminate = checked > 0 && checked < list.length;
	});
})();

(function () {
	'use strict';
	document.addEventListener('click', function (ev) {
		var t = ev.target.closest('a[href*="action=xtra_schedule_cancel"]');
		if (!t) {
			return;
		}
		if (!window.confirm('Schedule this subscription to cancel at the end of the calendar month? The hours stay sponsored until then.')) {
			ev.preventDefault();
		}
	});

	var selectBtn = document.getElementById('xtra_receipt_logo_select');
	var removeBtn = document.getElementById('xtra_receipt_logo_remove');
	var idInput = document.getElementById('xtra_receipt_logo_id');
	var preview = document.getElementById('xtra_receipt_logo_preview');
	if (!selectBtn || !idInput || typeof wp === 'undefined' || !wp.media) {
		return;
	}

	var frame;
	selectBtn.addEventListener('click', function (ev) {
		ev.preventDefault();
		if (frame) {
			frame.open();
			return;
		}
		frame = wp.media({
			title: 'Select organisation logo',
			button: { text: 'Use this logo' },
			multiple: false,
			library: { type: 'image' }
		});
		frame.on('select', function () {
			var attachment = frame.state().get('selection').first().toJSON();
			idInput.value = attachment.id || 0;
			var url = (attachment.sizes && attachment.sizes.medium && attachment.sizes.medium.url)
				? attachment.sizes.medium.url
				: attachment.url;
			if (preview) {
				preview.innerHTML = url
					? '<img src="' + url + '" alt="" style="max-width:180px;height:auto;display:block;" />'
					: '';
			}
			if (removeBtn) {
				removeBtn.style.display = '';
			}
		});
		frame.open();
	});

	if (removeBtn) {
		removeBtn.addEventListener('click', function (ev) {
			ev.preventDefault();
			idInput.value = '0';
			if (preview) {
				preview.innerHTML = '';
			}
			removeBtn.style.display = 'none';
		});
	}
})();
