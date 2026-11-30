/*
 * affilinode – Klicks auf Affiliate-Links an die Analytics-Dienste der Site: Matomo (_paq/_mtm), Google Analytics 4
 * (gtag), Google Tag Manager (dataLayer) und Umami (umami.track) – je nach Einstellung „Klick-Tracking an Analytics“.
 *
 * Lädt keinen Tracker, setzt keine Cookies und sendet selbst nichts: Fehlt der Tracker der Seite (oder ist er wegen
 * fehlender Einwilligung nicht da), bleibt das jeweilige Ziel still. Ein delegierter Listener am Dokument bedient
 * alle Boxen, Textlinks und Felder, auch nachgeladene (Ajax/Hybrid); Mittelklick (auxclick) und Strg-/Cmd-Klick
 * zählen mit. Die Navigation wird nie verzögert oder verhindert (kein preventDefault; GA4 mit transport_type
 * 'beacon', Matomo und Umami kümmern sich selbst um den Versand).
 */
(function (w, d) {
	'use strict';
	// Doppelt eingebunden (Theme, Optimierungs-Plugin): nur ein Listener, sonst zählte jeder Klick zweimal
	if (w.affilinodeTrackOn) { return; }
	w.affilinodeTrackOn = true;
	// acpTrack: Name bis 0.29 – Seiten-Caches liefern die alte Konfiguration noch eine Weile aus.
	var c = w.affilinodeTrack || w.acpTrack || {};
	// Konfiguration bis 0.38 (Seiten-Cache) kennt nur Matomo: dann wie bisher an
	var matomo = c.matomo !== false;
	// GA4: höchstens 100 Zeichen je Parameterwert; Umami erlaubt 500 – die kürzere Grenze gilt für alle
	var MAX = 100;
	var last = null;
	// Ereignisname für Klicks auf Angebote des eigenen Shops (kein Affiliate-Link); der Name ist fest
	var OWN_EVENT = 'own_shop_click';

	function fill(pattern, data) {
		return String(pattern || '').replace(/\{(\w+)\}/g, function (m, key) {
			var v = key === 'list' ? data.listId : data[key];
			return v === null || v === undefined ? '' : String(v);
		}).trim();
	}
	/* Nutzlast: bevorzugt das JSON, sonst die einzelnen Attribute (data-acp-shop, data-acp-product). */
	function payload(link) {
		var raw = link.getAttribute('data-acp-track');
		if (raw) {
			try { return JSON.parse(raw); } catch { /* Ungültiges JSON: unten die Attribute nutzen. */ }
		}
		return { shop: link.getAttribute('data-acp-shop') || '', product: link.getAttribute('data-acp-product') || '', productId: link.getAttribute('data-acp-product') || '' };
	}
	function cut(value) {
		return String(value === null || value === undefined ? '' : value).trim().slice(0, MAX);
	}
	/*
	 * Nur der Hostname des Ziels – nie die ganze Affiliate-URL mit Tracking-Parametern. Läuft der Link über die eigene
	 * Weiterleitung (/go/…), nennt data-acp-dest die Domain des Ziels.
	 */
	function domain(link) {
		var dest = link.getAttribute('data-acp-dest');
		if (dest) { return dest.toLowerCase(); }
		var m = /^https?:\/\/([^/?#:@]+)/i.exec(link.getAttribute('href') || '');
		return m ? m[1].toLowerCase() : '';
	}
	/*
	 * Einheitliche Ereignisdaten für GA4, GTM und Umami (Namen in snake_case wie GA4-Parameter). Leere Werte fallen
	 * weg; value/currency nur mit aktuellem Preis und Einstellung „Ereigniswert: Preis“.
	 */
	function eventData(link, data) {
		var out = {}, post = data.postId || c.post;
		var name = data.product !== data.productId ? data.product : '';
		[['shop', data.shop || data.shopType], ['product', data.productId], ['product_name', name], ['box_kind', data.template]].forEach(function (p) {
			var v = cut(p[1]);
			if (v) { out[p[0]] = v; }
		});
		if (typeof data.position === 'number' && data.position > 0) { out.position = data.position; }
		if (post && Number(post) > 0) { out.post_id = Number(post); }
		var host = domain(link);
		if (host) { out.link_domain = host; }
		if (c.value && typeof data.price === 'number' && isFinite(data.price) && /^[A-Z]{3}$/.test(String(data.currency || ''))) {
			out.value = Math.round(data.price * 100) / 100;
			out.currency = data.currency;
		}
		return out;
	}
	function copy(target, source) {
		Object.keys(source).forEach(function (k) { target[k] = source[k]; });
		return target;
	}
	/* Jedes Ziel für sich: Ein fehlerhafter Tracker hält die anderen nicht auf. */
	function attempt(fn) {
		try { fn(); } catch { /* Tracking darf nie stören. */ }
	}
	function toMatomo(data) {
		var t = c.target || 'paq', paq = t !== 'mtm' && w._paq, mtm = t !== 'paq' && w._mtm;
		// Kein Tracker der Seite (oder noch keine Einwilligung erteilt): nichts senden.
		if (!paq && !mtm) { return; }
		// Eigener Shop: kein Affiliate-Klick, eigene Kategorie own_shop_click
		var own = data.own === true, cat = own ? OWN_EVENT : (c.category || 'Affiliate'), act = fill(c.action || 'Klick {shop}', data), name = fill(c.name || '{product}', data);
		var value = c.value && typeof data.price === 'number' ? data.price : undefined;
		if (paq) {
			attempt(function () { paq.push(value === undefined ? ['trackEvent', cat, act, name] : ['trackEvent', cat, act, name, value]); });
		}
		if (mtm) {
			attempt(function () {
				var ev2 = { event: own ? 'acp_own_shop_click' : 'acp_affiliate_click', acpCategory: cat, acpAction: act, acpName: name, acpValue: value };
				Object.keys(data).forEach(function (k) { ev2['acp' + k.charAt(0).toUpperCase() + k.slice(1)] = data[k]; });
				mtm.push(ev2);
			});
		}
	}
	function send(link) {
		var data = payload(link);
		if (matomo) { attempt(function () { toMatomo(data); }); }
		if (!c.ga4 && !c.gtm && !c.umami) { return; }
		var ev = eventData(link, data), own = data.own === true;
		if (c.ga4 && typeof w.gtag === 'function') {
			attempt(function () { w.gtag('event', own ? OWN_EVENT : c.ga4, copy({ transport_type: 'beacon' }, ev)); });
		}
		if (c.gtm && w.dataLayer && typeof w.dataLayer.push === 'function') {
			attempt(function () {
				// Alle Schlüssel setzen (fehlende als undefined): GTM merkt sich Werte, sonst hinge die Position des vorigen Klicks dran
				w.dataLayer.push(copy({ event: own ? OWN_EVENT : c.gtm, shop: undefined, product: undefined, product_name: undefined, box_kind: undefined, position: undefined, post_id: undefined, link_domain: undefined, value: undefined, currency: undefined }, ev));
			});
		}
		if (c.umami && w.umami && typeof w.umami.track === 'function') {
			attempt(function () { w.umami.track(own ? OWN_EVENT : c.umami, ev); });
		}
	}
	function onClick(ev) {
		// Linksklick (auch mit Strg/Cmd/Umschalt) als click, Mittelklick nur als auxclick – nie beides für denselben Klick
		if (ev.type === 'auxclick' ? ev.button !== 1 : (ev.button || 0) !== 0) { return; }
		var link = ev.target && ev.target.closest ? ev.target.closest('a[data-acp-track], a[data-acp-product]') : null;
		if (!link) { return; }
		// Doppelklick bzw. dasselbe Ereignis zweimal: ein Klick
		var now = Date.now();
		if (ev.acpTracked || (last && last.link === link && now - last.time < 700)) { return; }
		ev.acpTracked = true;
		last = { link: link, time: now };
		try { send(link); } catch { /* Ungültige Daten oder Tracker-Fehler: Tracking darf nie stören. */ }
	}
	d.addEventListener('click', onClick, true);
	d.addEventListener('auxclick', onClick, true);
})(window, document);
