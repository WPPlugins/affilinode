/**
 * Blöcke für den Block-Editor – eine Darstellung je Block, ohne Build-Schritt.
 *
 * Alles Fachliche steht in PHP (includes/Blocks.php) und kommt als window.affilinodeBlocks herein:
 * Beschriftungen, Auswahllisten, Grenzen und Standardwerte. Diese Datei zeichnet daraus die
 * Seitenleiste, die Produktsuche und die Vorschau – sie kennt keine Attributnamen.
 */
(function (w) {
	'use strict';

	var cfg = w.affilinodeBlocks;
	if (!cfg || !w.wp || !w.wp.blocks || !w.wp.element) { return; }

	var el = w.wp.element.createElement;
	var Fragment = w.wp.element.Fragment;
	var useState = w.wp.element.useState;
	var useEffect = w.wp.element.useEffect;
	var blockEditor = w.wp.blockEditor;
	var c = w.wp.components;
	var apiFetch = w.wp.apiFetch;
	var ServerSideRender = w.wp.serverSideRender;
	var t = cfg.i18n;

	/** Kommagetrennte ID-Liste <-> Array. */
	function split(value) {
		return String(value || '').split(',').map(function (s) { return s.trim(); }).filter(Boolean);
	}

	/** Suche im eigenen REST-Namensraum; apiFetch hängt den Nonce selbst an. */
	function search(query, postId) {
		var path = '/affilinode/v1/search?limit=20&q=' + encodeURIComponent(query) + (postId ? '&post_id=' + postId : '');
		return apiFetch({ path: path }).then(function (res) { return (res && res.hits) || []; });
	}

	/** Titel zu bereits gewählten IDs nachladen, damit nicht nur die ID dasteht. */
	function useTitles(ids) {
		var state = useState({});
		var titles = state[0];
		var setTitles = state[1];
		useEffect(function () {
			var missing = ids.filter(function (id) { return !titles[id]; });
			if (!missing.length) { return; }
			var path = '/affilinode/v1/titles?ids=' + encodeURIComponent(missing.join(','));
			apiFetch({ path: path }).then(function (res) {
				var found = (res && res.titles) || {};
				if (Object.keys(found).length) {
					setTitles(function (prev) { return Object.assign({}, prev, found); });
				}
			}).catch(function () { /* Ohne Titel bleibt die ID stehen – kein Grund für eine Fehlermeldung. */ });
		}, [ids.join(',')]);
		return titles;
	}

	/** Suchfeld mit Trefferliste. */
	function Search(props) {
		var q = useState('');
		var hits = useState([]);
		var busy = useState(false);
		var error = useState('');
		useEffect(function () {
			var term = q[0].trim();
			if (term.length < 2) { hits[1]([]); return undefined; }
			var cancelled = false;
			var timer = w.setTimeout(function () {
				busy[1](true);
				error[1]('');
				search(term, props.postId).then(function (list) {
					if (!cancelled) { hits[1](list); busy[1](false); }
				}).catch(function (err) {
					if (!cancelled) { error[1]((err && err.message) || t.failed); busy[1](false); }
				});
			}, 300);
			return function () { cancelled = true; w.clearTimeout(timer); };
		}, [q[0]]);

		return el(Fragment, {},
			el(c.TextControl, {
				label: t.search,
				value: q[0],
				onChange: q[1],
				__nextHasNoMarginBottom: true,
			}),
			busy[0] ? el(c.Spinner, {}) : null,
			error[0] ? el(c.Notice, { status: 'error', isDismissible: false }, error[0]) : null,
			el('ul', { className: 'acp-blk__hits' }, hits[0].map(function (hit) {
				var meta = [hit.brand, hit.bestPrice && hit.bestPrice.formatted].filter(Boolean).join(' · ');
				return el('li', { key: hit.id },
					el(c.Button, {
						variant: 'tertiary',
						className: 'acp-blk__hit',
						onClick: function () { props.onPick(hit); q[1](''); },
					},
						el('span', { className: 'acp-blk__hit-title' }, hit.title),
						meta ? el('span', { className: 'acp-blk__hit-meta' }, meta) : null
					)
				);
			})),
			!busy[0] && q[0].trim().length > 1 && !hits[0].length ? el('p', {}, t.noHits) : null
		);
	}

	/** Ein Produkt. */
	function ProductField(props) {
		var ids = props.value ? [props.value] : [];
		var titles = useTitles(ids);
		return el(Fragment, {},
			el('p', { className: 'acp-blk__chosen' }, props.value ? (titles[props.value] || props.value) : t.none),
			props.value ? el(c.Button, { variant: 'link', isDestructive: true, onClick: function () { props.onChange(''); } }, t.remove) : null,
			el(Search, { postId: props.postId, onPick: function (hit) { props.onChange(hit.id); } })
		);
	}

	/** Mehrere Produkte, Reihenfolge änderbar. */
	function ProductsField(props) {
		var ids = split(props.value);
		var titles = useTitles(ids);
		var max = (props.extra && props.extra.max) || 24;
		function set(next) { props.onChange(next.join(',')); }
		function move(index, direction) {
			var next = ids.slice();
			var item = next[index];
			next[index] = next[index + direction];
			next[index + direction] = item;
			set(next);
		}
		return el(Fragment, {},
			ids.length
				? el('ol', { className: 'acp-blk__sel' }, ids.map(function (id, index) {
					return el('li', { key: id },
						el('span', { className: 'acp-blk__sel-title' }, titles[id] || id),
						el(c.Button, { icon: 'arrow-up-alt2', label: t.up, disabled: index === 0, onClick: function () { move(index, -1); } }),
						el(c.Button, { icon: 'arrow-down-alt2', label: t.down, disabled: index === ids.length - 1, onClick: function () { move(index, 1); } }),
						el(c.Button, { icon: 'no-alt', label: t.remove, onClick: function () { set(ids.filter(function (x) { return x !== id; })); } })
					);
				}))
				: el('p', {}, t.none),
			ids.length >= max
				? el('p', { className: 'acp-blk__hint' }, t.max)
				: el(Search, {
					postId: props.postId,
					onPick: function (hit) { if (ids.indexOf(hit.id) < 0) { set(ids.concat([hit.id])); } },
				})
		);
	}

	/** Gespeicherte Liste wählen. */
	function ListField(props) {
		var lists = useState(null);
		useEffect(function () {
			apiFetch({ path: '/affilinode/v1/lists' })
				.then(function (res) { lists[1]((res && res.lists) || []); })
				.catch(function () { lists[1]([]); });
		}, []);
		if (lists[0] === null) { return el('p', {}, t.lists); }
		if (!lists[0].length) { return el('p', {}, t.noLists); }
		return el(c.SelectControl, {
			label: props.label,
			value: props.value,
			options: [{ value: '', label: t.none }].concat(lists[0].map(function (list) {
				return { value: list.id, label: (list.title || list.id) + ' (' + (list.itemCount || 0) + ')' };
			})),
			onChange: props.onChange,
			__nextHasNoMarginBottom: true,
		});
	}

	/** Kategorie-Sicht wählen („Zigbee-Steckdosen“). */
	function ViewField(props) {
		var views = useState(null);
		useEffect(function () {
			apiFetch({ path: '/affilinode/v1/views' })
				.then(function (res) { views[1]((res && res.views) || []); })
				.catch(function () { views[1]([]); });
		}, []);
		if (views[0] === null) { return el('p', {}, t.lists); }
		if (!views[0].length) { return el('p', {}, t.noViews); }
		return el(c.SelectControl, {
			label: props.label,
			value: props.value,
			options: [{ value: '', label: t.none }].concat(views[0].map(function (view) {
				return { value: view.key, label: view.label + ' (' + view.productTypeKey + ')' };
			})),
			onChange: props.onChange,
			__nextHasNoMarginBottom: true,
		});
	}

	/** Kategorien wählen (Mehrfachauswahl, Wert: Schlüssel mit Komma). Keine Auswahl = alle. */
	function CategoriesField(props) {
		var cats = useState(null);
		useEffect(function () {
			apiFetch({ path: '/affilinode/v1/categories' })
				.then(function (res) { cats[1]((res && res.categories) || []); })
				.catch(function () { cats[1]([]); });
		}, []);
		var chosen = split(props.value);
		function toggle(key, on) {
			var next = chosen.filter(function (k) { return k !== key; });
			if (on) { next.push(key); }
			props.onChange(next.join(','));
		}
		if (cats[0] === null) { return el('p', {}, t.categories); }
		if (!cats[0].length) { return el('p', {}, t.noCategories); }
		return el(c.BaseControl, { label: props.label, __nextHasNoMarginBottom: true },
			el('div', { style: { maxHeight: '220px', overflowY: 'auto' } }, cats[0].map(function (cat) {
				return el(c.CheckboxControl, {
					key: cat.key,
					label: (cat.parentKey ? '– ' : '') + cat.label + ' (' + cat.count + ')',
					checked: chosen.indexOf(cat.key) >= 0,
					onChange: function (on) { toggle(cat.key, on); },
					__nextHasNoMarginBottom: true,
				});
			})));
	}

	/** Eine Produktart wählen (Produktsuche); leer = alle. */
	function CategoryField(props) {
		var cats = useState(null);
		useEffect(function () {
			apiFetch({ path: '/affilinode/v1/categories' })
				.then(function (res) { cats[1]((res && res.categories) || []); })
				.catch(function () { cats[1]([]); });
		}, []);
		if (cats[0] === null) { return el('p', {}, t.categories); }
		var options = [{ value: '', label: '—' }].concat(cats[0].map(function (cat) {
			return { value: cat.key, label: (cat.parentKey ? '– ' : '') + cat.label + ' (' + cat.count + ')' };
		}));
		if (props.value && !cats[0].some(function (cat) { return cat.key === props.value; })) {
			options.push({ value: props.value, label: props.value });
		}
		return el(c.SelectControl, {
			label: props.label,
			value: props.value,
			options: options,
			onChange: props.onChange,
			__nextHasNoMarginBottom: true,
		});
	}

	/** Ein System des Kompatibilitäts-Checks wählen (#107); leer = Besucher wählen. Nach Art gruppiert. */
	function SystemField(props) {
		var systems = useState(null);
		useEffect(function () {
			apiFetch({ path: '/affilinode/v1/compat-systems' })
				.then(function (res) { systems[1]((res && res.systems) || []); })
				.catch(function () { systems[1]([]); });
		}, []);
		if (systems[0] === null) { return el('p', {}, t.systems); }
		var options = [{ value: '', label: '—' }].concat(systems[0].map(function (s) {
			return { value: s.key, label: s.kindLabel + ': ' + s.label + ' (' + s.count + ')' };
		}));
		if (props.value && !systems[0].some(function (s) { return s.key === props.value; })) {
			options.push({ value: props.value, label: props.value });
		}
		return el(Fragment, {},
			el(c.SelectControl, {
				label: props.label,
				value: props.value,
				options: options,
				onChange: props.onChange,
				__nextHasNoMarginBottom: true,
			}),
			systems[0].length ? null : el('p', {}, t.noSystems));
	}

	/** Ein Feld aus der Beschreibung zeichnen. */
	function Field(props) {
		var field = props.field;
		var value = props.value;
		var onChange = props.onChange;
		if (field.type === 'product') {
			return el(c.BaseControl, { label: field.label, __nextHasNoMarginBottom: true },
				el(ProductField, { value: value, onChange: onChange, postId: props.postId }));
		}
		if (field.type === 'products') {
			return el(c.BaseControl, { label: field.label, __nextHasNoMarginBottom: true },
				el(ProductsField, { value: value, onChange: onChange, postId: props.postId, extra: field.extra }));
		}
		if (field.type === 'list') {
			return el(ListField, { label: field.label, value: value, onChange: onChange });
		}
		if (field.type === 'view') {
			return el(ViewField, { label: field.label, value: value, onChange: onChange });
		}
		if (field.type === 'categories') {
			return el(CategoriesField, { label: field.label, value: value, onChange: onChange });
		}
		if (field.type === 'category') {
			return el(CategoryField, { label: field.label, value: value, onChange: onChange });
		}
		if (field.type === 'system') {
			return el(SystemField, { label: field.label, value: value, onChange: onChange });
		}
		if (field.type === 'select') {
			return el(c.SelectControl, {
				label: field.label,
				value: value,
				options: (field.extra || []).map(function (pair) { return { value: pair[0], label: pair[1] }; }),
				onChange: onChange,
				__nextHasNoMarginBottom: true,
			});
		}
		if (field.type === 'toggle') {
			var on = field.extra.on;
			var off = field.extra.off;
			return el(c.ToggleControl, {
				label: field.label,
				checked: String(value) === String(on),
				onChange: function (checked) { onChange(checked ? on : off); },
				__nextHasNoMarginBottom: true,
			});
		}
		if (field.type === 'number') {
			return el(c.TextControl, {
				label: field.label,
				type: 'number',
				min: field.extra && field.extra.min,
				max: field.extra && field.extra.max,
				value: value,
				onChange: onChange,
				__nextHasNoMarginBottom: true,
			});
		}
		return el(c.TextControl, {
			label: field.label,
			value: value,
			onChange: onChange,
			__nextHasNoMarginBottom: true,
		});
	}

	/** Hat der Block genug, um etwas zu zeigen? */
	function ready(block, attributes) {
		// Produktvergleich: eine gespeicherte Vergleichstabelle genügt statt der Produkte.
		if (attributes.table && String(attributes.table).trim()) {
			return true;
		}
		// Kompatibilitäts-Check (#107): Produkt optional – ohne zeigt er die passenden Produkte zum gewählten System.
		if (block.tag === 'affilinode_compat') {
			return true;
		}
		// Bester in der Kategorie (#109): braucht nur eine Produktart.
		if (block.tag === 'affilinode_top') {
			return !!(attributes.type && String(attributes.type).trim());
		}
		// Preis-Leistungs-Diagramm (#111): Produktart und Feld, das hervorgehobene Produkt ist optional.
		if (block.tag === 'affilinode_scatter') {
			return !!(attributes.type && String(attributes.type).trim() && attributes.field && String(attributes.field).trim());
		}
		// Liste oder Sicht: eines von beiden genügt.
		var choices = block.fields.filter(function (f) { return f.type === 'list' || f.type === 'view'; });
		if (choices.length > 1 && choices.some(function (f) { return attributes[f.attr]; })) {
			return true;
		}
		var needs = block.fields.filter(function (f) { return f.type === 'product' || f.type === 'list'; });
		var many = block.fields.filter(function (f) { return f.type === 'products'; });
		if (needs.some(function (f) { return !attributes[f.attr]; })) { return false; }
		return !many.some(function (f) {
			var min = (f.extra && f.extra.min) || 0;
			return split(attributes[f.attr]).length < min;
		});
	}

	/**
	 * Antwortet der Server mit nichts, zeigt ServerSideRender sonst nur „Block rendered as empty.“. Stattdessen ein
	 * verständlicher Hinweis, wenn möglich mit Verweis auf die Einstellungen (dort prüft „Verbindung testen“ den Zugang).
	 */
	function EmptyResponse(props) {
		return el(c.Placeholder, { className: props && props.className, icon: 'warning', label: 'affilinode' },
			el('p', {}, t.empty),
			cfg.settingsUrl
				? el('a', { href: cfg.settingsUrl, target: '_blank', rel: 'noopener' }, t.emptyLink)
				: null);
	}

	/** Attribute für die Vorschau: Standardwerte weglassen hält die Adresse kurz. */
	function previewAttributes(block, attributes) {
		var out = {};
		block.fields.forEach(function (field) {
			var value = attributes[field.attr];
			if (value !== undefined && String(value) !== String(field.default)) { out[field.attr] = String(value); }
		});
		return out;
	}

	cfg.blocks.forEach(function (block) {
		var common = block.fields.filter(function (f) { return ['locale', 'country', 'render'].indexOf(f.attr) >= 0; });
		var own = block.fields.filter(function (f) { return common.indexOf(f) < 0; });
		var chooser = own.filter(function (f) { return ['product', 'products', 'list', 'view', 'categories'].indexOf(f.type) >= 0; });
		var options = own.filter(function (f) { return chooser.indexOf(f) < 0; });
		var attributes = {};
		block.fields.forEach(function (field) {
			attributes[field.attr] = { type: 'string', default: field.default };
		});

		var name = cfg.prefix + block.name;
		// Alter Shortcode-Name (bis 0.29), z. B. ac_product zu affilinode_product.
		var legacyTag = 'ac_' + block.tag.replace(/^affilinode_/, '');

		// Bis 0.29 hießen die Blöcke affiliate-central/…: weiter registriert (nicht im Inserter), umwandelbar.
		w.wp.blocks.registerBlockType(cfg.legacy + block.name, {
			apiVersion: 3,
			title: block.title,
			description: block.description,
			category: 'widgets',
			icon: block.icon,
			attributes: attributes,
			supports: { html: false, anchor: true, inserter: false },
			transforms: {
				to: [{ type: 'block', blocks: [name], transform: function (attrs) { return w.wp.blocks.createBlock(name, attrs); } }],
			},
			edit: function (props) {
				return el('div', blockEditor.useBlockProps(), el(ServerSideRender, { block: cfg.legacy + block.name, attributes: previewAttributes(block, props.attributes), EmptyResponsePlaceholder: EmptyResponse }));
			},
			save: function () { return null; },
		});

		w.wp.blocks.registerBlockType(name, {
			apiVersion: 3,
			title: block.title,
			description: block.description,
			category: 'widgets',
			icon: block.icon,
			keywords: ['affilinode', 'affiliate', 'produkt'],
			attributes: attributes,
			supports: { html: false, anchor: true },
			example: {},
			transforms: {
				from: [{
					type: 'shortcode',
					tag: [block.tag, legacyTag],
					attributes: (function () {
						var map = {};
						block.fields.forEach(function (field) {
							map[field.attr] = {
								type: 'string',
								shortcode: function (attrs) {
									var named = (attrs && attrs.named) || {};
									return named[field.attr] !== undefined ? String(named[field.attr]) : field.default;
								},
							};
						});
						return map;
					}()),
				}],
			},
			edit: function (props) {
				var postId = w.wp.data && w.wp.data.select('core/editor')
					? w.wp.data.select('core/editor').getCurrentPostId()
					: 0;
				function setter(attr) {
					return function (value) {
						var patch = {};
						patch[attr] = value === undefined || value === null ? '' : String(value);
						props.setAttributes(patch);
					};
				}
				function panel(title, fields, open) {
					if (!fields.length) { return null; }
					return el(c.PanelBody, { title: title, initialOpen: open },
						fields.map(function (field) {
							return el(Field, {
								key: field.attr,
								field: field,
								value: props.attributes[field.attr],
								onChange: setter(field.attr),
								postId: postId,
							});
						}));
				}
				return el(Fragment, {},
					el(blockEditor.InspectorControls, {},
						panel(t.choose, chooser, true),
						panel(t.options, options, false),
						panel(t.language, common, false)),
					el('div', blockEditor.useBlockProps(),
						ready(block, props.attributes)
							? el(ServerSideRender, {
								block: name,
								attributes: previewAttributes(block, props.attributes),
								EmptyResponsePlaceholder: EmptyResponse,
							})
							: el(c.Placeholder, { icon: block.icon, label: block.title, instructions: t.placeholder })
					)
				);
			},
			save: function () { return null; },
		});
	});
}(window));
