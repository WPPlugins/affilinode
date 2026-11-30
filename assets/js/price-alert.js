/**
 * affilinode – Preisalarm [affilinode_price_alert]: Adresse und Wunschpreis an die REST-Route des Plugins schicken;
 * „Wieder verfügbar“ [affilinode_stock_alert] (#129): nur die Adresse an /stock-alert.
 * Die Adresse bleibt auf dieser Website; an die zentrale API geht sie nie.
 *
 * Ziel des Formulars fest aus der Konfiguration des Servers (rest.js) und nur eine der beiden Routen – nie eine Adresse
 * aus data-acp-alert im Beitrag, sonst ließen sich Besucher-Adressen an Fremde schicken. Aus dem Attribut kommen nur
 * Produkt, Beitrag, Sprache, Land und Texte (config()). Ohne Cookies (credentials: 'omit'), daher auch ohne Nonce.
 *
 * Die reinen Helfer stehen als window.affilinodeAlert bereit (Selbsttest: node bin/rest-test.mjs).
 */
(function (w, d) {
	'use strict';

	var R = w.affilinodeRest;
	/** Erlaubte Routen: Preisalarm und „Wieder verfügbar“. */
	var ROUTES = ['/price-alert', '/stock-alert'];

	/** Neutrale Werte aus data-acp-alert, alle geprüft. */
	function config(raw) {
		var cfg = raw && typeof raw === 'object' ? raw : {};
		var t = cfg.texts && typeof cfg.texts === 'object' ? cfg.texts : {};
		var texts = {};
		['sending', 'done', 'incomplete', 'error'].forEach(function (k) { texts[k] = typeof t[k] === 'string' ? t[k].slice(0, 300) : ''; });
		var post = parseInt(cfg.post, 10);
		return {
			id: typeof cfg.id === 'string' && /^[A-Za-z0-9_.:/-]{1,120}$/.test(cfg.id) ? cfg.id : '',
			post: post > 0 ? post : 0,
			locale: typeof cfg.locale === 'string' && /^[A-Za-z]{2,3}(?:[-_][A-Za-z0-9]{2,8})*$/.test(cfg.locale) ? cfg.locale : '',
			country: typeof cfg.country === 'string' && /^[A-Z]{2}$/.test(cfg.country) ? cfg.country : '',
			endpoint: ROUTES.indexOf(cfg.endpoint) >= 0 ? cfg.endpoint : ROUTES[0],
			texts: texts
		};
	}

	w.affilinodeAlert = { config: config };

	function init(root) {
		if (!R || root.getAttribute('data-acp-ready')) { return; }
		var raw;
		try { raw = JSON.parse(root.getAttribute('data-acp-alert') || '{}'); } catch { return; }
		var cfg = config(raw);
		var texts = cfg.texts;
		var form = root.querySelector('.acp-alert__form');
		var status = root.querySelector('.acp-alert__status');
		var button = root.querySelector('.acp-alert__submit');
		var url = R.url(cfg.endpoint);
		if (!form || !status || !button || !url || !cfg.id) { return; }
		root.setAttribute('data-acp-ready', '1');

		function say(text, error) {
			status.textContent = text;
			status.classList.toggle('acp-alert__status--error', !!error);
		}

		form.addEventListener('submit', function (event) {
			event.preventDefault();
			var email = (form.querySelector('.acp-alert__email') || {}).value || '';
			// „Wieder verfügbar“ (#129) hat kein Feld für den Wunschpreis
			var price = form.querySelector('.acp-alert__price');
			var target = price ? price.value || '' : '';
			if (!email || (price && !target)) { say(texts.incomplete || '', true); return; }
			button.disabled = true;
			say(texts.sending || '');
			var body = {
				id: cfg.id,
				email: email,
				post_id: cfg.post,
				locale: cfg.locale,
				country: cfg.country
			};
			if (price) { body.target = parseFloat(String(target).replace(',', '.')); }
			fetch(url, {
				method: 'POST',
				headers: { 'content-type': 'application/json' },
				credentials: 'omit',
				body: JSON.stringify(body)
			}).then(function (response) {
				if (!R.fromSite(response)) { throw new Error(texts.error || ''); }
				return response.json().then(function (json) {
					if (!response.ok) { throw new Error((json && typeof json.message === 'string' && json.message) || texts.error || 'Fehler'); }
					return json;
				});
			}).then(function (json) {
				say((json && typeof json.message === 'string' && json.message) || texts.done || '');
				form.reset();
			}).catch(function (err) {
				say(err && err.message ? err.message : (texts.error || ''), true);
			}).finally(function () {
				button.disabled = false;
			});
		});
	}

	function boot() {
		d.querySelectorAll('[data-acp-alert]').forEach(init);
	}

	if (d.readyState === 'loading') {
		d.addEventListener('DOMContentLoaded', boot);
	} else {
		boot();
	}
})(window, document);
