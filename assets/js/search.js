/**
 * affilinode – Produktsuche [affilinode_search] (#74): Live-Ergebnisse beim Tippen, Facetten ohne Neuladen,
 * Zustand in der Adresse (teilbar), Filter-Dialog auf schmalen Bildschirmen. Ohne JavaScript bleibt das
 * GET-Formular voll funktionsfähig. Spricht nur mit der öffentlichen Route affilinode/v1/public/search; der
 * API-Key bleibt auf dem Server, die Konfiguration ist dort signiert.
 *
 * Adresse der Route nur aus rest.js (Konfiguration des Servers), nie aus data-acp-search im Beitrag; aus dem Attribut
 * kommen nur die signierte Konfiguration, die Instanz und Texte (config()). Das HTML der Antwort übernimmt das Skript
 * bereinigt aus der eigenen Route (rest.js).
 *
 * Die reinen Helfer stehen als window.affilinodeSearch bereit (Selbsttest: node bin/search-test.mjs).
 */
(function (w, d) {
	'use strict';

	var P = 'acs_';
	var R = w.affilinodeRest;

	/** Neutrale Werte aus data-acp-search: signierte Konfiguration (b), Instanz (uid), Texte. Die Adresse setzt init(). */
	function config(raw) {
		var cfg = raw && typeof raw === 'object' ? raw : {};
		var t = cfg.texts && typeof cfg.texts === 'object' ? cfg.texts : {};
		var texts = {};
		['loading', 'error'].forEach(function (k) { texts[k] = typeof t[k] === 'string' ? t[k].slice(0, 300) : ''; });
		return {
			block: typeof cfg.block === 'string' && /^[A-Za-z0-9+/=_.-]{1,20000}$/.test(cfg.block) ? cfg.block : '',
			uid: typeof cfg.uid === 'string' && /^acp-search-[0-9]{1,6}$/.test(cfg.uid) ? cfg.uid : '',
			texts: texts
		};
	}

	/** Formularwerte als Paare – leere Werte fallen weg, ebenso Seite 1. */
	function pairs(entries) {
		var out = [];
		(entries || []).forEach(function (e) {
			var name = String(e[0]), value = typeof e[1] === 'string' ? e[1].trim() : '';
			if (value === '' || (name === P + 'page' && value === '1')) { return; }
			out.push([name, value]);
		});
		return out;
	}

	/** Nur die Suchparameter (acs_*) – fremde Parameter stehen schon in der Adresse. */
	function own(list) {
		return list.filter(function (p) { return p[0].indexOf(P) === 0; });
	}

	function encode(list) {
		return list.map(function (p) { return encodeURIComponent(p[0]) + '=' + encodeURIComponent(p[1]); }).join('&');
	}

	/** Adresse der Seite mit dem neuen Suchzustand: alte acs_* raus, neue rein, alles andere bleibt. */
	function pageUrl(href, list) {
		var hash = '', i = href.indexOf('#');
		if (i >= 0) { hash = href.slice(i); href = href.slice(0, i); }
		var q = href.indexOf('?'), base = q >= 0 ? href.slice(0, q) : href, rest = q >= 0 ? href.slice(q + 1) : '';
		var kept = rest.split('&').filter(function (part) {
			if (!part) { return false; }
			var name = part.split('=')[0];
			try { name = decodeURIComponent(name.replace(/\+/g, ' ')); } catch { /* kaputt kodiert: so lassen */ }
			return name.indexOf(P) !== 0;
		});
		var add = encode(own(list));
		var query = kept.concat(add ? [add] : []).join('&');
		return base + (query ? '?' + query : '') + hash;
	}

	/** Adresse der REST-Route: signierte Konfiguration, Instanz und Suchzustand. */
	function restUrl(cfg, list) {
		var head = [['b', cfg.block || ''], ['uid', cfg.uid || '']];
		return cfg.rest + (cfg.rest.indexOf('?') >= 0 ? '&' : '?') + encode(head.concat(own(list)));
	}

	/** Ein Zeichen ist kein Suchbegriff – dann lohnt keine Anfrage beim Tippen. */
	function worthSearching(q) {
		q = (q || '').trim();
		return q.length === 0 || q.length >= 2;
	}

	/** Merkmal eines Formularfelds, um nach dem Ersetzen wieder dorthin zu fokussieren. */
	function focusKey(el) {
		if (!el || !el.name) { return null; }
		return { name: el.name, value: el.type === 'checkbox' || el.type === 'radio' ? el.value : null };
	}

	function matches(el, key) {
		return !!el && !!key && el.name === key.name && (key.value === null || el.value === key.value);
	}

	/**
	 * „Als Vergleichstabelle speichern“ (#130): Grundadresse im Dashboard plus der aktuelle Suchzustand aus der
	 * Adresse der Seite (acs_* ohne Seite) – die Filter, die der Besucher seit dem Laden eingestellt hat.
	 */
	function dashUrl(base, search) {
		var list = [];
		String(search || '').replace(/^\?/, '').split('&').forEach(function (part) {
			if (!part) { return; }
			var i = part.indexOf('='), name = i >= 0 ? part.slice(0, i) : part, value = i >= 0 ? part.slice(i + 1) : '';
			try {
				name = decodeURIComponent(name.replace(/\+/g, ' '));
				value = decodeURIComponent(value.replace(/\+/g, ' '));
			} catch { return; }
			list.push([name, value]);
		});
		var add = encode(own(pairs(list)).filter(function (p) { return p[0] !== P + 'page'; }));
		return base + (add ? '&' + add : '');
	}

	w.affilinodeSearch = { pairs: pairs, pageUrl: pageUrl, restUrl: restUrl, worthSearching: worthSearching, focusKey: focusKey, matches: matches, dashUrl: dashUrl, config: config };

	function init(root) {
		var raw;
		try { raw = JSON.parse(root.getAttribute('data-acp-search') || '{}'); } catch { return; }
		var cfg = config(raw);
		// Adresse der Route nur vom Server (rest.js) – ohne gültige Konfiguration bleibt das GET-Formular
		cfg.rest = R ? R.url('/public/search') : '';
		if (!cfg.rest || !cfg.block || root.getAttribute('data-acp-ready')) { return; }
		root.setAttribute('data-acp-ready', '1');
		var t = cfg.texts || {};
		var form = root.querySelector('.acp-search__form');
		var input = root.querySelector('.acp-search__input');
		var panel = root.querySelector('.acp-search__panel');
		var toggle = root.querySelector('.acp-search__toggle');
		var main = root.querySelector('.acp-search__main');
		var timer = null, seq = 0, ctl = null;
		if (!form) { return; }
		root.classList.add('is-js');
		if (toggle) { toggle.hidden = false; }

		function part(name, scope) { return (scope || root).querySelector('[data-acp-part="' + name + '"]'); }

		function entries(submitter) {
			var list = [];
			var data;
			try { data = submitter ? new FormData(form, submitter) : new FormData(form); } catch { data = new FormData(form); }
			data.forEach(function (value, name) { list.push([name, value]); });
			if (submitter && submitter.name && !list.some(function (p) { return p[0] === submitter.name; })) {
				list.push([submitter.name, submitter.value]);
			}
			// Nicht gewählte Standard-Sortierung weglassen – sonst bliebe „Beliebtheit“ auch nach Eingabe eines Suchbegriffs
			if (form.querySelector('select[name="' + P + 'sort"][data-acp-auto]')) {
				list = list.filter(function (p) { return p[0] !== P + 'sort'; });
			}
			return list;
		}

		function swap(html) {
			// Bereinigt geparst (rest.js): ohne Skripte, Rahmen, Ereignis-Attribute und Skript-Adressen
			var doc = R.parse(html);
			var fresh = doc.querySelector('[data-acp-search]');
			if (!fresh) { return; }
			var key = root.contains(d.activeElement) ? focusKey(d.activeElement) : null;
			['facets', 'active', 'sort', 'results', 'pages'].forEach(function (name) {
				var old = part(name), next = part(name, fresh);
				if (old && next) { old.replaceWith(d.importNode(next, true)); }
			});
			// Die Live-Region bleibt dasselbe Element – nur der Text wechselt, damit Screenreader ihn ansagen
			var status = part('status'), nextStatus = part('status', fresh);
			if (status && nextStatus) { status.textContent = nextStatus.textContent; }
			if (key && !matches(d.activeElement, key)) {
				var target = Array.prototype.find.call(form.elements, function (el) { return matches(el, key); });
				if (target) { target.focus(); }
			}
			d.dispatchEvent(new CustomEvent('affiliate-central:rendered'));
		}

		function run(submitter) {
			var list = pairs(entries(submitter));
			var my = ++seq;
			try { w.history.replaceState(w.history.state, '', pageUrl(w.location.href, list)); } catch { /* z. B. file:// – ohne Adresse weiter */ }
			if (ctl) { ctl.abort(); }
			ctl = w.AbortController ? new AbortController() : null;
			var results = part('results');
			if (results) { results.setAttribute('aria-busy', 'true'); }
			var status = part('status');
			if (status && t.loading) { status.textContent = t.loading; }
			fetch(restUrl(cfg, list), { credentials: 'omit', signal: ctl ? ctl.signal : undefined })
				.then(function (r) {
					if (!R.fromSite(r)) { throw new Error(''); }
					return r.json().then(function (j) { if (!r.ok) { throw new Error(j && j.message ? j.message : 'HTTP ' + r.status); } return j; });
				})
				.then(function (j) {
					if (my !== seq) { return; }
					swap(j && typeof j.html === 'string' ? j.html : '');
					if (submitter && submitter.name === P + 'page' && main && main.scrollIntoView) {
						main.scrollIntoView({ block: 'start', behavior: window.matchMedia && window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches ? 'auto' : 'smooth' });
					}
				})
				.catch(function (e) {
					if (my !== seq || (e && e.name === 'AbortError')) { return; }
					var s = part('status');
					if (s) { s.textContent = t.error || ''; }
				})
				.then(function () {
					var r = part('results');
					if (my === seq && r) { r.removeAttribute('aria-busy'); }
				});
		}

		function later(ms) {
			clearTimeout(timer);
			timer = setTimeout(function () { run(null); }, ms);
		}

		form.addEventListener('submit', function (e) {
			e.preventDefault();
			clearTimeout(timer);
			var submitter = e.submitter || null;
			run(submitter && submitter.name ? submitter : null);
			// „Treffer zeigen“ im Filter-Dialog schließt ihn
			if (submitter && submitter.classList.contains('acp-search__apply')) { close(); }
		});
		form.addEventListener('input', function (e) {
			if (e.target === input) {
				if (worthSearching(input.value)) { later(300); }
			} else if (e.target.type === 'number') {
				later(600);
			}
		});
		form.addEventListener('change', function (e) {
			if (e.target === input || e.target.type === 'number') { return; }
			if (e.target.name === P + 'sort') { e.target.removeAttribute('data-acp-auto'); }
			later(50);
		});
		root.addEventListener('click', function (e) {
			var reset = e.target.closest('[data-acp-reset]');
			if (reset) {
				e.preventDefault();
				Array.prototype.forEach.call(form.elements, function (el) {
					if (!el.name || el.name.indexOf(P + 'f[') !== 0) { return; }
					if (el.type === 'checkbox') { el.checked = false; } else { el.value = ''; }
				});
				run(null);
				return;
			}
			if (e.target.closest('[data-acp-close]')) { close(); }
		});

		/*
		 * Filter als <dialog>: Auf schmalen Bildschirmen (Filter-Knopf sichtbar, CSS-Container-Abfrage) ist er zu und
		 * öffnet modal – oberste Ebene, Rest der Seite inert, Escape schließt. Breit steht er offen als Seitenleiste.
		 */
		var modal = !!(panel && panel.showModal);
		function narrow() { return !!toggle && w.getComputedStyle(toggle).display !== 'none'; }
		function layout() {
			if (!modal || panel.matches(':modal')) { return; }
			if (narrow()) { if (panel.open) { panel.close(); } } else if (!panel.open) { panel.show(); }
		}
		function open() {
			if (!modal) { return; }
			if (panel.open) { panel.close(); }
			panel.showModal();
			toggle.setAttribute('aria-expanded', 'true');
			var title = panel.querySelector('.acp-search__panel-title');
			if (title) { title.focus(); }
		}
		function close() {
			if (modal && panel.matches(':modal')) { panel.close(); }
		}
		if (modal) {
			panel.addEventListener('close', function () {
				if (!toggle || toggle.getAttribute('aria-expanded') !== 'true') { return; }
				toggle.setAttribute('aria-expanded', 'false');
				toggle.focus();
				layout();
			});
			w.addEventListener('resize', function () { clearTimeout(root.acpResize); root.acpResize = setTimeout(layout, 150); });
			layout();
		} else if (toggle) {
			toggle.hidden = true; // Ohne <dialog>-Unterstützung bleiben die Filter einfach sichtbar
		}
		if (toggle && modal) {
			toggle.addEventListener('click', open);
		}
	}

	function start() {
		Array.prototype.forEach.call(d.querySelectorAll('[data-acp-search]'), init);
		// Link für Redakteure: beim Klick den aktuellen Suchzustand übernehmen
		Array.prototype.forEach.call(d.querySelectorAll('a[data-acs-dash]'), function (a) {
			a.addEventListener('click', function () {
				// Nur eine http(s)-Adresse übernehmen – das Attribut kann auch aus dem Beitragstext stammen
				var base = a.getAttribute('data-acs-dash') || '';
				if (/^https?:\/\//i.test(base)) { a.href = dashUrl(base, w.location.search); }
			});
		});
	}
	if (d.readyState === 'loading') { d.addEventListener('DOMContentLoaded', start); } else { start(); }
})(window, document);
