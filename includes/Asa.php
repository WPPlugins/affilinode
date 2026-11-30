<?php
/**
 * Kompatibilität mit ASA1 (AmazonSimpleAdmin) und ASA2 (Amazon Simple Affiliate): übernimmt [asa]ASIN[/asa],
 * [asa_collection], [asa2 …], [asa2_img], [asa2_textlink] und [asa2_collection] – je Shortcode nur, solange das
 * zugehörige Plugin NICHT aktiv ist und kein anderes Plugin den Namen belegt (ASA2 gibt mit „ASA 1 support“ auch
 * [asa] aus; dann bleibt es bei ASA2).
 *
 * Zuordnung in AsaMigration::map() (Quellen der Formate dort):
 *   [asa]ASIN[/asa], [asa2]ASIN[/asa2]      → [affilinode_product] (Box bzw. Karte je Template-Name)
 *   [asa2 id|ids="…"]                       → ASIN(s) aus den ASA2-Produkten (Post-Type asa2_repo)
 *   [asa2_img]ASIN[/asa2_img]               → verlinktes Produktbild (Feld thumb)
 *   [asa2_textlink asin|id="…"]Text[/…]     → Textlink
 *   [asa_collection]Label[/asa_collection]  → [affilinode_products] aus der ASA1-Sammlung (Tabellen asa_collection*)
 *   [asa2_collection], [asa2_smart_collection], [asa2_keywords] → Hinweis für Redakteure
 *   tracking_id="…" (ASA2)                  → Attribut tracking (eigene Amazon-Tracking-ID der Box)
 * Filter:
 *   affilinode_asa_shortcode   Ergebnis der Zuordnung [Aktion, Attribute] anpassen
 *   affilinode_asa_active      Erkennung „ASA1/ASA2 läuft“ überschreiben (zweites Argument: asa1|asa2)
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class Asa {

	private const DETECTED = 'affilinode_asa_detected';

	private static ?bool $active = null;

	/** @var string[] Von diesem Plugin registrierte ASA-Shortcodes. */
	private static array $tags = array();

	public static function register_hooks(): void {
		add_action( 'init', array( self::class, 'register' ), 99 );
	}

	public static function register(): void {
		if ( ! self::active() ) {
			return;
		}
		foreach ( AsaMigration::TAGS as $tag ) {
			$asa1 = in_array( $tag, AsaMigration::ASA1_TAGS, true );
			// Nie fremde Shortcodes überschreiben; [asa] nicht, solange ASA1 läuft, [asa2…] nicht, solange ASA2 läuft
			if ( shortcode_exists( $tag ) || self::plugin_active( $asa1 ? 'asa1' : 'asa2' ) ) {
				continue;
			}
			add_shortcode(
				$tag,
				static function ( $atts, $content = null, $shortcode = '' ) {
					return self::output( (string) $shortcode, is_array( $atts ) ? $atts : array(), is_string( $content ) ? wp_strip_all_tags( $content ) : '' );
				}
			);
			self::$tags[] = $tag;
		}
	}

	/**
	 * Die ASA-Shortcodes, die affilinode gerade übernimmt (für Prefetch und Beitrags-Check).
	 *
	 * @return string[]
	 */
	public static function tags(): array {
		return self::active() ? self::$tags : array();
	}

	/** Kompatibilitätsmodus wirksam? (Mindestens eines der beiden Plugins ist aus.) */
	public static function active(): bool {
		if ( null !== self::$active ) {
			return self::$active;
		}
		return self::$active = Compat::enabled( 'asa_compat', array( self::class, 'has_data' ), static fn() => self::plugin_active( 'asa1' ) && self::plugin_active( 'asa2' ) );
	}

	public static function reset(): void {
		self::$active = null;
	}

	/**
	 * Läuft ASA1 bzw. ASA2? BELEGT (ASA1-Code): Klasse AmazonSimpleAdmin, Konstante ASA_BASE_FILE, Pfad
	 * amazonsimpleadmin/amazonsimpleadmin.php. ASA2: Ordner amazon-simple-affiliate (Installationsanleitung, BELEGT);
	 * Funktion asa2_render_product (Changelog, BELEGT); weitere Merkmale nicht dokumentiert.
	 */
	public static function plugin_active( string $which ): bool {
		if ( 'asa1' === $which ) {
			$active = class_exists( 'AmazonSimpleAdmin' ) || defined( 'ASA_BASE_FILE' ) || Compat::plugin_listed( array( 'amazonsimpleadmin/' ) );
		} else {
			$active = function_exists( 'asa2_render_product' ) || Compat::plugin_listed( array( 'amazon-simple-affiliate/', 'asa2/' ) );
		}
		return (bool) Hooks::filter( 'asa_active', $active, $which );
	}

	/** Gibt es ASA-Shortcodes in Beiträgen? Letzter bekannter Wert, Erneuerung per Cron (Compat::detect()). */
	public static function has_data(): bool {
		return Compat::detect( self::DETECTED, array( self::class, 'scan' ) );
	}

	/** Durchsucht die Datenbank: nur über Compat::detect() aufrufen. */
	public static function scan(): bool {
		return Compat::scan_posts( array( '[asa]', '[asa ', '[asa2', '[asa_collection' ) );
	}

	/**
	 * @param array<int|string, mixed> $atts Attribute.
	 */
	private static function output( string $tag, array $atts, string $content ): string {
		$resolved = self::resolve( $tag, self::wp_atts( $tag, $atts ), $content );
		return Compat::render( $resolved, self::note_text( $resolved ) );
	}

	/**
	 * Attribute aus shortcode_parse_atts() wie ASA lesen (ASA1: Kommas raus, siehe AsaMigration::parse_atts()).
	 *
	 * @param array<int|string, mixed> $atts Attribute von WordPress.
	 * @return array<int|string, string>
	 */
	public static function wp_atts( string $tag, array $atts ): array {
		return AsaMigration::parse_atts( self::raw_atts( $atts ), in_array( $tag, AsaMigration::ASA1_TAGS, true ) );
	}

	/**
	 * Attribute von WordPress zurück in Text (ASA liest sie selbst, inklusive Komma-Schreibweise).
	 *
	 * @param array<int|string, mixed> $atts Attribute.
	 */
	private static function raw_atts( array $atts ): string {
		$parts = array();
		foreach ( $atts as $key => $value ) {
			if ( ! is_scalar( $value ) ) {
				continue;
			}
			$value   = str_replace( '"', '', (string) $value );
			$parts[] = is_int( $key ) ? '"' . $value . '"' : $key . '="' . $value . '"';
		}
		return implode( ' ', $parts );
	}

	/**
	 * ASA-Attribute in eine eigene Darstellung übersetzen – gemeinsam für Ausgabe, Prefetch, Beitrags-Check und
	 * Umschreiben. Sammlungen und ASA2-Produkte werden hier aus der Datenbank aufgelöst.
	 *
	 * @param array<int|string, string> $atts    Attribute (AsaMigration::parse_atts()).
	 * @param string                    $content Eingeschlossener Inhalt.
	 * @return array{0: string, 1: array}
	 */
	public static function resolve( string $tag, array $atts, string $content = '' ): array {
		[ $action, $mapped ] = AsaMigration::map( $tag, $atts, $content );
		if ( 'collection' === $action ) {
			$asins = self::collection_asins( (string) $mapped['label'], (int) $mapped['limit'], '1' === ( $mapped['random'] ?? '' ) );
			[ $action, $mapped ] = $asins
				? AsaMigration::products( array_map( static fn( $a ) => 'asin:' . $a, $asins ), (string) $mapped['display'], (string) ( $mapped['tracking'] ?? '' ) )
				: array(
					'note',
					array(
						'kind'  => 'collection',
						'value' => (string) $mapped['label'],
					),
				);
		} elseif ( 'repo' === $action ) {
			$ids      = array();
			$tracking = (string) ( $mapped['tracking'] ?? '' );
			foreach ( preg_split( '/[\s,]+/', (string) $mapped['ids'], -1, PREG_SPLIT_NO_EMPTY ) ?: array() as $ref ) {
				$asin = self::repo_asin( $ref );
				if ( '' !== $asin ) {
					$ids[] = 'asin:' . $asin;
				}
			}
			$with = static function ( array $out ) use ( $tracking ): array {
				if ( '' !== $tracking ) {
					$out['tracking'] = $tracking;
				}
				return $out;
			};
			if ( ! $ids ) {
				[ $action, $mapped ] = array(
					'note',
					array(
						'kind'  => 'repo',
						'value' => (string) $mapped['ids'],
					),
				);
			} elseif ( '' !== (string) $mapped['field'] || 1 === count( $ids ) ) {
				$tag_for = 'thumb' === $mapped['field'] ? 'asa2_img' : ( 'link' === $mapped['field'] ? 'asa2_textlink' : 'asa2' );
				[ $action, $mapped ] = AsaMigration::product( $tag_for, $ids[0], array( 'title' => (string) $mapped['title'] ), (string) $mapped['text'], (string) $mapped['display'], $with );
			} else {
				[ $action, $mapped ] = AsaMigration::products( $ids, (string) $mapped['display'], $tracking );
			}
		}
		[ $action, $mapped ] = (array) Hooks::filter( 'asa_shortcode', array( $action, $mapped ), $tag, $atts ) + array( 'note', array() );
		return array( (string) $action, (array) $mapped );
	}

	/**
	 * ASINs einer ASA1-Sammlung nach ihrem Namen (Tabellen BELEGT, siehe AsaMigration).
	 *
	 * @return string[]
	 */
	public static function collection_asins( string $label, int $limit, bool $random = false ): array {
		global $wpdb;
		if ( '' === $label || ! isset( $wpdb ) ) {
			return array();
		}
		$table = $wpdb->prefix . AsaMigration::COLLECTION_TABLE;
		$items = $wpdb->prefix . AsaMigration::COLLECTION_ITEM_TABLE;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Read of the ASA1 collection tables (no WordPress API); the shortcode output is cached by the renderer.
		if ( $table !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) {
			return array();
		}
		$rows = (array) $wpdb->get_col(
			$wpdb->prepare(
				'SELECT i.collection_item_asin FROM %i i JOIN %i c ON c.collection_id = i.collection_id WHERE c.collection_label = %s ORDER BY i.collection_item_timestamp DESC, i.collection_item_id DESC LIMIT %d',
				$items,
				$table,
				$label,
				200
			)
		);
		// phpcs:enable
		$asins = MigrationRequests::asin_list( implode( ',', array_map( 'strval', $rows ) ), 200 );
		if ( $random ) {
			// type=random wie ASA1, aber je Tag fest (gleiche Seite → gleiche Produkte, Cache bleibt gültig)
			$seed = crc32( $label . gmdate( 'Y-m-d' ) );
			usort( $asins, static fn( $a, $b ) => crc32( $a . $seed ) <=> crc32( $b . $seed ) );
		}
		return array_slice( $asins, 0, max( 1, $limit ) );
	}

	/** Alle Sammlungsnamen mit ihren ASINs (für den Umzug), höchstens 5000 ASINs. @return string[] */
	public static function all_collection_asins(): array {
		global $wpdb;
		$items = $wpdb->prefix . AsaMigration::COLLECTION_ITEM_TABLE;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One-off read for the move.
		if ( $items !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $items ) ) ) ) {
			return array();
		}
		$rows = (array) $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT collection_item_asin FROM %i LIMIT %d', $items, 5000 ) );
		// phpcs:enable
		return MigrationRequests::asin_list( implode( ',', array_map( 'strval', $rows ) ), 5000 );
	}

	/** ASIN eines ASA2-Produkts nach Post-ID oder Slug (ANGENOMMEN: ASIN in einem Meta mit „asin“ im Namen). */
	public static function repo_asin( string $ref ): string {
		$ref = trim( $ref );
		if ( MigrationRequests::is_asin( strtoupper( $ref ) ) ) {
			return strtoupper( $ref );
		}
		$post = null;
		if ( ctype_digit( $ref ) ) {
			$post = get_post( (int) $ref );
		} elseif ( '' !== $ref && function_exists( 'get_page_by_path' ) ) {
			$post = get_page_by_path( sanitize_title( $ref ), OBJECT, AsaMigration::REPO_TYPE );
		}
		if ( ! $post instanceof \WP_Post || AsaMigration::REPO_TYPE !== $post->post_type || 'trash' === $post->post_status ) {
			return '';
		}
		return AsaMigration::repo_asin( (array) get_post_meta( (int) $post->ID ) );
	}

	/**
	 * Hinweistext zu einer Zuordnung (nur für Redakteure sichtbar).
	 *
	 * @param array{0: string, 1: array} $resolved [Aktion, Attribute].
	 */
	private static function note_text( array $resolved ): string {
		$kind  = (string) ( $resolved[1]['kind'] ?? '' );
		$value = (string) ( $resolved[1]['value'] ?? '' );
		return match ( $kind ) {
			/* translators: %s: value between [asa] and [/asa] */
			'asin'            => sprintf( __( 'affilinode: “%s” is not a valid ASIN.', 'affilinode' ), $value ),
			/* translators: %s: name of the ASA collection */
			'collection'      => sprintf( __( 'affilinode: the ASA collection “%s” was not found or contains no ASINs.', 'affilinode' ), $value ),
			/* translators: %s: product IDs of ASA2 */
			'repo'            => sprintf( __( 'affilinode: no ASIN found for the ASA2 product %s.', 'affilinode' ), $value ),
			'asa2_collection' => __( 'affilinode: ASA2 collections are not taken over. Replace the shortcode with [affilinode_products ids="…"] or an affilinode list.', 'affilinode' ),
			default           => __( 'affilinode: this ASA shortcode is not taken over.', 'affilinode' ),
		};
	}
}
