<?php
/**
 * Land des Besuchers: CDN-Header → MaxMind-Datenbank → Standard-Land. Die Geolocation steht immer über der Sprache
 * (Festlegung 11.10.2026, #123): die Sprache des Beitrags bestimmt nur das Standard-Land für die Seite selbst.
 *
 * Die IP wird nur lokal nachgeschlagen, nicht gespeichert, nicht geloggt und nie an die zentrale API übertragen.
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class Geo {

	public const DB_FILE     = 'GeoLite2-Country.mmdb';
	public const STATUS      = 'affilinode_geodb';
	public const UPDATE_HOOK = 'affilinode_geodb_update';

	/** Pfad zur Datenbank für Tests überschreibbar. */
	public static ?string $db_path = null;

	private static ?object $reader = null;

	public static function register_hooks(): void {
		add_action( self::UPDATE_HOOK, array( self::class, 'update' ) );
		add_action( 'init', array( self::class, 'schedule' ) );
		self::load_reader_library();
	}

	/**
	 * Erlaubte Länder der Site (immer inkl. Standard-Land). `$box`: Länder einer einzelnen Box (Attribut `countries`,
	 * #123) statt der Einstellung.
	 *
	 * @return string[]
	 */
	public static function allowed( string $default, string $box = '' ): array {
		$list = Settings::country_list( '' !== trim( $box ) ? $box : (string) Settings::get( 'geo_countries' ) );
		array_unshift( $list, $default );
		return array_values( array_unique( $list ) );
	}

	/** Ist irgendeine Geolocation-Quelle aktiv? */
	public static function enabled(): bool {
		return '' !== self::header_name() || ( Settings::get( 'geo_maxmind' ) && is_readable( self::db_path() ) );
	}

	/**
	 * Land des Besuchers.
	 *
	 * @param string   $default Standard-Land (Sprache/Site).
	 * @param string[] $allowed Erlaubte Länder.
	 * @return array{country: string, source: string} source: header|maxmind|default
	 */
	public static function visitor( string $default, array $allowed ): array {
		$country = '';
		$source  = 'default';

		$header = self::header_name();
		if ( '' !== $header ) {
			$key   = 'HTTP_' . strtoupper( str_replace( '-', '_', $header ) );
			$value = '';
			if ( isset( $_SERVER[ $key ] ) && is_string( $_SERVER[ $key ] ) ) {
				$value = strtoupper( substr( sanitize_text_field( wp_unslash( $_SERVER[ $key ] ) ), 0, 2 ) );
			}
			if ( preg_match( '/^[A-Z]{2}$/', $value ) && 'XX' !== $value && 'T1' !== $value ) {
				$country = $value;
				$source  = 'header';
			}
		}

		if ( '' === $country && Settings::get( 'geo_maxmind' ) ) {
			$ip = Ajax::client_ip();
			if ( '' !== $ip ) {
				$found = self::lookup( $ip );
				if ( null !== $found ) {
					$country = $found;
					$source  = 'maxmind';
				}
			}
		}

		if ( '' === $country || ! in_array( $country, $allowed, true ) ) {
			return array(
				'country' => $default,
				'source'  => '' === $country ? 'default' : $source,
			);
		}
		return array(
			'country' => $country,
			'source'  => $source,
		);
	}

	/** Header-Name gemäß Einstellung ('' = keiner). */
	public static function header_name(): string {
		$header = (string) Settings::get( 'geo_header' );
		if ( 'custom' === $header ) {
			$header = (string) Settings::get( 'geo_header_custom' );
		}
		return preg_match( '/^[A-Za-z0-9-]{2,64}$/', $header ) ? $header : '';
	}

	/** Ländercode einer IP aus der MaxMind-Datenbank. */
	public static function lookup( string $ip ): ?string {
		$reader = self::reader();
		if ( ! $reader ) {
			return null;
		}
		try {
			$record = $reader->get( $ip );
		} catch ( \Throwable $e ) {
			return null;
		}
		$code = strtoupper( (string) ( $record['country']['iso_code'] ?? $record['registered_country']['iso_code'] ?? '' ) );
		return preg_match( '/^[A-Z]{2}$/', $code ) ? $code : null;
	}

	private static function reader(): ?object {
		if ( null !== self::$reader ) {
			return self::$reader;
		}
		$path = self::db_path();
		if ( ! is_readable( $path ) || ! class_exists( '\MaxMind\Db\Reader' ) ) {
			return null;
		}
		try {
			self::$reader = new \MaxMind\Db\Reader( $path );
		} catch ( \Throwable $e ) {
			return null;
		}
		return self::$reader;
	}

	public static function reset(): void {
		self::$reader = null;
	}

	/**
	 * Gebündelte maxmind-db/reader-Bibliothek laden – nur wenn die PHP-Erweiterung maxminddb die Klasse nicht bereitstellt.
	 */
	public static function load_reader_library(): void {
		spl_autoload_register(
			static function ( string $class ): void {
				if ( str_starts_with( $class, 'MaxMind\\Db\\' ) ) {
					$file = dirname( FILE ) . '/vendor/maxmind-db/reader/src/' . str_replace( '\\', '/', $class ) . '.php';
					if ( is_readable( $file ) ) {
						require $file;
					}
				}
			}
		);
	}

	// ─── Datenbank-Speicherort & Aktualisierung ──────────────────────────────────

	/** wp-content/uploads/affilinode/ (in Multisite gemeinsam: Uploads der Hauptsite), siehe Storage. */
	public static function dir(): string {
		if ( null !== self::$db_path ) {
			return dirname( self::$db_path );
		}
		return Storage::dir( true );
	}

	/**
	 * Pfad der Datenbank. Eine bis 0.70 im alten Ordner (uploads/affiliate-central) geladene Datenbank wird weiter
	 * gelesen, bis die nächste Aktualisierung sie im neuen Ordner ablegt.
	 */
	public static function db_path(): string {
		if ( null !== self::$db_path ) {
			return self::$db_path;
		}
		$path = self::dir() . '/' . self::DB_FILE;
		if ( ! is_file( $path ) ) {
			$old = Storage::dir( true, Storage::LEGACY_FOLDER ) . '/' . self::DB_FILE;
			if ( is_file( $old ) ) {
				return $old;
			}
		}
		return $path;
	}

	/** Wöchentliche Aktualisierung einmal (Hauptsite) planen. */
	public static function schedule(): void {
		if ( is_multisite() && ! is_main_site() ) {
			return;
		}
		$configured = '' !== (string) Settings::network()['maxmind_account'] && '' !== (string) Settings::network()['maxmind_key'];
		$next       = wp_next_scheduled( self::UPDATE_HOOK );
		if ( $configured && ! $next ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'weekly', self::UPDATE_HOOK );
		} elseif ( ! $configured && $next ) {
			wp_clear_scheduled_hook( self::UPDATE_HOOK );
		}
	}

	/**
	 * @return array{updated: int, size: int, build: int, error: string}
	 */
	public static function status(): array {
		$status = get_site_option( self::STATUS, array() );
		return ( is_array( $status ) ? $status : array() ) + array(
			'updated' => 0,
			'size'    => 0,
			'build'   => 0,
			'error'   => '',
		);
	}

	/**
	 * GeoLite2-Country herunterladen (Basic-Auth), SHA256 prüfen, entpacken, validieren und atomar ersetzen.
	 *
	 * @return true|string true oder Fehlermeldung.
	 */
	public static function update() {
		$settings = Settings::network();
		$account  = trim( (string) $settings['maxmind_account'] );
		$key      = Settings::decrypt( (string) $settings['maxmind_key'] );
		if ( '' === $account || '' === $key ) {
			return self::fail( __( 'MaxMind account ID or license key is missing.', 'affilinode' ) );
		}
		if ( ! class_exists( '\PharData' ) ) {
			return self::fail( __( 'The PHP extension Phar is not available; the archive cannot be extracted.', 'affilinode' ) );
		}

		$dir = self::dir();
		if ( ! Storage::ensure( $dir ) ) {
			return self::fail( __( 'The storage location could not be created.', 'affilinode' ) );
		}

		$base = 'https://download.maxmind.com/geoip/databases/GeoLite2-Country/download?suffix=';
		$args = array(
			'timeout' => 60,
			'headers' => array( 'Authorization' => 'Basic ' . base64_encode( $account . ':' . $key ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		);

		$sha = wp_remote_get( $base . 'tar.gz.sha256', $args );
		if ( is_wp_error( $sha ) || 200 !== (int) wp_remote_retrieve_response_code( $sha ) ) {
			return self::fail( __( 'The checksum could not be downloaded (check the credentials).', 'affilinode' ) );
		}
		$expected = strtolower( (string) strtok( trim( (string) wp_remote_retrieve_body( $sha ) ), " \t" ) );

		$archive = $dir . '/download-' . wp_generate_password( 8, false ) . '.tar.gz';
		$file    = wp_remote_get( $base . 'tar.gz', $args + array( 'stream' => true, 'filename' => $archive ) );
		if ( is_wp_error( $file ) || 200 !== (int) wp_remote_retrieve_response_code( $file ) ) {
			wp_delete_file( $archive );
			return self::fail( __( 'Download failed.', 'affilinode' ) );
		}
		if ( ! preg_match( '/^[a-f0-9]{64}$/', $expected ) || ! hash_equals( $expected, (string) hash_file( 'sha256', $archive ) ) ) {
			wp_delete_file( $archive );
			return self::fail( __( 'SHA256 checksum does not match.', 'affilinode' ) );
		}

		$extract = $dir . '/extract-' . wp_generate_password( 8, false );
		$temp    = $dir . '/' . self::DB_FILE . '.tmp';
		try {
			$phar = new \PharData( $archive );
			$name = '';
			foreach ( new \RecursiveIteratorIterator( $phar ) as $entry ) {
				if ( str_ends_with( $entry->getFilename(), '.mmdb' ) ) {
					$name = substr( $entry->getPathname(), strlen( 'phar://' . $archive . '/' ) );
					break;
				}
			}
			if ( '' === $name ) {
				throw new \RuntimeException( 'mmdb not found' );
			}
			$phar->extractTo( $extract, $name, true );
			copy( $extract . '/' . $name, $temp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_copy -- Beide Pfade liegen im eigenen Upload-Ordner (Storage::dir()).

			$reader = new \MaxMind\Db\Reader( $temp );
			$meta   = $reader->metadata();
			$reader->close();
			if ( ! str_contains( (string) $meta->databaseType, 'Country' ) ) {
				throw new \RuntimeException( 'wrong database type' );
			}
			if ( ! rename( $temp, $dir . '/' . self::DB_FILE ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Beide Pfade liegen im eigenen Upload-Ordner (Storage::dir()); atomar ersetzen.
				throw new \RuntimeException( 'rename failed' );
			}
		} catch ( \Throwable $e ) {
			wp_delete_file( $temp );
			return self::fail( __( 'Invalid archive or damaged database.', 'affilinode' ) );
		} finally {
			wp_delete_file( $archive );
			self::rmdir( $extract );
		}

		// Eine Datenbank im alten Ordner (bis 0.70) ist jetzt überholt
		wp_delete_file( Storage::dir( true, Storage::LEGACY_FOLDER ) . '/' . self::DB_FILE );
		self::reset();
		update_site_option(
			self::STATUS,
			array(
				'updated' => time(),
				'size'    => (int) filesize( self::db_path() ),
				'build'   => (int) $meta->buildEpoch,
				'error'   => '',
			)
		);
		return true;
	}

	private static function fail( string $message ): string {
		update_site_option( self::STATUS, array( 'error' => $message ) + self::status() );
		return $message;
	}

	private static function rmdir( string $dir ): void {
		if ( ! is_dir( $dir ) ) {
			return;
		}
		$items = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $items as $item ) {
			$item->isDir() ? rmdir( $item->getPathname() ) : wp_delete_file( $item->getPathname() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Entpackter Ordner im eigenen Upload-Ordner (Storage::dir()).
		}
		rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Entpackter Ordner im eigenen Upload-Ordner (Storage::dir()).
	}
}
