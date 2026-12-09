(function () {
	'use strict';

	var SEARCH_PLACEHOLDER = '{search}';
	var DATA_TYPES = ['string', 'int', 'float', 'bool', 'date', 'datetime', 'list', 'object'];
	var previewTimer = null;

	function formToObject(form) {
		var fd = new FormData(form);
		var out = {};
		fd.forEach(function (value, key) {
			if (key === 'active' || key === 'allow_all_records') {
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
		if (!('allow_all_records' in out) && form.querySelector('[name="allow_all_records"]')) {
			out.allow_all_records = false;
		}
		return out;
	}

	/** Новый донор: скрытое id пустое или «0». */
	function donorFormIsNew(form) {
		var el = form && form.querySelector('[name="id"]');
		var raw = el ? String(el.value || '').trim() : '';
		return raw === '' || raw === '0';
	}

	function ajaxPost(method, data) {
		if (!window.DevCraft || !DevCraft.Ajax) {
			return Promise.reject(new Error('DevCraft.Ajax недоступен'));
		}
		return DevCraft.Ajax.post(method, data || {});
	}

	/** Превью строки без полноэкранной заставки. */
	function ajaxPostSilent(method, data, options) {
		var base = document.body.dataset.ajaxBase || '';
		var url = new URL(base, window.location.origin);
		url.searchParams.set('controller', 'admin');
		url.searchParams.set('method', method);
		if (document.body.dataset.mod) {
			url.searchParams.set('mod', document.body.dataset.mod);
		}
		var hashEl = document.querySelector('input[name="user_hash"]');
		var hash = hashEl ? hashEl.value : (typeof dle_login_hash !== 'undefined' ? dle_login_hash : '');
		var opts = options || {};

		return fetch(url.toString(), {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
			body: new URLSearchParams({
				user_hash: hash,
				data: JSON.stringify(data || {})
			}).toString(),
			signal: opts.signal
		}).then(function (response) {
			return response.text().then(function (text) {
				var parsed = null;
				try {
					parsed = text ? JSON.parse(text) : null;
				} catch (e) {
					throw new Error(response.ok ? 'Ответ сервера не разобран' : ('Ошибка сервера ' + response.status));
				}
				if (!response.ok && (!parsed || parsed.success !== false)) {
					throw new Error('Ошибка сервера ' + response.status);
				}
				parsed = parsed || {};
				if (window.DevCraft && DevCraft.Debug && typeof DevCraft.Debug.consumeAjax === 'function') {
					DevCraft.Debug.consumeAjax(parsed);
				} else if (window.DevCraftDebug && typeof DevCraftDebug.consume === 'function') {
					DevCraftDebug.consume(parsed);
				}
				return parsed;
			});
		}).catch(function (err) {
			if (err && err.name === 'AbortError') {
				throw err;
			}
			var msg = (err && err.message) || 'Ошибка сети';
			if (/failed to fetch|networkerror|load failed/i.test(msg)) {
				msg = 'Сеть оборвалась при запросе превью';
			}
			throw new Error(msg);
		});
	}

	function escapeHtml(s) {
		return String(s)
			.replace(/&/g, '&amp;')
			.replace(/</g, '&lt;')
			.replace(/>/g, '&gt;')
			.replace(/"/g, '&quot;');
	}

	function metroDialogCreate(options) {
		if (window.DevCraft && DevCraft.Metro && typeof DevCraft.Metro.dialogCreate === 'function') {
			return DevCraft.Metro.dialogCreate(options);
		}
		if (window.Metro && Metro.dialog && typeof Metro.dialog.create === 'function') {
			return Metro.dialog.create(options);
		}
		return null;
	}

	function metroWindowCreate(options) {
		if (!window.Metro || !Metro.window || typeof Metro.window.create !== 'function') {
			return null;
		}
		var opts = Object.assign({
			modal: true,
			overlay: true,
			overlayColor: '#000000',
			overlayAlpha: 0.45,
			resizable: false,
			btnMin: false,
			btnMax: false,
			place: 'center',
			shadow: true
		}, options || {});

		// HTMLElement ломает Metro (isFunc → split). Строка HTML — канон из документации.
		if (opts.content && opts.content.nodeType === 1) {
			opts.content = opts.content.outerHTML || opts.content.innerHTML || '';
		}

		if (Metro.actions && Metro.actions.REMOVE != null) {
			opts.closeAction = Metro.actions.REMOVE;
		}

		var before = Array.prototype.slice.call(document.querySelectorAll('[data-role="window"]'));
		var box = Metro.window.create(opts);
		var host = null;
		var hosts = document.querySelectorAll('[data-role="window"]');

		for (var i = 0; i < hosts.length; i++) {
			if (before.indexOf(hosts[i]) === -1) {
				host = hosts[i];
				break;
			}
		}

		var visual = box && box.nodeType === 1 ? box : (box && box[0]) || null;

		return { box: visual, host: host };
	}

	function metroWindowClose(handle) {
		if (!handle) {
			return;
		}

		var host = handle.host || null;
		var box = handle.box || null;

		if (!host && handle.nodeType === 1 && handle.getAttribute && handle.getAttribute('data-role') === 'window') {
			host = handle;
		}

		if (host && window.Metro && Metro.window && typeof Metro.window.isWindow === 'function' && Metro.window.isWindow(host) && typeof Metro.window.close === 'function') {
			Metro.window.close(host);
			return;
		}

		if (box && box.parentNode) {
			box.parentNode.removeChild(box);
		}
		if (host && host.parentNode) {
			host.parentNode.removeChild(host);
		}
		document.querySelectorAll('body > .overlay').forEach(function (el) {
			el.parentNode.removeChild(el);
		});
	}

	function metroWindowElement(handle) {
		if (!handle) {
			return null;
		}
		if (handle.box && handle.box.nodeType === 1) {
			return handle.box;
		}
		if (handle.nodeType === 1) {
			return handle;
		}
		return handle[0] || null;
	}

	function needsSearchPhrase(params) {
		var hit = (params || []).some(function (p) {
			return String(p.value || '').indexOf(SEARCH_PLACEHOLDER) !== -1;
		});
		if (hit) {
			return true;
		}
		var urlEl = document.querySelector('#parserkit-donor-form [name="url"]');
		if (urlEl && String(urlEl.value || '').indexOf(SEARCH_PLACEHOLDER) !== -1) {
			return true;
		}
		var bodyEl = document.querySelector('#parserkit-request-body');
		if (bodyEl && String(bodyEl.value || '').indexOf(SEARCH_PLACEHOLDER) !== -1) {
			return true;
		}
		return collectRequestHeaders().some(function (h) {
			return String(h.value || '').indexOf(SEARCH_PLACEHOLDER) !== -1;
		});
	}

	function fieldLabel(f) {
		var alias = (f && f.alias) ? String(f.alias).trim() : '';
		return alias !== '' ? alias : (f.path || '');
	}

	function twigVarRef(f) {
		var alias = (f && f.alias) ? String(f.alias).trim() : '';
		if (alias !== '') {
			return alias;
		}
		return (f.path || '').split('.').join('.');
	}

	function twigInsertSnippet(f) {
		var ref = twigVarRef(f);
		var type = (f.data_type || 'string').toLowerCase();
		var role = (f.role || 'leaf').toLowerCase();

		if (type === 'list' || (role === 'group' && type === 'list')) {
			return '{% for item in ' + ref + ' %}{{ item }}{% endfor %}';
		}
		if (type === 'date' || type === 'datetime') {
			return '{{ ' + ref + "|formatDate('d.m.Y') }}";
		}
		return '{{ ' + ref + ' }}';
	}

	function insertAtCursor(textarea, text) {
		if (!textarea) {
			return;
		}
		if (textarea._pkAce && textarea._pkAce.session) {
			textarea._pkAce.focus();
			textarea._pkAce.session.insert(textarea._pkAce.getCursorPosition(), text);
			textarea.value = textarea._pkAce.getValue();
			return;
		}
		var start = textarea.selectionStart || 0;
		var end = textarea.selectionEnd || 0;
		var val = textarea.value || '';
		textarea.value = val.slice(0, start) + text + val.slice(end);
		textarea.selectionStart = textarea.selectionEnd = start + text.length;
		textarea.focus();
	}

	function ensureCodeEditor(done) {
		if (typeof code_editor === 'function') {
			done();
			return;
		}
		var root = (typeof dle_root === 'string' && dle_root) ? dle_root : '/';
		function add(src, next) {
			var script = document.createElement('script');
			script.src = src;
			script.onload = next;
			script.onerror = next;
			document.head.appendChild(script);
		}
		add(root + 'public/editor/ace/code_editor.js', function () {
			add(root + 'public/editor/ace/langs/ru.js', done);
		});
	}

	/** Карта шаблона (таблица соответствий). */
	var TemplateModel = {
		schema: [],
		allSchema: [],
		newsFields: [],
		categories: [],
		donorId: 0,
		graph: { primaryKeyPath: '', mappings: [] },
		listeners: [],
		onChange: function (fn) {
			this.listeners.push(fn);
		},
		notify: function () {
			var self = this;
			this.listeners.forEach(function (fn) {
				try {
					fn(self.graph);
				} catch (e) {}
			});
		},
		setMappings: function (mappings) {
			this.graph.mappings = mappings;
			this.notify();
		},
		setPrimaryKey: function (path) {
			this.graph.primaryKeyPath = path || '';
			this.notify();
		},
		serialize: function () {
			return JSON.stringify({
				primaryKeyPath: this.graph.primaryKeyPath || '',
				mappings: (this.graph.mappings || []).map(function (m) {
					return { target: m.target || '', expr: m.expr || '' };
				})
			});
		}
	};

	function leafSchema(schema) {
		return (schema || []).filter(function (f) {
			return (f.role || 'leaf') !== 'group' && f.path && f.present !== false;
		});
	}

	var previewAbort = null;

	function schedulePreview(donorId, expr, previewEl, warnEl, immediate) {
		if (previewTimer) {
			clearTimeout(previewTimer);
			previewTimer = null;
		}
		var run = function () {
			if (!String(expr || '').trim()) {
				if (previewEl) {
					previewEl.textContent = '';
				}
				if (warnEl) {
					warnEl.textContent = '';
					warnEl.style.display = 'none';
				}
				return;
			}
			if (!donorId) {
				if (previewEl) {
					previewEl.textContent = 'Выберите донора.';
				}
				if (warnEl) {
					warnEl.textContent = '';
					warnEl.style.display = 'none';
				}
				return;
			}
			if (previewAbort) {
				try {
					previewAbort.abort();
				} catch (e) {}
			}
			previewAbort = typeof AbortController !== 'undefined' ? new AbortController() : null;
			ajaxPostSilent('template_preview_expr', { donor_id: donorId, expr: expr }, {
				signal: previewAbort ? previewAbort.signal : undefined
			}).then(function (res) {
				var data = (res && res.data) || {};
				var preview = data.preview || '';
				var warning = data.warning || '';
				var demoLine = data.demo ? 'Примерные данные: образца записи нет.' : '';
				var failMsg = '';

				if (res && res.success === false) {
					var err = res.error || res.message || {};
					failMsg = (typeof err === 'string') ? err : (err.message || err.detail || '');
				}

				if (!warning && data.ok === false && !preview && res && res.message) {
					warning = typeof res.message === 'string' ? res.message : (res.message.message || '');
				}
				if (!preview && !warning && failMsg) {
					warning = failMsg;
				}
				if (!preview && !warning && String(expr || '').trim()) {
					warning = 'Пустой результат.';
				}
				if (previewEl) {
					if (!preview) {
						previewEl.textContent = warning || demoLine;
					} else if (demoLine) {
						previewEl.textContent = demoLine + '\n' + preview;
					} else {
						previewEl.textContent = preview;
					}
				}
				if (warnEl) {
					warnEl.textContent = '';
					warnEl.style.display = 'none';
				}
			}).catch(function (err) {
				if (err && err.name === 'AbortError') {
					return;
				}
				var message = (err && err.error && err.error.message) || (err && err.message) || 'Ошибка превью';
				if (previewEl) {
					previewEl.textContent = message;
				}
				if (warnEl) {
					warnEl.textContent = '';
					warnEl.style.display = 'none';
				}
			});
		};
		if (immediate) {
			run();
		} else {
			previewTimer = setTimeout(run, 2000);
		}
	}

	function mountTwigChain(canvas, textarea, onCompiled) {
		var chainApi = window.ParserKitChain;
		if (!canvas || !textarea || !chainApi) {
			return { addFromField: function () {} };
		}

		if (typeof chainApi.setCategoryIds === 'function') {
			chainApi.setCategoryIds((TemplateModel.categories || []).map(function (cat) {
				return String(cat.id);
			}));
		}

		var chain = chainApi.parseTwigToChain(chainApi.compactTwig(textarea.value || ''));
		var note = canvas.querySelector('.pk-chain-note');
		var nodesHost = canvas.querySelector('.pk-chain-nodes');
		var svg = canvas.querySelector('.pk-chain-svg');
		var menu = canvas.querySelector('.pk-chain-menu');
		var pending = null;
		var writing = false;

		function setNote(text) {
			if (note) {
				note.textContent = text || '';
			}
		}

		function showForeignNote() {
			if ((textarea.value || '').trim() && chain.nodes.length === 0) {
				setNote('Этот текст конструктор не разобрал. Строка сохранена, холст пуст.');
				return;
			}
			setNote('');
		}

		function compile() {
			if (chain.nodes.length === 0 && String(textarea.value || '').trim() !== '') {
				showForeignNote();
				return;
			}
			writing = true;
			textarea.value = chainApi.prettifyTwig(chainApi.compileChainToTwig(chain));
			writing = false;
			if (textarea._pkAce && typeof textarea._pkAce.setValue === 'function') {
				textarea._pkAce.setValue(textarea.value, -1);
			}
			if (onCompiled) {
				onCompiled(textarea.value);
			}
		}

		function defaultProps(type) {
			if (type === 'if') {
				return { value: '', compare: '', branches: [] };
			}
			if (type === 'for') {
				return { list: '', item: 'item', enumerate: '', start: '1' };
			}
			if (type === 'while') {
				return { cond: '', max: '50' };
			}
			if (type === 'break') {
				return {};
			}
			if (type === 'set') {
				return { name: 'name', expr: '' };
			}
			if (type === 'text') {
				return { text: '' };
			}
			if (type === 'date') {
				return { ref: '', format: 'd.m.Y' };
			}
			if (type === 'split') {
				return { value: '', by: ',', as: '', start: '0', end: '' };
			}
			if (type === 'category') {
				return { id: '' };
			}
			return { ref: '' };
		}

		function chainTypeOptions(selected) {
			var types = [
				['if', 'Если'],
				['for', 'Цикл'],
				['while', 'Пока'],
				['break', 'Прервать'],
				['set', 'Переменная'],
				['split', 'Разделить'],
				['text', 'Текст'],
				['field', 'Поле'],
				['date', 'Дата'],
				['category', 'Категория']
			];
			var html = '<select class="pk-node-type" data-node-type>';

			types.forEach(function (pair) {
				html += '<option value="' + pair[0] + '"' + (pair[0] === selected ? ' selected' : '') + '>' + pair[1] + '</option>';
			});

			return html + '</select>';
		}

		function categorySelectHtml(current) {
			var options = '<option value="">—</option>';

			(TemplateModel.categories || []).forEach(function (cat) {
				var id = String(cat.id);
				var selected = id === String(current || '') ? ' selected' : '';
				options += '<option value="' + escapeHtml(id) + '"' + selected + '>' + escapeHtml(cat.name || id) + '</option>';
			});

			return '<select data-prop="id">' + options + '</select>';
		}

		function schemaFields() {
			return TemplateModel.allSchema || [];
		}

		function suggestHtml(node, prop) {
			var id = 'pk-dl-' + node.id + '-' + prop;
			var options = '';

			schemaFields().forEach(function (field) {
				var ref = twigVarRef(field);
				if (!ref) {
					return;
				}
				options += '<option value="' + escapeHtml(ref) + '">' + escapeHtml(fieldLabel(field)) + '</option>';
			});

			return {
				id: id,
				list: '<datalist id="' + id + '">' + options + '</datalist>'
			};
		}

		function listSelectHtml(current) {
			var options = '<option value="">—</option>';

			schemaFields().forEach(function (field) {
				if (String(field.data_type || '').toLowerCase() !== 'list') {
					return;
				}
				var ref = twigVarRef(field);
				if (!ref) {
					return;
				}
				var selected = ref === current ? ' selected' : '';
				options += '<option value="' + escapeHtml(ref) + '"' + selected + '>' + escapeHtml(fieldLabel(field)) + '</option>';
			});

			return '<select data-prop="list">' + options + '</select>';
		}

		function namedInput(node, prop, value) {
			var hint = suggestHtml(node, prop);
			return '<input data-prop="' + prop + '" list="' + hint.id + '" value="' + escapeHtml(value || '') + '">' + hint.list;
		}

		function nodeMarkup(node) {
			var props = node.props || {};
			var head = '<div class="pk-node-in"></div><div class="pk-node-head"><span>';
			var body = '';
			var ports = '';

			if (node.type === 'if') {
				head += 'Если';
				var branches = props.branches || [];
				body = '<label>Значение</label>' + namedInput(node, 'value', props.value) +
					'<label>Сравнение</label><input data-prop="compare" value="' + escapeHtml(props.compare || '') + '">';
				branches.forEach(function (branch, index) {
					body += '<label>Иначе если</label>' +
						'<input data-prop="value" data-branch="' + index + '" value="' + escapeHtml((branch && branch.value) || '') + '">' +
						'<label>Сравнение</label>' +
						'<input data-prop="compare" data-branch="' + index + '" value="' + escapeHtml((branch && branch.compare) || '') + '">';
				});
				body += '<button type="button" class="button small" data-add-elseif>Добавить иначе если</button>';
				ports = '<div class="pk-ports"><button type="button" class="button small pk-port" data-port="yes">Да</button>';
				branches.forEach(function (_branch, index) {
					ports += '<button type="button" class="button small pk-port" data-port="elseif' + index + '">Иначе если</button>';
				});
				ports += '<button type="button" class="button small pk-port" data-port="no">Нет</button></div>';
			} else if (node.type === 'for') {
				head += 'Цикл';
				body = '<label>Список</label>' + listSelectHtml(props.list || '') +
					'<label><input type="checkbox" data-prop="enumerate" value="1"' + (String(props.enumerate) === '1' ? ' checked' : '') + '> Нумерация</label>' +
					(String(props.enumerate) === '1'
						? '<label>Первый номер</label><input data-prop="start" value="' + escapeHtml(props.start || '1') + '">'
						: '') +
					'<label>Элемент</label><input data-prop="item" value="' + escapeHtml(props.item || 'item') + '">' +
					'<div class="text-small fg-gray">В теле есть first и last. Прервать можно блоком «Прервать».</div>';
				ports = '<div class="pk-ports"><button type="button" class="button small pk-port" data-port="body">Тело</button></div>';
			} else if (node.type === 'while') {
				head += 'Пока';
				body = '<label>Условие</label><input data-prop="cond" value="' + escapeHtml(props.cond || '') + '">' +
					'<label>Макс. шагов</label><input data-prop="max" value="' + escapeHtml(props.max || '50') + '">' +
					'<div class="text-small fg-gray">В теле есть first и last. Прервать можно блоком «Прервать».</div>';
				ports = '<div class="pk-ports"><button type="button" class="button small pk-port" data-port="body">Тело</button></div>';
			} else if (node.type === 'break') {
				head += 'Прервать';
			} else if (node.type === 'set') {
				head += 'Переменная';
				body = '<label>Имя</label><input data-prop="name" value="' + escapeHtml(props.name || 'name') + '">' +
					'<label>Значение</label>' + namedInput(node, 'expr', props.expr);
			} else if (node.type === 'text') {
				head += 'Текст';
				body = '<textarea data-prop="text" rows="3">' + escapeHtml(props.text || '') + '</textarea>';
			} else if (node.type === 'date') {
				head += 'Дата';
				body = '<label>Поле</label>' + namedInput(node, 'ref', props.ref) +
					'<label>Формат</label><input data-prop="format" value="' + escapeHtml(props.format || 'd.m.Y') + '">';
			} else if (node.type === 'split') {
				head += 'Разделить';
				var asType = String(props.as || '');
				var placeholder = '';
				if (asType === 'image') {
					placeholder = '<div class="pk-split-placeholder"><span class="mif-file-picture"></span> изображение</div>';
				} else if (asType === 'file') {
					placeholder = '<div class="pk-split-placeholder"><span class="mif-attach-file"></span> файл</div>';
				}
				body = '<label>Значение</label>' + namedInput(node, 'value', props.value) +
					'<label>Разделитель</label><input data-prop="by" value="' + escapeHtml(props.by != null ? props.by : ',') + '">' +
					'<label>Тип</label><select data-prop="as">' +
					'<option value=""' + (asType === '' ? ' selected' : '') + '>из поля</option>' +
					'<option value="text"' + (asType === 'text' ? ' selected' : '') + '>text</option>' +
					'<option value="date"' + (asType === 'date' ? ' selected' : '') + '>date</option>' +
					'<option value="image"' + (asType === 'image' ? ' selected' : '') + '>image</option>' +
					'<option value="file"' + (asType === 'file' ? ' selected' : '') + '>file</option>' +
					'</select>' +
					'<label>С</label><input data-prop="start" value="' + escapeHtml(props.start != null ? props.start : '0') + '">' +
					'<label>По</label><input data-prop="end" value="' + escapeHtml(props.end || '') + '">' +
					placeholder;
			} else if (node.type === 'category') {
				head += 'Категория';
				body = '<label>Категория</label>' + categorySelectHtml(props.id);
			} else {
				head += 'Поле';
				body = '<label>Поле</label>' + namedInput(node, 'ref', props.ref);
			}

			head += '</span>' + chainTypeOptions(node.type) + '<button type="button" class="pk-node-del" title="Убрать">×</button></div>';
			return head + body + ports + '<button type="button" class="pk-node-out" data-port="next" title="Дальше"></button>';
		}

		function reaches(fromId, targetId) {
			var seen = {};
			var stack = [fromId];

			while (stack.length) {
				var id = stack.pop();
				if (id === targetId) {
					return true;
				}
				if (seen[id]) {
					continue;
				}
				seen[id] = true;
				chain.edges.forEach(function (edge) {
					if (edge.from === id) {
						stack.push(edge.to);
					}
				});
			}

			return false;
		}

		function center(nodeId, port) {
			var nodeEl = nodesHost.querySelector('[data-id="' + nodeId + '"]');
			var model = chain.nodes.filter(function (item) { return item.id === nodeId; })[0];
			if (!nodeEl || !model) {
				return null;
			}
			var portEl = port ? nodeEl.querySelector('[data-port="' + port + '"]') : nodeEl.querySelector('.pk-node-in');
			if (!portEl) {
				portEl = nodeEl;
			}
			var nodeRect = nodeEl.getBoundingClientRect();
			var pRect = portEl.getBoundingClientRect();
			return {
				x: model.x + (pRect.left - nodeRect.left) + pRect.width / 2,
				y: model.y + (pRect.top - nodeRect.top) + pRect.height / 2
			};
		}

		function nodeById(id) {
			return chain.nodes.filter(function (item) { return item.id === id; })[0];
		}

		var dotPoints = {};

		function pinDot(dot, node, point) {
			dot.style.setProperty('transition', 'none', 'important');
			dot.style.setProperty('left', (point.x - node.x) + 'px', 'important');
			dot.style.setProperty('top', (point.y - node.y) + 'px', 'important');
			dot.style.setProperty('right', 'auto', 'important');
			dot.style.setProperty('bottom', 'auto', 'important');
		}

		function placeDots() {
			dotPoints = {};
			if (!chainApi || !chainApi.linkAnchors || !chainApi.borderToward) {
				return;
			}

			var boxes = {};

			chain.nodes.forEach(function (node) {
				var el = nodesHost.querySelector('[data-id="' + node.id + '"]');
				if (!el) {
					return;
				}
				boxes[node.id] = { x: node.x, y: node.y, w: el.offsetWidth, h: el.offsetHeight, el: el };
				var inn = el.querySelector('.pk-node-in');
				var out = el.querySelector('.pk-node-out');
				if (inn) {
					pinDot(inn, node, { x: node.x, y: node.y + el.offsetHeight / 2 });
				}
				if (out) {
					pinDot(out, node, { x: node.x + el.offsetWidth, y: node.y + el.offsetHeight / 2 });
				}
			});

			chain.edges.forEach(function (edge) {
				var fromNode = nodeById(edge.from);
				var toNode = nodeById(edge.to);
				var fromBox = boxes[edge.from];
				var toBox = boxes[edge.to];
				if (!fromNode || !toNode || !fromBox || !toBox) {
					return;
				}
				if (edge.fromPort === 'next') {
					var ends = chainApi.linkAnchors(fromBox, toBox);
					var out = fromBox.el.querySelector('.pk-node-out');
					var inn = toBox.el.querySelector('.pk-node-in');
					if (out) {
						pinDot(out, fromNode, ends.a);
					}
					if (inn) {
						pinDot(inn, toNode, ends.b);
					}
					dotPoints[edge.from + '|' + edge.fromPort] = ends.a;
					dotPoints[edge.to + '|in'] = ends.b;
					return;
				}
				var from = center(edge.from, edge.fromPort);
				var inn = toBox.el.querySelector('.pk-node-in');
				if (from && inn) {
					var hit = chainApi.borderToward(toBox, from);
					pinDot(inn, toNode, hit);
					dotPoints[edge.from + '|' + edge.fromPort] = from;
					dotPoints[edge.to + '|in'] = hit;
				}
			});
		}

		function drawWires() {
			if (!svg) {
				return;
			}
			placeDots();
			var lines = '';

			chain.edges.forEach(function (edge) {
				var from = dotPoints[edge.from + '|' + edge.fromPort] || center(edge.from, edge.fromPort);
				var to = dotPoints[edge.to + '|in'] || center(edge.to, null);
				if (!from || !to) {
					return;
				}
				var color = edge.fromPort === 'yes' ? '#1b7f3a' : (edge.fromPort === 'no' ? '#b42318' : (edge.fromPort === 'next' ? '#3a3a3a' : '#1a56c4'));
				var dx = to.x - from.x;
				var dy = to.y - from.y;
				var horiz = Math.abs(dx) >= Math.abs(dy);
				var bend = 48;
				var c1x = from.x + (horiz ? (dx >= 0 ? bend : -bend) : 0);
				var c1y = from.y + (horiz ? 0 : (dy >= 0 ? bend : -bend));
				var c2x = to.x + (horiz ? (dx >= 0 ? -bend : bend) : 0);
				var c2y = to.y + (horiz ? 0 : (dy >= 0 ? -bend : bend));
				lines += '<path style="stroke:' + color + '" d="M' + from.x + ' ' + from.y + ' C ' + c1x + ' ' + c1y + ', ' + c2x + ' ' + c2y + ', ' + to.x + ' ' + to.y + '"></path>';
			});

			svg.innerHTML = lines;
			svg.style.width = Math.max(canvas.scrollWidth, canvas.clientWidth) + 'px';
			svg.style.height = Math.max(canvas.scrollHeight, canvas.clientHeight) + 'px';
		}

		function bindNode(el, node) {
			var head = el.querySelector('.pk-node-head');
			if (head) {
				head.addEventListener('mousedown', function (ev) {
					if (ev.target.closest('button, input, textarea, select')) {
						return;
					}
					var startX = ev.clientX;
					var startY = ev.clientY;
					var originX = node.x;
					var originY = node.y;

					function move(e) {
						node.x = Math.max(8, originX + e.clientX - startX);
						node.y = Math.max(36, originY + e.clientY - startY);
						el.style.left = node.x + 'px';
						el.style.top = node.y + 'px';
						drawWires();
					}

					function up() {
						document.removeEventListener('mousemove', move);
						document.removeEventListener('mouseup', up);
					}

					document.addEventListener('mousemove', move);
					document.addEventListener('mouseup', up);
				});
			}

			el.querySelectorAll('[data-prop]').forEach(function (input) {
				function writeProp() {
					var key = input.getAttribute('data-prop');
					var branch = input.getAttribute('data-branch');
					if (branch !== null && branch !== '') {
						var index = parseInt(branch, 10);
						if (!node.props.branches) {
							node.props.branches = [];
						}
						if (!node.props.branches[index]) {
							node.props.branches[index] = { value: '', compare: '' };
						}
						node.props.branches[index][key] = input.value;
						compile();
						return;
					}
					if (input.type === 'checkbox') {
						node.props[key] = input.checked ? '1' : '';
						render();
						compile();
						return;
					}
					node.props[key] = input.value;
					compile();
				}
				input.addEventListener('input', writeProp);
				input.addEventListener('change', writeProp);
			});

			var typeSel = el.querySelector('[data-node-type]');
			if (typeSel) {
				typeSel.addEventListener('change', function (ev) {
					ev.stopPropagation();
					changeNodeType(node, typeSel.value);
				});
			}

			var addElseif = el.querySelector('[data-add-elseif]');
			if (addElseif) {
				addElseif.addEventListener('click', function (ev) {
					ev.preventDefault();
					ev.stopPropagation();
					if (!node.props.branches) {
						node.props.branches = [];
					}
					node.props.branches.push({ value: '', compare: '' });
					render();
					compile();
				});
			}

			var del = el.querySelector('.pk-node-del');
			if (del) {
				del.addEventListener('click', function (ev) {
					ev.stopPropagation();
					var prev = chain.edges.filter(function (edge) {
						return edge.to === node.id;
					})[0];
					var nxt = chain.edges.filter(function (edge) {
						return edge.from === node.id && edge.fromPort === 'next';
					})[0];
					chain.nodes = chain.nodes.filter(function (item) {
						return item.id !== node.id;
					});
					chain.edges = chain.edges.filter(function (edge) {
						return edge.from !== node.id && edge.to !== node.id;
					});
					if (prev && nxt) {
						chain.edges.push({ from: prev.from, fromPort: prev.fromPort, to: nxt.to });
					}
					render();
					compile();
				});
			}

			el.querySelectorAll('.pk-port, .pk-node-out').forEach(function (btn) {
				btn.addEventListener('click', function (ev) {
					ev.stopPropagation();
					pending = { from: node.id, port: btn.getAttribute('data-port') };
					setNote('Выберите блок, куда вести «' + btn.textContent + '».');
					nodesHost.querySelectorAll('.pk-node').forEach(function (box) {
						box.classList.remove('pk-pending');
					});
					el.classList.add('pk-pending');
				});
			});

			el.addEventListener('click', function (ev) {
				if (!pending || pending.from === node.id) {
					return;
				}
				if (ev.target.closest('.pk-port, .pk-node-del, input, textarea, button, select')) {
					return;
				}
				if (reaches(node.id, pending.from)) {
					setNote('Так получится петля.');
					return;
				}
				chain.edges = chain.edges.filter(function (edge) {
					return edge.to !== node.id;
				});
				chain.edges.push({ from: pending.from, fromPort: pending.port, to: node.id });
				pending = null;
				setNote('');
				render();
				compile();
			});
		}

		function render() {
			nodesHost.innerHTML = '';
			chain.nodes.forEach(function (node) {
				var el = document.createElement('div');
				el.className = 'pk-node pk-node-' + node.type;
				el.style.left = node.x + 'px';
				el.style.top = node.y + 'px';
				el.setAttribute('data-id', node.id);
				el.innerHTML = nodeMarkup(node);
				nodesHost.appendChild(el);
				bindNode(el, node);
			});
			drawWires();
		}

		function portUsed(nodeId, port) {
			return chain.edges.some(function (edge) {
				return edge.from === nodeId && edge.fromPort === port;
			});
		}

		function firstFreePort(node) {
			if (node.type === 'if') {
				return portUsed(node.id, 'yes') ? null : 'yes';
			}
			if (node.type === 'for' || node.type === 'while') {
				return portUsed(node.id, 'body') ? null : 'body';
			}
			return null;
		}

		function pickAttach() {
			if (pending) {
				return pending;
			}
			if (!chain.nodes.length) {
				return null;
			}
			var last = chain.nodes[chain.nodes.length - 1];
			var branch = firstFreePort(last);
			if (branch) {
				return { from: last.id, port: branch };
			}
			if (!portUsed(last.id, 'next')) {
				return { from: last.id, port: 'next' };
			}
			return null;
		}

		function snapNode(node) {
			var edge = chain.edges.filter(function (item) { return item.to === node.id; })[0];
			if (!edge) {
				return;
			}
			if (edge.fromPort === 'next') {
				var fromNode = chain.nodes.filter(function (item) { return item.id === edge.from; })[0];
				if (fromNode) {
					node.x = fromNode.x + 236;
					node.y = fromNode.y;
				}
				var nextEl = nodesHost.querySelector('[data-id="' + node.id + '"]');
				if (nextEl) {
					nextEl.style.left = node.x + 'px';
					nextEl.style.top = node.y + 'px';
				}
				drawWires();
				return;
			}
			var from = center(edge.from, edge.fromPort);
			var to = center(node.id, null);
			if (!from || !to) {
				return;
			}
			node.x = Math.max(8, node.x + from.x - to.x);
			node.y = Math.max(36, node.y + from.y - to.y);
			var el = nodesHost.querySelector('[data-id="' + node.id + '"]');
			if (el) {
				el.style.left = node.x + 'px';
				el.style.top = node.y + 'px';
			}
			drawWires();
		}

		function changeNodeType(node, type) {
			if (!type || node.type === type) {
				return;
			}

			var old = node.props || {};
			var next = defaultProps(type);

			Object.keys(next).forEach(function (key) {
				if (old[key] != null && String(old[key]) !== '') {
					next[key] = old[key];
				}
			});

			if (next.ref != null && !next.ref && old.ref) {
				next.ref = old.ref;
			}
			if (type === 'category' && !next.id && /^\d+$/.test(String(old.ref || old.id || ''))) {
				next.id = String(old.ref || old.id);
			}
			if ((type === 'field' || type === 'date') && !next.ref && old.id) {
				next.ref = String(old.id);
			}
			if (type === 'text' && !next.text && (old.ref || old.id)) {
				next.text = String(old.ref || old.id);
			}

			node.type = type;
			node.props = next;

			var allowed = { next: true };
			if (type === 'if') {
				allowed.yes = true;
				allowed.no = true;
			}
			if (type === 'for' || type === 'while') {
				allowed.body = true;
			}

			chain.edges = chain.edges.filter(function (edge) {
				return edge.from !== node.id || allowed[edge.fromPort];
			});
			render();
			compile();
		}

		function addNode(type, props) {
			var id = 'n' + Date.now() + Math.floor(Math.random() * 1000);
			var target = pickAttach();
			var node = {
				id: id,
				type: type,
				x: 48 + (chain.nodes.length % 3) * 28,
				y: 56 + (chain.nodes.length % 4) * 22,
				props: props || defaultProps(type)
			};

			if (target && (target.from === id || reaches(id, target.from))) {
				setNote('Так получится петля.');
				target = null;
			}

			chain.nodes.push(node);

			if (target) {
				chain.edges = chain.edges.filter(function (edge) {
					return edge.to !== id;
				});
				chain.edges.push({ from: target.from, fromPort: target.port, to: id });
				pending = null;
				setNote('');
			}

			render();
			snapNode(node);
			compile();
		}

		function reparse() {
			chain = chainApi.parseTwigToChain(chainApi.compactTwig(textarea.value || ''));
			pending = null;
			showForeignNote();
			render();
		}

		var addBtn = canvas.querySelector('.pk-chain-add');
		if (addBtn && menu) {
			addBtn.addEventListener('click', function (ev) {
				ev.stopPropagation();
				menu.hidden = !menu.hidden;
			});
			menu.addEventListener('click', function (ev) {
				var btn = ev.target.closest('[data-chain-type]');
				if (!btn) {
					return;
				}
				menu.hidden = true;
				addNode(btn.getAttribute('data-chain-type'), defaultProps(btn.getAttribute('data-chain-type')));
			});
		}

		var syncBtn = canvas.querySelector('.pk-chain-sync');
		if (syncBtn) {
			syncBtn.addEventListener('click', function () {
				reparse();
			});
		}

		var expandBtn = canvas.parentElement ? canvas.parentElement.querySelector('.pk-chain-expand') : null;
		if (expandBtn) {
			expandBtn.addEventListener('click', function () {
				var shell = canvas.closest('.pk-schema-window');
				var opened = shell && shell.classList.toggle('pk-chain-full');
				expandBtn.textContent = opened ? '⤡' : '⤢';
				expandBtn.title = opened ? 'Свернуть' : 'На всё окно';
				drawWires();
			});
		}

		showForeignNote();
		render();

		return {
			isWriting: function () {
				return writing;
			},
			reparse: reparse,
			addFromField: function (field) {
				var ref = twigVarRef(field);
				var type = (field.data_type || 'string').toLowerCase();

				if (type === 'list') {
					addNode('for', { list: ref, item: 'item' });
					return;
				}
				if (type === 'date' || type === 'datetime') {
					addNode('date', { ref: ref, format: 'd.m.Y' });
					return;
				}
				addNode('field', { ref: ref });
			}
		};
	}

	function foldContentBreaks(src) {
		var lines = String(src || '').split(/\r\n|\r|\n/);

		if (lines.length < 2) {
			return String(src || '');
		}

		var out = lines[0];
		var n;

		for (n = 1; n < lines.length; n++) {
			var prev = lines[n - 1];
			var cur = lines[n];
			var keep = /%}\s*$|\}\}\s*$/.test(prev) || /^\s*(\{%|\{\{)/.test(cur);
			out += (keep ? '\n' : '{br}') + cur;
		}

		return out;
	}

	function openSchemaWindow(tr, targetName, queryOnly) {
		var exprInput = tr.querySelector('[data-map-expr]');
		var donorId = TemplateModel.donorId || 0;
		var contentHtml =
			'<div class="pk-schema-window">' +
			'<div class="pk-chain-frame">' +
			'<div id="parserkit-twig-chain" class="pk-chain">' +
			'<div class="pk-chain-tools">' +
			'<button type="button" class="button pk-chain-add" title="Добавить блок">+</button>' +
			'<div class="pk-chain-menu" hidden>' +
			'<button type="button" class="button small" data-chain-type="if">Если</button>' +
			'<button type="button" class="button small" data-chain-type="for">Цикл</button>' +
			'<button type="button" class="button small" data-chain-type="while">Пока</button>' +
			'<button type="button" class="button small" data-chain-type="break">Прервать</button>' +
			'<button type="button" class="button small" data-chain-type="set">Переменная</button>' +
			'<button type="button" class="button small" data-chain-type="split">Разделить</button>' +
			'<button type="button" class="button small" data-chain-type="text">Текст</button>' +
			'<button type="button" class="button small" data-chain-type="field">Поле</button>' +
			'<button type="button" class="button small" data-chain-type="date">Дата</button>' +
			'<button type="button" class="button small" data-chain-type="category">Категория</button>' +
			'</div>' +
			'</div>' +
			'<button type="button" class="button small pk-chain-sync">Из текста</button>' +
			'<span class="pk-chain-note"></span>' +
			'<svg class="pk-chain-svg"></svg>' +
			'<div class="pk-chain-nodes"></div>' +
			'</div>' +
			'<button type="button" class="button small pk-chain-expand" title="На всё окно">⤢</button>' +
			'</div>' +
			'<div class="grid">' +
			'<div class="row">' +
			'<div class="cell-md-5" style="max-height:280px;overflow:auto;border:1px solid #ddd;padding:8px">' +
			'<div class="text-small fg-gray mb-2">Схема донора (клик — вставить в текст)</div>' +
			'<div id="parserkit-schema-tree-host"></div>' +
			'</div>' +
			'<div class="cell-md-7">' +
			'<label>Выражение Twig</label>' +
			'<textarea id="parserkit-schema-expr" rows="12" class="w-100 html_editor" style="tab-size:2"></textarea>' +
			'<div class="text-small fg-gray mt-2">Превью</div>' +
			'<div id="parserkit-schema-preview" class="border bd-gray p-2 mt-1" style="min-height:48px;white-space:pre-wrap"></div>' +
			'<div id="parserkit-schema-warn" class="remark warning mt-2 mb-0" style="display:none"></div>' +
			'<div class="mt-3 d-flex flex-justify-end">' +
			'<button type="button" class="button mr-2" id="parserkit-schema-cancel">Отмена</button>' +
			'<button type="button" class="button primary" id="parserkit-schema-apply">Применить</button>' +
			'</div>' +
			'</div>' +
			'</div>' +
			'</div>' +
			'</div>';

		var handle = metroWindowCreate({
			title: 'Схема поля: ' + (targetName || '—'),
			width: 980,
			height: 740,
			content: contentHtml
		});

		if (!handle || !handle.box) {
			alert('Metro Window недоступен');
			return;
		}

		var root = metroWindowElement(handle);
		if (!root) {
			return;
		}

		var treeHost = root.querySelector('#parserkit-schema-tree-host');
		var ta = root.querySelector('#parserkit-schema-expr');
		var previewEl = root.querySelector('#parserkit-schema-preview');
		var warnEl = root.querySelector('#parserkit-schema-warn');
		var cancelBtn = root.querySelector('#parserkit-schema-cancel');
		var applyBtn = root.querySelector('#parserkit-schema-apply');
		var canvas = root.querySelector('#parserkit-twig-chain');

		if (!ta) {
			return;
		}

		var chainApi = window.ParserKitChain || {
			prettifyTwig: function (expr) { return expr || ''; },
			compactTwig: function (expr) { return expr || ''; }
		};

		ta.value = chainApi.prettifyTwig(exprInput ? exprInput.value : '');

		var caret = { start: ta.value.length, end: ta.value.length };
		function rememberCaret() {
			caret.start = ta.selectionStart || 0;
			caret.end = ta.selectionEnd || 0;
		}
		ta.addEventListener('keyup', rememberCaret);
		ta.addEventListener('mouseup', rememberCaret);
		ta.addEventListener('select', rememberCaret);
		ta.addEventListener('blur', rememberCaret);

		var parseTimer = null;
		var chainUi = mountTwigChain(canvas, ta, function () {
			if (ta._pkAce && ta._pkAce.getValue() !== ta.value) {
				ta._pkAce.setValue(ta.value, -1);
			}
			schedulePreview(donorId, chainApi.compactTwig(ta.value), previewEl, warnEl, false);
		});

		ensureCodeEditor(function () {
			var $lib = window.jQuery || window.$;
			if (typeof code_editor !== 'function' || !$lib || ta._pkAce) {
				return;
			}
			var editor = code_editor($lib(ta), {
				showGutter: false,
				useWorker: false,
				beautify: false,
				liveupdate: true,
				wrap: true,
				mode: 'ace/mode/html'
			});
			if (!editor || !editor.session) {
				return;
			}
			ta._pkAce = editor;
			editor.session.on('change', function () {
				if (chainUi && chainUi.isWriting()) {
					return;
				}
				var next = editor.getValue();
				if (ta.value === next) {
					return;
				}
				ta.value = next;
				ta.dispatchEvent(new Event('input', { bubbles: true }));
				schedulePreview(donorId, chainApi.compactTwig(ta.value), previewEl, warnEl, false);
			});
		});

	if (treeHost) {
		var allFields = TemplateModel.allSchema || [];
		var prefixes = [];
		(allFields || []).forEach(function (f) {
			var p = String((f && f.path) || '');
			var dot = p.indexOf('.');
			var prefix = dot > 0 ? p.slice(0, dot) : '';
			if (prefix && prefixes.indexOf(prefix) === -1) {
				prefixes.push(prefix);
			}
		});
		if (queryOnly) {
			var hasQuery = prefixes.indexOf('query') !== -1;
			if (hasQuery) {
				prefixes = ['query'];
			}
		}
		if (prefixes.length === 0) {
			prefixes = [''];
		}

		var activePrefix = prefixes[0];

		function renderSchemaCards(prefix) {
			var fields = (allFields || []).filter(function (f) {
				var p = String((f && f.path) || '');
				var dot = p.indexOf('.');
				var fp = dot > 0 ? p.slice(0, dot) : '';
				return prefix === '' || fp === prefix;
			});
			fields.sort(function (a, b) {
				return String(a.path || '').localeCompare(String(b.path || ''));
			});
			var html = '<div class="grid">';
			fields.forEach(function (f) {
				if (!f || !f.path) {
					return;
				}
				var role = (f.role || 'leaf').toLowerCase();
				if (role === 'group') {
					return;
				}
				var alias = (f.alias || '').trim();
				var title = alias !== '' ? alias : (f.path || '');
				var sample = (f.example || '').toString();
				var primary = alias !== '' ? alias : (f.path || '');
				var secondary = (f.data_type || 'string') + ' · ' + role;
				html += '<div class="info-box2" style="cursor:pointer" data-schema-card="' + escapeHtml(f.path) + '">';
				html += '<div class="title">' + escapeHtml(title) + '</div>';
				html += '<div class="value mono">';
				html += '<span class="primary-value">' + escapeHtml(primary) + '</span>';
				html += '<span class="secondary-value">' + escapeHtml(secondary) + '</span>';
				if (sample !== '') {
					html += '<span class="secondary-value">пример: ' + escapeHtml(sample) + '</span>';
				}
				html += '</div></div>';
			});
			html += '</div>';
			return html;
		}

		function renderPrefixTabs() {
			if (prefixes.length <= 1 && prefixes[0] === '') {
				return '';
			}
			var html = '<ul class="tabs" data-role="tabs" id="parserkit-schema-prefix-tabs">';
			prefixes.forEach(function (p, i) {
				var label = p === '' ? '—' : p;
				html += '<li' + (i === 0 ? ' class="active"' : '') + '><a href="#" data-prefix="' + escapeHtml(p) + '">' + escapeHtml(label) + '</a></li>';
			});
			html += '</ul>';
			return html;
		}

		treeHost.innerHTML = renderPrefixTabs() + '<div id="parserkit-schema-cards">' + renderSchemaCards(activePrefix) + '</div>';

		var tabs = treeHost.querySelector('#parserkit-schema-prefix-tabs');
		var cardsHost = treeHost.querySelector('#parserkit-schema-cards');
		if (tabs) {
			tabs.addEventListener('click', function (e) {
				var a = e.target.closest('a[data-prefix]');
				if (!a) {
					return;
				}
				e.preventDefault();
				activePrefix = a.getAttribute('data-prefix');
				Array.prototype.forEach.call(tabs.querySelectorAll('li'), function (li) {
					li.classList.remove('active');
				});
				a.parentElement.classList.add('active');
				if (cardsHost) {
					cardsHost.innerHTML = renderSchemaCards(activePrefix);
				}
			});
		}

		treeHost.addEventListener('click', function (e) {
			var card = e.target.closest('[data-schema-card]');
			if (!card) {
				return;
			}
			e.preventDefault();
			var path = card.getAttribute('data-schema-card');
			var field = (TemplateModel.allSchema || []).find(function (f) {
				return f.path === path;
			});
			if (!field) {
				return;
			}
			if (ta._pkAce) {
				insertAtCursor(ta, twigInsertSnippet(field));
			} else {
				ta.focus();
				if (ta.setSelectionRange) {
					ta.setSelectionRange(caret.start, caret.end);
				}
				insertAtCursor(ta, twigInsertSnippet(field));
				rememberCaret();
			}
			if (chainUi) {
				chainUi.reparse();
			}
			schedulePreview(donorId, chainApi.compactTwig(ta.value), previewEl, warnEl, false);
		});
	}

		ta.addEventListener('input', function () {
			if (chainUi && chainUi.isWriting()) {
				return;
			}
			var folded = foldContentBreaks(ta.value);
			if (folded !== ta.value) {
				var caret = ta.selectionStart || 0;
				var head = foldContentBreaks(ta.value.slice(0, caret));
				ta.value = folded;
				if (ta.setSelectionRange) {
					ta.setSelectionRange(head.length, head.length);
				}
			}
			schedulePreview(donorId, chainApi.compactTwig(ta.value), previewEl, warnEl, false);
			if (parseTimer) {
				clearTimeout(parseTimer);
			}
			parseTimer = setTimeout(function () {
				if (chainUi) {
					chainUi.reparse();
				}
			}, 300);
		});

		schedulePreview(donorId, chainApi.compactTwig(ta.value), previewEl, warnEl, true);

		if (cancelBtn) {
			cancelBtn.addEventListener('click', function () {
				metroWindowClose(handle);
			});
		}

		if (applyBtn) {
			applyBtn.addEventListener('click', function () {
				if (ta._pkAce) {
					ta.value = ta._pkAce.getValue();
				}
				if (exprInput) {
					exprInput.value = chainApi.compactTwig(ta.value);
					syncTableToModelGlobal();
				}
				metroWindowClose(handle);
			});
		}
	}

	var syncTableToModelGlobal = function () {};

	function bindTemplateForm() {
		var form = document.querySelector('#parserkit-template-form');
		if (!form) {
			return;
		}
		var mapRoot = document.querySelector('#parserkit-mappings');
		var tbody = document.querySelector('#parserkit-map-table tbody');
		var condRoot = document.querySelector('#parserkit-conditions');
		var condHidden = document.querySelector('#parserkit-condition-json');

		try {
			TemplateModel.schema = leafSchema(JSON.parse(mapRoot.getAttribute('data-schema') || '[]'));
			TemplateModel.allSchema = JSON.parse(mapRoot.getAttribute('data-all-schema') || '[]');
			TemplateModel.newsFields = JSON.parse(mapRoot.getAttribute('data-news-fields') || '[]');
			TemplateModel.categories = JSON.parse(mapRoot.getAttribute('data-categories') || '[]');
			TemplateModel.donorId = parseInt(mapRoot.getAttribute('data-donor-id') || '0', 10) || 0;
			TemplateModel.graph = JSON.parse(mapRoot.getAttribute('data-graph') || '{}') || {};
		} catch (e) {
			TemplateModel.graph = { primaryKeyPath: '', mappings: [] };
		}
		if (!Array.isArray(TemplateModel.graph.mappings)) {
			TemplateModel.graph.mappings = [];
		}

		var donorSel = document.querySelector('#parserkit-donor-select');
		if (donorSel) {
			donorSel.addEventListener('change', function () {
				var id = (form.querySelector('[name="id"]') || {}).value || '';
				var url = '?mod=parserkit&action=edit_template&donor_id=' + encodeURIComponent(donorSel.value);
				if (id) {
					url += '&id=' + encodeURIComponent(id);
				}
				window.location.href = url;
			});
		}

		function newsOptions(selected) {
			return TemplateModel.newsFields.map(function (f) {
				return '<option value="' + escapeHtml(f.value) + '"' +
					(f.value === selected ? ' selected' : '') + '>' +
					escapeHtml(f.label || f.value) + '</option>';
			}).join('');
		}

		function addMapRow(target, expr) {
			var tr = document.createElement('tr');
			tr.innerHTML =
				'<td><select data-map-target data-role="select"><option value="">—</option>' +
				newsOptions(target || '') +
				'</select></td>' +
				'<td><textarea data-map-expr data-role="textarea" rows="2" placeholder="{{ alias }} или {% if %}…{% endif %}">' +
				escapeHtml(expr || '') +
				'</textarea></td>' +
				'<td class="text-nowrap">' +
				'<button type="button" class="button small" data-map-schema>Схема</button> ' +
				'<button type="button" class="button small alert" data-map-del>&times;</button>' +
				'</td>';
			tbody.appendChild(tr);

			tr.querySelector('[data-map-del]').addEventListener('click', function () {
				tr.remove();
				syncTableToModel();
			});
			tr.querySelector('[data-map-target]').addEventListener('change', syncTableToModel);
			tr.querySelector('[data-map-expr]').addEventListener('input', syncTableToModel);
			tr.querySelector('[data-map-schema]').addEventListener('click', function () {
				var targetSel = tr.querySelector('[data-map-target]');
				var targetName = targetSel && targetSel.selectedOptions.length
					? targetSel.selectedOptions[0].textContent
					: '';
				openSchemaWindow(tr, targetName);
			});
		}

		function syncTableToModel() {
			var rows = [];
			tbody.querySelectorAll('tr').forEach(function (tr) {
				var target = (tr.querySelector('[data-map-target]') || {}).value || '';
				var expr = (tr.querySelector('[data-map-expr]') || {}).value || '';
				if (target) {
					rows.push({ target: target, expr: expr });
				}
			});
			var pk = (form.querySelector('[name="primary_key_path"]') || {}).value || '';
			TemplateModel.graph.primaryKeyPath = pk;
			TemplateModel.setMappings(rows);
		}

		syncTableToModelGlobal = syncTableToModel;

		function applyBrokenHighlight() {
			var brokenTargets = [];
			try {
				brokenTargets = JSON.parse(form.getAttribute('data-broken-targets') || '[]');
			} catch (e) {
				brokenTargets = [];
			}
			var pkBroken = form.getAttribute('data-pk-broken') === '1';
			var pkSel = form.querySelector('[name="primary_key_path"]');
			if (pkSel) {
				pkSel.classList.toggle('bd-red', pkBroken);
				pkSel.style.outline = pkBroken ? '2px solid #c62828' : '';
			}
			tbody.querySelectorAll('tr').forEach(function (tr) {
				var target = (tr.querySelector('[data-map-target]') || {}).value || '';
				var bad = brokenTargets.indexOf(target) !== -1;
				tr.style.outline = bad ? '2px solid #c62828' : '';
				tr.classList.toggle('parserkit-row-broken', bad);
			});
		}

		function renderTableFromModel() {
			var mappings = TemplateModel.graph.mappings || [];
			tbody.innerHTML = '';
			if (!mappings.length) {
				addMapRow('title', '');
			} else {
				mappings.forEach(function (m) {
					addMapRow(m.target || '', m.expr || '');
				});
			}
			applyBrokenHighlight();
		}

		renderTableFromModel();

		var addBtn = document.querySelector('#parserkit-map-add');
		if (addBtn) {
			addBtn.addEventListener('click', function () {
				addMapRow('', '');
			});
		}

		var pkSel = form.querySelector('[name="primary_key_path"]');
		if (pkSel) {
			pkSel.addEventListener('change', function () {
				TemplateModel.setPrimaryKey(pkSel.value);
			});
		}

		var labelBtn = form.querySelector('[data-list-label-schema]');
		if (labelBtn) {
			labelBtn.addEventListener('click', function () {
				var box = form.querySelector('[data-list-label-box]');
				if (box) {
					openSchemaWindow(box, 'Подпись в списке', true);
				}
			});
		}

		function parseCondCatalog() {
			var fields = [];
			var categories = [];
			try {
				fields = JSON.parse(condRoot.getAttribute('data-fields') || '[]') || [];
			} catch (e) {
				fields = [];
			}
			try {
				categories = JSON.parse(condRoot.getAttribute('data-categories') || '[]') || [];
			} catch (e2) {
				categories = [];
			}
			if (!categories.length) {
				var mapRoot = document.querySelector('#parserkit-mappings');
				try {
					categories = JSON.parse((mapRoot && mapRoot.getAttribute('data-categories')) || '[]') || [];
				} catch (e3) {
					categories = [];
				}
			}
			return { fields: fields, categories: categories };
		}

		function nameOptionsHtml(fields, source, selectedName) {
			var html = '<option value="">—</option>';
			fields.forEach(function (f) {
				if ((f.source || 'news') !== source) {
					return;
				}
				var val = f.name;
				var label = f.label || f.name;
				html += '<option value="' + escapeHtml(val) + '" data-source="' + escapeHtml(f.source || 'news') + '"' +
					(val === selectedName ? ' selected' : '') + '>' + escapeHtml(label) + '</option>';
			});
			return html;
		}

		function categoryOptionsHtml(categories, selectedId) {
			var html = '<option value="">—</option>';
			(categories || []).forEach(function (cat) {
				var id = String(cat.id != null ? cat.id : '');
				var name = cat.name || id;
				html += '<option value="' + escapeHtml(id) + '"' +
					(id === String(selectedId || '') ? ' selected' : '') + '>' + escapeHtml(name) + '</option>';
			});
			return html;
		}

		function syncCondRowBySource(row, cond) {
			cond = cond || {};
			var catalog = parseCondCatalog();
			var sourceEl = row.querySelector('[data-cond-source]');
			var nameCell = row.querySelector('[data-cond-name-cell]');
			var valueCell = row.querySelector('[data-cond-value-cell]');
			if (!sourceEl || !nameCell || !valueCell) {
				return;
			}
			var source = sourceEl.value || 'news';
			var selectedName = cond.name != null ? cond.name : ((row.querySelector('[data-cond-name]') || {}).value || '');
			var selectedValue = cond.value != null ? cond.value : ((row.querySelector('[data-cond-value]') || {}).value || '');

			if (source === 'category') {
				nameCell.style.display = 'none';
				nameCell.innerHTML = '<select data-cond-name style="display:none"><option value=""></option></select>';
				valueCell.innerHTML =
					'<select data-cond-value class="w-100">' +
					categoryOptionsHtml(catalog.categories, selectedValue || selectedName) +
					'</select>';
			} else {
				nameCell.style.display = '';
				nameCell.innerHTML =
					'<select data-cond-name class="w-100">' +
					nameOptionsHtml(catalog.fields, source, selectedName) +
					'</select>';
				valueCell.innerHTML =
					'<input type="text" data-cond-value data-role="input" class="w-100" value="' + escapeHtml(selectedValue) + '">';
				if (window.Metro && typeof Metro.init === 'function') {
					Metro.init(valueCell);
				}
			}
		}

		function addCondRow(cond) {
			cond = cond || { source: 'news', name: '', op: '=', value: '' };
			var row = document.createElement('div');
			row.className = 'row mb-2';
			row.setAttribute('data-cond-row', '1');
			row.innerHTML =
				'<div class="cell-md-2"><select data-cond-source data-role="select">' +
				'<option value="news"' + (cond.source === 'news' ? ' selected' : '') + '>news</option>' +
				'<option value="category"' + (cond.source === 'category' ? ' selected' : '') + '>category</option>' +
				'<option value="xfields"' + (cond.source === 'xfields' ? ' selected' : '') + '>xfields</option>' +
				'<option value="donor_record"' + (cond.source === 'donor_record' ? ' selected' : '') + '>donor_record</option>' +
				'</select></div>' +
				'<div class="cell-md-3" data-cond-name-cell></div>' +
				'<div class="cell-md-2"><select data-cond-op data-role="select">' +
				'<option value="="' + (cond.op === '=' ? ' selected' : '') + '>=</option>' +
				'<option value="!="' + (cond.op === '!=' ? ' selected' : '') + '>!=</option>' +
				'<option value="like"' + (cond.op === 'like' ? ' selected' : '') + '>like</option>' +
				'</select></div>' +
				'<div class="cell-md-3" data-cond-value-cell></div>' +
				'<div class="cell-md-2"><button type="button" class="button small alert" data-cond-del>&times;</button></div>';
			condRoot.appendChild(row);
			syncCondRowBySource(row, cond);
			row.querySelector('[data-cond-del]').addEventListener('click', function () {
				row.remove();
			});
			row.querySelector('[data-cond-source]').addEventListener('change', function () {
				syncCondRowBySource(row, { name: '', value: '', op: (row.querySelector('[data-cond-op]') || {}).value || '=' });
			});
		}

		var initialConds = [];
		try {
			initialConds = JSON.parse(condHidden.value || '[]');
		} catch (e) {}
		if (Array.isArray(initialConds) && initialConds.length) {
			initialConds.forEach(addCondRow);
		}
		var condAdd = document.querySelector('#parserkit-cond-add');
		if (condAdd) {
			condAdd.addEventListener('click', function () {
				addCondRow();
			});
		}

		form.pkApplyFile = function (file) {
			applyTemplateFile(form, file, {
				renderTable: renderTableFromModel,
				addCond: addCondRow,
				condRoot: condRoot
			});
		};

		form.addEventListener('submit', function (e) {
			e.preventDefault();
			syncTableToModel();
			var conditions = [];
			condRoot.querySelectorAll('[data-cond-row]').forEach(function (row) {
				var source = (row.querySelector('[data-cond-source]') || {}).value || 'news';
				var name = (row.querySelector('[data-cond-name]') || {}).value || '';
				var value = (row.querySelector('[data-cond-value]') || {}).value || '';
				if (source === 'category') {
					name = value;
				}
				conditions.push({
					source: source,
					name: name,
					op: (row.querySelector('[data-cond-op]') || {}).value || '=',
					value: value
				});
			});
			condHidden.value = JSON.stringify(conditions);
			document.querySelector('#parserkit-field-graph').value = TemplateModel.serialize();
			var data = formToObject(form);
			data.field_graph = document.querySelector('#parserkit-field-graph').value;
			data.condition = condHidden.value;
			ajaxPost('template_save', data).then(function (res) {
				if (!res || res.success === false) {
					showConfigError(ajaxFailText(res));
					return;
				}
				if (res.data && res.data.id) {
					window.location.href = '?mod=parserkit&action=edit_template&id=' + res.data.id;
				} else {
					window.location.reload();
				}
			}).catch(function (err) {
				showConfigError(ajaxFailText(err));
			});
		});
	}

	function collectSchemaTerminals() {
		var terminals = [];
		document.querySelectorAll('#parserkit-schema-table [data-schema-terminal]').forEach(function (cb) {
			var tr = cb.closest('[data-schema-path]');
			if (cb.checked && tr) {
				terminals.push(tr.getAttribute('data-schema-path') || '');
			}
		});
		return terminals.filter(Boolean);
	}

	function openSchemaFieldEditor(tr) {
		if (!tr) {
			return;
		}
		var aliasEl = tr.querySelector('[data-schema-alias]');
		var descEl = tr.querySelector('[data-schema-description]');
		var path = tr.getAttribute('data-schema-path') || '';
		var alias = aliasEl ? aliasEl.value : '';
		var desc = descEl ? descEl.value : '';
		var html = '<div class="form-group mb-2">' +
			'<label><span class="mif-git-fork"></span> Alias</label>' +
			'<input type="text" id="pk-schema-edit-alias" class="metro-input" style="width:100%" value="' + escapeHtml(alias) + '">' +
			'</div>' +
			'<div class="form-group">' +
			'<label><span class="mif-quote1"></span> Описание</label>' +
			'<input type="text" id="pk-schema-edit-description" class="metro-input" style="width:100%" value="' + escapeHtml(desc) + '">' +
			'</div>' +
			'<p id="pk-schema-edit-alias-error" class="fg-red text-small m-0"></p>';
		metroDialogCreate({
			title: path,
			content: html,
			closeButton: true,
			defaultActions: false,
			removeOnClose: true,
			width: 480,
			customButtons: [
				{
					text: 'Сохранить',
					cls: 'primary',
					onclick: function () {
						var aliasInput = document.getElementById('pk-schema-edit-alias');
						var descInput = document.getElementById('pk-schema-edit-description');
						var nextAlias = aliasInput ? aliasInput.value.trim() : '';
						var nextDesc = descInput ? descInput.value.trim() : '';
						var errorEl = document.getElementById('pk-schema-edit-alias-error');
						if (nextAlias !== '') {
							var owner = schemaAliasOwner(nextAlias, tr);
							if (owner) {
								var ownerPath = owner.getAttribute('data-schema-path') || '';
								if (errorEl) {
									errorEl.textContent = 'На этом доноре имя «' + nextAlias +
										'» уже у поля «' + ownerPath +
										'». Смените его там или нажмите «Забрать имя».';
								}
								return;
							}
						}
						if (errorEl) {
							errorEl.textContent = '';
						}
						if (aliasEl) {
							aliasEl.value = nextAlias;
						}
						if (descEl) {
							descEl.value = nextDesc;
						}
						var aliasText = tr.querySelector('[data-schema-alias-text]');
						var descText = tr.querySelector('[data-schema-description-text]');
						if (aliasText) {
							aliasText.textContent = nextAlias;
						}
						if (descText) {
							descText.textContent = nextDesc;
						}
						closeRuntimeDialogs();
					}
				},
				{
					text: 'Забрать имя',
					cls: 'warning',
					onclick: function () {
						var aliasInput = document.getElementById('pk-schema-edit-alias');
						var descInput = document.getElementById('pk-schema-edit-description');
						var nextAlias = aliasInput ? aliasInput.value.trim() : '';
						var nextDesc = descInput ? descInput.value.trim() : '';
						var errorEl = document.getElementById('pk-schema-edit-alias-error');
						if (nextAlias === '') {
							if (errorEl) {
								errorEl.textContent = 'Сначала укажите имя';
							}
							return;
						}
						var owner = schemaAliasOwner(nextAlias, tr);
						if (owner) {
							var ownerAliasEl = owner.querySelector('[data-schema-alias]');
							var ownerText = owner.querySelector('[data-schema-alias-text]');
							if (ownerAliasEl) {
								ownerAliasEl.value = '';
							}
							if (ownerText) {
								ownerText.textContent = '';
							}
						}
						if (errorEl) {
							errorEl.textContent = '';
						}
						if (aliasEl) {
							aliasEl.value = nextAlias;
						}
						if (descEl) {
							descEl.value = nextDesc;
						}
						var aliasTextTake = tr.querySelector('[data-schema-alias-text]');
						var descTextTake = tr.querySelector('[data-schema-description-text]');
						if (aliasTextTake) {
							aliasTextTake.textContent = nextAlias;
						}
						if (descTextTake) {
							descTextTake.textContent = nextDesc;
						}
						closeRuntimeDialogs();
					}
				},
				{
					text: 'Отмена',
					cls: 'js-dialog-close'
				}
			]
		});
	}

	function schemaAliasOwner(alias, exceptTr) {
		var owner = null;
		document.querySelectorAll('#parserkit-schema-table [data-schema-path]').forEach(function (row) {
			if (row === exceptTr || owner) {
				return;
			}
			var el = row.querySelector('[data-schema-alias]');
			if (el && el.value.trim() === alias) {
				owner = row;
			}
		});
		return owner;
	}

	function bindSchemaFieldEditor() {
		var table = document.querySelector('#parserkit-schema-table');
		if (!table || table.getAttribute('data-pk-edit-bound')) {
			return;
		}
		table.setAttribute('data-pk-edit-bound', '1');
		table.addEventListener('click', function (event) {
			var drop = event.target.closest('.pk-schema-drop');
			if (drop && table.contains(drop)) {
				event.preventDefault();
				event.stopPropagation();
				var row = drop.closest('[data-schema-path]');
				if (row) {
					row.remove();
				}
				return;
			}
			var btn = event.target.closest('.pk-schema-edit');
			if (!btn || !table.contains(btn)) {
				return;
			}
			event.preventDefault();
			event.stopPropagation();
			openSchemaFieldEditor(btn.closest('[data-schema-path]'));
		});
	}

	function collectSchemaMeta() {
		var out = [];
		document.querySelectorAll('#parserkit-schema-table [data-schema-path]').forEach(function (tr) {
			var path = tr.getAttribute('data-schema-path') || '';
			if (!path) {
				return;
			}
			var aliasEl = tr.querySelector('[data-schema-alias]');
			var typeEl = tr.querySelector('[data-schema-type]');
			var descEl = tr.querySelector('[data-schema-description]');
			out.push({
				path: path,
				alias: aliasEl ? aliasEl.value.trim() : '',
				data_type: typeEl ? typeEl.value : 'string',
				description: descEl ? descEl.value : '',
				role: tr.getAttribute('data-schema-role') || 'leaf',
				sample: tr.getAttribute('data-schema-sample') || '',
				present: tr.getAttribute('data-schema-present') !== '0'
			});
		});
		return out;
	}

	function collectRequestParams(bodySelector) {
		var out = [];
		document.querySelectorAll((bodySelector || '#parserkit-request-params-body') + ' tr').forEach(function (tr) {
			var name = (tr.querySelector('[data-param-name]') || {}).value || '';
			var modeEl = tr.querySelector('[data-param-mode]');
			var mode = modeEl && modeEl.value === 'dynamic' ? 'dynamic' : 'predefined';
			var value = (tr.querySelector('[data-param-value]') || {}).value || '';
			var source = (tr.querySelector('[data-param-source]') || {}).value || '';
			name = name.trim();
			if (name === '') {
				return;
			}
			if (mode === 'dynamic') {
				out.push({ name: name, mode: 'dynamic', source: source, value: '' });
				return;
			}
			out.push({ name: name, mode: 'predefined', value: value, source: '' });
		});
		return out;
	}

	function collectCookies(bodySelector) {
		var out = [];
		document.querySelectorAll((bodySelector || '#parserkit-common-cookies-body') + ' tr').forEach(function (tr) {
			var name = ((tr.querySelector('[data-header-name]') || {}).value || '').trim();
			var value = (tr.querySelector('[data-header-value]') || {}).value || '';
			if (name === '') {
				return;
			}
			out.push({ name: name, value: value });
		});
		return out;
	}

	function collectBodyRows(bodySelector) {
		var out = [];
		document.querySelectorAll((bodySelector || '#parserkit-body-rows') + ' tr').forEach(function (tr) {
			var name = ((tr.querySelector('[data-body-name]') || {}).value || '').trim();
			var type = (tr.querySelector('[data-body-type]') || {}).value || 'string';
			var value = (tr.querySelector('[data-body-value]') || {}).value || '';
			if (name === '') {
				return;
			}
			out.push({
				name: name,
				type: type,
				value: type === 'news' ? '' : value,
				source: type === 'news' ? value : ''
			});
		});
		return out;
	}

	function mergeCookiePairs(existing, incoming) {
		var byName = {};
		(existing || []).forEach(function (row) {
			if (!row || !(row.name || '').trim()) {
				return;
			}
			byName[row.name.trim()] = { name: row.name.trim(), value: row.value || '' };
		});
		(incoming || []).forEach(function (row) {
			if (!row || !(row.name || '').trim()) {
				return;
			}
			byName[row.name.trim()] = { name: row.name.trim(), value: row.value || '' };
		});
		return Object.keys(byName).map(function (key) {
			return byName[key];
		});
	}

	function collectRequestHeaders(bodySelector) {
		var out = [];
		document.querySelectorAll((bodySelector || '#parserkit-request-headers-body') + ' tr').forEach(function (tr) {
			var name = ((tr.querySelector('[data-header-name]') || {}).value || '').trim();
			var value = (tr.querySelector('[data-header-value]') || {}).value || '';
			if (name === '') {
				return;
			}
			out.push({ name: name, value: value });
		});
		return out;
	}

	function hasExistingSchemaMeta() {
		return document.querySelectorAll('#parserkit-schema-table [data-schema-path]').length > 0;
	}

	function collectDonorFormPayload(form, extra) {
		var choice = document.querySelector('#parserkit-list-node-choice');
		var data = formToObject(form);
		Object.assign(data, extra || {});
		data.schema_terminals = collectSchemaTerminals();
		data.request_params = collectRequestParams();
		data.request_headers = collectRequestHeaders();
		data.http_method = (document.querySelector('#parserkit-http-method') || {}).value || 'GET';
		data.request_body = (document.querySelector('#parserkit-request-body') || {}).value || '';
		data.record_request_headers = collectRequestHeaders('#parserkit-record-headers-body');
		data.record_http_method = (document.querySelector('#parserkit-record-http-method') || {}).value || 'GET';
		data.record_request_body = (document.querySelector('#parserkit-record-request-body') || {}).value || '';
		data.user_agent_mode = (document.querySelector('#parserkit-ua-mode') || {}).value || 'fixed';
		data.user_agent_custom = (document.querySelector('#parserkit-ua-custom') || {}).value || '';
		data.schema_meta = collectSchemaMeta();
		data.schema_replace = 1;
		data.search_default = (document.querySelector('#parserkit-search-default') || {}).value || '';
		data.search_source = (document.querySelector('#parserkit-search-source') || {}).value || 'title';
		data.auth = collectAuth();
		if (choice && choice.value.indexOf('pick:') === 0) {
			data.list_node_choice = 'custom';
			data.list_node = choice.value.slice(5);
		}
		return data;
	}

	function promptSearchPhrase(defaultVal, onOk) {
		var inputId = 'parserkit-probe-search-input';
		metroDialogCreate({
			title: 'Поисковая фраза',
			content: '<label>Поисковая фраза</label><input type="text" id="' + inputId + '" data-role="input" class="w-100" value="' + escapeHtml(defaultVal || '') + '">',
			actions: [
				{
					text: 'Отмена',
					cls: 'js-dialog-close'
				},
				{
					text: 'Опросить',
					cls: 'primary js-dialog-close',
					onclick: function () {
						var el = document.getElementById(inputId);
						var val = el ? el.value.trim() : '';
						closeRuntimeDialogs();
						if (typeof onOk === 'function') {
							onOk(val);
						}
					}
				}
			]
		});
	}

	function isCaptchaManualError(text) {
		return String(text || '').indexOf('CAPTCHA_MANUAL:') === 0;
	}

	function promptCaptchaToken(detail, onOk) {
		var inputId = 'parserkit-captcha-token-input';
		var hint = String(detail || '').replace(/^CAPTCHA_MANUAL:/, '');
		metroDialogCreate({
			title: 'Капча',
			content: '<p class="m-0 mb-2">Автоматическое решение не удалось. Вставьте токен решения и повторите опрос.</p>' +
				'<p class="text-small text-muted">' + escapeHtml(hint) + '</p>' +
				'<label>Токен</label><textarea id="' + inputId + '" data-role="textarea" class="w-100" rows="3"></textarea>',
			actions: [
				{ text: 'Отмена', cls: 'js-dialog-close' },
				{
					text: 'Повторить',
					cls: 'primary js-dialog-close',
					onclick: function () {
						var el = document.getElementById(inputId);
						var val = el ? String(el.value || '').trim() : '';
						closeRuntimeDialogs();
						if (val && typeof onOk === 'function') {
							onOk(val);
						}
					}
				}
			]
		});
	}

	/** Закрыть runtime-диалоги до Ajax-лоадера, чтобы не было двух оверлеев. */
	function closeRuntimeDialogs() {
		document.querySelectorAll('body > .dialog').forEach(function (el) {
			if (el.id === 'dc-filter-dialog') {
				return;
			}
			try {
				if (window.Metro && Metro.dialog && Metro.dialog.isDialog(el)) {
					Metro.dialog.remove(el);
				} else {
					el.remove();
				}
			} catch (err) {
				el.remove();
			}
		});
		document.querySelectorAll('body > .overlay').forEach(function (el) {
			el.remove();
		});
	}

	function promptSchemaMerge(onChoice) {
		metroDialogCreate({
			title: 'Обновление схемы',
			content: '<p class="m-0">Как обновить alias и типы для полей, которые уже есть в схеме?</p>',
			actions: [
				{
					text: 'Оставить ручные',
					cls: 'js-dialog-close',
					onclick: function () {
						closeRuntimeDialogs();
						if (typeof onChoice === 'function') {
							onChoice('keep');
						}
					}
				},
				{
					text: 'Обновить эвристикой',
					cls: 'primary js-dialog-close',
					onclick: function () {
						closeRuntimeDialogs();
						if (typeof onChoice === 'function') {
							onChoice('heuristic');
						}
					}
				}
			]
		});
	}

	/**
	 * Единый вход опроса схемы: merge → (опционально) фраза → draft Window.
	 * @param {HTMLFormElement} form
	 * @param {object} [extra]  rebuild_schema, probe_prefix, …
	 * @param {function(object):object} [buildPayload]  иначе collectDonorFormPayload
	 */
	function startProbeDraft(form, extra, buildPayload) {
		extra = extra || {};
		var params = collectRequestParams();
		var isRebuild = !!(extra && extra.rebuild_schema);
		var makePayload = typeof buildPayload === 'function'
			? buildPayload
			: function (merge) {
				return collectDonorFormPayload(form, Object.assign({ schema_merge: merge }, extra));
			};

		function doProbeDraft(payload) {
			closeRuntimeDialogs();
			var isNew = donorFormIsNew(form);
			var search = Object.prototype.hasOwnProperty.call(payload, 'search')
				? String(payload.search)
				: null;
			var merge = payload.schema_merge || 'keep';

			function onCaptchaFail(text) {
				if (!isCaptchaManualError(text)) {
					showProbeError(text);
					return;
				}
				promptCaptchaToken(text, function (token) {
					payload.captcha_token = token;
					doProbeDraft(payload);
				});
			}

			ajaxPost('donor_probe_draft', payload).then(function (res) {
				if (!res || res.success === false) {
					onCaptchaFail(ajaxFailText(res));
					return;
				}
				var data = (res && res.data) || {};
				if (data.probe_error && isCaptchaManualError(data.probe_error)) {
					onCaptchaFail(data.probe_error);
					return;
				}
				if (data.draft && data.draft.error && isCaptchaManualError(data.draft.error)) {
					onCaptchaFail(data.draft.error);
					return;
				}
				if (data.id && isNew) {
					var idInput = form.querySelector('[name="id"]');
					if (idInput) {
						idInput.value = String(data.id);
					}
					form.setAttribute('data-donor-id', String(data.id));
				}
				openProbeDraftWindow(form, data, isNew, { search: search, schema_merge: merge });
			}).catch(function (err) {
				onCaptchaFail(ajaxFailText(err));
			});
		}

		function afterMergeChoice(merge) {
			var payload = makePayload(merge);
			payload.schema_merge = merge;
			delete payload.run_probe;
			if (needsSearchPhrase(params)) {
				var def = payload.search_default || '';
				promptSearchPhrase(def, function (phrase) {
					closeRuntimeDialogs();
					payload.search = phrase;
					doProbeDraft(payload);
				});
			} else {
				doProbeDraft(payload);
			}
		}

		if (isRebuild) {
			afterMergeChoice('heuristic');
		} else if (hasExistingSchemaMeta()) {
			promptSchemaMerge(afterMergeChoice);
		} else {
			afterMergeChoice('keep');
		}
	}

	function runDonorProbe(form, extra) {
		startProbeDraft(form, extra);
	}

	function shellSingleQuote(value) {
		return "'" + String(value == null ? '' : value).replace(/'/g, "'\\''") + "'";
	}

	/** Предпросмотр опроса в виде команды curl (секреты уже замаскированы на сервере). */
	function formatProbeRequestPreview(preview) {
		preview = preview || {};
		var method = String(preview.method || 'GET').toUpperCase();
		var url = String(preview.url || '');
		var parts = ['curl -X ' + method + ' ' + shellSingleQuote(url)];

		(preview.headers || []).forEach(function (h) {
			var line = String(h || '').trim();
			if (!line) {
				return;
			}
			parts.push('  -H ' + shellSingleQuote(line));
		});

		if (preview.body != null && preview.body !== '') {
			var body = typeof preview.body === 'string'
				? preview.body
				: JSON.stringify(preview.body);
			if (body !== '') {
				parts.push('  -d ' + shellSingleQuote(body));
			}
		}

		return parts.join(' \\\n');
	}

	function formatProbeResponsePreview(response) {
		response = response || {};
		var head = [];
		if (response.http_code) {
			head.push('HTTP ' + String(response.http_code));
		}
		if (response.format) {
			head.push('format=' + String(response.format));
		}
		if (response.status) {
			head.push('status=' + String(response.status));
		}
		if (response.error) {
			head.push('error=' + String(response.error));
		}
		var body = response.body != null ? String(response.body) : '';
		if (response.truncated) {
			body = body || '';
		}
		return (head.length ? head.join(' · ') + '\n\n' : '') + body;
	}

	function openProbeDraftWindow(form, data, isNew, probeCtx) {
		probeCtx = probeCtx || {};
		var draft = data.draft || {};
		var preview = draft.request_preview || {};
		var response = draft.response_preview || {};
		var fields = Array.isArray(draft.fields) ? draft.fields : [];
		var err = draft.error ? String(draft.error) : '';
		var summary = err
			? '<div class="remark alert mb-2">' + escapeHtml(err) + '</div>'
			: '<div class="remark success mb-2">Найдено полей: ' + fields.length +
				(draft.primary_key_path ? '; ключ: ' + escapeHtml(String(draft.primary_key_path)) : '') +
				(draft.list_node != null && draft.list_node !== '' ? '; узел: ' + escapeHtml(String(draft.list_node)) : '') +
				'</div>';

		var fieldRows = fields.slice(0, 40).map(function (f) {
			return '<tr><td class="mono">' + escapeHtml(String(f.path || f.alias || '')) +
				'</td><td>' + escapeHtml(String(f.type || '')) +
				'</td><td>' + escapeHtml(String(f.alias || '')) + '</td></tr>';
		}).join('');
		if (fields.length > 40) {
			fieldRows += '<tr><td colspan="3">… ещё ' + (fields.length - 40) + '</td></tr>';
		}

		var html = ''
			+ '<div class="p-2" id="parserkit-probe-draft-root">'
			+ summary
			+ '<div class="table-container mb-2" style="max-height:220px;overflow:auto">'
			+ '<table class="table striped table-border compact"><thead><tr><th>Путь</th><th>Тип</th><th>Alias</th></tr></thead>'
			+ '<tbody>' + (fieldRows || '<tr><td colspan="3">Нет полей</td></tr>') + '</tbody></table></div>'
			+ '<details class="mb-2"><summary>Предпросмотр запроса (curl)</summary>'
			+ '<pre class="bg-light p-2" style="white-space:pre-wrap;max-height:180px;overflow:auto">'
			+ escapeHtml(formatProbeRequestPreview(preview)) + '</pre></details>'
			+ '<details class="mb-3"><summary>Предпросмотр ответа</summary>'
			+ '<pre class="bg-light p-2" style="white-space:pre-wrap;max-height:220px;overflow:auto">'
			+ escapeHtml(formatProbeResponsePreview(response) || 'Пусто') + '</pre></details>'
			+ '<div class="d-flex flex-justify-end">'
			+ '<button type="button" class="button mr-2" data-pk-probe-cancel>Отмена</button>'
			+ '<button type="button" class="button primary" data-pk-probe-commit' + (err ? ' disabled' : '') + '>Подтвердить</button>'
			+ '</div></div>';

		var handle = metroWindowCreate({
			title: 'Черновик схемы',
			width: 720,
			content: html
		});

		if (!handle) {
			showProbeError('Окно Metro Window недоступно — черновик не принят.');
			return;
		}

		var root = metroWindowElement(handle);
		if (!root) {
			metroWindowClose(handle);
			showProbeError('Не удалось открыть окно черновика.');
			return;
		}

		var cancelBtn = root.querySelector('[data-pk-probe-cancel]');
		var commitBtn = root.querySelector('[data-pk-probe-commit]');
		if (cancelBtn) {
			cancelBtn.addEventListener('click', function () {
				metroWindowClose(handle);
			});
		}
		if (commitBtn && !err) {
			commitBtn.addEventListener('click', function () {
				commitBtn.disabled = true;
				var idEl = form.querySelector('[name="id"]');
				var donorId = data.id || (idEl ? parseInt(idEl.value || '0', 10) : 0) || 0;
				var commitBody = {
					id: donorId,
					probe_prefix: data.probe_prefix || '',
					schema_merge: probeCtx.schema_merge || 'keep'
				};
				if (probeCtx.search !== null && probeCtx.search !== undefined) {
					commitBody.search = String(probeCtx.search);
				}
				ajaxPost('donor_probe_commit', commitBody).then(function (res) {
					if (!res || res.success === false) {
						commitBtn.disabled = false;
						showProbeError(ajaxFailText(res));
						return;
					}
					metroWindowClose(handle);
					afterDonorSave(res, !!isNew);
				}).catch(function (err2) {
					commitBtn.disabled = false;
					showProbeError(ajaxFailText(err2));
				});
			});
		}
	}

	function initRequestParamsRows(initial, bodySelector, addSelector) {
		var body = document.querySelector(bodySelector || '#parserkit-request-params-body');
		if (!body) {
			return;
		}

		function paramFieldOptions(selected) {
			var raw = document.querySelector('#parserkit-param-fields-json');
			var fields = [];
			try {
				fields = JSON.parse(raw ? raw.textContent : '[]') || [];
			} catch (e) {
				fields = [];
			}
			var html = '<option value="">Выберите поле</option>';
			fields.forEach(function (f) {
				html += '<option value="' + escapeHtml(f.value) + '"' +
					(f.value === selected ? ' selected' : '') + '>' +
					escapeHtml(f.label || f.value) + '</option>';
			});
			return html;
		}

		function syncParamRow(tr) {
			var modeEl = tr.querySelector('[data-param-mode]');
			var input = tr.querySelector('[data-param-value]');
			var source = tr.querySelector('[data-param-source]');
			var dynamic = modeEl && modeEl.value === 'dynamic';
			if (input) {
				input.style.display = dynamic ? 'none' : '';
			}
			if (source) {
				source.style.display = dynamic ? '' : 'none';
			}
		}

		function addParamRow(row) {
			row = row || {};
			var mode = row.mode === 'dynamic' ? 'dynamic' : 'predefined';
			var tr = document.createElement('tr');
			tr.innerHTML =
				'<td><input type="text" data-param-name data-role="input" value="' + escapeHtml(row.name || '') + '"></td>' +
				'<td>' +
				'<select data-param-mode>' +
				'<option value="predefined"' + (mode === 'predefined' ? ' selected' : '') + '>Своё значение</option>' +
				'<option value="dynamic"' + (mode === 'dynamic' ? ' selected' : '') + '>Из поля новости</option>' +
				'</select>' +
				'<input type="text" data-param-value data-role="input" value="' + escapeHtml(row.value || '') + '" style="margin-top:4px">' +
				'<select data-param-source style="margin-top:4px">' + paramFieldOptions(row.source || '') + '</select>' +
				'</td>' +
				'<td><button type="button" class="button small alert" data-param-del>&times;</button></td>';
			body.appendChild(tr);
			tr.querySelector('[data-param-del]').addEventListener('click', function () {
				tr.remove();
			});
			tr.querySelector('[data-param-mode]').addEventListener('change', function () {
				syncParamRow(tr);
			});
			syncParamRow(tr);
		}

		body.innerHTML = '';
		(initial || []).forEach(function (row) {
			if (!row || !(row.name || '').trim()) {
				return;
			}
			addParamRow(row);
		});

		var addBtn = document.querySelector(addSelector || '#parserkit-param-add');
		if (addBtn && !addBtn.getAttribute('data-pk-bound')) {
			addBtn.setAttribute('data-pk-bound', '1');
			addBtn.addEventListener('click', function () {
				addParamRow({});
			});
		}
	}

	function initBodyRowsHost(initial, bodySelector, addSelector) {
		var body = document.querySelector(bodySelector || '#parserkit-body-rows');
		if (!body) {
			return;
		}
		var types = [
			['string', 'Строка'],
			['number', 'Число'],
			['bool', 'Да или нет'],
			['news', 'Поле новости'],
			['json', 'JSON']
		];

		function addRow(row) {
			row = row || {};
			var type = row.type || 'string';
			var tr = document.createElement('tr');
			var options = types.map(function (pair) {
				return '<option value="' + pair[0] + '"' + (pair[0] === type ? ' selected' : '') + '>' + pair[1] + '</option>';
			}).join('');
			tr.innerHTML =
				'<td><input type="text" data-body-name data-role="input" value="' + escapeHtml(row.name || '') + '"></td>' +
				'<td><select data-body-type>' + options + '</select></td>' +
				'<td><input type="text" data-body-value data-role="input" value="' + escapeHtml(row.value || row.source || '') + '"></td>' +
				'<td><button type="button" class="button small alert" data-body-del>&times;</button></td>';
			body.appendChild(tr);
			tr.querySelector('[data-body-del]').addEventListener('click', function () {
				tr.remove();
			});
		}

		body.innerHTML = '';
		(initial || []).forEach(function (row) {
			if (!row || !(row.name || '').trim()) {
				return;
			}
			addRow(row);
		});
		var addBtn = document.querySelector(addSelector || '#parserkit-body-add');
		if (addBtn && !addBtn.getAttribute('data-pk-bound')) {
			addBtn.setAttribute('data-pk-bound', '1');
			addBtn.addEventListener('click', function () {
				addRow({});
			});
		}
	}

	function initRequestHeadersRows(initial, bodySelector, addSelector) {
		var body = document.querySelector(bodySelector || '#parserkit-request-headers-body');
		if (!body) {
			return;
		}

		function addHeaderRow(row) {
			row = row || {};
			var tr = document.createElement('tr');
			tr.innerHTML =
				'<td><input type="text" data-header-name data-role="input" value="' + escapeHtml(row.name || '') + '" placeholder="Accept"></td>' +
				'<td><input type="text" data-header-value data-role="input" value="' + escapeHtml(row.value || '') + '" placeholder="application/json"></td>' +
				'<td><button type="button" class="button small alert" data-header-del>&times;</button></td>';
			body.appendChild(tr);
			tr.querySelector('[data-header-del]').addEventListener('click', function () {
				tr.remove();
			});
		}

		body.innerHTML = '';
		(initial || []).forEach(function (row) {
			if (!row || !(row.name || '').trim()) {
				return;
			}
			addHeaderRow(row);
		});

		var addBtn = document.querySelector(addSelector || '#parserkit-header-add');
		if (addBtn && !addBtn.getAttribute('data-pk-bound')) {
			addBtn.setAttribute('data-pk-bound', '1');
			addBtn.addEventListener('click', function () {
				addHeaderRow({});
			});
		}
	}

	function bindDonorAdvancedUi() {
		var methodEl = document.querySelector('#parserkit-http-method');
		var bodyWrap = document.querySelector('#parserkit-request-body-wrap');
		var recordMethodEl = document.querySelector('#parserkit-record-http-method');
		var recordBodyWrap = document.querySelector('#parserkit-record-body-wrap');
		var uaMode = document.querySelector('#parserkit-ua-mode');
		var uaCustomWrap = document.querySelector('#parserkit-ua-custom-wrap');
		var genBtn = document.querySelector('#parserkit-ua-generate-into');

		function syncMethodPair(selectEl, wrapEl) {
			if (!wrapEl) {
				return;
			}
			var method = selectEl ? selectEl.value : 'GET';
			wrapEl.style.display = method === 'POST' ? '' : 'none';
		}

		function syncMethod() {
			syncMethodPair(methodEl, bodyWrap);
			syncMethodPair(recordMethodEl, recordBodyWrap);
		}

		function syncUaMode() {
			if (!uaCustomWrap) {
				return;
			}
			var mode = uaMode ? uaMode.value : 'fixed';
			uaCustomWrap.style.display = mode === 'fixed' ? '' : 'none';
		}

		if (methodEl && !methodEl.getAttribute('data-pk-bound')) {
			methodEl.setAttribute('data-pk-bound', '1');
			methodEl.addEventListener('change', syncMethod);
		}
		if (recordMethodEl && !recordMethodEl.getAttribute('data-pk-bound')) {
			recordMethodEl.setAttribute('data-pk-bound', '1');
			recordMethodEl.addEventListener('change', syncMethod);
		}
		if (uaMode && !uaMode.getAttribute('data-pk-bound')) {
			uaMode.setAttribute('data-pk-bound', '1');
			uaMode.addEventListener('change', syncUaMode);
		}
		syncMethod();
		syncUaMode();

		if (genBtn && !genBtn.getAttribute('data-pk-bound')) {
			genBtn.setAttribute('data-pk-bound', '1');
			genBtn.addEventListener('click', function () {
				ajaxPost('ua_generate', { n: 1 }).then(function (res) {
					var items = (res && res.data && res.data.items) || [];
					var first = items[0];
					var ua = first && (first.ua_string || first.additional_info || first.user_agent) ? (first.ua_string || first.additional_info || first.user_agent) : '';
					if (!ua) {
						showProbeError('Пустой ответ генерации');
						return;
					}
					setInput('#parserkit-ua-custom', ua);
					if (uaMode) {
						uaMode.value = 'fixed';
						uaMode.dispatchEvent(new Event('change'));
						syncUaMode();
					}
				}).catch(function (err) {
					showProbeError(ajaxFailText(err));
				});
			});
		}
	}

	function authField(id) {
		var el = document.querySelector(id);
		return el ? el.value : '';
	}

	function collectAuth() {
		return {
			type: authField('#parserkit-auth-type') || 'none',
			token: authField('#parserkit-auth-token'),
			username: authField('#parserkit-auth-username'),
			password: authField('#parserkit-auth-password'),
			param_name: authField('#parserkit-auth-param-name'),
			param_value: authField('#parserkit-auth-param-value'),
			header_name: authField('#parserkit-auth-header-name'),
			header_value: authField('#parserkit-auth-header-value'),
			token_url: authField('#parserkit-auth-token-url'),
			client_id: authField('#parserkit-auth-client-id'),
			client_secret: authField('#parserkit-auth-client-secret'),
			scope: authField('#parserkit-auth-scope')
		};
	}

	function bindAuthPanels() {
		var select = document.querySelector('#parserkit-auth-type');
		if (!select) {
			return;
		}

		function sync() {
			var type = select.value || 'none';
			document.querySelectorAll('[data-auth-panel]').forEach(function (panel) {
				panel.style.display = panel.getAttribute('data-auth-panel') === type ? '' : 'none';
			});
			document.querySelectorAll('[data-auth-secret]').forEach(function (el) {
				el.type = 'hidden';
			});
			var active = document.querySelector('[data-auth-panel="' + type + '"] [data-auth-secret]');
			if (active) {
				active.type = 'password';
			}
		}

		select.addEventListener('change', sync);
		sync();
	}

	/**
	 * Metro Page Control: «общие сведения» + вкладка на каждую схему.
	 * Статичные <li> в этой сборке Metro ломаются — вкладки только через API.
	 *
	 * @param {{schemas:Array,active:string,onSchemaTab:Function}|null} ctx
	 * @param {string} focus '__shell__' или prefix схемы
	 */
	function syncDonorZoneTabs(ctx, focus) {
		var ul = document.getElementById('parserkit-donor-zones');
		if (!ul || !window.Metro || typeof Metro.makePlugin !== 'function') {
			return;
		}

		var wrap = ul.closest('.page-control');
		if (wrap && wrap.parentNode) {
			wrap.parentNode.insertBefore(ul, wrap);
			wrap.parentNode.removeChild(wrap);
		}
		ul.innerHTML = '';
		ul.removeAttribute('data-role-pagecontrol');
		ul.removeAttribute('data-pk-zones-ready');

		var shellPanel = document.getElementById('parserkit-zone-shell');
		var schemaPanel = document.getElementById('parserkit-zone-schema');
		if (shellPanel) {
			shellPanel.style.display = '';
		}
		if (schemaPanel) {
			schemaPanel.style.display = 'none';
		}

		Metro.makePlugin(ul, 'page-control', {
			appendButton: true,
			refControl: true,
			tabsPosition: 'left',
			activateNewTab: false,
			defaultNewCanClose: false,
			onTabActivate: function (arg) {
				var tab = arg && arg.tab ? arg.tab : arg;
				var key = null;
				if (tab && window.Dom) {
					key = Dom(tab).data('data');
				}
				if ((key == null || key === '') && tab && tab.getAttribute) {
					key = tab.getAttribute('data-pk-zone');
				}
				if (key === '__shell__' || key == null || key === '') {
					if (ctx && typeof ctx.onShellTab === 'function') {
						ctx.onShellTab();
					}
					return;
				}
				if (ctx && typeof ctx.onSchemaTab === 'function') {
					ctx.onSchemaTab(String(key));
				}
			}
		});

		var plugin = typeof Metro.getPlugin === 'function' ? Metro.getPlugin(ul, 'page-control') : null;
		if (!plugin || typeof plugin.addTab !== 'function') {
			return;
		}

		wireSchemaAddAppendTab(ul);

		var shellTab = plugin.addTab({
			caption: ul.getAttribute('data-label-shell') || 'Общие сведения и доступ',
			canClose: false,
			hasMenu: false,
			data: '__shell__',
			ref: '#parserkit-zone-shell'
		}, 'after');
		if (shellTab && shellTab.setAttribute) {
			shellTab.setAttribute('data-pk-zone', '__shell__');
		}

		var schemas = (ctx && ctx.schemas) || [];
		var active = focus || (ctx && ctx.active) || 'query';
		var activate = shellTab;

		schemas.forEach(function (schema) {
			var prefix = schema.prefix || '';
			if (!prefix) {
				return;
			}
			var tab = plugin.addTab({
				caption: schema.title || prefix,
				canClose: false,
				hasMenu: false,
				data: prefix,
				ref: '#parserkit-zone-schema'
			}, 'after');
			if (tab && tab.setAttribute) {
				tab.setAttribute('data-pk-zone', prefix);
			}
			if (prefix === active) {
				activate = tab;
			}
		});

		if (active === '__shell__') {
			activate = shellTab;
		}

		if (activate && typeof plugin.activateTab === 'function') {
			plugin.activateTab(activate);
		} else if (typeof plugin._updateRefs === 'function') {
			plugin._updateRefs();
		}

		placeSchemaAddAppendAtEnd(ul);

		if (typeof plugin.organizeTabs === 'function') {
			window.setTimeout(function () {
				try {
					plugin.organizeTabs();
				} catch (e) {}
				placeSchemaAddAppendAtEnd(ul);
			}, 0);
		}

		ul.setAttribute('data-pk-zones-ready', '1');
	}

	/** Append-вкладка «добавить» — справа после схем (Metro по умолчанию ставит её слева). */
	function placeSchemaAddAppendAtEnd(ul) {
		var append = ul.querySelector(':scope > .page-control__tab__append');
		if (!append) {
			return;
		}
		var tabs = ul.querySelectorAll(':scope > .page-control__tab');
		var last = tabs.length ? tabs[tabs.length - 1] : null;
		if (last) {
			last.after(append);
			return;
		}
		var service = ul.querySelector(':scope > .page-control__tab__service');
		if (service) {
			ul.insertBefore(append, service);
		} else {
			ul.appendChild(append);
		}
	}

	/**
	 * Штатная append-вкладка Metro («+» слева, как в Page Control demo),
	 * со значком папки; клик открывает окно новой схемы, без пустой вкладки.
	 */
	function wireSchemaAddAppendTab(ul) {
		var append = ul.querySelector(':scope > .page-control__tab__append');
		if (!append) {
			return;
		}

		var addLabel = ul.getAttribute('data-label-add') || 'Добавить схему запроса';
		append.setAttribute('data-pk-schema-add', '1');
		append.setAttribute('role', 'button');
		append.setAttribute('title', addLabel);
		append.setAttribute('aria-label', addLabel);
		// mif первым классом ([class^=mif-]); на .toggle, не во вложенном span (тот даёт 0×0).
		append.innerHTML = '<span class="mif-folder-plus toggle" aria-hidden="true"></span>';

		append.addEventListener('click', function (event) {
			event.preventDefault();
			event.stopPropagation();
			if (typeof event.stopImmediatePropagation === 'function') {
				event.stopImmediatePropagation();
			}
			var bar = ul.closest('.parserkit-zones-bar');
			if (bar) {
				bar.dispatchEvent(new CustomEvent('pk-schema-add'));
			}
		}, true);
	}

	function bindDonorShell(form) {
		var raw = document.getElementById('parserkit-shell-json');
		var shell = {};
		try {
			shell = JSON.parse(raw ? raw.textContent : '{}') || {};
		} catch (e) {
			shell = {};
		}

		var state = {
			donorId: shell.donor_id || 0,
			auth: shell.auth || { random: false, methods: [] },
			requestContext: shell.request_context || {
				headers: [],
				params: [],
				body: [],
				cookies: [],
				proxy: { mode: 'off', fixed_id: null }
			},
			schemas: (shell.schemas || []).map(function (schema) {
				if (!schema.context_mode) {
					schema.context_mode = 'own';
				}
				return schema;
			}),
			searchFields: shell.search_fields || [],
			active: (shell.schemas && shell.schemas[0] && shell.schemas[0].prefix) || 'query'
		};

		function schemaIndex(prefix) {
			for (var i = 0; i < state.schemas.length; i++) {
				if (state.schemas[i].prefix === prefix) {
					return i;
				}
			}
			return -1;
		}

		function activeSchema() {
			var i = schemaIndex(state.active);
			return i >= 0 ? state.schemas[i] : null;
		}

		function joinPath(base, endpoint) {
			base = (base || '').trim();
			endpoint = (endpoint || '').trim();
			if (endpoint === '') {
				return base || 'основной адрес';
			}
			if (/^[a-z][a-z0-9+.-]*:\/\//i.test(endpoint)) {
				return endpoint;
			}
			return base.replace(/\/+$/, '') + '/' + endpoint.replace(/^\/+/, '');
		}

		function paintPath() {
			var schema = activeSchema();
			var base = (document.getElementById('parserkit-base-url') || {}).value || '';
			var endpoint = (document.getElementById('parserkit-schema-endpoint') || {}).value || '';
			var method = getMetroSelect(document.getElementById('parserkit-schema-method'), 'GET');
			var card = getMetroSelect(document.getElementById('parserkit-schema-cardinality'), schema ? schema.cardinality : 'many');
			var primary = document.getElementById('parserkit-path-primary');
			var secondary = document.getElementById('parserkit-path-secondary');
			if (primary) {
				primary.textContent = joinPath(base, endpoint);
			}
			if (secondary && schema) {
				secondary.textContent = method + ' · ' + (card === 'one' ? 'одна запись' : 'много записей');
			}
		}

		function paintKey() {
			var select = document.getElementById('parserkit-schema-key');
			var primary = document.getElementById('parserkit-key-primary');
			var secondary = document.getElementById('parserkit-key-secondary');
			var path = getMetroSelect(select, '');
			if (primary) {
				primary.textContent = path || 'не выбран';
			}
			if (secondary) {
				var option = select && select.selectedOptions ? select.selectedOptions[0] : null;
				secondary.textContent = path ? (option ? option.textContent : path) : 'после опроса';
			}
		}

		function fieldListDescHtml(f) {
			var dtype = f.data_type || 'string';
			var role = f.role || 'leaf';
			var types = ['string', 'int', 'float', 'bool', 'date', 'datetime', 'list', 'object'];
			var options = types.map(function (t) {
				return '<option value="' + t + '"' + (t === dtype ? ' selected' : '') + '>' + t + '</option>';
			}).join('');
			var terminal = role === 'group'
				? '<label class="mt-0 mb-0 d-block"><input type="checkbox" data-schema-terminal value="1"' +
					(f.is_terminal ? ' checked' : '') + '> Последний узел</label>'
				: '';
			return '<select data-schema-type>' + options + '</select>' +
				(role === 'group' ? ' · GROUP' : '') +
				(f.sample ? '<span class="text-small text-muted ml-1">' + escapeHtml(String(f.sample)) + '</span>' : '') +
				'<span class="pk-schema-meta">' +
					'<span class="pk-schema-alias-line">' +
						'<span class="mif-git-fork"></span>' +
						'<span data-schema-alias-text>' + escapeHtml(f.alias || '') + '</span>' +
						'<button type="button" class="button square mini link pk-schema-edit" title="Имя и описание">' +
							'<span class="mif-pencil"></span></button>' +
						'<button type="button" class="button square mini link pk-schema-drop" title="Убрать путь">' +
							'<span class="mif-cross"></span></button>' +
					'</span>' +
					'<span class="pk-schema-desc-line">' +
						'<span class="mif-quote1"></span>' +
						'<span data-schema-description-text>' + escapeHtml(f.description || '') + '</span>' +
					'</span>' +
					'<input type="hidden" data-schema-alias value="' + escapeHtml(f.alias || '') + '">' +
					'<input type="hidden" data-schema-description value="' + escapeHtml(f.description || '') + '">' +
				'</span>' + terminal;
		}

		function renderFieldTable(fields) {
			var current = document.getElementById('parserkit-schema-table');
			if (!current) {
				return;
			}
			var host = document.createElement('ul');
			host.id = 'parserkit-schema-table';
			host.setAttribute('data-role', 'listview');
			host.setAttribute('data-view', 'table');
			current.parentNode.replaceChild(host, current);

			var rows = fields || [];
			rows.forEach(function (f) {
				var path = f.path || '';
				var role = f.role || 'leaf';
				var li = document.createElement('li');
				if (f.present === false) {
					li.classList.add('fg-gray');
				}
				li.setAttribute('data-schema-path', path);
				li.setAttribute('data-schema-role', role);
				li.setAttribute('data-schema-sample', f.sample || '');
				li.setAttribute('data-schema-present', f.present === false ? '0' : '1');
				li.setAttribute('data-caption', path);
				li.setAttribute('data-desc', role === 'group' ? 'GROUP' : (f.alias || ''));
				host.appendChild(li);
			});

			if (window.Metro && typeof Metro.makePlugin === 'function') {
				try {
					Metro.makePlugin(host, 'listview', { view: 'table', selectable: false });
				} catch (e) {}
			}

			host.querySelectorAll('[data-schema-path]').forEach(function (node) {
				var path = node.getAttribute('data-schema-path') || '';
				var field = null;
				rows.forEach(function (f) {
					if (!field && (f.path || '') === path) {
						field = f;
					}
				});
				if (!field) {
					return;
				}
				var desc = node.querySelector('.desc');
				if (!desc) {
					desc = document.createElement('div');
					desc.className = 'desc';
					node.appendChild(desc);
				}
				desc.innerHTML = fieldListDescHtml(field);
			});

			bindSchemaFieldEditor();
		}

		function fillKeySelect(schema) {
			var select = document.getElementById('parserkit-schema-key');
			if (!select) {
				return;
			}
			var html = '<option value="">Не выбран</option>';
			(schema.fields || []).forEach(function (f) {
				if ((f.role || 'leaf') === 'group' || !f.path) {
					return;
				}
				html += '<option value="' + escapeHtml(f.path) + '"' +
					(f.path === schema.primary_key_path ? ' selected' : '') + '>' +
					escapeHtml(f.alias || f.path) + '</option>';
			});
			select.innerHTML = html;
		}

		function fillSearchSelect(schema) {
			var select = document.getElementById('parserkit-schema-search-from');
			if (!select) {
				return;
			}
			var html = '';
			state.searchFields.forEach(function (f) {
				var selected = !schema.search_schema_prefix && (schema.search_source || 'title') === f.value;
				html += '<option value="field:' + escapeHtml(f.value) + '"' + (selected ? ' selected' : '') + '>' +
					escapeHtml(f.label || f.value) + '</option>';
			});
			state.schemas.forEach(function (other) {
				if (other.prefix === schema.prefix) {
					return;
				}
				var selected = schema.search_schema_prefix === other.prefix;
				html += '<option value="schema:' + escapeHtml(other.prefix) + '"' + (selected ? ' selected' : '') + '>Ключ схемы «' +
					escapeHtml(other.title || other.prefix) + '»</option>';
			});
			select.innerHTML = html;
		}

		function readRequestContext() {
			var proxyMode = getMetroSelect(document.getElementById('parserkit-common-proxy-mode'), 'off');
			var fixedRaw = getMetroSelect(document.getElementById('parserkit-common-proxy-fixed-id'), '');
			var fixedId = fixedRaw !== '' ? parseInt(fixedRaw, 10) : null;
			if (!fixedId || fixedId < 1) {
				fixedId = null;
			}
			state.requestContext = {
				headers: collectRequestHeaders('#parserkit-common-headers-body'),
				params: collectRequestParams('#parserkit-common-params-body').map(function (row) {
					return {
						name: row.name,
						value: row.value || '',
						source: row.source || ''
					};
				}),
				body: collectBodyRows('#parserkit-common-body-rows'),
				cookies: collectCookies('#parserkit-common-cookies-body'),
				proxy: {
					mode: proxyMode === 'fixed' || proxyMode === 'pool' ? proxyMode : 'off',
					fixed_id: fixedId
				}
			};
			return state.requestContext;
		}

		function paintRequestContext() {
			var ctx = state.requestContext || {};
			initRequestHeadersRows(ctx.headers || [], '#parserkit-common-headers-body', '#parserkit-common-header-add');
			initRequestParamsRows(
				(ctx.params || []).map(function (row) {
					return {
						name: row.name,
						mode: row.source ? 'dynamic' : 'predefined',
						value: row.value || '',
						source: row.source || ''
					};
				}),
				'#parserkit-common-params-body',
				'#parserkit-common-param-add'
			);
			initBodyRowsHost(ctx.body || [], '#parserkit-common-body-rows', '#parserkit-common-body-add');
			initRequestHeadersRows(ctx.cookies || [], '#parserkit-common-cookies-body', '#parserkit-common-cookie-add');
			var proxy = ctx.proxy || { mode: 'off', fixed_id: null };
			setMetroSelect(document.getElementById('parserkit-common-proxy-mode'), proxy.mode || 'off');
			setMetroSelect(
				document.getElementById('parserkit-common-proxy-fixed-id'),
				proxy.fixed_id ? String(proxy.fixed_id) : ''
			);
			syncCommonProxyUi();
		}

		function syncCommonProxyUi() {
			var wrap = document.getElementById('parserkit-common-proxy-fixed-wrap');
			if (!wrap) {
				return;
			}
			var mode = getMetroSelect(document.getElementById('parserkit-common-proxy-mode'), 'off');
			wrap.style.display = mode === 'fixed' ? '' : 'none';
		}

		function flushSchema() {
			var schema = activeSchema();
			if (!schema) {
				return;
			}
			schema.title = (document.getElementById('parserkit-schema-title') || {}).value || schema.title;
			if (!schema.locked && schema.kind === 'custom') {
				schema.prefix = ((document.getElementById('parserkit-schema-prefix') || {}).value || schema.prefix).trim();
				schema.cardinality = getMetroSelect(document.getElementById('parserkit-schema-cardinality'), schema.cardinality);
			}
			schema.endpoint = ((document.getElementById('parserkit-schema-endpoint') || {}).value || '').split('{key}').join('{search}');
			schema.http_method = getMetroSelect(document.getElementById('parserkit-schema-method'), 'GET');
			schema.context_mode = getMetroSelect(document.getElementById('parserkit-schema-context-mode'), schema.context_mode || 'own');
			schema.search_default = (document.getElementById('parserkit-schema-search-default') || {}).value || '';
			schema.list_node = (document.getElementById('parserkit-schema-list-node') || {}).value || '';
			schema.primary_key_path = getMetroSelect(document.getElementById('parserkit-schema-key'), '');
			var from = getMetroSelect(document.getElementById('parserkit-schema-search-from'), '');
			if (from.indexOf('schema:') === 0) {
				schema.search_schema_prefix = from.slice(7);
				schema.search_source = '';
			} else {
				schema.search_schema_prefix = '';
				schema.search_source = from.indexOf('field:') === 0 ? from.slice(6) : from;
			}
			schema.params = collectRequestParams();
			schema.headers = collectRequestHeaders();
			schema.body = collectBodyRows('#parserkit-body-rows');
			schema.fields = collectSchemaMeta();
		}

		function showSchema(prefix) {
			var schema = state.schemas[schemaIndex(prefix)];
			if (!schema) {
				return;
			}
			state.active = prefix;
			var title = document.getElementById('parserkit-schema-title');
			var prefixEl = document.getElementById('parserkit-schema-prefix');
			var card = document.getElementById('parserkit-schema-cardinality');
			var endpoint = document.getElementById('parserkit-schema-endpoint');
			var method = document.getElementById('parserkit-schema-method');
			var phrase = document.getElementById('parserkit-schema-search-default');
			var listNode = document.getElementById('parserkit-schema-list-node');
			var listWrap = document.getElementById('parserkit-list-node-wrap');
			var del = document.getElementById('parserkit-schema-delete');
			if (title) title.value = schema.title || '';
			if (prefixEl) {
				prefixEl.value = schema.prefix || '';
				prefixEl.disabled = schema.kind !== 'custom' || !!schema.locked;
			}
			if (card) {
				setMetroSelect(card, schema.cardinality === 'one' ? 'one' : 'many');
				card.disabled = schema.kind !== 'custom';
			}
			if (endpoint) endpoint.value = schema.endpoint || '';
			if (method) setMetroSelect(method, schema.http_method || 'GET');
			setMetroSelect(document.getElementById('parserkit-schema-context-mode'), schema.context_mode || 'own');
			if (phrase) phrase.value = schema.search_default || '';
			if (listNode) listNode.value = schema.list_node || '';
			if (listWrap) listWrap.style.display = schema.cardinality === 'one' ? 'none' : '';
			if (del) del.style.display = schema.prefix === 'query' ? 'none' : '';
			fillSearchSelect(schema);
			fillKeySelect(schema);
			setMetroSelect(document.getElementById('parserkit-schema-key'), schema.primary_key_path || '');
			if (schema.search_schema_prefix) {
				setMetroSelect(document.getElementById('parserkit-schema-search-from'), 'schema:' + schema.search_schema_prefix);
			} else {
				setMetroSelect(
					document.getElementById('parserkit-schema-search-from'),
					'field:' + (schema.search_source || 'title')
				);
			}
			initRequestParamsRows(schema.params || []);
			initRequestHeadersRows(schema.headers || []);
			initBodyRowsHost(schema.body || []);
			renderFieldTable(schema.fields || []);
			paintPath();
			paintKey();
			applyAcc();
		}

		function paintList(focus) {
			syncDonorZoneTabs({
				schemas: state.schemas,
				active: state.active,
				onShellTab: function () {
					flushSchema();
					readRequestContext();
				},
				onSchemaTab: function (prefix) {
					if (!prefix || prefix === state.active) {
						return;
					}
					flushSchema();
					readRequestContext();
					showSchema(prefix);
				}
			}, focus || state.active);
		}

		function authCaption(method) {
			var names = {
				bearer: 'Bearer',
				basic: 'Имя и пароль',
				query: 'Ключ в адресе',
				header: 'Свой заголовок',
				oauth2: 'OAuth2',
				body: 'Поле в теле'
			};
			return method.name || names[method.type] || method.type;
		}

		function authFields(method) {
			function line(label, attr, value, secret) {
				return '<div class="cell-md-6 mt-2"><label>' + label + '</label><input type="' + (secret ? 'password' : 'text') +
					'" data-role="input" data-auth-field="' + attr + '" value="' + escapeHtml(value || '') + '"></div>';
			}
			var html = '<input type="hidden" data-auth-field="id" value="' + escapeHtml(method.id || '') + '"><div class="row">';
			html += '<div class="cell-md-4 mt-2"><label>Тип</label><select data-auth-field="type">' +
				['bearer', 'basic', 'query', 'header', 'oauth2', 'body'].map(function (type) {
					var label = authCaption({ type: type });
					return '<option value="' + type + '"' + (method.type === type ? ' selected' : '') + '>' + label + '</option>';
				}).join('') + '</select></div>';
			html += line('Подпись', 'name', method.name, false);
			html += '</div><div class="row" data-auth-kind="bearer">' + line('Ключ', 'token', method.token, true) + '</div>';
			html += '<div class="row" data-auth-kind="basic">' + line('Имя', 'username', method.username, false) + line('Пароль', 'password', method.password, true) + '</div>';
			html += '<div class="row" data-auth-kind="query">' + line('Имя параметра', 'param_name', method.param_name, false) + line('Значение', 'param_value', method.param_value, true) + '</div>';
			html += '<div class="row" data-auth-kind="header">' + line('Имя заголовка', 'header_name', method.header_name, false) + line('Значение', 'header_value', method.header_value, true) + '</div>';
			html += '<div class="row" data-auth-kind="oauth2">' + line('Адрес выдачи ключа', 'token_url', method.token_url, false) + line('Идентификатор клиента', 'client_id', method.client_id, false) + line('Секрет клиента', 'client_secret', method.client_secret, true) + line('Область доступа', 'scope', method.scope, false) + '</div>';
			html += '<div class="row" data-auth-kind="body">' + line('Имя поля', 'field_name', method.field_name, false) + line('Значение', 'field_value', method.field_value, true) + '</div>';
			if (method.last_error) {
				html += '<div class="row mt-2" data-auth-error-row><div class="cell-md-8"><label>Ошибка запроса</label><input type="text" data-role="input" data-auth-field="last_error" value="' + escapeHtml(method.last_error) + '"></div>';
				html += '<div class="cell-md-4 flex-align-end"><button type="button" class="button small" data-auth-clear-error>Очистить</button></div></div>';
			}
			html += '<div class="mt-2"><input type="checkbox" data-auth-field="enabled"' + (method.enabled === false ? '' : ' checked') + '> Включён</div>';
			return html;
		}

		function syncAuthKinds(panel) {
			var type = (panel.querySelector('[data-auth-field="type"]') || {}).value || 'bearer';
			panel.querySelectorAll('[data-auth-kind]').forEach(function (row) {
				row.style.display = row.getAttribute('data-auth-kind') === type ? '' : 'none';
			});
		}

		function readAuth() {
			var methods = [];
			document.querySelectorAll('#parserkit-auth-list [data-auth-index]').forEach(function (panel) {
				function val(name) {
					var el = panel.querySelector('[data-auth-field="' + name + '"]');
					if (!el) {
						return '';
					}
					if (el.type === 'checkbox') {
						return el.checked;
					}
					return el.value || '';
				}
				methods.push({
					id: val('id'),
					type: val('type') || 'bearer',
					name: val('name'),
					enabled: val('enabled') !== false && val('enabled') !== '',
					last_error: val('last_error'),
					token: val('token'),
					username: val('username'),
					password: val('password'),
					param_name: val('param_name'),
					param_value: val('param_value'),
					header_name: val('header_name'),
					header_value: val('header_value'),
					field_name: val('field_name'),
					field_value: val('field_value'),
					token_url: val('token_url'),
					client_id: val('client_id'),
					client_secret: val('client_secret'),
					scope: val('scope')
				});
			});
			state.auth.methods = methods;
			var random = document.getElementById('parserkit-auth-random');
			state.auth.random = !!(random && random.checked);
		}

		function paintAuth() {
			var host = document.getElementById('parserkit-auth-list');
			if (!host) {
				return;
			}
			host.innerHTML = '';
			(state.auth.methods || []).forEach(function (method, index) {
				var panel = document.createElement('div');
				panel.className = 'mb-2';
				panel.setAttribute('data-role', 'panel');
				panel.setAttribute('data-auth-index', String(index));
				panel.setAttribute('data-title-caption', authCaption(method));
				panel.setAttribute('data-title-icon', '<span class="mif-key"></span>');
				panel.setAttribute('data-collapsible', 'true');
				panel.setAttribute('data-custom-buttons', JSON.stringify([{
					html: '<span class="mif-bin"></span>',
					cls: 'bg-transparent',
					onclick: 'parserkitAuthRemove(this)'
				}]));
				var inner = document.createElement('div');
				inner.className = 'p-2';
				inner.innerHTML = authFields(method);
				panel.appendChild(inner);
				host.appendChild(panel);
				syncAuthKinds(panel);
				if (window.Metro && Metro.makePlugin) {
					try { Metro.makePlugin(panel, 'panel'); } catch (e) {}
				}
			});
		}

		window.parserkitAuthRemove = function (el) {
			var panel = el && el.closest ? el.closest('[data-auth-index]') : null;
			if (!panel) {
				return;
			}
			readAuth();
			state.auth.methods.splice(parseInt(panel.getAttribute('data-auth-index'), 10), 1);
			paintAuth();
		};

		function accKey() {
			return 'parserkit-acc2:' + (state.donorId || 'new') + ':' + state.active;
		}

		function applyAcc() {
			var acc = document.getElementById('parserkit-schema-accordion');
			if (!acc) {
				return;
			}
			var saved = null;
			try {
				var raw = sessionStorage.getItem(accKey());
				saved = raw ? (JSON.parse(raw) || {}) : null;
			} catch (e) {
				saved = null;
			}
			var plugin = window.Metro && Metro.getPlugin ? Metro.getPlugin(acc, 'accordion') : null;
			acc.querySelectorAll(':scope > .frame').forEach(function (frame, index) {
				var name = frame.getAttribute('data-acc');
				var should = saved ? !!saved[name] : name === 'card';
				var content = frame.querySelector(':scope > .content');
				var heading = frame.querySelector(':scope > .heading');
				if (should) {
					frame.classList.add('active');
					if (heading) {
						heading.setAttribute('aria-expanded', 'true');
					}
					if (content) {
						content.style.display = '';
					}
					if (plugin) {
						try { plugin.open(index); } catch (err) {}
					}
					return;
				}
				frame.classList.remove('active');
				if (heading) {
					heading.setAttribute('aria-expanded', 'false');
				}
				if (content) {
					content.style.display = 'none';
				}
				if (plugin) {
					try { plugin.close(index); } catch (err) {}
				}
			});
		}

		function payload(extra) {
			flushSchema();
			readAuth();
			readRequestContext();
			var data = formToObject(form);
			data.auth_pool = state.auth;
			data.request_context = state.requestContext;
			data.schemas = state.schemas.map(function (schema) {
				if (!schema.context_mode) {
					schema.context_mode = 'own';
				}
				return schema;
			});
			Object.assign(data, extra || {});
			return data;
		}

		paintList();
		paintAuth();
		paintRequestContext();
		showSchema(state.active);
		bindDonorAdvancedUi();

		var proxyModeEl = document.getElementById('parserkit-common-proxy-mode');
		if (proxyModeEl && !proxyModeEl.getAttribute('data-pk-bound')) {
			proxyModeEl.setAttribute('data-pk-bound', '1');
			proxyModeEl.addEventListener('change', syncCommonProxyUi);
		}

		var cookieParseBtn = document.getElementById('parserkit-cookie-parse');
		if (cookieParseBtn && !cookieParseBtn.getAttribute('data-pk-bound')) {
			cookieParseBtn.setAttribute('data-pk-bound', '1');
			cookieParseBtn.addEventListener('click', function () {
				var paste = document.getElementById('parserkit-cookie-paste');
				var text = paste ? String(paste.value || '') : '';
				ajaxPost('donor_parse_cookies', { text: text }).then(function (res) {
					var incoming = (res && res.data && res.data.cookies) || [];
					if (!incoming.length) {
						showProbeError('Разбор не дал ни одной пары');
						return;
					}
					readRequestContext();
					state.requestContext.cookies = mergeCookiePairs(state.requestContext.cookies || [], incoming);
					initRequestHeadersRows(
						state.requestContext.cookies,
						'#parserkit-common-cookies-body',
						'#parserkit-common-cookie-add'
					);
					if (paste) {
						paste.value = '';
					}
				}).catch(function (err) {
					showProbeError(ajaxFailText(err));
				});
			});
		}

		var acc = document.getElementById('parserkit-schema-accordion');
		if (acc && !acc.getAttribute('data-pk-bound')) {
			acc.setAttribute('data-pk-bound', '1');
			acc.addEventListener('click', function (event) {
				if (!event.target.closest('.heading')) {
					return;
				}
				setTimeout(function () {
					var open = {};
					acc.querySelectorAll(':scope > .frame').forEach(function (frame) {
						open[frame.getAttribute('data-acc')] = frame.classList.contains('active');
					});
					sessionStorage.setItem(accKey(), JSON.stringify(open));
				}, 30);
			});
		}

		['parserkit-schema-endpoint', 'parserkit-schema-method', 'parserkit-schema-cardinality', 'parserkit-base-url'].forEach(function (id) {
			var el = document.getElementById(id);
			if (el) {
				el.addEventListener('input', paintPath);
				el.addEventListener('change', paintPath);
			}
		});
		var cardSelect = document.getElementById('parserkit-schema-cardinality');
		if (cardSelect && !cardSelect.getAttribute('data-pk-card-bound')) {
			cardSelect.setAttribute('data-pk-card-bound', '1');
			cardSelect.addEventListener('change', function () {
				var listWrap = document.getElementById('parserkit-list-node-wrap');
				if (listWrap) {
					listWrap.style.display = getMetroSelect(cardSelect, 'many') === 'one' ? 'none' : '';
				}
				paintPath();
			});
		}
		var keySelect = document.getElementById('parserkit-schema-key');
		if (keySelect) {
			keySelect.addEventListener('change', paintKey);
		}

		document.getElementById('parserkit-auth-list').addEventListener('change', function (event) {
			var panel = event.target.closest('[data-auth-index]');
			if (panel && event.target.getAttribute('data-auth-field') === 'type') {
				syncAuthKinds(panel);
			}
		});
		document.getElementById('parserkit-auth-list').addEventListener('click', function (event) {
			var clear = event.target.closest('[data-auth-clear-error]');
			if (clear) {
				var panel = clear.closest('[data-auth-index]');
				var input = panel ? panel.querySelector('[data-auth-field="last_error"]') : null;
				if (input) {
					input.value = '';
				}
				var row = clear.closest('[data-auth-error-row]');
				if (row) {
					row.style.display = 'none';
				}
				return;
			}
			var bin = event.target.closest('.mif-bin');
			if (!bin) {
				return;
			}
			var panel = bin.closest('[data-auth-index]');
			if (!panel) {
				return;
			}
			readAuth();
			state.auth.methods.splice(parseInt(panel.getAttribute('data-auth-index'), 10), 1);
			paintAuth();
		});

		var authAdd = document.getElementById('parserkit-auth-add');
		if (authAdd) {
			authAdd.addEventListener('click', function () {
				readAuth();
				state.auth.methods.push({ type: 'bearer', name: '', enabled: true, last_error: '' });
				paintAuth();
			});
		}

		function openNewSchemaDialog() {
			flushSchema();
			var hasSingle = schemaIndex('single') >= 0;
			metroDialogCreate({
				title: 'Новая схема запроса',
				content: '<label>Название</label><input id="parserkit-new-schema-title" data-role="input" class="w-100 mb-2" value="">' +
					'<label>Префикс</label><input id="parserkit-new-schema-prefix" data-role="input" class="w-100 mb-2" value="">' +
					'<label>Сколько записей</label><select id="parserkit-new-schema-card" class="w-100"><option value="many">Много</option><option value="one">Одна</option></select>' +
					(hasSingle ? '' : '<p class="text-small mt-2"><label><input type="checkbox" id="parserkit-new-schema-single"> Одна запись с префиксом single</label></p>'),
				actions: [
					{ text: 'Отмена', cls: 'js-dialog-close' },
					{
						text: 'Добавить',
						cls: 'primary js-dialog-close',
						onclick: function () {
							var asSingle = document.getElementById('parserkit-new-schema-single');
							var title = (document.getElementById('parserkit-new-schema-title') || {}).value || '';
							var prefix = ((document.getElementById('parserkit-new-schema-prefix') || {}).value || '').trim();
							var card = (document.getElementById('parserkit-new-schema-card') || {}).value || 'many';
							if (asSingle && asSingle.checked) {
								prefix = 'single';
								card = 'one';
								title = title || 'Одна запись';
							}
							if (!prefix) {
								return;
							}
							state.schemas.push({
								id: 0,
								kind: prefix === 'single' ? 'single' : 'custom',
								cardinality: card,
								prefix: prefix,
								title: title || prefix,
								endpoint: '',
								http_method: 'GET',
								context_mode: 'own',
								params: [],
								headers: [],
								body: [],
								search_source: prefix === 'query' ? 'title' : '',
								search_schema_prefix: prefix === 'single' ? 'query' : '',
								search_default: '',
								primary_key_path: '',
								list_node: '',
								fields: [],
								locked: false
							});
							state.active = prefix;
							paintList(prefix);
							showSchema(prefix);
						}
					}
				]
			});
		}

		var zonesBar = document.querySelector('.parserkit-zones-bar');
		if (zonesBar && !zonesBar.getAttribute('data-pk-add-bound')) {
			zonesBar.setAttribute('data-pk-add-bound', '1');
			zonesBar.addEventListener('pk-schema-add', openNewSchemaDialog);
		}

		var schemaDel = document.getElementById('parserkit-schema-delete');
		if (schemaDel) {
			schemaDel.addEventListener('click', function () {
				var schema = activeSchema();
				if (!schema || schema.prefix === 'query') {
					return;
				}
				state.schemas = state.schemas.filter(function (row) {
					return row.prefix !== schema.prefix;
				});
				state.active = 'query';
				paintList('query');
				showSchema('query');
			});
		}

		form.addEventListener('submit', function (e) {
			e.preventDefault();
			var isNew = donorFormIsNew(form);
			ajaxPost('donor_save', payload({ run_probe: 0 })).then(function (res) {
				afterDonorSave(res, isNew);
			}).catch(function (err) {
				showProbeError(ajaxFailText(err));
			});
		});

		var probeBtn = document.getElementById('parserkit-donor-probe');
		if (probeBtn && !probeBtn.disabled) {
			probeBtn.addEventListener('click', function () {
				startProbeDraft(form, { probe_prefix: state.active }, function (merge) {
					var body = payload({
						schema_merge: merge,
						probe_prefix: state.active
					});
					delete body.run_probe;
					var schema = activeSchema();
					if (schema && schema.search_default) {
						body.search_default = schema.search_default;
					}
					return body;
				});
			});
		}

		var resetBtn = document.getElementById('parserkit-reset-schema-btn');
		if (resetBtn && !resetBtn.disabled) {
			resetBtn.addEventListener('click', function () {
				metroDialogCreate({
					title: 'Сбросить схему',
					content: '<p class="m-0">Будут стёрты найденные поля, узел списка, ключ, образец и состояние опроса этой схемы запроса. Путь, метод, параметры, заголовки и тело останутся.</p>',
					actions: [
						{ text: 'Отмена', cls: 'js-dialog-close' },
						{
							text: 'Сбросить',
							cls: 'alert js-dialog-close',
							onclick: function () {
								ajaxPost('donor_save', payload({ reset_prefix: state.active, run_probe: 0 })).then(function () {
									window.location.reload();
								}).catch(function (err) {
									showProbeError(ajaxFailText(err));
								});
							}
						}
					]
				});
			});
		}
	}

	function bindDonorForm() {
		var form = document.querySelector('#parserkit-donor-form');
		if (!form) {
			return;
		}

		if (document.getElementById('parserkit-shell-json')) {
			bindDonorShell(form);
			return;
		}

		var initialParams = [];
		var paramsJson = document.querySelector('#parserkit-request-params-json');
		if (paramsJson) {
			try {
				initialParams = JSON.parse(paramsJson.textContent || '[]');
			} catch (e) {
				initialParams = [];
			}
		}
		initRequestParamsRows(initialParams);
		var initialHeaders = [];
		var headersJson = document.querySelector('#parserkit-request-headers-json');
		if (headersJson) {
			try {
				initialHeaders = JSON.parse(headersJson.textContent || '[]');
			} catch (e) {
				initialHeaders = [];
			}
		}
		initRequestHeadersRows(initialHeaders);
		var initialRecordHeaders = [];
		var recordHeadersJson = document.querySelector('#parserkit-record-headers-json');
		if (recordHeadersJson) {
			try {
				initialRecordHeaders = JSON.parse(recordHeadersJson.textContent || '[]');
			} catch (e) {
				initialRecordHeaders = [];
			}
		}
		initRequestHeadersRows(initialRecordHeaders, '#parserkit-record-headers-body', '#parserkit-record-header-add');
		bindDonorAdvancedUi();
		bindAuthPanels();
		bindSchemaFieldEditor();

		var choice = document.querySelector('#parserkit-list-node-choice');
		var listInput = document.querySelector('#parserkit-list-node');
		var customWrap = document.querySelector('#parserkit-list-node-custom-wrap');

		function syncListNodeUi() {
			if (!choice) {
				return;
			}
			var v = choice.value;
			var showCustom = v === 'custom' || v.indexOf('pick:') === 0;
			if (customWrap) {
				customWrap.style.display = showCustom ? '' : 'none';
			}
			if (listInput && v.indexOf('pick:') === 0) {
				listInput.value = v.slice(5);
			}
		}

		if (choice) {
			choice.addEventListener('change', syncListNodeUi);
			syncListNodeUi();
		}

		form.addEventListener('submit', function (e) {
			e.preventDefault();
			var terminalsInput = document.querySelector('#parserkit-schema-terminals');
			if (terminalsInput) {
				terminalsInput.value = JSON.stringify(collectSchemaTerminals());
			}
			var data = collectDonorFormPayload(form, { run_probe: false });
			var isNew = donorFormIsNew(form);
			ajaxPost('donor_save', data).then(function (res) {
				afterDonorSave(res, isNew);
			}).catch(function (err) {
				showProbeError(ajaxFailText(err));
			});
		});

		var probeBtn = document.querySelector('#parserkit-donor-probe');
		if (probeBtn) {
			probeBtn.addEventListener('click', function () {
				runDonorProbe(form, {});
			});
		}

		var rebuildBtn = document.querySelector('#parserkit-rebuild-schema-btn');
		if (rebuildBtn) {
			rebuildBtn.addEventListener('click', function () {
				runDonorProbe(form, { rebuild_schema: 1 });
			});
		}

		var resetBtn = document.querySelector('#parserkit-reset-schema-btn');
		if (resetBtn) {
			resetBtn.addEventListener('click', function () {
				metroDialogCreate({
					title: 'Сбросить схему',
					content: '<p class="m-0">Вся схема будет стёрта и собрана заново с адреса. Имена, типы, описания и отметки «последний узел» исчезнут. Если опрос не удастся, старая схема не вернётся.</p>',
					actions: [
						{ text: 'Отмена', cls: 'js-dialog-close' },
						{
							text: 'Сбросить и опросить',
							cls: 'alert js-dialog-close',
							onclick: function () {
								closeRuntimeDialogs();
								document.querySelectorAll('#parserkit-schema-table [data-schema-path]').forEach(function (tr) {
									tr.remove();
								});
								runDonorProbe(form, {});
							}
						}
					]
				});
			});
		}

		form.pkApplyFile = function (file) {
			applyDonorFile(form, file);
		};
	}

	function downloadJson(filename, obj) {
		var blob = new Blob([JSON.stringify(obj, null, 2)], { type: 'application/json' });
		var link = document.createElement('a');
		link.href = URL.createObjectURL(blob);
		link.download = filename || 'config.json';
		document.body.appendChild(link);
		link.click();
		link.remove();
		URL.revokeObjectURL(link.href);
	}

	function ajaxFailText(err) {
		if (err && err.error && err.error.message) {
			return String(err.error.message);
		}
		if (err && err.message) {
			return String(err.message);
		}
		return 'Сеть или сервер недоступен';
	}

	function showProbeError(text) {
		var message = String(text || 'Запрос к источнику не выполнен');
		var box = document.getElementById('parserkit-probe-error');
		if (!box) {
			box = document.createElement('div');
			box.id = 'parserkit-probe-error';
			box.className = 'remark alert mb-4';
			var form = document.getElementById('parserkit-donor-form');
			if (form && form.parentNode) {
				form.parentNode.insertBefore(box, form);
			}
		}
		box.style.display = '';
		box.textContent = message;
		box.scrollIntoView({ block: 'nearest' });
		showConfigError(message);
	}

	function donorSaveFailed(res) {
		var data = (res && res.data) || {};
		if (!res || res.success === false) {
			return true;
		}
		if (data.probe_error) {
			return true;
		}
		return data.last_probe_status === 'error';
	}

	function afterDonorSave(res, isNew) {
		if (donorSaveFailed(res)) {
			var data = (res && res.data) || {};
			showProbeError(data.probe_error || ajaxFailText(res));
			return;
		}
		if (res.data && res.data.id && isNew) {
			window.location.href = '?mod=parserkit&action=edit_donor&id=' + res.data.id;
			return;
		}
		window.location.reload();
	}

	function reloadUnlessError(res) {
		if (!res || res.success === false) {
			showConfigError(ajaxFailText(res));
			return;
		}
		window.location.reload();
	}

	function showConfigError(text) {
		metroDialogCreate({
			title: 'Ошибка',
			content: '<p class="m-0">' + escapeHtml(text || 'Не вышло') + '</p>',
			closeButton: true
		});
	}

	function askYes(title, text, onYes) {
		metroDialogCreate({
			title: title,
			content: '<p class="m-0">' + escapeHtml(text) + '</p>',
			closeButton: true,
			defaultActions: false,
			removeOnClose: true,
			customButtons: [
				{ text: 'Отмена', cls: 'js-dialog-close' },
				{
					text: 'Да',
					cls: 'primary',
					onclick: function () {
						closeRuntimeDialogs();
						if (typeof onYes === 'function') {
							onYes();
						}
					}
				}
			]
		});
	}

	function pickConfigFile(onFile) {
		var input = document.getElementById('parserkit-config-file');
		if (!input) {
			input = document.createElement('input');
			input.type = 'file';
			input.accept = 'application/json,.json';
			input.id = 'parserkit-config-file';
			input.hidden = true;
			document.body.appendChild(input);
		}
		input.value = '';
		input.onchange = function () {
			var file = input.files && input.files[0];
			if (!file) {
				return;
			}
			var reader = new FileReader();
			reader.onload = function () {
				try {
					onFile(JSON.parse(String(reader.result || '')));
				} catch (err) {
					showConfigError('Файл не разобрать');
				}
			};
			reader.readAsText(file);
		};
		input.click();
	}

	function schemaRowHtml(field) {
		var dtype = field.data_type || 'string';
		var role = field.role === 'group' ? 'group' : 'leaf';
		var present = field.present === false || field.present === 0 || field.present === '0' ? '0' : '1';
		var options = DATA_TYPES.map(function (typeName) {
			return '<option value="' + typeName + '"' + (typeName === dtype ? ' selected' : '') + '>' + typeName + '</option>';
		}).join('');
		var terminal = role === 'group'
			? '<input type="checkbox" data-role="checkbox" data-style="2" data-schema-terminal value="1"' +
				(field.is_terminal ? ' checked' : '') + ' data-caption="Обрезать потомков">'
			: '—';
		var source = field.source_path || '';
		var code = source
			? '<code data-role="hint" data-hint-position="top" data-hint-text="' + escapeHtml(source) + '">' + escapeHtml(field.path || '') + '</code>'
			: '<code>' + escapeHtml(field.path || '') + '</code>';
		return '<tr class="' + (present === '0' ? 'fg-gray' : '') + '" data-schema-path="' + escapeHtml(field.path || '') +
			'" data-schema-role="' + role + '" data-schema-sample="' + escapeHtml(field.sample || '') +
			'" data-schema-present="' + present + '"><td>' + code +
			'<small class="d-block mt-1 pk-schema-meta"><span class="pk-schema-alias-line"><span class="mif-git-fork"></span><span data-schema-alias-text>' +
			escapeHtml(field.alias || '') + '</span><button type="button" class="button square mini link pk-schema-edit" title="Имя и описание"><span class="mif-pencil"></span></button><button type="button" class="button square mini link pk-schema-drop" title="Убрать путь"><span class="mif-cross"></span></button></span><span class="pk-schema-desc-line"><span class="mif-quote1"></span><span data-schema-description-text>' +
			escapeHtml(field.description || '') + '</span></span><input type="hidden" data-schema-alias value="' +
			escapeHtml(field.alias || '') + '"><input type="hidden" data-schema-description value="' +
			escapeHtml(field.description || '') + '"></small></td><td><select data-schema-type data-role="select">' +
			options + '</select></td><td>' + escapeHtml(role) + '</td><td class="text-small">' +
			escapeHtml(field.sample || '') + '</td><td>' + (present === '1' ? 'Да' : 'Нет') + '</td><td>' + terminal + '</td></tr>';
	}

	function ensureSchemaTable() {
		var table = document.querySelector('#parserkit-schema-table');
		if (table) {
			return table;
		}
		var host = document.querySelector('#parserkit-donor-form');
		if (!host || !host.parentNode) {
			return null;
		}
		var wrap = document.createElement('div');
		wrap.innerHTML =
			'<h5 class="mt-3">Обнаруженные поля</h5>' +
			'<details class="mb-3">' +
			'<summary>Что значат list и group</summary>' +
			'<p class="text-small text-muted mt-2 mb-1"><strong>list</strong> в колонке «Тип» — здесь несколько однотипных записей подряд. В шаблоне по ним проходят циклом.</p>' +
			'<p class="text-small text-muted mb-0"><strong>group</strong> в колонке «Роль» — это не готовое значение, а папка с вложенными полями. Своего текста у строки нет. У такой строки можно отметить «Обрезать потомков».</p>' +
			'</details>' +
			'<table class="table striped table-border" id="parserkit-schema-table">' +
			'<thead><tr><th>Путь</th><th>Тип</th><th>Роль</th><th>Пример</th><th>Актуально</th><th>Последний узел</th></tr></thead>' +
			'<tbody></tbody></table>';
		host.parentNode.insertBefore(wrap, host.nextSibling);
		bindSchemaFieldEditor();
		return document.querySelector('#parserkit-schema-table');
	}

	function metroSelectPlugin(el) {
		if (!el || !window.Metro || typeof Metro.getPlugin !== 'function') {
			return null;
		}
		return Metro.getPlugin(el, 'select');
	}

	function setMetroSelect(el, value) {
		if (!el || value === undefined || value === null) {
			return;
		}
		var next = String(value);
		el.value = next;
		var plugin = metroSelectPlugin(el);
		if (plugin && typeof plugin.val === 'function') {
			plugin.val(next);
			return;
		}
		el.dispatchEvent(new Event('change', { bubbles: true }));
	}

	function getMetroSelect(el, fallback) {
		if (!el) {
			return fallback || '';
		}
		var plugin = metroSelectPlugin(el);
		if (plugin && typeof plugin.val === 'function') {
			var picked = plugin.val();
			if (Array.isArray(picked)) {
				picked = picked[0];
			}
			if (picked !== undefined && picked !== null && String(picked) !== '') {
				return String(picked);
			}
		}
		return el.value || fallback || '';
	}

	function setInput(selector, value) {
		var el = document.querySelector(selector);
		if (!el || value === undefined || value === null) {
			return;
		}
		if (el.tagName === 'SELECT') {
			setMetroSelect(el, value);
			return;
		}
		el.value = value;
	}

	function importNote(text) {
		var note = document.getElementById('parserkit-import-note');
		if (!text) {
			if (note) {
				note.remove();
			}
			return;
		}
		if (!note) {
			note = document.createElement('div');
			note.id = 'parserkit-import-note';
			note.className = 'remark warning mb-4';
			var form = document.querySelector('#parserkit-donor-form, #parserkit-template-form');
			if (form && form.parentNode) {
				form.parentNode.insertBefore(note, form);
			}
		}
		note.textContent = text;
	}

	function applyDonorFile(form, file) {
		if (!file || file.kind !== 'parserkit-donor') {
			showConfigError('Нужен файл донора');
			return;
		}
		setInput('#parserkit-donor-form [name="name"]', file.name || '');
		setInput('#parserkit-donor-form [name="url"]', file.url || '');
		setInput('#parserkit-donor-form [name="record_url"]', file.record_url || '');
		setInput('#parserkit-search-default', file.search_default || '');
		setInput('#parserkit-search-source', file.search_source || 'title');
		if (window.Metro && typeof Metro.getPlugin === 'function') {
			var sourceSelect = Metro.getPlugin('#parserkit-search-source', 'select');
			if (sourceSelect && sourceSelect.val) {
				sourceSelect.val(file.search_source || 'title');
			}
		}
		var active = form.querySelector('[name="active"]');
		if (active) {
			active.checked = file.active !== false;
		}
		var allowAll = form.querySelector('[name="allow_all_records"]');
		if (allowAll) {
			allowAll.checked = file.allow_all_records === true;
		}
		var choice = document.querySelector('#parserkit-list-node-choice');
		var listInput = document.querySelector('#parserkit-list-node');
		if (choice) {
			if (file.list_node === null || file.list_node === undefined) {
				choice.value = 'auto';
			} else if (String(file.list_node) === '') {
				choice.value = 'root';
			} else {
				choice.value = 'custom';
				if (listInput) {
					listInput.value = file.list_node;
				}
			}
			choice.dispatchEvent(new Event('change'));
		}
		initRequestParamsRows(Array.isArray(file.request_params) ? file.request_params : []);
		initRequestHeadersRows(Array.isArray(file.request_headers) ? file.request_headers : []);
		initRequestHeadersRows(
			Array.isArray(file.record_request_headers) ? file.record_request_headers : [],
			'#parserkit-record-headers-body',
			'#parserkit-record-header-add'
		);
		setInput('#parserkit-http-method', file.http_method === 'POST' ? 'POST' : 'GET');
		setInput('#parserkit-request-body', file.request_body || '');
		setInput('#parserkit-record-http-method', file.record_http_method === 'POST' ? 'POST' : 'GET');
		setInput('#parserkit-record-request-body', file.record_request_body || '');
		setInput('#parserkit-ua-mode', file.user_agent_mode || 'fixed');
		setInput('#parserkit-ua-custom', file.user_agent_custom || '');
		var httpMethod = document.querySelector('#parserkit-http-method');
		if (httpMethod) {
			httpMethod.dispatchEvent(new Event('change'));
		}
		var uaModeEl = document.querySelector('#parserkit-ua-mode');
		if (uaModeEl) {
			uaModeEl.dispatchEvent(new Event('change'));
		}
		var auth = file.auth || {};
		setInput('#parserkit-auth-type', auth.type || 'none');
		setInput('#parserkit-auth-username', auth.username || '');
		setInput('#parserkit-auth-param-name', auth.param_name || '');
		setInput('#parserkit-auth-header-name', auth.header_name || '');
		setInput('#parserkit-auth-token-url', auth.token_url || '');
		setInput('#parserkit-auth-client-id', auth.client_id || '');
		setInput('#parserkit-auth-scope', auth.scope || '');
		var authType = document.querySelector('#parserkit-auth-type');
		if (authType) {
			authType.dispatchEvent(new Event('change'));
		}
		var table = ensureSchemaTable();
		if (table && table.querySelector('tbody') && Array.isArray(file.schema)) {
			var body = table.querySelector('tbody');
			body.innerHTML = file.schema.map(schemaRowHtml).join('');
			body.querySelectorAll('[data-role="hint"]').forEach(function (el) {
				if (el.getAttribute('data-role-hint')) {
					return;
				}
				if (window.Metro && typeof Metro.makePlugin === 'function') {
					Metro.makePlugin(el, 'hint');
				}
			});
			bindSchemaFieldEditor();
		}
		importNote('Файл подставлен в форму. Ключ доступа не менялся. Сохраните карточку, чтобы записать.');
	}

	function applyTemplateFile(form, file, hooks) {
		if (!file || file.kind !== 'parserkit-template') {
			showConfigError('Нужен файл шаблона');
			return;
		}
		setInput('#parserkit-template-form [name="name"]', file.name || '');
		setInput('#parserkit-template-form [name="list_label_expr"]', file.list_label_expr || '');
		setInput('#parserkit-template-form [name="condition_relation"]', file.condition_relation || 'and');
		setInput('#parserkit-template-form [name="primary_key_path"]', file.primary_key_path || '');
		var active = form.querySelector('[name="active"]');
		if (active) {
			active.checked = file.active !== false;
		}
		var types = String(file.template_type || '').split(',');
		form.querySelectorAll('[name="template_type[]"] option').forEach(function (opt) {
			opt.selected = types.indexOf(opt.value) !== -1;
		});
		var donorSel = document.querySelector('#parserkit-donor-select');
		var wanted = String(file.donor_name || '').trim();
		var found = false;
		if (donorSel && wanted) {
			Array.prototype.forEach.call(donorSel.options, function (opt) {
				if (opt.textContent.trim() === wanted) {
					donorSel.value = opt.value;
					found = true;
				}
			});
		}
		importNote(found || !wanted ? '' : 'Донора «' + wanted + '» нет. Выберите донора сами.');
		var graph = file.field_graph || {};
		if (!Array.isArray(graph.mappings)) {
			graph.mappings = [];
		}
		TemplateModel.graph = graph;
		if (hooks && typeof hooks.renderTable === 'function') {
			hooks.renderTable();
		}
		if (hooks && hooks.condRoot) {
			hooks.condRoot.innerHTML = '';
			(Array.isArray(file.condition) ? file.condition : []).forEach(function (cond) {
				hooks.addCond(cond);
			});
		}
	}

	function askImportDonor(donors, onPick) {
		var opts = (donors || []).map(function (row) {
			return '<option value="' + escapeHtml(row.id) + '">' + escapeHtml(row.name) + '</option>';
		}).join('');
		if (!opts) {
			showConfigError('Нет донора, к которому можно привязать шаблон');
			return;
		}
		metroDialogCreate({
			title: 'Выберите донора',
			content: '<p>Донора из файла на сайте нет. Укажите, к кому привязать шаблон.</p><select id="pk-import-donor" class="metro-input" style="width:100%">' + opts + '</select>',
			closeButton: true,
			defaultActions: false,
			removeOnClose: true,
			customButtons: [
				{ text: 'Отмена', cls: 'js-dialog-close' },
				{
					text: 'Продолжить',
					cls: 'primary',
					onclick: function () {
						var sel = document.getElementById('pk-import-donor');
						var val = sel ? sel.value : '';
						closeRuntimeDialogs();
						if (val && typeof onPick === 'function') {
							onPick(val);
						}
					}
				}
			]
		});
	}

	function postImport(kind, mode, id, file, donorId) {
		ajaxPost(kind + '_import', {
			mode: mode,
			id: id,
			donor_id: donorId || 0,
			config: file
		}).then(function (res) {
			var data = (res && res.data) || {};
			if (data.need_donor) {
				askImportDonor(data.donors || [], function (picked) {
					postImport(kind, mode, id, file, picked);
				});
				return;
			}
			reloadUnlessError(res);
		}).catch(function (err) {
			showConfigError(ajaxFailText(err));
		});
	}

	function bindListActions() {
		document.addEventListener('click', function (e) {
			var t = e.target.closest('[data-pk-delete],[data-pk-toggle],[data-pk-copy],[data-pk-export],[data-pk-import]');
			if (!t) {
				return;
			}
			e.preventDefault();
			var id = t.getAttribute('data-id');
			if (t.hasAttribute('data-pk-delete')) {
				var kind = t.getAttribute('data-pk-delete');
				askYes('Удалить', 'Удалить эту запись?', function () {
					ajaxPost(kind + '_delete', { id: id }).then(reloadUnlessError).catch(function (err) {
						showConfigError(ajaxFailText(err));
					});
				});
			}
			if (t.hasAttribute('data-pk-toggle')) {
				ajaxPost(t.getAttribute('data-pk-toggle') + '_toggle', { id: id }).then(reloadUnlessError).catch(function (err) {
					showConfigError(ajaxFailText(err));
				});
			}
			if (t.hasAttribute('data-pk-copy')) {
				var name = window.prompt('Новое имя копии');
				if (!name) {
					return;
				}
				ajaxPost('template_copy', { id: id, name: name }).then(reloadUnlessError).catch(function (err) {
					showConfigError(ajaxFailText(err));
				});
			}
			if (t.hasAttribute('data-pk-export')) {
				ajaxPost(t.getAttribute('data-pk-export') + '_export', { id: id }).then(function (res) {
					if (!res || !res.data || !res.data.file) {
						showConfigError('Не удалось выгрузить');
						return;
					}
					downloadJson(res.data.filename, res.data.file);
				});
			}
			if (t.hasAttribute('data-pk-import')) {
				var importKind = t.getAttribute('data-pk-import');
				var mode = t.getAttribute('data-pk-import-mode') || 'create';
				var openFile = function () {
					pickConfigFile(function (file) {
						if (mode === 'form') {
							var form = document.querySelector(importKind === 'donor' ? '#parserkit-donor-form' : '#parserkit-template-form');
							if (form && typeof form.pkApplyFile === 'function') {
								form.pkApplyFile(file);
							}
							return;
						}
						postImport(importKind, mode, id, file, 0);
					});
				};
				if (mode === 'replace') {
					askYes('Заменить', 'Текущие настройки этой записи будут заменены файлом. Ключ доступа останется.', openFile);
				} else {
					openFile();
				}
			}
		});
	}

	function readControl(el) {
		if (!el) {
			return '';
		}
		if (typeof tinymce !== 'undefined' && el.id && tinymce.get(el.id)) {
			return tinymce.get(el.id).getContent() || '';
		}
		if (el.type === 'checkbox') {
			return el.checked ? '1' : '';
		}
		if (el.tagName === 'SELECT') {
			var picked = [];
			Array.prototype.forEach.call(el.options, function (opt) {
				if (opt.selected && opt.value !== '') {
					picked.push(opt.value);
				}
			});
			return picked.join(',');
		}
		return el.value || '';
	}

	function formFields() {
		var fields = {};
		['title', 'short_story', 'full_story', 'tags', 'keywords', 'descr', 'alt_name'].forEach(function (id) {
			var el = fieldElement(id);
			if (el) {
				fields[id] = readControl(el);
			}
		});
		var cat = document.getElementById('category') || document.querySelector('[name="category[]"]') || document.querySelector('[name="category"]');
		if (cat) {
			fields.category = readControl(cat);
		}
		var seen = {};
		document.querySelectorAll('[id^="xf_"]').forEach(function (el) {
			var name = el.id.slice(3);
			if (!name || seen[name]) {
				return;
			}
			seen[name] = true;
			fields['xfields.' + name] = readControl(el);
		});
		return fields;
	}

	function newsContext() {
		var fields = formFields();
		return {
			event: (document.body.getAttribute('data-news-event') || 'addnews'),
			category: fields.category || '',
			xfields: '',
			fields: fields
		};
	}

	function setFieldValue(name, value) {
		var el = fieldElement(name);
		if (!el) {
			return;
		}
		writeFieldValue(el, value);
	}

	function fieldElement(name) {
		if (name === 'category') {
			return document.getElementById('category') ||
				document.querySelector('[name="category[]"]') ||
				document.querySelector('[name="category"]');
		}
		if (name.indexOf('xfields.') === 0) {
			var xf = name.slice(8);
			return document.getElementById('xf_' + xf) ||
				document.querySelector('[name="xfield[' + xf + ']"]') ||
				document.querySelector('[name="xfield[' + xf + '][]"]');
		}
		return document.getElementById(name) || document.querySelector('[name="' + name + '"]');
	}

	function writeFieldValue(el, value) {
		var text = value == null ? '' : String(value);
		if (el.type === 'checkbox') {
			el.checked = text === '1' || text === 'yes' || text === 'on' || text === 'true';
			if (window.jQuery) {
				jQuery(el).trigger('change');
			}
			return;
		}
		if (el.tagName === 'SELECT') {
			var parts = text.split(',');
			var i;
			for (i = 0; i < parts.length; i++) {
				parts[i] = parts[i].replace(/^\s+|\s+$/g, '');
			}
			Array.prototype.forEach.call(el.options, function (opt) {
				opt.selected = parts.indexOf(opt.value) !== -1 || parts.indexOf(opt.text) !== -1;
			});
			if (window.jQuery) {
				var $el = jQuery(el);
				$el.trigger('change');
				try {
					if ($el.data('chosen')) {
						$el.trigger('chosen:updated');
					}
					if ($el.data('selectpicker')) {
						$el.selectpicker('refresh');
					}
				} catch (e) {}
			}
			return;
		}
		el.value = text;
		if (typeof tinymce !== 'undefined' && el.id && tinymce.get(el.id)) {
			tinymce.get(el.id).setContent(text);
		}
		if (window.jQuery && (el.getAttribute('data-rel') === 'links' || el.id === 'tags')) {
			try {
				jQuery(el).tokenfield('setTokens', text);
			} catch (e) {}
		}
		if (el.id && el.id.indexOf('xf_') === 0) {
			var fileBox = document.getElementById('uploadedfile_' + el.id.slice(3));
			if (fileBox && text) {
				var fileParts = text.split(',');
				var fileHtml = '';
				var fileIndex;
				for (fileIndex = 0; fileIndex < fileParts.length; fileIndex++) {
					var filePath = fileParts[fileIndex].split('|')[0].replace(/^\s+|\s+$/g, '');
					if (!filePath) {
						continue;
					}
					var fileSrc = filePath.indexOf('http://') === 0 || filePath.indexOf('https://') === 0
						? filePath
						: ('/' + filePath.replace(/^\/+/, ''));
					fileHtml += '<div class="file-preview-card uploadedfile"><div class="file-content"><img src="' + fileSrc.replace(/"/g, '&quot;') + '" class="file-preview-image" alt=""></div></div>';
				}
				if (fileHtml) {
					fileBox.innerHTML = fileHtml;
					var fileName = el.id.slice(3);
					var fileBtn = document.getElementById('upload_button_' + fileName);
					if (fileBtn) {
						fileBtn.setAttribute('disabled', 'disabled');
					}
					if (window.file_uploaders && window.file_uploaders[fileName] && window.file_uploaders[fileName].disableBrowse) {
						try {
							window.file_uploaders[fileName].disableBrowse(true);
						} catch (e2) {}
					}
				}
			}
		}
	}

	function bindNewsFill() {
		var panel = document.querySelector('#parserkit-news-panel');
		if (!panel || panel.getAttribute('data-pk-bound') || !window.DevCraft || !DevCraft.Ajax) {
			return;
		}
		var donorSel = document.querySelector('#parserkit-fill-donor');
		var tplSel = document.querySelector('#parserkit-fill-template');
		var recSel = document.querySelector('#parserkit-fill-record');
		var status = document.querySelector('#parserkit-fill-status');
		var loader = document.querySelector('#parserkit-fill-loader');
		var busy = 0;

		function setBusy(on) {
			busy += on ? 1 : -1;
			if (busy < 0) {
				busy = 0;
			}
			if (loader) {
				loader.hidden = busy === 0;
			}
		}

		function resetRecords() {
			recSel.innerHTML = '<option value="">— Запись —</option>';
			syncAllButton();
		}

		function donorAllowsAll() {
			var opt = donorSel.options[donorSel.selectedIndex];
			return !!(opt && opt.getAttribute('data-allow-all') === '1');
		}

		function syncAllButton() {
			var btn = document.getElementById('parserkit-fill-all');
			if (!btn) {
				return;
			}
			if (!donorAllowsAll()) {
				btn.hidden = true;
				btn.disabled = true;
				return;
			}
			btn.hidden = false;
			var has = false;
			Array.prototype.forEach.call(recSel.options, function (opt) {
				if (opt.value) {
					has = true;
				}
			});
			btn.disabled = !has;
		}

		function track(promise) {
			setBusy(true);
			return promise.finally(function () {
				setBusy(false);
			});
		}

		track(ajaxPost('fill_donors', {})).then(function (res) {
			var items = (res && res.data && res.data.items) || [];
			items.forEach(function (it) {
				var o = document.createElement('option');
				o.value = it.id;
				o.textContent = it.name;
				if (it.needs_search) {
					o.setAttribute('data-needs-search', '1');
				}
				o.setAttribute('data-search-source', it.search_source || 'title');
				o.setAttribute('data-search-label', it.search_label || 'Заголовок');
				if (it.allow_all_records) {
					o.setAttribute('data-allow-all', '1');
				}
				donorSel.appendChild(o);
			});
		});

		var templateReloadTimer = null;

		function applyTemplateOptions(res, keepSelection) {
			var prev = keepSelection ? tplSel.value : '';
			tplSel.innerHTML = '<option value="">— Шаблон —</option>';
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
			if (keepSelection && prev) {
				var found = false;
				Array.prototype.forEach.call(tplSel.options, function (opt) {
					if (String(opt.value) === String(prev)) {
						opt.selected = true;
						found = true;
					}
				});
				if (!found) {
					resetRecords();
				}
				return;
			}
			if (tplSel.value) {
				loadRecords();
			} else {
				resetRecords();
			}
		}

		function loadTemplates(opts) {
			opts = opts || {};
			var keepSelection = !!opts.keepSelection;
			if (!donorSel.value) {
				tplSel.innerHTML = '<option value="">— Шаблон —</option>';
				resetRecords();
				return;
			}
			track(ajaxPost('fill_templates', {
				donor_id: donorSel.value,
				news_context: newsContext()
			}).then(function (res) {
				applyTemplateOptions(res, keepSelection);
			}));
		}

		function scheduleTemplateReload() {
			if (!donorSel.value) {
				return;
			}
			if (templateReloadTimer) {
				clearTimeout(templateReloadTimer);
			}
			templateReloadTimer = setTimeout(function () {
				templateReloadTimer = null;
				loadTemplates({ keepSelection: true });
			}, 300);
		}

		function bindTemplateFieldWatchers() {
			var titleEl = fieldElement('title');
			if (titleEl && !titleEl.getAttribute('data-pk-tpl-watch')) {
				titleEl.setAttribute('data-pk-tpl-watch', '1');
				titleEl.addEventListener('input', scheduleTemplateReload);
				titleEl.addEventListener('change', scheduleTemplateReload);
			}
			var cat = document.getElementById('category') ||
				document.querySelector('[name="category[]"]') ||
				document.querySelector('[name="category"]');
			if (cat && !cat.getAttribute('data-pk-tpl-watch')) {
				cat.setAttribute('data-pk-tpl-watch', '1');
				cat.addEventListener('change', scheduleTemplateReload);
			}
			document.querySelectorAll('[id^="xf_"]').forEach(function (el) {
				if (el.getAttribute('data-pk-tpl-watch')) {
					return;
				}
				el.setAttribute('data-pk-tpl-watch', '1');
				el.addEventListener('input', scheduleTemplateReload);
				el.addEventListener('change', scheduleTemplateReload);
			});
		}

		donorSel.addEventListener('change', function () {
			tplSel.innerHTML = '<option value="">— Шаблон —</option>';
			resetRecords();
			if (!donorSel.value) {
				return;
			}
			loadTemplates({ keepSelection: false });
		});

		bindTemplateFieldWatchers();

		function plainFieldText(html) {
			var doc = new DOMParser().parseFromString(String(html || ''), 'text/html');
			return String(doc.body.textContent || '').replace(/\s+/g, ' ').trim();
		}

		function searchFromDonor() {
			var opt = donorSel.options[donorSel.selectedIndex];
			var source = (opt && opt.getAttribute('data-search-source')) || 'title';
			var text = readControl(fieldElement(source));
			if (source === 'short_story' || source === 'full_story') {
				text = plainFieldText(text);
			}
			return String(text || '').trim();
		}

		function searchFieldLabel() {
			var opt = donorSel.options[donorSel.selectedIndex];
			return (opt && opt.getAttribute('data-search-label')) || 'Заголовок';
		}

		function loadRecords() {
			if (!donorSel.value || !tplSel.value) {
				status.textContent = 'Выберите донора и шаблон';
				return;
			}
			var opt = donorSel.options[donorSel.selectedIndex];
			var search = searchFromDonor();
			if (opt && opt.getAttribute('data-needs-search') === '1' && !search) {
				resetRecords();
				status.textContent = 'Заполните поле «' + searchFieldLabel() + '»';
				return;
			}
			status.className = 'text-muted';
			status.textContent = 'Загрузка…';
			track(ajaxPost('fill_list', {
				donor_id: donorSel.value,
				template_id: tplSel.value,
				search: search,
				form_fields: formFields()
			})).then(function (res) {
				resetRecords();
				var records = (res && res.data && res.data.records) || [];
				if (!records.length) {
					status.textContent = 'Записей нет';
					return;
				}
				records.forEach(function (r) {
					var o = document.createElement('option');
					o.value = r.key;
					o.textContent = Object.prototype.hasOwnProperty.call(r, 'title') ? r.title : r.key;
					recSel.appendChild(o);
				});
				status.textContent = records.length + ' записей';
				syncAllButton();
			}).catch(function (err) {
				status.className = 'fg-red';
				status.textContent = (err && err.message) || 'Ошибка списка';
			});
		}

		tplSel.addEventListener('change', function () {
			resetRecords();
			if (!tplSel.value) {
				return;
			}
			loadRecords();
		});

		document.querySelector('#parserkit-fill-list').addEventListener('click', loadRecords);

		var fillRows = [];
		var fileQueue = [];
		var fileActive = 0;
		var fillStatusLabel = {
			written: 'Записано',
			conflict: 'В форме другое значение',
			empty: 'Разбор дал пусто',
			pending: 'Загружается…',
			error: 'Ошибка',
			kept: 'Оставлено'
		};
		var fillStatusOrder = { conflict: 0, pending: 1, error: 2, empty: 3, written: 4, kept: 5 };

		function paintFillReport() {
			var box = document.getElementById('parserkit-fill-report');
			var host = document.getElementById('parserkit-fill-rows');
			var bulk = document.getElementById('parserkit-fill-bulk');
			if (!box || !host) {
				return;
			}
			box.hidden = false;
			var list = fillRows.slice().sort(function (a, b) {
				return (fillStatusOrder[a.status] || 9) - (fillStatusOrder[b.status] || 9);
			});
			host.innerHTML = '';
			var conflicts = 0;
			list.forEach(function (row) {
				if (row.status === 'conflict') {
					conflicts += 1;
				}
				host.appendChild(fillRowEl(row));
			});
			if (bulk) {
				bulk.hidden = conflicts === 0;
			}
		}

		function fillRowEl(row) {
			var div = document.createElement('div');
			div.className = 'pk-fill-row' + (row.status === 'error' ? ' is-error' : '');
			var main = document.createElement('div');
			var title = document.createElement('strong');
			title.textContent = row.label || row.target;
			var note = document.createElement('div');
			note.className = 'pk-fill-note';
			note.textContent = fillStatusLabel[row.status] || row.status;
			if (row.detail) {
				note.textContent += ' — ' + row.detail;
			}
			main.appendChild(title);
			main.appendChild(note);
			div.appendChild(main);
			if (row.status === 'conflict') {
				var actions = document.createElement('div');
				actions.className = 'pk-fill-actions';
				actions.appendChild(fillBtn('Заменить', function () { replaceFillRow(row); }));
				actions.appendChild(fillBtn('Оставить', function () { keepFillRow(row); }));
				div.appendChild(actions);
			}
			return div;
		}

		function fillBtn(text, onClick) {
			var button = document.createElement('button');
			button.type = 'button';
			button.className = 'btn btn-default btn-sm';
			button.textContent = text;
			button.addEventListener('click', onClick);
			return button;
		}

		function replaceFillRow(row) {
			if (row.file) {
				row.status = 'pending';
				row.detail = '';
				paintFillReport();
				enqueueFillFile(row);
				return;
			}
			setFieldValue(row.target, row.proposed || '');
			row.status = 'written';
			row.detail = '';
			paintFillReport();
		}

		function keepFillRow(row) {
			row.status = 'kept';
			paintFillReport();
		}

		function enqueueFillFile(row) {
			fileQueue.push(row);
			pumpFillFiles();
		}

		function startFillFile(row) {
			fileActive += 1;
			track(ajaxPost('fill_store_file', {
				target: row.target,
				value: row.proposed || '',
				news_context: newsContext()
			})).then(function (res) {
				var data = (res && res.data) || {};
				setFieldValue(row.target, data.value || '');
				row.status = 'written';
				row.detail = '';
			}).catch(function (err) {
				row.status = 'error';
				row.detail = (err && err.message) || 'Файл не сохранён';
			}).finally(function () {
				fileActive -= 1;
				paintFillReport();
				pumpFillFiles();
			});
		}

		function pumpFillFiles() {
			while (fileActive < 3 && fileQueue.length) {
				startFillFile(fileQueue.shift());
			}
		}

		var replaceAllBtn = document.getElementById('parserkit-fill-replace-all');
		var keepAllBtn = document.getElementById('parserkit-fill-keep-all');
		if (replaceAllBtn) {
			replaceAllBtn.addEventListener('click', function () {
				fillRows.forEach(function (row) {
					if (row.status !== 'conflict') {
						return;
					}
					if (row.file) {
						row.status = 'pending';
						row.detail = '';
						enqueueFillFile(row);
						return;
					}
					setFieldValue(row.target, row.proposed || '');
					row.status = 'written';
				});
				paintFillReport();
			});
		}
		if (keepAllBtn) {
			keepAllBtn.addEventListener('click', function () {
				fillRows.forEach(function (row) {
					if (row.status === 'conflict') {
						row.status = 'kept';
					}
				});
				paintFillReport();
			});
		}

		document.querySelector('#parserkit-fill-apply').addEventListener('click', function () {
			if (!donorSel.value || !tplSel.value || !recSel.value) {
				status.textContent = 'Выберите запись';
				return;
			}
			var snapshot = formFields();
			applyFill({
				donor_id: donorSel.value,
				template_id: tplSel.value,
				key: recSel.value,
				search: searchFromDonor(),
				form_snapshot: snapshot,
				form_fields: snapshot,
				news_context: newsContext()
			});
		});

		var allBtn = document.getElementById('parserkit-fill-all');
		if (allBtn) {
			allBtn.addEventListener('click', function () {
				if (!donorSel.value || !tplSel.value || !donorAllowsAll()) {
					return;
				}
				var snapshot = formFields();
				applyFill({
					donor_id: donorSel.value,
					template_id: tplSel.value,
					scope: 'all',
					search: searchFromDonor(),
					form_snapshot: snapshot,
					form_fields: snapshot,
					news_context: newsContext()
				});
			});
		}

		function applyFill(payload) {
			track(ajaxPost('fill_apply', payload)).then(function (res) {
				var data = (res && res.data) || {};
				var draft = data.draft || {};
				Object.keys(draft).forEach(function (k) {
					setFieldValue(k, draft[k]);
				});
				fillRows = data.rows || [];
				var report = document.getElementById('parserkit-fill-report');
				if (report) {
					report.open = true;
				}
				paintFillReport();
				fillRows.forEach(function (row) {
					if (row.status === 'pending') {
						enqueueFillFile(row);
					}
				});
				var failed = fillRows.some(function (row) { return row.status === 'error'; });
				status.textContent = failed ? 'Есть ошибки' : 'Готово';
			}).catch(function (err) {
				status.className = 'fg-red';
				status.textContent = (err && err.message) || 'Ошибка заполнения';
			});
		}
	}

	function bindUserAgentsPage() {
		var page = document.querySelector('#parserkit-user-agents-page');
		if (!page) {
			return;
		}

		function notify(text, ok) {
			if (window.DevCraft && DevCraft.Metro && typeof DevCraft.Metro.notify === 'function') {
				DevCraft.Metro.notify({
					caption: ok === false ? 'Ошибка' : 'Готово',
					content: text,
					cls: ok === false ? 'alert' : 'success'
				});
				return;
			}
			window.alert(text);
		}

		function renderRows(items) {
			var body = document.querySelector('#parserkit-ua-table-body');
			var countEl = document.querySelector('#parserkit-ua-count');
			if (!body) {
				return;
			}
			if (!items || !items.length) {
				body.innerHTML = '<tr><td colspan="10">Пул пуст</td></tr>';
				if (countEl) {
					countEl.textContent = '0';
				}
				return;
			}
			body.innerHTML = items.map(function (row) {
				var os = (row.operating_system || []).join(', ');
				var br = (row.browser || []).join(', ');
				var dv = (row.device || []).join(', ');
				var ua = row.ua_string || row.additional_info || '';
				var canAuto = row.ua_source === 'apininja' || row.ua_source === 'apilayer';
				var autoBtn = canAuto
					? '<button type="button" class="button small" data-ua-toggle-auto="' + escapeHtml(String(row.id)) +
						'" data-ua-auto="' + (row.auto_renew ? '1' : '0') + '">' +
						(row.auto_renew ? 'Выкл. auto' : 'Вкл. auto') + '</button>'
					: '—';
				return '<tr data-ua-id="' + escapeHtml(String(row.id)) + '">' +
					'<td><input type="checkbox" data-role="checkbox" data-ua-select value="' + escapeHtml(String(row.id)) + '"></td>' +
					'<td>' + escapeHtml(String(row.id)) + '</td>' +
					'<td class="text-small"><code>' + escapeHtml(ua) + '</code></td>' +
					'<td class="text-small">' + escapeHtml(os) + '</td>' +
					'<td class="text-small">' + escapeHtml(br) + '</td>' +
					'<td class="text-small">' + escapeHtml(dv) + '</td>' +
					'<td>' + escapeHtml(row.ua_source || '') + '</td>' +
					'<td>' + (row.auto_renew ? '✓' : '—') + '</td>' +
					'<td class="text-small">' + escapeHtml(row.created_at || '') + '</td>' +
					'<td>' + autoBtn + '</td>' +
					'</tr>';
			}).join('');
			if (countEl) {
				countEl.textContent = String(items.length);
			}
			if (window.Metro && typeof Metro.init === 'function') {
				Metro.init();
			}
		}

		function reloadList() {
			return ajaxPost('ua_list', {}).then(function (res) {
				var data = (res && res.data) || {};
				renderRows(data.items || []);
			});
		}

		var genBtn = document.querySelector('#parserkit-ua-generate-btn');
		if (genBtn) {
			genBtn.addEventListener('click', function () {
				var nEl = document.querySelector('#parserkit-ua-generate-n');
				var n = nEl ? parseInt(nEl.value, 10) : 1;
				if (!n || n < 1) {
					n = 1;
				}
				ajaxPost('ua_generate', { n: n }).then(function (res) {
					var data = (res && res.data) || {};
					notify('Добавлено: ' + (data.added || 0), true);
					return reloadList();
				}).catch(function (err) {
					notify(ajaxFailText(err), false);
				});
			});
		}

		var parseBtn = document.querySelector('#parserkit-ua-parse-btn');
		if (parseBtn) {
			parseBtn.addEventListener('click', function () {
				var text = (document.querySelector('#parserkit-ua-parse-text') || {}).value || '';
				ajaxPost('ua_parse', { text: text }).then(function (res) {
					var items = ((res && res.data) || {}).items || [];
					var box = document.querySelector('#parserkit-ua-parse-result');
					if (!box) {
						return;
					}
					box.style.display = '';
					box.textContent = items.map(function (it) {
						if (!it.valid) {
							return (it.raw || '') + ' — не разобрано' + (it.invalid_reason ? ' (' + it.invalid_reason + ')' : '');
						}
						return (it.raw || '') + ' → ' + (it.browser || '?') + ' ' + (it.browser_version || '') +
							' / ' + (it.os || '?') + ' ' + (it.os_version || '') +
							' / ' + (it.device_type || it.device || '');
					}).join('\n');
				}).catch(function (err) {
					notify(ajaxFailText(err), false);
				});
			});
		}

		var addBtn = document.querySelector('#parserkit-ua-add-btn');
		if (addBtn) {
			addBtn.addEventListener('click', function () {
				var text = (document.querySelector('#parserkit-ua-add-text') || {}).value || '';
				ajaxPost('ua_add', { lines: text, parse: 0, ua_source: 'custom' }).then(function (res) {
					var data = (res && res.data) || {};
					notify('Добавлено: ' + (data.added || (data.id ? 1 : 0)), true);
					return reloadList();
				}).catch(function (err) {
					notify(ajaxFailText(err), false);
				});
			});
		}

		var rotateBtn = document.querySelector('#parserkit-ua-rotate-btn');
		if (rotateBtn) {
			rotateBtn.addEventListener('click', function () {
				ajaxPost('ua_rotate_now', {}).then(function (res) {
					var data = (res && res.data) || {};
					notify(data.message || 'Ротация выполнена', true);
					return reloadList();
				}).catch(function (err) {
					notify(ajaxFailText(err), false);
				});
			});
		}

		var delBtn = document.querySelector('#parserkit-ua-delete-btn');
		if (delBtn) {
			delBtn.addEventListener('click', function () {
				var ids = [];
				document.querySelectorAll('#parserkit-ua-table-body [data-ua-select]:checked').forEach(function (el) {
					ids.push(parseInt(el.value, 10));
				});
				if (!ids.length) {
					notify('Ничего не выбрано', false);
					return;
				}
				ajaxPost('ua_delete', { ids: ids }).then(function (res) {
					var data = (res && res.data) || {};
					notify('Удалено: ' + (data.deleted || 0), true);
					return reloadList();
				}).catch(function (err) {
					notify(ajaxFailText(err), false);
				});
			});
		}

		var checkAll = document.querySelector('#parserkit-ua-check-all');
		if (checkAll) {
			checkAll.addEventListener('change', function () {
				var on = !!checkAll.checked;
				document.querySelectorAll('#parserkit-ua-table-body [data-ua-select]').forEach(function (el) {
					el.checked = on;
				});
			});
		}

		page.addEventListener('click', function (ev) {
			var btn = ev.target && ev.target.closest ? ev.target.closest('[data-ua-toggle-auto]') : null;
			if (!btn) {
				return;
			}
			var id = parseInt(btn.getAttribute('data-ua-toggle-auto'), 10);
			var cur = btn.getAttribute('data-ua-auto') === '1';
			ajaxPost('ua_save', { id: id, auto_renew: cur ? 0 : 1 }).then(function () {
				notify(cur ? 'Auto выключен' : 'Auto включён', true);
				return reloadList();
			}).catch(function (err) {
				notify(ajaxFailText(err), false);
			});
		});
	}

	function bindUaProviderSettings() {
		var sel = document.querySelector('#ua_provider');
		if (!sel) {
			return;
		}
		var ninjas = [
			'ua_api_key_ninjas', 'ua_ninjas_os', 'ua_ninjas_browser', 'ua_ninjas_brand', 'ua_ninjas_model'
		];
		var apilayer = [
			'ua_api_key_apilayer', 'ua_apilayer_devices', 'ua_apilayer_os', 'ua_apilayer_browsers'
		];

		function rowOf(id) {
			var el = document.getElementById(id);
			return el ? el.closest('.dc-field-row') : null;
		}

		function setVisible(ids, on) {
			ids.forEach(function (id) {
				var row = rowOf(id);
				if (row) {
					row.style.display = on ? '' : 'none';
				}
			});
		}

		function sync() {
			var v = sel.value || 'api_ninjas';
			setVisible(ninjas, v === 'api_ninjas');
			setVisible(apilayer, v === 'apilayer');
		}

		sel.addEventListener('change', sync);
		sync();
	}

	function bindProxiesPage() {
		var page = document.querySelector('#parserkit-proxies-page');
		if (!page) {
			return;
		}

		function notify(text, ok) {
			if (window.DevCraft && DevCraft.Metro && typeof DevCraft.Metro.notify === 'function') {
				DevCraft.Metro.notify({
					caption: ok === false ? 'Ошибка' : 'Готово',
					content: text,
					cls: ok === false ? 'alert' : 'success'
				});
				return;
			}
			window.alert(text);
		}

		function renderRows(items) {
			var body = document.querySelector('#parserkit-proxy-table-body');
			var countEl = document.querySelector('#parserkit-proxy-count');
			if (!body) {
				return;
			}
			if (!items || !items.length) {
				body.innerHTML = '<tr><td colspan="9">Пул пуст</td></tr>';
				if (countEl) {
					countEl.textContent = '0';
				}
				return;
			}
			body.innerHTML = items.map(function (row) {
				return '<tr data-proxy-id="' + escapeHtml(String(row.id)) + '">' +
					'<td><input type="checkbox" data-role="checkbox" data-proxy-select value="' + escapeHtml(String(row.id)) + '"></td>' +
					'<td>' + escapeHtml(String(row.id)) + '</td>' +
					'<td>' + escapeHtml(row.type || '') + '</td>' +
					'<td><code>' + escapeHtml(row.host || '') + '</code></td>' +
					'<td>' + escapeHtml(String(row.port || '')) + '</td>' +
					'<td class="text-small">' + escapeHtml(row.username || '—') + '</td>' +
					'<td>' + (row.active ? '✓' : '—') + '</td>' +
					'<td class="text-small">' + escapeHtml(row.created_at || '') + '</td>' +
					'<td><button type="button" class="button small" data-proxy-toggle="' + escapeHtml(String(row.id)) +
						'" data-proxy-active="' + (row.active ? '1' : '0') + '">' +
						(row.active ? 'Выкл' : 'Вкл') + '</button></td>' +
					'</tr>';
			}).join('');
			if (countEl) {
				countEl.textContent = String(items.length);
			}
			if (window.Metro && typeof Metro.init === 'function') {
				Metro.init();
			}
		}

		function reloadList() {
			return ajaxPost('proxy_list', {}).then(function (res) {
				var data = (res && res.data) || {};
				renderRows(data.items || []);
			});
		}

		var addBtn = document.querySelector('#parserkit-proxy-add-btn');
		if (addBtn) {
			addBtn.addEventListener('click', function () {
				ajaxPost('proxy_add', {
					host: (document.querySelector('#parserkit-proxy-host') || {}).value || '',
					port: (document.querySelector('#parserkit-proxy-port') || {}).value || '',
					type: getMetroSelect(document.querySelector('#parserkit-proxy-type'), 'http'),
					username: (document.querySelector('#parserkit-proxy-user') || {}).value || '',
					password: (document.querySelector('#parserkit-proxy-pass') || {}).value || '',
					active: 1
				}).then(function () {
					notify('Прокси добавлен', true);
					['#parserkit-proxy-host', '#parserkit-proxy-user', '#parserkit-proxy-pass'].forEach(function (sel) {
						var el = document.querySelector(sel);
						if (el) {
							el.value = '';
						}
					});
					return reloadList();
				}).catch(function (err) {
					notify(ajaxFailText(err), false);
				});
			});
		}

		var delBtn = document.querySelector('#parserkit-proxy-delete-btn');
		if (delBtn) {
			delBtn.addEventListener('click', function () {
				var ids = [];
				document.querySelectorAll('#parserkit-proxy-table-body [data-proxy-select]:checked').forEach(function (el) {
					ids.push(parseInt(el.value, 10));
				});
				if (!ids.length) {
					notify('Ничего не выбрано', false);
					return;
				}
				ajaxPost('proxy_delete', { ids: ids }).then(function (res) {
					var data = (res && res.data) || {};
					notify('Удалено: ' + (data.deleted || 0), true);
					return reloadList();
				}).catch(function (err) {
					notify(ajaxFailText(err), false);
				});
			});
		}

		var webshareBtn = document.querySelector('#parserkit-proxy-webshare-btn');
		if (webshareBtn) {
			webshareBtn.addEventListener('click', function () {
				var base = document.body.dataset.ajaxBase || '';
				var url = new URL(base, window.location.origin);
				url.searchParams.set('controller', 'admin');
				url.searchParams.set('mod', 'parserkit_extended');
				url.searchParams.set('method', 'proxy_webshare_refresh');
				var hashEl = document.querySelector('input[name="user_hash"]');
				var hash = hashEl ? hashEl.value : (typeof dle_login_hash !== 'undefined' ? dle_login_hash : '');
				fetch(url.toString(), {
					method: 'POST',
					credentials: 'same-origin',
					headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
					body: new URLSearchParams({
						user_hash: hash,
						data: JSON.stringify({})
					}).toString()
				}).then(function (response) {
					return response.text().then(function (text) {
						var parsed = null;
						try {
							parsed = text ? JSON.parse(text) : null;
						} catch (e) {
							throw new Error(response.ok ? 'Ответ сервера не разобран' : ('Ошибка сервера ' + response.status));
						}
						if (!parsed || parsed.success === false) {
							var msg = (parsed && (parsed.message || (parsed.error && parsed.error.message))) || 'Нужен ParserKit: Extended и ключ Webshare';
							throw new Error(msg);
						}
						return parsed;
					});
				}).then(function (res) {
					var data = (res && res.data) || {};
					notify(data.message || 'Пул обновлён из Webshare', true);
					return reloadList();
				}).catch(function (err) {
					notify(ajaxFailText(err), false);
				});
			});
		}

		var checkAll = document.querySelector('#parserkit-proxy-check-all');
		if (checkAll) {
			checkAll.addEventListener('change', function () {
				var on = !!checkAll.checked;
				document.querySelectorAll('#parserkit-proxy-table-body [data-proxy-select]').forEach(function (el) {
					el.checked = on;
				});
			});
		}

		page.addEventListener('click', function (ev) {
			var btn = ev.target && ev.target.closest ? ev.target.closest('[data-proxy-toggle]') : null;
			if (!btn) {
				return;
			}
			var id = parseInt(btn.getAttribute('data-proxy-toggle'), 10);
			var cur = btn.getAttribute('data-proxy-active') === '1';
			ajaxPost('proxy_save', { id: id, active: cur ? 0 : 1 }).then(function () {
				notify(cur ? 'Прокси выключен' : 'Прокси включён', true);
				return reloadList();
			}).catch(function (err) {
				notify(ajaxFailText(err), false);
			});
		});
	}

	document.addEventListener('DOMContentLoaded', function () {
		bindDonorForm();
		bindTemplateForm();
		bindListActions();
		bindNewsFill();
		bindUserAgentsPage();
		bindProxiesPage();
		bindUaProviderSettings();
	});
})();
