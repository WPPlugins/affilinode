<?php
/**
 * Sprache und Land der Ausgabe (inkl. Polylang), übersetzbare Einstellungstexte, Locale-Wechsel beim Rendern.
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class I18n {

	public const DOMAIN = 'affilinode';
	public /* Gruppenname bleibt wie bisher: Polylang ordnet vorhandene Übersetzungen sonst als neu ein. */
	const GROUP  = 'Affiliate Central';

	public static function register_hooks(): void {
		add_action( 'init', array( self::class, 'register_strings' ), 20 );
		// Deutsche Varianten ohne eigene Übersetzung (de_AT, de_CH …) bekommen die mitgelieferte de_DE-Übersetzung.
		add_filter( 'lang_dir_for_domain', array( self::class, 'lang_dir' ), 10, 3 );
		add_filter( 'load_textdomain_mofile', array( self::class, 'mofile' ), 10, 2 );
		add_filter( 'load_script_translation_file', array( self::class, 'script_file' ), 10, 3 );
	}

	/**
	 * Sprache, deren mitgelieferte Übersetzung für eine Locale ohne eigene Datei einspringt.
	 *
	 * Bis 0.29 waren die Quelltexte deutsch, jede deutsche Variante (de_AT, de_CH, de_CH_informal …) sah also
	 * Deutsch. Seit die Quelltexte englisch sind, soll das so bleiben, auch ohne eigene Datei je Variante.
	 */
	public static function fallback_locale( string $locale ): string {
		return 'de_DE' !== $locale && preg_match( '/^de(_|$)/', $locale ) ? 'de_DE' : '';
	}

	/**
	 * Filter lang_dir_for_domain: Für deutsche Varianten ohne Sprachdatei das Verzeichnis des Plugins melden,
	 * damit WordPress überhaupt lädt (die Datei selbst tauscht mofile() aus).
	 *
	 * @param string|false $path   Gefundenes Verzeichnis.
	 * @param string       $domain Text-Domain.
	 * @param string       $locale Locale.
	 * @return string|false
	 */
	public static function lang_dir( $path, $domain, $locale ) {
		if ( $path || self::DOMAIN !== $domain || '' === self::fallback_locale( (string) $locale ) ) {
			return $path;
		}
		return dirname( FILE ) . '/languages/';
	}

	/**
	 * Filter load_textdomain_mofile: fehlt die Datei einer deutschen Variante, die mitgelieferte de_DE-Datei nehmen.
	 *
	 * @param string $mofile Pfad der .mo-Datei.
	 * @param string $domain Text-Domain.
	 */
	public static function mofile( $mofile, $domain ): string {
		$mofile = (string) $mofile;
		if ( self::DOMAIN !== $domain || is_readable( $mofile ) || ! preg_match( '/' . self::DOMAIN . '-([a-zA-Z_]+)\.mo$/', $mofile, $m ) ) {
			return $mofile;
		}
		$fallback = self::fallback_locale( $m[1] );
		$file     = dirname( FILE ) . '/languages/' . self::DOMAIN . '-' . $fallback . '.mo';
		return '' !== $fallback && is_readable( $file ) ? $file : $mofile;
	}

	/**
	 * Filter load_script_translation_file: wie mofile(), für die JSON-Übersetzungen der Skripte.
	 *
	 * @param string|false $file   Pfad der JSON-Datei.
	 * @param string       $handle Skript-Handle.
	 * @param string       $domain Text-Domain.
	 * @return string|false
	 */
	public static function script_file( $file, $handle, $domain ) {
		if ( self::DOMAIN !== $domain || ! is_string( $file ) || is_readable( $file ) || ! preg_match( '/' . self::DOMAIN . '-([a-zA-Z_]+)-([a-f0-9]{32})\.json$/', $file, $m ) ) {
			return $file;
		}
		$fallback = self::fallback_locale( $m[1] );
		$path     = dirname( FILE ) . '/languages/' . self::DOMAIN . '-' . $fallback . '-' . $m[2] . '.json';
		return '' !== $fallback && is_readable( $path ) ? $path : $file;
	}

	public static function polylang(): bool {
		return function_exists( 'pll_current_language' );
	}

	/**
	 * Sprache und Land für eine Ausgabe.
	 *
	 * Reihenfolge Locale: Shortcode-Attribut → Sprache der Seite (page_locale()).
	 * Reihenfolge Land: Shortcode-Attribut → Standard-Land für die Sprache (country_for()). Das ist nur der
	 * Ausgangswert der Seite: Im Hybrid- und Ajax-Modus hat die Geolocation (Ajax::handle(), Geo::visitor()) immer
	 * Vorrang – die Sprache bestimmt die Texte, nicht das Land (#123, #126).
	 *
	 * @return array{wp_locale: string, locale: string, country: string, lang: string}
	 */
	public static function scope( ?int $post_id = null, string $locale_attr = '', string $country_attr = '' ): array {
		$wp   = '' !== $locale_attr ? self::wp_locale( $locale_attr ) : self::page_locale( $post_id );
		$lang = self::lang_slug( $wp );

		$country = strtoupper( $country_attr );
		if ( ! preg_match( '/^[A-Z]{2}$/', $country ) ) {
			$country = self::country_for( $wp );
		}

		return array(
			'wp_locale' => $wp,
			'locale'    => self::bcp47( $wp ),
			'country'   => $country,
			'lang'      => $lang,
		);
	}

	/**
	 * Sprache der Seite (#126) als WordPress-Locale: Sprache des Beitrags (Polylang, WPML) → Sprache der Anfrage
	 * (Polylang, WPML, TranslatePress) → Sprache der Website (get_locale(), in Multisite die der jeweiligen Site).
	 *
	 * Bewusst nicht determine_locale(): Im Backend (Editor-Vorschau, Generator) wäre das die Sprache des Redakteurs –
	 * die Boxen sollen aber in der Sprache der Seite erscheinen. Eigene Sprachpräfixe ohne eines der Plugins lassen
	 * sich über den Filter affilinode_page_locale einhängen.
	 */
	public static function page_locale( ?int $post_id = null ): string {
		$wp = $post_id ? Multilingual::post_locale( (int) $post_id ) : '';
		if ( '' === $wp ) {
			$wp = Multilingual::current_locale();
		}
		if ( '' === $wp ) {
			$wp = function_exists( 'get_locale' ) ? (string) get_locale() : 'de_DE';
		}
		$wp = (string) Hooks::filter( 'page_locale', $wp, (int) $post_id );
		return preg_match( '/^[a-zA-Z]{2,3}([_-][a-zA-Z0-9_]+)?$/', $wp ) ? $wp : 'de_DE';
	}

	/**
	 * Standard-Land für eine Sprache, wenn keine Geolocation möglich ist: „Land je Sprache“ (ausdrücklich so
	 * eingestellt) → Standard-Land der Site → Region der Locale (de_AT → AT) als letzter Rückfall.
	 *
	 * Bis #126 kam mit Polylang die Region der Locale vor dem Standard-Land. Seitdem bestimmt die Sprache das Land
	 * nur noch zuletzt (Festlegung 11.10.2026); wer z. B. für en_GB britische Angebote will, trägt das unter „Land je
	 * Sprache“ ein – und die Geolocation geht trotzdem vor.
	 */
	public static function country_for( string $wp_locale ): string {
		$map = (array) Settings::get( 'country_map' );
		if ( ! empty( $map[ $wp_locale ] ) && preg_match( '/^[A-Z]{2}$/', (string) $map[ $wp_locale ] ) ) {
			return (string) $map[ $wp_locale ];
		}
		$country = strtoupper( (string) Settings::get( 'country' ) );
		if ( preg_match( '/^[A-Z]{2}$/', $country ) ) {
			return $country;
		}
		$region = self::region( $wp_locale );
		return '' !== $region ? $region : 'DE';
	}

	/** de_DE_formal → DE, en → ''. */
	public static function region( string $locale ): string {
		return preg_match( '/^[a-z]{2,3}[_-]([A-Za-z]{2})\b/', $locale, $m ) ? strtoupper( $m[1] ) : '';
	}

	/** de_DE → de-DE, de_DE_formal → de-DE, en → en. */
	public static function bcp47( string $locale ): string {
		if ( preg_match( '/^([a-zA-Z]{2,3})(?:[_-]([a-zA-Z]{2}))?/', $locale, $m ) ) {
			return strtolower( $m[1] ) . ( isset( $m[2] ) ? '-' . strtoupper( $m[2] ) : '' );
		}
		return 'de-DE';
	}

	/** de-AT → de_AT (für switch_to_locale). */
	public static function wp_locale( string $locale ): string {
		if ( preg_match( '/^([a-zA-Z]{2,3})(?:[_-]([a-zA-Z]{2}))?/', $locale, $m ) ) {
			return strtolower( $m[1] ) . ( isset( $m[2] ) ? '_' . strtoupper( $m[2] ) : '' );
		}
		return 'de_DE';
	}

	/** Polylang-Sprachkürzel zur Locale (ohne Polylang: Sprachteil der Locale). */
	public static function lang_slug( string $wp_locale ): string {
		foreach ( self::languages() as $language ) {
			if ( $language['locale'] === $wp_locale ) {
				return $language['slug'];
			}
		}
		return strtolower( substr( $wp_locale, 0, 2 ) );
	}

	/**
	 * Verfügbare Sprachen (Polylang, WPML, TranslatePress oder die Site-Sprache).
	 *
	 * @return array<int, array{locale: string, slug: string, name: string}>
	 */
	public static function languages(): array {
		$out = Multilingual::languages();
		if ( $out ) {
			return $out;
		}
		$locale = function_exists( 'get_locale' ) ? get_locale() : 'de_DE';
		return array(
			array(
				'locale' => $locale,
				'slug'   => strtolower( substr( $locale, 0, 2 ) ),
				'name'   => $locale,
			),
		);
	}

	/**
	 * Callback in der Sprache der Ausgabe ausführen (Plugin-Texte, Datumsformate).
	 *
	 * @template T
	 * @param callable(): T $callback Render-Funktion.
	 * @return T
	 */
	public static function with_locale( string $wp_locale, callable $callback ) {
		$current = function_exists( 'determine_locale' ) ? determine_locale() : '';
		if ( '' === $wp_locale || $wp_locale === $current || ! function_exists( 'switch_to_locale' ) ) {
			return $callback();
		}

		$switched = switch_to_locale( $wp_locale );
		$swapped  = false;
		if ( ! $switched ) {
			// Core-Sprachpaket nicht installiert: zumindest die Plugin-Übersetzung der Zielsprache laden.
			$swapped = self::swap_domain( $wp_locale );
		}
		try {
			return $callback();
		} finally {
			if ( $switched ) {
				restore_previous_locale();
			} elseif ( $swapped ) {
				self::swap_domain( $current );
			}
		}
	}

	private static function swap_domain( string $wp_locale ): bool {
		if ( ! function_exists( 'load_textdomain' ) ) {
			return false;
		}
		$file = self::mofile( dirname( FILE ) . '/languages/' . self::DOMAIN . '-' . $wp_locale . '.mo', self::DOMAIN );
		unload_textdomain( self::DOMAIN, true );
		if ( is_readable( $file ) ) {
			load_textdomain( self::DOMAIN, $file, $wp_locale );
		}
		return true;
	}

	/**
	 * Texte für die Ausgabe (in der aktuellen, ggf. umgeschalteten Sprache).
	 *
	 * @param array{lang: string} $scope Ergebnis von scope().
	 * @return array<string, string>
	 */
	public static function texts( array $scope ): array {
		$settings = Settings::all();
		return array(
			'ad_label'   => self::setting_text( 'ad_label', $scope['lang'], __( 'Ad', 'affilinode' ) ),
			'cta_label'  => self::setting_text( 'cta_label', $scope['lang'], '' ),
			'cta_label_b' => $settings['ab_enabled'] ? self::setting_text( 'ab_cta_label', $scope['lang'], '' ) : '',
			'disclaimer' => $settings['disclaimer_enabled'] ? self::setting_text( 'disclaimer_text', $scope['lang'], __( '* Affiliate link: if you buy through this link, we earn a commission at no extra cost to you.', 'affilinode' ) ) : '',
			/* translators: %s: date and time of the oldest price check */
			'price_note' => __( 'Prices incl. VAT, plus shipping. Last updated: %s. Prices and availability may have changed.', 'affilinode' ),
			'amazon'     => $settings['disclaimer_enabled'] && $settings['amazon_notice'] ? self::setting_text( 'amazon_text', $scope['lang'], __( 'As an Amazon Associate I earn from qualifying purchases.', 'affilinode' ) ) : '',
			'privacy'    => (string) $settings['privacy_url'],
		);
	}

	/**
	 * Einstellungstext mit Übersetzung (Polylang-Strings bzw. WPML String Translation, wpml-config.xml) in der
	 * Sprache der Seite – auch im Nachlader, wo die Anfrage selbst keine Sprache hat; leer → Standardtext.
	 */
	public static function setting_text( string $key, string $lang, string $fallback ): string {
		$value = trim( (string) Settings::get( $key ) );
		if ( '' === $value ) {
			return $fallback;
		}
		if ( function_exists( 'pll_translate_string' ) && '' !== $lang ) {
			return (string) pll_translate_string( $value, $lang );
		}
		if ( '' !== $lang && 'wpml' === Multilingual::provider() ) {
			return (string) apply_filters( 'wpml_translate_single_string', $value, 'admin_texts_' . Settings::OPTION, '[' . Settings::OPTION . ']' . $key, $lang );
		}
		return $value;
	}

	/** Eigene Einstellungstexte in Polylang → Sprachen → Übersetzungen anbieten. */
	public static function register_strings(): void {
		if ( ! function_exists( 'pll_register_string' ) ) {
			return;
		}
		$labels = array(
			'ad_label'          => 'Ad label',
			'cta_label'         => 'Button text',
			'ab_cta_label'      => 'A/B test: button text of variant B',
			'disclaimer_text'   => 'Affiliate disclosure',
			'amazon_text'       => 'Amazon Associates disclosure',
			'tracking_category' => 'Matomo: event category',
			'tracking_action'   => 'Matomo: event action',
			'tracking_name'     => 'Matomo: event name',
		);
		foreach ( Settings::TRANSLATABLE as $key ) {
			$value = trim( (string) Settings::get( $key ) );
			if ( '' !== $value ) {
				pll_register_string( $labels[ $key ], $value, self::GROUP, str_ends_with( $key, '_text' ) );
			}
		}
	}
}
