/*
 * affilinode – Tarifrechner als eigene Box (Calculators.php, templates/calculator.php).
 *
 * Beim Klick auf „Tarife vergleichen“ prüft das Skript die Eingaben und setzt sie in den Ergebnis-Link des
 * Anbieters ein ([plz], [verbrauch]). Es lädt nichts nach und überträgt nichts – der Link öffnet sich wie jeder
 * andere Partner-Link in einem neuen Tab.
 *
 * Nur http(s)-Adressen: data-acp-calc kann auch aus dem Beitragstext stammen (Mitarbeiter schreiben data-Attribute,
 * an kses vorbei) – ein javascript:-Link liefe sonst beim Klick im Kontext der Seite. Platzhalternamen nur aus
 * Buchstaben, Ziffern, - und _.
 */
(function (w, d) {
	'use strict';

	/** Ergebnis-Link mit den Eingaben; '' wenn die Vorlage keine http(s)-Adresse ist. */
	function build(template, fields) {
		var url = typeof template === 'string' ? template.trim() : '';
		if (!/^https?:\/\/[^\s"'<>]+$/i.test(url)) { return ''; }
		fields.forEach(function (f) {
			if (/^[A-Za-z0-9_-]{1,40}$/.test(f[0])) { url = url.split('[' + f[0] + ']').join(encodeURIComponent(String(f[1]).trim())); }
		});
		return /^https?:\/\//i.test(url) ? url : '';
	}
	w.affilinodeCalculator = { build: build };

	d.addEventListener('click', function (ev) {
		var btn = ev.target && ev.target.closest ? ev.target.closest('.acp-calc__go') : null;
		if (!btn) { return; }
		var box = btn.closest('[data-acp-calc]');
		if (!box) { return; }
		var fields = [];
		var inputs = box.querySelectorAll('[data-acp-field]');
		for (var i = 0; i < inputs.length; i++) {
			var input = inputs[i];
			if (!input.checkValidity()) {
				ev.preventDefault();
				input.reportValidity();
				input.focus();
				return;
			}
			fields.push([input.getAttribute('data-acp-field') || '', input.value]);
		}
		var url = build(box.getAttribute('data-acp-calc'), fields);
		if (!url) {
			ev.preventDefault();
			return;
		}
		btn.setAttribute('href', url);
	});
})(window, document);
