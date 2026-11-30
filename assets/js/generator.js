/**
 * affilinode – Shortcode-Generator (Vanilla JS, kein Build-Schritt).
 *
 * window.affilinodeGenerator.mount(element, { onInsert, postId, locale, view, text })
 * window.affilinodeGenerator.open({ onInsert, postId, locale, view, text })   // als Modal (<dialog>)
 * view = Ansicht zu Beginn (z. B. 'link'), text = Vorgabe für Linktext bzw. eigenen Titel.
 *
 * Spricht nur mit den WordPress-REST-Routen affilinode/v1/{search,lists,preview,titles} (Nonce, edit_posts).
 * „Neu importieren“ (#117) läuft über den gemeinsamen Import-Kern (import-core.js, window.affilinodeImportCore) –
 * dieselben AJAX-Aktionen und dieselbe Auswahl wie die Seite „Produktimport“; ohne Kern (nicht verbunden, keine
 * Rechte) gibt es den Abschnitt nicht.
 */
(function (w, d) {
	'use strict';

	var cfg = w.affilinodeGeneratorConfig || {};
	var __ = w.wp.i18n.__, _n = w.wp.i18n._n, sprintf = w.wp.i18n.sprintf;
	function el(tag, attrs, children) {
		var n = d.createElement(tag);
		Object.keys(attrs || {}).forEach(function (k) {
			var v = attrs[k];
			if (v === null || v === undefined || v === false) { return; }
			if (k === 'text') { n.textContent = v; } else if (k === 'html') { n.innerHTML = v; } else if (k.slice(0, 2) === 'on') { n.addEventListener(k.slice(2), v); } else { n.setAttribute(k, v === true ? '' : v); }
		});
		(children || []).forEach(function (c) { if (c) { n.appendChild(typeof c === 'string' ? d.createTextNode(c) : c); } });
		return n;
	}
	function svg(body) {
		return '<svg viewBox="0 0 64 44" width="64" height="44" aria-hidden="true" focusable="false">' + body + '</svg>';
	}
	var R = 'fill="currentColor"', O = 'fill="none" stroke="currentColor" stroke-width="2"';

	var VIEWS = [
		{ id: 'box', label: __('Product box', 'affilinode'), tag: 'affilinode_product', template: 'box', select: 'one', icon: svg('<rect x="2" y="2" width="60" height="40" rx="5" ' + O + '/><rect x="8" y="8" width="16" height="28" rx="3" ' + R + ' opacity=".35"/><rect x="28" y="9" width="16" height="4" rx="2" ' + R + '/><rect x="28" y="17" width="12" height="3" rx="1.5" ' + R + ' opacity=".5"/><rect x="28" y="23" width="14" height="3" rx="1.5" ' + R + ' opacity=".5"/><rect x="47" y="26" width="10" height="9" rx="2" ' + R + '/>') },
		{ id: 'horizontal', label: __('Horizontal box', 'affilinode'), tag: 'affilinode_product', template: 'horizontal', select: 'one', icon: svg('<rect x="2" y="10" width="60" height="24" rx="5" ' + O + '/><rect x="7" y="15" width="12" height="14" rx="2" ' + R + ' opacity=".35"/><rect x="23" y="16" width="18" height="4" rx="2" ' + R + '/><rect x="23" y="24" width="12" height="3" rx="1.5" ' + R + ' opacity=".5"/><rect x="45" y="18" width="12" height="8" rx="2" ' + R + '/>') },
		{ id: 'compact', label: __('Compact row', 'affilinode'), tag: 'affilinode_product', template: 'compact', select: 'one', icon: svg('<rect x="2" y="14" width="60" height="16" rx="5" ' + O + '/><rect x="6" y="18" width="8" height="8" rx="2" ' + R + ' opacity=".35"/><rect x="18" y="20" width="22" height="4" rx="2" ' + R + '/><rect x="46" y="18" width="12" height="8" rx="2" ' + R + '/>') },
		{ id: 'card', label: __('Product card', 'affilinode'), tag: 'affilinode_product', template: 'card', select: 'one', icon: svg('<rect x="18" y="1" width="28" height="42" rx="4" ' + O + '/><rect x="22" y="5" width="20" height="14" rx="2" ' + R + ' opacity=".35"/><rect x="22" y="23" width="16" height="3" rx="1.5" ' + R + '/><rect x="22" y="33" width="20" height="6" rx="2" ' + R + '/>') },
		{ id: 'products', label: __('Product grid', 'affilinode'), tag: 'affilinode_products', select: 'many', min: 1, max: 24, icon: svg('<rect x="2" y="4" width="18" height="36" rx="3" ' + O + '/><rect x="23" y="4" width="18" height="36" rx="3" ' + O + '/><rect x="44" y="4" width="18" height="36" rx="3" ' + O + '/><rect x="6" y="31" width="10" height="5" rx="1.5" ' + R + '/><rect x="27" y="31" width="10" height="5" rx="1.5" ' + R + '/><rect x="48" y="31" width="10" height="5" rx="1.5" ' + R + '/>') },
		{ id: 'list-grid', label: __('List as grid', 'affilinode'), tag: 'affilinode_list', template: 'grid', select: 'list', icon: svg('<rect x="2" y="2" width="18" height="18" rx="3" ' + O + '/><rect x="23" y="2" width="18" height="18" rx="3" ' + O + '/><rect x="44" y="2" width="18" height="18" rx="3" ' + O + '/><rect x="2" y="24" width="18" height="18" rx="3" ' + O + '/><circle cx="7" cy="7" r="3" ' + R + '/>') },
		{ id: 'list-list', label: __('List, stacked', 'affilinode'), tag: 'affilinode_list', template: 'list', select: 'list', icon: svg('<rect x="2" y="3" width="60" height="11" rx="3" ' + O + '/><rect x="2" y="17" width="60" height="11" rx="3" ' + O + '/><rect x="2" y="31" width="60" height="11" rx="3" ' + O + '/><circle cx="8" cy="8.5" r="2.5" ' + R + '/><circle cx="8" cy="22.5" r="2.5" ' + R + '/><circle cx="8" cy="36.5" r="2.5" ' + R + '/>') },
		// Kategorie-Sicht (gespeicherter Filter der Plattform, z. B. „Zigbee-Steckdosen“) – Produkte kommen von dort
		{ id: 'view', label: __('Category view', 'affilinode'), tag: 'affilinode_list', template: 'grid', select: 'view', icon: svg('<rect x="2" y="2" width="60" height="9" rx="3" ' + O + '/><path d="M7 6.5h14" stroke="currentColor" stroke-width="2"/><rect x="2" y="15" width="18" height="27" rx="3" ' + O + '/><rect x="23" y="15" width="18" height="27" rx="3" ' + O + '/><rect x="44" y="15" width="18" height="27" rx="3" ' + O + '/>') },
		// Deals: gesunkene Preise, optional nur aus gewählten Kategorien
		{ id: 'deals', label: __('Deals', 'affilinode'), tag: 'affilinode_deals', select: 'categories', icon: svg('<rect x="2" y="3" width="60" height="11" rx="3" ' + O + '/><rect x="2" y="17" width="60" height="11" rx="3" ' + O + '/><rect x="2" y="31" width="60" height="11" rx="3" ' + O + '/><rect x="46" y="5.5" width="13" height="6" rx="3" ' + R + '/><rect x="46" y="19.5" width="13" height="6" rx="3" ' + R + '/><rect x="46" y="33.5" width="13" height="6" rx="3" ' + R + '/>') },
		{ id: 'offers', label: __('Price comparison', 'affilinode'), tag: 'affilinode_offers', select: 'one', icon: svg('<rect x="2" y="3" width="60" height="11" rx="3" ' + O + '/><rect x="2" y="17" width="60" height="11" rx="3" ' + O + '/><rect x="2" y="31" width="60" height="11" rx="3" ' + O + '/><rect x="6" y="6.5" width="10" height="4" rx="1" ' + R + '/><rect x="48" y="6" width="10" height="5" rx="1.5" ' + R + '/><rect x="48" y="20" width="10" height="5" rx="1.5" ' + R + ' opacity=".5"/><rect x="48" y="34" width="10" height="5" rx="1.5" ' + R + ' opacity=".5"/>') },
		{ id: 'history', label: __('Price history', 'affilinode'), tag: 'affilinode_price_history', select: 'one', icon: svg('<rect x="2" y="2" width="60" height="40" rx="4" ' + O + '/><path d="M8 30h10v-8h9v4h10v-12h9v6h10" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linejoin="round"/><path d="M8 36h48" stroke="currentColor" stroke-width="1.5" opacity=".5"/><circle cx="32" cy="26" r="2.5" ' + R + '/>') },
		// Alternativen (#108): günstiger, besser ausgestattet, Nachfolger – kleine Karten mit Etikett
		// Auf einen Blick (#110): Kernwerte als Kacheln mit Symbol, Wert und Stufen der Einordnung
		{ id: 'glance', label: __('At a glance', 'affilinode'), tag: 'affilinode_glance', select: 'one', icon: svg('<rect x="2" y="3" width="18" height="17" rx="3" ' + O + '/><rect x="23" y="3" width="18" height="17" rx="3" ' + O + '/><rect x="44" y="3" width="18" height="17" rx="3" ' + O + '/><rect x="2" y="24" width="18" height="17" rx="3" ' + O + '/><rect x="23" y="24" width="18" height="17" rx="3" ' + O + '/><rect x="44" y="24" width="18" height="17" rx="3" ' + O + '/><rect x="5" y="14" width="12" height="2.5" rx="1.2" ' + R + ' opacity=".6"/><rect x="26" y="14" width="9" height="2.5" rx="1.2" ' + R + ' opacity=".6"/><rect x="47" y="14" width="6" height="2.5" rx="1.2" ' + R + ' opacity=".6"/><rect x="5" y="35" width="10" height="2.5" rx="1.2" ' + R + ' opacity=".6"/><rect x="26" y="35" width="12" height="2.5" rx="1.2" ' + R + ' opacity=".6"/><rect x="47" y="35" width="8" height="2.5" rx="1.2" ' + R + ' opacity=".6"/>') },
		// Folgekosten (#112): Strom- und Wasserkosten nach dem EU-Energielabel, optional gegenüber einem zweiten Produkt
		{ id: 'energy', label: __('Running costs', 'affilinode'), tag: 'affilinode_energy', select: 'one', icon: svg('<rect x="2" y="3" width="28" height="38" rx="3" ' + O + '/><rect x="34" y="3" width="28" height="38" rx="3" ' + O + '/><path d="M15 9l-4 8h5l-3 7" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/><path d="M47 9l-4 8h5l-3 7" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/><rect x="6" y="30" width="20" height="6" rx="2" ' + R + '/><rect x="38" y="30" width="14" height="6" rx="2" ' + R + ' opacity=".5"/>') },
		{ id: 'alternatives', label: __('Alternatives', 'affilinode'), tag: 'affilinode_alternatives', select: 'one', icon: svg('<rect x="2" y="4" width="18" height="36" rx="3" ' + O + '/><rect x="5" y="7" width="10" height="4" rx="2" ' + R + ' opacity=".5"/><rect x="23" y="4" width="18" height="36" rx="3" ' + O + '/><rect x="26" y="7" width="10" height="4" rx="2" ' + R + ' opacity=".5"/><rect x="44" y="4" width="18" height="36" rx="3" ' + O + '/><rect x="47" y="7" width="10" height="4" rx="2" ' + R + ' opacity=".5"/><path d="M6 30h10M27 30h10M48 30h10" stroke="currentColor" stroke-width="1.5" opacity=".6"/>') },
		{ id: 'spare', label: __('Spare parts', 'affilinode'), tag: 'affilinode_spare_parts', select: 'one', icon: svg('<rect x="2" y="6" width="20" height="32" rx="4" ' + O + '/><path d="M7 14h10M7 19h10M7 24h10" stroke="currentColor" stroke-width="1.5" opacity=".6"/><path d="M24 22h6" stroke="currentColor" stroke-width="1.5" stroke-dasharray="2 2"/><rect x="32" y="4" width="30" height="16" rx="3" ' + O + '/><rect x="36" y="8" width="8" height="8" rx="1.5" ' + R + ' opacity=".35"/><rect x="32" y="24" width="30" height="16" rx="3" ' + O + '/><rect x="36" y="28" width="8" height="8" rx="1.5" ' + R + ' opacity=".35"/>') },
		{ id: 'accessories', label: __('Accessories', 'affilinode'), tag: 'affilinode_accessories', select: 'one', icon: svg('<rect x="2" y="6" width="20" height="32" rx="4" ' + O + '/><path d="M7 14h10M7 19h10" stroke="currentColor" stroke-width="1.5" opacity=".6"/><path d="M24 22h6" stroke="currentColor" stroke-width="1.5"/><path d="M27 19v6" stroke="currentColor" stroke-width="1.5"/><rect x="32" y="4" width="30" height="16" rx="3" ' + O + '/><rect x="36" y="8" width="8" height="8" rx="1.5" ' + R + ' opacity=".35"/><rect x="32" y="24" width="30" height="16" rx="3" ' + O + '/><rect x="36" y="28" width="8" height="8" rx="1.5" ' + R + ' opacity=".35"/>') },
		// Dazu passt auch (Issue #231): andere Geräte, die man zusätzlich kauft (bestätigtes „Passt dazu“)
		{ id: 'complements', label: __('Goes well with', 'affilinode'), tag: 'affilinode_complements', select: 'one', icon: svg('<rect x="2" y="4" width="26" height="36" rx="3" ' + O + '/><rect x="5" y="7" width="12" height="4" rx="2" ' + R + ' opacity=".5"/><rect x="36" y="4" width="26" height="36" rx="3" ' + O + '/><rect x="39" y="7" width="12" height="4" rx="2" ' + R + ' opacity=".5"/><path d="M30 20h4M32 18v4" stroke="currentColor" stroke-width="1.5"/>') },
		// Fakten-Boxen: Angaben zu einem Produkt (Software-Steckbrief, Support-Ende, Kaufzeitpunkt, Siegel), ohne Angebote
		{ id: 'software', label: __('Software profile', 'affilinode'), tag: 'affilinode_software', select: 'one', icon: svg('<rect x="2" y="4" width="60" height="36" rx="4" ' + O + '/><path d="M2 14h60" stroke="currentColor" stroke-width="2"/><path d="M8 22h22M8 28h32M8 34h16" stroke="currentColor" stroke-width="1.5" opacity=".6"/><rect x="44" y="21" width="12" height="6" rx="3" ' + R + ' opacity=".5"/>') },
		{ id: 'support', label: __('How long will it get updates?', 'affilinode'), tag: 'affilinode_support', select: 'one', icon: svg('<rect x="2" y="4" width="60" height="36" rx="4" ' + O + '/><circle cx="20" cy="22" r="9" ' + O + '/><path d="M20 16v6l4 3" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"/><rect x="36" y="15" width="22" height="4" rx="2" ' + R + '/><rect x="36" y="24" width="16" height="4" rx="2" ' + R + ' opacity=".5"/>') },
		{ id: 'buytime', label: __('Buy now or wait?', 'affilinode'), tag: 'affilinode_buytime', select: 'one', icon: svg('<rect x="2" y="4" width="60" height="36" rx="4" ' + O + '/><rect x="8" y="12" width="48" height="6" rx="3" ' + R + ' opacity=".25"/><rect x="8" y="12" width="14" height="6" rx="3" ' + R + '/><path d="M8 26h18M8 32h30" stroke="currentColor" stroke-width="1.5" opacity=".6"/>') },
		{ id: 'seals', label: __('Seals and certificates', 'affilinode'), tag: 'affilinode_seals', select: 'one', icon: svg('<circle cx="20" cy="18" r="12" ' + O + '/><path d="M14 18l4 4 8-8" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/><path d="M14 29l-3 12 9-4 9 4-3-12" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/><rect x="38" y="12" width="22" height="4" rx="2" ' + R + '/><rect x="38" y="22" width="16" height="4" rx="2" ' + R + ' opacity=".5"/>') },
		// Reise: Packliste und Reiseplan haben ein Kürzel aus dem Dashboard – keine Produktauswahl, Kürzel als Option
		{ id: 'packing', label: __('Packing list', 'affilinode'), tag: 'affilinode_packing', select: 'free', icon: svg('<rect x="8" y="14" width="48" height="26" rx="4" ' + O + '/><path d="M24 14V8h16v6" fill="none" stroke="currentColor" stroke-width="2"/><path d="M8 26h48" stroke="currentColor" stroke-width="1.5" opacity=".6"/><rect x="28" y="23" width="8" height="6" rx="2" ' + R + '/>') },
		{ id: 'trip-plan', label: __('Trip plan', 'affilinode'), tag: 'affilinode_trip_plan', select: 'free', icon: svg('<circle cx="10" cy="32" r="4" ' + R + '/><circle cx="54" cy="12" r="4" ' + R + '/><path d="M14 32h18l6-10h12" fill="none" stroke="currentColor" stroke-width="2" stroke-dasharray="4 3"/><rect x="22" y="36" width="20" height="4" rx="2" ' + R + ' opacity=".35"/>') },
		// Packungsgrößen (#121): je Größe das günstigste Angebot mit Stückpreis
		{ id: 'packs', label: __('Pack sizes', 'affilinode'), tag: 'affilinode_packs', select: 'one', icon: svg('<rect x="2" y="3" width="60" height="11" rx="3" ' + O + '/><rect x="2" y="17" width="60" height="11" rx="3" ' + O + '/><rect x="2" y="31" width="60" height="11" rx="3" ' + O + '/><rect x="6" y="6.5" width="5" height="4" rx="1" ' + R + '/><rect x="6" y="20.5" width="5" height="4" rx="1" ' + R + '/><rect x="12" y="20.5" width="5" height="4" rx="1" ' + R + '/><rect x="6" y="34.5" width="5" height="4" rx="1" ' + R + '/><rect x="12" y="34.5" width="5" height="4" rx="1" ' + R + '/><rect x="18" y="34.5" width="5" height="4" rx="1" ' + R + '/><rect x="48" y="34" width="10" height="5" rx="1.5" ' + R + '/>') },
		// Gutscheine (#115): Produkt optional (attr product) – dann nur Händler mit Angebot dieses Produkts
		{ id: 'coupons', label: __('Vouchers', 'affilinode'), tag: 'affilinode_coupons', select: 'one', min: 0, attr: 'product', icon: svg('<path d="M2 8a3 3 0 0 1 3-3h54a3 3 0 0 1 3 3v8a6 6 0 0 0 0 12v8a3 3 0 0 1-3 3H5a3 3 0 0 1-3-3v-8a6 6 0 0 0 0-12z" ' + O + '/><path d="M44 6v32" stroke="currentColor" stroke-width="1.5" stroke-dasharray="3 3" opacity=".6"/><rect x="9" y="13" width="26" height="5" rx="2.5" ' + R + ' opacity=".5"/><rect x="9" y="23" width="18" height="4" rx="2" ' + R + ' opacity=".3"/><path d="M49 26l8-8M50 18.5h.01M56 25.5h.01" stroke="currentColor" stroke-width="2" stroke-linecap="round"/>') },
		// Werbebanner (#170): keine Produktauswahl – Banner, Shop, Programm bzw. Netzwerk als Optionen (ohne Angabe: ein Banner des Kontos)
		{ id: 'banner', label: __('Banner', 'affilinode'), tag: 'affilinode_banner', select: 'free', icon: svg('<rect x="2" y="12" width="60" height="20" rx="3" ' + O + '/><rect x="7" y="17" width="26" height="4" rx="2" ' + R + '/><rect x="7" y="24" width="16" height="3" rx="1.5" ' + R + ' opacity=".5"/><rect x="44" y="17" width="13" height="10" rx="2" ' + R + ' opacity=".5"/><rect x="2" y="35" width="12" height="5" rx="2" ' + R + ' opacity=".35"/>') },
		// Shop my Look (#172): keine Produktauswahl – Code des Looks aus dem Dashboard als Option
		{ id: 'look', label: __('Shop my look', 'affilinode'), tag: 'affilinode_look', select: 'free', icon: svg('<rect x="2" y="2" width="60" height="40" rx="4" ' + O + '/><circle cx="20" cy="18" r="4" ' + R + '/><circle cx="44" cy="28" r="4" ' + R + '/><rect x="8" y="34" width="20" height="4" rx="2" ' + R + ' opacity=".35"/>') },
		// Gerät ohne Vertrag bei den Shops, darunter Angebote mit Mobilfunkvertrag
		{ id: 'tariffs', label: __('Device + tariffs (with contract)', 'affilinode'), tag: 'affilinode_tariffs', select: 'one', icon: svg('<rect x="4" y="4" width="16" height="36" rx="4" ' + O + '/><path d="M10 35h4" stroke="currentColor" stroke-width="2" stroke-linecap="round"/><rect x="26" y="4" width="36" height="10" rx="3" ' + O + '/><rect x="26" y="17" width="36" height="10" rx="3" ' + O + '/><rect x="26" y="30" width="36" height="10" rx="3" ' + O + '/><rect x="50" y="7" width="9" height="4" rx="1.5" ' + R + '/><rect x="50" y="20" width="9" height="4" rx="1.5" ' + R + ' opacity=".5"/><rect x="50" y="33" width="9" height="4" rx="1.5" ' + R + ' opacity=".5"/>') },
		{ id: 'alert', label: __('Price alert', 'affilinode'), tag: 'affilinode_price_alert', select: 'one', icon: svg('<rect x="2" y="6" width="60" height="32" rx="4" ' + O + '/><path d="M32 12a7 7 0 0 0-7 7v6l-3 4h20l-3-4v-6a7 7 0 0 0-7-7z" ' + O + '/><path d="M29 32a3 3 0 0 0 6 0" ' + O + '/>') },
		// „Wieder verfügbar“ (#129): Formular, solange das Produkt nicht lieferbar ist
		{ id: 'stock', label: __('Back-in-stock notification', 'affilinode'), tag: 'affilinode_stock_alert', select: 'one', icon: svg('<rect x="2" y="6" width="60" height="32" rx="4" ' + O + '/><path d="M14 14h22l-11 9z" ' + O + '/><rect x="14" y="14" width="22" height="16" rx="2" ' + O + '/><path d="M44 22l5 5 9-10" stroke="currentColor" stroke-width="2" fill="none" stroke-linecap="round"/>') },
		{ id: 'picker', label: __('Compare picker', 'affilinode'), tag: 'affilinode_compare_picker', select: 'many', min: 0, max: 5, icon: svg('<rect x="2" y="2" width="60" height="10" rx="3" ' + O + '/><circle cx="8" cy="7" r="2.5" ' + O + '/><rect x="2" y="16" width="16" height="6" rx="3" ' + R + ' opacity=".5"/><rect x="21" y="16" width="16" height="6" rx="3" ' + R + ' opacity=".5"/><rect x="2" y="26" width="60" height="16" rx="3" ' + O + '/><path d="M22 26v16M42 26v16" stroke="currentColor" stroke-width="1.5" opacity=".6"/>') },
		// Produktsuche mit Facetten (#74): keine Produktauswahl, nur Optionen
		{ id: 'search', label: __('Product search', 'affilinode'), tag: 'affilinode_search', select: 'free', icon: svg('<rect x="2" y="2" width="60" height="9" rx="3" ' + O + '/><circle cx="8" cy="6.5" r="2.2" ' + O + '/><rect x="2" y="15" width="16" height="27" rx="3" ' + O + '/><path d="M6 21h8M6 27h8M6 33h6" stroke="currentColor" stroke-width="1.5" opacity=".6"/><rect x="22" y="15" width="19" height="27" rx="3" ' + O + '/><rect x="43" y="15" width="19" height="27" rx="3" ' + O + '/>') },
		// Bester in der Kategorie (#109): keine Produktauswahl – Produktart und Wertung als Optionen
		{ id: 'top', label: __('Best in category', 'affilinode'), tag: 'affilinode_top', select: 'free', icon: svg('<rect x="2" y="16" width="18" height="26" rx="3" ' + O + '/><rect x="23" y="6" width="18" height="36" rx="3" ' + R + ' opacity=".5"/><rect x="44" y="22" width="18" height="20" rx="3" ' + O + '/><path d="M28 14h8M29 20h6" stroke="currentColor" stroke-width="1.5" opacity=".6"/><circle cx="32" cy="2.5" r="2" ' + R + '/>') },
		// Preis-Leistungs-Diagramm (#111): Produkt optional (attr highlight) – das hervorgehobene Produkt
		{ id: 'scatter', label: __('Price-performance chart', 'affilinode'), tag: 'affilinode_scatter', select: 'one', min: 0, attr: 'highlight', icon: svg('<path d="M8 4v34h52" fill="none" stroke="currentColor" stroke-width="1.5" opacity=".6"/><circle cx="16" cy="30" r="2.5" ' + R + ' opacity=".5"/><circle cx="24" cy="22" r="2.5" ' + R + ' opacity=".5"/><circle cx="31" cy="27" r="2.5" ' + R + ' opacity=".5"/><circle cx="40" cy="15" r="2.5" ' + R + ' opacity=".5"/><circle cx="50" cy="20" r="2.5" ' + R + ' opacity=".5"/><circle cx="34" cy="12" r="3.5" ' + R + '/><circle cx="34" cy="12" r="6" ' + O + '/>') },
		// Kompatibilitäts-Check (#107): Produkt optional (attr product) – ohne Produkt die passenden Produkte zum System
		{ id: 'compat', label: __('Compatibility check', 'affilinode'), tag: 'affilinode_compat', select: 'one', min: 0, attr: 'product', icon: svg('<rect x="2" y="2" width="60" height="10" rx="3" ' + O + '/><path d="M54 6l-2.5 2.5L49 6" fill="none" stroke="currentColor" stroke-width="1.5"/><rect x="2" y="16" width="60" height="26" rx="4" ' + O + '/><circle cx="14" cy="29" r="6" ' + R + '/><path d="M11 29l2 2 4-4" fill="none" stroke="#fff" stroke-width="1.8" stroke-linecap="round"/><rect x="26" y="24" width="30" height="4" rx="2" ' + R + ' opacity=".5"/><rect x="26" y="31" width="22" height="4" rx="2" ' + R + ' opacity=".3"/>') },
		// „A vs B“ (#132): zwei oder drei Produkte mit Urteil je Bereich, Fazit und FAQ; nach dem ersten Produkt Vorschläge
		{ id: 'versus', label: __('“A vs B” comparison', 'affilinode'), tag: 'affilinode_versus', select: 'many', min: 2, max: 3, icon: svg('<rect x="2" y="4" width="26" height="36" rx="4" ' + O + '/><rect x="36" y="4" width="26" height="36" rx="4" ' + O + '/><rect x="7" y="9" width="16" height="12" rx="2" ' + R + ' opacity=".35"/><rect x="41" y="9" width="16" height="12" rx="2" ' + R + ' opacity=".35"/><path d="M7 27h12M7 32h8M41 27h12M41 32h8" stroke="currentColor" stroke-width="1.5" opacity=".6"/><text x="32" y="25" text-anchor="middle" font-size="9" font-weight="700" fill="currentColor">vs</text>') },
		{ id: 'compare', label: __('Product comparison', 'affilinode'), tag: 'affilinode_compare', select: 'many', min: 2, max: 6, icon:svg('<rect x="2" y="2" width="60" height="40" rx="4" ' + O + '/><path d="M2 14h60M2 23h60M2 32h60M18 2v40M33 2v40M48 2v40" stroke="currentColor" stroke-width="1.5" opacity=".6"/>') },
		// Gespeicherte Vergleichstabelle aus dem Dashboard („Vergleichstabellen“): nur die ID, Zeilen kommen von dort
		// Produktberater aus dem Dashboard (#106): nur die ID, Fragen und Regeln kommen von dort
		{ id: 'advisor', label: __('Product advisor', 'affilinode'), tag: 'affilinode_advisor', select: 'advisor', icon: svg('<rect x="2" y="2" width="60" height="6" rx="3" ' + O + '/><rect x="2" y="2" width="24" height="6" rx="3" ' + R + ' opacity=".5"/><rect x="2" y="12" width="60" height="18" rx="3" ' + O + '/><circle cx="9" cy="18" r="2.5" ' + O + '/><circle cx="9" cy="25" r="2.5" ' + R + '/><path d="M15 18h20M15 25h16" stroke="currentColor" stroke-width="1.5" opacity=".6"/><rect x="38" y="34" width="24" height="8" rx="3" ' + R + '/>') },
		{ id: 'compare-table', label: __('Saved comparison table', 'affilinode'), tag: 'affilinode_compare', select: 'table', icon: svg('<rect x="2" y="2" width="60" height="40" rx="4" ' + O + '/><rect x="33" y="2" width="15" height="40" ' + R + ' opacity=".25"/><path d="M2 14h60M2 23h60M2 32h60M18 2v40M33 2v40M48 2v40" stroke="currentColor" stroke-width="1.5" opacity=".6"/>') },
		{ id: 'calculator', label: __('Tariff calculator', 'affilinode'), tag: 'affilinode_calculator', select: 'none', icon: svg('<rect x="14" y="2" width="36" height="40" rx="4" ' + O + '/><rect x="19" y="7" width="26" height="9" rx="2" ' + R + ' opacity=".35"/><circle cx="23" cy="23" r="2.5" ' + R + '/><circle cx="32" cy="23" r="2.5" ' + R + '/><circle cx="41" cy="23" r="2.5" ' + R + '/><circle cx="23" cy="31" r="2.5" ' + R + '/><circle cx="32" cy="31" r="2.5" ' + R + '/><rect x="38.5" y="28.5" width="5" height="9" rx="2" ' + R + '/>') },
		{ id: 'button', label: __('Button', 'affilinode'), tag: 'affilinode_button', select: 'one', icon: svg('<rect x="6" y="13" width="52" height="18" rx="6" ' + R + '/><rect x="13" y="20" width="22" height="4" rx="2" fill="#fff"/><rect x="41" y="20" width="10" height="4" rx="2" fill="#fff" opacity=".7"/>') },
		// Im Fließtext: Textlink und Einzelfeld (Preis, Sterne, Shop …)
		{ id: 'link', label: __('Text link', 'affilinode'), tag: 'affilinode_link', select: 'one', icon: svg('<rect x="4" y="12" width="14" height="3" rx="1.5" ' + R + ' opacity=".4"/><rect x="22" y="12" width="38" height="3" rx="1.5" ' + R + ' opacity=".4"/><rect x="4" y="21" width="20" height="3" rx="1.5" ' + R + ' opacity=".4"/><rect x="28" y="20" width="22" height="5" rx="1" ' + R + '/><path d="M28 28h22" stroke="currentColor" stroke-width="1.5"/><rect x="4" y="30" width="18" height="3" rx="1.5" ' + R + ' opacity=".4"/>') },
		{ id: 'field', label: __('Product field', 'affilinode'), tag: 'affilinode_field', select: 'one', icon: svg('<rect x="4" y="12" width="22" height="3" rx="1.5" ' + R + ' opacity=".4"/><rect x="30" y="9" width="20" height="9" rx="3" ' + O + '/><rect x="34" y="12" width="12" height="3" rx="1.5" ' + R + '/><rect x="54" y="12" width="6" height="3" rx="1.5" ' + R + ' opacity=".4"/><rect x="4" y="24" width="56" height="3" rx="1.5" ' + R + ' opacity=".4"/><rect x="4" y="32" width="34" height="3" rx="1.5" ' + R + ' opacity=".4"/>') }
	];

	/** Optionen je Ansicht: [Attribut, Typ, Standard, Beschriftung, Auswahl] – Standardwerte werden nicht ausgegeben. */
	var YES = [['1', __('Yes', 'affilinode')], ['0', __('No', 'affilinode')]];
	var TITLE = ['title_style', 'select', '', __('Title', 'affilinode'), [['', __('As configured', 'affilinode')], ['short', __('Short', 'affilinode')], ['detailed', __('Detailed', 'affilinode')]]];
	var SHOPS = [['best', __('Best price', 'affilinode')], ['amazon', 'Amazon'], ['ebay', 'eBay'], ['awin', 'Awin']];
	// Karussell (#80): view="carousel" bzw. template="carousel" (Sichten, Deals), Wechsel nur auf Wunsch
	var CAROUSEL = ['view', 'select', '', __('Carousel', 'affilinode'), [['', __('Off', 'affilinode')], ['carousel', __('On (one row to swipe through, with arrows)', 'affilinode')]]];
	var AUTOPLAY = ['autoplay', 'number', '0', __('Carousel: change automatically every … seconds (0 = off)', 'affilinode')];
	var OPTIONS = {
		box: [['spare_parts', 'select', '', __('Spare parts', 'affilinode'), [['', __('Off', 'affilinode')], ['1', __('On', 'affilinode')]]], ['alternatives', 'select', '', __('Alternatives below the box', 'affilinode'), [['', __('As set in the settings', 'affilinode')], ['1', __('Show', 'affilinode')], ['0', __('Hide', 'affilinode')]]], ['glance', 'select', '', __('“At a glance” below the box', 'affilinode'), [['', __('As set in the settings', 'affilinode')], ['1', __('Show', 'affilinode')], ['0', __('Hide', 'affilinode')]]], ['coupons', 'select', '', __('Vouchers below the box', 'affilinode'), [['', __('As set in the settings', 'affilinode')], ['1', __('Show', 'affilinode')], ['0', __('Hide', 'affilinode')]]], ['packs', 'select', '', __('Note on the cheaper price per piece in a pack', 'affilinode'), [['', __('As set in the settings', 'affilinode')], ['hint', __('Show', 'affilinode')], ['off', __('Hide', 'affilinode')]]], ['packs_box', 'select', '', __('Pack sizes below the box', 'affilinode'), [['', __('As set in the settings', 'affilinode')], ['1', __('Show', 'affilinode')], ['0', __('Hide', 'affilinode')]]], ['stock_alert', 'select', '', __('Back-in-stock notification below the box', 'affilinode'), [['', __('Off', 'affilinode')], ['1', __('On', 'affilinode')]]], ['popup', 'select', '', __('Price comparison in a dialog', 'affilinode'), [['', __('Off', 'affilinode')], ['1', __('On', 'affilinode')]]], ['thumbs', 'select', '1', __('Thumbnails', 'affilinode'), YES], ['variants', 'select', '', __('Variant picker', 'affilinode'), [['', __('Off', 'affilinode')], ['1', __('On', 'affilinode')]]], TITLE, ['title', 'text', '', __('Custom title', 'affilinode')]],
		products: [['columns', 'select', '3', __('Columns', 'affilinode'), [['2', '2'], ['3', '3'], ['4', '4']]], TITLE, CAROUSEL, AUTOPLAY],
		'list-grid': [['columns', 'select', '3', __('Columns', 'affilinode'), [['2', '2'], ['3', '3'], ['4', '4']]], ['limit', 'number', '0', __('Number (0 = all)', 'affilinode')], ['title', 'select', '1', __('List title', 'affilinode'), YES], ['ranking', 'select', '', __('Rank numbers', 'affilinode'), [['', __('Default', 'affilinode')], ['1', __('Yes', 'affilinode')], ['0', __('No', 'affilinode')]]], ['replace', 'select', '', __('Replacement products', 'affilinode'), [['', __('Default', 'affilinode')], ['notice', __('with a note', 'affilinode')], ['silent', __('without a note', 'affilinode')], ['off', __('off', 'affilinode')]]], CAROUSEL, AUTOPLAY],
		'list-list': [['limit', 'number', '0', __('Number (0 = all)', 'affilinode')], ['title', 'select', '1', __('List title', 'affilinode'), YES], ['replace', 'select', '', __('Replacement products', 'affilinode'), [['', __('Default', 'affilinode')], ['notice', __('with a note', 'affilinode')], ['silent', __('without a note', 'affilinode')], ['off', __('off', 'affilinode')]]]],
		view: [['template', 'select', 'grid', __('Layout', 'affilinode'), [['grid', __('Grid', 'affilinode')], ['list', __('Stacked', 'affilinode')], ['carousel', __('Carousel', 'affilinode')]]], ['columns', 'select', '3', __('Columns', 'affilinode'), [['2', '2'], ['3', '3'], ['4', '4']]], ['limit', 'number', '0', __('Number (0 = 24)', 'affilinode')], ['title', 'select', '1', __('Heading', 'affilinode'), YES], AUTOPLAY],
		deals: [['min', 'number', '10', __('At least … % cheaper', 'affilinode')], ['filter', 'text', '', __('Feature filter (e.g. matter=native)', 'affilinode')], ['best', 'number', '', __('Only lowest prices of the last … days (7–365, empty = off)', 'affilinode')], ['min_offers', 'number', '', __('At least … shops with a price (1–10, empty = off)', 'affilinode')], ['limit', 'number', '8', __('Number (at most 24)', 'affilinode')], ['template', 'select', 'list', __('Layout', 'affilinode'), [['list', __('Stacked', 'affilinode')], ['grid', __('Grid', 'affilinode')], ['carousel', __('Carousel', 'affilinode')]]], ['columns', 'select', '3', __('Columns', 'affilinode'), [['2', '2'], ['3', '3'], ['4', '4']]], ['title', 'text', '', __('Heading (empty = “Current deals”)', 'affilinode')], TITLE, AUTOPLAY],
		offers: [['limit', 'number', '5', __('Number of offers', 'affilinode')], ['header', 'select', '1', __('Product header', 'affilinode'), YES], ['packs', 'select', '', __('Pack sizes', 'affilinode'), [['', __('As set in the settings', 'affilinode')], ['off', __('Off', 'affilinode')], ['hint', __('Only the note', 'affilinode')], ['tabs', __('Tabs and note', 'affilinode')]]]],
		packs: [['sort', 'select', 'quantity', __('Sort by', 'affilinode'), [['quantity', __('Number of pieces', 'affilinode')], ['unit', __('Price per piece', 'affilinode')]]], ['only_available', 'select', '', __('Hide sizes without an available offer', 'affilinode'), [['', __('Off', 'affilinode')], ['1', __('On', 'affilinode')]]], ['title', 'text', '', __('Heading (empty = “Pack sizes”, 0 = none)', 'affilinode')], ['heading', 'select', '2', __('Heading level', 'affilinode'), [['2', 'H2'], ['3', 'H3']]]],
		glance: [['count', 'number', '6', __('Number of key values', 'affilinode')], ['fields', 'text', '', __('Fields (keys with commas, e.g. battery_capacity,ram – empty = the most important)', 'affilinode')], ['button', 'select', '', __('Button to the best offer', 'affilinode'), [['', __('Off', 'affilinode')], ['1', __('On', 'affilinode')]]], ['title', 'text', '', __('Heading (empty = “At a glance”, 0 = none)', 'affilinode')], ['heading', 'select', '2', __('Heading level', 'affilinode'), [['2', 'H2'], ['3', 'H3']]]],
		coupons: [['merchant', 'text', '', __('Merchant (name, empty = all)', 'affilinode')], ['kind', 'select', '', __('Type', 'affilinode'), [['', __('All', 'affilinode')], ['code', __('Only vouchers with code', 'affilinode')], ['offer,free_shipping', __('Only deals without code', 'affilinode')]]], ['limit', 'number', '6', __('At most … vouchers', 'affilinode')], ['title', 'text', '', __('Heading (empty = “Vouchers and deals”, 0 = none)', 'affilinode')]],
		banner: [['id', 'text', '', __('Banner ID (affilinode dashboard → Banners; several with commas = the first that fits)', 'affilinode')], ['shop', 'text', '', __('Or: shop ID (a banner of this shop)', 'affilinode')], ['program', 'text', '', __('Or: program (ID or name)', 'affilinode')], ['network', 'select', '', __('Network', 'affilinode'), [['', __('All', 'affilinode')], ['adcell', 'ADCELL'], ['webgains', 'Webgains'], ['awin', 'Awin'], ['tradedoubler', 'Tradedoubler'], ['ebay', 'eBay'], ['cj', 'CJ'], ['other', __('Own banners', 'affilinode')]]], ['format', 'text', '', __('Format (empty = automatic; e.g. 300x250, horizontal, vertical, square)', 'affilinode')], ['max_width', 'text', '', __('Maximum width in px (empty = width of the column)', 'affilinode')], ['label', 'text', '', __('Label (empty = your ad label)', 'affilinode')], ['consent', 'select', '', __('Banners loaded from the network', 'affilinode'), [['', __('Only after a click', 'affilinode')], ['direct', __('Immediately (consent tool)', 'affilinode')]]]],
		look: [['id', 'text', '', __('Code or address of the look (affilinode dashboard → Shop my Look → Share)', 'affilinode')], ['title', 'text', '', __('Heading (empty = name of the look, 0 = none)', 'affilinode')], ['heading', 'select', '2', __('Heading level', 'affilinode'), [['2', 'H2'], ['3', 'H3']]]],
		energy: [['compare', 'text', '', __('Compare with (product ID, optional)', 'affilinode')], ['years', 'number', '5', __('Period in years', 'affilinode')], ['price', 'text', '', __('Electricity price in ct/kWh (empty = settings)', 'affilinode')], ['water', 'text', '', __('Water price in €/m³ (empty = settings)', 'affilinode')], ['cycles', 'text', '', __('Cycles per week (empty = default of the product type)', 'affilinode')], ['hours', 'text', '', __('Hours of use per day (empty = default of the product type)', 'affilinode')], ['button', 'select', '', __('Button to the best offer', 'affilinode'), [['', __('Off', 'affilinode')], ['1', __('On', 'affilinode')]]], ['title', 'text', '', __('Heading (empty = “Running costs”, 0 = none)', 'affilinode')], ['heading', 'select', '2', __('Heading level', 'affilinode'), [['2', 'H2'], ['3', 'H3']]]],
		alternatives: [['kinds', 'select', 'cheaper,better,successor', __('Which alternatives', 'affilinode'), [['cheaper,better,successor', __('Cheaper, better equipped and successor', 'affilinode')], ['cheaper', __('Only cheaper', 'affilinode')], ['better', __('Only better equipped', 'affilinode')], ['successor', __('Only successor', 'affilinode')], ['cheaper,better', __('Cheaper and better equipped', 'affilinode')]]], ['limit', 'number', '1', __('Products per kind', 'affilinode')], ['view', 'select', 'grid', __('Layout', 'affilinode'), [['grid', __('Grid', 'affilinode')], ['list', __('Stacked', 'affilinode')]]], ['columns', 'select', '3', __('Columns', 'affilinode'), [['2', '2'], ['3', '3'], ['4', '4']]], ['scope', 'select', '', __('Products', 'affilinode'), [['', __('All products of the account', 'affilinode')], ['site', __('Only products used on this website', 'affilinode')]]], ['title', 'text', '', __('Heading (empty = “Alternatives to …”, 0 = none)', 'affilinode')], TITLE],
		complements: [['limit', 'number', '4', __('Number of products', 'affilinode')], ['view', 'select', 'grid', __('Layout', 'affilinode'), [['grid', __('Grid', 'affilinode')], ['list', __('Stacked', 'affilinode')]]], ['columns', 'select', '3', __('Columns', 'affilinode'), [['2', '2'], ['3', '3'], ['4', '4']]], ['scope', 'select', '', __('Products', 'affilinode'), [['', __('All products of the account', 'affilinode')], ['site', __('Only products used on this website', 'affilinode')]]], ['title', 'text', '', __('Heading (empty = “Also goes well with”, 0 = none)', 'affilinode')], TITLE],
		software: [['title', 'text', '', __('Heading (empty = “Software at a glance”, 0 = none)', 'affilinode')], ['heading', 'select', '2', __('Heading level', 'affilinode'), [['2', 'H2'], ['3', 'H3']]]],
		support: [['title', 'text', '', __('Heading (empty = “How long will it get updates?”, 0 = none)', 'affilinode')], ['heading', 'select', '2', __('Heading level', 'affilinode'), [['2', 'H2'], ['3', 'H3']]]],
		buytime: [['title', 'text', '', __('Heading (empty = “Buy now or wait?”, 0 = none)', 'affilinode')], ['heading', 'select', '2', __('Heading level', 'affilinode'), [['2', 'H2'], ['3', 'H3']]]],
		seals: [['title', 'text', '', __('Heading (empty = “Seals and certificates”, 0 = none)', 'affilinode')], ['heading', 'select', '2', __('Heading level', 'affilinode'), [['2', 'H2'], ['3', 'H3']]]],
		packing: [['id', 'text', '', __('Code of the packing list (affilinode dashboard → Travel)', 'affilinode')], ['climate', 'select', '', __('Climate (preselected)', 'affilinode'), [['', __('As set in the list', 'affilinode')], ['hot', __('Hot', 'affilinode')], ['warm', __('Warm', 'affilinode')], ['mild', __('Mild', 'affilinode')], ['cold', __('Cold', 'affilinode')], ['freezing', __('Freezing', 'affilinode')], ['rainy', __('Rainy season', 'affilinode')]]], ['season', 'select', '', __('Season (preselected)', 'affilinode'), [['', __('As set in the list', 'affilinode')], ['spring', __('Spring', 'affilinode')], ['summer', __('Summer', 'affilinode')], ['autumn', __('Autumn', 'affilinode')], ['winter', __('Winter', 'affilinode')]]], ['controls', 'select', '1', __('Let visitors choose climate and season', 'affilinode'), YES], ['title', 'text', '', __('Heading (empty = “Packing list for …”, 0 = none)', 'affilinode')], ['heading', 'select', '2', __('Heading level', 'affilinode'), [['2', 'H2'], ['3', 'H3']]]],
		'trip-plan': [['id', 'text', '', __('Code of the trip plan (affilinode dashboard → Travel)', 'affilinode')], ['title', 'text', '', __('Heading (empty = name of the plan, 0 = none)', 'affilinode')], ['heading', 'select', '2', __('Heading level', 'affilinode'), [['2', 'H2'], ['3', 'H3']]]],
		accessories: [['template', 'select', 'grid', __('Layout', 'affilinode'), [['grid', __('Grid', 'affilinode')], ['list', __('Stacked', 'affilinode')]]], ['columns', 'select', '3', __('Columns', 'affilinode'), [['2', '2'], ['3', '3'], ['4', '4']]], ['limit', 'number', '0', __('Accessories per type (0 = all)', 'affilinode')], ['title', 'select', '1', __('Heading', 'affilinode'), YES]],
		spare: [['template', 'select', 'grid', __('Layout', 'affilinode'), [['grid', __('Grid', 'affilinode')], ['list', __('Stacked', 'affilinode')]]], ['columns', 'select', '3', __('Columns', 'affilinode'), [['2', '2'], ['3', '3'], ['4', '4']]], ['limit', 'number', '0', __('Parts per type (0 = all)', 'affilinode')], ['title', 'select', '1', __('Heading', 'affilinode'), YES]],
		tariffs: [['limit', 'number', '6', __('Number of tariffs (at most 20)', 'affilinode')], ['sort', 'select', 'effective', __('Sort tariffs by', 'affilinode'), [['effective', __('Effective monthly price', 'affilinode')], ['monthly', __('Monthly price', 'affilinode')], ['upfront', __('One-off device price', 'affilinode')]]], ['offers', 'number', '3', __('Shop offers without contract (0 = none)', 'affilinode')], ['view', 'select', 'full', __('View', 'affilinode'), [['full', __('Device with shop offers and tariffs', 'affilinode')], ['compact', __('Phone + tariff (compact)', 'affilinode')], ['details', __('Tariff details (data sheet)', 'affilinode')]]], ['provider', 'text', '', __('Only this provider (e.g. telekom)', 'affilinode')], ['network', 'select', '', __('Only this network', 'affilinode'), [['', __('All networks', 'affilinode')], ['telekom', __('Telekom network', 'affilinode')], ['vodafone', __('Vodafone network', 'affilinode')], ['o2', __('o2 network', 'affilinode')], ['1und1', __('1&1 network', 'affilinode')]]], ['title', 'text', '', __('Custom heading', 'affilinode')]],
		alert: [['title', 'text', '', __('Heading', 'affilinode')], ['target', 'text', '', __('Suggested target price (empty = 5 % below the price)', 'affilinode')]],
		stock: [['title', 'text', '', __('Heading', 'affilinode')]],
		versus: [['title', 'text', '', __('Heading (empty = “A vs. B”, 0 = none)', 'affilinode')], ['heading', 'select', '2', __('Heading level', 'affilinode'), [['2', 'H2'], ['3', 'H3']]], ['faq', 'select', '', __('Frequently asked questions', 'affilinode'), [['', __('Show (6)', 'affilinode')], ['3', '3'], ['10', '10'], ['0', __('Hide', 'affilinode')]]], ['schema', 'select', '', __('FAQ as structured data', 'affilinode'), [['', __('As set in the settings', 'affilinode')], ['1', __('On', 'affilinode')], ['0', __('Off', 'affilinode')]]]],
		compare: [['rows', 'text', '', __('Rows (e.g. price,rating,field:display_size – empty = all technical data)', 'affilinode')], ['highlight', 'text', '', __('Highlighted product (position 1, 2 … or product ID)', 'affilinode')], ['badge', 'text', '', __('Badge of the highlighted product (e.g. Test winner)', 'affilinode')]],
		'compare-table': [['table', 'text', '', __('Table ID (affilinode dashboard → Comparison tables)', 'affilinode')], ['highlight', 'text', '', __('Different highlight (position 1, 2 … – empty = as saved)', 'affilinode')], ['badge', 'text', '', __('Different badge (empty = as saved)', 'affilinode')]],
		advisor: [['id', 'text', '', __('Advisor ID (affilinode dashboard → Product advisors)', 'affilinode')], ['view', 'select', 'grid', __('Layout', 'affilinode'), [['grid', __('Grid', 'affilinode')], ['list', __('Stacked', 'affilinode')]]], ['columns', 'select', '3', __('Columns', 'affilinode'), [['2', '2'], ['3', '3'], ['4', '4']]], ['scope', 'select', '', __('Products', 'affilinode'), [['', __('All products of the account', 'affilinode')], ['site', __('Only products used on this website', 'affilinode')]]], ['title', 'text', '', __('Heading (empty = name of the advisor)', 'affilinode')], TITLE],
		search: [['type', 'text', '', __('Product type (key, e.g. smartphone)', 'affilinode')], ['facets', 'text', '', __('Filters (e.g. brand,price,availability,field:display_size – empty = automatic)', 'affilinode')], ['per_page', 'number', '12', __('Results per page', 'affilinode')], ['view', 'select', 'grid', __('Layout', 'affilinode'), [['grid', __('Grid', 'affilinode')], ['list', __('Stacked', 'affilinode')]]], ['columns', 'select', '3', __('Columns', 'affilinode'), [['2', '2'], ['3', '3'], ['4', '4']]], ['scope', 'select', '', __('Products', 'affilinode'), [['', __('All products of the account', 'affilinode')], ['site', __('Only products used on this website', 'affilinode')]]], ['title', 'text', '', __('Heading', 'affilinode')], TITLE],
		compat: [['system', 'text', '', __('System (e.g. hub:zigbee2mqtt or battery:boschprofessional18v – empty = visitors choose)', 'affilinode')], ['choose', 'select', '1', __('System selection', 'affilinode'), [['1', __('Visitors can choose', 'affilinode')], ['0', __('Fixed (only the system above)', 'affilinode')]]], ['kind', 'select', '', __('Selectable systems', 'affilinode'), [['', __('All', 'affilinode')], ['hub', __('Smart home hubs', 'affilinode')], ['ecosystem', __('Ecosystems and voice assistants', 'affilinode')], ['radio', __('Wireless protocols', 'affilinode')], ['battery', __('Battery platforms', 'affilinode')], ['socket', __('CPU sockets', 'affilinode')], ['lens_mount', __('Lens mounts', 'affilinode')]]], ['type', 'text', '', __('Product type (key, e.g. smartphone)', 'affilinode')], ['per_page', 'number', '12', __('Results per page', 'affilinode')], ['sort', 'select', '', __('Sort by', 'affilinode'), [['', __('Popularity', 'affilinode')], ['price', __('Price: low to high', 'affilinode')], ['-price', __('Price: high to low', 'affilinode')], ['title', __('Name (A–Z)', 'affilinode')]]], ['view', 'select', 'grid', __('Layout', 'affilinode'), [['grid', __('Grid', 'affilinode')], ['list', __('Stacked', 'affilinode')]]], ['columns', 'select', '3', __('Columns', 'affilinode'), [['2', '2'], ['3', '3'], ['4', '4']]], ['title', 'text', '', __('Heading', 'affilinode')], TITLE],
		top: [['type', 'text', '', __('Product type (key, e.g. smartphone)', 'affilinode')], ['by', 'select', 'rating', __('Ranked by', 'affilinode'), [['rating', __('Test score', 'affilinode')], ['value', __('Value for money (not with Amazon)', 'affilinode')], ['field', __('Technical value', 'affilinode')]]], ['field', 'text', '', __('Technical value (field key, e.g. battery_capacity) – for “Technical value”, optional for value for money', 'affilinode')], ['limit', 'number', '3', __('Places', 'affilinode')], ['view', 'select', 'podium', __('Layout', 'affilinode'), [['podium', __('Podium', 'affilinode')], ['grid', __('Grid', 'affilinode')], ['list', __('Stacked', 'affilinode')]]], ['scope', 'select', '', __('Products', 'affilinode'), [['', __('All products of the account', 'affilinode')], ['site', __('Only products used on this website', 'affilinode')]]], ['badge', 'text', '', __('Badge of place 1 (empty = automatic, e.g. Test winner)', 'affilinode')], ['title', 'text', '', __('Heading (empty = automatic)', 'affilinode')], TITLE],
		scatter: [['type', 'text', '', __('Product type (key, e.g. smartphone)', 'affilinode')], ['field', 'text', '', __('Technical value (numeric field key, e.g. battery_capacity)', 'affilinode')], ['limit', 'number', '60', __('Points at most', 'affilinode')], ['scope', 'select', '', __('Products', 'affilinode'), [['', __('All products of the account', 'affilinode')], ['site', __('Only products used on this website', 'affilinode')]]], ['height', 'select', '', __('Chart height', 'affilinode'), [['', __('Automatic', 'affilinode')], ['240', __('Low (240 px)', 'affilinode')], ['320', __('Medium (320 px)', 'affilinode')], ['400', __('High (400 px)', 'affilinode')]]], ['table', 'select', '0', __('Table of values', 'affilinode'), [['0', __('Collapsed', 'affilinode')], ['1', __('Opened', 'affilinode')]]], ['title', 'text', '', __('Heading (empty = automatic)', 'affilinode')]],
		picker: [['type', 'text', '', __('Product type (key, e.g. smartphone)', 'affilinode')],['max', 'select', '5', __('At most', 'affilinode'), [['2', '2'], ['3', '3'], ['4', '4'], ['5', '5']]], ['title', 'text', '', __('Heading', 'affilinode')]],
		history: [['days', 'select', '90', __('Period', 'affilinode'), [['30', __('30 days', 'affilinode')], ['90', __('90 days', 'affilinode')], ['180', __('180 days', 'affilinode')], ['365', __('1 year', 'affilinode')]]], ['height', 'select', '', __('Chart height', 'affilinode'), [['', __('Automatic', 'affilinode')], ['180', __('Low (180 px)', 'affilinode')], ['260', __('Medium (260 px)', 'affilinode')], ['360', __('High (360 px)', 'affilinode')]]]],
		calculator: [['key', 'select', ((cfg.calculators || [])[0] || {}).key || '', __('Calculator', 'affilinode'), (cfg.calculators || []).map(function (c) { return [c.key, c.label]; })], ['consent', 'select', '', __('Loading', 'affilinode'), [['', __('As configured for the calculator', 'affilinode')], ['click', __('Only after a click', 'affilinode')], ['direct', __('Immediately (consent tool)', 'affilinode')]]]],
		button: [['shop', 'select', 'best', __('Shop', 'affilinode'), SHOPS], ['label', 'text', '', __('Custom text', 'affilinode')]],
		link: [['text', 'text', '', __('Link text (empty = product title)', 'affilinode')], ['price', 'select', '', __('Price in the link text', 'affilinode'), [['', __('No', 'affilinode')], ['1', __('Yes', 'affilinode')]]], ['shop', 'select', 'best', __('Shop', 'affilinode'), SHOPS], TITLE, ['preview', 'select', '', __('Mini card on hover', 'affilinode'), [['', __('As set in the settings', 'affilinode')], ['1', __('Show', 'affilinode')], ['0', __('Hide', 'affilinode')]]]],
		// Feld wird immer ausgegeben (build), auch der Standard „price“ – so liest sich der Shortcode
		field: [['field', 'select', 'price', __('Field', 'affilinode'), [
			['price', __('Price', 'affilinode')], ['title', __('Title', 'affilinode')], ['link', __('Text link', 'affilinode')], ['button', __('Button', 'affilinode')],
			['url', __('Link address (URL)', 'affilinode')], ['shop', __('Shop name', 'affilinode')], ['availability', __('Availability', 'affilinode')],
			['stars', __('Star rating', 'affilinode')], ['rating', __('Rating (number)', 'affilinode')], ['reviews', __('Number of ratings', 'affilinode')],
			['image', __('Image address', 'affilinode')], ['thumb', __('Image with link', 'affilinode')], ['brand', __('Brand', 'affilinode')],
			['description', __('Highlights as a list', 'affilinode')], ['list_price', __('List price', 'affilinode')], ['amount_saved', __('Saving (amount)', 'affilinode')],
			['percentage_saved', __('Saving (percent)', 'affilinode')], ['last_update', __('Price last updated', 'affilinode')]
		]], ['text', 'text', '', __('Custom title (title, link, image, button)', 'affilinode')], ['shop', 'select', 'best', __('Shop', 'affilinode'), SHOPS], TITLE]
	};
	// „In den Amazon-Warenkorb“ je Box (#50): '' = Einstellung des Plugins, 1 = an, 0 = aus; wirkt nur bei Amazon-Buttons
	var CART = ['cart', 'select', '', __('Amazon cart button', 'affilinode'), [['', __('As set in the settings', 'affilinode')], ['1', __('Add to the Amazon cart', 'affilinode')], ['0', __('Normal button', 'affilinode')]]];
	['box', 'horizontal', 'compact', 'card', 'products', 'list-grid', 'list-list', 'offers', 'compare', 'button'].forEach(function (id) { OPTIONS[id] = (OPTIONS[id] || []).concat([CART]); });

	/*
	 * Unter „Erweitert“ (#69): Sortieren und Filtern mehrerer Produkte sowie Ausblenden nicht verfügbarer
	 * Einzeldarstellungen. Gleiches Format wie OPTIONS; Standardwerte werden nicht ausgegeben.
	 */
	var NO_YES = [['', __('No', 'affilinode')], ['1', __('Yes', 'affilinode')]];
	var SORT = ['sort', 'select', '', __('Sort by', 'affilinode'), [
		['', __('As in the source (list order)', 'affilinode')], ['price', __('Price, lowest first', 'affilinode')], ['-price', __('Price, highest first', 'affilinode')],
		['rating', __('Customer rating', 'affilinode')], ['discount', __('Discount (not with Amazon)', 'affilinode')], ['title', __('Title (A–Z)', 'affilinode')]
	]];
	var BRAND = ['brand', 'text', '', __('Only these brands (comma-separated)', 'affilinode')];
	/* translators: Not a placeholder: "%" is the percent sign, "…" stands for the input field. */
	var FILTERS = [SORT, ['only_available', 'select', '', __('Only available products', 'affilinode'), NO_YES], ['min_discount', 'number', '', __('At least … % discount (not with Amazon)', 'affilinode')], BRAND];
	var HIDE = [['hide_unavailable', 'select', '', __('When unavailable', 'affilinode'), [['', __('As set in the settings', 'affilinode')], ['1', __('Hide', 'affilinode')], ['0', __('Always show', 'affilinode')]]]];
	var HIDE_INLINE = [['hide_unavailable', 'select', '', __('Hide when unavailable', 'affilinode'), NO_YES]];
	var ADVANCED = {
		box: HIDE, horizontal: HIDE, compact: HIDE, card: HIDE, button: HIDE, link: HIDE_INLINE, field: HIDE_INLINE,
		products: FILTERS.concat([['limit', 'number', '0', __('Number (0 = all)', 'affilinode')]]),
		'list-grid': FILTERS, 'list-list': FILTERS, view: FILTERS,
		deals: [SORT, BRAND],
		offers: [['only_available', 'select', '', __('Only offers in stock', 'affilinode'), NO_YES]]
	};

	/*
	 * Eigene Vorlagen (#79, affilinode → Vorlagen): template="custom:<slug>" bei Darstellungen, die sie zeigen können
	 * (CustomTemplates::supports(): Produktbox, Produktraster, Liste, Sicht, Deals). Wo „Layout“ schon eine Auswahl
	 * ist, kommen sie dazu; sonst (Layout als Kachel gewählt) eine eigene Auswahl – die Kachel bleibt der Rückfall.
	 */
	var CUSTOM = (cfg.templates || []).filter(function (t) { return t && /^custom:/.test(String(t[0])); });
	if (CUSTOM.length) {
		var CUSTOM_PICK = ['template', 'select', '', __('Custom template', 'affilinode'), [['', __('None (layout as chosen above)', 'affilinode')]].concat(CUSTOM)];
		['box', 'horizontal', 'compact', 'card', 'products', 'list-grid', 'list-list'].forEach(function (id) { OPTIONS[id] = (OPTIONS[id] || []).concat([CUSTOM_PICK]); });
		['view', 'deals'].forEach(function (id) {
			OPTIONS[id] = OPTIONS[id].map(function (o) { return o[0] === 'template' ? o.slice(0, 4).concat([o[4].concat(CUSTOM)]) : o; });
		});
	}
	function isCustom(value) { return /^custom:/.test(String(value || '')); }

	/*
	 * Antwortet der Server nicht mit JSON (Hoster-Seite bei Überlast „503/508“, Cloudflare 52x, Sicherheits-Plugin),
	 * gab es bisher nur „Unexpected token '<'“. Jetzt: verständliche Meldung mit Status und bei GET ein zweiter
	 * Versuch nach kurzer Pause. opts.signal bricht ab (neue Suche ersetzt die alte).
	 */
	var RETRY_STATUS = [429, 502, 503, 504, 508, 520, 521, 522, 523, 524];
	function api(path, opts, attempt) {
		opts = opts || {};
		attempt = attempt || 0;
		var ctl = w.AbortController ? new AbortController() : null;
		var timer = setTimeout(function () { if (ctl) { ctl.abort(); } }, 15000);
		if (ctl && opts.signal) {
			if (opts.signal.aborted) { ctl.abort(); } else { opts.signal.addEventListener('abort', function () { ctl.abort(); }); }
		}
		var get = !opts.body;
		return w.fetch(cfg.rest + path, {
			method: get ? 'GET' : 'POST',
			credentials: 'same-origin',
			headers: { 'X-WP-Nonce': cfg.nonce || '', 'Content-Type': 'application/json' },
			body: get ? undefined : JSON.stringify(opts.body),
			signal: ctl ? ctl.signal : undefined
		}).then(function (r) {
			clearTimeout(timer);
			var json = /json/i.test(r.headers.get('Content-Type') || '');
			if (!json || (!r.ok && RETRY_STATUS.indexOf(r.status) >= 0)) {
				if (get && attempt < 1 && (!json || RETRY_STATUS.indexOf(r.status) >= 0) && !(opts.signal && opts.signal.aborted)) {
					return new Promise(function (res) { setTimeout(res, 900); }).then(function () { return api(path, opts, attempt + 1); });
				}
				if (!json) {
					/* translators: %d: HTTP status code */
					throw new Error(sprintf(__('The website answered with HTTP %d instead of data – often a temporary overload of the server or a security plugin/firewall. Please try again in a moment.', 'affilinode'), r.status));
				}
			}
			return r.json().then(function (j) { if (!r.ok) { throw new Error(j && j.message ? j.message : 'HTTP ' + r.status); } return j; });
		}, function (err) {
			clearTimeout(timer);
			throw err;
		});
	}

	function mount(root, opts) {
		opts = opts || {};
		// opts.view: Ansicht zu Beginn (z. B. „link“ aus der Format-Leiste eines Absatzes), opts.text: markierter Text
		var initial = VIEWS.filter(function (v) { return v.id === opts.view; })[0] || VIEWS[0];
		var state = {
			view: initial, selected: [], list: null, types: [], opts: {}, ident: 'id',
			locale: '', country: '', render: '', tracking: '', width: 'wide'
		};
		var trackCfg = cfg.tracking || {};
		var trackPattern = new RegExp(trackCfg.pattern || '^[A-Za-z0-9][A-Za-z0-9-]*[A-Za-z0-9]$');
		// Eigene Amazon-Tracking-ID: nur bei Darstellungen mit Affiliate-Links, nur gültige Werte (sonst Hinweis)
		function trackingFor(v) { return (trackCfg.tags || []).indexOf(v.tag) !== -1; }
		function trackingValid(value) { return value === '' || (value.length <= (trackCfg.max || 64) && trackPattern.test(value)); }
		var uid = 'acpg' + Math.random().toString(36).slice(2, 7);
		var searchTimer, previewTimer, lastShortcode = '';
		var searchCtl = null, searchCache = {};
		var postLocale = opts.locale || cfg.locale || '';

		root.classList.add('acp-gen');
		root.innerHTML = '';

		// 1. Ansicht
		var viewFieldset = el('fieldset', { class: 'acp-gen__step' }, [el('legend', { text: '1. ' + __('Choose a view', 'affilinode') })]);
		var tiles = el('div', { class: 'acp-gen__tiles' });
		VIEWS.forEach(function (v) {
			var id = uid + '-v-' + v.id;
			tiles.appendChild(el('label', { class: 'acp-gen__tile', for: id }, [
				el('input', { type: 'radio', name: uid + '-view', id: id, value: v.id, checked: v === initial, onchange: function () { setView(v); } }),
				el('span', { class: 'acp-gen__icon', html: v.icon }),
				el('span', { class: 'acp-gen__tile-label', text: v.label })
			]));
		});
		viewFieldset.appendChild(tiles);

		// 2. Auswahl
		var pick = el('fieldset', { class: 'acp-gen__step' }, [el('legend', { text: '2. ' + __('Selection', 'affilinode') })]);
		var searchInput = el('input', { type: 'search', class: 'acp-gen__search', id: uid + '-q', placeholder: __('Title, brand, ASIN, EAN or MPN', 'affilinode'), autocomplete: 'off', 'aria-controls': uid + '-hits' });
		var live = el('p', { class: 'acp-gen__live', 'aria-live': 'polite', role: 'status' });
		var hits = el('ul', { class: 'acp-gen__hits', id: uid + '-hits', 'aria-label': __('Search results', 'affilinode') });
		var selection = el('ol', { class: 'acp-gen__selection', 'aria-label': __('Selected products', 'affilinode') });
		var selHint = el('p', { class: 'acp-gen__hint' });
		var searchBox = el('div', { class: 'acp-gen__searchbox' }, [el('label', { for: uid + '-q', text: __('Search product', 'affilinode') }), searchInput, live, hits]);
		var listBox = el('div', { class: 'acp-gen__lists', hidden: true });
		// Neu importieren (#117): Produkte, die noch nicht im Konto sind, direkt hier holen (gemeinsamer Import-Kern)
		var core = w.affilinodeImportCore || null;
		var importBox = null, importToggle, importInput, importBtn, stopBtn, importState, importResult, importCtl = null;
		if (core) {
			importInput = el('input', { type: 'text', id: uid + '-imp', class: 'acp-gen__search', autocomplete: 'off', spellcheck: 'false', placeholder: __('ASIN, EAN/GTIN, MPN, product URL or search term', 'affilinode'), 'aria-describedby': uid + '-imp-hint' });
			importBtn = el('button', { type: 'button', class: 'button', text: __('Import', 'affilinode'), onclick: startImport });
			stopBtn = el('button', { type: 'button', class: 'button', hidden: true, text: __('Stop waiting', 'affilinode'), onclick: stopImport });
			importState = el('p', { class: 'acp-gen__live', role: 'status', 'aria-live': 'polite' });
			importResult = el('div', { class: 'acp-gen__import-result' });
			importBox = el('div', { class: 'acp-gen__import', id: uid + '-import', hidden: true, role: 'group', 'aria-labelledby': uid + '-imp-title' }, [
				el('p', { class: 'acp-gen__import-title', id: uid + '-imp-title', text: __('Import new', 'affilinode') }),
				el('p', { class: 'acp-gen__hint', id: uid + '-imp-hint', text: __('Not in your account yet? affilinode searches the connected shops and creates the product. A multipack is added to its single product, a device with contract becomes a tariff of the device. Each import counts towards the daily quota.', 'affilinode') }),
				el('label', { for: uid + '-imp', text: __('Product to import', 'affilinode') }),
				el('div', { class: 'acp-gen__import-row' }, [importInput, importBtn, stopBtn]),
				importState,
				importResult
			]);
			importToggle = el('button', { type: 'button', class: 'acp-gen__import-toggle', 'aria-expanded': 'false', 'aria-controls': uid + '-import', text: __('Not found? Import a new product', 'affilinode'), onclick: function () { showImport(importBox.hidden, true); } });
			importInput.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); startImport(); } });
			searchBox.appendChild(importToggle);
			searchBox.appendChild(importBox);
		}
		pick.appendChild(searchBox);
		pick.appendChild(listBox);
		pick.appendChild(selHint);
		pick.appendChild(selection);
		// „A vs B“ (#132): passende Partner zum ersten Produkt (gleiche Kategorie, ähnlicher Preis, gemeinsam verglichen)
		var partners = el('div', { class: 'acp-gen__partners', role: 'group', 'aria-label': __('Suggested comparison partners', 'affilinode'), hidden: true });
		var partnersFor = '';
		pick.appendChild(partners);

		// 3. Optionen
		var optionsFs = el('fieldset', { class: 'acp-gen__step' }, [el('legend', { text: '3. ' + __('Options', 'affilinode') })]);
		var optionsBox = el('div', { class: 'acp-gen__options' });
		var identSel = el('select', { id: uid + '-ident', onchange: function () { state.ident = identSel.value; update(); } }, [
			el('option', { value: 'id', text: __('Central ID', 'affilinode') }), el('option', { value: 'asin', text: 'ASIN' }), el('option', { value: 'ean', text: 'EAN' })
		]);
		var identRow = el('div', { class: 'acp-gen__field' }, [el('label', { for: uid + '-ident', text: __('Identifier in the shortcode', 'affilinode') }), identSel]);
		var langSel = el('select', { id: uid + '-locale', onchange: function () { state.locale = langSel.value; update(); } }, [el('option', { value: '', text: __('Language of the post', 'affilinode') + (postLocale ? ' (' + postLocale + ')' : '') })].concat((cfg.languages || []).map(function (l) {
			return el('option', { value: l.locale, text: l.name + ' (' + l.locale + ')' });
		})));
		var countryIn = el('input', { type: 'text', id: uid + '-country', maxlength: '2', pattern: '[A-Za-z]{2}', class: 'acp-gen__short', oninput: function () { state.country = countryIn.value.toUpperCase(); update(); } });
		var renderSel = el('select', { id: uid + '-render', onchange: function () { state.render = renderSel.value; update(); } }, [
			el('option', { value: '', text: __('Default', 'affilinode') }), el('option', { value: 'hybrid', text: 'Hybrid' }), el('option', { value: 'server', text: 'Server' }), el('option', { value: 'ajax', text: 'Ajax' })
		]);
		var trackingHint = el('p', { class: 'acp-gen__hint', hidden: true, text: __('Only letters, digits and hyphens (e.g. myblog-21) – this value is ignored.', 'affilinode') });
		var trackingIn = el('input', { type: 'text', id: uid + '-tracking', maxlength: '100', placeholder: __('e.g. myblog-21', 'affilinode'), autocomplete: 'off', spellcheck: 'false', oninput: function () {
			state.tracking = trackingIn.value.trim();
			trackingHint.hidden = trackingValid(state.tracking);
			update();
		} });
		var trackingRow = el('div', { class: 'acp-gen__field' }, [el('label', { for: uid + '-tracking', text: __('Amazon tracking ID (empty = post or website)', 'affilinode') }), trackingIn, trackingHint]);
		// Sortieren, Filtern, Ausblenden (ADVANCED) – je Ansicht neu befüllt (renderOptions)
		var advBox = el('div', { class: 'acp-gen__options' });
		var advanced = el('details', { class: 'acp-gen__adv' }, [
			el('summary', { text: __('Advanced: sorting, filters, language, country, loading', 'affilinode') }),
			advBox,
			el('div', { class: 'acp-gen__options' }, [
				el('div', { class: 'acp-gen__field' }, [el('label', { for: uid + '-locale', text: __('Language', 'affilinode') }), langSel]),
				el('div', { class: 'acp-gen__field' }, [el('label', { for: uid + '-country', text: __('Country (e.g. AT)', 'affilinode') }), countryIn]),
				el('div', { class: 'acp-gen__field' }, [el('label', { for: uid + '-render', text: __('Render mode', 'affilinode') }), renderSel]),
				trackingRow
			])
		]);
		optionsFs.appendChild(optionsBox);
		optionsFs.appendChild(identRow);
		optionsFs.appendChild(advanced);

		// 4. Ergebnis
		var result = el('fieldset', { class: 'acp-gen__step' }, [el('legend', { text: '4. ' + __('Result', 'affilinode') })]);
		var code = el('textarea', { class: 'acp-gen__code', readonly: true, rows: '2', id: uid + '-code', spellcheck: 'false' });
		var copied = el('span', { class: 'acp-gen__copied', 'aria-live': 'polite' });
		var copyBtn = el('button', { type: 'button', class: 'button button-secondary', onclick: copy, text: __('Copy', 'affilinode') });
		var insertBtn = opts.onInsert ? el('button', { type: 'button', class: 'button button-primary', onclick: function () { if (lastShortcode) { opts.onInsert(lastShortcode); } }, text: __('Insert into post', 'affilinode') }) : null;
		var widths = el('div', { class: 'acp-gen__widths', role: 'group', 'aria-label': __('Preview width', 'affilinode') });
		[['narrow', __('Narrow', 'affilinode')], ['medium', __('Medium', 'affilinode')], ['wide', __('Wide', 'affilinode')]].forEach(function (wd) {
			widths.appendChild(el('button', { type: 'button', class: 'button', 'aria-pressed': wd[0] === 'wide' ? 'true' : 'false', 'data-w': wd[0], text: wd[1], onclick: function () {
				state.width = wd[0];
				widths.querySelectorAll('button').forEach(function (b) { b.setAttribute('aria-pressed', b.getAttribute('data-w') === wd[0] ? 'true' : 'false'); });
				frameWrap.setAttribute('data-width', wd[0]);
			} }));
		});
		var frame = el('iframe', { class: 'acp-gen__frame', sandbox: 'allow-same-origin', title: __('Live preview', 'affilinode'), loading: 'lazy' });
		var frameWrap = el('div', { class: 'acp-gen__framewrap', 'data-width': 'wide' }, [frame]);
		var previewState = el('p', { class: 'acp-gen__hint', 'aria-live': 'polite' });
		result.appendChild(el('label', { for: uid + '-code', text: __('Shortcode', 'affilinode') }));
		result.appendChild(code);
		result.appendChild(el('div', { class: 'acp-gen__actions' }, [copyBtn, insertBtn, copied]));
		result.appendChild(el('div', { class: 'acp-gen__previewbar' }, [el('strong', { text: __('Live preview', 'affilinode') }), widths]));
		result.appendChild(previewState);
		result.appendChild(frameWrap);

		[viewFieldset, pick, optionsFs, result].forEach(function (n) { root.appendChild(n); });

		// ── Verhalten ─────────────────────────────────────────────────────────
		searchInput.addEventListener('input', function () {
			clearTimeout(searchTimer);
			searchTimer = setTimeout(search, 300);
		});
		searchInput.addEventListener('keydown', function (e) {
			if (e.key === 'ArrowDown') { var first = hits.querySelector('button'); if (first) { e.preventDefault(); first.focus(); } }
		});
		hits.addEventListener('keydown', function (e) {
			var btns = [].slice.call(hits.querySelectorAll('button')), i = btns.indexOf(d.activeElement);
			if (e.key === 'ArrowDown' && i < btns.length - 1) { e.preventDefault(); btns[i + 1].focus(); }
			if (e.key === 'ArrowUp') { e.preventDefault(); (i > 0 ? btns[i - 1] : searchInput).focus(); }
			if ((e.key === 'Enter' || e.key === ' ') && i >= 0) { e.preventDefault(); btns[i].click(); }
		});

		function search() {
			var q = searchInput.value.trim();
			if (q.length < 2) { hits.innerHTML = ''; live.textContent = ''; return; }
			live.textContent = __('Searching …', 'affilinode');
			var params = 'q=' + encodeURIComponent(q) + '&limit=20' + (state.locale || postLocale ? '&locale=' + encodeURIComponent(state.locale || postLocale) : '') + (opts.postId || cfg.postId ? '&post_id=' + (opts.postId || cfg.postId) : '');
			// Nur die letzte Suche zählt: laufende Anfrage abbrechen, damit schnelles Tippen den Server nicht mit
			// parallelen Suchen überlastet (Shared Hosting: wenige PHP-Prozesse), und ein Ergebnis aus dem Cache nehmen.
			if (searchCtl) { var old = searchCtl; searchCtl = null; old.abort(); }
			if (searchCache[params]) { showHits(searchCache[params], q); return; }
			var ctl = searchCtl = w.AbortController ? new AbortController() : null;
			api('search?' + params, { signal: ctl ? ctl.signal : undefined }).then(function (res) {
				if (ctl !== searchCtl) { return; }
				searchCtl = null;
				searchCache[params] = res;
				showHits(res, q);
			}).catch(function (err) {
				if (ctl !== searchCtl) { return; }
				searchCtl = null;
				live.textContent = __('Search failed:', 'affilinode') + ' ' + (err && err.name === 'AbortError' ? __('The search took too long. Please try again.', 'affilinode') : err.message);
			});
		}

		function showHits(res, q) {
			hits.innerHTML = '';
			(res.hits || []).forEach(function (h) { hits.appendChild(hitItem(h)); });
			var n = (res.hits || []).length;
			/* translators: %d: number of search results */
			live.textContent = sprintf(_n('%d result', '%d results', n, 'affilinode'), n);
			// Nichts im Konto: gleich den Import anbieten, mit dem Suchtext vorbelegt (Fokus bleibt in der Suche)
			if (!n && core) {
				live.textContent = __('Nothing found in your account – you can import the product below.', 'affilinode');
				if (!importCtl) { importInput.value = q; }
				showImport(true, false);
			}
		}

		// ── Neu importieren (#117) ───────────────────────────────────────────
		function showImport(show, focus) {
			importBox.hidden = !show;
			importToggle.setAttribute('aria-expanded', show ? 'true' : 'false');
			if (show && !importInput.value) { importInput.value = searchInput.value.trim(); }
			if (show && focus) { importInput.focus(); }
		}

		function setImporting(on) {
			var hadFocus = d.activeElement === stopBtn;
			importBtn.disabled = on;
			stopBtn.hidden = !on;
			if (!on && hadFocus) { importBtn.focus(); }
		}

		function startImport() {
			var line = importInput.value.trim();
			if (importCtl) { return; }
			if (line.length < 2) { importState.textContent = __('Please enter an ASIN, EAN, MPN, product URL or search term.', 'affilinode'); importInput.focus(); return; }
			importCtl = w.AbortController ? new AbortController() : { signal: undefined, abort: function () {} };
			var ctl = importCtl;
			importResult.innerHTML = '';
			setImporting(true);
			importState.textContent = __('Import started – affilinode is searching the shops. You can keep working in the meantime.', 'affilinode');
			core.run(line, {
				signal: ctl.signal,
				onUpdate: function (r) { if (ctl === importCtl && !core.isFinal(r.status)) { importState.textContent = statusText(r.status); } }
			}).then(function (res) {
				if (ctl !== importCtl) { return; }
				importDone();
				if (res.watching) { importState.textContent = core.i18n.stillRunning; return; }
				handleRequest(res.request);
			}).catch(function (err) {
				if (ctl !== importCtl) { return; }
				importDone();
				importState.textContent = core.isAbort(err)
					? __('Stopped waiting. The import keeps running in the background – the result appears under affilinode → Product import → Open choices.', 'affilinode')
					: __('Import failed:', 'affilinode') + ' ' + core.errorText(err);
			});
		}

		function stopImport() {
			if (!importCtl) { return; }
			var ctl = importCtl;
			ctl.abort();
			if (!w.AbortController) {
				// Ohne AbortController: nicht mehr zusehen, die laufende Anfrage endet von selbst
				importDone();
				importState.textContent = __('Stopped waiting. The import keeps running in the background – the result appears under affilinode → Product import → Open choices.', 'affilinode');
			}
		}

		function importDone() { importCtl = null; setImporting(false); }

		function statusText(status) {
			var t = core.i18n;
			return ({ queued: t.queued, searching: t.searching, selecting: t.selecting }[status] || t.running) + ' …';
		}

		/** Endzustand eines Auftrags: übernehmen, Auswahl zeigen oder verständlich sagen, warum nicht. */
		function handleRequest(r) {
			var t = core.i18n;
			importResult.innerHTML = '';
			if (r.status === 'completed' && r.productId) { adopt(r); return; }
			if (r.status === 'needs_selection') {
				importState.textContent = __('Choice needed: several matches fit equally well. Pick the right one – a multipack is added to its single product.', 'affilinode');
				var list = el('div', { role: 'group', 'aria-label': __('Matches to choose from', 'affilinode') });
				core.renderCandidates(list, r, { onDone: handleRequest });
				var none = el('button', { type: 'button', class: 'button-link', text: t.reject, onclick: function () {
					none.disabled = true;
					core.reject(r.id).then(function () { importResult.innerHTML = ''; importState.textContent = t.rejected; importInput.focus(); })
						.catch(function (err) { none.disabled = false; importState.textContent = core.errorText(err); });
				} });
				importResult.appendChild(list);
				importResult.appendChild(none);
				return;
			}
			var label = r.status === 'not_found' ? t.notFound : (r.status === 'rejected' ? t.rejected : t.failed);
			importState.textContent = label + (r.error ? ': ' + r.error : '');
		}

		/**
		 * Fertiges Produkt sofort auswählen – Shortcode und Vorschau nutzen die neue ID. Bei einem 2er-Pack ist das
		 * das Einzelprodukt, bei Gerät + Tarif das Gerät (dazu der Vorschlag „Gerät + Tarife“).
		 */
		function adopt(r) {
			var info = core.outcome(r);
			var loc = state.locale || postLocale;
			importState.textContent = __('Imported – loading the product …', 'affilinode');
			api('titles?ids=' + encodeURIComponent(info.productId) + (loc ? '&locale=' + encodeURIComponent(loc) : ''))
				.then(function (res) { return (res.titles || {})[info.productId] || ''; }, function () { return ''; })
				.then(function (title) {
					var hit = { id: info.productId, title: title || info.productId, identifiers: [] };
					var v = state.view;
					if (v.select === 'one' || v.select === 'many') { choose(hit); }
					/* translators: 1: number of items in the pack, 2: product title */
					var msg = info.kind === 'pack' ? sprintf(__('%1$d-pack of “%2$s”: the multipack was added as an offer of the single product, which is now selected.', 'affilinode'), info.packCount || 2, hit.title)
						/* translators: %s: product title of the device */
						: info.kind === 'tariff' ? sprintf(__('Tariff for “%s”: the offer with contract was added to the device, which is now selected.', 'affilinode'), hit.title)
						/* translators: %s: product title */
						: sprintf(__('“%s” is imported and selected.', 'affilinode'), hit.title);
					importState.textContent = msg;
					importInput.value = '';
					if ((info.kind === 'tariff' || info.tariffOffers) && v.id !== 'tariffs') {
						importResult.appendChild(el('button', { type: 'button', class: 'button acp-gen__suggest', text: __('Use the box “Device + tariffs”', 'affilinode'), onclick: function () {
							var tile = d.getElementById(uid + '-v-tariffs');
							if (tile) { tile.checked = true; setView(VIEWS.filter(function (x) { return x.id === 'tariffs'; })[0]); tile.focus(); }
							importResult.innerHTML = '';
						} }));
					}
				});
		}

		function ident(h, type) {
			var found = (h.identifiers || []).filter(function (x) { return x.type === type; })[0];
			return found ? found.value : '';
		}

		function hitItem(h) {
			var status = h.status === 'discontinued' ? __('Discontinued', 'affilinode') : (h.status === 'unavailable' ? __('Unavailable', 'affilinode') : '');
			var ids = [['ASIN', ident(h, 'asin')], ['EAN', ident(h, 'gtin')]].filter(function (x) { return x[1]; }).map(function (x) { return x[0] + ' ' + x[1]; }).join(' · ');
			var img = h.image && h.image.url ? el('img', { src: h.image.url, alt: '', width: '48', height: '48', loading: 'lazy' }) : el('span', { class: 'acp-gen__noimg' });
			var chosen = state.selected.some(function (s) { return s.id === h.id; });
			return el('li', {}, [el('button', { type: 'button', class: 'acp-gen__hit', 'data-id': h.id, 'aria-pressed': chosen ? 'true' : 'false', onclick: function () { choose(h); } }, [
				img,
				el('span', { class: 'acp-gen__hit-main' }, [
					el('span', { class: 'acp-gen__hit-title', text: h.title }),
					el('span', { class: 'acp-gen__hit-meta', text: [h.brand, h.productType && h.productType.label, ids].filter(Boolean).join(' · ') })
				]),
				el('span', { class: 'acp-gen__hit-side' }, [
					el('span', { class: 'acp-gen__hit-price', text: h.bestPrice ? h.bestPrice.formatted : '–' }),
					el('span', { class: 'acp-gen__hit-offers', /* translators: %d: number of offers */ text: sprintf(_n('%d offer', '%d offers', h.offerCount || 0, 'affilinode'), h.offerCount || 0) }),
					status ? el('span', { class: 'acp-gen__status', text: status }) : null
				])
			])]);
		}

		function choose(h) {
			if (state.view.select === 'one') {
				state.selected = [h];
			} else if (!state.selected.some(function (s) { return s.id === h.id; })) {
				if (state.selected.length >= state.view.max) { /* translators: %d: maximum number of products */ selHint.textContent = sprintf(__('At most %d products.', 'affilinode'), state.view.max); return; }
				state.selected.push(h);
			}
			hits.querySelectorAll('.acp-gen__hit').forEach(function (b) { b.setAttribute('aria-pressed', state.selected.some(function (s) { return s.id === b.getAttribute('data-id'); }) ? 'true' : 'false'); });
			renderSelection();
			update();
		}

		function renderSelection() {
			selection.innerHTML = '';
			state.selected.forEach(function (h, i) {
				var many = state.view.select === 'many';
				selection.appendChild(el('li', { class: 'acp-gen__sel' }, [
					el('span', { class: 'acp-gen__sel-title', text: h.title }),
					many ? el('button', { type: 'button', class: 'button button-small', 'aria-label': __('Move up:', 'affilinode') + ' ' + h.title, disabled: i === 0, onclick: function () { move(i, -1); }, text: '↑' }) : null,
					many ? el('button', { type: 'button', class: 'button button-small', 'aria-label': __('Move down:', 'affilinode') + ' ' + h.title, disabled: i === state.selected.length - 1, onclick: function () { move(i, 1); }, text: '↓' }) : null,
					el('button', { type: 'button', class: 'button button-small', 'aria-label': __('Remove:', 'affilinode') + ' ' + h.title, onclick: function () { state.selected.splice(i, 1); renderSelection(); update(); }, text: '✕' })
				]));
			});
			var v = state.view;
			/* translators: 1: minimum, 2: maximum number of products */
			selHint.textContent = v.select === 'many' ? sprintf(__('Multiple choice: %1$d–%2$d products, change the order with ↑/↓.', 'affilinode'), v.min, v.max) : '';
			suggestPartners();
		}

		/** „A vs B“ (#132): nach dem ersten Produkt Partner vorschlagen (ein Klick fügt hinzu). */
		function suggestPartners() {
			var first = state.view.id === 'versus' && state.selected.length === 1 ? state.selected[0].id : '';
			if (!first) { partners.hidden = true; partners.innerHTML = ''; partnersFor = ''; return; }
			if (first === partnersFor) { return; }
			partnersFor = first;
			partners.hidden = false;
			partners.innerHTML = '';
			partners.appendChild(el('p', { class: 'acp-gen__hint', text: __('Loading suggestions …', 'affilinode') }));
			var loc = state.locale || postLocale;
			api('versus-suggestions?product=' + encodeURIComponent(first) + (loc ? '&locale=' + encodeURIComponent(loc) : '')).then(function (res) {
				if (partnersFor !== first) { return; }
				partners.innerHTML = '';
				var list = (res.suggestions || []).filter(function (s) { return s.products && s.products.length > 1; });
				if (!list.length) { partners.appendChild(el('p', { class: 'acp-gen__hint', text: __('No suggestions for this product yet.', 'affilinode') })); return; }
				partners.appendChild(el('p', { class: 'acp-gen__hint', text: __('Suggested comparison partners (same category, similar price, compared together):', 'affilinode') }));
				list.slice(0, 5).forEach(function (s) {
					var other = s.products.filter(function (p) { return p.id !== first; })[0] || s.products[1];
					partners.appendChild(el('button', { type: 'button', class: 'button button-small acp-gen__partner', text: '+ ' + other.title, onclick: function () { choose({ id: other.id, title: other.title, identifiers: [] }); } }));
				});
			}).catch(function () {
				if (partnersFor !== first) { return; }
				partners.innerHTML = '';
				partners.appendChild(el('p', { class: 'acp-gen__hint', text: __('Suggestions are unavailable right now.', 'affilinode') }));
			});
		}

		function move(i, dir) {
			var j = i + dir, item = state.selected[i];
			state.selected[i] = state.selected[j];
			state.selected[j] = item;
			renderSelection();
			var btn = selection.querySelectorAll('li')[j].querySelectorAll('button')[dir < 0 ? 0 : 1];
			(btn && !btn.disabled ? btn : selection.querySelectorAll('li')[j].querySelector('button:not([disabled])')).focus();
			update();
		}

		function loadLists() {
			listBox.innerHTML = '';
			listBox.appendChild(el('p', { class: 'acp-gen__hint', text: __('Loading lists …', 'affilinode') }));
			api('lists').then(function (res) {
				listBox.innerHTML = '';
				var name = uid + '-list';
				var group = el('div', { role: 'radiogroup', 'aria-label': __('Choose a list', 'affilinode'), class: 'acp-gen__listgroup' });
				(res.lists || []).forEach(function (l) {
					var id = name + '-' + l.id.replace(/[^a-z0-9_-]/gi, '');
					group.appendChild(el('label', { class: 'acp-gen__listitem', for: id }, [
						el('input', { type: 'radio', name: name, id: id, value: l.id, checked: state.list && state.list.id === l.id, onchange: function () { state.list = l; update(); } }),
						el('span', { class: 'acp-gen__hit-title', text: l.title || l.id }),
						el('span', { class: 'acp-gen__hit-meta', /* translators: %d: number of list entries */ text: l.id + ' · ' + sprintf(_n('%d entry', '%d entries', l.itemCount, 'affilinode'), l.itemCount) })
					]));
				});
				listBox.appendChild(group);
			}).catch(function (err) { listBox.innerHTML = ''; listBox.appendChild(el('p', { class: 'acp-gen__hint', text: __('Lists could not be loaded:', 'affilinode') + ' ' + err.message })); });
		}

		function loadViews() {
			listBox.innerHTML = '';
			listBox.appendChild(el('p', { class: 'acp-gen__hint', text: __('Loading category views …', 'affilinode') }));
			api('views').then(function (res) {
				listBox.innerHTML = '';
				var name = uid + '-view';
				var views = res.views || [];
				if (!views.length) { listBox.appendChild(el('p', { class: 'acp-gen__hint', text: __('There are no category views yet.', 'affilinode') })); return; }
				var group = el('div', { role: 'radiogroup', 'aria-label': __('Choose a category view', 'affilinode'), class: 'acp-gen__listgroup' });
				views.forEach(function (view) {
					var id = name + '-' + String(view.key).replace(/[^a-z0-9_-]/gi, '');
					group.appendChild(el('label', { class: 'acp-gen__listitem', for: id }, [
						el('input', { type: 'radio', name: name, id: id, value: view.key, checked: state.list && state.list.id === view.key, onchange: function () { state.list = { id: view.key }; update(); } }),
						el('span', { class: 'acp-gen__hit-title', text: view.label || view.key }),
						el('span', { class: 'acp-gen__hit-meta', text: view.key + (view.productTypeKey ? ' · ' + view.productTypeKey : '') })
					]));
				});
				listBox.appendChild(group);
			}).catch(function (err) { listBox.innerHTML = ''; listBox.appendChild(el('p', { class: 'acp-gen__hint', text: __('Category views could not be loaded:', 'affilinode') + ' ' + err.message })); });
		}

		function loadCategories() {
			listBox.innerHTML = '';
			listBox.appendChild(el('p', { class: 'acp-gen__hint', text: __('Loading categories …', 'affilinode') }));
			api('categories').then(function (res) {
				listBox.innerHTML = '';
				var cats = res.categories || [];
				listBox.appendChild(el('p', { class: 'acp-gen__hint', text: __('Tick categories – without a selection, deals come from all categories.', 'affilinode') }));
				if (!cats.length) { return; }
				var name = uid + '-cat';
				var group = el('div', { role: 'group', 'aria-label': __('Choose categories', 'affilinode'), class: 'acp-gen__listgroup' });
				cats.forEach(function (cat) {
					var id = name + '-' + String(cat.key).replace(/[^a-z0-9_-]/gi, '');
					group.appendChild(el('label', { class: 'acp-gen__listitem', for: id }, [
						el('input', { type: 'checkbox', id: id, value: cat.key, checked: state.types.indexOf(cat.key) >= 0, onchange: function (e) {
							state.types = state.types.filter(function (k) { return k !== cat.key; });
							if (e.target.checked) { state.types.push(cat.key); }
							update();
						} }),
						el('span', { class: 'acp-gen__hit-title', text: (cat.parentKey ? '– ' : '') + (cat.label || cat.key) }),
						el('span', { class: 'acp-gen__hit-meta', /* translators: %d: number of products */ text: cat.key + ' · ' + sprintf(_n('%d product', '%d products', cat.count, 'affilinode'), cat.count) })
					]));
				});
				listBox.appendChild(group);
			}).catch(function (err) { listBox.innerHTML = ''; listBox.appendChild(el('p', { class: 'acp-gen__hint', text: __('Categories could not be loaded:', 'affilinode') + ' ' + err.message })); });
		}

		function setView(v) {
			var prev = state.view;
			state.view = v;
			state.opts = {};
			if (v.select === 'one' && state.selected.length > 1) { state.selected = state.selected.slice(0, 1); }
			// „A vs B“ (#132): höchstens drei Produkte
			if (v.select === 'many' && v.max && state.selected.length > v.max) { state.selected = state.selected.slice(0, v.max); }
			// Tarifrechner: keine Produkt- oder Listenauswahl; Liste und Sicht: Auswahl statt Produktsuche
			var none = v.select === 'none' || v.select === 'table' || v.select === 'free' || v.select === 'advisor';
			var picked = v.select === 'list' || v.select === 'view' || v.select === 'categories';
			searchBox.hidden = picked || none;
			selection.hidden = picked || none;
			listBox.hidden = !picked;
			identRow.hidden = picked || none;
			// Textlink und Einzelfeld werden immer mit der Seite ausgegeben – keine Wahl des Lademodus
			var inline = v.tag === 'affilinode_link' || v.tag === 'affilinode_field';
			renderSel.parentNode.hidden = inline;
			if (inline) { state.render = ''; renderSel.value = ''; }
			// Preisverlauf, Preisalarm und Rechner haben keine Affiliate-Links – keine Tracking-ID
			trackingRow.hidden = !trackingFor(v);
			if (v.select !== prev.select && picked) { state.list = null; }
			if (v.select === 'list' && prev.select !== 'list') { loadLists(); }
			if (v.select === 'view' && prev.select !== 'view') { loadViews(); }
			if (v.select === 'categories' && prev.select !== 'categories') { loadCategories(); }
			renderOptions();
			renderSelection();
			update();
		}

		function renderOptions() {
			optionsBox.innerHTML = '';
			advBox.innerHTML = '';
			var list = OPTIONS[state.view.id] || [];
			var adv = ADVANCED[state.view.id] || [];
			if (!list.length) { optionsBox.appendChild(el('p', { class: 'acp-gen__hint', text: __('No further options for this view.', 'affilinode') })); }
			advBox.hidden = !adv.length;
			list.forEach(function (o) { optionsBox.appendChild(optionField(o)); });
			adv.forEach(function (o) { advBox.appendChild(optionField(o)); });
		}

		function optionField(o) {
			var id = uid + '-o-' + o[0], input;
			if (o[1] === 'select') {
				input = el('select', { id: id }, o[4].map(function (c) { return el('option', { value: c[0], text: c[1], selected: c[0] === o[2] }); }));
			} else {
				input = el('input', { id: id, type: o[1], value: o[2], min: o[1] === 'number' ? '0' : null, max: o[1] === 'number' ? (o[0] === 'min_discount' ? '95' : '50') : null, class: o[1] === 'number' ? 'acp-gen__short' : null });
			}
			input.addEventListener(o[1] === 'select' ? 'change' : 'input', function () { state.opts[o[0]] = input.value; update(); });
			return el('div', { class: 'acp-gen__field' }, [el('label', { for: id, text: o[3] }), input]);
		}

		function quote(v) { return String(v).replace(/["[\]]/g, ''); }

		function build() {
			var v = state.view, attrs = [];
			if (v.select === 'none') {
				// Schlüssel immer ausgeben – auch der erste (Standard) gehört in den Shortcode
				var calcKey = state.opts.key !== undefined ? state.opts.key : ((cfg.calculators || [])[0] || {}).key;
				if (!calcKey) { return ''; }
				attrs.push(['key', calcKey]);
			} else if (v.select === 'table') {
				// ID der gespeicherten Vergleichstabelle (UUID aus dem Dashboard)
				var tableId = String(state.opts.table || '').trim().toLowerCase();
				if (!/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/.test(tableId)) { return ''; }
				attrs.push(['table', tableId]);
			} else if (v.select === 'advisor') {
				// ID des Produktberaters (UUID aus dem Dashboard)
				var advisorId = String(state.opts.id || '').trim().toLowerCase();
				if (!/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/.test(advisorId)) { return ''; }
				attrs.push(['id', advisorId]);
			} else if (v.select === 'list') {
				if (!state.list) { return ''; }
				attrs.push(['id', state.list.id]);
			} else if (v.select === 'view') {
				if (!state.list) { return ''; }
				attrs.push(['view', state.list.id]);
			} else if (v.select === 'categories') {
				if (state.types.length) { attrs.push(['type', state.types.join(',')]); }
			} else if (v.select === 'free') {
				// Produktsuche: nur Optionen, keine Produkte
			} else {
				if (state.selected.length < (v.min === undefined ? 1 : v.min)) { return ''; }
				var key = state.ident, values = state.selected.map(function (h) {
					var alt = key === 'asin' ? ident(h, 'asin') : (key === 'ean' ? ident(h, 'gtin') : '');
					return alt ? { k: key, v: alt } : { k: 'id', v: h.id };
				});
				// Eigener Attributname (Kompatibilitäts-Check: product)
				var name = v.attr || (v.select === 'many' ? 'ids' : 'id');
				if (values.length === 0) {
					// Vergleichswähler ohne Vorauswahl
				} else if (values.every(function (x) { return x.k === key && key !== 'id'; })) {
					attrs.push([key, values.map(function (x) { return x.v; }).join(',')]);
				} else {
					attrs.push([name, values.map(function (x) { return x.k === 'id' ? x.v : (x.k === 'ean' ? 'gtin:' : 'asin:') + x.v; }).join(',')]);
				}
			}
			// Eigene Vorlage ersetzt das Layout der Kachel (template steht dann aus den Optionen im Shortcode)
			var custom = isCustom(state.opts.template);
			if (!custom && v.template && v.template !== 'box' && v.tag === 'affilinode_product') { attrs.push(['template', v.template]); }
			if (!custom && v.tag === 'affilinode_list' && v.template === 'list') { attrs.push(['template', 'list']); }
			if (v.id === 'field') { attrs.push(['field', state.opts.field || 'price']); }
			(OPTIONS[v.id] || []).concat(ADVANCED[v.id] || []).forEach(function (o) {
				if (v.select === 'none' && o[0] === 'key') { return; }
				if (v.select === 'table' && o[0] === 'table') { return; }
				if (v.select === 'advisor' && o[0] === 'id') { return; }
				if (v.id === 'field' && o[0] === 'field') { return; }
				var val = state.opts[o[0]];
				if (val !== undefined && String(val) !== String(o[2]) && !(o[1] === 'text' && !val)) { attrs.push([o[0], val]); }
			});
			if (state.locale && state.locale !== postLocale) { attrs.push(['locale', state.locale]); }
			if (/^[A-Z]{2}$/.test(state.country)) { attrs.push(['country', state.country]); }
			if (state.render) { attrs.push(['render', state.render]); }
			if (state.tracking && trackingFor(v) && trackingValid(state.tracking)) { attrs.push(['tracking', state.tracking]); }
			return '[' + v.tag + attrs.map(function (a) { return ' ' + a[0] + '="' + quote(a[1]) + '"'; }).join('') + ']';
		}

		function update() {
			var sc = build();
			lastShortcode = sc;
			code.value = sc || '';
			code.placeholder = __('Please make a selection first.', 'affilinode');
			copyBtn.disabled = !sc;
			if (insertBtn) { insertBtn.disabled = !sc; }
			clearTimeout(previewTimer);
			if (!sc) { previewState.textContent = ''; frame.removeAttribute('src'); return; }
			previewTimer = setTimeout(function () { preview(sc); }, 400);
		}

		function preview(sc) {
			// Die Vorschau-Seite rendert der Server (Preview, Nonce in der Adresse) und lädt die Stile des Frontends selbst.
			if (!cfg.preview) { return; }
			previewState.textContent = __('Loading preview …', 'affilinode');
			var query = '&shortcode=' + encodeURIComponent(sc) + '&locale=' + encodeURIComponent(state.locale || postLocale || '') + '&post_id=' + encodeURIComponent(opts.postId || cfg.postId || 0);
			frame.onload = function () { if (sc === lastShortcode) { previewState.textContent = ''; } };
			frame.src = cfg.preview + query;
		}

		function copy() {
			if (!lastShortcode) { return; }
			var done = function () { copied.textContent = __('Copied', 'affilinode'); setTimeout(function () { copied.textContent = ''; }, 2000); };
			if (w.navigator.clipboard && w.isSecureContext) {
				w.navigator.clipboard.writeText(lastShortcode).then(done, fallback);
			} else { fallback(); }
			function fallback() { code.focus(); code.select(); try { d.execCommand('copy'); done(); } catch { copied.textContent = __('Please copy manually (Ctrl+C).', 'affilinode'); } }
		}

		setView(initial);
		// Markierter Text aus dem Absatz wird zum Linktext bzw. eigenen Titel
		var preset = opts.text ? d.getElementById(uid + '-o-text') : null;
		if (preset) {
			preset.value = String(opts.text);
			state.opts.text = preset.value;
			update();
		}
		// stop(): laufenden Import nicht mehr verfolgen (Dialog geschlossen) – der Auftrag läuft serverseitig weiter
		return { build: build, state: state, stop: function () { if (importCtl) { importCtl.abort(); importCtl = null; } } };
	}

	// ── Modal ───────────────────────────────────────────────────────────────
	var dialog;
	function open(opts) {
		opts = opts || {};
		var returnFocus = d.activeElement;
		if (dialog) { dialog.remove(); }
		var body = el('div', { class: 'acp-gen-dialog__body' });
		var close = el('button', { type: 'button', class: 'acp-gen-dialog__close', 'aria-label': __('Close', 'affilinode'), text: '✕', onclick: function () { dialog.close(); } });
		dialog = el('dialog', { class: 'acp-gen-dialog', 'aria-labelledby': 'acp-gen-dialog-title' }, [
			el('div', { class: 'acp-gen-dialog__head' }, [el('h2', { id: 'acp-gen-dialog-title', text: __('affilinode – Shortcode generator', 'affilinode') }), close]),
			body
		]);
		d.body.appendChild(dialog);
		var mounted = mount(body, {
			postId: opts.postId, locale: opts.locale, view: opts.view, text: opts.text,
			onInsert: opts.onInsert ? function (sc) { opts.onInsert(sc); dialog.close(); } : null
		});
		dialog.addEventListener('close', function () { mounted.stop(); dialog.remove(); dialog = null; if (returnFocus && returnFocus.focus) { returnFocus.focus(); } });
		// Fokusfalle (zusätzlich zur Inertheit von showModal); Escape schließt (auch ohne native Unterstützung).
		dialog.addEventListener('keydown', function (e) {
			if (e.key === 'Escape') { e.preventDefault(); dialog.close(); return; }
			if (e.key !== 'Tab') { return; }
			var f = [].slice.call(dialog.querySelectorAll('button:not([disabled]),input:not([disabled]):not([type=hidden]),select,textarea,summary,[tabindex]:not([tabindex="-1"])')).filter(function (n) { return n.offsetParent !== null; });
			if (!f.length) { return; }
			if (e.shiftKey && d.activeElement === f[0]) { e.preventDefault(); f[f.length - 1].focus(); } else if (!e.shiftKey && d.activeElement === f[f.length - 1]) { e.preventDefault(); f[0].focus(); }
		});
		if (dialog.showModal) { dialog.showModal(); } else { dialog.setAttribute('open', ''); }
		var first = dialog.querySelector('input[type=radio]:checked');
		if (first) { first.focus(); }
	}

	// Klassischer Editor: Button neben „Dateien hinzufügen“.
	d.addEventListener('click', function (e) {
		var btn = e.target && e.target.closest ? e.target.closest('.acp-gen-open') : null;
		if (!btn) { return; }
		e.preventDefault();
		open({ postId: cfg.postId, onInsert: function (sc) {
			if (typeof w.send_to_editor === 'function') { w.send_to_editor(sc); }
		} });
	});

	w.affilinodeGenerator = { mount: mount, open: open, views: VIEWS };
})(window, document);
