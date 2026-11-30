<?php
/**
 * Preis-Leistungs-Diagramm – [affilinode_scatter type="smartphone" field="battery_capacity" highlight="…"] (#111).
 *
 * Reine Helfer (ohne WordPress-Zustand außer Übersetzungen, testbar in bin/scatter-test.php): Attribute prüfen, die
 * Anfrage an GET /v1/categories/:type/scatter bauen und die Antwort für das Template aufbereiten – Achsen mit
 * „schönen“ Schritten, Punkte in Prozent der Zeichenfläche, Beschriftungen, Lesehilfe und Tabelle. Die Darstellung
 * steht in Boxes\ScatterBox::render(), templates/scatter.php (Inline-SVG ohne Bibliothek) und assets/js/scatter.js
 * (Tooltip bei Zeiger und Fokus).
 *
 * Geometrie: Das SVG hat keine viewBox; Punkte und Gitterlinien stehen in Prozent (cx="37.5%"). So bleiben Kreise
 * bei jeder Breite rund und Beschriftungen (HTML) lesbar – wie beim Preisverlauf (PriceChart).
 *
 * Amazon-Richtlinie: Das Diagramm zeigt aktuelle Preise im Vergleich. Fällt die Website unter Amazon-Richtlinie 6(y)
 * (Policy::amazon_restricted() – keine Preisverfolgung, keine Preisvergleiche mit Amazon-Preisen; dieselbe Linie wie
 * „Bester in der Kategorie“ bei Preis-Leistung und die Alternativen bei „günstiger“), darf kein Amazon-Preis darin
 * stehen: amazon_prices() → Besucher sehen nichts, Redakteure einen Hinweis.
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class ScatterChart {

	/** Punkte wie CATEGORY_SCATTER.limit in @ac/shared. */
	public const LIMITS = array(
		'limit' => 60,
		'max'   => 100,
	);

	/** Höhe der Zeichenfläche in px (Attribut height), sonst automatisch. */
	public const HEIGHTS = array( 240, 320, 400 );

	/** Produktart aus dem Attribut type: ein Schlüssel, sonst ''. */
	public static function type( string $raw ): string {
		$raw = strtolower( trim( $raw ) );
		return preg_match( '/^[a-z0-9_]{1,64}$/', $raw ) ? $raw : '';
	}

	/** Feld (y-Achse) aus dem Attribut field: ein Schlüssel, sonst ''. */
	public static function field( string $raw ): string {
		return self::type( $raw );
	}

	/** Anzahl Punkte (1–100, Standard 60). */
	public static function limit( string $raw ): int {
		$n = (int) trim( $raw );
		return $n > 0 ? min( self::LIMITS['max'], $n ) : self::LIMITS['limit'];
	}

	/** Hervorgehobenes Produkt: ID oder API-Kennung (asin:…, gtin:…), sonst ''. */
	public static function highlight( string $raw ): string {
		$raw = trim( $raw );
		return preg_match( '/^[A-Za-z0-9][A-Za-z0-9:_.\-]{0,199}$/', $raw ) ? $raw : '';
	}

	/** Höhe der Zeichenfläche in px aus dem Attribut height (HEIGHTS), 0 = automatisch. */
	public static function height( string $raw ): int {
		$n = (int) trim( $raw );
		return in_array( $n, self::HEIGHTS, true ) ? $n : 0;
	}

	/**
	 * Anfrage an GET /v1/categories/:type/scatter.
	 *
	 * @param array{field: string, limit: int|string, site: bool, highlight: string} $config site = nur Produkte
	 *                                                                                    dieser Website.
	 * @return array<string, string>
	 */
	public static function query( array $config ): array {
		$query = array(
			'field' => (string) $config['field'],
			'limit' => (string) self::limit( (string) $config['limit'] ),
		);
		if ( ! empty( $config['site'] ) ) {
			$query['scope'] = 'site';
		}
		$highlight = self::highlight( (string) ( $config['highlight'] ?? '' ) );
		if ( '' !== $highlight ) {
			$query['highlight'] = $highlight;
		}
		return $query;
	}

	/**
	 * Steht ein Amazon-Preis im Diagramm? (amazonPrice der API oder Shop-Art eines Punkts)
	 *
	 * @param array $data categoryScatterResponse.
	 */
	public static function amazon_prices( array $data ): bool {
		if ( ! empty( $data['amazonPrice'] ) ) {
			return true;
		}
		foreach ( (array) ( $data['points'] ?? array() ) as $point ) {
			if ( is_array( $point ) && 'amazon' === ( $point['shop'] ?? null ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Achse mit „schönen“ Schritten (1, 2, 2,5, 5 × 10^n) und etwa $ticks Marken: [unten, oben, Schritt].
	 * Ohne Spannweite (alle Werte gleich) ein Rahmen von ±10 % (mindestens ±1), bei nicht negativen Werten ab 0.
	 *
	 * @return array{0: float, 1: float, 2: float}
	 */
	public static function scale( float $min, float $max, int $ticks = 5 ): array {
		if ( $max < $min ) {
			[ $min, $max ] = array( $max, $min );
		}
		if ( $max - $min < 1e-9 ) {
			$pad      = max( abs( $max ) * 0.1, 1.0 );
			$positive = $min >= 0;
			$min     -= $pad;
			$max     += $pad;
			if ( $positive ) {
				$min = max( 0.0, $min );
			}
		}
		$raw  = ( $max - $min ) / max( 1, $ticks - 1 );
		$mag  = 10 ** floor( log10( $raw ) );
		$step = 10 * $mag;
		foreach ( array( 1, 2, 2.5, 5, 10 ) as $factor ) {
			if ( $factor * $mag >= $raw ) {
				$step = $factor * $mag;
				break;
			}
		}
		$lo = floor( $min / $step + 1e-9 ) * $step;
		$hi = ceil( $max / $step - 1e-9 ) * $step;
		if ( $hi - $lo < $step ) {
			$hi = $lo + $step;
		}
		return array( (float) $lo, (float) $hi, (float) $step );
	}

	/** Nachkommastellen für Achsenmarken im Abstand $step (0,25 → 2, 0,5 → 1, 5 → 0). */
	public static function decimals( float $step ): int {
		for ( $d = 0; $d < 4; $d++ ) {
			$scaled = $step * ( 10 ** $d );
			if ( abs( $scaled - round( $scaled ) ) < 1e-6 ) {
				return $d;
			}
		}
		return 4;
	}

	/**
	 * Anzeige-Modell oder null, wenn es keine Punkte gibt.
	 *
	 * @param array $data categoryScatterResponse.
	 * @param array $opt  locale (BCP 47).
	 * @return array<string, mixed>|null
	 */
	public static function model( array $data, array $opt = array() ): ?array {
		$locale   = (string) ( $opt['locale'] ?? 'de-DE' );
		$currency = (string) ( $data['x']['currency'] ?? '' );
		$points   = array();
		foreach ( (array) ( $data['points'] ?? array() ) as $raw ) {
			if ( ! is_array( $raw ) || ! is_numeric( $raw['price'] ?? null ) || ! is_numeric( $raw['value'] ?? null ) || (float) $raw['price'] <= 0 ) {
				continue;
			}
			$id = (string) ( $raw['productId'] ?? '' );
			if ( '' === $id ) {
				continue;
			}
			$points[] = $raw;
		}
		if ( ! $points ) {
			return null;
		}
		usort( $points, static fn( $a, $b ) => array( (float) $a['price'], (float) $a['value'] ) <=> array( (float) $b['price'], (float) $b['value'] ) );

		$prices                = array_map( static fn( $p ) => (float) $p['price'], $points );
		$values                = array_map( static fn( $p ) => (float) $p['value'], $points );
		[ $xlo, $xhi, $xstep ] = self::scale( min( $prices ), max( $prices ) );
		[ $ylo, $yhi, $ystep ] = self::scale( min( $values ), max( $values ) );
		$x                     = static fn( float $v ): float => round( ( $v - $xlo ) / ( $xhi - $xlo ) * 100, 2 );
		$y                     = static fn( float $v ): float => round( ( $yhi - $v ) / ( $yhi - $ylo ) * 100, 2 );

		$x_dec   = self::decimals( $xstep ) > 0 ? 2 : 0;
		$x_ticks = array();
		$count   = (int) round( ( $xhi - $xlo ) / $xstep );
		for ( $i = 0; $i <= $count; $i++ ) {
			$v         = $xlo + $i * $xstep;
			$x_ticks[] = array(
				'pos'   => $x( $v ),
				'label' => '' !== $currency ? PriceChart::amount( $v, $currency, $locale, $x_dec ) : number_format_i18n( $v, $x_dec ),
				'align' => 0 === $i ? 'start' : ( $count === $i ? 'end' : 'center' ),
			);
		}
		$y_dec   = self::decimals( $ystep );
		$y_ticks = array();
		$count   = (int) round( ( $yhi - $ylo ) / $ystep );
		for ( $i = 0; $i <= $count; $i++ ) {
			$v         = $ylo + $i * $ystep;
			$y_ticks[] = array(
				'pos'   => $y( $v ),
				'label' => number_format_i18n( $v, $y_dec ),
			);
		}

		$x_label = self::clean( $data['x']['label'] ?? '' );
		$x_label = '' !== $x_label ? $x_label : __( 'Price', 'affilinode' );
		$y_label = self::clean( $data['y']['label'] ?? '' );
		$y_label = '' !== $y_label ? $y_label : self::clean( $data['y']['key'] ?? '' );
		$unit    = self::clean( $data['y']['unitSymbol'] ?? '' );
		$symbol  = '' !== $currency ? trim( str_replace( number_format_i18n( 0 ), '', PriceChart::amount( 0, $currency, $locale, 0 ) ), " \u{00A0}" ) : '';

		$model_points = array();
		$highlight    = null;
		foreach ( $points as $raw ) {
			$title = self::clean( $raw['title'] ?? '' );
			$price = self::clean( $raw['priceText'] ?? '' );
			$price = '' !== $price ? $price : ( '' !== $currency ? PriceChart::amount( (float) $raw['price'], $currency, $locale ) : number_format_i18n( (float) $raw['price'], 2 ) );
			$value = self::clean( $raw['valueText'] ?? '' );
			$value = '' !== $value ? $value : number_format_i18n( (float) $raw['value'], $y_dec );
			$point = array(
				'id'        => (string) $raw['productId'],
				'title'     => $title,
				'x'         => $x( (float) $raw['price'] ),
				'y'         => $y( (float) $raw['value'] ),
				'price'     => $price,
				'value'     => $value,
				'shop'      => self::clean( $raw['shop'] ?? '' ),
				'highlight' => ! empty( $raw['highlight'] ),
				/* translators: 1: product title, 2: price, 3: name of the technical value, 4: value */
				'label'     => sprintf( __( '%1$s: %2$s, %3$s %4$s', 'affilinode' ), $title, $price, $y_label, $value ),
			);
			if ( $point['highlight'] && null === $highlight ) {
				$highlight = $point;
			}
			$model_points[] = $point;
		}

		$direction = (string) ( $data['y']['direction'] ?? '' );
		$hint      = match ( $direction ) {
			/* translators: %s: name of the technical value, e.g. "Battery capacity" */
			'higher' => sprintf( __( 'Better: further left (cheaper) and higher up (more %s).', 'affilinode' ), $y_label ),
			/* translators: %s: name of the technical value, e.g. "Weight" */
			'lower'  => sprintf( __( 'Better: further left (cheaper) and further down (less %s).', 'affilinode' ), $y_label ),
			default  => __( 'Further left means cheaper.', 'affilinode' ),
		};

		$total    = max( count( $model_points ), (int) ( $data['total'] ?? 0 ) );
		$outliers = max( 0, (int) ( $data['outliers'] ?? 0 ) );
		/* translators: %s: number of products */
		$meta = array( sprintf( _n( '%s product with a current price', '%s products with a current price', count( $model_points ), 'affilinode' ), number_format_i18n( count( $model_points ) ) ) );
		if ( $total > count( $model_points ) + $outliers ) {
			/* translators: %s: number of products */
			$meta[] = sprintf( _n( 'the most popular of %s', 'the most popular of %s', $total, 'affilinode' ), number_format_i18n( $total ) );
		}
		if ( $outliers > 0 ) {
			/* translators: %s: number of products */
			$meta[] = sprintf( _n( '%s outlier not shown', '%s outliers not shown', $outliers, 'affilinode' ), number_format_i18n( $outliers ) );
		}

		return array(
			'x'         => array(
				'label' => $x_label,
				'title' => '' !== $symbol ? $x_label . ' (' . $symbol . ')' : $x_label,
				'ticks' => $x_ticks,
			),
			'y'         => array(
				'label' => $y_label,
				'title' => '' !== $unit ? $y_label . ' (' . $unit . ')' : $y_label,
				'ticks' => $y_ticks,
			),
			'points'    => $model_points,
			'highlight' => $highlight,
			// Beschriftung des hervorgehobenen Punkts: rechts davon, im rechten Drittel links davon; oben am Rand darunter
			'callout'   => $highlight ? array(
				'side'  => $highlight['x'] > 66 ? 'left' : 'right',
				'below' => $highlight['y'] < 12,
			) : null,
			'hint'      => $hint,
			'meta'      => implode( ' · ', $meta ),
			/* translators: 1: name of the technical value, 2: name of the price axis */
			'summary'   => sprintf( __( 'Scatter chart: %1$s against %2$s, one point per product', 'affilinode' ), $y_label, $x_label ),
		);
	}

	/**
	 * Überschrift: eigene (Attribut title), sonst der Vorschlag der API, sonst „Preis-Leistungs-Diagramm“.
	 *
	 * @param array $data categoryScatterResponse.
	 */
	public static function title( string $own, array $data ): string {
		$own = self::clean( $own );
		if ( '' !== $own ) {
			return $own;
		}
		$api = self::clean( $data['title'] ?? '' );
		return '' !== $api ? $api : __( 'Price-performance chart', 'affilinode' );
	}

	/**
	 * Hinweis für Redakteure, wenn das hervorgehobene Produkt fehlt (Zustand der API), sonst ''.
	 *
	 * @param array $data categoryScatterResponse.
	 */
	public static function highlight_note( array $data ): string {
		$state = is_array( $data['highlight'] ?? null ) ? (string) ( $data['highlight']['state'] ?? '' ) : '';
		return match ( $state ) {
			'not_found'  => __( 'affilinode: the highlighted product was not found in your affilinode account.', 'affilinode' ),
			'other_type' => __( 'affilinode: the highlighted product belongs to a different product type and is not shown.', 'affilinode' ),
			'no_price'   => __( 'affilinode: the highlighted product has no current price and is not shown.', 'affilinode' ),
			'no_value'   => __( 'affilinode: the highlighted product has no value for this field and is not shown.', 'affilinode' ),
			default      => '',
		};
	}

	/**
	 * Angebot, auf das ein Punkt verlinkt: das günstigste lieferbare, aktuelle Angebot der Shop-Art, aus der der Preis im
	 * Diagramm stammt – sonst das beste Angebot. null = kein Link.
	 *
	 * @param array  $item Anzeige-Modell (Presenter::item()).
	 * @param string $shop Shop-Art des Punkts (API).
	 */
	public static function offer_for( array $item, string $shop ): ?array {
		$match = null;
		if ( '' !== $shop ) {
			foreach ( (array) ( $item['offers'] ?? array() ) as $offer ) {
				if ( ! is_array( $offer ) || empty( $offer['_available'] ) || ! empty( $offer['_stale'] ) || $shop !== (string) ( $offer['shop']['type'] ?? '' ) ) {
					continue;
				}
				if ( null === $match || (float) ( $offer['total']['amount'] ?? $offer['price']['amount'] ?? 0 ) < (float) ( $match['total']['amount'] ?? $match['price']['amount'] ?? 0 ) ) {
					$match = $offer;
				}
			}
		}
		$best = is_array( $item['best'] ?? null ) ? $item['best'] : null;
		return $match ?? $best;
	}

	/** Text ohne HTML und überzählige Leerzeichen. */
	private static function clean( $text ): string {
		return is_scalar( $text ) ? trim( (string) preg_replace( '/\s+/u', ' ', strip_tags( (string) $text ) ) ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- Pure function, also used without WordPress.
	}
}
