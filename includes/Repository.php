<?php
/**
 * Datenzugriff mit Object-Cache/Transients, Stale-while-revalidate und Fehler-Backoff.
 *
 * Cache-Keys enthalten immer die angefragte Kennung (bzw. Liste), Locale, Land und die Cache-Generation.
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class Repository {

	public const GROUP        = 'affilinode';
	public const REFRESH_HOOK = 'affilinode_refresh';

	/** Wie lange Einträge physisch aufbewahrt werden (für „letzte bekannte Daten“). */
	private const KEEP = 7 * DAY_IN_SECONDS;
	/** Nicht gefundene IDs/Listen kürzer cachen. */
	private const MISSING_TTL = 10 * MINUTE_IN_SECONDS;
	/** Produkte, deren Angebote noch gesucht werden. */
	private const PENDING_TTL = 2 * MINUTE_IN_SECONDS;
	/** Negativ-Cache nach API-Fehler. */
	private const BACKOFF = 60;
	/** Schutz gegen Mehrfachplanung der Hintergrund-Aktualisierung. */
	private const LOCK_TTL = 5 * MINUTE_IN_SECONDS;
	/** Suchergebnisse für den Generator. */
	private const SEARCH_TTL = 5 * MINUTE_IN_SECONDS;
	/** Antworten der facettierten Produktsuche ([affilinode_search]) – kurz, Preise ändern sich. */
	private const PRODUCT_SEARCH_TTL = 2 * MINUTE_IN_SECONDS;
	/** Wählbare Systeme des Kompatibilitäts-Checks ([affilinode_compat]) – ändern sich nur mit neuen Daten. */
	private const COMPAT_SYSTEMS_TTL = 60 * MINUTE_IN_SECONDS;
	/** Rangfolge „Bester in der Kategorie“ ([affilinode_top]) – kurz, damit sie sich mit Noten und Preisen erneuert. */
	private const TOP_TTL = 5 * MINUTE_IN_SECONDS;
	/** Gutscheine ([affilinode_coupons], #115) – die Netzwerke liefern alle 6 h; abgelaufene filtert Coupons::cards(). */
	private const COUPONS_TTL = 15 * MINUTE_IN_SECONDS;
	/** Werbebanner ([affilinode_banner], #170) – der Import läuft alle 12 h; abgelaufene filtert Banners::choose(). */
	private const BANNERS_TTL = 15 * MINUTE_IN_SECONDS;
	/** „Shop my Look“ ([affilinode_look], #172) – kurz: Preise im Land, Änderungen im Dashboard sollen bald sichtbar sein. */
	private const LOOKS_TTL = 15 * MINUTE_IN_SECONDS;
	/** Punkte des Preis-Leistungs-Diagramms ([affilinode_scatter]) – kurz, Preise ändern sich. */
	private const SCATTER_TTL = 5 * MINUTE_IN_SECONDS;
	/** Fragen eines Produktberaters ([affilinode_advisor]) – kurz, Änderungen im Dashboard sollen bald sichtbar sein. */
	private const ADVISOR_TTL = 5 * MINUTE_IN_SECONDS;
	/** Ergebnisse eines Produktberaters – kurz, Preise ändern sich. */
	private const ADVISOR_RESULT_TTL = MINUTE_IN_SECONDS;
	/** IDs pro API-Aufruf. */
	private const CHUNK = 50;
	/** Höchstens so viele Cache-Einträge je zentraler ID im Webhook-Index. */
	private const INDEX_MAX = 300;

	/** Zeitlimit für Anfragen aus dem Editor (Generator-Suche, Listen) in Sekunden. */
	private const EDITOR_TIMEOUT = 12;
	/** Option: Zeitpunkt der ältesten geplanten, noch nicht gelaufenen Hintergrund-Aktualisierung. */
	public const CRON_PENDING_OPTION = 'affilinode_refresh_pending_since';
	/** Ab so vielen Sekunden ohne Lauf gilt WP-Cron als stillstehend. */
	private const CRON_STALL = 15 * MINUTE_IN_SECONDS;
	/** Höchstens so viele direkte Aktualisierungen je Seitenaufruf (jede kann bis zum Zeitlimit dauern). */
	private const DIRECT_BUDGET = 4;

	private ?Client $client        = null;
	private ?Client $editor_client = null;
	private ?DemoSource $demo      = null;
	private ?string $generation    = null;
	private bool $backoff_hit      = false;
	private string $last_error     = '';
	/** Grund des letzten gescheiterten Produktabrufs, siehe failure(). */
	private string $failure = '';
	/** Nachlader-Modus (set_sync). */
	private bool $sync = false;
	/** Verbleibende direkte Aktualisierungen in diesem Aufruf. */
	private int $direct_budget = self::DIRECT_BUDGET;
	/** schedule() hat eben direkt aktualisiert – Aufrufer lesen den Cache neu. */
	private bool $refreshed_now = false;

	/** @var array<string, bool> In diesem Request bereits geplante Aktualisierungen. */
	private array $scheduled = array();

	/** @var array<string, array<string, mixed>>|null Datentypen mit Hintergrund-Aktualisierung, siehe types(). */
	private ?array $types = null;

	/**
	 * Regel der gerade gerenderten Box (#123, Shortcode `shops`/`prefer`, GeoRules) – wirkt auf products().
	 *
	 * @var array{shops: string[], prefer: string[]}|null
	 */
	private ?array $offer_rule = null;

	/**
	 * Regel je Box setzen bzw. mit null zurücknehmen (Shortcodes::render()).
	 *
	 * @param array{shops: string[], prefer: string[]}|null $rule Regel.
	 */
	public function set_offer_rule( ?array $rule ): void {
		$this->offer_rule = $rule;
	}

	/**
	 * @param array<string, mixed> $settings Effektive Einstellungen.
	 */
	public function __construct( private array $settings ) {}

	public function is_demo(): bool {
		return (bool) $this->settings['demo_mode'];
	}

	/**
	 * Produkte laden (Batch).
	 *
	 * @param string[] $ids Produkt-Kennungen.
	 * @return array{products: array<string, array>, missing: string[], error: bool} products ist nach angefragter Kennung indiziert.
	 */
	public function products( array $ids, string $locale, string $country ): array {
		$ids    = array_values( array_unique( array_filter( array_map( 'strval', $ids ) ) ) );
		$result = array(
			'products' => array(),
			'missing'  => array(),
			'error'    => false,
		);
		if ( ! $ids ) {
			return $result;
		}

		if ( $this->is_demo() ) {
			return $this->with_rule( array( 'error' => false ) + self::map_response( $ids, $this->demo()->products( $ids, $locale, $country ) ) );
		}

		$now     = time();
		$entries = array();
		$fetch   = array();
		$stale   = array();

		// Ohne persistenten Object Cache liegt jeder Eintrag als Transient in der Options-Tabelle (zwei Abfragen je
		// Eintrag): alle Einträge dieser Seite mit einer einzigen Abfrage vorladen statt N+1
		$this->prime( array_map( fn( string $id ): string => $this->key( 'p', $id, $locale, $country ), $ids ) );

		foreach ( $ids as $id ) {
			$entry = $this->read( $this->key( 'p', $id, $locale, $country ) );
			if ( null === $entry ) {
				$fetch[] = $id;
				continue;
			}
			if ( $this->expired( $entry, $now ) ) {
				// Ein abgelaufenes „nicht gefunden“ nie weiter ausliefern: das Produkt kann inzwischen angelegt sein
				// (frisch importiert), und Besucher sähen sonst bis zur Hintergrund-Aktualisierung nichts.
				if ( $entry['m'] ) {
					$fetch[] = $id;
					continue;
				}
				$stale[] = $id;
			}
			$entries[ $id ] = $entry;
		}

		if ( $fetch ) {
			$this->failure = '';
			$fresh         = $this->in_backoff() ? null : $this->fetch_products( $fetch, $locale, $country );
			if ( null === $fresh ) {
				$result['error'] = true;
				// Pause nach einem früheren Fehler: der Grund von damals ist nicht mehr bekannt
				$this->failure = '' !== $this->failure ? $this->failure : self::failure_of( Settings::api_key_unreadable( $this->settings ), '' === Settings::api_key( $this->settings ), 0 );
			} else {
				$entries += $fresh;
			}
		}

		if ( $stale ) {
			$this->refreshed_now = false;
			$this->schedule( 'products', $stale, $locale, $country );
			// Direkt aktualisiert (Nachlader bzw. WP-Cron steht): gleich die frischen Daten ausgeben
			if ( $this->refreshed_now ) {
				foreach ( $stale as $id ) {
					$entry = $this->read( $this->key( 'p', $id, $locale, $country ) );
					if ( null !== $entry ) {
						$entries[ $id ] = $entry;
					}
				}
			}
		}

		foreach ( $ids as $id ) {
			if ( ! isset( $entries[ $id ] ) ) {
				continue;
			}
			if ( $entries[ $id ]['m'] || ! is_array( $entries[ $id ]['d'] ) ) {
				$result['missing'][] = $id;
			} else {
				$result['products'][ $id ] = $entries[ $id ]['d'];
			}
		}
		return $this->with_rule( $result );
	}

	/**
	 * Warum scheiterte der letzte Produktabruf (products() mit error = true)? Für Hinweise an Redakteure.
	 *
	 * @return string key_unreadable | key_missing | rejected (Schlüssel abgelehnt bzw. ohne Recht) | unreachable | unavailable | ''
	 */
	public function failure(): string {
		return $this->failure;
	}

	/**
	 * Grund eines gescheiterten Abrufs aus Schlüsselzustand und HTTP-Code (reine Funktion, testbar).
	 *
	 * @param int $code HTTP-Status, 0 = keine Antwort.
	 */
	public static function failure_of( bool $key_unreadable, bool $key_empty, int $code ): string {
		if ( $key_unreadable ) {
			return 'key_unreadable';
		}
		if ( $key_empty ) {
			return 'key_missing';
		}
		if ( 401 === $code || 403 === $code ) {
			return 'rejected';
		}
		return 0 === $code ? 'unreachable' : 'unavailable';
	}

	/**
	 * Regel der Box (set_offer_rule) auf geladene Produkte anwenden.
	 *
	 * @param array $result Ergebnis von products().
	 */
	private function with_rule( array $result ): array {
		if ( null !== $this->offer_rule && ! empty( $result['products'] ) ) {
			foreach ( $result['products'] as $id => $product ) {
				$result['products'][ $id ] = is_array( $product ) ? GeoRules::apply( $product, $this->offer_rule ) : $product;
			}
		}
		return $result;
	}

	/**
	 * Änderungs-Feed des Katalogs (GET /v1/catalog/changes) für den Abgleich der Produktseiten. Ungecacht – jeder
	 * Aufruf setzt den Abgleich fort – und mit längerer Wartezeit als im Frontend, weil er im Hintergrund läuft.
	 *
	 * @return array{ok: bool, data: ?array, error: ?string}
	 */
	public function catalog_changes( string $since, string $cursor, int $limit ): array {
		if ( $this->is_demo() ) {
			return array(
				'ok'    => true,
				'data'  => $this->demo()->catalog_changes( $since, $cursor, $limit ),
				'error' => null,
			);
		}
		$result = ( new Client( Settings::api_key( $this->settings ), 20 ) )->catalog_changes( $since, $cursor, $limit );
		return array(
			'ok'    => $result['ok'] && is_array( $result['data']['items'] ?? null ),
			'data'  => $result['data'],
			'error' => $result['ok'] ? ( is_array( $result['data']['items'] ?? null ) ? null : __( 'Unexpected response from the API.', 'affilinode' ) ) : $result['error'],
		);
	}

	/**
	 * Vergleichsdaten laden (mit replace=true ersetzt die API selbst).
	 *
	 * @param string[] $ids Produkt-Kennungen (Reihenfolge = Spalten).
	 * @return array|null publicCompareResponse oder null bei Fehler.
	 */
	public function compare( array $ids, string $locale, string $country, bool $replace ): ?array {
		$ids = array_values( array_unique( array_filter( array_map( 'strval', $ids ) ) ) );
		if ( ! $ids ) {
			return null;
		}
		if ( $this->is_demo() ) {
			return $this->demo()->compare( $ids, $locale, $country, $replace );
		}
		$entry = $this->cached( 'compare', $ids, $locale, $country, array( 'replace' => $replace ) );
		return is_array( $entry['d'] ?? null ) ? $entry['d'] : null;
	}

	/**
	 * Gespeicherte Vergleichstabelle laden ([affilinode_compare table="…"], GET /v1/compare-tables/:id). Wie Listen
	 * zwischengespeichert; der Webhook compare_table.updated bzw. product.updated markiert den Eintrag als abgelaufen.
	 * Im Demo-Modus gibt es nur die Beispieltabelle (DemoSource::COMPARE_TABLE_ID).
	 *
	 * @return array{data: ?array, missing: bool, error: bool}
	 */
	public function compare_table( string $id, string $locale, string $country, bool $replace ): array {
		if ( '' === $id || $this->is_demo() ) {
			return self::found( '' === $id ? null : $this->demo()->compare_table( $id, $locale, $country, $replace ) );
		}
		return self::found_entry( $this->cached( 'compare_table', array( $id ), $locale, $country, array( 'replace' => $replace ) ) );
	}

	/**
	 * Produktliste laden.
	 *
	 * @return array{data: ?array, missing: bool, error: bool}
	 */
	public function list( string $id, string $locale, string $country, int $limit, bool $replace ): array {
		if ( '' === $id || $this->is_demo() ) {
			return self::found( '' === $id ? null : $this->demo()->list( $id, $locale, $country, $limit ) );
		}
		$extra = array(
			'limit'   => $limit,
			'replace' => $replace,
		);
		return self::found_entry( $this->cached( 'list', array( $id ), $locale, $country, $extra ) );
	}

	/**
	 * Dynamische Amazon-Liste ([affilinode_amazon_list], AAWP [amazon bestseller|new]). Zwischengespeichert wie Listen;
	 * solange affilinode sie noch aufbaut, nur kurz (PENDING_TTL). Lehnt die API ab (kein Amazon-Shop, zu viele
	 * Listen, ungültiges Stichwort), wird das wie „nicht gefunden“ kurz gemerkt und die Meldung zurückgegeben.
	 *
	 * @return array{data: ?array, error: bool, message: string}
	 */
	public function amazon_list( string $keyword, string $sort, int $limit, string $node, string $locale, string $country, bool $replace ): array {
		if ( $this->is_demo() ) {
			return array(
				'data'    => null,
				'error'   => false,
				'message' => __( 'Dynamic Amazon lists need a connection to affilinode (not available in demo mode).', 'affilinode' ),
			);
		}
		$entry = $this->revalidated(
			$this->key( 'al', implode( '|', array( strtolower( $keyword ), $sort, $limit, $node, (int) $replace ) ), $locale, $country ),
			fn() => $this->client()->amazon_list( $keyword, $sort, $limit, $node, $locale, $country, $replace ),
			self::arrays( 'items' ),
			array(
				'missing' => array( 400, 404, 409, 429 ),
				'message' => true,
				'index'   => array( self::class, 'list_index' ),
			)
		);
		return array(
			'data'    => null === $entry || $entry['m'] ? null : $entry['d'],
			'error'   => null === $entry,
			'message' => (string) ( $entry['e'] ?? '' ),
		);
	}

	/**
	 * Passend zum Inhalt ([affilinode_context]): Produkte zu einem an affilinode übermittelten Beitrag. Gecacht wie
	 * die Deal-Box (Stale-while-revalidate über cache_ttl); ein unbekannter Beitrag liefert einfach keine Produkte.
	 *
	 * @return array{data: ?array, error: bool}
	 */
	public function content_context( string $url, int $limit, string $locale, string $country ): array {
		if ( $this->is_demo() || '' === $url ) {
			return array(
				'data'  => array(
					'found'    => false,
					'products' => array(),
					'reasons'  => array(),
				),
				'error' => false,
			);
		}
		$entry = $this->revalidated(
			$this->key( 'x', $url . '|' . $limit, $locale, $country ),
			fn() => $this->client()->content_context( $url, $limit, $locale, $country ),
			self::arrays( 'products' ),
			// 402 (nicht im Tarif) und 403 sind keine Störung der API
			array( 'quiet' => array( 402, 403 ) )
		);
		return array(
			'data'  => null === $entry ? null : $entry['d'],
			'error' => null === $entry,
		);
	}

	/**
	 * Deals ([affilinode_deals]): Produkte mit gesunkenem Bestpreis, nach Produktart gefiltert. Zwischengespeichert wie
	 * Listen (Cache-Dauer der Einstellungen); läuft er ab, wird beim nächsten Aufruf neu geladen.
	 *
	 * @param string[] $types  Produktarten.
	 * @param string   $budget Art im Abfrage-Budget (query_budget_ok()), wenn die Parameter aus der Adresse kommen
	 *                         (Deals-Feed: 'df'); '' = ohne Budget (Deal-Box, Parameter aus dem Shortcode).
	 * @param string   $filter Merkmalsfilter (Shortcodes::deal_filter()); '' = keiner.
	 * @param int      $best       Nur Deals mit dem niedrigsten Preis der letzten N Tage (7–365); 0 = aus.
	 * @param int      $min_offers Mindestzahl Shops mit aktuellem Preis (1–10); 0 = aus.
	 * @return array{data: ?array, error: bool}
	 */
	public function deals( array $types, int $min_drop, int $limit, string $locale, string $country, string $budget = '', string $filter = '', int $best = 0, int $min_offers = 0 ): array {
		if ( $this->is_demo() ) {
			return array(
				'data'  => array(
					'items' => array(),
					'total' => 0,
				),
				'error' => false,
			);
		}
		sort( $types );
		$entry = $this->revalidated(
			$this->key( 'd', implode( ',', $types ) . '|' . $min_drop . '|' . $limit . ( '' !== $filter ? '|' . $filter : '' ) . ( $best > 0 ? '|b' . $best : '' ) . ( $min_offers > 0 ? '|o' . $min_offers : '' ), $locale, $country ),
			fn() => $this->client()->deals( $types, $min_drop, $limit, $locale, $country, $filter, $best, $min_offers ),
			self::arrays( 'items' ),
			array(
				'quiet'  => array( 403 ),
				'budget' => $budget,
			)
		);
		return array(
			'data'  => null === $entry ? null : $entry['d'],
			'error' => null === $entry,
		);
	}

	/**
	 * Produktarten mit Anzahl (GET /v1/categories) – für die Kategorie-Auswahl der Deal-Box im Editor. Mit $links
	 * samt Querverweisen des Anzeige-Baums (Kategorie-Hubs und Breadcrumbs, #116), eigener Cache-Eintrag.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function categories( string $locale, bool $links = false ): array {
		if ( $this->is_demo() ) {
			return array();
		}
		$entry = $this->revalidated(
			$this->key( 'ca', $links ? 'links' : 'all', $locale, '' ),
			fn() => $this->client()->categories( $locale, $links ),
			self::arrays( 'categories' ),
			array( 'data' => static fn( array $data ) => $data['categories'] )
		);
		return null === $entry ? array() : (array) ( $entry['d'] ?? array() );
	}

	/**
	 * Kategorie-Sichten („Zigbee-Steckdosen“): Liste aller Sichten, kurz zwischengespeichert. Sie ändern
	 * sich selten und werden im Editor wie beim Rendern gebraucht.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function views(): array {
		if ( $this->is_demo() ) {
			return (array) $this->demo()->views()['views'];
		}
		$entry = $this->revalidated(
			$this->key( 'vi', 'all', '', '' ),
			fn() => $this->client()->views(),
			self::arrays( 'views' ),
			array( 'data' => static fn( array $data ) => $data['views'] )
		);
		return null === $entry ? array() : (array) ( $entry['d'] ?? array() );
	}

	/**
	 * Auswertung dieser Site (GET /v1/reporting/summary). Keine Produktdaten, deshalb kein
	 * Produkt-Cache – die Seite hält die Antworten selbst kurz vor (siehe StatsPage).
	 *
	 * @param array<string, string> $query from, to, groupBy, articleKey, limit.
	 * @return array{ok: bool, code: int, data: ?array}
	 */
	public function reporting( array $query ): array {
		if ( $this->is_demo() ) {
			// Ohne API keine echten Zahlen – lieber leer als erfunden.
			return array(
				'ok'   => true,
				'code' => 200,
				'data' => array(
					'rows'      => array(),
					'totals'    => array(),
					'unmatched' => array( 'rows' => 0 ),
				),
			);
		}
		$response = $this->client()->reporting( $query );
		return array(
			'ok'   => (bool) $response['ok'],
			'code' => (int) $response['code'],
			'data' => is_array( $response['data'] ?? null ) ? $response['data'] : null,
		);
	}

	/**
	 * Umsatz dieser Site aus den Netzwerken (GET /v1/reporting/revenue, #131) – Grundlage der Spalte
	 * „Provision (30 Tage)“ und der Box im Editor. Kein Produkt-Cache, StatsPage hält die Antworten kurz vor.
	 *
	 * @param array<string, string> $query from, to, groupBy, articleKey, limit.
	 * @return array{ok: bool, code: int, data: ?array}
	 */
	public function revenue( array $query ): array {
		if ( $this->is_demo() ) {
			return array(
				'ok'   => true,
				'code' => 200,
				'data' => array(
					'rows'      => array(),
					'totals'    => array(),
					'pageviews' => null,
				),
			);
		}
		$response = $this->client()->revenue( $query );
		return array(
			'ok'   => (bool) $response['ok'],
			'code' => (int) $response['code'],
			'data' => is_array( $response['data'] ?? null ) ? $response['data'] : null,
		);
	}

	/** Beschriftung einer Sicht, sonst null. */
	public function view_label( string $key ): ?string {
		foreach ( $this->views() as $view ) {
			if ( (string) ( $view['key'] ?? '' ) === $key ) {
				$label = (string) ( $view['label'] ?? '' );
				return '' === $label ? null : $label;
			}
		}
		return null;
	}

	/**
	 * Produkte einer Kategorie-Sicht („Zigbee-Steckdosen“): Die Sicht liefert die Reihenfolge der IDs,
	 * die vollen Produkte holt anschließend products(). Eigener Cache-Eintrag je Sicht, Limit, Sprache
	 * und Land.
	 *
	 * @return array{ids: string[], title: ?string, error: bool}
	 */
	public function view_products( string $key, string $locale, string $country, int $limit ): array {
		$empty = array(
			'ids'   => array(),
			'title' => null,
			'error' => false,
		);
		if ( '' === $key ) {
			return $empty;
		}
		if ( $this->is_demo() ) {
			return $this->demo()->view_products( $key, $limit ) + $empty;
		}
		$entry = $this->revalidated(
			$this->key( 'v', $key . '|' . $limit, $locale, $country ),
			fn() => $this->client()->view_products( $key, $locale, $country, $limit ),
			self::arrays( 'items' ),
			array(
				'data'    => static fn( array $data ) => array( 'ids' => array_values( array_filter( array_map( static fn( $item ) => (string) ( $item['id'] ?? '' ), $data['items'] ), 'strlen' ) ) ),
				'missing' => array( 404 ),
				'backoff' => 'always',
			),
			$fallback
		);
		if ( null === $entry ) {
			return array( 'error' => true ) + $empty;
		}
		// Ohne frische Daten (Backoff, Fehler) wie bisher ohne Titel
		return $this->view_entry( $entry, $fallback ? '' : $key );
	}

	/**
	 * @param array $entry Cache-Eintrag.
	 * @return array{ids: string[], title: ?string, error: bool}
	 */
	private function view_entry( array $entry, string $key = '' ): array {
		return array(
			'ids'   => $entry['m'] ? array() : (array) ( $entry['d']['ids'] ?? array() ),
			'title' => '' === $key ? null : $this->view_label( $key ),
			'error' => false,
		);
	}

	/**
	 * Preisverlauf eines Produkts (je Kennung, Zeitraum, Locale und Land ein Cache-Eintrag).
	 *
	 * @return array{data: ?array, missing: bool, error: bool} data = publicPriceHistoryResponse
	 */
	public function price_history( string $id, string $locale, string $country, int $days ): array {
		if ( '' === $id || $this->is_demo() ) {
			return self::found( '' === $id ? null : $this->demo()->price_history( $id, $locale, $country, $days ) );
		}
		return self::found_entry( $this->cached( 'history', array( $id ), $locale, $country, array( 'days' => $days ) ) );
	}

	/**
	 * Zubehör eines Produkts: Gruppen mit Produkt-IDs (je Kennung, Locale und Land ein Cache-Eintrag). Wie bei den
	 * Ersatzteilen lädt der Aufrufer die Produkte selbst über products().
	 *
	 * @return array{data: ?array, missing: bool, error: bool} data = { productId, groups: [{label, productIds, items}], accessoryForProductIds }
	 */
	public function accessories( string $id, string $locale, string $country ): array {
		if ( '' === $id || $this->is_demo() ) {
			return self::found( '' === $id ? null : $this->demo()->accessories( $id, $locale, $country ) );
		}
		return self::found_entry( $this->cached( 'accessories', array( $id ), $locale, $country ) );
	}

	/**
	 * Ersatzteile eines Geräts: Gruppen mit Produkt-IDs (je Kennung, Locale und Land ein Cache-Eintrag).
	 * Die Teile selbst lädt der Aufrufer über products() – so teilen sie sich den Produkt-Cache.
	 *
	 * @return array{data: ?array, missing: bool, error: bool} data = { productId, groups: [{label, productIds}] }
	 */
	public function spare_parts( string $id, string $locale, string $country ): array {
		if ( '' === $id || $this->is_demo() ) {
			return self::found( '' === $id ? null : $this->demo()->spare_parts( $id, $locale, $country ) );
		}
		return self::found_entry( $this->cached( 'spare', array( $id ), $locale, $country ) );
	}

	/**
	 * Alternativen zu einem Produkt ([affilinode_alternatives], #108): Treffer mit Art, Etikett und Begründung, je
	 * Kennung, Anfrage, Locale und Land ein Cache-Eintrag (wie die Ersatzteile mit Aktualisierung im Hintergrund).
	 * Die Produkte selbst lädt der Aufrufer über products() – so teilen sie sich den Produkt-Cache.
	 *
	 * @param array<string, string> $query Alternatives::query() (kinds, limit, scope).
	 * @return array{data: ?array, missing: bool, error: bool} data = productAlternativesResponse
	 */
	public function alternatives( string $id, array $query, string $locale, string $country ): array {
		if ( '' === $id || $this->is_demo() ) {
			return self::found( '' === $id ? null : $this->demo()->alternatives( $id, $query, $locale, $country ) );
		}
		ksort( $query );
		return self::found_entry( $this->cached( 'alternatives', array( $id ), $locale, $country, array( 'query' => $query ) ) );
	}

	/**
	 * „Dazu passt auch“ ([affilinode_complements], Issue #231): bestätigte „Passt dazu“-Geräte eines Produkts, je Kennung,
	 * Anfrage, Locale und Land ein Cache-Eintrag. Die Produkte selbst lädt der Aufrufer über products().
	 *
	 * @param array<string, string> $query Complements::query() (limit, scope).
	 * @return array{data: ?array, missing: bool, error: bool} data = productComplementsResponse
	 */
	public function complements( string $id, array $query, string $locale, string $country ): array {
		if ( '' === $id || $this->is_demo() ) {
			return self::found( '' === $id ? null : $this->demo()->complements( $id, $query, $locale, $country ) );
		}
		ksort( $query );
		return self::found_entry( $this->cached( 'complements', array( $id ), $locale, $country, array( 'query' => $query ) ) );
	}

	/**
	 * Software-Steckbrief ([affilinode_software]): Zeilen, Neuerungen und Links des Herstellers samt Texten der Box, je
	 * Kennung und Sprache ein Cache-Eintrag (Aktualisierung im Hintergrund, gleiche Fristen wie die übrigen Boxen).
	 * „Nicht gefunden“ heißt: keine Angaben hinterlegt.
	 *
	 * @return array{data: ?array, missing: bool, error: bool} data = productSoftwareResponse
	 */
	public function software( string $id, string $locale ): array {
		if ( '' === $id || $this->is_demo() ) {
			return self::found( '' === $id ? null : $this->demo()->software( $id, $locale ) );
		}
		return self::found_entry( $this->cached( 'software', array( $id ), $locale, '' ) );
	}

	/**
	 * „Bis wann gibt es Updates?“ ([affilinode_support]): Zusagen des Herstellers mit Stufe, je Kennung und Sprache ein
	 * Cache-Eintrag.
	 *
	 * @return array{data: ?array, missing: bool, error: bool} data = productSupportResponse
	 */
	public function support( string $id, string $locale ): array {
		if ( '' === $id || $this->is_demo() ) {
			return self::found( '' === $id ? null : $this->demo()->support( $id, $locale ) );
		}
		return self::found_entry( $this->cached( 'support', array( $id ), $locale, '' ) );
	}

	/**
	 * Siegel und Zertifikate ([affilinode_seals]): je Kennung und Sprache ein Cache-Eintrag.
	 *
	 * @return array{data: ?array, missing: bool, error: bool} data = productSealsResponse
	 */
	public function seals( string $id, string $locale ): array {
		if ( '' === $id || $this->is_demo() ) {
			return self::found( '' === $id ? null : $this->demo()->seals( $id, $locale ) );
		}
		return self::found_entry( $this->cached( 'seals', array( $id ), $locale, '' ) );
	}

	/**
	 * „Jetzt kaufen oder warten?“ ([affilinode_buytime]): Einordnung des Preises aus dem eigenen Preisverlauf im Land,
	 * je Kennung, Sprache und Land ein Cache-Eintrag. Ein Produkt ohne Preisverlauf und Verbrauch liefert trotzdem
	 * Antwortdaten (history und running leer) – die Darstellung entscheidet, ob es etwas zu zeigen gibt.
	 *
	 * @return array{data: ?array, missing: bool, error: bool} data = productBuytimeResponse
	 */
	public function buytime( string $id, string $locale, string $country ): array {
		if ( '' === $id || $this->is_demo() ) {
			return self::found( '' === $id ? null : $this->demo()->buytime( $id, $locale, $country ) );
		}
		return self::found_entry( $this->cached( 'buytime', array( $id ), $locale, $country ) );
	}

	/**
	 * Packliste ([affilinode_packing]): Einträge nach Gruppen für Klima und Jahreszeit, je Kürzel, Auswahl, Sprache und
	 * Land ein Cache-Eintrag. Die Produkte selbst lädt der Aufrufer über products().
	 *
	 * @param array<string, string> $query Travel::packing_query() (climate, season).
	 * @return array{data: ?array, missing: bool, error: bool} data = publicPackingListResponse
	 */
	public function packing( string $code, array $query, string $locale, string $country ): array {
		if ( '' === $code || $this->is_demo() ) {
			return self::found( '' === $code ? null : $this->demo()->packing( $code, $query, $locale, $country ) );
		}
		ksort( $query );
		return self::found_entry( $this->cached( 'packing', array( $code ), $locale, $country, array( 'query' => $query ) ) );
	}

	/**
	 * Reiseplan ([affilinode_trip_plan]): Zeiträume und Bausteine mit Link-Vorlagen der Partner, je Kürzel und Sprache
	 * ein Cache-Eintrag.
	 *
	 * @return array{data: ?array, missing: bool, error: bool} data = publicTripPlanResponse
	 */
	public function trip_plan( string $code, string $locale ): array {
		if ( '' === $code || $this->is_demo() ) {
			return self::found( '' === $code ? null : $this->demo()->trip_plan( $code, $locale ) );
		}
		return self::found_entry( $this->cached( 'trip_plan', array( $code ), $locale, '' ) );
	}

	/**
	 * „Auf einen Blick“ ([affilinode_glance], #110): Kernwerte mit Einordnung in die Produktart, je Kennung, Anfrage,
	 * Locale und Land ein Cache-Eintrag (wie die Alternativen mit Aktualisierung im Hintergrund).
	 *
	 * @param array<string, string> $query Glance::query() (count, fields).
	 * @return array{data: ?array, missing: bool, error: bool} data = productGlanceResponse
	 */
	public function glance( string $id, array $query, string $locale, string $country ): array {
		if ( '' === $id || $this->is_demo() ) {
			return self::found( '' === $id ? null : $this->demo()->glance( $id, $query, $locale, $country ) );
		}
		ksort( $query );
		return self::found_entry( $this->cached( 'glance', array( $id ), $locale, $country, array( 'query' => $query ) ) );
	}

	/**
	 * „A vs B“ ([affilinode_versus], Vergleichsseiten, #132): Produkte samt Angeboten, Zeilen und Gegenüberstellung in
	 * EINEM Aufruf, je Kennungen, Anfrage, Locale und Land ein Cache-Eintrag (Aktualisierung im Hintergrund wie der
	 * Vergleich; Webhooks zu einem der Produkte markieren ihn als abgelaufen).
	 *
	 * @param string[]              $ids   Kennungen (2–3, Reihenfolge = Spalten).
	 * @param array<string, string> $query Versus::query() (faq, amazonPrices).
	 * @return array{data: ?array, missing: bool, error: bool} data = publicVersusResponse
	 */
	public function versus( array $ids, array $query, string $locale, string $country ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'strval', $ids ) ) ) );
		if ( count( $ids ) < 2 || $this->is_demo() ) {
			return self::found( count( $ids ) < 2 ? null : $this->demo()->versus( $ids, $query, $locale, $country ) );
		}
		ksort( $query );
		return self::found_entry( $this->cached( 'versus', $ids, $locale, $country, array( 'query' => $query ) ) );
	}

	/**
	 * Paarungsvorschläge für „A vs B“ (#132, Einstellung „Vergleichspaare“ und Generator): je Anfrage im Cache wie die
	 * übrigen Einträge, aber ohne Hintergrund-Aktualisierung (nur für Redakteure, beim nächsten Aufruf neu).
	 *
	 * @param array<string, string> $query product, type, limit, scope.
	 * @return array<int, array> versusSuggestion-Einträge; leer bei Fehler.
	 */
	public function versus_suggestions( array $query, string $locale, string $country ): array {
		if ( $this->is_demo() ) {
			return $this->demo()->versus_suggestions( $query, $locale );
		}
		ksort( $query );
		$entry = $this->revalidated(
			$this->key( 'vsug', (string) wp_json_encode( $query ), $locale, $country ),
			fn() => $this->client()->versus_suggestions( $query, $locale, $country ),
			self::arrays( 'suggestions' ),
			array(
				'data'    => static fn( array $data ) => $data['suggestions'],
				'backoff' => 'never',
			)
		);
		return (array) ( $entry['d'] ?? array() );
	}

	/**
	 * Gerät mit Vertragsangeboten (Gerät + Mobilfunktarif), je Kennung, Anzahl, Sortierung, Locale und Land
	 * ein Cache-Eintrag. Die Antwort enthält das Gerät selbst (wie /v1/products) – kein zweiter Aufruf nötig.
	 *
	 * @param string $sort effective|monthly|upfront
	 * @return array{data: ?array, missing: bool, error: bool} data = { product, tariffs: [...] }
	 */
	public function tariffs( string $id, string $locale, string $country, int $limit, string $sort, string $provider = '', string $network = '' ): array {
		if ( '' === $id || $this->is_demo() ) {
			return self::found( '' === $id ? null : $this->demo()->tariffs( $id, $locale, $country, $limit, $sort, $provider, $network ) );
		}
		// Filter nur mitgeben, wenn gesetzt (Cache-Schlüssel und geplante Erneuerungen bleiben für Boxen ohne Filter gleich)
		$extra = array(
			'limit' => $limit,
			'sort'  => $sort,
		) + ( '' !== $provider ? array( 'provider' => $provider ) : array() ) + ( '' !== $network ? array( 'network' => $network ) : array() );
		return self::found_entry( $this->cached( 'tariffs', array( $id ), $locale, $country, $extra ) );
	}

	/**
	 * Produktsuche für den Generator (kurz gecacht, kein SWR).
	 *
	 * @return array|null publicSearchResponse
	 */
	public function search( string $q, string $type, int $limit, string $locale, string $country, bool $editor = false ): ?array {
		if ( $this->is_demo() ) {
			return $this->demo()->search( $q, $type, $limit, $locale, $country );
		}
		return $this->short_cached(
			'affilinode_s_' . md5( $q . '|' . $type . '|' . $limit . '|' . $locale . '|' . $country . '|' . $this->generation() ),
			fn() => ( $editor ? $this->editor_client() : $this->client() )->search( $q, $type, $limit, $locale, $country ),
			$editor
		);
	}

	/** Grund des letzten Fehlschlags von short_cached() (für verständliche Meldungen im Editor). */
	public function last_error(): string {
		return $this->last_error;
	}

	/**
	 * Fragen eines Produktberaters ([affilinode_advisor], GET /v1/advisors/:id): kurz gecacht (ADVISOR_TTL) – ohne
	 * Webhook, Änderungen im Dashboard erscheinen nach wenigen Minuten. Im Demo-Modus gibt es nur den
	 * Beispielberater (DemoSource::ADVISOR_ID).
	 *
	 * @return array{data: ?array, missing: bool, error: bool} data = publicAdvisorResponse
	 */
	public function advisor( string $id, string $country ): array {
		if ( $this->is_demo() ) {
			$data = $this->demo()->advisor( $id );
			return array(
				'data'    => $data,
				'missing' => null === $data,
				'error'   => false,
			);
		}
		$result = $this->transient(
			'affilinode_adv_' . md5( $id . '|' . $country . '|' . $this->generation() ),
			self::ADVISOR_TTL,
			fn() => $this->client()->advisor( $id, $country ),
			self::arrays( 'questions' ),
			true,
			$code
		);
		return array(
			'data'    => $result['data'],
			'missing' => 404 === $code,
			// 400/403 ohne Backoff, aber für den Berater ein Fehler
			'error'   => $result['error'] || ( null === $result['data'] && 404 !== $code ),
		);
	}

	/**
	 * Ergebnis eines Produktberaters (GET /v1/advisors/:id/result): eine Minute gecacht je Antworten, Sprache und
	 * Land. Echte Durchläufe (`$count`) gehen immer an die API, damit die Statistik sie zählt; ihr Ergebnis landet
	 * trotzdem im Cache.
	 *
	 * @param array<string, string> $query Advisor::query() ohne count.
	 * @return array{data: ?array, error: bool, message: string} data = advisorResultResponse
	 */
	public function advisor_result( string $id, array $query, string $locale, string $country, bool $count ): array {
		if ( $this->is_demo() ) {
			return array(
				'data'    => $this->demo()->advisor_result( $id, $query ),
				'error'   => false,
				'message' => '',
			);
		}
		unset( $query['count'] );
		ksort( $query );
		return $this->transient(
			'affilinode_advr_' . md5( $id . '|' . (string) wp_json_encode( $query ) . '|' . $locale . '|' . $country . '|' . $this->generation() ),
			self::ADVISOR_RESULT_TTL,
			fn() => $this->client()->advisor_result( $id, $count ? $query + array( 'count' => 'true' ) : $query, $locale, $country ),
			self::arrays( 'items' ),
			! $count,
			budget: 'advr'
		);
	}

	/**
	 * Facettierte Produktsuche ([affilinode_search], GET /v1/products/search): kurz gecacht (Transient,
	 * PRODUCT_SEARCH_TTL) je Anfrage, Sprache, Land und Generation – Preise und Facetten ändern sich laufend,
	 * Besucher tippen aber oft dasselbe. Fehler der Anfrage (400/404: falsche Facette, unbekannte Produktart)
	 * lösen keinen Backoff aus und kommen als Meldung für Redakteure zurück.
	 *
	 * @param array<string, string> $query Search::query().
	 * @return array{data: ?array, error: bool, message: string} data = productSearchResponse
	 */
	public function product_search( array $query, string $locale, string $country ): array {
		if ( $this->is_demo() ) {
			return array(
				'data'    => $this->demo_product_search( $query, $locale, $country ),
				'error'   => false,
				'message' => '',
			);
		}
		ksort( $query );
		return $this->transient(
			'affilinode_ps_' . md5( (string) wp_json_encode( $query ) . '|' . $locale . '|' . $country . '|' . $this->generation() ),
			self::PRODUCT_SEARCH_TTL,
			fn() => $this->client()->product_search( $query, $locale, $country ),
			self::arrays( 'items' ),
			budget: 'ps'
		);
	}

	/**
	 * Demo-Modus: Volltextsuche der Demo-Daten als Trefferliste ohne Facetten.
	 *
	 * @param array<string, string> $query Search::query().
	 */
	private function demo_product_search( array $query, string $locale, string $country ): array {
		$per_page = max( 1, (int) ( $query['perPage'] ?? 12 ) );
		$page     = max( 1, (int) ( $query['page'] ?? 1 ) );
		$hits     = (array) ( $this->demo()->search( (string) ( $query['q'] ?? '' ), (string) ( $query['type'] ?? '' ), 100, $locale, $country )['hits'] ?? array() );
		$items    = array();
		foreach ( $hits as $hit ) {
			$items[] = array( 'id' => (string) ( $hit['id'] ?? '' ) );
		}
		return array(
			'items'       => array_slice( $items, ( $page - 1 ) * $per_page, $per_page ),
			'total'       => count( $items ),
			'page'        => $page,
			'perPage'     => $per_page,
			'pages'       => (int) ceil( count( $items ) / $per_page ),
			'sort'        => (string) ( $query['sort'] ?? 'popular' ),
			'productType' => null,
			'facets'      => array(),
		);
	}

	/**
	 * Wählbare Systeme des Kompatibilitäts-Checks ([affilinode_compat], GET /v1/compatibility/systems) – eine Stunde
	 * im Transient je Produktart, Art von System, Sprache und Generation; sie ändern sich nur mit neuen Daten.
	 *
	 * @param array<string, string> $query CompatCheck::systems_query().
	 * @return array{data: ?array, error: bool, message: string} data = compatibilitySystemsResponse
	 */
	public function compat_systems( array $query, string $locale ): array {
		if ( $this->is_demo() ) {
			return array(
				'data'    => array( 'systems' => array( $this->demo_compat_system() + array( 'count' => count( (array) ( $this->demo()->search( '', '', 100, $locale, 'DE' )['hits'] ?? array() ) ) ) ) ),
				'error'   => false,
				'message' => '',
			);
		}
		ksort( $query );
		return $this->transient( 'affilinode_cs_' . md5( (string) wp_json_encode( $query ) . '|' . $locale . '|' . $this->generation() ), self::COMPAT_SYSTEMS_TTL, fn() => $this->client()->compatibility_systems( $query, $locale ), self::has( 'systems' ) );
	}

	/**
	 * Kompatibilitäts-Check ([affilinode_compat], GET /v1/compatibility): Trefferliste oder Urteil für ein Produkt,
	 * kurz gecacht wie die Produktsuche (Preise in der Liste ändern sich).
	 *
	 * @param array<string, string> $query CompatCheck::query().
	 * @return array{data: ?array, error: bool, message: string} data = compatibilityResponse
	 */
	public function compatibility( array $query, string $locale, string $country ): array {
		if ( $this->is_demo() ) {
			return array(
				'data'    => $this->demo_compatibility( $query, $locale, $country ),
				'error'   => false,
				'message' => '',
			);
		}
		ksort( $query );
		return $this->transient( 'affilinode_cc_' . md5( (string) wp_json_encode( $query ) . '|' . $locale . '|' . $country . '|' . $this->generation() ), self::PRODUCT_SEARCH_TTL, fn() => $this->client()->compatibility( $query, $locale, $country ), self::has( 'mode' ), budget: 'cc' );
	}

	/**
	 * „Bester in der Kategorie“ ([affilinode_top], GET /v1/categories/:type/top): kurz gecacht (TOP_TTL) je Produktart,
	 * Wertung, Sprache, Land und Generation – so aktualisiert sich die Box von selbst, wenn sich Noten, Datenblätter
	 * oder Preise ändern. 400/404 (unbekanntes Feld, unbekannte Produktart) ohne Backoff, als Meldung für Redakteure.
	 *
	 * @param array<string, string> $query TopBox::query().
	 * @return array{data: ?array, error: bool, message: string} data = categoryTopResponse
	 */
	public function category_top( string $type, array $query, string $locale, string $country ): array {
		if ( $this->is_demo() ) {
			return array(
				'data'    => $this->demo_category_top( $type, $query, $locale, $country ),
				'error'   => false,
				'message' => '',
			);
		}
		ksort( $query );
		return $this->transient( 'affilinode_top_' . md5( $type . '|' . (string) wp_json_encode( $query ) . '|' . $locale . '|' . $country . '|' . $this->generation() ), self::TOP_TTL, fn() => $this->client()->category_top( $type, $query, $locale, $country ), self::has( 'items' ) );
	}

	/**
	 * Gutscheine ([affilinode_coupons] und unter Produktboxen, GET /v1/coupons, #115): je Anfrage, Sprache, Land und
	 * Generation kurz gecacht (COUPONS_TTL). 400/404 ohne Backoff, als Meldung für Redakteure.
	 *
	 * @param array<string, string> $query Coupons::query().
	 * @return array{data: ?array, error: bool, message: string} data = publicCouponsResponse
	 */
	public function coupons( array $query, string $locale, string $country ): array {
		if ( $this->is_demo() ) {
			return array(
				'data'    => $this->demo_coupons( $query, $locale, $country ),
				'error'   => false,
				'message' => '',
			);
		}
		ksort( $query );
		return $this->transient( 'affilinode_cp_' . md5( (string) wp_json_encode( $query ) . '|' . $locale . '|' . $country . '|' . $this->generation() ), self::COUPONS_TTL, fn() => $this->client()->coupons( $query, $locale, $country ), self::has( 'items' ) );
	}

	/**
	 * Werbebanner ([affilinode_banner], GET /v1/banners, #170): je Anfrage, Sprache, Land und Generation kurz gecacht
	 * (BANNERS_TTL). 400/402/403/404 ohne Backoff, als Meldung für Redakteure – 402 (Tarif ohne Banner) darf die übrigen
	 * Boxen der Seite nicht in den Backoff schicken.
	 *
	 * @param array<string, string> $query Banners::query().
	 * @return array{data: ?array, error: bool, message: string} data = publicBannersResponse
	 */
	public function banners( array $query, string $locale, string $country ): array {
		if ( $this->is_demo() ) {
			return array(
				'data'    => self::demo_banners( $query ),
				'error'   => false,
				'message' => '',
			);
		}
		ksort( $query );
		$code = 0;
		return $this->transient( 'affilinode_bn_' . md5( (string) wp_json_encode( $query ) . '|' . $locale . '|' . $country . '|' . $this->generation() ), self::BANNERS_TTL, fn() => $this->client()->banners( $query, $locale, $country ), self::has( 'items' ), true, $code, array( 400, 402, 403, 404 ) );
	}

	/**
	 * „Shop my Look“ ([affilinode_look], GET /v1/looks/:code, #172): je Code, Sprache, Land und Generation kurz gecacht
	 * (LOOKS_TTL). 400/402/403/404 ohne Backoff, als Meldung für Redakteure – ein unbekannter Code oder ein Tarif ohne
	 * Looks darf die übrigen Boxen der Seite nicht in den Backoff schicken.
	 *
	 * @return array{data: ?array, error: bool, message: string} data = publicLook
	 */
	public function look( string $code, string $locale, string $country ): array {
		if ( $this->is_demo() ) {
			return array(
				'data'    => self::DEMO_LOOK_CODE === $code ? self::demo_look() : null,
				'error'   => false,
				'message' => self::DEMO_LOOK_CODE === $code ? '' : __( 'Look not found', 'affilinode' ),
			);
		}
		$status = 0;
		return $this->transient( 'affilinode_lk_' . md5( $code . '|' . $locale . '|' . $country . '|' . $this->generation() ), self::LOOKS_TTL, fn() => $this->client()->look( $code, $locale, $country ), self::has( 'images' ), true, $status, array( 400, 402, 403, 404 ) );
	}

	/** Code des Demo-Looks (Demo-Modus, Vorschau) */
	public const DEMO_LOOK_CODE = 'demolook01';

	/**
	 * Demo-Modus: ein Look mit einem Bild (data:-SVG) und zwei Punkten – einem Produkt mit Preis und einem Kurzlink.
	 * Ohne externe Bilder; Ziele zeigen auf example.com.
	 */
	public static function demo_look(): array {
		$svg = 'data:image/svg+xml;base64,' . base64_encode( // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- data:-URI des Demo-Bilds.
			'<svg xmlns="http://www.w3.org/2000/svg" width="800" height="600" viewBox="0 0 800 600"><rect width="100%" height="100%" fill="#e7e5e4"/><rect x="120" y="140" width="260" height="360" rx="24" fill="#0f766e"/><rect x="470" y="300" width="220" height="140" rx="16" fill="#44403c"/><text x="400" y="80" fill="#44403c" font-family="sans-serif" font-size="36" text-anchor="middle">affilinode Demo-Look</text></svg>'
		);
		$checked = gmdate( 'Y-m-d\TH:i:s\Z' );
		return array(
			'code'        => self::DEMO_LOOK_CODE,
			'title'       => __( 'Sample look', 'affilinode' ),
			'description' => '',
			'url'         => 'https://example.com/look/' . self::DEMO_LOOK_CODE,
			'country'     => 'DE',
			'images'      => array(
				array(
					'id'       => 'i1',
					'url'      => $svg,
					'width'    => 800,
					'height'   => 600,
					'alt'      => __( 'Sample look', 'affilinode' ),
					'caption'  => null,
					'hotspots' => array(
						array(
							'id'        => 'h1',
							'number'    => 1,
							'x'         => 31,
							'y'         => 53,
							'label'     => 'Nordwind X5',
							'available' => true,
						),
						array(
							'id'        => 'h2',
							'number'    => 2,
							'x'         => 72,
							'y'         => 62,
							'label'     => __( 'My desk', 'affilinode' ),
							'available' => true,
						),
					),
				),
			),
			'items'       => array(
				array(
					'hotspotId'      => 'h1',
					'imageId'        => 'i1',
					'number'         => 1,
					'label'          => 'Nordwind X5',
					'title'          => 'Nordwind X5 Smartphone',
					'image'          => null,
					'price'          => '449,00 €',
					'oldPrice'       => null,
					'priceCheckedAt' => $checked,
					'shop'           => array(
						'name' => 'Elektro Falk',
						'type' => 'awin',
					),
					'target'         => 'offer',
					'url'            => 'https://example.com/look/' . self::DEMO_LOOK_CODE . '/k/h1?src=wordpress',
					'amazon'         => false,
				),
				array(
					'hotspotId'      => 'h2',
					'imageId'        => 'i1',
					'number'         => 2,
					'label'          => __( 'My desk', 'affilinode' ),
					'title'          => __( 'My desk', 'affilinode' ),
					'image'          => null,
					'price'          => null,
					'oldPrice'       => null,
					'priceCheckedAt' => null,
					'shop'           => null,
					'target'         => 'link',
					'url'            => 'https://example.com/look/' . self::DEMO_LOOK_CODE . '/k/h2?src=wordpress',
					'amazon'         => false,
				),
			),
			'amazon'      => false,
			'publisher'   => 'Demo',
		);
	}

	/** ID des Demo-Banners (UUID, damit Statistik und Prüfungen wie im Betrieb laufen). */
	public const DEMO_BANNER_ID = '0d5e6f70-0170-4170-8170-000000000170';

	/**
	 * Demo-Modus: ein Beispiel-Banner (Auslieferung cdn) mit zwei Formaten (728×90, 300×250) als data:-SVG – ohne
	 * externe Bilder. Mit fremden IDs bzw. anderem Netzwerk leer (für die Hinweise an Redakteure).
	 *
	 * @param array<string, string> $query Banners::query().
	 */
	public static function demo_banners( array $query ): array {
		$ids = '' !== (string) ( $query['id'] ?? '' ) ? explode( ',', (string) $query['id'] ) : array();
		if ( ( $ids && ! in_array( self::DEMO_BANNER_ID, $ids, true ) ) || ! in_array( (string) ( $query['network'] ?? 'awin' ), array( 'awin', '' ), true ) ) {
			return array(
				'items' => array(),
				'total' => 0,
			);
		}
		$svg      = static function ( int $w, int $h ): string {
			$size = min( 28, (int) round( $h / 3 ) );
			return 'data:image/svg+xml;base64,' . base64_encode( // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- data:-URI des Demo-Bilds.
				'<svg xmlns="http://www.w3.org/2000/svg" width="' . $w . '" height="' . $h . '" viewBox="0 0 ' . $w . ' ' . $h . '"><rect width="100%" height="100%" fill="#0f766e"/><text x="50%" y="50%" fill="#fff" font-family="sans-serif" font-size="' . $size . '" text-anchor="middle" dominant-baseline="middle">affilinode Demo ' . $w . '×' . $h . '</text></svg>'
			);
		};
		$variants = array();
		foreach ( array( array( 728, 90 ), array( 300, 250 ) ) as $i => [ $w, $h ] ) {
			$variants[] = array(
				'id'          => 'demo-banner-variant-' . $i,
				'width'       => $w,
				'height'      => $h,
				'kind'        => 'image',
				'url'         => $svg( $w, $h ),
				'originalUrl' => null,
				'code'        => null,
				'clickUrl'    => 'https://example.com/demo-banner?format=' . $w . 'x' . $h,
			);
		}
		return array(
			'items' => array(
				array(
					'id'        => self::DEMO_BANNER_ID,
					'name'      => __( 'Sample banner', 'affilinode' ),
					'network'   => 'awin',
					'shop'      => array(
						'id'   => 'demo-shop-banner',
						'type' => 'awin',
						'name' => 'Elektro Falk',
					),
					'program'   => 'Elektro Falk',
					'delivery'  => 'cdn',
					'language'  => null,
					'countries' => array(),
					'startsAt'  => null,
					'endsAt'    => null,
					'variants'  => $variants,
				),
			),
			'total' => 1,
		);
	}

	/**
	 * Demo-Modus: Beispiel-Gutscheine der Demo-Händler (Elektro Falk, Phonetastic) – mit product nur die Händler, die das
	 * Demo-Produkt führen; nie Amazon oder eBay.
	 *
	 * @param array<string, string> $query Coupons::query().
	 */
	private function demo_coupons( array $query, string $locale, string $country ): array {
		$shops = array();
		foreach ( $this->demo()->products( array( (string) ( $query['product'] ?? 'nw-x5' ) ), $locale, $country )['products'] as $product ) {
			foreach ( (array) ( $product['offers'] ?? array() ) as $offer ) {
				$shop = (array) ( $offer['shop'] ?? array() );
				if ( ! in_array( $shop['type'] ?? '', array( 'amazon', 'ebay' ), true ) && '' !== (string) ( $shop['id'] ?? '' ) ) {
					$shops[ (string) $shop['id'] ] = $shop;
				}
			}
		}
		$day   = DAY_IN_SECONDS;
		$items = array();
		foreach ( array_values( $shops ) as $i => $shop ) {
			$items[] = array(
				'id'              => 'demo-coupon-' . $i . '-code',
				'shop'            => $shop,
				'merchant'        => array(
					'id'   => null,
					'name' => (string) ( $shop['name'] ?? '' ),
				),
				'kind'            => 'code',
				'code'            => 0 === $i ? 'HERBST10' : 'DEMO5',
				'title'           => 0 === $i ? __( '10 % off all smartphones', 'affilinode' ) : __( '€5 off your first order', 'affilinode' ),
				'description'     => __( 'Sample voucher from the sample data.', 'affilinode' ),
				'terms'           => __( 'Once per customer, not combinable with other promotions.', 'affilinode' ),
				'discount'        => 0 === $i
					? array( 'value' => '10', 'type' => 'percent', 'currency' => null, 'formatted' => '10 %' )
					: array( 'value' => '5.00', 'type' => 'amount', 'currency' => 'EUR', 'formatted' => '5,00 €' ),
				'minOrderValue'   => 0 === $i ? null : array( 'amount' => '50.00', 'currency' => 'EUR', 'formatted' => '50,00 €' ),
				'startsAt'        => null,
				'endsAt'          => gmdate( 'Y-m-d\TH:i:s\Z', time() + ( 0 === $i ? 14 : 30 ) * $day ),
				'url'             => 'https://example.com/demo-gutschein?shop=' . rawurlencode( (string) ( $shop['id'] ?? '' ) ),
				'exclusive'       => 0 === $i,
				'revealOpensLink' => true,
				'source'          => 'awin',
			);
			$items[] = array(
				'id'              => 'demo-coupon-' . $i . '-shipping',
				'shop'            => $shop,
				'merchant'        => array(
					'id'   => null,
					'name' => (string) ( $shop['name'] ?? '' ),
				),
				'kind'            => 'free_shipping',
				'code'            => null,
				'title'           => __( 'Free shipping this week', 'affilinode' ),
				'description'     => null,
				'terms'           => null,
				'discount'        => null,
				'minOrderValue'   => null,
				'startsAt'        => null,
				'endsAt'          => gmdate( 'Y-m-d\TH:i:s\Z', time() + 7 * $day ),
				'url'             => 'https://example.com/demo-aktion?shop=' . rawurlencode( (string) ( $shop['id'] ?? '' ) ),
				'exclusive'       => false,
				'revealOpensLink' => true,
				'source'          => 'awin',
			);
		}
		if ( isset( $query['shop'] ) ) {
			$items = array_values( array_filter( $items, static fn( array $c ): bool => $c['shop']['id'] === $query['shop'] ) );
		}
		if ( isset( $query['merchant'] ) ) {
			$items = array_values( array_filter( $items, static fn( array $c ): bool => 0 === strcasecmp( (string) $c['merchant']['name'], (string) $query['merchant'] ) ) );
		}
		if ( isset( $query['kind'] ) ) {
			$kinds = explode( ',', (string) $query['kind'] );
			$items = array_values( array_filter( $items, static fn( array $c ): bool => in_array( $c['kind'], $kinds, true ) ) );
		}
		$total = count( $items );
		return array(
			'items' => array_slice( $items, 0, max( 1, (int) ( $query['limit'] ?? 6 ) ) ),
			'total' => $total,
		);
	}

	/**
	 * Demo-Modus: die ersten Demo-Produkte als Beispiel-Rangfolge.
	 *
	 * @param array<string, string> $query TopBox::query().
	 */
	private function demo_category_top( string $type, array $query, string $locale, string $country ): array {
		$limit = max( 1, (int) ( $query['limit'] ?? 3 ) );
		$items = array();
		foreach ( array_slice( (array) ( $this->demo()->search( '', '', 100, $locale, $country )['hits'] ?? array() ), 0, $limit ) as $hit ) {
			$rank    = count( $items ) + 1;
			$items[] = array(
				'rank'      => $rank,
				'productId' => (string) ( $hit['id'] ?? '' ),
				'value'     => 0,
				'valueText' => '',
				'reasons'   => array( __( 'Sample ranking from the sample data', 'affilinode' ) ),
				'badge'     => 1 === $rank ? __( 'Test winner', 'affilinode' ) : null,
			);
		}
		return array(
			'productType' => array(
				'key'         => $type,
				'label'       => $type,
				'labelPlural' => $type,
			),
			'by'          => 'rating',
			'field'       => null,
			'coreFields'  => array(),
			'title'       => '',
			'badge'       => __( 'Test winner', 'affilinode' ),
			'currency'    => null,
			'total'       => count( $items ),
			'items'       => $items,
		);
	}

	/**
	 * Preis-Leistungs-Diagramm ([affilinode_scatter], GET /v1/categories/:type/scatter): kurz gecacht (SCATTER_TTL) je
	 * Produktart, Feld, Sprache, Land und Generation – Preise ändern sich. 400/404 (kein Zahlenfeld, unbekannte
	 * Produktart) ohne Backoff, als Meldung für Redakteure.
	 *
	 * @param array<string, string> $query ScatterChart::query().
	 * @return array{data: ?array, error: bool, message: string} data = categoryScatterResponse
	 */
	public function category_scatter( string $type, array $query, string $locale, string $country ): array {
		if ( $this->is_demo() ) {
			return array(
				'data'    => $this->demo_category_scatter( $type, $query, $locale, $country ),
				'error'   => false,
				'message' => '',
			);
		}
		ksort( $query );
		return $this->transient( 'affilinode_scatter_' . md5( $type . '|' . (string) wp_json_encode( $query ) . '|' . $locale . '|' . $country . '|' . $this->generation() ), self::SCATTER_TTL, fn() => $this->client()->category_scatter( $type, $query, $locale, $country ), self::has( 'points' ) );
	}

	/**
	 * Demo-Modus: die Demo-Produkte mit ihrem Bestpreis und einem gleichbleibenden Beispielwert je Produkt.
	 *
	 * @param array<string, string> $query ScatterChart::query().
	 */
	private function demo_category_scatter( string $type, array $query, string $locale, string $country ): array {
		$points    = array();
		$highlight = (string) ( $query['highlight'] ?? '' );
		foreach ( (array) ( $this->demo()->search( '', '', 100, $locale, $country )['hits'] ?? array() ) as $hit ) {
			$price = is_array( $hit['bestPrice'] ?? null ) ? (float) ( $hit['bestPrice']['amount'] ?? 0 ) : (float) ( $hit['bestPrice'] ?? 0 );
			if ( $price <= 0 ) {
				continue;
			}
			$id       = (string) ( $hit['id'] ?? '' );
			$value    = 10 + crc32( $id ) % 90;
			$points[] = array(
				'productId' => $id,
				'title'     => (string) ( $hit['title'] ?? '' ),
				'price'     => $price,
				'priceText' => is_array( $hit['bestPrice'] ?? null ) ? (string) ( $hit['bestPrice']['formatted'] ?? '' ) : '',
				'value'     => $value,
				'valueText' => (string) $value,
				'image'     => null,
				'shop'      => null,
				'highlight' => '' !== $highlight && $highlight === $id,
			);
			if ( count( $points ) >= max( 1, (int) ( $query['limit'] ?? 60 ) ) ) {
				break;
			}
		}
		// Shop-Art des Bestpreises wie bei der API (Amazon-Richtlinie im Plugin)
		$shops = array();
		foreach ( (array) ( $this->demo()->products( array_column( $points, 'productId' ), $locale, $country )['products'] ?? array() ) as $product ) {
			foreach ( (array) ( $product['offers'] ?? array() ) as $offer ) {
				if ( ! empty( $offer['isBest'] ) ) {
					$shops[ (string) ( $product['id'] ?? '' ) ] = (string) ( $offer['shop']['type'] ?? '' );
				}
			}
		}
		foreach ( $points as $i => $point ) {
			$points[ $i ]['shop'] = $shops[ $point['productId'] ] ?? null;
		}
		usort( $points, static fn( $a, $b ) => $a['price'] <=> $b['price'] );
		$prices = array_column( $points, 'price' );
		$values = array_column( $points, 'value' );
		return array(
			'productType' => array(
				'key'         => $type,
				'label'       => $type,
				'labelPlural' => $type,
			),
			'x'           => array(
				'label'     => __( 'Price', 'affilinode' ),
				'currency'  => 'EUR',
				'direction' => 'lower',
				'min'       => $prices ? min( $prices ) : null,
				'max'       => $prices ? max( $prices ) : null,
			),
			'y'           => array(
				'key'        => (string) ( $query['field'] ?? '' ),
				'label'      => __( 'Sample value', 'affilinode' ),
				'unit'       => null,
				'unitSymbol' => null,
				'direction'  => 'higher',
				'min'        => $values ? min( $values ) : null,
				'max'        => $values ? max( $values ) : null,
			),
			'title'       => '',
			'points'      => $points,
			'total'       => count( $points ),
			'outliers'    => 0,
			'highlight'   => '' === $highlight ? null : array(
				'productId' => in_array( $highlight, array_column( $points, 'productId' ), true ) ? $highlight : null,
				'state'     => in_array( $highlight, array_column( $points, 'productId' ), true ) ? 'shown' : 'not_found',
			),
			'amazonPrice' => in_array( 'amazon', array_column( $points, 'shop' ), true ),
		);
	}

	/** Demo-Modus: ein Beispielsystem. */
	private function demo_compat_system(): array {
		return array(
			'key'       => 'hub:zigbee2mqtt',
			'kind'      => 'hub',
			'kindLabel' => __( 'Smart home hub', 'affilinode' ),
			'label'     => 'Zigbee2MQTT',
		);
	}

	/**
	 * Demo-Modus: alle Demo-Produkte passen zum Beispielsystem (Beleg „Beispieldaten“).
	 *
	 * @param array<string, string> $query CompatCheck::query().
	 */
	private function demo_compatibility( array $query, string $locale, string $country ): array {
		$evidence = array(
			array(
				'source'      => 'manual',
				'sourceLabel' => __( 'sample data', 'affilinode' ),
				'sourceUrl'   => null,
				'basis'       => 'spec',
				'field'       => null,
			),
		);
		if ( '' !== (string) ( $query['product'] ?? '' ) ) {
			return array(
				'mode'     => 'check',
				'system'   => $this->demo_compat_system(),
				'product'  => array( 'id' => (string) $query['product'] ),
				'verdict'  => 'yes',
				'reason'   => __( 'Sample: compatible according to the sample data.', 'affilinode' ),
				'evidence' => $evidence,
			);
		}
		$per_page = max( 1, (int) ( $query['perPage'] ?? 12 ) );
		$page     = max( 1, (int) ( $query['page'] ?? 1 ) );
		$items    = array();
		foreach ( (array) ( $this->demo()->search( '', (string) ( $query['type'] ?? '' ), 100, $locale, $country )['hits'] ?? array() ) as $hit ) {
			$items[] = array(
				'id'       => (string) ( $hit['id'] ?? '' ),
				'evidence' => $evidence,
			);
		}
		return array(
			'mode'        => 'list',
			'system'      => $this->demo_compat_system(),
			'items'       => array_slice( $items, ( $page - 1 ) * $per_page, $per_page ),
			'total'       => count( $items ),
			'page'        => $page,
			'perPage'     => $per_page,
			'pages'       => (int) ceil( count( $items ) / $per_page ),
			'sort'        => (string) ( $query['sort'] ?? 'popular' ),
			'productType' => null,
		);
	}

	/**
	 * Listenübersicht für den Generator.
	 *
	 * @return array|null publicListsIndexResponse
	 */
	public function lists_index( string $q ): ?array {
		if ( $this->is_demo() ) {
			return $this->demo()->lists_index( $q );
		}
		// Nur der Generator im Editor fragt die Listenübersicht ab
		return $this->short_cached( 'affilinode_li_' . md5( $q . '|' . $this->generation() ), fn() => $this->editor_client()->lists_index( $q ), true );
	}

	/**
	 * Hintergrund-Aktualisierung (WP-Cron).
	 *
	 * @param string   $type  products oder ein Typ aus types() (compare, compare_table, list, history, spare, alternatives,
	 *                        glance, versus, tariffs); unbekannte Typen gelten als products.
	 * @param string[] $ids   Kennungen bzw. [Listen-ID] bzw. [Tabellen-ID] bzw. [Produkt-Kennung].
	 * @param array    $extra replace, limit, days, sort, query.
	 */
	public function refresh( string $type, array $ids, string $locale, string $country, array $extra = array() ): void {
		if ( $this->is_demo() || ! $ids ) {
			return;
		}
		$ids = array_map( 'strval', $ids );
		$def = $this->types()[ $type ] ?? null;
		if ( null === $def ) {
			$this->fetch_products( $ids, $locale, $country );
			foreach ( $ids as $id ) {
				delete_transient( $this->lock_key( 'p', $id, $locale, $country ) );
			}
			return;
		}
		// Aus den Cron-Argumenten: vereinheitlicht wie beim Lesen (cached())
		$extra = self::normalized( $extra );
		$this->fetch( $type, $ids, $locale, $country, $extra );
		delete_transient( $this->lock_key( $def['prefix'], $def['unit']( $ids, $extra ), $locale, $country ) );
	}

	/**
	 * Antwort von /v1/products auf die angefragten Kennungen abbilden (über `resolved`).
	 *
	 * @param string[] $ids      Angefragte Kennungen.
	 * @param array    $response publicProductsResponse.
	 * @return array{products: array<string, array>, missing: string[]}
	 */
	public static function map_response( array $ids, array $response ): array {
		$by_id = array();
		foreach ( (array) ( $response['products'] ?? array() ) as $product ) {
			if ( is_array( $product ) && isset( $product['id'] ) ) {
				$by_id[ (string) $product['id'] ] = $product;
			}
		}
		$resolved = (array) ( $response['resolved'] ?? array() );
		$out      = array(
			'products' => array(),
			'missing'  => array(),
		);
		foreach ( $ids as $id ) {
			$central = (string) ( $resolved[ $id ] ?? $id );
			if ( isset( $by_id[ $central ] ) ) {
				$out['products'][ $id ] = $by_id[ $central ];
			} else {
				$out['missing'][] = $id;
			}
		}
		return $out;
	}

	/**
	 * @param string[] $ids Kennungen.
	 * @return array<string, array>|null Einträge je Kennung oder null bei API-Fehler.
	 */
	private function fetch_products( array $ids, string $locale, string $country ): ?array {
		$entries = array();
		$now     = time();
		$failed  = false;
		$outage  = false;

		foreach ( array_chunk( $ids, self::CHUNK ) as $chunk ) {
			$response = $this->client()->products( $chunk, $locale, $country );
			if ( ! $response['ok'] || ! is_array( $response['data']['products'] ?? null ) ) {
				$failed = true;
				if ( '' === $this->failure ) {
					$this->failure = self::failure_of( Settings::api_key_unreadable( $this->settings ), '' === Settings::api_key( $this->settings ), (int) $response['code'] );
				}
				// Zeitüberschreitung, Verbindungsfehler oder Serverfehler: die weiteren Teile würden ebenso lange
				// blockieren (je bis zum Zeitlimit) – Besucher warten sonst n × 3 s. Fehler der Anfrage (4xx) nur dieses Teil.
				if ( self::backoff_worthy( (int) $response['code'] ) ) {
					$outage = true;
					break;
				}
				continue;
			}
			$mapped = self::map_response( $chunk, $response['data'] );
			foreach ( $chunk as $id ) {
				$entry = array(
					't' => $now,
					'm' => ! isset( $mapped['products'][ $id ] ),
					'd' => $mapped['products'][ $id ] ?? null,
				);
				$key = $this->key( 'p', $id, $locale, $country );
				$this->write( $key, $entry );
				if ( is_array( $entry['d'] ) ) {
					$this->index( 'product', self::product_ids( $entry['d'] ), $key );
				}
				$entries[ $id ] = $entry;
			}
		}

		if ( $failed ) {
			// Pause nur bei Störung der API (Audit M3) – ein Fehler der Anfrage (4xx) betrifft nur diese Kennungen
			if ( $outage ) {
				$this->start_backoff();
			}
			return $entries ? $entries : null;
		}
		return $entries;
	}

	/**
	 * Datentypen mit Stale-while-revalidate (Aktualisierung im Hintergrund über schedule()/refresh()). Je Typ:
	 *
	 *  - prefix   Präfix des Cache-Schlüssels (unverändert, bestehende Caches bleiben gültig),
	 *  - unit     fn( $ids, $extra ): Einheit im Cache-Schlüssel – $extra sind dieselben Zusatzwerte, die als Argument
	 *             des Cron-Ereignisses gespeichert werden, Vorgaben wie bei refresh(),
	 *  - call     fn( $ids, $extra, $locale, $country ): Client-Antwort,
	 *  - valid    fn( $data ): gültige Antwort?
	 *  - missing  HTTP-Codes, die als „nicht gefunden“ gecacht werden (Vorgabe 404),
	 *  - m        optional fn( $data ): gültige Antwort trotzdem als „nicht gefunden“ merken,
	 *  - own      optional: Art im Webhook-Index, unter der die eigenen Kennungen immer eingetragen werden,
	 *  - index    fn( $ids, $data ): zentrale IDs je Art (product, list) für den Webhook-Index.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function types(): array {
		$query = static fn( array $x ): string => (string) wp_json_encode( (array) ( $x['query'] ?? array() ) );
		return $this->types ??= array(
			'compare'       => array(
				'prefix'  => 'c',
				'unit'    => static fn( array $ids, array $x ): string => implode( ',', $ids ) . '|' . (int) ( $x['replace'] ?? true ),
				'call'    => fn( array $ids, array $x, string $locale, string $country ): array => $this->client()->compare( $ids, $locale, $country, (bool) ( $x['replace'] ?? true ) ),
				'valid'   => self::arrays( 'rows' ),
				'missing' => array(),
				'index'   => static fn( array $ids, array $d ): array => array( 'product' => self::resolved_ids( $d ) ),
			),
			// Auch eine noch nicht gefundene Tabelle über ihre ID invalidierbar (angelegt nach dem ersten Abruf)
			'compare_table' => array(
				'prefix' => 'ct',
				'unit'   => static fn( array $ids, array $x ): string => $ids[0] . '|' . (int) ( $x['replace'] ?? true ),
				'call'   => fn( array $ids, array $x, string $locale, string $country ): array => $this->client()->compare_table( (string) $ids[0], $locale, $country, (bool) ( $x['replace'] ?? true ) ),
				'valid'  => self::arrays( 'rows', 'products' ),
				'own'    => 'compare_table',
				'index'  => static fn( array $ids, array $d ): array => array( 'product' => array_merge( array(), ...array_map( array( self::class, 'product_ids' ), (array) $d['products'] ) ) ),
			),
			'list'          => array(
				'prefix' => 'l',
				'unit'   => static fn( array $ids, array $x ): string => $ids[0] . '|' . (int) ( $x['limit'] ?? 0 ) . '|' . (int) ( $x['replace'] ?? true ),
				'call'   => fn( array $ids, array $x, string $locale, string $country ): array => $this->client()->list( (string) $ids[0], $locale, $country, (int) ( $x['limit'] ?? 0 ), (bool) ( $x['replace'] ?? true ) ),
				'valid'  => self::arrays( 'items' ),
				'index'  => static fn( array $ids, array $d ): array => self::list_index( $d ),
			),
			// Produkt-Webhooks (Preisänderung) markieren auch den Preisverlauf als abgelaufen.
			'history'       => array(
				'prefix' => 'h',
				'unit'   => static fn( array $ids, array $x ): string => $ids[0] . '|' . (int) ( $x['days'] ?? 90 ),
				'call'   => fn( array $ids, array $x, string $locale, string $country ): array => $this->client()->price_history( (string) $ids[0], $locale, $country, (int) ( $x['days'] ?? 90 ) ),
				'valid'  => self::arrays( 'series' ),
				'index'  => static fn( array $ids, array $d ): array => array( 'product' => array( (string) ( $d['product']['id'] ?? '' ) ) ),
			),
			// Webhooks zum Gerät (z. B. neu zugeordnetes Teil) markieren die Zuordnung als abgelaufen.
			'spare'         => array(
				'prefix' => 's',
				'unit'   => static fn( array $ids, array $x ): string => (string) $ids[0],
				'call'   => fn( array $ids, array $x, string $locale, string $country ): array => $this->client()->spare_parts( (string) $ids[0], $locale, $country ),
				'valid'  => self::arrays( 'groups' ),
				'index'  => static fn( array $ids, array $d ): array => array( 'product' => array( (string) ( $d['productId'] ?? '' ) ) ),
			),
			// Zubehör: Webhooks zum Produkt markieren die Zuordnung als abgelaufen (wie bei den Ersatzteilen).
			'accessories'   => array(
				'prefix' => 'acc',
				'unit'   => static fn( array $ids, array $x ): string => (string) $ids[0],
				'call'   => fn( array $ids, array $x, string $locale, string $country ): array => $this->client()->accessories( (string) $ids[0], $locale, $country ),
				'valid'  => self::arrays( 'groups' ),
				'index'  => static fn( array $ids, array $d ): array => array( 'product' => array( (string) ( $d['productId'] ?? '' ) ) ),
			),
			// Webhooks zum Produkt oder zu einer Alternative (Preis, Datenblatt, Nachfolger) markieren den Eintrag als abgelaufen.
			'alternatives'  => array(
				'prefix' => 'alt',
				'unit'   => static fn( array $ids, array $x ): string => $ids[0] . '|' . $query( $x ),
				'call'   => fn( array $ids, array $x, string $locale, string $country ): array => $this->client()->alternatives( (string) $ids[0], (array) ( $x['query'] ?? array() ), $locale, $country ),
				'valid'  => self::arrays( 'items' ),
				'index'  => static fn( array $ids, array $d ): array => array( 'product' => array_merge( array( (string) ( $d['productId'] ?? '' ) ), array_map( static fn( $i ) => (string) ( $i['productId'] ?? '' ), (array) $d['items'] ) ) ),
			),
			// Webhooks zum Produkt oder zu einem Gerät (Preis, Beziehung) markieren den Eintrag als abgelaufen.
			'complements'   => array(
				'prefix' => 'cmp',
				'unit'   => static fn( array $ids, array $x ): string => $ids[0] . '|' . $query( $x ),
				'call'   => fn( array $ids, array $x, string $locale, string $country ): array => $this->client()->complements( (string) $ids[0], (array) ( $x['query'] ?? array() ), $locale, $country ),
				'valid'  => self::arrays( 'items' ),
				'index'  => static fn( array $ids, array $d ): array => array( 'product' => array_merge( array( (string) ( $d['productId'] ?? '' ) ), array_map( static fn( $i ) => (string) ( $i['productId'] ?? '' ), (array) $d['items'] ) ) ),
			),
			// Fakten-Boxen: Webhooks zum Produkt (Datenblatt, Zusagen, Siegel, Preise) markieren den Eintrag als abgelaufen.
			'software'      => array(
				'prefix' => 'fsw',
				'unit'   => static fn( array $ids, array $x ): string => (string) $ids[0],
				'call'   => fn( array $ids, array $x, string $locale, string $country ): array => $this->client()->software( (string) $ids[0], $locale ),
				'valid'  => self::arrays( 'rows', 'links', 'texts' ),
				'index'  => static fn( array $ids, array $d ): array => array( 'product' => array( (string) ( $d['product']['id'] ?? '' ) ) ),
			),
			'support'       => array(
				'prefix' => 'fsp',
				'unit'   => static fn( array $ids, array $x ): string => (string) $ids[0],
				'call'   => fn( array $ids, array $x, string $locale, string $country ): array => $this->client()->support( (string) $ids[0], $locale ),
				'valid'  => self::arrays( 'support', 'texts' ),
				'index'  => static fn( array $ids, array $d ): array => array( 'product' => array( (string) ( $d['product']['id'] ?? '' ) ) ),
			),
			'seals'         => array(
				'prefix' => 'fsl',
				'unit'   => static fn( array $ids, array $x ): string => (string) $ids[0],
				'call'   => fn( array $ids, array $x, string $locale, string $country ): array => $this->client()->seals( (string) $ids[0], $locale ),
				'valid'  => self::arrays( 'seals', 'texts' ),
				'index'  => static fn( array $ids, array $d ): array => array( 'product' => array( (string) ( $d['product']['id'] ?? '' ) ) ),
			),
			'buytime'       => array(
				'prefix' => 'fbt',
				'unit'   => static fn( array $ids, array $x ): string => (string) $ids[0],
				'call'   => fn( array $ids, array $x, string $locale, string $country ): array => $this->client()->buytime( (string) $ids[0], $locale, $country ),
				'valid'  => self::arrays( 'rules', 'events', 'texts' ),
				'index'  => static fn( array $ids, array $d ): array => array( 'product' => array( (string) ( $d['product']['id'] ?? '' ) ) ),
			),
			// Reise-Boxen: Packliste und Reiseplan haben keine Webhooks; bei der Packliste markiert ein Webhook zu einem ihrer Produkte den Eintrag.
			'packing'       => array(
				'prefix' => 'fpk',
				'unit'   => static fn( array $ids, array $x ): string => $ids[0] . '|' . $query( $x ),
				'call'   => fn( array $ids, array $x, string $locale, string $country ): array => $this->client()->packing_list( (string) $ids[0], (array) ( $x['query'] ?? array() ), $locale, $country ),
				'valid'  => self::arrays( 'groups', 'choices', 'texts' ),
				'index'  => static fn( array $ids, array $d ): array => array( 'product' => Travel::product_ids( Travel::groups( (array) $d['groups'] ) ) ),
			),
			'trip_plan'     => array(
				'prefix' => 'ftp',
				'unit'   => static fn( array $ids, array $x ): string => (string) $ids[0],
				'call'   => fn( array $ids, array $x, string $locale, string $country ): array => $this->client()->trip_plan( (string) $ids[0], $locale ),
				'valid'  => self::arrays( 'plan', 'texts' ),
				'index'  => static fn( array $ids, array $d ): array => array(),
			),
			// Webhooks zum Produkt (Datenblatt) markieren den Eintrag als abgelaufen.
			'glance'        => array(
				'prefix' => 'gl',
				'unit'   => static fn( array $ids, array $x ): string => $ids[0] . '|' . $query( $x ),
				'call'   => fn( array $ids, array $x, string $locale, string $country ): array => $this->client()->glance( (string) $ids[0], (array) ( $x['query'] ?? array() ), $locale, $country ),
				'valid'  => self::arrays( 'items' ),
				'index'  => static fn( array $ids, array $d ): array => array( 'product' => array( (string) ( $d['productId'] ?? '' ) ) ),
			),
			// Unbekannte Kennungen stehen in `missing` – mit weniger als zwei gefundenen Produkten gilt der Eintrag als „nicht gefunden“.
			'versus'        => array(
				'prefix'  => 'vs',
				'unit'    => static fn( array $ids, array $x ): string => implode( ',', $ids ) . '|' . $query( $x ),
				'call'    => fn( array $ids, array $x, string $locale, string $country ): array => $this->client()->versus( $ids, (array) ( $x['query'] ?? array() ), $locale, $country ),
				'valid'   => self::arrays( 'products', 'versus' ),
				'missing' => array( 404, 400 ),
				'm'       => static fn( array $d ): bool => count( $d['products'] ) < 2,
				'index'   => static fn( array $ids, array $d ): array => array( 'product' => self::resolved_ids( $d ) ),
			),
			// Webhooks zum Gerät (Preis, Angebote) markieren auch die Tarifbox als abgelaufen.
			'tariffs'       => array(
				'prefix' => 'tf',
				// Filter nur im Schlüssel, wenn gesetzt – so bleiben vorhandene Cache-Einträge ohne Filter gültig
				'unit'   => static fn( array $ids, array $x ): string => $ids[0] . '|' . (int) ( $x['limit'] ?? 0 ) . '|' . (string) ( $x['sort'] ?? 'effective' )
					. ( '' !== (string) ( $x['provider'] ?? '' ) || '' !== (string) ( $x['network'] ?? '' ) ? '|' . (string) ( $x['provider'] ?? '' ) . '|' . (string) ( $x['network'] ?? '' ) : '' ),
				'call'   => fn( array $ids, array $x, string $locale, string $country ): array => $this->client()->tariffs( (string) $ids[0], $locale, $country, (int) ( $x['limit'] ?? 0 ), (string) ( $x['sort'] ?? 'effective' ), (string) ( $x['provider'] ?? '' ), (string) ( $x['network'] ?? '' ) ),
				'valid'  => self::arrays( 'tariffs', 'product' ),
				'index'  => static fn( array $ids, array $d ): array => array( 'product' => self::product_ids( (array) $d['product'] ) ),
			),
		);
	}

	/**
	 * Eintrag eines Datentyps aus types() lesen: fehlt er, gleich laden (außer im Backoff); ist er abgelaufen, die
	 * Aktualisierung einplanen und bis dahin den gelesenen Eintrag ausliefern – wurde direkt aktualisiert (siehe
	 * schedule()), gleich den frischen. Ein abgelaufenes „nicht gefunden“ wird wie ein fehlender Eintrag sofort neu
	 * geladen (wie bei products()).
	 *
	 * @param string[] $ids   Kennungen.
	 * @param array    $extra Zusatzwerte (Argument des Cron-Ereignisses).
	 * @return array|null Cache-Eintrag oder null bei API-Fehler bzw. im Backoff.
	 */
	private function cached( string $type, array $ids, string $locale, string $country, array $extra = array() ): ?array {
		$def   = $this->types()[ $type ];
		$extra = self::normalized( $extra );
		$key   = $this->key( $def['prefix'], $def['unit']( $ids, $extra ), $locale, $country );
		$entry = $this->read( $key );
		if ( null === $entry ) {
			return $this->in_backoff() ? null : $this->fetch( $type, $ids, $locale, $country, $extra );
		}
		if ( ! $this->expired( $entry, time() ) ) {
			return $entry;
		}
		// Ein abgelaufenes „nicht gefunden“ nie weiter ausliefern: Liste, Tabelle oder Produkt können inzwischen angelegt
		// sein, und Besucher sähen sonst bis zur Hintergrund-Aktualisierung nichts.
		if ( $entry['m'] ) {
			return $this->in_backoff() ? null : $this->fetch( $type, $ids, $locale, $country, $extra );
		}
		$this->refreshed_now = false;
		$this->schedule( $type, $ids, $locale, $country, $extra );
		// Direkt aktualisiert (Nachlader bzw. WP-Cron steht): gleich den frischen Eintrag ausgeben
		return $this->refreshed_now ? ( $this->read( $key ) ?? $entry ) : $entry;
	}

	/**
	 * Zusatzwerte vereinheitlichen, wie sie gelesen, eingeplant und im Cron-Lauf (refresh()) verwendet werden: Werte der
	 * Anfrage (`query`) als Zeichenketten, nach Schlüssel sortiert – sonst ergäben 3 und "3" verschiedene Cache-Schlüssel.
	 * Heute übliche Zeichenketten-Werte behalten ihren Schlüssel.
	 *
	 * @param array $extra Zusatzwerte.
	 */
	private static function normalized( array $extra ): array {
		if ( array_key_exists( 'query', $extra ) ) {
			$query = array_map( 'strval', (array) $extra['query'] );
			ksort( $query );
			$extra['query'] = $query;
		}
		return $extra;
	}

	/**
	 * Eintrag eines Datentyps aus types() laden und cachen; die „nicht gefunden“-Codes werden als solche gecacht.
	 *
	 * @param string[] $ids   Kennungen.
	 * @param array    $extra Zusatzwerte.
	 * @return array|null Cache-Eintrag oder null bei API-Fehler (dann Backoff).
	 */
	private function fetch( string $type, array $ids, string $locale, string $country, array $extra ): ?array {
		$def      = $this->types()[ $type ];
		$response = $def['call']( $ids, $extra, $locale, $country );
		if ( in_array( $response['code'], $def['missing'] ?? array( 404 ), true ) ) {
			$entry = array(
				't' => time(),
				'm' => true,
				'd' => null,
			);
		} elseif ( $response['ok'] && is_array( $response['data'] ) && $def['valid']( $response['data'] ) ) {
			$entry = array(
				't' => time(),
				'm' => isset( $def['m'] ) && $def['m']( $response['data'] ),
				'd' => $response['data'],
			);
		} else {
			if ( self::backoff_worthy( (int) $response['code'] ) ) {
				$this->start_backoff();
			}
			return null;
		}
		$key = $this->key( $def['prefix'], $def['unit']( $ids, $extra ), $locale, $country );
		$this->write( $key, $entry );
		if ( isset( $def['own'] ) ) {
			$this->index( $def['own'], $ids, $key );
		}
		if ( is_array( $entry['d'] ) ) {
			foreach ( $def['index']( $ids, $entry['d'] ) as $kind => $central ) {
				$this->index( $kind, $central, $key );
			}
		}
		return $entry;
	}

	/**
	 * Synchron erneuerter Eintrag (ohne Hintergrund-Aktualisierung): fehlt er oder ist er abgelaufen, wird – außer im
	 * Backoff – gleich neu geladen; schlägt das fehl, bleibt der alte Eintrag.
	 *
	 * @param callable(): array     $call  Client-Aufruf.
	 * @param callable(array): bool $valid Gültige Antwort?
	 * @param array                 $opts  data: fn( $data ) – gespeicherter Teil der Antwort (Vorgabe: alles);
	 *                                     missing: Codes, die als „nicht gefunden“ gemerkt werden (mit message: samt
	 *                                     Meldung `e`); quiet: Codes ohne Backoff; backoff: 'empty' (Vorgabe, nur ohne
	 *                                     alten Eintrag), 'always' oder 'never'; index: fn( $data ) – IDs je Art.
	 * @param bool|null             $fallback Wird true, wenn ein nötiger Abruf ausblieb oder fehlschlug.
	 * @return array|null Cache-Eintrag oder null (nichts im Cache und keine frischen Daten).
	 */
	private function revalidated( string $key, callable $call, callable $valid, array $opts = array(), ?bool &$fallback = null ): ?array {
		$fallback = false;
		$entry    = $this->read( $key );
		if ( null !== $entry && ! $this->expired( $entry, time() ) ) {
			return $entry;
		}
		if ( $this->in_backoff() ) {
			$fallback = true;
			return $entry;
		}
		// Abfragen mit Parametern aus der Adresse (Deals-Feed): neue Abfragen je Besucher und je Site und Stunde begrenzt
		if ( '' !== (string) ( $opts['budget'] ?? '' ) && ! self::query_budget_ok( (string) $opts['budget'] ) ) {
			$fallback = true;
			return $entry;
		}
		$response = $call();
		if ( $response['ok'] && is_array( $response['data'] ) && $valid( $response['data'] ) ) {
			$fresh = array(
				't' => time(),
				'm' => false,
				'd' => isset( $opts['data'] ) ? $opts['data']( $response['data'] ) : $response['data'],
			);
		} elseif ( in_array( (int) $response['code'], $opts['missing'] ?? array(), true ) ) {
			$fresh = array(
				't' => time(),
				'm' => true,
				'd' => null,
			) + ( empty( $opts['message'] ) ? array() : array( 'e' => (string) $response['error'] ) );
		} else {
			$backoff = $opts['backoff'] ?? 'empty';
			// Nur bei Störung der API (5xx, 429, Netz, Audit M3) – nie wegen einer abgelehnten Anfrage (4xx)
			if ( self::backoff_worthy( (int) $response['code'] ) && ( 'always' === $backoff || ( 'empty' === $backoff && null === $entry && ! in_array( (int) $response['code'], $opts['quiet'] ?? array(), true ) ) ) ) {
				$this->start_backoff();
			}
			$fallback = true;
			return $entry;
		}
		$this->write( $key, $fresh );
		if ( isset( $opts['index'] ) && is_array( $fresh['d'] ) ) {
			foreach ( ( $opts['index'] )( $fresh['d'] ) as $kind => $central ) {
				$this->index( $kind, $central, $key );
			}
		}
		return $fresh;
	}

	/**
	 * Kurz gecachte Antwort (nur Transient, ohne Stale-while-revalidate). Fehler der Anfrage (400/403/404 – falsche
	 * Facette, unbekanntes System, Server ohne den Endpunkt) lösen keinen Backoff aus und kommen als Meldung für
	 * Redakteure zurück.
	 *
	 * @param callable(): array     $call  Client-Aufruf.
	 * @param callable(array): bool $valid Gültige Antwort?
	 * @param bool                  $read  false: Cache nicht lesen, nur schreiben (gezählte Durchläufe des Beraters).
	 * @param int|null              $code  HTTP-Code des Abrufs (0 ohne Abruf).
	 * @param int[]                 $client_codes Codes ohne Backoff, als Meldung für Redakteure (Bannerbox: auch 402).
	 * @return array{data: ?array, error: bool, message: string}
	 */
	private function transient( string $key, int $ttl, callable $call, callable $valid, bool $read = true, ?int &$code = null, array $client_codes = array( 400, 403, 404 ), string $budget = '' ): array {
		$code   = 0;
		$cached = $read ? get_transient( $key ) : false;
		if ( is_array( $cached ) ) {
			return array(
				'data'    => $cached,
				'error'   => false,
				'message' => '',
			);
		}
		if ( $this->in_backoff() || ( '' !== $budget && ! self::query_budget_ok( $budget ) ) ) {
			return array(
				'data'    => null,
				'error'   => true,
				'message' => '',
			);
		}
		$response = $call();
		$code     = (int) $response['code'];
		if ( $response['ok'] && is_array( $response['data'] ) && $valid( $response['data'] ) ) {
			set_transient( $key, $response['data'], $ttl );
			return array(
				'data'    => $response['data'],
				'error'   => false,
				'message' => '',
			);
		}
		$client_error = in_array( $code, $client_codes, true );
		if ( ! $client_error && self::backoff_worthy( $code ) ) {
			$this->start_backoff();
		}
		return array(
			'data'    => null,
			'error'   => ! $client_error,
			'message' => $client_error ? (string) $response['error'] : '',
		);
	}

	/**
	 * Ergebnis {data, missing, error} aus Daten (Demo-Modus, leere Kennung): ohne Daten „nicht gefunden“.
	 *
	 * @return array{data: ?array, missing: bool, error: bool}
	 */
	private static function found( ?array $data ): array {
		return array(
			'data'    => $data,
			'missing' => null === $data,
			'error'   => false,
		);
	}

	/**
	 * Ergebnis {data, missing, error} aus einem Cache-Eintrag; ohne Eintrag (API-Fehler, Backoff) ein Fehler.
	 *
	 * @return array{data: ?array, missing: bool, error: bool}
	 */
	private static function found_entry( ?array $entry ): array {
		return array(
			'data'    => null === $entry || $entry['m'] ? null : $entry['d'],
			'missing' => null !== $entry && $entry['m'],
			'error'   => null === $entry,
		);
	}

	/** Prüfung einer Antwort: alle Felder sind Arrays. */
	private static function arrays( string ...$fields ): \Closure {
		return static function ( array $data ) use ( $fields ): bool {
			foreach ( $fields as $field ) {
				if ( ! is_array( $data[ $field ] ?? null ) ) {
					return false;
				}
			}
			return true;
		};
	}

	/** Prüfung einer Antwort: das Feld ist vorhanden (auch null). */
	private static function has( string $field ): \Closure {
		return static fn( array $data ): bool => array_key_exists( $field, $data );
	}

	/**
	 * Zentrale IDs einer Liste (auch dynamische Amazon-Liste) für den Webhook-Index.
	 *
	 * @param array $data publicListResponse.
	 * @return array<string, string[]>
	 */
	private static function list_index( array $data ): array {
		return array(
			'list'    => array( (string) ( $data['list']['id'] ?? '' ) ),
			'product' => array_merge( array(), ...array_map( static fn( $item ) => self::product_ids( (array) ( $item['product'] ?? array() ) ), (array) $data['items'] ) ),
		);
	}

	/**
	 * Zentrale IDs aus `resolved` und den Produkten samt Ersatzprodukt (Vergleich, „A vs B“).
	 *
	 * @return string[]
	 */
	private static function resolved_ids( array $data ): array {
		return array_merge( array_values( (array) ( $data['resolved'] ?? array() ) ), ...array_map( array( self::class, 'product_ids' ), (array) ( $data['products'] ?? array() ) ) );
	}

	/**
	 * Kurzlebiger Cache (nur Transient) für Generator-Anfragen.
	 *
	 * @param callable(): array $fetch  Client-Aufruf.
	 * @param bool              $editor Anfrage aus dem Editor (Generator): ignoriert die Pause nach API-Fehlern und löst
	 *                                  selbst keine aus – eine langsame Suche im Editor soll nicht die Boxen der ganzen
	 *                                  Website in den Ausweichbetrieb schicken, und eine Pause wegen eines
	 *                                  Frontend-Fehlers nicht die Suche sperren.
	 */
	private function short_cached( string $key, callable $fetch, bool $editor = false ): ?array {
		$this->last_error = '';
		$cached           = get_transient( $key );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		if ( ! $editor && $this->in_backoff() ) {
			$this->last_error = __( 'The affilinode API did not respond a moment ago; trying again shortly.', 'affilinode' );
			return null;
		}
		if ( ! $editor && ! self::query_budget_ok( 's' ) ) {
			$this->last_error = __( 'Too many searches right now; please try again in a moment.', 'affilinode' );
			return null;
		}
		$response = $fetch();
		if ( ! $response['ok'] || ! is_array( $response['data'] ) ) {
			$this->last_error = (string) ( $response['error'] ?? '' );
			// Pause nur bei Störung der API (Audit M3): Ein 400 wegen eines erfundenen Parameters eines Besuchers
			// legte sonst die Aktualisierung der ganzen Site 60 s lahm.
			if ( ! $editor && self::backoff_worthy( (int) ( $response['code'] ?? 0 ) ) ) {
				$this->start_backoff();
			}
			return null;
		}
		set_transient( $key, $response['data'], self::SEARCH_TTL );
		return $response['data'];
	}

	private function expired( array $entry, int $now ): bool {
		$ttl = $entry['m'] ? self::MISSING_TTL : max( 1, (int) $this->settings['cache_ttl'] ) * MINUTE_IN_SECONDS;
		// Angebotssuche läuft noch (offersStatus pending): bald erneut fragen, ohne Webhook-Abhängigkeit
		if ( 'pending' === ( $entry['d']['offersStatus'] ?? null ) ) {
			$ttl = min( $ttl, self::PENDING_TTL );
		}
		// Dynamische Amazon-Liste wird noch aufgebaut: ebenso bald erneut fragen
		if ( 'building' === ( $entry['d']['list']['source']['status'] ?? null ) ) {
			$ttl = min( $ttl, self::PENDING_TTL );
		}
		return $entry['t'] + $ttl < $now;
	}

	/**
	 * Aktualisierung einplanen – pro Eintrag höchstens einmal je LOCK_TTL.
	 *
	 * @param string[] $ids   Kennungen.
	 * @param array    $extra replace, limit.
	 */
	private function schedule( string $type, array $ids, string $locale, string $country, array $extra = array() ): void {
		if ( $this->in_backoff() ) {
			return;
		}
		/*
		 * Ohne laufendes WP-Cron (voll gecachte Sites: es kommt kaum ein PHP-Aufruf an, Loopback hinter Cloudflare
		 * oft blockiert) würde ein abgelaufener Eintrag nie erneuert – auch ein „nicht gefunden“ blieb dann für
		 * Besucher stehen, während der Editor das Produkt zeigt. Im Nachlader (sync) und bei stillstehendem Cron
		 * deshalb sofort aktualisieren.
		 */
		$direct = $this->sync || ! self::cron_healthy();
		$def    = $this->types()[ $type ] ?? null;
		// Produkte je Kennung, alle übrigen Typen als eine Einheit
		$units = null === $def ? array_map( static fn( $id ) => array( 'p', $id ), $ids ) : array( array( $def['prefix'], $def['unit']( $ids, $extra ) ) );
		$todo  = array();

		foreach ( $units as list( $prefix, $unit ) ) {
			$lock = $this->lock_key( $prefix, (string) $unit, $locale, $country );
			if ( isset( $this->scheduled[ $lock ] ) || get_transient( $lock ) ) {
				continue;
			}
			$this->scheduled[ $lock ] = true;
			set_transient( $lock, 1, self::LOCK_TTL );
			$todo[] = $unit;
		}

		if ( ! $todo ) {
			return;
		}
		$args = array( $type, 'products' === $type ? $todo : $ids, $locale, $country, $extra );
		if ( $direct && $this->direct_budget > 0 ) {
			--$this->direct_budget;
			$this->refresh( ...$args );
			$this->refreshed_now = true;
			return;
		}
		if ( ! wp_next_scheduled( self::REFRESH_HOOK, $args ) ) {
			wp_schedule_single_event( time(), self::REFRESH_HOOK, $args );
			if ( function_exists( 'update_option' ) && ! get_option( self::CRON_PENDING_OPTION ) ) {
				update_option( self::CRON_PENDING_OPTION, time(), false );
			}
		}
	}

	/** Nachlader-Modus: abgelaufene Einträge sofort statt per WP-Cron erneuern (Ajax::render). */
	public function set_sync( bool $sync ): void {
		$this->sync = $sync;
	}

	/**
	 * Läuft WP-Cron? Liegt eine geplante Aktualisierung länger als CRON_STALL Sekunden, ohne dass refresh() lief,
	 * gilt Cron als stillstehend – dann wird beim Seitenaufbau direkt aktualisiert (begrenzt je Aufruf).
	 */
	public static function cron_healthy(): bool {
		if ( ! function_exists( 'get_option' ) ) {
			return true;
		}
		$pending = (int) get_option( self::CRON_PENDING_OPTION, 0 );
		return 0 === $pending || time() - $pending < self::CRON_STALL;
	}

	/**
	 * Cache-Einträge zu zentralen Produkt-, Listen- bzw. Tabellen-IDs als abgelaufen markieren (Webhook).
	 * Die Daten bleiben sichtbar; beim nächsten Aufruf wird im Hintergrund aktualisiert.
	 *
	 * @param string   $kind product|list|compare_table
	 * @param string[] $ids  Zentrale IDs.
	 * @return int Anzahl markierter Einträge.
	 */
	public function invalidate( string $kind, array $ids ): int {
		if ( $this->is_demo() ) {
			return 0;
		}
		$count = 0;
		foreach ( array_unique( $ids ) as $id ) {
			$index = $this->read( $this->index_key( $kind, $id ) );
			foreach ( (array) ( $index['k'] ?? array() ) as $key ) {
				$entry = $this->read( (string) $key );
				if ( null === $entry || 0 === $entry['t'] ) {
					continue;
				}
				$entry['t'] = 0;
				$this->write( (string) $key, $entry );
				++$count;
			}
		}
		return $count;
	}

	/**
	 * Merkt sich, welche Cache-Einträge Daten einer zentralen ID enthalten.
	 *
	 * @param string   $kind product|list
	 * @param string[] $ids  Zentrale IDs.
	 */
	private function index( string $kind, array $ids, string $key ): void {
		foreach ( array_unique( array_filter( $ids ) ) as $id ) {
			$index_key = $this->index_key( $kind, (string) $id );
			$keys      = (array) ( $this->read( $index_key )['k'] ?? array() );
			if ( in_array( $key, $keys, true ) ) {
				continue;
			}
			$keys[] = $key;
			$this->write(
				$index_key,
				array(
					't' => time(),
					'k' => array_slice( $keys, -self::INDEX_MAX ),
				)
			);
		}
	}

	private function index_key( string $kind, string $id ): string {
		return 'ix_' . md5( $kind . '|' . $id . '|' . $this->generation() );
	}

	/**
	 * Zentrale Produkt-IDs eines Produkts inkl. Ersatzprodukt.
	 *
	 * @param array $product publicProductWithReplacement.
	 * @return string[]
	 */
	private static function product_ids( array $product ): array {
		return array_values(
			array_filter(
				array(
					(string) ( $product['id'] ?? '' ),
					(string) ( $product['replacement']['product']['id'] ?? '' ),
				)
			)
		);
	}

	/**
	 * Darf ein Besucher jetzt eine NEUE (nicht zwischengespeicherte) Suche, Berater- oder Kompatibilitätsanfrage
	 * auslösen? Die Parameter dieser Boxen kommen aus der Adresse: ohne Grenze legt jede erfundene Abfrage einen
	 * Transient und eine API-Anfrage an. Zwei Grenzen: je Besucher (Ajax::rate_ok(), 60 je Minute) und je Site und
	 * Stunde (Standard 300 neue Abfragen je Art; Filter query_budget). Zwischengespeicherte Abfragen sind nie
	 * betroffen; Administration, WP-CLI und Cron (Editor, Vorschau) auch nicht.
	 *
	 * @param string $kind Art der Abfrage (ps, advr, cc, s, df = Deals-Feed).
	 */
	public static function query_budget_ok( string $kind ): bool {
		if ( Compat::slow_allowed() ) {
			return true;
		}
		if ( ! Ajax::rate_ok() ) {
			return false;
		}
		$limit = (int) Hooks::filter( 'query_budget', 300, $kind );
		return Ajax::hit( 'affilinode_qb_' . $kind . '_' . gmdate( 'YmdH' ), max( 1, $limit ), HOUR_IN_SECONDS );
	}

	/**
	 * Rechtfertigt dieser Fehler die Pause aller API-Anfragen der Site (BACKOFF)? Nur Störungen der API selbst:
	 * Netzwerkfehler und Zeitüberschreitung (0), 429 und 5xx – dazu 401 (Schlüssel ungültig: gilt für jede Anfrage der
	 * Site und lässt sich von außen nicht auslösen). Andere 4xx sind Fehler einer einzelnen Anfrage; Besucher könnten
	 * sie mit erfundenen Parametern beliebig oft auslösen (Audit M3).
	 */
	public static function backoff_worthy( int $code ): bool {
		return 0 === $code || 401 === $code || 429 === $code || $code >= 500;
	}

	private function in_backoff(): bool {
		if ( $this->backoff_hit ) {
			return true;
		}
		return $this->backoff_hit = (bool) get_transient( 'affilinode_backoff_' . $this->generation() );
	}

	private function start_backoff(): void {
		$this->backoff_hit = true;
		set_transient( 'affilinode_backoff_' . $this->generation(), 1, self::BACKOFF );
	}

	/**
	 * Cache lesen: Object Cache, ohne persistenten Object Cache zusätzlich Transient.
	 */
	private function prime( array $keys ): void {
		if ( count( $keys ) < 2 || wp_using_ext_object_cache() || ! function_exists( 'wp_prime_option_caches' ) ) {
			return;
		}
		$names = array();
		foreach ( $keys as $key ) {
			$found = false;
			wp_cache_get( $key, self::GROUP, false, $found );
			if ( ! $found ) {
				$names[] = '_transient_affilinode_' . $key;
				$names[] = '_transient_timeout_affilinode_' . $key;
			}
		}
		if ( $names ) {
			wp_prime_option_caches( $names );
		}
	}

	private function read( string $key ): ?array {
		$found = false;
		$entry = wp_cache_get( $key, self::GROUP, false, $found );
		if ( ! $found && ! wp_using_ext_object_cache() ) {
			$entry = get_transient( 'affilinode_' . $key );
			if ( is_array( $entry ) ) {
				wp_cache_set( $key, $entry, self::GROUP, self::KEEP );
			}
		}
		return is_array( $entry ) && isset( $entry['t'] ) ? $entry : null;
	}

	private function write( string $key, array $entry ): void {
		wp_cache_set( $key, $entry, self::GROUP, self::KEEP );
		if ( ! wp_using_ext_object_cache() ) {
			set_transient( 'affilinode_' . $key, $entry, self::KEEP );
		}
	}

	/** Cache-Key aus Typ, Kennung(en), Locale, Land und Generation. */
	public function key( string $type, string $id, string $locale, string $country ): string {
		return $type . '_' . md5( $id . '|' . $locale . '|' . $country . '|' . $this->generation() );
	}

	private function lock_key( string $type, string $id, string $locale, string $country ): string {
		return 'affilinode_lock_' . $this->key( $type, $id, $locale, $country );
	}

	private function generation(): string {
		return $this->generation ??= Settings::cache_generation( $this->settings );
	}

	private function client(): Client {
		return $this->client ??= new Client( Settings::api_key( $this->settings ) );
	}

	/** Client für Anfragen aus dem Editor: dort darf eine Suche länger dauern als beim Seitenaufbau (3 s). */
	private function editor_client(): Client {
		return $this->editor_client ??= new Client( Settings::api_key( $this->settings ), self::EDITOR_TIMEOUT );
	}

	private function demo(): DemoSource {
		return $this->demo ??= new DemoSource( dirname( FILE ) . '/demo' );
	}
}
