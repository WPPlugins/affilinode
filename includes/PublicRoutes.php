<?php
/**
 * Öffentliche Routen für den Vergleichswähler (Versus), die Produktsuche und den Produktberater: Besucher wählen
 * bis zu fünf Produkte einer Art und sehen die Vergleichstabelle, suchen und filtern bzw. beantworten Fragen – ohne
 * Login, der API-Key bleibt serverseitig.
 *
 * GET affilinode/v1/public/products?type=smartphone&q=galaxy&limit=10&locale=&country=
 *     → { items: [{ id, title, brand, image }] }  (schlanke Trefferliste aus /v1/search)
 * GET affilinode/v1/public/compare?ids=a,b,c&locale=&country=&tracking=
 *     → { html }  (fertiges [affilinode_compare], 2–5 Produkte; tracking = Amazon-Tracking-ID des Wählers)
 * GET affilinode/v1/public/search?b=<signierte Konfiguration>&uid=&acs_q=&acs_f[…]=…
 *     → { html }  (fertiges [affilinode_search] mit Treffern und Facetten, #74)
 * GET affilinode/v1/public/advisor?b=<signierte Konfiguration>&uid=&aca_<frage>=…&aca_go=1
 *     → { html }  (fertiger [affilinode_advisor] mit Ergebnis, #106)
 * POST affilinode/v1/public/advisor-events?b=<signierte Konfiguration>&uid=  (text/plain: {"events":[…]})
 *     → 204  (anonyme Ablauf-Ereignisse für die Abbruchauswertung, #47)
 *
 * Alle gedrosselt je IP (wie /render) und abschaltbar über den Filter `affilinode_public_routes`.
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class PublicRoutes {

	/** Höchstens so viele Produkte im Vergleich. */
	public const MAX_COMPARE = 5;
	/** Höchstens so viele Treffer je Suche. */
	public const MAX_RESULTS = 20;

	public static function register(): void {
		if ( ! Hooks::filter( 'public_routes', true ) ) {
			return;
		}
		Rest::route(
			'/public/products',
			array(
				'methods'             => 'GET',
				'callback'            => array( self::class, 'products' ),
				// Public on purpose: the comparison picker on (possibly cached) pages lets visitors search the
				// site's product catalog. Read-only, returns only public product data, rate-limited per IP; site
				// owners can switch these routes off with the affilinode_public_routes filter.
				'permission_callback' => '__return_true',
				'args'                => array(
					'q'       => array(
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => array( Rest::class, 'clean_text' ),
					),
					// Produktart-Schlüssel streng prüfen (Audit M3): Ungültiges endet hier mit 400, ohne Anfrage an die API
					'type'    => array(
						'type'              => 'string',
						'default'           => '',
						'validate_callback' => array( self::class, 'valid_type' ),
					),
					'limit'   => array(
						'type'    => 'integer',
						'default' => 10,
						'minimum' => 1,
						'maximum' => self::MAX_RESULTS,
					),
					'locale'  => array(
						'type'              => 'string',
						'default'           => '',
						'sanitize_callback' => array( Rest::class, 'clean_locale' ),
					),
					'country' => array(
						'type'              => 'string',
						'default'           => '',
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);
		Rest::route(
			'/public/compare',
			array(
				'methods'             => 'GET',
				'callback'            => array( self::class, 'compare' ),
				// Public on purpose: renders the comparison table for the products a visitor picked. Read-only,
				// at most MAX_COMPARE products, rate-limited per IP (see products()).
				'permission_callback' => '__return_true',
				'args'                => array(
					'ids'     => array(
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					),
					'locale'  => array(
						'type'              => 'string',
						'default'           => '',
						'sanitize_callback' => array( Rest::class, 'clean_locale' ),
					),
					'country'  => array(
						'type'              => 'string',
						'default'           => '',
						'sanitize_callback' => 'sanitize_text_field',
					),
					// Amazon-Tracking-ID des Vergleichswählers bzw. Beitrags (steht ohnehin in jedem Amazon-Link der Seite);
					// Teil der Adresse und damit des öffentlichen Caches – ungültige Werte fallen weg.
					'tracking' => array(
						'type'              => 'string',
						'default'           => '',
						'sanitize_callback' => array( View::class, 'tracking_tag' ),
					),
				),
			)
		);
		Rest::route(
			'/public/search',
			array(
				'methods'             => 'GET',
				'callback'            => array( self::class, 'search' ),
				// Public on purpose: the product search ([affilinode_search]) on (possibly cached) pages loads results
				// and facets while visitors type. Only searches whose configuration carries the HMAC signature written
				// into the page by the server are run (Ajax::verify()); read-only, rate-limited per IP; site owners can
				// switch these routes off with the affilinode_public_routes filter.
				'permission_callback' => '__return_true',
				'args'                => array(
					'b'   => array(
						'type'     => 'string',
						'required' => true,
					),
					'uid' => array(
						'type'    => 'string',
						'default' => '',
					),
				),
			)
		);
		Rest::route(
			'/public/advisor',
			array(
				'methods'             => 'GET',
				'callback'            => array( self::class, 'advisor' ),
				// Public on purpose: the product advisor ([affilinode_advisor]) on (possibly cached) pages loads the
				// matching products for the visitor's answers. Only advisors whose configuration carries the HMAC
				// signature written into the page by the server are run (Ajax::verify()); read-only apart from anonymous
				// daily answer counts at affilinode, rate-limited per IP; site owners can switch these routes off with the
				// affilinode_public_routes filter.
				'permission_callback' => '__return_true',
				'args'                => array(
					'b'   => array(
						'type'     => 'string',
						'required' => true,
					),
					'uid' => array(
						'type'    => 'string',
						'default' => '',
					),
				),
			)
		);
		Rest::route(
			'/public/advisor-events',
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'advisor_events' ),
				// Public on purpose: the product advisor reports anonymous step events (question shown/answered,
				// click on a result) from visitors' browsers; they are forwarded to affilinode as daily counts
				// without any visitor data. Only advisors whose configuration carries the HMAC signature written
				// into the page by the server are accepted (Ajax::verify()); rate-limited per IP; site owners can
				// switch these routes off with the affilinode_public_routes filter.
				'permission_callback' => '__return_true',
				'args'                => array(
					'b'   => array(
						'type'     => 'string',
						'required' => true,
					),
					'uid' => array(
						'type'    => 'string',
						'default' => '',
					),
				),
			)
		);
	}

	/**
	 * Abbruchauswertung des Produktberaters ([affilinode_advisor], #47): anonyme Ablauf-Ereignisse (Frage gezeigt bzw.
	 * beantwortet, Klick auf ein Ergebnis) aus advisor.js per sendBeacon (text/plain). Die signierte Konfiguration (b)
	 * nennt den Berater; die Ereignisse gehen nicht blockierend als Tagessummen an affilinode. Ohne API-Schlüssel und
	 * ohne gültige Ereignisse passiert nichts; die Antwort ist immer 204.
	 *
	 * @param \WP_REST_Request $request Anfrage.
	 */
	public static function advisor_events( $request ) {
		if ( ! Ajax::rate_ok() ) {
			return new \WP_Error( 'acp_rate_limited', __( 'Too many requests.', 'affilinode' ), array( 'status' => 429 ) );
		}
		$data = Ajax::verify( (string) $request['b'] );
		if ( null === $data || 'affilinode_advisor' !== $data['t'] ) {
			return new \WP_Error( 'acp_invalid', __( 'Invalid request.', 'affilinode' ), array( 'status' => 400 ) );
		}
		$id     = Advisor::id( (string) ( Ajax::atts( $data )['id'] ?? '' ) );
		$events = Advisor::events( (string) $request->get_body() );
		$key    = Settings::api_key();
		if ( '' !== $id && $events && '' !== $key ) {
			( new Client( $key ) )->advisor_events( $id, $events );
		}
		$response = new \WP_REST_Response( null, 204 );
		Ajax::no_server_cache( $response );
		return $response;
	}

	/**
	 * Ergebnis des Produktberaters nachladen ([affilinode_advisor], #106): signierte Konfiguration aus der Seite (b),
	 * Antworten aus den Parametern aca_* (Advisor::answers()), aca_go = abgeschickter Durchlauf (zählt in der
	 * Statistik). Antwort: das fertige HTML des Beraters; advisor.js übernimmt daraus das Ergebnis.
	 *
	 * @param \WP_REST_Request $request Anfrage.
	 */
	public static function advisor( $request ) {
		if ( ! Ajax::rate_ok() ) {
			return new \WP_Error( 'acp_rate_limited', __( 'Too many requests.', 'affilinode' ), array( 'status' => 429 ) );
		}
		$data = Ajax::verify( (string) $request['b'] );
		if ( null === $data || 'affilinode_advisor' !== $data['t'] ) {
			return new \WP_Error( 'acp_invalid', __( 'Invalid request.', 'affilinode' ), array( 'status' => 400 ) );
		}
		$params = array_filter(
			(array) $request->get_query_params(),
			static fn( $key ) => str_starts_with( (string) $key, Advisor::PARAM ),
			ARRAY_FILTER_USE_KEY
		);

		Shortcodes::$force_server  = true;
		Shortcodes::$advisor_state = array(
			'params' => $params,
			'uid'    => (string) $request['uid'],
		);
		$shortcodes                = Plugin::instance()->shortcodes();
		$html                      = $shortcodes->render( 'affilinode_advisor', Ajax::atts( $data ), $data['p'] );
		Shortcodes::$advisor_state = null;
		Shortcodes::$force_server  = false;

		$response = rest_ensure_response( array( 'html' => $html ) );
		if ( empty( $params[ Advisor::GO ] ) ) {
			// Preise ändern sich – kurz cachen; die Adresse enthält Konfiguration und Antworten.
			$response->header( 'Cache-Control', 'public, max-age=60' );
			$response->header( 'X-LiteSpeed-Cache-Control', 'public,max-age=60' );
		} else {
			// Abgeschickte Durchläufe zählen in der Statistik – nicht aus einem Cache beantworten.
			$response->header( 'Cache-Control', 'no-store' );
			$response->header( 'X-LiteSpeed-Cache-Control', 'no-cache' );
		}
		return $response;
	}

	/**
	 * Produktsuche nachladen ([affilinode_search], #74): signierte Konfiguration aus der Seite (b), Suchzustand aus
	 * den Parametern acs_* (Search::state()). Antwort: das fertige HTML der Suche; search.js übernimmt daraus
	 * Facetten, Trefferzahl, Treffer und Seiten.
	 *
	 * @param \WP_REST_Request $request Anfrage.
	 */
	public static function search( $request ) {
		if ( ! Ajax::rate_ok() ) {
			return new \WP_Error( 'acp_rate_limited', __( 'Too many requests.', 'affilinode' ), array( 'status' => 429 ) );
		}
		$data = Ajax::verify( (string) $request['b'] );
		if ( null === $data || 'affilinode_search' !== $data['t'] ) {
			return new \WP_Error( 'acp_invalid', __( 'Invalid request.', 'affilinode' ), array( 'status' => 400 ) );
		}
		$state        = Search::state( (array) $request->get_query_params() );
		$state['uid'] = (string) $request['uid'];

		Shortcodes::$force_server = true;
		Shortcodes::$search_state = $state;
		$shortcodes               = Plugin::instance()->shortcodes();
		$html                     = $shortcodes->render( 'affilinode_search', Ajax::atts( $data ), $data['p'] );
		Shortcodes::$search_state = null;
		Shortcodes::$force_server = false;

		$response = rest_ensure_response( array( 'html' => $html ) );
		// Preise ändern sich – kurz cachen; die Adresse enthält Konfiguration und Suchzustand.
		$response->header( 'Cache-Control', 'public, max-age=60' );
		$response->header( 'X-LiteSpeed-Cache-Control', 'public,max-age=60' );
		return $response;
	}

	/**
	 * Schlanke Trefferliste für den Wähler.
	 *
	 * @param \WP_REST_Request $request Anfrage.
	 */
	public static function products( $request ) {
		if ( ! Ajax::rate_ok() ) {
			return new \WP_Error( 'acp_rate_limited', __( 'Too many requests.', 'affilinode' ), array( 'status' => 429 ) );
		}
		$q = trim( (string) $request['q'] );
		if ( mb_strlen( $q ) < 2 ) {
			return rest_ensure_response( array( 'items' => array() ) );
		}
		$scope = self::scope( $request );
		$data  = Plugin::instance()->repository()->search( $q, (string) $request['type'], (int) $request['limit'], $scope['locale'], $scope['country'] );
		if ( null === $data ) {
			return new \WP_Error( 'acp_api', __( 'Search is unavailable right now.', 'affilinode' ), array( 'status' => 503 ) );
		}
		$items = array();
		foreach ( (array) ( $data['hits'] ?? array() ) as $hit ) {
			$items[] = array(
				'id'    => (string) ( $hit['id'] ?? '' ),
				'title' => (string) ( $hit['title'] ?? '' ),
				'brand' => $hit['brand'] ?? null,
				'image' => isset( $hit['image']['url'] ) ? (string) $hit['image']['url'] : null,
			);
		}
		$response = rest_ensure_response( array( 'items' => $items ) );
		$response->header( 'Cache-Control', 'public, max-age=300' );
		// LiteSpeed hört nur auf seinen eigenen Kopf – sonst gälte die Trefferliste sieben Tage (siehe Ajax::no_server_cache).
		$response->header( 'X-LiteSpeed-Cache-Control', 'public,max-age=300' );
		return $response;
	}

	/**
	 * Vergleichstabelle als HTML.
	 *
	 * @param \WP_REST_Request $request Anfrage.
	 */
	public static function compare( $request ) {
		if ( ! Ajax::rate_ok() ) {
			return new \WP_Error( 'acp_rate_limited', __( 'Too many requests.', 'affilinode' ), array( 'status' => 429 ) );
		}
		$ids = array_slice( Shortcodes::ids( (string) $request['ids'] ), 0, self::MAX_COMPARE );
		if ( count( $ids ) < 2 ) {
			return new \WP_Error( 'acp_invalid', __( 'Please choose at least two products.', 'affilinode' ), array( 'status' => 400 ) );
		}
		$scope = self::scope( $request );
		Shortcodes::$force_server = true;
		// Die Tabelle landet im Vergleichswähler – der Link „Made with affilinode“ (#168) steht schon unter dem Wähler
		Shortcodes::$powered_by_off = true;
		$html                     = Plugin::instance()->shortcodes()->render(
			'affilinode_compare',
			array(
				'ids'      => implode( ',', $ids ),
				'locale'   => $scope['locale'],
				'country'  => $scope['country'],
				'tracking' => View::tracking_tag( (string) $request['tracking'] ),
			),
			0
		);
		Shortcodes::$force_server   = false;
		Shortcodes::$powered_by_off = false;
		// Themenideen: welche Paare Besucher vergleichen (ohne Kennung, TopicIdeas.php)
		if ( '' !== trim( (string) $html ) ) {
			TopicIdeas::record( $ids );
		}
		// Dieselbe Allowlist wie die vom Server gerenderte Tabelle im Vergleichswähler (templates/compare-picker.php):
		// compare-picker.js setzt das HTML ein, es soll nichts enthalten, was dort nicht auch stünde (Audit H1).
		$html     = wp_kses( (string) $html, View::allowed_html(), View::protocols() );
		$response = rest_ensure_response( array( 'html' => $html ) );
		// Preise ändern sich – kurz cachen; Besucher mit anderem Land fragen mit eigenem Parameter.
		$response->header( 'Cache-Control', 'public, max-age=120' );
		$response->header( 'X-LiteSpeed-Cache-Control', 'public,max-age=120' );
		return $response;
	}

	/**
	 * Produktart der Trefferliste: leer oder ein Schlüssel ^[a-z0-9_]{1,64}$ (wie DealFeed::types()). Alles andere lehnt
	 * die REST-Schicht mit 400 ab, bevor eine Anfrage an affilinode geht.
	 *
	 * @param mixed $value Wert aus der Anfrage.
	 */
	public static function valid_type( $value ): bool {
		return is_string( $value ) && ( '' === $value || 1 === preg_match( '/^[a-z0-9_]{1,64}$/', $value ) );
	}

	/**
	 * Sprache und Land der Anfrage (leer = Standard der Seite).
	 *
	 * @param \WP_REST_Request $request Anfrage.
	 * @return array{locale: string, country: string}
	 */
	private static function scope( $request ): array {
		$country = strtoupper( (string) $request['country'] );
		$scope   = I18n::scope( null, (string) $request['locale'], preg_match( '/^[A-Z]{2}$/', $country ) ? $country : '' );
		return array(
			'locale'  => $scope['locale'],
			'country' => $scope['country'],
		);
	}
}
