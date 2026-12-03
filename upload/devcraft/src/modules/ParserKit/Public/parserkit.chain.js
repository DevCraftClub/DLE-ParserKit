/**
 * Конструктор цепочки → Twig и обратно.
 * Граф в базе не хранится. Разбор только своего диалекта.
 */
(function (root) {
	'use strict';

	var categoryIds = {};
	var LOOP_FLAGS = '{% set first = loop.first %}{% set last = loop.last %}';

	function setCategoryIds(ids) {
		categoryIds = {};
		(ids || []).forEach(function (id) {
			categoryIds[String(id)] = true;
		});
	}

	function compactTwig(expr) {
		return String(expr || '')
			.replace(/\n\t*/g, '')
			.replace(/\r/g, '')
			.replace(/%\}\s+(\{%|\{\{)/g, '%}$1')
			.replace(/\}\}\s+(\{%|\{\{)/g, '}}$1');
	}

	function prettifyTwig(expr) {
		var src = compactTwig(expr);
		var re = /\{\{[\s\S]*?\}\}|\{%[\s\S]*?%\}/g;
		var parts = [];
		var last = 0;
		var found;

		while ((found = re.exec(src))) {
			if (found.index > last) {
				parts.push({ kind: 'text', raw: src.slice(last, found.index) });
			}

			var raw = found[0];
			var word = '';
			var wordMatch = raw.match(/^\{%\s*([A-Za-z_]+)/);

			if (wordMatch) {
				word = wordMatch[1];
			}

			parts.push({
				kind: raw.indexOf('{{') === 0 ? 'print' : 'tag',
				raw: raw,
				word: word
			});
			last = found.index + raw.length;
		}

		if (last < src.length) {
			parts.push({ kind: 'text', raw: src.slice(last) });
		}

		var indent = 0;
		var out = '';
		var atLineStart = true;

		function tabs() {
			var spaces = '';
			var n;

			for (n = 0; n < indent; n++) {
				spaces += '\t';
			}

			return spaces;
		}

		function nl() {
			out += '\n' + tabs();
			atLineStart = false;
		}

		function write(text) {
			if (atLineStart) {
				out += tabs();
				atLineStart = false;
			}

			out += text;
		}

		parts.forEach(function (part) {
			if (part.kind === 'tag' && (part.word === 'if' || part.word === 'for')) {
				if (out !== '') {
					nl();
				}

				write(part.raw);
				indent += 1;
				nl();
				return;
			}

			if (part.kind === 'tag' && (part.word === 'else' || part.word === 'elseif')) {
				if (indent > 0) {
					indent -= 1;
				}

				if (out !== '') {
					nl();
				}

				write(part.raw);
				indent += 1;
				nl();
				return;
			}

			if (part.kind === 'tag' && (part.word === 'endif' || part.word === 'endfor')) {
				if (indent > 0) {
					indent -= 1;
				}

				if (out !== '') {
					nl();
				}

				write(part.raw);
				return;
			}

			if (part.kind === 'text') {
				if (part.raw === '') {
					return;
				}

				write(part.raw);
				return;
			}

			write(part.raw);
		});

		return out.replace(/[ \t]+\n/g, '\n').replace(/\n[ \t]*$/g, '');
	}

	function compileChainToTwig(model) {
		var nodes = (model && model.nodes) || [];
		var edges = (model && model.edges) || [];
		var byId = {};

		nodes.forEach(function (node) {
			byId[node.id] = node;
		});

		var incoming = {};
		edges.forEach(function (edge) {
			incoming[edge.to] = true;
		});

		var roots = nodes.filter(function (node) {
			return !incoming[node.id];
		}).sort(function (a, b) {
			return (a.x - b.x) || (a.y - b.y);
		});

		return roots.map(compileNode).join('');

		function children(id, port) {
			return edges.filter(function (edge) {
				return edge.from === id && edge.fromPort === port;
			}).map(function (edge) {
				return byId[edge.to];
			}).filter(Boolean).sort(function (a, b) {
				return (a.x - b.x) || (a.y - b.y);
			});
		}

		function compileOwn(node) {
			var props = node.props || {};

			if (node.type === 'break') {
				return '{% break %}';
			}
			if (node.type === 'split') {
				var splitOut = '{% split value=' + String(props.value || 'value');
				var by = props.by != null && String(props.by) !== '' ? String(props.by) : ',';
				splitOut += " by='" + by.replace(/'/g, "\\'") + "'";
				if (props.as) {
					splitOut += " as='" + String(props.as).replace(/'/g, "\\'") + "'";
				}
				if (props.start != null && String(props.start) !== '' && String(props.start) !== '0') {
					splitOut += ' start=' + String(parseInt(props.start, 10) || 0);
				}
				if (props.end != null && String(props.end) !== '') {
					splitOut += ' end=' + String(parseInt(props.end, 10));
				}
				return splitOut + ' %}';
			}
			if (node.type === 'set') {
				return '{% set ' + String(props.name || 'v') + ' = ' + String(props.expr || '') + ' %}';
			}
			if (node.type === 'text') {
				return String(props.text || '').replace(/\r\n|\r|\n/g, '{br}');
			}
			if (node.type === 'category') {
				return '{{ ' + (props.id || '') + ' }}';
			}
			if (node.type === 'field') {
				return '{{ ' + (props.ref || '') + ' }}';
			}
			if (node.type === 'date') {
				return '{{ ' + (props.ref || '') + "|formatDate('" + (props.format || 'd.m.Y') + "') }}";
			}
			if (node.type === 'if') {
				var compare = String(props.compare || '').trim();

				if (/^=(?!=)/.test(compare)) {
					compare = '=' + compare;
				}

				var cond = ((props.value || '') + (compare !== '' ? ' ' + compare : '')).trim();
				var yes = children(node.id, 'yes').map(compileNode).join('');
				var out = '{% if ' + cond + ' %}' + yes;
				var branches = props.branches || [];

				branches.forEach(function (branch, index) {
					var branchCompare = String((branch && branch.compare) || '').trim();

					if (/^=(?!=)/.test(branchCompare)) {
						branchCompare = '=' + branchCompare;
					}

					var branchCond = (((branch && branch.value) || '') + (branchCompare !== '' ? ' ' + branchCompare : '')).trim();
					var branchBody = children(node.id, 'elseif' + index).map(compileNode).join('');
					out += '{% elseif ' + branchCond + ' %}' + branchBody;
				});

				var no = children(node.id, 'no').map(compileNode).join('');

				if (no !== '') {
					out += '{% else %}' + no;
				}

				return out + '{% endif %}';
			}
			if (node.type === 'for') {
				var item = props.item || 'item';
				var list = props.list || '';
				var body = children(node.id, 'body').map(compileNode).join('');
				var head = '{% for ' + item + ' in ' + list + ' %}';

				if (String(props.enumerate) === '1') {
					var start = parseInt(props.start, 10);

					if (isNaN(start)) {
						start = 1;
					}

					head += '{% set n = loop.index0 + ' + start + ' %}';
				}

				return head + LOOP_FLAGS + body + '{% endfor %}';
			}
			if (node.type === 'while') {
				var max = parseInt(props.max, 10);

				if (!max || max < 1) {
					max = 50;
				}

				var wcond = (props.cond || 'true').trim();
				var wbody = children(node.id, 'body').map(compileNode).join('');

				return '{% for __w in range(0, ' + max + ') if ' + wcond + ' %}' + LOOP_FLAGS + wbody + '{% endfor %}';
			}

			return '';
		}

		function compileNode(node) {
			return compileOwn(node) + children(node.id, 'next').map(compileNode).join('');
		}
	}

	function parseTwigToChain(expr) {
		var src = String(expr || '');
		var i = 0;
		var nodes = [];
		var edges = [];
		var seq = 0;
		var failed = false;

		function uid() {
			seq += 1;
			return 'n' + seq;
		}

		function peek() {
			return src.slice(i);
		}

		function skipWs() {
			while (i < src.length && /\s/.test(src.charAt(i))) {
				i += 1;
			}
		}

		function indexOfNextTag(from) {
			var a = src.indexOf('{{', from);
			var b = src.indexOf('{%', from);
			var found = [];

			if (a >= 0) {
				found.push(a);
			}
			if (b >= 0) {
				found.push(b);
			}
			if (!found.length) {
				return src.length;
			}

			return Math.min.apply(null, found);
		}

		function consumeEnd(word) {
			skipWs();
			var matched = peek().match(new RegExp('^\\{%\\s*' + word + '\\s*%\\}'));

			if (!matched) {
				return false;
			}

			i += matched[0].length;
			return true;
		}

		function splitCond(cond) {
			var matched = cond.match(/^(.+?)\s+((?:==|!=|>=|<=|=|>|<|is\b|not\b|in\b).+)$/);

			if (!matched) {
				return { value: cond, compare: '' };
			}

			return { value: matched[1].trim(), compare: matched[2].trim() };
		}

		function parsePrint() {
			var rest = peek();
			var dateMatch = rest.match(/^\{\{\s*([^}|]+?)\s*\|\s*date\(\s*'([^']*)'\s*\)\s*\}\}/);

			if (dateMatch) {
				i += dateMatch[0].length;
				var dateId = uid();
				nodes.push({
					id: dateId,
					type: 'date',
					x: 40,
					y: 40,
					props: { ref: dateMatch[1].trim(), format: dateMatch[2] }
				});
				return dateId;
			}

			var fieldMatch = rest.match(/^\{\{\s*([^}]+?)\s*\}\}/);

			if (!fieldMatch) {
				failed = true;
				return null;
			}

			if (fieldMatch[1].indexOf('|') !== -1) {
				failed = true;
				return null;
			}

			i += fieldMatch[0].length;
			var printed = fieldMatch[1].trim();
			var fieldId = uid();
			var printType = 'field';
			var printProps = { ref: printed };

			if (/^\d+$/.test(printed) && categoryIds[printed]) {
				printType = 'category';
				printProps = { id: printed };
			}

			nodes.push({
				id: fieldId,
				type: printType,
				x: 40,
				y: 40,
				props: printProps
			});
			return fieldId;
		}

		function consumeLoopFlags() {
			var flagMatch = peek().match(/^\s*\{%\s*set\s+first\s*=\s*loop\.first\s*%\}\s*\{%\s*set\s+last\s*=\s*loop\.last\s*%\}/);

			if (flagMatch) {
				i += flagMatch[0].length;
			}
		}

		function parseControl() {
			var rest = peek();
			var breakMatch = rest.match(/^\{%\s*break\s*%\}/);

			if (breakMatch) {
				i += breakMatch[0].length;
				var breakId = uid();
				nodes.push({
					id: breakId,
					type: 'break',
					x: 40,
					y: 40,
					props: {}
				});
				return breakId;
			}

			var splitMatch = rest.match(/^\{%\s*split\s+([\s\S]*?)%\}/);

			if (splitMatch) {
				i += splitMatch[0].length;
				var attrs = splitMatch[1];
				var byMatch = attrs.match(/\bby\s*=\s*'([^']*)'/);
				var asMatch = attrs.match(/\bas\s*=\s*'([^']*)'/);
				var startMatch = attrs.match(/\bstart\s*=\s*(-?\d+)/);
				var endMatch = attrs.match(/\bend\s*=\s*(-?\d+)/);
				var valueExpr = '';
				var valuePos = attrs.search(/\bvalue\s*=/);
				if (valuePos >= 0) {
					var afterEq = attrs.slice(valuePos).replace(/^\s*value\s*=\s*/, '');
					var stop = afterEq.search(/\s+(?:by|as|start|end)\s*=/);
					valueExpr = (stop >= 0 ? afterEq.slice(0, stop) : afterEq).trim();
				}
				var splitId = uid();
				nodes.push({
					id: splitId,
					type: 'split',
					x: 40,
					y: 40,
					props: {
						value: valueExpr,
						by: byMatch ? byMatch[1] : ',',
						as: asMatch ? asMatch[1] : '',
						start: startMatch ? startMatch[1] : '0',
						end: endMatch ? endMatch[1] : ''
					}
				});
				return splitId;
			}

			var setMatch = rest.match(/^\{%\s*set\s+([A-Za-z_]\w*)\s*=\s*([\s\S]*?)\s*%\}/);

			if (setMatch) {
				i += setMatch[0].length;
				var setId = uid();
				nodes.push({
					id: setId,
					type: 'set',
					x: 40,
					y: 40,
					props: { name: setMatch[1], expr: setMatch[2].trim() }
				});
				return setId;
			}

			var whileMatch = rest.match(/^\{%\s*for\s+__w\s+in\s+range\(\s*0\s*,\s*(\d+)\s*\)\s+if\s+([\s\S]*?)\s*%\}/);

			if (whileMatch) {
				i += whileMatch[0].length;
				var whileId = uid();
				nodes.push({
					id: whileId,
					type: 'while',
					x: 40,
					y: 40,
					props: { cond: whileMatch[2].trim(), max: whileMatch[1] }
				});
				consumeLoopFlags();
				var whileBody = parseSeq();

				if (!consumeEnd('endfor')) {
					failed = true;
					return null;
				}

				linkSeq(whileId, 'body', whileBody);
				return whileId;
			}

			var forMatch = rest.match(/^\{%\s*for\s+([A-Za-z_]\w*)\s+in\s+([^%]+?)\s*%\}/);

			if (forMatch) {
				i += forMatch[0].length;
				var forProps = { item: forMatch[1], list: forMatch[2].trim(), enumerate: '', start: '1' };
				var setMatch = peek().match(/^\s*\{%\s*set\s+n\s*=\s*loop\.index0\s*\+\s*(-?\d+)\s*%\}/);

				if (setMatch) {
					i += setMatch[0].length;
					forProps.enumerate = '1';
					forProps.start = setMatch[1];
				}

				consumeLoopFlags();
				var forId = uid();
				nodes.push({
					id: forId,
					type: 'for',
					x: 40,
					y: 40,
					props: forProps
				});
				var forBody = parseSeq();

				if (!consumeEnd('endfor')) {
					failed = true;
					return null;
				}

				linkSeq(forId, 'body', forBody);
				return forId;
			}

			var ifMatch = rest.match(/^\{%\s*if\s+([\s\S]*?)\s*%\}/);

			if (!ifMatch) {
				failed = true;
				return null;
			}

			i += ifMatch[0].length;
			var parts = splitCond(ifMatch[1].trim());
			var ifId = uid();
			nodes.push({
				id: ifId,
				type: 'if',
				x: 40,
				y: 40,
				props: { value: parts.value, compare: parts.compare }
			});
			var yesIds = parseSeq();
			var noIds = [];
			var branches = [];
			var elseifBodies = [];

			skipWs();
			var elseifMatch = peek().match(/^\{%\s*elseif\s+([\s\S]*?)\s*%\}/);

			while (elseifMatch) {
				i += elseifMatch[0].length;
				var elseifParts = splitCond(elseifMatch[1].trim());
				branches.push({ value: elseifParts.value, compare: elseifParts.compare });
				elseifBodies.push(parseSeq());
				skipWs();
				elseifMatch = peek().match(/^\{%\s*elseif\s+([\s\S]*?)\s*%\}/);
			}

			skipWs();
			var elseMatch = peek().match(/^\{%\s*else\s*%\}/);

			if (elseMatch) {
				i += elseMatch[0].length;
				noIds = parseSeq();
			}

			if (!consumeEnd('endif')) {
				failed = true;
				return null;
			}

			linkSeq(ifId, 'yes', yesIds);
			elseifBodies.forEach(function (bodyIds, index) {
				linkSeq(ifId, 'elseif' + index, bodyIds);
			});
			linkSeq(ifId, 'no', noIds);
			nodes.forEach(function (node) {
				if (node.id === ifId) {
					node.props.branches = branches;
				}
			});
			return ifId;
		}

		function parseSeq() {
			var ids = [];
			var guard = 0;

			while (i < src.length && guard < 400) {
				guard += 1;

				if (i >= src.length) {
					break;
				}

				var rest = peek();

				if (/^\{%\s*(endif|endfor|else|elseif)\b/.test(rest)) {
					break;
				}

				if (rest.indexOf('{%') === 0) {
					var controlId = parseControl();

					if (!controlId) {
						failed = true;
						break;
					}

					ids.push(controlId);
					continue;
				}

				if (rest.indexOf('{{') === 0) {
					var printId = parsePrint();

					if (!printId) {
						failed = true;
						break;
					}

					ids.push(printId);
					continue;
				}

				var next = indexOfNextTag(i);
				var text = src.slice(i, next);
				i = next;

				if (text === '') {
					failed = true;
					break;
				}

				var textId = uid();
				nodes.push({
					id: textId,
					type: 'text',
					x: 40,
					y: 40,
					props: { text: text }
				});
				ids.push(textId);
			}

			return ids;
		}

		function linkSeq(parentId, port, ids) {
			if (!ids.length) {
				return;
			}

			if (parentId) {
				edges.push({ from: parentId, fromPort: port, to: ids[0] });
			}

			for (var n = 1; n < ids.length; n++) {
				edges.push({ from: ids[n - 1], fromPort: 'next', to: ids[n] });
			}
		}

		function childIds(id, port) {
			return edges.filter(function (edge) {
				return edge.from === id && edge.fromPort === port;
			}).map(function (edge) {
				return edge.to;
			});
		}

		function followNext(id) {
			var ids = [];
			var seen = {};
			var guard = 0;
			var current = id;

			while (current && !seen[current] && guard < 400) {
				seen[current] = true;
				ids.push(current);
				var next = childIds(current, 'next');
				current = next.length ? next[0] : null;
				guard += 1;
			}

			return ids;
		}

		function place(id, x, y) {
			var node = nodes.find(function (item) {
				return item.id === id;
			});

			if (!node) {
				return { right: x, bottom: y };
			}

			node.x = x;
			node.y = y;
			var right = x + 200;
			var bottom = y + 48;

			function layRow(ids, rowY) {
				var cursorX = x + 250;
				var rowBottom = rowY;
				var rowRight = x;
				var flat = [];

				ids.forEach(function (startId) {
					followNext(startId).forEach(function (stepId) {
						flat.push(stepId);
					});
				});

				flat.forEach(function (childId) {
					var box = place(childId, cursorX, rowY);
					cursorX = box.right + 36;

					if (box.bottom > rowBottom) {
						rowBottom = box.bottom;
					}

					if (box.right > rowRight) {
						rowRight = box.right;
					}
				});

				return { right: rowRight, bottom: rowBottom };
			}

			var yesIds = childIds(id, 'yes');
			var noIds = childIds(id, 'no');
			var bodyIds = childIds(id, 'body');
			var branchY = y + 72;

			if (yesIds.length || noIds.length) {
				var yesBox = yesIds.length ? layRow(yesIds, branchY) : { right: x, bottom: y };

				if (noIds.length) {
					var noBox = layRow(noIds, (yesIds.length ? yesBox.bottom : branchY) + 72);

					if (noBox.right > right) {
						right = noBox.right;
					}

					if (noBox.bottom > bottom) {
						bottom = noBox.bottom;
					}
				}

				if (yesBox.right > right) {
					right = yesBox.right;
				}

				if (yesBox.bottom > bottom) {
					bottom = yesBox.bottom;
				}
			}

			if (bodyIds.length) {
				var bodyBox = layRow(bodyIds, branchY);

				if (bodyBox.right > right) {
					right = bodyBox.right;
				}

				if (bodyBox.bottom > bottom) {
					bottom = bodyBox.bottom;
				}
			}

			return { right: right, bottom: bottom };
		}

		var roots = parseSeq();
		linkSeq(null, null, roots);
		skipWs();

		if (failed || i < src.length) {
			return { nodes: [], edges: [] };
		}

		var cursor = 48;
		roots.forEach(function (id) {
			var box = place(id, cursor, 56);
			cursor = box.right + 48;
		});

		return { nodes: nodes, edges: edges };
	}

	function chainSelfCheck() {
		var sample = "{% if title == 'x' %}Да{% else %}Нет{% endif %}";
		var back = compileChainToTwig(parseTwigToChain(sample)).replace(/\s+/g, ' ').trim();

		if (back !== sample) {
			return false;
		}

		var elseifSample = "{% if a %}1{% elseif b %}2{% elseif c %}3{% else %}4{% endif %}";
		var elseifBack = compileChainToTwig(parseTwigToChain(elseifSample)).replace(/\s+/g, ' ').trim();

		if (elseifBack !== elseifSample) {
			return false;
		}

		var loop = '{% for item in tracks %}' + LOOP_FLAGS + '{{ item }}{% endfor %}';
		var loopBack = compileChainToTwig(parseTwigToChain('{% for item in tracks %}{{ item }}{% endfor %}')).replace(/\s+/g, ' ').trim();

		if (loopBack !== loop) {
			return false;
		}

		if (compileChainToTwig(parseTwigToChain(loop)).replace(/\s+/g, ' ').trim() !== loop) {
			return false;
		}

		var spin = '{% for __w in range(0, 50) if ready %}' + LOOP_FLAGS + '{{ title }}{% endfor %}';
		var spinBack = compileChainToTwig(parseTwigToChain('{% for __w in range(0, 50) if ready %}{{ title }}{% endfor %}')).replace(/\s+/g, ' ').trim();

		if (spinBack !== spin) {
			return false;
		}

		var one = parseTwigToChain('{{ a }}');

		if (one.nodes.length !== 1 || one.nodes[0].type !== 'field' || one.nodes[0].props.ref !== 'a') {
			return false;
		}

		var innerSrc = '{% for item in tracks %}' + LOOP_FLAGS + '{{ item.name }}{% endfor %}';
		var inner = parseTwigToChain(innerSrc);
		var loopNode = inner.nodes.filter(function (node) { return node.type === 'for'; })[0];
		var fieldNode = inner.nodes.filter(function (node) { return node.type === 'field'; })[0];
		var linked = inner.edges.some(function (edge) {
			return loopNode && fieldNode && edge.from === loopNode.id && edge.fromPort === 'body' && edge.to === fieldNode.id;
		});

		if (!linked || inner.nodes.length !== 2) {
			return false;
		}

		if (compileChainToTwig(inner).replace(/\s+/g, ' ').trim() !== innerSrc) {
			return false;
		}

		var nestedSrc = '{% if artist_name %}{{ artist_name }} ({{ artist_life_span_begin }}{% if artist_area_life_span_ended %} - {{ artist_area_life_span_ended }}{% endif %}){% else %}-{% endif %}';
		var nested = parseTwigToChain(nestedSrc);
		var nestedBack = compileChainToTwig(nested).replace(/\s+/g, ' ').trim();

		if (nestedBack !== nestedSrc.replace(/\s+/g, ' ').trim()) {
			return false;
		}

		var ifs = nested.nodes.filter(function (node) {
			return node.type === 'if';
		});

		if (ifs.length !== 2) {
			return false;
		}

		var outer = ifs[0].y <= ifs[1].y ? ifs[0] : ifs[1];
		var innerIf = outer.id === ifs[0].id ? ifs[1] : ifs[0];

		function portNodes(fromId, port) {
			return nested.edges.filter(function (edge) {
				return edge.from === fromId && edge.fromPort === port;
			}).map(function (edge) {
				return nested.nodes.find(function (node) {
					return node.id === edge.to;
				});
			}).filter(Boolean);
		}

		var yesNodes = portNodes(outer.id, 'yes');
		var noNodes = portNodes(outer.id, 'no');

		if (!yesNodes.length || !noNodes.length) {
			return false;
		}

		var yesTop = Math.min.apply(null, yesNodes.map(function (node) { return node.y; }));
		var noTop = Math.min.apply(null, noNodes.map(function (node) { return node.y; }));

		if (!(yesTop < noTop)) {
			return false;
		}

		var paren = nested.nodes.find(function (node) {
			return node.type === 'text' && String((node.props || {}).text).indexOf(')') !== -1;
		});
		var innerKids = portNodes(innerIf.id, 'yes').concat(portNodes(innerIf.id, 'no'));

		if (!paren || paren.x <= innerIf.x || paren.y !== innerIf.y) {
			return false;
		}

		if (!innerKids.length || !innerKids.every(function (node) { return node.y > innerIf.y; })) {
			return false;
		}

		function nextNode(fromId) {
			var edge = nested.edges.filter(function (item) {
				return item.from === fromId && item.fromPort === 'next';
			})[0];

			if (!edge) {
				return null;
			}

			return nested.nodes.find(function (node) {
				return node.id === edge.to;
			}) || null;
		}

		var nameNode = nested.nodes.find(function (node) {
			return node.type === 'field' && (node.props || {}).ref === 'artist_name';
		});
		var openNode = nameNode ? nextNode(nameNode.id) : null;
		var beginNode = openNode ? nextNode(openNode.id) : null;
		var yesEdges = nested.edges.filter(function (edge) {
			return edge.from === outer.id && edge.fromPort === 'yes';
		});

		if (!nameNode || !openNode || openNode.type !== 'text' || !beginNode || beginNode.type !== 'field') {
			return false;
		}

		if (openNode.y !== nameNode.y || beginNode.y !== nameNode.y) {
			return false;
		}

		if (!(nameNode.x < openNode.x && openNode.x < beginNode.x)) {
			return false;
		}

		if (yesEdges.length !== 1 || yesEdges[0].to !== nameNode.id) {
			return false;
		}

		var seqSrc = '{{ a }} / {{ b }}';
		var seqModel = parseTwigToChain(seqSrc);

		if (compileChainToTwig(seqModel) !== seqSrc) {
			return false;
		}

		if (seqModel.edges.length !== 2 || seqModel.edges.some(function (edge) { return edge.fromPort !== 'next'; })) {
			return false;
		}

		if (seqModel.edges[0].to !== seqModel.edges[1].from) {
			return false;
		}

		var seqOrder = seqModel.nodes.slice().sort(function (a, b) { return a.x - b.x; });

		if (seqOrder.length !== 3 || seqOrder[0].type !== 'field' || seqOrder[1].type !== 'text' || seqOrder[2].type !== 'field') {
			return false;
		}

		if (seqOrder[0].y !== seqOrder[1].y || seqOrder[1].y !== seqOrder[2].y) {
			return false;
		}

		var bare = parseTwigToChain('{% if a %}{{ b }}{% endif %}');
		var bareIf = bare.nodes.filter(function (node) { return node.type === 'if'; })[0];
		var bareNo = bare.edges.some(function (edge) {
			return bareIf && edge.from === bareIf.id && edge.fromPort === 'no';
		});

		var side = linkAnchors(
			{ x: 298, y: 128, w: 210, h: 101 },
			{ x: 534, y: 128, w: 210, h: 141 }
		);
		var under = linkAnchors(
			{ x: 48, y: 56, w: 210, h: 160 },
			{ x: 48, y: 280, w: 210, h: 100 }
		);
		var leftHit = borderToward({ x: 298, y: 128, w: 210, h: 101 }, { x: 100, y: 178 });

		if (side.a.x !== 508 || side.b.x !== 534 || side.a.y !== side.b.y) {
			return false;
		}

		if (under.a.y !== 216 || under.b.y !== 280 || under.a.x !== under.b.x) {
			return false;
		}

		if (leftHit.x !== 298 || leftHit.y !== 178) {
			return false;
		}

		if (bareNo) {
			return false;
		}

		var broken = compileChainToTwig({
			nodes: [{ id: 't', type: 'text', x: 0, y: 0, props: { text: 'a\nb' } }],
			edges: []
		});

		if (broken !== 'a{br}b') {
			return false;
		}

		var enumSrc = '{% for item in tracks %}{% set n = loop.index0 + 1 %}' + LOOP_FLAGS + '{{ n }}{% endfor %}';
		var enumModel = parseTwigToChain(enumSrc);
		var enumNode = enumModel.nodes.filter(function (node) { return node.type === 'for'; })[0];

		if (!enumNode || enumNode.props.enumerate !== '1' || String(enumNode.props.start) !== '1') {
			return false;
		}

		if (compileChainToTwig(enumModel).replace(/\s+/g, ' ').trim() !== enumSrc) {
			return false;
		}

		var plainLoop = '{% for item in tracks %}{{ item }}{% endfor %}';

		if (compileChainToTwig(parseTwigToChain(plainLoop)).replace(/\s+/g, ' ').trim() !== loop) {
			return false;
		}

		var breakSrc = '{% for item in tracks %}' + LOOP_FLAGS + '{{ a }}{% break %}{{ b }}{% endfor %}';
		var breakModel = parseTwigToChain(breakSrc);
		var breakNode = breakModel.nodes.filter(function (node) { return node.type === 'break'; })[0];

		if (!breakNode || breakModel.nodes.length !== 4) {
			return false;
		}

		if (compileChainToTwig(breakModel).replace(/\s+/g, ' ').trim() !== breakSrc) {
			return false;
		}

		var splitSrc = "{% split value=genres by=',' as='text' start=1 end=2 %}";
		var splitModel = parseTwigToChain(splitSrc);
		var splitNode = splitModel.nodes.filter(function (node) { return node.type === 'split'; })[0];

		if (!splitNode || !splitNode.props || splitNode.props.value !== 'genres' || splitNode.props.as !== 'text') {
			return false;
		}

		if (compileChainToTwig(splitModel).replace(/\s+/g, ' ').trim() !== splitSrc) {
			return false;
		}

		var splitExprSrc = "{% split value=genres|default('a,b') by=',' as='text' %}";
		var splitExprModel = parseTwigToChain(splitExprSrc);
		var splitExprNode = splitExprModel.nodes.filter(function (node) { return node.type === 'split'; })[0];

		if (!splitExprNode || !splitExprNode.props || splitExprNode.props.value !== "genres|default('a,b')") {
			return false;
		}

		if (compileChainToTwig(splitExprModel).replace(/\s+/g, ' ').trim() !== splitExprSrc) {
			return false;
		}

		setCategoryIds(['12']);
		var cat = parseTwigToChain('{{ 12 }}');

		if (cat.nodes.length !== 1 || cat.nodes[0].type !== 'category' || cat.nodes[0].props.id !== '12') {
			setCategoryIds([]);
			return false;
		}

		if (compileChainToTwig(cat).replace(/\s+/g, ' ').trim() !== '{{ 12 }}') {
			setCategoryIds([]);
			return false;
		}

		var unknown = parseTwigToChain('{{ 99 }}');
		setCategoryIds([]);

		if (!(unknown.nodes.length === 1 && unknown.nodes[0].type === 'field' && unknown.nodes[0].props.ref === '99')) {
			return false;
		}

		var eq = parseTwigToChain('{% if single_artist_area_life_span_ended = true %}{% endif %}');
		var eqIf = eq.nodes.filter(function (node) { return node.type === 'if'; })[0];

		if (!eqIf || eqIf.props.value !== 'single_artist_area_life_span_ended' || eqIf.props.compare !== '= true') {
			return false;
		}

		if (compileChainToTwig(eq).replace(/\s+/g, ' ').trim() !== '{% if single_artist_area_life_span_ended == true %}{% endif %}') {
			return false;
		}

		var setSrc = '{% for p in query %}' + LOOP_FLAGS + '{% if p.professionKey == "ACTOR" %}{% set name = p.nameRu %}{% if p.nameRu == "" %}{% if p.nameEn %}{% set name = p.nameEn %}{% endif %}{% endif %}{% if name != "" %}{{ name }}{% if loop.last == false %}, {% endif %}{% endif %}{% endif %}{% endfor %}';
		var setModel = parseTwigToChain(setSrc);
		var setNodes = setModel.nodes.filter(function (node) { return node.type === 'set'; });

		if (setNodes.length !== 2 || setModel.nodes.length === 0) {
			return false;
		}

		if (compileChainToTwig(setModel).replace(/\s+/g, ' ').trim() !== setSrc) {
			return false;
		}

		var prettySrc = '{% if single_artist_name %}{{ single_artist_name }} ({{ single_artist_life_span_begin|date(\'Y\') }}{% if single_artist_area_life_span_ended = true %} - {{ single_artist_end_area_life_span_ended|date(\'Y\') }}{% endif %}){% else %}-{% endif %}';
		var pretty = prettifyTwig(prettySrc);

		if (pretty.indexOf('\n') === -1 || pretty.indexOf('{% endif %})') === -1) {
			return false;
		}

		return compactTwig(pretty) === prettySrc;
	}

	function meetSpan(a0, a1, b0, b1) {
		if (a0 > a1) {
			var swapA = a0;
			a0 = a1;
			a1 = swapA;
		}
		if (b0 > b1) {
			var swapB = b0;
			b0 = b1;
			b1 = swapB;
		}
		var lo = Math.max(a0, b0);
		var hi = Math.min(a1, b1);

		if (lo <= hi) {
			var mid = (lo + hi) / 2;
			return { a: mid, b: mid };
		}

		if (a1 < b0) {
			return { a: a1, b: b0 };
		}

		return { a: a0, b: b1 };
	}

	function axisSpan(start, size) {
		var pad = 8;

		if (size <= pad * 2) {
			return { a0: start + size / 2, a1: start + size / 2 };
		}

		return { a0: start + pad, a1: start + size - pad };
	}

	function linkAnchors(a, b) {
		var acx = a.x + a.w / 2;
		var acy = a.y + a.h / 2;
		var dx = (b.x + b.w / 2) - acx;
		var dy = (b.y + b.h / 2) - acy;

		if (Math.abs(dx) >= Math.abs(dy)) {
			var y = meetSpan(axisSpan(a.y, a.h).a0, axisSpan(a.y, a.h).a1, axisSpan(b.y, b.h).a0, axisSpan(b.y, b.h).a1);

			return {
				a: { x: dx >= 0 ? a.x + a.w : a.x, y: y.a },
				b: { x: dx >= 0 ? b.x : b.x + b.w, y: y.b }
			};
		}

		var x = meetSpan(axisSpan(a.x, a.w).a0, axisSpan(a.x, a.w).a1, axisSpan(b.x, b.w).a0, axisSpan(b.x, b.w).a1);

		return {
			a: { x: x.a, y: dy >= 0 ? a.y + a.h : a.y },
			b: { x: x.b, y: dy >= 0 ? b.y : b.y + b.h }
		};
	}

	function borderToward(rect, point) {
		var pad = 8;
		var left = rect.x;
		var right = rect.x + rect.w;
		var top = rect.y;
		var bottom = rect.y + rect.h;
		var inside = point.x > left && point.x < right && point.y > top && point.y < bottom;
		var x = Math.min(Math.max(point.x, left), right);
		var y = Math.min(Math.max(point.y, top), bottom);

		if (inside) {
			var dL = point.x - left;
			var dR = right - point.x;
			var dT = point.y - top;
			var dB = bottom - point.y;
			var best = Math.min(dL, dR, dT, dB);

			if (best === dL) {
				x = left;
			} else if (best === dR) {
				x = right;
			} else if (best === dT) {
				y = top;
			} else {
				y = bottom;
			}
		}

		if (x === left || x === right) {
			var yPad = Math.min(pad, rect.h / 2);
			y = Math.min(Math.max(y, top + yPad), bottom - yPad);
		} else {
			var xPad = Math.min(pad, rect.w / 2);
			x = Math.min(Math.max(x, left + xPad), right - xPad);
		}

		return { x: x, y: y };
	}

	var api = {
		compileChainToTwig: compileChainToTwig,
		parseTwigToChain: parseTwigToChain,
		prettifyTwig: prettifyTwig,
		compactTwig: compactTwig,
		setCategoryIds: setCategoryIds,
		chainSelfCheck: chainSelfCheck,
		linkAnchors: linkAnchors,
		borderToward: borderToward
	};

	root.ParserKitChain = api;

	if (typeof module !== 'undefined' && module.exports) {
		module.exports = api;
	}
})(typeof globalThis !== 'undefined' ? globalThis : this);
