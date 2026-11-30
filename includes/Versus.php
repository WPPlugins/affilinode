<?php
/**
 * „A vs B“ – [affilinode_versus a="…" b="…" (c="…")] bzw. ids="a,b" (#132).
 *
 * Reine Helfer (ohne WordPress-Zustand außer Übersetzungen, testbar in bin/versus-test.php): Produkte aus den
 * Attributen lesen, die Anfrage an GET /v1/versus bauen und die Antwort für templates/versus.php aufbereiten.
 *
 * Alle Urteile rechnet die API (packages/catalog/src/versus.ts): je Bereich (Feldgruppe der Produktart wie Akku,
 * Display, Leistung) nur aus Datenblattwerten, die bei allen Produkten angegeben sind, mit der Richtung der
 * Produktart (mehr Akkukapazität, weniger Gewicht, Ja bei NFC …), Zahlen erst ab 5 % Unterschied; dazu der Preis.
 * „Wer welches kaufen sollte“ und die FAQ sind feste Satzmuster mit den belegten Werten – keine KI für Werte. Die
 * Box zeigt sie nur an. Amazon-Richtlinie: Fällt die Website darunter (Policy::amazon_restricted()), lässt die API den
 * Preisvergleich weg, sobald ein Bestpreis von Amazon stammt (amazonPrices=false) – die Preise je Produkt bleiben.
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class Versus {

	public const TAG = 'affilinode_versus';

	/** Produkte je Gegenüberstellung (VERSUS.products in @ac/shared). */
	public const PRODUCTS = array(
		'min' => 2,
		'max' => 3,
	);

	/** Fragen der FAQ (VERSUS.faq): Standard und höchstens. */
	public const FAQ = array(
		'default' => 6,
		'max'     => 10,
	);

	/** Höchstens so viele Werte je Bereich in der Tabelle (die API liefert Kernwerte zuerst). */
	public const FIELDS_PER_AREA = 6;

	/**
	 * Produkte aus den Attributen: a, b, c in dieser Reihenfolge, sonst ids – ohne Doppelte, höchstens drei.
	 *
	 * @param array<string, string> $a Attribute.
	 * @return string[]
	 */
	public static function ids( array $a ): array {
		$out = array();
		foreach ( array( 'a', 'b', 'c' ) as $key ) {
			foreach ( array_slice( Shortcodes::ids( (string) ( $a[ $key ] ?? '' ) ), 0, 1 ) as $id ) {
				$out[] = $id;
			}
		}
		if ( ! $out ) {
			$out = Shortcodes::ids( (string) ( $a['ids'] ?? '' ) );
		}
		return array_slice( array_values( array_unique( $out ) ), 0, self::PRODUCTS['max'] );
	}

	/**
	 * Anzahl der FAQ-Fragen aus dem Attribut faq: leer bzw. 1 = Standard (wie data-faq="1" der Einbettung), 0 = keine,
	 * 2–10 = so viele.
	 */
	public static function faq_limit( string $raw ): int {
		$raw = strtolower( trim( $raw ) );
		if ( in_array( $raw, array( '0', 'no', 'nein', 'false' ), true ) ) {
			return 0;
		}
		$n = (int) $raw;
		return $n >= 2 ? min( self::FAQ['max'], $n ) : self::FAQ['default'];
	}

	/**
	 * Anfrage an GET /v1/versus: faq und – auf Websites unter der Amazon-Richtlinie – amazonPrices=false.
	 *
	 * @return array<string, string>
	 */
	public static function query( int $faq, bool $amazon_restricted ): array {
		$query = array( 'faq' => (string) max( 0, min( self::FAQ['max'], $faq ) ) );
		if ( $amazon_restricted ) {
			$query['amazonPrices'] = 'false';
		}
		return $query;
	}

	/** Überschrift: eigener Text, sonst der Titel der API („Galaxy A55 vs. Pixel 8a“). */
	public static function heading( string $custom, string $fallback ): string {
		$custom = trim( $custom );
		return '' !== $custom && '0' !== $custom && '1' !== $custom ? $custom : $fallback;
	}

	/** Index eines Produkts (0 … Anzahl-1) oder null. */
	private static function index( $raw, int $count ): ?int {
		return is_int( $raw ) && $raw >= 0 && $raw < $count ? $raw : null;
	}

	/**
	 * Modell für templates/versus.php aus der Antwort: Bereiche mit Werten je Produkt und besseren Werten, Gesamturteil,
	 * „Wer welches kaufen sollte“, Grundlage. Ungültiges fällt weg (Indizes außerhalb der Produkte, leere Texte).
	 *
	 * @param array $data  publicVersusResponse.
	 * @param int   $count Anzahl der gezeigten Produkte (Spalten).
	 * @return array{title: string, areas: array, overall: array{winner: ?int, summary: string}, buyers: array, basis: string, prices_omitted: bool}
	 */
	public static function model( array $data, int $count ): array {
		$v     = is_array( $data['versus'] ?? null ) ? $data['versus'] : array();
		$areas = array();
		foreach ( (array) ( $v['areas'] ?? array() ) as $area ) {
			if ( ! is_array( $area ) || '' === trim( (string) ( $area['label'] ?? '' ) ) ) {
				continue;
			}
			$fields = array();
			foreach ( array_slice( (array) ( $area['fields'] ?? array() ), 0, self::FIELDS_PER_AREA ) as $field ) {
				if ( ! is_array( $field ) || '' === trim( (string) ( $field['label'] ?? '' ) ) ) {
					continue;
				}
				$values = array();
				for ( $i = 0; $i < $count; $i++ ) {
					$value      = $field['values'][ $i ] ?? null;
					$values[] = is_scalar( $value ) && '' !== trim( (string) $value ) ? trim( (string) $value ) : null;
				}
				$winners  = array_values( array_filter( array_map( static fn( $w ) => self::index( $w, $count ), (array) ( $field['winners'] ?? array() ) ), static fn( $w ) => null !== $w ) );
				$fields[] = array(
					'label'   => trim( (string) $field['label'] ),
					'values'  => $values,
					'winners' => $winners,
				);
			}
			if ( ! $fields ) {
				continue;
			}
			$key     = (string) ( $area['key'] ?? '' );
			$areas[] = array(
				'key'     => preg_match( '/^[a-z0-9_]{1,64}$/', $key ) ? $key : '',
				'label'   => trim( (string) $area['label'] ),
				'icon'    => (string) ( $area['icon'] ?? 'spec' ),
				'winner'  => self::index( $area['winner'] ?? null, $count ),
				'summary' => trim( (string) ( $area['summary'] ?? '' ) ),
				'fields'  => $fields,
			);
		}
		$buyers = array();
		foreach ( (array) ( $v['buyers'] ?? array() ) as $buyer ) {
			$text = is_array( $buyer ) ? trim( (string) ( $buyer['text'] ?? '' ) ) : '';
			if ( '' !== $text ) {
				$buyers[] = array(
					'title' => trim( (string) ( $buyer['title'] ?? '' ) ),
					'text'  => $text,
				);
			}
		}
		return array(
			'title'          => trim( (string) ( $v['title'] ?? '' ) ),
			'areas'          => $areas,
			'overall'        => array(
				'winner'  => self::index( $v['overall']['winner'] ?? null, $count ),
				'summary' => trim( (string) ( $v['overall']['summary'] ?? '' ) ),
			),
			'buyers'         => $buyers,
			'basis'          => trim( (string) ( $v['basis'] ?? '' ) ),
			'prices_omitted' => ! empty( $v['pricesOmitted'] ),
		);
	}

	/**
	 * Fragen der FAQ (wie Faq::items(): key, question, answer), höchstens $limit.
	 *
	 * @param array $data publicVersusResponse.
	 * @return array<int, array{key: string, question: string, answer: string}>
	 */
	public static function faq_items( array $data, int $limit ): array {
		$out = array();
		foreach ( (array) ( $data['versus']['faq'] ?? array() ) as $item ) {
			$question = is_array( $item ) ? trim( wp_strip_all_tags( (string) ( $item['question'] ?? '' ) ) ) : '';
			$answer   = is_array( $item ) ? trim( wp_strip_all_tags( (string) ( $item['answer'] ?? '' ) ) ) : '';
			if ( '' !== $question && '' !== $answer ) {
				$out[] = array(
					'key'      => (string) ( $item['key'] ?? '' ),
					'question' => $question,
					'answer'   => $answer,
				);
			}
		}
		return array_slice( $out, 0, max( 0, $limit ) );
	}

	/**
	 * Text für Screenreader zu einem Wert: „5.000 mAh (besserer Wert)“.
	 */
	public static function sr_value( string $value, bool $better ): string {
		return $better ? sprintf( /* translators: %s: value with unit, e.g. 5,000 mAh */ __( '%s (better value)', 'affilinode' ), $value ) : $value;
	}
}
