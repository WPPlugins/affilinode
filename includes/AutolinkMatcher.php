<?php
/**
 * Erkennung der Begriffe für die automatische Verlinkung (Autolink.php) – reine Funktionen, ohne WordPress.
 *
 * Text und Begriffe werden gleich in Wörter zerlegt: Ein Wort ist eine Folge von Buchstaben, Ziffern und
 * Zusatzzeichen (Unicode, also auch Umlaute und ß), die Bindestrich, Apostroph, Unterstrich und Punkt
 * zusammenhalten, wenn danach wieder ein Buchstabe bzw. eine Ziffer folgt – „Smartphone-Hülle“, „WH-1000XM5“,
 * „2.0“ sind je ein Wort, ein angehängtes „+“ gehört dazu („S24+“). Ein Begriff passt nur auf ganze Wörter:
 * „Smartphone“ verlinkt weder in „Smartphonehülle“ noch in „Smartphone-Hülle“ (Komposita bleiben ganz), wohl aber
 * in „Smartphone, Tablet“ und „Smartphone/Tablet“. Zwischen den Wörtern eines Begriffs darf im Text nur Leerraum
 * stehen (auch geschütztes Leerzeichen), kein Satzzeichen.
 *
 * Die Begriffe liegen in einem Wort-Trie (vorab kompiliert, Schlüssel = gefaltetes Wort): Für jede Wortposition
 * im Text wird höchstens so weit abgestiegen, wie der längste Begriff Wörter hat – der Aufwand wächst mit der
 * Länge des Textes, kaum mit der Zahl der Begriffe. Gewinner ist der längste Begriff ab der frühesten Stelle;
 * danach geht es hinter ihm weiter (keine Überlappungen).
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class AutolinkMatcher {

	/** Ein Wort (siehe oben). Soft Hyphen (U+00AD) gehört zum Wort und fällt beim Falten weg. */
	private const WORD = '/[\p{L}\p{N}\p{M}\x{00AD}]+(?:[\-\x{2010}\x{2011}\'\x{2019}_.][\p{L}\p{N}\p{M}\x{00AD}]+)*\+*/u';

	/** Erlaubter Abstand zwischen den Wörtern eines Begriffs: Leerraum, geschütztes und schmales Leerzeichen. */
	private const GAP = '/^[\s\x{00A0}\x{202F}\x{2009}]+$/u';

	/** Schlüssel des Eintrags im Trie-Knoten (Wörter enthalten nie ein Nullbyte). */
	public const LEAF = "\0";

	/** Rangfolge der Quellen, wenn derselbe Begriff mehrfach vorkommt: eigene Schlagwörter vor Produkten vor Kategorien. */
	public const PRIORITY = array(
		'custom'   => 3,
		'product'  => 2,
		'category' => 1,
	);

	/**
	 * Wörter eines Textes mit Byte-Position.
	 *
	 * @return array<int, array{0: string, 1: int}> [Wort, Byte-Offset]
	 */
	public static function words( string $text ): array {
		if ( '' === $text || ! preg_match_all( self::WORD, $text, $m, PREG_OFFSET_CAPTURE ) ) {
			return array();
		}
		return $m[0];
	}

	/**
	 * Wort zum Vergleichen: ohne Soft Hyphen, Unicode-normalisiert (NFC, falls intl da ist), ohne Beachtung der
	 * Groß-/Kleinschreibung klein geschrieben.
	 */
	public static function fold( string $word, bool $case_sensitive = false ): string {
		$word = str_replace( "\u{00AD}", '', $word );
		if ( class_exists( '\Normalizer' ) && preg_match( '/[^\x00-\x7F]/', $word ) ) {
			$normalized = \Normalizer::normalize( $word, \Normalizer::FORM_C );
			$word       = is_string( $normalized ) ? $normalized : $word;
		}
		if ( $case_sensitive ) {
			return $word;
		}
		if ( function_exists( 'mb_strtolower' ) ) {
			return mb_strtolower( $word, 'UTF-8' );
		}
		$word = strtolower( $word );
		return preg_match( '/[^\x00-\x7F]/', $word ) ? strtr( $word, self::lower_map() ) : $word;
	}

	/** Länge in Zeichen (ohne mbstring über PCRE). */
	public static function length( string $text ): int {
		if ( function_exists( 'mb_strlen' ) ) {
			return mb_strlen( $text, 'UTF-8' );
		}
		return (int) preg_match_all( '/./su', $text );
	}

	/**
	 * Begriffe zu einem Trie kompilieren.
	 *
	 * Ein Eintrag: term (Begriff), source (custom|product|category), target (Zielschlüssel, z. B. „p:<ID>“). Gleicher
	 * Begriff mit gleichem Ziel zählt einmal; mit anderem Ziel gewinnt die höhere Quelle (PRIORITY), bei gleicher
	 * Quelle ist der Begriff mehrdeutig (Ziel -1: er wird erkannt, aber nicht verlinkt – so verlinkt auch kein
	 * kürzerer Begriff darin). Eigene Schlagwörter: das erste gewinnt. Ausgelassen werden Begriffe unter der
	 * Mindestlänge (in Zeichen, ohne Leerraum am Rand) und Begriffe ohne Buchstaben (reine Zahlen).
	 *
	 * @param array<int, array{term: string, source: string, target: string}> $entries Begriffe.
	 * @param array{case_sensitive?: bool, min_length?: int}                     $opt     Optionen.
	 * @return array{trie: array, targets: array<int, string>, terms: int, depth: int}
	 */
	public static function compile( array $entries, array $opt = array() ): array {
		$case    = ! empty( $opt['case_sensitive'] );
		$min     = max( 1, (int) ( $opt['min_length'] ?? 1 ) );
		$trie    = array();
		$targets = array();
		$ids     = array();
		$source  = array();
		$terms   = 0;
		$depth   = 0;
		foreach ( $entries as $entry ) {
			$term   = trim( (string) ( $entry['term'] ?? '' ) );
			$target = (string) ( $entry['target'] ?? '' );
			$prio   = self::PRIORITY[ (string) ( $entry['source'] ?? '' ) ] ?? 0;
			if ( '' === $term || '' === $target || self::length( $term ) < $min || ! preg_match( '/\p{L}/u', $term ) ) {
				continue;
			}
			$words = self::words( $term );
			if ( ! $words ) {
				continue;
			}
			$node = &$trie;
			foreach ( $words as $word ) {
				$key = self::fold( $word[0], $case );
				if ( ! isset( $node[ $key ] ) ) {
					$node[ $key ] = array();
				}
				$node = &$node[ $key ];
			}
			$id = $ids[ $target ] ??= array_push( $targets, $target ) - 1;
			if ( ! isset( $node[ self::LEAF ] ) ) {
				$node[ self::LEAF ]                       = $id;
				$source[ self::path( $words, $case ) ]    = $prio;
				$depth                                    = max( $depth, count( $words ) );
				++$terms;
			} else {
				$path = self::path( $words, $case );
				$was  = $source[ $path ] ?? 0;
				if ( $node[ self::LEAF ] !== $id && ( $prio > $was ) ) {
					$node[ self::LEAF ] = $id;
					$source[ $path ]    = $prio;
				} elseif ( $node[ self::LEAF ] !== $id && $prio === $was && self::PRIORITY['custom'] !== $prio ) {
					$node[ self::LEAF ] = -1;
				}
			}
			unset( $node );
		}
		return array(
			'trie'    => $trie,
			'targets' => $targets,
			'terms'   => $terms,
			'depth'   => $depth,
		);
	}

	/**
	 * Treffer in einem Text: früheste Stelle, längster Begriff, ohne Überlappung. Mehrdeutige Begriffe (Ziel -1)
	 * werden übersprungen, verbrauchen aber ihre Wörter.
	 *
	 * @param array $index compile().
	 * @return array<int, array{offset: int, length: int, target: string}> Byte-Offset und -Länge im Text.
	 */
	public static function scan( string $text, array $index, bool $case_sensitive = false ): array {
		if ( empty( $index['trie'] ) ) {
			return array();
		}
		$words = self::words( $text );
		$count = count( $words );
		$found = array();
		$keys  = array();
		for ( $i = 0; $i < $count; ) {
			$node = $index['trie'];
			$best = -1;
			$leaf = -1;
			for ( $j = $i; $j < $count; $j++ ) {
				if ( $j > $i ) {
					$end = $words[ $j - 1 ][1] + strlen( $words[ $j - 1 ][0] );
					if ( ! preg_match( self::GAP, substr( $text, $end, $words[ $j ][1] - $end ) ) ) {
						break;
					}
				}
				$key = $keys[ $j ] ??= self::fold( $words[ $j ][0], $case_sensitive );
				if ( ! isset( $node[ $key ] ) ) {
					break;
				}
				$node = $node[ $key ];
				if ( isset( $node[ self::LEAF ] ) ) {
					$best = $j;
					$leaf = (int) $node[ self::LEAF ];
				}
			}
			if ( $best < 0 ) {
				++$i;
				continue;
			}
			if ( $leaf >= 0 && isset( $index['targets'][ $leaf ] ) ) {
				$start   = $words[ $i ][1];
				$found[] = array(
					'offset' => $start,
					'length' => $words[ $best ][1] + strlen( $words[ $best ][0] ) - $start,
					'target' => $index['targets'][ $leaf ],
				);
			}
			$i = $best + 1;
		}
		return $found;
	}

	/**
	 * @param array<int, array{0: string, 1: int}> $words words().
	 */
	private static function path( array $words, bool $case ): string {
		return implode( ' ', array_map( static fn( array $w ): string => self::fold( $w[0], $case ), $words ) );
	}

	/**
	 * Großbuchstaben → Kleinbuchstaben für Latin-1, Latin Extended-A, Griechisch und Kyrillisch – nur ohne mbstring.
	 *
	 * @return array<string, string>
	 */
	private static function lower_map(): array {
		static $map = null;
		if ( null !== $map ) {
			return $map;
		}
		$map  = array();
		$pair = static function ( int $upper, int $lower ) use ( &$map ): void {
			$map[ self::utf8( $upper ) ] = self::utf8( $lower );
		};
		for ( $c = 0xC0; $c <= 0xDE; $c++ ) {
			if ( 0xD7 !== $c ) {
				$pair( $c, $c + 0x20 );
			}
		}
		// Latin Extended-A: abwechselnd groß/klein, mit Verschiebung bei Ĺ…ň und Ź…ž
		for ( $c = 0x100; $c <= 0x137; $c += 2 ) {
			if ( 0x130 !== $c ) {
				$pair( $c, $c + 1 );
			}
		}
		for ( $c = 0x139; $c <= 0x148; $c += 2 ) {
			$pair( $c, $c + 1 );
		}
		for ( $c = 0x14A; $c <= 0x177; $c += 2 ) {
			$pair( $c, $c + 1 );
		}
		$pair( 0x178, 0xFF );
		for ( $c = 0x179; $c <= 0x17E; $c += 2 ) {
			$pair( $c, $c + 1 );
		}
		for ( $c = 0x391; $c <= 0x3A9; $c++ ) {
			if ( 0x3A2 !== $c ) {
				$pair( $c, $c + 0x20 );
			}
		}
		for ( $c = 0x400; $c <= 0x40F; $c++ ) {
			$pair( $c, $c + 0x50 );
		}
		for ( $c = 0x410; $c <= 0x42F; $c++ ) {
			$pair( $c, $c + 0x20 );
		}
		$pair( 0x1E9E, 0xDF ); // ẞ → ß
		return $map;
	}

	/** Codepunkt als UTF-8 (ohne mbstring). */
	private static function utf8( int $cp ): string {
		if ( $cp < 0x80 ) {
			return chr( $cp );
		}
		if ( $cp < 0x800 ) {
			return chr( 0xC0 | ( $cp >> 6 ) ) . chr( 0x80 | ( $cp & 0x3F ) );
		}
		return chr( 0xE0 | ( $cp >> 12 ) ) . chr( 0x80 | ( ( $cp >> 6 ) & 0x3F ) ) . chr( 0x80 | ( $cp & 0x3F ) );
	}
}
