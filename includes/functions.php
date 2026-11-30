<?php
/**
 * PHP-Funktionen für Themes und eigene Templates: Textlink und Einzelfeld eines Produkts außerhalb des
 * Beitragsinhalts (Header, Sidebar, eigene Seitenvorlagen).
 *
 * Gleiche Ausgabe wie [affilinode_link] und [affilinode_field] (Boxes\InlineBox::render()) – mit Tracking,
 * Klickstatistik, rel="sponsored nofollow noopener", Preisstand und Affiliate-Hinweis. Die Rückgabe ist fertiges,
 * escaptes HTML (bei field="url" eine escapte Adresse für ein eigenes href) und kann direkt ausgegeben werden:
 *
 *     echo affilinode_field( 'asin:B0CXYZ1234', 'price' );
 *     echo affilinode_field( 'asin:B0CXYZ1234', 'stars' );
 *     echo affilinode_link( 'asin:B0CXYZ1234', array( 'text' => 'Zum Angebot', 'price' => '1' ) );
 *
 * Produkt: zentrale ID aus affilinode oder asin:…, gtin:…, mpn:marke/mpn, atkp:<Post-ID>. $args: dieselben
 * Attribute wie der Shortcode (text, shop, price, image, title_style, locale, country, tracking = eigene
 * Amazon-Tracking-ID). Vor `init` ist die
 * Rückgabe leer; unbekannte Produkte ergeben wie beim Shortcode nur einen Hinweis für angemeldete Redakteure.
 *
 * Beide Funktionen sind per function_exists geschützt – ein Theme kann sie vorher selbst definieren.
 *
 * @package AffiliateCentral
 */

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'affilinode_field' ) ) {
	/**
	 * Einzelnes Feld eines Produkts als escaptes HTML.
	 *
	 * @param string|int $product Produkt-Kennung (zentrale ID, asin:…, gtin:…, mpn:…, atkp:…).
	 * @param string     $field   price, title, link, url, button, shop, availability, stars, rating, reviews, image,
	 *                            thumb, brand, description, list_price, amount_saved, percentage_saved, last_update,
	 *                            asin oder star_rating (Shortcodes::FIELDS).
	 * @param array      $args    Weitere Attribute wie beim Shortcode, z. B. array( 'shop' => 'amazon' ).
	 * @return string Escaptes HTML; '' wenn es nichts anzuzeigen gibt.
	 */
	function affilinode_field( $product, string $field = 'price', array $args = array() ): string {
		$args['id']    = (string) $product;
		$args['field'] = $field;
		return AffiliateCentral\Shortcodes::call( 'affilinode_field', $args );
	}
}

if ( ! function_exists( 'affilinode_link' ) ) {
	/**
	 * Textlink zum besten bzw. gewählten Angebot eines Produkts als escaptes HTML.
	 *
	 * @param string|int $product Produkt-Kennung (zentrale ID, asin:…, gtin:…, mpn:…, atkp:…).
	 * @param array      $args    text (Linktext, leer = Produkttitel), price ('1' = Preis im Linktext),
	 *                            shop (best, amazon, ebay, awin), title_style, locale, country, tracking
	 *                            (eigene Amazon-Tracking-ID, z. B. 'meinblog-21').
	 * @return string Escaptes HTML; ohne lieferbares Angebot nur der Text.
	 */
	function affilinode_link( $product, array $args = array() ): string {
		$args['id'] = (string) $product;
		return AffiliateCentral\Shortcodes::call( 'affilinode_link', $args );
	}
}

if ( ! function_exists( 'affilinode_breadcrumbs' ) ) {
	/**
	 * Breadcrumbs der Produktseite bzw. des Kategorie-Hubs als escaptes HTML (wie [affilinode_breadcrumbs], #116),
	 * z. B. im Theme über dem Titel: echo affilinode_breadcrumbs();
	 *
	 * @return string Escaptes HTML; '' auf anderen Seiten oder mit abgeschalteten Breadcrumbs.
	 */
	function affilinode_breadcrumbs(): string {
		return AffiliateCentral\Breadcrumbs::shortcode();
	}
}
