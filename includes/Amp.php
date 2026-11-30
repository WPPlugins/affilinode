<?php
/**
 * AMP-Ausgabe der Boxen (#78): Erkennung von AMP-Seiten und AMP-konformes CSS.
 *
 * Erkannt werden das offizielle AMP-Plugin (amp_is_request(), alle Modi: Standard, Transitional, Reader) und
 * „AMP for WP“ (ampforwp_is_amp_endpoint()); andere AMP-Lösungen melden sich über den Filter affilinode_is_amp.
 *
 * Auf AMP-Seiten gilt:
 * - Alle Boxen serverseitig (Shortcodes::render_mode()), kein Ajax-/Hybrid-Nachladen, kein Platzhalter.
 * - Kein eigenes JavaScript (Tracking, Nachlader, A/B-Test, Klickstatistik, Suche, Berater, Diagramm, Rechner) –
 *   Assets::enqueue_parts() reiht nur das CSS ein, und zwar diese kompakte Fassung als Inline-Stil. Das AMP-Plugin
 *   (Standard, Transitional, Reader mit Theme) fasst Inline-Stile zu <style amp-custom> zusammen; die alten
 *   Reader-Vorlagen und AMP for WP rufen kein wp_head() auf – dort kommt das CSS über amp_post_template_css.
 * - CSS AMP-konform (compact()): ohne Kommentare und !important, @container als @media angenähert (AMP kennt nur
 *   @media, @supports, @keyframes, @font-face, @page), Regeln für <img> zusätzlich für <amp-img> (das AMP-Plugin
 *   wandelt die Bilder um). Nur die Dateien der Boxen auf der Seite – Grenze für alles CSS der Seite: 75 000 Byte.
 * - Formulare (Suche, Berater, Kompatibilität, Tarifrechner) mit absolutem action und target, wie AMP es verlangt
 *   (form_attrs()); der Preisalarm schickt per action-xhr an die REST-Route (amp-form).
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class Amp {

	/** Größte erlaubte Menge CSS einer AMP-Seite (Theme, Plugins und Inline-Stile zusammen). */
	public const CSS_LIMIT = 75000;

	/** Breiten von Container-Abfragen werden als Fensterbreite um so viel größer angenähert (Ränder der Seite). */
	public const CONTAINER_OFFSET_REM = 2;

	/**
	 * CSS-Dateien (assets/css/…) in der Reihenfolge der Kaskade wie Assets::register(): Datei => Abhängigkeiten.
	 */
	public const FILES = array(
		'frontend'      => array(),
		'cards'         => array( 'frontend' ),
		'offers'        => array( 'frontend' ),
		'compare'       => array( 'frontend' ),
		'price-history' => array( 'frontend' ),
		'price-alert'   => array( 'frontend' ),
		'tariffs'       => array( 'frontend' ),
		'search'        => array( 'frontend', 'cards' ),
		'compat'        => array( 'frontend', 'cards', 'search' ),
		'advisor'       => array( 'frontend', 'cards' ),
		'top'           => array( 'frontend', 'cards', 'advisor' ),
		'scatter'       => array( 'frontend' ),
		// SEO-Bausteine (#116): FAQ, Breadcrumbs, Kategorie-Hubs, verwandte Produktseiten
		'seo'           => array( 'frontend' ),
	);

	/** Teile (Assets::parts()) => CSS-Dateien. Teile ohne Eintrag (JavaScript, Nachlader) entfallen auf AMP. */
	public const PART_FILES = array(
		'base'          => array( 'frontend' ),
		'cards'         => array( 'cards' ),
		'offers'        => array( 'offers' ),
		'compare'       => array( 'compare' ),
		'price-history' => array( 'price-history' ),
		'price-alert'   => array( 'price-alert' ),
		'tariffs'       => array( 'tariffs' ),
		'search'        => array( 'cards', 'search' ),
		'compat'        => array( 'cards', 'search', 'compat' ),
		'advisor'       => array( 'cards', 'advisor' ),
		'top'           => array( 'cards', 'advisor', 'top' ),
		'scatter'       => array( 'scatter' ),
		'seo'           => array( 'seo' ),
	);

	/**
	 * Selektoren für Zustände, die nur JavaScript herstellt (Klassen und Elemente der Skripte, <dialog>-Hintergrund,
	 * Variante B des A/B-Tests, Suchfeld des Vergleichswählers). Auf AMP-Seiten gibt es sie nicht – Regeln, deren
	 * Selektoren alle so einen Teil enthalten, entfallen (spart Platz im Limit von 75 000 Byte).
	 */
	public const JS_ONLY = '/\.is-js\b|\.acp-ab-b\b|\.acp-sc__tip|::backdrop|\.acp-picker__(?:search|input|results|hit|chips?|remove|status|empty)\b|\.acp-energy__form|\.is-diff\b|\[aria-busy|\.acp-carousel__(?:controls|btn|rotation|prev|next)\b|\.acp-v(?:pick|axis|label|chips?|dot|reset)\b/';

	/**
	 * Selektoren ohne AMP-Regeln: Die Bannerbox (#170) zeigt auf AMP-Seiten nur ein Bild mit Maßen (Grundregeln für
	 * .acp img und figure, Kennzeichnung .acp-ad), „Shop my Look“ (#172) nur Bilder und Liste ohne Punkte – ihre
	 * eigenen Stile kosten dort keinen Platz im Limit.
	 */
	public const NOT_AMP = '/\.acp-(?:banner|look)(?![a-z0-9])/';

	/** Teile mit einem Formular – sie brauchen die AMP-Komponente amp-form. */
	public const FORM_PARTS = array( 'search', 'compat', 'advisor', 'calculator', 'price-alert' );

	/** Skript der AMP-Komponente amp-form (für die alten Reader-Vorlagen, amp_post_template_data). */
	public const FORM_SCRIPT = 'https://cdn.ampproject.org/v0/amp-form-0.1.js';

	/** Erzwingen (Tests, Vorschau): true/false; null = erkennen. */
	public static ?bool $forced = null;

	/** Ergebnis der Erkennung (nach der Hauptabfrage gemerkt). */
	private static ?bool $detected = null;

	/** @var array<string, bool> Auf der Seite gebrauchte Teile (Assets::parts()). */
	private static array $parts = array();

	/** @var array<string, bool> Schon ausgegebene CSS-Dateien (amp_post_template_css). */
	private static array $printed = array();

	/** @var array<string, string> Kompaktes CSS je Datei (je Aufruf einmal gerechnet). */
	private static array $cache = array();

	public static function register_hooks(): void {
		// Alte Reader-Vorlagen des AMP-Plugins und AMP for WP: CSS in deren <style amp-custom>, Komponenten im Kopf
		add_action( 'amp_post_template_css', array( self::class, 'print_css' ) );
		add_filter( 'amp_post_template_data', array( self::class, 'template_data' ) );
		// … und das JSON-LD der Produkte im Fuß (dort läuft kein wp_footer)
		add_action( 'amp_post_template_footer', array( StructuredData::class, 'print' ) );
		// Preisalarm über amp-form (action-xhr): Antwort für den AMP-Cache freigeben
		add_filter( 'rest_post_dispatch', array( self::class, 'cors' ), 10, 3 );
	}

	/**
	 * Ist die aktuelle Seite eine AMP-Seite?
	 *
	 * Vor der Hauptabfrage (Aktion „wp“) wissen das die AMP-Plugins noch nicht – dann false, ohne es zu merken.
	 * REST-Anfragen (Nachladen, Vorschau), Feeds und der Admin-Bereich sind nie AMP.
	 */
	public static function is_request(): bool {
		if ( null !== self::$forced ) {
			return self::$forced;
		}
		if ( null !== self::$detected ) {
			return self::$detected;
		}
		if ( ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( function_exists( 'is_admin' ) && is_admin() ) ) {
			return false;
		}
		if ( ! function_exists( 'did_action' ) || ! did_action( 'wp' ) ) {
			return false;
		}
		$amp = false;
		if ( function_exists( 'amp_is_request' ) ) {
			$amp = (bool) amp_is_request();
		} elseif ( function_exists( 'is_amp_endpoint' ) ) {
			$amp = (bool) is_amp_endpoint(); // AMP-Plugin vor 2.0
		}
		if ( ! $amp && function_exists( 'ampforwp_is_amp_endpoint' ) ) {
			$amp = (bool) ampforwp_is_amp_endpoint();
		}
		/**
		 * AMP-Seite erkennen – für AMP-Lösungen, die affilinode nicht kennt.
		 *
		 * @param bool $amp Erkannt über das AMP-Plugin bzw. AMP for WP.
		 */
		self::$detected = (bool) Hooks::filter( 'is_amp', $amp );
		return self::$detected;
	}

	/** Nur für Tests: Erkennung und gesammelte Teile verwerfen. */
	public static function reset(): void {
		self::$detected = null;
		self::$parts    = array();
		self::$printed  = array();
		self::$cache    = array();
	}

	/**
	 * Teile einer Box auf einer AMP-Seite vormerken und ihr CSS als Inline-Stil einreihen (statt Assets::enqueue_parts()).
	 *
	 * Je Datei ein Handle ohne Datei („affilinode-amp-<Datei>“) – so steht jede Datei einmal auf der Seite, in der
	 * Reihenfolge der Kaskade; spät eingereihte (Shortcode im Inhalt) gibt WordPress im Fuß aus.
	 *
	 * @param string[] $parts Teile (Assets::parts()).
	 */
	public static function enqueue( array $parts ): void {
		foreach ( $parts as $part ) {
			self::$parts[ $part ] = true;
		}
		if ( ! function_exists( 'wp_register_style' ) ) {
			return;
		}
		foreach ( self::files( $parts ) as $file ) {
			$handle = self::handle( $file );
			if ( ! wp_style_is( $handle, 'registered' ) ) {
				wp_register_style( $handle, false, array_map( array( self::class, 'handle' ), self::FILES[ $file ] ), VERSION );
				wp_add_inline_style( $handle, self::file_css( $file ) );
			}
			wp_enqueue_style( $handle );
		}
	}

	/** Handle des Inline-Stils einer CSS-Datei. */
	public static function handle( string $file ): string {
		return Assets::STYLE . '-amp-' . $file;
	}

	/**
	 * CSS-Dateien zu Teilen, in der Reihenfolge der Kaskade.
	 *
	 * @param string[] $parts Teile (Assets::parts()).
	 * @return string[]
	 */
	public static function files( array $parts ): array {
		$need = array();
		foreach ( $parts as $part ) {
			foreach ( self::PART_FILES[ $part ] ?? array() as $file ) {
				$need[ $file ] = true;
				foreach ( self::FILES[ $file ] as $dep ) {
					$need[ $dep ] = true;
				}
			}
		}
		if ( $need ) {
			$need['frontend'] = true;
		}
		return array_values( array_filter( array_keys( self::FILES ), static fn( string $file ): bool => isset( $need[ $file ] ) ) );
	}

	/**
	 * Gesamtes AMP-CSS für Teile (Dateien in Kaskaden-Reihenfolge, die Einstellungen beim Basis-Stylesheet).
	 *
	 * @param string[] $parts Teile (Assets::parts()).
	 */
	public static function css( array $parts ): string {
		return implode( '', array_map( array( self::class, 'file_css' ), self::files( $parts ) ) );
	}

	/**
	 * Kompaktes CSS einer Datei; zum Basis-Stylesheet gehören die Farben und Größen aus den Einstellungen
	 * (ebenfalls AMP-konform gemacht).
	 */
	public static function file_css( string $file ): string {
		if ( isset( self::$cache[ $file ] ) ) {
			return self::$cache[ $file ];
		}
		$css = isset( self::FILES[ $file ] ) ? (string) file_get_contents( dirname( FILE ) . '/assets/css/' . $file . '.css' ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Eigene Datei des Plugins.
		if ( 'frontend' === $file ) {
			$settings = Settings::all();
			$css     .= "\n" . Assets::inline_css( $settings );
		}
		return self::$cache[ $file ] = self::compact( $css );
	}

	/**
	 * CSS AMP-konform und knapp machen.
	 *
	 * - Kommentare, überflüssiger Leerraum und !important (in AMP verboten) fallen weg.
	 * - At-Regeln: @media, @supports, @keyframes, @font-face und @page bleiben; @container wird zu @media mit der
	 *   um CONTAINER_OFFSET_REM größeren Breite (Annäherung: die Box ist etwas schmaler als das Fenster); @layer wird
	 *   ausgepackt; alles andere (@import, @property, @scope …) entfällt.
	 * - Selektoren mit dem Element img gelten zusätzlich für amp-img (das AMP-Plugin wandelt <img> um).
	 * - Selektoren für Zustände, die nur JavaScript herstellt (JS_ONLY), und ohne AMP-Regeln (NOT_AMP) fallen weg,
	 *   ebenso leere Regeln.
	 * - Nichts, was das <style>-Element beenden könnte (</style, <!--).
	 */
	public static function compact( string $css ): string {
		$css = (string) preg_replace( '#/\*.*?\*/#s', '', $css );
		// Zeichenketten (content: "…", url("…")) bleiben, wie sie sind – bis zum Schluss durch Marken ersetzt
		$strings = array();
		$css     = (string) preg_replace_callback(
			'/"(?:[^"\\\\\n]|\\\\.)*"|\'(?:[^\'\\\\\n]|\\\\.)*\'/s',
			static function ( array $m ) use ( &$strings ): string {
				$strings[] = $m[0];
				return "\x00" . ( count( $strings ) - 1 ) . "\x00";
			},
			$css
		);
		$css = self::at_rules( $css );
		$css = (string) preg_replace( '/\s*!\s*important\b/i', '', $css );
		$css = (string) preg_replace( '/\s+/', ' ', $css );
		$css = (string) preg_replace( '/\s*([{};,>])\s*/', '$1', $css );
		$css = str_replace( ';}', '}', $css );
		// Regeln (ohne At-Regeln): Selektoren nur für JavaScript-Zustände weg, img zusätzlich als amp-img, leere weg
		$css = (string) preg_replace_callback(
			'/(?<![^{}])([^{}@]+)\{([^{}]*)\}/',
			static function ( array $m ): string {
				$keep = array();
				foreach ( self::selectors( $m[1] ) as $selector ) {
					if ( preg_match( self::JS_ONLY, $selector ) || preg_match( self::NOT_AMP, $selector ) ) {
						continue;
					}
					$keep[] = $selector;
					if ( preg_match( '/(?<![\w.#:-])img(?![\w-])/', $selector ) ) {
						$keep[] = (string) preg_replace( '/(?<![\w.#:-])img(?![\w-])/', 'amp-img', $selector );
					}
				}
				return $keep && '' !== $m[2] ? implode( ',', $keep ) . '{' . $m[2] . '}' : '';
			},
			$css
		);
		// At-Regeln, die dadurch leer wurden
		$css = (string) preg_replace( '/@(?:media|supports)[^{}]*\{\}/', '', $css );
		$css = (string) preg_replace_callback( '/\x00(\d+)\x00/', static fn( array $m ): string => $strings[ (int) $m[1] ] ?? '', $css );
		$css = (string) preg_replace( '#<(?=/\s*style|!--)#i', '', $css );
		return trim( $css );
	}

	/**
	 * At-Regeln auf die in AMP erlaubten bringen (siehe compact()). Klammern in Zeichenketten werden übersprungen.
	 */
	private static function at_rules( string $css ): string {
		$out = '';
		$i   = 0;
		$n   = strlen( $css );
		while ( $i < $n ) {
			$at = strpos( $css, '@', $i );
			if ( false === $at ) {
				$out .= substr( $css, $i );
				break;
			}
			$out .= substr( $css, $i, $at - $i );
			// Nur am Anfang einer Regel – ein @ in einem Wert oder einer Zeichenkette bleibt
			$before = rtrim( substr( $out, -40 ) );
			if ( ! preg_match( '/\G@([a-z-]+)([^{};]*)([{;])/i', $css, $m, 0, $at ) || ( '' !== $before && ! in_array( substr( $before, -1 ), array( '{', '}', ';' ), true ) ) ) {
				$out .= '@';
				$i    = $at + 1;
				continue;
			}
			$name    = strtolower( $m[1] );
			$prelude = trim( $m[2] );
			$start   = $at + strlen( $m[0] );
			if ( ';' === $m[3] ) {
				$i = $start; // @import, @charset, @namespace, @layer a, b; – in AMP nicht erlaubt bzw. ohne Wirkung
				continue;
			}
			$end   = self::block_end( $css, $start );
			$inner = substr( $css, $start, $end - $start );
			$i     = $end + 1;
			switch ( $name ) {
				case 'media':
				case 'supports':
					$out .= '@' . $name . ' ' . $prelude . '{' . self::at_rules( $inner ) . '}';
					break;
				case 'container':
					$query = self::container_query( $prelude );
					if ( '' !== $query ) {
						$out .= '@media ' . $query . '{' . self::at_rules( $inner ) . '}';
					}
					break;
				case 'layer':
					$out .= self::at_rules( $inner );
					break;
				case 'keyframes':
				case 'font-face':
				case 'page':
					$out .= '@' . $name . ( '' !== $prelude ? ' ' . $prelude : '' ) . '{' . $inner . '}';
					break;
				default:
					break; // @property, @scope, @starting-style, -webkit-keyframes …: in AMP nicht erlaubt
			}
		}
		return $out;
	}

	/**
	 * Selektorliste an den Kommas der obersten Ebene teilen (nicht in :is(), :not() …).
	 *
	 * @return string[]
	 */
	private static function selectors( string $list ): array {
		$out   = array();
		$depth = 0;
		$start = 0;
		$n     = strlen( $list );
		for ( $i = 0; $i < $n; $i++ ) {
			$c = $list[ $i ];
			if ( '(' === $c || '[' === $c ) {
				++$depth;
			} elseif ( ')' === $c || ']' === $c ) {
				$depth = max( 0, $depth - 1 );
			} elseif ( ',' === $c && 0 === $depth ) {
				$out[] = trim( substr( $list, $start, $i - $start ) );
				$start = $i + 1;
			}
		}
		$out[] = trim( substr( $list, $start ) );
		return array_values( array_filter( $out, static fn( string $s ): bool => '' !== $s ) );
	}

	/** Position der schließenden Klammer zum Block ab $start (nach „{“); Zeichenketten zählen nicht. */
	private static function block_end( string $css, int $start ): int {
		$depth = 1;
		$n     = strlen( $css );
		for ( $i = $start; $i < $n; $i++ ) {
			$c = $css[ $i ];
			if ( '"' === $c || "'" === $c ) {
				$close = strpos( $css, $c, $i + 1 );
				$i     = false === $close ? $n : $close;
				continue;
			}
			if ( '{' === $c ) {
				++$depth;
			} elseif ( '}' === $c && 0 === --$depth ) {
				return $i;
			}
		}
		return $n;
	}

	/**
	 * Bedingung einer Container-Abfrage als Medienabfrage: Name des Containers weg, Breiten (min-/max-width in rem,
	 * em, px) um CONTAINER_OFFSET_REM größer. '' = nicht übertragbar (style(), Höhen, Seitenverhältnis).
	 */
	public static function container_query( string $prelude ): string {
		if ( preg_match( '/style\s*\(|scroll-state\s*\(|height|aspect-ratio|orientation|inline-size|block-size/i', $prelude ) ) {
			return '';
		}
		$query = trim( (string) preg_replace( '/^(?!not\b|\()[a-z_-][\w-]*\s*/i', '', trim( $prelude ) ) );
		if ( '' === $query || ! preg_match( '/^(not\s+)?\(/i', $query ) ) {
			return '';
		}
		return (string) preg_replace_callback(
			'/\(\s*(min|max)-width\s*:\s*([0-9.]+)(rem|em|px)\s*\)/i',
			static function ( array $m ): string {
				$offset = 'px' === strtolower( $m[3] ) ? self::CONTAINER_OFFSET_REM * 16 : self::CONTAINER_OFFSET_REM;
				$value  = rtrim( rtrim( number_format( (float) $m[2] + $offset, 3, '.', '' ), '0' ), '.' );
				return '(' . strtolower( $m[1] ) . '-width:' . $value . strtolower( $m[3] ) . ')';
			},
			$query
		);
	}

	/**
	 * Teile der Seite für die alten Reader-Vorlagen: die bisher gerenderten, die vom Prefetch gefundenen und die der
	 * Shortcodes im Hauptbeitrag (falls der Kopf vor dem Inhalt entsteht).
	 *
	 * @return string[]
	 */
	public static function page_parts(): array {
		return array_keys( self::$parts + Assets::$found + array_fill_keys( Assets::page_parts(), true ) );
	}

	/**
	 * amp_post_template_css: CSS der Boxen in das <style amp-custom> der alten Reader-Vorlagen bzw. von AMP for WP.
	 * Jede Datei nur einmal.
	 */
	public static function print_css(): void {
		$css = '';
		foreach ( self::files( self::page_parts() ) as $file ) {
			if ( empty( self::$printed[ $file ] ) ) {
				self::$printed[ $file ] = true;
				$css                   .= self::file_css( $file );
			}
		}
		echo wp_strip_all_tags( $css ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Reines CSS (Dateien des Plugins, Einstellungen über Assets::inline_css()) in einem style-Element; wp_strip_all_tags() entfernt jedes Tag. HTML-Filter wie wp_kses würden Selektoren mit > beschädigen.
	}

	/**
	 * amp_post_template_data: amp-form anmelden, wenn eine Box mit Formular auf der Seite steht.
	 *
	 * @param array $data Daten der Vorlage.
	 * @return array
	 */
	public static function template_data( $data ) {
		$data = is_array( $data ) ? $data : array();
		if ( array_intersect( self::page_parts(), self::FORM_PARTS ) ) {
			$data['amp_component_scripts']               = (array) ( $data['amp_component_scripts'] ?? array() );
			$data['amp_component_scripts']['amp-form'] ??= self::FORM_SCRIPT;
		}
		return $data;
	}

	/**
	 * Attribute eines GET-Formulars, das die eigene Seite aufruft (Suche, Berater, Kompatibilitäts-Check).
	 *
	 * Normal ` action=""` (dieselbe Adresse). AMP verlangt eine Adresse und target: die Seite ohne Parameter (die
	 * Felder ersetzen sie ohnehin; fremde wie amp=1 tragen die Formulare als versteckte Felder weiter) und _top.
	 */
	public static function form_attrs(): string {
		if ( ! self::is_request() ) {
			return ' action=""';
		}
		return ' action="' . esc_url( self::self_url() ) . '" target="_top"';
	}

	/** Wie form_attrs(), gibt die Attribute aber direkt aus; jeder Wert wird beim echo mit esc_url() maskiert. */
	public static function print_form_attrs(): void {
		if ( ! self::is_request() ) {
			echo ' action=""';
			return;
		}
		echo ' action="' . esc_url( self::self_url() ) . '" target="_top"';
	}

	/** Adresse der aktuellen Seite ohne Parameter und Anker, mit Schema und Host der Website. */
	public static function self_url(): string {
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '/';
		$path = explode( '#', explode( '?', $uri, 2 )[0], 2 )[0];
		$home = wp_parse_url( home_url( '/' ) );
		$host = (string) ( $home['host'] ?? '' );
		if ( '' === $host ) {
			return $path;
		}
		return ( $home['scheme'] ?? 'https' ) . '://' . $host . ( isset( $home['port'] ) ? ':' . (int) $home['port'] : '' ) . '/' . ltrim( $path, '/' );
	}

	/**
	 * rest_post_dispatch: Antwort des Preisalarms bzw. von „Wieder verfügbar“ (#129) für amp-form freigeben. amp-form hängt __amp_source_origin an und
	 * erwartet den Ursprung im Kopf AMP-Access-Control-Allow-Source-Origin – nur für die eigene Website.
	 *
	 * @param mixed $response Antwort.
	 * @param mixed $server   REST-Server.
	 * @param mixed $request  Anfrage.
	 * @return mixed
	 */
	public static function cors( $response, $server, $request ) {
		// Preisalarm und „Wieder verfügbar“ (#129)
		$route = (string) ( $request instanceof \WP_REST_Request ? $request->get_route() : '' );
		if ( ! $response instanceof \WP_REST_Response || ! $request instanceof \WP_REST_Request || ! ( str_ends_with( $route, '/price-alert' ) || str_ends_with( $route, '/stock-alert' ) ) ) {
			return $response;
		}
		$source = (string) $request->get_param( '__amp_source_origin' );
		$home   = wp_parse_url( home_url( '/' ) );
		$origin = ( $home['scheme'] ?? 'https' ) . '://' . ( $home['host'] ?? '' ) . ( isset( $home['port'] ) ? ':' . (int) $home['port'] : '' );
		if ( '' !== $source && $source === $origin ) {
			$response->header( 'AMP-Access-Control-Allow-Source-Origin', $origin );
			$response->header( 'Access-Control-Expose-Headers', 'AMP-Access-Control-Allow-Source-Origin' );
		}
		return $response;
	}
}
