/**
 * affilinode – Kompatibilitäts-Check [affilinode_compat] (#107): Suchfeld über der Systemauswahl, das die Liste
 * beim Tippen eingrenzt (Name des Systems oder seiner Art, ohne Groß-/Kleinschreibung und Akzente). Mehr nicht –
 * das Formular schickt wie ohne JavaScript per GET ab; ohne Skript bleibt das Suchfeld verborgen.
 *
 * Die reinen Helfer stehen als window.affilinodeCompat bereit (Selbsttest: node bin/compat-test.mjs).
 */
(function (w, d) {
	'use strict';

	/** Vergleichsform: klein, ohne Akzente, Leerraum zusammengefasst. */
	function norm(text) {
		return String(text || '').toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '').replace(/\s+/g, ' ').trim();
	}

	/** Passt eine Option zum Suchbegriff? Jedes Wort muss in Name oder Art vorkommen. */
	function matches(query, label, group) {
		var words = norm(query).split(' ').filter(Boolean);
		var hay = norm(label + ' ' + group);
		return words.every(function (word) { return hay.indexOf(word) !== -1; });
	}

	function init(pick) {
		var input = pick.querySelector('[data-acp-compat-filter]');
		var select = pick.querySelector('select');
		if (!input || !select || pick.getAttribute('data-acp-ready')) { return; }
		pick.setAttribute('data-acp-ready', '1');
		// Ursprüngliche Gruppen und Optionen in ihrer Reihenfolge – gefiltert wird durch Neuaufbau, weil Safari
		// verborgene <option> weiter zeigt.
		var groups = Array.prototype.map.call(select.querySelectorAll('optgroup'), function (el) {
			return { el: el, options: Array.prototype.slice.call(el.querySelectorAll('option')) };
		});
		function apply() {
			var query = input.value;
			groups.forEach(function (g) {
				while (g.el.firstChild) { g.el.removeChild(g.el.firstChild); }
				g.options.forEach(function (option) {
					if (option.selected || matches(query, option.textContent, g.el.label)) { g.el.appendChild(option); }
				});
				if (g.el.firstChild) { select.appendChild(g.el); } else if (g.el.parentNode) { g.el.parentNode.removeChild(g.el); }
			});
		}
		input.hidden = false;
		input.addEventListener('input', apply);
		input.addEventListener('keydown', function (e) {
			if (e.key !== 'Enter') { return; }
			// Enter im Suchfeld: ohne Auswahl den ersten Treffer nehmen, dann wie gewohnt abschicken
			if (!select.value) {
				var first = select.querySelector('optgroup option');
				if (!first) { e.preventDefault(); return; }
				select.value = first.value;
			}
		});
	}

	function start() {
		Array.prototype.forEach.call(d.querySelectorAll('[data-acp-compat]'), init);
	}

	w.affilinodeCompat = { norm: norm, matches: matches };
	if (d.readyState === 'loading') { d.addEventListener('DOMContentLoaded', start); } else { start(); }
})(window, document);
