/**
 * affilinode – Umzug vom Affiliate Toolkit, von AAWP, AffiliateTheme, Lasso, AmaLinks Pro, ASA1/ASA2 und von
 * Amazon-Links in Beiträgen (Vanilla JS, kein Build-Schritt).
 *
 * Spricht nur mit admin-ajax.php (Aktionen affilinode_atkp_{analyse,transfer,status,reset,scan,rewrite,undo,resolve}
 * mit Parameter source, Nonce, manage_network_options bzw. manage_options). Der API-Key bleibt serverseitig.
 * Abschnitt 4 (nur Lasso, AmaLinks Pro, ASA, Amazon-Links): Beiträge mit Vorschau umschreiben und rückgängig machen.
 */
(function (w, d) {
	'use strict';

	var cfg = w.affilinodeMigration || {};
	var L = cfg.i18n || {};
	var blogs = cfg.blogs || [];
	var sources = cfg.sources || [{ key: 'atkp', label: 'ATKP', phases: ['products', 'lists'], status: true }];
	var source = sources[0];
	var allProgress = cfg.progress || {};
	var allAnalysis = {};
	var progress = {};
	var analysis = {};
	var running = {};
	var stopRequested = {};
	var MAX_RETRIES = 4;

	try {
		var remembered = w.localStorage.getItem('acpMigrationSource');
		sources.forEach(function (s) { if (s.key === remembered) { source = s; } });
	} catch { /* ohne Speicher: erste Quelle */ }

	function selectSource(key) {
		if (Object.keys(running).some(function (id) { return running[id]; })) { return; }
		sources.forEach(function (s) { if (s.key === key) { source = s; } });
		try { w.localStorage.setItem('acpMigrationSource', source.key); } catch { /* egal */ }
		allProgress[source.key] = allProgress[source.key] || {};
		allAnalysis[source.key] = allAnalysis[source.key] || {};
		progress = allProgress[source.key];
		analysis = allAnalysis[source.key];
		renderSource();
	}

	function t(key) { return L[key] || key; }
	function el(tag, attrs, children) {
		var n = d.createElement(tag);
		Object.keys(attrs || {}).forEach(function (k) {
			var v = attrs[k];
			if (v === null || v === undefined || v === false) { return; }
			if (k === 'text') { n.textContent = v; } else if (k.slice(0, 2) === 'on') { n.addEventListener(k.slice(2), v); } else { n.setAttribute(k, v === true ? '' : v); }
		});
		(children || []).forEach(function (c) { if (c !== null && c !== undefined) { n.appendChild(typeof c === 'string' ? d.createTextNode(c) : c); } });
		return n;
	}
	function sleep(ms) { return new Promise(function (resolve) { setTimeout(resolve, ms); }); }

	function post(action, data) {
		var body = new URLSearchParams();
		body.set('action', 'affilinode_atkp_' + action);
		body.set('nonce', cfg.nonce);
		body.set('source', source.key);
		Object.keys(data || {}).forEach(function (k) { body.set(k, String(data[k])); });
		return fetch(cfg.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body }).then(function (res) {
			return res.json().catch(function () { return { success: false, data: { message: 'HTTP ' + res.status } }; }).then(function (json) {
				if (json && json.success) { return json.data; }
				var err = new Error((json && json.data && json.data.message) || ('HTTP ' + res.status));
				err.status = (json && json.data && json.data.code) || res.status;
				err.quota = !!(json && json.data && json.data.quota);
				if (json && json.data && json.data.progress) { err.progress = json.data.progress; }
				throw err;
			});
		});
	}

	var root = d.getElementById('acp-migration-root');
	if (!root) { return; }

	// ─── 0. Quelle ───────────────────────────────────────────────────────────
	var intro = el('p');
	var details = el('p', { class: 'description' });
	var sourceSection = el('div', {}, [
		el('h2', { class: 'title', text: t('sourceTitle') }),
		el('fieldset', {}, [el('legend', { class: 'screen-reader-text', text: t('sourceTitle') })].concat(sources.map(function (s) {
			return el('label', { style: 'margin-right:16px;display:inline-block' }, [
				el('input', { type: 'radio', name: 'acp-migration-source', value: s.key, checked: s.key === source.key, onchange: function () { selectSource(s.key); } }),
				' ' + s.label
			]);
		}))),
		intro,
		details
	]);

	// ─── 1. Analyse ──────────────────────────────────────────────────────────
	var analysisHead = el('thead');
	var analysisBody = el('tbody');
	var descriptionPreview = el('div');
	var atkpPreview = el('div');
	var analysisSection = el('div', {}, [
		el('h2', { class: 'title', text: t('analysis') }),
		el('p', {}, [el('button', { type: 'button', class: 'button', text: t('analyseAll'), onclick: function () { analyseAll(); } })]),
		el('table', { class: 'widefat striped' }, [analysisHead, analysisBody]),
		atkpPreview,
		descriptionPreview
	]);

	/** Zahl und Text: „%d“ bzw. „%1$d“ … in der Übersetzung ersetzen. */
	function fill(key, values) {
		var text = t(key);
		values.forEach(function (v, i) { text = text.replace('%' + (i + 1) + '$d', String(v)).replace('%' + (i + 1) + '$s', String(v)); });
		return text.replace('%d', String(values[0]));
	}
	/** „name ×n, name ×n“ – Attribute mit Erklärung, wenn es eine gibt. */
	function namedCounts(map, prefix) {
		return Object.keys(map || {}).map(function (k) { return (L[prefix + k] ? L[prefix + k] + ' (' + k + ')' : k) + ' ×' + map[k]; }).join(', ');
	}

	/**
	 * Vorschau auf Bewertungen, dynamische Listen, nicht übernommene Inhalte und die Beiträge mit Shortcodes und Blöcken
	 * (nur Affiliate Toolkit): was übernommen wird, was ohne Entsprechung bleibt – nichts davon geht stillschweigend verloren.
	 */
	function renderAtkpPreview() {
		atkpPreview.textContent = '';
		atkpPreview.hidden = source.key !== 'atkp';
		if (source.key !== 'atkp') { return; }
		var shown = blogs.filter(function (blog) { return analysis[blog.id] && analysis[blog.id].usage; });
		if (!shown.length) { return; }
		atkpPreview.appendChild(el('h3', { text: t('previewTitle') }));
		shown.forEach(function (blog) {
			var a = analysis[blog.id];
			var lines = [];
			var rev = a.reviews || {};
			if (rev.withTest || rev.withPros || rev.withBadge) {
				lines.push(fill('previewReviews', [rev.withTest || 0, rev.importable || 0, rev.withPros || 0, rev.withBadge || 0]) + (rev.unclear ? ' ' + fill('previewReviewsUnclear', [rev.unclear]) : '') + (rev.capped ? ' ' + t('descriptionsCapped') : ''));
			}
			var dyn = a.dynamicLists || {};
			if (dyn.total) {
				lines.push(fill('previewDynamic', [dyn.total, dyn.withEntries || 0, dyn.entries || 0]) + (!dyn.tablePresent ? ' ' + t('previewDynamicNoTable') : ''));
			}
			var nt = a.notTaken || {};
			if (nt.manualOffers || nt.variations || nt.templates) {
				lines.push(fill('previewNotTaken', [nt.manualOffers || 0, nt.variations || 0, nt.templates || 0]));
			}
			if (a.widgets) { lines.push(fill('previewWidgets', [a.widgets])); }
			var u = a.usage || {};
			var codes = u.shortcodes || {};
			var blocks = u.blocks || {};
			if (u.posts) {
				lines.push(fill('previewUsage', [u.posts, codes.atkp_product || 0, codes.atkp_list || 0, codes.atkp || 0, blocks['atkp/product'] || 0, blocks['atkp/list'] || 0]) + (u.capped ? ' ' + t('descriptionsCapped') : ''));
				if (Object.keys(u.lost || {}).length || Object.keys(u.fields || {}).length) {
					lines.push(fill('previewLost', [u.postsWithLost || 0]) + ' ' + [namedCounts(u.lost, 'attr.'), namedCounts(u.fields, 'field.')].filter(Boolean).join(', '));
				}
				if (Object.keys(u.templates || {}).length) { lines.push(t('previewTemplates') + ' ' + namedCounts(u.templates, 'tpl.')); }
				if (Object.keys(u.ignored || {}).length) { lines.push(t('previewIgnored') + ' ' + namedCounts(u.ignored, 'attr.')); }
			}
			if (!lines.length) { return; }
			atkpPreview.appendChild(el('div', { style: 'margin-bottom:8px' }, [
				blogs.length > 1 ? el('strong', { text: blog.name }) : null
			].concat(lines.map(function (line) { return el('p', { style: 'margin:2px 0', text: line }); }))));
		});
	}

	/** Vorschau der Beschreibungen je Unterseite (nur Affiliate Toolkit): Zahl der Beiträge mit Text, Größe, Beispiele. */
	function renderDescriptionPreview() {
		renderAtkpPreview();
		descriptionPreview.textContent = '';
		descriptionPreview.hidden = source.key !== 'atkp';
		if (source.key !== 'atkp') { return; }
		var shown = blogs.filter(function (blog) { return analysis[blog.id] && analysis[blog.id].descriptions; });
		if (!shown.length) { return; }
		descriptionPreview.appendChild(el('h3', { text: t('descriptionsTitle') }));
		shown.forEach(function (blog) {
			var dsc = analysis[blog.id].descriptions;
			var line = t('descriptionsPreview').replace('%1$d', String(dsc.withText)).replace('%2$d', String(analysis[blog.id].products)).replace('%3$s', String(Math.max(1, Math.round(dsc.bytes / 1024))));
			if (dsc.capped) { line += ' ' + t('descriptionsCapped'); }
			if (dsc.tooShort) { line += ' ' + t('descriptionsShort').replace('%d', String(dsc.tooShort)); }
			if (dsc.protected) { line += ' ' + t('descriptionsProtected').replace('%d', String(dsc.protected)); }
			var box = el('div', { style: 'margin-bottom:8px' }, [el('p', { text: (blogs.length > 1 ? blog.name + ': ' : '') + line })]);
			if ((dsc.examples || []).length) {
				box.appendChild(el('details', {}, [
					el('summary', { text: t('examples') }),
					el('ul', { style: 'margin:4px 0 0 18px;list-style:disc' }, dsc.examples.map(function (ex) {
						return el('li', {}, [el('strong', { text: ex.title || ('#' + ex.id) }), ' – ', ex.text + (ex.text.length >= 200 ? '…' : '')]);
					}))
				]));
			}
			descriptionPreview.appendChild(box);
		});
	}

	/** Lasso, AmaLinks Pro, ASA, Amazon-Links: gleiche Spalten, Zählungen als „Name Anzahl“ (#77). */
	function isLinkSource() { return ['lasso', 'amalinks', 'asa', 'sitestripe'].indexOf(source.key) >= 0; }
	function countList(map) {
		return Object.keys(map || {}).filter(function (k) { return map[k]; }).map(function (k) { return k + ' ' + map[k]; }).join(', ') || '0';
	}

	/** Spalten der Analyse je Quelle. */
	function analysisColumns() {
		if (isLinkSource()) { return [t('posts'), source.key === 'sitestripe' ? t('links') : t('shortcodes'), source.key === 'lasso' ? t('lassoLinks') : (source.key === 'sitestripe' ? t('shortLinks') : t('blocks')), t('asins')]; }
		if (source.key === 'aawp') { return [t('posts'), t('shortcodes'), t('tables'), t('asins')]; }
		if (source.key === 'affiliatetheme') { return [t('products'), t('identifiers'), t('shops'), t('shortcodes')]; }
		return [t('products'), t('lists'), t('shops'), t('identifiers'), t('shortcodes')];
	}
	function analysisCells(a) {
		if (isLinkSource()) {
			var third;
			if (source.key === 'lasso') {
				third = String((a.links && a.links.total) || 0) + ' · Amazon ' + ((a.links && a.links.amazon) || 0) + ', ' + t('otherShops') + ' ' + ((a.links && a.links.other) || 0);
			} else if (source.key === 'sitestripe') {
				third = String(a.short || 0) + (a.unresolved ? ' · ' + t('unresolved') + ' ' + a.unresolved : '');
			} else {
				third = String(a.blocks || 0);
			}
			return [
				String(a.posts || 0) + (a.capped ? '+' : '') + (a.active ? ' · ' + t('stillActive') : ''),
				countList(a.codes),
				third,
				String(a.asins || 0) + (a.capped ? '+' : '') + (a.tags && a.tags.length ? ' · ' + t('tag') + ' ' + a.tags.join(', ') : '')
			];
		}
		if (source.key === 'aawp') {
			var c = a.codes || {};
			return [
				String(a.posts) + (a.capped ? '+' : '') + (a.blocks ? ' · ' + t('blocks') + ' ' + a.blocks : ''),
				'box ' + (c.box || 0) + ', link ' + (c.link || 0) + ', fields ' + (c.fields || 0) + ', table ' + (c.table || 0) + ', bestseller ' + (c.bestseller || 0) + ', new ' + (c['new'] || 0),
				a.tables + ' · ' + t('used') + ' ' + a.tablesUsed + ' · ASINs ' + a.tableAsins,
				String(a.asins) + (a.capped ? '+' : '')
			];
		}
		if (source.key === 'affiliatetheme') {
			var p = a.products || {};
			var codes = a.codes || {};
			var portals = Object.keys(a.portals || {}).map(function (k) { return k + ' ' + a.portals[k]; }).join(', ');
			return [
				String(p.total || 0) + (portals ? ' · ' + portals : ''),
				'ASIN ' + (p.asin || 0) + ', EAN ' + (p.ean || 0) + ', ' + t('titleOnly') + ' ' + (p.title || 0) + (p.none ? ', ' + t('noIdentifier') + ' ' + p.none : ''),
				String(a.shops || 0),
				(a.posts || 0) + (a.capped ? '+' : '') + ' ' + t('postsShort') + ' · [produkte] ' + (codes.products || 0) + ', [produktvergleich] ' + (codes.compare || 0) + ', [preisvergleich] ' + (codes.offers || 0) + ', [infobox] ' + (codes.box || 0) + ', [price] ' + (codes.price || 0) + ', [top_rated] ' + (codes.top_rated || 0)
			];
		}
		return [
			a.products + (a.trashed.products ? ' (+' + a.trashed.products + ' ' + t('trash') + ')' : '') + ' · API ' + a.productsBy.api + ', Feed ' + a.productsBy.datafeed + (a.productsBy.missingShop ? ', ' + t('withoutShop') + ' ' + a.productsBy.missingShop : ''),
			a.lists + ' · ' + t('manual') + ' ' + a.listSources.manual + ', ' + t('search') + ' ' + a.listSources.search + ', ' + t('bestseller') + ' ' + a.listSources.bestseller + (a.listSources.newReleases ? ', ' + t('newReleases') + ' ' + a.listSources.newReleases : '') + (a.listSources.other ? ', ' + t('other') + ' ' + a.listSources.other : ''),
			a.shops + ' · API ' + a.shopTypes.api + ', Feed ' + a.shopTypes.datafeed,
			'ASIN ' + (a.identifiers.with_asin || 0) + ', EAN ' + (a.identifiers.with_ean || 0) + ' (' + t('lists') + ' ' + (a.identifiers.multi_ean || 0) + '), GTIN ' + (a.identifiers.with_gtin || 0) + ', ISBN ' + (a.identifiers.with_isbn || 0) + ', ' + t('moreOffers') + ' ' + (a.identifiers.with_more_offers || 0),
			(a.shortcodes.posts || 0) + ' ' + t('postsShort') + ' · [atkp_product] ' + (a.shortcodes.product_codes || 0) + ', [atkp_list] ' + (a.shortcodes.list_codes || 0) + ', in wp:shortcode ' + (a.shortcodes.in_shortcode_block || 0)
		];
	}
	function analysisRow(blog) {
		var a = analysis[blog.id];
		var cells = a ? analysisCells(a) : analysisColumns().map(function () { return '–'; });
		return el('tr', {}, [el('td', {}, [el('strong', { text: blog.name }), el('br'), el('code', { text: '#' + blog.id })])]
			.concat(cells.map(function (c) { return el('td', { text: c }); }))
			.concat([el('td', {}, [el('button', { type: 'button', class: 'button button-small', text: t('analyse'), onclick: function () { analyse(blog); } })])]));
	}
	function renderAnalysis() {
		analysisHead.textContent = '';
		analysisHead.appendChild(el('tr', {}, [t('blog')].concat(analysisColumns(), [t('actions')]).map(function (h) { return el('th', { text: h }); })));
		analysisBody.textContent = '';
		blogs.forEach(function (blog) { analysisBody.appendChild(analysisRow(blog)); });
	}
	function analyse(blog) {
		var target = analysis;
		return post('analyse', { blog: blog.id }).then(function (data) {
			target[blog.id] = data;
			renderAnalysis();
			renderDescriptionPreview();
			renderTransfer();
		}).catch(function (err) { w.alert(t('error') + ': ' + err.message); });
	}
	function analyseAll() {
		return blogs.reduce(function (p, blog) { return p.then(function () { return analyse(blog); }); }, Promise.resolve());
	}

	// ─── 2. Übertragung ──────────────────────────────────────────────────────
	var transferBody = el('tbody');
	var transferHelp = el('p', { class: 'description' });
	var log = el('div', { class: 'acp-migration-log', style: 'max-height:260px;overflow:auto;margin-top:8px' });
	// Beschreibungen der Produkt-Beiträge mitnehmen (nur Affiliate Toolkit). Standard: an – es sind die eigenen Texte
	// der Website, vorhandene Texte in affilinode werden nie überschrieben.
	var contentCheckbox = el('input', { type: 'checkbox', id: 'acp-migration-content', checked: true });
	var contentBox = el('div', { style: 'margin:8px 0 12px' }, [
		el('label', { for: 'acp-migration-content' }, [contentCheckbox, ' ', el('strong', { text: t('descriptionsLabel') })]),
		el('p', { class: 'description', text: t('descriptionsHelp') }),
		el('p', { class: 'description', text: t('descriptionsRights') })
	]);
	// Amazon-Links (SiteStripe) ohne Amazon-Schnittstelle als „nur Link“ übernehmen: Zuordnung zu vorhandenen Produkten,
	// ohne Preise von Amazon (docs/amazon-link-boxen.md)
	var linkOnlyCheckbox = el('input', { type: 'checkbox', id: 'acp-migration-linkonly' });
	var linkOnlyBox = el('div', { style: 'margin:8px 0 12px' }, [
		el('label', { for: 'acp-migration-linkonly' }, [linkOnlyCheckbox, ' ', el('strong', { text: t('linkOnlyLabel') })]),
		el('p', { class: 'description', text: t('linkOnlyHelp') })
	]);
	var transferSection = el('div', {}, [
		el('h2', { class: 'title', text: t('transferTitle') }),
		transferHelp,
		contentBox,
		linkOnlyBox,
		el('p', {}, [el('button', { type: 'button', class: 'button button-primary', text: t('transferAll'), onclick: function () { transferAll(); } })]),
		el('table', { class: 'widefat striped' }, [
			el('thead', {}, [el('tr', {}, [t('blog'), t('progress'), t('result'), t('actions')].map(function (h) { return el('th', { text: h }); }))]),
			transferBody
		]),
		log
	]);

	/** Übertragung über Produkt-Aufträge (AAWP, AffiliateTheme) statt über den ATKP-Endpunkt? */
	function viaRequests() { return source.key !== 'atkp'; }
	function phaseLabel(phase) {
		if (phase === 'lists') { return t('lists'); }
		if (source.key === 'lasso') { return t('lassoLinks'); }
		if (isLinkSource()) { return t('posts'); }
		return source.key === 'aawp' ? t('postsAndTables') : t('products');
	}
	function phaseText(state, phase) {
		var s = state && state[phase];
		if (!s) { return phaseLabel(phase) + ': ' + t('notStarted'); }
		return phaseLabel(phase) + ': ' + s.sent + '/' + s.total + (s.done ? ' ✓' : '');
	}
	function expectedTotal(phase, a) {
		if (!a) { return 0; }
		if (source.key === 'lasso') { return (a.links && a.links.total) || 0; }
		if (isLinkSource()) { return a.posts || 0; }
		if (source.key === 'aawp') { return (a.posts || 0) + (a.tables || 0); }
		if (source.key === 'affiliatetheme') { return (a.products && a.products.total) || 0; }
		return phase === 'lists' ? a.lists : a.products;
	}
	function isDone(state) {
		return !!state && source.phases.every(function (phase) { return state[phase] && state[phase].done; });
	}
	function summaryText(state) {
		var s = state && state.summary;
		if (!s) { return '–'; }
		if (viaRequests()) {
			return t('req.mapped') + ' ' + (s.mapped || 0) + ', ' + t('pending') + ' ' + (s.pending || 0) + ', ' + t('req.conflict') + ' ' + (s.conflict || 0) + ', ' + t('req.unmapped') + ' ' + (s.unmapped || 0)
				+ ' · ' + t('requests') + ' ' + (state.requests || 0) + (state.queued ? ' · ' + t('queued') + ' ' + state.queued : '');
		}
		return t('mapped') + ' ' + s.mapped + ', ' + t('pending') + ' ' + s.pending + ', ' + t('unmapped') + ' ' + s.unmapped + ', ' + t('conflict') + ' ' + s.conflict + (state.requests ? ' · ' + t('requests') + ' ' + state.requests : '') + textsLine(state.texts, ' · ');
	}
	/** Hinweise zur Übertragung (Affiliate Toolkit): übernommene Bewertungen, dynamische Listen, was nicht eindeutig war. */
	function notesLines(state) {
		var n = (state && state.notes) || {};
		var r = (state && state.reviews) || {};
		var lines = [];
		if (r.reviewsImported || r.reviewsSkipped) { lines.push(fill('noteReviewsResult', [r.reviewsImported || 0, r.reviewsSkipped || 0])); }
		if (r.proConsImported || r.proConsSkipped) { lines.push(fill('noteProConsResult', [r.proConsImported || 0, r.proConsSkipped || 0])); }
		['reviewRatingMissing', 'reviewRatingUnclear', 'reviewScaleAssumed', 'reviewLevelDiffers', 'reviewTextLong', 'reviewOnlyText', 'linesCut', 'listsDynamic', 'listsEmpty', 'listsCut', 'listsMissing'].forEach(function (key) {
			if (n[key]) { lines.push(fill('note.' + key, [n[key]])); }
		});
		return lines;
	}
	/** Zähler der übernommenen Beschreibungen (leer, wenn keine übertragen wurden). */
	function textsLine(c, prefix) {
		if (!c || !((c.textsImported || 0) + (c.textsSkipped || 0) + (c.textsTooShort || 0))) { return ''; }
		return prefix + t('textsResult').replace('%1$d', String(c.textsImported || 0)).replace('%2$d', String(c.textsSkipped || 0)).replace('%3$d', String(c.textsTooShort || 0));
	}
	function transferRow(blog) {
		var state = progress[blog.id];
		var a = analysis[blog.id];
		var total = 0;
		var sent = 0;
		source.phases.forEach(function (phase) {
			total += (state && state[phase] && state[phase].total) || expectedTotal(phase, a);
			sent += (state && state[phase] && state[phase].sent) || 0;
		});
		var done = isDone(state);
		var isRunning = !!running[blog.id];
		var bar = el('progress', { max: String(Math.max(total, 1)), value: String(done ? Math.max(total, 1) : Math.min(sent, total)), style: 'width:100%' });
		return el('tr', {}, [
			el('td', {}, [el('strong', { text: blog.name }), el('br'), el('code', { text: '#' + blog.id })]),
			el('td', { style: 'min-width:220px' }, [bar, el('br'), el('small', { text: source.phases.map(function (phase) { return phaseText(state, phase); }).join(' · ') + (isRunning && stopRequested[blog.id] ? ' · ' + t('stopping') : '') })]),
			el('td', {}, [summaryText(state)].concat(source.key === 'atkp' ? notesLines(state).map(function (line) { return el('div', { class: 'description', text: line }); }) : [])),
			el('td', {}, isRunning ? [
				el('button', { type: 'button', class: 'button button-small', text: t('stop'), onclick: function () { stopRequested[blog.id] = true; renderTransfer(); } })
			] : [
				el('button', { type: 'button', class: 'button button-small button-primary', text: done ? t('transfer') : (state ? t('resume') : t('transfer')), onclick: function () { transfer(blog); } }),
				' ',
				state ? el('button', { type: 'button', class: 'button button-small', text: t('restart'), onclick: function () { restart(blog); } }) : null
			])
		]);
	}
	function renderTransfer() {
		transferBody.textContent = '';
		blogs.forEach(function (blog) { transferBody.appendChild(transferRow(blog)); });
	}
	function logOpen(blog, items) {
		(items || []).forEach(function (item) {
			var reason = item.reason ? (L['reason.' + item.reason] || item.reason) : (item.review ? (item.kind === 'list' ? t('reviewList') : t('review')) : '');
			var notes = (item.notes || []).join(', ');
			var status = viaRequests() && L['req.' + item.status] ? L['req.' + item.status] : t(item.status);
			log.appendChild(el('div', {}, [
				el('code', { text: blog.id + ' · ' + item.kind + ' ' + item.legacyId }), ' ',
				el('strong', { text: status }), ' ',
				(item.title || '') + (reason ? ' – ' + reason : '') + (notes ? ' (' + notes + ')' : '')
			]));
		});
		log.scrollTop = log.scrollHeight;
	}

	async function runPhase(blog, phase, prog) {
		var retries = 0;
		for (;;) {
			if (stopRequested[blog.id]) { return false; }
			var state = prog[blog.id];
			if (state && state[phase] && state[phase].done) { return true; }
			try {
				var result = await post('transfer', { blog: blog.id, phase: phase, content: source.key === 'atkp' && contentCheckbox.checked ? 1 : 0, link_only: source.key === 'sitestripe' && linkOnlyCheckbox.checked ? 1 : 0 });
				retries = 0;
				prog[blog.id] = result.progress;
				logOpen(blog, result.open);
				renderTransfer();
				if (result.done) { return true; }
			} catch (err) {
				if (err.progress) { prog[blog.id] = err.progress; renderTransfer(); }
				retries++;
				// Tageskontingent erschöpft: Warten hilft heute nicht mehr
				var transient = !err.quota && (!err.status || err.status === 429 || err.status >= 500);
				if (!transient || retries > MAX_RETRIES) {
					log.appendChild(el('div', { class: 'notice notice-error inline' }, [el('p', { text: blog.name + ': ' + t('error') + ' – ' + err.message })]));
					return false;
				}
				var wait = Math.min(60, 5 * Math.pow(2, retries - 1));
				log.appendChild(el('div', { text: blog.name + ': ' + err.message + ' – ' + t('retrying').replace('%d', String(wait)) }));
				await sleep(wait * 1000);
			}
		}
	}

	async function transfer(blog) {
		if (running[blog.id]) { return false; }
		var prog = progress;
		// Abgeschlossene Unterseite erneut übertragen (z. B. nach Änderungen in der Quelle): Server ist idempotent
		if (isDone(prog[blog.id])) {
			await post('reset', { blog: blog.id });
			delete prog[blog.id];
		}
		running[blog.id] = true;
		stopRequested[blog.id] = false;
		renderTransfer();
		var ok = true;
		try {
			for (var i = 0; i < source.phases.length && ok; i++) {
				ok = await runPhase(blog, source.phases[i], prog);
			}
		} finally {
			running[blog.id] = false;
			stopRequested[blog.id] = false;
			renderTransfer();
		}
		return ok;
	}
	async function transferAll() {
		for (var i = 0; i < blogs.length; i++) {
			var ok = await transfer(blogs[i]);
			if (!ok) { return; }
		}
		if (source.status) { refreshStatus(); }
	}
	function restart(blog) {
		if (!w.confirm(t('confirmRestart'))) { return; }
		var prog = progress;
		post('reset', { blog: blog.id }).then(function () {
			delete prog[blog.id];
			renderTransfer();
		}).catch(function (err) { w.alert(t('error') + ': ' + err.message); });
	}

	// ─── 3. Stand ────────────────────────────────────────────────────────────
	var statusBox = el('div');
	var statusSection = el('div', {}, [
		el('h2', { class: 'title', text: t('statusTitle') }),
		el('p', { class: 'description', text: t('statusHelp') }),
		el('p', {}, [el('button', { type: 'button', class: 'button', text: t('refresh'), onclick: function () { refreshStatus(); } })]),
		statusBox
	]);
	var requestsStatusSection = el('div', {}, [
		el('h2', { class: 'title', text: t('statusTitle') }),
		el('p', { class: 'description', text: t('statusRequests') })
	]);

	function countsText(c) {
		return t('mapped') + ' ' + c.mapped + ' · ' + t('pending') + ' ' + c.pending + ' · ' + t('unmapped') + ' ' + c.unmapped + ' · ' + t('conflict') + ' ' + c.conflict;
	}
	function refreshStatus() {
		statusBox.textContent = '…';
		return post('status', {}).then(function (data) {
			statusBox.textContent = '';
			var names = {};
			blogs.forEach(function (b) { names[b.id] = b.name; });
			statusBox.appendChild(el('table', { class: 'widefat striped', style: 'margin-bottom:12px' }, [
				el('thead', {}, [el('tr', {}, [t('blog'), t('products'), t('lists')].map(function (h) { return el('th', { text: h }); }))]),
				el('tbody', {}, (data.blogs || []).map(function (b) {
					return el('tr', {}, [el('td', { text: b.blogId === null ? '–' : (names[b.blogId] || '#' + b.blogId) }), el('td', { text: countsText(b.product) }), el('td', { text: countsText(b.list) })]);
				}).concat([el('tr', {}, [el('th', { text: 'Σ' }), el('th', { text: countsText(data.counts.product) }), el('th', { text: countsText(data.counts.list) })])]))
			]));
			var textInfo = textsLine(data, '') + (data.textsPending ? ' ' + t('textsPending').replace('%d', String(data.textsPending)) : '');
			if (textInfo) { statusBox.appendChild(el('p', { text: textInfo.trim() })); }
			notesLines({ reviews: data }).forEach(function (line) { statusBox.appendChild(el('p', { text: line })); });
			if (data.reviewsPending) { statusBox.appendChild(el('p', { text: fill('reviewsPending', [data.reviewsPending]) })); }
			if (!data.items || data.items.length === 0) {
				statusBox.appendChild(el('p', { text: t('none') }));
				return;
			}
			statusBox.appendChild(el('p', { text: data.total + ' ' + t('status') + ' ≠ ' + t('mapped') + (data.resolved ? ' · +' + data.resolved + ' ' + t('mapped') : '') }));
			statusBox.appendChild(el('table', { class: 'widefat striped' }, [
				el('thead', {}, [el('tr', {}, [t('blog'), t('kind'), t('legacyId'), t('title'), t('status'), t('reason')].map(function (h) { return el('th', { text: h }); }))]),
				el('tbody', {}, data.items.map(function (item) {
					var reason = item.reason ? (L['reason.' + item.reason] || item.reason) : '';
					return el('tr', {}, [
						el('td', { text: item.blogId === null ? '–' : (names[item.blogId] || '#' + item.blogId) }),
						el('td', { text: item.kind === 'list' ? t('lists') : t('products') }),
						el('td', {}, [el('code', { text: 'atkp:' + item.legacyId })]),
						el('td', { text: item.title || '' }),
						el('td', { text: t(item.status) }),
						el('td', { text: reason + ((item.notes || []).length ? ' (' + item.notes.join(', ') + ')' : '') })
					]);
				}))
			]));
		}).catch(function (err) {
			statusBox.textContent = t('error') + ': ' + err.message;
		});
	}

	// ─── 4. Beiträge umschreiben (Lasso, AmaLinks Pro, ASA, Amazon-Links) ─────
	var rewriteBlog = el('select', { onchange: function () { rewriteReset(); } }, blogs.map(function (b) { return el('option', { value: String(b.id), text: b.name }); }));
	var rewriteMode = el('select', {}, ['auto', 'box', 'link'].map(function (m) { return el('option', { value: m, text: t('mode.' + m) }); }));
	var rewriteKeep = el('input', { type: 'checkbox', checked: true });
	var rewriteHelp = el('p', { class: 'description' });
	var rewriteBody = el('tbody');
	var rewriteInfo = el('p');
	var rewriteAll = el('input', { type: 'checkbox', 'aria-label': t('selectAll'), onchange: function () {
		rewriteBody.querySelectorAll('input[type=checkbox]').forEach(function (c) { if (!c.disabled) { c.checked = rewriteAll.checked; } });
	} });
	var rewriteMore = el('button', { type: 'button', class: 'button', text: t('loadMore'), hidden: true, onclick: function () { rewriteScan(false); } });
	var shortInfo = el('span', { class: 'description' });
	var shortBox = el('div', {}, [
		el('h3', { text: t('shortTitle') }),
		el('p', { class: 'description', text: t('shortHelp') }),
		el('p', {}, [
			el('button', { type: 'button', class: 'button', text: t('shortResolve'), onclick: function () { resolveShort(false); } }), ' ',
			el('button', { type: 'button', class: 'button button-link', text: t('shortRetry'), onclick: function () { resolveShort(true); } }), ' ',
			shortInfo
		])
	]);
	var sitestripeOptions = el('p', {}, [
		el('label', {}, [t('convertTo') + ' ', rewriteMode]), ' ',
		el('label', { style: 'margin-left:12px' }, [rewriteKeep, ' ' + t('keepTag')])
	]);
	var rewriteSection = el('div', {}, [
		el('h2', { class: 'title', text: t('rewriteTitle') }),
		rewriteHelp,
		blogs.length > 1 ? el('p', {}, [el('label', {}, [t('blog') + ' ', rewriteBlog])]) : null,
		sitestripeOptions,
		shortBox,
		el('p', {}, [
			el('button', { type: 'button', class: 'button', text: t('rewriteFind'), onclick: function () { rewriteScan(true); } }), ' ',
			el('button', { type: 'button', class: 'button button-primary', text: t('rewriteSelected'), onclick: function () { rewriteSelected(); } })
		]),
		rewriteInfo,
		el('table', { class: 'widefat striped' }, [
			el('thead', {}, [el('tr', {}, [el('td', { class: 'check-column' }, [rewriteAll])].concat([t('post'), t('found'), t('actions')].map(function (h) { return el('th', { text: h }); })))]),
			rewriteBody
		]),
		el('p', {}, [rewriteMore])
	]);
	var rewriteCursor = 0;
	var rewriteRows = {};
	var rewriteBusy = false;

	function rewriteOptions() {
		return { blog: rewriteBlog.value || (blogs[0] && blogs[0].id), mode: rewriteMode.value, keep: rewriteKeep.checked ? 1 : 0 };
	}
	function rewriteReset() {
		rewriteCursor = 0;
		rewriteRows = {};
		rewriteBody.textContent = '';
		rewriteInfo.textContent = '';
		rewriteMore.hidden = true;
		shortInfo.textContent = '';
	}
	function itemLine(item) {
		var head = t('kind.' + item.kind) + (item.asin ? ' · ASIN ' + item.asin : '') + (item.tag ? ' · ' + t('tag') + ' ' + item.tag : '');
		return el('li', {}, [
			el('small', { text: head }), el('br'),
			el('code', { text: item.from }), ' → ',
			item.to ? el('code', { text: item.to }) : el('em', { text: t('unchanged') })
		]);
	}
	function rewriteRow(p) {
		var convertible = p.items.filter(function (i) { return !!i.to; }).length;
		var check = el('input', { type: 'checkbox', value: String(p.id), disabled: convertible === 0 });
		var status = el('div', { class: 'description' });
		if (p.rewritten) {
			status.textContent = t('rewritten').replace('%d', String(p.rewritten.count)) + (p.rewritten.undo ? '' : ' · ' + t('editedSince'));
		}
		if (p.open) { status.appendChild(d.createTextNode(' ' + t('openItems').replace('%d', String(p.open)))); }
		var actions = [];
		if (convertible > 0) {
			actions.push(el('button', { type: 'button', class: 'button button-small button-primary', text: t('convert'), onclick: function () { rewritePosts([p.id]); } }));
		}
		if (p.rewritten && p.rewritten.undo) {
			actions.push(' ', el('button', { type: 'button', class: 'button button-small', text: t('undo'), onclick: function () { undoPost(p.id); } }));
		}
		return el('tr', { 'data-post': String(p.id) }, [
			el('th', { class: 'check-column', scope: 'row' }, [check]),
			el('td', {}, [p.edit ? el('a', { href: p.edit, target: '_blank', rel: 'noopener', text: p.title }) : el('strong', { text: p.title }), el('br'), el('code', { text: p.type + ' #' + p.id + ' · ' + p.status }), status]),
			el('td', {}, [el('ul', { style: 'margin:0' }, p.items.map(itemLine))]),
			el('td', {}, actions)
		]);
	}
	function putRow(p) {
		rewriteRows[p.id] = p;
		var row = rewriteRow(p);
		var old = rewriteBody.querySelector('tr[data-post="' + p.id + '"]');
		if (old) { rewriteBody.replaceChild(row, old); } else { rewriteBody.appendChild(row); }
	}
	/** Vorschau laden; first = von vorn. Lädt Häppchen, bis 25 Beiträge da sind oder alles durchsucht ist. */
	async function rewriteScan(first) {
		if (rewriteBusy) { return; }
		if (first) { rewriteReset(); }
		rewriteBusy = true;
		rewriteInfo.textContent = '…';
		var shown = 0;
		try {
			for (var i = 0; i < 40 && shown < 25; i++) {
				var opt = rewriteOptions();
				var data = await post('scan', { blog: opt.blog, cursor: rewriteCursor, mode: opt.mode, keep: opt.keep });
				rewriteCursor = data.cursor;
				data.posts.forEach(function (p) { putRow(p); shown++; });
				rewriteMore.hidden = data.done;
				if (data.done) { break; }
			}
			rewriteInfo.textContent = Object.keys(rewriteRows).length ? t('rewriteFound').replace('%d', String(Object.keys(rewriteRows).length)) : t('rewriteNone');
		} catch (err) {
			rewriteInfo.textContent = t('error') + ': ' + err.message;
		} finally {
			rewriteBusy = false;
		}
	}
	async function rewritePosts(ids) {
		if (rewriteBusy || !ids.length) { return; }
		rewriteBusy = true;
		var opt = rewriteOptions();
		var done = 0;
		try {
			// Häppchen zu 10 Beiträgen; danach die Zeilen neu laden (zeigen dann „umgewandelt“ und „Rückgängig“)
			for (var i = 0; i < ids.length; i += 10) {
				var chunk = ids.slice(i, i + 10);
				rewriteInfo.textContent = t('converting').replace('%1$d', String(i)).replace('%2$d', String(ids.length));
				var data = await post('rewrite', { blog: opt.blog, posts: chunk.join(','), mode: opt.mode, keep: opt.keep });
				(data.results || []).forEach(function (r) {
					if (r.ok) { done += r.count; } else { log.appendChild(el('div', { class: 'notice notice-error inline' }, [el('p', { text: '#' + r.id + ': ' + r.message })])); }
				});
				(data.posts || []).forEach(putRow);
			}
			rewriteInfo.textContent = t('converted').replace('%d', String(done));
		} catch (err) {
			rewriteInfo.textContent = t('error') + ': ' + err.message;
		} finally {
			rewriteBusy = false;
		}
	}
	function rewriteSelected() {
		var ids = [];
		rewriteBody.querySelectorAll('input[type=checkbox]:checked').forEach(function (c) { ids.push(parseInt(c.value, 10)); });
		if (!ids.length) { w.alert(t('selectFirst')); return; }
		if (!w.confirm(t('confirmRewrite').replace('%d', String(ids.length)))) { return; }
		rewritePosts(ids);
	}
	function undoPost(id) {
		if (rewriteBusy || !w.confirm(t('confirmUndo'))) { return; }
		rewriteBusy = true;
		var opt = rewriteOptions();
		post('undo', { blog: opt.blog, post: id, mode: opt.mode, keep: opt.keep }).then(function (data) {
			(data.posts || []).forEach(putRow);
			if (data.result && !data.result.ok) { w.alert(data.result.message); }
		}).catch(function (err) { w.alert(t('error') + ': ' + err.message); }).then(function () { rewriteBusy = false; });
	}
	/** Kurzlinks auflösen: nur auf Knopfdruck, je Aufruf wenige, mit Pause (siehe PostRewrite::resolve_short()). */
	async function resolveShort(retry) {
		if (rewriteBusy) { return; }
		rewriteBusy = true;
		try {
			for (var i = 0; i < 200; i++) {
				var data = await post('resolve', { blog: rewriteOptions().blog, retry: retry && i === 0 ? 1 : 0 });
				shortInfo.textContent = t('shortStatus').replace('%1$d', String(data.resolved)).replace('%2$d', String(data.open)).replace('%3$d', String(data.failed + data.blocked + data.foreign));
				if (data.done) { break; }
				await sleep(1000);
			}
		} catch (err) {
			shortInfo.textContent = t('error') + ': ' + err.message;
		} finally {
			rewriteBusy = false;
		}
	}

	/** Ganze Seite für die gewählte Quelle neu aufbauen. */
	function renderSource() {
		intro.textContent = source.intro || '';
		details.textContent = source.details || '';
		transferHelp.textContent = viaRequests() ? t('transferHelpRequests') : t('transferHelp');
		contentBox.hidden = source.key !== 'atkp';
		linkOnlyBox.hidden = source.key !== 'sitestripe';
		statusSection.hidden = !source.status;
		requestsStatusSection.hidden = !!source.status;
		rewriteSection.hidden = !source.rewrite;
		rewriteHelp.textContent = source.rewriteHelp || '';
		sitestripeOptions.hidden = source.key !== 'sitestripe';
		shortBox.hidden = source.key !== 'sitestripe';
		rewriteReset();
		statusBox.textContent = '';
		log.textContent = '';
		renderAnalysis();
		renderDescriptionPreview();
		renderTransfer();
	}

	root.appendChild(sourceSection);
	root.appendChild(analysisSection);
	root.appendChild(transferSection);
	root.appendChild(statusSection);
	root.appendChild(requestsStatusSection);
	root.appendChild(rewriteSection);
	selectSource(source.key);
}(window, document));
