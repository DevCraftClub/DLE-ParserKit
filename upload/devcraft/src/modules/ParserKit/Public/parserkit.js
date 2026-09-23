(function () {
	'use strict';

	var SEARCH_PLACEHOLDER = '{search}';
	var DATA_TYPES = ['string', 'int', 'float', 'bool', 'date', 'datetime', 'list', 'object'];
	var previewTimer = null;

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

	/** Превью строки без полноэкранной заставки. */
	function ajaxPostSilent(method, data) {
		var base = document.body.dataset.ajaxBase || '';
		var url = new URL(base, window.location.origin);
		url.searchParams.set('controller', 'admin');
		url.searchParams.set('method', method);
		if (document.body.dataset.mod) {
			url.searchParams.set('mod', document.body.dataset.mod);
		}
		var hashEl = document.querySelector('input[name="user_hash"]');
		var hash = hashEl ? hashEl.value : (typeof dle_login_hash !== 'undefined' ? dle_login_hash : '');

		return fetch(url.toString(), {
			method: 'POST',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
			body: new URLSearchParams({
				user_hash: hash,
				data: JSON.stringify(data || {})
			}).toString()
		}).then(function (response) {
			return response.json();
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
		return (params || []).some(function (p) {
			return String(p.value || '').indexOf(SEARCH_PLACEHOLDER) !== -1;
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
			return '{{ ' + ref + "|date('d.m.Y') }}";
		}
		return '{{ ' + ref + ' }}';
	}

	function insertAtCursor(textarea, text) {
		if (!textarea) {
			return;
		}
		var start = textarea.selectionStart || 0;
		var end = textarea.selectionEnd || 0;
		var val = textarea.value || '';
		textarea.value = val.slice(0, start) + text + val.slice(end);
		textarea.selectionStart = textarea.selectionEnd = start + text.length;
		textarea.focus();
	}

	/** Карта шаблона (таблица соответствий). */
	var TemplateModel = {
		schema: [],
		allSchema: [],
		newsFields: [],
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

	function buildSchemaTree(fields) {
		var root = { children: {}, fields: [] };
		(fields || []).slice().sort(function (a, b) {
			return String(a.path || '').localeCompare(String(b.path || ''));
		}).forEach(function (f) {
			if (!f.path) {
				return;
			}
			var parts = String(f.path).split('.');
			var node = root;
			for (var i = 0; i < parts.length; i++) {
				var seg = parts[i];
				if (!node.children[seg]) {
					node.children[seg] = { name: seg, path: parts.slice(0, i + 1).join('.'), children: {}, fields: [] };
				}
				node = node.children[seg];
			}
			node.field = f;
		});
		return root;
	}

	function renderSchemaTreeNode(node, onLeafClick) {
		var keys = Object.keys(node.children || {}).sort();
		if (!keys.length && !node.field) {
			return '';
		}
		var html = '<ul class="parserkit-schema-tree m-0 p-0" style="list-style:none">';
		keys.forEach(function (key) {
			var child = node.children[key];
			var f = child.field;
			var isLeaf = f && (f.role || 'leaf') !== 'group';
			var label = f
				? escapeHtml(fieldLabel(f)) + ' · <code>' + escapeHtml(f.path) + '</code> · ' + escapeHtml(f.data_type || 'string')
				: '<code>' + escapeHtml(child.path) + '</code>';
			if (f && String(f.description || '').trim() !== '') {
				label += ' · ' + escapeHtml(String(f.description));
			}
			html += '<li class="mb-1">';
			if (isLeaf) {
				html += '<a href="#" class="parserkit-schema-leaf" data-path="' + escapeHtml(f.path) + '">' + label + '</a>';
			} else {
				html += '<span class="text-small fg-gray">' + label + '</span>';
				html += renderSchemaTreeNode(child, onLeafClick);
			}
			html += '</li>';
		});
		html += '</ul>';
		return html;
	}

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
			ajaxPostSilent('template_preview_expr', { donor_id: donorId, expr: expr }).then(function (res) {
				var data = (res && res.data) || {};
				var preview = data.preview || '';
				var warning = data.warning || '';
				var demoLine = data.demo ? 'Примерные данные: образца записи нет.' : '';

				if (!warning && data.ok === false && !preview && res && res.message) {
					warning = res.message;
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
			previewTimer = setTimeout(run, 300);
		}
	}

	function mountTwigChain(canvas, textarea, onCompiled) {
		var chainApi = window.ParserKitChain;
		if (!canvas || !textarea || !chainApi) {
			return { addFromField: function () {} };
		}

		var chain = chainApi.parseTwigToChain(textarea.value || '');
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
			writing = true;
			textarea.value = chainApi.compileChainToTwig(chain);
			writing = false;
			if (onCompiled) {
				onCompiled(textarea.value);
			}
		}

		function defaultProps(type) {
			if (type === 'if') {
				return { value: '', compare: '' };
			}
			if (type === 'for') {
				return { list: '', item: 'item' };
			}
			if (type === 'while') {
				return { cond: '', max: '50' };
			}
			if (type === 'text') {
				return { text: '' };
			}
			if (type === 'date') {
				return { ref: '', format: 'd.m.Y' };
			}
			return { ref: '' };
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
				body = '<label>Значение</label>' + namedInput(node, 'value', props.value) +
					'<label>Сравнение</label><input data-prop="compare" value="' + escapeHtml(props.compare || '') + '">';
				ports = '<div class="pk-ports"><button type="button" class="button small pk-port" data-port="yes">Да</button>' +
					'<button type="button" class="button small pk-port" data-port="no">Нет</button></div>';
			} else if (node.type === 'for') {
				head += 'Цикл';
				body = '<label>Список</label>' + listSelectHtml(props.list || '') +
					'<label>Имя элемента</label><input data-prop="item" value="' + escapeHtml(props.item || 'item') + '">';
				ports = '<div class="pk-ports"><button type="button" class="button small pk-port" data-port="body">Тело</button></div>';
			} else if (node.type === 'while') {
				head += 'Пока';
				body = '<label>Условие</label><input data-prop="cond" value="' + escapeHtml(props.cond || '') + '">' +
					'<label>Макс. шагов</label><input data-prop="max" value="' + escapeHtml(props.max || '50') + '">';
				ports = '<div class="pk-ports"><button type="button" class="button small pk-port" data-port="body">Тело</button></div>';
			} else if (node.type === 'text') {
				head += 'Текст';
				body = '<textarea data-prop="text" rows="3">' + escapeHtml(props.text || '') + '</textarea>';
			} else if (node.type === 'date') {
				head += 'Дата';
				body = '<label>Поле</label>' + namedInput(node, 'ref', props.ref) +
					'<label>Формат</label><input data-prop="format" value="' + escapeHtml(props.format || 'd.m.Y') + '">';
			} else {
				head += 'Поле';
				body = '<label>Поле</label>' + namedInput(node, 'ref', props.ref);
			}

			head += '</span><button type="button" class="pk-node-del" title="Убрать">×</button></div>';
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
					if (ev.target.closest('button, input, textarea')) {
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
					node.props[input.getAttribute('data-prop')] = input.value;
					compile();
				}
				input.addEventListener('input', writeProp);
				input.addEventListener('change', writeProp);
			});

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
				if (ev.target.closest('.pk-port, .pk-node-del, input, textarea, button')) {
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
			chain = chainApi.parseTwigToChain(textarea.value || '');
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

	function openSchemaWindow(tr, targetName) {
		var exprInput = tr.querySelector('[data-map-expr]');
		var donorId = TemplateModel.donorId || 0;
		var contentHtml =
			'<div class="pk-schema-window">' +
			'<div class="pk-chain-frame">' +
			'<div id="parserkit-twig-chain" class="pk-chain">' +
			'<button type="button" class="button pk-chain-add" title="Добавить блок">+</button>' +
			'<button type="button" class="button small pk-chain-sync">Из текста</button>' +
			'<span class="pk-chain-note"></span>' +
			'<div class="pk-chain-menu" hidden>' +
			'<button type="button" class="button small" data-chain-type="if">Если</button>' +
			'<button type="button" class="button small" data-chain-type="for">Цикл</button>' +
			'<button type="button" class="button small" data-chain-type="while">Пока</button>' +
			'<button type="button" class="button small" data-chain-type="text">Текст</button>' +
			'<button type="button" class="button small" data-chain-type="field">Поле</button>' +
			'<button type="button" class="button small" data-chain-type="date">Дата</button>' +
			'</div>' +
			'<svg class="pk-chain-svg"></svg>' +
			'<div class="pk-chain-nodes"></div>' +
			'</div>' +
			'<button type="button" class="button small pk-chain-expand" title="На всё окно">⤢</button>' +
			'</div>' +
			'<div class="grid">' +
			'<div class="row">' +
			'<div class="cell-md-5" style="max-height:280px;overflow:auto;border:1px solid #ddd;padding:8px">' +
			'<div class="text-small fg-gray mb-2">Схема донора (клик — блок на холсте)</div>' +
			'<div id="parserkit-schema-tree-host"></div>' +
			'</div>' +
			'<div class="cell-md-7">' +
			'<label>Выражение Twig</label>' +
			'<textarea id="parserkit-schema-expr" rows="6" class="w-100"></textarea>' +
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

		ta.value = exprInput ? exprInput.value : '';

		var parseTimer = null;
		var chainUi = mountTwigChain(canvas, ta, function () {
			schedulePreview(donorId, ta.value, previewEl, warnEl, false);
		});

		if (treeHost) {
			treeHost.innerHTML = renderSchemaTreeNode(buildSchemaTree(TemplateModel.allSchema));
			treeHost.addEventListener('click', function (e) {
				var link = e.target.closest('.parserkit-schema-leaf');
				if (!link) {
					return;
				}
				e.preventDefault();
				var path = link.getAttribute('data-path');
				var field = (TemplateModel.allSchema || []).find(function (f) {
					return f.path === path;
				});
				if (!field) {
					return;
				}
				chainUi.addFromField(field);
			});
		}

		ta.addEventListener('input', function () {
			if (chainUi && chainUi.isWriting()) {
				return;
			}
			schedulePreview(donorId, ta.value, previewEl, warnEl, false);
			if (parseTimer) {
				clearTimeout(parseTimer);
			}
			parseTimer = setTimeout(function () {
				if (chainUi) {
					chainUi.reparse();
				}
			}, 300);
		});

		schedulePreview(donorId, ta.value, previewEl, warnEl, true);

		if (cancelBtn) {
			cancelBtn.addEventListener('click', function () {
				metroWindowClose(handle);
			});
		}

		if (applyBtn) {
			applyBtn.addEventListener('click', function () {
				if (exprInput) {
					exprInput.value = ta.value;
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
					openSchemaWindow(box, 'Подпись в списке');
				}
			});
		}

		function addCondRow(cond) {
			cond = cond || { source: 'news', name: '', op: '=', value: '' };
			var fields = [];
			try {
				fields = JSON.parse(condRoot.getAttribute('data-fields') || '[]');
			} catch (e) {}
			var nameOpts = fields.map(function (f) {
				var val = f.name;
				var label = (f.source || 'news') + ': ' + (f.label || f.name);
				return '<option value="' + escapeHtml(val) + '" data-source="' + escapeHtml(f.source || 'news') + '"' +
					(val === cond.name ? ' selected' : '') + '>' + escapeHtml(label) + '</option>';
			}).join('');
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
				'<div class="cell-md-3"><select data-cond-name data-role="select"><option value="">—</option>' + nameOpts + '</select></div>' +
				'<div class="cell-md-2"><select data-cond-op data-role="select">' +
				'<option value="="' + (cond.op === '=' ? ' selected' : '') + '>=</option>' +
				'<option value="!="' + (cond.op === '!=' ? ' selected' : '') + '>!=</option>' +
				'<option value="like"' + (cond.op === 'like' ? ' selected' : '') + '>like</option>' +
				'</select></div>' +
				'<div class="cell-md-3"><input type="text" data-cond-value data-role="input" value="' + escapeHtml(cond.value || '') + '"></div>' +
				'<div class="cell-md-2"><button type="button" class="button small alert" data-cond-del>&times;</button></div>';
			condRoot.appendChild(row);
			row.querySelector('[data-cond-del]').addEventListener('click', function () {
				row.remove();
			});
			row.querySelector('[data-cond-name]').addEventListener('change', function () {
				var opt = row.querySelector('[data-cond-name] option:checked');
				if (opt && opt.getAttribute('data-source')) {
					row.querySelector('[data-cond-source]').value = opt.getAttribute('data-source');
				}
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
				conditions.push({
					source: (row.querySelector('[data-cond-source]') || {}).value || 'news',
					name: (row.querySelector('[data-cond-name]') || {}).value || '',
					op: (row.querySelector('[data-cond-op]') || {}).value || '=',
					value: (row.querySelector('[data-cond-value]') || {}).value || ''
				});
			});
			condHidden.value = JSON.stringify(conditions);
			document.querySelector('#parserkit-field-graph').value = TemplateModel.serialize();
			var data = formToObject(form);
			data.field_graph = document.querySelector('#parserkit-field-graph').value;
			data.condition = condHidden.value;
			ajaxPost('template_save', data).then(function (res) {
				if (res && res.data && res.data.id) {
					window.location.href = '?mod=parserkit&action=edit_template&id=' + res.data.id;
				} else {
					window.location.reload();
				}
			});
		});
	}

	function collectSchemaTerminals() {
		var terminals = [];
		document.querySelectorAll('#parserkit-schema-table [data-schema-terminal]').forEach(function (cb) {
			var tr = cb.closest('tr');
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
						if (nextAlias !== '' && schemaAliasTaken(nextAlias, tr)) {
							if (errorEl) {
								errorEl.textContent = 'Имя «' + nextAlias + '» уже стоит у другого поля';
							}
							return;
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
					text: 'Отмена',
					cls: 'js-dialog-close'
				}
			]
		});
	}

	function schemaAliasTaken(alias, exceptTr) {
		var taken = false;
		document.querySelectorAll('#parserkit-schema-table tbody tr[data-schema-path]').forEach(function (row) {
			if (row === exceptTr) {
				return;
			}
			var el = row.querySelector('[data-schema-alias]');
			if (el && el.value.trim() === alias) {
				taken = true;
			}
		});
		return taken;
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
				var row = drop.closest('tr');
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
			openSchemaFieldEditor(btn.closest('tr'));
		});
	}

	function collectSchemaMeta() {
		var out = [];
		document.querySelectorAll('#parserkit-schema-table tbody tr[data-schema-path]').forEach(function (tr) {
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

	function collectRequestParams() {
		var out = [];
		document.querySelectorAll('#parserkit-request-params-body tr').forEach(function (tr) {
			var name = (tr.querySelector('[data-param-name]') || {}).value || '';
			var value = (tr.querySelector('[data-param-value]') || {}).value || '';
			name = name.trim();
			if (name !== '') {
				out.push({ name: name, value: value });
			}
		});
		return out;
	}

	function hasExistingSchemaMeta() {
		return document.querySelectorAll('#parserkit-schema-table tbody tr[data-schema-path]').length > 0;
	}

	function collectDonorFormPayload(form, extra) {
		var choice = document.querySelector('#parserkit-list-node-choice');
		var data = formToObject(form);
		Object.assign(data, extra || {});
		data.schema_terminals = collectSchemaTerminals();
		data.request_params = collectRequestParams();
		data.schema_meta = collectSchemaMeta();
		data.schema_replace = 1;
		data.search_default = (document.querySelector('#parserkit-search-default') || {}).value || '';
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

	function runDonorProbe(form, extra) {
		extra = extra || {};
		var params = collectRequestParams();
		var isRebuild = !!(extra && extra.rebuild_schema);

		function doProbe(payload) {
			closeRuntimeDialogs();
			ajaxPost('donor_save', payload).then(function () {
				window.location.reload();
			});
		}

		function afterMergeChoice(merge) {
			var payload = collectDonorFormPayload(form, Object.assign({ run_probe: true, schema_merge: merge }, extra));
			if (needsSearchPhrase(params)) {
				var def = payload.search_default || '';
				promptSearchPhrase(def, function (phrase) {
					closeRuntimeDialogs();
					payload.search = phrase;
					doProbe(payload);
				});
			} else {
				doProbe(payload);
			}
		}

		// Полная перестройка — без диалога merge: сервер сбрасывает previous.
		if (isRebuild) {
			afterMergeChoice('heuristic');
		} else if (hasExistingSchemaMeta()) {
			promptSchemaMerge(afterMergeChoice);
		} else {
			afterMergeChoice('keep');
		}
	}

	function initRequestParamsRows(initial) {
		var body = document.querySelector('#parserkit-request-params-body');
		if (!body) {
			return;
		}

		function addParamRow(name, value) {
			var tr = document.createElement('tr');
			tr.innerHTML =
				'<td><input type="text" data-param-name data-role="input" value="' + escapeHtml(name || '') + '"></td>' +
				'<td><input type="text" data-param-value data-role="input" value="' + escapeHtml(value || '') + '"></td>' +
				'<td><button type="button" class="button small alert" data-param-del>&times;</button></td>';
			body.appendChild(tr);
			tr.querySelector('[data-param-del]').addEventListener('click', function () {
				tr.remove();
			});
		}

		body.innerHTML = '';
		(initial || []).forEach(function (row) {
			addParamRow(row.name, row.value);
		});
		if (!initial || !initial.length) {
			addParamRow('', '');
		}

		var addBtn = document.querySelector('#parserkit-param-add');
		if (addBtn && !addBtn.getAttribute('data-pk-bound')) {
			addBtn.setAttribute('data-pk-bound', '1');
			addBtn.addEventListener('click', function () {
				addParamRow('', '');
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
		}

		select.addEventListener('change', sync);
		sync();
	}

	function bindDonorForm() {
		var form = document.querySelector('#parserkit-donor-form');
		if (!form) {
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
			ajaxPost('donor_save', data).then(function (res) {
				if (res && res.data && res.data.id && !form.querySelector('[name="id"]').value) {
					window.location.href = '?mod=parserkit&action=edit_donor&id=' + res.data.id;
				} else {
					window.location.reload();
				}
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
		return '<tr class="' + (present === '0' ? 'fg-gray' : '') + '" data-schema-path="' + escapeHtml(field.path || '') +
			'" data-schema-role="' + role + '" data-schema-sample="' + escapeHtml(field.sample || '') +
			'" data-schema-present="' + present + '"><td><code>' + escapeHtml(field.path || '') +
			'</code><small class="d-block mt-1 pk-schema-meta"><span class="pk-schema-alias-line"><span class="mif-git-fork"></span><span data-schema-alias-text>' +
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
		wrap.innerHTML = '<h5 class="mt-5">Обнаруженные поля</h5><table class="table striped table-border" id="parserkit-schema-table"><thead><tr><th>Путь</th><th>Тип</th><th>Роль</th><th>Пример</th><th>Актуально</th><th>Последний узел</th></tr></thead><tbody></tbody></table>';
		host.parentNode.insertBefore(wrap, host.nextSibling);
		bindSchemaFieldEditor();
		return document.querySelector('#parserkit-schema-table');
	}

	function setInput(selector, value) {
		var el = document.querySelector(selector);
		if (el && value !== undefined && value !== null) {
			el.value = value;
		}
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
		var active = form.querySelector('[name="active"]');
		if (active) {
			active.checked = file.active !== false;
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
		if (table && Array.isArray(file.schema)) {
			var body = table.querySelector('tbody');
			body.innerHTML = file.schema.map(schemaRowHtml).join('');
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
			window.location.reload();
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
					ajaxPost(kind + '_delete', { id: id }).then(function () {
						window.location.reload();
					});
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
		var el = fieldElement(name);
		if (!el) {
			return;
		}
		writeFieldValue(el, value);
	}

	function fieldElement(name) {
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
				donorSel.appendChild(o);
			});
		});

		donorSel.addEventListener('change', function () {
			tplSel.innerHTML = '<option value="">— Шаблон —</option>';
			resetRecords();
			if (!donorSel.value) {
				return;
			}
			track(ajaxPost('fill_templates', {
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
				if (tplSel.value) {
					loadRecords();
				}
			}));
		});

		function titleSearch() {
			var el = document.querySelector('#title');
			return el && el.value ? String(el.value).trim() : '';
		}

		function loadRecords() {
			if (!donorSel.value || !tplSel.value) {
				status.textContent = 'Выберите донора и шаблон';
				return;
			}
			var opt = donorSel.options[donorSel.selectedIndex];
			var search = titleSearch();
			if (opt && opt.getAttribute('data-needs-search') === '1' && !search) {
				resetRecords();
				status.textContent = 'Введите заголовок';
				return;
			}
			status.textContent = 'Загрузка…';
			track(ajaxPost('fill_list', {
				donor_id: donorSel.value,
				template_id: tplSel.value,
				search: search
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
			}).catch(function (err) {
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

		document.querySelector('#parserkit-fill-apply').addEventListener('click', function () {
			if (!donorSel.value || !tplSel.value || !recSel.value) {
				status.textContent = 'Выберите запись';
				return;
			}
			var snapshot = newsContext().fields;
			function apply(confirmOverwrite) {
				return track(ajaxPost('fill_apply', {
					donor_id: donorSel.value,
					template_id: tplSel.value,
					key: recSel.value,
					search: titleSearch(),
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
				}));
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
