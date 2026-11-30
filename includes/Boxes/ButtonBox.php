<?php
/**
 * Button [affilinode_button] – auch als Einzelfeld button im Fließtext.
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral\Boxes;

use AffiliateCentral\Presenter;
use AffiliateCentral\Settings;
use AffiliateCentral\Shortcodes;

defined( 'ABSPATH' ) || exit;

final class ButtonBox extends Box {

	/**
	 * @param array $a     Attribute.
	 * @param array $scope I18n::scope().
	 */
	public function render( array $a, array $scope, string $tag = 'affilinode_button' ): string {
		[ $items, $missing, $error ] = $this->items( array_slice( Shortcodes::ids_from( $a, 'id' ), 0, 1 ), $scope, $this->presenter( $a ), false );
		if ( ! $items ) {
			return $this->missing( $missing, $error );
		}
		$item  = $items[0]['item'];
		// Eigener Titel (title) vor dem Titel aus affilinode (title_style): Er steht in Auswertung und Klickstatistik
		$custom = trim( sanitize_text_field( (string) ( $a['title'] ?? '' ) ) );
		if ( '' !== $custom ) {
			$item['product']['title'] = $custom;
		}
		$shop  = in_array( $a['shop'], array( 'best', 'amazon', 'ebay', 'awin' ), true ) ? $a['shop'] : 'best';
		$offer = Presenter::offer_for( $item, $shop ) ?? $item['best'];
		// Ohne kaufbares Angebot (auch nicht beim Ersatz) ausblenden (#69); als Feld im Fließtext nur mit Attribut
		if ( null === $offer && Shortcodes::hide_unavailable( $tag, $a, (bool) Settings::get( 'hide_unavailable' ) ) ) {
			return $this->hidden_note( $item );
		}
		Shortcodes::schema( $items );
		$ctx   = $this->ctx( $scope, 'button' );
		$ctx   = $this->with_disclaimer( $ctx, array( $offer ) );

		return $this->renderer()->render(
			'button',
			array(
				'item'  => $item,
				'offer' => $offer,
				'label' => sanitize_text_field( (string) $a['label'] ),
				'ctx'   => $ctx,
			),
			true
		);
	}
}
