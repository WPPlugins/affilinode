/**
 * affilinode – gemeinsamer Helfer der Frontend-Skripte für die REST-Routen des Plugins (Audit 24.10.2026, H1).
 *
 * Adresse der Routen nur aus der Konfiguration, die der Server per wp_add_inline_script setzt
 * (window.affilinodeRestConfig = { base, prefix }), nie aus data-Attributen im Beitrag: Ein Mitarbeiter ohne
 * unfiltered_html kann data-Attribute schreiben, aber kein Skript. Zusätzlich muss die Adresse auf derselben Origin wie
 * die Seite liegen und auf …/<prefix>/affilinode/v1 (bzw. ?rest_route=/affilinode/v1) zeigen.
 *
 * HTML vom Server (Vergleichstabelle, Suche, Berater) wird nicht per innerHTML eingesetzt, sondern geparst, von
 * Skripten, eingebetteten Rahmen, Ereignis-Attributen und Skript-Adressen befreit und als Knoten übernommen.
 *
 * Die reinen Helfer stehen als window.affilinodeRest bereit (Selbsttest: node bin/rest-test.mjs).
 */
(function (w, d) {
	'use strict';

	var NS = 'affilinode/v1';
	/** Elemente, die in nachgeladenem HTML nie vorkommen dürfen (die eigenen Templates erzeugen keins davon). */
	var DROP = 'script,iframe,frame,frameset,object,embed,base,meta,link,noscript';
	/** Attribute mit Adresse: nur http(s), relativ, mailto/tel; data: nur als Bild. */
	var URL_ATTRS = ['href', 'src', 'action', 'formaction', 'poster', 'xlink:href', 'srcset'];

	/**
	 * Geprüfte Grundadresse der Routen ('' = unbrauchbar). `raw` aus der Server-Konfiguration, `origin` die Origin der
	 * Seite, `prefix` der REST-Präfix der Site (Standard wp-json).
	 */
	function checkBase(raw, origin, prefix) {
		if (typeof raw !== 'string' || raw === '' || typeof origin !== 'string' || origin === '' || origin === 'null') { return ''; }
		var u;
		try { u = new URL(raw, origin + '/'); } catch { return ''; }
		if (u.origin !== origin || u.username || u.password || u.hash) { return ''; }
		var route = u.searchParams.get('rest_route');
		if (route !== null) {
			// Ohne schöne Permalinks: …/?rest_route=/affilinode/v1 (rest_route als letzter Parameter, damit Pfade passen)
			return /^\/affilinode\/v1\/?$/.test(route) && /rest_route=[^&#]*$/.test(u.search) ? u.href.replace(/\/$/, '') : '';
		}
		var p = typeof prefix === 'string' && /^[A-Za-z0-9._~-]+(?:\/[A-Za-z0-9._~-]+)*$/.test(prefix) ? prefix : 'wp-json';
		if (u.search || !new RegExp('/' + p.replace(/[.]/g, '\\.') + '/' + NS + '/?$').test(u.pathname)) { return ''; }
		return u.origin + u.pathname.replace(/\/+$/, '');
	}

	/** Adresse einer Route: fester Pfad wie '/public/compare' (nur Buchstaben, Ziffern, - und /). */
	function route(base, path) {
		if (!base || typeof path !== 'string' || !/^(\/[a-z0-9-]+)+$/.test(path)) { return ''; }
		return base + path;
	}

	/** Ist die Antwort-Adresse eine Route dieser Grundadresse (nach Weiterleitungen)? */
	function sameRoute(base, url) {
		if (!base || typeof url !== 'string' || url === '') { return !!base; }
		try {
			var b = new URL(base), u = new URL(url);
			return u.origin === b.origin;
		} catch { return false; }
	}

	/** Harmlose Adresse für ein Attribut? (relativ, #, http(s), mailto, tel; data:image nur bei img src) */
	function safeUrl(value, tag, name) {
		// Steuerzeichen und Leerraum entfernen wie der Browser beim Lesen des Schemas („java\nscript:“)
		// eslint-disable-next-line no-control-regex
		var v = String(value || '').replace(/[\u0000- \u007f-\u009f]/g, '').toLowerCase();
		if (v === '' || v.charAt(0) === '#' || v.charAt(0) === '/' || v.charAt(0) === '?' || v.charAt(0) === '.') { return true; }
		var m = /^([a-z][a-z0-9+.-]*):/.exec(v);
		if (!m) { return true; }
		if (m[1] === 'http' || m[1] === 'https' || m[1] === 'mailto' || m[1] === 'tel') { return true; }
		return m[1] === 'data' && tag === 'img' && name === 'src' && /^data:image\/(?:png|gif|jpe?g|webp|avif|svg\+xml)[;,]/.test(v);
	}

	/** srcset: jede Adresse einzeln prüfen. */
	function safeSrcset(value) {
		return String(value || '').split(',').every(function (part) {
			var url = part.trim().split(/\s+/)[0] || '';
			return url === '' || /^(?:https?:\/\/|\/)/i.test(url);
		});
	}

	/** Element (und alle darunter) bereinigen – auf einem geparsten Dokument, nie auf der Seite selbst. */
	function clean(root) {
		Array.prototype.forEach.call(root.querySelectorAll(DROP), function (n) { n.parentNode.removeChild(n); });
		var all = [root].concat(Array.prototype.slice.call(root.querySelectorAll('*')));
		all.forEach(function (el) {
			if (!el.attributes) { return; }
			var tag = String(el.tagName || '').toLowerCase();
			Array.prototype.slice.call(el.attributes).forEach(function (a) {
				var name = String(a.name).toLowerCase();
				var bad = name.indexOf('on') === 0 || name === 'srcdoc' || name === 'formaction';
				if (!bad && name === 'srcset') { bad = !safeSrcset(a.value); }
				else if (!bad && URL_ATTRS.indexOf(name) >= 0) { bad = !safeUrl(a.value, tag, name); }
				if (bad) { el.removeAttribute(a.name); }
			});
			// Kaufbereiche der Varianten (<template data-acp-buy>) setzt variants.js später ein: Inhalt ebenso bereinigen
			if (tag === 'template' && el.content) { clean(el.content); }
		});
		return root;
	}

	/** HTML-Text vom Server als bereinigtes Dokument (DOMParser führt nichts aus und lädt nichts). */
	function parse(html) {
		var doc = new w.DOMParser().parseFromString(String(html || ''), 'text/html');
		clean(doc.body);
		return doc;
	}

	/** HTML-Text als bereinigtes Fragment für die Seite. */
	function fragment(html) {
		var doc = parse(html), frag = d.createDocumentFragment();
		while (doc.body.firstChild) { frag.appendChild(d.importNode(doc.body.firstChild, true)); doc.body.removeChild(doc.body.firstChild); }
		return frag;
	}

	var cfg = w.affilinodeRestConfig;
	var origin = w.location ? w.location.origin : '';
	var base = cfg && typeof cfg === 'object' && !(typeof w.Node === 'function' && cfg instanceof w.Node) ? checkBase(cfg.base, origin, cfg.prefix) : '';

	w.affilinodeRest = {
		checkBase: checkBase,
		route: route,
		safeUrl: safeUrl,
		safeSrcset: safeSrcset,
		clean: clean,
		parse: parse,
		fragment: fragment,
		/** Adresse einer Route der Site ('' ohne gültige Server-Konfiguration). */
		url: function (path) { return route(base, path); },
		/** Kam die Antwort von dieser Site? (response.url nach Weiterleitungen) */
		fromSite: function (response) { return !!base && !!response && sameRoute(base, response.url || ''); }
	};
})(window, document);
