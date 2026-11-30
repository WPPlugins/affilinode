<?php
/**
 * Folgekosten-/Stromkostenrechner – [affilinode_energy id="…" compare="…" years="5" price="…"] (#112).
 *
 * Reine Helfer (ohne WordPress-Zustand außer Übersetzungen, testbar in bin/energy-test.php): Rechenregel je
 * Produktart, Verbrauchswerte aus dem Datenblatt des Produkts (GET /v1/products → specs), Annahmen aus Attributen
 * und Einstellungen, Kosten je Jahr und für den Zeitraum, Vergleichssatz, Zahlenformat und das Modell für
 * templates/energy.php. assets/js/energy.js rechnet dieselben Formeln live nach, wenn Besucher die Annahmen ändern;
 * ohne JavaScript stehen die Standardannahmen sichtbar da.
 *
 * Rechenregeln – Verbrauch vom EU-Energielabel (EPREL), Nutzung als Annahme, von Besuchern änderbar:
 * - annual  Kühl- und Gefriergeräte: kWh pro Jahr (annual_energy); das Label rechnet mit Dauerbetrieb (365 Tage).
 * - cycles  Waschmaschine, Geschirrspüler, Wäschetrockner: kWh je 100 Zyklen (energy_per_100_cycles) / 100 × Zyklen
 *           pro Woche × 52; Wasser in l je Zyklus (water_consumption) × Zyklen pro Woche × 52 / 1000 = m³. Standard wie
 *           das frühere EU-Label: 220 Wasch-, 280 Spül- bzw. 160 Trockengänge im Jahr (4,2 / 5,4 / 3,1 pro Woche).
 * - hours   Fernseher und Monitore: Leistungsaufnahme im Ein-Zustand in W (power_consumption, auf dem heutigen Label
 *           als kWh je 1000 h – dieselbe Zahl) × Stunden pro Tag × 365 / 1000. Standard 4 h/Tag wie das frühere
 *           TV-Label; Lampen und LED-Streifen 2,7 h/Tag (1000 h im Jahr wie das frühere Lampenlabel).
 * - Andere Produktarten mit Leistungsaufnahme: wie hours mit 1 h/Tag – als grobe Schätzung gekennzeichnet
 *   (Nennleistung aus dem Datenblatt, kein Labelwert).
 * Kosten: kWh × Strompreis (ct/kWh) / 100 + m³ × Wasserpreis (€/m³), mal Jahre – ohne Preissteigerung und Abzinsung.
 *
 * Bewusst nur Folgekosten, nie der Kaufpreis: Die Box rechnet nicht mit Angebotspreisen. „In 5 Jahren 120 € weniger
 * Stromkosten“ vergleicht Verbrauchswerte des Labels mit dem Strompreis der Website – kein Preisvergleich, keine
 * Preisverfolgung im Sinne der Amazon-Richtlinie 6(y) (Policy.php). Darum keine Sperre wie bei „Preis-Leistung“ in
 * [affilinode_top] (dort fließen Angebotspreise in die Rangfolge). Der optionale Button zeigt das beste Angebot wie
 * jede andere Box (mit den üblichen Preisregeln).
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class Energy {

	/** Zeitraum in Jahren. */
	public const YEARS = array(
		'default' => 5,
		'min'     => 1,
		'max'     => 20,
	);

	/** Strompreis in ct/kWh (Einstellung energy_price; Standard als Annahme gekennzeichnet). */
	public const PRICE = array(
		'default' => 35.0,
		'min'     => 1.0,
		'max'     => 200.0,
	);

	/** Wasser- und Abwasserpreis in €/m³ (Einstellung water_price). */
	public const WATER = array(
		'default' => 4.5,
		'min'     => 0.0,
		'max'     => 20.0,
	);

	/** Zyklen pro Woche (Eingabe). */
	public const CYCLES = array(
		'min' => 0.1,
		'max' => 28.0,
	);

	/** Stunden pro Tag (Eingabe). */
	public const HOURS = array(
		'min' => 0.1,
		'max' => 24.0,
	);

	public const WEEKS = 52;
	public const DAYS  = 365;

	/**
	 * Rechenregel je Produktart (Schlüssel der Taxonomie; Unterarten über productType.path). energy/water = Feld im
	 * Datenblatt, cycles/hours = Standardannahme pro Woche bzw. Tag.
	 */
	private const RULES = array(
		'refrigerator'    => array(
			'kind'   => 'annual',
			'energy' => 'annual_energy',
		),
		// 220 Waschgänge im Jahr (früheres Label 1061/2010)
		'washing_machine' => array(
			'kind'   => 'cycles',
			'energy' => 'energy_per_100_cycles',
			'water'  => 'water_consumption',
			'cycles' => 4.2,
		),
		// 280 Spülgänge im Jahr (früheres Label 1059/2010)
		'dishwasher'      => array(
			'kind'   => 'cycles',
			'energy' => 'energy_per_100_cycles',
			'water'  => 'water_consumption',
			'cycles' => 5.4,
		),
		// 160 Trockengänge im Jahr (früheres Label 392/2012)
		'tumble_dryer'    => array(
			'kind'   => 'cycles',
			'energy' => 'energy_per_100_cycles',
			'cycles' => 3.1,
		),
		// 4 h am Tag (früheres TV-Label 1062/2010); das heutige Label nennt kWh je 1000 h = W im Ein-Zustand
		'television'      => array(
			'kind'   => 'hours',
			'energy' => 'power_consumption',
			'hours'  => 4.0,
		),
		'monitor'         => array(
			'kind'   => 'hours',
			'energy' => 'power_consumption',
			'hours'  => 4.0,
		),
		// 1000 h im Jahr (früheres Lampenlabel 874/2012)
		'smart_bulb'      => array(
			'kind'   => 'hours',
			'energy' => 'power_consumption',
			'hours'  => 2.7,
		),
		'led_strip'       => array(
			'kind'   => 'hours',
			'energy' => 'power_consumption',
			'hours'  => 2.7,
		),
	);

	/** Alle anderen Produktarten: Nennleistung × 1 h/Tag – nur eine grobe Schätzung. */
	private const FALLBACK = array(
		'kind'   => 'hours',
		'energy' => 'power_consumption',
		'hours'  => 1.0,
	);

	/** Felder der Energieeffizienzklasse (Haushaltsgeräte und Bildschirme bzw. Licht). */
	private const CLASS_FIELDS = array( 'energy_class', 'energy_class_light' );

	/** Produktarten mit eigener Regel (Tests, Doku). @return string[] */
	public static function types(): array {
		return array_keys( self::RULES );
	}

	/**
	 * Rechenregel eines Produkts: die der speziellsten Art im Pfad, sonst die grobe Regel über die Leistungsaufnahme.
	 *
	 * @param array $product publicProduct.
	 * @return array{key: string, kind: string, energy: string, water: string, cycles: float, hours: float, rough: bool}
	 */
	public static function rule( array $product ): array {
		$type = (array) ( $product['productType'] ?? array() );
		$path = array_map( 'strval', (array) ( $type['path'] ?? array() ) );
		$path = $path ? $path : array( (string) ( $type['key'] ?? '' ) );
		$key  = '';
		foreach ( array_reverse( $path ) as $candidate ) {
			if ( isset( self::RULES[ $candidate ] ) ) {
				$key = $candidate;
				break;
			}
		}
		$rule = '' !== $key ? self::RULES[ $key ] : self::FALLBACK;
		return array(
			'key'    => '' !== $key ? $key : 'power',
			'kind'   => $rule['kind'],
			'energy' => $rule['energy'],
			'water'  => (string) ( $rule['water'] ?? '' ),
			'cycles' => (float) ( $rule['cycles'] ?? 0 ),
			'hours'  => (float) ( $rule['hours'] ?? 0 ),
			'rough'  => '' === $key,
		);
	}

	/**
	 * Ein Feld aus dem Datenblatt (specs der API): Bezeichnung, Anzeigewert, Rohwert (Basiseinheit der Taxonomie).
	 *
	 * @param array $product publicProduct.
	 * @return array{label: string, value: string, raw: mixed}|null
	 */
	public static function spec( array $product, string $key ): ?array {
		foreach ( (array) ( $product['specs'] ?? array() ) as $group ) {
			foreach ( (array) ( $group['items'] ?? array() ) as $item ) {
				if ( is_array( $item ) && $key === ( $item['key'] ?? null ) && '' !== trim( (string) ( $item['value'] ?? '' ) ) ) {
					return array(
						'label' => trim( (string) ( $item['label'] ?? '' ) ),
						'value' => trim( (string) $item['value'] ),
						'raw'   => $item['raw'] ?? null,
					);
				}
			}
		}
		// Das Datenblatt blendet die unspezifische Leistungsaufnahme aus, sobald der Betriebswert vorhanden ist.
		if ( 'power_consumption' === $key ) {
			return self::spec( $product, 'power_consumption_active' );
		}
		return null;
	}

	/**
	 * Verbrauchswerte eines Produkts nach seiner Rechenregel; null ohne (positiven) Verbrauchswert.
	 *
	 * @param array $product publicProduct.
	 * @return array{rule: array, energy: float, water: ?float, facts: array<int, array{label: string, value: string}>, class: ?array{label: string, value: string}}|null
	 */
	public static function consumption( array $product ): ?array {
		$rule   = self::rule( $product );
		$energy = self::spec( $product, $rule['energy'] );
		if ( null === $energy || ! is_numeric( $energy['raw'] ) || (float) $energy['raw'] <= 0 ) {
			return null;
		}
		$facts = array( self::fact( $energy ) );
		$water = '' !== $rule['water'] ? self::spec( $product, $rule['water'] ) : null;
		if ( null !== $water && ( ! is_numeric( $water['raw'] ) || (float) $water['raw'] <= 0 ) ) {
			$water = null;
		}
		if ( null !== $water ) {
			$facts[] = self::fact( $water );
		}
		$class = null;
		foreach ( self::CLASS_FIELDS as $field ) {
			$found = self::spec( $product, $field );
			if ( null !== $found ) {
				$class = self::fact( $found );
				break;
			}
		}
		return array(
			'rule'   => $rule,
			'energy' => (float) $energy['raw'],
			'water'  => null !== $water ? (float) $water['raw'] : null,
			'facts'  => $facts,
			'class'  => $class,
		);
	}

	/** @param array{label: string, value: string} $spec */
	private static function fact( array $spec ): array {
		return array(
			'label' => $spec['label'],
			'value' => $spec['value'],
		);
	}

	/** Zeitraum aus dem Attribut years (1–20, sonst 5). */
	public static function years( string $raw ): int {
		$n = (int) trim( $raw );
		return $n >= self::YEARS['min'] ? min( self::YEARS['max'], $n ) : self::YEARS['default'];
	}

	/**
	 * Dezimalzahl aus einem Attribut oder einer Einstellung („35“, „32,5“, „4.50“) in den Grenzen von $range; leer bzw.
	 * keine Zahl = $default (ebenfalls begrenzt).
	 *
	 * @param array{min: float, max: float} $range Grenzen.
	 */
	public static function decimal( string $raw, array $range, float $default ): float {
		$raw   = str_replace( ',', '.', trim( $raw ) );
		$value = is_numeric( $raw ) ? (float) $raw : $default;
		return max( (float) $range['min'], min( (float) $range['max'], $value ) );
	}

	/**
	 * Annahmen: Attribute vor Einstellungen vor Standards der Rechenregel.
	 *
	 * @param array $rule rule().
	 * @param array $a    Attribute (years, price, water, cycles, hours).
	 * @return array{years: int, price: float, water: float, cycles: float, hours: float}
	 */
	public static function assumptions( array $rule, array $a, float $price, float $water ): array {
		return array(
			'years'  => self::years( (string) ( $a['years'] ?? '' ) ),
			'price'  => self::decimal( (string) ( $a['price'] ?? '' ), self::PRICE, $price ),
			'water'  => self::decimal( (string) ( $a['water'] ?? '' ), self::WATER, $water ),
			'cycles' => 'cycles' === $rule['kind'] ? self::decimal( (string) ( $a['cycles'] ?? '' ), self::CYCLES, (float) $rule['cycles'] ) : 0.0,
			'hours'  => 'hours' === $rule['kind'] ? self::decimal( (string) ( $a['hours'] ?? '' ), self::HOURS, (float) $rule['hours'] ) : 0.0,
		);
	}

	/**
	 * Verbrauch und Kosten eines Produkts (ungerundet; gerundet wird erst in der Anzeige).
	 *
	 * @param array $consumption consumption().
	 * @param array $assume      assumptions().
	 * @return array{kwh: float, m3: ?float, power: float, water: ?float, year: float, total: float}
	 */
	public static function costs( array $consumption, array $assume ): array {
		$energy = (float) $consumption['energy'];
		$kwh    = match ( $consumption['rule']['kind'] ) {
			'annual' => $energy,
			'cycles' => $energy / 100 * $assume['cycles'] * self::WEEKS,
			default  => $energy * $assume['hours'] * self::DAYS / 1000,
		};
		$m3    = 'cycles' === $consumption['rule']['kind'] && null !== $consumption['water'] ? $consumption['water'] * $assume['cycles'] * self::WEEKS / 1000 : null;
		$power = $kwh * $assume['price'] / 100;
		$water = null !== $m3 ? $m3 * $assume['water'] : null;
		$year  = $power + ( $water ?? 0.0 );
		return array(
			'kwh'   => $kwh,
			'm3'    => $m3,
			'power' => $power,
			'water' => $water,
			'year'  => $year,
			'total' => $year * $assume['years'],
		);
	}

	/** Lassen sich zwei Produkte mit denselben Annahmen vergleichen? Nur bei derselben Rechenregel. */
	public static function comparable( array $a, array $b ): bool {
		return $a['rule']['key'] === $b['rule']['key'];
	}

	/**
	 * Satzvorlagen des Vergleichs (%1$d Jahre, %2$s Betrag, %3$s anderes Produkt) – je Einzahl und Mehrzahl, damit
	 * energy.js nach geänderten Jahren die passende Form nimmt.
	 *
	 * @return array{less: string[], more: string[], same: string[]}
	 */
	public static function verdict_texts( bool $water ): array {
		if ( $water ) {
			return array(
				/* translators: 1: number of years, 2: amount of money, 3: name of the other product */
				'less' => array( _n( 'In %1$d year about %2$s less electricity and water costs than “%3$s”.', 'In %1$d years about %2$s less electricity and water costs than “%3$s”.', 1, 'affilinode' ), _n( 'In %1$d year about %2$s less electricity and water costs than “%3$s”.', 'In %1$d years about %2$s less electricity and water costs than “%3$s”.', 2, 'affilinode' ) ),
				/* translators: 1: number of years, 2: amount of money, 3: name of the other product */
				'more' => array( _n( 'In %1$d year about %2$s more electricity and water costs than “%3$s”.', 'In %1$d years about %2$s more electricity and water costs than “%3$s”.', 1, 'affilinode' ), _n( 'In %1$d year about %2$s more electricity and water costs than “%3$s”.', 'In %1$d years about %2$s more electricity and water costs than “%3$s”.', 2, 'affilinode' ) ),
				/* translators: 1: number of years, 3: name of the other product */
				'same' => array( _n( 'In %1$d year about the same electricity and water costs as “%3$s”.', 'In %1$d years about the same electricity and water costs as “%3$s”.', 1, 'affilinode' ), _n( 'In %1$d year about the same electricity and water costs as “%3$s”.', 'In %1$d years about the same electricity and water costs as “%3$s”.', 2, 'affilinode' ) ),
			);
		}
		return array(
			/* translators: 1: number of years, 2: amount of money, 3: name of the other product */
			'less' => array( _n( 'In %1$d year about %2$s less electricity costs than “%3$s”.', 'In %1$d years about %2$s less electricity costs than “%3$s”.', 1, 'affilinode' ), _n( 'In %1$d year about %2$s less electricity costs than “%3$s”.', 'In %1$d years about %2$s less electricity costs than “%3$s”.', 2, 'affilinode' ) ),
			/* translators: 1: number of years, 2: amount of money, 3: name of the other product */
			'more' => array( _n( 'In %1$d year about %2$s more electricity costs than “%3$s”.', 'In %1$d years about %2$s more electricity costs than “%3$s”.', 1, 'affilinode' ), _n( 'In %1$d year about %2$s more electricity costs than “%3$s”.', 'In %1$d years about %2$s more electricity costs than “%3$s”.', 2, 'affilinode' ) ),
			/* translators: 1: number of years, 3: name of the other product */
			'same' => array( _n( 'In %1$d year about the same electricity costs as “%3$s”.', 'In %1$d years about the same electricity costs as “%3$s”.', 1, 'affilinode' ), _n( 'In %1$d year about the same electricity costs as “%3$s”.', 'In %1$d years about the same electricity costs as “%3$s”.', 2, 'affilinode' ) ),
		);
	}

	/**
	 * Vergleichssatz für das erste Produkt gegenüber dem zweiten: „In 5 Jahren rund 120 € weniger Stromkosten als …“.
	 * Unter 1 € Unterschied (gerundet) „etwa gleich“.
	 *
	 * @param float $diff Gesamtkosten des ersten minus die des zweiten Produkts.
	 */
	public static function verdict( float $diff, int $years, string $other, bool $water, string $lang ): string {
		$texts  = self::verdict_texts( $water );
		$amount = round( abs( $diff ) );
		$which  = $amount < 1 ? 'same' : ( $diff < 0 ? 'less' : 'more' );
		return sprintf( $texts[ $which ][ 1 === $years ? 0 : 1 ], $years, self::money( $amount, $lang, 0 ), $other );
	}

	/** Sprache für das Zahlenformat aus einer Locale (de-DE → de). */
	public static function lang( string $locale ): string {
		return strtolower( substr( trim( $locale ), 0, 2 ) );
	}

	/** Zahl im Format der Sprache: Englisch 1,234.5, sonst 1.234,5 (wie energy.js). */
	public static function number( float $value, int $decimals, string $lang ): string {
		return 'en' === $lang ? number_format( $value, $decimals, '.', ',' ) : number_format( $value, $decimals, ',', '.' );
	}

	/** Betrag in Euro: Englisch €1,234.50, sonst 1.234,50 € (wie energy.js). */
	public static function money( float $value, string $lang, int $decimals = 2 ): string {
		$number = self::number( $value, $decimals, $lang );
		return 'en' === $lang ? '€' . $number : $number . "\u{00A0}€";
	}

	/** Annahme kurz: höchstens zwei Nachkommastellen, ohne Nullen am Ende (35, 4,2, 32,5). */
	public static function short( float $value, string $lang ): string {
		$decimals = abs( $value - round( $value ) ) < 0.005 ? 0 : ( abs( $value * 10 - round( $value * 10 ) ) < 0.05 ? 1 : 2 );
		return self::number( $value, $decimals, $lang );
	}

	/** Energiemenge: unter 10 kWh mit einer Nachkommastelle. */
	public static function kwh( float $value, string $lang ): string {
		return self::number( $value, $value < 10 ? 1 : 0, $lang ) . "\u{00A0}kWh";
	}

	/** Wassermenge in m³ mit einer Nachkommastelle. */
	public static function m3( float $value, string $lang ): string {
		return self::number( $value, 1, $lang ) . "\u{00A0}m³";
	}

	/** Überschrift: eigener Text, sonst „Folgekosten“. */
	public static function heading( string $custom ): string {
		$custom = trim( $custom );
		return '' !== $custom && '0' !== $custom && '1' !== $custom ? $custom : __( 'Running costs', 'affilinode' );
	}

	/**
	 * Modell für templates/energy.php und energy.js.
	 *
	 * @param array<int, array{title: string, consumption: array}> $cols   Ein oder zwei Produkte (das erste ist das
	 *                                                                       Hauptprodukt; das zweite nur bei gleicher
	 *                                                                       Rechenregel).
	 * @param array                                                $assume assumptions().
	 * @return array<string, mixed>
	 */
	public static function model( array $cols, array $assume, string $lang ): array {
		$rule  = $cols[0]['consumption']['rule'];
		$water = false;
		foreach ( $cols as $col ) {
			$water = $water || null !== $col['consumption']['water'];
		}
		$out = array();
		foreach ( $cols as $col ) {
			$costs = self::costs( $col['consumption'], $assume );
			$out[] = array(
				'title' => $col['title'],
				'facts' => $col['consumption']['facts'],
				'class' => $col['consumption']['class'],
				'costs' => $costs,
				'text'  => array(
					'kwh'   => self::kwh( $costs['kwh'], $lang ),
					'power' => self::money( $costs['power'], $lang ),
					'm3'    => null !== $costs['m3'] ? self::m3( $costs['m3'], $lang ) : '',
					'water' => null !== $costs['water'] ? self::money( $costs['water'], $lang ) : '',
					'year'  => self::money( $costs['year'], $lang ),
					'total' => self::money( $costs['total'], $lang ),
				),
			);
		}
		$years   = (int) $assume['years'];
		$verdict = isset( $out[1] ) ? self::verdict( $out[0]['costs']['total'] - $out[1]['costs']['total'], $years, $out[1]['title'], $water, $lang ) : '';
		/* translators: %d: number of years */
		$in_years = array( _n( 'In %d year', 'In %d years', 1, 'affilinode' ), _n( 'In %d year', 'In %d years', 2, 'affilinode' ) );
		/* translators: %d: number of years */
		$n_years = array( _n( '%d year', '%d years', 1, 'affilinode' ), _n( '%d year', '%d years', 2, 'affilinode' ) );
		$plural  = 1 === $years ? 0 : 1;
		return array(
			'kind'     => $rule['kind'],
			'rule'     => $rule['key'],
			'rough'    => $rule['rough'],
			'water'    => $water,
			'cols'     => $out,
			'verdict'  => $verdict,
			'assume'   => $assume,
			'text'     => array(
				'price'    => self::short( $assume['price'], $lang ),
				'water'    => self::number( $assume['water'], 2, $lang ),
				'cycles'   => self::short( $assume['cycles'], $lang ),
				'hours'    => self::short( $assume['hours'], $lang ),
				'years'    => sprintf( $n_years[ $plural ], $years ),
				'in_years' => sprintf( $in_years[ $plural ], $years ),
			),
			// Für energy.js: Verbrauchswerte, Annahmen und Satzvorlagen – gerechnet wird dort mit denselben Formeln
			'config'   => array(
				'kind'    => $rule['kind'],
				'lang'    => $lang,
				'cols'    => array_map(
					static fn( $col ) => array(
						'energy' => (float) $col['consumption']['energy'],
						'water'  => $col['consumption']['water'],
					),
					$cols
				),
				'titles'  => array_column( $cols, 'title' ),
				'assume'  => $assume,
				'texts'   => self::verdict_texts( $water ) + array(
					'inYears' => $in_years,
					'years'   => $n_years,
				),
			),
		);
	}
}
