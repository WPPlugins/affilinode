<?php
/**
 * Preisvergleich [affilinode_offers].
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral\Boxes;

use AffiliateCentral\Packs;
use AffiliateCentral\Settings;
use AffiliateCentral\Shortcodes;

defined( 'ABSPATH' ) || exit;

final class OffersBox extends Box {

	/**
	 * @param array $a     Attribute.
	 * @param array $scope I18n::scope().
	 */
	public function render( array $a, array $scope ): string {
		[ $items, $missing, $error ] = $this->items( array_slice( Shortcodes::ids_from( $a, 'id' ), 0, 1 ), $scope, $this->presenter( $a ) );
		if ( ! $items ) {
			return $this->missing( $missing, $error );
		}
		$item   = $items[0]['item'];
		// Eigener Titel für diese Box (title) vor dem Titel aus affilinode (title_style)
		$custom = trim( sanitize_text_field( (string) ( $a['title'] ?? '' ) ) );
		if ( '' !== $custom ) {
			$item['product']['title'] = $custom;
		}
		$limit = max( 1, min( 50, (int) $a['limit'] ) );
		// only_available="1" (#69): nicht lieferbare Angebote weglassen (sie stehen sonst am Ende)
		if ( Shortcodes::flag( (string) ( $a['only_available'] ?? '' ) ) ) {
			$item['offers'] = array_values( array_filter( $item['offers'], static fn( $o ) => ! empty( $o['_available'] ) ) );
		}
		// Packungsgrößen (#121): Reiter je Größe (packs="tabs") und Hinweis auf den günstigeren Stückpreis
		$tabs  = 'tabs' === Packs::mode( (string) ( $a['packs'] ?? '' ), (string) Settings::get( 'offers_packs' ) ) ? Packs::groups( $item['offers'] ) : array();
		$shown = $tabs ? array_merge( ...array_map( static fn( $g ) => array_slice( $g, 0, $limit ), array_values( $tabs ) ) ) : array_slice( $item['offers'], 0, $limit );
		$ctx   = $this->ctx(
			$scope,
			'offers',
			array(
				'limit'     => $limit,
				'header'    => '0' !== $a['header'],
				'switcher'  => $this->switcher( $scope['country'] ),
				'pack_hint' => $this->box( PacksBox::class )->hint( $item, (string) ( $a['packs'] ?? '' ) ),
				'pack_tabs' => $tabs,
			)
		);
		// „Amazon (nur Link)“ zählt für Kennzeichnung und Amazon-Hinweis wie ein gezeigtes Angebot (ohne Preisstand)
		$ctx   = $this->with_disclaimer( $ctx, array_merge( $shown, (array) $item['link_offers'] ) );

		return $this->renderer()->render(
			'offers',
			array(
				'item' => $item,
				'ctx'  => $ctx,
			)
		);
	}
}
