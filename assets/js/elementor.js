/**
 * Auswahlhilfe im Elementor-Panel für die affilinode-Widgets (includes/Elementor.php).
 *
 * Unter den Textfeldern für Produkt-, Listen- und Kategorie-IDs steht ein Suchfeld mit Trefferliste
 * (`.affilinode-el-pick`, kommt als RAW_HTML-Steuerelement aus PHP). Ein Klick auf einen Treffer schreibt die ID
 * in das Textfeld `[data-setting="<data-target>"]` und löst dort „input“ aus – Elementor übernimmt den Wert dann
 * wie eine Eingabe von Hand. Das Sidebar-Widget (includes/Widget.php) nutzt dieselbe Suche in seinem Formular
 * (`data-input` = ID des Feldes; WordPress aktiviert dann „Speichern“). Die Daten kommen aus der REST-API dieser Site (affilinode/v1/search, lists, views,
 * categories); der API-Schlüssel bleibt auf dem Server. Texte kommen übersetzt als window.affilinodeElementor.
 */
(function (w, d) {
	'use strict';

	var cfg = w.affilinodeElementor;
	if (!cfg || !w.fetch) { return; }
	var t = cfg.i18n || {};
	var cache = {};
	var timer = 0;

	/** Adresse einer Route; bei einfachen Permalinks steht schon „?rest_route=“ in der Basis. */
	function url(path) {
		var base = String(cfg.rest || '');
		return base + (base.indexOf('?') >= 0 ? path.replace('?', '&') : path);
	}

	function get(path) {
		return w.fetch(url(path), { credentials: 'same-origin', headers: { 'X-WP-Nonce': cfg.nonce } }).then(function (res) {
			return res.json().then(function (body) {
				if (!res.ok) { throw new Error((body && body.message) || t.failed); }
				return body;
			});
		});
	}

	/** Einmal laden (Listen, Sichten, Kategorien ändern sich während des Bearbeitens kaum). */
	function once(path) {
		if (!cache[path]) {
			cache[path] = get(path).catch(function (err) { delete cache[path]; throw err; });
		}
		return cache[path];
	}

	function matches(text, term) {
		return !term || String(text).toLowerCase().indexOf(term.toLowerCase()) >= 0;
	}

	/** Treffer als { value, label, meta }. */
	function load(source, term) {
		if (source === 'search') {
			if (term.length < 2) { return Promise.resolve(null); }
			return get('search?limit=20&q=' + encodeURIComponent(term)).then(function (res) {
				return ((res && res.hits) || []).map(function (hit) {
					return {
						value: hit.id,
						label: hit.title || hit.id,
						meta: [hit.brand, hit.bestPrice && hit.bestPrice.formatted].filter(Boolean).join(' · '),
					};
				});
			});
		}
		if (source === 'lists') {
			return once('lists').then(function (res) {
				return ((res && res.lists) || []).filter(function (list) {
					return matches((list.title || '') + ' ' + list.id, term);
				}).map(function (list) {
					return { value: list.id, label: list.title || list.id, meta: String(list.itemCount || 0) };
				});
			});
		}
		if (source === 'views') {
			return once('views').then(function (res) {
				return ((res && res.views) || []).filter(function (view) {
					return matches(view.label + ' ' + view.key, term);
				}).map(function (view) {
					return { value: view.key, label: view.label, meta: view.productTypeKey || '' };
				});
			});
		}
		if (source === 'systems') {
			// Kompatibilitäts-Check (#107)
			return once('compat-systems').then(function (res) {
				return ((res && res.systems) || []).filter(function (s) {
					return matches(s.label + ' ' + s.kindLabel + ' ' + s.key, term);
				}).map(function (s) {
					return { value: s.key, label: s.label, meta: s.kindLabel + ' · ' + String(s.count || 0) };
				});
			});
		}
		return once('categories').then(function (res) {
			return ((res && res.categories) || []).filter(function (cat) {
				return matches(cat.label + ' ' + cat.key, term);
			}).map(function (cat) {
				return { value: cat.key, label: (cat.parentKey ? '– ' : '') + cat.label, meta: String(cat.count || 0) };
			});
		});
	}

	function split(value) {
		return String(value || '').split(',').map(function (s) { return s.trim(); }).filter(Boolean);
	}

	/**
	 * Das Textfeld des Widgets, in das der Wert gehört (nur das gerade geöffnete Widget hat Felder im Panel). Im
	 * Sidebar-Widget (Widget.php) nennt data-input die ID des Feldes im Widget-Formular.
	 */
	function field(box) {
		var id = box.getAttribute('data-input');
		if (id) { return d.getElementById(id); }
		var name = box.getAttribute('data-target');
		var scope = d.getElementById('elementor-panel') || d;
		return scope.querySelector('[data-setting="' + name + '"]');
	}

	function message(box, text) {
		box.querySelector('.affilinode-el-pick__msg').textContent = text || '';
	}

	function show(box, hits) {
		var list = box.querySelector('.affilinode-el-pick__hits');
		list.textContent = '';
		hits.slice(0, 50).forEach(function (hit) {
			var li = d.createElement('li');
			var button = d.createElement('button');
			button.type = 'button';
			button.className = 'affilinode-el-pick__hit';
			button.setAttribute('data-value', hit.value);
			var title = d.createElement('span');
			title.className = 'affilinode-el-pick__title';
			title.textContent = hit.label;
			button.appendChild(title);
			if (hit.meta) {
				var meta = d.createElement('span');
				meta.className = 'affilinode-el-pick__meta';
				meta.textContent = hit.meta;
				button.appendChild(meta);
			}
			li.appendChild(button);
			list.appendChild(li);
		});
	}

	function run(box) {
		var term = box.querySelector('.affilinode-el-pick__q').value.trim();
		var source = box.getAttribute('data-source');
		var ticket = String(Date.now() + Math.random());
		box.setAttribute('data-ticket', ticket);
		message(box, source === 'search' ? (term.length < 2 ? '' : t.searching) : t.loading);
		load(source, term).then(function (hits) {
			if (box.getAttribute('data-ticket') !== ticket) { return; }
			if (hits === null) { show(box, []); message(box, ''); return; }
			show(box, hits);
			message(box, hits.length ? '' : t.noHits);
		}).catch(function (err) {
			if (box.getAttribute('data-ticket') !== ticket) { return; }
			show(box, []);
			message(box, (err && err.message) || t.failed);
		});
	}

	function pick(box, value) {
		var input = field(box);
		if (!input) { return; }
		var next = value;
		if (box.getAttribute('data-multiple') === '1') {
			var values = split(input.value);
			var max = parseInt(box.getAttribute('data-max'), 10) || 0;
			if (values.indexOf(value) >= 0) { return; }
			if (max && values.length >= max) { message(box, t.max); return; }
			next = values.concat([value]).join(',');
		}
		input.value = next;
		input.dispatchEvent(new Event('input', { bubbles: true }));
		input.dispatchEvent(new Event('change', { bubbles: true }));
	}

	function boxOf(target) {
		return target && target.closest ? target.closest('.affilinode-el-pick') : null;
	}

	d.addEventListener('input', function (event) {
		var box = boxOf(event.target);
		if (!box || !event.target.classList.contains('affilinode-el-pick__q')) { return; }
		w.clearTimeout(timer);
		timer = w.setTimeout(function () { run(box); }, 300);
	});

	// Listen, Sichten und Kategorien gleich beim Hineinklicken zeigen.
	d.addEventListener('focusin', function (event) {
		var box = boxOf(event.target);
		if (box && event.target.classList.contains('affilinode-el-pick__q') && box.getAttribute('data-source') !== 'search' && !box.querySelector('.affilinode-el-pick__hit')) {
			run(box);
		}
	});

	d.addEventListener('click', function (event) {
		var button = event.target && event.target.closest ? event.target.closest('.affilinode-el-pick__hit') : null;
		var box = boxOf(button);
		if (!box) { return; }
		event.preventDefault();
		pick(box, button.getAttribute('data-value'));
	});
})(window, document);
