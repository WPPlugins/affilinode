<?php
/**
 * WP-CLI `wp affilinode settings export|import` (#80, siehe Cli.php und SettingsTransfer.php).
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral\Cli;

use AffiliateCentral\Cli;
use AffiliateCentral\SettingsTransfer;
use AffiliateCentral\Storage;

defined( 'ABSPATH' ) || exit;

/**
 * Exports and imports the affilinode settings as JSON.
 */
final class SettingsCommand {

	/**
	 * Exports the affilinode settings as JSON (secret keys only with --with-secrets).
	 *
	 * ## OPTIONS
	 *
	 * [--file=<name>]
	 * : Write the JSON to this file name inside wp-content/uploads/affilinode/ (only the file name counts, the extension is .json). Without --file the JSON goes to the standard output.
	 *
	 * [--network]
	 * : Network settings (multisite) instead of the settings of the current site.
	 *
	 * [--with-secrets]
	 * : Include the secret keys (API key, webhook secret, MaxMind licence key) in plain text.
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp affilinode settings export --file=affilinode
	 *     $ wp affilinode settings export --network > network.json
	 *
	 * @param string[]             $args  Positionsargumente.
	 * @param array<string, mixed> $assoc Optionen.
	 */
	public function export( array $args, array $assoc ): void {
		$secrets = ! empty( $assoc['with-secrets'] );
		$data    = SettingsTransfer::export( Cli::context( $assoc ), $secrets );
		$json    = SettingsTransfer::encode( $data ) . "\n";
		if ( $args ) {
			\WP_CLI::error( __( 'Use --file=<name> to write into wp-content/uploads/affilinode/, or redirect the output (> file.json).', 'affilinode' ) );
		}
		$name = isset( $assoc['file'] ) ? (string) $assoc['file'] : '';
		if ( '' === $name ) {
			\WP_CLI::line( rtrim( $json ) );
			return;
		}
		$file = Storage::write_json( $name, $json );
		if ( false === $file ) {
			/* translators: %s: file name */
			\WP_CLI::error( sprintf( __( 'Could not write %s.', 'affilinode' ), $name ) );
		}
		if ( $data['secrets'] ) {
			\WP_CLI::warning( __( 'The file contains the secret keys in plain text. Keep it safe and never send it to anyone.', 'affilinode' ) );
		}
		/* translators: %s: file name */
		\WP_CLI::success( sprintf( __( 'Settings saved to %s.', 'affilinode' ), $file ) );
	}

	/**
	 * Imports affilinode settings from a JSON file. Shows every value that changes and asks before saving.
	 *
	 * Values go through the same checks as the settings form; values that are not in the file stay as they are.
	 *
	 * ## OPTIONS
	 *
	 * [--file=<name>]
	 * : Settings file inside wp-content/uploads/affilinode/ (file name only, extension .json). Without --file the JSON is read from the standard input.
	 *
	 * [--network]
	 * : Import into the network settings (multisite) instead of the current site.
	 *
	 * [--dry-run]
	 * : Only show the changes, save nothing.
	 *
	 * [--yes]
	 * : Save without asking.
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp affilinode settings import --file=affilinode --dry-run
	 *     $ wp affilinode settings import --yes --url=https://shop.example.org < affilinode.json
	 *
	 * @param string[]             $args  Positionsargumente.
	 * @param array<string, mixed> $assoc Optionen.
	 */
	public function import( array $args, array $assoc ): void {
		$context = Cli::context( $assoc );
		if ( $args ) {
			\WP_CLI::error( __( 'Use --file=<name> for a file in wp-content/uploads/affilinode/, or pipe the JSON into the command (< file.json).', 'affilinode' ) );
		}
		$name = isset( $assoc['file'] ) ? (string) $assoc['file'] : '';
		$json = '' === $name ? (string) file_get_contents( 'php://stdin' ) : Storage::read_json( $name ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Standardeingabe von WP-CLI.
		if ( null === $json ) {
			/* translators: %s: file name */
			\WP_CLI::error( sprintf( __( 'Could not read %s.', 'affilinode' ), $name ) );
		}
		$parsed = SettingsTransfer::parse( (string) $json );
		if ( ! $parsed['ok'] ) {
			\WP_CLI::error( $parsed['error'] );
		}
		// WP-CLI läuft ohne angemeldeten Nutzer und mit Zugriff auf den Server: alle Felder (auch eigenes CSS)
		$plan = SettingsTransfer::plan( $parsed['data'], $context, true );
		foreach ( $plan['notes'] as $note ) {
			\WP_CLI::warning( $note );
		}
		if ( ! $plan['changes'] ) {
			\WP_CLI::success( __( 'The file would change nothing – all values are already the same.', 'affilinode' ) );
			return;
		}
		Cli::items( 'table', $plan['changes'], array( 'label', 'old', 'new' ) );
		if ( ! empty( $assoc['dry-run'] ) ) {
			/* translators: %s: number of changed settings */
			\WP_CLI::log( sprintf( _n( 'Dry run: %s value would change, nothing saved.', 'Dry run: %s values would change, nothing saved.', count( $plan['changes'] ), 'affilinode' ), number_format_i18n( count( $plan['changes'] ) ) ) );
			return;
		}
		\WP_CLI::confirm( __( 'Apply these changes?', 'affilinode' ), $assoc );
		SettingsTransfer::apply( $plan, $context );
		\WP_CLI::success(
			sprintf(
				/* translators: %s: number of changed settings */
				_n( 'Settings imported: %s value changed.', 'Settings imported: %s values changed.', count( $plan['changes'] ), 'affilinode' ),
				number_format_i18n( count( $plan['changes'] ) )
			)
		);
	}
}
