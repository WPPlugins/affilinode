<?php
/**
 * Aufräumen beim Löschen des Plugins: Optionen, Netzwerkoptionen, Transients, geplante Events, eigene Tabellen
 * und die MaxMind-Datenbank. Produktseiten (Beiträge) bleiben erhalten.
 *
 * Seit 0.30 tragen alle Namen das Präfix `affilinode_`. Bis 0.29 hießen sie `affiliate_central_…`, die Tabellen
 * `ac_…` und die Transients `acp_…`. Beide Varianten werden entfernt – falls eine Site die Umstellung nie
 * durchlaufen hat (z. B. eine Unterseite ohne Aufruf seit dem Update).
 *
 * @package AffiliateCentral
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

/**
 * Optionen je Site ohne Präfix (wird mit affilinode_ und affiliate_central_ kombiniert).
 *
 * @return string[]
 */
function affilinode_uninstall_options(): array {
	$options = array( 'settings', 'cache_gen', 'alerts_db', 'compare_pairs_db', 'deal_feed_rules', 'ab_db', 'ab_test', 'box_stats_db', 'post_check', 'product_watch', 'link_guard', 'link_guard_log', 'disclosure_check', 'calculators', 'policies_last', 'plan_features_last', 'geodb', 'db_version', 'flush_rewrite', 'product_pages_sync', 'product_pages_removed', 'content_queue', 'content_state', 'tracking_sync', 'autolink', 'autolink_terms', 'autolink_version', 'go_db', 'short_links', 'templates', 'hub_rules', 'page_cache', 'refresh_pending_since', 'legacy_rewrite', 'legacy_log', 'legacy_widgets', 'banner_stats', 'alert_stats', 'stale_shops', 'vs_rules', 'detected_last', 'rate_keys', 'legacy_css' );
	foreach ( array( 'atkp', 'aawp', 'affiliatetheme', 'lasso', 'amalinks', 'asa', 'sitestripe' ) as $affilinode_source ) {
		$options[] = $affilinode_source . '_migration';
		$options[] = $affilinode_source . '_migration_seen';
	}
	return $options;
}

/**
 * Daten einer einzelnen Site entfernen.
 */
function affilinode_uninstall_site(): void {
	global $wpdb;

	foreach ( array( 'affilinode_', 'affiliate_central_' ) as $affilinode_prefix ) {
		foreach ( affilinode_uninstall_options() as $affilinode_option ) {
			delete_option( $affilinode_prefix . $affilinode_option );
		}
		foreach ( array( 'refresh', 'geodb_update', 'price_alert_check', 'post_check', 'weekly_digest', 'product_pages_sync', 'product_pages_continue', 'content_push', 'content_backfill', 'tracking_push', 'tracking_scan', 'autolink_terms', 'page_cache_purge', 'page_cache_check', 'page_cache_backfill', 'legacy_step', 'detect_refresh', 'policy_refresh' ) as $affilinode_hook ) {
			wp_unschedule_hook( $affilinode_prefix . $affilinode_hook );
		}
		foreach ( array( 'atkp_detected', 'aawp_detected', 'affiliatetheme_detected', 'lasso_detected', 'amalinks_detected', 'asa_detected', 'policies', 'plan_features', 'disclosure_site', 'product_pages_lock', 'content_lock', 'tracking_lock' ) as $affilinode_transient ) {
			delete_transient( $affilinode_prefix . $affilinode_transient );
		}
	}

	// Vermerke des Umschreibens beim Umzug (#77): ohne Plugin gibt es kein „Rückgängig“ mehr; die Revisionen bleiben.
	delete_post_meta_by_key( '_affilinode_rewrite' );
	delete_post_meta_by_key( '_affilinode_rewrite_backup' );
	// … ebenso beim Umschreiben der alten Shortcodes und Blöcke (#147)
	delete_post_meta_by_key( '_affilinode_legacy' );
	delete_post_meta_by_key( '_affilinode_legacy_backup' );
	// Fundstellen-Index der Seiten-Caches (#134): welche Produkte, Listen, Tabellen in welchem Beitrag stehen
	delete_post_meta_by_key( '_affilinode_ref' );

	// Eigene Tabellen: Preisalarme samt Leser-Adressen (sie gehören dieser Site und sonst niemandem), Tagessummen
	// des A/B-Tests und der Klickstatistik je Box-Art und Beitrag, Vergleichspaare, eigene Weiterleitungen (/go/…)
	// samt Klicksummen – unter neuem und altem Namen.
	foreach ( array( 'price_alerts', 'ab_stats', 'box_stats', 'post_stats', 'compare_pairs', 'go_links', 'go_clicks' ) as $affilinode_table ) {
		foreach ( array( 'affilinode_', 'ac_' ) as $affilinode_prefix ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange -- Uninstall removes the plugin's own tables.
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . $affilinode_prefix . $affilinode_table ) );
		}
	}

	// Transients (Produktdaten, Locks, Backoff, Testergebnisse) mit Präfix affilinode_ bzw. bis 0.29 acp_.
	foreach ( array( 'affilinode_', 'acp_' ) as $affilinode_prefix ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Uninstall; WordPress has no API to delete transients by prefix.
		$wpdb->query(
			$wpdb->prepare(
				'DELETE FROM %i WHERE option_name LIKE %s OR option_name LIKE %s',
				$wpdb->options,
				$wpdb->esc_like( '_transient_' . $affilinode_prefix ) . '%',
				$wpdb->esc_like( '_transient_timeout_' . $affilinode_prefix ) . '%'
			)
		);
	}
}

if ( is_multisite() ) {
	foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $affilinode_site_id ) {
		switch_to_blog( (int) $affilinode_site_id );
		affilinode_uninstall_site();
		restore_current_blog();
	}

	foreach ( array( 'affilinode_', 'affiliate_central_' ) as $affilinode_prefix ) {
		foreach ( array( 'settings', 'cache_gen', 'geodb', 'db_version', 'atkp_migration', 'atkp_migration_seen', 'aawp_migration', 'aawp_migration_seen', 'affiliatetheme_migration', 'affiliatetheme_migration_seen', 'lasso_migration', 'lasso_migration_seen', 'amalinks_migration', 'amalinks_migration_seen', 'asa_migration', 'asa_migration_seen', 'sitestripe_migration', 'sitestripe_migration_seen' ) as $affilinode_option ) {
			delete_site_option( $affilinode_prefix . $affilinode_option );
		}
	}

	global $wpdb;
	foreach ( array( 'affilinode_', 'acp_' ) as $affilinode_prefix ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Uninstall; WordPress has no API to delete site transients by prefix.
		$wpdb->query(
			$wpdb->prepare(
				'DELETE FROM %i WHERE meta_key LIKE %s OR meta_key LIKE %s',
				$wpdb->sitemeta,
				$wpdb->esc_like( '_site_transient_' . $affilinode_prefix ) . '%',
				$wpdb->esc_like( '_site_transient_timeout_' . $affilinode_prefix ) . '%'
			)
		);
	}
} else {
	affilinode_uninstall_site();
}

// MaxMind-Datenbank im Upload-Verzeichnis (Hauptsite) entfernen.
if ( is_multisite() ) {
	switch_to_blog( get_main_site_id() );
}
$affilinode_base = trailingslashit( wp_upload_dir( null, false )['basedir'] );
if ( is_multisite() ) {
	restore_current_blog();
}
// Ordner des Plugins (affilinode; bis 0.70 hieß er affiliate-central) samt Schutzdateien und Exportdateien entfernen.
foreach ( array( 'affilinode', 'affiliate-central' ) as $affilinode_folder ) {
	$affilinode_dir = $affilinode_base . $affilinode_folder;
	if ( ! is_dir( $affilinode_dir ) ) {
		continue;
	}
	foreach ( (array) glob( $affilinode_dir . '/{,.}*', GLOB_BRACE ) as $affilinode_file ) {
		if ( is_file( $affilinode_file ) ) {
			wp_delete_file( $affilinode_file );
		}
	}
	@rmdir( $affilinode_dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Uninstall: eigener, leerer Upload-Ordner.
}

if ( function_exists( 'wp_cache_supports' ) && wp_cache_supports( 'flush_group' ) ) {
	wp_cache_flush_group( 'affilinode' );
	wp_cache_flush_group( 'affiliate_central' );
}
