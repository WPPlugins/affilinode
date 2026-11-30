/**
 * affilinode – Preis-Leistungs-Diagramm [affilinode_scatter] (#111): Tooltip zu einem Punkt bei Zeiger und
 * Tastaturfokus (Titel, Preis, Feldwert, Shop). Werte kommen aus data-Attributen und werden nur als Text
 * eingesetzt. Ohne JavaScript bleiben <title> (Browser-Tooltip), aria-label und die Tabelle.
 *
 * Ereignisse hängen am Dokument (Delegation) – so funktionieren auch nachgeladene Boxen (Ajax/Hybrid). Auf
 * Touch-Geräten zeigt der erste Tipp auf einen Punkt den Tooltip, der zweite öffnet das Angebot.
 *
 * Die reinen Helfer stehen als window.affilinodeScatter bereit (Selbsttest: node bin/scatter-test.mjs).
 */
(function (w, d) {
	'use strict';

	/**
	 * Lage des Tooltips: über dem Punkt, oben am Rand darunter; am linken bzw. rechten Rand bündig nach innen statt
	 * mittig (sonst ragt er aus der Box). x/y in Prozent der Zeichenfläche.
	 */
	function placement(x, y) {
		return { left: x, align: x < 25 ? 'start' : (x > 75 ? 'end' : 'center'), below: y < 30 };
	}

	/** Zeilen des Tooltips aus den data-Attributen eines Punkts und den Achsennamen der Box. */
	function rows(point, xLabel, yLabel) {
		var out = [];
		if (point.price) { out.push([xLabel, point.price]); }
		if (point.value) { out.push([yLabel, point.value]); }
		return out;
	}

	function attr(el, name) {
		return el.getAttribute(name) || '';
	}

	function chartOf(el) {
		return el && el.closest ? el.closest('[data-acp-sc]') : null;
	}

	function pointOf(el) {
		return el && el.closest ? el.closest('.acp-sc__pt') : null;
	}

	/** Browser-Tooltips (<title>) entfernen, sobald unser Tooltip übernimmt – sonst erscheinen zwei. */
	function ready(chart) {
		if (chart.getAttribute('data-acp-ready')) { return; }
		chart.setAttribute('data-acp-ready', '1');
		Array.prototype.forEach.call(chart.querySelectorAll('.acp-sc__pt > title'), function (t) { t.parentNode.removeChild(t); });
	}

	var active = null;

	function hide() {
		if (!active) { return; }
		active.pt.classList.remove('is-active');
		active.pt.removeAttribute('data-acp-tapped');
		if (active.tip) { active.tip.hidden = true; }
		active = null;
	}

	function show(pt) {
		var chart = chartOf(pt);
		var plot = pt.closest('.acp-sc__plot');
		var dot = pt.querySelector('.acp-sc__dot');
		if (!chart || !plot || !dot) { return; }
		ready(chart);
		if (active && active.pt === pt) { return; }
		hide();
		var tip = plot.querySelector('.acp-sc__tip');
		if (!tip) {
			tip = d.createElement('div');
			tip.className = 'acp-sc__tip';
			tip.setAttribute('aria-hidden', 'true');
			plot.appendChild(tip);
		}
		while (tip.firstChild) { tip.removeChild(tip.firstChild); }
		var title = d.createElement('div');
		title.className = 'acp-sc__tip-title';
		title.textContent = attr(pt, 'data-acp-sc-title');
		tip.appendChild(title);
		rows({ price: attr(pt, 'data-acp-sc-price'), value: attr(pt, 'data-acp-sc-value') }, attr(chart, 'data-acp-sc-x'), attr(chart, 'data-acp-sc-y')).forEach(function (r) {
			var row = d.createElement('div');
			row.className = 'acp-sc__tip-row';
			var name = d.createElement('span');
			name.textContent = r[0];
			var value = d.createElement('strong');
			value.textContent = r[1];
			row.appendChild(name);
			row.appendChild(value);
			tip.appendChild(row);
		});
		var shop = attr(pt, 'data-acp-sc-shop');
		if (shop) {
			var s = d.createElement('div');
			s.className = 'acp-sc__tip-shop';
			s.textContent = shop;
			tip.appendChild(s);
		}
		var pos = placement(parseFloat(attr(dot, 'cx')) || 0, parseFloat(attr(dot, 'cy')) || 0);
		tip.style.left = pos.left + '%';
		tip.style.top = (parseFloat(attr(dot, 'cy')) || 0) + '%';
		tip.classList.toggle('is-below', pos.below);
		tip.classList.toggle('is-start', pos.align === 'start');
		tip.classList.toggle('is-end', pos.align === 'end');
		tip.hidden = false;
		pt.classList.add('is-active');
		active = { pt: pt, tip: tip };
	}

	var touch = false;

	d.addEventListener('pointerover', function (e) {
		var pt = pointOf(e.target);
		if (pt && chartOf(pt)) { show(pt); }
	});
	d.addEventListener('pointerout', function (e) {
		var pt = pointOf(e.target);
		// Touch meldet pointerout schon nach dem Loslassen – dort bleibt der Tooltip bis zum nächsten Tipp
		if (e.pointerType === 'touch') { return; }
		if (pt && active && active.pt === pt && !pt.contains(e.relatedTarget) && d.activeElement !== pt) { hide(); }
	});
	d.addEventListener('focusin', function (e) {
		var pt = pointOf(e.target);
		if (pt && chartOf(pt)) { show(pt); } else { hide(); }
	});
	d.addEventListener('focusout', function (e) {
		if (active && active.pt === e.target && !active.pt.contains(e.relatedTarget)) { hide(); }
	});
	d.addEventListener('keydown', function (e) {
		if (e.key === 'Escape') { hide(); }
	});
	d.addEventListener('pointerdown', function (e) {
		touch = e.pointerType === 'touch';
		if (!pointOf(e.target)) { hide(); }
	}, true);
	// Touch: erster Tipp nur Tooltip. Auf window in der Capture-Phase, damit Klickzählung (track.js, box-stats.js)
	// den ersten Tipp nicht als Klick zählt.
	w.addEventListener('click', function (e) {
		var pt = pointOf(e.target);
		if (!touch || !pt || !chartOf(pt) || pt.getAttribute('data-acp-tapped')) { return; }
		e.preventDefault();
		e.stopPropagation();
		show(pt);
		pt.setAttribute('data-acp-tapped', '1');
	}, true);

	w.affilinodeScatter = { placement: placement, rows: rows };
})(window, document);
