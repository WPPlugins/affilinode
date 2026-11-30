<?php
/**
 * Textlink [affilinode_link] und Einzelfeld [affilinode_field] im Fließtext.
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral\Boxes;

use AffiliateCentral\LinkPreview;
use AffiliateCentral\Presenter;
use AffiliateCentral\Settings;
use AffiliateCentral\Shortcodes;
use AffiliateCentral\View;

defined( 'ABSPATH' ) || exit;

final class InlineBox extends Box {

	/**
	 * Textlink ([affilinode_link]) und Einzelfeld ([affilinode_field]) im Fließtext.
	 *
	 * Textlinks tragen dieselben Link-Attribute wie die Buttons der Boxen (rel="sponsored nofollow noopener", Ziel,
	 * Tracking, Klickstatistik mit Box-Art „link“ bzw. „field“, Awin clickref4/eBay „~b…“). Preise nur bei
	 * aktuellem Preis und mit Preisstand (Zeitstempel) im title; der Affiliate-Hinweis steht ebenfalls im title,
	 * bei „Hinweis am Ende des Beitrags“ zusätzlich dort (wie bei den Boxen, inkl. Amazon-Hinweis). Bilder werden
	 * nur verlinkt (Adresse aus der API, bei Amazon nie gespeichert), Bewertungen nur, wenn die API eine liefert.
	 * Unbekannte Produkte ergeben wie überall nur einen Hinweis für Redakteure.
	 *
	 * @param array $a     Attribute.
	 * @param array $scope I18n::scope().
	 */
	public function render( string $tag, array $a, array $scope ): string {
		$field = 'affilinode_link' === $tag ? 'link' : strtolower( trim( (string) $a['field'] ) );
		if ( 'prime' === $field ) {
			return $this->editor_note( Shortcodes::prime_note() );
		}
		if ( ! in_array( $field, Shortcodes::FIELDS, true ) ) {
			return $this->editor_note(
				/* translators: 1: field name, 2: list of allowed fields */
				sprintf( __( 'affilinode: unknown field “%1$s”. Possible fields: %2$s.', 'affilinode' ), $field, implode( ', ', Shortcodes::FIELDS ) )
			);
		}
		$ids = array_slice( Shortcodes::ids_from( $a, 'id' ), 0, 1 );
		if ( 'asin' === $field ) {
			// Nur aus der Kennung – ohne Abruf (wie AAWP: die ASIN steht im Shortcode)
			return str_starts_with( $ids[0] ?? '', 'asin:' ) ? esc_html( substr( $ids[0], 5 ) ) : '';
		}
		$text = trim( sanitize_text_field( (string) $a['text'] ) );
		if ( 'button' === $field ) {
			return $this->box( ButtonBox::class )->render( array( 'label' => $text ) + $a, $scope, $tag );
		}
		[ $items, $missing, $error ] = $this->items( $ids, $scope, $this->presenter( $a ), false );
		if ( ! $items ) {
			return $this->missing( $missing, $error );
		}
		$item  = $items[0]['item'];
		$shop  = in_array( $a['shop'], array( 'best', 'amazon', 'ebay', 'awin' ), true ) ? $a['shop'] : 'best';
		$offer = Presenter::offer_for( $item, $shop ) ?? $item['best'];
		// Nur mit hide_unavailable="1": im Fließtext bliebe sonst eine Lücke im Satz (#69)
		if ( null === $offer && Shortcodes::hide_unavailable( $tag, $a, (bool) Settings::get( 'hide_unavailable' ) ) ) {
			return $this->hidden_note( $item );
		}
		Shortcodes::schema( $items );
		$ctx   = $this->ctx( $scope, 'link' === $field ? 'link' : 'field' );
		$ctx   = $this->with_disclaimer( $ctx, array( $offer ) );

		$html = Shortcodes::inline_html(
			$item,
			$offer,
			$field,
			array(
				'text'    => $text,
				'price'   => in_array( strtolower( (string) ( $a['price'] ?? '' ) ), array( '1', 'true', 'yes', 'ja' ), true ),
				'image'   => max( 1, min( 10, (int) ( $a['image'] ?? 1 ) ) ) - 1,
				'attrs'   => $offer ? View::link_attrs( $offer, $ctx, $item ) : '',
				'url'     => $offer ? View::href( $offer, $ctx, $item ) : '',
				'hint'    => trim( wp_strip_all_tags( (string) ( $ctx['texts']['disclaimer'] ?? '' ) ) ),
				'note'    => $offer ? View::price_note( array( $offer ), (string) ( $ctx['texts']['price_note'] ?? '' ) ) : '',
				'scheme'  => $this->renderer()->scheme(),
				// Mini-Karte (#80) nur am Textlink
				'preview' => 'link' === $field && $offer && LinkPreview::enabled( (string) ( $a['preview'] ?? '' ) ) ? LinkPreview::attrs( $item, $offer, (array) ( $ctx['texts'] ?? array() ) ) : array(),
			)
		);
		// field="…" link="1": der Feldwert (Preis, Titel, Bewertung …) ist selbst der Affiliate-Link
		if ( '' !== $html && $offer && 'affilinode_field' === $tag && Shortcodes::flag( (string) ( $a['link'] ?? '' ) ) && ! in_array( $field, array( 'link', 'url', 'image', 'thumb', 'asin', 'button' ), true ) ) {
			return '<a class="acp-textlink" ' . View::link_attrs( $offer, $ctx, $item ) . '>' . $html . '</a>';
		}
		return $html;
	}
}
