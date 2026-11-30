/*
 * affilinode – Variantenwähler eines Modellprodukts (docs/modellprodukte.md, templates/partials/variants.php).
 *
 * Das Template liefert die Linkliste (ohne JavaScript und auf AMP-Seiten) und je Variante den fertigen Kaufbereich als
 * <template data-acp-buy="…"> mit denselben Bausteinen wie die Box (Preis, Angaben, Button mit Tracking). Dieses Skript
 * macht daraus Chips je Achse (Farbe mit Farbpunkt, Speicher …): Die Auswahl tauscht den Kaufbereich und das Bild aus,
 * ohne neu zu laden. Ohne Auswahl bleibt alles, wie der Server es ausgegeben hat („ab“-Preis der günstigsten Variante).
 * Eine Kombination, die es nicht gibt, ist nicht wählbar; eine nicht lieferbare Variante schon (dann zeigt der
 * Kaufbereich ihren Status). Lädt und sendet nichts, speichert nichts; HTML kommt nur aus dem eigenen Template
 * (<template>, das Mitarbeiter im Beitrag nicht schreiben können), das Bild entsteht als Element aus einer geprüften
 * Adresse (image()).
 */
(function (d) {
	'use strict';

	var SWATCHES = [
		[/schwarz|black|onyx|midnight|graphit|anthrazit|obsidian/i, '#2b2b2e'],
		[/wei(ß|ss)|white|starlight|polarstern|porcelain|creme|cream|perl/i, '#f3f0e8'],
		[/silber|silver/i, '#c8cacd'],
		[/grau|gr[ae]y|titan|space/i, '#8a8d91'],
		[/gold|champagner|champagne/i, '#d9bf8c'],
		[/blau|blue|navy|ocean|ozean|iceblue/i, '#2f5d9e'],
		[/gr(ü|ue)n|green|mint|oliv|salbei/i, '#4d8a64'],
		[/rot|red|crimson|bordeaux/i, '#c0392b'],
		[/rosa|pink|ros[ée]/i, '#e8a3b8'],
		[/lila|violett|purple|lavendel|lavender/i, '#8e6bb8'],
		[/gelb|yellow/i, '#e9c23b'],
		[/orange|kupfer|copper/i, '#e67e22'],
		[/braun|brown|bronze/i, '#7a5238'],
		[/t(ü|ue)rkis|teal|cyan/i, '#2a9d9f'],
		[/beige|sand|natur/i, '#d8c3a5']
	];

	function swatch(value) {
		for (var i = 0; i < SWATCHES.length; i++) {
			if (SWATCHES[i][0].test(value)) { return SWATCHES[i][1]; }
		}
		return '';
	}

	/** Farbfeld aus der normalisierten Farbe der API (Hex, "hex,hex" geteilt, Mehrfarbig/Transparent); nur geprüfte Werte. */
	function swatchFromData(axis, value) {
		var raw = axis.swatches && typeof axis.swatches[value] === 'string' ? axis.swatches[value] : '';
		if (raw === 'multicolor') { return 'conic-gradient(#c0392b, #e9c23b, #4d8a64, #2f5d9e, #8e6bb8, #c0392b)'; }
		if (raw === 'transparent') { return 'repeating-conic-gradient(#d9d9d9 0% 25%, #ffffff 0% 50%) 50% / 8px 8px'; }
		var m = /^(#[0-9a-fA-F]{6})(?:,(#[0-9a-fA-F]{6}))?$/.exec(raw);
		if (!m) { return ''; }
		return m[2] ? 'linear-gradient(135deg, ' + m[1] + ' 50%, ' + m[2] + ' 50%)' : m[1];
	}

	function el(tag, cls, text) {
		var n = d.createElement(tag);
		if (cls) { n.className = cls; }
		if (text) { n.textContent = text; }
		return n;
	}

	var DATA_IMAGE = /^data:image\/(?:png|jpe?g|gif|webp|avif|svg\+xml);base64,[A-Za-z0-9+/=]+$/;

	/**
	 * Bild einer Variante als Element – nie als HTML-Text (data-acp-variants kann auch aus dem Beitragstext stammen).
	 * Nur http(s)-Adressen (bzw. Bild-Data-URIs der Demo-Daten); srcset nur mit http(s)-Kandidaten. null = kein Bild.
	 */
	function image(data) {
		if (!data || typeof data !== 'object') { return null; }
		var src = typeof data.src === 'string' ? data.src.trim() : '';
		if (!/^https?:\/\/[^\s"'<>]+$/i.test(src) && !DATA_IMAGE.test(src)) { return null; }
		var img = d.createElement('img');
		img.setAttribute('src', src);
		img.setAttribute('alt', typeof data.alt === 'string' ? data.alt : '');
		var w = parseInt(data.width, 10), h = parseInt(data.height, 10);
		if (w > 0 && h > 0 && w < 10000 && h < 10000) {
			img.setAttribute('width', String(w));
			img.setAttribute('height', String(h));
		}
		var srcset = typeof data.srcset === 'string' ? data.srcset : '';
		var ok = srcset !== '' && srcset.split(',').every(function (c) { return /^\s*https?:\/\/[^\s"'<>]+\s+\d+(?:\.\d+)?[wx]\s*$/i.test(c); });
		if (ok && typeof data.sizes === 'string' && /^[^"'<>]{1,200}$/.test(data.sizes)) {
			img.setAttribute('srcset', srcset);
			img.setAttribute('sizes', data.sizes);
		}
		img.setAttribute('loading', 'lazy');
		img.setAttribute('decoding', 'async');
		return img;
	}

	function init(box) {
		if (box.classList.contains('is-js')) { return; }
		var data;
		try { data = JSON.parse(box.getAttribute('data-acp-variants') || ''); } catch { return; }
		if (!data || !data.axes || !data.axes.length || !data.variants) { return; }
		var root = box.closest('.acp-card');
		var buy = root ? root.querySelector('.acp-box__buy') : null;
		if (!buy) { return; }
		var gal = root.querySelector('.acp-gal');
		var slide = gal ? gal.querySelector('.acp-gal__slide') : null;
		var original = { buy: buy.innerHTML, slide: slide ? slide.innerHTML : null };
		var ids = Object.keys(data.variants);
		var chosen = {};
		var picker = el('div', 'acp-vpick');
		picker.setAttribute('role', 'group');
		picker.setAttribute('aria-label', data.label || '');
		buy.setAttribute('aria-live', 'polite');
		box.classList.add('is-js');
		box.appendChild(picker);

		function matching(selection) {
			var keys = Object.keys(selection);
			return ids.filter(function (id) {
				return keys.every(function (k) { return data.variants[id].axes[k] === selection[k]; });
			});
		}

		function restore() {
			buy.innerHTML = original.buy;
			if (slide && original.slide !== null) { slide.innerHTML = original.slide; }
			setGallery(false);
		}

		function setGallery(single) {
			if (!gal) { return; }
			Array.prototype.forEach.call(gal.querySelectorAll('.acp-gal__thumbs'), function (n) { n.hidden = single; });
			Array.prototype.forEach.call(gal.querySelectorAll('.acp-gal__slide'), function (n, i) { n.hidden = single && i > 0; });
			var first = gal.querySelector('.acp-gal__r');
			if (single && first) { first.checked = true; }
		}

		function apply() {
			if (!Object.keys(chosen).length) { restore(); return; }
			var hits = matching(chosen);
			if (!hits.length) { return; }
			var buyable = hits.filter(function (id) { return data.variants[id].available; });
			var pool = buyable.length ? buyable : hits;
			// günstigste zuerst, bei Gleichstand die Reihenfolge der Pflege
			var pick = pool.slice().sort(function (a, b) {
				var x = data.variants[a].amount, y = data.variants[b].amount;
				return (x === null ? Infinity : x) - (y === null ? Infinity : y);
			})[0];
			var tpl = box.querySelector('template[data-acp-buy="' + pick + '"]');
			if (tpl && tpl.content) {
				buy.innerHTML = '';
				buy.appendChild(tpl.content.cloneNode(true));
				// Teilauswahl mit verschiedenen Preisen: „ab“ vor den Preis
				var amounts = buyable.map(function (id) { return data.variants[id].amount; });
				var differ = amounts.some(function (a) { return a !== amounts[0]; });
				var price = buy.querySelector('.acp-price');
				if (differ && data.from && price && price.parentNode) {
					var from = el('small', 'acp-from', data.from);
					price.parentNode.insertBefore(from, price);
					price.parentNode.insertBefore(d.createTextNode(' '), price);
				}
			}
			var shown = image(data.variants[hits[0]].image);
			if (slide && shown) {
				slide.textContent = '';
				slide.appendChild(shown);
				setGallery(true);
			}
		}

		function paint(focus) {
			picker.textContent = '';
			data.axes.forEach(function (axis, index) {
				var row = el('div', 'acp-vaxis');
				var labelId = 'acpv-' + Math.random().toString(36).slice(2, 8) + index;
				if (axis.label) {
					var label = el('span', 'acp-vlabel', axis.label + (chosen[axis.key] ? ': ' : ''));
					label.id = labelId;
					if (chosen[axis.key]) { label.appendChild(el('b', '', chosen[axis.key])); }
					row.appendChild(label);
				}
				var chips = el('div', 'acp-vchips');
				if (axis.label) {
					chips.setAttribute('role', 'group');
					chips.setAttribute('aria-labelledby', labelId);
				}
				axis.values.forEach(function (value) {
					var trial = {};
					Object.keys(chosen).forEach(function (k) { trial[k] = chosen[k]; });
					trial[axis.key] = value;
					var hits = matching(trial);
					var pressed = chosen[axis.key] === value;
					var b = el('button', 'acp-vchip');
					b.type = 'button';
					b.setAttribute('aria-pressed', pressed ? 'true' : 'false');
					b.setAttribute('data-k', axis.key);
					b.setAttribute('data-v', value);
					if (!hits.length) {
						b.disabled = true;
					} else if (!hits.some(function (id) { return data.variants[id].available; })) {
						b.className += ' is-off';
						if (data.unavailable) { b.title = data.unavailable; }
					}
					var color = axis.key === 'color' ? (swatchFromData(axis, value) || swatch(value)) : '';
					if (color) {
						var dot = el('i', 'acp-vdot');
						dot.style.background = color;
						dot.setAttribute('aria-hidden', 'true');
						b.appendChild(dot);
					}
					b.appendChild(el('span', '', value));
					b.addEventListener('click', function () {
						if (pressed) { delete chosen[axis.key]; } else { chosen[axis.key] = value; }
						apply();
						paint(axis.key + '\n' + value);
					});
					chips.appendChild(b);
				});
				row.appendChild(chips);
				picker.appendChild(row);
			});
			if (Object.keys(chosen).length) {
				var reset = el('button', 'acp-vreset', data.reset || '');
				reset.type = 'button';
				reset.addEventListener('click', function () {
					chosen = {};
					apply();
					paint('');
				});
				picker.appendChild(reset);
			}
			if (focus) {
				var parts = focus.split('\n');
				var again = Array.prototype.filter.call(picker.querySelectorAll('button.acp-vchip'), function (b) {
					return b.getAttribute('data-k') === parts[0] && b.getAttribute('data-v') === parts[1];
				})[0];
				if (again) { again.focus(); }
			}
		}

		paint('');
	}

	function run() {
		Array.prototype.forEach.call(d.querySelectorAll('[data-acp-variants]'), init);
	}

	if (d.readyState === 'loading') { d.addEventListener('DOMContentLoaded', run); } else { run(); }
	// Nachgeladene Boxen (loader.js, Ajax/Hybrid)
	d.addEventListener('affiliate-central:rendered', run);
})(document);
