<?php
/**
 * WP-CLI `wp affilinode legacy status|rewrite|undo` (#147, siehe Legacy.php): alte Shortcodes `[ac_…]` und Blöcke
 * `affiliate-central/…` aus der Zeit bis 0.29 umschreiben – wie „affilinode → Alte Shortcodes“ im Admin.
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral\Cli;

use AffiliateCentral\Cli;
use AffiliateCentral\Legacy;

defined( 'ABSPATH' ) || exit;

/**
 * Rewrites the old [ac_…] shortcodes and affiliate-central/… blocks (up to version 0.29) to the current names.
 */
final class LegacyCommand {

	/**
	 * Shows what still uses the old names: posts, widgets and hooks with callbacks, and how many posts were rewritten.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - yaml
	 *   - csv
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp affilinode legacy status
	 *
	 * @param string[]             $args  Positionsargumente.
	 * @param array<string, mixed> $assoc Optionen.
	 */
	public function status( array $args, array $assoc ): void {
		$usage = Legacy::usage( true );
		$log   = Legacy::entries();
		$rows  = array(
			__( 'Posts with old names', 'affilinode' )   => (string) $usage['posts'],
			__( 'Widgets with old names', 'affilinode' ) => (string) $usage['widgets'],
			__( 'Old hook names in use', 'affilinode' )  => $usage['hooks'] ? implode( ', ', $usage['hooks'] ) : '0',
			__( 'Rewritten posts', 'affilinode' )        => (string) Legacy::count_posts( 'undo' ),
			__( 'Last run', 'affilinode' )               => $log ? gmdate( 'Y-m-d H:i:s', (int) $log[0]['at'] ) : '–',
			__( 'Removed with version', 'affilinode' )   => Legacy::REMOVAL,
		);
		$out   = array();
		foreach ( $rows as $key => $value ) {
			$out[] = array(
				'key'   => (string) $key,
				'value' => $value,
			);
		}
		\WP_CLI\Utils\format_items( (string) ( $assoc['format'] ?? 'table' ), $out, array( 'key', 'value' ) );
	}

	/**
	 * Rewrites [ac_…] shortcodes to [affilinode_…] and affiliate-central/… blocks to affilinode/… in posts, pages,
	 * reusable blocks, theme templates and widgets. Attributes stay unchanged; a revision is saved before each post is
	 * changed. Can be undone with `wp affilinode legacy undo`.
	 *
	 * ## OPTIONS
	 *
	 * [--dry-run]
	 * : Only list what would be rewritten.
	 *
	 * [--yes]
	 * : Do not ask for confirmation.
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp affilinode legacy rewrite --dry-run
	 *     $ wp affilinode legacy rewrite --yes
	 *
	 * @param string[]             $args  Positionsargumente.
	 * @param array<string, mixed> $assoc Optionen.
	 */
	public function rewrite( array $args, array $assoc ): void {
		if ( ! empty( $assoc['dry-run'] ) ) {
			$rows = array_map(
				static fn( array $row ): array => array(
					'id'         => $row['id'],
					'title'      => $row['title'],
					'type'       => $row['type'],
					'shortcodes' => $row['shortcodes'],
					'blocks'     => $row['blocks'],
				),
				Legacy::list_posts( 'rewrite', PHP_INT_MAX )
			);
			\WP_CLI\Utils\format_items( 'table', $rows, array( 'id', 'title', 'type', 'shortcodes', 'blocks' ) );
			/* translators: 1: number of posts, 2: number of widget places */
			\WP_CLI::log( sprintf( __( 'Would rewrite %1$s posts and %2$s places in widgets.', 'affilinode' ), number_format_i18n( count( $rows ) ), number_format_i18n( Legacy::rewrite_widgets( true ) ) ) );
			return;
		}
		\WP_CLI::confirm( __( 'Rewrite all old shortcodes and blocks now? A revision is saved before each post is changed.', 'affilinode' ), $assoc );
		$state = $this->run( 'rewrite', __( 'Rewriting posts', 'affilinode' ) );
		/* translators: 1: number of posts, 2: number of places, 3: number of widget places */
		$text = sprintf( __( 'Rewritten: %1$s posts with %2$s places, %3$s places in widgets.', 'affilinode' ), number_format_i18n( $state['changed'] ), number_format_i18n( $state['places'] ), number_format_i18n( $state['widgets'] ) );
		$this->report( $state, $text );
	}

	/**
	 * Undoes the rewrite: restores the posts (from the revision saved before) and widgets that were not edited since.
	 *
	 * ## OPTIONS
	 *
	 * [<post-id>...]
	 * : Only these posts. Without IDs, all rewritten posts and widgets.
	 *
	 * [--yes]
	 * : Do not ask for confirmation.
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp affilinode legacy undo --yes
	 *     $ wp affilinode legacy undo 12 34
	 *
	 * @param string[]             $args  Positionsargumente.
	 * @param array<string, mixed> $assoc Optionen.
	 */
	public function undo( array $args, array $assoc ): void {
		$ids = array_values( array_filter( array_map( 'absint', $args ) ) );
		if ( $ids ) {
			$restored = array();
			foreach ( $ids as $id ) {
				$result = Legacy::undo_post( $id );
				if ( $result['ok'] ) {
					$restored[] = $id;
				} else {
					\WP_CLI::warning( '#' . $id . ': ' . (string) ( $result['message'] ?? '' ) );
				}
			}
			if ( $restored ) {
				Legacy::log(
					array(
						'at'      => time(),
						'mode'    => 'undo',
						'user'    => 0,
						'posts'   => count( $restored ),
						'places'  => 0,
						'widgets' => 0,
						'failed'  => count( $ids ) - count( $restored ),
						'ids'     => $restored,
					)
				);
				delete_transient( Legacy::USAGE );
			}
			/* translators: %s: number of posts */
			\WP_CLI::success( sprintf( __( 'Restored: %s posts.', 'affilinode' ), number_format_i18n( count( $restored ) ) ) );
			return;
		}
		\WP_CLI::confirm( __( 'Restore all rewritten posts and widgets that were not edited since?', 'affilinode' ), $assoc );
		$state = $this->run( 'undo', __( 'Restoring posts', 'affilinode' ) );
		/* translators: 1: number of posts, 2: number of widget places */
		$text = sprintf( __( 'Restored: %1$s posts, %2$s places in widgets.', 'affilinode' ), number_format_i18n( $state['changed'] ), number_format_i18n( $state['widgets'] ) );
		$this->report( $state, $text );
	}

	/**
	 * Durchlauf beginnen bzw. fortsetzen und Schub für Schub bis zum Ende ausführen.
	 *
	 * @return array<string, mixed> Stand am Ende.
	 */
	private function run( string $mode, string $label ): array {
		$state = Legacy::state();
		if ( $state['running'] && $state['mode'] !== $mode ) {
			\WP_CLI::error( __( 'Another run is still in progress. Please wait until it has finished.', 'affilinode' ) );
		}
		$state = Legacy::start( $mode );
		$bar   = \WP_CLI\Utils\make_progress_bar( $label, max( 1, (int) $state['total'] ) );
		$done  = (int) $state['processed'];
		$bar->tick( $done );
		for ( $round = 0; $round < Cli::MAX_ROUNDS && $state['running']; $round++ ) {
			$state = Legacy::step();
			if ( ! empty( $state['locked'] ) ) {
				sleep( 1 ); // Ein Schub per WP-Cron läuft gerade
			}
			$bar->tick( max( 0, (int) $state['processed'] - $done ) );
			$done = (int) $state['processed'];
		}
		$bar->finish();
		return Legacy::state();
	}

	/**
	 * Ergebnis ausgeben: Fehlschläge als Warnung, sonst Erfolg.
	 *
	 * @param array<string, mixed> $state Stand.
	 */
	private function report( array $state, string $text ): void {
		foreach ( (array) $state['errors'] as $error ) {
			\WP_CLI::warning( '#' . (int) $error['id'] . ': ' . (string) $error['message'] );
		}
		if ( (int) $state['failed'] > 0 ) {
			\WP_CLI::warning( $text );
			return;
		}
		\WP_CLI::success( $text );
	}
}
