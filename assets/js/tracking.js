/*
 * affilinode – Feld „Amazon-Tracking-ID“ in der Seitenleiste „Beitrag“ des Block-Editors (TrackingId.php).
 *
 * Schreibt die Beitrags-Meta _affilinode_tracking über den Editor-Store; gespeichert wird mit dem Beitrag.
 * Ungültige Werte zeigt das Feld sofort an – beim Rendern zählen sie nicht.
 */
(function (w) {
	'use strict';
	var wp = w.wp;
	if (!wp || !wp.plugins || !wp.element || !wp.data || !wp.components || !wp.data.useSelect) { return; }
	var el = wp.element.createElement;
	var c = wp.components;
	var cfg = w.affilinodeTracking || {};
	var t = cfg.texts || {};
	var META = cfg.meta || '_affilinode_tracking';
	var PATTERN = new RegExp(cfg.pattern || '^[A-Za-z0-9][A-Za-z0-9-]*[A-Za-z0-9]$');
	var MAX = cfg.max || 64;
	var Panel = (wp.editor && wp.editor.PluginDocumentSettingPanel) || (wp.editPost && wp.editPost.PluginDocumentSettingPanel);
	if (!Panel) { return; }

	function TrackingPanel() {
		var meta = wp.data.useSelect(function (select) { return select('core/editor').getEditedPostAttribute('meta') || {}; }, []);
		var editPost = wp.data.useDispatch('core/editor').editPost;
		// Ohne Meta im REST-Schema (Beitragstyp ohne „custom-fields“) gibt es nichts zu bearbeiten.
		if (!Object.prototype.hasOwnProperty.call(meta, META)) { return null; }
		var value = typeof meta[META] === 'string' ? meta[META] : '';
		var trimmed = value.trim();
		var invalid = trimmed !== '' && (trimmed.length > MAX || !PATTERN.test(trimmed));
		return el(Panel, { name: 'affilinode-tracking', title: t.title || 'affilinode' }, [
			el(c.TextControl, {
				key: 'i',
				label: t.label || '',
				value: value,
				placeholder: t.placeholder || '',
				help: t.help || '',
				autoComplete: 'off',
				spellCheck: false,
				onChange: function (next) { var patch = {}; patch[META] = next; editPost({ meta: patch }); },
			}),
			invalid ? el(c.Notice, { key: 'n', status: 'warning', isDismissible: false }, t.invalid || '') : null,
		]);
	}

	wp.plugins.registerPlugin('affilinode-tracking', { render: TrackingPanel, icon: 'cart' });
})(window);
