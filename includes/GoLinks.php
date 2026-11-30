<?php
/**
 * Eigene Weiterleitungen über die Website (Issue #73): Affiliate-Links als `https://meinblog.de/go/<slug>` ausgeben,
 * beim Klick lokal zählen und per 302 zum Affiliate-Link weiterleiten. Standard aus (Einstellungen → Eigene
 * Weiterleitungen).
 *
 * Entscheidung (Variante a, plugin-eigene Weiterleitung, statt b, Kurzlinks aus #104 über /v1): Die Boxen bauen
 * den Link je Beitrag und Box-Art (Awin clickref2–4, eBay customid, Filter affilinode_offer_url); ein Kurzlink aus
 * #104 hat ein festes Ziel mit eigener Zuordnung (`s:<Code>`) und verlöre diese Auswertung. Die Weiterleitung hier
 * baut das Ziel beim Klick mit View::offer_url() aus dem zuletzt gezeigten Angebot – mit demselben Ergebnis wie
 * der direkte Link. Kein API-Aufruf beim Klick, keine Daten an affilinode, keine neue Server-Route.
 *
 * Ablauf:
 *  - Ausgabe (View::href()): je Angebot eine Zeile in {prefix}affilinode_go_links (Angebots-ID, Slug, Produkt,
 *    Shop, Angebots-URL der API). Die Adresse ist /go/<slug> (lesbar, z. B. samsung-galaxy-s25-otto) oder
 *    /go/<Code> (kurz: ID in Basis 36) – einstellbar, beide Formen bleiben gültig. Beitrag und Box-Art hängen als
 *    ?a=<Beitrag>&b=<Box-Art> an, damit das Ziel dieselbe Zuordnung bekommt wie der direkte Link.
 *  - Klick (do_parse_request, vor dem Routing): Slug bzw. Code nachschlagen, Ziel bauen, zählen, 302. Ohne
 *    Rewrite-Regeln (nichts zu „Permalinks speichern“); mit einfachen Permalinks lautet die Adresse
 *    /?affilinode_go=<slug>.
 *
 * Regeln:
 *  - Amazon nie über die Weiterleitung (Associates-Richtlinien: „Redirecting Links“ sind von der Vergütung
 *    ausgeschlossen, Kurzlinks müssen erkennbar zu Amazon führen – docs/datenrechte.md §3.1a). Amazon-Links bleiben
 *    direkt; ein Amazon-Ziel leitet die Weiterleitung auch nachträglich nie weiter (404).
 *  - rel="sponsored nofollow noopener" bleibt am Link (View::link_attr_list()).
 *  - /go/ ist noindex (X-Robots-Tag), steht in robots.txt (Filter robots_txt) und ist vom Vorab-Laden der
 *    Speculation Rules ausgenommen.
 *  - Nie im Seiten-Cache: DONOTCACHEPAGE, nocache_headers(), Cache-Control no-store, LiteSpeed-No-Cache.
 *  - Gezählt werden nur GET-Abrufe von Browsern: keine Bots/Link-Vorschauen (User-Agent), kein Prefetch/Prerender
 *    (Sec-Purpose, Purpose, X-Moz), kein HEAD; Rate-Limit je IP-Hash wie die Klickstatistik (Ajax::rate_ok()).
 *    Gespeichert werden Tagessummen je Link und Beitrag – keine IP, kein Cookie, kein User-Agent.
 *  - Bestehende /go/-Adressen leiten weiter, auch wenn die Einstellung wieder aus ist (gecachte Seiten).
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class GoLinks {

	/** Erster Pfadteil der Adressen. */
	public const PREFIX = 'go';

	/** Abfrageparameter bei einfachen Permalinks (/?affilinode_go=<slug>). */
	public const QUERY_VAR = 'affilinode_go';

	private const SCHEMA_OPTION = 'affilinode_go_db';
	private const SCHEMA        = 1;

	/** Höchstlänge eines lesbaren Slugs. */
	public const SLUG_MAX = 80;

	/** Hosts von Amazon-Kurzlinks (Shop-Art amazon und amazon.* prüft is_amazon() zusätzlich). */
	private const AMAZON_SHORT = array( 'amzn.to', 'amzn.eu', 'amzn.asia', 'a.co' );

	/**
	 * Grobe Bot-Erkennung über den User-Agent – dieselbe Liste wie die Kurzlinks des Servers
	 * (apps/server/src/services/short-links.ts): Crawler, Link-Vorschauen, Kommandozeilen- und Bibliotheks-Clients.
	 */
	private const BOT_UA = '/bot\b|bot\/|crawl|spider|slurp|preview|facebookexternalhit|facebookcatalog|embedly|whatsapp\/|skypeuripreview|vkshare|curl\/|wget\/|python|httpclient|okhttp|go-http-client|java\/|libwww|headless|phantomjs|lighthouse|uptime|monitor|axios\/|node-fetch|undici|scrapy|feedfetcher|validator|googleother|google-inspectiontool|mediapartners|ia_archiver|meta-externalagent|bingpreview/i';

	/** @var array<string, array{id: int, slug: string, url: string}> Zeilen dieses Aufrufs je Angebot. */
	private static array $rows = array();

	public static function enabled(): bool {
		return (bool) Settings::get( 'go_links' );
	}

	public static function register_hooks(): void {
		add_filter( 'do_parse_request', array( self::class, 'intercept' ), 1 );
		add_filter( 'robots_txt', array( self::class, 'robots' ), 20, 2 );
		add_filter( 'wp_speculation_rules_href_exclude_paths', array( self::class, 'speculation' ) );
	}

	// ─── Tabellen ─────────────────────────────────────────────────────────────

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'affilinode_go_links';
	}

	public static function clicks_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'affilinode_go_clicks';
	}

	public static function installed(): bool {
		return (int) get_option( self::SCHEMA_OPTION ) === self::SCHEMA;
	}

	public static function install(): void {
		if ( self::installed() ) {
			return;
		}
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$links   = self::table();
		$clicks  = self::clicks_table();
		$collate = $wpdb->get_charset_collate();
		dbDelta(
			"CREATE TABLE {$links} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				offer_key varchar(64) NOT NULL,
				slug varchar(100) NOT NULL,
				product_id varchar(64) NOT NULL DEFAULT '',
				shop_id varchar(64) NOT NULL DEFAULT '',
				shop_type varchar(30) NOT NULL DEFAULT '',
				shop_name varchar(100) NOT NULL DEFAULT '',
				url text NOT NULL,
				updated datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY offer_key (offer_key),
				UNIQUE KEY slug (slug)
			) {$collate}"
		);
		dbDelta(
			"CREATE TABLE {$clicks} (
				day date NOT NULL,
				link_id bigint(20) unsigned NOT NULL,
				post_id bigint(20) unsigned NOT NULL DEFAULT 0,
				clicks bigint(20) unsigned NOT NULL DEFAULT 0,
				PRIMARY KEY  (day,link_id,post_id),
				KEY link_id (link_id)
			) {$collate}"
		);
		update_option( self::SCHEMA_OPTION, self::SCHEMA, true );
	}

	// ─── Ausgabe ──────────────────────────────────────────────────────────────

	/**
	 * Adresse für das href eines Affiliate-Links: /go/… oder – ausgeschaltet, bei Amazon, ohne Datenbank – der
	 * fertige Link selbst.
	 *
	 * @param string     $url   Fertiger Link (View::offer_url()).
	 * @param array      $offer publicOffer.
	 * @param array      $ctx   Darstellungskontext (post, kind).
	 * @param array|null $item  Anzeige-Modell (Produkt-ID und -Titel).
	 */
	public static function href( string $url, array $offer, array $ctx, ?array $item ): string {
		if ( ! self::enabled() || ! self::eligible( $url, $offer ) ) {
			return $url;
		}
		$row = self::link_for( $offer, (string) ( $item['product']['id'] ?? '' ), (string) ( $item['product']['title'] ?? '' ) );
		if ( null === $row ) {
			return $url;
		}
		return self::address( $row, (int) ( $ctx['post'] ?? 0 ), View::box_kind( (string) ( $ctx['kind'] ?? '' ) ) );
	}

	/**
	 * Darf dieser Link über die Weiterleitung laufen? Nur http(s), nie Amazon, abschaltbar per Filter
	 * `affilinode_go_link` (z. B. für Partnerprogramme, die Weiterleitungen untersagen).
	 *
	 * @param array $offer publicOffer.
	 */
	public static function eligible( string $url, array $offer ): bool {
		if ( ! preg_match( '#^https?://#i', $url ) || self::is_amazon( $url, (string) ( $offer['shop']['type'] ?? '' ) ) ) {
			return false;
		}
		/**
		 * Einzelne Links von der Weiterleitung über /go/ ausnehmen.
		 *
		 * @param bool   $allowed Standard true (Amazon ist schon ausgenommen).
		 * @param array  $offer   Angebot inkl. shop (id, type, name).
		 * @param string $url     Fertiger Affiliate-Link.
		 */
		return (bool) Hooks::filter( 'go_link', true, $offer, $url );
	}

	/** Amazon-Link (Shop-Art, Marktplatz amazon.* oder Amazon-Kurzlink)? */
	public static function is_amazon( string $url, string $shop_type = '' ): bool {
		if ( 'amazon' === $shop_type ) {
			return true;
		}
		// Links der Seller-Netzwerke (lvnta.com, pboost.me, Amazon-Attribution) führen zu Amazon und laufen nie über /go/
		if ( View::is_seller_network_url( $url ) ) {
			return true;
		}
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		return in_array( $host, self::AMAZON_SHORT, true ) || (bool) preg_match( '/(^|\.)amazon\.[a-z]{2,3}(\.[a-z]{2})?$/', $host );
	}

	/**
	 * Adresse einer Zeile: lesbarer Slug oder kurzer Code, dazu Beitrag (a) und Box-Art (b), wenn vorhanden.
	 *
	 * @param array{id: int, slug: string} $row Zeile.
	 */
	public static function address( array $row, int $post, string $kind ): string {
		$path  = 'short' === Settings::get( 'go_slug' ) ? self::code( (int) $row['id'] ) : (string) $row['slug'];
		$query = array_filter(
			array(
				'a' => $post > 0 ? (string) $post : '',
				'b' => $kind,
			),
			static fn( string $v ): bool => '' !== $v
		);
		if ( '' === (string) get_option( 'permalink_structure' ) ) {
			return home_url( '/' ) . '?' . http_build_query( array( self::QUERY_VAR => $path ) + $query, '', '&' );
		}
		return home_url( '/' . self::PREFIX . '/' . $path ) . ( $query ? '?' . http_build_query( $query, '', '&' ) : '' );
	}

	/** Kurzer Code einer Zeile: die ID in Basis 36. */
	public static function code( int $id ): string {
		return base_convert( (string) max( 0, $id ), 10, 36 );
	}

	/** ID aus einem kurzen Code (0 = kein Code). Lesbare Slugs enthalten immer einen Bindestrich. */
	public static function id_of( string $code ): int {
		return preg_match( '/^[0-9a-z]{1,10}$/', $code ) ? (int) base_convert( $code, 36, 10 ) : 0;
	}

	/**
	 * Lesbarer Slug aus Produkttitel und Shop, z. B. „samsung-galaxy-s25-otto“. Höchstens SLUG_MAX Zeichen (an einem
	 * Bindestrich gekürzt), immer mit Bindestrich – so verwechselt ihn das Nachschlagen nie mit einem kurzen Code.
	 */
	public static function slugify( string $title, string $shop ): string {
		$slug = trim( (string) preg_replace( '/[^a-z0-9-]+/', '-', strtolower( sanitize_title( $title . ' ' . $shop ) ) ), '-' );
		$slug = (string) preg_replace( '/-{2,}/', '-', $slug );
		if ( strlen( $slug ) > self::SLUG_MAX ) {
			$cut  = substr( $slug, 0, self::SLUG_MAX );
			$at   = strrpos( $cut, '-' );
			$slug = rtrim( false !== $at && $at > 20 ? substr( $cut, 0, $at ) : $cut, '-' );
		}
		if ( '' === $slug ) {
			$slug = 'affiliate-link';
		}
		return str_contains( $slug, '-' ) ? $slug : $slug . '-link';
	}

	/**
	 * Zeile eines Angebots holen bzw. anlegen; die Angebots-URL wird nachgezogen, wenn sie sich geändert hat.
	 * null, wenn die Datenbank nicht mitspielt – dann bleibt der Link direkt.
	 *
	 * @param array $offer publicOffer.
	 * @return array{id: int, slug: string, url: string}|null
	 */
	private static function link_for( array $offer, string $product_id, string $title ): ?array {
		$url = (string) ( $offer['url'] ?? '' );
		$key = substr( (string) preg_replace( '/[^A-Za-z0-9_.:-]/', '', (string) ( $offer['id'] ?? '' ) ), 0, 64 );
		$key = '' !== $key ? $key : 'u:' . md5( $url );
		if ( isset( self::$rows[ $key ] ) && self::$rows[ $key ]['url'] === $url ) {
			return self::$rows[ $key ];
		}
		self::install();
		global $wpdb;
		$table = self::table();
		$shop  = array(
			'shop_id'   => substr( (string) ( $offer['shop']['id'] ?? '' ), 0, 64 ),
			'shop_type' => substr( (string) ( $offer['shop']['type'] ?? '' ), 0, 30 ),
			'shop_name' => substr( View::shop_name( $offer ), 0, 100 ),
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Own table; cached per request in self::$rows.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT id, slug, url FROM %i WHERE offer_key = %s', $table, $key ), ARRAY_A );
		if ( is_array( $row ) ) {
			if ( (string) $row['url'] !== $url ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Own table.
				$wpdb->update( $table, array( 'url' => $url, 'updated' => gmdate( 'Y-m-d H:i:s' ) ) + $shop, array( 'id' => (int) $row['id'] ) );
			}
			return self::$rows[ $key ] = array(
				'id'   => (int) $row['id'],
				'slug' => (string) $row['slug'],
				'url'  => $url,
			);
		}
		$base = self::slugify( $title, $shop['shop_name'] );
		for ( $n = 1; $n <= 12; $n++ ) {
			$slug = 1 === $n ? $base : ( $n < 12 ? substr( $base, 0, self::SLUG_MAX - 3 ) . '-' . $n : substr( $base, 0, self::SLUG_MAX - 7 ) . '-' . substr( md5( $key ), 0, 6 ) );
			// INSERT IGNORE: gleichzeitige Ausgaben desselben Angebots und belegte Slugs brechen nichts ab
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Own table, atomic insert; there is no WordPress API for it.
			$wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (offer_key, slug, product_id, shop_id, shop_type, shop_name, url, updated) VALUES (%s, %s, %s, %s, %s, %s, %s, %s)', $table, $key, $slug, substr( $product_id, 0, 64 ), $shop['shop_id'], $shop['shop_type'], $shop['shop_name'], $url, gmdate( 'Y-m-d H:i:s' ) ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Own table.
			$row = $wpdb->get_row( $wpdb->prepare( 'SELECT id, slug FROM %i WHERE offer_key = %s', $table, $key ), ARRAY_A );
			if ( is_array( $row ) ) {
				return self::$rows[ $key ] = array(
					'id'   => (int) $row['id'],
					'slug' => (string) $row['slug'],
					'url'  => $url,
				);
			}
			if ( '' !== (string) $wpdb->last_error ) {
				return null; // Tabelle fehlt o. Ä. – Link bleibt direkt
			}
		}
		return null;
	}

	// ─── Klick ────────────────────────────────────────────────────────────────

	/**
	 * Slug bzw. Code aus der Anfrage ('' = keine Weiterleitung). Pfad relativ zur Startseite; ein Sprachpräfix
	 * (Polylang, WPML: /en/go/…) ist erlaubt.
	 *
	 * @param string $uri       REQUEST_URI.
	 * @param string $home_path Pfad der Startseite ('' oder z. B. /blog).
	 * @param array  $query     $_GET.
	 */
	public static function slug_of( string $uri, string $home_path, array $query ): string {
		$from_query = $query[ self::QUERY_VAR ] ?? null;
		if ( is_string( $from_query ) && '' !== $from_query ) {
			return preg_match( '/^[A-Za-z0-9-]{1,100}$/', $from_query ) ? strtolower( $from_query ) : '';
		}
		$path = rawurldecode( (string) strtok( $uri, '?#' ) );
		$home = '/' . trim( $home_path, '/' );
		if ( '/' !== $home ) {
			if ( ! str_starts_with( $path . '/', $home . '/' ) ) {
				return '';
			}
			$path = substr( $path, strlen( $home ) );
		}
		$pattern = '#^/(?:[a-z]{2}(?:[-_][a-z]{2,4})?/)?' . preg_quote( self::PREFIX, '#' ) . '/([A-Za-z0-9-]{1,100})/?$#i';
		return preg_match( $pattern, $path, $m ) ? strtolower( $m[1] ) : '';
	}

	/**
	 * Zählt dieser Abruf als Klick? Nur GET von Browsern – keine Bots und Link-Vorschauen, kein Vorab-Laden.
	 *
	 * @param array $server $_SERVER (Header als HTTP_…).
	 */
	public static function countable( array $server ): bool {
		if ( 'GET' !== strtoupper( (string) ( $server['REQUEST_METHOD'] ?? 'GET' ) ) ) {
			return false;
		}
		$ua = trim( (string) ( $server['HTTP_USER_AGENT'] ?? '' ) );
		if ( strlen( $ua ) < 10 || preg_match( self::BOT_UA, $ua ) ) {
			return false;
		}
		$purpose = strtolower( (string) ( $server['HTTP_SEC_PURPOSE'] ?? '' ) . ' ' . (string) ( $server['HTTP_PURPOSE'] ?? '' ) . ' ' . (string) ( $server['HTTP_X_PURPOSE'] ?? '' ) . ' ' . (string) ( $server['HTTP_X_MOZ'] ?? '' ) );
		return ! preg_match( '/prefetch|prerender|preview/', $purpose );
	}

	/**
	 * Ziel einer Weiterleitung: Zeile nachschlagen und den Link bauen wie in der Box (View::offer_url()).
	 *
	 * @param string $slug  Slug bzw. kurzer Code.
	 * @param array  $query $_GET (a = Beitrag, b = Box-Art).
	 * @return array{link: int, post: int, url: string}|null null = unbekannt oder nicht erlaubt (404).
	 */
	public static function target( string $slug, array $query ): ?array {
		$row = self::row_of( $slug );
		if ( null === $row ) {
			return null;
		}
		$post = is_scalar( $query['a'] ?? null ) ? max( 0, (int) $query['a'] ) : 0;
		// Nur veröffentlichte Beiträge – sonst ließen sich beliebige Kennungen in Links und Zahlen schreiben
		if ( $post > 0 && 'publish' !== get_post_status( $post ) ) {
			$post = 0;
		}
		$kind  = View::box_kind( is_scalar( $query['b'] ?? null ) ? (string) $query['b'] : '' );
		$offer = array(
			'id'   => (string) $row['offer_key'],
			'url'  => (string) $row['url'],
			'shop' => array(
				'id'   => (string) $row['shop_id'],
				'type' => (string) $row['shop_type'],
				'name' => (string) $row['shop_name'],
			),
		);
		$url = View::offer_url(
			$offer,
			array(
				'post' => $post,
				'kind' => $kind,
			),
			array( 'product' => array( 'id' => (string) $row['product_id'] ) )
		);
		if ( ! preg_match( '#^https?://[^/?\#]+#i', $url ) || self::is_amazon( $url, (string) $row['shop_type'] ) ) {
			return null;
		}
		return array(
			'link' => (int) $row['id'],
			'post' => $post,
			'url'  => $url,
		);
	}

	/**
	 * Zeile zu Slug oder Code.
	 *
	 * @return array<string, string>|null
	 */
	private static function row_of( string $slug ): ?array {
		if ( '' === $slug || ! self::installed() ) {
			return null;
		}
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Own table, one lookup per redirect.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE slug = %s', $table, $slug ), ARRAY_A );
		if ( ! is_array( $row ) && ! str_contains( $slug, '-' ) && self::id_of( $slug ) > 0 ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Own table, one lookup per redirect.
			$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $table, self::id_of( $slug ) ), ARRAY_A );
		}
		return is_array( $row ) ? array_map( 'strval', $row ) : null;
	}

	/** Klick zählen: Tagessumme je Link und Beitrag (atomar). */
	public static function record( int $link_id, int $post_id ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Own counter table, atomic upsert; there is no WordPress API for it and nothing to cache.
		$wpdb->query( $wpdb->prepare( 'INSERT INTO %i (day, link_id, post_id, clicks) VALUES (%s, %d, %d, 1) ON DUPLICATE KEY UPDATE clicks = clicks + 1', self::clicks_table(), gmdate( 'Y-m-d' ), $link_id, max( 0, $post_id ) ) );
	}

	/**
	 * Vor dem Routing: Ist die Anfrage eine Weiterleitung, wird sie hier beantwortet (302 bzw. 404) und beendet.
	 *
	 * @param bool $parse Weiter mit dem normalen Routing.
	 */
	public static function intercept( $parse ) {
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		// Öffentliche Weiterleitung ohne Zustandsänderung (außer dem anonymen Zähler): Parameter aus der Adresse, nur a (Beitrag) und b (Box-Art, Allowlist) werden gelesen.
		$query = View::request_query( $uri );
		$slug  = self::slug_of( $uri, (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), $query );
		if ( '' === $slug ) {
			return $parse;
		}
		self::no_cache();
		$target = self::target( $slug, $query );
		if ( null === $target ) {
			wp_die(
				esc_html__( 'This link does not exist (any more).', 'affilinode' ),
				esc_html__( 'Link not found', 'affilinode' ),
				array(
					'response'  => 404,
					'link_url'  => esc_url( home_url( '/' ) ),
					'link_text' => esc_html__( 'Go to the home page', 'affilinode' ),
				)
			);
		}
		// Nur die Kopfzeilen, die countable() braucht – einzeln gelesen und bereinigt statt ganz $_SERVER weiterzureichen.
		$server = array();
		foreach ( array( 'REQUEST_METHOD', 'HTTP_USER_AGENT', 'HTTP_SEC_PURPOSE', 'HTTP_PURPOSE', 'HTTP_X_PURPOSE', 'HTTP_X_MOZ' ) as $header ) {
			if ( isset( $_SERVER[ $header ] ) && is_string( $_SERVER[ $header ] ) ) {
				$server[ $header ] = sanitize_text_field( wp_unslash( $_SERVER[ $header ] ) );
			}
		}
		if ( self::countable( $server ) && Ajax::rate_ok() ) {
			self::record( $target['link'], $target['post'] );
		}
		$host = (string) wp_parse_url( $target['url'], PHP_URL_HOST );
		add_filter( 'allowed_redirect_hosts', static fn( $hosts ) => array_merge( (array) $hosts, array( $host ) ) );
		wp_safe_redirect( $target['url'], 302, 'affilinode' );
		exit;
	}

	/** Antwort nie in einen Seiten- oder Proxy-Cache: jeder Klick soll ankommen und zählen. */
	private static function no_cache(): void {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Constant read by page cache plugins (WP Super Cache, W3 Total Cache, WP Rocket …).
		}
		nocache_headers();
		if ( ! headers_sent() ) {
			header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0, private', true );
			header( 'X-Robots-Tag: noindex, nofollow', true );
			header( 'X-LiteSpeed-Cache-Control: no-cache', true );
		}
		do_action( 'litespeed_control_set_nocache', 'affilinode: redirect' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache API hook.
	}

	// ─── Suchmaschinen und Vorab-Laden ───────────────────────────────────────

	/**
	 * robots.txt (virtuell, Filter robots_txt): /go/ für alle Crawler sperren. Eine eigene Gruppe – Crawler fassen
	 * Gruppen mit demselben User-agent zusammen. Eine echte robots.txt-Datei im Webroot ersetzt diesen Filter.
	 *
	 * @param string $output Bisheriger Inhalt.
	 * @param mixed  $public Website für Suchmaschinen sichtbar.
	 */
	public static function robots( $output, $public = true ): string {
		$output = (string) $output;
		if ( ! $public || ! self::enabled() ) {
			return $output;
		}
		$path = rtrim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' ) . '/' . self::PREFIX . '/';
		return rtrim( $output ) . "\n\n# affilinode: own redirects\nUser-agent: *\nDisallow: " . $path . "\n";
	}

	/**
	 * Speculation Rules (WordPress 6.8+): /go/ nie vorab laden. Die Links tragen rel="nofollow" und sind damit
	 * ohnehin ausgenommen – das hier gilt auch für Links anderer Plugins oder Themes auf /go/.
	 *
	 * @param mixed $paths Ausgenommene Pfade.
	 */
	public static function speculation( $paths ): array {
		$paths   = (array) $paths;
		$paths[] = '/' . self::PREFIX . '/*';
		return $paths;
	}

	// ─── Auswertung ──────────────────────────────────────────────────────────

	/**
	 * Klicks der letzten `$days` Tage je Link, meiste zuerst.
	 *
	 * @return array<int, array{id: int, slug: string, shop: string, product: string, clicks: int, posts: int}>
	 */
	public static function totals( int $days, int $limit = 50 ): array {
		if ( ! self::installed() ) {
			return array();
		}
		global $wpdb;
		$since = gmdate( 'Y-m-d', time() - max( 1, $days ) * DAY_IN_SECONDS );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Own tables, aggregated for the statistics page only.
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT l.id, l.slug, l.shop_name, l.product_id, SUM(c.clicks) AS clicks, COUNT(DISTINCT NULLIF(c.post_id, 0)) AS posts FROM %i c JOIN %i l ON l.id = c.link_id WHERE c.day >= %s GROUP BY l.id, l.slug, l.shop_name, l.product_id ORDER BY clicks DESC LIMIT %d', self::clicks_table(), self::table(), $since, max( 1, $limit ) ), ARRAY_A );
		return array_map(
			static fn( $r ) => array(
				'id'      => (int) $r['id'],
				'slug'    => (string) $r['slug'],
				'shop'    => (string) $r['shop_name'],
				'product' => (string) $r['product_id'],
				'clicks'  => (int) $r['clicks'],
				'posts'   => (int) $r['posts'],
			),
			$rows
		);
	}

	/**
	 * Abschnitt „Weiterleitungen“ der Auswertung (StatsPage): Klicks je /go/-Link im gewählten Zeitraum.
	 */
	public static function stats_section( int $days ): void {
		$rows = self::totals( $days );
		if ( ! self::enabled() && ! $rows ) {
			return;
		}
		$sum = array_sum( array_column( $rows, 'clicks' ) );
		?>
		<h2><?php esc_html_e( 'Redirects', 'affilinode' ); ?></h2>
		<p class="description">
			<?php esc_html_e( 'Clicks on your own /go/ links, counted on your server when the visitor is redirected – without bots, link previews and prefetching, as daily totals without IP or cookie. Amazon links are never redirected and do not appear here.', 'affilinode' ); ?>
		</p>
		<?php if ( ! $rows ) : ?>
			<p><?php esc_html_e( 'No figures in this period yet.', 'affilinode' ); ?></p>
		<?php else : ?>
			<p>
				<?php
				/* translators: %s: number of clicks */
				echo esc_html( sprintf( _n( '%s click in total (top links below).', '%s clicks in total (top links below).', $sum, 'affilinode' ), number_format_i18n( $sum ) ) );
				?>
			</p>
			<table class="widefat striped acp-stats__table" style="max-width:48rem">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Link', 'affilinode' ); ?></th>
						<th><?php esc_html_e( 'Shop', 'affilinode' ); ?></th>
						<th class="num"><?php esc_html_e( 'Posts', 'affilinode' ); ?></th>
						<th class="num"><?php esc_html_e( 'Clicks', 'affilinode' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $rows as $acp_row ) : ?>
						<tr>
							<td><code><?php echo esc_html( '/' . self::PREFIX . '/' . $acp_row['slug'] ); ?></code></td>
							<td><?php echo esc_html( $acp_row['shop'] ); ?></td>
							<td class="num"><?php echo esc_html( number_format_i18n( $acp_row['posts'] ) ); ?></td>
							<td class="num"><?php echo esc_html( number_format_i18n( $acp_row['clicks'] ) ); ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>
		<?php
	}
}
