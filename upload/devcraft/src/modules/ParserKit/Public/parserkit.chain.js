/**
 * Конструктор цепочки → Twig и обратно.
 * Граф в базе не хранится. Разбор только своего диалекта.
 */
(function (root) {
	'use strict';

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

			if (node.type === 'text') {
				return props.text || '';
			}
			if (node.type === 'field') {
				return '{{ ' + (props.ref || '') + ' }}';
			}
			if (node.type === 'date') {
				return '{{ ' + (props.ref || '') + "|date('" + (props.format || 'd.m.Y') + "') }}";
			}
			if (node.type === 'if') {
				var cond = ((props.value || '') + ' ' + (props.compare || '')).trim();
				var yes = children(node.id, 'yes').map(compileNode).join('');
				var no = children(node.id, 'no').map(compileNode).join('');
				var out = '{% if ' + cond + ' %}' + yes;

				if (no !== '') {
					out += '{% else %}' + no;
				}

				return out + '{% endif %}';
			}
			if (node.type === 'for') {
				var item = props.item || 'item';
				var list = props.list || '';
				var body = children(node.id, 'body').map(compileNode).join('');

				return '{% for ' + item + ' in ' + list + ' %}' + body + '{% endfor %}';
			}
			if (node.type === 'while') {
				var max = parseInt(props.max, 10);

				if (!max || max < 1) {
					max = 50;
				}

				var wcond = (props.cond || 'true').trim();
				var wbody = children(node.id, 'body').map(compileNode).join('');

				return '{% for __w in range(0, ' + max + ') if ' + wcond + ' %}' + wbody + '{% endfor %}';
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
			var matched = cond.match(/^(.+?)\s+((?:==|!=|>=|<=|>|<|is\b|not\b|in\b).+)$/);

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
			var fieldId = uid();
			nodes.push({
				id: fieldId,
				type: 'field',
				x: 40,
				y: 40,
				props: { ref: fieldMatch[1].trim() }
			});
			return fieldId;
		}

		function parseControl() {
			var rest = peek();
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
				var forId = uid();
				nodes.push({
					id: forId,
					type: 'for',
					x: 40,
					y: 40,
					props: { item: forMatch[1], list: forMatch[2].trim() }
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
			linkSeq(ifId, 'no', noIds);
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

				if (/^\{%\s*(endif|endfor|else)\b/.test(rest)) {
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

		var loop = '{% for item in tracks %}{{ item }}{% endfor %}';
		var loopBack = compileChainToTwig(parseTwigToChain(loop)).replace(/\s+/g, ' ').trim();

		if (loopBack !== loop) {
			return false;
		}

		var spin = '{% for __w in range(0, 50) if ready %}{{ title }}{% endfor %}';
		var spinBack = compileChainToTwig(parseTwigToChain(spin)).replace(/\s+/g, ' ').trim();

		if (spinBack !== spin) {
			return false;
		}

		var one = parseTwigToChain('{{ a }}');

		if (one.nodes.length !== 1 || one.nodes[0].type !== 'field' || one.nodes[0].props.ref !== 'a') {
			return false;
		}

		var innerSrc = '{% for item in tracks %}{{ item.name }}{% endfor %}';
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

		return !bareNo;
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
		chainSelfCheck: chainSelfCheck,
		linkAnchors: linkAnchors,
		borderToward: borderToward
	};

	root.ParserKitChain = api;

	if (typeof module !== 'undefined' && module.exports) {
		module.exports = api;
	}
})(typeof globalThis !== 'undefined' ? globalThis : this);
