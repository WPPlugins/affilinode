<?php
/**
 * Kompatibilität mit AAWP: übernimmt [amazon …]-Shortcodes und AAWP-Blöcke, solange AAWP selbst NICHT aktiv ist.
 *
 * Die Zuordnung liegt in AawpMigration::map() (reine Funktion, siehe dort auch die Quellen der Formate):
 *   box       → [affilinode_product] bzw. [affilinode_products] (mehrere ASINs, grid="…")
 *   fields    → Einzelfeld (siehe AawpMigration::FIELDS) bzw. [affilinode_button] (value="button"); value="prime" →
 *               Hinweis für Redakteure (Amazon liefert keine Prime-Angabe mehr, Shortcodes::prime_note())
 *   link      → Textlink
 *   table     → [affilinode_compare] aus den ASINs der AAWP-Tabelle
 *   bestseller/new → [affilinode_amazon_list]: dynamische Amazon-Liste zum Stichwort, die affilinode beim ersten
 *                    Abruf anlegt und höchstens alle 24 h aus Amazon aktualisiert (nur ein BrowseNode ohne
 *                    Stichwort → Hinweis für Redakteure)
 *   tracking_id="…" → Attribut tracking (eigene Amazon-Tracking-ID, TrackingId.php) bei allen Arten
 *   orderby/order, filterby/filter → Sortieren und Filtern (#69) bei mehreren Boxen und Listen
 *                    (AawpMigration::arrangement(): sort bzw. order, only_available, min_discount)
 * Filter:
 *   affilinode_aawp_shortcode     Ergebnis der Zuordnung [Aktion, Attribute] anpassen
 *   affilinode_aawp_active        Erkennung „AAWP läuft“ überschreiben
 *   affilinode_aawp_table_asins   ASINs einer Tabelle anpassen (z. B. bei abweichender Speicherung)
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class Aawp {

	public const TAG = 'amazon';

	private const DETECTED = 'affilinode_aawp_detected';

	private static ?bool $active = null;

	/** Hat dieses Plugin [amazon] registriert (und nicht ein anderes)? */
	private static bool $shortcode = false;

	public static function register_hooks(): void {
		add_action( 'init', array( self::class, 'register' ), 99 );
	}

	public static function register(): void {
		if ( ! self::active() ) {
			return;
		}
		if ( ! shortcode_exists( self::TAG ) ) {
			add_shortcode( self::TAG, array( self::class, 'shortcode' ) );
			self::$shortcode = true;
		}
		add_filter( 'render_block', array( self::class, 'render_block' ), 10, 2 );
	}

	/** Übernimmt affilinode die [amazon]-Shortcodes (für Prefetch und Beitrags-Check)? */
	public static function handles_shortcode(): bool {
		return self::$shortcode && self::active();
	}

	/** Kompatibilitätsmodus wirksam? */
	public static function active(): bool {
		if ( null !== self::$active ) {
			return self::$active;
		}
		$setting = (string) Settings::get( 'aawp_compat' );
		$on      = 'on' === $setting || ( 'auto' === $setting && self::has_data() );
		return self::$active = $on && ! self::plugin_active();
	}

	public static function reset(): void {
		self::$active = null;
	}

	/**
	 * Läuft AAWP selbst? (Annahme: Konstanten/Klassen des Plugins; zusätzlich der Plugin-Pfad in active_plugins.)
	 */
	public static function plugin_active(): bool {
		$active = defined( 'AAWP_VERSION' ) || defined( 'AAWP_PLUGIN_FILE' ) || defined( 'AAWP_PLUGIN_DIR' ) || class_exists( 'AAWP_Core' ) || class_exists( 'AAWP' ) || function_exists( 'aawp' );
		if ( ! $active && function_exists( 'get_option' ) ) {
			foreach ( (array) get_option( 'active_plugins', array() ) as $plugin ) {
				if ( is_string( $plugin ) && str_starts_with( strtolower( $plugin ), 'aawp/' ) ) {
					$active = true;
					break;
				}
			}
		}
		return (bool) Hooks::filter( 'aawp_active', $active );
	}

	/** Gibt es AAWP-Inhalte (Tabellen oder [amazon …] in Beiträgen)? Letzter bekannter Wert, Erneuerung per Cron (Compat::detect()). */
	public static function has_data(): bool {
		return Compat::detect( self::DETECTED, array( self::class, 'scan' ) );
	}

	/** Durchsucht die Datenbank (Tabellenscan): nur über Compat::detect() aufrufen. */
	public static function scan(): bool {
		global $wpdb;
		$found = false;
		if ( isset( $wpdb ) ) {
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Existence check, cached in a transient right below.
			$found = (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i WHERE post_type = %s LIMIT 1', $wpdb->posts, AawpMigration::TABLE_TYPE ) )
				|| (bool) $wpdb->get_var(
					$wpdb->prepare(
						"SELECT 1 FROM %i WHERE post_status IN ('publish', 'future', 'draft', 'pending', 'private') AND (post_content LIKE %s OR post_content LIKE %s) LIMIT 1",
						$wpdb->posts,
						'%' . $wpdb->esc_like( '[amazon ' ) . '%',
						'%' . $wpdb->esc_like( '<!-- wp:aawp/' ) . '%'
					)
				);
			// phpcs:enable
		}
		return $found;
	}

	/**
	 * @param array|string $atts      Attribute.
	 * @param string|null  $content   Eingeschlossener Inhalt (Linktext).
	 */
	public static function shortcode( $atts, $content = null ): string {
		return self::output( is_array( $atts ) ? $atts : array(), is_string( $content ) ? wp_strip_all_tags( $content ) : '' );
	}

	/**
	 * AAWP-Blöcke (Name „aawp/…“) ohne registrierten Block-Typ – also bei deaktiviertem AAWP – selbst ausgeben.
	 *
	 * @param string $html  Bisherige Ausgabe.
	 * @param array  $block Geparster Block.
	 */
	public static function render_block( $html, $block ): string {
		$name = is_array( $block ) ? (string) ( $block['blockName'] ?? '' ) : '';
		if ( ! str_starts_with( $name, 'aawp/' ) || ( class_exists( '\WP_Block_Type_Registry' ) && \WP_Block_Type_Registry::get_instance()->is_registered( $name ) ) ) {
			return (string) $html;
		}
		$atts = AawpMigration::block_atts( (array) ( $block['attrs'] ?? array() ) );
		if ( ! $atts ) {
			// Gespeichertes HTML mit Shortcode wird von do_shortcode ohnehin übersetzt
			return (string) $html;
		}
		return self::output( $atts, '' );
	}

	/**
	 * @param array<int|string, mixed> $atts AAWP-Attribute.
	 */
	private static function output( array $atts, string $content ): string {
		$shortcodes          = Plugin::instance()->shortcodes();
		[ $action, $mapped ] = self::resolve( $atts, $content );

		switch ( $action ) {
			case 'affilinode_product':
			case 'affilinode_products':
			case 'affilinode_button':
			case 'affilinode_compare':
			case 'affilinode_amazon_list':
				return $shortcodes->shortcode( $mapped, null, $action );
			case 'field':
				return $shortcodes->inline(
					(string) ( $mapped['id'] ?? '' ),
					(string) ( $mapped['field'] ?? '' ),
					(string) ( $mapped['text'] ?? '' ),
					array_intersect_key(
						$mapped,
						array(
							'image'    => true,
							'tracking' => true,
						)
					)
				);
			case 'table':
				// resolve() macht aus einer Tabelle mit ASINs einen Vergleich; hier bleibt nur die leere Tabelle.
				/* translators: %s: ID of the AAWP table */
				return $shortcodes->note( sprintf( __( 'affilinode: the AAWP table %s contains no recognisable ASINs.', 'affilinode' ), (string) ( $mapped['table'] ?? '' ) ) );
		}
		return $shortcodes->note( self::note_text( (string) ( $mapped['kind'] ?? '' ), (string) ( $mapped['value'] ?? '' ) ) );
	}

	/**
	 * AAWP-Attribute in eine eigene Darstellung übersetzen – gemeinsam für die Ausgabe, den Prefetch und den
	 * Beitrags-Check. Eine AAWP-Tabelle mit ASINs wird zum [affilinode_compare]; ohne ASINs bleibt die Aktion „table“.
	 *
	 * @param array<int|string, mixed> $atts    AAWP-Attribute.
	 * @param string                   $content Eingeschlossener Inhalt (Linktext).
	 * @return array{0: string, 1: array} [Aktion, Attribute]: affilinode_product, affilinode_products, affilinode_button,
	 *                                    affilinode_compare, affilinode_amazon_list, field, table oder note.
	 */
	public static function resolve( array $atts, string $content = '' ): array {
		[ $action, $mapped ] = AawpMigration::map( $atts, $content );
		[ $action, $mapped ] = (array) Hooks::filter( 'aawp_shortcode', array( $action, $mapped ), $atts ) + array( 'note', array() );
		$mapped              = (array) $mapped;
		if ( 'table' === $action ) {
			$asins = self::table_asins( (int) ( $mapped['table'] ?? 0 ) );
			if ( $asins ) {
				$compare = array( 'ids' => implode( ',', array_map( static fn( $a ) => 'asin:' . $a, $asins ) ) );
				if ( '' !== (string) ( $mapped['tracking'] ?? '' ) ) {
					$compare['tracking'] = (string) $mapped['tracking'];
				}
				return array( 'affilinode_compare', $compare );
			}
		}
		return array( (string) $action, $mapped );
	}

	/** Hinweistext je Art (nur für Redakteure sichtbar). */
	private static function note_text( string $kind, string $value ): string {
		return match ( $kind ) {
			/* translators: %s: Amazon browse node ID of the AAWP list */
			'list_node'  => sprintf( __( 'affilinode: the AAWP list for the Amazon category %s needs a search term – add keywords="…" to the shortcode or use [affilinode_amazon_list keyword="…" node="…"].', 'affilinode' ), $value ),
			'prime'      => Shortcodes::prime_note(),
			/* translators: %s: value of value="…" */
			'fields'     => sprintf( __( 'affilinode: the AAWP field “%s” is not taken over.', 'affilinode' ), $value ),
			/* translators: %s: attribute value */
			'box', 'link', 'table' => sprintf( __( 'affilinode: “%s” is not a valid ASIN or table ID.', 'affilinode' ), $value ),
			default      => __( 'affilinode: this AAWP shortcode is not taken over.', 'affilinode' ),
		};
	}

	/**
	 * ASINs einer AAWP-Tabelle aus ihren Post-Meta (siehe AawpMigration::table_asins()).
	 *
	 * @return string[]
	 */
	public static function table_asins( int $table_id ): array {
		if ( $table_id <= 0 ) {
			return array();
		}
		$post = get_post( $table_id );
		// Annahme: Post-Type aawp_table; andere AAWP-Typen („aawp_…“) werden ebenfalls akzeptiert
		if ( ! $post instanceof \WP_Post || ! str_starts_with( (string) $post->post_type, 'aawp' ) || 'trash' === $post->post_status ) {
			return array();
		}
		$asins = AawpMigration::table_asins( (array) get_post_meta( $table_id ) );
		return array_values( array_filter( (array) Hooks::filter( 'aawp_table_asins', $asins, $table_id ), static fn( $a ) => is_string( $a ) && MigrationRequests::is_asin( $a ) ) );
	}
}
