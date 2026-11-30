/*
 * affilinode – „Preis aktualisiert vor 2 Std.“ (#125). Der Server schreibt Datum und Uhrzeit der letzten Preisprüfung
 * in <time datetime="…">; dieses Skript rechnet im Browser daraus das Alter. So stimmt die Angabe auch, wenn die Seite
 * aus einem Seiten-Cache kommt. data-acp-age = Text mit %s für das Alter, data-acp-max = Höchstalter in Sekunden: Ist
 * der Preis älter, blendet das Skript ihn aus (der nächste Aufruf ohne Cache bzw. der Nachlader zeigt den Button
 * „Aktuellen Preis ansehen“). Ohne JavaScript und auf AMP-Seiten bleiben Datum und Uhrzeit stehen.
 */
(function (w, d) {
	'use strict';
	var fmt = null;
	function relative(seconds) {
		var lang = (d.documentElement.getAttribute('lang') || w.navigator.language || 'en').replace('_', '-');
		if (!fmt) {
			try { fmt = new w.Intl.RelativeTimeFormat(lang, { numeric: 'auto', style: 'short' }); } catch { fmt = false; }
		}
		if (!fmt) { return ''; }
		var min = Math.max(1, Math.round(seconds / 60));
		if (min < 60) { return fmt.format(-min, 'minute'); }
		var h = Math.round(min / 60);
		if (h < 48) { return fmt.format(-h, 'hour'); }
		return fmt.format(-Math.round(h / 24), 'day');
	}
	function update() {
		var now = Date.now();
		d.querySelectorAll('time[data-acp-age],time[data-acp-max]').forEach(function (t) {
			var at = Date.parse(t.getAttribute('datetime') || '');
			if (isNaN(at)) { return; }
			var age = Math.max(0, (now - at) / 1e3), max = +t.getAttribute('data-acp-max');
			if (max > 0 && age > max) {
				var price = t.closest('[data-acp-price]') || t.parentNode;
				// style statt hidden: .acp-prices hat display:flex, das das hidden-Attribut überstimmen würde
				if (price) { price.style.display = 'none'; }
				return;
			}
			var tpl = t.getAttribute('data-acp-age'), text = tpl ? relative(age) : '';
			if (text) { t.textContent = tpl.replace('%s', text); }
		});
	}
	update();
	d.addEventListener('DOMContentLoaded', update);
	w.addEventListener('load', update);
	// Vom Nachlader eingesetzte Boxen (loader.js) und Seiten, die lange offen bleiben
	d.addEventListener('affiliate-central:rendered', update);
	w.setInterval(update, 60000);
})(window, document);
