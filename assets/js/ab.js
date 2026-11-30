/*
 * affilinode – A/B-Test der Produktboxen: zählt sichtbare Buttons und Klicks darauf, je Variante.
 *
 * Die Variante hat das Inline-Skript im <head> schon gewählt (Klasse acp-ab-a / acp-ab-b am <html>).
 * Gesendet werden nur Summen ({t, v, views, clicks}) – keine Kennung, nichts wird auf dem Gerät gespeichert.
 * Die Navigation wird nie verzögert: sendBeacon, sonst fetch mit keepalive.
 */
(function (w, d) {
	'use strict';
	// acpAb: Name bis 0.29 – Seiten-Caches liefern die alte Konfiguration noch eine Weile aus.
	var c = w.affilinodeAb || w.acpAb || {}, root = d.documentElement, variant = '', views = 0, clicks = 0, io = null, seen = {}, n = 0;
	if (root.classList.contains('acp-ab-a')) { variant = 'a'; }
	if (root.classList.contains('acp-ab-b')) { variant = 'b'; }
	if (!variant || !c.url || !c.test) { return; }

	function flush() {
		if (!views && !clicks) { return; }
		var body = JSON.stringify({ t: c.test, v: variant, views: views, clicks: clicks });
		views = 0;
		clicks = 0;
		try {
			if (w.navigator.sendBeacon && w.navigator.sendBeacon(c.url, new Blob([body], { type: 'application/json' }))) { return; }
			w.fetch(c.url, { method: 'POST', body: body, headers: { 'Content-Type': 'application/json' }, keepalive: true, credentials: 'omit' });
		} catch { /* Zählen darf nie stören. */ }
	}
	/*
	 * Jeder Button zählt einmal, sobald er zur Hälfte sichtbar war. Ersetzt loader.js eine Box (Land,
	 * Preisstand), trägt der neue Button denselben Schlüssel (Block + Position) und zählt nicht doppelt.
	 */
	function keyOf(btn) {
		var block = btn.closest('[data-acp-block]');
		if (!block || !block.id) { return 'n' + (++n); }
		return block.id + ':' + Array.prototype.indexOf.call(block.querySelectorAll('a.acp-btn'), btn);
	}
	function count(btn) {
		var key = btn.getAttribute('data-acp-ab');
		if (!seen[key]) { seen[key] = 1; views++; }
	}
	function scan() {
		d.querySelectorAll('a.acp-btn:not([data-acp-ab])').forEach(function (btn) {
			btn.setAttribute('data-acp-ab', keyOf(btn));
			if (io) { io.observe(btn); } else { count(btn); }
		});
	}
	if (w.IntersectionObserver) {
		io = new IntersectionObserver(function (entries) {
			entries.forEach(function (en) {
				if (en.isIntersecting) { io.unobserve(en.target); count(en.target); }
			});
		}, { threshold: 0.5 });
	}
	function onClick(ev) {
		if (ev.type === 'auxclick' && ev.button !== 1) { return; }
		var btn = ev.target && ev.target.closest ? ev.target.closest('a.acp-btn') : null;
		if (!btn) { return; }
		clicks++;
		flush();
	}
	d.addEventListener('click', onClick, true);
	d.addEventListener('auxclick', onClick, true);
	/* Nachgeladene Boxen (loader.js) ebenfalls erfassen. */
	d.addEventListener('affiliate-central:rendered', scan);
	d.addEventListener('DOMContentLoaded', scan);
	w.addEventListener('load', scan);
	d.addEventListener('visibilitychange', function () { if (d.visibilityState === 'hidden') { flush(); } });
	w.addEventListener('pagehide', flush);
	w.setInterval(flush, 15000);
	scan();
})(window, document);
