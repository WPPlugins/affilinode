/*
 * affilinode – Reiter „Neu | Gebraucht“ im Preisvergleich (templates/offers.php).
 *
 * Ohne JavaScript (und auf AMP-Seiten) stehen „Neu“ und „Gebraucht“ als Abschnitte mit Überschrift untereinander. Dieses
 * Skript macht daraus Reiter (role=tablist/tab/tabpanel, Pfeiltasten, Pos1/Ende). Ohne Neuware-Angebot ist „Gebraucht“
 * vorgewählt (data-acp-start). Lädt und sendet nichts, speichert nichts.
 */
(function (d) {
	'use strict';

	function init(box) {
		if (box.classList.contains('is-js')) { return; }
		var panels = Array.prototype.slice.call(box.querySelectorAll(':scope > .acp-cpane'));
		if (panels.length < 2) { return; }
		box.classList.add('is-js');
		var bar = d.createElement('div');
		bar.className = 'acp-ptabs__bar';
		bar.setAttribute('role', 'tablist');
		if (box.getAttribute('aria-label')) { bar.setAttribute('aria-label', box.getAttribute('aria-label')); }
		var tabs = panels.map(function (panel, i) {
			var title = panel.querySelector(':scope > .acp-cpane__title');
			var tab = d.createElement('button');
			tab.type = 'button';
			tab.className = 'acp-ptabs__tab';
			tab.id = panel.id + '-tab';
			tab.textContent = title ? title.textContent : panel.getAttribute('data-acp-cpane');
			tab.setAttribute('role', 'tab');
			tab.setAttribute('aria-controls', panel.id);
			panel.setAttribute('role', 'tabpanel');
			panel.setAttribute('aria-labelledby', tab.id);
			panel.tabIndex = 0;
			if (title) { title.hidden = true; }
			tab.addEventListener('click', function () { select(i, false); });
			tab.addEventListener('keydown', function (ev) {
				var next = { ArrowRight: i + 1, ArrowLeft: i - 1, Home: 0, End: panels.length - 1 }[ev.key];
				if (next === undefined) { return; }
				ev.preventDefault();
				select((next + panels.length) % panels.length, true);
			});
			bar.appendChild(tab);
			return tab;
		});
		function select(i, focus) {
			tabs.forEach(function (tab, j) {
				tab.setAttribute('aria-selected', j === i ? 'true' : 'false');
				tab.tabIndex = j === i ? 0 : -1;
				panels[j].hidden = j !== i;
			});
			if (focus) { tabs[i].focus(); }
		}
		box.insertBefore(bar, box.firstChild);
		var start = panels.map(function (p) { return p.getAttribute('data-acp-start') === '1'; }).indexOf(true);
		select(start >= 0 ? start : 0, false);
	}

	function run() {
		Array.prototype.forEach.call(d.querySelectorAll('[data-acp-ctabs]'), init);
	}
	if (d.readyState === 'loading') { d.addEventListener('DOMContentLoaded', run); } else { run(); }
	d.addEventListener('affiliate-central:rendered', run);
})(document);
