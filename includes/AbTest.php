<?php
/**
 * A/B-Test der Produktboxen: Variante A (die normalen Einstellungen) gegen B (anderer Button-Text,
 * wahlweise ohne Preissignale). Gemessen wird die Klickrate: sichtbare Buttons und Klicks darauf.
 *
 * Datenschutz und Cache zuerst:
 * - Die Variante wird im Browser je Seitenaufruf ausgelost (Inline-Skript im <head>), nicht je Besucher.
 *   Nichts wird auf dem Gerät gespeichert – kein Cookie, kein localStorage, also keine Einwilligung nötig.
 * - Der Server rendert beide Texte, CSS blendet einen aus. Seiten-Caches (LiteSpeed & Co.) liefern damit
 *   dieselbe Seite an alle, und trotzdem sieht jeder Aufruf genau eine Variante.
 * - Gespeichert werden nur Tagessummen je Variante (keine IP, keine Kennung) in {prefix}affilinode_ab_stats.
 *
 * Verkäufe je Variante misst der Test nicht: Die Netzwerke melden Bestellungen ohne Seitenaufruf-Bezug.
 * Die Klickrate ist deshalb das Maß – mehr Klicks auf denselben Preis bedeuten in aller Regel mehr Umsatz.
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class AbTest {

	private const SCHEMA_OPTION = 'affilinode_ab_db';
	private const SCHEMA        = 1;
	/** Kennung des laufenden Tests (Startzeitpunkt); ein Neustart zählt ab null. */
	public const TEST_OPTION = 'affilinode_ab_test';

	/** Höchstwerte je Meldung – eine Seite hat selten mehr Buttons; schützt die Summen vor Unsinn. */
	private const MAX_VIEWS  = 60;
	private const MAX_CLICKS = 10;
	/** Ab so vielen Aufrufen je Variante wird ein Ergebnis bewertet. */
	public const MIN_VIEWS = 200;

	public static function enabled(): bool {
		return (bool) Settings::get( 'ab_enabled' );
	}

	public static function register_hooks(): void {
		add_action( 'rest_api_init', array( self::class, 'routes' ) );
		add_action( 'admin_post_affilinode_ab_reset', array( self::class, 'handle_reset' ) );
		add_action( 'admin_post_affilinode_ab_adopt', array( self::class, 'handle_adopt' ) );
		if ( ! is_admin() ) {
			add_action( 'wp_head', array( self::class, 'head' ), 1 );
		}
	}

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'affilinode_ab_stats';
	}

	/** Tabelle anlegen – idempotent, beim ersten Zählen. */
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
				test_id int(10) unsigned NOT NULL,
				variant char(1) NOT NULL,
				day date NOT NULL,
				views bigint(20) unsigned NOT NULL DEFAULT 0,
				clicks bigint(20) unsigned NOT NULL DEFAULT 0,
				PRIMARY KEY  (test_id,variant,day)
			) {$collate}"
		);
		update_option( self::SCHEMA_OPTION, self::SCHEMA, true );
	}

	/** Kennung des laufenden Tests; beim ersten Einschalten angelegt. */
	public static function test_id(): int {
		$id = (int) get_option( self::TEST_OPTION );
		if ( $id <= 0 ) {
			$id = time();
			update_option( self::TEST_OPTION, $id, true );
		}
		return $id;
	}

	/**
	 * Variante auslosen, bevor der Inhalt gezeichnet wird (sonst blitzt Variante A kurz auf).
	 * Auch ohne Box auf der Seite harmlos: eine Klasse am <html>.
	 */
	public static function head(): void {
		// AMP-Seiten (#78): kein eigenes Skript – dort gilt immer Variante A und es wird nicht gezählt.
		if ( ! self::enabled() || Amp::is_request() ) {
			return;
		}
		wp_print_inline_script_tag( "(function(r){r.className+=' acp-ab-'+(Math.random()<.5?'a':'b');})(document.documentElement);" );
	}

	/** Konfiguration für ab.js. */
	public static function config(): array {
		return array(
			'url'  => esc_url_raw( rest_url( Rest::NS . '/ab' ) ),
			'test' => self::test_id(),
		);
	}

	public static function routes(): void {
		Rest::route(
			'/ab',
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'record' ),
				// Public on purpose: visitors' browsers report anonymous view/click counts of the running A/B test
				// (no cookie, no IP stored). Pages may be cached, so a nonce would expire. Only the current test ID
				// is accepted, values are capped and requests are rate-limited per IP.
				'permission_callback' => '__return_true',
				'args'                => array(
					't'      => array(
						'type'     => 'integer',
						'required' => true,
					),
					'v'      => array(
						'type'     => 'string',
						'enum'     => array( 'a', 'b' ),
						'required' => true,
					),
					'views'  => array(
						'type'    => 'integer',
						'minimum' => 0,
						'default' => 0,
					),
					'clicks' => array(
						'type'    => 'integer',
						'minimum' => 0,
						'default' => 0,
					),
				),
			)
		);
	}

	/**
	 * Summen einer Seite addieren. Meldungen zu einem alten Test (gecachte Seiten nach einem Neustart)
	 * werden verworfen.
	 *
	 * @param \WP_REST_Request $request Anfrage.
	 */
	public static function record( $request ) {
		$response = new \WP_REST_Response( null, 204 );
		Ajax::no_server_cache( $response );
		if ( ! self::enabled() || (int) $request->get_param( 't' ) !== self::test_id() || ! Ajax::rate_ok() ) {
			return $response;
		}
		$views  = min( self::MAX_VIEWS, max( 0, (int) $request->get_param( 'views' ) ) );
		$clicks = min( self::MAX_CLICKS, max( 0, (int) $request->get_param( 'clicks' ) ) );
		if ( 0 === $views && 0 === $clicks ) {
			return $response;
		}
		self::add( self::test_id(), (string) $request->get_param( 'v' ), $views, $clicks, gmdate( 'Y-m-d' ) );
		return $response;
	}

	public static function add( int $test, string $variant, int $views, int $clicks, string $day ): void {
		self::install();
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Own counter table, atomic upsert; there is no WordPress API for it and nothing to cache.
		$wpdb->query( $wpdb->prepare( 'INSERT INTO %i (test_id, variant, day, views, clicks) VALUES (%d, %s, %s, %d, %d) ON DUPLICATE KEY UPDATE views = views + VALUES(views), clicks = clicks + VALUES(clicks)', $table, $test, $variant, $day, $views, $clicks ) );
	}

	/**
	 * Stand des laufenden Tests.
	 *
	 * @return array{since: int, a: array{views: int, clicks: int}, b: array{views: int, clicks: int}}
	 */
	public static function totals(): array {
		$out = array(
			'since' => (int) get_option( self::TEST_OPTION ),
			'a'     => array(
				'views'  => 0,
				'clicks' => 0,
			),
			'b'     => array(
				'views'  => 0,
				'clicks' => 0,
			),
		);
		if ( $out['since'] <= 0 || (int) get_option( self::SCHEMA_OPTION ) !== self::SCHEMA ) {
			return $out;
		}
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Own table, aggregated for the statistics page only.
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT variant, SUM(views) AS views, SUM(clicks) AS clicks FROM %i WHERE test_id = %d GROUP BY variant', $table, $out['since'] ), ARRAY_A );
		foreach ( $rows as $row ) {
			$key = 'b' === $row['variant'] ? 'b' : 'a';
			$out[ $key ] = array(
				'views'  => (int) $row['views'],
				'clicks' => (int) $row['clicks'],
			);
		}
		return $out;
	}

	/**
	 * Bewertung zweier Klickraten (Zwei-Stichproben-Test auf Anteile, 95 %).
	 *
	 * @param array{views: int, clicks: int} $a Variante A.
	 * @param array{views: int, clicks: int} $b Variante B.
	 * @return array{rate_a: float, rate_b: float, lift: float|null, verdict: string}
	 *   verdict: too_few | open | a | b
	 */
	public static function evaluate( array $a, array $b ): array {
		$rate_a = $a['views'] > 0 ? $a['clicks'] / $a['views'] : 0.0;
		$rate_b = $b['views'] > 0 ? $b['clicks'] / $b['views'] : 0.0;
		$lift   = $rate_a > 0 ? ( $rate_b - $rate_a ) / $rate_a : null;
		if ( $a['views'] < self::MIN_VIEWS || $b['views'] < self::MIN_VIEWS ) {
			$verdict = 'too_few';
		} else {
			$pooled = ( $a['clicks'] + $b['clicks'] ) / ( $a['views'] + $b['views'] );
			$se     = sqrt( $pooled * ( 1 - $pooled ) * ( 1 / $a['views'] + 1 / $b['views'] ) );
			$z      = $se > 0 ? ( $rate_b - $rate_a ) / $se : 0.0;
			$verdict = abs( $z ) >= 1.96 ? ( $z > 0 ? 'b' : 'a' ) : 'open';
		}
		return array(
			'rate_a'  => $rate_a,
			'rate_b'  => $rate_b,
			'lift'    => $lift,
			'verdict' => $verdict,
		);
	}

	/**
	 * Einstellungen nach „B übernehmen“. Reine Funktion (testbar): Der Button-Text
	 * von B wird der normale, „Preissignale aus“ wird übernommen; B wird geleert und der Test ausgeschaltet –
	 * ein neuer Test beginnt erst, wenn jemand eine neue Variante B einstellt.
	 *
	 * @param array<string, mixed> $stored Gespeicherte Einstellungen der Site.
	 * @return array<string, mixed>
	 */
	public static function adopted( array $stored ): array {
		$cta = $stored['ab_cta_label'] ?? '';
		if ( ( is_string( $cta ) && '' !== trim( $cta ) ) || ( is_array( $cta ) && array_filter( $cta ) ) ) {
			$stored['cta_label'] = $cta;
		}
		if ( ! empty( $stored['ab_hide_signals'] ) ) {
			$stored['price_signals'] = false;
		}
		$stored['ab_cta_label']    = '';
		$stored['ab_hide_signals'] = false;
		$stored['ab_enabled']      = false;
		return $stored;
	}

	/** „B übernehmen“ aus der Auswertung – nur, wenn B belastbar besser ist. */
	public static function handle_adopt(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'affilinode' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'affilinode_ab_adopt' );
		$totals = self::totals();
		if ( 'b' === self::evaluate( $totals['a'], $totals['b'] )['verdict'] ) {
			$stored = get_option( Settings::OPTION, array() );
			update_option( Settings::OPTION, self::adopted( is_array( $stored ) ? $stored : array() ) );
			update_option( self::TEST_OPTION, time(), true );
		}
		wp_safe_redirect( add_query_arg( array( 'page' => StatsPage::SLUG, 'acp_ab' => 'adopted' ), admin_url( 'admin.php' ) ) );
		exit;
	}

	/** „Neu starten“ aus der Auswertung: neue Kennung, alte Summen weg. */
	public static function handle_reset(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'affilinode' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'affilinode_ab_reset' );
		$old = (int) get_option( self::TEST_OPTION );
		update_option( self::TEST_OPTION, time(), true );
		if ( $old > 0 && (int) get_option( self::SCHEMA_OPTION ) === self::SCHEMA ) {
			global $wpdb;
			$wpdb->delete( self::table(), array( 'test_id' => $old ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Own table, removes the counts of the finished test.
		}
		wp_safe_redirect( add_query_arg( array( 'page' => StatsPage::SLUG, 'acp_ab' => 'reset' ), admin_url( 'admin.php' ) ) );
		exit;
	}
}
