<?php
/**
 * Demo-Datenquelle: liefert fiktive Produkte und Listen aus demo/*.json im Format der Public API.
 *
 * Reines PHP ohne WordPress-Abhängigkeiten (wird auch von bin/preview.php genutzt).
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class DemoSource {

	private ?array $data  = null;
	private ?array $lists = null;

	public function __construct( private string $dir, private ?int $now = null ) {}

	/**
	 * Wie GET /v1/products (inkl. resolved).
	 *
	 * @param string[] $ids Kennungen.
	 */
	public function products( array $ids, string $locale = 'de-DE', string $country = 'DE' ): array {
		// Geräte mit Energielabel (Folgekosten, #112) und der Sensor mit Packungsgrößen (#121) nur hier – Listen, Suche und
		// Vergleich bleiben bei den Smartphones
		$index = $this->index( $locale, $country ) + $this->energy_devices( $locale, $country ) + $this->pack_devices( $locale, $country );
		$out   = array(
			'products' => array(),
			'resolved' => array(),
			'missing'  => array(),
		);
		$added = array();
		foreach ( $ids as $id ) {
			$central = $this->resolve( $id );
			if ( null === $central || ! isset( $index[ $central ] ) ) {
				$out['missing'][] = $id;
				continue;
			}
			$out['resolved'][ $id ] = $central;
			if ( ! isset( $added[ $central ] ) ) {
				$out['products'][]   = $index[ $central ];
				$added[ $central ] = true;
			}
		}
		return $out;
	}

	/**
	 * Wie GET /v1/compare. Mit replace=true ersetzt die Demo wie die API: products[i] ist der Ersatz,
	 * products[i].replacement.product das ersetzte Original.
	 *
	 * @param string[] $ids Kennungen.
	 */
	public function compare( array $ids, string $locale = 'de-DE', string $country = 'DE', bool $replace = true ): array {
		$index    = $this->index( $locale, $country );
		$products = array();
		foreach ( $ids as $id ) {
			$central = $this->resolve( $id );
			if ( null === $central || ! isset( $index[ $central ] ) ) {
				continue;
			}
			$product = $index[ $central ];
			if ( $replace && ! empty( $product['replacement']['product'] ) && 'available' !== $product['status'] ) {
				$original = $product;
				unset( $original['replacement'] );
				$product                = $product['replacement']['product'];
				$product['replacement'] = array(
					'relation' => $original['replacement']['relation'] ?? $index[ $central ]['replacement']['relation'],
					'reason'   => $index[ $central ]['replacement']['reason'],
					'product'  => $original,
				);
			} elseif ( ! $replace ) {
				$product['replacement'] = null;
			}
			$products[] = $product;
		}
		return array(
			'products'       => $products,
			'rows'           => Presenter::rows_from_specs( $products ),
			// Wie in der API: ein Vergleichstext nur bei genau zwei Produkten.
			'comparisonText' => 2 === count( $products )
				? 'Der Nordwave X5 hat mit 5.000 mAh den größeren Akku und 256 GB Speicher, der Lumo Pixel S wiegt dafür 168 statt 198 Gramm. Für lange Tage ohne Steckdose passt der X5 besser, für die Hosentasche der Pixel S.'
				: null,
		);
	}

	/** ID der Beispiel-Vergleichstabelle im Demo-Modus ([affilinode_compare table="…"]). */
	public const COMPARE_TABLE_ID = '00000000-0000-4000-8000-00000000c0de';

	/**
	 * Wie GET /v1/compare-tables/:id – eine Beispieltabelle mit Standard-, Datenblatt- und eigenen Zeilen und dem
	 * „Testsieger“, damit Aufbau und Gestaltung auch ohne Konto zu sehen sind. Andere IDs gibt es nicht.
	 */
	public function compare_table( string $id, string $locale = 'de-DE', string $country = 'DE', bool $replace = true ): ?array {
		if ( self::COMPARE_TABLE_ID !== $id ) {
			return null;
		}
		$compare = $this->compare( array( 'nw-x5', 'lm-pixel-s', 'ks-one-pro' ), $locale, $country, $replace );
		$rows    = array();
		foreach ( array( 'image', 'title', 'price', 'button', 'rating' ) as $key ) {
			$rows[] = array(
				'type'  => 'standard',
				'key'   => $key,
				'label' => null,
			);
		}
		foreach ( $compare['rows'] as $row ) {
			if ( in_array( $row['key'], array( 'display_size', 'battery', 'weight', 'storage' ), true ) ) {
				$rows[] = array( 'type' => 'field' ) + $row;
			}
		}
		$rows[] = array(
			'type'    => 'custom',
			'key'     => 'custom:sim',
			'label'   => 'Dual-SIM',
			'kind'    => 'yesno',
			'values'  => array( true, false, true ),
			'differs' => true,
		);
		$rows[] = array(
			'type'    => 'custom',
			'key'     => 'custom:fazit',
			'label'   => 'Testurteil',
			'kind'    => 'text',
			'values'  => array( 'Ausdauernd, großer Speicher', 'Kompakt und leicht', 'Beste Kamera <Profi>' ),
			'differs' => true,
		);
		$rows[] = array(
			'type'  => 'standard',
			'key'   => 'pros',
			'label' => null,
		);
		return array(
			'table'          => array(
				'id'              => self::COMPARE_TABLE_ID,
				'name'            => 'Demo: Smartphones',
				'updatedAt'       => '2026-10-06T08:00:00.000Z',
				'onlyDifferences' => false,
				'highlight'       => array(
					'productId' => 'lm-pixel-s',
					'badge'     => 'Testsieger',
				),
			),
			'products'       => $compare['products'],
			'rows'           => $rows,
			'missing'        => array(),
			'comparisonText' => null,
		);
	}

	/** ID des Beispiel-Produktberaters im Demo-Modus ([affilinode_advisor id="…"]). */
	public const ADVISOR_ID = '00000000-0000-4000-8000-0000000ad715';

	/**
	 * Wie GET /v1/advisors/:id – ein Beispielberater für Smartphones (Budget, Schwerpunkt, Dual-SIM), damit Ablauf
	 * und Gestaltung auch ohne Konto zu sehen sind. Andere IDs gibt es nicht.
	 */
	public function advisor( string $id ): ?array {
		if ( self::ADVISOR_ID !== $id ) {
			return null;
		}
		return array(
			'id'          => self::ADVISOR_ID,
			'name'        => 'Demo: Smartphone-Berater',
			'locale'      => 'de-DE',
			'productType' => array(
				'key'   => 'smartphone',
				'label' => 'Smartphone',
			),
			'intro'       => 'Drei kurze Fragen – wir zeigen dir passende Smartphones.',
			'questions'   => array(
				array(
					'id'      => 'q1',
					'type'    => 'range',
					'title'   => 'Wie viel möchtest du höchstens ausgeben?',
					'help'    => '',
					'any'     => 'Budget egal',
					'answers' => array(),
					'range'   => array(
						'min'        => 100,
						'max'        => 1500,
						'step'       => 50,
						'default'    => 800,
						'unitSymbol' => null,
						'currency'   => 'EUR',
						'op'         => 'max',
					),
				),
				array(
					'id'      => 'q2',
					'type'    => 'single',
					'title'   => 'Was ist dir am wichtigsten?',
					'help'    => 'Wähle den Punkt, der für dich den Ausschlag gibt.',
					'any'     => 'Egal',
					'answers' => array(
						array(
							'id'    => 'camera',
							'label' => 'Kamera',
						),
						array(
							'id'    => 'battery',
							'label' => 'Akkulaufzeit',
						),
						array(
							'id'    => 'compact',
							'label' => 'Handliche Größe',
						),
					),
					'range'   => null,
				),
				array(
					'id'      => 'q3',
					'type'    => 'yesno',
					'title'   => 'Brauchst du Dual-SIM?',
					'help'    => '',
					'any'     => null,
					'answers' => array(
						array(
							'id'    => 'yes',
							'label' => 'Ja',
						),
						array(
							'id'    => 'no',
							'label' => 'Nein',
						),
					),
					'range'   => null,
				),
			),
			'result'      => array(
				'count'     => 3,
				'bestBadge' => 'Beste Wahl',
			),
			'updatedAt'   => '2026-10-07T08:00:00.000Z',
		);
	}

	/**
	 * Wie GET /v1/advisors/:id/result – feste Reihenfolge je Schwerpunkt mit Begründungen.
	 *
	 * @param array<string, string> $query Advisor::query().
	 */
	public function advisor_result( string $id, array $query ): ?array {
		if ( self::ADVISOR_ID !== $id ) {
			return null;
		}
		$focus   = (string) ( $query['a[q2]'] ?? '' );
		$order   = match ( $focus ) {
			'camera' => array( 'ks-one-pro', 'lm-pixel-s', 'nw-x5' ),
			'compact' => array( 'lm-pixel-s', 'nw-x5', 'ks-one-pro' ),
			default => array( 'nw-x5', 'lm-pixel-s', 'ks-one-pro' ),
		};
		$reasons = array(
			'nw-x5'      => array( 'Großer Akku für zwei Tage', 'Viel Speicher' ),
			'lm-pixel-s' => array( 'Kompakt und leicht', 'Gute Testnote' ),
			'ks-one-pro' => array( 'Beste Kamera im Vergleich', 'Helles Display' ),
		);
		$items   = array();
		foreach ( $order as $i => $product ) {
			$why = $reasons[ $product ];
			if ( isset( $query['a[q1]'] ) && 'any' !== $query['a[q1]'] ) {
				$why[] = 'Im Budget';
			}
			$items[] = array(
				'productId' => $product,
				'rank'      => $i + 1,
				'score'     => array( 96, 81, 67 )[ $i ],
				'points'    => array( 9.6, 8.1, 6.7 )[ $i ],
				'best'      => 0 === $i,
				'reasons'   => $why,
				'product'   => array( 'id' => $product ),
			);
		}
		return array(
			'advisor'   => array(
				'id'        => self::ADVISOR_ID,
				'name'      => 'Demo: Smartphone-Berater',
				'updatedAt' => '2026-10-07T08:00:00.000Z',
			),
			'items'     => $items,
			'total'     => 3,
			'relaxed'   => 'yes' === ( $query['a[q3]'] ?? '' ) ? array(
				array(
					'questionId' => 'q3',
					'question'   => 'Brauchst du Dual-SIM?',
					'answer'     => 'Ja',
				),
			) : array(),
			'message'   => null,
			'bestBadge' => 'Beste Wahl',
			'answers'   => array(),
		);
	}

	/**
	 * Wie GET /v1/lists/:id.
	 */
	public function list( string $id, string $locale = 'de-DE', string $country = 'DE', int $limit = 0 ): ?array {
		$lists = $this->lists();
		$id    = (string) ( $lists['aliases'][ $id ] ?? $id );
		foreach ( (array) ( $lists['lists'] ?? array() ) as $list ) {
			if ( ( $list['list']['id'] ?? '' ) !== $id ) {
				continue;
			}
			$index = $this->index( $locale, $country );
			$items = array();
			foreach ( (array) $list['items'] as $item ) {
				if ( isset( $index[ $item['productId'] ] ) ) {
					$items[] = array(
						'position' => (int) $item['position'],
						'badge'    => $item['badge'],
						'note'     => $item['note'],
						'product'  => $index[ $item['productId'] ],
					);
				}
			}
			$total = count( $items );
			return array(
				'list'  => $list['list'],
				'items' => $limit > 0 ? array_slice( $items, 0, $limit ) : $items,
				'total' => $total,
			);
		}
		return null;
	}

	/**
	 * Wie GET /v1/products/:id/alternatives (#108). Die Demo rechnet nicht: Für die Vorschau stehen drei andere
	 * Demo-Produkte als günstigere Alternative, besser ausgestattet und Nachfolger, mit Beispiel-Begründungen.
	 *
	 * @param array<string, string> $query Alternatives::query() (kinds, limit, scope).
	 */
	public function alternatives( string $id, array $query = array(), string $locale = 'de-DE', string $country = 'DE' ): ?array {
		$central = $this->resolve( $id );
		$index   = $this->index( $locale, $country );
		if ( null === $central || ! isset( $index[ $central ] ) ) {
			return null;
		}
		$de     = 'de' === strtolower( substr( $locale, 0, 2 ) );
		$others = array_values( array_diff( array_keys( $index ), array( $central ) ) );
		$kinds  = Alternatives::kinds( (string) ( $query['kinds'] ?? '' ) );
		$demo   = array(
			'cheaper'   => array(
				'label'   => $de ? 'Günstigere Alternative' : 'Cheaper alternative',
				'reasons' => $de ? array( 'Ähnlich ausgestattet (88 % Übereinstimmung)', 'Gleiche Eckdaten: Display 6,1 Zoll · 5G' ) : array( 'Similar features (88 % match)', 'Same key data: display 6.1 in · 5G' ),
			),
			'better'    => array(
				'label'   => $de ? 'Besser ausgestattet' : 'Better equipped',
				'reasons' => $de ? array( 'Akkukapazität: 5.000 statt 4.000 mAh', 'Interner Speicher: 256 statt 128 GB' ) : array( 'Battery capacity: 5,000 instead of 4,000 mAh', 'Storage: 256 instead of 128 GB' ),
			),
			'successor' => array(
				'label'   => $de ? 'Nachfolger' : 'Successor',
				'reasons' => $de ? array( 'Bildwiederholrate: 120 statt 90 Hz' ) : array( 'Refresh rate: 120 instead of 90 Hz' ),
			),
		);
		$items = array();
		foreach ( array_keys( $demo ) as $i => $kind ) {
			if ( ! isset( $others[ $i ] ) || ! in_array( $kind, $kinds, true ) ) {
				continue;
			}
			$items[ $kind ] = array(
				'kind'         => $kind,
				'label'        => $demo[ $kind ]['label'],
				'neutralLabel' => 'cheaper' === $kind ? 'Alternative' : $demo[ $kind ]['label'],
				'productId'    => $others[ $i ],
				'similarity'   => 'successor' === $kind ? null : 88,
				'reasons'      => $demo[ $kind ]['reasons'],
				'amazonPrice'  => false,
			);
		}
		return array(
			'productId'   => $central,
			'productType' => $index[ $central ]['productType'] ?? null,
			// Reihenfolge der Anfrage
			'items'       => array_values( array_filter( array_map( static fn( $k ) => $items[ $k ] ?? null, $kinds ) ) ),
		);
	}

	/**
	 * Wie GET /v1/products/:id/complements (Issue #231). Die Demo kennt keine bestätigten Paare: Für die Vorschau stehen die
	 * ersten anderen Demo-Produkte als „Dazu passt auch“.
	 *
	 * @param array<string, string> $query Complements::query() (limit, scope).
	 */
	public function complements( string $id, array $query = array(), string $locale = 'de-DE', string $country = 'DE' ): ?array {
		$central = $this->resolve( $id );
		$index   = $this->index( $locale, $country );
		if ( null === $central || ! isset( $index[ $central ] ) ) {
			return null;
		}
		$others = array_values( array_diff( array_keys( $index ), array( $central ) ) );
		$limit  = Complements::limit( (string) ( $query['limit'] ?? '' ) );
		return array(
			'productId' => $central,
			'items'     => array_map(
				static fn( $other ) => array(
					'productId' => $other,
					'reason'    => null,
				),
				array_slice( $others, 0, min( 2, $limit ) )
			),
		);
	}

	/** Code der Demo-Packliste und des Demo-Reiseplans (Demo-Modus, Vorschau). */
	public const PACKING_CODE = 'demo-strandurlaub';
	public const TRIP_CODE    = 'demo-staedtetrip';

	/**
	 * Produkt und Sprache der Fakten-Boxen: Kopf wie die API ({product: id, title, brand}, locale, texts). null, wenn die Demo
	 * das Produkt nicht kennt.
	 *
	 * @return array{product: array, locale: string, lang: string}|null
	 */
	private function fact_head( string $id, string $locale ): ?array {
		$found = $this->products( array( $id ), $locale, 'DE' )['products'][0] ?? null;
		if ( ! is_array( $found ) ) {
			return null;
		}
		return array(
			'product' => array(
				'id'    => (string) $found['id'],
				'title' => (string) $found['title'],
				'brand' => isset( $found['brand'] ) ? (string) $found['brand'] : null,
			),
			'locale'  => $locale,
			'lang'    => 'de' === strtolower( substr( $locale, 0, 2 ) ) ? 'de' : 'en',
		);
	}

	/**
	 * Wie GET /v1/products/:id/software (Software-Steckbrief): ein paar Zeilen, Neuerungen und Links. Fiktive Werte.
	 */
	public function software( string $id, string $locale = 'de-DE' ): ?array {
		$head = $this->fact_head( $id, $locale );
		if ( null === $head ) {
			return null;
		}
		$de = 'de' === $head['lang'];
		return array(
			'product' => $head['product'],
			'locale'  => $head['locale'],
			'texts'   => DemoBoxTexts::for_box( 'software', $head['lang'] ),
			'rows'    => array(
				array(
					'key'   => 'version',
					'label' => 'Version',
					'value' => '14.2',
				),
				array(
					'key'   => 'released',
					'label' => $de ? 'Veröffentlicht' : 'Released',
					'value' => $de ? 'Oktober 2026' : 'October 2026',
				),
				array(
					'key'   => 'license',
					'label' => $de ? 'Lizenz' : 'Licence',
					'value' => $de ? 'Proprietär' : 'Proprietary',
				),
			),
			'notes'   => $de ? 'Neuer Energiesparmodus und stabilere Kamera-Aufnahmen.' : 'New power-saving mode and steadier camera shots.',
			'links'   => array(
				array(
					'kind' => 'official',
					'url'  => 'https://example.com/software',
				),
				array(
					'kind' => 'changelog',
					'url'  => 'https://example.com/software/changelog',
				),
			),
		);
	}

	/**
	 * Wie GET /v1/products/:id/support („Bis wann gibt es Updates?“): drei Zusagen in drei Stufen. Fiktive Werte.
	 */
	public function support( string $id, string $locale = 'de-DE' ): ?array {
		$head = $this->fact_head( $id, $locale );
		if ( null === $head ) {
			return null;
		}
		$de = 'de' === $head['lang'];
		return array(
			'product' => $head['product'],
			'locale'  => $head['locale'],
			'texts'   => DemoBoxTexts::for_box( 'support', $head['lang'] ),
			'support' => array(
				'items'      => array(
					array(
						'key'    => 'security',
						'label'  => $de ? 'Sicherheitsupdates' : 'Security updates',
						'value'  => $de ? 'Dezember 2030' : 'December 2030',
						'until'  => '2030-12',
						'stage'  => 'ok',
						'months' => 50,
					),
					array(
						'key'    => 'os',
						'label'  => $de ? 'Betriebssystem-Updates' : 'Operating system updates',
						'value'  => $de ? 'Februar 2027' : 'February 2027',
						'until'  => '2027-02',
						'stage'  => 'ending',
						'months' => 3,
					),
					array(
						'key'    => 'service',
						'label'  => $de ? 'Herstellerservice' : 'Manufacturer service',
						'value'  => $de ? 'Juni 2026' : 'June 2026',
						'until'  => '2026-06',
						'stage'  => 'ended',
						'months' => -5,
					),
				),
				'stage'      => 'ended',
				'lastUpdate' => array(
					'label' => $de ? 'Stand der Angaben' : 'Information as of',
					'value' => $de ? 'Oktober 2026' : 'October 2026',
				),
			),
		);
	}

	/**
	 * Wie GET /v1/products/:id/seals (Siegel und Zertifikate): zwei Gruppen und eine Quelle. Fiktive Werte.
	 */
	public function seals( string $id, string $locale = 'de-DE' ): ?array {
		$head = $this->fact_head( $id, $locale );
		if ( null === $head ) {
			return null;
		}
		$de = 'de' === $head['lang'];
		return array(
			'product' => $head['product'],
			'locale'  => $head['locale'],
			'texts'   => DemoBoxTexts::for_box( 'seals', $head['lang'] ),
			'seals'   => array(
				'groups' => array(
					array(
						'group' => 'eco',
						'seals' => array(
							array(
								'key'   => 'eu_ecolabel',
								'label' => 'EU Ecolabel',
								'text'  => $de ? 'Offizielles Umweltzeichen der EU (die Blume). Es betrachtet die Umweltwirkung über den ganzen Lebenszyklus.' : 'Official EU environmental label (the flower). It looks at environmental impact over the whole life cycle.',
							),
						),
					),
					array(
						'group' => 'conformity',
						'seals' => array(
							array(
								'key'   => 'ce',
								'label' => 'CE',
								'text'  => $de ? 'Der Hersteller erklärt, dass das Produkt die geltenden EU-Vorschriften erfüllt.' : 'The maker declares that the product meets the applicable EU rules.',
							),
						),
					),
				),
			),
			'sources' => array(
				array(
					'name'       => 'EU Ecolabel',
					'url'        => 'https://example.com/ecolabel',
					'license'    => 'CC BY 4.0',
					'licenseUrl' => 'https://creativecommons.org/licenses/by/4.0/',
					'notice'     => null,
				),
			),
		);
	}

	/**
	 * Wie GET /v1/products/:id/buytime („Jetzt kaufen oder warten?“): Einordnung „nahe am Tiefstpreis“, die nächsten
	 * Aktionstage und – bei den Geräten mit Energielabel – Betriebskosten. Fiktive Werte.
	 */
	public function buytime( string $id, string $locale = 'de-DE', string $country = 'DE' ): ?array {
		$head = $this->fact_head( $id, $locale );
		if ( null === $head ) {
			return null;
		}
		$de      = 'de' === $head['lang'];
		$price   = static fn( float $amount ): string => $de ? number_format( $amount, 2, ',', '.' ) . ' €' : '€' . number_format( $amount, 2 );
		$current = $this->now ?? time();
		$year    = (int) gmdate( 'Y', $current );
		$energy  = str_starts_with( $head['product']['id'], 'demo-' );
		return array(
			'product' => $head['product'],
			'locale'  => $head['locale'],
			'texts'   => DemoBoxTexts::for_box( 'buytime', $head['lang'] ),
			'history' => array(
				'level'    => 'low',
				'days'     => 90,
				'from'     => ( $year - 1 ) . '-08-03',
				'to'       => $year . '-11-01',
				'position' => 12,
				'current'  => array(
					'price' => $price( 519.0 ),
					'date'  => $year . '-11-01',
				),
				'min'      => array(
					'price' => $price( 499.0 ),
					'date'  => $year . '-09-14',
				),
				'max'      => array(
					'price' => $price( 599.0 ),
					'date'  => $year . '-08-20',
				),
				'median'   => $price( 559.0 ),
			),
			'rules'   => array(
				'minDays'        => 20,
				'lowShare'       => 10,
				'highShare'      => 60,
				'highOverMedian' => 5,
				'stableRange'    => 2,
			),
			'events'  => array(
				array(
					'kind' => 'black_friday',
					'date' => $year . '-11-27',
				),
				array(
					'kind' => 'cyber_monday',
					'date' => $year . '-11-30',
				),
			),
			'running' => $energy
				? array(
					'kind'     => 'annual',
					'rough'    => false,
					'kwh'      => 150,
					'priceCt'  => 35,
					'cycles'   => null,
					'hours'    => null,
					'water'    => null,
					'total'    => $price( 52.5 ),
				)
				: null,
		);
	}

	/**
	 * Wie GET /v1/packing-lists/:code (Packliste): Strandurlaub mit Einträgen nach Klima und Jahreszeit, einige mit
	 * Produkten der Demo. Voreinstellung heiß und Sommer. Fiktive Einträge.
	 *
	 * @param array<string, string> $query Travel::packing_query() (climate, season).
	 */
	public function packing( string $code, array $query = array(), string $locale = 'de-DE', string $country = 'DE' ): ?array {
		if ( self::PACKING_CODE !== $code ) {
			return null;
		}
		$de      = 'de' === strtolower( substr( $locale, 0, 2 ) );
		$climate = in_array( $query['climate'] ?? '', Travel::CLIMATES, true ) ? (string) $query['climate'] : 'hot';
		$season  = in_array( $query['season'] ?? '', Travel::SEASONS, true ) ? (string) $query['season'] : 'summer';
		$phone   = (string) ( $this->load()['products'][0]['id'] ?? '' );
		$tr      = static fn( string $german, string $english ): string => $de ? $german : $english;
		// Eintrag: Gruppe, Bezeichnung, Hinweis, Pflicht, Klimas ([] = alle), Jahreszeiten ([] = alle), Produkte
		$all     = array(
			array( 'documents', $tr( 'Reisepass oder Personalausweis', 'Passport or ID card' ), $tr( 'Gültigkeit vor der Reise prüfen.', 'Check the expiry date before you travel.' ), true, array(), array(), array() ),
			array( 'documents', $tr( 'Kreditkarte und etwas Bargeld', 'Credit card and some cash' ), '', false, array(), array(), array() ),
			array( 'clothing', $tr( 'Badebekleidung', 'Swimwear' ), '', false, array( 'hot', 'warm' ), array(), array() ),
			array( 'clothing', $tr( 'Sonnenhut', 'Sun hat' ), $tr( 'Schützt bei starker Sonne.', 'Protects you in strong sun.' ), false, array( 'hot' ), array(), array() ),
			array( 'clothing', $tr( 'Leichte Jacke', 'Light jacket' ), $tr( 'Für kühle Abende.', 'For cool evenings.' ), false, array( 'warm', 'mild', 'cold' ), array(), array() ),
			array( 'clothing', $tr( 'Warme Jacke und Mütze', 'Warm jacket and hat' ), '', false, array( 'cold', 'freezing' ), array( 'autumn', 'winter' ), array() ),
			array( 'electronics', $tr( 'Smartphone mit Ladegerät', 'Phone with charger' ), $tr( 'Dazu eine Powerbank für lange Tage.', 'Plus a power bank for long days.' ), false, array(), array(), $phone ? array( $phone ) : array() ),
		);
		$groups  = array();
		foreach ( $all as $i => $row ) {
			if ( ( $row[4] && ! in_array( $climate, $row[4], true ) ) || ( $row[5] && ! in_array( $season, $row[5], true ) ) ) {
				continue;
			}
			$groups[ $row[0] ][] = array(
				'id'         => 'demo-' . $i,
				'group'      => $row[0],
				'label'      => $row[1],
				'note'       => $row[2],
				'required'   => $row[3],
				'productIds' => $row[6],
			);
		}
		$out = array();
		foreach ( Travel::GROUPS as $group ) {
			if ( isset( $groups[ $group ] ) ) {
				$out[] = array(
					'group' => $group,
					'items' => $groups[ $group ],
				);
			}
		}
		return array(
			'locale'      => $locale,
			'code'        => self::PACKING_CODE,
			'title'       => $tr( 'Packliste Strandurlaub', 'Packing list for a beach holiday' ),
			'destination' => $tr( 'Spanien', 'Spain' ),
			'description' => $tr( 'Was du für eine Woche am Meer einpacken solltest.', 'What to pack for a week by the sea.' ),
			'tripType'    => 'beach',
			'selection'   => array(
				'climate' => $climate,
				'season'  => $season,
			),
			'choices'     => array(
				'climates' => array( 'hot', 'warm', 'mild', 'cold' ),
				'seasons'  => array( 'spring', 'summer', 'autumn', 'winter' ),
			),
			'groups'      => $out,
			'texts'       => DemoBoxTexts::for_box( 'packing', $de ? 'de' : 'en' ),
		);
	}

	/**
	 * Wie GET /v1/trip-plans/:code (Reiseplan): Städtetrip mit Hin- und Rückflug und Unterkunft in zwei Zeiträumen. Die
	 * Links zeigen auf example.com. Fiktive Bausteine.
	 */
	public function trip_plan( string $code, string $locale = 'de-DE' ): ?array {
		if ( self::TRIP_CODE !== $code ) {
			return null;
		}
		$de   = 'de' === strtolower( substr( $locale, 0, 2 ) );
		$tr   = static fn( string $german, string $english ): string => $de ? $german : $english;
		$year = (int) gmdate( 'Y', $this->now ?? time() ) + 1;
		return array(
			'locale' => $locale,
			'plan'   => array(
				'code'        => self::TRIP_CODE,
				'title'       => $tr( 'Städtetrip nach Lissabon', 'City trip to Lisbon' ),
				'description' => $tr( 'Vier Nächte in der Altstadt, mit Flug und Unterkunft.', 'Four nights in the old town, with flight and accommodation.' ),
				'origin'      => 'Berlin',
				'destination' => $tr( 'Lissabon', 'Lisbon' ),
				'travelers'   => 2,
				'periods'     => array(
					array(
						'label' => $tr( 'Frühling', 'Spring' ),
						'start' => $year . '-04-10',
						'end'   => $year . '-04-14',
					),
					array(
						'label' => $tr( 'Herbst', 'Autumn' ),
						'start' => $year . '-10-02',
						'end'   => $year . '-10-06',
					),
				),
				'legs'        => array(
					array(
						'id'           => 'demo-leg-1',
						'kind'         => 'flight',
						'label'        => $tr( 'Hinflug', 'Outbound flight' ),
						'fromPlace'    => 'Berlin',
						'toPlace'      => $tr( 'Lissabon', 'Lisbon' ),
						'dayOffset'    => 0,
						'nights'       => null,
						'provider'     => 'Beispiel-Flug',
						'linkTemplate' => 'https://example.com/fluege?von={from}&nach={to}&datum={start}&personen={travelers}',
						'note'         => '',
					),
					array(
						'id'           => 'demo-leg-2',
						'kind'         => 'hotel',
						'label'        => $tr( 'Unterkunft in der Altstadt', 'Accommodation in the old town' ),
						'fromPlace'    => '',
						'toPlace'      => $tr( 'Lissabon', 'Lisbon' ),
						'dayOffset'    => 0,
						'nights'       => 4,
						'provider'     => 'Beispiel-Hotels',
						'linkTemplate' => 'https://example.com/hotels?ort={to}&von={start}&bis={end}&personen={travelers}',
						'note'         => $tr( 'Frühstück oft inklusive.', 'Breakfast is often included.' ),
					),
					array(
						'id'           => 'demo-leg-3',
						'kind'         => 'flight',
						'label'        => $tr( 'Rückflug', 'Return flight' ),
						'fromPlace'    => $tr( 'Lissabon', 'Lisbon' ),
						'toPlace'      => 'Berlin',
						'dayOffset'    => 4,
						'nights'       => null,
						'provider'     => 'Beispiel-Flug',
						'linkTemplate' => 'https://example.com/fluege?von={from}&nach={to}&datum={start}&personen={travelers}',
						'note'         => '',
					),
				),
			),
			'texts'  => DemoBoxTexts::for_box( 'trip-plan', $de ? 'de' : 'en' ),
		);
	}

	/**
	 * Wie GET /v1/versus (#132), vereinfacht: Bereiche = Gruppen des Demo-Datenblatts, besser = Bestwert der
	 * Vergleichszeilen (ohne 5-%-Schwelle, die Demo-Werte unterscheiden sich deutlich), Kernwerte zählen 3, übrige 1.
	 * Texte nach den Satzmustern der API, damit Aufbau und Gestaltung zu sehen sind.
	 *
	 * @param string[]              $ids   Kennungen (2–3).
	 * @param array<string, string> $query Versus::query() (faq, amazonPrices).
	 */
	public function versus( array $ids, array $query = array(), string $locale = 'de-DE', string $country = 'DE' ): ?array {
		$compare  = $this->compare( array_slice( $ids, 0, 3 ), $locale, $country, false );
		$products = $compare['products'];
		$n        = count( $products );
		if ( $n < 2 ) {
			return null;
		}
		$de     = 'de' === strtolower( substr( $locale, 0, 2 ) );
		$titles = array_map( static fn( $p ) => (string) $p['title'], $products );
		$join   = static function ( array $items, string $word ): string {
			$last = array_pop( $items );
			return $items ? implode( ', ', $items ) . ' ' . $word . ' ' . $last : (string) $last;
		};
		$point  = static function ( array $field, int $i ) use ( $de ): string {
			$others = array();
			foreach ( $field['values'] as $j => $value ) {
				if ( null !== $value && ! in_array( $j, $field['winners'], true ) ) {
					$others[] = $value;
				}
			}
			return $field['label'] . ': ' . $field['values'][ $i ] . ( $de ? ' statt ' : ' instead of ' ) . implode( $de ? ' bzw. ' : ' or ', array_unique( $others ) );
		};
		$groups = array();
		foreach ( $compare['rows'] as $row ) {
			if ( 'none' === $row['compare'] || 'detail' === $row['importance'] || in_array( null, $row['values'], true ) ) {
				continue;
			}
			$field = array(
				'key'        => $row['key'],
				'label'      => $row['label'],
				'values'     => $row['values'],
				'winners'    => count( $row['best'] ) < $n ? array_values( $row['best'] ) : array(),
				'compare'    => $row['compare'],
				'importance' => $row['importance'],
			);
			$field['text']             = $field['winners'] ? $point( $field, $field['winners'][0] ) : null;
			$groups[ $row['group'] ][] = $field;
		}
		$areas       = array();
		$differences = array();
		foreach ( $groups as $label => $fields ) {
			$scores = array_fill( 0, $n, 0 );
			foreach ( $fields as $field ) {
				foreach ( $field['winners'] as $w ) {
					$scores[ $w ] += 'key' === $field['importance'] ? 3 : 1;
				}
				if ( $field['winners'] ) {
					$differences[] = $field;
				}
			}
			$max    = max( $scores );
			$top    = array_keys( $scores, $max, true );
			$winner = $max > 0 && 1 === count( $top ) ? $top[0] : null;
			$areas[] = array(
				'key'     => preg_replace( '/[^a-z0-9_]/', '_', strtolower( (string) $label ) ),
				'label'   => (string) $label,
				'icon'    => 'spec',
				'winner'  => $winner,
				'scores'  => $scores,
				'summary' => null === $winner ? ( $de ? 'Gleichauf' : 'Tie' ) : $titles[ $winner ] . ( $de ? ' liegt vorn' : ' is ahead' ),
				'fields'  => $fields,
			);
		}
		$wins = array_fill( 0, $n, 0 );
		foreach ( $areas as $area ) {
			if ( null !== $area['winner'] ) {
				++$wins[ $area['winner'] ];
			}
		}
		$max     = max( $wins );
		$top     = array_keys( $wins, $max, true );
		$overall = $max > 0 && 1 === count( $top ) ? $top[0] : null;
		$m       = count( $areas );
		$summary = null !== $overall
			? ( $de ? sprintf( '%s liegt in %d von %d Bereichen vorn', $titles[ $overall ], $max, $m ) : sprintf( '%s is ahead in %d of %d areas', $titles[ $overall ], $max, $m ) )
			: ( $de ? 'Kein klarer Gewinner' : 'No clear winner' );
		$buyers  = array();
		foreach ( $titles as $i => $title ) {
			$won      = array_column( array_filter( $areas, static fn( $a ) => $a['winner'] === $i ), 'label' );
			$buyers[] = array(
				'productId' => (string) $products[ $i ]['id'],
				'title'     => $title,
				'areas'     => $won,
				'points'    => array(),
				'text'      => $won
					? ( $de ? $title . ', wenn dir ' . $join( $won, 'und' ) . ' wichtig ' . ( 1 === count( $won ) ? 'ist.' : 'sind.' ) : $title . ' if ' . $join( $won, 'and' ) . ( 1 === count( $won ) ? ' matters' : ' matter' ) . ' most to you.' )
					: ( $de ? $title . ' hat laut Datenblatt keinen belegbaren Vorteil.' : $title . ' has no measurable advantage according to the data sheet.' ),
			);
		}
		$names = $join( $titles, $de ? 'oder' : 'or' );
		$faq   = array(
			array(
				'key'      => 'overall',
				'question' => $de ? 'Welches ist besser: ' . $names . '?' : 'Which is better: ' . $names . '?',
				'answer'   => $summary . '.',
			),
		);
		foreach ( $areas as $area ) {
			if ( null === $area['winner'] ) {
				continue;
			}
			$points = array();
			foreach ( $area['fields'] as $field ) {
				if ( in_array( $area['winner'], $field['winners'], true ) ) {
					$points[] = $point( $field, $area['winner'] );
				}
			}
			$faq[] = array(
				'key'      => 'area:' . $area['key'],
				'question' => $de ? $names . ': Welches ist besser bei „' . $area['label'] . '“?' : $names . ': which is better for “' . $area['label'] . '”?',
				'answer'   => $titles[ $area['winner'] ] . ' – ' . implode( '; ', array_slice( $points, 0, 3 ) ) . '.',
			);
		}
		return $compare + array(
			'resolved' => array(),
			'missing'  => array(),
			'versus'   => array(
				'productType'   => array(
					'key'         => 'smartphone',
					'label'       => 'Smartphone',
					'labelPlural' => 'Smartphones',
				),
				'title'         => implode( ' vs. ', $titles ),
				'areas'         => $areas,
				'differences'   => $differences,
				'overall'       => array(
					'winner'  => $overall,
					'wins'    => $wins,
					'summary' => $summary,
				),
				'buyers'        => $buyers,
				'faq'           => array_slice( $faq, 0, max( 0, (int) ( $query['faq'] ?? 6 ) ) ),
				'basis'         => $de
					? 'Urteile nur aus Datenblattwerten, die bei allen Produkten angegeben sind – je Wert mit der Richtung der Produktart (z. B. mehr Akkukapazität, weniger Gewicht). Beispieldaten.'
					: 'Verdicts only from data sheet values given for all products – each with the direction of the product type (e.g. more battery capacity, less weight). Sample data.',
				'pricesOmitted' => false,
			),
		);
	}

	/**
	 * Wie GET /v1/versus/suggestions (#132): feste Beispielpaare aus den Demo-Smartphones.
	 *
	 * @param array<string, string> $query product, type, limit, scope.
	 * @return array<int, array>
	 */
	public function versus_suggestions( array $query = array(), string $locale = 'de-DE' ): array {
		$index = $this->index( $locale, 'DE' );
		$pairs = array( array( 'nw-x5', 'lm-pixel-s' ), array( 'nw-x5', 'ks-one-pro' ), array( 'lm-pixel-s', 'ks-one-pro' ) );
		$want  = (string) ( $query['product'] ?? '' );
		$want  = '' !== $want ? (string) $this->resolve( $want ) : '';
		$out   = array();
		foreach ( $pairs as $i => $pair ) {
			$ids = array_map( fn( $id ) => (string) $this->resolve( $id ), $pair );
			if ( in_array( '', $ids, true ) || ( '' !== $want && ! in_array( $want, $ids, true ) ) ) {
				continue;
			}
			if ( '' !== $want && $ids[0] !== $want ) {
				$ids = array_reverse( $ids );
			}
			$products = array();
			foreach ( $ids as $id ) {
				$p          = $index[ $id ] ?? array();
				$products[] = array(
					'id'          => $id,
					'title'       => (string) ( $p['title'] ?? $id ),
					'brand'       => $p['brand'] ?? null,
					'productType' => array(
						'key'   => 'smartphone',
						'label' => 'Smartphone',
					),
				);
			}
			$sorted = $ids;
			sort( $sorted );
			$out[] = array(
				'key'      => implode( ':', $sorted ),
				'products' => $products,
				'score'    => round( 0.9 - $i * 0.1, 3 ),
				'reasons'  => array( 'same_type', 'similar_price' ),
			);
		}
		return array_slice( $out, 0, max( 1, (int) ( $query['limit'] ?? 6 ) ) );
	}

	/**
	 * Wie GET /v1/products/:id/highlights (#110). Die Demo kennt keine zentralen Werte anderer Produkte: Die Kacheln
	 * kommen aus dem Datenblatt des Demo-Produkts, die Einordnung ist ein fester Beispielwert je Feld.
	 *
	 * @param array<string, string> $query Glance::query() (count, fields).
	 */
	public function glance( string $id, array $query = array(), string $locale = 'de-DE', string $country = 'DE' ): ?array {
		$central = $this->resolve( $id );
		$index   = $this->index( $locale, $country );
		if ( null === $central || ! isset( $index[ $central ] ) ) {
			return null;
		}
		$de     = 'de' === strtolower( substr( $locale, 0, 2 ) );
		$plural = $de ? 'Smartphones' : 'smartphones';
		$icons  = array(
			'display_size' => 'display',
			'refresh_rate' => 'display',
			'chipset'      => 'chip',
			'ram'          => 'chip',
			'storage'      => 'storage',
			'camera_main'  => 'camera',
			'optical_zoom' => 'camera',
			'battery'      => 'battery',
			'charging'     => 'battery',
			'wireless'     => 'battery',
			'weight'       => 'size',
			'updates'      => 'shield',
		);
		$specs  = array();
		foreach ( (array) ( $index[ $central ]['specs'] ?? array() ) as $group ) {
			foreach ( (array) ( $group['items'] ?? array() ) as $spec ) {
				if ( 'detail' !== ( $spec['importance'] ?? '' ) ) {
					$specs[] = $spec;
				}
			}
		}
		// Kernfelder zuerst, dann einordenbare – wie die API
		usort( $specs, static fn( $a, $b ) => array( 'key' !== $a['importance'], 'none' === $a['compare'] ) <=> array( 'key' !== $b['importance'], 'none' === $b['compare'] ) );
		$wanted = Glance::fields( (string) ( $query['fields'] ?? '' ) );
		if ( $wanted ) {
			$specs = array_values( array_filter( array_map( static fn( $k ) => current( array_filter( $specs, static fn( $s ) => $s['key'] === $k ) ) ?: null, $wanted ) ) );
		}
		$items = array();
		foreach ( array_slice( $specs, 0, Glance::count( (string) ( $query['count'] ?? '' ) ) ) as $spec ) {
			$rating = null;
			if ( 'none' !== $spec['compare'] ) {
				$better = 35 + abs( crc32( $central . $spec['key'] ) ) % 61;
				$tier   = min( 5, intdiv( $better, 20 ) + 1 );
				$summary = $de ? 'besser als ' . $better . ' % der ' . $plural : 'better than ' . $better . ' % of ' . $plural;
				$rating  = array(
					'percentile' => $better,
					'betterThan' => $better,
					'sameAs'     => 0,
					'worseThan'  => 100 - $better,
					'tier'       => $tier,
					'summary'    => $summary,
					'text'       => $spec['label'] . ': ' . $summary,
				);
			}
			$items[] = array(
				'key'        => $spec['key'],
				'label'      => $spec['label'],
				'icon'       => $icons[ $spec['key'] ] ?? 'spec',
				'value'      => $spec['value'],
				'compare'    => $spec['compare'],
				'importance' => $spec['importance'],
				'sample'     => null === $rating ? null : 48,
				'rating'     => $rating,
			);
		}
		return array(
			'productId'   => $central,
			'productType' => array(
				'key'         => 'smartphone',
				'label'       => 'Smartphone',
				'labelPlural' => 'Smartphones',
			),
			'items'       => $items,
			'minSample'   => 20,
		);
	}

	/**
	 * Wie GET /v1/products/:id/spare-parts. Die Demo-Daten kennen keine echten Ersatzteile – für die Vorschau
	 * stehen zwei andere Demo-Produkte in zwei Gruppen, damit Aufbau und Gestaltung sichtbar werden.
	 */
	public function spare_parts( string $id, string $locale = 'de-DE', string $country = 'DE' ): ?array {
		$central = $this->resolve( $id );
		$index   = $this->index( $locale, $country );
		if ( null === $central || ! isset( $index[ $central ] ) ) {
			return null;
		}
		$others = array_values( array_diff( array_keys( $index ), array( $central ) ) );
		return array(
			'productId'      => $central,
			'fitsProductIds' => array(),
			'groups'         => array(
				array(
					'label'      => 'Luftreiniger-Filter · HEPA-Filter (Demo)',
					'productIds' => array_slice( $others, 0, 2 ),
				),
				array(
					'label'      => 'Luftreiniger-Filter · Aktivkohlefilter (Demo)',
					'productIds' => array_slice( $others, 2, 1 ),
				),
			),
		);
	}

	/**
	 * Wie GET /v1/products/:id/accessories. Die Demo-Daten kennen kein echtes Zubehör – für die Vorschau stehen drei
	 * andere Demo-Produkte in einer Gruppe, damit Aufbau und Gestaltung sichtbar werden.
	 */
	public function accessories( string $id, string $locale = 'de-DE', string $country = 'DE' ): ?array {
		$central = $this->resolve( $id );
		$index   = $this->index( $locale, $country );
		if ( null === $central || ! isset( $index[ $central ] ) ) {
			return null;
		}
		$others = array_values( array_diff( array_keys( $index ), array( $central ) ) );
		$ids    = array_slice( $others, 0, 3 );
		return array(
			'productId'              => $central,
			'accessoryForProductIds' => array(),
			'groups'                 => array(
				array(
					'label'      => 'Zubehör (Demo)',
					'productIds' => $ids,
					'items'      => array_map( static fn( $pid ) => array( 'productId' => $pid, 'note' => null ), $ids ),
				),
			),
		);
	}

	/**
	 * Wie GET /v1/products/:id/tariffs. Für Demo-Smartphones drei erfundene Vertragsangebote (deutsche Netze,
	 * deshalb nur für Deutschland – in anderen Ländern ist die Liste leer wie bei einem Gerät ohne Verträge).
	 * Sortiert und gekürzt wird wie in der API; der effektive Monatspreis ist
	 * (Gerät + Anschlusspreis + Monatspreis × Laufzeit) / Laufzeit.
	 *
	 * @param string $sort effective|monthly|upfront
	 */
	public function tariffs( string $id, string $locale = 'de-DE', string $country = 'DE', int $limit = 6, string $sort = 'effective', string $only_provider = '', string $only_network = '' ): ?array {
		$central = $this->resolve( $id );
		$index   = $this->index( $locale, $country );
		if ( null === $central || ! isset( $index[ $central ] ) ) {
			return null;
		}
		$product = $index[ $central ];
		$lang    = strtolower( substr( $locale, 0, 2 ) );
		$checked = gmdate( 'Y-m-d\TH:i:s\Z', ( $this->now ?? time() ) - 2 * 3600 );
		$rows    = array();
		if ( 'smartphone' === ( $product['productType']['key'] ?? '' ) && in_array( $country, array( '', 'DE' ), true ) ) {
			$plans = array(
				// Anbieter, Netz, Tarif, GB (null = unbegrenzt), 5G, Monate, Gerät, Monat, Anschluss
				array( 'Telekom', 'telekom', 'MagentaMobil M', 40, true, 24, 99.0, 49.95, 39.95 ),
				array( 'o2', 'o2', 'o2 Mobile M', 30, true, 24, 199.0, 29.99, 39.99 ),
				array( 'congstar', 'telekom', 'congstar Allnet Flat M', 10, false, 24, 349.0, 15.0, 0.0 ),
			);
			foreach ( $plans as [ $provider, $network, $name, $gb, $five_g, $months, $upfront, $monthly, $fee ] ) {
				$total  = round( $upfront + $fee + $monthly * $months, 2 );
				$slug   = strtolower( $provider );
				$rows[] = array(
					'id'               => 'demo-tariff-' . $slug . '-' . $central,
					'shop'             => array(
						'id'   => 'shop-' . $slug,
						'type' => 'awin',
						'name' => $provider,
					),
					'url'              => 'https://www.example.com/go/' . $slug . '/' . $central . '?tracking=demo-site-21',
					'title'            => $product['title'] . ' mit ' . $name,
					'provider'         => $provider,
					'network'          => $network,
					'tariffName'       => $name,
					'dataGb'           => $gb,
					'unlimitedData'    => null === $gb,
					'allnetFlat'       => true,
					'smsFlat'          => 'congstar' !== $slug,
					'fiveG'            => $five_g,
					'contractMonths'   => $months,
					'upfrontPrice'     => self::money( $upfront, 'EUR', $lang ),
					'monthlyPrice'     => self::money( $monthly, 'EUR', $lang ),
					'connectionFee'    => self::money( $fee, 'EUR', $lang ),
					'totalCost'        => self::money( $total, 'EUR', $lang ),
					'effectiveMonthly' => self::money( round( $total / $months, 2 ), 'EUR', $lang ),
					'checkedAt'        => $checked,
				);
			}
			$field = array(
				'monthly' => 'monthlyPrice',
				'upfront' => 'upfrontPrice',
			)[ $sort ] ?? 'effectiveMonthly';
			usort( $rows, static fn( $a, $b ) => (float) $a[ $field ]['amount'] <=> (float) $b[ $field ]['amount'] );
		}
		// Filter wie in der API: Anbieter (Name oder Kurzname) und Netz
		if ( '' !== $only_provider || '' !== $only_network ) {
			$rows = array_values(
				array_filter(
					$rows,
					static fn( $row ) => ( '' === $only_provider || strtolower( (string) $row['provider'] ) === strtolower( $only_provider ) )
						&& ( '' === $only_network || $row['network'] === $only_network )
				)
			);
		}
		return array(
			'product' => $product,
			'tariffs' => array_slice( $rows, 0, max( 1, $limit ) ),
		);
	}

	/**
	 * Wie GET /v1/products/:id/price-history – deterministisch erzeugter Verlauf, der am heutigen Tag bei den
	 * aktuellen Demo-Preisen endet. Amazon fehlt wie in der API (Richtlinie PRICE_HISTORY_SHOP_TYPES).
	 */
	public function price_history( string $id, string $locale = 'de-DE', string $country = 'DE', int $days = 90 ): ?array {
		$central = $this->resolve( $id );
		$index   = $this->index( $locale, $country );
		if ( null === $central || ! isset( $index[ $central ] ) ) {
			return null;
		}
		$product = $index[ $central ];
		$lang    = strtolower( substr( $locale, 0, 2 ) );
		$days    = max( 7, min( 365, $days ) );
		$now     = $this->now ?? time();
		$today   = (int) ( intdiv( $now, 86400 ) * 86400 );
		$from    = $today - ( $days - 1 ) * 86400;

		$series   = array();
		$currency = null;
		$current  = null;
		foreach ( (array) $product['offers'] as $offer ) {
			if ( 'amazon' === ( $offer['shop']['type'] ?? '' ) || 'new' !== ( $offer['condition'] ?? 'new' ) || ! is_array( $offer['total'] ?? null ) ) {
				continue;
			}
			$shop_id  = (string) $offer['shop']['id'];
			$price    = (float) $offer['price']['amount'];
			$shipping = max( 0.0, (float) $offer['total']['amount'] - $price );
			$currency = (string) $offer['price']['currency'];
			$ok       = in_array( $offer['availability'], array( 'in_stock', 'limited', 'preorder' ), true );

			// Einfacher LCG je Produkt und Shop: Preisstufen rückwärts vom heutigen Preis.
			$state  = crc32( $central . '|' . $shop_id ) & 0x7fffffff;
			$rand   = static function () use ( &$state ): float {
				$state = ( $state * 1103515245 + 12345 ) & 0x7fffffff;
				return $state / 0x7fffffff;
			};
			$start  = count( $series ) > 0 ? (int) floor( $rand() * $days * 0.35 ) : 0; // spätere Shops später gelistet
			$value  = $price;
			$points = array();
			for ( $d = 0; $d < $days - $start; $d++ ) {
				$date         = gmdate( 'Y-m-d', $today - $d * 86400 );
				$availability = ! $ok && $d < 4 ? (string) $offer['availability'] : 'in_stock';
				$points[]     = array(
					'date'         => $date,
					'price'        => round( $value, 2 ),
					'total'        => round( $value + $shipping, 2 ),
					'availability' => $availability,
				);
				if ( $rand() < 0.1 ) {
					$step  = ( $rand() < 0.55 ? 1 : -1 ) * ( 0.02 + $rand() * 0.06 );
					$value = min( $price * 1.22, max( $price * 0.86, $value * ( 1 + $step ) ) );
					$value = $value >= 20 ? round( $value ) - 0.01 : round( $value, 2 );
				}
			}
			$series[] = array(
				'shop'    => array(
					'id'      => $shop_id,
					'type'    => (string) $offer['shop']['type'],
					'name'    => (string) $offer['shop']['name'],
					'logoUrl' => $offer['shop']['logoUrl'] ?? null,
					'own'     => (bool) ( $offer['shop']['own'] ?? false ),
				),
				'current' => $ok ? $offer['total'] : null,
				'points'  => array_reverse( $points ),
			);
			if ( $ok && ( null === $current || (float) $offer['total']['amount'] < (float) $current['total']['amount'] ) ) {
				$current = array(
					'total'     => $offer['total'],
					'shopId'    => $shop_id,
					'shopName'  => (string) $offer['shop']['name'],
					'checkedAt' => (string) $offer['checkedAt'],
				);
			}
		}
		usort(
			$series,
			static fn( $a, $b ) => ( null === $a['current'] ? INF : (float) $a['current']['amount'] ) <=> ( null === $b['current'] ? INF : (float) $b['current']['amount'] )
		);

		// Tagesbestpreis und Kennzahlen wie im Preisverlauf der affilinode-API
		$best = array();
		foreach ( $series as $s ) {
			foreach ( $s['points'] as $p ) {
				$ok_point = 'out_of_stock' !== $p['availability'] && 'unknown' !== $p['availability'];
				$have     = $best[ $p['date'] ] ?? null;
				if ( null === $have || ( $ok_point && ! $have['ok'] ) || ( $ok_point === $have['ok'] && $p['total'] < $have['total'] ) ) {
					$best[ $p['date'] ] = array(
						'date'   => $p['date'],
						'total'  => $p['total'],
						'shopId' => $s['shop']['id'],
						'ok'     => $ok_point,
					);
				}
			}
		}
		ksort( $best );
		$best    = array_values( array_map( static fn( $p ) => array_diff_key( $p, array( 'ok' => 1 ) ), $best ) );
		$names   = array_column( array_column( $series, 'shop' ), 'name', 'id' );
		$lowest  = null;
		$highest = null;
		foreach ( $best as $p ) {
			$lowest  = null === $lowest || $p['total'] <= $lowest['total'] ? $p : $lowest;
			$highest = null === $highest || $p['total'] >= $highest['total'] ? $p : $highest;
		}
		$extreme = fn( ?array $p ) => null === $p ? null : array(
			'total'    => self::money( $p['total'], (string) $currency, $lang ),
			'date'     => $p['date'],
			'shopId'   => $p['shopId'],
			'shopName' => (string) ( $names[ $p['shopId'] ] ?? '' ),
		);

		return array(
			'product'           => array(
				'id'    => $central,
				'title' => (string) $product['title'],
			),
			'country'           => $country,
			'locale'            => $locale,
			'currency'          => $currency,
			'days'              => $days,
			'from'              => gmdate( 'Y-m-d', $from ),
			'to'                => gmdate( 'Y-m-d', $today ),
			'series'            => $series,
			'best'              => $best,
			'summary'           => array(
				'current'  => $current,
				'lowest'   => $extreme( $lowest ),
				'highest'  => $extreme( $highest ),
				'average'  => $best ? self::money( round( array_sum( array_column( $best, 'total' ) ) / count( $best ), 2 ), (string) $currency, $lang ) : null,
				'since'    => $best[0]['date'] ?? null,
				'dayCount' => count( $best ),
			),
			'excludedShopTypes' => array( 'amazon' ),
		);
	}

	/** Wie GET /v1/lists?q=. */
	public function lists_index( string $q = '' ): array {
		$out = array();
		foreach ( (array) ( $this->lists()['lists'] ?? array() ) as $list ) {
			$title = (string) ( $list['list']['title'] ?? '' );
			if ( '' !== $q && false === stripos( $title . ' ' . $list['list']['id'], $q ) ) {
				continue;
			}
			$out[] = array(
				'id'        => $list['list']['id'],
				'type'      => $list['list']['type'],
				'title'     => $list['list']['title'],
				'itemCount' => count( (array) $list['items'] ),
				'updatedAt' => $list['list']['updatedAt'],
			);
		}
		return array( 'lists' => $out );
	}

	/** Wie GET /v1/views – zwei Beispiel-Sichten auf die Demo-Produkte. */
	public function views(): array {
		return array(
			'views' => array(
				array(
					'key'            => 'demo-zigbee',
					'productTypeKey' => 'smart_plug',
					'label'          => 'Zigbee-Geräte (Demo)',
					'description'    => 'Beispiel-Sicht: alles mit Zigbee.',
					'filters'        => array( 'radio_protocols' => 'zigbee' ),
				),
				array(
					'key'            => 'demo-alle',
					'productTypeKey' => 'smart_plug',
					'label'          => 'Alle Demo-Produkte',
					'description'    => 'Beispiel-Sicht ohne echte Einschränkung.',
					'filters'        => array(),
				),
			),
		);
	}

	/**
	 * Wie GET /v1/views/:key/products – in der Demo einfach die vorhandenen Produkte in Reihenfolge.
	 *
	 * @return array{ids: string[], title: ?string}
	 */
	public function view_products( string $key, int $limit = 24 ): array {
		$title = null;
		foreach ( (array) $this->views()['views'] as $view ) {
			if ( $view['key'] === $key ) {
				$title = $view['label'];
			}
		}
		$ids = array();
		foreach ( (array) ( $this->load()['products'] ?? array() ) as $product ) {
			$id = (string) ( $product['id'] ?? '' );
			if ( '' !== $id ) {
				$ids[] = $id;
			}
		}
		return array(
			'ids'   => array_slice( $ids, 0, max( 1, $limit ) ),
			'title' => $title,
		);
	}

	/** Wie GET /v1/search. */
	public function search( string $q, string $type = '', int $limit = 20, string $locale = 'de-DE', string $country = 'DE' ): array {
		$q        = trim( $q );
		$asins    = array();
		$aliases  = (array) ( $this->load()['identifiers'] ?? array() );
		foreach ( $aliases as $alias => $central ) {
			if ( str_starts_with( $alias, 'asin:' ) ) {
				$asins[ $central ] = substr( $alias, 5 );
			}
		}
		$hits = array();
		foreach ( $this->index( $locale, $country ) as $product ) {
			$identifiers = array();
			if ( isset( $asins[ $product['id'] ] ) ) {
				$identifiers[] = array(
					'type'  => 'asin',
					'value' => $asins[ $product['id'] ],
				);
			}
			foreach ( (array) $product['gtins'] as $gtin ) {
				$identifiers[] = array(
					'type'  => 'gtin',
					'value' => $gtin,
				);
			}
			if ( ! empty( $product['mpn'] ) ) {
				$identifiers[] = array(
					'type'  => 'mpn',
					'value' => $product['mpn'],
				);
			}
			$haystack = implode( ' ', array_merge( array( $product['title'], (string) $product['brand'], $product['id'] ), array_column( $identifiers, 'value' ) ) );
			if ( '' !== $q && false === stripos( $haystack, $q ) ) {
				continue;
			}
			if ( '' !== $type && $type !== ( $product['productType']['key'] ?? '' ) ) {
				continue;
			}
			$best = null;
			foreach ( $product['offers'] as $offer ) {
				if ( ! empty( $offer['isBest'] ) ) {
					$best = $offer['price'];
				}
			}
			$hits[] = array(
				'id'          => $product['id'],
				'title'       => $product['title'],
				'brand'       => $product['brand'],
				'productType' => array(
					'key'   => $product['productType']['key'],
					'label' => $product['productType']['label'],
				),
				'image'       => $product['images'][0] ?? null,
				'bestPrice'   => $best,
				'offerCount'  => count( $product['offers'] ),
				'status'      => $product['status'],
				'identifiers' => $identifiers,
			);
		}
		return array(
			'hits'  => array_slice( $hits, 0, max( 1, $limit ) ),
			'total' => count( $hits ),
		);
	}

	/**
	 * Wie GET /v1/catalog/changes: alle Demo-Produkte als aktiv, nach (updatedAt, id) sortiert; der Cursor ist hier
	 * schlicht die Position.
	 */
	public function catalog_changes( string $since, string $cursor = '', int $limit = 500 ): array {
		$items = array();
		foreach ( (array) ( $this->load()['products'] ?? array() ) as $product ) {
			$updated = (string) ( $product['updatedAt'] ?? '2026-01-01T00:00:00Z' );
			if ( strtotime( $updated ) < strtotime( $since ) ) {
				continue;
			}
			$items[] = array(
				'id'             => (string) $product['id'],
				'productTypeKey' => (string) ( $product['productType']['key'] ?? '' ),
				'activityState'  => 'active',
				'status'         => (string) ( $product['status'] ?? 'available' ),
				'deleted'        => false,
				'updatedAt'      => gmdate( 'Y-m-d\TH:i:s.000\Z', (int) strtotime( $updated ) ),
			);
		}
		usort( $items, static fn( $a, $b ) => array( $a['updatedAt'], $a['id'] ) <=> array( $b['updatedAt'], $b['id'] ) );
		$offset = ctype_digit( $cursor ) ? (int) $cursor : 0;
		$limit  = max( 1, min( 1000, $limit ) );
		return array(
			'items'      => array_slice( $items, $offset, $limit ),
			'nextCursor' => count( $items ) > $offset + $limit ? (string) ( $offset + $limit ) : null,
		);
	}

	/**
	 * Wie GET /v1/autolink/terms: Demo-Produkte, ihre Kategorie und die Shops ihrer Angebote. Ohne Amazon-Suche –
	 * die Demo hat keine Tracking-ID.
	 */
	public function autolink_terms( string $locale = 'de-DE' ): array {
		$products   = array();
		$categories = array();
		$shops      = array();
		foreach ( $this->index( $locale, 'DE' ) as $product ) {
			$type       = (array) ( $product['productType'] ?? array() );
			$key        = (string) ( $type['key'] ?? '' );
			$products[] = array(
				'id'             => (string) $product['id'],
				'title'          => (string) $product['title'],
				'brand'          => isset( $product['brand'] ) ? (string) $product['brand'] : null,
				'model'          => null,
				'productTypeKey' => $key,
			);
			if ( '' !== $key ) {
				$label              = (string) ( $type['label'] ?? $key );
				$categories[ $key ] = array(
					'key'          => $key,
					'label'        => $label,
					'labelPlural'  => $label . 's',
					'synonyms'     => array(),
					'productCount' => ( $categories[ $key ]['productCount'] ?? 0 ) + 1,
				);
			}
			foreach ( (array) ( $product['offers'] ?? array() ) as $offer ) {
				$shop = (array) ( $offer['shop'] ?? array() );
				if ( ! empty( $shop['id'] ) ) {
					$shops[ (string) $shop['id'] ] = array(
						'id'          => (string) $shop['id'],
						'type'        => (string) ( $shop['type'] ?? '' ),
						'name'        => (string) ( $shop['name'] ?? '' ),
						'marketplace' => '',
						'countries'   => array( 'DE' ),
					);
				}
			}
		}
		return array(
			'products'     => $products,
			'categories'   => array_values( $categories ),
			'shops'        => array_values( $shops ),
			'amazonSearch' => array(),
			'truncated'    => false,
		);
	}

	/**
	 * Fiktive Geräte mit Werten vom EU-Energielabel für die Folgekosten-Box (#112): zwei Waschmaschinen (A und D), ein
	 * Kühlschrank, ein Fernseher. Aufbau und Angebote vom ersten Demo-Produkt, Titel, Produktart und Datenblatt eigen.
	 *
	 * @return array<string, array>
	 */
	private function energy_devices( string $locale, string $country ): array {
		$base = (array) ( $this->load()['products'][0] ?? array() );
		if ( ! $base ) {
			return array();
		}
		$spec    = static fn( string $key, string $label, string $value, $raw, ?string $unit, string $importance = 'key' ): array => array(
			'key'        => $key,
			'label'      => $label,
			'value'      => $value,
			'raw'        => $raw,
			'unit'       => $unit,
			'compare'    => null === $unit ? 'none' : 'lower',
			'importance' => $importance,
		);
		$class   = static fn( string $letter ): array => array(
			'key'        => 'energy_class',
			'label'      => 'Energieeffizienzklasse',
			'value'      => strtoupper( $letter ),
			'raw'        => $letter,
			'unit'       => null,
			'compare'    => 'none',
			'importance' => 'key',
		);
		$washer  = array( 'product', 'household_appliance', 'major_appliance', 'washing_machine' );
		$devices = array(
			'demo-wm-a'  => array( 'Lindqvist Wash 9 A', 'Lindqvist', 'washing_machine', 'Waschmaschine', $washer, 649.0, array( $class( 'a' ), $spec( 'energy_per_100_cycles', 'Energieverbrauch je 100 Zyklen', '48 kWh', 48, 'kWh', 'standard' ), $spec( 'water_consumption', 'Wasserverbrauch pro Zyklus', '46 l', 46, 'l' ) ) ),
			'demo-wm-d'  => array( 'Basiq Wash 7 D', 'Basiq', 'washing_machine', 'Waschmaschine', $washer, 349.0, array( $class( 'd' ), $spec( 'energy_per_100_cycles', 'Energieverbrauch je 100 Zyklen', '79 kWh', 79, 'kWh', 'standard' ), $spec( 'water_consumption', 'Wasserverbrauch pro Zyklus', '52 l', 52, 'l' ) ) ),
			'demo-fridge' => array( 'Lindqvist Cool 300 C', 'Lindqvist', 'refrigerator', 'Kühlschrank', array( 'product', 'household_appliance', 'major_appliance', 'refrigerator' ), 799.0, array( $class( 'c' ), $spec( 'annual_energy', 'Energieverbrauch pro Jahr', '112 kWh', 112, 'kWh' ) ) ),
			'demo-tv'    => array( 'Nordwave Vision 55', 'Nordwave', 'television', 'Fernseher', array( 'product', 'electronics', 'tv_video', 'television' ), 899.0, array( $class( 'f' ), $spec( 'power_consumption', 'Leistungsaufnahme', '72 W', 72, 'W', 'standard' ) ) ),
		);
		$out = array();
		foreach ( $devices as $id => [ $title, $brand, $type, $label, $path, $price, $specs ] ) {
			$product                = $base;
			$product['id']          = $id;
			$product['title']       = $title;
			$product['brand']       = $brand;
			$product['mpn']         = strtoupper( $id );
			$product['gtins']       = array();
			$product['productType'] = array(
				'key'   => $type,
				'label' => $label,
				'path'  => $path,
			);
			$product['highlights']  = array();
			$product['texts']       = array(
				'short' => null,
				'long'  => null,
			);
			$product['rating']      = null;
			$product['badge']       = null;
			$product['documents']   = array();
			$product['prosCons']    = null;
			$product['replacement'] = null;
			$product['variants']    = array();
			$product['variantLabel']  = null;
			$product['lowestVariant'] = null;
			$product['specs']       = array(
				array(
					'group' => 'Strom & Verbrauch',
					'items' => $specs,
				),
			);
			$product['offers']      = array_map(
				static function ( array $offer ) use ( $id, $title, $price ): array {
					$amount           = number_format( $price, 2, '.', '' );
					$money            = array(
						'amount'    => $amount,
						'currency'  => 'EUR',
						'formatted' => number_format( $price, 2, ',', '.' ) . ' €',
					);
					$offer['id']      = 'off-' . $id . '-' . (string) ( $offer['shop']['type'] ?? 'shop' );
					$offer['title']   = $title;
					$offer['url']     = str_replace( 'nw-x5', $id, (string) $offer['url'] );
					$offer['price']   = $money;
					$offer['total']   = $money;
					$offer['oldPrice'] = null;
					$offer['savings'] = null;
					$price           += 20;
					return $offer;
				},
				array_slice( (array) $base['offers'], 0, 2 )
			);
			$out[ $id ]             = $this->localize( $product, $locale, $country );
		}
		return $out;
	}

	/**
	 * Fiktiver Tür- und Fenstersensor mit Mehrstück-Angeboten für die Packungsgrößen (#121): zwei Einzelangebote, ein
	 * 2er-, ein 3er- und ein nicht lieferbares 4er-Pack. Aufbau und Shops vom ersten Demo-Produkt.
	 *
	 * @return array<string, array>
	 */
	private function pack_devices( string $locale, string $country ): array {
		$base = (array) ( $this->load()['products'][0] ?? array() );
		$shop = array_values( (array) ( $base['offers'] ?? array() ) );
		if ( ! $base || ! $shop ) {
			return array();
		}
		$title   = 'Lindqvist Door Sensor Zigbee';
		$product = $base;
		foreach ( array( 'highlights' => array(), 'documents' => array(), 'variants' => array(), 'specs' => array() ) as $key => $value ) {
			$product[ $key ] = $value;
		}
		foreach ( array( 'rating', 'badge', 'prosCons', 'replacement', 'variantLabel', 'lowestVariant' ) as $key ) {
			$product[ $key ] = null;
		}
		$product['id']          = 'demo-sensor';
		$product['title']       = $title;
		$product['brand']       = 'Lindqvist';
		$product['mpn']         = 'LQ-DS-1';
		$product['gtins']       = array();
		$product['productType'] = array(
			'key'   => 'contact_sensor',
			'label' => 'Tür- und Fenstersensor',
			'path'  => array( 'product', 'smart_home', 'sensor', 'contact_sensor' ),
		);
		$product['texts']       = array(
			'short' => null,
			'long'  => null,
		);
		$money  = static fn( float $amount ): array => array(
			'amount'    => number_format( $amount, 2, '.', '' ),
			'currency'  => 'EUR',
			'formatted' => number_format( $amount, 2, ',', '.' ) . "\u{00A0}€",
		);
		$offers = array(
			// Stückzahl, Preis, Verfügbarkeit
			array( 1, 19.99, 'in_stock' ),
			array( 1, 21.49, 'in_stock' ),
			array( 2, 36.99, 'in_stock' ),
			array( 3, 49.99, 'limited' ),
			array( 4, 69.99, 'out_of_stock' ),
		);
		$product['offers'] = array();
		foreach ( $offers as $i => [ $count, $price, $availability ] ) {
			$offer                 = $shop[ $i % count( $shop ) ];
			$offer['id']           = 'off-demo-sensor-' . $i;
			$offer['title']        = 1 === $count ? $title : $title . ', ' . $count . 'er Pack';
			$offer['url']          = str_replace( 'nw-x5', 'demo-sensor-' . $i, (string) $offer['url'] );
			$offer['price']        = $money( $price );
			$offer['total']        = $money( $price );
			$offer['shipping']     = $money( 0.0 );
			$offer['oldPrice']     = null;
			$offer['savings']      = null;
			$offer['availability'] = $availability;
			$offer['condition']    = 'new';
			$offer['isBest']       = 0 === $i;
			$offer['packQuantity'] = $count;
			$offer['unitPrice']    = $count > 1 ? $money( round( $price / $count, 2 ) ) : null;
			$offer['priceInsight'] = null;
			$product['offers'][]   = $offer;
		}
		return array( 'demo-sensor' => $this->localize( $product, $locale, $country ) );
	}

	/** Kennung → Demo-ID (zentrale IDs, asin:/atkp: über Zuordnung, gtin:/mpn: über die Produktdaten). */
	private function resolve( string $id ): ?string {
		$data    = $this->load();
		$aliases = (array) ( $data['identifiers'] ?? array() );
		if ( isset( $aliases[ $id ] ) ) {
			return (string) $aliases[ $id ];
		}
		if ( preg_match( '/^(gtin|mpn):(.+)$/', $id, $m ) ) {
			foreach ( (array) ( $data['products'] ?? array() ) as $product ) {
				$value = strtolower( $m[2] );
				if ( 'gtin' === $m[1] && in_array( $m[2], (array) $product['gtins'], true ) ) {
					return $product['id'];
				}
				if ( 'mpn' === $m[1] && ( strtolower( (string) $product['mpn'] ) === $value || strtolower( $product['brand'] . '/' . $product['mpn'] ) === $value ) ) {
					return $product['id'];
				}
			}
			return null;
		}
		return str_contains( $id, ':' ) ? null : $id;
	}

	/**
	 * Produkte nach ID, für Locale (englische Demo-Überlagerung) und Land (Preisaufschlag als Geo-Demo).
	 *
	 * @return array<string, array>
	 */
	private function index( string $locale, string $country ): array {
		$data  = $this->load();
		$index = array();
		foreach ( (array) ( $data['products'] ?? array() ) as $product ) {
			$index[ $product['id'] ] = $this->localize( $product, $locale, $country );
		}
		return $index;
	}

	private function localize( array $product, string $locale, string $country ): array {
		$lang = strtolower( substr( $locale, 0, 2 ) );
		$tr   = $this->load()['translations'][ $lang ] ?? null;

		if ( is_array( $tr ) ) {
			$product = array_replace( $product, (array) ( $tr['products'][ $product['id'] ] ?? array() ) );
			$product['locale']               = $locale;
			$product['productType']['label'] = $tr['productType'] ?? $product['productType']['label'];
			foreach ( $product['specs'] as &$group ) {
				$group['group'] = $tr['specLabels'][ $group['group'] ] ?? $group['group'];
				foreach ( $group['items'] as &$item ) {
					$item['label'] = $tr['specLabels'][ $item['label'] ] ?? $item['label'];
				}
			}
			unset( $group, $item );
		}

		$factor = array(
			'AT' => 1.03,
			'CH' => 1.12,
		)[ $country ] ?? 1.0;
		$currency = 'CH' === $country ? 'CHF' : 'EUR';

		foreach ( $product['offers'] as &$offer ) {
			$offer['country'] = $country;
			$offer['url']     = str_replace( 'tracking=demo-site-21', 'tracking=demo-site-' . strtolower( $country ), $offer['url'] );
			foreach ( array( 'price', 'oldPrice', 'shipping', 'total' ) as $field ) {
				if ( is_array( $offer[ $field ] ) ) {
					$offer[ $field ] = self::money( self::scale( (float) $offer[ $field ]['amount'], $factor ), $currency, $lang );
				}
			}
			if ( is_array( $offer['savings'] ) ) {
				$offer['savings']['amount'] = self::money( self::scale( (float) $offer['savings']['amount']['amount'], $factor ), $currency, $lang );
			}
			// Stückpreis der Mehrstück-Angebote (#121): aus dem umgerechneten Gesamtpreis
			if ( is_array( $offer['unitPrice'] ?? null ) && is_array( $offer['total'] ) ) {
				$offer['unitPrice'] = self::money( round( (float) $offer['total']['amount'] / max( 1, (int) ( $offer['packQuantity'] ?? 1 ) ), 2 ), $currency, $lang );
			}
			if ( is_array( $tr ) ) {
				$offer['availabilityText'] = null === $offer['availabilityText'] ? null : ( $tr['texts'][ $offer['availabilityText'] ] ?? $offer['availabilityText'] );
				if ( is_array( $offer['delivery'] ) ) {
					$offer['delivery']['text'] = $tr['texts'][ $offer['delivery']['text'] ] ?? $offer['delivery']['text'];
				}
			}
		}
		unset( $offer );

		// Wie die API: `offers` nur Neuware, Gebrauchtes/Generalüberholtes getrennt in `usedOffers`
		$product['usedOffers'] = array_values( array_filter( $product['offers'], static fn( $o ) => 'new' !== ( $o['condition'] ?? 'new' ) ) );
		$product['offers']     = array_values( array_filter( $product['offers'], static fn( $o ) => 'new' === ( $o['condition'] ?? 'new' ) ) );

		if ( is_array( $product['replacement']['product'] ?? null ) ) {
			$product['replacement']['product'] = $this->localize( $product['replacement']['product'], $locale, $country );
		}
		return $product;
	}

	/** Demo-Länderaufschlag mit „krummen“ Preisen (x,99); Faktor 1 lässt den Betrag unverändert. */
	private static function scale( float $amount, float $factor ): float {
		return 1.0 === $factor || $amount <= 0 ? $amount : round( $amount * $factor ) - 0.01;
	}

	private static function money( float $amount, string $currency, string $lang ): array {
		$amount = max( 0.0, $amount );
		if ( 'en' === $lang ) {
			$formatted = ( 'EUR' === $currency ? '€' : $currency . ' ' ) . number_format( $amount, 2, '.', ',' );
		} else {
			$formatted = number_format( $amount, 2, ',', '.' ) . ( 'EUR' === $currency ? ' €' : ' ' . $currency );
		}
		return array(
			'amount'    => number_format( $amount, 2, '.', '' ),
			'currency'  => $currency,
			'formatted' => $formatted,
		);
	}

	private function load(): array {
		if ( null !== $this->data ) {
			return $this->data;
		}
		return $this->data = $this->read_json( $this->dir . '/products.json' );
	}

	private function lists(): array {
		return $this->lists ??= $this->read_json( $this->dir . '/lists.json' );
	}

	private function read_json( string $file ): array {
		$json = is_readable( $file ) ? file_get_contents( $file ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$data = false !== $json ? json_decode( $json, true ) : null;
		$data = is_array( $data ) ? $data : array();

		// Zeitstempel relativ zur Referenzzeit auf „jetzt“ verschieben, damit die Demo-Preise frisch wirken.
		$reference = strtotime( '2026-09-13T08:00:00Z' );
		$shift     = ( $this->now ?? time() ) - $reference;
		array_walk_recursive(
			$data,
			static function ( &$value, $key ) use ( $shift ) {
				if ( ( 'checkedAt' === $key || 'updatedAt' === $key ) && is_string( $value ) ) {
					$ts    = strtotime( $value );
					$value = $ts ? gmdate( 'Y-m-d\TH:i:s\Z', $ts + $shift ) : $value;
				}
			}
		);
		return $data;
	}
}
