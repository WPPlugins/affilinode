<?php
/**
 * WP-CLI `wp affilinode tracking sync` (#80, siehe Cli.php und TrackingSync.php).
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral\Cli;

use AffiliateCentral\Cli;
use AffiliateCentral\TrackingSync;

defined( 'ABSPATH' ) || exit;

/**
 * Reports the tracking IDs used on this website to affilinode.
 */
final class TrackingCommand {

	/**
	 * Searches all posts, the AAWP and Affiliate Toolkit settings and the post field for tracking IDs and reports them
	 * to affilinode – like "Scan tracking IDs now" in the settings.
	 *
	 * ## OPTIONS
	 *
	 * [--send-only]
	 * : Do not search again, only send the tracking IDs that are waiting.
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp affilinode tracking sync
	 *     $ wp affilinode tracking sync --send-only
	 *
	 * @param string[]             $args  Positionsargumente.
	 * @param array<string, mixed> $assoc Optionen.
	 */
	public function sync( array $args, array $assoc ): void {
		if ( ! TrackingSync::enabled() ) {
			\WP_CLI::error( __( 'Tracking IDs are only reported with an API key and without demo mode.', 'affilinode' ) );
		}
		if ( empty( $assoc['send-only'] ) ) {
			$state = TrackingSync::start_scan();
			$scan  = (array) $state['scan'];
			$bar   = \WP_CLI\Utils\make_progress_bar( __( 'Searching posts', 'affilinode' ), max( 1, (int) $scan['total'] ) );
			$done  = (int) $scan['scanned'];
			$bar->tick( $done );
			for ( $round = 0; $round < Cli::MAX_ROUNDS && ! empty( $scan['running'] ); $round++ ) {
				$scan = (array) TrackingSync::scan_step()['scan'];
				$bar->tick( max( 0, (int) $scan['scanned'] - $done ) );
				$done = (int) $scan['scanned'];
			}
			$bar->finish();
		}
		// Senden: je Aufruf ein Bündel je Typ – weiter, solange etwas wartet und es vorangeht
		for ( $round = 0; $round < Cli::MAX_ROUNDS; $round++ ) {
			$before = TrackingSync::summary()['pending'];
			if ( 0 === $before ) {
				break;
			}
			TrackingSync::push();
			if ( TrackingSync::summary()['pending'] >= $before ) {
				break;
			}
		}
		$summary = TrackingSync::summary();
		$text    = TrackingSync::summary_text( $summary );
		if ( $summary['pending'] > 0 ) {
			\WP_CLI::warning( $text );
			return;
		}
		\WP_CLI::success( $text );
	}
}
