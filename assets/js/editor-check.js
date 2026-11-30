/*
 * affilinode – Seitenleiste „Produkte im Beitrag“ im Block-Editor (EditorCheck.php).
 *
 * Prüft den aktuellen Inhalt (auch ungespeichert): lieferbar, nur Ersatz/Nachfolger, Preis gesunken – und
 * schlägt andere Beiträge mit denselben Produkten als interne Links vor. Geprüft wird beim Öffnen und auf
 * Knopfdruck, nicht bei jedem Tastendruck.
 *
 * Nachfolger-Hinweis (#127): Ist für ein Produkt des Beitrags ein belegter Nachfolger verfügbar (Link-Wächter),
 * erscheint beim Öffnen ein Hinweis oben im Editor; die Seitenleiste vergleicht alt/neu und ersetzt bzw. ergänzt
 * den Nachfolger direkt im Editor oder blendet den Hinweis aus.
 *
 * Dazu der Kennzeichnungs-Check (#133, Disclosure.php): Abschnitt „Kennzeichnung“ in der Seitenleiste (ganz oben)
 * und – mit „Kennzeichnung vor dem Veröffentlichen prüfen“ – eine Vorab-Prüfung beim Veröffentlichen, die nie
 * blockiert. „Hinweis einfügen“ und „rel ergänzen“ ändern nur den Inhalt im Editor; gespeichert (mit Revision)
 * wird erst beim Speichern.
 */
(function (w) {
	'use strict';
	var wp = w.wp;
	if (!wp || !wp.plugins || !wp.element || !wp.data || !wp.apiFetch) { return; }
	var el = wp.element.createElement;
	var useState = wp.element.useState;
	var useEffect = wp.element.useEffect;
	var c = wp.components;
	var t = (w.affilinodeEditorCheck && w.affilinodeEditorCheck.texts) || {};
	var Panel = (wp.editor && wp.editor.PluginDocumentSettingPanel) || (wp.editPost && wp.editPost.PluginDocumentSettingPanel);
	if (!Panel) { return; }

	var STATUS = { ok: 'ok', dead: 'dead', successor: 'successor', replacement: 'replacement' };
	var COLORS = { ok: '#00703c', dead: '#b32d2e', successor: '#996800', replacement: '#996800' };

	/*
	 * Kennung in den Boxen des Beitrags ersetzen: affilinode-Blöcke (Attribute id/ids) und Shortcode-Blöcke
	 * ([affilinode_… id="…"], auch die alten [ac_…]). Ersetzt wird nur die exakte Kennung, nie Teile davon. Liefert die Zahl der Boxen.
	 */
	function replaceId(from, to) {
		var be = wp.data.select('core/block-editor');
		var act = wp.data.dispatch('core/block-editor');
		if (!be || !act || !from || !to) { return 0; }
		var swap = function (list) {
			var parts = String(list || '').split(',');
			var hit = false;
			parts = parts.map(function (p) { if (p.trim() === from) { hit = true; return to; } return p; });
			return hit ? parts.join(',') : null;
		};
		var inShortcode = new RegExp('(\\[(?:affilinode|ac)_[a-z_]+[^\\]]*?\\b(?:id|ids)=")([^"]*)(")', 'g');
		var count = 0;
		function walk(blocks) {
			blocks.forEach(function (b) {
				var attrs = b.attributes || {};
				if (b.name.indexOf('affilinode/') === 0 || b.name.indexOf('affiliate-central/') === 0) {
					var patch = {};
					['id', 'ids'].forEach(function (k) {
						if (attrs[k]) { var next = swap(attrs[k]); if (next !== null) { patch[k] = next; } }
					});
					if (Object.keys(patch).length) { act.updateBlockAttributes(b.clientId, patch); count++; }
				} else if (b.name === 'core/shortcode' && attrs.text && attrs.text.indexOf(from) !== -1) {
					var changed = false;
					var text = attrs.text.replace(inShortcode, function (m, a, list, z) {
						var next = swap(list);
						if (next === null) { return m; }
						changed = true;
						return a + next + z;
					});
					if (changed) { act.updateBlockAttributes(b.clientId, { text: text }); count++; }
				}
				if (b.innerBlocks && b.innerBlocks.length) { walk(b.innerBlocks); }
			});
		}
		walk(be.getBlocks());
		return count;
	}

	// ─── Kennzeichnungs-Check (#133, Disclosure.php) ─────────────────────────────
	var D = (w.affilinodeEditorCheck && w.affilinodeEditorCheck.disclosure) || {};
	var dt = D.texts || {};
	var SEVERITY = { error: '#b32d2e', warning: '#996800', info: '#50575e' };

	function check() {
		var editor = wp.data.select('core/editor');
		return wp.apiFetch({
			path: '/affilinode/v1/editor-check',
			method: 'POST',
			data: { content: (editor && editor.getEditedPostContent()) || '', post_id: (editor && editor.getCurrentPostId()) || 0 },
		});
	}

	/* rel um sponsored und nofollow ergänzen, vorhandene Werte (noopener …) bleiben. */
	function relTokens(rel) {
		var list = String(rel || '').split(/\s+/).filter(Boolean);
		var lower = list.map(function (x) { return x.toLowerCase(); });
		['sponsored', 'nofollow'].forEach(function (x) { if (lower.indexOf(x) === -1) { list.push(x); } });
		return list.join(' ');
	}

	function decode(s) {
		var ta = w.document.createElement('textarea');
		ta.innerHTML = s;
		return ta.value;
	}

	var ATTR = function (name) { return new RegExp('\\s' + name + '\\s*=\\s*(?:"([^"]*)"|\'([^\']*)\'|([^\\s"\'>]+))', 'i'); };
	function attrValue(m) { return m[1] !== undefined ? m[1] : (m[2] !== undefined ? m[2] : m[3]); }

	/* <a>-Tags mit einer der gemeldeten Adressen (hrefs, entschlüsselt) um rel ergänzen. */
	function fixAnchors(html, hrefs) {
		var n = 0;
		var out = String(html).replace(/<a\b[^>]*>/gi, function (tag) {
			var h = tag.match(ATTR('href'));
			if (!h || hrefs.indexOf(decode(attrValue(h))) === -1) { return tag; }
			var r = tag.match(ATTR('rel'));
			if (r) {
				var next = relTokens(attrValue(r));
				if (next === attrValue(r)) { return tag; }
				n++;
				return tag.replace(r[0], ' rel="' + next + '"');
			}
			n++;
			return tag.slice(0, -1) + ' rel="sponsored nofollow">';
		});
		return { html: out, n: n };
	}

	/* Alle Blöcke durchgehen: HTML-Attribute (Absätze, Listen, klassischer Block, HTML-Block) und rel von Button/Bild. */
	function fixRel(hrefs) {
		var be = wp.data.select('core/block-editor');
		var act = wp.data.dispatch('core/block-editor');
		if (!be || !act || !hrefs || !hrefs.length) { return 0; }
		var count = 0;
		function walk(blocks) {
			blocks.forEach(function (b) {
				var attrs = b.attributes || {};
				var patch = {};
				Object.keys(attrs).forEach(function (k) {
					var v = attrs[k];
					var s = typeof v === 'string' ? v : (v && typeof v.toHTMLString === 'function' ? v.toHTMLString() : null);
					if (s && s.indexOf('<a') !== -1) {
						var r = fixAnchors(s, hrefs);
						if (r.n) { patch[k] = r.html; count += r.n; }
					}
				});
				var link = attrs.href || (b.name === 'core/button' ? attrs.url : '');
				if (link && hrefs.indexOf(link) !== -1 && relTokens(attrs.rel) !== (attrs.rel || '')) {
					patch.rel = relTokens(attrs.rel);
					count++;
				}
				if (Object.keys(patch).length) { act.updateBlockAttributes(b.clientId, patch); }
				if (b.innerBlocks && b.innerBlocks.length) { walk(b.innerBlocks); }
			});
		}
		walk(be.getBlocks());
		return count;
	}

	/* Hinweis als Absatz-Block oben bzw. am Ende einfügen. */
	function insertNotice(inner, where) {
		var be = wp.data.select('core/block-editor');
		var act = wp.data.dispatch('core/block-editor');
		if (!be || !act || !wp.blocks || !inner) { return false; }
		var block = wp.blocks.createBlock('core/paragraph', { content: inner, className: 'affilinode-disclosure' });
		act.insertBlocks([block], where === 'end' ? be.getBlockCount() : 0, undefined, false);
		return true;
	}

	function Disclosure(props) {
		var res = props.result;
		var note = useState(null);
		if (!res) { return null; }
		var body = [];
		if (note[0]) {
			body.push(el(c.Notice, { key: 'n', status: note[0].ok ? 'success' : 'warning', isDismissible: false }, note[0].text));
		}
		if (!res.issues || !res.issues.length) {
			body.push(el('p', { key: 'ok', style: { color: '#00703c', fontSize: '12px' } }, res.links || res.amazon ? (dt.ok || '') : (dt.noLinks || '')));
			return el('div', { style: props.style }, body);
		}
		var fixes = {};
		body.push(el('ul', { key: 'i', style: { margin: '0 0 8px' } }, res.issues.map(function (issue) {
			if (issue.fix) { fixes[issue.fix] = issue; }
			return el('li', { key: issue.code, style: { fontSize: '12px', color: SEVERITY[issue.severity] || '#50575e', marginBottom: '4px' } }, '● ' + issue.message);
		})));
		var buttons = [];
		if (fixes.notice && res.notice && (res.notice.top || res.notice.end)) {
			buttons.push(el(c.Button, {
				key: 'notice', variant: 'secondary', size: 'small', style: { marginRight: '6px' },
				onClick: function () {
					var ok = insertNotice(res.notice.top || res.notice.end, res.notice.top ? 'top' : 'end');
					note[1]({ ok: ok, text: ok ? (dt.inserted || '') : '' });
					if (ok && props.onFixed) { props.onFixed(); }
				},
			}, dt.notice || ''));
		}
		if (fixes.rel) {
			buttons.push(el(c.Button, {
				key: 'rel', variant: 'secondary', size: 'small',
				onClick: function () {
					var n = fixRel(fixes.rel.hrefs || []);
					note[1]({ ok: n > 0, text: n ? ((n === 1 ? dt.relDone : (dt.relDoneMany || dt.relDone)) || '').replace('%d', n) : (dt.relNone || '') });
					if (n && props.onFixed) { props.onFixed(); }
				},
			}, dt.rel || ''));
		}
		if (buttons.length) { body.push(el('div', { key: 'b' }, buttons)); }
		body.push(el('p', { key: 'h', style: { fontSize: '12px', color: '#50575e' } }, dt.hint || ''));
		return el('div', { style: props.style }, body);
	}

	/* Vorab-Prüfung beim Veröffentlichen: blockiert nie, abschaltbar (Einstellung disclosure_warn). */
	function PrePublishCheck() {
		var state = useState(null);
		function run() { check().then(function (res) { state[1]((res && res.disclosure) || null); }).catch(function () { state[1](null); }); }
		useEffect(function () { run(); }, []);
		var PrePublish = (wp.editor && wp.editor.PluginPrePublishPanel) || (wp.editPost && wp.editPost.PluginPrePublishPanel);
		var res = state[0];
		if (!PrePublish || !res || (!res.issues.length && !res.links && !res.amazon)) { return null; }
		return el(PrePublish, { title: dt.prePublish || 'affilinode', initialOpen: res.issues.length > 0 },
			el(Disclosure, { result: res, onFixed: function () { w.setTimeout(run, 300); } }));
	}

	/*
	 * Nachfolger ergänzen (#127): hinter die erste Box mit der Kennung eine zweite Box mit dem Nachfolger setzen –
	 * affilinode-Block als Kopie mit neuer id (Mehrfach-Box: Produkt-Block), Shortcode-Block als neuer Shortcode.
	 * Liefert 1 bei Erfolg, sonst 0.
	 */
	function addAfter(from, to) {
		var be = wp.data.select('core/block-editor');
		var act = wp.data.dispatch('core/block-editor');
		if (!be || !act || !wp.blocks || !from || !to) { return 0; }
		var has = function (list) { return String(list || '').split(',').some(function (p) { return p.trim() === from; }); };
		var found = null;
		function walk(blocks) {
			blocks.some(function (b) {
				var attrs = b.attributes || {};
				if ((b.name.indexOf('affilinode/') === 0 || b.name.indexOf('affiliate-central/') === 0) && (has(attrs.id) || has(attrs.ids))) {
					found = b;
				} else if (b.name === 'core/shortcode' && attrs.text && attrs.text.indexOf(from) !== -1) {
					found = b;
				} else if (b.innerBlocks && b.innerBlocks.length) {
					walk(b.innerBlocks);
				}
				return !!found;
			});
		}
		walk(be.getBlocks());
		if (!found) { return 0; }
		var block;
		if (found.name === 'core/shortcode') {
			block = wp.blocks.createBlock('core/shortcode', { text: '[affilinode_product id="' + to + '"]' });
		} else if (has(found.attributes.id)) {
			block = wp.blocks.createBlock(found.name, Object.assign({}, found.attributes, { id: to }));
		} else {
			block = wp.blocks.createBlock('affilinode/product', { id: to });
		}
		var root = be.getBlockRootClientId(found.clientId) || undefined;
		act.insertBlocks(block, be.getBlockIndex(found.clientId) + 1, root);
		return 1;
	}

	/* „2026-09“ → „September 2026“ in der Sprache des Editors */
	function month(value) {
		var m = /^(\d{4})-(\d{2})$/.exec(value || '');
		if (!m) { return '–'; }
		try {
			return new Date(Date.UTC(+m[1], +m[2] - 1, 15)).toLocaleDateString(document.documentElement.lang || undefined, { month: 'long', year: 'numeric' });
		} catch { return value; }
	}

	function price(value, currency) {
		if (value === null || value === undefined) { return t.noOffer || '–'; }
		try {
			return Number(value).toLocaleString(document.documentElement.lang || undefined, { style: 'currency', currency: currency || 'EUR' });
		} catch { return String(value) + ' ' + (currency || ''); }
	}

	/* Hinweis oben im Editor beim Öffnen eines Beitrags mit abgelösten Produkten (#127) */
	function notify(list) {
		var notices = wp.data.dispatch('core/notices');
		if (!notices || !list.length) { return; }
		var text = ((list.length === 1 ? t.succNotice : (t.succNoticeMany || t.succNotice)) || '').replace('%d', list.length);
		notices.createNotice('info', text, {
			id: 'affilinode-successors',
			isDismissible: true,
			actions: [{
				label: t.succShow || '',
				onClick: function () {
					var name = 'affilinode-editor-check/affilinode-editor-check';
					['core/editor', 'core/edit-post'].some(function (store) {
						var s = wp.data.select(store);
						var d = wp.data.dispatch(store);
						if (!s || !d || !d.toggleEditorPanelOpened || !s.isEditorPanelOpened) { return false; }
						if (!s.isEditorPanelOpened(name)) { d.toggleEditorPanelOpened(name); }
						return true;
					});
					var edit = wp.data.dispatch('core/edit-post');
					if (edit && edit.openGeneralSidebar) { edit.openGeneralSidebar('edit-post/document'); }
				},
			}],
		});
	}

	function Successor(props) {
		var f = props.item;
		var s = f.successor || {};
		var rows = [
			[t.succReleased || '', month(s.previousReleaseDate), month(s.releaseDate), ''],
			[t.succPrice || '', price(s.price && s.price.old, s.price && s.price.currency), price(s.price && s.price.new, s.price && s.price.currency), ''],
		].concat((s.specs || []).map(function (r) { return [r.label, r.old || '–', r.new || '–', r.better]; }));
		var postId = (wp.data.select('core/editor') && wp.data.select('core/editor').getCurrentPostId()) || 0;
		return el('li', { style: { padding: '8px 0', borderBottom: '1px solid #f0f0f1' } },
			el('strong', null, f.title + ' → ' + s.title),
			el('div', { style: { fontSize: '12px', color: '#50575e' } }, (t.succEvidence || '') + ' ' + (s.evidence || '') + (s.evidenceDetail ? ' – ' + s.evidenceDetail : '')),
			el('table', { style: { fontSize: '12px', margin: '4px 0', borderCollapse: 'collapse' } },
				el('tbody', null, rows.map(function (r, i) {
					return el('tr', { key: i },
						el('th', { style: { textAlign: 'left', fontWeight: 'normal', color: '#50575e', paddingRight: '6px' } }, r[0]),
						el('td', { style: { paddingRight: '6px', fontWeight: r[3] === 'old' ? 600 : 'normal' } }, r[1]),
						el('td', { style: { fontWeight: r[3] === 'new' ? 600 : 'normal' } }, r[2]));
				}))),
			el('div', { style: { display: 'flex', flexWrap: 'wrap', gap: '4px' } },
				el(c.Button, {
					variant: 'secondary',
					size: 'small',
					onClick: function () {
						var n = replaceId(f.ref, s.productId);
						props.onDone(n ? ((n === 1 ? t.replaced : (t.replacedMany || t.replaced)) || '').replace('%d', n) : (t.notFound || ''), n > 0);
					},
				}, t.succReplace || ''),
				el(c.Button, {
					variant: 'secondary',
					size: 'small',
					onClick: function () {
						var n = addAfter(f.ref, s.productId);
						props.onDone(n ? (t.succAdded || '') : (t.notFound || ''), n > 0);
					},
				}, t.succAdd || ''),
				el(c.Button, {
					variant: 'tertiary',
					size: 'small',
					onClick: function () {
						wp.apiFetch({ path: '/affilinode/v1/link-guard/ignore', method: 'POST', data: { post: postId, ref: f.ref, ignored: true } })
							.then(function () { props.onDone(t.succHidden || '', true); }, function (err) { props.onDone((err && err.message) || '', false); });
					},
				}, t.succHide || '')));
	}

	function copy(text, done) {
		if (w.navigator.clipboard) {
			w.navigator.clipboard.writeText(text).then(done, function () {});
		}
	}

	function Item(props) {
		var item = props.item;
		var copied = useState('');
		var label = t[STATUS[item.status] || 'replacement'] || item.status;
		var children = [
			el('strong', { key: 't' }, item.title),
			el('div', { key: 's', style: { color: COLORS[item.status] || '#996800', fontSize: '12px' } },
				'● ' + label + (item.status === 'dead' && item.statusText ? ' (' + item.statusText + ')' : '') +
				(item.shownAs ? ': ' + item.shownAs : '')),
		];
		if (item.shownAsId && item.status !== 'ok' && item.status !== 'dead') {
			children.push(el('div', { key: 'r', style: { marginTop: '4px' } },
				el(c.Button, {
					variant: 'secondary',
					size: 'small',
					onClick: function () {
						var n = replaceId(item.id, item.shownAsId);
						props.onReplaced(n ? ((n === 1 ? t.replaced : (t.replacedMany || t.replaced)) || '').replace('%d', n) : (t.notFound || ''), n > 0);
					},
				}, t.replace || '')));
		}
		if (item.price) {
			children.push(el('div', { key: 'p', style: { fontSize: '12px' } },
				item.price + (item.shop ? ' · ' + item.shop : '') +
				(item.drop ? ' · ' + (t.dropped || '') + ' −' + item.drop + ' %' : '')));
		}
		var open = (item.posts || []).filter(function (p) { return !p.linked; });
		if (open.length) {
			children.push(el('div', { key: 'l', style: { marginTop: '6px', fontSize: '12px' } },
				el('div', { style: { color: '#50575e' } }, t.links || ''),
				el('ul', { style: { margin: '4px 0 0 16px', listStyle: 'disc' } }, open.map(function (p) {
					return el('li', { key: p.id },
						el('a', { href: p.link, target: '_blank', rel: 'noopener' }, p.title || ('#' + p.id)), ' ',
						el(c.Button, {
							variant: 'link',
							onClick: function () {
								copy('<a href="' + p.link + '">' + (p.title || p.link).replace(/</g, '&lt;') + '</a>', function () { copied[1](p.link); });
							},
						}, copied[0] === p.link ? (t.copied || '') : (t.copy || '')));
				}))));
		}
		return el('li', { style: { padding: '8px 0', borderBottom: '1px solid #f0f0f1' } }, children);
	}

	function CheckPanel() {
		var state = useState({ loading: false, items: null, error: '', successors: [], disclosure: null });
		var s = state[0];
		function run(first) {
			if (!wp.data.select('core/editor')) { return; }
			state[1]({ loading: true, items: s.items, error: '', successors: s.successors, disclosure: s.disclosure });
			check().then(function (res) {
				var succ = (res && res.successors) || [];
				state[1]({ loading: false, items: (res && res.items) || [], error: '', successors: succ, disclosure: (res && res.disclosure) || null });
				// Beim Öffnen: Hinweis oben im Editor, wenn ein Nachfolger verfügbar ist (#127)
				if (first === true) { notify(succ); }
			}).catch(function (err) {
				state[1]({ loading: false, items: null, error: (err && err.message) || '', successors: [], disclosure: null });
			});
		}
		useEffect(function () { run(true); }, []);
		var body = [];
		if (s.note) {
			body.push(el(c.Notice, { key: 'note', status: s.ok ? 'success' : 'warning', isDismissible: false }, s.note));
		}
		// Reihenfolge: Kennzeichnung (#133), Nachfolger (#127), Produkte
		if (s.disclosure) {
			body.push(el('h3', { key: 'dh', style: { fontSize: '13px', margin: '8px 0 4px' } }, dt.title || ''));
			body.push(el(Disclosure, { key: 'd', result: s.disclosure, onFixed: function () { w.setTimeout(run, 300); } }));
		}
		if (s.successors && s.successors.length) {
			body.push(el('h3', { key: 'sh', style: { fontSize: '13px', margin: '8px 0 0' } }, t.succTitle || ''));
			body.push(el('ul', { key: 'su', style: { margin: 0 } }, s.successors.map(function (item) {
				return el(Successor, {
					key: item.ref,
					item: item,
					onDone: function (msg, ok) {
						state[1]({
							loading: false,
							items: s.items,
							error: '',
							note: msg,
							ok: ok,
							successors: ok ? s.successors.filter(function (x) { return x.ref !== item.ref; }) : s.successors,
							disclosure: s.disclosure,
						});
					},
				});
			})));
		}
		if (s.error) {
			body.push(el(c.Notice, { key: 'e', status: 'error', isDismissible: false }, (t.failed || '') + ' ' + s.error));
		} else if (s.items && !s.items.length) {
			body.push(el('p', { key: 'n' }, t.none || ''));
		} else if (s.items) {
			body.push(el('ul', { key: 'i', style: { margin: 0 } }, s.items.map(function (item) {
				return el(Item, { key: item.id, item: item, onReplaced: function (msg, ok) { state[1]({ loading: false, items: s.items, error: '', note: msg, ok: ok, successors: s.successors, disclosure: s.disclosure }); } });
			})));
			if (!s.items.some(function (i) { return i.posts && i.posts.length; })) {
				body.push(el('p', { key: 'h', style: { fontSize: '12px', color: '#50575e' } }, t.hint || ''));
			}
		}
		body.push(el(c.Button, { key: 'b', variant: 'secondary', isBusy: s.loading, disabled: s.loading, onClick: run, style: { marginTop: '8px' } },
			s.loading ? (t.checking || '') : (t.check || '')));
		return el(Panel, { name: 'affilinode-editor-check', title: t.title || 'affilinode' }, body);
	}

	wp.plugins.registerPlugin('affilinode-editor-check', { render: CheckPanel, icon: 'cart' });
	if (D.warn) {
		wp.plugins.registerPlugin('affilinode-disclosure-check', { render: PrePublishCheck, icon: 'megaphone' });
	}
})(window);
