<?php
/**
 * Fakten-Boxen – [affilinode_software], [affilinode_support], [affilinode_buytime] und [affilinode_seals] (Hilfen).
 *
 * Software-Steckbrief, „Bis wann gibt es Updates?“, „Jetzt kaufen oder warten?“ und Siegel zeigen Angaben zu einem
 * Produkt, keine Angebote. Die Public API liefert fertige Anzeigewerte und die Texte der Box in der Sprache der Anfrage
 * (`texts`); hier stehen die reinen Helfer (testbar in bin/facts-test.php): Überschrift, Platzhalter in Texten
 * ersetzen, Mehrzahlformen, https-Links, Datum und der Satz zu einer Support-Zusage. Die Darstellung steht in
 * Boxes\FactsBox und den Templates software.php, support.php, buytime.php und seals.php.
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class Facts {

	/** Stufen einer Support-Zusage, streng nach mild (wie SUPPORT_STAGES in @ac/shared). */
	public const SUPPORT_STAGES = array( 'ended', 'ending', 'limited', 'ok' );

	/** Einordnungen des Kaufzeitpunkts. */
	public const BUYTIME_LEVELS = array( 'low', 'normal', 'high', 'stable' );

	/** Gruppen der Siegel in der Reihenfolge der Anzeige. */
	public const SEAL_GROUPS = array( 'eco', 'safety', 'ecosystem', 'conformity' );

	/**
	 * Überschrift: eigener Text, sonst die Standardüberschrift der Box (aus den Texten der API).
	 *
	 * @return array{title: string, show: bool} show = false bei title="0" (nur ein aria-label bleibt).
	 */
	public static function heading( string $custom, string $default ): array {
		$custom = trim( $custom );
		if ( '0' === $custom ) {
			return array(
				'title' => $default,
				'show'  => false,
			);
		}
		return array(
			'title' => '' !== $custom && '1' !== $custom ? $custom : $default,
			'show'  => true,
		);
	}

	/** Ebene der Überschrift: 3 oder 2. */
	public static function level( string $raw ): int {
		return '3' === trim( $raw ) ? 3 : 2;
	}

	/** Text zu einem Schlüssel der `texts` der API; bei Mehrzahlformen die erste. */
	public static function text( array $texts, string $key, string $fallback = '' ): string {
		$value = $texts[ $key ] ?? null;
		if ( is_array( $value ) ) {
			$value = reset( $value );
		}
		return is_string( $value ) && '' !== $value ? $value : $fallback;
	}

	/**
	 * {name} in einem Text ersetzen; unbekannte Platzhalter werden leer.
	 *
	 * @param array<string, scalar> $values Name => Wert.
	 */
	public static function fill( string $template, array $values ): string {
		return (string) preg_replace_callback(
			'/\{([a-zA-Z]+)\}/',
			static fn( array $m ): string => isset( $values[ $m[1] ] ) ? (string) $values[ $m[1] ] : '',
			$template
		);
	}

	/**
	 * Mehrzahlform wählen (Singular nur bei genau 1) und füllen; {n} ist die Zahl.
	 *
	 * @param mixed                 $forms  Zwei Formen aus den `texts`, oder ein einzelner Text.
	 * @param array<string, scalar> $values Weitere Platzhalter.
	 */
	public static function plural( $forms, int $n, array $values = array() ): string {
		$forms = is_array( $forms ) ? array_values( $forms ) : array( (string) $forms );
		$text  = (string) ( $forms[ 1 === $n ? 0 : 1 ] ?? $forms[0] ?? '' );
		return self::fill( $text, $values + array( 'n' => number_format_i18n( $n ) ) );
	}

	/** Nur https-Adressen werden zu Links (nie javascript:, data: oder http:); sonst ''. */
	public static function https_url( $url ): string {
		$url = trim( (string) $url );
		return (bool) preg_match( '#^https://[^\s<>"\']+$#i', $url ) ? $url : '';
	}

	/** Datum JJJJ-MM-TT im Datumsformat der Website (UTC, ohne Zeitzonen-Sprung); bei Unlesbarem der Rohwert. */
	public static function date_text( string $iso ): string {
		if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $iso, $m ) || ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
			return $iso;
		}
		$time = gmmktime( 12, 0, 0, (int) $m[2], (int) $m[3], (int) $m[1] );
		return wp_date( (string) get_option( 'date_format' ), $time, new \DateTimeZone( 'UTC' ) );
	}

	/**
	 * Satz zu einer Support-Zusage: Restzeit in Monaten bzw. Jahren, immer mit dem Datum der Zusage.
	 *
	 * @param array $item  Eintrag aus support.items (value, stage, months).
	 * @param array $texts `texts` der API.
	 */
	public static function support_sentence( array $item, array $texts ): string {
		$date   = (string) ( $item['value'] ?? '' );
		$months = (int) ( $item['months'] ?? 0 );
		switch ( (string) ( $item['stage'] ?? '' ) ) {
			case 'ended':
				return self::fill( self::text( $texts, 'spEnded' ), array( 'date' => $date ) );
			case 'ending':
				return 0 === $months
					? self::fill( self::text( $texts, 'spEndingNow' ), array( 'date' => $date ) )
					: self::plural( $texts['spEnding'] ?? '', $months, array( 'date' => $date ) );
			case 'limited':
				return self::plural( $texts['spLimited'] ?? '', $months, array( 'date' => $date ) );
			default:
				return self::fill( self::text( $texts, 'spOk' ), array( 'n' => intdiv( max( 0, $months ), 12 ), 'date' => $date ) );
		}
	}

	/** Schlüssel des Textes für die Plakette einer Stufe (spBadge…). */
	public static function support_badge( string $stage ): string {
		return match ( $stage ) {
			'ended' => 'spBadgeEnded',
			'ending' => 'spBadgeEnding',
			'limited' => 'spBadgeLimited',
			default => 'spBadgeOk',
		};
	}

	/**
	 * Schlüssel der Texte für Plakette und Satz einer Einordnung des Kaufzeitpunkts.
	 *
	 * @return array{0: string, 1: string}
	 */
	public static function buytime_keys( string $level ): array {
		return match ( $level ) {
			'low' => array( 'btBadgeLow', 'btLow' ),
			'high' => array( 'btBadgeHigh', 'btHigh' ),
			'stable' => array( 'btBadgeStable', 'btStable' ),
			default => array( 'btBadgeNormal', 'btNormal' ),
		};
	}

	/** Schlüssel der Überschrift einer Siegel-Gruppe (slGroup…). */
	public static function seal_group_key( string $group ): string {
		return 'slGroup' . ucfirst( $group );
	}

	/** Lage des aktuellen Preises (0–100) für die Anzeige: mindestens 2 %, höchstens 100 %. */
	public static function meter( $position ): int {
		return (int) max( 2, min( 100, round( (float) $position ) ) );
	}

	/**
	 * Beschriftung der Links eines Software-Steckbriefs.
	 *
	 * @return array<string, string> Art => Schlüssel des Textes.
	 */
	public static function software_link_keys(): array {
		return array(
			'official'  => 'swOfficial',
			'changelog' => 'swChangelog',
			'source'    => 'swSource',
		);
	}
}
