<?php
/**
 * Kompatibilitäts-Check „Passt das zu meinem …?“ – [affilinode_compat] (#107).
 *
 * Reine Helfer (ohne WordPress-Zustand, testbar in bin/compat-test.php): Zustand aus der Adresse lesen, Anfragen an
 * GET /v1/compatibility und /v1/compatibility/systems bauen, Systeme für die Auswahl gruppieren, Belege als Text.
 * Die Darstellung steht in Boxes\CompatBox::render() und templates/compat.php; assets/js/compat.js ergänzt nur
 * ein Suchfeld für die Systemauswahl – ohne JavaScript ist alles ein normales GET-Formular.
 *
 * Ein System heißt `<art>:<wert>` wie in der API (COMPATIBILITY_SYSTEM_PATTERN in @ac/shared), z. B.
 * hub:zigbee2mqtt, ecosystem:matter, radio:zigbee, battery:boschprofessional18v, socket:am5, lens_mount:sony_e.
 *
 * Adress-Parameter (teilbar):
 *   acc_system=hub:zha   gewähltes System
 *   acc_page=2           Seite der Trefferliste
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class CompatCheck {

	/** Präfix der Adress-Parameter (kollidiert nicht mit WordPress-Abfragevariablen und acs_* der Produktsuche). */
	public const PARAM = 'acc_';

	/** Arten von Systemen wie COMPATIBILITY_SYSTEM_KINDS in @ac/shared. */
	public const KINDS = array( 'hub', 'ecosystem', 'radio', 'battery', 'socket', 'lens_mount' );

	/** Grenzen wie COMPATIBILITY in @ac/shared. */
	public const LIMITS = array(
		'per_page' => 12,
		'max_page' => 48,
		'pages'    => 100,
	);

	/** Sortierungen der API – bewusst ohne Ersparnis (Amazon: Preissignal). */
	public const SORTS = array( 'popular', 'price', '-price', 'title' );

	/** Schreibweise eines Systems. */
	public const PATTERN = '/^(hub|ecosystem|radio|battery|socket|lens_mount):[a-z0-9_]{1,60}$/';

	/** System aus einem Attribut bzw. der Adresse: gültig oder ''. */
	public static function system( $raw ): string {
		$raw = is_scalar( $raw ) ? strtolower( trim( (string) $raw ) ) : '';
		return preg_match( self::PATTERN, $raw ) ? $raw : '';
	}

	/** Attribut kind: bekannte Arten mit Komma, ohne Doppelte. */
	public static function kinds( string $raw ): string {
		$out = array();
		foreach ( explode( ',', strtolower( $raw ) ) as $kind ) {
			$kind = trim( $kind );
			if ( in_array( $kind, self::KINDS, true ) ) {
				$out[ $kind ] = true;
			}
		}
		return implode( ',', array_keys( $out ) );
	}

	/** Produktart aus dem Attribut type: ein Schlüssel, sonst ''. */
	public static function type( string $raw ): string {
		$raw = strtolower( trim( $raw ) );
		return preg_match( '/^[a-z0-9_]{1,64}$/', $raw ) ? $raw : '';
	}

	/** Treffer je Seite (1–48, Standard 12). */
	public static function per_page( string $raw ): int {
		$n = (int) $raw;
		return $n > 0 ? min( self::LIMITS['max_page'], $n ) : self::LIMITS['per_page'];
	}

	/** Sortierung (SORTS), sonst popular. */
	public static function sort( string $raw ): string {
		$raw = strtolower( trim( $raw ) );
		return in_array( $raw, self::SORTS, true ) ? $raw : 'popular';
	}

	/**
	 * Zustand aus Adress-Parametern (acc_*). Ungültiges fällt weg.
	 *
	 * @param array<string, mixed> $params $_GET.
	 * @return array{system: string, page: int}
	 */
	public static function state( array $params ): array {
		$page = is_scalar( $params[ self::PARAM . 'page' ] ?? null ) ? (int) $params[ self::PARAM . 'page' ] : 1;
		return array(
			'system' => self::system( $params[ self::PARAM . 'system' ] ?? '' ),
			'page'   => max( 1, min( self::LIMITS['pages'], $page ) ),
		);
	}

	/**
	 * Wirksames System: die Wahl des Besuchers, sonst das Attribut system. Ist die Auswahl abgeschaltet (choose=0),
	 * gilt immer das Attribut.
	 *
	 * @param array $config Geprüfte Attribute (system, choose).
	 * @param array $state  state().
	 */
	public static function chosen( array $config, array $state ): string {
		if ( empty( $config['choose'] ) ) {
			return (string) $config['system'];
		}
		return '' !== $state['system'] ? $state['system'] : (string) $config['system'];
	}

	/**
	 * Anfrage an GET /v1/compatibility: mit product das Urteil, sonst die Trefferliste.
	 *
	 * @param array  $config  Geprüfte Attribute (product, type, per_page, sort).
	 * @param array  $state   state().
	 * @param string $system  chosen().
	 * @return array<string, string>
	 */
	public static function query( array $config, array $state, string $system ): array {
		$query = array( 'system' => $system );
		if ( '' !== (string) ( $config['product'] ?? '' ) ) {
			$query['product'] = (string) $config['product'];
			return $query;
		}
		$query['page']    = (string) $state['page'];
		$query['perPage'] = (string) self::per_page( (string) ( $config['per_page'] ?? '' ) );
		$query['sort']    = self::sort( (string) ( $config['sort'] ?? '' ) );
		if ( '' !== (string) ( $config['type'] ?? '' ) ) {
			$query['type'] = (string) $config['type'];
		}
		return $query;
	}

	/**
	 * Anfrage an GET /v1/compatibility/systems. Bei der Prüfung eines Produkts grenzt dessen Produktart die Systeme
	 * nicht ein (sie stammen aus allen Produkten) – type gilt nur für die Trefferliste.
	 *
	 * @param array $config Geprüfte Attribute (type, kind, product).
	 * @return array<string, string>
	 */
	public static function systems_query( array $config ): array {
		$query = array();
		if ( '' !== (string) ( $config['type'] ?? '' ) && '' === (string) ( $config['product'] ?? '' ) ) {
			$query['type'] = (string) $config['type'];
		}
		if ( '' !== (string) ( $config['kind'] ?? '' ) ) {
			$query['kind'] = (string) $config['kind'];
		}
		return $query;
	}

	/**
	 * Systeme für die Auswahl nach Art gruppiert (Reihenfolge der API bleibt). Ungültige Einträge fallen weg.
	 *
	 * @param array<int, array> $systems compatibilitySystemsResponse.systems.
	 * @return array<int, array{label: string, systems: array<int, array{key: string, label: string, count: int}>}>
	 */
	public static function groups( array $systems ): array {
		$groups = array();
		foreach ( $systems as $system ) {
			$key = self::system( $system['key'] ?? '' );
			if ( '' === $key || ! is_array( $system ) ) {
				continue;
			}
			$kind = (string) ( $system['kind'] ?? strtok( $key, ':' ) );
			if ( ! isset( $groups[ $kind ] ) ) {
				$groups[ $kind ] = array(
					'label'   => (string) ( $system['kindLabel'] ?? $kind ),
					'systems' => array(),
				);
			}
			$groups[ $kind ]['systems'][] = array(
				'key'   => $key,
				'label' => (string) ( $system['label'] ?? $key ),
				'count' => (int) ( $system['count'] ?? 0 ),
			);
		}
		return array_values( $groups );
	}

	/**
	 * Name eines Systems aus der Liste (für Überschriften), '' wenn unbekannt.
	 *
	 * @param array<int, array> $systems compatibilitySystemsResponse.systems.
	 */
	public static function label_of( array $systems, string $key ): string {
		foreach ( $systems as $system ) {
			if ( is_array( $system ) && ( $system['key'] ?? '' ) === $key ) {
				return (string) ( $system['label'] ?? '' );
			}
		}
		return '';
	}

	/**
	 * Belege als Liste ohne Doppelte: Anzeigename und – nur bei https und nie zu Amazon – Link zum Nachprüfen.
	 *
	 * @param mixed $evidence compatibilityEvidence[].
	 * @return array<int, array{label: string, url: string}>
	 */
	public static function sources( $evidence ): array {
		$out = array();
		foreach ( is_array( $evidence ) ? $evidence : array() as $e ) {
			$label = is_array( $e ) ? trim( (string) ( $e['sourceLabel'] ?? '' ) ) : '';
			if ( '' === $label || isset( $out[ $label ] ) ) {
				continue;
			}
			$url = (string) ( $e['sourceUrl'] ?? '' );
			$host = strtolower( (string) parse_url( $url, PHP_URL_HOST ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Pure function, also used without WordPress.
			if ( ! preg_match( '#^https://#i', $url ) || preg_match( '/(^|\.)(amazon\.[a-z.]+|amzn\.(to|eu))$/', $host ) ) {
				$url = '';
			}
			$out[ $label ] = array(
				'label' => $label,
				'url'   => $url,
			);
		}
		return array_values( $out );
	}

	/**
	 * Badge einer Karte: „Kompatibel laut <Quelle>“ (erste Quelle), '' ohne Beleg.
	 *
	 * @param mixed $evidence compatibilityEvidence[].
	 */
	public static function badge( $evidence ): string {
		$sources = self::sources( $evidence );
		if ( ! $sources ) {
			return '';
		}
		/* translators: %s: source of the compatibility information, e.g. Zigbee2MQTT device list */
		return sprintf( __( 'Compatible according to %s', 'affilinode' ), $sources[0]['label'] );
	}

	/** Urteil der API: yes|no|unknown (alles andere = unknown). */
	public static function verdict( $raw ): string {
		return in_array( $raw, array( 'yes', 'no', 'unknown' ), true ) ? (string) $raw : 'unknown';
	}

	/**
	 * Überschrift des Urteils.
	 *
	 * @param string $verdict verdict().
	 * @param string $system  Name des Systems.
	 */
	public static function verdict_title( string $verdict, string $system ): string {
		return match ( $verdict ) {
			/* translators: %s: system, e.g. Zigbee2MQTT */
			'yes'   => sprintf( __( 'Yes, compatible with %s', 'affilinode' ), $system ),
			/* translators: %s: system, e.g. Zigbee2MQTT */
			'no'    => sprintf( __( 'No, not compatible with %s', 'affilinode' ), $system ),
			/* translators: %s: system, e.g. Zigbee2MQTT */
			default => sprintf( __( 'Unknown whether it works with %s', 'affilinode' ), $system ),
		};
	}

	/**
	 * Seitenknöpfe wie bei der Produktsuche.
	 *
	 * @return int[]
	 */
	public static function pages( int $current, int $total ): array {
		return Search::pages( $current, min( $total, self::LIMITS['pages'] ) );
	}

	/**
	 * Fremde Adress-Parameter (WPML ?lang=, ?page_id= …) als versteckte Felder – ohne acc_* und acs_*.
	 *
	 * @param array<string, mixed> $params $_GET.
	 * @return array<string, string>
	 */
	public static function keep( array $params ): array {
		$out = array();
		foreach ( Search::keep( $params ) as $key => $value ) {
			if ( ! str_starts_with( (string) $key, self::PARAM ) ) {
				$out[ $key ] = $value;
			}
		}
		return $out;
	}
}
