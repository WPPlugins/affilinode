<?php
/**
 * Plugin Name:       affilinode
 * Plugin URI:        https://affilinode.com/wordpress/
 * Description:       Product boxes, price comparisons, comparison tables and buttons with live data from the affilinode API (Amazon, Awin and more). Multisite-ready, cached and fail-safe.
 * Version:           0.74.2
 * Requires at least: 6.5
 * Requires PHP:      8.1
 * Author:            affilinode
 * Author URI:        https://affilinode.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       affilinode
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

/*
 * Until version 0.28 the plugin lived in the folder "affiliate-central". If that old copy is still active, it has
 * already defined this namespace – running both would break the site. Ask the admin to deactivate the old one;
 * all settings are kept (same option names).
 */
if ( \defined( __NAMESPACE__ . '\\VERSION' ) ) {
	add_action(
		'admin_notices',
		static function (): void {
			echo '<div class="notice is-dismissible notice-error"><p>' . esc_html__( 'affilinode: please deactivate and delete the old “affiliate-central” plugin – your settings are kept.', 'affilinode' ) . '</p></div>';
		}
	);
	return;
}

const VERSION = '0.74.2';
const FILE    = __FILE__;

spl_autoload_register(
	static function ( string $class ): void {
		if ( ! str_starts_with( $class, __NAMESPACE__ . '\\' ) ) {
			return;
		}
		$file = __DIR__ . '/includes/' . str_replace( '\\', '/', substr( $class, strlen( __NAMESPACE__ ) + 1 ) ) . '.php';
		if ( is_readable( $file ) ) {
			require $file;
		}
	}
);

// PHP-Funktionen für Themes: affilinode_field(), affilinode_link()
require __DIR__ . '/includes/functions.php';

register_activation_hook(
	__FILE__,
	static function (): void {
		// Produktseiten: Adressen einmal aufbauen, damit /produkt/… sofort funktioniert.
		ProductPost::register();
		flush_rewrite_rules( false );
		// Tabelle des Preisalarms anlegen (sie entsteht sonst erst beim ersten Alarm).
		PriceAlerts::install();
	}
);
register_deactivation_hook(
	__FILE__,
	static function (): void {
		flush_rewrite_rules( false );
		// Keine geplanten Aufgaben zurücklassen
		// (wp_unschedule_hook() auch mit Argumenten: die Aktualisierungen der Produkte und der Inhaltsabgleich haben welche)
		$hooks = array_merge( Cli::cron_hooks(), array( Repository::REFRESH_HOOK, PageCache::PURGE_HOOK, PageCache::CHECK_HOOK, PageCache::BACKFILL_HOOK, Legacy::HOOK, Compat::REFRESH_HOOK, Policy::REFRESH_HOOK ) );
		foreach ( $hooks as $hook ) {
			wp_unschedule_hook( $hook );
		}
	}
);

Plugin::instance()->boot();
