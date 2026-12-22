/**
 * The booking screen's "Handover and return" box: tabs, repeatable rows,
 * issuing a record and confirming a printed copy, without saving the booking.
 */
(function () {
	'use strict';

	const config = window.mhmHandover || {};

	function box() {
		return document.querySelector('[data-mhm-handover]');
	}

	function say(root, text, isError) {
		const msg = root.querySelector('.mhm-handover__msg');
		if (msg) {
			msg.textContent = text || '';
			msg.classList.toggle('is-error', Boolean(isError));
		}
	}

	function newKey() {
		if (window.crypto && typeof window.crypto.randomUUID === 'function') {
			return window.crypto.randomUUID();
		}
		return 'k' + Date.now().toString(36) + Math.random().toString(36).slice(2);
	}

	function post(data) {
		const body = new URLSearchParams();
		body.append('nonce', config.nonce);
		body.append('booking_id', box().dataset.booking);
		Object.keys(data).forEach(function (name) {
			const value = data[name];
			if (Array.isArray(value)) {
				value.forEach(function (item) {
					body.append(name + '[]', item);
				});
			} else if (value && typeof value === 'object') {
				Object.keys(value).forEach(function (key) {
					body.append(name + '[' + key + ']', value[key]);
				});
			} else {
				body.append(name, value);
			}
		});

		return fetch(config.ajaxUrl, { method: 'POST', credentials: 'same-origin', body })
			.then(function (response) {
				return response.json();
			});
	}

	function refresh(root, data) {
		const open = root.querySelector('[data-mhm-handover-tab][aria-selected="true"]');
		root.innerHTML = data.html;
		if (open) {
			selectTab(root, open.dataset.mhmHandoverTab);
		}
		const docs = document.querySelector('[data-mhm-legal-docs]');
		if (docs && data.documents) {
			docs.innerHTML = data.documents;
		}
		say(box(), data.message || '');
		// Keep the booking edit form's status in step, so saving the booking
		// afterwards does not send the old status back.
		const status = document.getElementById('mhmrentiva_booking_edit_status');
		if (status && data.status && status.querySelector('option[value="' + data.status + '"]')) {
			status.value = data.status;
		}
	}

	function textInput(key, label, value) {
		// A damage or fault note is multi-line, as the box draws it (HandoverMetaBox::rows).
		const input = document.createElement('note' === key ? 'textarea' : 'input');
		if ('note' === key) {
			input.rows = 2;
		} else {
			input.type = 'text';
		}
		input.dataset.key = key;
		input.setAttribute('aria-label', label);
		input.value = value || '';
		return input;
	}

	function removeButton() {
		const button = document.createElement('button');
		button.type = 'button';
		button.className = 'button-link';
		button.dataset.mhmHandoverRemove = '';
		button.textContent = config.remove;
		return button;
	}

	function checkbox(key, label) {
		const wrap = document.createElement('label');
		const input = document.createElement('input');
		input.type = 'checkbox';
		input.dataset.key = key;
		wrap.appendChild(input);
		wrap.appendChild(document.createTextNode(' ' + label));
		return wrap;
	}

	function addRow(form, list) {
		const rows = form.querySelector('.mhm-handover__rows[data-list="' + list + '"]');
		if (!rows) {
			return;
		}
		const row = document.createElement('li');
		row.className = 'mhm-handover__row';
		if ('drivers' === list) {
			row.classList.add('mhm-handover__driver');
			row.dataset.role = 'additional';
			row.appendChild(textInput('name', config.driver, ''));
			row.appendChild(document.createTextNode(' '));
			row.appendChild(checkbox('licence_seen', config.seen));
			row.appendChild(document.createTextNode(' '));
			row.appendChild(checkbox('licence_class_ok', config.classOk));
		} else {
			(rows.dataset.keys || '').split(',').forEach(function (key) {
				let label = 'faults' === list ? config.fault : config.note;
				if ('area' === key) {
					label = config.area;
				}
				row.appendChild(textInput(key, label, ''));
			});
		}
		row.appendChild(document.createTextNode(' '));
		row.appendChild(removeButton());
		// The box's fields are not WordPress' edit form's (HandoverMetaBox::FORM_ID).
		row.querySelectorAll('input, textarea').forEach(function (input) {
			input.setAttribute('form', config.formId);
		});
		rows.appendChild(row);
		const empty = rows.parentNode.querySelector('[data-empty-note]');
		if (empty && empty.previousElementSibling === rows) {
			empty.hidden = true;
		}
		// A fault row starts with its note, a textarea since 6.6.2.
		const first = row.querySelector('input, textarea');
		if (first) {
			first.focus();
		}
	}

	function valueOf(input) {
		if ('checkbox' === input.type) {
			return input.checked ? '1' : '0';
		}
		return input.value;
	}

	function collect(form) {
		const fields = {};
		form.querySelectorAll('[data-field]').forEach(function (input) {
			const name = input.dataset.field;
			if (0 === name.indexOf('reason-') || 'set_status' === name) {
				return;
			}
			fields[name] = valueOf(input);
		});
		form.querySelectorAll('.mhm-handover__rows[data-list]').forEach(function (rows) {
			const list = rows.dataset.list;
			fields[list] = [];
			rows.querySelectorAll(':scope > li').forEach(function (row) {
				const item = {};
				if ('drivers' === list) {
					item.role = row.dataset.role || 'additional';
				}
				row.querySelectorAll('[data-key]').forEach(function (input) {
					item[input.dataset.key] = valueOf(input);
				});
				fields[list].push(item);
			});
		});
		const equipment = form.querySelectorAll('[data-equipment]');
		if (equipment.length) {
			fields.equipment = {};
			equipment.forEach(function (input) {
				fields.equipment[input.dataset.equipment] = input.checked ? '1' : '0';
			});
		}
		if (form.dataset.supersedes) {
			fields.supersedes = form.dataset.supersedes;
		}
		return fields;
	}

	function reasons(form) {
		const out = {};
		form.querySelectorAll('[data-field^="reason-"]').forEach(function (input) {
			out[input.dataset.field.slice(7)] = input.value;
		});
		return out;
	}

	function methods(form) {
		const out = [];
		form.querySelectorAll('[data-method]').forEach(function (input) {
			if (input.checked && !input.disabled) {
				out.push(input.dataset.method);
			}
		});
		return out;
	}

	function issue(form, button) {
		const root = box();
		const chosen = methods(form);
		if (!chosen.length) {
			say(root, config.noWay, true);
			return;
		}
		if (!form.dataset.requestKey) {
			form.dataset.requestKey = newKey();
		}
		const status = form.querySelector('[data-field="set_status"]');

		button.disabled = true;
		post({
			action: 'mhmrentiva_handover_issue',
			type: form.dataset.type,
			fields: JSON.stringify(collect(form)),
			request_key: form.dataset.requestKey,
			methods: chosen,
			set_status: status && status.checked ? '1' : '0',
			reasons: reasons(form)
		}).then(function (response) {
			if (response && response.success) {
				refresh(root, response.data);
				return;
			}
			button.disabled = false;
			const data = (response && response.data) || {};
			if ('mhmrentiva_handover_fields_missing' === data.code) {
				const panel = form.querySelector('[data-mhm-handover-missing]');
				const list = form.querySelector('[data-mhm-handover-missing-list]');
				if (panel && list) {
					list.textContent = data.message + ' ' + (data.missing || []).join(' · ');
					panel.hidden = false;
					const reason = panel.querySelector('textarea');
					if (reason) {
						reason.focus();
					}
				}
			}
			say(root, data.message || config.failed, true);
		}).catch(function () {
			button.disabled = false;
			say(root, config.failed, true);
		});
	}

	function simple(data, button) {
		const root = box();
		button.disabled = true;
		post(data).then(function (response) {
			if (response && response.success) {
				refresh(root, response.data);
				return;
			}
			button.disabled = false;
			say(root, (response && response.data && response.data.message) || config.failed, true);
		}).catch(function () {
			button.disabled = false;
			say(root, config.failed, true);
		});
	}

	function selectTab(root, id) {
		root.querySelectorAll('[data-mhm-handover-tab]').forEach(function (tab) {
			const on = tab.dataset.mhmHandoverTab === id;
			tab.setAttribute('aria-selected', on ? 'true' : 'false');
			const panel = document.getElementById(tab.getAttribute('aria-controls'));
			if (panel) {
				panel.hidden = !on;
			}
		});
	}

	function contactless(form) {
		const toggle = form.querySelector('[data-mhm-handover-contactless]');
		if (!toggle) {
			return;
		}
		const dropped = form.querySelector('[data-mhm-handover-dropped]');
		const warn = form.querySelector('[data-mhm-handover-contactless-warn]');
		const email = form.querySelector('[data-method="email"]');
		if (dropped) {
			dropped.hidden = !toggle.checked;
		}
		if (warn) {
			warn.hidden = !(toggle.checked && !(email && email.checked && !email.disabled));
		}
	}

	document.addEventListener('click', function (event) {
		const root = box();
		if (!root || !root.contains(event.target)) {
			return;
		}
		const target = event.target.closest('button');
		if (!target) {
			return;
		}
		const form = target.closest('[data-mhm-handover-form]');

		if (target.dataset.mhmHandoverTab) {
			selectTab(root, target.dataset.mhmHandoverTab);
		} else if (undefined !== target.dataset.mhmHandoverAdd && form) {
			addRow(form, target.dataset.mhmHandoverAdd);
		} else if (undefined !== target.dataset.mhmHandoverRemove) {
			target.closest('li').remove();
		} else if (target.dataset.mhmHandoverEnergy && form) {
			const input = target.closest('.mhm-handover__field').querySelector('input');
			input.value = target.dataset.mhmHandoverEnergy;
		} else if (undefined !== target.dataset.mhmHandoverIssue && form) {
			issue(form, target);
		} else if (target.dataset.mhmHandoverPrinted) {
			simple({ action: 'mhmrentiva_handover_mark_printed', doc_ids: target.dataset.mhmHandoverPrinted.split(',') }, target);
		} else if (undefined !== target.dataset.mhmHandoverComplete) {
			simple({
				action: 'mhmrentiva_handover_issue',
				type: target.dataset.type,
				fields: '{}',
				request_key: target.dataset.requestKey,
				methods: ['email'],
				set_status: '0'
			}, target);
		}
	});

	document.addEventListener('change', function (event) {
		const root = box();
		if (!root || !root.contains(event.target)) {
			return;
		}
		const form = event.target.closest('[data-mhm-handover-form]');
		if (form) {
			contactless(form);
		}
	});
})();
