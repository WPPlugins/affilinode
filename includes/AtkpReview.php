<?php
/**
 * Migration vom Affiliate Toolkit: eigene Bewertung eines Produkts (Testnote, Testergebnis, Testdatum, Vor- und
 * Nachteile, Badge, Rezensionstext) → Testbewertung von affilinode (Rating.php, @ac/shared reviews.ts).
 *
 * Reine Funktionen ohne WordPress-Aufrufe (bin/atkp-migration-test.php). Gelesen werden nur die Schlüssel aus META.
 *
 * Das Format der ATKP-Felder (am Quelltext des Starter-Pakets geprüft):
 *   _testresult  Zahl 1–5 (1 = bester Wert, die Texte „sehr gut“ … stellt der Betreiber in den Einstellungen ein)
 *   _testrating  freier Text, nur zur Anzeige („1,5“, „92%“, „8,5/10“)
 *   _testdate    freier Text, nur zur Anzeige
 *   _predicate   0/leer oder 1–3; der Text steht in den Optionen ATKP_predicate1_text … 3 (Standard: Winner, Price Tip,
 *                Custom)
 *   _pro, _contra  eine Zeile je Punkt
 *   _reviewtext  Text (das Starter-Paket zeigt ihn nicht an)
 *
 * Grundsatz: Nur übernehmen, was ohne Raten abbildbar ist. Eine Note wird nur gespeichert, wenn Skala und Wert
 * eindeutig sind – ohne Angabe der Skala muss das Testergebnis (1–5) zur Stufe passen, die affilinode aus der Note
 * ableitet. Alles andere wird gezählt (notes) und in der Umzugsseite genannt, nichts verschwindet stillschweigend.
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class AtkpReview {

	/** Einzige gelesene Produkt-Meta-Schlüssel dieser Klasse. */
	public const META = array(
		'atkp_product_pro',
		'atkp_product_contra',
		'atkp_product_testrating',
		'atkp_product_testresult',
		'atkp_product_testdate',
		'atkp_product_predicate',
		'atkp_product_reviewtext',
	);

	/** Grenzen wie auf dem Server (setTextsRequest, REVIEW_LIMITS). */
	public const MAX_LINES   = 10;
	public const MAX_LINE    = 500;
	public const MAX_BADGE   = 60;
	public const MAX_SUMMARY = 1000;

	/** Skalen in der Reihenfolge, in der eine ungenannte Skala angenommen wird (deutscher Markt: Schulnote zuerst). */
	public const SCALES = array( 'grade', 'stars5', 'points10', 'points100' );

	/** Zähler der Hinweise (Schlüssel von notes). */
	public const NOTES = array(
		'reviews',
		'reviewRatingMissing',
		'reviewRatingUnclear',
		'reviewScaleAssumed',
		'reviewLevelDiffers',
		'reviewTextLong',
		'reviewOnlyText',
		'linesCut',
	);

	/**
	 * Badge-Texte, die der Betreiber in den Einstellungen des Affiliate Toolkit eingetragen hat (Optionen
	 * ATKP_predicate1_text … 3_text, leer = Standard).
	 *
	 * @return array<int, string>
	 */
	public static function options(): array {
		$out = array();
		for ( $level = 1; $level <= 3; $level++ ) {
			$value = function_exists( 'get_option' ) ? get_option( 'ATKP_predicate' . $level . '_text', '' ) : '';
			if ( is_string( $value ) && '' !== trim( $value ) ) {
				$out[ $level ] = $value;
			}
		}
		return $out;
	}

	/**
	 * Standardtexte der Badge-Stufen (ATKP: Winner, Price Tip, Custom), wenn der Betreiber nichts eingestellt hat.
	 *
	 * @return array<int, string>
	 */
	public static function default_badges( string $locale ): array {
		return str_starts_with( strtolower( $locale ), 'de' )
			? array( 1 => 'Testsieger', 2 => 'Preistipp', 3 => 'Empfehlung' )
			: array( 1 => 'Winner', 2 => 'Price tip', 3 => 'Recommended' );
	}

	/**
	 * Zeilen eines Feldes (Vor- bzw. Nachteile): ohne Markup, ohne leere und doppelte Zeilen. Mehr als MAX_LINES
	 * Punkte bzw. Zeilen über MAX_LINE Zeichen werden gekürzt (cut = true).
	 *
	 * @return array{lines: string[], cut: bool}
	 */
	public static function lines( string $raw ): array {
		$out = array();
		$cut = false;
		foreach ( preg_split( '/\R/u', $raw ) ?: array() as $line ) {
			$line = self::plain( $line );
			if ( '' === $line || in_array( $line, $out, true ) ) {
				continue;
			}
			if ( self::length( $line ) > self::MAX_LINE ) {
				$line = self::cut( $line, self::MAX_LINE );
				$cut  = true;
			}
			if ( count( $out ) >= self::MAX_LINES ) {
				$cut = true;
				break;
			}
			$out[] = $line;
		}
		return array(
			'lines' => $out,
			'cut'   => $cut,
		);
	}

	/**
	 * Note aus dem freien Text von _testrating.
	 *
	 * Erkannt werden „1,5“, „1.5 (gut)“, „Note 1,3“, „8,5/10“, „4,5 von 5“ und „92%“. Eine Angabe mit Höchstwert (/5, /10,
	 * /100, %) nennt die Skala selbst; 6 als Höchstwert ist die Schulnote. Ohne Höchstwert bestimmt $level (Testergebnis
	 * 1–5): Es wird die Skala genommen, deren Stufe zum Testergebnis passt. Ohne Testergebnis ist die Skala nicht
	 * erkennbar (außer bei Werten über 10, die nur 0–100 sein können).
	 *
	 * @param int $level Testergebnis 1–5, 0 = keines.
	 * @return array{scale: ?string, score: ?float, issue: ?string, assumed: bool, differs: bool} issue: missing (keine Zahl)
	 *                                                                                            · unclear (Skala nicht eindeutig, Wert passt nicht)
	 */
	public static function score( string $raw, int $level ): array {
		$none = array(
			'scale'   => null,
			'score'   => null,
			'issue'   => null,
			'assumed' => false,
			'differs' => false,
		);
		$text = trim( html_entity_decode( wp_strip_all_tags( $raw ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		if ( '' === $text ) {
			return array( 'issue' => 'missing' ) + $none;
		}
		$text = str_replace( array( "\u{00A0}", "\u{2009}" ), ' ', $text );
		$num  = '(\d{1,3}(?:[.,]\d{1,2})?)';
		$value = null;
		$scale = null;
		if ( preg_match( '/(?<!\d)(?<!\d[.,])' . $num . '\s*(?:\/|von|of|out of)\s*(\d{1,3})(?!\d|[.,]\d)/iu', $text, $m ) ) {
			$value = Rating::parse_number( $m[1] );
			$scale = match ( (int) $m[2] ) {
				5       => 'stars5',
				6       => 'grade',
				10      => 'points10',
				100     => 'points100',
				default => null,
			};
			if ( null === $scale ) {
				return array( 'issue' => 'unclear' ) + $none;
			}
		} elseif ( preg_match( '/(?<!\d)(?<!\d[.,])' . $num . '\s*(?:%|Prozent|Punkte|points)/iu', $text, $m ) ) {
			$value = Rating::parse_number( $m[1] );
			$scale = preg_match( '/Punkte|points/iu', $text ) && null !== $value && $value <= 10 ? 'points10' : 'points100';
		} elseif ( preg_match( '/(?<!\d)(?<!\d[.,])' . $num . '(?!\d|[.,]\d)/u', $text, $m ) ) {
			$value = Rating::parse_number( $m[1] );
		}
		if ( null === $value ) {
			return array( 'issue' => 'missing' ) + $none;
		}

		if ( null !== $scale ) {
			if ( ! Rating::valid( $scale, $value ) ) {
				return array( 'issue' => 'unclear' ) + $none;
			}
			$differs = $level > 0 && Rating::level( Rating::normalize( $scale, $value ) ) !== $level;
			return array(
				'scale'   => $scale,
				'score'   => $value,
				'issue'   => null,
				'assumed' => false,
				'differs' => $differs,
			);
		}

		// Ohne Höchstwert: über 10 kann es nur 0–100 sein
		if ( $value > 10 ) {
			return Rating::valid( 'points100', $value )
				? array(
					'scale'   => 'points100',
					'score'   => $value,
					'issue'   => null,
					'assumed' => false,
					'differs' => $level > 0 && Rating::level( Rating::normalize( 'points100', $value ) ) !== $level,
				)
				: array( 'issue' => 'unclear' ) + $none;
		}
		if ( $level < 1 || $level > 5 ) {
			return array( 'issue' => 'unclear' ) + $none;
		}
		$fits = array();
		foreach ( self::SCALES as $candidate ) {
			if ( Rating::valid( $candidate, $value ) && Rating::level( Rating::normalize( $candidate, $value ) ) === $level ) {
				$fits[] = $candidate;
			}
		}
		if ( ! $fits ) {
			return array( 'issue' => 'unclear' ) + $none;
		}
		return array(
			'scale'   => $fits[0],
			'score'   => $value,
			'issue'   => null,
			'assumed' => count( $fits ) > 1,
			'differs' => false,
		);
	}

	/**
	 * Testdatum (YYYY-MM-DD) aus dem freien Text; nur eindeutige Schreibweisen (2026-10-01, 1.10.2026, 01.10.26).
	 */
	public static function date( string $raw ): ?string {
		$raw = trim( $raw );
		if ( preg_match( '/^(\d{4})-(\d{1,2})-(\d{1,2})(?:[ T].*)?$/', $raw, $m ) ) {
			[ , $y, $mo, $d ] = $m;
		} elseif ( preg_match( '/^(\d{1,2})\.\s?(\d{1,2})\.\s?(\d{4}|\d{2})$/', $raw, $m ) ) {
			[ , $d, $mo, $y ] = $m;
			$y                = 2 === strlen( $y ) ? '20' . $y : $y;
		} else {
			return null;
		}
		return checkdate( (int) $mo, (int) $d, (int) $y ) && (int) $y >= 1990 && (int) $y <= 2100
			? sprintf( '%04d-%02d-%02d', (int) $y, (int) $mo, (int) $d )
			: null;
	}

	/**
	 * Badge-Text zur Stufe (_predicate 1–3). $options sind die Texte aus den ATKP-Einstellungen (Stufe → Text, leer =
	 * Standard), $locale bestimmt die Standardtexte.
	 *
	 * @param array<int, string> $options Stufe → Text.
	 */
	public static function badge( string $predicate, array $options, string $locale ): string {
		$level = (int) $predicate;
		if ( $level < 1 || $level > 3 ) {
			return '';
		}
		$text = self::plain( (string) ( $options[ $level ] ?? '' ) );
		$text = '' !== $text ? $text : self::default_badges( $locale )[ $level ];
		return self::length( $text ) > self::MAX_BADGE ? self::cut( $text, self::MAX_BADGE ) : $text;
	}

	/**
	 * Alles zu einem Produkt: der Eintrag review der Nutzlast (oder null) und die Hinweise.
	 *
	 * review: scale/score (nur zusammen), testedAt, summary, pros, cons, badge. Texte (pros, cons, badge) gehen auch ohne
	 * Note mit; Testdatum und Zusammenfassung brauchen eine Note.
	 *
	 * @param array<string, mixed> $meta    Meta-Schlüssel → Wert (nur META).
	 * @param array<int, string>   $options Badge-Texte der ATKP-Einstellungen (Stufe → Text).
	 * @return array{review: ?array<string, mixed>, notes: array<string, int>}
	 */
	public static function build( array $meta, array $options, string $locale ): array {
		$meta  = array_intersect_key( $meta, array_flip( self::META ) );
		$get   = static fn( string $key ): string => is_scalar( $meta[ $key ] ?? null ) ? trim( (string) $meta[ $key ] ) : '';
		$notes = array_fill_keys( self::NOTES, 0 );

		$pros = self::lines( $get( 'atkp_product_pro' ) );
		$cons = self::lines( $get( 'atkp_product_contra' ) );
		if ( $pros['cut'] || $cons['cut'] ) {
			$notes['linesCut'] = 1;
		}
		$badge = self::badge( $get( 'atkp_product_predicate' ), $options, $locale );

		$level = (int) $get( 'atkp_product_testresult' );
		$level = $level >= 1 && $level <= 5 ? $level : 0;
		$rating_raw = $get( 'atkp_product_testrating' );
		$review     = array();
		$has_rating = $level > 0 || '' !== $rating_raw;
		if ( $has_rating ) {
			if ( '' === $rating_raw ) {
				// Nur das Testergebnis (1–5): die Note selbst fehlt, ein Wert würde erfunden
				$notes['reviewRatingMissing'] = 1;
			} else {
				$score = self::score( $rating_raw, $level );
				if ( null !== $score['scale'] && null !== $score['score'] ) {
					$review['scale'] = $score['scale'];
					$review['score'] = $score['score'];
					$notes['reviews'] = 1;
					if ( $score['assumed'] ) {
						$notes['reviewScaleAssumed'] = 1;
					}
					if ( $score['differs'] ) {
						$notes['reviewLevelDiffers'] = 1;
					}
				} elseif ( 'missing' === $score['issue'] ) {
					$notes['reviewRatingMissing'] = 1;
				} else {
					$notes['reviewRatingUnclear'] = 1;
				}
			}
		}
		if ( isset( $review['score'] ) ) {
			$date = self::date( $get( 'atkp_product_testdate' ) );
			if ( null !== $date ) {
				$review['testedAt'] = $date;
			}
			$text = self::plain( $get( 'atkp_product_reviewtext' ) );
			if ( '' !== $text ) {
				if ( self::length( $text ) > self::MAX_SUMMARY ) {
					$notes['reviewTextLong'] = 1;
				} else {
					$review['summary'] = $text;
				}
			}
		} elseif ( '' !== self::plain( $get( 'atkp_product_reviewtext' ) ) ) {
			$notes['reviewOnlyText'] = 1;
		}
		if ( $pros['lines'] ) {
			$review['pros'] = $pros['lines'];
		}
		if ( $cons['lines'] ) {
			$review['cons'] = $cons['lines'];
		}
		if ( '' !== $badge ) {
			$review['badge'] = $badge;
		}
		return array(
			'review' => $review ?: null,
			'notes'  => $notes,
		);
	}

	/**
	 * Hinweiszähler addieren.
	 *
	 * @param array<string, int> $total Bisherige Summe.
	 * @param array<string, int> $notes Hinweise eines Produkts.
	 * @return array<string, int>
	 */
	public static function add_notes( array $total, array $notes ): array {
		foreach ( self::NOTES as $key ) {
			$total[ $key ] = (int) ( $total[ $key ] ?? 0 ) + (int) ( $notes[ $key ] ?? 0 );
		}
		return $total;
	}

	/** Text ohne Markup, Zeilenumbrüche und doppelte Leerzeichen. */
	private static function plain( string $text ): string {
		$text = html_entity_decode( wp_strip_all_tags( $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		return trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
	}

	private static function length( string $text ): int {
		return function_exists( 'mb_strlen' ) ? mb_strlen( $text ) : (int) preg_match_all( '/./us', $text );
	}

	private static function cut( string $text, int $max ): string {
		return function_exists( 'mb_substr' ) ? trim( mb_substr( $text, 0, $max ) ) : ( preg_match( '/^.{0,' . $max . '}/us', $text, $m ) ? trim( $m[0] ) : '' );
	}
}
