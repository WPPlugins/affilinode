/*
 * affilinode – Folgekosten (#112, Energy.php, templates/energy.php).
 *
 * Zeigt das Formular „Annahmen ändern“ (ohne JavaScript bleibt es verborgen, die Box steht mit den
 * Standardannahmen da) und rechnet bei jeder Eingabe mit denselben Formeln wie Energy::costs() nach:
 * annual = kWh/Jahr, cycles = kWh je 100 Zyklen / 100 × Zyklen pro Woche × 52 (Wasser l × Zyklen × 52 / 1000 m³),
 * hours = W × Stunden pro Tag × 365 / 1000. Zahlen im Format von Energy::number()/money(). Lädt und sendet nichts.
 */
(function (w, d) {
	'use strict';

	var WEEKS = 52;
	var DAYS = 365;

	function number(value, decimals, lang) {
		var fixed = Math.abs(value).toFixed(decimals).split('.');
		var en = lang === 'en';
		var whole = fixed[0].replace(/\B(?=(\d{3})+(?!\d))/g, en ? ',' : '.');
		return (value < 0 && Number(fixed.join('.')) !== 0 ? '-' : '') + whole + (fixed[1] ? (en ? '.' : ',') + fixed[1] : '');
	}

	function money(value, lang, decimals) {
		var n = number(value, decimals === undefined ? 2 : decimals, lang);
		return lang === 'en' ? '€' + n : n + ' €';
	}

	function short(value, lang) {
		var decimals = Math.abs(value - Math.round(value)) < 0.005 ? 0 : (Math.abs(value * 10 - Math.round(value * 10)) < 0.05 ? 1 : 2);
		return number(value, decimals, lang);
	}

	function format(template, years, amount, other) {
		return String(template).replace('%1$d', String(years)).replace('%2$s', amount).replace('%3$s', other).replace('%d', String(years));
	}

	function costs(cfg, col, a) {
		var kwh = cfg.kind === 'annual' ? col.energy : (cfg.kind === 'cycles' ? col.energy / 100 * a.cycles * WEEKS : col.energy * a.hours * DAYS / 1000);
		var m3 = cfg.kind === 'cycles' && col.water !== null && col.water !== undefined ? col.water * a.cycles * WEEKS / 1000 : null;
		var power = kwh * a.price / 100;
		var water = m3 === null ? null : m3 * a.water;
		var year = power + (water || 0);
		return { kwh: kwh, m3: m3, power: power, water: water, year: year, total: year * a.years };
	}

	function set(root, name, text) {
		var el = root.querySelector('[data-acp-out="' + name + '"]');
		if (el && el.textContent !== text) { el.textContent = text; }
	}

	function update(box, cfg, a) {
		var lang = cfg.lang;
		var plural = a.years === 1 ? 0 : 1;
		var results = [];
		cfg.cols.forEach(function (col, i) {
			var c = costs(cfg, col, a);
			results.push(c);
			var root = box.querySelector('[data-acp-col="' + i + '"]');
			if (!root) { return; }
			set(root, 'kwh', number(c.kwh, c.kwh < 10 ? 1 : 0, lang) + ' kWh');
			set(root, 'power', money(c.power, lang));
			if (c.m3 !== null) {
				set(root, 'm3', number(c.m3, 1, lang) + ' m³');
				set(root, 'water', money(c.water, lang));
			}
			set(root, 'year', money(c.year, lang));
			set(root, 'total', money(c.total, lang));
			set(root, 'in-years', format(cfg.texts.inYears[plural], a.years));
		});
		if (results.length > 1) {
			var diff = results[0].total - results[1].total;
			var amount = Math.round(Math.abs(diff));
			var which = amount < 1 ? 'same' : (diff < 0 ? 'less' : 'more');
			set(box, 'verdict', format(cfg.texts[which][plural], a.years, money(amount, lang, 0), cfg.titles[1]));
		}
		set(box, 'a-cycles', short(a.cycles, lang));
		set(box, 'a-hours', short(a.hours, lang));
		set(box, 'a-price', short(a.price, lang));
		set(box, 'a-water', number(a.water, 2, lang));
		set(box, 'a-years', format(cfg.texts.years[plural], a.years));
	}

	function init(box) {
		var cfg;
		try { cfg = JSON.parse(box.getAttribute('data-acp-energy') || ''); } catch { return; }
		var form = box.querySelector('.acp-energy__form');
		if (!cfg || !cfg.cols || !form) { return; }
		var a = {};
		Object.keys(cfg.assume || {}).forEach(function (key) { a[key] = Number(cfg.assume[key]) || 0; });
		form.hidden = false;
		form.addEventListener('submit', function (ev) { ev.preventDefault(); });
		form.addEventListener('input', function (ev) {
			var input = ev.target;
			if (!input || !input.name || !(input.name in a)) { return; }
			var value = Number(String(input.value).replace(',', '.'));
			// Ungültiges (leer, außerhalb der Grenzen) lässt den letzten gültigen Stand stehen
			if (input.value === '' || !isFinite(value) || value < Number(input.min) || value > Number(input.max)) { return; }
			a[input.name] = input.name === 'years' ? Math.round(value) : value;
			update(box, cfg, a);
		});
	}

	// Reine Helfer für den Selbsttest (bin/energy-test.mjs)
	w.affilinodeEnergy = { number: number, money: money, short: short, costs: costs, format: format };

	function start() {
		var boxes = d.querySelectorAll('[data-acp-energy]');
		for (var i = 0; i < boxes.length; i++) { init(boxes[i]); }
	}

	if (d.readyState === 'loading') {
		d.addEventListener('DOMContentLoaded', start);
	} else {
		start();
	}
})(window, document);
