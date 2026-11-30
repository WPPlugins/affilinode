/* affilinode – Ajax/Hybrid-Nachladen. Ein Request je Seite; bei Fehler bleibt Platzhalter bzw. Server-HTML. */
(function (w, d) {
	'use strict';
	// acpLoader: Name bis 0.29 – Seiten-Caches liefern die alte Konfiguration noch eine Weile aus.
	var c = w.affilinodeLoader || w.acpLoader || {}, K = 'acpCountry', G = 'acpGeo', queue = {}, timer, io;
	/*
	 * Adresse der Route nur aus der Konfiguration des Servers und nur auf derselben Origin (Audit H1): Das HTML der
	 * Antwort landet in der Seite – es darf nur von der eigenen Route /render kommen.
	 */
	var url = (function (u) {
		if (typeof u !== 'string' || u === '') { return ''; }
		try {
			var x = new URL(u, w.location.href);
			return x.origin === w.location.origin && /\/affilinode\/v1\/render\/?$/.test(x.searchParams.get('rest_route') || x.pathname) ? u : '';
		} catch { return ''; }
	})(c.url);

	function store(k, v) {
		try { if (v === undefined) { return w.sessionStorage.getItem(k) || ''; } w.sessionStorage.setItem(k, v); } catch { /* sessionStorage gesperrt (privater Modus): ohne Merken weiterarbeiten. */ }
		return '';
	}
	function stale(el) {
		// data-acp-max: Höchstalter dieser Box (#125: max_age, mit Amazon höchstens 24 h), sonst die Einstellung
		var t = +el.getAttribute('data-acp-checked'), max = +el.getAttribute('data-acp-max') || c.maxAge;
		return t > 0 && max > 0 && Date.now() / 1e3 - t > max;
	}
	function needed(el) {
		if (el.getAttribute('data-acp-mode') === 'ajax') { return true; }
		var rc = el.getAttribute('data-acp-country'), chosen = store(K), known = store(G);
		if (chosen && chosen !== rc) { return true; }
		if (stale(el)) { return true; }
		return !chosen && !!c.geo && known !== rc;
	}
	function add(el, force) {
		if (el.getAttribute('data-acp-busy') || (!force && !needed(el))) { return; }
		queue[el.id] = el;
		clearTimeout(timer);
		timer = setTimeout(flush, 30);
	}
	function flush() {
		var ids = Object.keys(queue), p = [], blocks = queue;
		queue = {};
		if (!ids.length || !url) { return; }
		ids.forEach(function (id) {
			var el = blocks[id], e = encodeURIComponent(id);
			el.setAttribute('data-acp-busy', '1');
			p.push('b[' + e + ']=' + encodeURIComponent(el.getAttribute('data-acp-block')));
			if (el.getAttribute('data-acp-country')) { p.push('rc[' + e + ']=' + encodeURIComponent(el.getAttribute('data-acp-country'))); }
			if (stale(el)) { p.push('st[' + e + ']=1'); }
		});
		if (store(K)) { p.push('c=' + encodeURIComponent(store(K))); }
		var ctl = w.AbortController ? new AbortController() : null, to = setTimeout(function () { if (ctl) { ctl.abort(); } }, 8000);
		w.fetch(url + (url.indexOf('?') < 0 ? '?' : '&') + p.join('&'), { credentials: 'omit', signal: ctl ? ctl.signal : undefined })
			.then(function (r) {
				if (!r.ok) { throw r; }
				// Nach Weiterleitungen: nur Antworten derselben Origin einsetzen
				if (r.url && new URL(r.url).origin !== w.location.origin) { throw r; }
				return r.json();
			})
			.then(function (res) {
				var done = [];
				if (res.country && !store(K)) { store(G, res.country); }
				ids.forEach(function (id) {
					var el = blocks[id], b = res.blocks && res.blocks[id];
					el.removeAttribute('data-acp-busy');
					if (b && b.html) {
						el.innerHTML = b.html;
						el.hidden = false;
						el.setAttribute('data-acp-mode', 'hybrid');
						el.setAttribute('data-acp-country', b.country || '');
						el.setAttribute('data-acp-checked', b.checked || 0);
						if (b.max) { el.setAttribute('data-acp-max', b.max); }
						el.removeAttribute('aria-busy');
						done.push(el);
					} else if (b && b.failed) {
						retry(el);
					} else if (b) {
						// Nichts zu zeigen (z. B. nicht verfügbar mit hide_unavailable, Produkt unbekannt): Ladegerüst
						// bzw. veraltetes Server-HTML entfernen statt es stehen zu lassen.
						el.innerHTML = '';
						el.hidden = true;
						el.removeAttribute('aria-busy');
					}
				});
				switches();
				d.dispatchEvent(new CustomEvent('affiliate-central:rendered', { detail: { blocks: done } }));
			})
			.catch(function () { ids.forEach(function (id) { blocks[id].removeAttribute('data-acp-busy'); }); })
			.then(function () { clearTimeout(to); });
	}
	/*
	 * Scheiterte der Abruf an der API (nicht: Produkt unbekannt), noch zweimal versuchen – nach 15 s und nach
	 * 60 s. Bisher blieb das Ladegerüst nach einem einzigen Fehlschlag für immer stehen. Begrenzt, damit eine
	 * dauerhaft gestörte API nicht von jedem Besucher im Takt angefragt wird.
	 */
	var RETRY = [15000, 60000];
	function retry(el) {
		var tries = +(el.getAttribute('data-acp-tries') || 0);
		if (tries >= RETRY.length) { return; }
		el.setAttribute('data-acp-tries', String(tries + 1));
		setTimeout(function () { add(el, true); }, RETRY[tries]);
	}
	function switches() {
		d.querySelectorAll('[data-acp-switch]').forEach(function (s) {
			var sel = s.querySelector('select');
			s.hidden = false;
			if (!sel || sel.getAttribute('data-acp-ready')) { return; }
			sel.setAttribute('data-acp-ready', '1');
			sel.addEventListener('change', function () {
				store(K, sel.value);
				d.querySelectorAll('[data-acp-block]').forEach(function (el) { add(el, true); });
			});
		});
	}
	function init() {
		var els = d.querySelectorAll('[data-acp-block]:not([data-acp-seen])');
		if (!els.length) { return; }
		if (!io && w.IntersectionObserver) {
			io = new IntersectionObserver(function (list) {
				list.forEach(function (en) { if (en.isIntersecting) { io.unobserve(en.target); add(en.target); } });
			}, { rootMargin: (c.margin || 0) + 'px 0px' });
		}
		els.forEach(function (el) {
			el.setAttribute('data-acp-seen', '1');
			if (io) { io.observe(el); } else { add(el); }
		});
		switches();
	}
	// Robust bei „JS verzögern“: sofort, bei DOMContentLoaded und bei load.
	init();
	d.addEventListener('DOMContentLoaded', init);
	w.addEventListener('load', init);
})(window, document);
