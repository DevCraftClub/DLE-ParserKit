(function () {
	'use strict';

	function formToObject(form) {
		var fd = new FormData(form);
		var out = {};
		fd.forEach(function (value, key) {
			if (key === 'active') {
				out[key] = true;
				return;
			}
			if (key.slice(-2) === '[]') {
				var base = key.slice(0, -2);
				if (!Array.isArray(out[base])) {
					out[base] = [];
				}
				out[base].push(value);
				return;
			}
			out[key] = value;
		});
		if (!('active' in out) && form.querySelector('[name="active"]')) {
			out.active = false;
		}
		return out;
	}

	function ajaxPost(method, data) {
		if (!window.DevCraft || !DevCraft.Ajax) {
			return Promise.reject(new Error('DevCraft.Ajax недоступен'));
		}
		return DevCraft.Ajax.post(method, data || {});
	}

	function bindDonorForm() {
		var form = document.querySelector('#parserkit-donor-form');
		if (!form) {
			return;
		}
		form.addEventListener('submit', function (e) {
			e.preventDefault();
			ajaxPost('donor_save', formToObject(form)).then(function (res) {
				if (res && res.data && res.data.id && !form.querySelector('[name="id"]').value) {
					window.location.href = '?mod=parserkit&action=edit_donor&id=' + res.data.id;
				} else if (res && res.data && res.data.redirect) {
					window.location.href = res.data.redirect;
				} else {
					window.location.reload();
				}
			});
		});
		var probeBtn = document.querySelector('#parserkit-donor-probe');
		if (probeBtn) {
			probeBtn.addEventListener('click', function () {
				ajaxPost('donor_probe', { id: probeBtn.getAttribute('data-id') }).then(function () {
					window.location.reload();
				});
			});
		}
	}

	function syncMappingsAndGraph(form) {
		var rows = [];
		document.querySelectorAll('#parserkit-map-table tbody tr').forEach(function (tr) {
			var src = tr.querySelector('[data-map-src]');
			var dst = tr.querySelector('[data-map-dst]');
			if (src && dst && src.value && dst.value) {
				rows.push({ from: src.value, to: dst.value });
			}
		});
		var pk = (form.querySelector('[name="primary_key_path"]') || {}).value || '';
		var graph = {
			nodes: [],
			edges: [],
			primaryKeyPath: pk,
			mappings: rows
		};
		var hidden = document.querySelector('#parserkit-field-graph');
		if (hidden) {
			hidden.value = JSON.stringify(graph);
		}
		var condHidden = document.querySelector('#parserkit-condition-json');
		var condRoot = document.querySelector('#parserkit-conditions');
		if (condHidden && condRoot) {
			var conditions = [];
			condRoot.querySelectorAll('[data-cond-row]').forEach(function (row) {
				conditions.push({
					source: (row.querySelector('[data-cond-source]') || {}).value || 'news',
					name: (row.querySelector('[data-cond-name]') || {}).value || '',
					op: (row.querySelector('[data-cond-op]') || {}).value || '=',
					value: (row.querySelector('[data-cond-value]') || {}).value || ''
				});
			});
			condHidden.value = JSON.stringify(conditions);
		}
	}

	function bindTemplateForm() {
		var form = document.querySelector('#parserkit-template-form');
		if (!form) {
			return;
		}
		var mapRoot = document.querySelector('#parserkit-mappings');
		var tbody = document.querySelector('#parserkit-map-table tbody');
		var schema = [];
		var graph = { mappings: [] };
		try {
			schema = JSON.parse(mapRoot.getAttribute('data-schema') || '[]');
			graph = JSON.parse(mapRoot.getAttribute('data-graph') || '{}');
		} catch (e) {}

		function addMapRow(from, to) {
			var tr = document.createElement('tr');
			var opts = schema.map(function (f) {
				return '<option value="' + f.path + '"' + (f.path === from ? ' selected' : '') + '>' + (f.label || f.path) + '</option>';
			}).join('');
			tr.innerHTML =
				'<td><select data-map-src data-role="select"><option value="">—</option>' + opts + '</select></td>' +
				'<td><input type="text" data-map-dst data-role="input" value="' + (to || '') + '" placeholder="title / short_story / xfields.foo"></td>' +
				'<td><button type="button" class="button small alert" data-map-del>&times;</button></td>';
			tbody.appendChild(tr);
			tr.querySelector('[data-map-del]').addEventListener('click', function () {
				tr.remove();
			});
		}

		(graph.mappings || []).forEach(function (m) {
			addMapRow(m.from || m.source || '', m.to || m.target || '');
		});
		if (!(graph.mappings || []).length) {
			addMapRow('title', 'title');
			addMapRow('description', 'short_story');
		}
		var addBtn = document.querySelector('#parserkit-map-add');
		if (addBtn) {
			addBtn.addEventListener('click', function () {
				addMapRow('', '');
			});
		}

		form.addEventListener('submit', function (e) {
			e.preventDefault();
			syncMappingsAndGraph(form);
			var data = formToObject(form);
			data.field_graph = document.querySelector('#parserkit-field-graph').value;
			data.condition = document.querySelector('#parserkit-condition-json').value;
			ajaxPost('template_save', data).then(function (res) {
				if (res && res.data && res.data.id) {
					window.location.href = '?mod=parserkit&action=edit_template&id=' + res.data.id;
				} else {
					window.location.reload();
				}
			});
		});
	}

	function bindListActions() {
		document.addEventListener('click', function (e) {
			var t = e.target.closest('[data-pk-delete],[data-pk-toggle],[data-pk-copy]');
			if (!t) {
				return;
			}
			e.preventDefault();
			var id = t.getAttribute('data-id');
			if (t.hasAttribute('data-pk-delete')) {
				var kind = t.getAttribute('data-pk-delete');
				if (!window.confirm('Удалить?')) {
					return;
				}
				ajaxPost(kind + '_delete', { id: id }).then(function () {
					window.location.reload();
				});
			}
			if (t.hasAttribute('data-pk-toggle')) {
				ajaxPost(t.getAttribute('data-pk-toggle') + '_toggle', { id: id }).then(function () {
					window.location.reload();
				});
			}
			if (t.hasAttribute('data-pk-copy')) {
				var name = window.prompt('Новое имя копии');
				if (!name) {
					return;
				}
				ajaxPost('template_copy', { id: id, name: name }).then(function () {
					window.location.reload();
				});
			}
		});
	}

	function newsContext() {
		return {
			event: (document.body.getAttribute('data-news-event') || 'addnews'),
			category: (document.querySelector('[name="category[]"]') || document.querySelector('[name="category"]') || {}).value || '',
			xfields: '',
			fields: {
				title: (document.querySelector('#title') || {}).value || '',
				short_story: (document.querySelector('#short_story') || {}).value || '',
				full_story: (document.querySelector('#full_story') || {}).value || ''
			}
		};
	}

	function setFieldValue(name, value) {
		var el = document.querySelector('#' + name) || document.querySelector('[name="' + name + '"]');
		if (!el) {
			return;
		}
		el.value = value;
		if (typeof tinymce !== 'undefined' && tinymce.get(name)) {
			tinymce.get(name).setContent(value);
		}
	}

	function bindNewsFill() {
		var panel = document.querySelector('#parserkit-news-panel');
		if (!panel || !window.DevCraft || !DevCraft.Ajax) {
			return;
		}
		var donorSel = document.querySelector('#parserkit-fill-donor');
		var tplSel = document.querySelector('#parserkit-fill-template');
		var recSel = document.querySelector('#parserkit-fill-record');
		var status = document.querySelector('#parserkit-fill-status');

		ajaxPost('fill_donors', {}).then(function (res) {
			var items = (res && res.data && res.data.items) || [];
			items.forEach(function (it) {
				var o = document.createElement('option');
				o.value = it.id;
				o.textContent = it.name;
				donorSel.appendChild(o);
			});
		});

		donorSel.addEventListener('change', function () {
			tplSel.innerHTML = '<option value="">— Шаблон —</option>';
			recSel.innerHTML = '';
			if (!donorSel.value) {
				return;
			}
			ajaxPost('fill_templates', {
				donor_id: donorSel.value,
				news_context: newsContext()
			}).then(function (res) {
				var data = (res && res.data) || {};
				(data.items || []).forEach(function (it) {
					var o = document.createElement('option');
					o.value = it.id;
					o.textContent = it.name;
					if (data.auto_id && String(data.auto_id) === String(it.id)) {
						o.selected = true;
					}
					tplSel.appendChild(o);
				});
			});
		});

		document.querySelector('#parserkit-fill-list').addEventListener('click', function () {
			if (!donorSel.value || !tplSel.value) {
				status.textContent = 'Выберите донора и шаблон';
				return;
			}
			status.textContent = 'Загрузка…';
			ajaxPost('fill_list', {
				donor_id: donorSel.value,
				template_id: tplSel.value
			}).then(function (res) {
				recSel.innerHTML = '';
				var records = (res && res.data && res.data.records) || [];
				if (!records.length) {
					status.textContent = 'Записей нет';
					return;
				}
				records.forEach(function (r) {
					var o = document.createElement('option');
					o.value = r.key;
					o.textContent = r.title || r.key;
					recSel.appendChild(o);
				});
				status.textContent = records.length + ' записей';
			}).catch(function (err) {
				status.textContent = (err && err.message) || 'Ошибка списка';
			});
		});

		document.querySelector('#parserkit-fill-apply').addEventListener('click', function () {
			if (!donorSel.value || !tplSel.value || !recSel.value) {
				status.textContent = 'Выберите запись';
				return;
			}
			var snapshot = newsContext().fields;
			function apply(confirmOverwrite) {
				return ajaxPost('fill_apply', {
					donor_id: donorSel.value,
					template_id: tplSel.value,
					key: recSel.value,
					form_snapshot: snapshot,
					confirm_overwrite: confirmOverwrite ? 1 : 0
				}).then(function (res) {
					var data = (res && res.data) || {};
					if (data.needs_overwrite_confirm) {
						if (window.confirm('Перезаписать уже заполненные поля?')) {
							return apply(true);
						}
						status.textContent = 'Отменено';
						return;
					}
					var draft = data.draft || {};
					Object.keys(draft).forEach(function (k) {
						setFieldValue(k, draft[k]);
					});
					var warnings = data.warnings || [];
					status.textContent = warnings.length ? ('Готово, предупреждения: ' + warnings.join('; ')) : 'Готово';
				});
			}
			apply(false);
		});
	}

	document.addEventListener('DOMContentLoaded', function () {
		bindDonorForm();
		bindTemplateForm();
		bindListActions();
		bindNewsFill();
	});
})();
