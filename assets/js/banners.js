/*
 * affilinode – Bannerbox (#170, Banners.php, templates/banner.php).
 *
 * Auslieferung „network“: Bis zur Einwilligung steht ein Platzhalter mit Hinweis und Textlink da (ohne JavaScript bleibt
 * es dabei). Dieses Skript zeigt den Knopf „Banner laden“ und setzt das Original des Netzwerks erst ein nach einem Klick
 * darauf, sofort mit data-acp-banner-consent="direct" (das Consent-Tool der Seite regelt das), mit
 * window.affilinodeConsent === true oder beim Ereignis „affilinode:consent“ auf document. Zusätzlich (nur lesend) die
 * Einwilligung für Marketing aus WP Consent API, Complianz, Borlabs Cookie und Cookiebot (consent()). Bild: Link mit den Attributen
 * des Textlinks (Tracking, Klickstatistik) um das Original-Bild. Original-Code: nur in einem iframe mit sandbox (srcdoc),
 * nie direkt ins DOM. Gewählt wird die breiteste Variante, die in den Platz passt (sonst die schmalste).
 *
 * Awin-Links (awin1.com) bekommen beim Klick cons=1/0 nach window.affilinodeConsent, wenn die Seite das setzt und der
 * Link noch keinen Wert trägt.
 *
 * Statistik je Banner (nur mit Box-Statistik, window.affilinodeBanners.stats): sichtbare Banner (einmal je Banner und
 * Seite, sobald zur Hälfte im Bild) und Klicks, gesammelt per sendBeacon an die WordPress-Route /banner-stats – keine
 * Kennung des Besuchers, nichts wird auf dem Gerät gespeichert.
 */
(function (w, d) {
	'use strict';
	var c = w.affilinodeBanners || {}, sums = {}, seen = {}, io = null;
	var SANDBOX = 'allow-popups allow-popups-to-escape-sandbox allow-scripts';

	/*
	 * Einwilligung der Seite (nur lesen): true = erteilt, false = nicht erteilt, null = unbekannt (kein Werkzeug).
	 * Reihenfolge: eigener Wert window.affilinodeConsent (boolean), dann WP Consent API (wp_has_consent), Complianz
	 * (cmplz_has_consent), Borlabs Cookie (BorlabsCookie.Consents), Cookiebot (Cookiebot.consent). Kategorie: Marketing.
	 * Ein Werkzeug, das Fehler wirft oder nichts Eindeutiges liefert, zählt als nicht vorhanden.
	 */
	function consent() {
		if (typeof w.affilinodeConsent === 'boolean') { return w.affilinodeConsent; }
		var probes = [
			function () { return typeof w.wp_has_consent === 'function' ? w.wp_has_consent('marketing') : null; },
			function () { return typeof w.cmplz_has_consent === 'function' ? w.cmplz_has_consent('marketing') : null; },
			function () {
				var b = w.BorlabsCookie && w.BorlabsCookie.Consents;
				return b && typeof b.hasConsentForServiceGroup === 'function' ? b.hasConsentForServiceGroup('marketing') : null;
			},
			function () { return w.Cookiebot && w.Cookiebot.consent ? w.Cookiebot.consent.marketing : null; }
		];
		for (var i = 0; i < probes.length; i++) {
			try {
				var v = probes[i]();
				if (typeof v === 'boolean') { return v; }
			} catch { /* Fremdes Werkzeug kaputt: ignorieren. */ }
		}
		return null;
	}
	/* Alle wartenden Originale laden, sobald die Einwilligung vorliegt. */
	function onConsent() {
		if (consent() !== true) { return; }
		figures().forEach(function (fig) {
			if (fig.hasAttribute('data-acp-banner-variants')) { load(fig); }
		});
	}
	function safe(url) {
		return /^https?:\/\//i.test(url || '') ? url : '';
	}
	/* Awin: Einwilligung der Seite als cons=1/0 (nur wenn bekannt und der Link noch keinen Wert trägt). */
	function withConsent(href, consent) {
		if (typeof consent !== 'boolean' || !/^https?:\/\/(?:www\.)?awin1\.com(?:[:/?#]|$)/i.test(href) || /[?&]cons=/i.test(href)) {
			return href;
		}
		var cut = href.indexOf('#'), hash = cut >= 0 ? href.slice(cut) : '', url = cut >= 0 ? href.slice(0, cut) : href;
		return url + (url.indexOf('?') >= 0 ? '&' : '?') + 'cons=' + (consent ? '1' : '0') + hash;
	}
	/* Varianten absteigend nach Breite (Banners::script_variants): die erste, die passt, sonst die schmalste. */
	function pick(list, room) {
		for (var i = 0; i < list.length; i++) {
			if (!room || list[i].w <= room) { return list[i]; }
		}
		return list[list.length - 1] || null;
	}
	function variants(fig) {
		try {
			var list = JSON.parse(fig.getAttribute('data-acp-banner-variants') || '[]');
			return Array.isArray(list) ? list : [];
		} catch { return []; }
	}

	function count(id, what) {
		if (!c.stats || !id) { return; }
		var s = sums[id] || (sums[id] = { v: 0, c: 0 });
		s[what]++;
	}
	function flush() {
		var rows = [];
		Object.keys(sums).forEach(function (id) {
			var s = sums[id];
			if (s.v || s.c) { rows.push({ id: id, v: s.v, c: s.c }); }
		});
		sums = {};
		if (!rows.length || !c.stats) { return; }
		var body = JSON.stringify({ banners: rows.slice(0, 50) });
		try {
			if (w.navigator.sendBeacon && w.navigator.sendBeacon(c.stats, new w.Blob([body], { type: 'application/json' }))) { return; }
			w.fetch(c.stats, { method: 'POST', body: body, headers: { 'Content-Type': 'application/json' }, keepalive: true, credentials: 'omit' });
		} catch { /* Zählen darf nie stören. */ }
	}
	function view(fig) {
		var id = fig.getAttribute('data-acp-banner');
		if (!seen[id]) { seen[id] = 1; count(id, 'v'); }
	}

	/* Original des Netzwerks einsetzen (Auslieferung network). */
	function load(fig) {
		if (fig.getAttribute('data-acp-banner-state') === 'loaded') { return; }
		var slot = fig.querySelector('[data-acp-banner-slot]');
		var room = fig.getBoundingClientRect ? Math.floor(fig.getBoundingClientRect().width) : 0;
		var v = pick(variants(fig), room);
		if (!slot || !v) { return; }
		var link = fig.querySelector('[data-acp-banner-link]');
		var node;
		if (safe(v.src)) {
			var img = d.createElement('img');
			img.setAttribute('src', v.src);
			img.setAttribute('width', String(v.w));
			img.setAttribute('height', String(v.h));
			img.setAttribute('alt', fig.getAttribute('data-acp-banner-name') || '');
			img.setAttribute('loading', 'lazy');
			img.setAttribute('decoding', 'async');
			var href = safe(v.href) || (link ? safe(link.getAttribute('href')) : '');
			if (link && href) {
				// Attribute des Textlinks (rel, target, Tracking, Klickstatistik), Ziel der gewählten Variante
				node = link.cloneNode(false);
				node.removeAttribute('data-acp-banner-link');
				node.setAttribute('class', 'acp-banner__link');
				node.setAttribute('href', href);
				node.appendChild(img);
			} else {
				node = img;
			}
		} else if (v.code) {
			node = d.createElement('iframe');
			node.setAttribute('sandbox', SANDBOX);
			node.setAttribute('class', 'acp-banner__frame');
			node.setAttribute('title', fig.getAttribute('data-acp-banner-name') || '');
			node.setAttribute('loading', 'lazy');
			node.setAttribute('width', String(v.w));
			node.setAttribute('height', String(v.h));
			node.srcdoc = '<!doctype html><meta charset="utf-8"><base target="_blank"><style>html,body{margin:0;overflow:hidden}</style>' + v.code;
		} else {
			return;
		}
		fig.setAttribute('data-acp-banner-state', 'loaded');
		slot.textContent = '';
		slot.style.width = v.w + 'px';
		slot.style.aspectRatio = '';
		slot.classList.add('is-loaded');
		slot.appendChild(node);
	}

	function prepare(fig) {
		if (fig.getAttribute('data-acp-banner-state')) { return; }
		fig.setAttribute('data-acp-banner-state', 'ready');
		if (io) { io.observe(fig); } else { view(fig); }
		if (!fig.hasAttribute('data-acp-banner-variants')) { return; }
		var button = fig.querySelector('[data-acp-banner-load]');
		if (button) {
			button.hidden = false;
			button.addEventListener('click', function () { load(fig); });
		}
		if (fig.getAttribute('data-acp-banner-consent') === 'direct' || consent() === true) { load(fig); }
	}
	function figures() {
		return Array.prototype.filter.call(d.querySelectorAll('[data-acp-banner]'), function (n) {
			return n.tagName === 'FIGURE';
		});
	}
	function start() { figures().forEach(prepare); }

	if (w.IntersectionObserver) {
		io = new w.IntersectionObserver(function (entries) {
			entries.forEach(function (en) {
				if (en.isIntersecting) { io.unobserve(en.target); view(en.target); }
			});
		}, { threshold: 0.5 });
	}
	function onClick(ev) {
		if (ev.type === 'auxclick' && ev.button !== 1) { return; }
		var a = ev.target && ev.target.closest ? ev.target.closest('a[data-acp-banner]') : null;
		if (!a) { return; }
		var href = a.getAttribute('href') || '', next = withConsent(href, consent());
		if (next !== href) { a.setAttribute('href', next); }
		count(a.getAttribute('data-acp-banner'), 'c');
		flush();
	}
	d.addEventListener('click', onClick, true);
	d.addEventListener('auxclick', onClick, true);
	// Consent-Tool der Seite: nach der Einwilligung alle wartenden Originale laden
	d.addEventListener('affilinode:consent', function () {
		if (w.affilinodeConsent === false) { return; }
		figures().forEach(function (fig) {
			if (fig.hasAttribute('data-acp-banner-variants')) { load(fig); }
		});
	});
	// Bekannte Einwilligungswerkzeuge: bei jeder Änderung erneut lesen (Ereignisse am Dokument und am Fenster, da nicht
	// alle aufsteigen). WP Consent API: wp_listen_for_consent_change, wp_consent_type_defined; Complianz:
	// cmplz_status_change, cmplz_enable_category; Borlabs Cookie: borlabs-cookie-consent-saved; Cookiebot:
	// CookiebotOnAccept, CookiebotOnConsentReady.
	['wp_listen_for_consent_change', 'wp_consent_type_defined', 'cmplz_status_change', 'cmplz_enable_category', 'borlabs-cookie-consent-saved', 'CookiebotOnAccept', 'CookiebotOnConsentReady'].forEach(function (type) {
		d.addEventListener(type, onConsent);
		w.addEventListener(type, onConsent);
	});
	d.addEventListener('visibilitychange', function () { if (d.visibilityState === 'hidden') { flush(); } });
	w.addEventListener('pagehide', flush);
	// Nachgeladene Boxen (loader.js, Ajax/Hybrid)
	d.addEventListener('affiliate-central:rendered', start);
	if (d.readyState === 'loading') {
		d.addEventListener('DOMContentLoaded', start);
	} else {
		start();
	}
})(window, document);
