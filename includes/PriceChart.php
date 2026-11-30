<?php
/**
 * Preisverlauf: bereitet /v1/products/:id/price-history für das Template auf (Geometrie des Inline-SVG,
 * Achsen, Legende, Kennzahlen, Datentabelle). Kein JavaScript, keine externen Bibliotheken.
 *
 * Diagramm: viewBox 0 0 1000 100 mit preserveAspectRatio="none" und vector-effect="non-scaling-stroke" –
 * die Linien passen sich jeder Containerbreite und -höhe an, Beschriftungen sind HTML (bleiben lesbar).
 * Linien als Treppen (Preis gilt bis zur nächsten Änderung); nicht lieferbare Abschnitte gepunktet.
 *
 * Nutzt nur Funktionen, die bin/preview.php als Shim bereitstellt (__, number_format_i18n, wp_date, get_option).
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class PriceChart {

	/** Höchstens so viele Shop-Linien (Farben --acp-ph-1 … --acp-ph-5). */
	public const MAX_SERIES = 5;
	public const WIDTH      = 1000;
	public const HEIGHT     = 100;

	private const PURCHASABLE = array( 'in_stock', 'limited', 'preorder' );

	/**
	 * Anzeige-Modell oder null, wenn es keine Datenpunkte gibt.
	 *
	 * @param array $data publicPriceHistoryResponse.
	 * @param array $opt  locale (BCP 47), max_series.
	 * @return array<string, mixed>|null
	 */
	public static function model( array $data, array $opt = array() ): ?array {
		$locale   = (string) ( $opt['locale'] ?? $data['locale'] ?? 'de-DE' );
		$currency = (string) ( $data['currency'] ?? '' );
		$max      = max( 1, min( self::MAX_SERIES, (int) ( $opt['max_series'] ?? self::MAX_SERIES ) ) );

		$series = array();
		foreach ( (array) ( $data['series'] ?? array() ) as $raw ) {
			$points = array_values( array_filter( (array) ( $raw['points'] ?? array() ), static fn( $p ) => is_array( $p ) && isset( $p['date'], $p['total'] ) && self::day( (string) $p['date'] ) ) );
			if ( ! $points ) {
				continue;
			}
			usort( $points, static fn( $a, $b ) => strcmp( (string) $a['date'], (string) $b['date'] ) );
			$series[] = array(
				'shop'    => (array) ( $raw['shop'] ?? array() ),
				'current' => is_array( $raw['current'] ?? null ) ? (string) ( $raw['current']['formatted'] ?? '' ) : null,
				'points'  => $points,
			);
			if ( count( $series ) >= $max ) {
				break;
			}
		}
		if ( ! $series || '' === $currency ) {
			return null;
		}

		// Zeitachse: angefragter Zeitraum (UTC-Tage)
		$from = self::day( (string) ( $data['from'] ?? '' ) ) ?? self::day( (string) $series[0]['points'][0]['date'] );
		$to   = self::day( (string) ( $data['to'] ?? '' ) ) ?? $from + 86400;
		$to   = max( $to, $from + 86400 );
		$x    = static fn( int $ts ): float => round( ( min( max( $ts, $from ), $to ) - $from ) / ( $to - $from ) * self::WIDTH, 2 );

		// Wertachse mit „schönen“ Schritten
		$values = array();
		foreach ( $series as $s ) {
			foreach ( $s['points'] as $p ) {
				$values[] = (float) $p['total'];
			}
		}
		[ $lo, $hi, $step ] = self::scale( min( $values ), max( $values ) );
		$y                  = static fn( float $v ): float => round( ( $hi - $v ) / ( $hi - $lo ) * self::HEIGHT, 2 );

		$decimals = $step < 1 ? 2 : 0;
		$y_ticks  = array();
		for ( $v = $lo; $v <= $hi + $step / 2; $v += $step ) {
			$y_ticks[] = array(
				'pos'   => $y( $v ),
				'label' => self::amount( $v, $currency, $locale, $decimals ),
			);
		}

		$x_ticks = array();
		$count   = 4;
		for ( $i = 0; $i < $count; $i++ ) {
			$ts        = (int) ( $from + round( ( $to - $from ) * $i / ( $count - 1 ) / 86400 ) * 86400 );
			$x_ticks[] = array(
				'pos'   => round( $x( $ts ) / self::WIDTH * 100, 2 ),
				'label' => self::short_date( $ts, $locale ),
				'align' => 0 === $i ? 'start' : ( $count - 1 === $i ? 'end' : 'center' ),
			);
		}

		foreach ( $series as $i => &$s ) {
			$s['index'] = $i + 1;
			[ $s['path'], $s['path_out'] ] = self::paths( $s['points'], $x, $y );
		}
		unset( $s );

		$summary = (array) ( $data['summary'] ?? array() );
		$low     = is_array( $summary['lowest'] ?? null ) ? $summary['lowest'] : null;
		$high    = is_array( $summary['highest'] ?? null ) ? $summary['highest'] : null;
		$current = is_array( $summary['current'] ?? null ) ? $summary['current'] : null;
		$average = is_array( $summary['average'] ?? null ) ? $summary['average'] : null;

		$low_marker = null;
		if ( $low && null !== self::day( (string) $low['date'] ) ) {
			$low_marker = array(
				'left' => round( $x( self::day( (string) $low['date'] ) ) / self::WIDTH * 100, 2 ),
				'top'  => round( $y( (float) $low['total']['amount'] ) / self::HEIGHT * 100, 2 ),
			);
		}

		$days  = max( 1, (int) ( $data['days'] ?? round( ( $to - $from ) / 86400 ) + 1 ) );
		$since = self::day( (string) ( $summary['since'] ?? '' ) );

		return array(
			'product'  => array(
				'id'    => (string) ( $data['product']['id'] ?? '' ),
				// Eigener Titel (title) vor dem ausführlichen (title_style="detailed", falls vorhanden) vor dem kurzen
				'title' => '' !== trim( (string) ( $opt['title'] ?? '' ) )
					? trim( (string) $opt['title'] )
					: ( 'detailed' === ( $opt['title_style'] ?? '' ) && '' !== trim( (string) ( $data['product']['detailedTitle'] ?? '' ) )
						? (string) $data['product']['detailedTitle']
						: (string) ( $data['product']['title'] ?? '' ) ),
			),
			'days'     => $days,
			'series'   => $series,
			'y_ticks'  => $y_ticks,
			'x_ticks'  => $x_ticks,
			'low'      => $low_marker,
			'summary'  => self::summary_text( $low, $current ),
			'stats'    => self::stats( $current, $low, $high, $average ),
			'since'    => null !== $since && $since > $from ? self::long_date( $since ) : null,
			'table'    => self::table( $series, $currency, $locale ),
			// Für Hinweis und Preisstand wie bei den übrigen Darstellungen (Disclaimer, View::oldest_check)
			'offers'   => $current ? array(
				array(
					'shop'     => array( 'type' => (string) ( self::shop_by_id( $series, (string) $current['shopId'] )['type'] ?? '' ) ),
					'_stale'   => false,
					'_checked' => strtotime( (string) ( $current['checkedAt'] ?? '' ) ) ?: null,
				),
			) : array(),
			'excluded' => array_values( array_map( 'strval', (array) ( $data['excludedShopTypes'] ?? array() ) ) ),
		);
	}

	/**
	 * Treppenlinien: [lieferbare Abschnitte, nicht lieferbare Abschnitte] als SVG-Pfade.
	 *
	 * @param array<int, array> $points Tagespunkte (aufsteigend).
	 * @return array{0: string, 1: string}
	 */
	public static function paths( array $points, callable $x, callable $y ): array {
		$d     = array( '', '' );
		$open  = array( false, false );
		$n     = count( $points );
		$fmt   = static fn( float $v ): string => rtrim( rtrim( number_format( $v, 2, '.', '' ), '0' ), '.' );
		$state = static fn( array $p ): int => in_array( (string) ( $p['availability'] ?? 'unknown' ), self::PURCHASABLE, true ) ? 0 : 1;
		for ( $i = 0; $i < $n; $i++ ) {
			$key  = $state( $points[ $i ] );
			$next = $i + 1 < $n ? $points[ $i + 1 ] : null;
			if ( ! $open[ $key ] ) {
				$d[ $key ] .= 'M' . $fmt( $x( self::day( (string) $points[ $i ]['date'] ) ) ) . ' ' . $fmt( $y( (float) $points[ $i ]['total'] ) );
			}
			// Waagerecht bis zum nächsten Tag mit Daten, dort (bei gleichem Zustand) senkrecht auf den neuen Wert
			$d[ $key ] .= 'H' . $fmt( $x( self::day( (string) ( $next ?? $points[ $i ] )['date'] ) ) );
			$open[ $key ] = null !== $next && $state( $next ) === $key;
			if ( $open[ $key ] ) {
				$d[ $key ] .= 'V' . $fmt( $y( (float) $next['total'] ) );
			}
		}
		return array( $d[0], $d[1] );
	}

	/**
	 * Wertebereich mit 3–5 Hilfslinien auf runden Beträgen.
	 *
	 * @return array{0: float, 1: float, 2: float} [unten, oben, Schritt]
	 */
	public static function scale( float $min, float $max ): array {
		if ( $max - $min < 0.01 ) {
			$pad = max( 1.0, $max * 0.05 );
			$min = max( 0.0, $min - $pad );
			$max = $max + $pad;
		}
		$raw  = ( $max - $min ) / 3;
		$mag  = 10 ** floor( log10( $raw ) );
		$step = $mag;
		foreach ( array( 1, 2, 2.5, 5, 10 ) as $factor ) {
			if ( $factor * $mag >= $raw ) {
				$step = $factor * $mag;
				break;
			}
		}
		$lo = floor( $min / $step ) * $step;
		$hi = ceil( $max / $step ) * $step;
		if ( $hi - $lo < $step ) {
			$hi = $lo + $step;
		}
		return array( max( 0.0, $lo ), $hi, $step );
	}

	/**
	 * „Tiefstpreis … am …, aktuell ….“
	 *
	 * @param array|null $low     summary.lowest.
	 * @param array|null $current summary.current.
	 */
	private static function summary_text( ?array $low, ?array $current ): string {
		$low_date = $low ? self::long_date( self::day( (string) $low['date'] ) ) : '';
		if ( $low && $current ) {
			/* translators: 1: lowest price, 2: date, 3: current price */
			return sprintf( __( 'Lowest price %1$s on %2$s, currently %3$s.', 'affilinode' ), $low['total']['formatted'], $low_date, $current['total']['formatted'] );
		}
		if ( $low ) {
			/* translators: 1: lowest price, 2: date */
			return sprintf( __( 'Lowest price %1$s on %2$s, currently no offer in stock.', 'affilinode' ), $low['total']['formatted'], $low_date );
		}
		return '';
	}

	/**
	 * Kennzahlen-Kacheln.
	 *
	 * @return array<int, array{key: string, label: string, value: string, note: string}>
	 */
	private static function stats( ?array $current, ?array $low, ?array $high, ?array $average ): array {
		$out = array();
		if ( $current ) {
			$out[] = array(
				'key'   => 'current',
				'label' => __( 'Current', 'affilinode' ),
				'value' => (string) $current['total']['formatted'],
				/* translators: %s: shop name */
				'note'  => sprintf( __( 'at %s', 'affilinode' ), $current['shopName'] ),
			);
		}
		foreach ( array(
			'low'  => array( $low, __( 'Lowest price', 'affilinode' ) ),
			'high' => array( $high, __( 'Highest price', 'affilinode' ) ),
		) as $key => [ $point, $label ] ) {
			if ( $point ) {
				$out[] = array(
					'key'   => $key,
					'label' => $label,
					'value' => (string) $point['total']['formatted'],
					'note'  => self::long_date( self::day( (string) $point['date'] ) ),
				);
			}
		}
		if ( $average ) {
			$out[] = array(
				'key'   => 'avg',
				'label' => __( 'Average', 'affilinode' ),
				'value' => (string) $average['formatted'],
				'note'  => '',
			);
		}
		return $out;
	}

	/**
	 * Datentabelle: nur Tage, an denen sich mindestens ein Wert ändert (plus erster und letzter Tag).
	 *
	 * @param array<int, array> $series Reihen.
	 * @return array{head: string[], rows: array<int, array{date: string, cells: string[]}>}
	 */
	private static function table( array $series, string $currency, string $locale ): array {
		$dates = array();
		$grid  = array();
		foreach ( $series as $i => $s ) {
			foreach ( $s['points'] as $p ) {
				$dates[ (string) $p['date'] ] = true;
				$label                        = self::amount( (float) $p['total'], $currency, $locale, 2 );
				if ( ! in_array( (string) ( $p['availability'] ?? 'unknown' ), self::PURCHASABLE, true ) ) {
					/* translators: %s: price */
					$label = sprintf( __( '%s (unavailable)', 'affilinode' ), $label );
				}
				$grid[ (string) $p['date'] ][ $i ] = $label;
			}
		}
		ksort( $dates );
		$keys = array_keys( $dates );
		$rows = array();
		$last = null;
		foreach ( $keys as $n => $date ) {
			$cells = array();
			foreach ( array_keys( $series ) as $i ) {
				$cells[] = $grid[ $date ][ $i ] ?? '–';
			}
			if ( $cells !== $last || count( $keys ) - 1 === $n ) {
				$rows[] = array(
					'date'  => self::long_date( self::day( $date ) ),
					'cells' => $cells,
				);
			}
			$last = $cells;
		}
		return array(
			'head' => array_map( static fn( $s ) => (string) ( $s['shop']['name'] ?? '' ), $series ),
			'rows' => $rows,
		);
	}

	/**
	 * Betrag für Achsen und Tabelle („299 €“, „€299“, „CHF 299“).
	 */
	public static function amount( float $value, string $currency, string $locale, int $decimals = 2 ): string {
		$symbols = array(
			'EUR' => '€',
			'GBP' => '£',
			'USD' => '$',
		);
		$number  = number_format_i18n( $value, $decimals );
		$symbol  = $symbols[ $currency ] ?? $currency;
		if ( str_starts_with( strtolower( $locale ), 'en' ) ) {
			return isset( $symbols[ $currency ] ) ? $symbol . $number : $symbol . ' ' . $number;
		}
		return $number . "\u{00A0}" . $symbol;
	}

	/** YYYY-MM-DD → Unix-Zeit (00:00 UTC) oder null. */
	public static function day( string $date ): ?int {
		if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m ) || ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
			return null;
		}
		return (int) gmmktime( 0, 0, 0, (int) $m[2], (int) $m[3], (int) $m[1] );
	}

	/** Datum im Format der Website (Mittag UTC, damit Zeitzonen den Tag nicht verschieben). */
	private static function long_date( ?int $ts ): string {
		return null === $ts ? '' : (string) wp_date( (string) get_option( 'date_format' ), $ts + 43200 );
	}

	private static function short_date( int $ts, string $locale ): string {
		return (string) wp_date( str_starts_with( strtolower( $locale ), 'en' ) ? 'j M' : 'j.n.', $ts + 43200 );
	}

	/**
	 * @param array<int, array> $series Reihen.
	 */
	private static function shop_by_id( array $series, string $id ): array {
		foreach ( $series as $s ) {
			if ( (string) ( $s['shop']['id'] ?? '' ) === $id ) {
				return (array) $s['shop'];
			}
		}
		return array();
	}
}
