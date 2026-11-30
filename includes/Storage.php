<?php
/**
 * Der einzige Ort, an dem das Plugin Dateien schreibt: wp-content/uploads/affilinode/ (über wp_upload_dir()).
 *
 * Das Verzeichnis wird angelegt (wp_mkdir_p) und gegen direkten Abruf geschützt (.htaccess und index.php); der Ordner
 * liegt nur dort, wo WordPress selbst Uploads erlaubt. Genutzt von der MaxMind-Datenbank (Geo) und von den Dateien der
 * WP-CLI-Befehle (Einstellungen exportieren/importieren). Nichts schreibt außerhalb davon.
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class Storage {

	/** Name des Unterordners in den Uploads. */
	public const FOLDER = 'affilinode';

	/** Bis 0.70 verwendeter Ordner der MaxMind-Datenbank (nur noch gelesen und beim Entfernen aufgeräumt). */
	public const LEGACY_FOLDER = 'affiliate-central';

	/**
	 * Pfad des Ordners (ohne ihn anzulegen).
	 *
	 * @param bool   $main_site In Multisite die Uploads der Hauptsite (gemeinsame Dateien) statt der aktuellen Site.
	 * @param string $folder   Name des Unterordners.
	 */
	public static function dir( bool $main_site = false, string $folder = self::FOLDER ): string {
		$switched = $main_site && is_multisite() && ! is_main_site();
		if ( $switched ) {
			switch_to_blog( get_main_site_id() );
		}
		$uploads = wp_upload_dir( null, false );
		if ( $switched ) {
			restore_current_blog();
		}
		return trailingslashit( (string) $uploads['basedir'] ) . $folder;
	}

	/**
	 * Ordner anlegen und schützen.
	 *
	 * @return bool Der Ordner existiert und ist beschreibbar.
	 */
	public static function ensure( string $dir ): bool {
		if ( ! wp_mkdir_p( $dir ) ) {
			return false;
		}
		self::protect( $dir );
		return is_dir( $dir ) && wp_is_writable( $dir );
	}

	/** Verzeichnis gegen direkten Abruf schützen. */
	public static function protect( string $dir ): void {
		if ( ! file_exists( $dir . '/.htaccess' ) ) {
			file_put_contents( $dir . '/.htaccess', "Require all denied\nDeny from all\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Schutzdatei im eigenen Upload-Ordner (wp_upload_dir()).
		}
		if ( ! file_exists( $dir . '/index.php' ) ) {
			file_put_contents( $dir . '/index.php', "<?php\n// Silence is golden.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Schutzdatei im eigenen Upload-Ordner (wp_upload_dir()).
		}
	}

	/**
	 * Dateiname innerhalb des Ordners: nur der Basisname, bereinigt (sanitize_file_name), Endung .json.
	 *
	 * @return string '' wenn nichts übrig bleibt.
	 */
	public static function json_name( string $name ): string {
		$base = sanitize_file_name( wp_basename( str_replace( '\\', '/', $name ) ) );
		$base = (string) preg_replace( '/\.json$/i', '', $base );
		$base = ltrim( $base, '.' );
		return '' !== $base ? $base . '.json' : '';
	}

	/**
	 * Datei in den Ordner schreiben (Ordner wird angelegt und geschützt).
	 *
	 * @param string $name     Dateiname (nur Basisname zählt, Endung .json).
	 * @param string $contents Inhalt.
	 * @return string|false Voller Pfad oder false.
	 */
	public static function write_json( string $name, string $contents ) {
		$file = self::json_name( $name );
		$dir  = self::dir();
		if ( '' === $file || ! self::ensure( $dir ) ) {
			return false;
		}
		$path = $dir . '/' . $file;
		return false === file_put_contents( $path, $contents ) ? false : $path; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Datei im eigenen Upload-Ordner (wp_upload_dir()), Name bereinigt.
	}

	/**
	 * Gelesener Inhalt einer Datei aus dem Ordner (nur Basisname, Endung .json).
	 *
	 * @return string|null null, wenn es die Datei nicht gibt.
	 */
	public static function read_json( string $name ): ?string {
		$file = self::json_name( $name );
		$path = self::dir() . '/' . $file;
		if ( '' === $file || ! is_readable( $path ) ) {
			return null;
		}
		return (string) file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Datei im eigenen Upload-Ordner.
	}
}
