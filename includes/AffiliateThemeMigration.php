<?php
/**
 * Umzug von AffiliateTheme (affiliatetheme.io, endcore): reine Umwandlungsfunktionen ohne WordPress-Aufrufe, damit
 * bin/affiliatetheme-migration-test.php sie prüfen kann. Genutzt von AffiliateTheme.php (Kompatibilität) und
 * MigrationPage.php (Umzug).
 *
 * Formate (nur nachgebildet, kein Code des Themes übernommen). Quellen, Stand 10/2026:
 *   - Offizielle Doku: github.com/affiliatetheme/affiliatetheme/wiki (Dokumentation: Funktionen / Entwickler / Optionen)
 *   - Feldgruppe und Shortcode-Namen im öffentlichen Theme-Repository github.com/affiliatetheme/affiliatetheme
 *     (library/plugins/acf/fields/product.php, library/product/shortcodes.php, library/product/posttype.php)
 *   Belegt:
 *     Post-Types "product" (Produkte) und "shop" (Shops); Produktfelder per ACF:
 *       product_ean (Text, oft mehrere EANs), product_shops (Repeater) mit Unterfeldern price, price_old, currency,
 *       price_hint, portal (amazon, ebay, …), artnr (Artikelnummer des Portals = ASIN bei Amazon), shop (Shop-Post),
 *       link (Affiliate-Link). Die Entwickler-Doku zeigt für Amazon außerdem das Unterfeld amazon_asin.
 *     Shortcodes: [produkte|products include="IDs" layout="grid|list|table-x|table-y" limit col orderby order exclude …],
 *       [produktvergleich|product_compare include exclude], [preisvergleich|price_compare id], [infobox id],
 *       [price id|post_id currency], [top_rated limit type].
 *   Angenommen:
 *     ACF speichert Repeater als product_shops = Zeilenzahl und product_shops_<n>_<feld> je Zeile (ACF-Standard);
 *     portal-Werte klein geschrieben ("amazon"); ältere Versionen mit amazon_asin statt artnr (beide werden gelesen);
 *     Amazon-Links mit /dp/<ASIN> bzw. /gp/product/<ASIN> (ASIN wird notfalls aus dem Link gelesen).
 *
 * Übertragen bzw. gelesen werden nur PRODUCT_META und die product_shops-Zeilen (Portal, ASIN/Artikelnummer, Shop-ID).
 * Affiliate-Links, Preise und Tracking-Parameter verlassen WordPress nicht.
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class AffiliateThemeMigration {

	public const PRODUCT_TYPE = 'product';
	public const SHOP_TYPE    = 'shop';

	/** Meta-Schlüssel, an dem ein AffiliateTheme-Produkt erkannt wird (WooCommerce nutzt denselben Post-Type). */
	public const MARKER_META = 'product_shops';

	/** Gelesene Einzel-Schlüssel; dazu product_shops_<n>_(portal|artnr|amazon_asin|shop|link). */
	public const PRODUCT_META = array( 'product_shops', 'product_ean', 'amazon_asin' );

	/** Gelesene Unterfelder der Shop-Zeilen. link nur, um eine ASIN daraus zu lesen – er wird nie übertragen. */
	public const ROW_FIELDS = array( 'portal', 'artnr', 'amazon_asin', 'shop', 'link' );

	/** Höchstens so viele Shop-Zeilen je Produkt. */
	private const MAX_ROWS = 30;

	/** Shortcode → Art. */
	public const SHORTCODES = array(
		'produkte'         => 'products',
		'products'         => 'products',
		'produktvergleich' => 'compare',
		'product_compare'  => 'compare',
		'preisvergleich'   => 'offers',
		'price_compare'    => 'offers',
		'infobox'          => 'box',
		'price'            => 'price',
		'top_rated'        => 'top_rated',
	);

	/** Für die Abfrage ohne include erlaubte orderby-Werte (Rest → date). */
	public const ORDERBY = array( 'ID', 'title', 'name', 'date', 'modified', 'rand', 'menu_order', 'post__in' );

	/**
	 * Meta wie von get_post_meta( $id ) (Schlüssel → Liste) oder schon flach → Schlüssel → erster Skalarwert.
	 *
	 * @param array<string, mixed> $meta Meta.
	 * @return array<string, string>
	 */
	public static function flatten( array $meta ): array {
		$out = array();
		foreach ( $meta as $key => $value ) {
			if ( is_array( $value ) ) {
				$value = $value[0] ?? null;
			}
			if ( is_scalar( $value ) ) {
				$out[ (string) $key ] = trim( (string) $value );
			}
		}
		return $out;
	}

	/** Gehört der Schlüssel zu den gelesenen Meta? (Für die SQL-Abfrage und die Prüfung im Test.) */
	public static function wanted_key( string $key ): bool {
		return in_array( $key, self::PRODUCT_META, true )
			|| 1 === preg_match( '/^product_shops_\d{1,3}_(?:' . implode( '|', self::ROW_FIELDS ) . ')$/', $key );
	}

	/**
	 * Produkt-Post → Kennungen.
	 *
	 * @param array<string, mixed> $meta Meta (flach oder wie get_post_meta).
	 * @return array{postId: int, title: string, asins: string[], eans: string[], shops: array<int, array{row: int, portal: string, shopId: ?int, asin: ?string}>}
	 */
	public static function product( int $post_id, string $post_title, array $meta ): array {
		$meta = array_filter( self::flatten( $meta ), static fn( $k ) => self::wanted_key( (string) $k ), ARRAY_FILTER_USE_KEY );
		$rows = array();
		foreach ( array_keys( $meta ) as $key ) {
			if ( preg_match( '/^product_shops_(\d{1,3})_/', (string) $key, $m ) ) {
				$rows[ (int) $m[1] ] = true;
			}
		}
		$rows = array_keys( $rows );
		sort( $rows );

		$asins = array();
		$shops = array();
		if ( '' !== ( $meta['amazon_asin'] ?? '' ) && MigrationRequests::is_asin( strtoupper( $meta['amazon_asin'] ) ) ) {
			$asins[ strtoupper( $meta['amazon_asin'] ) ] = true;
		}
		foreach ( array_slice( $rows, 0, self::MAX_ROWS ) as $row ) {
			$get    = static fn( string $field ): string => (string) ( $meta[ 'product_shops_' . $row . '_' . $field ] ?? '' );
			$portal = strtolower( $get( 'portal' ) );
			$amazon = str_contains( $portal, 'amazon' ) || str_contains( strtolower( $get( 'link' ) ), 'amazon.' ) || str_contains( strtolower( $get( 'link' ) ), 'amzn.' );
			$asin   = '';
			foreach ( $amazon ? array( 'amazon_asin', 'artnr' ) : array( 'amazon_asin' ) as $field ) {
				$candidate = strtoupper( trim( $get( $field ) ) );
				if ( MigrationRequests::is_asin( $candidate ) ) {
					$asin = $candidate;
					break;
				}
			}
			if ( '' === $asin && $amazon && preg_match( '~/(?:dp|gp/product|gp/aw/d|ASIN)/([A-Z0-9]{10})(?:[/?&#]|$)~i', $get( 'link' ), $m ) && MigrationRequests::is_asin( strtoupper( $m[1] ) ) ) {
				$asin = strtoupper( $m[1] );
			}
			if ( '' !== $asin ) {
				$asins[ $asin ] = true;
			}
			$shop_id = (int) $get( 'shop' );
			$shops[] = array(
				'row'    => $row,
				'portal' => '' !== $portal ? substr( $portal, 0, 40 ) : ( $amazon ? 'amazon' : '' ),
				'shopId' => $shop_id > 0 ? $shop_id : null,
				'asin'   => '' !== $asin ? $asin : null,
			);
		}
		$eans = array_values( array_filter( AtkpMigration::ean_list( (string) ( $meta['product_ean'] ?? '' ) ), array( MigrationRequests::class, 'is_gtin' ) ) );

		return array(
			'postId' => $post_id,
			'title'  => self::truncate( trim( html_entity_decode( $post_title, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ), 200 ),
			'asins'  => array_map( 'strval', array_keys( $asins ) ),
			'eans'   => $eans,
			'shops'  => $shops,
		);
	}

	/**
	 * Kennung für die Darstellung: ASIN vor EAN; '' wenn keine.
	 *
	 * @param array{asins?: string[], eans?: string[]} $product Ergebnis von product().
	 */
	public static function identifier( array $product ): string {
		if ( ! empty( $product['asins'][0] ) ) {
			return 'asin:' . $product['asins'][0];
		}
		return ! empty( $product['eans'][0] ) ? 'gtin:' . $product['eans'][0] : '';
	}

	/**
	 * Kennung für den Produkt-Auftrag: wie identifier(), ersatzweise der Titel als Suche.
	 *
	 * @param array{title?: string, asins?: string[], eans?: string[]} $product Ergebnis von product().
	 */
	public static function request_identifier( array $product ): string {
		$id = self::identifier( $product );
		if ( '' !== $id ) {
			return $id;
		}
		$title = trim( (string) ( $product['title'] ?? '' ) );
		return self::length( $title ) >= 2 ? 'query:' . $title : '';
	}

	/**
	 * Post-IDs aus include/id-Attributen.
	 *
	 * @return int[]
	 */
	public static function post_ids( string $raw, int $max = 50 ): array {
		$ids = array();
		foreach ( preg_split( '/[\s,;]+/', $raw, -1, PREG_SPLIT_NO_EMPTY ) ?: array() as $token ) {
			$token = trim( $token, " \t\"'" );
			if ( ctype_digit( $token ) && (int) $token > 0 && strlen( $token ) <= 12 ) {
				$ids[ (int) $token ] = true;
			}
		}
		return array_slice( array_keys( $ids ), 0, $max );
	}

	/**
	 * AffiliateTheme-Shortcode → affilinode-Ausgabe.
	 *
	 * Ergebnis [Aktion, Attribute]:
	 *   ac_product|ac_products|ac_compare|ac_offers  eigener Shortcode
	 *   field                                         Einzelfeld (price): id, field
	 *   query                                         Produktauswahl ohne include: WordPress-Klasse fragt die
	 *                                                 Produkt-Posts ab und ruft map() mit include erneut auf
	 *   note                                          nur Hinweis für Redakteure: kind, value
	 *
	 * @param array<int|string, mixed>     $atts     Attribute.
	 * @param callable(int): string        $resolve  Post-ID → Kennung (asin:/gtin:) oder ''.
	 * @param int                          $current  Aktueller Beitrag (für [price] ohne id).
	 * @return array{0: string, 1: array<string, string>}
	 */
	public static function map( string $tag, array $atts, callable $resolve, int $current = 0 ): array {
		$atts = array_change_key_case( array_map( static fn( $v ) => trim( (string) $v ), array_filter( $atts, 'is_scalar' ) ), CASE_LOWER );
		$kind = self::SHORTCODES[ strtolower( $tag ) ] ?? '';

		if ( 'top_rated' === $kind || '' === $kind ) {
			return array( 'note', array( 'kind' => '' !== $kind ? $kind : $tag, 'value' => '' ) );
		}

		if ( in_array( $kind, array( 'box', 'offers', 'price' ), true ) ) {
			$raw     = $atts['id'] ?? $atts['post_id'] ?? $atts[0] ?? '';
			$post_id = self::post_ids( (string) $raw, 1 )[0] ?? ( 'price' === $kind ? $current : 0 );
			$id      = $post_id > 0 ? (string) $resolve( $post_id ) : '';
			if ( '' === $id ) {
				return array( 'note', array( 'kind' => 'unresolved', 'value' => $post_id > 0 ? (string) $post_id : '' ) );
			}
			return match ( $kind ) {
				'box'    => array( 'affilinode_product', array( 'id' => $id, 'template' => 'box' ) ),
				'offers' => array( 'affilinode_offers', array( 'id' => $id ) ),
				default  => array( 'field', array( 'id' => $id, 'field' => 'price' ) ),
			};
		}

		// products / compare
		$include = self::post_ids( (string) ( $atts['include'] ?? '' ) );
		$limit   = ctype_digit( $atts['limit'] ?? '' ) && (int) $atts['limit'] > 0 ? min( 24, (int) $atts['limit'] ) : 0;
		if ( ! $include ) {
			$order   = strtolower( $atts['order'] ?? '' );
			$orderby = in_array( $atts['orderby'] ?? '', self::ORDERBY, true ) ? $atts['orderby'] : 'date';
			// Filter nach Taxonomie, Preis, Feldern usw. bildet affilinode nicht nach – dann bleibt es bei einem Hinweis
			$filters = array_intersect_key( $atts, array_flip( array( 'taxonomie', 'hersteller', 'field', 'field_value', 'price_min', 'price_max', 'shop', 'reduced', 'highlight' ) ) );
			$filters = array_filter( $filters, static fn( $v ) => '' !== $v && 'false' !== strtolower( $v ) );
			$query   = array(
				'limit'   => (string) ( $limit > 0 ? $limit : ( 'compare' === $kind ? 4 : 12 ) ),
				'orderby' => $orderby,
				'order'   => 'asc' === $order ? 'ASC' : 'DESC',
				'exclude' => implode( ',', self::post_ids( (string) ( $atts['exclude'] ?? '' ) ) ),
			);
			if ( $filters ) {
				$query['filtered'] = implode( ',', array_keys( $filters ) );
			}
			return array( 'query', $query );
		}
		if ( $limit > 0 ) {
			$include = array_slice( $include, 0, $limit );
		}
		$ids = array();
		foreach ( $include as $post_id ) {
			$id = (string) $resolve( $post_id );
			if ( '' !== $id ) {
				$ids[ $id ] = true;
			}
		}
		if ( ! $ids ) {
			return array( 'note', array( 'kind' => 'unresolved', 'value' => implode( ',', $include ) ) );
		}
		$ids    = implode( ',', array_keys( $ids ) );
		$layout = strtolower( $atts['layout'] ?? 'grid' );
		if ( 'compare' === $kind || str_starts_with( $layout, 'table' ) ) {
			return array( 'affilinode_compare', array( 'ids' => $ids ) );
		}
		if ( 'list' === $layout ) {
			return array( 'affilinode_products', array( 'ids' => $ids, 'template' => 'horizontal' ) );
		}
		$col = (int) ( $atts['col'] ?? 3 );
		return array(
			'affilinode_products',
			array(
				'ids'      => $ids,
				'template' => 'card',
				'columns'  => (string) max( 2, min( 4, $col > 0 ? $col : 3 ) ),
			),
		);
	}

	/**
	 * Zähler je Shortcode-Art aus einem Beitragsinhalt (für die Analyse).
	 *
	 * @return array<string, int>
	 */
	public static function count_shortcodes( string $content ): array {
		$counts = array_fill_keys( array_unique( array_values( self::SHORTCODES ) ), 0 );
		if ( preg_match_all( '/(?<!\[)\[(' . implode( '|', array_keys( self::SHORTCODES ) ) . ')(?=[\s\]\/])/i', $content, $m ) ) {
			foreach ( $m[1] as $tag ) {
				++$counts[ self::SHORTCODES[ strtolower( $tag ) ] ];
			}
		}
		return $counts;
	}

	private static function length( string $text ): int {
		return function_exists( 'mb_strlen' ) ? mb_strlen( $text ) : strlen( $text );
	}

	private static function truncate( string $text, int $max ): string {
		return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, $max ) : substr( $text, 0, $max );
	}
}
