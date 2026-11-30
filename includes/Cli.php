<?php
/**
 * WP-CLI (#80): `wp affilinode …` für Betrieb und Umzüge ohne Browser.
 *
 *   wp affilinode status                     Version, Verbindung, Einstellungen, geplante Aufgaben, Abgleiche
 *   wp affilinode sync [product-pages|content] Produktseiten abgleichen, Beiträge an affilinode senden
 *   wp affilinode migrate <quelle>           Umzug von ATKP, AAWP, AffiliateTheme, Lasso, AmaLinks, ASA, SiteStripe
 *   wp affilinode cache flush                Cache leeren (Cli/CacheCommand.php)
 *   wp affilinode settings export|import     Einstellungen als JSON (Cli/SettingsCommand.php, SettingsTransfer.php)
 *   wp affilinode tracking sync              Tracking-IDs finden und melden (Cli/TrackingCommand.php)
 *   wp affilinode legacy status|rewrite|undo Alte Shortcodes [ac_…] und Blöcke umschreiben (Cli/LegacyCommand.php, #147)
 *
 * Wird nur geladen, wenn WP_CLI definiert ist (Plugin::boot()). Die Befehle nutzen dieselben Funktionen wie die
 * Knöpfe im Admin – nichts davon gibt es nur hier. Die Hilfe (Docblocks) liest WP-CLI selbst; sie ist englisch wie
 * die Befehle von WordPress.
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

/**
 * Manages affilinode: status, cache, sync, migrations, settings and tracking IDs.
 *
 * ## EXAMPLES
 *
 *     # Version, connection and scheduled tasks
 *     $ wp affilinode status
 *
 *     # Clear the cache
 *     $ wp affilinode cache flush
 *
 *     # Move from AAWP in batches
 *     $ wp affilinode migrate aawp
 *
 *     # Copy the settings to another website
 *     $ wp affilinode settings export affilinode.json
 *     $ wp affilinode settings import affilinode.json --url=https://other.example
 */
final class Cli {

	/** Höchstzahl Durchläufe einer Schleife (Schutz vor Endlosschleifen bei einem hängenden Zustand). */
	public const MAX_ROUNDS = 10000;

	/** Für den Selbsttest: Ersatz für MigrationPage (Methoden analyse, step, reset, progress). */
	public static ?object $migrator = null;

	/** Befehle anmelden – nur unter WP-CLI. */
	public static function register(): void {
		if ( ! ( defined( 'WP_CLI' ) && WP_CLI ) || ! class_exists( '\WP_CLI' ) ) {
			return;
		}
		\WP_CLI::add_command( 'affilinode', self::class );
		\WP_CLI::add_command( 'affilinode cache', Cli\CacheCommand::class );
		\WP_CLI::add_command( 'affilinode settings', Cli\SettingsCommand::class );
		\WP_CLI::add_command( 'affilinode tracking', Cli\TrackingCommand::class );
		\WP_CLI::add_command( 'affilinode legacy', Cli\LegacyCommand::class );
	}

	// ─── status ──────────────────────────────────────────────────────────────────

	/**
	 * Shows version, connection, settings, scheduled tasks and the state of the syncs.
	 *
	 * ## OPTIONS
	 *
	 * [--offline]
	 * : Do not call the affilinode API (no connection test).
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
	 *     $ wp affilinode status
	 *     $ wp affilinode status --format=json --offline
	 *
	 * @param string[]             $args  Positionsargumente.
	 * @param array<string, mixed> $assoc Optionen.
	 */
	public function status( array $args, array $assoc ): void {
		self::items( (string) ( $assoc['format'] ?? 'table' ), self::status_rows( empty( $assoc['offline'] ) ), array( 'key', 'value' ) );
	}

	/**
	 * Zeilen des Status (Bezeichnung, Wert).
	 *
	 * @param bool $online Verbindung über GET /v1/me prüfen.
	 * @return array<int, array{key: string, value: string}>
	 */
	public static function status_rows( bool $online ): array {
		$settings = Settings::all();
		$yes      = __( 'yes', 'affilinode' );
		$no       = __( 'no', 'affilinode' );
		/* translators: %d: ID of the site in the network */
		$blog = sprintf( __( 'yes (site %d)', 'affilinode' ), (int) get_current_blog_id() );
		/* translators: %s: number of minutes */
		$ttl  = sprintf( __( '%s min', 'affilinode' ), number_format_i18n( (int) $settings['cache_ttl'] ) );
		$rows = array(
			__( 'Plugin version', 'affilinode' )   => VERSION,
			'WordPress'                            => function_exists( 'get_bloginfo' ) ? (string) get_bloginfo( 'version' ) : '',
			'PHP'                                  => PHP_VERSION,
			'Multisite'                            => is_multisite() ? $blog : $no,
			__( 'API key', 'affilinode' )          => self::key_status( $settings ),
			__( 'Demo mode', 'affilinode' )        => $settings['demo_mode'] ? $yes : $no,
			__( 'Connection', 'affilinode' )       => self::connection( $settings, $online ),
			__( 'Render mode', 'affilinode' )      => (string) $settings['render_mode'],
			__( 'Cache duration', 'affilinode' )   => $ttl,
			__( 'Cache generation', 'affilinode' ) => Settings::cache_generation( $settings ),
			'WP-Cron'                              => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ? __( 'switched off (DISABLE_WP_CRON) – a system cron job must call wp-cron.php', 'affilinode' ) : __( 'active', 'affilinode' ),
		);
		foreach ( self::cron_hooks() as $hook ) {
			$rows[ 'cron: ' . $hook ] = self::next_run( $hook );
		}
		$refresh = self::count_events( Repository::REFRESH_HOOK );
		/* translators: %s: number of waiting background refreshes */
		$rows[ 'cron: ' . Repository::REFRESH_HOOK ] = sprintf( _n( '%s waiting', '%s waiting', $refresh, 'affilinode' ), number_format_i18n( $refresh ) );

		$pages = ProductPagesSync::state();
		$rows[ __( 'Product pages', 'affilinode' ) ] = ! ProductPost::enabled()
			? __( 'inactive', 'affilinode' )
			: trim( ( ProductPagesSync::auto() ? __( 'for every product', 'affilinode' ) . ', ' : '' ) . self::last_run( (int) $pages['last_run'], (string) $pages['last_error'] ) . ( (int) $pages['last_run'] > 0 ? ' – ' . ProductPagesSync::run_summary( (array) $pages['last'] ) : '' ) );
		$content = ContentSync::state();
		$waiting = count( ContentSync::pending() );
		$rows[ __( 'Related to this article', 'affilinode' ) ] = ! ContentSync::enabled()
			? __( 'inactive', 'affilinode' )
			/* translators: %s: number of posts waiting to be sent */
			: sprintf( _n( '%s post waiting', '%s posts waiting', $waiting, 'affilinode' ), number_format_i18n( $waiting ) ) . ', ' . self::last_run( (int) $content['last_run'], (string) $content['last_error'] );
		$rows[ __( 'Tracking IDs', 'affilinode' ) ] = TrackingSync::enabled() ? TrackingSync::summary_text( TrackingSync::summary() ) : __( 'inactive', 'affilinode' );

		$out = array();
		foreach ( $rows as $key => $value ) {
			$out[] = array(
				'key'   => (string) $key,
				'value' => (string) $value,
			);
		}
		return $out;
	}

	/**
	 * Zeile „API-Schlüssel“: gesetzt, nicht gesetzt oder nicht mehr lesbar (#149) – nie der Schlüssel selbst.
	 *
	 * @param array<string, mixed> $settings Einstellungen.
	 */
	private static function key_status( array $settings ): string {
		if ( Settings::api_key_unreadable( $settings ) ) {
			return __( 'cannot be decrypted – enter it again', 'affilinode' );
		}
		return '' !== Settings::api_key( $settings ) ? __( 'key set', 'affilinode' ) : __( 'not set', 'affilinode' );
	}

	/**
	 * Verbindung wie „Verbindung testen“ (Admin::run_test()).
	 *
	 * @param array<string, mixed> $settings Einstellungen.
	 */
	private static function connection( array $settings, bool $online ): string {
		if ( ! empty( $settings['demo_mode'] ) ) {
			return __( 'demo mode – sample data, the API is not called', 'affilinode' );
		}
		if ( Settings::api_key_unreadable( $settings ) ) {
			return Admin::unreadable_key_message();
		}
		if ( '' === Settings::api_key( $settings ) ) {
			return __( 'no API key', 'affilinode' );
		}
		if ( ! $online ) {
			return __( 'not checked (--offline)', 'affilinode' );
		}
		$response = ( new Client( Settings::api_key( $settings ), 10 ) )->me();
		if ( ! $response['ok'] ) {
			/* translators: %s: error message */
			return sprintf( __( 'Connection failed: %s', 'affilinode' ), (string) $response['error'] );
		}
		$principal = (array) ( $response['data']['principal'] ?? array() );
		/* translators: 1: account, 2: name of the site or API client */
		return sprintf( __( 'OK – account %1$s, %2$s', 'affilinode' ), (string) ( $response['data']['tenant']['name'] ?? '?' ), (string) ( $principal['name'] ?? '?' ) );
	}

	/**
	 * Geplante Aufgaben des Plugins (ohne die Hintergrund-Aktualisierungen mit Argumenten).
	 *
	 * @return string[]
	 */
	public static function cron_hooks(): array {
		return array( PostCheck::CRON_HOOK, PostCheck::DIGEST_HOOK, PriceAlerts::HOOK, Geo::UPDATE_HOOK, ProductPagesSync::CRON_HOOK, ProductPagesSync::CONTINUE_HOOK, Autolink::CRON_HOOK, ContentSync::CRON_HOOK, ContentSync::BACKFILL_HOOK, TrackingSync::CRON_HOOK, TrackingSync::SCAN_HOOK );
	}

	private static function next_run( string $hook ): string {
		$next = wp_next_scheduled( $hook );
		if ( ! $next ) {
			return __( 'not scheduled', 'affilinode' );
		}
		$when = wp_date( 'Y-m-d H:i:s', (int) $next );
		return (int) $next < time() - 600 ? $when . ' (' . __( 'overdue', 'affilinode' ) . ')' : $when;
	}

	/** Anzahl geplanter Ereignisse eines Hooks (auch mit Argumenten). */
	private static function count_events( string $hook ): int {
		$crons = function_exists( '_get_cron_array' ) ? _get_cron_array() : array();
		$count = 0;
		foreach ( is_array( $crons ) ? $crons : array() as $events ) {
			$count += is_array( $events[ $hook ] ?? null ) ? count( $events[ $hook ] ) : 0;
		}
		return $count;
	}

	private static function last_run( int $time, string $error ): string {
		if ( $time <= 0 ) {
			return __( 'not run yet', 'affilinode' );
		}
		/* translators: %s: date and time */
		$text = sprintf( __( 'last run %s', 'affilinode' ), wp_date( 'Y-m-d H:i', $time ) );
		/* translators: %s: error message */
		return '' !== $error ? $text . ' – ' . sprintf( __( 'Last error: %s', 'affilinode' ), $error ) : $text;
	}

	// ─── sync ────────────────────────────────────────────────────────────────────

	/**
	 * Runs the product page sync and sends the posts for "Related to this article" – like the buttons in the settings.
	 *
	 * Without <what>, everything that is switched on in the settings runs.
	 *
	 * ## OPTIONS
	 *
	 * [<what>...]
	 * : product-pages and/or content.
	 *
	 * [--queue]
	 * : content: only send the posts changed since the last transfer instead of all posts.
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp affilinode sync
	 *     $ wp affilinode sync product-pages
	 *     $ wp affilinode sync content --queue
	 *
	 * @param string[]             $args  Positionsargumente.
	 * @param array<string, mixed> $assoc Optionen.
	 */
	public function sync( array $args, array $assoc ): void {
		$known = array( 'product-pages', 'content' );
		$what  = $args ? array_values( array_unique( $args ) ) : array_values( array_filter( array( ProductPost::enabled() ? 'product-pages' : '', ContentSync::enabled() ? 'content' : '' ) ) );
		foreach ( $what as $part ) {
			if ( ! in_array( $part, $known, true ) ) {
				/* translators: 1: given value, 2: allowed values */
				\WP_CLI::error( sprintf( __( 'Unknown value “%1$s”. Allowed: %2$s', 'affilinode' ), $part, implode( ', ', $known ) ) );
			}
		}
		if ( ! $what ) {
			\WP_CLI::warning( __( 'Nothing to sync: product pages and “Send posts to affilinode” are switched off in the settings.', 'affilinode' ) );
			return;
		}
		if ( in_array( 'product-pages', $what, true ) ) {
			self::sync_product_pages();
		}
		if ( in_array( 'content', $what, true ) ) {
			self::sync_content( ! empty( $assoc['queue'] ) );
		}
	}

	/** Produktseiten: Läufe bis der Feed durch ist (wie Cron + Folgeläufe). */
	private static function sync_product_pages(): void {
		if ( ! ProductPost::enabled() ) {
			\WP_CLI::warning( __( 'Product pages are switched off (Settings → Product pages).', 'affilinode' ) );
			return;
		}
		\WP_CLI::log( __( 'Product pages: syncing with the product catalogue …', 'affilinode' ) );
		$total = array(
			'created' => 0,
			'skipped' => 0,
			'drafted' => 0,
		);
		for ( $round = 0; $round < self::MAX_ROUNDS; $round++ ) {
			$state = ProductPagesSync::run();
			if ( ! empty( $state['locked'] ) ) {
				\WP_CLI::warning( __( 'A product page sync is already running. Try again in a few minutes.', 'affilinode' ) );
				return;
			}
			if ( '' !== (string) $state['last_error'] ) {
				/* translators: %s: error message */
				\WP_CLI::warning( sprintf( __( 'Last error: %s', 'affilinode' ), (string) $state['last_error'] ) );
				break;
			}
			foreach ( $total as $key => $value ) {
				$total[ $key ] = $value + (int) ( $state['last'][ $key ] ?? 0 );
			}
			\WP_CLI::log( '  ' . ProductPagesSync::run_summary( (array) $state['last'] ) );
			if ( ! empty( $state['complete'] ) ) {
				break;
			}
		}
		\WP_CLI::success( __( 'Product pages:', 'affilinode' ) . ' ' . ProductPagesSync::run_summary( $total ) );
	}

	/** Beiträge senden: alle (wie „Alle Beiträge jetzt übermitteln“) oder nur die Warteschlange. */
	private static function sync_content( bool $queue_only ): void {
		if ( ! ContentSync::enabled() ) {
			\WP_CLI::warning( __( 'Sending posts to affilinode is switched off (Settings → Related to this article).', 'affilinode' ) );
			return;
		}
		if ( $queue_only ) {
			for ( $round = 0; $round < self::MAX_ROUNDS && ContentSync::pending(); $round++ ) {
				$before = count( ContentSync::pending() );
				ContentSync::push();
				$state = ContentSync::state();
				if ( '' !== (string) $state['last_error'] || count( ContentSync::pending() ) >= $before ) {
					/* translators: %s: error message */
					\WP_CLI::warning( sprintf( __( 'Last error: %s', 'affilinode' ), '' !== (string) $state['last_error'] ? (string) $state['last_error'] : '–' ) );
					return;
				}
			}
			/* translators: %s: number of posts */
			\WP_CLI::success( sprintf( __( 'Posts sent; %s still waiting.', 'affilinode' ), number_format_i18n( count( ContentSync::pending() ) ) ) );
			return;
		}
		$state = ContentSync::start_backfill();
		$run   = (array) $state['backfill'];
		$bar   = \WP_CLI\Utils\make_progress_bar( __( 'Sending posts', 'affilinode' ), max( 1, (int) $run['total'] ) );
		$sent  = (int) $run['sent'];
		$bar->tick( $sent );
		for ( $round = 0; $round < self::MAX_ROUNDS && ! empty( $run['running'] ); $round++ ) {
			if ( '' !== (string) $state['last_error'] ) {
				break;
			}
			$state = ContentSync::backfill_step();
			$run   = (array) $state['backfill'];
			$bar->tick( max( 0, (int) $run['sent'] - $sent ) );
			$sent = (int) $run['sent'];
		}
		$bar->finish();
		if ( ! empty( $run['running'] ) ) {
			/* translators: %s: error message */
			\WP_CLI::warning( sprintf( __( 'Stopped: %s – the transfer continues automatically in ten minutes, or run the command again.', 'affilinode' ), (string) $state['last_error'] ) );
			return;
		}
		/* translators: %s: number of posts */
		\WP_CLI::success( sprintf( _n( '%s post sent to affilinode.', '%s posts sent to affilinode.', $sent, 'affilinode' ), number_format_i18n( $sent ) ) );
	}

	// ─── migrate ─────────────────────────────────────────────────────────────────

	/**
	 * Moves products from another affiliate plugin to affilinode in batches, with progress – like affilinode → Move.
	 *
	 * Interrupted runs (e.g. daily quota used up) resume where they stopped when you run the command again.
	 *
	 * ## OPTIONS
	 *
	 * <source>
	 * : Plugin or links to move from.
	 * ---
	 * options:
	 *   - atkp
	 *   - aawp
	 *   - affiliatetheme
	 *   - lasso
	 *   - amalinks
	 *   - asa
	 *   - sitestripe
	 * ---
	 *
	 * [--blog=<id>]
	 * : Site of a multisite network (default: the current site, see --url).
	 *
	 * [--analyse]
	 * : Only show what would be moved; nothing is sent.
	 *
	 * [--restart]
	 * : Start again from the beginning instead of resuming.
	 *
	 * [--batches=<number>]
	 * : Stop after this many batches (default: until everything is moved).
	 *
	 * ## EXAMPLES
	 *
	 *     $ wp affilinode migrate atkp
	 *     $ wp affilinode migrate aawp --analyse
	 *     $ wp affilinode migrate sitestripe --batches=10
	 *
	 * @param string[]             $args  Positionsargumente.
	 * @param array<string, mixed> $assoc Optionen.
	 */
	public function migrate( array $args, array $assoc ): void {
		$source = sanitize_key( (string) ( $args[0] ?? '' ) );
		if ( ! in_array( $source, MigrationPage::SOURCES, true ) ) {
			/* translators: 1: given value, 2: allowed values */
			\WP_CLI::error( sprintf( __( 'Unknown value “%1$s”. Allowed: %2$s', 'affilinode' ), $source, implode( ', ', MigrationPage::SOURCES ) ) );
		}
		$blog = isset( $assoc['blog'] ) ? absint( $assoc['blog'] ) : (int) get_current_blog_id();
		$m    = self::migrator();
		if ( ! in_array( $blog, $m->blogs(), true ) ) {
			\WP_CLI::error( __( 'Unknown subsite.', 'affilinode' ) );
		}

		if ( ! empty( $assoc['analyse'] ) ) {
			$rows = array();
			foreach ( self::flatten( (array) $m->analyse( $blog, $source ) ) as $key => $value ) {
				$rows[] = array(
					'key'   => $key,
					'value' => $value,
				);
			}
			self::items( 'table', $rows, array( 'key', 'value' ) );
			return;
		}

		// Analysieren geht immer, übertragen nur mit Umzug im Tarif (wie die Umzugsseite)
		if ( ! Policy::plan_allows( 'migration' ) ) {
			\WP_CLI::error( Policy::plan_message( 'migration' ) );
		}
		if ( ! empty( $assoc['restart'] ) ) {
			$m->reset( $blog, $source );
			\WP_CLI::log( __( 'Starting again from the beginning.', 'affilinode' ) );
		}
		$limit   = isset( $assoc['batches'] ) ? max( 1, (int) $assoc['batches'] ) : self::MAX_ROUNDS;
		$batches = 0;
		$result  = array();
		foreach ( 'atkp' === $source ? array( 'products', 'lists' ) : array( 'products' ) as $phase ) {
			$state = (array) ( $m->progress( $blog, $source )[ $phase ] ?? array() );
			if ( ! empty( $state['done'] ) ) {
				continue;
			}
			$bar  = null;
			$sent = (int) ( $state['sent'] ?? 0 );
			do {
				if ( $batches >= $limit ) {
					if ( $bar ) {
						$bar->finish();
					}
					/* translators: %s: number of batches */
					\WP_CLI::log( sprintf( __( 'Stopped after %s batches – run the command again to continue.', 'affilinode' ), number_format_i18n( $batches ) ) );
					self::migration_summary( $result );
					return;
				}
				$result = (array) $m->step( $blog, $source, $phase );
				++$batches;
				if ( empty( $result['ok'] ) ) {
					if ( $bar ) {
						$bar->finish();
					}
					self::migration_summary( $result );
					/* translators: %s: error message */
					\WP_CLI::error( sprintf( __( 'The transfer stopped: %s Run the command again to continue.', 'affilinode' ), (string) ( $result['message'] ?? '' ) ) );
				}
				$now = (array) ( $result['progress'][ $phase ] ?? array() );
				if ( null === $bar ) {
					$label = 'lists' === $phase ? __( 'Lists', 'affilinode' ) : __( 'Products', 'affilinode' );
					$bar   = \WP_CLI\Utils\make_progress_bar( $label, max( 1, (int) ( $now['total'] ?? 0 ) ) );
					$bar->tick( min( $sent, (int) ( $now['total'] ?? 0 ) ) );
				}
				$bar->tick( max( 0, (int) ( $now['sent'] ?? 0 ) - $sent ) );
				$sent = (int) ( $now['sent'] ?? 0 );
			} while ( empty( $result['done'] ) );
			$bar->finish();
		}
		self::migration_summary( $result );
		\WP_CLI::success( __( 'Move finished. Open choices are listed in the product import under “Open choices”.', 'affilinode' ) );
	}

	/**
	 * Zusammenfassung eines Umzugs (zugeordnet, offen, nicht gefunden, Konflikt, Anfragen).
	 *
	 * @param array<string, mixed> $result Letztes Ergebnis.
	 */
	private static function migration_summary( array $result ): void {
		$progress = (array) ( $result['progress'] ?? array() );
		$summary  = (array) ( $progress['summary'] ?? array() );
		if ( ! $summary && ! isset( $progress['requests'] ) ) {
			return;
		}
		$rows = array();
		foreach ( array( 'mapped', 'pending', 'unmapped', 'conflict' ) as $status ) {
			$rows[] = array(
				'key'   => $status,
				'value' => (string) (int) ( $summary[ $status ] ?? 0 ),
			);
		}
		$rows[] = array(
			'key'   => 'requests',
			'value' => (string) (int) ( $progress['requests'] ?? 0 ),
		);
		self::items( 'table', $rows, array( 'key', 'value' ) );
	}

	/** Umzug: MigrationPage oder der Ersatz des Selbsttests. */
	private static function migrator(): object {
		return self::$migrator ?? new class() {
			/** @return int[] */
			public function blogs(): array {
				return MigrationPage::blog_ids();
			}
			public function analyse( int $blog, string $source ): array {
				return MigrationPage::analyse_source( $blog, $source );
			}
			public function step( int $blog, string $source, string $phase ): array {
				return MigrationPage::transfer_step( $blog, $source, $phase );
			}
			public function reset( int $blog, string $source ): void {
				MigrationPage::reset_source( $blog, $source );
			}
			public function progress( int $blog, string $source ): array {
				return MigrationPage::source_progress( $blog, $source );
			}
		};
	}

	// ─── Hilfsfunktionen ─────────────────────────────────────────────────────────

	/**
	 * Verschachtelte Analyse als „a.b“ => Wert (Listen als Anzahl).
	 *
	 * @param array<string, mixed> $data Daten.
	 * @return array<string, string>
	 */
	public static function flatten( array $data, string $prefix = '' ): array {
		$out = array();
		foreach ( $data as $key => $value ) {
			$name = '' === $prefix ? (string) $key : $prefix . '.' . $key;
			if ( is_array( $value ) && array_is_list( $value ) ) {
				$out[ $name ] = (string) count( $value );
			} elseif ( is_array( $value ) ) {
				$out += self::flatten( $value, $name );
			} elseif ( is_bool( $value ) ) {
				$out[ $name ] = $value ? 'true' : 'false';
			} else {
				$out[ $name ] = (string) $value;
			}
		}
		return $out;
	}

	/**
	 * Tabelle bzw. JSON/YAML/CSV ausgeben.
	 *
	 * @param array<int, array<string, string>> $items  Zeilen.
	 * @param string[]                          $fields Spalten.
	 */
	public static function items( string $format, array $items, array $fields ): void {
		\WP_CLI\Utils\format_items( $format, $items, $fields );
	}

	/** Kontext aus --network (nur im Multisite). */
	public static function context( array $assoc ): string {
		if ( empty( $assoc['network'] ) ) {
			return 'site';
		}
		if ( ! is_multisite() ) {
			\WP_CLI::error( __( 'This is not a multisite network – leave out --network.', 'affilinode' ) );
		}
		return 'network';
	}
}
