/**
 * affilinode – Textlink und Einzelfeld im Fließtext des Block-Editors (wp.richText ohne Build-Schritt).
 *
 * In der Format-Leiste eines Absatzes (Pfeil „Mehr“) steht „affilinode-Link“: Er öffnet den Shortcode-Generator mit
 * der Ansicht „Textlink“, der markierte Text wird zum Linktext. Eingefügt wird der Shortcode an Stelle der Markierung,
 * z. B. [affilinode_link id="…" text="dieser Router"] – die Ausgabe rendert der Server wie jeden Shortcode.
 *
 * Das Format selbst wird nie angewendet; es ist nur der Platz für den Knopf (übliches Muster für Einfüge-Knöpfe).
 */
(function (wp) {
	'use strict';
	if (!wp || !wp.richText || !wp.blockEditor || !wp.element) { return; }
	var el = wp.element.createElement, __ = wp.i18n.__;
	var rt = wp.richText;
	var Button = wp.blockEditor.RichTextToolbarButton;
	var NAME = 'affilinode/inline';
	if (!Button || (rt.getFormatType && rt.getFormatType(NAME))) { return; }

	rt.registerFormatType(NAME, {
		title: __('affilinode link', 'affilinode'),
		tagName: 'span',
		className: 'acp-inline-sc',
		edit: function (props) {
			function open() {
				if (!window.affilinodeGenerator) { return; }
				var value = props.value;
				var selected = value.start !== value.end ? rt.getTextContent(rt.slice(value)).trim() : '';
				var postId = wp.data && wp.data.select('core/editor') ? wp.data.select('core/editor').getCurrentPostId() : 0;
				window.affilinodeGenerator.open({
					postId: postId,
					view: 'link',
					text: selected,
					onInsert: function (shortcode) { props.onChange(rt.insert(value, shortcode)); }
				});
			}
			return el(Button, {
				icon: 'cart',
				title: __('affilinode link', 'affilinode'),
				onClick: open,
				isActive: false
			});
		}
	});
})(window.wp);
