/*
 * affilinode – Packungsgrößen im Preisvergleich (#121, templates/offers.php mit packs="tabs").
 *
 * Ohne JavaScript (und auf AMP-Seiten) stehen die Angebote je Packungsgröße als Abschnitte mit Überschrift
 * untereinander; der Link im Hinweis „Zum 3er-Pack“ springt zum Abschnitt. Dieses Skript macht daraus Reiter
 * (role=tablist/tab/tabpanel, „Einzeln“ vorausgewählt, Pfeiltasten, Pos1/Ende) und lässt den Link im Hinweis den
 * passenden Reiter wählen. Lädt und sendet nichts, speichert nichts.
 */
(function (d) {
	'use strict';

	function init(box) {
		if (box.classList.contains('is-js')) { return; }
		var panels = Array.prototype.slice.call(box.querySelectorAll('.acp-ptab'));
		if (panels.length < 2) { return; }
		box.classList.add('is-js');
		var bar = d.createElement('div');
		bar.className = 'acp-ptabs__bar';
		bar.setAttribute('role', 'tablist');
		if (box.getAttribute('aria-label')) { bar.setAttribute('aria-label', box.getAttribute('aria-label')); }
		var tabs = panels.map(function (panel, i) {
			var title = panel.querySelector('.acp-ptab__title');
			var tab = d.createElement('button');
			tab.type = 'button';
			tab.className = 'acp-ptabs__tab';
			tab.id = panel.id + '-tab';
			tab.textContent = title ? title.textContent : String(panel.getAttribute('data-acp-pack'));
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
		var single = panels.findIndex(function (p) { return p.getAttribute('data-acp-pack') === '1'; });
		select(single >= 0 ? single : 0, false);
		box.acpSelect = function (id) {
			var i = panels.findIndex(function (p) { return p.id === id; });
			if (i >= 0) { select(i, true); }
			return i >= 0;
		};
	}

	function start(root) {
		(root || d).querySelectorAll('[data-acp-ptabs]').forEach(init);
	}

	// Link im Hinweis: den Reiter wählen statt springen
	d.addEventListener('click', function (ev) {
		var link = ev.target && ev.target.closest ? ev.target.closest('.acp-packhint__link') : null;
		if (!link) { return; }
		var id = (link.getAttribute('href') || '').replace(/^#/, '');
		var panel = id ? d.getElementById(id) : null;
		var box = panel ? panel.closest('[data-acp-ptabs]') : null;
		if (box && box.acpSelect && box.acpSelect(id)) { ev.preventDefault(); }
	});

	if (d.readyState === 'loading') {
		d.addEventListener('DOMContentLoaded', function () { start(); });
	} else {
		start();
	}
	// Nachgeladene Boxen (loader.js, Ajax/Hybrid)
	d.addEventListener('affiliate-central:rendered', function () { start(); });
})(document);
