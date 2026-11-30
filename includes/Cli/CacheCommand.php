<?php
/**
 * WP-CLI `wp affilinode cache …` (#80, siehe Cli.php).
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral\Cli;

use AffiliateCentral\Cli;
use AffiliateCentral\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Manages the affilinode cache.
 */
final class CacheCommand {

	/**
	 * Clears the affilinode cache – data is loaded again on the next request (like "Clear cache" in the settings).
	 *
	 * ## OPTIONS
	 *
	 * [--network]
	 * : Clear the cache of all sites of the network (multisite).
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp affilinode cache flush
	 *     $ wp affilinode cache flush --network
	 *
	 * @param string[]             $args  Positionsargumente.
	 * @param array<string, mixed> $assoc Optionen.
	 */
	public function flush( array $args, array $assoc ): void {
		if ( 'network' === Cli::context( $assoc ) ) {
			update_site_option( Settings::CACHE_GEN, (int) get_site_option( Settings::CACHE_GEN, 0 ) + 1 );
		} else {
			update_option( Settings::CACHE_GEN, (int) get_option( Settings::CACHE_GEN, 0 ) + 1, true );
		}
		\WP_CLI::success( __( 'Cache cleared. Data is loaded again on the next request.', 'affilinode' ) );
	}
}
