<?php
/**
 * Packungsgrößen – [affilinode_packs id="…" sort="quantity|unit" only_available="1"] und Packungsgrößen im Preisvergleich
 * ([affilinode_offers packs="hint|tabs"], Hinweis in Produktboxen) (#121, Wunsch von Tobias 11.10.2026).
 *
 * Reine Helfer (ohne WordPress-Zustand außer Übersetzungen, testbar in bin/packs-test.php) über den Angeboten eines
 * Produkts, wie sie die API liefert und Presenter::offers() aufbereitet: je Stückzahl (1, 2, 3, 6 …) das günstigste
 * kaufbare Angebot mit Stückpreis und Ersparnis je Stück gegenüber dem günstigsten Einzelstück. Dieselbe Rechnung wie
 * packSizes/packHint in @ac/shared (packages/shared/src/packs.ts) für die Einbettung.
 *
 * Kaufbar heißt: Neuware, Preis aktuell (nicht _stale), lieferbar (in_stock, limited, preorder). Amazon-Preise kommen
 * also nur so, wie die API sie liefert (höchstens 24 Stunden alt). Der Stückpreis rechnet mit dem Gesamtpreis (Preis +
 * Versand, soweit bekannt); ohne Versandangabe steht „zzgl. Versand“ daneben.
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class Packs {

	/** Box-Art für Tracking und Klickstatistik. */
	public const KIND = 'packs';

	/** Sortierungen der Box: nach Stückzahl (Standard) oder Stückpreis. */
	public const SORTS = array( 'quantity', 'unit' );

	/** Packungsgrößen im Preisvergleich: aus, nur Hinweis, Reiter + Hinweis (OFFERS_PACK_MODES in @ac/shared). */
	public const MODES = array( 'off', 'hint', 'tabs' );

	/** Hinweis ab dieser Ersparnis je Stück in % (Standard der Einstellung packs_hint_min, PACK_HINT_MIN_PERCENT). */
	public const HINT_MIN = 3;

	private const BUYABLE = array( 'in_stock', 'limited', 'preorder' );

	/** Stückzahl eines Angebots (mindestens 1). */
	public static function quantity( array $offer ): int {
		return max( 1, (int) ( $offer['packQuantity'] ?? 1 ) );
	}

	/** Kaufbar: Neuware, aktueller Preis, lieferbar. */
	public static function buyable( array $offer ): bool {
		return in_array( (string) ( $offer['availability'] ?? '' ), self::BUYABLE, true )
			&& empty( $offer['_stale'] )
			&& 'new' === (string) ( $offer['condition'] ?? 'new' )
			&& is_numeric( $offer['total']['amount'] ?? null );
	}

	/** Gibt es Mehrstück-Angebote (auch nicht kaufbare)? */
	public static function has_packs( array $offers ): bool {
		foreach ( $offers as $offer ) {
			if ( is_array( $offer ) && self::quantity( $offer ) > 1 ) {
				return true;
			}
		}
		return false;
	}

	private static function unit_of( array $offer ): float {
		return (float) $offer['total']['amount'] / self::quantity( $offer );
	}

	/**
	 * Packungsgrößen: leer ohne Mehrstück-Angebote. Größen ohne kaufbares Angebot stehen ohne Preis da (available false),
	 * außer bei $only_available.
	 *
	 * @param array<int, array> $offers Angebote (Presenter::offers()).
	 * @return array<int, array{quantity: int, offer: ?array, offers: int, total: ?float, unit: ?float, shipping_known: bool, saving: ?array{amount: float, percent: int}, best: bool, available: bool}>
	 */
	public static function sizes( array $offers, bool $only_available = false, string $sort = 'quantity' ): array {
		if ( ! self::has_packs( $offers ) ) {
			return array();
		}
		$groups = array();
		foreach ( $offers as $offer ) {
			if ( ! is_array( $offer ) ) {
				continue;
			}
			$n              = self::quantity( $offer );
			$groups[ $n ] ??= array();
			if ( self::buyable( $offer ) ) {
				$groups[ $n ][] = $offer;
			}
		}
		$sizes = array();
		foreach ( $groups as $n => $list ) {
			usort( $list, static fn( $a, $b ) => self::unit_of( $a ) <=> self::unit_of( $b ) );
			$offer   = $list[0] ?? null;
			$sizes[] = array(
				'quantity'       => (int) $n,
				'offer'          => $offer,
				'offers'         => count( $list ),
				'total'          => $offer ? round( (float) $offer['total']['amount'], 2 ) : null,
				'unit'           => $offer ? round( self::unit_of( $offer ), 2 ) : null,
				'shipping_known' => $offer ? is_array( $offer['shipping'] ?? null ) : false,
				'saving'         => null,
				'best'           => false,
				'available'      => null !== $offer,
			);
		}
		$single = null;
		foreach ( $sizes as $size ) {
			if ( 1 === $size['quantity'] && null !== $size['unit'] ) {
				$single = $size['unit'];
			}
		}
		foreach ( $sizes as $i => $size ) {
			if ( null === $single || 1 === $size['quantity'] || null === $size['unit'] || $single <= 0 ) {
				continue;
			}
			$amount  = round( $single - $size['unit'], 2 );
			$percent = (int) round( ( 1 - $size['unit'] / $single ) * 100 );
			if ( $amount >= 0.01 && $percent >= 1 ) {
				$sizes[ $i ]['saving'] = array(
					'amount'  => $amount,
					'percent' => $percent,
				);
			}
		}
		$available = array_keys( array_filter( $sizes, static fn( $s ) => $s['available'] ) );
		if ( count( $available ) >= 2 ) {
			usort( $available, static fn( $a, $b ) => array( $sizes[ $a ]['unit'], $sizes[ $a ]['quantity'] ) <=> array( $sizes[ $b ]['unit'], $sizes[ $b ]['quantity'] ) );
			$sizes[ $available[0] ]['best'] = true;
		}
		if ( $only_available ) {
			$sizes = array_values( array_filter( $sizes, static fn( $s ) => $s['available'] ) );
		}
		usort(
			$sizes,
			'unit' === $sort
				? static fn( $a, $b ) => array( $a['available'] ? 0 : 1, $a['unit'] ?? 0.0, $a['quantity'] ) <=> array( $b['available'] ? 0 : 1, $b['unit'] ?? 0.0, $b['quantity'] )
				: static fn( $a, $b ) => $a['quantity'] <=> $b['quantity']
		);
		return $sizes;
	}

	/**
	 * Hinweis im Preisvergleich: die Packung mit dem günstigsten Stückpreis, die mindestens $min % je Stück spart
	 * (gegenüber dem günstigsten Einzelstück, nur kaufbare Angebote); sonst null.
	 *
	 * @param array<int, array> $offers Angebote.
	 */
	public static function hint( array $offers, int $min = self::HINT_MIN ): ?array {
		$best = null;
		foreach ( self::sizes( $offers, true ) as $size ) {
			if ( $size['quantity'] < 2 || ! $size['saving'] || $size['saving']['percent'] < max( 1, $min ) ) {
				continue;
			}
			if ( null === $best || $size['unit'] < $best['unit'] ) {
				$best = $size;
			}
		}
		return $best;
	}

	/**
	 * Angebote je Stückzahl für die Reiter im Preisvergleich, aufsteigend (1 = „Einzeln“ zuerst). Leer, wenn es nicht
	 * mindestens zwei Größen mit kaufbarem Angebot gibt. Die Reihenfolge innerhalb einer Größe bleibt (Presenter).
	 *
	 * @param array<int, array> $offers Angebote (Presenter::offers()).
	 * @return array<int, array<int, array>> Stückzahl => Angebote
	 */
	public static function groups( array $offers ): array {
		if ( ! self::has_packs( $offers ) ) {
			return array();
		}
		$groups = array();
		$buy    = array();
		foreach ( $offers as $offer ) {
			if ( ! is_array( $offer ) ) {
				continue;
			}
			$n              = self::quantity( $offer );
			$groups[ $n ][] = $offer;
			if ( self::buyable( $offer ) ) {
				$buy[ $n ] = true;
			}
		}
		if ( count( $buy ) < 2 ) {
			return array();
		}
		$groups = array_intersect_key( $groups, $buy );
		ksort( $groups );
		return $groups;
	}

	/** Packungsgrößen im Preisvergleich: Attribut packs (off, hint, tabs) vor der Einstellung. */
	public static function mode( string $attr, string $setting ): string {
		$attr = strtolower( trim( $attr ) );
		if ( in_array( $attr, self::MODES, true ) ) {
			return $attr;
		}
		$setting = strtolower( trim( $setting ) );
		return in_array( $setting, self::MODES, true ) ? $setting : 'off';
	}

	/** Box „Packungsgrößen“ unter der Produktbox? Attribut packs_box (1/0) vor der Einstellung. */
	public static function in_box( string $attr, bool $setting ): bool {
		$attr = strtolower( trim( $attr ) );
		if ( in_array( $attr, array( '1', 'true', 'yes', 'ja' ), true ) ) {
			return true;
		}
		if ( in_array( $attr, array( '0', 'false', 'no', 'nein' ), true ) ) {
			return false;
		}
		return $setting;
	}

	/** Sortierung aus dem Attribut sort (quantity bzw. unit; Aliasse stück, stückpreis, price). */
	public static function sort( string $raw ): string {
		$raw = strtolower( trim( $raw ) );
		$map = array(
			'unit'       => 'unit',
			'unit_price' => 'unit',
			'price'      => 'unit',
			'stückpreis' => 'unit',
			'stueckpreis' => 'unit',
		);
		return $map[ $raw ] ?? 'quantity';
	}

	/** Schwelle des Hinweises in % (1–50, sonst Standard). */
	public static function min_percent( $raw ): int {
		$n = (int) $raw;
		return $n >= 1 ? min( 50, $n ) : self::HINT_MIN;
	}

	/** Name einer Packungsgröße: „Einzeln“ bzw. „3er-Pack“. */
	public static function label( int $quantity ): string {
		/* translators: %s: number of pieces in the pack, e.g. 3 → "3-pack" */
		return 1 === $quantity ? __( 'Single', 'affilinode' ) : sprintf( __( '%s-pack', 'affilinode' ), number_format_i18n( $quantity ) );
	}

	/** Überschrift der Box: eigener Text oder „Packungsgrößen“. */
	public static function heading( string $custom ): string {
		$custom = trim( $custom );
		return '' !== $custom && '0' !== $custom && '1' !== $custom ? $custom : __( 'Pack sizes', 'affilinode' );
	}

	/**
	 * Betrag im Format eines vorhandenen Preises derselben Antwort (Dezimal- und Tausendertrenner, Währung an der
	 * gleichen Stelle): 4,99 € aus „14,97 €“, €4.99 aus „€14.97“. Ohne Vorlage: 4,99 EUR.
	 *
	 * @param array $sample money der API (amount, currency, formatted).
	 */
	public static function money( float $amount, array $sample ): string {
		$formatted = (string) ( $sample['formatted'] ?? '' );
		if ( preg_match( '/\d[\d.,\x{00A0}\x{202F}\' ]*\d|\d/u', $formatted, $m, PREG_OFFSET_CAPTURE ) ) {
			$token   = $m[0][0];
			$decimal = preg_match( '/([.,])\d{1,2}$/', $token, $d ) ? $d[1] : ( str_contains( $token, ',' ) && ! str_contains( $token, '.' ) ? '.' : ',' );
			$thousand = preg_match( '/\d([.,\x{00A0}\x{202F}\' ])\d{3}(?!\d)/u', $token, $t ) && $t[1] !== $decimal ? $t[1] : ( ',' === $decimal ? '.' : ',' );
			$number  = number_format( $amount, 2, $decimal, $thousand );
			return substr( $formatted, 0, $m[0][1] ) . $number . substr( $formatted, $m[0][1] + strlen( $token ) );
		}
		return number_format( $amount, 2, ',', '.' ) . ' ' . (string) ( $sample['currency'] ?? 'EUR' );
	}

	/**
	 * Anzeigewerte einer Größe für die Vorlagen: Beträge formatiert wie die Preise des Angebots.
	 *
	 * @param array $size Eintrag aus sizes().
	 * @return array<string, mixed>
	 */
	public static function view( array $size ): array {
		$offer  = is_array( $size['offer'] ?? null ) ? $size['offer'] : null;
		$sample = $offer ? (array) $offer['total'] : array();
		return $size + array(
			'label'      => self::label( (int) $size['quantity'] ),
			'total_text' => $offer ? (string) ( $offer['total']['formatted'] ?? '' ) : '',
			'unit_text'  => null !== $size['unit'] && $offer ? ( (int) $size['quantity'] > 1 && ! empty( $offer['unitPrice']['formatted'] ) ? (string) $offer['unitPrice']['formatted'] : self::money( (float) $size['unit'], $sample ) ) : '',
			'save_text'  => $size['saving'] && $offer ? self::money( (float) $size['saving']['amount'], $sample ) : '',
		);
	}

	/**
	 * Satz des Hinweises: „Im 3er-Pack kostet ein Stück 4,99 € – 1,01 € (17 %) weniger als einzeln.“
	 *
	 * @param array $size Eintrag aus hint().
	 */
	public static function hint_text( array $size ): string {
		$view = self::view( $size );
		return sprintf(
			/* translators: 1: number of pieces, 2: price per piece, 3: saving per piece, 4: saving in percent */
			__( 'In a %1$s-pack, one piece costs %2$s – %3$s (%4$s %%) less than buying singly.', 'affilinode' ),
			number_format_i18n( (int) $size['quantity'] ),
			$view['unit_text'],
			$view['save_text'],
			number_format_i18n( (int) ( $size['saving']['percent'] ?? 0 ) )
		);
	}
}
