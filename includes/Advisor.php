<?php
/**
 * Produktberater / Kaufberater-Quiz – [affilinode_advisor id="…"] (#106).
 *
 * Reine Helfer (ohne WordPress-Zustand, testbar in bin/advisor-test.php): Antworten aus der Adresse lesen und gegen
 * die Fragen des Beraters prüfen, die Anfrage an GET /v1/advisors/:id/result bauen, teilbare Adressen. Die
 * Darstellung steht in Boxes\AdvisorBox::render() und templates/advisor.php, die Schritt-für-Schritt-Führung in
 * assets/js/advisor.js (Nachladen über die Route affilinode/v1/public/advisor).
 *
 * Die Antworten stehen in der Adresse und sind damit teilbar – dieselben Parameter, die das Formular ohne
 * JavaScript abschickt (alle Fragen auf einer Seite):
 *   aca_q1=a2            Einfachauswahl, Ja/Nein („any“ = egal)
 *   aca_q2[]=a1&…        Mehrfachauswahl (auch aca_q2=a1,a3)
 *   aca_q3=250           Schieberegler (Zahl in der Anzeige-Einheit)
 *   aca_go=1             Formular abgeschickt – nur dann zählt der Durchlauf in der Statistik
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class Advisor {

	/** Präfix der Adress-Parameter (kollidiert nicht mit WordPress-Abfragevariablen). */
	public const PARAM = 'aca_';

	/** Parameter des Absende-Knopfs: ein echter Durchlauf (zählt in der Statistik), keine geteilte Adresse. */
	public const GO = 'aca_go';

	/** Antwort „egal“ (ADVISOR_ANY in @ac/shared). */
	public const ANY = 'any';

	/** Kennung einer Frage bzw. Antwort (ADVISOR_ID in @ac/shared). */
	private const KEY = '/^[a-z0-9]{1,16}$/';

	/** Berater-ID: UUID, sonst ''. */
	public static function id( string $raw ): string {
		$raw = strtolower( trim( $raw ) );
		return preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $raw ) ? $raw : '';
	}

	/** Ablauf-Ereignisse, die die Abbruchauswertung kennt (ADVISOR_EVENT_TYPES in @ac/shared). */
	private const EVENTS = array( 'reach', 'next', 'click' );

	/**
	 * Wird die Frage mit diesen Antworten gestellt? Bedingte Fragen (showIf, Entscheidungsbaum) erscheinen nur, wenn
	 * die Antwort auf die Bezugsfrage eine der genannten ist – dieselbe Regel wie advisorQuestionVisible in @ac/shared.
	 *
	 * @param array                                $question Frage (publicAdvisorQuestion).
	 * @param array<string, string|string[]|float> $answers  Bisherige, geprüfte Antworten.
	 */
	public static function visible( array $question, array $answers ): bool {
		$cond = $question['showIf'] ?? null;
		if ( ! is_array( $cond ) ) {
			return true;
		}
		$value = $answers[ (string) ( $cond['question'] ?? '' ) ] ?? null;
		$want  = array_map( 'strval', (array) ( $cond['answers'] ?? array() ) );
		if ( is_array( $value ) ) {
			return (bool) array_intersect( $value, $want );
		}
		return is_string( $value ) && in_array( $value, $want, true );
	}

	/**
	 * Ablauf-Ereignisse aus dem Text einer Rückmeldung ({"events":[{"type":"reach","question":"q1"},…]}), geprüft:
	 * nur bekannte Arten, gültige Fragen-Kennungen, höchstens 30. Nichts Lesbares ergibt eine leere Liste.
	 *
	 * @return array<int, array{type: string, question?: string}>
	 */
	public static function events( string $raw ): array {
		$data = json_decode( $raw, true );
		$out  = array();
		foreach ( is_array( $data ) ? (array) ( $data['events'] ?? array() ) : array() as $event ) {
			$type = is_array( $event ) ? (string) ( $event['type'] ?? '' ) : '';
			if ( ! in_array( $type, self::EVENTS, true ) ) {
				continue;
			}
			if ( 'click' === $type ) {
				$out[] = array( 'type' => 'click' );
				continue;
			}
			$question = (string) ( $event['question'] ?? '' );
			if ( preg_match( self::KEY, $question ) ) {
				$out[] = array(
					'type'     => $type,
					'question' => $question,
				);
			}
			if ( count( $out ) >= 30 ) {
				break;
			}
		}
		return array_slice( $out, 0, 30 );
	}

	/**
	 * Antworten aus Adress- bzw. Request-Parametern, geprüft gegen die Fragen des Beraters (publicAdvisorResponse):
	 * nur bekannte Antworten, Schieberegler in ihren Bereich gezwungen, „egal“ nur wo angeboten. Antworten auf
	 * bedingte Fragen, die nicht gestellt würden, zählen nicht. Unbeantwortetes fehlt.
	 *
	 * @param array<string, mixed> $params    $_GET bzw. Parameter der REST-Anfrage.
	 * @param array<int, array>    $questions Fragen des Beraters.
	 * @return array<string, string|string[]|float>
	 */
	public static function answers( array $params, array $questions ): array {
		$out = array();
		foreach ( $questions as $question ) {
			$id = (string) ( $question['id'] ?? '' );
			if ( ! preg_match( self::KEY, $id ) || ! array_key_exists( self::PARAM . $id, $params ) || ! self::visible( $question, $out ) ) {
				continue;
			}
			$raw  = $params[ self::PARAM . $id ];
			$any  = null !== ( $question['any'] ?? null );
			$type = (string) ( $question['type'] ?? '' );
			if ( 'range' === $type ) {
				$range = (array) ( $question['range'] ?? array() );
				if ( $any && self::ANY === $raw ) {
					$out[ $id ] = self::ANY;
					continue;
				}
				$value = is_scalar( $raw ) ? str_replace( ',', '.', trim( (string) $raw ) ) : '';
				if ( ! is_numeric( $value ) || ! isset( $range['min'], $range['max'] ) ) {
					continue;
				}
				$out[ $id ] = max( (float) $range['min'], min( (float) $range['max'], (float) $value ) );
				continue;
			}
			$known  = array_map( static fn( $a ) => (string) ( $a['id'] ?? '' ), (array) ( $question['answers'] ?? array() ) );
			$values = is_array( $raw ) ? $raw : explode( ',', is_scalar( $raw ) ? (string) $raw : '' );
			$picked = array();
			foreach ( $values as $value ) {
				$value = is_scalar( $value ) ? trim( (string) $value ) : '';
				if ( ( $any && self::ANY === $value ) || in_array( $value, $known, true ) ) {
					$picked[ $value ] = true;
				}
			}
			$picked = array_keys( $picked );
			if ( ! $picked ) {
				continue;
			}
			if ( in_array( self::ANY, $picked, true ) ) {
				$out[ $id ] = 'multi' === $type ? array( self::ANY ) : self::ANY;
			} elseif ( 'multi' === $type ) {
				$out[ $id ] = array_slice( $picked, 0, 12 );
			} else {
				$out[ $id ] = $picked[0];
			}
		}
		return $out;
	}

	/**
	 * Anfrage an GET /v1/advisors/:id/result: a[<frage>]=…, scope, count.
	 *
	 * @param array<string, string|string[]|float> $answers answers().
	 * @return array<string, string>
	 */
	public static function query( array $answers, string $scope, bool $count ): array {
		$query = array();
		foreach ( $answers as $id => $value ) {
			$query[ 'a[' . $id . ']' ] = self::value( $value );
		}
		if ( 'site' === $scope ) {
			$query['scope'] = 'site';
		}
		if ( $count ) {
			$query['count'] = 'true';
		}
		return $query;
	}

	/**
	 * Teilbare Parameter (aca_*) zu den Antworten – ohne aca_go, damit geteilte Adressen nicht zählen.
	 *
	 * @param array<string, string|string[]|float> $answers answers().
	 * @return array<string, string>
	 */
	public static function share( array $answers ): array {
		$out = array();
		foreach ( $answers as $id => $value ) {
			$out[ self::PARAM . $id ] = self::value( $value );
		}
		return $out;
	}

	/**
	 * Wert für Adresse und API: Liste mit Komma, Zahl ohne unnötige Nachkommastellen.
	 *
	 * @param string|string[]|float|int $value Antwort.
	 */
	public static function value( $value ): string {
		if ( is_array( $value ) ) {
			return implode( ',', array_map( 'strval', $value ) );
		}
		if ( is_float( $value ) || is_int( $value ) ) {
			return rtrim( rtrim( number_format( (float) $value, 3, '.', '' ), '0' ), '.' );
		}
		return (string) $value;
	}

	/**
	 * Gewählt? Für Auswahlknöpfe und Kontrollkästchen im Template.
	 *
	 * @param array<string, string|string[]|float> $answers answers().
	 */
	public static function chosen( array $answers, string $question, string $answer ): bool {
		$value = $answers[ $question ] ?? null;
		return is_array( $value ) ? in_array( $answer, $value, true ) : ( is_string( $value ) && $value === $answer );
	}

	/**
	 * Startwert eines Schiebereglers: gewählter Wert, sonst der Startwert des Beraters.
	 *
	 * @param array<string, string|string[]|float> $answers  answers().
	 * @param array                                $question Frage (type range).
	 */
	public static function range_value( array $answers, array $question ): string {
		$value = $answers[ (string) $question['id'] ] ?? null;
		if ( is_float( $value ) || is_int( $value ) ) {
			return self::value( $value );
		}
		return self::value( (float) ( $question['range']['default'] ?? $question['range']['max'] ?? 0 ) );
	}

	/** Einheit eines Schiebereglers: Währungszeichen beim Budget, sonst das Einheitensymbol. */
	public static function unit( array $range ): string {
		$currency = (string) ( $range['currency'] ?? '' );
		if ( '' !== $currency ) {
			return match ( $currency ) {
				'EUR' => '€',
				'GBP' => '£',
				'USD' => '$',
				'CHF' => 'CHF',
				default => $currency,
			};
		}
		return (string) ( $range['unitSymbol'] ?? '' );
	}

	/**
	 * Fremde Parameter der Adresse (WPML ?lang=, ?page_id= …) als versteckte Felder – nur skalare Werte, ohne aca_*.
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
			$out[ $key ] = substr( trim( wp_strip_all_tags( (string) $value ) ), 0, 200 );
		}
		return $out;
	}

	/**
	 * Gelockerte Fragen als lesbarer Text: „Marke (Makita), Budget (bis 100 €)“.
	 *
	 * @param array<int, array{question?: string, answer?: string}> $relaxed relaxed der API.
	 */
	public static function relaxed_text( array $relaxed ): string {
		$parts = array();
		foreach ( $relaxed as $entry ) {
			$question = trim( (string) ( $entry['question'] ?? '' ) );
			$answer   = trim( (string) ( $entry['answer'] ?? '' ) );
			if ( '' !== $question ) {
				$parts[] = '' !== $answer ? $question . ' (' . $answer . ')' : $question;
			}
		}
		return implode( ', ', $parts );
	}
}
