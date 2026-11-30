<?php
/**
 * Regeln je Box für Angebote im Besucherland (#123): berücksichtigte Shops (`shops`) und bevorzugter Partner
 * (`prefer`) überschreiben die Regeln der Site aus dem Dashboard.
 *
 * Die Site-Regeln wendet die API selbst an (Bestpreis = bevorzugter Partner bzw. günstigster aus der Liste). Die
 * Überschreibung je Box geschieht hier auf den gecachten Daten – so braucht sie keinen eigenen Cache-Eintrag.
 * Gleiche Auswahl wie packages/catalog/src/geo/geo-routing.ts: ein Partner zählt nur mit kaufbarem Angebot und –
 * bei Amazon – eigenem Partner-Tag im Link; sonst der günstigste der berücksichtigten Shops.
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class GeoRules {

	private const PURCHASABLE = array( 'in_stock', 'limited', 'preorder' );

	/**
	 * Kommaliste („amazon, awin“) → Auswahlwerte (Shop-Typ oder Shop-ID), klein geschrieben, ohne Doppelte.
	 *
	 * @return string[]
	 */
	public static function parse( string $raw ): array {
		$out = array();
		foreach ( preg_split( '/[\s,;|]+/', strtolower( $raw ) ) ?: array() as $item ) {
			if ( preg_match( '/^([a-z][a-z0-9_]{1,30}|[0-9a-f-]{36})$/', $item ) && ! in_array( $item, $out, true ) ) {
				$out[] = $item;
			}
		}
		return array_slice( $out, 0, 50 );
	}

	/**
	 * Regel aus Shortcode-Attributen; null = keine Überschreibung.
	 *
	 * @param array $a Attribute.
	 * @return array{shops: string[], prefer: string[]}|null
	 */
	public static function from_atts( array $a ): ?array {
		$shops  = self::parse( (string) ( $a['shops'] ?? '' ) );
		$prefer = self::parse( (string) ( $a['prefer'] ?? '' ) );
		return $shops || $prefer ? array(
			'shops'  => $shops,
			'prefer' => $prefer,
		) : null;
	}

	/**
	 * Regel auf ein Produkt der API anwenden (auch auf seinen Ersatz).
	 *
	 * @param array                                     $product publicProduct.
	 * @param array{shops: string[], prefer: string[]} $rule    Regel.
	 */
	public static function apply( array $product, array $rule ): array {
		if ( isset( $product['offers'] ) && is_array( $product['offers'] ) ) {
			$product['offers'] = self::route( $product['offers'], $rule );
		}
		if ( isset( $product['replacement']['product'] ) && is_array( $product['replacement']['product'] ) ) {
			$product['replacement']['product'] = self::apply( $product['replacement']['product'], $rule );
		}
		return $product;
	}

	/**
	 * Angebote filtern und den Bestpreis neu setzen.
	 *
	 * @param array                                     $offers publicOffer[].
	 * @param array{shops: string[], prefer: string[]} $rule   Regel.
	 * @return array<int, array>
	 */
	public static function route( array $offers, array $rule ): array {
		$allowed = array();
		foreach ( $offers as $offer ) {
			if ( is_array( $offer ) && self::allowed( $offer, $rule['shops'] ) ) {
				$offer['isBest'] = false;
				$allowed[]       = $offer;
			}
		}
		$best = null;
		foreach ( $rule['prefer'] as $selector ) {
			$best = self::cheapest( array_filter( $allowed, static fn( $o ) => self::matches( $o, $selector ) ) );
			if ( null !== $best ) {
				break;
			}
		}
		$best = $best ?? self::cheapest( $allowed );
		if ( null !== $best ) {
			$allowed[ $best ]['isBest'] = true;
			// Bestpreis zuerst, wie in der API
			$first = $allowed[ $best ];
			unset( $allowed[ $best ] );
			array_unshift( $allowed, $first );
		}
		return array_values( $allowed );
	}

	/**
	 * Index des günstigsten kaufbaren Angebots (Neuware, mit Partner-Tag) oder null.
	 *
	 * @param array<int, array> $offers Angebote.
	 */
	private static function cheapest( array $offers ): ?int {
		$best  = null;
		$price = INF;
		foreach ( $offers as $i => $offer ) {
			if ( ! in_array( (string) ( $offer['availability'] ?? '' ), self::PURCHASABLE, true ) || 'new' !== (string) ( $offer['condition'] ?? 'new' ) || ! self::tagged( $offer ) ) {
				continue;
			}
			$total = (float) ( $offer['total']['amount'] ?? $offer['price']['amount'] ?? INF );
			if ( $total < $price ) {
				$price = $total;
				$best  = $i;
			}
		}
		return $best;
	}

	/** @param string[] $shops Auswahlwerte (leer = alle). */
	private static function allowed( array $offer, array $shops ): bool {
		if ( ! $shops ) {
			return true;
		}
		foreach ( $shops as $selector ) {
			if ( self::matches( $offer, $selector ) ) {
				return true;
			}
		}
		return false;
	}

	private static function matches( array $offer, string $selector ): bool {
		return strtolower( (string) ( $offer['shop']['type'] ?? '' ) ) === $selector || strtolower( (string) ( $offer['shop']['id'] ?? '' ) ) === $selector;
	}

	/** Amazon-Links nur mit eigenem Partner-Tag (Amazon-Richtlinien); andere Netzwerke liefern fertige Links. */
	public static function tagged( array $offer ): bool {
		if ( 'amazon' !== (string) ( $offer['shop']['type'] ?? '' ) ) {
			return true;
		}
		$query = (string) wp_parse_url( (string) ( $offer['url'] ?? '' ), PHP_URL_QUERY );
		parse_str( $query, $params );
		return '' !== trim( (string) ( $params['tag'] ?? '' ) );
	}
}
