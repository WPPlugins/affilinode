<?php
/**
 * Reise-Boxen – [affilinode_packing id="…"] (Packliste) und [affilinode_trip_plan id="…"] (Reiseplan) (Hilfen).
 *
 * Packliste und Reiseplan legst du im affilinode-Dashboard an und rufst sie mit ihrem Kürzel ab (a–z, 0–9, einzelne
 * Bindestriche). Die Public API liefert die Einträge fertig nach Klima und Jahreszeit bzw. die Bausteine eines Plans
 * samt Link-Vorlagen der Partner. Hier stehen die reinen Helfer (testbar in bin/travel-test.php): Kürzel prüfen,
 * Auswahl aus Attribut und Adresse, Zeiträume und Partnerlinks – dieselben Regeln wie fillTripLink und tripLegDates in
 * @ac/shared. Die Darstellung steht in Boxes\PackingBox, Boxes\TripPlanBox und den Templates packing.php, trip-plan.php.
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class Travel {

	/** Klimas und Jahreszeiten, die eine Packliste unterscheidet (PACKING_CLIMATES, PACKING_SEASONS in @ac/shared). */
	public const CLIMATES = array( 'hot', 'warm', 'mild', 'cold', 'freezing', 'rainy' );
	public const SEASONS  = array( 'spring', 'summer', 'autumn', 'winter' );

	/** Gruppen der Einträge in der Reihenfolge der Anzeige (PACKING_GROUPS). */
	public const GROUPS = array( 'documents', 'clothing', 'footwear', 'toiletries', 'health', 'electronics', 'gear', 'kids', 'other' );

	/** Arten der Bausteine eines Reiseplans (TRIP_LEG_KINDS). */
	public const LEG_KINDS = array( 'flight', 'hotel', 'train', 'bus', 'car', 'ferry', 'activity', 'insurance', 'other' );

	/** Längstes Kürzel (TRAVEL_CODE_MAX). */
	public const CODE_MAX = 60;

	/** Adress-Parameter der Auswahl: welche Box (Kürzel), Klima, Jahreszeit bzw. Zeitraum (Nummer ab 0). */
	public const PARAM_BOX     = 'affilinode_box';
	public const PARAM_CLIMATE = 'affilinode_climate';
	public const PARAM_SEASON  = 'affilinode_season';
	public const PARAM_PERIOD  = 'affilinode_period';

	/** Höchstens so viele Einträge einer Packliste zeigen die Produktvorschläge (Schutz vor sehr langen Seiten). */
	public const PRODUCTS_MAX = 60;

	/** Kürzel aus dem Attribut id: klein geschrieben, nur a–z, 0–9 und einzelne Bindestriche; sonst ''. */
	public static function code( string $raw ): string {
		$code = strtolower( trim( $raw ) );
		return strlen( $code ) <= self::CODE_MAX && (bool) preg_match( '/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $code ) ? $code : '';
	}

	/** Klima aus Attribut oder Adresse; Unbekanntes wird ''. */
	public static function climate( string $raw ): string {
		$raw = strtolower( trim( $raw ) );
		return in_array( $raw, self::CLIMATES, true ) ? $raw : '';
	}

	/** Jahreszeit aus Attribut oder Adresse; Unbekanntes wird ''. */
	public static function season( string $raw ): string {
		$raw = strtolower( trim( $raw ) );
		return in_array( $raw, self::SEASONS, true ) ? $raw : '';
	}

	/**
	 * Gewählte Auswahl einer Packliste: Die Adresse (Parameter der Box) hat Vorrang vor den Attributen climate und
	 * season, gilt aber nur für die Box mit diesem Kürzel – andere Boxen der Seite bleiben unberührt.
	 *
	 * @param array<string, mixed> $params $_GET.
	 * @param array                $a      Attribute (climate, season).
	 * @return array{climate: string, season: string, from_url: bool}
	 */
	public static function selection( string $code, array $params, array $a ): array {
		$mine = $code === self::param( $params, self::PARAM_BOX );
		$url  = $mine && ( array_key_exists( self::PARAM_CLIMATE, $params ) || array_key_exists( self::PARAM_SEASON, $params ) );
		return array(
			'climate'  => $url ? self::climate( self::param( $params, self::PARAM_CLIMATE ) ) : self::climate( (string) ( $a['climate'] ?? '' ) ),
			'season'   => $url ? self::season( self::param( $params, self::PARAM_SEASON ) ) : self::season( (string) ( $a['season'] ?? '' ) ),
			'from_url' => $url,
		);
	}

	/**
	 * Gewählter Zeitraum eines Reiseplans (Nummer ab 0): aus der Adresse, wenn sie diese Box meint, sonst der erste.
	 *
	 * @param array<string, mixed> $params $_GET.
	 */
	public static function period( string $code, array $params, int $count ): int {
		if ( $code !== self::param( $params, self::PARAM_BOX ) ) {
			return 0;
		}
		$n = (int) self::param( $params, self::PARAM_PERIOD );
		return $n >= 0 && $n < $count ? $n : 0;
	}

	/**
	 * Fremde Parameter der Adresse, die beim Absenden der Auswahl erhalten bleiben (ohne die der Reise-Boxen).
	 *
	 * @param array<string, mixed> $params $_GET.
	 * @return array<string, string>
	 */
	public static function keep( array $params ): array {
		$out = array();
		foreach ( $params as $key => $value ) {
			$key = (string) $key;
			if ( in_array( $key, array( self::PARAM_BOX, self::PARAM_CLIMATE, self::PARAM_SEASON, self::PARAM_PERIOD ), true ) || ! is_scalar( $value ) || ! preg_match( '/^[A-Za-z0-9_-]{1,40}$/', $key ) || count( $out ) >= 10 ) {
				continue;
			}
			$text        = trim( (string) preg_replace( '/[\x00-\x1F\x7F]+/', ' ', (string) $value ) );
			$out[ $key ] = function_exists( 'mb_substr' ) ? mb_substr( $text, 0, 200 ) : substr( $text, 0, 200 );
		}
		return $out;
	}

	/**
	 * Anfrage an GET /v1/packing-lists/:code: nur gesetzte Angaben (ohne Auswahl gilt die Voreinstellung der Liste).
	 *
	 * @return array<string, string>
	 */
	public static function packing_query( string $climate, string $season ): array {
		return array_filter(
			array(
				'climate' => self::climate( $climate ),
				'season'  => self::season( $season ),
			),
			static fn( string $v ): bool => '' !== $v
		);
	}

	/** Schlüssel des Textes zu einem Wert, z. B. ( 'pkClimate', 'hot' ) => pkClimateHot. */
	public static function text_key( string $prefix, string $value ): string {
		return $prefix . ucfirst( strtolower( (string) preg_replace( '/[^a-z]/i', '', $value ) ) );
	}

	/**
	 * Einträge einer Packliste nach Gruppen (Reihenfolge der API, Unbekanntes wird „other“) – nur Gruppen mit Einträgen.
	 *
	 * @param array $groups groups der API: [ { group, items: [ { id, label, note, required, productIds } ] } ].
	 * @return array<int, array{group: string, items: array<int, array>}>
	 */
	public static function groups( array $groups ): array {
		$out = array();
		foreach ( $groups as $group ) {
			if ( ! is_array( $group ) ) {
				continue;
			}
			$name  = in_array( (string) ( $group['group'] ?? '' ), self::GROUPS, true ) ? (string) $group['group'] : 'other';
			$items = array();
			foreach ( (array) ( $group['items'] ?? array() ) as $item ) {
				if ( ! is_array( $item ) || '' === trim( (string) ( $item['label'] ?? '' ) ) ) {
					continue;
				}
				$items[] = array(
					'label'       => trim( (string) $item['label'] ),
					'note'        => trim( (string) ( $item['note'] ?? '' ) ),
					'required'    => ! empty( $item['required'] ),
					'product_ids' => array_values( array_filter( array_map( 'strval', (array) ( $item['productIds'] ?? array() ) ) ) ),
				);
			}
			if ( $items ) {
				$out[] = array(
					'group' => $name,
					'items' => $items,
				);
			}
		}
		return $out;
	}

	/** Zentrale Produkt-IDs aller Einträge in der Reihenfolge des ersten Auftretens, höchstens PRODUCTS_MAX. */
	public static function product_ids( array $groups ): array {
		$ids = array();
		foreach ( $groups as $group ) {
			foreach ( (array) ( $group['items'] ?? array() ) as $item ) {
				foreach ( (array) ( $item['product_ids'] ?? array() ) as $id ) {
					$ids[ (string) $id ] = true;
				}
			}
		}
		return array_slice( array_keys( $ids ), 0, self::PRODUCTS_MAX );
	}

	// ─── Reiseplan ───────────────────────────────────────────────────────────

	/** Datum plus Tage (JJJJ-MM-TT, UTC – ohne Zeitzonen-Sprünge), wie addIsoDays in @ac/shared. */
	public static function add_days( string $iso, int $days ): string {
		$date = \DateTimeImmutable::createFromFormat( '!Y-m-d', $iso, new \DateTimeZone( 'UTC' ) );
		if ( false === $date ) {
			return $iso;
		}
		return $date->modify( ( $days >= 0 ? '+' : '' ) . $days . ' days' )->format( 'Y-m-d' );
	}

	/**
	 * Beginn und Ende eines Bausteins im gewählten Zeitraum, wie tripLegDates in @ac/shared: Beginn = Start + Tag der
	 * Reise; Ende = Beginn + Nächte, ohne Nächte derselbe Tag. `beyond`: liegt nach dem Ende der Reise.
	 *
	 * @param array{start: string, end: string} $period Zeitraum.
	 * @param array                             $leg    Baustein (dayOffset, nights).
	 * @return array{start: string, end: string, beyond: bool}
	 */
	public static function leg_dates( array $period, array $leg ): array {
		$start  = self::add_days( (string) $period['start'], (int) ( $leg['dayOffset'] ?? 0 ) );
		$nights = (int) ( $leg['nights'] ?? 0 );
		$end    = $nights > 0 ? self::add_days( $start, $nights ) : $start;
		return array(
			'start'  => $start,
			'end'    => $end,
			'beyond' => $end > (string) $period['end'] || $start > (string) $period['end'],
		);
	}

	/**
	 * Link-Vorlage des Partners füllen, wie fillTripLink in @ac/shared: Die Werte kommen URL-kodiert in die Platzhalter
	 * {from} {to} {start} {end} {nights} {travelers}; fehlende Werte werden leer. Nur https-Adressen werden Links.
	 * (rawurlencode kodiert zusätzlich ! ' ( ) * – für den Partner dasselbe Ziel, aber nie ein Anführungszeichen im Link.)
	 *
	 * @param array<string, string> $values Name => Wert.
	 */
	public static function fill_link( string $template, array $values ): string {
		$url = (string) preg_replace_callback(
			'/\{([a-z]+)\}/',
			static fn( array $m ): string => rawurlencode( (string) ( $values[ $m[1] ] ?? '' ) ),
			$template
		);
		return Facts::https_url( $url );
	}

	/**
	 * Zeiträume des Plans in der Form der API prüfen (nur gültige Daten).
	 *
	 * @return array<int, array{label: string, start: string, end: string}>
	 */
	public static function periods( array $periods ): array {
		$out = array();
		foreach ( $periods as $period ) {
			if ( ! is_array( $period ) ) {
				continue;
			}
			$start = (string) ( $period['start'] ?? '' );
			$end   = (string) ( $period['end'] ?? '' );
			if ( self::is_date( $start ) && self::is_date( $end ) && $end >= $start ) {
				$out[] = array(
					'label' => trim( (string) ( $period['label'] ?? '' ) ),
					'start' => $start,
					'end'   => $end,
				);
			}
		}
		return $out;
	}

	/** Ist es ein gültiges Datum JJJJ-MM-TT? */
	public static function is_date( string $iso ): bool {
		return (bool) preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $iso, $m ) && checkdate( (int) $m[2], (int) $m[3], (int) $m[1] );
	}

	/** Wert eines Adress-Parameters als einfacher Text (Arrays und Sonderzeichen fallen weg). */
	private static function param( array $params, string $key ): string {
		$value = $params[ $key ] ?? '';
		return is_scalar( $value ) ? strtolower( trim( (string) preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $value ) ) ) : '';
	}
}
