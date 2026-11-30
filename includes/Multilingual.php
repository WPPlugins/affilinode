<?php
/**
 * Mehrsprachige Sites (#126): Sprache der Seite und Übersetzungen aus Polylang, WPML oder TranslatePress.
 *
 * Die Sprache der Seite bestimmt nur die Texte (Box-Texte, Datenblatt-Bezeichnungen, Produkttexte, Oberfläche der
 * Boxen) – welches Land gilt (Shops, Preise, Tracking-IDs), bestimmt die Geolocation (Geo.php, #123). Ohne eines der
 * Plugins gilt die Sprache der Website (get_locale(), in Multisite je Site).
 *
 * - Polylang und WPML übersetzen je Beitrag: Jeder Beitrag hat eine Sprache, Übersetzungen sind miteinander
 *   verknüpft. Das nutzen auch die Produktseiten (ProductPagesSync) und die Kategorie-Hubs (CategoryHubs).
 * - TranslatePress übersetzt denselben Beitrag je Adresse (/en/…): Es gibt nur die Sprache der Anfrage.
 *
 * Alle Aufrufe gehen über die öffentlichen Funktionen bzw. Filter der Plugins; fehlt eines, bleibt es bei der
 * Sprache der Website.
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class Multilingual {

	public static function register_hooks(): void {
		// Polylang: Produktseiten sind übersetzbar; Kennung, Produktart und zentrale ID gehen in Übersetzungen mit.
		add_filter( 'pll_get_post_types', array( self::class, 'polylang_post_types' ), 10, 2 );
		add_filter( 'pll_copy_post_metas', array( self::class, 'polylang_metas' ) );
		// WPML liest dasselbe aus wpml-config.xml.
	}

	/** Aktives Mehrsprachen-Plugin: polylang, wpml, translatepress oder ''. */
	public static function provider(): string {
		if ( function_exists( 'pll_current_language' ) ) {
			return 'polylang';
		}
		if ( defined( 'ICL_SITEPRESS_VERSION' ) ) {
			return 'wpml';
		}
		if ( class_exists( 'TRP_Translate_Press', false ) ) {
			return 'translatepress';
		}
		return '';
	}

	/** Übersetzt das Plugin je Beitrag (Polylang, WPML)? Nur dann gibt es Übersetzungen von Produktseiten und Hubs. */
	public static function per_post(): bool {
		return in_array( self::provider(), array( 'polylang', 'wpml' ), true );
	}

	/** WordPress-Locale eines Beitrags ('' = unbekannt bzw. ohne Sprache). */
	public static function post_locale( int $post_id ): string {
		if ( $post_id < 1 ) {
			return '';
		}
		switch ( self::provider() ) {
			case 'polylang':
				return function_exists( 'pll_get_post_language' ) ? (string) pll_get_post_language( $post_id, 'locale' ) : '';
			case 'wpml':
				$details = apply_filters( 'wpml_post_language_details', null, $post_id );
				return is_array( $details ) ? (string) ( $details['locale'] ?? '' ) : '';
		}
		return '';
	}

	/** WordPress-Locale der Anfrage ('' = unbekannt, z. B. „alle Sprachen“ im Backend). */
	public static function current_locale(): string {
		switch ( self::provider() ) {
			case 'polylang':
				return (string) pll_current_language( 'locale' );
			case 'wpml':
				$code = (string) apply_filters( 'wpml_current_language', null );
				return '' !== $code && 'all' !== $code ? self::locale_of( $code ) : '';
			case 'translatepress':
				global $TRP_LANGUAGE; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase -- Global of TranslatePress.
				return is_string( $TRP_LANGUAGE ?? null ) ? $TRP_LANGUAGE : ''; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
		}
		return '';
	}

	/**
	 * Sprachen des Plugins ([] = keines aktiv).
	 *
	 * @return array<int, array{locale: string, slug: string, name: string}>
	 */
	public static function languages(): array {
		$out = array();
		switch ( self::provider() ) {
			case 'polylang':
				if ( ! function_exists( 'pll_languages_list' ) ) {
					break;
				}
				$locales = (array) pll_languages_list( array( 'fields' => 'locale' ) );
				$slugs   = (array) pll_languages_list( array( 'fields' => 'slug' ) );
				$names   = (array) pll_languages_list( array( 'fields' => 'name' ) );
				foreach ( $locales as $i => $locale ) {
					$out[] = array(
						'locale' => (string) $locale,
						'slug'   => (string) ( $slugs[ $i ] ?? substr( (string) $locale, 0, 2 ) ),
						'name'   => (string) ( $names[ $i ] ?? $locale ),
					);
				}
				break;
			case 'wpml':
				foreach ( (array) apply_filters( 'wpml_active_languages', null, array( 'skip_missing' => 0 ) ) as $code => $language ) {
					$language = (array) $language;
					$code     = (string) ( $language['code'] ?? $code );
					$out[]    = array(
						'locale' => (string) ( $language['default_locale'] ?? $code ),
						'slug'   => $code,
						'name'   => (string) ( $language['native_name'] ?? $language['translated_name'] ?? $code ),
					);
				}
				break;
			case 'translatepress':
				$settings = (array) get_option( 'trp_settings', array() );
				$slugs    = (array) ( $settings['url-slugs'] ?? array() );
				foreach ( (array) ( $settings['translation-languages'] ?? array() ) as $locale ) {
					$out[] = array(
						'locale' => (string) $locale,
						'slug'   => (string) ( $slugs[ $locale ] ?? strtolower( substr( (string) $locale, 0, 2 ) ) ),
						'name'   => (string) $locale,
					);
				}
				break;
		}
		return array_values( array_filter( $out, static fn( array $l ): bool => '' !== $l['locale'] && '' !== $l['slug'] ) );
	}

	/** Locale zu einem Sprachkürzel des Plugins ('' = unbekannt). */
	public static function locale_of( string $slug ): string {
		foreach ( self::languages() as $language ) {
			if ( $language['slug'] === $slug ) {
				return $language['locale'];
			}
		}
		return '';
	}

	/** Kürzel der Standardsprache ('' = keine). */
	public static function default_slug(): string {
		switch ( self::provider() ) {
			case 'polylang':
				return function_exists( 'pll_default_language' ) ? (string) pll_default_language( 'slug' ) : '';
			case 'wpml':
				return (string) apply_filters( 'wpml_default_language', null );
		}
		return '';
	}

	/** Kürzel der Sprache der Anfrage ('' = unbekannt). */
	public static function current_slug(): string {
		switch ( self::provider() ) {
			case 'polylang':
				return (string) pll_current_language( 'slug' );
			case 'wpml':
				$code = (string) apply_filters( 'wpml_current_language', null );
				return 'all' !== $code ? $code : '';
		}
		return '';
	}

	/** Sprachkürzel eines Beitrags ('' = ohne Sprache). */
	public static function post_language( int $post_id ): string {
		switch ( self::provider() ) {
			case 'polylang':
				return function_exists( 'pll_get_post_language' ) ? (string) pll_get_post_language( $post_id, 'slug' ) : '';
			case 'wpml':
				$details = apply_filters( 'wpml_post_language_details', null, $post_id );
				return is_array( $details ) ? (string) ( $details['language_code'] ?? '' ) : '';
		}
		return '';
	}

	/**
	 * Sprachen vieler Beiträge auf einmal (Abgleich der Produktseiten): Polylang mit vorgeladenem Term-Cache, WPML
	 * mit einer Abfrage auf seine Tabelle – nicht eine Abfrage je Beitrag.
	 *
	 * @param int[] $ids Beiträge.
	 * @return array<int, string> Beitrag → Sprachkürzel ('' = ohne Sprache).
	 */
	public static function post_languages( array $ids, string $post_type ): array {
		$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
		$out = array_fill_keys( $ids, '' );
		if ( ! $ids || ! self::per_post() ) {
			return $out;
		}
		global $wpdb;
		if ( 'wpml' === self::provider() && isset( $wpdb ) && is_object( $wpdb ) && method_exists( $wpdb, 'get_results' ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One query for all product pages (background job), WPML has no batch API.
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT element_id, language_code FROM %i WHERE element_type = %s', $wpdb->prefix . 'icl_translations', 'post_' . $post_type ), ARRAY_A );
			if ( is_array( $rows ) ) {
				foreach ( $rows as $row ) {
					$id = (int) ( $row['element_id'] ?? 0 );
					if ( isset( $out[ $id ] ) ) {
						$out[ $id ] = (string) ( $row['language_code'] ?? '' );
					}
				}
				return $out;
			}
		}
		if ( function_exists( 'update_object_term_cache' ) ) {
			update_object_term_cache( $ids, $post_type );
		}
		foreach ( $ids as $id ) {
			$out[ $id ] = self::post_language( $id );
		}
		return $out;
	}

	/** Sprache eines Beitrags setzen (neue Produktseite). */
	public static function set_language( int $post_id, string $slug, string $post_type ): void {
		if ( $post_id < 1 || '' === $slug ) {
			return;
		}
		switch ( self::provider() ) {
			case 'polylang':
				if ( function_exists( 'pll_set_post_language' ) ) {
					pll_set_post_language( $post_id, $slug );
				}
				break;
			case 'wpml':
				do_action(
					'wpml_set_element_language_details',
					array(
						'element_id'           => $post_id,
						'element_type'         => 'post_' . $post_type,
						'trid'                 => false,
						'language_code'        => $slug,
						'source_language_code' => null,
					)
				);
				break;
		}
	}

	/**
	 * Übersetzungen eines Beitrags (inkl. ihm selbst).
	 *
	 * @return array<string, int> Sprachkürzel → Beitrag.
	 */
	public static function translations( int $post_id, string $post_type ): array {
		$out = array();
		switch ( self::provider() ) {
			case 'polylang':
				$out = function_exists( 'pll_get_post_translations' ) ? (array) pll_get_post_translations( $post_id ) : array();
				break;
			case 'wpml':
				$trid = apply_filters( 'wpml_element_trid', null, $post_id, 'post_' . $post_type );
				if ( $trid ) {
					foreach ( (array) apply_filters( 'wpml_get_element_translations', null, $trid, 'post_' . $post_type ) as $code => $element ) {
						$out[ (string) $code ] = (int) ( is_object( $element ) ? ( $element->element_id ?? 0 ) : ( $element['element_id'] ?? 0 ) );
					}
				}
				break;
		}
		return array_filter( array_map( 'intval', $out ) );
	}

	/**
	 * Beiträge als Übersetzungen miteinander verknüpfen (vorhandene Verknüpfungen bleiben, neue kommen dazu).
	 *
	 * @param array<string, int> $map Sprachkürzel → Beitrag.
	 */
	public static function link( array $map, string $post_type ): void {
		$map = array_filter( array_map( 'intval', $map ) );
		if ( count( $map ) < 2 ) {
			return;
		}
		switch ( self::provider() ) {
			case 'polylang':
				if ( function_exists( 'pll_save_post_translations' ) ) {
					pll_save_post_translations( $map );
				}
				break;
			case 'wpml':
				$type   = 'post_' . $post_type;
				$source = (string) array_key_first( $map );
				$trid   = apply_filters( 'wpml_element_trid', null, $map[ $source ], $type );
				foreach ( $map as $slug => $post_id ) {
					if ( (string) $slug === $source ) {
						continue;
					}
					do_action(
						'wpml_set_element_language_details',
						array(
							'element_id'           => $post_id,
							'element_type'         => $type,
							'trid'                 => $trid,
							'language_code'        => (string) $slug,
							'source_language_code' => $source,
						)
					);
				}
				break;
		}
	}

	/** Übersetzung eines Beitrags in einer Sprache (0 = keine). */
	public static function translated( int $post_id, string $slug ): int {
		if ( $post_id < 1 || '' === $slug ) {
			return 0;
		}
		switch ( self::provider() ) {
			case 'polylang':
				return function_exists( 'pll_get_post' ) ? (int) pll_get_post( $post_id, $slug ) : 0;
			case 'wpml':
				$type = function_exists( 'get_post_type' ) ? (string) get_post_type( $post_id ) : 'page';
				return (int) apply_filters( 'wpml_object_id', $post_id, '' !== $type ? $type : 'page', false, $slug );
		}
		return 0;
	}

	/**
	 * Filter pll_get_post_types: Produktseiten übersetzbar machen.
	 *
	 * @param array $types       Übersetzbare Beitragstypen.
	 * @param bool  $is_settings Aufruf aus den Polylang-Einstellungen.
	 */
	public static function polylang_post_types( $types, $is_settings = false ): array {
		$types = (array) $types;
		if ( ProductPost::enabled() ) {
			$types[ ProductPost::TYPE ] = ProductPost::TYPE;
		}
		return $types;
	}

	/**
	 * Filter pll_copy_post_metas: Kennung, Produktart und zentrale ID in Übersetzungen übernehmen.
	 *
	 * @param string[] $metas Zu kopierende Metadaten.
	 * @return string[]
	 */
	public static function polylang_metas( $metas ): array {
		return array_values( array_unique( array_merge( (array) $metas, array( ProductPost::META, ProductPost::TYPE_META, ProductPost::REF_META ) ) ) );
	}
}
