/* SPDX-License-Identifier: AGPL-3.0-or-later */
/*
 * Partner portal shell (FM-09). Vanilla JS, guest surface: sign-in by
 * e-mail code or magic link, then a scoped overview (own work packages,
 * deadlines, reports, documents). Mutations carry X-NW-Portal: 1.
 * All dynamic text goes through textContent — partner/project strings
 * are never injected as HTML.
 */
(function () {
	'use strict';

	var root = document.querySelector('.nw-portal');
	var view = document.getElementById('nw-portal-view');
	if (!root || !view) {
		return;
	}
	var pathToken = root.dataset && root.dataset.token ? root.dataset.token : '';
	var m = window.location.pathname.match(/^(.*\/apps\/nachweischeck)/);
	var base = m ? m[1] : '';

	function t(s) {
		return typeof window.t === 'function' ? window.t('nachweischeck', s) : s;
	}

	function el(tag, attrs, children) {
		var node = document.createElement(tag);
		if (attrs) {
			Object.keys(attrs).forEach(function (k) {
				if (k === 'text') {
					node.textContent = attrs[k];
				} else if (k === 'class') {
					node.className = attrs[k];
				} else {
					node.setAttribute(k, attrs[k]);
				}
			});
		}
		(children || []).forEach(function (c) {
			node.appendChild(typeof c === 'string' ? document.createTextNode(c) : c);
		});
		return node;
	}

	function clear() {
		while (view.firstChild) {
			view.removeChild(view.firstChild);
		}
	}

	function showError(message) {
		var box = el('p', { class: 'nw-portal__error', role: 'alert', text: message });
		view.insertBefore(box, view.firstChild);
	}

	function api(path, opts) {
		opts = opts || {};
		var headers = {};
		if (opts.json !== undefined) {
			headers['Content-Type'] = 'application/json';
		}
		if (opts.portal) {
			headers['X-NW-Portal'] = '1';
		}
		return fetch(base + path, {
			method: opts.method || 'GET',
			headers: headers,
			credentials: 'same-origin',
			body: opts.json !== undefined ? JSON.stringify(opts.json) : (opts.form || undefined),
		}).then(function (resp) {
			if (resp.status === 204) {
				return { status: 204, body: null };
			}
			return resp.json().catch(function () { return null; }).then(function (body) {
				return { status: resp.status, body: body };
			});
		});
	}

	function errorText(res, fallback) {
		if (res && res.body && res.body.message) {
			return res.body.message;
		}
		return fallback || t('Something went wrong. Please try again.');
	}

	// ---------- sign-in ----------

	function handleSessions(res) {
		var sessions = res && res.body && res.body.data ? res.body.data.sessions : null;
		if (!sessions || sessions.length === 0) {
			loginView(t('Sign-in failed. Please try again.'));
			return;
		}
		if (sessions.length === 1) {
			window.location.href = base + '/portal/' + encodeURIComponent(sessions[0].token);
			return;
		}
		chooserView(sessions);
	}

	function chooserView(sessions) {
		clear();
		view.appendChild(el('h2', { text: t('Choose a project') }));
		var list = el('ul', { class: 'nw-portal__list' });
		sessions.forEach(function (s) {
			var btn = el('button', {
				class: 'nw-btn nw-btn--primary nw-portal__wide',
				type: 'button',
				text: t('Open project') + ' #' + s.project_id,
			});
			btn.addEventListener('click', function () {
				window.location.href = base + '/portal/' + encodeURIComponent(s.token);
			});
			list.appendChild(el('li', {}, [btn]));
		});
		view.appendChild(list);
	}

	function codeView(email, presetError) {
		clear();
		if (presetError) {
			showError(presetError);
		}
		var codeInput = el('input', {
			id: 'nw-portal-code', name: 'code', type: 'text', inputmode: 'numeric',
			autocomplete: 'one-time-code', maxlength: '6', required: 'required',
			'class': 'nw-portal__input', placeholder: '000000',
		});
		codeInput.setAttribute('aria-label', t('Sign-in code'));
		var form = el('form', { class: 'nw-portal__form' }, [
			el('p', { text: t('If this address is known, a sign-in code is on its way. It is valid for 10 minutes.') }),
			el('label', { for: 'nw-portal-code', text: t('Sign-in code') }),
			codeInput,
			el('button', { class: 'nw-btn nw-btn--primary nw-portal__wide', type: 'submit', text: t('Sign in') }),
		]);
		form.addEventListener('submit', function (ev) {
			ev.preventDefault();
			var code = codeInput.value.trim();
			if (!/^\d{6}$/.test(code)) {
				showError(t('The code is incorrect or has expired.'));
				return;
			}
			api('/api/portal/auth/verify', { method: 'POST', json: { email: email, code: code } })
				.then(function (res) {
					if (res.status === 200) {
						handleSessions(res);
					} else {
						codeView(email, errorText(res, t('The code is incorrect or has expired.')));
					}
				})
				.catch(function () { codeView(email, t('Something went wrong. Please try again.')); });
		});
		view.appendChild(form);
		codeInput.focus();
	}

	function loginView(presetError) {
		clear();
		if (presetError) {
			showError(presetError);
		}
		var emailInput = el('input', {
			id: 'nw-portal-email', name: 'email', type: 'email', autocomplete: 'email',
			required: 'required', 'class': 'nw-portal__input',
			placeholder: t('E-mail address'),
		});
		emailInput.setAttribute('aria-label', t('E-mail address'));
		var form = el('form', { class: 'nw-portal__form' }, [
			el('label', { for: 'nw-portal-email', text: t('Your e-mail address from the invitation') }),
			emailInput,
			el('button', { class: 'nw-btn nw-btn--primary nw-portal__wide', type: 'submit', text: t('Send sign-in code') }),
		]);
		form.addEventListener('submit', function (ev) {
			ev.preventDefault();
			var email = emailInput.value.trim();
			if (email === '') {
				return;
			}
			api('/api/portal/auth/request', { method: 'POST', json: { email: email } })
				.then(function () { codeView(email); })
				.catch(function () { codeView(email); });
		});
		view.appendChild(form);
		emailInput.focus();
	}

	function magicView(token) {
		clear();
		var btn = el('button', {
			class: 'nw-btn nw-btn--primary nw-portal__wide', type: 'button',
			text: t('Sign in to the partner portal'),
		});
		view.appendChild(el('p', {
			text: t('You followed a sign-in link. Confirm to open your portal session.'),
		}));
		view.appendChild(btn);
		btn.addEventListener('click', function () {
			btn.disabled = true;
			api('/api/portal/auth/magic/' + encodeURIComponent(token), { method: 'POST', json: {} })
				.then(function (res) {
					if (res.status === 200) {
						handleSessions(res);
					} else {
						loginView();
					}
				})
				.catch(function () { loginView(); });
		});
		btn.focus();
	}

	// ---------- overview ----------

	function overviewView(token) {
		return api('/api/portal/' + encodeURIComponent(token) + '/overview')
			.then(function (res) {
				if (res.status !== 200 || !res.body || !res.body.data) {
					throw res;
				}
				renderOverview(token, res.body.data);
			});
	}

	function reload(token) {
		overviewView(token).catch(function () { loginView(); });
	}

	function renderOverview(token, data) {
		clear();
		var project = data.project || {};
		var partner = data.partner || {};

		var head = el('div', { class: 'nw-portal__head' }, [
			el('h2', { text: project.name || t('Your project') }),
			el('p', {
				class: 'nw-muted',
				text: [partner.display_name, partner.org_name].filter(Boolean).join(' · ') || t('Partner'),
			}),
		]);

		// Deadlines
		var dueList = el('ul', { class: 'nw-portal__list' });
		(data.deadlines || []).forEach(function (d) {
			dueList.appendChild(el('li', {}, [
				el('span', { text: d.kind }),
				el('span', { class: 'nw-portal__due', text: ' · ' + (d.due_date || '') }),
			]));
		});
		var deadlinesCard = el('section', { class: 'nw-portal__card2' }, [
			el('h3', { text: t('Deadlines') }),
			(data.deadlines || []).length ? dueList : el('p', { class: 'nw-muted', text: t('No upcoming deadlines.') }),
		]);

		// Work packages + steps
		var apList = el('ul', { class: 'nw-portal__list' });
		(data.workpackages || []).forEach(function (ap) {
			var stepItems = (ap.steps || []).map(function (s) {
				return el('li', {
					text: (s.done ? '☑ ' : '☐ ') + s.title,
				});
			});
			apList.appendChild(el('li', {}, [
				el('strong', { text: ap.code + ' — ' + ap.title }),
				stepItems.length ? el('ul', { class: 'nw-portal__steps' }, stepItems) : el('span', { class: 'nw-muted', text: ' · ' + t('No work steps yet.') }),
			]));
		});
		var apCard = el('section', { class: 'nw-portal__card2' }, [
			el('h3', { text: t('Work packages') }),
			(data.workpackages || []).length ? apList : el('p', { class: 'nw-muted', text: t('No work packages yet.') }),
		]);

		// Reports (own)
		var reportList = el('ul', { class: 'nw-portal__list' });
		(data.reports || []).forEach(function (r) {
			var children = [
				el('span', { text: r.period + ' · ' + (r.ap_code || '') + ' · ' + t(r.state) }),
			];
			if (r.summary) {
				children.push(el('span', { class: 'nw-portal__sub', text: ' — ' + r.summary }));
			}
			if (r.state === 'submitted') {
				var del = el('button', { class: 'nw-btn nw-btn--small', type: 'button', text: t('Delete') });
				del.addEventListener('click', function () {
					api('/api/portal/' + encodeURIComponent(token) + '/reports/' + r.id, { method: 'DELETE', portal: true })
						.then(function (res) {
							if (res.status === 200) { reload(token); } else { showError(errorText(res)); }
						})
						.catch(function () { showError(t('Something went wrong. Please try again.')); });
				});
				children.push(document.createTextNode(' '), del);
			}
			reportList.appendChild(el('li', {}, children));
		});

		var apSelect = el('select', { id: 'nw-portal-ap', name: 'ap_id', required: 'required', 'class': 'nw-portal__input' });
		(data.workpackages || []).forEach(function (ap) {
			var opt = el('option', { value: String(ap.id), text: ap.code + ' — ' + ap.title });
			apSelect.appendChild(opt);
		});
		var periodInput = el('input', { id: 'nw-portal-period', name: 'period', type: 'month', required: 'required', 'class': 'nw-portal__input' });
		var summaryInput = el('textarea', { id: 'nw-portal-summary', name: 'summary', rows: '4', required: 'required', 'class': 'nw-portal__input', placeholder: t('What was done this period?') });
		var outcomeInput = el('textarea', { id: 'nw-portal-outcome', name: 'outcome', rows: '2', 'class': 'nw-portal__input', placeholder: t('Outcome') });
		var reportForm = el('form', { class: 'nw-portal__form' }, [
			el('label', { for: 'nw-portal-ap', text: t('Work package') }),
			apSelect,
			el('label', { for: 'nw-portal-period', text: t('Period') }),
			periodInput,
			el('label', { for: 'nw-portal-summary', text: t('Report') }),
			summaryInput,
			el('label', { for: 'nw-portal-outcome', text: t('Outcome (optional)') }),
			outcomeInput,
			el('button', { class: 'nw-btn nw-btn--primary nw-portal__wide', type: 'submit', text: t('Submit report') }),
		]);
		reportForm.addEventListener('submit', function (ev) {
			ev.preventDefault();
			api('/api/portal/' + encodeURIComponent(token) + '/reports', {
				method: 'POST',
				portal: true,
				json: {
					ap_id: parseInt(apSelect.value, 10),
					period: periodInput.value,
					summary: summaryInput.value,
					outcome: outcomeInput.value,
				},
			}).then(function (res) {
				if (res.status === 201) { reload(token); } else { showError(errorText(res)); }
			}).catch(function () { showError(t('Something went wrong. Please try again.')); });
		});
		var reportsCard = el('section', { class: 'nw-portal__card2' }, [
			el('h3', { text: t('Reports') }),
			(data.reports || []).length ? reportList : el('p', { class: 'nw-muted', text: t('No reports yet.') }),
			reportForm,
		]);

		// Documents (own)
		var docList = el('ul', { class: 'nw-portal__list' });
		(data.documents || []).forEach(function (doc) {
			var children = [
				el('span', { text: doc.label || doc.kind }),
			];
			if (doc.needs_review) {
				children.push(el('span', { class: 'nw-portal__sub', text: ' · ' + t('awaiting review') }));
				var del = el('button', { class: 'nw-btn nw-btn--small', type: 'button', text: t('Delete') });
				del.addEventListener('click', function () {
					api('/api/portal/' + encodeURIComponent(token) + '/docs/' + doc.id, { method: 'DELETE', portal: true })
						.then(function (res) {
							if (res.status === 200) { reload(token); } else { showError(errorText(res)); }
						})
						.catch(function () { showError(t('Something went wrong. Please try again.')); });
				});
				children.push(document.createTextNode(' '), del);
			}
			docList.appendChild(el('li', {}, children));
		});
		var fileInput = el('input', { id: 'nw-portal-file', name: 'file', type: 'file', required: 'required', accept: '.pdf,.jpg,.jpeg,.png,.zip', 'class': 'nw-file-pick__input', tabindex: '-1' });
		var fileTrigger = el('button', { 'class': 'nw-btn', type: 'button', 'data-file-drop-trigger': '', 'aria-labelledby': 'nw-portal-file-label', text: t('Choose file') });
		var filePick = el('span', { 'class': 'nw-file-pick', 'data-file-drop': '' }, [
			fileTrigger,
			el('span', { 'class': 'nw-file-pick__name', 'data-file-drop-name': '', role: 'status', 'aria-live': 'polite', text: t('No file chosen') }),
			fileInput,
		]);
		if (window.CheckFileDrop) { window.CheckFileDrop.attach(filePick); }
		var labelInput = el('input', { id: 'nw-portal-doclabel', name: 'label', type: 'text', maxlength: '200', 'class': 'nw-portal__input', placeholder: t('Label (optional)') });
		var docForm = el('form', { class: 'nw-portal__form' }, [
			el('label', { for: 'nw-portal-file', id: 'nw-portal-file-label', text: t('Document (PDF, JPG, PNG or ZIP, max 20 MB)') }),
			filePick,
			labelInput,
			el('button', { class: 'nw-btn nw-btn--primary nw-portal__wide', type: 'submit', text: t('Upload') }),
		]);
		docForm.addEventListener('submit', function (ev) {
			ev.preventDefault();
			if (!fileInput.files || fileInput.files.length === 0) {
				return;
			}
			var fd = new FormData();
			fd.append('file', fileInput.files[0]);
			if (labelInput.value.trim() !== '') {
				fd.append('label', labelInput.value.trim());
			}
			api('/api/portal/' + encodeURIComponent(token) + '/docs', { method: 'POST', portal: true, form: fd })
				.then(function (res) {
					if (res.status === 201) {
						reload(token);
					} else if (res.status === 429) {
						showError(t('Daily upload limit reached.'));
					} else {
						showError(errorText(res));
					}
				})
				.catch(function () { showError(t('Something went wrong. Please try again.')); });
		});
		var docsCard = el('section', { class: 'nw-portal__card2' }, [
			el('h3', { text: t('Documents') }),
			(data.documents || []).length ? docList : el('p', { class: 'nw-muted', text: t('No documents yet.') }),
			docForm,
		]);

		var logoutBtn = el('button', { class: 'nw-btn nw-btn--small nw-portal__logout', type: 'button', text: t('Sign out') });
		logoutBtn.addEventListener('click', function () {
			api('/api/portal/auth/logout', { method: 'POST', json: { token: token } })
				.then(function () { window.location.href = base + '/portal'; })
				.catch(function () { window.location.href = base + '/portal'; });
		});

		view.appendChild(head);
		view.appendChild(deadlinesCard);
		view.appendChild(apCard);
		view.appendChild(reportsCard);
		view.appendChild(docsCard);
		view.appendChild(logoutBtn);
	}

	// ---------- boot ----------

	if (pathToken !== '') {
		overviewView(pathToken).catch(function () {
			// Not a live session — probably a magic link (or stale):
			// offer the explicit confirm, never consume on GET.
			magicView(pathToken);
		});
	} else {
		loginView();
	}
})();
