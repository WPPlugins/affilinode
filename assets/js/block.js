/**
 * affilinode – Block „affilinode“ (wp.blocks ohne Build-Schritt).
 * Speichert den Shortcode als Attribut; die Ausgabe rendert der Server (render_callback).
 *
 * Bis 0.29 hieß der Block „affiliate-central/shortcode“. Der alte Name bleibt registriert (nicht im Inserter),
 * damit vorhandene Beiträge weiter bearbeitet werden können, und lässt sich in den neuen Block umwandeln.
 */
(function (wp) {
	'use strict';
	if (!wp || !wp.blocks) { return; }
	var el = wp.element.createElement, __ = wp.i18n.__;
	var be = wp.blockEditor, cmp = wp.components, SSR = wp.serverSideRender;
	var NAME = 'affilinode/shortcode', LEGACY = 'affiliate-central/shortcode';

	function settings(name, current) {
		return {
			apiVersion: 3,
			title: __('affilinode', 'affilinode'),
			description: __('Product box, list, price comparison, price history, product comparison or spare parts via the shortcode generator.', 'affilinode'),
			category: 'widgets',
			icon: 'cart',
			keywords: ['affiliate', 'produkt', 'preisvergleich', 'preisverlauf', 'ersatzteile', 'shortcode'],
			attributes: { shortcode: { type: 'string', default: '' } },
			supports: { html: false, inserter: current },
			transforms: current ? undefined : {
				to: [{ type: 'block', blocks: [NAME], transform: function (attributes) { return wp.blocks.createBlock(NAME, attributes); } }]
			},
			edit: function (props) {
				var sc = props.attributes.shortcode;
				var blockProps = be.useBlockProps ? be.useBlockProps() : {};
				function openGenerator() {
					var postId = wp.data && wp.data.select('core/editor') ? wp.data.select('core/editor').getCurrentPostId() : 0;
					window.affilinodeGenerator.open({
						postId: postId,
						onInsert: function (value) { props.setAttributes({ shortcode: value }); }
					});
				}
				var button = el(cmp.Button, { variant: sc ? 'secondary' : 'primary', onClick: openGenerator }, __('Open the shortcode generator', 'affilinode'));
				return el('div', blockProps, [
					el(be.BlockControls, { key: 'controls' }, el(cmp.ToolbarGroup, null, el(cmp.ToolbarButton, { icon: 'edit', label: __('Open the shortcode generator', 'affilinode'), onClick: openGenerator }))),
					el(be.InspectorControls, { key: 'inspector' }, el(cmp.PanelBody, { title: __('Shortcode', 'affilinode') }, [
						el(cmp.TextareaControl, { key: 'sc', label: __('Shortcode', 'affilinode'), value: sc, onChange: function (v) { props.setAttributes({ shortcode: v }); } }),
						el('p', { key: 'btn' }, button)
					])),
					sc
						? el('div', { key: 'preview', className: 'acp-block-preview' }, [
							el('code', { key: 'code', className: 'acp-block-code' }, sc),
							SSR ? el(SSR, { key: 'ssr', block: name, attributes: props.attributes }) : null
						])
						: el(cmp.Placeholder, { key: 'ph', icon: 'cart', label: __('affilinode', 'affilinode'), instructions: __('Choose the view and products in the generator.', 'affilinode') }, button)
				]);
			},
			save: function () { return null; }
		};
	}

	wp.blocks.registerBlockType(NAME, settings(NAME, true));
	wp.blocks.registerBlockType(LEGACY, settings(LEGACY, false));
})(window.wp);
