<?php
/**
 * Produktsuche mit Facetten – [affilinode_search] (#74, Vorbild ATKP „Frontend Search & Filter“).
 *
 * Reine Helfer (ohne WordPress-Zustand, testbar in bin/search-test.php): Suchzustand aus der Adresse lesen, die
 * Anfrage an GET /v1/products/search bauen, Attribute prüfen. Die Darstellung steht in Boxes\SearchBox::render()
 * und templates/search.php, das Nachladen in assets/js/search.js über die Route affilinode/v1/public/search.
 *
 * Der Zustand steht in der Adresse und ist damit teilbar – dieselben Parameter, die das Formular ohne JavaScript
 * abschickt:
 *   acs_q=bosch            Suchbegriff
 *   acs_sort=price         Sortierung
 *   acs_page=2             Seite
 *   acs_f[brand][]=Bosch   Werte-Facette (Marke, Verfügbarkeit, Auswahlfelder, Ja/Nein)
 *   acs_f[price][min]=50   Bereich (Preis, Zahlenfelder), dazu [max]
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class Search {

	/** Präfix der Adress-Parameter (kollidiert nicht mit WordPress-Abfragevariablen wie s, page, type). */
	public const PARAM = 'acs_';

	/** Facetten außerhalb des Datenblatts (wie PRODUCT_SEARCH_BASE_FACETS in @ac/shared). */
	public const BASE_FACETS = array( 'brand', 'price', 'availability' );

	/** Grenzen wie PRODUCT_SEARCH in @ac/shared. */
	public const LIMITS = array(
		'per_page' => 12,
		'max_page' => 48,
		'pages'    => 200,
		'facets'   => 12,
		'filters'  => 20,
		'values'   => 50,
	);

	/** Sortierungen der API; field:<feld> kommt je Produktart dazu. Bewusst ohne Ersparnis (Amazon: Preissignal). */
	public const SORTS = array( 'relevance', 'popular', 'price', '-price', 'title', 'updated' );

	/** Höchstzahl gezeigter Seitenknöpfe neben der aktuellen Seite. */
	private const PAGE_WINDOW = 2;

	/**
	 * Suchzustand aus Adress- bzw. Request-Parametern (acs_*). Unbekanntes und Ungültiges fällt weg.
	 *
	 * @param array<string, mixed> $params $_GET bzw. Parameter der REST-Anfrage.
	 * @return array{q: string, sort: string, page: int, filters: array<string, string>}
	 */
	public static function state( array $params ): array {
		$q    = self::clean( $params[ self::PARAM . 'q' ] ?? '', 200 );
		$sort = is_string( $params[ self::PARAM . 'sort' ] ?? null ) ? trim( (string) $params[ self::PARAM . 'sort' ] ) : '';
		if ( ! preg_match( '/^(relevance|popular|title|updated|-?price|-?field:[a-z0-9_]{1,64})$/', $sort ) ) {
			$sort = '';
		}
		$page = is_scalar( $params[ self::PARAM . 'page' ] ?? null ) ? (int) $params[ self::PARAM . 'page' ] : 1;

		$filters = array();
		foreach ( (array) ( $params[ self::PARAM . 'f' ] ?? array() ) as $key => $value ) {
			if ( count( $filters ) >= self::LIMITS['filters'] ) {
				break;
			}
			$key = (string) $key;
			if ( ! preg_match( '/^[a-z0-9_]{1,64}$/', $key ) ) {
				continue;
			}
			$raw = self::filter_value( $value );
			if ( '' !== $raw ) {
				$filters[ $key ] = $raw;
			}
		}
		return array(
			'q'       => $q,
			'sort'    => $sort,
			'page'    => max( 1, min( self::LIMITS['pages'], $page ) ),
			'filters' => $filters,
		);
	}

	/**
	 * Filterwert in der Schreibweise der API: Liste → „a,b“, Bereich → „min..max“, Text bleibt.
	 *
	 * @param mixed $value Wert aus der Adresse.
	 */
	public static function filter_value( $value ): string {
		if ( is_array( $value ) && ( array_key_exists( 'min', $value ) || array_key_exists( 'max', $value ) ) ) {
			$min = self::number( $value['min'] ?? '' );
			$max = self::number( $value['max'] ?? '' );
			return '' === $min && '' === $max ? '' : $min . '..' . $max;
		}
		if ( is_array( $value ) ) {
			$values = array();
			foreach ( $value as $item ) {
				$item = is_scalar( $item ) ? str_replace( ',', ' ', self::clean( (string) $item, 100 ) ) : '';
				if ( '' !== $item && count( $values ) < self::LIMITS['values'] ) {
					$values[ $item ] = true;
				}
			}
			return implode( ',', array_keys( $values ) );
		}
		return is_scalar( $value ) ? self::clean( (string) $value, 200 ) : '';
	}

	/** Zahl aus einem Eingabefeld („12,5“ → „12.5“), sonst ''. */
	public static function number( $raw ): string {
		$raw = is_scalar( $raw ) ? str_replace( ',', '.', trim( (string) $raw ) ) : '';
		return is_numeric( $raw ) && (float) $raw >= 0 ? (string) ( (float) $raw ) : '';
	}

	/**
	 * Anfrage an GET /v1/products/search.
	 *
	 * @param array $config Geprüfte Attribute (type, facets, per_page, scope).
	 * @param array $state  state().
	 * @return array<string, string>
	 */
	public static function query( array $config, array $state ): array {
		$query = array(
			'page'    => (string) $state['page'],
			'perPage' => (string) self::per_page( (string) ( $config['per_page'] ?? '' ) ),
		);
		$q = (string) $state['q'];
		if ( ( function_exists( 'mb_strlen' ) ? mb_strlen( $q ) : strlen( $q ) ) >= 2 ) {
			$query['q'] = $q;
		}
		$type = self::type( (string) ( $config['type'] ?? '' ) );
		if ( '' !== $type ) {
			$query['type'] = $type;
		}
		$facets = self::facets( (string) ( $config['facets'] ?? '' ) );
		if ( '' !== $facets ) {
			$query['facets'] = $facets;
		}
		if ( '' !== $state['sort'] ) {
			$query['sort'] = $state['sort'];
		}
		if ( 'site' === ( $config['scope'] ?? '' ) ) {
			$query['scope'] = 'site';
		}
		foreach ( $state['filters'] as $key => $value ) {
			$query[ 'filter[' . $key . ']' ] = $value;
		}
		return $query;
	}

	/** Produktart aus dem Attribut type: ein Schlüssel, sonst ''. */
	public static function type( string $raw ): string {
		$raw = strtolower( trim( $raw ) );
		return preg_match( '/^[a-z0-9_]{1,64}$/', $raw ) ? $raw : '';
	}

	/**
	 * Attribut facets: brand, price, availability und Datenblattfelder (field:<feld> oder nur <feld>), höchstens
	 * LIMITS['facets'], ohne Doppelte. Leer = Standard der API.
	 */
	public static function facets( string $raw ): string {
		$out = array();
		foreach ( explode( ',', strtolower( $raw ) ) as $token ) {
			$token = trim( $token );
			if ( preg_match( '/^(?:field:)?[a-z0-9_]{1,64}$/', $token ) ) {
				$key         = str_starts_with( $token, 'field:' ) ? substr( $token, 6 ) : $token;
				$out[ $key ] = in_array( $key, self::BASE_FACETS, true ) ? $key : 'field:' . $key;
			}
		}
		return implode( ',', array_slice( array_values( $out ), 0, self::LIMITS['facets'] ) );
	}

	/** Treffer je Seite (1–48, Standard 12). */
	public static function per_page( string $raw ): int {
		$n = (int) $raw;
		return $n > 0 ? min( self::LIMITS['max_page'], $n ) : self::LIMITS['per_page'];
	}

	/** Darstellung der Treffer: grid (Karten, Standard) oder list (waagerechte Boxen untereinander). */
	public static function view( string $raw ): string {
		return 'list' === strtolower( trim( $raw ) ) ? 'list' : 'grid';
	}

	/**
	 * Seitenknöpfe: erste, letzte und ein Fenster um die aktuelle Seite; 0 steht für eine Lücke („…“).
	 *
	 * @return int[]
	 */
	public static function pages( int $current, int $total ): array {
		if ( $total < 2 ) {
			return array();
		}
		$current = max( 1, min( $total, $current ) );
		$out     = array();
		$last    = 0;
		for ( $page = 1; $page <= $total; $page++ ) {
			if ( 1 === $page || $total === $page || abs( $page - $current ) <= self::PAGE_WINDOW ) {
				if ( $last && $page - $last > 1 ) {
					$out[] = 0;
				}
				$out[] = $page;
				$last  = $page;
			}
		}
		return $out;
	}

	/**
	 * Anzahl gesetzter Filter (für den Filter-Knopf auf dem Handy).
	 *
	 * @param array $state state().
	 */
	public static function active_count( array $state ): int {
		$n = 0;
		foreach ( $state['filters'] as $value ) {
			$n += str_contains( (string) $value, '..' ) ? 1 : count( array_filter( explode( ',', (string) $value ), 'strlen' ) );
		}
		return $n;
	}

	/**
	 * Gewählte Werte einer Werte-Facette aus dem Zustand (für Kontrollkästchen, auch wenn die API sie nicht nennt).
	 *
	 * @param array $state state().
	 * @return string[]
	 */
	public static function selected( array $state, string $key ): array {
		$raw = (string) ( $state['filters'][ $key ] ?? '' );
		return '' === $raw || str_contains( $raw, '..' ) ? array() : array_values( array_filter( explode( ',', $raw ), 'strlen' ) );
	}

	/**
	 * Gewählter Bereich einer Bereichs-Facette aus dem Zustand.
	 *
	 * @param array $state state().
	 * @return array{min: string, max: string}
	 */
	public static function range( array $state, string $key ): array {
		$raw = (string) ( $state['filters'][ $key ] ?? '' );
		if ( ! str_contains( $raw, '..' ) ) {
			return array(
				'min' => '',
				'max' => '',
			);
		}
		[ $min, $max ] = explode( '..', $raw, 2 );
		return array(
			'min' => $min,
			'max' => $max,
		);
	}

	/**
	 * Parameter der Adresse, die nicht zur Suche gehören (WPML ?lang=, ?page_id= ohne schöne Permalinks …) – als
	 * versteckte Felder, damit das Formular ohne JavaScript sie nicht verliert. Nur skalare Werte.
	 *
	 * @param array<string, mixed> $params $_GET.
	 * @return array<string, string>
	 */
	public static function keep( array $params ): array {
		$out = array();
		foreach ( $params as $key => $value ) {
			$key = (string) $key;
			if ( str_starts_with( $key, self::PARAM ) || ! is_scalar( $value ) || ! preg_match( '/^[A-Za-z0-9_-]{1,40}$/', $key ) || count( $out ) >= 10 ) {
				continue;
			}
			$out[ $key ] = self::clean( (string) $value, 200 );
		}
		return $out;
	}

	/**
	 * „Als Vergleichstabelle speichern“ (#130): Adresse im affilinode-Dashboard, die den aktuellen Suchzustand als
	 * Abfrage einer selbstaktualisierenden Vergleichstabelle übernimmt (/compare-tables/from-search). Ohne Dashboard-
	 * Adresse oder Produktart '' – eine Vergleichstabelle braucht eine Produktart. Seite und fremde Parameter bleiben
	 * draußen; assets/js/search.js ergänzt beim Klick den Zustand, den der Besucher seither eingestellt hat.
	 *
	 * @param string $dashboard Adresse des Dashboards (ProductsPage::dashboard_url()).
	 * @param string $type      Produktart der Suche.
	 * @param array  $state     state().
	 */
	public static function dashboard_link( string $dashboard, string $type, array $state ): string {
		$type = self::type( $type );
		if ( '' === $dashboard || '' === $type ) {
			return '';
		}
		$query = array( 'type' => $type );
		$q     = (string) ( $state['q'] ?? '' );
		if ( ( function_exists( 'mb_strlen' ) ? mb_strlen( $q ) : strlen( $q ) ) >= 2 ) {
			$query[ self::PARAM . 'q' ] = $q;
		}
		if ( '' !== (string) ( $state['sort'] ?? '' ) ) {
			$query[ self::PARAM . 'sort' ] = (string) $state['sort'];
		}
		foreach ( (array) ( $state['filters'] ?? array() ) as $key => $value ) {
			$query[ self::PARAM . 'f[' . $key . ']' ] = (string) $value;
		}
		$pairs = array();
		foreach ( $query as $key => $value ) {
			$pairs[] = rawurlencode( (string) $key ) . '=' . rawurlencode( $value );
		}
		return rtrim( $dashboard, '/' ) . '/compare-tables/from-search?' . implode( '&', $pairs );
	}

	/**
	 * Zahl für Eingabefelder (Grenzen der Facette): ohne unnötige Nachkommastellen.
	 *
	 * @param float|int|null $value Wert.
	 */
	public static function plain( $value ): string {
		if ( null === $value || ! is_numeric( $value ) ) {
			return '';
		}
		return rtrim( rtrim( number_format( (float) $value, 2, '.', '' ), '0' ), '.' );
	}

	/** Text ohne Tags und Steuerzeichen, Leerraum zusammengefasst, gekürzt. */
	private static function clean( $raw, int $max ): string {
		if ( ! is_scalar( $raw ) ) {
			return '';
		}
		$text = trim( (string) preg_replace( '/[\s\x00-\x1F\x7F]+/u', ' ', strip_tags( (string) $raw ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- Pure function, also used without WordPress.
		return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, $max ) : substr( $text, 0, $max );
	}
}
