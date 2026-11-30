/**
 * affilinode – Vergleichswähler [affilinode_compare_picker]: Besucher suchen Produkte einer Art, wählen bis zu
 * `max` und sehen die Vergleichstabelle. Spricht nur mit den öffentlichen Routen des Plugins
 * (affilinode/v1/public/…); der API-Key bleibt auf dem Server.
 *
 * Adresse der Routen nur aus rest.js (Konfiguration des Servers, nie aus data-Attributen im Beitrag). Aus
 * data-acp-picker kommen nur Anzeigeoptionen und Texte, alle geprüft (options()). Den voreingestellten Vergleich lädt
 * das Skript ohne Klick nur nach, wenn der Server dieselbe Auswahl selbst eingetragen hat
 * (window.affilinodePickerSelected, ComparePickerBox.php).
 *
 * Die reinen Helfer stehen als window.affilinodePicker bereit (Selbsttest: node bin/rest-test.mjs).
 */
(function (w, d) {
	'use strict';

	var R = w.affilinodeRest;

	function text(v, max) { return typeof v === 'string' ? v.slice(0, max || 300) : ''; }

	/** Kennung eines Produkts: wie Shortcodes::ids() (Buchstaben, Ziffern, - _ . : /), höchstens 120 Zeichen. */
	function productId(v) { return typeof v === 'string' && /^[A-Za-z0-9_.:/-]{1,120}$/.test(v) ? v : ''; }

	/** Konfiguration aus data-acp-picker – nur bekannte Felder mit gültigen Werten, alles andere fällt weg. */
	function options(raw) {
		var cfg = raw && typeof raw === 'object' ? raw : {};
		var max = parseInt(cfg.max, 10);
		var texts = {};
		var t = cfg.texts && typeof cfg.texts === 'object' ? cfg.texts : {};
		['placeholder', 'full', 'oneMore', 'loading', 'none', 'remove', 'error'].forEach(function (k) { texts[k] = text(t[k]); });
		max = max >= 2 && max <= 5 ? max : 5;
		var selected = (Array.isArray(cfg.selected) ? cfg.selected : []).map(function (p) {
			return p && typeof p === 'object' ? { id: productId(p.id), title: text(p.title) } : null;
		}).filter(function (p) { return p && p.id; }).slice(0, max);
		return {
			type: typeof cfg.type === 'string' && /^[a-z0-9_]{1,64}$/.test(cfg.type) ? cfg.type : '',
			max: max,
			locale: typeof cfg.locale === 'string' && /^[A-Za-z]{2,3}(?:[-_][A-Za-z0-9]{2,8})*$/.test(cfg.locale) ? cfg.locale : '',
			country: typeof cfg.country === 'string' && /^[A-Z]{2}$/.test(cfg.country) ? cfg.country : '',
			tracking: typeof cfg.tracking === 'string' && /^[A-Za-z0-9-]{1,64}$/.test(cfg.tracking) ? cfg.tracking : '',
			selected: selected,
			texts: texts
		};
	}

	/** Hat der Server genau diese Auswahl eingetragen? Nur dann startet der Vergleich ohne Klick. */
	function serverSelected(list, selected) {
		var key = selected.map(function (p) { return p.id; }).join(',');
		return key !== '' && Array.isArray(list) && list.indexOf(key) >= 0;
	}

	/** Adresse mit Query-String (auch für …/?rest_route=…). */
	function withQuery(url, params) {
		var qs = Object.keys(params).filter(function (k) { return params[k] !== '' && params[k] !== undefined; })
			.map(function (k) { return encodeURIComponent(k) + '=' + encodeURIComponent(params[k]); }).join('&');
		return qs ? url + (url.indexOf('?') >= 0 ? '&' : '?') + qs : url;
	}

	/** Bild-Adresse eines Treffers: nur http(s). */
	function imageUrl(v) { return typeof v === 'string' && /^https?:\/\//i.test(v) ? v : ''; }

	w.affilinodePicker = { options: options, serverSelected: serverSelected, withQuery: withQuery, imageUrl: imageUrl };

	function el(tag, attrs, children) {
		var n = d.createElement(tag);
		Object.keys(attrs || {}).forEach(function (k) {
			if (k === 'text') { n.textContent = attrs[k]; } else { n.setAttribute(k, attrs[k]); }
		});
		(children || []).forEach(function (c) { if (c) { n.appendChild(c); } });
		return n;
	}

	function init(root) {
		if (!R || root.getAttribute('data-acp-ready')) { return; }
		var raw;
		try { raw = JSON.parse(root.getAttribute('data-acp-picker') || '{}'); } catch { return; }
		var cfg = options(raw);
		var t = cfg.texts;
		var chosen = cfg.selected.slice();
		var input = root.querySelector('.acp-picker__input');
		var results = root.querySelector('.acp-picker__results');
		var chips = root.querySelector('.acp-picker__chips');
		var table = root.querySelector('.acp-picker__table');
		var status = root.querySelector('.acp-picker__status');
		if (!input || !results || !chips || !table || !status) { return; }
		root.setAttribute('data-acp-ready', '1');
		var timer = null;
		var searchSeq = 0;
		var compareSeq = 0;

		function query(path, params) {
			var url = R.url(path);
			if (!url) { return Promise.reject(new Error('')); }
			return fetch(withQuery(url, params), { credentials: 'omit' }).then(function (r) {
				if (!R.fromSite(r)) { throw new Error(''); }
				return r.json().then(function (j) { if (!r.ok) { throw new Error(j && typeof j.message === 'string' ? j.message : 'HTTP ' + r.status); } return j; });
			});
		}

		function renderChips() {
			chips.textContent = '';
			chosen.forEach(function (p, i) {
				var remove = el('button', { type: 'button', class: 'acp-picker__remove', 'aria-label': (t.remove || 'Entfernen') + ': ' + p.title, text: '×' });
				remove.addEventListener('click', function () { chosen.splice(i, 1); renderChips(); compare(); input.focus(); });
				chips.appendChild(el('li', { class: 'acp-picker__chip' }, [el('span', { text: p.title }), remove]));
			});
			input.disabled = chosen.length >= cfg.max;
			input.placeholder = chosen.length >= cfg.max ? (t.full || '') : (t.placeholder || '');
		}

		function compare() {
			var seq = ++compareSeq;
			if (chosen.length < 2) {
				table.textContent = '';
				status.textContent = chosen.length === 1 ? (t.oneMore || '') : '';
				return;
			}
			status.textContent = t.loading || '';
			table.setAttribute('aria-busy', 'true');
			// tracking: eigene Amazon-Tracking-ID des Wählers bzw. Beitrags (TrackingId.php), sonst leer
			query('/public/compare', { ids: chosen.map(function (p) { return p.id; }).join(','), locale: cfg.locale, country: cfg.country, tracking: cfg.tracking })
				.then(function (j) {
					if (seq !== compareSeq) { return; }
					// HTML nur von der eigenen Route, bereinigt als Knoten (rest.js), nie per innerHTML
					table.textContent = '';
					table.appendChild(R.fragment(j && typeof j.html === 'string' ? j.html : ''));
					status.textContent = '';
					// „Nur Unterschiede“ usw. ([affilinode_compare]) für den neuen Inhalt starten
					d.dispatchEvent(new CustomEvent('affiliate-central:rendered'));
				})
				.catch(function (e) { if (seq === compareSeq) { status.textContent = (t.error || '') + (e && e.message ? ' ' + e.message : ''); } })
				.then(function () { table.removeAttribute('aria-busy'); });
		}

		function search(q) {
			var seq = ++searchSeq;
			if (q.length < 2) { results.textContent = ''; results.hidden = true; return; }
			query('/public/products', { q: q, type: cfg.type, limit: 8, locale: cfg.locale, country: cfg.country })
				.then(function (j) {
					if (seq !== searchSeq) { return; }
					results.textContent = '';
					var items = (j && Array.isArray(j.items) ? j.items : []).map(function (p) {
						return p && typeof p === 'object' ? { id: productId(p.id), title: text(p.title), image: imageUrl(p.image) } : null;
					}).filter(function (p) { return p && p.id && !chosen.some(function (c) { return c.id === p.id; }); });
					if (items.length === 0) {
						results.appendChild(el('li', { class: 'acp-picker__empty', text: t.none || '' }));
					}
					items.forEach(function (p) {
						var btn = el('button', { type: 'button', class: 'acp-picker__hit' }, [
							p.image ? el('img', { src: p.image, alt: '', width: '40', height: '40', loading: 'lazy' }) : null,
							el('span', { text: p.title })
						]);
						btn.addEventListener('click', function () {
							if (chosen.length >= cfg.max) { return; }
							chosen.push({ id: p.id, title: p.title });
							input.value = '';
							results.textContent = '';
							results.hidden = true;
							renderChips();
							compare();
							if (!input.disabled) { input.focus(); }
						});
						results.appendChild(el('li', {}, [btn]));
					});
					results.hidden = false;
				})
				.catch(function () { if (seq === searchSeq) { results.hidden = true; } });
		}

		input.addEventListener('input', function () {
			clearTimeout(timer);
			var q = input.value.trim();
			timer = setTimeout(function () { search(q); }, 250);
		});
		input.addEventListener('keydown', function (e) {
			if (e.key === 'Escape') { results.hidden = true; }
		});

		renderChips();
		// Ohne Tabelle vom Server (z. B. API kurz gestört): nur eine Auswahl nachladen, die der Server selbst eingetragen hat
		if (chosen.length >= 2 && !table.firstElementChild && serverSelected(w.affilinodePickerSelected, chosen)) { compare(); }
	}

	function start() {
		Array.prototype.forEach.call(d.querySelectorAll('[data-acp-picker]'), init);
	}
	if (d.readyState === 'loading') { d.addEventListener('DOMContentLoaded', start); } else { start(); }
})(window, document);
