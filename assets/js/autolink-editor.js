/*
 * affilinode – Schalter „Keine automatischen Links in diesem Beitrag“ in der Seitenleiste „Beitrag“ des
 * Block-Editors (Autolink.php).
 *
 * Schreibt die Beitrags-Meta _affilinode_autolink_off über den Editor-Store; gespeichert wird mit dem Beitrag.
 */
(function (w) {
	'use strict';
	var wp = w.wp;
	if (!wp || !wp.plugins || !wp.element || !wp.data || !wp.components || !wp.data.useSelect) { return; }
	var el = wp.element.createElement;
	var c = wp.components;
	var cfg = w.affilinodeAutolink || {};
	var t = cfg.texts || {};
	var META = cfg.meta || '_affilinode_autolink_off';
	var Panel = (wp.editor && wp.editor.PluginDocumentSettingPanel) || (wp.editPost && wp.editPost.PluginDocumentSettingPanel);
	if (!Panel) { return; }

	function AutolinkPanel() {
		var meta = wp.data.useSelect(function (select) { return select('core/editor').getEditedPostAttribute('meta') || {}; }, []);
		var editPost = wp.data.useDispatch('core/editor').editPost;
		// Ohne Meta im REST-Schema (Beitragstyp ohne „custom-fields“) gibt es nichts zu bearbeiten.
		if (!Object.prototype.hasOwnProperty.call(meta, META)) { return null; }
		return el(Panel, { name: 'affilinode-autolink', title: t.title || 'affilinode' }, [
			el(c.CheckboxControl, {
				key: 'c',
				label: t.label || '',
				help: t.help || '',
				checked: !!meta[META],
				onChange: function (next) { var patch = {}; patch[META] = !!next; editPost({ meta: patch }); },
			}),
		]);
	}

	wp.plugins.registerPlugin('affilinode-autolink', { render: AutolinkPanel, icon: 'admin-links' });
})(window);
