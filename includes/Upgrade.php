<?php
/**
 * Einmalige Umstellung der Namen beim Update auf 0.30 (eindeutiges Präfix `affilinode_`).
 *
 * Bis 0.29 hießen Optionen, Cron-Hooks, Tabellen, Beitragstyp und Meta-Feld `affiliate_central_…`, `ac_…` bzw.
 * `_acp_…`. Beim ersten Aufruf nach dem Update werden die Daten übernommen:
 *
 * - Optionen (Site) und Netzwerk-Optionen: Wert unter dem neuen Namen anlegen, alten löschen.
 * - Eigene Tabellen: `RENAME TABLE`, nur wenn die alte existiert und die neue noch nicht.
 * - Produktseiten: `post_type` `ac_product` → `affilinode_product`, Meta `_acp_product` → `_affilinode_product`,
 *   Menüeinträge auf das Archiv der Produktseiten.
 * - Cron: wiederkehrende Events mit gleichem Zeitpunkt und Intervall unter dem neuen Namen planen, alte entfernen.
 * - Transients (nur Cache) entstehen unter dem neuen Präfix neu; alte laufen ab bzw. räumt uninstall.php ab.
 *
 * Stand 2 (#149): Ein im Klartext gespeicherter API-Schlüssel (Site- und Netzwerk-Einstellungen) wird verschlüsselt
 * wie die übrigen Geheimnisse. Bis dahin liest Settings::api_key() auch den Klartext.
 *
 * Versioniert über die Option `affilinode_db_version` (Site) bzw. die Netzwerk-Option gleichen Namens. Ein zweiter
 * Durchlauf ändert nichts. In Multisite wird jede Site beim ersten Aufruf (oder beim ersten switch_to_blog())
 * umgestellt.
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class Upgrade {

	/**
	 * Stand: 1 = Präfix affilinode_ (seit 0.30.0), 2 = API-Schlüssel verschlüsselt (#149), 3 = Optionen jedes Seitenaufrufs
	 * im Autoload, 4 = freies CSS (Einstellungen, Vorlagen) nicht mehr ausgeben, nur zum Kopieren aufbewahren (LegacyCss).
	 */
	public const DB_VERSION = 4;

	/**
	 * Kleine Optionen, die fast jeder Seitenaufruf liest: Einstellungen, Generation des Caches, Stand der Tabellen und
	 * Regeln. Bis 0.66 stand ein Teil davon ohne Autoload in der Tabelle (je eine eigene Abfrage je Seitenaufruf).
	 */
	public const HOT_OPTIONS = array(
		'affilinode_settings',
		'affilinode_cache_gen',
		'affilinode_alerts_db',
		'affilinode_ab_db',
		'affilinode_ab_test',
		'affilinode_box_stats_db',
		'affilinode_compare_pairs_db',
		'affilinode_go_db',
		'affilinode_deal_feed_rules',
		'affilinode_autolink',
	);

	public const OPTION = 'affilinode_db_version';

	/** Option: nach der Umstellung des Beitragstyps einmal die Permalinks neu aufbauen. */
	public const FLUSH_OPTION = 'affilinode_flush_rewrite';

	/** Site-Optionen: alt => neu. */
	public const OPTIONS = array(
		'affiliate_central_settings'                     => 'affilinode_settings',
		'affiliate_central_cache_gen'                    => 'affilinode_cache_gen',
		'affiliate_central_alerts_db'                    => 'affilinode_alerts_db',
		'affiliate_central_ab_db'                        => 'affilinode_ab_db',
		'affiliate_central_ab_test'                      => 'affilinode_ab_test',
		'affiliate_central_box_stats_db'                 => 'affilinode_box_stats_db',
		'affiliate_central_compare_pairs_db'             => 'affilinode_compare_pairs_db',
		'affiliate_central_deal_feed_rules'              => 'affilinode_deal_feed_rules',
		'affiliate_central_post_check'                   => 'affilinode_post_check',
		'affiliate_central_product_watch'                => 'affilinode_product_watch',
		'affiliate_central_calculators'                  => 'affilinode_calculators',
		'affiliate_central_policies_last'                => 'affilinode_policies_last',
		// Ohne Multisite liegen diese als normale Optionen vor (get_site_option() liest dann get_option()).
		'affiliate_central_geodb'                        => 'affilinode_geodb',
		'affiliate_central_atkp_migration'               => 'affilinode_atkp_migration',
		'affiliate_central_atkp_migration_seen'          => 'affilinode_atkp_migration_seen',
		'affiliate_central_aawp_migration'               => 'affilinode_aawp_migration',
		'affiliate_central_aawp_migration_seen'          => 'affilinode_aawp_migration_seen',
		'affiliate_central_affiliatetheme_migration'     => 'affilinode_affiliatetheme_migration',
		'affiliate_central_affiliatetheme_migration_seen' => 'affilinode_affiliatetheme_migration_seen',
	);

	/** Optionen, die bei jedem Seitenaufruf gebraucht werden (autoload). */
	private const AUTOLOAD = array( 'affilinode_settings' );

	/** Netzwerk-Optionen (Multisite): alt => neu. */
	public const SITE_OPTIONS = array(
		'affiliate_central_settings'                     => 'affilinode_settings',
		'affiliate_central_cache_gen'                    => 'affilinode_cache_gen',
		'affiliate_central_geodb'                        => 'affilinode_geodb',
		'affiliate_central_atkp_migration'               => 'affilinode_atkp_migration',
		'affiliate_central_atkp_migration_seen'          => 'affilinode_atkp_migration_seen',
		'affiliate_central_aawp_migration'               => 'affilinode_aawp_migration',
		'affiliate_central_aawp_migration_seen'          => 'affilinode_aawp_migration_seen',
		'affiliate_central_affiliatetheme_migration'     => 'affilinode_affiliatetheme_migration',
		'affiliate_central_affiliatetheme_migration_seen' => 'affilinode_affiliatetheme_migration_seen',
	);

	/** Eigene Tabellen ohne `$wpdb->prefix`: alt => neu. */
	public const TABLES = array(
		'ac_price_alerts'  => 'affilinode_price_alerts',
		'ac_ab_stats'      => 'affilinode_ab_stats',
		'ac_box_stats'     => 'affilinode_box_stats',
		'ac_post_stats'    => 'affilinode_post_stats',
		'ac_compare_pairs' => 'affilinode_compare_pairs',
	);

	/** Wiederkehrende Cron-Hooks: alt => neu. */
	public const CRON = array(
		'affiliate_central_post_check'        => 'affilinode_post_check',
		'affiliate_central_weekly_digest'     => 'affilinode_weekly_digest',
		'affiliate_central_price_alert_check' => 'affilinode_price_alert_check',
		'affiliate_central_geodb_update'      => 'affilinode_geodb_update',
	);

	/** Einmalige Cron-Events (Hintergrund-Aktualisierung): werden nur entfernt, sie entstehen bei Bedarf neu. */
	public const CRON_SINGLE = array( 'affiliate_central_refresh' );

	public const OLD_POST_TYPE = 'ac_product';
	public const OLD_META      = '_acp_product';

	private static bool $running = false;

	public static function register_hooks(): void {
		self::maybe_run();
		// Stand 2 braucht wp_salt() (pluggable.php) – das gibt es erst nach dem Laden der Plugins.
		add_action( 'plugins_loaded', array( self::class, 'maybe_run' ), 1 );
		if ( function_exists( 'is_multisite' ) && is_multisite() ) {
			// Andere Sites des Netzwerks werden umgestellt, sobald Code des Plugins in ihnen liest.
			add_action( 'switch_blog', array( self::class, 'maybe_run_site' ) );
		}
		add_action( 'init', array( self::class, 'flush_rewrite' ), 99 );
	}

	/** Netzwerk (falls Multisite) und aktuelle Site umstellen, wenn nötig. */
	public static function maybe_run(): void {
		if ( is_multisite() && (int) get_site_option( self::OPTION, 0 ) < self::DB_VERSION ) {
			self::run_network();
		}
		self::maybe_run_site();
	}

	/** Aktuelle Site umstellen, wenn nötig (auch als Callback für switch_blog). */
	public static function maybe_run_site(): void {
		if ( self::$running || (int) get_option( self::OPTION, 0 ) >= self::DB_VERSION ) {
			return;
		}
		self::$running = true;
		try {
			self::run_site();
		} finally {
			self::$running = false;
		}
	}

	/** Netzwerk-Optionen übernehmen. */
	public static function run_network(): void {
		if ( (int) get_site_option( self::OPTION, 0 ) < 1 ) {
			foreach ( self::SITE_OPTIONS as $old => $new ) {
				$value = get_site_option( $old, null );
				if ( null === $value ) {
					continue;
				}
				if ( null === get_site_option( $new, null ) ) {
					add_site_option( $new, $value );
				}
				delete_site_option( $old );
			}
			update_site_option( self::OPTION, 1 );
		}
		// Stand 4: freies CSS der Netzwerk-Einstellungen zum Kopieren aufbewahren, nicht mehr ausgeben
		LegacyCss::stash_network();
		// Stand 2: API-Schlüssel der Netzwerk-Einstellungen verschlüsseln (#149)
		if ( ! function_exists( 'wp_salt' ) ) {
			return;
		}
		$settings = Settings::encrypt_api_key( get_site_option( Settings::OPTION, null ) );
		if ( null !== $settings ) {
			update_site_option( Settings::OPTION, $settings );
			Settings::flush();
		}
		update_site_option( self::OPTION, self::DB_VERSION );
	}

	/** Daten der aktuellen Site übernehmen. */
	public static function run_site(): void {
		if ( (int) get_option( self::OPTION, 0 ) < 1 ) {
			if ( ! self::rename_site() ) {
				// Beim nächsten Aufruf erneut versuchen; alles in rename_site() ist wiederholbar.
				return;
			}
			update_option( self::OPTION, 1 );
		}

		// Stand 3: bereits vorhandene Optionen von jedem Seitenaufruf in den Autoload nehmen (WordPress 6.4+)
		if ( function_exists( 'wp_set_option_autoload_values' ) ) {
			wp_set_option_autoload_values( array_fill_keys( self::HOT_OPTIONS, true ) );
		}

		// Stand 4: freies CSS (Einstellungen, Vorlagen) zum Kopieren aufbewahren, nicht mehr ausgeben
		LegacyCss::stash_site();

		// Stand 2: API-Schlüssel der Site verschlüsseln (#149) – nach der Umbenennung der Option oben.
		if ( ! function_exists( 'wp_salt' ) ) {
			return;
		}
		$settings = Settings::encrypt_api_key( get_option( Settings::OPTION, null ) );
		if ( null !== $settings ) {
			update_option( Settings::OPTION, $settings );
			Settings::flush();
		}
		update_option( self::OPTION, self::DB_VERSION );
	}

	/**
	 * Stand 1: Namen der aktuellen Site umstellen (0.30).
	 *
	 * @return bool Fertig – false, solange eine alte Tabelle noch steht.
	 */
	private static function rename_site(): bool {
		global $wpdb;

		// Tabellen zuerst: Die Schema-Optionen (…_db) unten beschreiben die umbenannten Tabellen.
		$pending = false;
		foreach ( self::TABLES as $old => $new ) {
			$old = $wpdb->prefix . $old;
			$new = $wpdb->prefix . $new;
			// Gibt es die neue Tabelle schon (0.30 frisch aktiviert, alte Reste), bleibt alles, wie es ist.
			if ( ! self::table_exists( $old ) || self::table_exists( $new ) ) {
				continue;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange -- One-time rename of the plugin's own tables (0.30 prefix change).
			$wpdb->query( $wpdb->prepare( 'RENAME TABLE %i TO %i', $old, $new ) );
			if ( self::table_exists( $old ) && ! self::table_exists( $new ) ) {
				// Nicht jede Datenbank-Schicht kennt RENAME TABLE – ALTER TABLE kennen mehr.
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange -- One-time rename of the plugin's own tables (0.30 prefix change).
				$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i RENAME TO %i', $old, $new ) );
			}
			if ( self::table_exists( $old ) ) {
				// Manche Schichten melden Erfolg, benennen aber nicht um (SQLite-Integration): neue Tabelle über die
				// eigene Installationsroutine anlegen, Zeilen kopieren, alte erst nach vollständiger Kopie löschen.
				self::copy_table( $old, $new );
			}
			// Steht die alte Tabelle noch, NICHT als erledigt markieren – sonst fände der Code die Daten nie wieder.
			$pending = $pending || self::table_exists( $old );
		}

		foreach ( self::OPTIONS as $old => $new ) {
			$value = get_option( $old, null );
			if ( null === $value ) {
				continue;
			}
			if ( null === get_option( $new, null ) ) {
				add_option( $new, $value, '', in_array( $new, self::AUTOLOAD, true ) );
			}
			delete_option( $old );
		}

		// Produktseiten: Beitragstyp, Meta-Feld und Menüeinträge auf das Archiv.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time rename of the plugin's post type; caches are flushed below.
		$posts = (int) $wpdb->update( $wpdb->posts, array( 'post_type' => ProductPost::TYPE ), array( 'post_type' => self::OLD_POST_TYPE ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.SlowDBQuery.slow_query_meta_key -- One-time rename of the plugin's meta key; caches are flushed below.
		$meta = (int) $wpdb->update( $wpdb->postmeta, array( 'meta_key' => ProductPost::META ), array( 'meta_key' => self::OLD_META ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.SlowDBQuery.slow_query_meta_key,WordPress.DB.SlowDBQuery.slow_query_meta_value -- One-time update of menu items pointing to the product page archive.
		$menu = (int) $wpdb->update( $wpdb->postmeta, array( 'meta_value' => ProductPost::TYPE ), array( 'meta_key' => '_menu_item_object', 'meta_value' => self::OLD_POST_TYPE ) );
		if ( $posts + $meta + $menu > 0 ) {
			if ( function_exists( 'wp_cache_supports' ) && wp_cache_supports( 'flush_group' ) ) {
				wp_cache_flush_group( 'posts' );
				wp_cache_flush_group( 'post_meta' );
			} else {
				wp_cache_flush();
			}
		}
		if ( $posts > 0 ) {
			update_option( self::FLUSH_OPTION, 1, false );
		}

		// Cron: wiederkehrende Events mit Zeitpunkt und Intervall übernehmen.
		foreach ( self::CRON as $old => $new ) {
			$event = function_exists( 'wp_get_scheduled_event' ) ? wp_get_scheduled_event( $old ) : false;
			if ( $event && ! empty( $event->schedule ) && ! wp_next_scheduled( $new ) ) {
				wp_schedule_event( (int) $event->timestamp, (string) $event->schedule, $new );
			}
			wp_unschedule_hook( $old );
		}
		foreach ( self::CRON_SINGLE as $old ) {
			wp_unschedule_hook( $old );
		}

		return ! $pending;
	}

	/** Nach der Umstellung des Beitragstyps die Adressen /produkt/… neu aufbauen (nach ProductPost::register()). */
	public static function flush_rewrite(): void {
		if ( ! get_option( self::FLUSH_OPTION ) ) {
			return;
		}
		delete_option( self::FLUSH_OPTION );
		flush_rewrite_rules( false );
	}

	/** Neue Tabelle anlegen (Installationsroutine des Moduls), Zeilen übernehmen, alte Tabelle löschen. */
	private static function copy_table( string $old, string $new ): void {
		global $wpdb;
		$installers = array(
			'affilinode_price_alerts'  => array( PriceAlerts::class, 'install' ),
			'affilinode_ab_stats'      => array( AbTest::class, 'install' ),
			'affilinode_box_stats'     => array( BoxStats::class, 'install' ),
			'affilinode_post_stats'    => array( BoxStats::class, 'install' ),
			'affilinode_compare_pairs' => array( TopicIdeas::class, 'install' ),
		);
		$key = substr( $new, strlen( $wpdb->prefix ) );
		if ( ! isset( $installers[ $key ] ) || ! is_callable( $installers[ $key ] ) ) {
			return;
		}
		call_user_func( $installers[ $key ] );
		if ( ! self::table_exists( $new ) ) {
			return;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time check during the upgrade.
		if ( (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $new ) ) > 0 ) {
			// Die neue Tabelle hat schon Zeilen (abgebrochener Lauf o. Ä.): nicht doppelt kopieren, alte stehen lassen.
			return;
		}
		// Nur gemeinsame Spalten kopieren – die Reihenfolge darf zwischen den Versionen abweichen.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange -- One-time copy of the plugin's own tables (0.30 prefix change).
		$columns = array_values( array_intersect( (array) $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $old ) ), (array) $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $new ) ) ) );
		if ( ! $columns ) {
			return;
		}
		$list   = implode( ', ', array_fill( 0, count( $columns ), '%i' ) );
		$copied = $wpdb->query( $wpdb->prepare( "INSERT INTO %i ({$list}) SELECT {$list} FROM %i", ...array_merge( array( $new ), $columns, $columns, array( $old ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $list holds only %i placeholders.
		$before = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $old ) );
		$after  = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $new ) );
		if ( false !== $copied && $after >= $before ) {
			$wpdb->query( $wpdb->prepare( 'DROP TABLE %i', $old ) );
		}
		// phpcs:enable
	}

	private static function table_exists( string $table ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time existence check during the upgrade.
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	}
}
