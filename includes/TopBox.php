<?php
/**
 * „Bester in der Kategorie“ – [affilinode_top type="smartphone" by="rating" limit="3"] (#109).
 *
 * Reine Helfer (ohne WordPress-Zustand, testbar in bin/top-test.php): Attribute prüfen, die Anfrage an
 * GET /v1/categories/:type/top bauen, Begründungen und Badges der API übernehmen, Überschrift und Erklärzeile. Die
 * Darstellung steht in Boxes\RankingBox::render() und templates/top.php (Podium, Karten oder Zeilen mit Platz 1–3).
 *
 * Wertungen (Attribut by, wie CATEGORY_TOP_BY in @ac/shared):
 *   rating          Testnote (Testbewertungen aus dem Dashboard)
 *   value           Preis-Leistung: Kernwerte der Produktart je Euro (nur mit aktuellem Preis)
 *   value:<feld>    ein Datenblattwert je Euro, z. B. value:battery_capacity („Meiste mAh je Euro“)
 *   field:<feld>    ein Datenblattwert mit Richtung, z. B. field:battery_capacity („Bester Akku“)
 *
 * Preis-Leistung beruht auf aktuellen Preisen. Solange die Website unter die Amazon-Richtlinie fällt
 * (Policy::amazon_restricted()), zeigt die Box sie nicht – Redakteure sehen stattdessen einen Hinweis.
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class TopBox {

	/** Plätze wie CATEGORY_TOP.limit in @ac/shared. */
	public const LIMITS = array(
		'limit' => 3,
		'max'   => 10,
	);

	/** Darstellungen: Podium (Platz 1 in der Mitte), Karten-Grid, Zeilen. */
	public const VIEWS = array( 'podium', 'grid', 'list' );

	/** Wertung wie CATEGORY_TOP_BY in @ac/shared. */
	public const PATTERN = '/^(rating|value|value:[a-z0-9_]{1,64}|field:[a-z0-9_]{1,64})$/';

	/** Begründungen je Platz höchstens. */
	public const REASONS = 3;

	/** Länge eines eigenen Badges (wie bei Vergleichstabellen). */
	public const BADGE_MAX = 40;

	/** Gebräuchliche Schreibweisen für by (deutsch/englisch) => Wertung der API. */
	private const ALIASES = array(
		'note'           => 'rating',
		'testnote'       => 'rating',
		'test'           => 'rating',
		'score'          => 'rating',
		'preis-leistung' => 'value',
		'preisleistung'  => 'value',
		'price-value'    => 'value',
	);

	/** Produktart aus dem Attribut type: ein Schlüssel, sonst ''. */
	public static function type( string $raw ): string {
		$raw = strtolower( trim( $raw ) );
		return preg_match( '/^[a-z0-9_]{1,64}$/', $raw ) ? $raw : '';
	}

	/**
	 * Wertung aus den Attributen by und field: leer = rating, Aliasse übersetzt, ungültig = ''. Block, Elementor und
	 * Generator schreiben by="field" bzw. by="value" mit field="<feld>" – das ergibt field:<feld> bzw. value:<feld>.
	 */
	public static function by( string $raw, string $field = '' ): string {
		$raw   = strtolower( (string) preg_replace( '/\s+/', '', $raw ) );
		$field = strtolower( trim( $field ) );
		if ( '' === $raw ) {
			return 'rating';
		}
		$raw = self::ALIASES[ $raw ] ?? $raw;
		if ( 'field' === $raw || ( 'value' === $raw && '' !== $field ) ) {
			$raw .= ':' . $field;
		}
		return preg_match( self::PATTERN, $raw ) ? $raw : '';
	}

	/** Wertung mit Preisbezug (Preis-Leistung)? */
	public static function value_based( string $by ): bool {
		return 'value' === $by || str_starts_with( $by, 'value:' );
	}

	/** Anzahl Plätze (1–10, Standard 3). */
	public static function limit( string $raw ): int {
		$n = (int) $raw;
		return $n > 0 ? min( self::LIMITS['max'], $n ) : self::LIMITS['limit'];
	}

	/** Darstellung (VIEWS), sonst podium; „cards“ und „rows“ wie bei anderen Boxen. */
	public static function view( string $raw ): string {
		$raw = strtolower( trim( $raw ) );
		$raw = array(
			'cards' => 'grid',
			'rows'  => 'list',
		)[ $raw ] ?? $raw;
		return in_array( $raw, self::VIEWS, true ) ? $raw : 'podium';
	}

	/**
	 * Anfrage an GET /v1/categories/:type/top.
	 *
	 * @param array{by: string, limit: int, site: bool, all: bool} $config site = nur Produkte dieser Website,
	 *                                                                    all = auch ohne aktuellen Preis.
	 * @return array<string, string>
	 */
	public static function query( array $config ): array {
		$query = array(
			'by'    => (string) $config['by'],
			'limit' => (string) self::limit( (string) $config['limit'] ),
		);
		if ( ! empty( $config['site'] ) ) {
			$query['scope'] = 'site';
		}
		if ( ! empty( $config['all'] ) && ! self::value_based( (string) $config['by'] ) ) {
			$query['available'] = 'false';
		}
		return $query;
	}

	/**
	 * Begründungen eines Platzes aus der API: Texte ohne HTML, ohne leere und doppelte, höchstens REASONS.
	 *
	 * @param mixed $raw reasons der API.
	 * @return string[]
	 */
	public static function reasons( $raw ): array {
		$out = array();
		foreach ( is_array( $raw ) ? $raw : array() as $reason ) {
			$text = is_scalar( $reason ) ? trim( (string) preg_replace( '/\s+/u', ' ', self::plain( (string) $reason ) ) ) : '';
			if ( '' !== $text && ! in_array( $text, $out, true ) ) {
				$out[] = $text;
			}
		}
		return array_slice( $out, 0, self::REASONS );
	}

	/**
	 * Badge eines Platzes: das der API (nur Platz 1 bzw. gleichauf) – ein eigenes Badge (Attribut badge) ersetzt
	 * seinen Text. null = kein Badge.
	 *
	 * @param array $hit Eintrag der API (badge).
	 */
	public static function badge( array $hit, string $own ): ?string {
		$api = is_string( $hit['badge'] ?? null ) ? self::plain( $hit['badge'] ) : '';
		if ( '' === $api ) {
			return null;
		}
		$own = self::plain( $own );
		// Zeichen, nicht Bytes (ohne mbstring)
		$own = (string) preg_replace( '/^(.{' . self::BADGE_MAX . '}).+$/us', '$1', $own );
		return '' !== $own ? $own : $api;
	}

	/**
	 * Erklärzeile unter der Überschrift: aus wie vielen Produkten die Rangfolge entsteht und – bei Preis-Leistung –
	 * welche Kernwerte zählen.
	 *
	 * @param array $data categoryTopResponse.
	 */
	public static function meta( array $data ): string {
		$total = max( 0, (int) ( $data['total'] ?? 0 ) );
		$parts = array();
		if ( $total > 0 ) {
			/* translators: %s: number of products */
			$parts[] = sprintf( _n( 'Ranked automatically from %s product', 'Ranked automatically from %s products', $total, 'affilinode' ), number_format_i18n( $total ) );
		}
		$by = (string) ( $data['by'] ?? '' );
		if ( 'value' === $by ) {
			$labels = array();
			foreach ( (array) ( $data['coreFields'] ?? array() ) as $core ) {
				$label = is_array( $core ) ? self::plain( (string) ( $core['label'] ?? '' ) ) : '';
				if ( '' !== $label ) {
					$labels[] = $label;
				}
			}
			$field = is_array( $data['field'] ?? null ) ? self::plain( (string) ( $data['field']['label'] ?? '' ) ) : '';
			if ( '' !== $field ) {
				$labels = array( $field );
			}
			if ( $labels ) {
				/* translators: %s: comma-separated technical values, e.g. "Battery capacity, Storage" */
				$parts[] = sprintf( __( 'value for money: %s in relation to the current price', 'affilinode' ), implode( ', ', $labels ) );
			}
		} elseif ( 'rating' === $by ) {
			$parts[] = __( 'by our test score', 'affilinode' );
		} elseif ( 'field' === $by && is_array( $data['field'] ?? null ) ) {
			/* translators: %s: technical value, e.g. "Battery capacity" */
			$parts[] = sprintf( __( 'by %s', 'affilinode' ), self::plain( (string) ( $data['field']['label'] ?? '' ) ) );
		}
		return implode( ' · ', $parts );
	}

	/**
	 * Überschrift: eigene (Attribut title), sonst der Vorschlag der API, sonst „Die Besten der Kategorie“.
	 *
	 * @param array $data categoryTopResponse.
	 */
	public static function title( string $own, array $data ): string {
		$own = self::plain( $own );
		if ( '' !== $own ) {
			return $own;
		}
		$api = self::plain( (string) ( $data['title'] ?? '' ) );
		return '' !== $api ? $api : __( 'Best in category', 'affilinode' );
	}

	/** Text ohne HTML-Tags, getrimmt (reine Funktion, läuft auch ohne WordPress in bin/preview.php). */
	private static function plain( string $text ): string {
		return trim( strip_tags( $text ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- Pure function, also used without WordPress; wp_strip_all_tags() would change the result (script/style content).
	}
}
