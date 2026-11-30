<?php
/**
 * Kompatibilität mit Lasso (Pro) und Lasso Lite: übernimmt [lasso …] (auch im Lasso-Block, der den Shortcode im
 * HTML speichert), solange weder Lasso noch Lasso Lite aktiv ist und kein anderes Plugin [lasso] belegt.
 *
 * Zuordnung in LassoMigration::map() (Quellen der Formate dort). Die Links liest affilinode aus der Datenbank von
 * Lasso (Post-Types lasso-urls/surl, Tabellen lasso_url_details bzw. lasso_lite_url_details, Meta):
 *   Link auf Amazon (ASIN)   → Box, Button (type=button) bzw. verlinktes Bild (type=image) mit affilinode-Daten;
 *                              die Tracking-ID aus dem Lasso-Link bleibt als tracking="…" erhalten
 *   Link auf anderen Shop    → derselbe Link (Ziel unverändert, rel="sponsored nofollow") – fremde Affiliate-Links
 *                              ersetzt affilinode nie
 *   type=grid|list|gallery   → [affilinode_products] aus den Amazon-Links der Gruppe (category)
 *   type=table               → Hinweis für Redakteure
 * Filter:
 *   affilinode_lasso_shortcode  Ergebnis der Zuordnung [Aktion, Attribute] anpassen
 *   affilinode_lasso_active     Erkennung „Lasso läuft“ überschreiben
 *   affilinode_lasso_record     Link-Daten eines Lasso-Links anpassen (z. B. bei abweichender Speicherung)
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class Lasso {

	private const DETECTED = 'affilinode_lasso_detected';

	private static ?bool $active = null;

	private static bool $shortcode = false;

	/** @var array<int, array<string, mixed>|null> Links je Anfrage. */
	private static array $records = array();

	public static function register_hooks(): void {
		add_action( 'init', array( self::class, 'register' ), 99 );
	}

	public static function register(): void {
		if ( ! self::active() || shortcode_exists( LassoMigration::TAG ) ) {
			return;
		}
		add_shortcode( LassoMigration::TAG, array( self::class, 'shortcode' ) );
		self::$shortcode = true;
	}

	/** Übernimmt affilinode [lasso] (für Prefetch und Beitrags-Check)? */
	public static function handles_shortcode(): bool {
		return self::$shortcode && self::active();
	}

	public static function active(): bool {
		if ( null !== self::$active ) {
			return self::$active;
		}
		return self::$active = Compat::enabled( 'lasso_compat', array( self::class, 'has_data' ), array( self::class, 'plugin_active' ) );
	}

	public static function reset(): void {
		self::$active  = null;
		self::$records = array();
	}

	/**
	 * Läuft Lasso oder Lasso Lite? BELEGT (Code von Lasso Lite): Pro = lasso/affiliate-plugin.php, Klasse
	 * Lasso_Shortcode; Lite = simple-urls/plugin.php, Konstante LASSO_LITE_VERSION, Klasse Simple_Urls.
	 */
	public static function plugin_active(): bool {
		$active = class_exists( 'Lasso_Shortcode' ) || defined( 'LASSO_LITE_VERSION' ) || class_exists( 'Simple_Urls' ) || Compat::plugin_listed( array( 'lasso/affiliate-plugin.php', 'simple-urls/' ) );
		return (bool) Hooks::filter( 'lasso_active', $active );
	}

	/** Gibt es Lasso-Links oder [lasso …] in Beiträgen? Letzter bekannter Wert, Erneuerung per Cron (Compat::detect()). */
	public static function has_data(): bool {
		return Compat::detect( self::DETECTED, array( self::class, 'scan' ) );
	}

	/** Durchsucht die Datenbank: nur über Compat::detect() aufrufen. */
	public static function scan(): bool {
		return Compat::scan_posts( LassoMigration::NEEDLES, 'post_type IN (%s, %s)', LassoMigration::POST_TYPES );
	}

	/**
	 * @param array|string $atts Attribute.
	 */
	public static function shortcode( $atts ): string {
		$resolved = self::resolve( is_array( $atts ) ? $atts : array() );
		return Compat::render( $resolved, self::note_text( $resolved ) );
	}

	/**
	 * Lasso-Attribute in eine eigene Darstellung übersetzen (Ausgabe, Prefetch, Beitrags-Check, Umschreiben).
	 *
	 * @param array<int|string, mixed> $atts Attribute.
	 * @return array{0: string, 1: array}
	 */
	public static function resolve( array $atts ): array {
		$flat   = array_change_key_case( array_map( 'strval', array_filter( $atts, 'is_scalar' ) ), CASE_LOWER );
		$type   = LassoMigration::type( $flat );
		$record = null;
		$group  = array();
		if ( in_array( $type, array( 'grid', 'list', 'gallery' ), true ) || ( '' !== trim( $flat['category'] ?? '' ) && '' === trim( $flat['id'] ?? '' ) ) ) {
			$group = self::group( trim( $flat['category'] ?? '' ) );
		} elseif ( 'table' !== $type ) {
			$record = self::record( (int) ( $flat['id'] ?? 0 ), trim( $flat['ref'] ?? $flat['rel'] ?? '' ) );
		}
		[ $action, $mapped ] = LassoMigration::map( $flat, $record, $group );
		[ $action, $mapped ] = (array) Hooks::filter( 'lasso_shortcode', array( $action, $mapped ), $flat ) + array( 'note', array() );
		return array( (string) $action, (array) $mapped );
	}

	/**
	 * Lasso-Link nach Post-ID (sonst Slug aus ref/rel): Ziel, ASIN, Titel, Bild, Button-Text.
	 *
	 * @return array<string, mixed>|null LassoMigration::record() oder null.
	 */
	public static function record( int $id, string $slug = '' ): ?array {
		$post = $id > 0 ? get_post( $id ) : null;
		if ( ( ! $post instanceof \WP_Post || ! in_array( $post->post_type, LassoMigration::POST_TYPES, true ) ) && '' !== $slug && function_exists( 'get_page_by_path' ) ) {
			foreach ( LassoMigration::POST_TYPES as $type ) {
				$post = get_page_by_path( sanitize_title( $slug ), OBJECT, $type );
				if ( $post instanceof \WP_Post ) {
					break;
				}
			}
		}
		if ( ! $post instanceof \WP_Post || ! in_array( $post->post_type, LassoMigration::POST_TYPES, true ) || 'trash' === $post->post_status ) {
			return null;
		}
		$id = (int) $post->ID;
		if ( array_key_exists( $id, self::$records ) ) {
			return self::$records[ $id ];
		}
		$lite    = 'surl' === $post->post_type;
		$details = self::url_details( $id, $lite );
		$meta    = static fn( string $key ): string => (string) get_post_meta( $id, $key, true );
		$record  = LassoMigration::record(
			array(
				'id'                => $id,
				'title'             => (string) $post->post_title,
				'url'               => '' !== (string) ( $details['redirect_url'] ?? '' ) ? (string) $details['redirect_url'] : $meta( '_surl_redirect' ),
				'product_id'        => (string) ( $details['product_id'] ?? '' ),
				'product_type'      => (string) ( $details['product_type'] ?? '' ),
				'amazon_product_id' => $meta( 'amazon_product_id' ),
				'image'             => $meta( $lite ? '_lasso_lite_custom_thumbnail' : 'lasso_custom_thumbnail' ),
				'button'            => $meta( $lite ? '_buy_btn_text' : 'buy_btn_text' ),
			)
		);
		$record = Hooks::filter( 'lasso_record', $record, $id );
		return self::$records[ $id ] = is_array( $record ) ? $record : null;
	}

	/**
	 * Zeile aus lasso_url_details (Pro) bzw. lasso_lite_url_details (Lite) – nur die Spalten, die es gibt.
	 *
	 * @return array<string, string>
	 */
	private static function url_details( int $id, bool $lite ): array {
		global $wpdb;
		$table = $wpdb->prefix . ( $lite ? 'lasso_lite_url_details' : 'lasso_url_details' );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Read of Lasso's own table (no WordPress API); cached per request in self::$records.
		static $exists = array();
		if ( ! isset( $exists[ $table ] ) ) {
			$exists[ $table ] = $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
		}
		if ( ! $exists[ $table ] ) {
			return array();
		}
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE lasso_id = %d LIMIT 1', $table, $id ), ARRAY_A );
		// phpcs:enable
		return is_array( $row ) ? array_intersect_key( array_map( 'strval', array_filter( $row, 'is_scalar' ) ), array_flip( array( 'redirect_url', 'product_id', 'product_type' ) ) ) : array();
	}

	/**
	 * Links einer Gruppe (category = Slug in lasso-cat bzw. lasso-lite-cat), nach Menü-Reihenfolge und Titel.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function group( string $slug ): array {
		if ( '' === $slug || ! function_exists( 'get_posts' ) ) {
			return array();
		}
		$out = array();
		foreach ( LassoMigration::TAXONOMIES as $index => $taxonomy ) {
			$ids = get_posts(
				array(
					'post_type'        => LassoMigration::POST_TYPES[ $index ],
					'post_status'      => 'publish',
					'posts_per_page'   => 50,
					'fields'           => 'ids',
					'orderby'          => array(
						'menu_order' => 'ASC',
						'title'      => 'ASC',
					),
					'suppress_filters' => true, // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.SuppressFilters_suppress_filters -- Lasso's own link post types in menu order; language plugins must not hide links.
					'no_found_rows'    => true,
					// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- One group per shortcode, limited to 50 links.
					'tax_query'        => array(
						array(
							'taxonomy' => $taxonomy,
							'field'    => 'slug',
							'terms'    => sanitize_title( $slug ),
						),
					),
				)
			);
			foreach ( (array) $ids as $id ) {
				$record = self::record( (int) $id );
				if ( null !== $record ) {
					$out[] = $record;
				}
			}
			if ( $out ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * Alle Lasso-Links (für Analyse und Umzug) nach ID ab $after.
	 *
	 * @return int[]
	 */
	public static function record_ids( int $after, int $limit ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One-off migration in batches (keyset pagination by ID).
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM %i WHERE post_type IN (%s, %s) AND post_status NOT IN ('trash', 'auto-draft') AND ID > %d ORDER BY ID ASC LIMIT %d", $wpdb->posts, LassoMigration::POST_TYPES[0], LassoMigration::POST_TYPES[1], $after, $limit ) );
		return array_map( 'intval', (array) $ids );
	}

	/**
	 * Hinweistext je Art (nur für Redakteure sichtbar).
	 *
	 * @param array{0: string, 1: array} $resolved [Aktion, Attribute].
	 */
	private static function note_text( array $resolved ): string {
		$kind  = (string) ( $resolved[1]['kind'] ?? '' );
		$value = (string) ( $resolved[1]['value'] ?? '' );
		return match ( $kind ) {
			/* translators: %s: Lasso link ID or slug */
			'link'  => sprintf( __( 'affilinode: the Lasso link %s was not found or has no target.', 'affilinode' ), $value ),
			/* translators: %s: slug of the Lasso group */
			'group' => sprintf( __( 'affilinode: the Lasso group “%s” contains no Amazon products. Links to other shops in a group are not shown.', 'affilinode' ), $value ),
			'table' => __( 'affilinode: Lasso comparison tables are not taken over. Build the table under Comparison tables in the affilinode dashboard and use [affilinode_compare table="…"].', 'affilinode' ),
			default => __( 'affilinode: this Lasso shortcode is not taken over.', 'affilinode' ),
		};
	}
}
