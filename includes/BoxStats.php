<?php
/**
 * Klickstatistik je Box-Art und Titelvariante (um zu sehen, ob Vergleichstabellen
 * oder Karten besser laufen, und ob der ausführliche Titel mehr Klicks bringt als der kurze).
 *
 * Wie der A/B-Test (AbTest.php): gezählt werden sichtbare Buttons (einmal je Button, sobald er zur Hälfte im
 * Bild war) und Klicks darauf, als Tagessummen je Box-Art und Titel in {prefix}affilinode_box_stats. Kein Cookie,
 * keine IP, keine Kennung – also keine Einwilligung nötig. Abschaltbar unter Einstellungen → Darstellung.
 *
 * Zusätzlich je Beitrag und Box-Art in {prefix}affilinode_post_stats (Schema 2: „welcher
 * Beitrag bringt Provision, welche Box läuft schwach“). Die Beitrags-ID ist die der Seite, nicht des Lesers.
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class BoxStats {

	private const SCHEMA_OPTION = 'affilinode_box_stats_db';
	private const SCHEMA        = 2;

	/** Bekannte Darstellungen (ctx['template']); alles andere zählt als „other“. */
	public const KINDS = array( 'box', 'card', 'compact', 'horizontal', 'grid', 'rows', 'list', 'compare', 'offers', 'button', 'price-history', 'spare-parts', 'accessories', 'picker', 'deals', 'tariffs', 'link', 'field', 'autolink', 'widget', 'search', 'advisor', 'compat', 'alternatives', 'complements', 'top', 'glance', 'scatter', 'energy', 'coupons', 'packs', 'versus', 'banner', 'look', 'packing', 'trip-plan' );

	/** Höchstwerte je Meldung und Art – schützt die Summen vor Unsinn. */
	private const MAX_VIEWS  = 60;
	private const MAX_CLICKS = 10;

	public static function enabled(): bool {
		return (bool) Settings::get( 'box_stats' );
	}

	public static function register_hooks(): void {
		add_action( 'rest_api_init', array( self::class, 'routes' ) );
	}

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'affilinode_box_stats';
	}

	public static function post_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'affilinode_post_stats';
	}

	public static function install(): void {
		if ( (int) get_option( self::SCHEMA_OPTION ) === self::SCHEMA ) {
			return;
		}
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table   = self::table();
		$collate = $wpdb->get_charset_collate();
		dbDelta(
			"CREATE TABLE {$table} (
				day date NOT NULL,
				kind varchar(20) NOT NULL,
				title varchar(10) NOT NULL,
				views bigint(20) unsigned NOT NULL DEFAULT 0,
				clicks bigint(20) unsigned NOT NULL DEFAULT 0,
				PRIMARY KEY  (day,kind,title)
			) {$collate}"
		);
		$posts = self::post_table();
		dbDelta(
			"CREATE TABLE {$posts} (
				day date NOT NULL,
				post_id bigint(20) unsigned NOT NULL,
				kind varchar(20) NOT NULL,
				views bigint(20) unsigned NOT NULL DEFAULT 0,
				clicks bigint(20) unsigned NOT NULL DEFAULT 0,
				PRIMARY KEY  (day,post_id,kind),
				KEY post_id (post_id)
			) {$collate}"
		);
		update_option( self::SCHEMA_OPTION, self::SCHEMA, true );
	}

	/** Konfiguration für box-stats.js. */
	public static function config(): array {
		return array(
			'url'  => esc_url_raw( rest_url( Rest::NS . '/box-stats' ) ),
			// Beitrag der Seite – für die Zahlen je Beitrag; 0 auf Archiven und der Startseite
			'post' => is_singular() ? (int) get_queried_object_id() : 0,
		);
	}

	public static function routes(): void {
		Rest::route(
			'/box-stats',
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'record' ),
				// Public on purpose: visitors' browsers report anonymous daily view/click counts per box type (no
				// cookie, no IP stored). Pages may be cached, so a nonce would expire. Values are capped, unknown box
				// types count as "other", post IDs must be published posts and requests are rate-limited per IP.
				'permission_callback' => '__return_true',
				'args'                => array(
					// [{k: Art, t: short|detailed, v: Aufrufe, c: Klicks}, …]
					'rows' => array(
						'type'     => 'array',
						'required' => true,
						'maxItems' => 30,
					),
					'post' => array(
						'type'    => 'integer',
						'default' => 0,
					),
				),
			)
		);
		Rest::route(
			'/banner-stats',
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'record_banners' ),
				// Public on purpose like /box-stats: visitors' browsers report anonymous view/click counts per ad banner
				// (banners.js, no cookie, no IP stored). Only banner UUIDs, values capped, requests rate-limited per IP.
				'permission_callback' => '__return_true',
				'args'                => array(
					// [{id: Banner-UUID, v: Aufrufe, c: Klicks}, …]
					'banners' => array(
						'type'     => 'array',
						'required' => true,
						'maxItems' => 50,
					),
				),
			)
		);
	}

	/** Option: Summen je Banner bis zur nächsten Weiterleitung an affilinode (#170, Banners::merge_stats()). */
	public const BANNER_OPTION = 'affilinode_banner_stats';

	/** Adresse für banners.js – '' ohne Box-Statistik (dann zählt die Bannerbox nichts). */
	public static function banner_url(): string {
		return self::enabled() ? esc_url_raw( rest_url( Rest::NS . '/banner-stats' ) ) : '';
	}

	/**
	 * Aufrufe und Klicks je Werbebanner (#170) aus banners.js: in der Option BANNER_OPTION je Tag aufsummieren und
	 * höchstens alle Banners::FORWARD_INTERVAL Sekunden nicht-blockierend an POST /v1/banners/stats weiterleiten (dort
	 * stehen sie im Dashboard unter „Banner“). Nur mit eingeschalteter Box-Statistik.
	 *
	 * @param \WP_REST_Request $request Anfrage.
	 */
	public static function record_banners( $request ) {
		$response = new \WP_REST_Response( null, 204 );
		Ajax::no_server_cache( $response );
		if ( ! self::enabled() || ! Ajax::rate_ok() ) {
			return $response;
		}
		$clean = Banners::clean_stats( (array) $request->get_param( 'banners' ) );
		if ( ! $clean ) {
			return $response;
		}
		$state  = get_option( self::BANNER_OPTION, array() );
		$merged = Banners::merge_stats( is_array( $state ) ? $state : array(), $clean, time() );
		update_option( self::BANNER_OPTION, $merged['state'], false );
		$key = Settings::api_key();
		if ( $merged['send'] && '' !== $key ) {
			( new Client( $key ) )->banner_stats( $merged['send'] );
		}
		return $response;
	}

	/**
	 * Summen einer Seite addieren.
	 *
	 * @param \WP_REST_Request $request Anfrage.
	 */
	public static function record( $request ) {
		$response = new \WP_REST_Response( null, 204 );
		Ajax::no_server_cache( $response );
		if ( ! self::enabled() || ! Ajax::rate_ok() ) {
			return $response;
		}
		$day  = gmdate( 'Y-m-d' );
		$rows = self::clean( (array) $request->get_param( 'rows' ) );
		foreach ( $rows as $row ) {
			self::add( $day, $row['kind'], $row['title'], $row['views'], $row['clicks'] );
		}
		// Nur veröffentlichte Beiträge – sonst ließe sich die Tabelle mit beliebigen IDs füllen
		$post = max( 0, (int) $request->get_param( 'post' ) );
		if ( $post > 0 && 'publish' === get_post_status( $post ) ) {
			foreach ( self::by_kind( $rows ) as $kind => $sum ) {
				self::add_post( $day, $post, $kind, $sum['views'], $sum['clicks'] );
			}
		}
		return $response;
	}

	/**
	 * Meldung prüfen: bekannte Art, bekannter Titel, Grenzen, gleiche Zeilen zusammengefasst.
	 *
	 * @param array $rows Rohe Zeilen.
	 * @return array<int, array{kind: string, title: string, views: int, clicks: int}>
	 */
	public static function clean( array $rows ): array {
		$out = array();
		foreach ( array_slice( $rows, 0, 30 ) as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$kind  = in_array( $row['k'] ?? '', self::KINDS, true ) ? (string) $row['k'] : 'other';
			$title = 'detailed' === ( $row['t'] ?? '' ) ? 'detailed' : 'short';
			$key   = $kind . '|' . $title;
			$out[ $key ] ??= array(
				'kind'   => $kind,
				'title'  => $title,
				'views'  => 0,
				'clicks' => 0,
			);
			$out[ $key ]['views']  = min( self::MAX_VIEWS, $out[ $key ]['views'] + max( 0, (int) ( $row['v'] ?? 0 ) ) );
			$out[ $key ]['clicks'] = min( self::MAX_CLICKS, $out[ $key ]['clicks'] + max( 0, (int) ( $row['c'] ?? 0 ) ) );
		}
		return array_values( array_filter( $out, static fn( $r ) => $r['views'] > 0 || $r['clicks'] > 0 ) );
	}

	/**
	 * Zeilen je Art zusammenfassen (die Titelvariante spielt je Beitrag keine Rolle).
	 *
	 * @param array<int, array{kind: string, title: string, views: int, clicks: int}> $rows Geprüfte Zeilen.
	 * @return array<string, array{views: int, clicks: int}>
	 */
	public static function by_kind( array $rows ): array {
		$out = array();
		foreach ( $rows as $row ) {
			$out[ $row['kind'] ] ??= array(
				'views'  => 0,
				'clicks' => 0,
			);
			$out[ $row['kind'] ]['views']  += $row['views'];
			$out[ $row['kind'] ]['clicks'] += $row['clicks'];
		}
		return $out;
	}

	public static function add_post( string $day, int $post_id, string $kind, int $views, int $clicks ): void {
		self::install();
		global $wpdb;
		$table = self::post_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Own counter table, atomic upsert; there is no WordPress API for it and nothing to cache.
		$wpdb->query( $wpdb->prepare( 'INSERT INTO %i (day, post_id, kind, views, clicks) VALUES (%s, %d, %s, %d, %d) ON DUPLICATE KEY UPDATE views = views + VALUES(views), clicks = clicks + VALUES(clicks)', $table, $day, $post_id, $kind, $views, $clicks ) );
	}

	/**
	 * Summen je Beitrag und Art der letzten `$days` Tage.
	 *
	 * @return array<int, array{post_id: int, kind: string, views: int, clicks: int}>
	 */
	public static function post_totals( int $days ): array {
		if ( (int) get_option( self::SCHEMA_OPTION ) !== self::SCHEMA ) {
			return array();
		}
		global $wpdb;
		$table = self::post_table();
		$since = gmdate( 'Y-m-d', time() - max( 1, $days ) * DAY_IN_SECONDS );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Own table, aggregated for the statistics page only.
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT post_id, kind, SUM(views) AS views, SUM(clicks) AS clicks FROM %i WHERE day >= %s GROUP BY post_id, kind ORDER BY views DESC LIMIT 2000', $table, $since ), ARRAY_A );
		return array_map(
			static fn( $r ) => array(
				'post_id' => (int) $r['post_id'],
				'kind'    => (string) $r['kind'],
				'views'   => (int) $r['views'],
				'clicks'  => (int) $r['clicks'],
			),
			$rows
		);
	}

	/** Ab so vielen sichtbaren Buttons lässt sich eine Box als schwach bewerten. */
	public const WEAK_MIN_VIEWS = 200;

	/**
	 * Schwache Boxen: Beitrag und Art mit vielen sichtbaren Buttons, aber höchstens halb so vielen Klicks je
	 * Aufruf wie dieselbe Art auf den übrigen Beiträgen. Die meisten verschenkten Klicks zuerst.
	 *
	 * @param array<int, array{post_id: int, kind: string, views: int, clicks: int}> $rows post_totals().
	 * @return array<int, array{post_id: int, kind: string, views: int, clicks: int, rate: float, average: float, missed: int}>
	 */
	public static function weak( array $rows, int $limit = 10 ): array {
		$sum = array();
		foreach ( $rows as $row ) {
			$sum[ $row['kind'] ] ??= array(
				'views'  => 0,
				'clicks' => 0,
			);
			$sum[ $row['kind'] ]['views']  += $row['views'];
			$sum[ $row['kind'] ]['clicks'] += $row['clicks'];
		}
		$out = array();
		foreach ( $rows as $row ) {
			$all = $sum[ $row['kind'] ];
			if ( $row['views'] < self::WEAK_MIN_VIEWS || $all['views'] <= $row['views'] ) {
				continue;
			}
			// Schnitt der übrigen Beiträge – sonst zöge ein großer Beitrag den Vergleich auf sich selbst
			$average = ( $all['clicks'] - $row['clicks'] ) / ( $all['views'] - $row['views'] );
			$rate    = $row['clicks'] / $row['views'];
			if ( $average <= 0 || $rate > $average / 2 ) {
				continue;
			}
			$out[] = $row + array(
				'rate'    => $rate,
				'average' => $average,
				'missed'  => (int) round( $average * $row['views'] - $row['clicks'] ),
			);
		}
		usort( $out, static fn( $a, $b ) => $b['missed'] <=> $a['missed'] );
		return array_slice( $out, 0, $limit );
	}

	public static function add( string $day, string $kind, string $title, int $views, int $clicks ): void {
		self::install();
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Own counter table, atomic upsert; there is no WordPress API for it and nothing to cache.
		$wpdb->query( $wpdb->prepare( 'INSERT INTO %i (day, kind, title, views, clicks) VALUES (%s, %s, %s, %d, %d) ON DUPLICATE KEY UPDATE views = views + VALUES(views), clicks = clicks + VALUES(clicks)', $table, $day, $kind, $title, $views, $clicks ) );
	}

	/**
	 * Summen der letzten `$days` Tage je Art und Titel, Klickrate absteigend.
	 *
	 * @return array<int, array{kind: string, title: string, views: int, clicks: int, rate: float}>
	 */
	public static function totals( int $days ): array {
		if ( (int) get_option( self::SCHEMA_OPTION ) !== self::SCHEMA ) {
			return array();
		}
		global $wpdb;
		$table = self::table();
		$since = gmdate( 'Y-m-d', time() - max( 1, $days ) * DAY_IN_SECONDS );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Own table, aggregated for the statistics page only.
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT kind, title, SUM(views) AS views, SUM(clicks) AS clicks FROM %i WHERE day >= %s GROUP BY kind, title', $table, $since ), ARRAY_A );
		$out  = array();
		foreach ( $rows as $row ) {
			$views  = (int) $row['views'];
			$clicks = (int) $row['clicks'];
			$out[]  = array(
				'kind'   => (string) $row['kind'],
				'title'  => (string) $row['title'],
				'views'  => $views,
				'clicks' => $clicks,
				'rate'   => $views > 0 ? $clicks / $views : 0.0,
			);
		}
		usort( $out, static fn( $a, $b ) => $b['views'] <=> $a['views'] );
		return $out;
	}

	/** Lesbarer Name einer Darstellung. */
	public static function kind_label( string $kind ): string {
		return match ( $kind ) {
			'box' => __( 'Product box', 'affilinode' ),
			'card' => __( 'Product card', 'affilinode' ),
			'compact' => __( 'Compact box', 'affilinode' ),
			'horizontal' => __( 'Landscape box', 'affilinode' ),
			'grid' => __( 'Grid (several products)', 'affilinode' ),
			'rows' => __( 'Rows (several products)', 'affilinode' ),
			'list' => __( 'Product list', 'affilinode' ),
			'compare' => __( 'Comparison table', 'affilinode' ),
			'offers' => __( 'Price comparison', 'affilinode' ),
			'button' => __( 'Button', 'affilinode' ),
			'price-history' => __( 'Price history', 'affilinode' ),
			'spare-parts' => __( 'Spare parts', 'affilinode' ),
			'accessories' => __( 'Accessories', 'affilinode' ),
			'picker' => __( 'Compare picker', 'affilinode' ),
			'deals' => __( 'Deal box', 'affilinode' ),
			'tariffs' => __( 'Device + tariffs', 'affilinode' ),
			'link' => __( 'Text link', 'affilinode' ),
			'field' => __( 'Product field', 'affilinode' ),
			'autolink' => __( 'Automatic link', 'affilinode' ),
			'widget' => __( 'Sidebar widget', 'affilinode' ),
			'search' => __( 'Product search', 'affilinode' ),
			'compat' => __( 'Compatibility check', 'affilinode' ),
			'advisor' => __( 'Product advisor', 'affilinode' ),
			'alternatives' => __( 'Alternatives', 'affilinode' ),
			'complements' => __( 'Also goes well with', 'affilinode' ),
			'top' => __( 'Best in category', 'affilinode' ),
			'glance' => __( 'At a glance', 'affilinode' ),
			'scatter' => __( 'Price-performance chart', 'affilinode' ),
			'energy' => __( 'Running costs', 'affilinode' ),
			'coupons' => __( 'Vouchers', 'affilinode' ),
			'packs' => __( 'Pack sizes', 'affilinode' ),
			'versus' => __( '“A vs B” comparison', 'affilinode' ),
			'banner' => __( 'Ad banner', 'affilinode' ),
			'look' => __( 'Shop my look', 'affilinode' ),
			'packing' => __( 'Packing list', 'affilinode' ),
			'trip-plan' => __( 'Trip plan', 'affilinode' ),
			default => __( 'Other', 'affilinode' ),
		};
	}
}
