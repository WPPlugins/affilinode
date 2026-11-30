<?php
/**
 * REST-Routen für den Shortcode-Generator. Der Browser spricht nur mit WordPress; der API-Key bleibt serverseitig.
 *
 * GET  affilinode/v1/search?q=&type=&limit=&locale=&post_id=
 * GET  affilinode/v1/lists?q=
 * GET  affilinode/v1/compat-systems?locale= – Systeme des Kompatibilitäts-Checks (#107)
 * POST affilinode/v1/preview  { shortcode, locale, post_id }
 * POST affilinode/v1/appearance  { values } – CSS der Live-Vorschau in den Einstellungen (nur manage_options)
 * POST affilinode/v1/template-preview  { source, css, type, slug } – Vorschau des Vorlagen-Editors (#79, nur manage_options)
 *
 * Alle Routen des Plugins gibt es zusätzlich unter dem alten Namensraum `affiliate-central/v1` (siehe route()).
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class Rest {

	public const NS = 'affilinode/v1';

	/** Namensraum bis 0.29 – bleibt als Alias registriert. */
	public const LEGACY_NS = 'affiliate-central/v1';

	public static function register_hooks(): void {
		add_action( 'rest_api_init', array( self::class, 'routes' ) );
	}

	/**
	 * Route unter `affilinode/v1` registrieren und zusätzlich unter dem alten Namensraum `affiliate-central/v1`.
	 *
	 * Der alte Namensraum muss bleiben: Der affilinode-Server schickt Webhooks an
	 * /wp-json/affiliate-central/v1/webhook, gecachte Seiten enthalten noch die alten Adressen zum Nachladen und
	 * zum Zählen, und Preisalarm-Mails verlinken auf …/affiliate-central/v1/price-alert/…. Im Index der REST-API
	 * erscheint nur der neue Namensraum.
	 *
	 * @param string $route Route, z. B. `/search`.
	 * @param array  $args  Argumente wie bei register_rest_route().
	 */
	public static function route( string $route, array $args ): void {
		register_rest_route( self::NS, $route, $args );
		$legacy                  = isset( $args['callback'] ) ? array( $args ) : $args;
		$legacy['show_in_index'] = false;
		register_rest_route( self::LEGACY_NS, $route, $legacy );
	}

	public static function routes(): void {
		Ajax::register_routes();
		PublicRoutes::register();
		Webhook::register_routes();

		self::route(
			'/search',
			array(
				'methods'             => 'GET',
				'callback'            => array( self::class, 'search' ),
				'permission_callback' => array( self::class, 'can_edit' ),
				'args'                => array(
					'q'       => array(
						'type'              => 'string',
						'default'           => '',
						'sanitize_callback' => array( self::class, 'clean_text' ),
					),
					'type'    => array(
						'type'              => 'string',
						'default'           => '',
						'sanitize_callback' => 'sanitize_key',
					),
					'limit'   => array(
						'type'    => 'integer',
						'default' => 20,
						'minimum' => 1,
						'maximum' => 50,
					),
					'locale'  => array(
						'type'              => 'string',
						'default'           => '',
						'sanitize_callback' => array( self::class, 'clean_locale' ),
					),
					'post_id' => array(
						'type'    => 'integer',
						'default' => 0,
					),
				),
			)
		);

		self::route(
			'/views',
			array(
				'methods'             => 'GET',
				'callback'            => array( self::class, 'views' ),
				'permission_callback' => array( self::class, 'can_edit' ),
			)
		);

		self::route(
			'/categories',
			array(
				'methods'             => 'GET',
				'callback'            => array( self::class, 'categories' ),
				'permission_callback' => array( self::class, 'can_edit' ),
				'args'                => array(
					'locale' => array(
						'type'              => 'string',
						'default'           => '',
						'sanitize_callback' => array( self::class, 'clean_locale' ),
					),
				),
			)
		);

		// Systeme des Kompatibilitäts-Checks (#107) für Block, Elementor und Generator
		self::route(
			'/compat-systems',
			array(
				'methods'             => 'GET',
				'callback'            => array( self::class, 'compat_systems' ),
				'permission_callback' => array( self::class, 'can_edit' ),
				'args'                => array(
					'locale' => array(
						'type'              => 'string',
						'default'           => '',
						'sanitize_callback' => array( self::class, 'clean_locale' ),
					),
				),
			)
		);

		self::route(
			'/titles',
			array(
				'methods'             => 'GET',
				'callback'            => array( self::class, 'titles' ),
				'permission_callback' => array( self::class, 'can_edit' ),
				'args'                => array(
					'ids'    => array(
						'type'              => 'string',
						'default'           => '',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'locale' => array(
						'type'              => 'string',
						'default'           => '',
						'sanitize_callback' => array( self::class, 'clean_locale' ),
					),
				),
			)
		);

		// „A vs B“ (#132): Paarungsvorschläge zu einem Produkt für den Shortcode-Generator
		self::route(
			'/versus-suggestions',
			array(
				'methods'             => 'GET',
				'callback'            => array( self::class, 'versus_suggestions' ),
				'permission_callback' => array( self::class, 'can_edit' ),
				'args'                => array(
					'product' => array(
						'type'              => 'string',
						'default'           => '',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'locale'  => array(
						'type'              => 'string',
						'default'           => '',
						'sanitize_callback' => array( self::class, 'clean_locale' ),
					),
				),
			)
		);

		self::route(
			'/lists',
			array(
				'methods'             => 'GET',
				'callback'            => array( self::class, 'lists' ),
				'permission_callback' => array( self::class, 'can_edit' ),
				'args'                => array(
					'q' => array(
						'type'              => 'string',
						'default'           => '',
						'sanitize_callback' => array( self::class, 'clean_text' ),
					),
				),
			)
		);

		self::route(
			'/preview',
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'preview' ),
				'permission_callback' => array( self::class, 'can_edit' ),
				'args'                => array(
					'shortcode' => array(
						'type'     => 'string',
						'required' => true,
					),
					'locale'    => array(
						'type'              => 'string',
						'default'           => '',
						'sanitize_callback' => array( self::class, 'clean_locale' ),
					),
					'post_id'   => array(
						'type'    => 'integer',
						'default' => 0,
					),
				),
			)
		);

		self::route(
			'/appearance',
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'appearance' ),
				'permission_callback' => array( self::class, 'can_manage' ),
				'args'                => array(
					'values' => array(
						'type'    => 'object',
						'default' => array(),
					),
				),
			)
		);

		// Live-Vorschau des Vorlagen-Editors (#79): ungespeicherte Vorlage mit Demo-Daten, speichert nichts
		self::route(
			'/template-preview',
			array(
				'methods'             => 'POST',
				'callback'            => array( TemplatesPage::class, 'rest_preview' ),
				'permission_callback' => array( self::class, 'can_manage' ),
				'args'                => array(
					'source' => array(
						'type'    => 'string',
						'default' => '',
					),
					'css'    => array(
						'type'    => 'string',
						'default' => '',
					),
					'type'   => array(
						'type'    => 'string',
						'default' => 'box',
					),
					'slug'   => array(
						'type'    => 'string',
						'default' => '',
					),
				),
			)
		);
	}

	/**
	 * Wer die Einstellungen ändern darf (Live-Vorschau der Darstellung), mit gültigem REST-Nonce.
	 *
	 * @param \WP_REST_Request $request Anfrage.
	 */
	public static function can_manage( $request ): bool {
		$nonce = (string) $request->get_header( 'x_wp_nonce' );
		return current_user_can( 'manage_options' ) && '' !== $nonce && false !== wp_verify_nonce( $nonce, 'wp_rest' );
	}

	/**
	 * CSS der Live-Vorschau in den Einstellungen (#71): ungespeicherte Formularwerte (nur Assets::APPEARANCE_KEYS)
	 * bereinigt wie beim Speichern, dann dieselbe Berechnung wie im Frontend. Eigenes CSS nur für Nutzer, die es
	 * ändern dürfen – sonst das gespeicherte. Speichert nichts.
	 *
	 * @param \WP_REST_Request $request Anfrage.
	 */
	public static function appearance( $request ) {
		$values   = (array) $request['values'];
		$settings = Settings::all();
		$fields   = Settings::fields();
		foreach ( Assets::APPEARANCE_KEYS as $key ) {
			if ( array_key_exists( $key, $values ) && isset( $fields[ $key ] ) && Settings::may_edit( $fields[ $key ] ) ) {
				$settings[ $key ] = Settings::sanitize( $key, $values[ $key ] );
			}
		}
		return rest_ensure_response( array( 'css' => Assets::inline_css( $settings ) ) );
	}

	/**
	 * Nur Redakteure, und nur mit gültigem REST-Nonce (Cookie-Authentifizierung).
	 *
	 * @param \WP_REST_Request $request Anfrage.
	 */
	public static function can_edit( $request ): bool {
		$nonce = (string) $request->get_header( 'x_wp_nonce' );
		return current_user_can( 'edit_posts' ) && '' !== $nonce && false !== wp_verify_nonce( $nonce, 'wp_rest' );
	}

	public static function clean_text( $value ): string {
		return mb_substr( sanitize_text_field( (string) $value ), 0, 100 );
	}

	public static function clean_locale( $value ): string {
		return preg_match( '/^[a-z]{2,3}(?:[_-][A-Za-z]{2})?$/', (string) $value ) ? (string) $value : '';
	}

	/**
	 * Fehler der affilinode-API an den Editor melden. Bewusst 503 statt 502: Cloudflare (und manche Proxys) ersetzen
	 * eine 502 des Servers durch eine eigene HTML-Seite – der Editor sähe dann nur „kein JSON“ statt des Grundes.
	 */
	public static function upstream_error( string $message, string $reason ): \WP_Error {
		if ( '' !== $reason ) {
			/* translators: 1: error message, 2: reason reported by the API or the connection */
			$message = sprintf( __( '%1$s (%2$s)', 'affilinode' ), $message, $reason );
		}
		return new \WP_Error( 'acp_api', $message, array( 'status' => 503 ) );
	}

	/**
	 * @param \WP_REST_Request $request Anfrage.
	 */
	public static function search( $request ) {
		$scope = self::scope( $request );
		$repo  = Plugin::instance()->repository();
		$data  = $repo->search( (string) $request['q'], (string) $request['type'], (int) $request['limit'], $scope['locale'], $scope['country'], true );
		if ( null === $data ) {
			return self::upstream_error( __( 'Search is unavailable right now.', 'affilinode' ), $repo->last_error() );
		}
		return rest_ensure_response( $data );
	}

	/**
	 * Kategorie-Sichten für die Auswahl im Editor.
	 *
	 * @param WP_REST_Request $request Anfrage.
	 */
	public static function views( $request ) {
		unset( $request );
		return rest_ensure_response( array( 'views' => Plugin::instance()->repository()->views() ) );
	}

	/**
	 * Produktarten für die Kategorie-Auswahl (Deal-Box). Nur Arten mit Produkten, abstrakte Oberarten
	 * bleiben drin – sie schließen ihre Unterarten ein.
	 *
	 * @param \WP_REST_Request $request Anfrage.
	 */
	public static function categories( $request ) {
		$locale = self::scope( $request )['locale'];
		$list   = array();
		foreach ( Plugin::instance()->repository()->categories( $locale ) as $cat ) {
			if ( (int) ( $cat['totalProductCount'] ?? 0 ) <= 0 ) {
				continue;
			}
			$list[] = array(
				'key'       => (string) ( $cat['key'] ?? '' ),
				'parentKey' => $cat['parentKey'] ?? null,
				'label'     => (string) ( $cat['labelPlural'] ?? $cat['label'] ?? '' ),
				'count'     => (int) $cat['totalProductCount'],
			);
		}
		return rest_ensure_response( array( 'categories' => $list ) );
	}

	/**
	 * Wählbare Systeme des Kompatibilitäts-Checks (#107) mit Art und Anzahl passender Produkte.
	 *
	 * @param \WP_REST_Request $request Anfrage.
	 */
	public static function compat_systems( $request ) {
		$result = Plugin::instance()->repository()->compat_systems( array(), self::scope( $request )['locale'] );
		if ( null === $result['data'] ) {
			$message = '' !== $result['message'] ? $result['message'] : __( 'The compatibility check is unavailable right now.', 'affilinode' );
			return self::upstream_error( $message, '' );
		}
		return rest_ensure_response( array( 'systems' => array_values( (array) ( $result['data']['systems'] ?? array() ) ) ) );
	}

	/**
	 * Titel zu bereits gewählten Produkten – damit in der Seitenleiste des Editors nicht nur IDs stehen.
	 *
	 * @param \WP_REST_Request $request Anfrage.
	 */
	public static function titles( $request ) {
		$ids = array_slice( Shortcodes::ids( (string) $request['ids'] ), 0, 30 );
		if ( ! $ids ) {
			return rest_ensure_response( array( 'titles' => array() ) );
		}
		$scope  = self::scope( $request );
		$data   = Plugin::instance()->repository()->products( $ids, $scope['locale'], $scope['country'] );
		$titles = array();
		foreach ( (array) ( $data['products'] ?? array() ) as $id => $item ) {
			// Repository::products() liefert die Produkte der API direkt (title oben), nicht Presenter::item()
			$title = $item['title'] ?? $item['product']['title'] ?? '';
			if ( is_string( $title ) && '' !== $title ) {
				$titles[ (string) $id ] = $title;
			}
		}
		return rest_ensure_response( array( 'titles' => $titles ) );
	}

	/**
	 * Partner für „A vs B“ (#132): Vorschläge der API zum gewählten Produkt (Titel und IDs, ohne Preise).
	 *
	 * @param \WP_REST_Request $request Anfrage.
	 */
	public static function versus_suggestions( $request ) {
		$id = Shortcodes::ids( (string) $request['product'] )[0] ?? '';
		if ( '' === $id ) {
			return rest_ensure_response( array( 'suggestions' => array() ) );
		}
		$scope = self::scope( $request );
		$list  = Plugin::instance()->repository()->versus_suggestions(
			array(
				'product' => $id,
				'limit'   => '6',
			),
			$scope['locale'],
			$scope['country']
		);
		return rest_ensure_response( array( 'suggestions' => VersusPages::clean_suggestions( $list ) ) );
	}

	/**
	 * @param \WP_REST_Request $request Anfrage.
	 */
	public static function lists( $request ) {
		$repo = Plugin::instance()->repository();
		$data = $repo->lists_index( (string) $request['q'] );
		if ( null === $data ) {
			return self::upstream_error( __( 'Lists are unavailable right now.', 'affilinode' ), $repo->last_error() );
		}
		return rest_ensure_response( $data );
	}

	/**
	 * Shortcode serverseitig mit den echten Templates rendern.
	 *
	 * @param \WP_REST_Request $request Anfrage.
	 */
	public static function preview( $request ) {
		$data = self::preview_data( (string) $request['shortcode'], (string) $request['locale'], (int) $request['post_id'] );
		return is_wp_error( $data ) ? $data : rest_ensure_response( $data );
	}

	/**
	 * Einen eigenen Shortcode mit den echten Templates serverseitig rendern (REST-Vorschau und Vorschau-Seite).
	 *
	 * @return array{html: string, scheme: string}|\WP_Error
	 */
	public static function preview_data( string $shortcode, string $locale, int $post_id ) {
		$parsed = self::parse( $shortcode );
		if ( null === $parsed ) {
			return new \WP_Error( 'acp_invalid', __( 'Invalid shortcode.', 'affilinode' ), array( 'status' => 400 ) );
		}
		[ $tag, $atts ] = $parsed;
		if ( $post_id && ! current_user_can( 'edit_post', $post_id ) ) {
			$post_id = 0;
		}
		if ( '' !== $locale && empty( $atts['locale'] ) ) {
			$atts['locale'] = $locale;
		}

		Shortcodes::$force_server = true;
		$shortcodes               = Plugin::instance()->shortcodes();
		$a                        = shortcode_atts( Shortcodes::defaults( $tag ), $atts, $tag );
		$html                     = $shortcodes->render( $tag, $a, $post_id );
		Shortcodes::$force_server = false;

		return array(
			'html'   => $html,
			'scheme' => (string) Settings::get( 'color_scheme' ),
		);
	}

	/**
	 * Genau einen eigenen Shortcode akzeptieren.
	 *
	 * @return array{0: string, 1: array}|null
	 */
	public static function parse( string $shortcode ): ?array {
		$shortcode = trim( wp_unslash( $shortcode ) );
		// Auch die alten Namen [ac_…]: Der Block „affilinode“ in Beiträgen aus 0.29 speichert sie noch.
		if ( strlen( $shortcode ) > 2000 || ! preg_match( '/^\[((?:affilinode|ac)_[a-z_]+)((?:\s[^\[\]]*)?)\]$/', $shortcode, $m ) || '' === Shortcodes::canonical( $m[1] ) ) {
			return null;
		}
		$atts = shortcode_parse_atts( trim( $m[2] ) );
		return array( Shortcodes::canonical( $m[1] ), is_array( $atts ) ? array_map( 'strval', array_filter( $atts, 'is_scalar' ) ) : array() );
	}

	/**
	 * @param \WP_REST_Request $request Anfrage.
	 */
	private static function scope( $request ): array {
		$post_id = (int) $request['post_id'];
		return I18n::scope( $post_id > 0 ? $post_id : null, (string) $request['locale'] );
	}
}
