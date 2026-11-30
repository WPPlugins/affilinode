<?php
/**
 * Seiten-Caches leeren (#134): LiteSpeed Cache, WP Rocket, W3 Total Cache, WP Super Cache, WP Fastest Cache,
 * SiteGround Optimizer, Breeze, Nginx Helper und Cloudflare (offizielles Plugin oder eigener API-Token).
 *
 * Anlass: Eine Produktbox blieb für Besucher leer, weil Cloudflare eine Fassung der Seite cachte, in der das Produkt
 * noch unbekannt war. Der Webhook (Webhook.php) markierte nur den Plugin-Cache als abgelaufen – die fertige Seite in
 * den Seiten-Caches blieb, wie sie war.
 *
 * 1. Fundstellen-Index: Je Beitrag die Kennungen aus seinen Shortcodes und Blöcken (PostCheck::placements(), auch die
 *    übernommenen von AAWP, Affiliate Toolkit …) als Post-Meta `_affilinode_ref` (eine Zeile je Kennung: p:<Produkt>,
 *    l:<Liste>, t:<Vergleichstabelle>). Gepflegt beim Speichern, einmalig im Hintergrund für den Bestand und beim
 *    Rendern (Prefetch.php): Dort lernt der Index die zentrale ID hinter asin:/gtin:-Kennungen – nur sie nennt der Webhook.
 * 2. Webhook (product/list/compare_table updated/deleted) → betroffene Beiträge → Warteschlange. Per WP-Cron
 *    asynchron: erst die Produktdaten der Beiträge auffrischen lassen (Prefetch → Hintergrund-Aktualisierung),
 *    zwei Minuten später die Beiträge in allen erkannten Seiten-Caches leeren. Sonst brennte der erste Aufruf nach dem
 *    Leeren wieder die alten (nur als abgelaufen markierten) Daten in den Cache. Reine Preisänderungen
 *    (product.updated) leeren einen Beitrag höchstens einmal pro Stunde.
 * 3. Unbekannte Produkte: Ein Webhook kommt für sie nie – affilinode meldet nur Produkte, die die Site schon einmal
 *    bekommen hat. Deshalb merkt sich das Plugin Beiträge mit fehlenden Produkten („wartend“), fragt alle 10 Minuten
 *    nach (gecachter Abruf, Negativ-Cache 10 Minuten) und leert die Seite, sobald das Produkt da ist.
 *    Bis dahin ist die Seite für Seiten-Caches kurzlebig (5 Minuten, short_lived()).
 *
 * Warum kurzlebig und kein Ajax-Platzhalter wie bei API-Fehlern? Ein Platzhalter bliebe auch bei gelöschten oder
 * vertippten Produkten für immer stehen: reservierte Höhe, ein Nachlade-Request bei jedem Aufruf, kein Inhalt im HTML.
 * Die kurze Cache-Dauer verfällt von selbst, die Seite bleibt vollständig serverseitig, und das aktive Leeren
 * (Punkt 3) wirkt auch bei Caches, die Cache-Control-Köpfe ignorieren (WP Rocket, WP Super Cache …). Für Produkte,
 * die schon länger als 7 Tage fehlen, entfällt die kurze Dauer – sie kommen erfahrungsgemäß nicht mehr.
 *
 * Multisite: Index, Warteschlange und Cron laufen je Blog; geleert werden die Adressen des jeweiligen Blogs, die
 * Cloudflare-Zone wird je Host ermittelt.
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class PageCache {

	/** Zustand (ohne Autoload): Warteschlange, wartende Beiträge, letzter Purge, Cloudflare-Zonen. */
	public const OPTION        = 'affilinode_page_cache';
	public const META          = '_affilinode_ref';
	public const PURGE_HOOK    = 'affilinode_page_cache_purge';
	public const CHECK_HOOK    = 'affilinode_page_cache_check';
	public const BACKFILL_HOOK = 'affilinode_page_cache_backfill';
	public const ACTION        = 'affilinode_page_cache';

	/** Version des Index – steigt, wenn sich das Format ändert (dann neuer Durchlauf über den Bestand). */
	public const INDEX_VERSION = 1;
	/** Cache-Dauer einer Seite mit fehlenden Produkten (Sekunden). */
	public const SHORT_TTL = 300;
	/** Abstand zwischen Auffrischen der Produktdaten und Leeren der Seite. */
	public const WARM_DELAY = 120;
	/** Ein Beitrag wird wegen reiner Produktänderungen höchstens so oft geleert. */
	public const PRODUCT_INTERVAL = 3600;
	/** Wartende Beiträge: Abstand der Nachfrage und Höchstalter. */
	public const CHECK_INTERVAL = 600;
	public const PENDING_MAX_AGE = 7 * 86400;
	/** Beiträge je Cron-Lauf, Kennungen je Beitrag, Beiträge je Index-Schritt. */
	public const BATCH     = 100;
	public const REFS_MAX  = 200;
	public const INDEX_STEP = 100;
	/** Cloudflare: URLs je Aufruf (Free/Pro/Business: 30) und Aufrufe je Lauf; Pause nach HTTP 429. */
	public const CF_CHUNK   = 30;
	public const CF_CALLS   = 10;
	public const CF_BACKOFF = 300;
	public const CF_API     = 'https://api.cloudflare.com/client/v4';

	/** @var callable|null Ersatz für Repository::products() – nur Tests. */
	public static $products = null;
	/** @var callable|null Ersatz für wp_remote_request() (Cloudflare-API) – nur Tests. */
	public static $http = null;
	/** @var callable|null Ersatz für das Auffrischen vor dem Leeren (Prefetch) – nur Tests. */
	public static $warm = null;

	/** Schon als kurzlebig markiert (einmal je Aufruf). */
	private static bool $short = false;

	/** @var string[] Gesendete Köpfe – nur Tests. */
	public static array $sent = array();

	/** Eingeschaltet – und in WordPress (bin/preview.php und die Selbsttests rendern ohne). */
	public static function enabled(): bool {
		return function_exists( 'update_option' ) && function_exists( 'do_action' ) && (bool) Settings::get( 'page_cache_purge' );
	}

	public static function register_hooks(): void {
		add_action( 'affilinode_webhook', array( self::class, 'webhook' ), 10, 2 );
		add_action( self::PURGE_HOOK, array( self::class, 'flush' ) );
		add_action( self::CHECK_HOOK, array( self::class, 'check_pending' ) );
		add_action( self::BACKFILL_HOOK, array( self::class, 'backfill_step' ) );
		add_action( 'save_post', array( self::class, 'saved' ), 20, 2 );
		add_action( 'init', array( self::class, 'schedule_backfill' ) );
		if ( is_admin() ) {
			add_action( 'admin_post_' . self::ACTION, array( self::class, 'handle_purge' ) );
		}
	}

	// ─── Fundstellen-Index ───────────────────────────────────────────────────────

	/**
	 * Kennungen eines Inhalts als Index-Einträge (p:, l:, t:) – ohne API-Aufruf.
	 *
	 * @return string[]
	 */
	public static function refs_of( string $content, int $post_id ): array {
		if ( ! PostCheck::may_contain( $content ) ) {
			return array();
		}
		return self::refs_of_placements( PostCheck::placements( $content, $post_id ), $post_id );
	}

	/**
	 * @param array<int, array{0: string, 1: array}> $placements Platzierungen (PostCheck::placements()).
	 * @return string[]
	 */
	public static function refs_of_placements( array $placements, int $post_id ): array {
		$refs = array();
		foreach ( $placements as [ $tag, $atts ] ) {
			$defaults = Shortcodes::defaults( $tag );
			$a        = array_intersect_key( (array) $atts, $defaults ) + $defaults;
			$req      = Shortcodes::data_requests( $tag, $a, $post_id );
			$ids      = $req['ids'];
			if ( $req['compare'] ) {
				$ids = array_merge( $ids, (array) $req['compare'][0] );
			}
			foreach ( array( 'history', 'tariffs' ) as $key ) {
				if ( ! empty( $req[ $key ] ) && '' !== (string) $req[ $key ][0] ) {
					$ids[] = (string) $req[ $key ][0];
				}
			}
			// „A vs B“ (#132): die Produkte aus a, b, c bzw. ids
			if ( 'affilinode_versus' === $tag ) {
				$ids = array_merge( $ids, Versus::ids( $a ) );
			}
			// Box mit Produktbezug ohne eigene Abfrage (Alternativen, Kernwerte, Ersatzteile, Gutscheine, Packungen …)
			foreach ( array( 'id', 'product' ) as $key ) {
				if ( ! $req['ids'] && ! $req['list'] && isset( $a[ $key ] ) && in_array( $tag, array( 'affilinode_alternatives', 'affilinode_complements', 'affilinode_glance', 'affilinode_spare_parts', 'affilinode_accessories', 'affilinode_coupons', 'affilinode_software', 'affilinode_support', 'affilinode_buytime', 'affilinode_seals' ), true ) ) {
					$ids = array_merge( $ids, Shortcodes::ids_from( $a, $key ) );
				}
			}
			foreach ( $ids as $id ) {
				$refs[] = 'p:' . $id;
			}
			if ( $req['list'] && '' !== (string) $req['list'][0] ) {
				$refs[] = 'l:' . $req['list'][0];
			}
			if ( isset( $a['table'] ) && '' !== Shortcodes::table_id( (string) $a['table'] ) ) {
				$refs[] = 't:' . Shortcodes::table_id( (string) $a['table'] );
			}
		}
		$refs = array_values( array_unique( array_filter( $refs, static fn( string $ref ): bool => strlen( $ref ) > 2 && strlen( $ref ) <= 120 ) ) );
		return array_slice( $refs, 0, self::REFS_MAX );
	}

	/** @return string[] */
	public static function refs( int $post_id ): array {
		return array_values( array_map( 'strval', (array) get_post_meta( $post_id, self::META, false ) ) );
	}

	/**
	 * Index eines Beitrags setzen. Gibt true zurück, wenn sich etwas geändert hat.
	 *
	 * @param string[] $refs Index-Einträge.
	 */
	public static function store( int $post_id, array $refs ): bool {
		$old = self::refs( $post_id );
		$new = array_values( array_unique( $refs ) );
		sort( $old );
		sort( $new );
		if ( $old === $new ) {
			return false;
		}
		delete_post_meta( $post_id, self::META );
		foreach ( $new as $ref ) {
			add_post_meta( $post_id, self::META, $ref );
		}
		return true;
	}

	/**
	 * Index um Einträge ergänzen (beim Rendern gelernte zentrale IDs) – schreibt nur Neues.
	 *
	 * @param string[] $refs Index-Einträge.
	 */
	public static function learn( int $post_id, array $refs ): void {
		if ( $post_id < 1 || ! $refs ) {
			return;
		}
		$known = self::refs( $post_id );
		$room  = self::REFS_MAX - count( $known );
		foreach ( array_diff( array_unique( $refs ), $known ) as $ref ) {
			if ( $room-- <= 0 ) {
				break;
			}
			add_post_meta( $post_id, self::META, $ref );
		}
	}

	/**
	 * Beiträge, deren Index einen der Einträge enthält.
	 *
	 * @param string[] $refs Index-Einträge.
	 * @return int[]
	 */
	public static function posts_for( array $refs ): array {
		global $wpdb;
		$refs = array_values( array_unique( array_filter( array_map( 'strval', $refs ) ) ) );
		if ( ! $refs || ! isset( $wpdb ) ) {
			return array();
		}
		$out = array();
		foreach ( array_chunk( $refs, 200 ) as $chunk ) {
			$in = implode( ',', array_fill( 0, count( $chunk ), '%s' ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Reverse lookup ID → posts for the webhook; meta_query would join per value. $in holds only placeholders.
			$rows = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT post_id FROM %i WHERE meta_key = %s AND meta_value IN ($in) LIMIT 2000", array_merge( array( $wpdb->postmeta, self::META ), $chunk ) ) );
			$out  = array_merge( $out, array_map( 'intval', (array) $rows ) );
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Beitrag gespeichert: Index nachziehen. Mit eigenem Cloudflare-Token die Adresse dort leeren – die Cache-Plugins
	 * (auch das Cloudflare-Plugin) leeren einen gespeicherten Beitrag selbst, Cloudflare ohne Plugin nicht.
	 *
	 * @param int      $post_id Beitrag.
	 * @param \WP_Post $post    Beitrag.
	 */
	public static function saved( $post_id, $post = null ): void {
		$post_id = (int) $post_id;
		if ( ! is_object( $post ) || ( function_exists( 'wp_is_post_revision' ) && wp_is_post_revision( $post_id ) ) || ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) ) {
			return;
		}
		if ( ! ContentSync::eligible_type( (string) $post->post_type ) ) {
			return;
		}
		$changed = self::store( $post_id, self::refs_of( (string) $post->post_content, $post_id ) );
		if ( $changed && self::enabled() && 'publish' === (string) $post->post_status && '' !== self::cloudflare_token() ) {
			$url = (string) get_permalink( $post_id );
			if ( '' !== $url ) {
				$state         = self::state();
				$state['urls'] = self::merge_urls( $state['urls'], array( $url ) );
				self::save( $state );
				self::schedule( time() + 30 );
			}
		}
	}

	public static function schedule_backfill(): void {
		if ( ! self::enabled() || ! function_exists( 'wp_next_scheduled' ) ) {
			return;
		}
		$index = self::state()['index'];
		if ( (int) ( $index['version'] ?? 0 ) < self::INDEX_VERSION && ! wp_next_scheduled( self::BACKFILL_HOOK ) ) {
			wp_schedule_single_event( time() + 120, self::BACKFILL_HOOK );
		}
	}

	/** Einmaliger Durchlauf über den Bestand, schrittweise (Cron). */
	public static function backfill_step(): void {
		$state = self::state();
		if ( (int) ( $state['index']['version'] ?? 0 ) >= self::INDEX_VERSION ) {
			return;
		}
		$cursor = (int) ( $state['index']['cursor'] ?? 0 );
		$ids    = PostCheck::post_ids( $cursor, self::INDEX_STEP );
		foreach ( $ids as $post_id ) {
			$post = get_post( $post_id );
			if ( $post ) {
				// Gelernte zentrale IDs nicht verwerfen: nur ergänzen
				self::learn( (int) $post_id, self::refs_of( (string) $post->post_content, (int) $post_id ) );
			}
		}
		$state = self::state();
		if ( ! $ids ) {
			$state['index'] = array(
				'version' => self::INDEX_VERSION,
				'cursor'  => 0,
				'done'    => time(),
			);
		} else {
			$state['index']['cursor'] = max( $ids );
			wp_schedule_single_event( time() + 30, self::BACKFILL_HOOK );
		}
		self::save( $state );
	}

	// ─── Rendern: gelernte IDs, fehlende Produkte ────────────────────────────────

	/**
	 * Nach dem gebündelten Laden (Prefetch): zentrale IDs hinter den Kennungen der Beiträge lernen, fehlende
	 * Produkte als wartend vermerken.
	 *
	 * @param array<int, string[]> $owners Beitrag => angefragte Kennungen.
	 * @param array                $result Repository::products().
	 */
	public static function observed( array $owners, array $result ): void {
		if ( ! self::enabled() ) {
			return;
		}
		$products = (array) ( $result['products'] ?? array() );
		$missing  = empty( $result['error'] ) ? array_map( 'strval', (array) ( $result['missing'] ?? array() ) ) : array();
		foreach ( $owners as $post_id => $ids ) {
			$refs = array();
			foreach ( array_unique( $ids ) as $id ) {
				$raw = $products[ $id ] ?? null;
				if ( ! is_array( $raw ) ) {
					continue;
				}
				foreach ( array( (string) ( $raw['id'] ?? '' ), (string) ( $raw['replacement']['product']['id'] ?? '' ) ) as $central ) {
					if ( '' !== $central ) {
						$refs[] = 'p:' . $central;
					}
				}
			}
			self::learn( (int) $post_id, $refs );
			$gone = array_values( array_intersect( array_unique( $ids ), $missing ) );
			if ( $gone ) {
				self::missing( (int) $post_id, $gone );
			}
		}
	}

	/**
	 * Eine Box bleibt für Besucher leer, weil Produkt, Liste oder Tabelle (noch) nicht gefunden wurde
	 * (Shortcodes::missing() ohne API-Fehler): Seite kurzlebig machen, Beitrag als wartend vermerken.
	 *
	 * @param string[] $ids Kennungen (Produkte ohne Präfix bzw. asin:/gtin:/mpn:, list:<ID>, table:<ID>).
	 */
	public static function missing( int $post_id, array $ids ): void {
		if ( ! self::enabled() ) {
			return;
		}
		$ids = array_values( array_unique( array_filter( array_map( 'strval', $ids ), static fn( string $id ): bool => '' !== $id && ! preg_match( '/^(amazon|top|scatter):/', $id ) ) ) );
		if ( ! $ids ) {
			return;
		}
		$now   = time();
		$state = self::state();
		$dirty = false;
		$fresh = false;
		foreach ( $ids as $id ) {
			if ( ! isset( $state['seen'][ $id ] ) ) {
				$state['seen'][ $id ] = $now;
				$dirty                = true;
			}
			$fresh = $fresh || $now - (int) $state['seen'][ $id ] < self::PENDING_MAX_AGE;
		}
		$products = array_values( array_filter( $ids, static fn( string $id ): bool => ! preg_match( '/^(list|table):/', $id ) ) );
		if ( $fresh && $post_id > 0 && $products ) {
			$entry = (array) ( $state['pending'][ $post_id ] ?? array() );
			$merge = array_values( array_unique( array_merge( (array) ( $entry['ids'] ?? array() ), $products ) ) );
			if ( $merge !== ( $entry['ids'] ?? null ) ) {
				$state['pending'][ $post_id ] = array(
					'ids'   => array_slice( $merge, 0, 50 ),
					'since' => (int) ( $entry['since'] ?? $now ),
				);
				$dirty                        = true;
			}
		}
		if ( $dirty ) {
			$state['seen']    = array_slice( $state['seen'], -1000, null, true );
			$state['pending'] = array_slice( $state['pending'], -300, null, true );
			self::save( $state );
			if ( $state['pending'] && function_exists( 'wp_next_scheduled' ) && ! wp_next_scheduled( self::CHECK_HOOK ) ) {
				wp_schedule_single_event( $now + self::CHECK_INTERVAL, self::CHECK_HOOK );
			}
		}
		if ( $fresh ) {
			self::short_lived();
		}
	}

	/**
	 * Die aktuelle Seite für Seiten-Caches kurzlebig machen: LiteSpeed Cache über seine API (wirkt auch, wenn die
	 * Köpfe schon gesendet sind), CDNs und Proxys über Cache-Control/CDN-Cache-Control – sofern noch möglich.
	 * Nicht für angemeldete Nutzer, REST, Ajax, Cron und Admin.
	 */
	public static function short_lived(): void {
		if ( self::$short || ( function_exists( 'is_user_logged_in' ) && is_user_logged_in() ) || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() ) || ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() ) || ( function_exists( 'is_admin' ) && is_admin() ) ) {
			return;
		}
		self::$short = true;
		$ttl         = max( 60, (int) Hooks::filter( 'short_cache_ttl', self::SHORT_TTL ) );
		do_action( 'litespeed_control_set_ttl', $ttl ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache API hook.
		if ( headers_sent() ) {
			return;
		}
		$software = isset( $_SERVER['SERVER_SOFTWARE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ) : '';
		foreach ( self::short_headers( headers_list(), defined( 'LSCWP_V' ), str_contains( strtolower( $software ), 'litespeed' ), $ttl ) as $line ) {
			header( $line );
			self::$sent[] = $line;
		}
	}

	/**
	 * Köpfe für eine kurzlebige Seite (reine Funktion, testbar). Steht schon ein Cache-Control mit no-store,
	 * no-cache oder private (z. B. nocache_headers()), bleibt alles unverändert. Den LiteSpeed-Kopf setzt das
	 * LiteSpeed-Cache-Plugin selbst (litespeed_control_set_ttl); ohne Plugin nur auf einem LiteSpeed-Server.
	 *
	 * @param string[] $sent Bisherige Köpfe (headers_list()).
	 * @return string[]
	 */
	public static function short_headers( array $sent, bool $lscwp, bool $litespeed_server, int $ttl ): array {
		foreach ( $sent as $line ) {
			if ( preg_match( '/^cache-control:.*\b(no-store|no-cache|private)\b/i', (string) $line ) ) {
				return array();
			}
		}
		$out = array(
			'Cache-Control: public, max-age=0, s-maxage=' . $ttl,
			'CDN-Cache-Control: max-age=' . $ttl,
			'Cloudflare-CDN-Cache-Control: max-age=' . $ttl,
		);
		if ( ! $lscwp && $litespeed_server ) {
			$out[] = 'X-LiteSpeed-Cache-Control: public,max-age=' . $ttl;
		}
		return $out;
	}

	/** Wartende Beiträge prüfen: Produkt inzwischen da → Seite leeren (Cron, alle 10 Minuten). */
	public static function check_pending(): void {
		if ( ! self::enabled() ) {
			return;
		}
		$now    = time();
		$state  = self::state();
		$found  = array();
		$checks = 0;
		foreach ( $state['pending'] as $post_id => $entry ) {
			$post_id = (int) $post_id;
			if ( $now - (int) ( $entry['since'] ?? 0 ) > self::PENDING_MAX_AGE || 'publish' !== get_post_status( $post_id ) ) {
				unset( $state['pending'][ $post_id ] );
				continue;
			}
			if ( ++$checks > self::BATCH ) {
				break;
			}
			$ids    = array_map( 'strval', (array) ( $entry['ids'] ?? array() ) );
			$scope  = I18n::scope( $post_id );
			$result = self::$products ? ( self::$products )( $ids, $scope['locale'], $scope['country'] ) : Plugin::instance()->repository()->products( $ids, $scope['locale'], $scope['country'] );
			$here   = array_values( array_intersect( $ids, array_keys( (array) ( $result['products'] ?? array() ) ) ) );
			if ( ! $here ) {
				continue;
			}
			self::observed( array( $post_id => $here ), $result );
			$rest = array_values( array_diff( $ids, $here ) );
			if ( $rest ) {
				$state['pending'][ $post_id ]['ids'] = $rest;
			} else {
				unset( $state['pending'][ $post_id ] );
			}
			foreach ( $here as $id ) {
				unset( $state['seen'][ $id ] );
			}
			$found[] = $post_id;
		}
		self::save( $state );
		if ( $found ) {
			// Die Daten sind gerade frisch geladen – kein Auffrischen nötig.
			self::enqueue( $found, 0, true );
		}
		if ( self::state()['pending'] && ! wp_next_scheduled( self::CHECK_HOOK ) ) {
			wp_schedule_single_event( $now + self::CHECK_INTERVAL, self::CHECK_HOOK );
		}
	}

	// ─── Webhook und Warteschlange ───────────────────────────────────────────────

	/**
	 * Nach einem Webhook (Hooks::action( 'webhook' ) in Webhook.php): betroffene Beiträge vormerken.
	 *
	 * @param string   $event Event-Name.
	 * @param string[] $ids   IDs.
	 */
	public static function webhook( $event, $ids ): void {
		$event  = (string) $event;
		$prefix = match ( true ) {
			str_starts_with( $event, 'product.' ) => 'p:',
			str_starts_with( $event, 'list.' ) => 'l:',
			str_starts_with( $event, 'compare_table.' ) => 't:',
			default => '',
		};
		if ( '' === $prefix || ! self::enabled() ) {
			return;
		}
		$refs  = array_map( static fn( $id ): string => $prefix . $id, array_map( 'strval', (array) $ids ) );
		$posts = self::posts_for( $refs );
		if ( ! $posts ) {
			return;
		}
		// Wartende Beiträge sofort, reine Produktänderungen höchstens stündlich je Beitrag
		$pending = self::state()['pending'];
		$now     = array_values( array_filter( $posts, static fn( int $id ): bool => isset( $pending[ $id ] ) ) );
		$later   = array_values( array_diff( $posts, $now ) );
		if ( $now ) {
			self::enqueue( $now, 0 );
		}
		if ( $later ) {
			self::enqueue( $later, 'product.updated' === $event ? (int) Hooks::filter( 'page_cache_interval', self::PRODUCT_INTERVAL ) : 0 );
		}
	}

	/**
	 * Beiträge zum Leeren vormerken.
	 *
	 * @param int[] $post_ids     Beiträge.
	 * @param int   $min_interval Frühestens so lange nach dem letzten Leeren desselben Beitrags.
	 * @param bool  $warm         Schon frisch geladen: ohne Auffrischen, gleich leeren.
	 */
	public static function enqueue( array $post_ids, int $min_interval = 0, bool $warm = false ): void {
		$now   = time();
		$state = self::state();
		foreach ( array_unique( array_map( 'intval', $post_ids ) ) as $post_id ) {
			if ( $post_id < 1 ) {
				continue;
			}
			$due   = max( $now + 15, (int) ( $state['purged'][ $post_id ] ?? 0 ) + $min_interval );
			$entry = $state['queue'][ $post_id ] ?? null;
			if ( is_array( $entry ) && (int) $entry['due'] <= $due ) {
				continue;
			}
			$state['queue'][ $post_id ] = array(
				'due'  => $due,
				'warm' => $warm,
			);
		}
		if ( count( $state['queue'] ) > 5000 ) {
			$state['queue'] = array_slice( $state['queue'], -5000, null, true );
		}
		self::save( $state );
		self::schedule( self::next_due( $state ) );
	}

	/** Cron: fällige Beiträge auffrischen bzw. leeren, Cloudflare-URLs abarbeiten, nächsten Lauf planen. */
	public static function flush(): void {
		$now   = time();
		$state = self::state();
		$warm  = array();
		$purge = array();
		foreach ( $state['queue'] as $post_id => $entry ) {
			if ( (int) $entry['due'] > $now ) {
				continue;
			}
			if ( count( $warm ) + count( $purge ) >= self::BATCH ) {
				break;
			}
			if ( empty( $entry['warm'] ) ) {
				$warm[]                     = (int) $post_id;
				$state['queue'][ $post_id ] = array(
					'due'  => $now + self::WARM_DELAY,
					'warm' => true,
				);
			} else {
				$purge[] = (int) $post_id;
				unset( $state['queue'][ $post_id ] );
			}
		}
		self::save( $state );
		if ( $warm ) {
			self::warm( $warm );
		}
		if ( $purge ) {
			self::purge_posts( $purge );
		}
		self::process_cloudflare();
		$state = self::state();
		$next  = self::next_due( $state );
		if ( $state['urls'] ) {
			$next = min( $next ?: PHP_INT_MAX, max( $now + 60, (int) $state['cf_backoff'] ) );
		}
		self::schedule( $next );
	}

	/**
	 * Produktdaten der Beiträge auffrischen lassen (wie beim Aufruf der Seite: abgelaufene Einträge werden im
	 * Hintergrund neu geladen), bevor die Seiten geleert werden.
	 *
	 * @param int[] $post_ids Beiträge.
	 */
	private static function warm( array $post_ids ): void {
		if ( self::$warm ) {
			( self::$warm )( $post_ids );
			return;
		}
		$posts = array_values( array_filter( array_map( 'get_post', $post_ids ) ) );
		if ( $posts ) {
			( new Prefetch( Plugin::instance()->shortcodes() ) )->collect( $posts );
		}
	}

	/**
	 * Beiträge in allen erkannten Seiten-Caches leeren.
	 *
	 * @param int[] $post_ids Beiträge.
	 */
	public static function purge_posts( array $post_ids ): void {
		$now    = time();
		$posts  = array();
		$urls   = array();
		$errors = array();
		foreach ( array_unique( $post_ids ) as $post_id ) {
			if ( 'publish' !== get_post_status( $post_id ) ) {
				continue;
			}
			$url = (string) get_permalink( $post_id );
			if ( '' !== $url ) {
				$posts[] = (int) $post_id;
				$urls[]  = $url;
			}
		}
		if ( ! $posts ) {
			return;
		}
		$layers = self::layers();
		foreach ( $layers as $layer ) {
			try {
				self::purge_layer( $layer, $posts, $urls );
			} catch ( \Throwable $e ) {
				$errors[] = $layer . ': ' . $e->getMessage();
			}
		}
		/**
		 * Nach dem Leeren von Beiträgen – für eigene Cache-Schichten (Varnish, CDN …).
		 *
		 * @param string[] $urls     Adressen.
		 * @param int[]    $post_ids Beiträge.
		 */
		Hooks::action( 'purge_urls', $urls, $posts );

		$state = self::state();
		foreach ( $posts as $post_id ) {
			unset( $state['purged'][ $post_id ] );
			$state['purged'][ $post_id ] = $now;
		}
		$state['purged'] = array_slice( $state['purged'], -2000, null, true );
		$state['last']   = array(
			'at'     => $now,
			'posts'  => count( $posts ),
			'layers' => $layers,
			'manual' => false,
		);
		if ( $errors ) {
			$state['error'] = array(
				'at'      => $now,
				'message' => implode( '; ', $errors ),
			);
		}
		self::save( $state );
	}

	/**
	 * Eine Schicht leeren.
	 *
	 * @param int[]    $posts Beiträge.
	 * @param string[] $urls  Ihre Adressen.
	 */
	private static function purge_layer( string $layer, array $posts, array $urls ): void {
		switch ( $layer ) {
			case 'litespeed':
				foreach ( $posts as $post_id ) {
					do_action( 'litespeed_purge_post', $post_id ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache API hook.
				}
				return;
			case 'wp_rocket':
				foreach ( $posts as $post_id ) {
					rocket_clean_post( $post_id );
				}
				return;
			case 'w3tc':
				foreach ( $posts as $post_id ) {
					w3tc_flush_post( $post_id );
				}
				return;
			case 'wp_super_cache':
				foreach ( $posts as $post_id ) {
					wpsc_delete_post_cache( $post_id );
				}
				return;
			case 'wp_fastest_cache':
				foreach ( $posts as $post_id ) {
					if ( function_exists( 'wpfc_clear_post_cache_by_id' ) ) {
						wpfc_clear_post_cache_by_id( $post_id );
					} else {
						do_action( 'wpfc_clear_post_cache_by_id', false, $post_id ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WP Fastest Cache API hook.
					}
				}
				return;
			case 'siteground':
				foreach ( $urls as $url ) {
					sg_cachepress_purge_cache( $url );
				}
				return;
			case 'breeze':
				// Breeze hat keine öffentliche Schnittstelle je Adresse: einmal den Cache der Site leeren.
				do_action( 'breeze_clear_all_cache' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Breeze API hook.
				return;
			case 'nginx_helper':
				foreach ( $urls as $url ) {
					$GLOBALS['nginx_purger']->purge_url( $url );
				}
				return;
			case 'cloudflare_plugin':
				$hooks = new \CF\WordPress\Hooks();
				foreach ( $posts as $post_id ) {
					$hooks->purgeCacheByRelevantURLs( $post_id );
				}
				return;
			case 'cloudflare_api':
				$state         = self::state();
				$state['urls'] = self::merge_urls( $state['urls'], $urls );
				self::save( $state );
				return;
		}
	}

	/**
	 * Erkannte Cache-Schichten dieser Site (Schlüssel). Cloudflare über den eigenen Token ersetzt das Plugin.
	 *
	 * @return string[]
	 */
	public static function layers(): array {
		$layers = array();
		if ( defined( 'LSCWP_V' ) ) {
			$layers[] = 'litespeed';
		}
		if ( function_exists( 'rocket_clean_post' ) ) {
			$layers[] = 'wp_rocket';
		}
		if ( function_exists( 'w3tc_flush_post' ) ) {
			$layers[] = 'w3tc';
		}
		if ( function_exists( 'wpsc_delete_post_cache' ) ) {
			$layers[] = 'wp_super_cache';
		}
		if ( function_exists( 'wpfc_clear_post_cache_by_id' ) || class_exists( 'WpFastestCache', false ) ) {
			$layers[] = 'wp_fastest_cache';
		}
		if ( function_exists( 'sg_cachepress_purge_cache' ) ) {
			$layers[] = 'siteground';
		}
		if ( defined( 'BREEZE_VERSION' ) ) {
			$layers[] = 'breeze';
		}
		if ( isset( $GLOBALS['nginx_purger'] ) && is_object( $GLOBALS['nginx_purger'] ) && method_exists( $GLOBALS['nginx_purger'], 'purge_url' ) ) {
			$layers[] = 'nginx_helper';
		}
		if ( '' !== self::cloudflare_token() ) {
			$layers[] = 'cloudflare_api';
		} elseif ( class_exists( '\CF\WordPress\Hooks' ) ) {
			$layers[] = 'cloudflare_plugin';
		}
		return (array) Hooks::filter( 'page_cache_layers', $layers );
	}

	/** Anzeigenamen der Schichten. */
	public static function label( string $layer ): string {
		return match ( $layer ) {
			'litespeed' => 'LiteSpeed Cache',
			'wp_rocket' => 'WP Rocket',
			'w3tc' => 'W3 Total Cache',
			'wp_super_cache' => 'WP Super Cache',
			'wp_fastest_cache' => 'WP Fastest Cache',
			'siteground' => 'SiteGround Optimizer',
			'breeze' => 'Breeze',
			'nginx_helper' => 'Nginx Helper',
			'cloudflare_plugin' => __( 'Cloudflare (plugin)', 'affilinode' ),
			'cloudflare_api' => __( 'Cloudflare (API token)', 'affilinode' ),
			default => $layer,
		};
	}

	/**
	 * Alle Seiten-Caches dieser Site leeren (Knopf in den Einstellungen). Die Cache-Plugins leeren ihren ganzen
	 * Cache der Site; Cloudflare leert die Adressen der Beiträge mit Boxen und die Startseite – ein „alles leeren“
	 * träfe die ganze Zone, in Multisite also auch andere Sites.
	 */
	public static function purge_site(): void {
		$layers = self::layers();
		$errors = array();
		$posts  = self::posts_with_boxes( 2000 );
		foreach ( $layers as $layer ) {
			try {
				switch ( $layer ) {
					case 'litespeed':
						do_action( 'litespeed_purge_all' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache API hook.
						break;
					case 'wp_rocket':
						if ( function_exists( 'rocket_clean_domain' ) ) {
							rocket_clean_domain();
						}
						break;
					case 'w3tc':
						if ( function_exists( 'w3tc_flush_all' ) ) {
							w3tc_flush_all();
						}
						break;
					case 'wp_super_cache':
						if ( function_exists( 'wp_cache_clear_cache' ) ) {
							wp_cache_clear_cache( function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 0 );
						}
						break;
					case 'wp_fastest_cache':
						if ( function_exists( 'wpfc_clear_all_cache' ) ) {
							wpfc_clear_all_cache( true );
						} else {
							do_action( 'wpfc_clear_all_cache' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WP Fastest Cache API hook.
						}
						break;
					case 'siteground':
						sg_cachepress_purge_cache();
						break;
					case 'breeze':
						do_action( 'breeze_clear_all_cache' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Breeze API hook.
						break;
					case 'nginx_helper':
						do_action( 'rt_nginx_helper_purge_all' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Nginx Helper API hook.
						break;
					case 'cloudflare_plugin':
						$hooks = new \CF\WordPress\Hooks();
						if ( ! is_multisite() ) {
							$hooks->purgeCacheEverything();
						} else {
							foreach ( array_slice( $posts, 0, 100 ) as $post_id ) {
								$hooks->purgeCacheByRelevantURLs( $post_id );
							}
						}
						break;
					case 'cloudflare_api':
						$urls          = array_merge( array( (string) home_url( '/' ) ), array_filter( array_map( static fn( int $id ): string => (string) get_permalink( $id ), $posts ) ) );
						$state         = self::state();
						$state['urls'] = self::merge_urls( $state['urls'], $urls );
						self::save( $state );
						break;
				}
			} catch ( \Throwable $e ) {
				$errors[] = $layer . ': ' . $e->getMessage();
			}
		}
		Hooks::action( 'purge_site', $layers );
		$state          = self::state();
		$state['queue'] = array();
		$state['last']  = array(
			'at'     => time(),
			'posts'  => count( $posts ),
			'layers' => $layers,
			'manual' => true,
		);
		$state['error'] = $errors ? array(
			'at'      => time(),
			'message' => implode( '; ', $errors ),
		) : $state['error'];
		self::save( $state );
		self::process_cloudflare();
		if ( self::state()['urls'] ) {
			self::schedule( time() + 60 );
		}
	}

	/**
	 * Veröffentlichte Beiträge mit Index-Einträgen.
	 *
	 * @return int[]
	 */
	public static function posts_with_boxes( int $limit ): array {
		global $wpdb;
		if ( ! isset( $wpdb ) ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Manual purge in the settings, once per click.
		$rows = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT m.post_id FROM %i m JOIN %i p ON p.ID = m.post_id WHERE m.meta_key = %s AND p.post_status = 'publish' ORDER BY m.post_id DESC LIMIT %d", $wpdb->postmeta, $wpdb->posts, self::META, $limit ) );
		return array_map( 'intval', (array) $rows );
	}

	// ─── Cloudflare-API ──────────────────────────────────────────────────────────

	public static function cloudflare_token(): string {
		return Settings::decrypt( (string) Settings::get( 'cloudflare_token' ) );
	}

	/**
	 * URL-Warteschlange für Cloudflare abarbeiten: je Host die Zone (automatisch über die Domain), je Aufruf höchstens
	 * 30 Adressen, höchstens 10 Aufrufe je Lauf; nach HTTP 429 fünf Minuten Pause.
	 */
	public static function process_cloudflare(): void {
		$token = self::cloudflare_token();
		$state = self::state();
		if ( '' === $token || ! $state['urls'] ) {
			if ( '' === $token && $state['urls'] ) {
				$state['urls'] = array();
				self::save( $state );
			}
			return;
		}
		if ( (int) $state['cf_backoff'] > time() ) {
			return;
		}
		$urls  = $state['urls'];
		$calls = 0;
		$done  = array();
		$error = '';
		$hosts = array();
		foreach ( $urls as $url ) {
			$hosts[ strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ) ][] = $url;
		}
		foreach ( $hosts as $host => $list ) {
			$zone = self::zone( $host, $token, $state );
			if ( null === $zone ) {
				$error = __( 'Cloudflare is not reachable right now – trying again shortly.', 'affilinode' );
				continue; // Adressen bleiben in der Warteschlange.
			}
			if ( '' === $zone ) {
				$done  = array_merge( $done, $list );
				$error = sprintf( /* translators: %s: host name */ __( 'No Cloudflare zone found for %s (token needs Zone:Read and Cache Purge).', 'affilinode' ), $host );
				continue;
			}
			foreach ( array_chunk( $list, self::CF_CHUNK ) as $chunk ) {
				if ( $calls++ >= self::CF_CALLS ) {
					break 2;
				}
				$response = self::cf_request( 'POST', '/zones/' . rawurlencode( $zone ) . '/purge_cache', $token, array( 'files' => array_values( $chunk ) ) );
				if ( 429 === $response['code'] ) {
					$state['cf_backoff'] = time() + self::CF_BACKOFF;
					$error               = __( 'Cloudflare rate limit reached – continuing in 5 minutes.', 'affilinode' );
					break 2;
				}
				$done = array_merge( $done, $chunk );
				if ( empty( $response['data']['success'] ) ) {
					$error = sprintf( /* translators: %s: error message of Cloudflare */ __( 'Cloudflare: %s', 'affilinode' ), self::cf_error( $response ) );
				} else {
					$state['cf_last'] = array(
						'at'   => time(),
						'urls' => count( $chunk ),
					);
				}
			}
		}
		$state['urls'] = array_values( array_diff( $urls, $done ) );
		if ( '' !== $error ) {
			$state['error'] = array(
				'at'      => time(),
				'message' => $error,
			);
		}
		self::save( $state );
	}

	/**
	 * Zone-ID für einen Host: erst der Host, dann die übergeordneten Domains (www.blog.example → blog.example).
	 * Gemerkt einen Tag, „nicht gefunden“ eine Stunde. null = Cloudflare gerade nicht erreichbar (später erneut).
	 *
	 * @param array $state Zustand (wird ergänzt).
	 */
	private static function zone( string $host, string $token, array &$state ): ?string {
		$known = $state['zones'][ $host ] ?? null;
		if ( is_array( $known ) && time() - (int) $known['at'] < ( '' === $known['id'] ? 3600 : 86400 ) ) {
			return (string) $known['id'];
		}
		$id     = '';
		$labels = explode( '.', $host );
		while ( count( $labels ) >= 2 && '' === $id ) {
			$response = self::cf_request( 'GET', '/zones?per_page=1&name=' . rawurlencode( implode( '.', $labels ) ), $token );
			if ( 429 === $response['code'] || ( $response['code'] >= 500 || 0 === $response['code'] ) ) {
				return null; // Später erneut, nichts merken.
			}
			$id = (string) ( $response['data']['result'][0]['id'] ?? '' );
			array_shift( $labels );
		}
		$state['zones'][ $host ] = array(
			'id' => preg_match( '/^[a-f0-9]{32}$/', $id ) ? $id : '',
			'at' => time(),
		);
		return (string) $state['zones'][ $host ]['id'];
	}

	/**
	 * @param array|null $body JSON-Body.
	 * @return array{code: int, data: ?array}
	 */
	private static function cf_request( string $method, string $path, string $token, ?array $body = null ): array {
		$args = array(
			'method'  => $method,
			'timeout' => 10,
			'headers' => array(
				'Authorization' => 'Bearer ' . $token,
				'Content-Type'  => 'application/json',
			),
		);
		if ( null !== $body ) {
			$args['body'] = (string) wp_json_encode( $body );
		}
		$response = self::$http ? ( self::$http )( self::CF_API . $path, $args ) : wp_remote_request( self::CF_API . $path, $args );
		if ( is_wp_error( $response ) ) {
			return array(
				'code' => 0,
				'data' => null,
			);
		}
		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		return array(
			'code' => (int) wp_remote_retrieve_response_code( $response ),
			'data' => is_array( $data ) ? $data : null,
		);
	}

	/**
	 * @param array{code: int, data: ?array} $response Antwort.
	 */
	private static function cf_error( array $response ): string {
		$message = (string) ( $response['data']['errors'][0]['message'] ?? '' );
		return '' !== $message ? sanitize_text_field( $message ) : 'HTTP ' . $response['code'];
	}

	/**
	 * @param string[] $queue Bisherige Adressen.
	 * @param string[] $urls  Neue Adressen.
	 * @return string[]
	 */
	private static function merge_urls( array $queue, array $urls ): array {
		$queue = array_values( array_unique( array_merge( $queue, array_filter( $urls, static fn( string $url ): bool => (bool) preg_match( '#^https?://#i', $url ) ) ) ) );
		return array_slice( $queue, -2000 );
	}

	// ─── Zustand, Planung ────────────────────────────────────────────────────────

	/** @return array{queue: array, urls: string[], purged: array, pending: array, seen: array, last: array, error: array, zones: array, cf_backoff: int, cf_last: array, index: array} */
	public static function state(): array {
		$state = get_option( self::OPTION, array() );
		$state = is_array( $state ) ? $state : array();
		foreach ( array( 'queue', 'urls', 'purged', 'pending', 'seen', 'last', 'error', 'zones', 'cf_last', 'index' ) as $key ) {
			$state[ $key ] = is_array( $state[ $key ] ?? null ) ? $state[ $key ] : array();
		}
		$state['cf_backoff'] = (int) ( $state['cf_backoff'] ?? 0 );
		return $state;
	}

	/**
	 * @param array $state Zustand.
	 */
	private static function save( array $state ): void {
		update_option( self::OPTION, $state, false );
	}

	/**
	 * @param array $state Zustand.
	 */
	private static function next_due( array $state ): int {
		$due = array_map( static fn( $entry ): int => (int) ( $entry['due'] ?? 0 ), $state['queue'] );
		return $due ? min( $due ) : 0;
	}

	/** Purge-Lauf planen (nur früher, nie später als ein schon geplanter). */
	private static function schedule( int $at ): void {
		if ( $at <= 0 || ! function_exists( 'wp_next_scheduled' ) ) {
			return;
		}
		$next = wp_next_scheduled( self::PURGE_HOOK );
		if ( $next && $next <= $at ) {
			return;
		}
		if ( $next ) {
			wp_clear_scheduled_hook( self::PURGE_HOOK );
		}
		wp_schedule_single_event( $at, self::PURGE_HOOK );
	}

	// ─── Admin ───────────────────────────────────────────────────────────────────

	public static function handle_purge(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'affilinode' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::ACTION );
		self::purge_site();
		wp_safe_redirect( admin_url( 'admin.php?page=' . Admin::SLUG ) . '#acp-sec-cache' );
		exit;
	}

	/**
	 * Stand in den Einstellungen (Abschnitt „Cache & Performance“).
	 *
	 * @param string $form Formular des Knopfs (id), außerhalb des Einstellungsformulars.
	 */
	public static function print_status( string $form ): void {
		$state  = self::state();
		$layers = self::layers();
		$format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		?>
		<h3><?php esc_html_e( 'Page caches', 'affilinode' ); ?></h3>
		<div class="acp-sync">
			<p class="description">
				<?php
				if ( $layers ) {
					/* translators: %s: list of cache plugins */
					echo esc_html( sprintf( __( 'Detected: %s', 'affilinode' ), implode( ', ', array_map( array( self::class, 'label' ), $layers ) ) ) );
				} else {
					esc_html_e( 'No page cache plugin detected. Behind Cloudflare without its plugin, enter an API token above.', 'affilinode' );
				}
				if ( ! self::enabled() ) {
					echo '<br>';
					esc_html_e( 'Clearing after product changes is switched off.', 'affilinode' );
				}
				if ( ! empty( $state['last']['at'] ) ) {
					echo '<br>';
					/* translators: 1: date and time, 2: number of posts */
					echo esc_html( sprintf( __( 'Last cleared: %1$s – %2$s posts', 'affilinode' ), wp_date( $format, (int) $state['last']['at'] ), number_format_i18n( (int) $state['last']['posts'] ) ) );
					if ( ! empty( $state['last']['manual'] ) ) {
						echo ' ' . esc_html__( '(by hand)', 'affilinode' );
					}
				}
				if ( $state['queue'] || $state['urls'] ) {
					echo '<br>';
					/* translators: 1: number of posts, 2: number of addresses */
					echo esc_html( sprintf( __( 'Waiting: %1$s posts, %2$s Cloudflare addresses', 'affilinode' ), number_format_i18n( count( $state['queue'] ) ), number_format_i18n( count( $state['urls'] ) ) ) );
				}
				if ( $state['pending'] ) {
					echo '<br>';
					/* translators: %s: number of posts */
					echo esc_html( sprintf( __( 'Posts with boxes of products not found yet: %s – cleared as soon as the product is there.', 'affilinode' ), number_format_i18n( count( $state['pending'] ) ) ) );
				}
				if ( (int) ( $state['index']['version'] ?? 0 ) < self::INDEX_VERSION && self::enabled() ) {
					echo '<br>';
					esc_html_e( 'The index of posts with boxes is being built in the background.', 'affilinode' );
				}
				if ( ! empty( $state['error']['message'] ) ) {
					/* translators: 1: date and time, 2: error message */
					echo '<br><strong>' . esc_html( sprintf( __( 'Last error (%1$s): %2$s', 'affilinode' ), wp_date( $format, (int) $state['error']['at'] ), (string) $state['error']['message'] ) ) . '</strong>';
				}
				?>
			</p>
			<p><button type="submit" class="button" form="<?php echo esc_attr( $form ); ?>"><?php esc_html_e( 'Clear page caches now', 'affilinode' ); ?></button></p>
		</div>
		<?php
	}

	/** Eigenes Formular für den Knopf – außerhalb des Einstellungsformulars. */
	public static function print_form( string $id ): void {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="<?php echo esc_attr( $id ); ?>" hidden>
			<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>">
			<?php wp_nonce_field( self::ACTION, '_wpnonce', true ); ?>
		</form>
		<?php
	}
}
