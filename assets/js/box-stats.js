/*
 * affilinode – Klickstatistik je Box-Art und Titel (BoxStats.php).
 *
 * Zählt sichtbare Buttons (einmal je Button, sobald er zur Hälfte im Bild war) und Klicks darauf, getrennt nach
 * Darstellung (data-acp-kind) und Titelvariante (data-acp-title). Gesendet werden nur Summen – keine Kennung,
 * nichts wird auf dem Gerät gespeichert. Die Navigation wird nie verzögert: sendBeacon, sonst fetch mit keepalive.
 */
(function (w, d) {
	'use strict';
	// acpBoxStats: Name bis 0.29 – Seiten-Caches liefern die alte Konfiguration noch eine Weile aus.
	var c = w.affilinodeBoxStats || w.acpBoxStats || {}, sums = {}, seen = {}, n = 0, io = null;
	if (!c.url) { return; }

	function bucket(btn) {
		var key = (btn.getAttribute('data-acp-kind') || 'other') + '|' + (btn.getAttribute('data-acp-title') || 'short');
		return sums[key] || (sums[key] = { v: 0, c: 0 });
	}
	function flush() {
		var rows = [];
		Object.keys(sums).forEach(function (key) {
			var s = sums[key], parts = key.split('|');
			if (s.v || s.c) { rows.push({ k: parts[0], t: parts[1], v: s.v, c: s.c }); }
		});
		sums = {};
		if (!rows.length) { return; }
		var body = JSON.stringify(c.post ? { rows: rows, post: c.post } : { rows: rows });
		try {
			if (w.navigator.sendBeacon && w.navigator.sendBeacon(c.url, new Blob([body], { type: 'application/json' }))) { return; }
			w.fetch(c.url, { method: 'POST', body: body, headers: { 'Content-Type': 'application/json' }, keepalive: true, credentials: 'omit' });
		} catch { /* Zählen darf nie stören. */ }
	}
	/* Ersetzt loader.js eine Box (Land, Preisstand), trägt der neue Button denselben Schlüssel und zählt nicht doppelt. */
	function keyOf(btn) {
		var block = btn.closest('[data-acp-block]');
		if (!block || !block.id) { return 'n' + (++n); }
		return block.id + ':' + Array.prototype.indexOf.call(block.querySelectorAll('a[data-acp-kind]'), btn);
	}
	function count(btn) {
		var key = btn.getAttribute('data-acp-seen-key');
		if (!seen[key]) { seen[key] = 1; bucket(btn).v++; }
	}
	function scan() {
		d.querySelectorAll('a[data-acp-kind]:not([data-acp-seen-key])').forEach(function (btn) {
			btn.setAttribute('data-acp-seen-key', keyOf(btn));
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
		var btn = ev.target && ev.target.closest ? ev.target.closest('a[data-acp-kind]') : null;
		if (!btn) { return; }
		bucket(btn).c++;
		flush();
	}
	d.addEventListener('click', onClick, true);
	d.addEventListener('auxclick', onClick, true);
	d.addEventListener('affiliate-central:rendered', scan);
	d.addEventListener('DOMContentLoaded', scan);
	w.addEventListener('load', scan);
	d.addEventListener('visibilitychange', function () { if (d.visibilityState === 'hidden') { flush(); } });
	w.addEventListener('pagehide', flush);
	w.setInterval(flush, 15000);
	scan();
})(window, document);
