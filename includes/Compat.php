<?php
/**
 * Gemeinsame Ausgabe der Kompatibilitätsschichten für Lasso, AmaLinks Pro und ASA1/ASA2 (Lasso.php, AmaLinks.php,
 * Asa.php): eine Zuordnung [Aktion, Attribute] als affilinode-Darstellung ausgeben – wie Aawp::output().
 *
 *   affilinode_product|_products|_button|_compare|_amazon_list  eigener Shortcode
 *   field   Einzelfeld bzw. Textlink (Shortcodes::inline())
 *   link    fremder Affiliate-Link (z. B. Lasso-Link auf einen anderen Shop): derselbe Link als normales HTML –
 *           affilinode ersetzt ihn nicht und hängt kein eigenes Tracking an
 *   note    Hinweis nur für Redakteure
 *
 * Außerdem: die Einstellung je Quelle (auto|on|off) und die Prüfung, ob ein anderes aktives Plugin den Shortcode
 * schon belegt (dann übernimmt affilinode ihn nie).
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class Compat {

	/**
	 * Zuordnung ausgeben.
	 *
	 * @param array{0: string, 1: array} $resolved [Aktion, Attribute].
	 * @param string                     $note     Hinweistext für „note“ (nur Redakteure sehen ihn).
	 */
	public static function render( array $resolved, string $note ): string {
		$shortcodes = Plugin::instance()->shortcodes();
		$action     = (string) ( $resolved[0] ?? 'note' );
		$mapped     = (array) ( $resolved[1] ?? array() );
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
			case 'link':
				$html = MigrationRewrite::link_html( (string) ( $mapped['url'] ?? '' ), (string) ( $mapped['text'] ?? '' ), (string) ( $mapped['image'] ?? '' ) );
				return '' !== $html ? $html : $shortcodes->note( $note );
		}
		return $shortcodes->note( $note );
	}

	/**
	 * Kompatibilitätsmodus laut Einstellung (auto = nur mit erkannten Daten) und ohne laufendes Original-Plugin.
	 *
	 * @param callable(): bool $has_data      Daten erkannt?
	 * @param callable(): bool $plugin_active Läuft das Original?
	 */
	public static function enabled( string $setting_key, callable $has_data, callable $plugin_active ): bool {
		$setting = (string) Settings::get( $setting_key );
		$on      = 'on' === $setting || ( 'auto' === $setting && $has_data() );
		return $on && ! $plugin_active();
	}

	/**
	 * Steht eines der Plugins in active_plugins (auch netzwerkweit)? Vergleich über den Anfang des Pfads, z. B.
	 * „lasso/“.
	 *
	 * @param string[] $prefixes Verzeichnisse bzw. Dateien in wp-content/plugins.
	 */
	public static function plugin_listed( array $prefixes ): bool {
		if ( ! function_exists( 'get_option' ) ) {
			return false;
		}
		$plugins = (array) get_option( 'active_plugins', array() );
		if ( function_exists( 'is_multisite' ) && is_multisite() ) {
			$plugins = array_merge( $plugins, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}
		foreach ( $plugins as $plugin ) {
			foreach ( $prefixes as $prefix ) {
				if ( is_string( $plugin ) && str_starts_with( strtolower( $plugin ), $prefix ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/** Einmaliges Cron-Ereignis: Erkennung eines Fremd-Plugins im Hintergrund erneuern (Argument: Name des Transients). */
	public const REFRESH_HOOK = 'affilinode_detect_refresh';

	/** Zuletzt bekannte Ergebnisse je Erkennung (Name des Transients → '1'|'0'), im Autoload. */
	public const LAST_OPTION = 'affilinode_detected_last';

	/** Lebensdauer des Transients der Erkennung. */
	private const FRESH_FOR = 12 * HOUR_IN_SECONDS;

	public static function register_hooks(): void {
		add_action( self::REFRESH_HOOK, array( self::class, 'refresh_cron' ) );
	}

	/**
	 * Die Erkennungen: Name des Transients → Funktion, die die Datenbank durchsucht. Nur diese dürfen per Cron laufen.
	 *
	 * @return array<string, callable(): bool>
	 */
	public static function scanners(): array {
		return array(
			'affilinode_atkp_detected'           => array( Atkp::class, 'scan' ),
			'affilinode_aawp_detected'           => array( Aawp::class, 'scan' ),
			'affilinode_affiliatetheme_detected' => array( AffiliateTheme::class, 'scan' ),
			'affilinode_lasso_detected'          => array( Lasso::class, 'scan' ),
			'affilinode_amalinks_detected'       => array( AmaLinks::class, 'scan' ),
			'affilinode_asa_detected'            => array( Asa::class, 'scan' ),
		);
	}

	/**
	 * Darf diese Anfrage Langsames tun (Tabellenscan, Abruf der API mit Zeitlimit)? Nur Administration (ohne AJAX),
	 * WP-CLI und Cron – nie eine Frontend-Anfrage eines Besuchers. Auch von Policy genutzt.
	 */
	public static function slow_allowed(): bool {
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return true;
		}
		if ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() ) {
			return true;
		}
		return function_exists( 'is_admin' ) && is_admin() && ! ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() );
	}

	/**
	 * Ergebnis einer Erkennung: frisch aus dem Transient; sonst der zuletzt bekannte Wert (ohne Wert: '0' = nein) und
	 * die Prüfung später per Cron. Nur in der Administration, per WP-CLI und im Cron wird sofort gesucht.
	 *
	 * @param string           $transient Name des Transients (ohne Präfix _transient_), zugleich Schlüssel der Erkennung.
	 * @param callable(): bool $scan      Durchsucht die Datenbank.
	 */
	public static function detect( string $transient, callable $scan ): bool {
		$cached = get_transient( $transient );
		if ( false !== $cached ) {
			return '1' === $cached;
		}
		if ( self::slow_allowed() ) {
			return self::store( $transient, (bool) $scan() );
		}
		if ( function_exists( 'wp_schedule_single_event' ) && ! wp_next_scheduled( self::REFRESH_HOOK, array( $transient ) ) ) {
			wp_schedule_single_event( time() + 5, self::REFRESH_HOOK, array( $transient ) );
		}
		$last = get_option( self::LAST_OPTION, array() );
		return is_array( $last ) && '1' === ( $last[ $transient ] ?? '0' );
	}

	/** Ergebnis im Transient und als letzten bekannten Wert speichern. */
	private static function store( string $transient, bool $found ): bool {
		set_transient( $transient, $found ? '1' : '0', self::FRESH_FOR );
		$last = get_option( self::LAST_OPTION, array() );
		$last = is_array( $last ) ? $last : array();
		if ( ( $last[ $transient ] ?? null ) !== ( $found ? '1' : '0' ) ) {
			$last[ $transient ] = $found ? '1' : '0';
			update_option( self::LAST_OPTION, $last, true );
		}
		return $found;
	}

	/** Cron: eine Erkennung erneuern (nur bekannte Namen). */
	public static function refresh_cron( $transient = '' ): void {
		$scanners = self::scanners();
		if ( is_string( $transient ) && isset( $scanners[ $transient ] ) ) {
			self::store( $transient, (bool) $scanners[ $transient ]() );
		}
	}

	/**
	 * Gibt es Beiträge mit einer der Textstellen? Durchsucht die Tabelle (Tabellenscan, daher nur über detect()).
	 *
	 * @param string[] $needles  Textstellen (SQL LIKE).
	 * @param string   $extra_sql Weitere Bedingung (ODER), nur aus festen Texten und %s-Platzhaltern.
	 * @param string[] $extra_args Werte für $extra_sql.
	 */
	public static function scan_posts( array $needles, string $extra_sql = '', array $extra_args = array() ): bool {
		global $wpdb;
		$found = false;
		if ( isset( $wpdb ) && $needles ) {
			$where = implode( ' OR ', array_fill( 0, count( $needles ), 'post_content LIKE %s' ) );
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter -- Existence check, cached in a transient right below. $where holds only placeholders (array_fill), $extra_sql only fixed text and placeholders.
			$found = (bool) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT 1 FROM %i WHERE post_status IN ('publish', 'future', 'draft', 'pending', 'private') AND post_type NOT IN ('revision', 'nav_menu_item', 'customize_changeset') AND (($where)" . ( '' !== $extra_sql ? ' OR ' . $extra_sql : '' ) . ') LIMIT 1',
					array_merge( array( $wpdb->posts ), array_map( static fn( string $n ): string => '%' . $wpdb->esc_like( $n ) . '%', $needles ), $extra_args )
				)
			);
			// phpcs:enable
		}
		return $found;
	}
}
