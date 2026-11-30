/*
 * affilinode – Gutschein-Box (#115, Coupons.php, templates/coupons.php).
 *
 * Ohne JavaScript steht der Code sichtbar neben dem Link „Zum Shop“. Dieses Skript verdeckt ihn hinter dem Knopf
 * „Code anzeigen“ (mit den ersten Zeichen); ein Klick deckt ihn auf, kopiert ihn in die Zwischenablage und meldet das
 * über eine Live-Region. Darf das Netzwerk es (data-acp-opens), öffnet derselbe Klick den Link „Zum Shop“ – als echter
 * Klick auf den Link, damit Tracking (track.js) und Klickstatistik (box-stats.js) ihn zählen und er im neuen Tab
 * aufgeht. Weitere Klicks kopieren nur. Lädt nichts und speichert nichts; gesendet wird nur bei eigenen
 * Rabattcodes (#175) einmal je Karte die ID des Codes („Code kopiert“).
 */
(function (w, d) {
	'use strict';

	function copy(text) {
		try {
			if (w.navigator.clipboard && w.isSecureContext) {
				return w.navigator.clipboard.writeText(text).then(function () { return true; }, function () { return fallback(text); });
			}
		} catch { /* unten der Rückfall */ }
		return Promise.resolve(fallback(text));
	}

	/* Rückfall ohne Clipboard-API (http, ältere Browser): Auswahl im unsichtbaren Feld kopieren. */
	function fallback(text) {
		var area = d.createElement('textarea');
		area.value = text;
		area.setAttribute('readonly', '');
		area.style.position = 'fixed';
		area.style.opacity = '0';
		d.body.appendChild(area);
		area.select();
		var ok;
		try { ok = d.execCommand('copy'); } catch { ok = false; }
		d.body.removeChild(area);
		return ok;
	}

	/*
	 * Eigener Rabattcode (#175, data-acp-creator): „Code kopiert“ an die Site melden (REST-Route, reicht es an
	 * affilinode weiter). Nur die ID des Codes, keine Kennung des Besuchers; Fehler stören nie. Ziel nur aus der
	 * Konfiguration des Servers (rest.js), nie aus data-acp-copied-url (das Attribut bleibt nur als Merkmal).
	 */
	function report(card) {
		var id = card.getAttribute('data-acp-creator');
		var url = card.hasAttribute('data-acp-copied-url') && w.affilinodeRest ? w.affilinodeRest.url('/code-copied') : '';
		if (!id || !/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i.test(id) || !url) { return; }
		var body = JSON.stringify({ id: id });
		try {
			if (w.navigator.sendBeacon && w.navigator.sendBeacon(url, new Blob([body], { type: 'application/json' }))) { return; }
			w.fetch(url, { method: 'POST', body: body, headers: { 'Content-Type': 'application/json' }, keepalive: true, credentials: 'omit' });
		} catch { /* Zählen darf nie stören */ }
	}

	function init(box) {
		if (box.classList.contains('is-js')) { return; }
		box.classList.add('is-js');
		box.querySelectorAll('[data-acp-coupon]').forEach(function (card) {
			var button = card.querySelector('[data-acp-reveal]');
			var wrap = card.querySelector('[data-acp-code-wrap]');
			if (!button || !wrap) { return; }
			wrap.hidden = true;
			button.hidden = false;
		});
	}

	function start(root) {
		(root || d).querySelectorAll('[data-acp-coupons]').forEach(init);
	}

	d.addEventListener('click', function (ev) {
		var button = ev.target && ev.target.closest ? ev.target.closest('[data-acp-reveal]') : null;
		if (!button) { return; }
		var card = button.closest('[data-acp-coupon]');
		var code = card && card.querySelector('[data-acp-code]');
		if (!card || !code) { return; }
		var first = !card.classList.contains('is-revealed');
		var wrap = card.querySelector('[data-acp-code-wrap]');
		var status = card.querySelector('[data-acp-coupon-status]');
		var label = button.querySelector('.acp-coupon__reveal-text');
		card.classList.add('is-revealed');
		if (wrap) { wrap.hidden = false; }
		// Erst den Link öffnen (zählt als Klick des Besuchers), dann kopieren
		if (first && card.hasAttribute('data-acp-opens')) {
			var link = card.querySelector('[data-acp-coupon-link]');
			if (link) { link.click(); }
		}
		copy(code.textContent.trim()).then(function (ok) {
			if (status) { status.textContent = ok ? button.getAttribute('data-acp-copied') || '' : ''; }
			if (ok && first) { report(card); }
			if (label) { label.textContent = button.getAttribute('data-acp-copy') || label.textContent; }
		});
	});

	if (d.readyState === 'loading') {
		d.addEventListener('DOMContentLoaded', function () { start(); });
	} else {
		start();
	}
	// Nachgeladene Boxen (loader.js, Ajax/Hybrid)
	d.addEventListener('affiliate-central:rendered', function () { start(); });
})(window, document);
