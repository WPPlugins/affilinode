<?php
/**
 * Mini-Karte an Textlinks (#80): Bild, Titel und Preis samt Stand, wenn der Mauszeiger auf einem Textlink
 * ([affilinode_link], automatische Links zu Produkten) ruht oder er den Tastaturfokus bekommt.
 *
 * Die Daten stehen als data-Attribute am Link (data-acp-lp-…); link-preview.js baut daraus eine einzige schwebende
 * Karte am Ende der Seite – im Text verschiebt sich nichts, und Bilder lädt erst das Zeigen. Auf Touch-Geräten
 * passiert nichts (kein Hover, ein Tipp öffnet den Link). Einstellung „Mini-Karte über Textlinks“ (Standard aus),
 * je Link preview="1"/"0".
 *
 * Preise nur, wenn sie aktuell sind (Einstellung „Maximales Preisalter“), Amazon-Preise höchstens 24 Stunden alt
 * (Amazon Associates Program Policies, Product Advertising API License) – immer mit Stand, Hinweis zu Preisen und dem
 * Affiliate-Hinweis. Sonst nur der Shop.
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class LinkPreview {

	/** Amazon-Preise höchstens so alt (Sekunden), unabhängig von „Maximales Preisalter“. */
	public const AMAZON_MAX_AGE = 86400;

	/** Höchstlänge des Titels in der Karte (Zeichen). */
	public const TITLE_MAX = 120;

	/**
	 * Karte an diesem Link? Attribut preview vor der Einstellung.
	 *
	 * @param string $attr Attribut preview: '' = Einstellung, 1/0.
	 */
	public static function enabled( string $attr = '' ): bool {
		// AMP-Seiten (#78): die Karte braucht link-preview.js – dort nie
		if ( Amp::is_request() ) {
			return false;
		}
		$attr = strtolower( trim( $attr ) );
		if ( in_array( $attr, array( '1', 'true', 'yes', 'ja', 'on' ), true ) ) {
			return true;
		}
		if ( in_array( $attr, array( '0', 'false', 'no', 'nein', 'off' ), true ) ) {
			return false;
		}
		return (bool) Settings::get( 'link_preview' );
	}

	/**
	 * Darf der Preis dieses Angebots in die Karte? Aktuell (nicht _stale) und bei Amazon höchstens 24 Stunden alt.
	 *
	 * @param array|null $offer Angebot (Presenter).
	 * @param int        $now   Zeitpunkt (Tests).
	 */
	public static function price_ok( ?array $offer, int $now = 0 ): bool {
		if ( ! $offer || ! empty( $offer['_stale'] ) || '' === (string) ( $offer['price']['formatted'] ?? '' ) ) {
			return false;
		}
		if ( 'amazon' === ( $offer['shop']['type'] ?? '' ) ) {
			$checked = (int) ( $offer['_checked'] ?? 0 );
			return $checked > 0 && ( ( $now > 0 ? $now : time() ) - $checked ) <= self::AMAZON_MAX_AGE;
		}
		return true;
	}

	/**
	 * data-Attribute der Karte (reine Funktion, testbar). Leer ohne Angebot.
	 *
	 * @param array      $item  Presenter-Item.
	 * @param array|null $offer Angebot, zu dem der Link führt.
	 * @param array      $texts I18n::texts() (price_note, disclaimer, amazon).
	 * @param int        $now   Zeitpunkt (Tests).
	 * @return array<string, string>
	 */
	public static function attrs( array $item, ?array $offer, array $texts, int $now = 0 ): array {
		if ( ! $offer ) {
			return array();
		}
		$product = (array) ( $item['product'] ?? array() );
		$title   = trim( wp_strip_all_tags( (string) ( $product['title'] ?? '' ) ) );
		$chars   = (array) preg_split( '//u', $title, -1, PREG_SPLIT_NO_EMPTY );
		$title   = count( $chars ) > self::TITLE_MAX ? rtrim( implode( '', array_slice( $chars, 0, self::TITLE_MAX - 1 ) ) ) . '…' : $title;
		$images  = array_values( (array) ( $product['images'] ?? array() ) );
		$image   = (string) ( $images[0]['url'] ?? '' );
		$out     = array(
			'data-acp-lp'       => '1',
			'data-acp-lp-title' => $title,
			'data-acp-lp-shop'  => View::shop_name( $offer ),
		);
		if ( preg_match( '#^https://#i', $image ) ) {
			$out['data-acp-lp-img'] = $image;
		}
		if ( self::price_ok( $offer, $now ) ) {
			$out['data-acp-lp-price'] = (string) $offer['price']['formatted'];
			$note                     = View::price_note( array( $offer ), (string) ( $texts['price_note'] ?? '' ) );
			if ( '' !== $note ) {
				$out['data-acp-lp-note'] = $note;
			}
		}
		// Affiliate-Hinweis (und bei Amazon der Partnerhinweis) – die Karte zeigt ein Angebot mit Provision
		$hint = trim( wp_strip_all_tags( (string) ( $texts['disclaimer'] ?? '' ) ) );
		if ( View::is_associates_offer( (array) $offer ) && '' !== trim( (string) ( $texts['amazon'] ?? '' ) ) ) {
			$hint = trim( $hint . ' ' . wp_strip_all_tags( (string) $texts['amazon'] ) );
		}
		if ( '' !== $hint ) {
			$out['data-acp-lp-hint'] = $hint;
		}
		return $out;
	}

	/**
	 * Attribute als HTML (mit führendem Leerzeichen), escaped.
	 *
	 * @param array<string, string> $attrs attrs().
	 */
	public static function html( array $attrs ): string {
		$out = '';
		foreach ( $attrs as $name => $value ) {
			$out .= ' ' . $name . '="' . esc_attr( $value ) . '"';
		}
		return $out;
	}
}
