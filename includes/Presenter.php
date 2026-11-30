<?php
/**
 * Bereitet API-Daten für die Templates auf: Ersatzprodukte, Angebotsreihenfolge, Preisalter, Kennzahlen, Vergleichszeilen.
 *
 * Nutzt nur Funktionen, die bin/preview.php als Shim bereitstellt (__, _n, apply_filters).
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class Presenter {

	private int $now;

	/**
	 * @param string $mode    Ersatzprodukt-Modus: notice|silent|off.
	 * @param int    $max_age Maximales Preisalter in Sekunden.
	 */
	public function __construct(
		private string $mode = 'notice',
		private int $max_age = 86400,
		?int $now = null
	) {
		$this->now = $now ?? time();
	}

	/** short | detailed – welcher Titel in Boxen steht (Einstellung bzw. title_style im Shortcode). */
	private string $title_style = 'short';

	public function with_title_style( string $style ): self {
		$this->title_style = 'detailed' === $style ? 'detailed' : 'short';
		return $this;
	}

	public function mode(): string {
		return $this->mode;
	}

	/**
	 * Anzeige-Modell für ein Produkt inkl. aufgelöstem Ersatz.
	 *
	 * Zwei Formen von `replacement` werden erkannt:
	 * - /v1/products: Original (nicht verfügbar) mit replacement.product = Ersatz
	 * - replace=true (/v1/compare, /v1/lists): Ersatz (verfügbar) mit replacement.product = ersetztes Original
	 *
	 * @param array $raw publicProductWithReplacement.
	 * @return array<string, mixed>
	 */
	public function item( array $raw ): array {
		$top         = Hooks::filter( 'product_data', self::normalize( $raw ), $raw );
		$replacement = is_array( $top['replacement'] ?? null ) && is_array( $top['replacement']['product'] ?? null ) ? $top['replacement'] : null;
		$display     = $top;
		$original    = null;

		if ( $replacement ) {
			$other   = Hooks::filter( 'product_data', self::normalize( $replacement['product'] ), $replacement['product'] );
			$swapped = 'available' === $top['status'] && 'available' !== $other['status'];
			if ( $swapped ) {
				// API hat bereits ersetzt.
				$original = $other;
				if ( 'off' === $this->mode ) {
					$display  = $other;
					$original = null;
				}
			} elseif ( 'available' !== $top['status'] && 'off' !== $this->mode ) {
				$display  = $other;
				$original = $top;
			}
		}

		$replaced = null !== $original;
		$notice   = null;
		$marker   = null;
		if ( $replaced && 'notice' === $this->mode ) {
			$relation = (string) ( $replacement['relation'] ?? 'alternative' );
			$notice   = self::notice_text( (string) $original['title'], $relation, (string) ( $replacement['reason'] ?? $original['status'] ) );
			$marker   = 'successor' === $relation
				/* translators: %s: title of the original product */
				? sprintf( __( 'Successor to “%s”', 'affilinode' ), self::short_title( $original ) )
				/* translators: %s: title of the original product */
				: sprintf( __( 'Alternative to “%s”', 'affilinode' ), self::short_title( $original ) );
		}

		// Ausführlicher Titel, wenn gewünscht und vorhanden – sonst bleibt der kurze
		$title_style = 'short';
		if ( 'detailed' === $this->title_style && '' !== trim( (string) ( $display['detailedTitle'] ?? '' ) ) ) {
			$display['title'] = (string) $display['detailedTitle'];
			$title_style      = 'detailed';
			// Sprache des Titels (#126, View::lang_attr()): der ausführliche Titel hat seine eigene
			if ( is_array( $display['textLocales'] ?? null ) ) {
				$display['textLocales']['title'] = $display['textLocales']['detailedTitle'] ?? null;
			}
		}

		$offers = $this->offers( $display['offers'] );
		$best   = null;
		foreach ( $offers as $offer ) {
			if ( $offer['_available'] && $offer['isBest'] ) {
				$best = $offer;
				break;
			}
		}
		if ( null === $best ) {
			foreach ( $offers as $offer ) {
				if ( $offer['_available'] ) {
					$best = $offer;
					break;
				}
			}
		}

		$purchasable = 'available' === $display['status'] && null !== $best;
		// Modellprodukt (docs/modellprodukte.md): Die Angebote sind die der günstigsten Variante – „ab“, solange sich
		// die Preise der Varianten unterscheiden (API: priceRange).
		if ( null !== $best && self::is_model( $display ) && is_array( $display['priceRange'] ?? null ) ) {
			$best['_from'] = true;
		}
		$others      = array();
		foreach ( $offers as $offer ) {
			if ( $offer['_available'] && ! $offer['_stale'] && ( null === $best || $offer['id'] !== $best['id'] ) ) {
				$others[] = $offer;
			}
		}
		usort( $others, static fn( $a, $b ) => (float) $a['price']['amount'] <=> (float) $b['price']['amount'] );

		// „Amazon (nur Link)“: Links ohne Preis, Bild, Titel und Bestand – nie im Preisvergleich, nie mit Preis
		$link_offers = $this->link_offers( (array) ( $display['linkOffers'] ?? array() ) );

		return array(
			'product'      => $display,
			'link_offers'  => $link_offers,
			// Was die Hinweise unter der Box betrifft (Werbekennzeichnung, Amazon-Partnerhinweis): das beste Angebot, ersatzweise der erste Link
			'shown'        => $purchasable ? $best : ( $link_offers[0] ?? null ),
			// Quellen der Datenblatt-Werte (Datenrechte-Prüfung 05.10.2026)
			'sources'      => self::attributions( array( $replacement ? (array) ( $raw['replacement']['product'] ?? array() ) : $raw ) ),
			'original'     => $original,
			'replaced'     => $replaced,
			'relation'     => $replaced ? (string) $replacement['relation'] : null,
			'notice'       => $notice,
			'marker'       => $marker,
			'offers'       => $offers,
			// eBay-Angebote aus der Browse API: eigener Block, nie im Preisvergleich (eBay API License Agreement 8.1(b))
			'ebay'         => $this->ebay_offers( (array) ( $display['ebayOffers'] ?? array() ) ),
			// Gebrauchte, generalüberholte und B-Ware-Angebote (API-Feld usedOffers): eigener Reiter, nie Bestpreis
			'used'         => $this->used_offers( (array) ( $display['usedOffers'] ?? array() ) ),
			'best'         => $purchasable ? $best : null,
			'purchasable'  => $purchasable,
			'status_label' => $purchasable ? null : self::status_label( (string) $display['status'] ),
			'others_count' => $purchasable ? count( $others ) : 0,
			'others_from'  => $purchasable && $others ? $others[0]['price']['formatted'] : null,
			// Tatsächlich gezeigter Titel (für die Klickstatistik je Titelvariante, BoxStats.php)
			'title_style'  => $title_style,
			// Modellprodukt: Anzeige-Modell je Variante (Bestangebot) für den Variantenwähler, sonst leer
			'variant_items' => self::is_model( $display ) ? $this->variant_items( $display ) : array(),
		);
	}

	/** Ist das Produkt ein Modellprodukt mit mindestens zwei Varianten (docs/modellprodukte.md)? */
	public static function is_model( array $product ): bool {
		return ! empty( $product['isModel'] ) && is_array( $product['variants'] ?? null ) && count( $product['variants'] ) >= 2;
	}

	/** Mehr Varianten zeigt der Wähler nicht (HTML je Variante). */
	public const MAX_VARIANTS = 24;

	/**
	 * Anzeige-Modell je Variante eines Modellprodukts: Das Bestangebot der Variante (Feld `bestOffer` der API) wie ein
	 * einzelnes Produkt aufbereitet, damit dieselben Teile (Preis, Angaben, Button, Tracking) es zeigen – kleine Items
	 * ohne weitere Angebote, Ersatz und Quellen.
	 *
	 * @param array $display Produkt (Modell).
	 * @return array<string, array<string, mixed>> Variante-ID => Item.
	 */
	private function variant_items( array $display ): array {
		$out = array();
		foreach ( array_slice( (array) $display['variants'], 0, self::MAX_VARIANTS ) as $variant ) {
			if ( ! is_array( $variant ) || '' === (string) ( $variant['id'] ?? '' ) ) {
				continue;
			}
			$offers = is_array( $variant['bestOffer'] ?? null ) ? $this->offers( array( $variant['bestOffer'] ) ) : array();
			$best   = null;
			foreach ( $offers as $offer ) {
				if ( $offer['_available'] ) {
					$best = $offer;
					break;
				}
			}
			$image   = is_array( $variant['image'] ?? null ) && ! empty( $variant['image']['url'] ) && self::may_show_image( $variant['image'] ) ? $variant['image'] : null;
			$product = array(
				'id'     => (string) $variant['id'],
				'title'  => (string) ( $variant['title'] ?? $display['title'] ),
				// Bild der Variante (Bildrechte wie bei jedem Produktbild); ohne eigenes bleibt das des Modells
				'images' => $image ? array( $image ) : (array) $display['images'],
			) + $display;
			$out[ (string) $variant['id'] ] = array(
				'product'       => $product,
				'sources'       => array(),
				'original'      => null,
				'replaced'      => false,
				'relation'      => null,
				'notice'        => null,
				'marker'        => null,
				'offers'        => $offers,
				'link_offers'   => array(),
				'shown'         => $best,
				'ebay'          => array(),
				'best'          => $best,
				'purchasable'   => null !== $best,
				'status_label'  => null !== $best ? null : self::status_label( 'unavailable' ),
				'others_count'  => 0,
				'others_from'   => null,
				'title_style'   => 'short',
				'variant_label' => (string) ( $variant['label'] ?? '' ),
			);
		}
		return $out;
	}

	/**
	 * Angebote sortieren und anreichern: Bestpreis zuerst, dann lieferbar → unbekannt → nicht lieferbar, jeweils nach Gesamtpreis.
	 *
	 * @param array $offers publicOffer[].
	 * @return array<int, array>
	 */
	public function offers( array $offers ): array {
		$rank = array(
			'in_stock'     => 0,
			'limited'      => 0,
			'preorder'     => 0,
			'unknown'      => 1,
			'out_of_stock' => 2,
		);
		$out  = array();
		foreach ( $offers as $offer ) {
			if ( ! is_array( $offer ) || empty( $offer['url'] ) ) {
				continue;
			}
			$offer = self::normalize_offer( $offer );
			$ts    = strtotime( (string) $offer['checkedAt'] );

			$offer['_rank']      = $rank[ $offer['availability'] ] ?? 1;
			$offer['_available'] = 'out_of_stock' !== $offer['availability'];
			$offer['_stale']     = ! $ts || ( $this->now - $ts ) > self::max_age_for( $offer, $this->max_age );
			$offer['_checked']   = $ts ? $ts : null;
			$percent             = (int) ( $offer['savings']['percent'] ?? 0 );
			$offer['_savings']   = $percent >= 1 && is_array( $offer['oldPrice'] ) ? $percent : null;
			$out[]               = $offer;
		}
		usort(
			$out,
			static fn( $a, $b ) => array( $a['isBest'] && ! $a['_stale'] ? 0 : 1, $a['_rank'], (float) $a['total']['amount'] ) <=> array( $b['isBest'] && ! $b['_stale'] ? 0 : 1, $b['_rank'], (float) $b['total']['amount'] )
		);
		return $out;
	}

	/**
	 * „Amazon (nur Link)“ (API-Feld linkOffers): Eintrag nur mit Shop und Link. Er hat nie einen Preis, ein Bild, einen
	 * Titel oder einen Bestand von Amazon und zählt weder für den Bestpreis noch für die Reihenfolge. Die Felder, die
	 * Link-Helfer (View::link_attr_list) und Hinweise erwarten, stehen leer bzw. neutral (`_link_only`).
	 *
	 * @param array $offers publicLinkOffer[].
	 * @return array<int, array>
	 */
	public function link_offers( array $offers ): array {
		$out = array();
		foreach ( $offers as $offer ) {
			if ( ! is_array( $offer ) || '' === trim( (string) ( $offer['url'] ?? '' ) ) || ! preg_match( '#^https?://#i', (string) $offer['url'] ) ) {
				continue;
			}
			$shop  = is_array( $offer['shop'] ?? null ) ? $offer['shop'] : array();
			$out[] = array(
				'id'               => (string) ( $offer['id'] ?? md5( (string) $offer['url'] ) ),
				'shop'             => $shop + array(
					'id'      => '',
					'type'    => 'amazon',
					'name'    => 'Amazon',
					'logoUrl' => null,
				),
				'country'          => (string) ( $offer['country'] ?? '' ),
				'url'              => (string) $offer['url'],
				'title'            => null,
				'price'            => array(
					'amount'    => '0',
					'currency'  => '',
					'formatted' => '',
				),
				'oldPrice'         => null,
				'shipping'         => null,
				'total'            => null,
				'savings'          => null,
				'availability'     => 'unknown',
				'availabilityText' => null,
				'delivery'         => null,
				'condition'        => 'new',
				'checkedAt'        => '',
				'isBest'           => false,
				'salesRank'        => null,
				'_rank'            => 1,
				'_available'       => true,
				'_stale'           => false,
				'_checked'         => null,
				'_savings'         => null,
				'_link_only'       => true,
			);
		}
		return $out;
	}

	/** Höchstalter von eBay-Angeboten (eBay API License Agreement 8.1(c)): 6 Stunden, auch aus dem Cache. */
	public const EBAY_MAX_AGE = 6 * 3600;

	/** Höchstalter von Amazon-Preisen (Associates Program Policies, #125): 24 Stunden – auch bei höherer Einstellung. */
	public const AMAZON_MAX_AGE = 24 * 3600;

	/**
	 * Maximales Preisalter eines Angebots in Sekunden: Einstellung bzw. max_age der Box, bei Amazon höchstens 24 Stunden.
	 *
	 * @param array $offer   Angebot (shop.type).
	 * @param int   $max_age Maximales Preisalter laut Einstellung/Box.
	 */
	public static function max_age_for( array $offer, int $max_age ): int {
		return 'amazon' === (string) ( $offer['shop']['type'] ?? '' ) ? min( $max_age, self::AMAZON_MAX_AGE ) : $max_age;
	}

	public function max_age(): int {
		return $this->max_age;
	}

	/**
	 * eBay-Angebote (API-Feld ebayOffers) für den eigenen Block: nur lieferbare, höchstens 6 Stunden alt, nach Preis.
	 * Ohne Bestpreis-Kennzeichen und ohne Ersparnis (keine Preissignale aus eBay-Daten, 8.1(d)).
	 *
	 * @param array $offers publicOffer[].
	 * @return array<int, array>
	 */
	public function ebay_offers( array $offers ): array {
		$out = array();
		foreach ( $this->offers( $offers ) as $offer ) {
			if ( ! $offer['_available'] || null === $offer['_checked'] || ( $this->now - $offer['_checked'] ) > self::EBAY_MAX_AGE ) {
				continue;
			}
			$offer['isBest']   = false;
			$offer['_savings'] = null;
			$offer['_stale']   = false;
			$out[]             = $offer;
		}
		usort( $out, static fn( $a, $b ) => (float) $a['total']['amount'] <=> (float) $b['total']['amount'] );
		return $out;
	}

	/**
	 * Gebrauchtangebote (API-Feld usedOffers) für den Reiter „Gebraucht“: nur lieferbare mit aktuellem Preisstand, nach
	 * Gesamtpreis. Ohne Bestpreis-Kennzeichen und ohne Ersparnis (Gebrauchtes ist nie „der Preis“ des Produkts).
	 *
	 * @param array $offers publicOffer[].
	 * @return array<int, array>
	 */
	public function used_offers( array $offers ): array {
		$out = array();
		foreach ( $this->offers( $offers ) as $offer ) {
			if ( ! $offer['_available'] || $offer['_stale'] ) {
				continue;
			}
			$offer['isBest']   = false;
			$offer['_savings'] = null;
			$out[]             = $offer;
		}
		usort( $out, static fn( $a, $b ) => (float) $a['total']['amount'] <=> (float) $b['total']['amount'] );
		return $out;
	}

	/**
	 * Vertragsangebote (Gerät + Mobilfunktarif) für [affilinode_tariffs] aufbereiten. Die Reihenfolge bleibt wie von der
	 * API geliefert (sie sortiert nach dem gewünschten Preis). Angebote ohne Link oder ohne Monatspreis fallen weg.
	 *
	 * Jede Zeile trägt zusätzlich die Felder eines Angebots (price = Monatspreis, _stale, _checked, condition),
	 * damit die Link-Helfer (View::link_attr_list: Klickzählung, Tracking, Awin-/eBay-Zuordnung), der
	 * Affiliate-Hinweis und der Preisstand sie wie jedes andere Angebot behandeln.
	 *
	 * @param array $tariffs Tarife aus /v1/products/:id/tariffs.
	 * @return array<int, array<string, mixed>>
	 */
	public function tariffs( array $tariffs ): array {
		$money = static fn( $value ): ?array => is_array( $value ) && isset( $value['amount'] ) ? array(
			'amount'    => (string) $value['amount'],
			'currency'  => (string) ( $value['currency'] ?? '' ),
			'formatted' => (string) ( $value['formatted'] ?? '' ),
		) : null;
		$flag  = static fn( $value ): ?bool => null === $value ? null : (bool) $value;
		$out   = array();
		foreach ( $tariffs as $raw ) {
			if ( ! is_array( $raw ) || '' === trim( (string) ( $raw['url'] ?? '' ) ) ) {
				continue;
			}
			$monthly = $money( $raw['monthlyPrice'] ?? null );
			if ( null === $monthly ) {
				continue;
			}
			$network = strtolower( (string) ( $raw['network'] ?? '' ) );
			$ts      = strtotime( (string) ( $raw['checkedAt'] ?? '' ) );
			$data_gb = $raw['dataGb'] ?? null;
			$months  = $raw['contractMonths'] ?? null;
			$out[]   = array(
				'id'               => (string) ( $raw['id'] ?? md5( (string) $raw['url'] ) ),
				'shop'             => (array) ( $raw['shop'] ?? array() ) + array(
					'id'      => '',
					'type'    => '',
					'name'    => '',
					'logoUrl' => null,
				),
				'url'              => (string) $raw['url'],
				'title'            => (string) ( $raw['title'] ?? '' ),
				'provider'         => trim( (string) ( $raw['provider'] ?? '' ) ),
				'network'          => in_array( $network, array( 'telekom', 'vodafone', 'o2', '1und1' ), true ) ? $network : '',
				'tariffName'       => trim( (string) ( $raw['tariffName'] ?? '' ) ),
				'dataGb'           => is_numeric( $data_gb ) ? (float) $data_gb : null,
				'unlimitedData'    => ! empty( $raw['unlimitedData'] ),
				'allnetFlat'       => $flag( $raw['allnetFlat'] ?? null ),
				'smsFlat'          => $flag( $raw['smsFlat'] ?? null ),
				'fiveG'            => $flag( $raw['fiveG'] ?? null ),
				'contractMonths'   => is_numeric( $months ) && (int) $months > 0 ? (int) $months : null,
				'upfrontPrice'     => $money( $raw['upfrontPrice'] ?? null ),
				'monthlyPrice'     => $monthly,
				'connectionFee'    => $money( $raw['connectionFee'] ?? null ),
				'totalCost'        => $money( $raw['totalCost'] ?? null ),
				'effectiveMonthly' => $money( $raw['effectiveMonthly'] ?? null ),
				'checkedAt'        => (string) ( $raw['checkedAt'] ?? '' ),
				// Zusatzmerkmale (null = unbekannt, wird nie als „nein“ gezeigt)
				'providerLogo'     => is_array( $raw['providerInfo'] ?? null ) ? (string) ( $raw['providerInfo']['logoUrl'] ?? '' ) : '',
				'promo'            => is_array( $raw['promo'] ?? null ) && $money( $raw['promo']['price'] ?? null ) ? array(
					'price'      => $money( $raw['promo']['price'] ),
					'months'     => is_numeric( $raw['promo']['months'] ?? null ) ? (int) $raw['promo']['months'] : null,
					'validUntil' => (string) ( $raw['promo']['validUntil'] ?? '' ),
				) : null,
				'smsPrice'         => $money( $raw['smsPrice'] ?? null ),
				'throttleNote'     => trim( (string) ( $raw['throttleNote'] ?? '' ) ),
				'lte'              => $flag( $raw['lte'] ?? null ),
				'maxDownloadMbit'  => is_numeric( $raw['maxDownloadMbit'] ?? null ) ? (int) $raw['maxDownloadMbit'] : null,
				'maxUploadMbit'    => is_numeric( $raw['maxUploadMbit'] ?? null ) ? (int) $raw['maxUploadMbit'] : null,
				'euRoaming'        => $flag( $raw['euRoaming'] ?? null ),
				'euRoamingGb'      => is_numeric( $raw['euRoamingGb'] ?? null ) ? (float) $raw['euRoamingGb'] : null,
				'wifiCalling'      => $flag( $raw['wifiCalling'] ?? null ),
				'volte'            => $flag( $raw['volte'] ?? null ),
				'esim'             => $flag( $raw['esim'] ?? null ),
				'multiSim'         => $flag( $raw['multiSim'] ?? null ),
				'hotspot'          => $flag( $raw['hotspot'] ?? null ),
				'streamingNote'    => trim( (string) ( $raw['streamingNote'] ?? '' ) ),
				'bonus'            => is_array( $raw['bonus'] ?? null ) ? array(
					'amount' => $money( $raw['bonus']['amount'] ?? null ),
					'note'   => trim( (string) ( $raw['bonus']['note'] ?? '' ) ),
				) : null,
				'cancellationNote' => trim( (string) ( $raw['cancellationNote'] ?? '' ) ),
				'providerNote'     => trim( (string) ( $raw['providerNote'] ?? '' ) ),
				// Angebotsfelder für Link-Helfer, Hinweis und Preisstand
				'price'            => $monthly,
				'condition'        => 'new',
				'isBest'           => false,
				'_available'       => true,
				'_stale'           => ! $ts || ( $this->now - $ts ) > $this->max_age,
				'_checked'         => $ts ? $ts : null,
			);
		}
		return $out;
	}

	/** Lesbarer Name des Mobilfunknetzes („Telekom-Netz“) oder ''. */
	public static function network_label( string $network ): string {
		return match ( $network ) {
			'telekom'  => __( 'Telekom network', 'affilinode' ),
			'vodafone' => __( 'Vodafone network', 'affilinode' ),
			'o2'       => __( 'o2 network', 'affilinode' ),
			'1und1'    => __( '1&1 network', 'affilinode' ),
			default    => '',
		};
	}

	/**
	 * Angebot für [affilinode_button shop="…"] wählen.
	 *
	 * @param array  $item Anzeige-Modell.
	 * @param string $shop best|amazon|ebay|awin.
	 */
	public static function offer_for( array $item, string $shop ): ?array {
		// shop="ebay": günstigstes eBay-Angebot aus dem eigenen eBay-Block (dort steht nur eBay, nichts wird gemischt)
		if ( 'ebay' === $shop && ! empty( $item['ebay'] ) ) {
			return $item['ebay'][0];
		}
		if ( ! $item['purchasable'] ) {
			// „Amazon (nur Link)“: ohne Angebot mit Preis führt der Button trotzdem zu Amazon – ohne Preis
			return in_array( $shop, array( 'best', 'amazon', '' ), true ) ? ( $item['link_offers'][0] ?? null ) : null;
		}
		if ( 'best' === $shop || '' === $shop ) {
			return $item['best'];
		}
		foreach ( $item['offers'] as $offer ) {
			if ( $offer['_available'] && $offer['shop']['type'] === $shop ) {
				return $offer;
			}
		}
		return null;
	}

	/**
	 * Data sources with an attribution duty of one or more products (API field "attributions"), each once.
	 *
	 * @param array<int, array> $products publicProduct[].
	 * @return array<int, array>
	 */
	public static function attributions( array $products ): array {
		$out = array();
		foreach ( $products as $product ) {
			foreach ( (array) ( $product['attributions'] ?? array() ) as $source ) {
				if ( is_array( $source ) && ! empty( $source['source'] ) && ! empty( $source['url'] ) ) {
					$out[ (string) $source['source'] ] = $source;
				}
			}
		}
		ksort( $out );
		return array_values( $out );
	}

	/**
	 * Bis zu $limit Kernaussagen: bevorzugt Specs mit importance=key, sonst Highlights.
	 *
	 * @return array<int, array{label: ?string, value: string}>
	 */
	public static function key_facts( array $product, int $limit = 3 ): array {
		$facts = array();
		foreach ( (array) $product['specs'] as $group ) {
			foreach ( (array) ( $group['items'] ?? array() ) as $spec ) {
				if ( 'key' === ( $spec['importance'] ?? '' ) && '' !== (string) ( $spec['value'] ?? '' ) ) {
					$facts[] = array(
						'label' => (string) $spec['label'],
						'value' => (string) $spec['value'],
					);
				}
			}
		}
		if ( ! $facts ) {
			foreach ( (array) $product['highlights'] as $text ) {
				$facts[] = array(
					'label' => null,
					'value' => (string) $text,
				);
			}
		}
		return array_slice( $facts, 0, $limit );
	}

	/**
	 * Vergleichszeilen nach Gruppen für die Spalten aufbereiten.
	 *
	 * @param array<int, array> $columns  Anzeige-Modelle; optional 'src' = Index in response.products.
	 * @param array|null        $response publicCompareResponse oder null (Fallback aus Specs).
	 * @return array<int, array{group: string, same: bool, rows: array}>
	 */
	public static function compare_groups( array $columns, ?array $response ): array {
		$rows = $response['rows'] ?? null;
		if ( ! is_array( $rows ) ) {
			$rows = self::rows_from_specs( array_map( static fn( $c ) => $c['product'], $columns ) );
			foreach ( $columns as $i => $col ) {
				$columns[ $i ]['src'] = $i;
			}
		}

		$groups = array();
		foreach ( $rows as $row ) {
			$values = array();
			$best   = array();
			foreach ( $columns as $col => $column ) {
				$src      = $column['src'] ?? $col;
				$values[] = $row['values'][ $src ] ?? null;
				if ( in_array( $src, (array) ( $row['best'] ?? array() ), true ) ) {
					$best[] = $col;
				}
			}
			$group = (string) ( $row['group'] ?? '' );
			if ( ! isset( $groups[ $group ] ) ) {
				$groups[ $group ] = array(
					'group' => $group,
					'same'  => true,
					'rows'  => array(),
				);
			}
			$distinct                    = count( array_unique( array_map( 'strval', $values ) ) ) > 1;
			$differs                     = count( $columns ) === count( (array) ( $row['values'] ?? array() ) ) ? (bool) ( $row['differs'] ?? $distinct ) : $distinct;
			$groups[ $group ]['same']    = $groups[ $group ]['same'] && ! $differs;
			$groups[ $group ]['rows'][] = array(
				'key'        => (string) ( $row['key'] ?? '' ),
				'label'      => (string) ( $row['label'] ?? '' ),
				'values'     => $values,
				'best'       => $best,
				'differs'    => $differs,
				'importance' => (string) ( $row['importance'] ?? 'standard' ),
			);
		}
		return array_values( $groups );
	}

	/**
	 * Zeilen einer gespeicherten Vergleichstabelle (GET /v1/compare-tables/:id) auf die Spalten verteilen.
	 *
	 * Ergebnis je Zeile: type (standard|field|custom), key, label ('' = Standardtext), kind (bei custom: text|yesno),
	 * values (je Spalte; Text, bei Ja/Nein true/false, sonst null), best (Spalten mit Bestwert), differs.
	 * Unbekannte Zeilenarten fallen weg (neuere API, älteres Plugin).
	 *
	 * @param array<int, array> $rows    publicCompareTableRow[].
	 * @param array<int, array> $columns Anzeige-Modelle; optional 'src' = Index in response.products.
	 * @return array<int, array<string, mixed>>
	 */
	public static function table_rows( array $rows, array $columns ): array {
		$out = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$type = (string) ( $row['type'] ?? '' );
			$key  = (string) ( $row['key'] ?? '' );
			if ( 'standard' === $type ) {
				if ( in_array( $key, Shortcodes::COMPARE_ROWS, true ) ) {
					$out[] = self::table_row( 'standard', $key, (string) ( $row['label'] ?? '' ) );
				}
				continue;
			}
			if ( 'field' !== $type && 'custom' !== $type ) {
				continue;
			}
			$yesno  = 'custom' === $type && 'yesno' === ( $row['kind'] ?? '' );
			$values = array();
			$best   = array();
			foreach ( array_values( $columns ) as $col => $column ) {
				$src   = $column['src'] ?? $col;
				$value = $row['values'][ $src ] ?? null;
				if ( $yesno ) {
					$values[] = is_bool( $value ) ? $value : null;
				} else {
					$values[] = is_string( $value ) && '' !== trim( $value ) ? $value : ( is_int( $value ) || is_float( $value ) ? (string) $value : null );
				}
				if ( in_array( $src, (array) ( $row['best'] ?? array() ), true ) ) {
					$best[] = $col;
				}
			}
			$out[] = self::table_row( $type, $key, (string) ( $row['label'] ?? '' ), 'custom' === $type ? ( $yesno ? 'yesno' : 'text' ) : '', $values, $best );
		}
		return $out;
	}

	/**
	 * Zeilen einer Ad-hoc-Vergleichstabelle (Attribut rows, Shortcodes::compare_rows()) aus /v1/compare bzw. den Specs.
	 * Datenblattfelder ohne Angabe bei allen Produkten fallen weg. Format wie table_rows().
	 *
	 * @param array<int, array{0: string, 1: string}> $spec     Zeilen aus Shortcodes::compare_rows().
	 * @param array<int, array>                       $columns  Anzeige-Modelle.
	 * @param array|null                              $response publicCompareResponse oder null (Fallback aus Specs).
	 * @return array<int, array<string, mixed>>
	 */
	public static function adhoc_table_rows( array $spec, array $columns, ?array $response ): array {
		$fields = array();
		foreach ( self::compare_groups( $columns, $response ) as $group ) {
			foreach ( $group['rows'] as $row ) {
				$fields[ $row['key'] ] = $row;
			}
		}
		$out = array();
		foreach ( $spec as [ $type, $key ] ) {
			if ( 'standard' === $type ) {
				$out[] = self::table_row( 'standard', $key, '' );
			} elseif ( isset( $fields[ $key ] ) ) {
				$row   = $fields[ $key ];
				$out[] = self::table_row( 'field', $key, $row['label'], '', $row['values'], $row['best'] );
			}
		}
		return $out;
	}

	/**
	 * @param array<int, mixed> $values Werte je Spalte.
	 * @param int[]             $best   Spalten mit Bestwert.
	 * @return array<string, mixed>
	 */
	private static function table_row( string $type, string $key, string $label, string $kind = '', array $values = array(), array $best = array() ): array {
		return array(
			'type'    => $type,
			'key'     => $key,
			'label'   => trim( $label ),
			'kind'    => $kind,
			'values'  => $values,
			'best'    => $best,
			'differs' => 'standard' === $type || count( array_unique( array_map( static fn( $v ) => var_export( $v, true ), $values ) ) ) > 1,
		);
	}

	/**
	 * Vergleichszeilen aus Specs ableiten (Demo und Fallback), Bestwerte über spec.compare.
	 *
	 * @param array<int, array> $products publicProduct[].
	 * @return array<int, array>
	 */
	public static function rows_from_specs( array $products ): array {
		$rows = array();
		foreach ( $products as $col => $product ) {
			foreach ( $product['specs'] ?? array() as $group ) {
				foreach ( $group['items'] ?? array() as $spec ) {
					$key = (string) $spec['key'];
					if ( ! isset( $rows[ $key ] ) ) {
						$rows[ $key ] = array(
							'group'      => (string) $group['group'],
							'key'        => $key,
							'label'      => (string) $spec['label'],
							'values'     => array_fill( 0, count( $products ), null ),
							'raw'        => array_fill( 0, count( $products ), null ),
							'compare'    => (string) ( $spec['compare'] ?? 'none' ),
							'importance' => (string) ( $spec['importance'] ?? 'standard' ),
						);
					}
					$rows[ $key ]['values'][ $col ] = (string) $spec['value'];
					$rows[ $key ]['raw'][ $col ]    = $spec['raw'] ?? null;
				}
			}
		}

		foreach ( $rows as $key => $row ) {
			$rows[ $key ]['differs'] = count( array_unique( array_map( 'strval', $row['values'] ) ) ) > 1;
			$rows[ $key ]['best']    = array();
			if ( 'none' !== $row['compare'] && $rows[ $key ]['differs'] ) {
				$numbers = array_filter( array_map( static fn( $r ) => is_bool( $r ) ? (int) $r : ( is_numeric( $r ) ? (float) $r : null ), $row['raw'] ), static fn( $n ) => null !== $n );
				if ( $numbers ) {
					$target = 'lower' === $row['compare'] ? min( $numbers ) : max( $numbers );
					foreach ( $numbers as $col => $n ) {
						if ( $n == $target ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual
							$rows[ $key ]['best'][] = $col;
						}
					}
				}
			}
			unset( $rows[ $key ]['raw'] );
		}
		return array_values( $rows );
	}

	/**
	 * Hinweistext für Ersatzprodukte.
	 */
	public static function notice_text( string $title, string $relation, string $reason ): string {
		if ( 'successor' === $relation ) {
			/* translators: %s: title of the original product */
			$text = 'discontinued' === $reason ? __( 'The originally recommended product “%s” is no longer available – here is its successor:', 'affilinode' ) : __( 'The originally recommended product “%s” is currently unavailable – here is its successor:', 'affilinode' );
		} else {
			/* translators: %s: title of the original product */
			$text = 'discontinued' === $reason ? __( 'The originally recommended product “%s” is no longer available – here is an alternative:', 'affilinode' ) : __( 'The originally recommended product “%s” is currently unavailable – here is an alternative:', 'affilinode' );
		}
		return sprintf( $text, $title );
	}

	/**
	 * Kurztitel für Markierungen: Titel bis zum ersten Komma.
	 */
	public static function short_title( array $product ): string {
		$title = (string) $product['title'];
		$cut   = strpos( $title, ',' );
		return trim( false === $cut ? $title : substr( $title, 0, $cut ) );
	}

	public static function status_label( string $status ): string {
		return 'discontinued' === $status
			? __( 'No longer available', 'affilinode' )
			: __( 'Currently unavailable', 'affilinode' );
	}

	/**
	 * Darf das Bild angezeigt werden? `imageRights` aus der API sagt, was damit erlaubt ist:
	 * `rehost` (übernehmen erlaubt) und `hotlink` (nur einbinden) werden beide eingebunden,
	 * `none` gar nicht. Fehlt das Feld (ältere API), gilt laut Vertrag `hotlink` – also anzeigen.
	 *
	 * @param array $image publicImage.
	 */
	private static function may_show_image( array $image ): bool {
		return 'none' !== ( $image['imageRights'] ?? 'hotlink' );
	}

	/**
	 * Fehlende Felder mit Vertragsstandards auffüllen, damit Templates keine Notices werfen.
	 *
	 * Bilder ohne URL und Bilder mit `imageRights: none` fallen hier heraus; dadurch rückt in allen
	 * Darstellungen automatisch das nächste Bild nach, und bleibt keines übrig, zeigen die Templates
	 * wie bei Produkten ohne Bild gar keines an.
	 */
	public static function normalize( array $p ): array {
		$p += array(
			'id'          => '',
			'title'       => '',
			'detailedTitle' => null,
			'brand'       => null,
			'productType' => null,
			'images'      => array(),
			'badge'       => null,
			'highlights'  => array(),
			'texts'       => array(),
			'rating'      => null,
			// Eigene Testbewertung aus dem Dashboard (#68, Rating::model())
			'review'      => null,
			'prosCons'    => null,
			'specs'       => array(),
			'offers'      => array(),
			// „Amazon (nur Link)“: Links ohne Preis; ältere Antworten kennen das Feld nicht
			'linkOffers'  => array(),
			'ebayOffers'  => array(),
			'usedOffers'  => array(),
			'status'      => 'available',
			'updatedAt'   => '',
			'replacement' => null,
			// Varianten und Modellprodukt (docs/modellprodukte.md); ältere Antworten kennen sie nicht
			'isModel'     => false,
			'variants'    => array(),
			'variantAxes' => array(),
			'priceRange'  => null,
			// Dokumente (Datenblatt, Anleitung, Energielabel …) mit Link zur Quelle; ältere Antworten kennen sie nicht
			'documents'   => array(),
		);
		$p['documents']   = self::normalize_documents( $p['documents'] );
		$p['isModel']     = (bool) $p['isModel'];
		$p['variants']    = is_array( $p['variants'] ) ? array_values( array_filter( $p['variants'], 'is_array' ) ) : array();
		$p['variantAxes'] = is_array( $p['variantAxes'] ) ? array_values( array_filter( $p['variantAxes'], 'is_array' ) ) : array();
		$p['priceRange']  = is_array( $p['priceRange'] ) ? $p['priceRange'] : null;
		$p['id']         = (string) $p['id'];
		$p['texts']     += array(
			'short' => null,
			'long'  => null,
		);
		$p['images']     = array_values( array_filter( (array) $p['images'], static fn( $img ) => is_array( $img ) && ! empty( $img['url'] ) && self::may_show_image( $img ) ) );
		$p['highlights'] = array_values( array_filter( (array) $p['highlights'], 'is_string' ) );
		$p['offers']     = is_array( $p['offers'] ) ? $p['offers'] : array();
		$p['ebayOffers'] = is_array( $p['ebayOffers'] ) ? $p['ebayOffers'] : array();
		$p['usedOffers'] = is_array( $p['usedOffers'] ) ? $p['usedOffers'] : array();
		$p['linkOffers'] = is_array( $p['linkOffers'] ) ? $p['linkOffers'] : array();
		if ( ! in_array( $p['status'], array( 'available', 'unavailable', 'discontinued' ), true ) ) {
			$p['status'] = 'available';
		}
		return $p;
	}

	/**
	 * Dokumente der API-Antwort: nur Einträge mit http(s)-Adresse, höchstens 12, mit festen Schlüsseln.
	 *
	 * @param mixed $documents Rohwert von `documents`.
	 * @return array<int, array{type: string, title: string, language: string, url: string, pageCount: int, eprelUrl: string}>
	 */
	private static function normalize_documents( $documents ): array {
		$out = array();
		foreach ( is_array( $documents ) ? $documents : array() as $d ) {
			if ( ! is_array( $d ) || ! preg_match( '#^https?://#i', (string) ( $d['url'] ?? '' ) ) ) {
				continue;
			}
			$eprel = (string) ( $d['eprelUrl'] ?? '' );
			$out[] = array(
				'type'      => (string) ( $d['type'] ?? 'other' ),
				'title'     => (string) ( $d['title'] ?? '' ),
				'language'  => (string) ( $d['language'] ?? '' ),
				'url'       => (string) $d['url'],
				'pageCount' => (int) ( $d['pageCount'] ?? 0 ),
				'eprelUrl'  => preg_match( '#^https://#i', $eprel ) ? $eprel : '',
			);
			if ( count( $out ) >= 12 ) {
				break;
			}
		}
		return $out;
	}

	private static function normalize_offer( array $o ): array {
		$empty = array(
			'amount'    => '0',
			'currency'  => '',
			'formatted' => '',
		);
		$o    += array(
			'id'               => md5( (string) $o['url'] ),
			'shop'             => array(),
			'title'            => null,
			'price'            => $empty,
			'oldPrice'         => null,
			'shipping'         => null,
			'total'            => null,
			'savings'          => null,
			'availability'     => 'unknown',
			'availabilityText' => null,
			'delivery'         => null,
			'condition'        => 'new',
			'checkedAt'        => '',
			'isBest'           => false,
			// Amazon-Verkaufsrang (#70, API ab Server-Stand mit Migration 0137; ältere Antworten ohne Feld)
			'salesRank'        => null,
		);
		$o['shop'] += array(
			'id'      => '',
			'type'    => '',
			'name'    => '',
			'logoUrl' => null,
		);
		$o['total']     = is_array( $o['total'] ) ? $o['total'] : $o['price'];
		$o['delivery']  = is_array( $o['delivery'] ) && '' !== (string) ( $o['delivery']['text'] ?? '' ) ? $o['delivery'] + array( 'fast' => false ) : null;
		$o['isBest']    = (bool) $o['isBest'];
		$rank           = is_array( $o['salesRank'] ) ? $o['salesRank'] : array();
		$o['salesRank'] = is_numeric( $rank['rank'] ?? null ) && (int) $rank['rank'] > 0 ? array(
			'rank'     => (int) $rank['rank'],
			'category' => is_string( $rank['category'] ?? null ) && '' !== trim( $rank['category'] ) ? trim( $rank['category'] ) : null,
		) : null;
		return $o;
	}
}
