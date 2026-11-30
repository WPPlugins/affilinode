<?php
/**
 * Kompatibilität mit AffiliateTheme (affiliatetheme.io): übernimmt dessen Produkt-Shortcodes, solange das Theme
 * selbst NICHT aktiv ist. Die Produkt-Posts (Post-Type „product“ mit product_shops) bleiben in der Datenbank; die
 * Shortcodes verweisen auf ihre Post-IDs, affilinode liest daraus ASIN bzw. EAN und zeigt eigene Boxen.
 *
 * Zuordnung in AffiliateThemeMigration::map() (Quellen der Formate dort):
 *   [produkte|products include="…" layout="grid|list|table-x|table-y"] → [affilinode_products] bzw. [affilinode_compare]
 *   [produktvergleich|product_compare include="…"]                    → [affilinode_compare]
 *   [preisvergleich|price_compare id="…"]                             → [affilinode_offers]
 *   [infobox id="…"]                                                  → [affilinode_product]
 *   [price id="…"]                                                    → Preis als Text
 *   [top_rated]                                                       → für Redakteure ein Hinweis
 * Ohne include fragt affilinode die Produkt-Posts selbst ab (limit, orderby, order, exclude); Filter nach Taxonomie,
 * Preis oder Feldern bildet es nicht nach (Hinweis für Redakteure).
 *
 * Filter:
 *   affilinode_affiliatetheme_shortcode  Ergebnis der Zuordnung [Aktion, Attribute] anpassen
 *   affilinode_affiliatetheme_active     Erkennung „Theme läuft“ überschreiben
 *   affilinode_affiliatetheme_identifier Kennung eines Produkt-Posts anpassen
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class AffiliateTheme {

	private const DETECTED = 'affilinode_affiliatetheme_detected';

	private static ?bool $active = null;

	/** @var array<int, string> Post-ID → Kennung (je Anfrage). */
	private static array $resolved = array();

	public static function register_hooks(): void {
		add_action( 'init', array( self::class, 'register' ), 99 );
	}

	public static function register(): void {
		if ( ! self::active() ) {
			return;
		}
		foreach ( array_keys( AffiliateThemeMigration::SHORTCODES ) as $tag ) {
			// [products] und [price] sind allgemeine Namen (z. B. WooCommerce) – nie fremde Shortcodes überschreiben
			if ( shortcode_exists( $tag ) ) {
				continue;
			}
			add_shortcode(
				$tag,
				static function ( $atts, $content = null, $shortcode = '' ) {
					return self::output( (string) $shortcode, is_array( $atts ) ? $atts : array() );
				}
			);
			self::$tags[] = $tag;
		}
	}

	/** @var string[] Von diesem Plugin registrierte AffiliateTheme-Shortcodes. */
	private static array $tags = array();

	/**
	 * Die Shortcodes, die affilinode gerade übernimmt (für Prefetch und Beitrags-Check). Fremde Shortcodes
	 * gleichen Namens (z. B. [products] von WooCommerce) gehören nicht dazu.
	 *
	 * @return string[]
	 */
	public static function tags(): array {
		return self::active() ? self::$tags : array();
	}

	public static function active(): bool {
		if ( null !== self::$active ) {
			return self::$active;
		}
		$setting = (string) Settings::get( 'affiliatetheme_compat' );
		$on      = 'on' === $setting || ( 'auto' === $setting && self::has_data() );
		return self::$active = $on && ! self::theme_active();
	}

	public static function reset(): void {
		self::$active   = null;
		self::$resolved = array();
	}

	/** Läuft AffiliateTheme (als Theme oder Eltern-Theme)? Annahme: Verzeichnisname enthält „affiliatetheme“. */
	public static function theme_active(): bool {
		$template   = function_exists( 'get_template' ) ? strtolower( (string) get_template() ) : '';
		$stylesheet = function_exists( 'get_stylesheet' ) ? strtolower( (string) get_stylesheet() ) : '';
		$active     = str_contains( $template, 'affiliatetheme' ) || str_contains( $stylesheet, 'affiliatetheme' );
		return (bool) Hooks::filter( 'affiliatetheme_active', $active );
	}

	/** Gibt es AffiliateTheme-Produkte (Post-Type product mit product_shops)? Letzter bekannter Wert, Erneuerung per Cron (Compat::detect()). */
	public static function has_data(): bool {
		return Compat::detect( self::DETECTED, array( self::class, 'scan' ) );
	}

	/** Durchsucht die Datenbank: nur über Compat::detect() aufrufen. */
	public static function scan(): bool {
		global $wpdb;
		$found = false;
		if ( isset( $wpdb ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Existence check, cached in a transient right below.
			$found = (bool) $wpdb->get_var(
				$wpdb->prepare(
					'SELECT 1 FROM %i p JOIN %i m ON m.post_id = p.ID AND m.meta_key = %s WHERE p.post_type = %s LIMIT 1',
					$wpdb->posts,
					$wpdb->postmeta,
					AffiliateThemeMigration::MARKER_META,
					AffiliateThemeMigration::PRODUCT_TYPE
				)
			);
		}
		return $found;
	}

	/**
	 * Kennung (asin:/gtin:) eines AffiliateTheme-Produkt-Posts oder ''.
	 */
	public static function resolve( int $post_id ): string {
		if ( $post_id <= 0 ) {
			return '';
		}
		if ( isset( self::$resolved[ $post_id ] ) ) {
			return self::$resolved[ $post_id ];
		}
		$id   = '';
		$post = get_post( $post_id );
		if ( $post instanceof \WP_Post && AffiliateThemeMigration::PRODUCT_TYPE === $post->post_type && 'trash' !== $post->post_status ) {
			$meta = (array) get_post_meta( $post_id );
			if ( isset( $meta[ AffiliateThemeMigration::MARKER_META ] ) ) {
				$id = AffiliateThemeMigration::identifier( AffiliateThemeMigration::product( $post_id, (string) $post->post_title, $meta ) );
			}
		}
		$id = (string) Hooks::filter( 'affiliatetheme_identifier', $id, $post_id );
		return self::$resolved[ $post_id ] = '' === $id || array() === Shortcodes::ids( $id ) ? '' : Shortcodes::ids( $id )[0];
	}

	/**
	 * @param array<int|string, mixed> $atts Attribute.
	 */
	private static function output( string $tag, array $atts ): string {
		$shortcodes                     = Plugin::instance()->shortcodes();
		$current                        = function_exists( 'get_the_ID' ) ? (int) get_the_ID() : 0;
		[ $action, $mapped, $filtered ] = self::resolve_shortcode( $tag, $atts, $current );
		$note                           = '';
		if ( '' !== $filtered ) {
			/* translators: %s: attribute names */
			$note = $shortcodes->note( sprintf( __( 'affilinode: the AffiliateTheme filters (%s) are not taken over; the newest products are shown instead.', 'affilinode' ), $filtered ) );
		}

		switch ( $action ) {
			case 'affilinode_product':
			case 'affilinode_products':
			case 'affilinode_compare':
			case 'affilinode_offers':
				return $note . $shortcodes->shortcode( $mapped, null, $action );
			case 'field':
				return $shortcodes->inline( (string) ( $mapped['id'] ?? '' ), (string) ( $mapped['field'] ?? '' ) );
		}
		$kind  = (string) ( $mapped['kind'] ?? '' );
		$value = (string) ( $mapped['value'] ?? '' );
		return $note . $shortcodes->note(
			'top_rated' === $kind
				? __( 'affilinode: the AffiliateTheme top list [top_rated] is not taken over. Please replace it with an affilinode list.', 'affilinode' )
				/* translators: %s: post IDs */
				: sprintf( __( 'affilinode: no ASIN or EAN is stored for the AffiliateTheme products “%s”.', 'affilinode' ), $value )
		);
	}

	/**
	 * Einen AffiliateTheme-Shortcode in eine eigene Darstellung übersetzen – gemeinsam für die Ausgabe, den
	 * Prefetch und den Beitrags-Check. [produkte] ohne include fragt die neuesten Produkt-Posts ab.
	 *
	 * @param array<int|string, mixed> $atts    Attribute.
	 * @param int                      $current Beitrag, in dem der Shortcode steht (0 = unbekannt).
	 * @return array{0: string, 1: array, 2: string} [Aktion, Attribute, nicht übernommene Filter-Attribute]
	 */
	public static function resolve_shortcode( string $tag, array $atts, int $current = 0 ): array {
		$resolve  = array( self::class, 'resolve' );
		$result   = AffiliateThemeMigration::map( $tag, $atts, $resolve, $current );
		$filtered = '';
		if ( 'query' === $result[0] ) {
			$query    = $result[1];
			$filtered = (string) ( $query['filtered'] ?? '' );
			$ids      = self::query( $query );
			$result   = $ids
				? AffiliateThemeMigration::map( $tag, array( 'include' => implode( ',', $ids ) ) + array_diff_key( $atts, array( 'include' => 1, 'limit' => 1 ) ), $resolve, $current )
				: array( 'note', array( 'kind' => 'unresolved', 'value' => '' ) );
		}
		[ $action, $mapped ] = (array) Hooks::filter( 'affiliatetheme_shortcode', $result, $tag, $atts ) + array( 'note', array() );
		return array( (string) $action, (array) $mapped, $filtered );
	}

	/**
	 * Produkt-Posts für [produkte] ohne include.
	 *
	 * @param array<string, string> $query limit, orderby, order, exclude.
	 * @return int[]
	 */
	private static function query( array $query ): array {
		// Je Anfrage nur einmal abfragen: Prefetch und Ausgabe stellen dieselbe Frage.
		static $done = array();
		$key         = md5( (string) wp_json_encode( $query ) );
		if ( isset( $done[ $key ] ) ) {
			return $done[ $key ];
		}
		$ids = get_posts(
			array(
				'post_type'        => AffiliateThemeMigration::PRODUCT_TYPE,
				'post_status'      => 'publish',
				'numberposts'      => max( 1, min( 24, (int) ( $query['limit'] ?? 12 ) ) ),
				'orderby'          => (string) ( $query['orderby'] ?? 'date' ),
				'order'            => 'ASC' === ( $query['order'] ?? '' ) ? 'ASC' : 'DESC',
				'exclude'          => AffiliateThemeMigration::post_ids( (string) ( $query['exclude'] ?? '' ) ),
				'fields'           => 'ids',
				'no_found_rows'    => true,
				'suppress_filters' => false,
				'meta_query'       => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					array(
						'key'     => AffiliateThemeMigration::MARKER_META,
						'compare' => 'EXISTS',
					),
				),
			)
		);
		return $done[ $key ] = array_map( 'intval', (array) $ids );
	}
}
