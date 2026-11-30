<?php
/**
 * HTTP-Client für die Public API von affilinode.
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class Client {

	/** Harte Obergrenze pro Frontend-Request, damit ein API-Ausfall die Seite nicht bremst. */
	public const TIMEOUT = 3;

	/** Fest, nicht einstellbar (Upstream). */
	private string $base_url;

	public function __construct(
		private string $api_key,
		private int $timeout = self::TIMEOUT
	) {
		$this->base_url = Upstream::url();
	}

	/**
	 * GET /v1/products?ids=…
	 *
	 * @param string[] $ids Produkt-Kennungen (zentrale ID, asin:…, gtin:…, mpn:…, atkp:…).
	 * @return array{ok: bool, code: int, data: ?array, error: ?string}
	 */
	public function products( array $ids, string $locale, string $country ): array {
		return $this->request( '/v1/products', array( 'ids' => $ids ) + self::scope( $locale, $country ) );
	}

	/**
	 * GET /v1/compare?ids=…&replace=true
	 *
	 * @param string[] $ids Produkt-Kennungen.
	 */
	public function compare( array $ids, string $locale, string $country, bool $replace ): array {
		return $this->request( '/v1/compare', array( 'ids' => $ids ) + self::scope( $locale, $country ) + array( 'replace' => $replace ? 'true' : 'false' ) );
	}

	/**
	 * GET /v1/compare-tables/:id?locale=&country=&replace=true – gespeicherte Vergleichstabelle aus dem Dashboard
	 * mit aufgelösten Zeilen (Standardzeilen, Datenblattfelder, eigene Zeilen) und Hervorhebung.
	 */
	public function compare_table( string $id, string $locale, string $country, bool $replace ): array {
		return $this->request( '/v1/compare-tables/' . rawurlencode( $id ), self::scope( $locale, $country ) + array( 'replace' => $replace ? 'true' : 'false' ) );
	}

	/**
	 * GET /v1/lists/:id?limit=&locale=&country=&replace=true
	 */
	public function list( string $id, string $locale, string $country, int $limit, bool $replace ): array {
		$query = self::scope( $locale, $country ) + array( 'replace' => $replace ? 'true' : 'false' );
		if ( $limit > 0 ) {
			$query['limit'] = (string) $limit;
		}
		return $this->request( '/v1/lists/' . rawurlencode( $id ), $query );
	}

	/**
	 * GET /v1/lists/amazon?keyword=&sort=bestseller|new&limit=&node=&replace=&locale=&country= – dynamische
	 * Amazon-Liste; affilinode legt sie beim ersten Abruf je Site und Stichwort an (list.source.status „building“,
	 * solange die Produkte angelegt werden).
	 */
	public function amazon_list( string $keyword, string $sort, int $limit, string $node, string $locale, string $country, bool $replace ): array {
		$query = array(
			'keyword' => $keyword,
			'sort'    => $sort,
			'limit'   => (string) $limit,
			'replace' => $replace ? 'true' : 'false',
		) + self::scope( $locale, $country );
		if ( '' !== $node ) {
			$query['node'] = $node;
		}
		return $this->request( '/v1/lists/amazon', $query );
	}

	/**
	 * GET /v1/products/:id/price-history?days=&locale=&country=
	 */
	public function price_history( string $id, string $locale, string $country, int $days ): array {
		return $this->request( '/v1/products/' . rawurlencode( $id ) . '/price-history', array( 'days' => (string) $days ) + self::scope( $locale, $country ) );
	}

	/**
	 * GET /v1/products/:id/spare-parts?locale=&country= – Ersatzteile des Geräts, nach Art gruppiert.
	 */
	public function spare_parts( string $id, string $locale, string $country ): array {
		return $this->request( '/v1/products/' . rawurlencode( $id ) . '/spare-parts', self::scope( $locale, $country ) );
	}

	/**
	 * GET /v1/products/:id/accessories?locale=&country= – Zubehör des Produkts (Hülle, Ladegerät, Kabel …), nach Art
	 * gruppiert; Varianten erben das Zubehör des Hauptprodukts.
	 */
	public function accessories( string $id, string $locale, string $country ): array {
		return $this->request( '/v1/products/' . rawurlencode( $id ) . '/accessories', self::scope( $locale, $country ) );
	}

	/**
	 * GET /v1/products/:id/alternatives?kinds=&limit=&scope=&locale=&country= – günstigere, besser ausgestattete
	 * Produkte und Nachfolger ([affilinode_alternatives], #108). Die vollen Produkte für die Karten holt products().
	 *
	 * @param array<string, string> $query Alternatives::query() (kinds, limit, scope).
	 */
	public function alternatives( string $id, array $query, string $locale, string $country ): array {
		return $this->request( '/v1/products/' . rawurlencode( $id ) . '/alternatives', $query + self::scope( $locale, $country ) );
	}

	/**
	 * GET /v1/products/:id/complements?limit=&scope=&locale=&country= – bestätigte „Passt dazu“-Geräte
	 * ([affilinode_complements], Issue #231). Die vollen Produkte für die Karten holt products().
	 *
	 * @param array<string, string> $query Complements::query() (limit, scope).
	 */
	public function complements( string $id, array $query, string $locale, string $country ): array {
		return $this->request( '/v1/products/' . rawurlencode( $id ) . '/complements', $query + self::scope( $locale, $country ) );
	}

	/**
	 * GET /v1/products/:id/software?locale= – Software-Steckbrief ([affilinode_software]): Zeilen, Neuerungen, Links des
	 * Herstellers und die Texte der Box in der Sprache der Anfrage. Ohne Angaben 404.
	 */
	public function software( string $id, string $locale ): array {
		return $this->request( '/v1/products/' . rawurlencode( $id ) . '/software', array( 'locale' => $locale ) );
	}

	/** GET /v1/products/:id/support?locale= – „Bis wann gibt es Updates?“ ([affilinode_support]). Ohne Zusage 404. */
	public function support( string $id, string $locale ): array {
		return $this->request( '/v1/products/' . rawurlencode( $id ) . '/support', array( 'locale' => $locale ) );
	}

	/** GET /v1/products/:id/seals?locale= – Siegel und Zertifikate ([affilinode_seals]). Ohne Siegel 404. */
	public function seals( string $id, string $locale ): array {
		return $this->request( '/v1/products/' . rawurlencode( $id ) . '/seals', array( 'locale' => $locale ) );
	}

	/**
	 * GET /v1/products/:id/buytime?locale=&country= – „Jetzt kaufen oder warten?“ ([affilinode_buytime]): Einordnung des
	 * Preises aus dem eigenen Preisverlauf im Land, Aktionstage, Betriebskosten.
	 */
	public function buytime( string $id, string $locale, string $country ): array {
		return $this->request( '/v1/products/' . rawurlencode( $id ) . '/buytime', self::scope( $locale, $country ) );
	}

	/**
	 * GET /v1/packing-lists/:code?climate=&season=&locale=&country= – Packliste ([affilinode_packing]): Einträge nach
	 * Gruppen für die gewählte Auswahl (ohne Angabe die Voreinstellung der Liste), je Eintrag die IDs der Produkte. Die
	 * Produkte selbst holt products(). Unbekannt oder nicht veröffentlicht 404.
	 *
	 * @param array<string, string> $query Travel::packing_query() (climate, season).
	 */
	public function packing_list( string $code, array $query, string $locale, string $country ): array {
		return $this->request( '/v1/packing-lists/' . rawurlencode( $code ), $query + self::scope( $locale, $country ) );
	}

	/** GET /v1/trip-plans/:code?locale= – Reiseplan ([affilinode_trip_plan]) mit Zeiträumen und Bausteinen. Unbekannt 404. */
	public function trip_plan( string $code, string $locale ): array {
		return $this->request( '/v1/trip-plans/' . rawurlencode( $code ), array( 'locale' => $locale ) );
	}

	/**
	 * GET /v1/products/:id/highlights?count=&fields=&locale=&country= – Kernwerte mit Einordnung in die Produktart
	 * ([affilinode_glance], #110).
	 *
	 * @param array<string, string> $query Glance::query() (count, fields).
	 */
	public function glance( string $id, array $query, string $locale, string $country ): array {
		return $this->request( '/v1/products/' . rawurlencode( $id ) . '/highlights', $query + self::scope( $locale, $country ) );
	}

	/**
	 * GET /v1/versus?ids=a,b(,c)&faq=&amazonPrices=&locale=&country= – zwei oder drei Produkte gegenübergestellt
	 * ([affilinode_versus], #132): wie /v1/compare plus Urteile je Bereich, Fazit und FAQ.
	 *
	 * @param string[]              $ids   Produkt-Kennungen (2–3).
	 * @param array<string, string> $query Versus::query() (faq, amazonPrices).
	 */
	public function versus( array $ids, array $query, string $locale, string $country ): array {
		return $this->request( '/v1/versus', array( 'ids' => $ids ) + $query + self::scope( $locale, $country ) );
	}

	/**
	 * GET /v1/versus/suggestions?product=&type=&limit=&scope= – sinnvolle Paarungen für „A vs B“ (#132).
	 *
	 * @param array<string, string> $query product, type, limit, scope.
	 */
	public function versus_suggestions( array $query, string $locale, string $country ): array {
		return $this->request( '/v1/versus/suggestions', $query + self::scope( $locale, $country ) );
	}

	/**
	 * GET /v1/products/:id/tariffs?locale=&country=&limit=&sort= – das Gerät samt Vertragsangeboten
	 * (Gerät + Mobilfunktarif); sort: effective|monthly|upfront.
	 */
	public function tariffs( string $id, string $locale, string $country, int $limit, string $sort, string $provider = '', string $network = '' ): array {
		return $this->request(
			'/v1/products/' . rawurlencode( $id ) . '/tariffs',
			self::scope( $locale, $country ) + array(
				'limit' => (string) $limit,
				'sort'  => $sort,
			) + ( '' !== $provider ? array( 'provider' => $provider ) : array() ) + ( '' !== $network ? array( 'network' => $network ) : array() )
		);
	}

	/**
	 * GET /v1/views?type= – Kategorie-Sichten („Zigbee-Steckdosen“): Produktart plus gespeicherter Filter.
	 */
	public function views( string $type = '' ): array {
		return $this->request( '/v1/views', '' !== $type ? array( 'type' => $type ) : array() );
	}

	/**
	 * GET /v1/views/:key/products?limit=&locale=&country= – Produkte einer Sicht (Katalogform, nur IDs
	 * und Eckdaten; die Darstellung holt die vollen Produkte anschließend über /v1/products).
	 */
	public function view_products( string $key, string $locale, string $country, int $limit ): array {
		$query = self::scope( $locale, $country );
		if ( $limit > 0 ) {
			$query['limit'] = (string) $limit;
		}
		return $this->request( '/v1/views/' . rawurlencode( $key ) . '/products', $query );
	}

	/**
	 * GET /v1/reporting/summary – Zahlen dieser Site (Klicks, Bestellungen, Umsatz, Provision).
	 *
	 * Der Site-API-Key sieht ausschließlich die eigene Site; der Server erzwingt das.
	 *
	 * @param array<string, string> $query from, to, groupBy, articleKey, limit …
	 */
	public function reporting( array $query ): array {
		return $this->request( '/v1/reporting/summary', $query );
	}

	/**
	 * GET /v1/reporting/revenue – Umsatz dieser Site aus den Affiliate-Netzwerken (#131): Provision offen,
	 * bestätigt und storniert, EPC, Provision je 1.000 Seitenaufrufe.
	 *
	 * @param array<string, string> $query from, to, groupBy, articleKey, limit …
	 */
	public function revenue( array $query ): array {
		return $this->request( '/v1/reporting/revenue', $query );
	}

	/** GET /v1/lists?q= */
	public function lists_index( string $q ): array {
		return $this->request( '/v1/lists', '' !== $q ? array( 'q' => $q ) : array() );
	}

	/**
	 * GET /v1/deals?type=&minDrop=&filter=&limit=&locale=&country= – gesunkene Bestpreise, nach Produktart und Merkmalen.
	 *
	 * @param string[] $types  Produktarten (samt Unterarten).
	 * @param string   $filter Merkmalsfilter (Shortcodes::deal_filter()), z. B. matter=native; '' = keiner.
	 * @param int      $best       Nur Deals mit dem niedrigsten Preis der letzten N Tage (7–365); 0 = aus.
	 * @param int      $min_offers Mindestzahl Shops mit aktuellem Preis (1–10); 0 = aus.
	 */
	public function deals( array $types, int $min_drop, int $limit, string $locale, string $country, string $filter = '', int $best = 0, int $min_offers = 0 ): array {
		$query = array( 'limit' => (string) $limit ) + self::scope( $locale, $country );
		if ( $types ) {
			$query['type'] = implode( ',', $types );
		}
		if ( '' !== $filter ) {
			$query['filter'] = $filter;
		}
		if ( $min_drop > 0 ) {
			$query['minDrop'] = (string) $min_drop;
		}
		if ( $best > 0 ) {
			$query['best'] = (string) $best;
		}
		if ( $min_offers > 0 ) {
			$query['minOffers'] = (string) $min_offers;
		}
		return $this->request( '/v1/deals', $query );
	}

	/** GET /v1/search?q=&type=&limit=&locale=&country= */
	public function search( string $q, string $type, int $limit, string $locale, string $country ): array {
		$query = array(
			'q'     => $q,
			'limit' => (string) $limit,
		) + self::scope( $locale, $country );
		if ( '' !== $type ) {
			$query['type'] = $type;
		}
		return $this->request( '/v1/search', $query );
	}

	/**
	 * GET /v1/products/search – facettierte Suche ([affilinode_search], #74): Treffer in Katalogform, Facetten mit
	 * Zählern. Die vollen Produkte für die Karten holt products().
	 *
	 * @param array<string, string> $query Search::query() (q, type, facets, sort, page, perPage, scope, filter[…]).
	 */
	public function product_search( array $query, string $locale, string $country ): array {
		return $this->request( '/v1/products/search', $query + self::scope( $locale, $country ) );
	}

	/**
	 * GET /v1/compatibility/systems – wählbare Systeme des Kompatibilitäts-Checks ([affilinode_compat], #107), nur
	 * solche mit passenden Produkten.
	 *
	 * @param array<string, string> $query CompatCheck::systems_query() (type, kind).
	 */
	public function compatibility_systems( array $query, string $locale ): array {
		return $this->request( '/v1/compatibility/systems', $query + ( '' !== $locale ? array( 'locale' => $locale ) : array() ) );
	}

	/**
	 * GET /v1/compatibility – passende Produkte zu einem System bzw. mit product das Urteil für ein Produkt (#107).
	 *
	 * @param array<string, string> $query CompatCheck::query() (system, product, type, sort, page, perPage).
	 */
	public function compatibility( array $query, string $locale, string $country ): array {
		return $this->request( '/v1/compatibility', $query + self::scope( $locale, $country ) );
	}

	/**
	 * GET /v1/categories/:type/top – „Bester in der Kategorie“ ([affilinode_top], #109): Top N einer Produktart mit
	 * Wert, Begründung und Badge je Platz. Die vollen Produkte für die Karten holt products().
	 *
	 * @param array<string, string> $query TopBox::query() (by, limit, scope, available).
	 */
	public function category_top( string $type, array $query, string $locale, string $country ): array {
		return $this->request( '/v1/categories/' . rawurlencode( $type ) . '/top', $query + self::scope( $locale, $country ) );
	}

	/**
	 * GET /v1/coupons?shop=&merchant=&product=&kind=&limit= – Gutscheine und Aktionen der Händler ([affilinode_coupons]
	 * und unter Produktboxen, #115), Links mit den Tracking-IDs dieser Website.
	 *
	 * @param array<string, string> $query Coupons::query().
	 */
	public function coupons( array $query, string $locale, string $country ): array {
		return $this->request( '/v1/coupons', $query + self::scope( $locale, $country ) );
	}

	/**
	 * GET /v1/banners?id=&shop=&program=&network=&limit= – Werbebanner aus den Partnerprogrammen ([affilinode_banner],
	 * #170), Klick-Links mit den Tracking-IDs dieser Website. Ohne Tarif-Fähigkeit banners 402.
	 *
	 * @param array<string, string> $query Banners::query().
	 */
	public function banners( array $query, string $locale, string $country ): array {
		return $this->request( '/v1/banners', $query + self::scope( $locale, $country ) );
	}

	/**
	 * GET /v1/looks/:code?src=wordpress – „Shop my Look“ ([affilinode_look], #172): veröffentlichter Look mit Bildern,
	 * Punkten (Position in %) und je Punkt einem Eintrag (Preis nur wo erlaubt, Ziel im Land). Klicks außer Amazon laufen
	 * über den Klickzähler des Looks (Herkunft wordpress). Ohne Tarif-Fähigkeit bio_pages 402, unbekannt 404.
	 */
	public function look( string $code, string $locale, string $country ): array {
		return $this->request( '/v1/looks/' . rawurlencode( $code ), array( 'src' => 'wordpress' ) + self::scope( $locale, $country ) );
	}

	/**
	 * POST /v1/banners/stats – gesammelte Aufrufe und Klicks je Banner (#170, BoxStats::record_banners()). Nicht
	 * blockierend: Die Antwort wartet niemand ab, der Besucher-Request wird nicht gebremst.
	 *
	 * @param array<int, array{id: string, v: int, c: int}> $rows Höchstens 50 Zeilen.
	 * @return array{ok: bool, code: int, data: ?array, error: ?string}
	 */
	public function banner_stats( array $rows ): array {
		return $this->send( 'POST', '/v1/banners/stats', array(), array( 'rows' => array_values( array_slice( $rows, 0, 50 ) ) ), array(), false );
	}

	/**
	 * GET /v1/categories/:type/scatter – Preis-Leistungs-Diagramm ([affilinode_scatter], #111): je Produkt aktueller
	 * Bestpreis und ein Datenblattwert samt Achsen. Die vollen Produkte (Links zum Angebot) holt products().
	 *
	 * @param array<string, string> $query ScatterChart::query() (field, limit, scope, highlight).
	 */
	public function category_scatter( string $type, array $query, string $locale, string $country ): array {
		return $this->request( '/v1/categories/' . rawurlencode( $type ) . '/scatter', $query + self::scope( $locale, $country ) );
	}

	/**
	 * GET /v1/advisors/:id?country= – Fragen eines Produktberaters ([affilinode_advisor], #106), ohne Regeln.
	 */
	public function advisor( string $id, string $country ): array {
		return $this->request( '/v1/advisors/' . rawurlencode( $id ), array( 'country' => $country ) );
	}

	/**
	 * GET /v1/advisors/:id/result – passende Produkte zu den Antworten, mit Punktzahl und Begründung. Die vollen
	 * Produkte für die Karten holt products().
	 *
	 * @param array<string, string> $query Advisor::query() (a[<frage>], scope, count).
	 */
	public function advisor_result( string $id, array $query, string $locale, string $country ): array {
		return $this->request( '/v1/advisors/' . rawurlencode( $id ) . '/result', $query + self::scope( $locale, $country ) );
	}

	/**
	 * POST /v1/advisors/:id/events – anonyme Ablauf-Ereignisse des Produktberaters (Frage gezeigt/beantwortet, Klick auf
	 * ein Ergebnis) für die Abbruchauswertung im Dashboard. Nicht blockierend, ohne Angaben zum Besucher.
	 *
	 * @param array<int, array{type: string, question?: string}> $events Advisor::events().
	 * @return array{ok: bool, code: int, data: ?array, error: ?string}
	 */
	public function advisor_events( string $id, array $events ): array {
		return $this->send( 'POST', '/v1/advisors/' . rawurlencode( $id ) . '/events', array(), array( 'events' => array_values( $events ) ), array(), false );
	}

	/**
	 * GET /v1/categories?locale=&links= – Produktarten mit Anzahl, für die Filterleiste der Produktseite; mit $links
	 * auch die Querverweise des Anzeige-Baums (#99) mit `canonicalKey` – für Kategorie-Hubs und Breadcrumbs (#116).
	 */
	public function categories( string $locale, bool $links = false ): array {
		$query = '' !== $locale ? array( 'locale' => $locale ) : array();
		if ( $links ) {
			$query['links'] = 'true';
		}
		return $this->request( '/v1/categories', $query );
	}

	/**
	 * GET /v1/categories/:type/products – blätterbare Liste einer Produktart.
	 *
	 * Die Produktseite braucht etwas, das OHNE Suchbegriff antwortet; `/v1/search` verlangt mindestens
	 * zwei Zeichen und taugt deshalb nicht als Übersicht.
	 *
	 * @param array<string, string> $extra Zusätzliche Filter (brand, sort, cursor, q).
	 */
	public function category_products( string $type, string $locale, string $country, int $limit, array $extra = array() ): array {
		$query = array( 'limit' => (string) $limit ) + $extra + self::scope( $locale, $country );
		return $this->request( '/v1/categories/' . rawurlencode( $type ) . '/products', $query );
	}

	/**
	 * POST /v1/product-requests – ein Produkt suchen lassen, das der Katalog noch nicht kennt.
	 *
	 * `wait` hält die Antwort bis zu 15 s auf; für den Import ist das genau richtig, weil der Mensch
	 * ohnehin auf das Ergebnis der Zeile wartet. Antwort 200 = fertig, 202 = läuft noch.
	 *
	 * @param array<string, mixed> $input       Mindestens eines von query, gtin, asin, url, mpn.
	 * @param array<string, mixed> $options     selection, countries, constraints.
	 * @param string               $idempotency Gleicher Schlüssel → gleicher Auftrag, kein zweites Kontingent.
	 */
	public function create_request( array $input, array $options, string $idempotency, int $wait = 0 ): array {
		$body    = array( 'input' => $input ) + $options;
		$headers = '' !== $idempotency ? array( 'Idempotency-Key' => $idempotency ) : array();
		$query   = $wait > 0 ? array( 'wait' => (string) $wait ) : array();
		return $this->send( 'POST', '/v1/product-requests', $query, $body, $headers );
	}

	/**
	 * POST /v1/migration/amazon-links – Amazon-Links ohne Amazon-Schnittstelle übernehmen („Amazon (nur Link)“): Der
	 * Server hängt den Link an vorhandene bzw. zentrale Produkte; was sich nicht zuordnen lässt, kommt als `needs_name`
	 * zurück (es wird kein Produkt erfunden).
	 *
	 * @param array<int, array{asin: string, country?: string, marketplace?: string, ean?: string}> $items Höchstens 50.
	 */
	public function amazon_links( array $items ): array {
		return $this->send( 'POST', '/v1/migration/amazon-links', array(), array( 'items' => array_values( $items ) ) );
	}

	/**
	 * GET /v1/product-requests?status=&limit=&cursor= – eigene Aufträge auflisten.
	 *
	 * Vor allem für die offenen Auswahlfälle: Ohne diese Liste bliebe ein mehrdeutiger Auftrag
	 * unauflösbar, sobald die Seite geschlossen wurde, auf der er entstanden ist.
	 */
	public function list_requests( string $status, int $limit, string $cursor = '' ): array {
		$query = array( 'limit' => (string) $limit );
		if ( '' !== $status ) {
			$query['status'] = $status;
		}
		if ( '' !== $cursor ) {
			$query['cursor'] = $cursor;
		}
		return $this->request( '/v1/product-requests', $query );
	}

	/** GET /v1/product-requests/:id – Stand eines Auftrags. */
	public function request_status( string $id ): array {
		return $this->request( '/v1/product-requests/' . rawurlencode( $id ), array() );
	}

	/**
	 * POST /v1/product-requests/:id/select – Kandidat bei `needs_selection` auswählen.
	 *
	 * Ein Mehrstück-Kandidat (2er-Pack) wird nie ein eigenes Produkt (#117): `$single` ist der Einzelkandidat
	 * derselben Auswahl, dem das Pack zugeordnet wird; ohne ihn sucht der Server ein eindeutiges Einzelprodukt
	 * und meldet sonst 409 `pack_needs_single`.
	 */
	public function select_candidate( string $id, string $candidate, string $product_type = '', string $single = '' ): array {
		$body = array( 'candidate' => $candidate );
		if ( '' !== $product_type ) {
			$body['productType'] = $product_type;
		}
		if ( '' !== $single ) {
			$body['singleCandidate'] = $single;
		}
		return $this->send( 'POST', '/v1/product-requests/' . rawurlencode( $id ) . '/select', array(), $body );
	}

	/**
	 * POST /v1/product-requests/:id/reject – keiner der Treffer passt.
	 *
	 * Ohne diesen Weg bleibt ein mehrdeutiger Auftrag für immer in der Liste stehen; man kann ihn
	 * annehmen oder ignorieren, aber nicht abschließen.
	 */
	public function reject_request( string $id, string $reason = '' ): array {
		$body = '' !== $reason ? array( 'reason' => $reason ) : array();
		return $this->send( 'POST', '/v1/product-requests/' . rawurlencode( $id ) . '/reject', array(), $body );
	}

	/**
	 * GET /v1/catalog/changes?since=&cursor=&limit= – seit `since` geänderte und gelöschte Produkte, stabil nach
	 * (updatedAt, id) sortiert; `nextCursor` setzt fort (dann gilt `since` nicht mehr). Für den Abgleich der
	 * Produktseiten (ProductPagesSync.php).
	 *
	 * @param string $since  ISO-Zeitpunkt.
	 * @param string $cursor nextCursor der vorigen Seite ('' = von `since` an).
	 * @param int    $limit  1–1000.
	 */
	public function catalog_changes( string $since, string $cursor, int $limit ): array {
		$query = array(
			'since' => $since,
			'limit' => (string) max( 1, min( 1000, $limit ) ),
		);
		if ( '' !== $cursor ) {
			$query['cursor'] = $cursor;
		}
		return $this->request( '/v1/catalog/changes', $query );
	}

	/**
	 * GET /v1/autolink/terms?locale= – Begriffe für die automatische Verlinkung (Autolink.php): aktive Produkte
	 * (Titel, Marke, Modell), Kategorien mit Synonymen, aktive Shops, Amazon-Suche mit dem Tag der Site.
	 */
	public function autolink_terms( string $locale ): array {
		return $this->request( '/v1/autolink/terms', '' !== $locale ? array( 'locale' => $locale ) : array() );
	}

	/**
	 * POST /v1/mail/price-alert – Preisalarm-Mail über affilinode verschicken (#119, AlertMail.php).
	 *
	 * @param array<string, mixed> $payload kind, to, locale, siteName, product, price, links.
	 * @return array{ok: bool, code: int, data: ?array, error: ?string}
	 */
	public function price_alert_mail( array $payload ): array {
		return $this->send( 'POST', '/v1/mail/price-alert', array(), $payload );
	}

	/** GET /v1/mail/status – im Konto eingestellter Versandweg der Preisalarme (#119). */
	public function mail_status(): array {
		return $this->request( '/v1/mail/status', array() );
	}

	/** GET /v1/me – für „Verbindung testen“. */
	public function me(): array {
		return $this->request( '/v1/me', array() );
	}

	/**
	 * POST /v1/migration/atkp – ein Häppchen Produkte/Listen einer Unterseite (Migration vom Affiliate Toolkit).
	 *
	 * @param array<string, mixed> $payload Nutzlast aus AtkpMigration::payload().
	 * @return array{ok: bool, code: int, data: ?array, error: ?string}
	 */
	public function migrate_atkp( array $payload ): array {
		return $this->send( 'POST', '/v1/migration/atkp', array(), $payload );
	}

	/**
	 * POST /v1/content – Beiträge für „Passend zum Inhalt“ übermitteln (höchstens 50 je Aufruf, ContentSync.php).
	 *
	 * @param array<int, array<string, mixed>> $items externalId, url, title, text, publishedAt, updatedAt, deleted.
	 * @return array{ok: bool, code: int, data: ?array, error: ?string}
	 */
	public function push_content( array $items ): array {
		return $this->send(
			'POST',
			'/v1/content',
			array(),
			array(
				'source' => 'wordpress',
				'items'  => array_values( $items ),
			)
		);
	}

	/**
	 * POST /v1/site/tracking – Tracking-Werte der Website melden (Amazon-Tracking-IDs, Awin-clickrefs,
	 * eBay-Kampagnen-IDs; höchstens 100 je Aufruf, TrackingSync.php). Multisite: Unterseite über X-AC-Blog.
	 *
	 * @param array{shop: string, tags: array<int, array{value: string, source: string, primary?: bool}>} $payload Nutzlast.
	 * @return array{ok: bool, code: int, data: ?array, error: ?string}
	 */
	public function report_tracking( array $payload ): array {
		return $this->send( 'POST', '/v1/site/tracking', array(), $payload );
	}

	/**
	 * POST /v1/link-guard/report – Link-Wächter (#122): Produkte der geprüften Beiträge melden, dazu ausgeführte
	 * Ersetzungen und Ausgeblendetes (LinkGuard.php). Antwort: Funde mit Vorschlägen und angeforderte Ersetzungen.
	 *
	 * @param array{posts: array, applied: array, ignored: array} $payload Nutzlast.
	 * @return array{ok: bool, code: int, data: ?array, error: ?string}
	 */
	public function link_guard_report( array $payload ): array {
		return $this->send( 'POST', '/v1/link-guard/report', array(), $payload );
	}

	/**
	 * POST /v1/short-links (#124) – Geo-Kurzlink für ein Produkt (Ziel je Besucherland, Regeln der Site).
	 *
	 * @param array{product: string, channel: string, title?: string, overview?: bool} $payload Anfrage.
	 * @return array{ok: bool, code: int, data: ?array, error: ?string}
	 */
	public function create_short_link( array $payload ): array {
		return $this->send( 'POST', '/v1/short-links', array(), $payload );
	}

	/**
	 * POST /v1/creator-codes/:id/copied – „Code kopiert“ für einen eigenen Rabattcode (#175), Ort `plugin`.
	 *
	 * @return array{ok: bool, code: int, data: ?array, error: ?string}
	 */
	public function code_copied( string $id ): array {
		return $this->send( 'POST', '/v1/creator-codes/' . rawurlencode( $id ) . '/copied', array(), array( 'surface' => 'plugin' ) );
	}

	/**
	 * GET /v1/content/context?url=&limit= – passende Produkte zu einem übermittelten Beitrag, mit Begründung
	 * (`reasons`, nur mit Contextual Ads+).
	 *
	 * @return array{ok: bool, code: int, data: ?array, error: ?string}
	 */
	public function content_context( string $url, int $limit, string $locale, string $country ): array {
		return $this->request(
			'/v1/content/context',
			array(
				'url'   => $url,
				'limit' => (string) $limit,
			) + self::scope( $locale, $country )
		);
	}

	/**
	 * GET /v1/migration/atkp/status?blogId=&kind=&status=&limit=&offset=
	 *
	 * @param array<string, string> $query Filter.
	 */
	public function migration_status( array $query = array() ): array {
		return $this->request( '/v1/migration/atkp/status', $query );
	}

	/**
	 * Unterseite der aktuellen Anfrage (Multisite). Das Plugin läuft netzwerkweit mit EINEM
	 * API-Schlüssel – affilinode unterscheidet die Unterseiten über diese Header und setzt je
	 * Unterseite eigene Tracking-IDs ein (Sites → Tracking-IDs → Unterseiten).
	 *
	 * Name und Adresse werden prozentkodiert (UTF-8), damit Umlaute und Zeilenumbrüche keine
	 * ungültigen Header erzeugen; der Server dekodiert sie wieder.
	 *
	 * @return array<string, string>
	 */
	private static function blog_headers(): array {
		if ( ! function_exists( 'is_multisite' ) || ! is_multisite() ) {
			return array();
		}
		$blog_id = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 0;
		if ( $blog_id < 1 ) {
			return array();
		}
		$headers = array( 'X-AC-Blog' => (string) $blog_id );
		$name    = trim( (string) get_bloginfo( 'name' ) );
		if ( '' !== $name ) {
			$headers['X-AC-Blog-Name'] = rawurlencode( mb_substr( $name, 0, 200 ) );
		}
		$url = trim( (string) home_url( '/' ) );
		if ( '' !== $url ) {
			$headers['X-AC-Blog-Url'] = rawurlencode( mb_substr( $url, 0, 500 ) );
		}
		return $headers;
	}

	/**
	 * @return array{locale: string, country: string}
	 */
	private static function scope( string $locale, string $country ): array {
		return array(
			'locale'  => $locale,
			'country' => $country,
		);
	}

	/**
	 * @param array<string, string|string[]> $query Parameter; Listen werden als ids=a,b,c übergeben.
	 * @return array{ok: bool, code: int, data: ?array, error: ?string}
	 */
	private function request( string $path, array $query ): array {
		return $this->send( 'GET', $path, $query, null );
	}

	/**
	 * @param array<string, string|string[]> $query Parameter.
	 * @param array<string, mixed>|null      $body  JSON-Body (POST).
	 * @return array{ok: bool, code: int, data: ?array, error: ?string}
	 */
	/**
	 * @param array<string, string> $headers  Zusätzliche Kopfzeilen (z. B. Idempotency-Key).
	 * @param bool                  $blocking false: Anfrage abschicken, ohne auf die Antwort zu warten (ok ohne Daten).
	 */
	private function send( string $method, string $path, array $query, ?array $body, array $headers = array(), bool $blocking = true ): array {
		if ( '' === $this->base_url || '' === $this->api_key ) {
			return array(
				'ok'    => false,
				'code'  => 0,
				'data'  => null,
				'error' => __( 'The API key is missing.', 'affilinode' ),
			);
		}

		$parts = array();
		foreach ( $query as $key => $value ) {
			// Kennungen einzeln kodieren, Trennkommas literal lassen (ids=asin%3AB0…,gtin%3A…).
			$parts[] = rawurlencode( $key ) . '=' . ( is_array( $value ) ? implode( ',', array_map( 'rawurlencode', $value ) ) : rawurlencode( $value ) );
		}
		$url = $this->base_url . $path . ( $parts ? '?' . implode( '&', $parts ) : '' );

		$args = array(
			'timeout'     => $this->timeout,
			'redirection' => 0, // Nie weiterleiten: der Bearer-Schlüssel ginge sonst an das Ziel der Weiterleitung mit
			'user-agent'  => 'affilinode-WordPress/' . VERSION . '; ' . home_url( '/' ),
			'headers'     => array(
				'Authorization' => 'Bearer ' . $this->api_key,
				'Accept'        => 'application/json',
			) + $headers + self::blog_headers(),
		);
		if ( ! $blocking ) {
			$args['blocking'] = false;
			$args['timeout']  = 1;
		}
		if ( 'POST' === $method ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = (string) wp_json_encode( $body ?? array() );
			$response                        = wp_remote_post( $url, $args );
		} else {
			$response = wp_remote_get( $url, $args );
		}

		if ( is_wp_error( $response ) ) {
			return array(
				'ok'    => false,
				'code'  => 0,
				'data'  => null,
				'error' => $response->get_error_message(),
			);
		}
		if ( ! $blocking ) {
			return array(
				'ok'    => true,
				'code'  => 0,
				'data'  => null,
				'error' => null,
			);
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$data = is_array( $data ) ? $data : null;

		if ( $code < 200 || $code >= 300 || null === $data ) {
			$message = is_array( $data['error'] ?? null ) ? (string) ( $data['error']['message'] ?? '' ) : '';
			return array(
				'ok'    => false,
				'code'  => $code,
				'data'  => $data,
				/* translators: %d: HTTP status code */
				'error' => '' !== $message ? $message : sprintf( __( 'Unexpected response (HTTP %d).', 'affilinode' ), $code ),
			);
		}

		return array(
			'ok'    => true,
			'code'  => $code,
			'data'  => $data,
			'error' => null,
		);
	}
}
