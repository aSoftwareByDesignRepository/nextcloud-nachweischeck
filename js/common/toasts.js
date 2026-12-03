(function () {
	'use strict';

	// Errors persist until dismissed (design-system §3.10/§13.3): long
	// business-rule explanations are unreadable inside a fixed timer.
	var DURATIONS = { success: 4000, warn: 5000, error: 0 };

	function live(id, text) {
		var el = document.getElementById(id);
		if (el) {
			el.textContent = text;
		}
	}

	function ensureContainer() {
		var c = document.getElementById('nw-toasts');
		if (!c) {
			c = document.createElement('div');
			c.id = 'nw-toasts';
			c.className = 'nw-toasts';
			document.body.appendChild(c);
		}
		return c;
	}


	function armDismiss(el, kind) {
		if (!DURATIONS[kind]) {
			return;
		}
		el._nwDismissTimer = window.setTimeout(function () {
			if (el.parentNode) {
				el.parentNode.removeChild(el);
			}
		}, DURATIONS[kind]);
	}

	/**
	 * Dedup on kind+text with timer reset: an identical toast already showing
	 * gets its dismiss timer reset instead of stacking a duplicate (rapid
	 * retries, repeated API failures).
	 */
	function show(kind, regionId, message) {
		live(regionId, message);
		var container = ensureContainer();
		var dedupKey = kind + '|' + String(message);
		var existing = typeof container.querySelectorAll === 'function'
			? container.querySelectorAll('.nw-toast[data-nw-toast-key]')
			: Array.prototype.slice.call(container.childNodes || []);
		for (var i = 0; i < existing.length; i++) {
			var prev = existing[i];
			var prevKey = typeof prev.getAttribute === 'function'
				? prev.getAttribute('data-nw-toast-key')
				: prev._nwToastKey;
			if (prevKey === dedupKey || prev._nwToastKey === dedupKey) {
				if (prev._nwDismissTimer) {
					window.clearTimeout(prev._nwDismissTimer);
				}
				armDismiss(prev, kind);
				return;
			}
		}
		var toast = document.createElement('div');
		toast.className = 'nw-toast nw-toast--' + kind;
		toast.setAttribute('role', kind === 'error' ? 'alert' : 'status');
		toast.setAttribute('data-nw-toast-key', dedupKey);
		toast._nwToastKey = dedupKey;
		var text = document.createElement('span');
		text.className = 'nw-toast__text';
		text.textContent = String(message);
		var close = document.createElement('button');
		close.type = 'button';
		close.className = 'nw-toast__close';
		close.setAttribute('aria-label', t('nachweischeck', 'Dismiss'));
		close.textContent = '✕';
		close.addEventListener('click', function () {
			if (toast._nwDismissTimer) {
				window.clearTimeout(toast._nwDismissTimer);
			}
			toast.remove();
		});
		toast.appendChild(text);
		if (kind === 'error') {
			// Family contract (_shared/app-feedback): error toasts offer a
			// "Report this problem" mailto next to the message.
			try {
				var feedback = window.SbdAppFeedback;
				if (feedback && typeof feedback.buildMailto === 'function') {
					var link = document.createElement('a');
					link.className = 'nw-toast__feedback';
					link.href = feedback.buildMailto('problem', {});
					link.textContent = t('nachweischeck', 'Report this problem');
					toast.appendChild(link);
				}
			} catch (e) { /* never break the toast */ }
		}
		toast.appendChild(close);
		container.appendChild(toast);
		armDismiss(toast, kind);
	}

	window.NWToasts = {
		success: function (message) {
			show('success', 'nw-live-region', message);
		},
		warn: function (message) {
			show('warn', 'nw-live-region', message);
		},
		error: function (message) {
			show('error', 'nw-alert-region', message);
		},
		// Back-compat aliases (contractcheck-era call sites).
		showSuccess: function (message) {
			show('success', 'nw-live-region', message);
		},
		showError: function (message) {
			show('error', 'nw-alert-region', message);
		}
	};
})();
