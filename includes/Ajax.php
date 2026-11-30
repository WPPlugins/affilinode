<?php
/**
 * Ajax- und Hybrid-Darstellung: signierte Platzhalter, gebündeltes Nachladen über REST.
 *
 * GET /wp-json/affilinode/v1/render?b[<block-id>]=<payload>.<sig>&rc[<block-id>]=DE&st[<block-id>]=1&c=AT
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class Ajax {

	private const MAX_BLOCKS = 30;
	private const RATE_LIMIT = 60;
	private const RATE_TTL   = 60;

	private static int $counter = 0;

	/**
	 * Signierte Nutzlast: Shortcode, abweichende Attribute, Beitrag.
	 *
	 * @param array $a Attribute.
	 */
	public static function payload( string $tag, array $a, int $post_id ): string {
		$defaults = Shortcodes::defaults( $tag );
		$atts     = array();
		foreach ( $a as $key => $value ) {
			if ( 'render' !== $key && isset( $defaults[ $key ] ) && (string) $value !== $defaults[ $key ] ) {
				$atts[ $key ] = (string) $value;
			}
		}
		$data = array(
			't' => $tag,
			'a' => $atts,
			'p' => $post_id,
		);
		/*
		 * Sprache der Seite (#126): Der Nachlader ist eine REST-Anfrage ohne Sprachpräfix – Polylang, WPML und
		 * TranslatePress kennen dort die Sprache der Seite nicht. Nur auf mehrsprachigen Sites, damit gecachte
		 * Platzhalter einsprachiger Sites gleich bleiben (dort gilt im Nachlader ohnehin die Sprache der Website).
		 */
		if ( '' === (string) ( $atts['locale'] ?? '' ) && '' !== Multilingual::provider() ) {
			$data['l'] = I18n::page_locale( $post_id ?: null );
		}
		return rtrim( strtr( base64_encode( (string) json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	/** Signatur der Platzhalter. Der Zusatz „affiliate-central-render“ bleibt, damit gecachte Seiten gültig bleiben. */
	public static function sign( string $payload ): string {
		return substr( hash_hmac( 'sha256', $payload, wp_salt( 'auth' ) . '|affiliate-central-render' ), 0, 32 );
	}

	/**
	 * Signatur prüfen und Nutzlast dekodieren.
	 *
	 * @return array{t: string, a: array, p: int, l: string}|null l: Sprache der Seite ('' = unbekannt).
	 */
	public static function verify( string $token ): ?array {
		if ( ! preg_match( '/^([A-Za-z0-9_-]{8,4000})\.([a-f0-9]{32})$/', $token, $m ) || ! hash_equals( self::sign( $m[1] ), $m[2] ) ) {
			return null;
		}
		$data = json_decode( (string) base64_decode( strtr( $m[1], '-_', '+/' ), true ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		// Gecachte Seiten aus 0.29 enthalten noch Platzhalter mit den alten Namen (ac_product …).
		$tag = is_array( $data ) ? Shortcodes::canonical( (string) ( $data['t'] ?? '' ) ) : '';
		if ( '' === $tag || ! is_array( $data['a'] ?? null ) ) {
			return null;
		}
		return array(
			't' => $tag,
			'a' => array_intersect_key( $data['a'], Shortcodes::defaults( $tag ) ),
			'p' => (int) ( $data['p'] ?? 0 ),
			'l' => preg_match( '/^[a-zA-Z]{2,3}(_[a-zA-Z0-9]+)*$/', (string) ( $data['l'] ?? '' ) ) ? (string) $data['l'] : '',
		);
	}

	/**
	 * Attribute einer geprüften Nutzlast (verify()), ohne eigenes locale mit der Sprache der Seite, aus der der
	 * Platzhalter stammt (#126) – Texte und Oberfläche der nachgeladenen Box in der Seitensprache.
	 *
	 * @param array{t: string, a: array, p: int, l: string} $data Ergebnis von verify().
	 * @return array<string, mixed>
	 */
	public static function atts( array $data ): array {
		$a = shortcode_atts( Shortcodes::defaults( $data['t'] ), $data['a'], $data['t'] );
		if ( '' === (string) ( $a['locale'] ?? '' ) && '' !== (string) ( $data['l'] ?? '' ) && array_key_exists( 'locale', $a ) ) {
			$a['locale'] = (string) $data['l'];
		}
		return $a;
	}

	/**
	 * Platzhalter mit Skeleton und reservierter Höhe (Modus ajax).
	 *
	 * @param array $a Attribute.
	 */
	public static function placeholder( string $tag, array $a, int $post_id, Renderer $renderer ): string {
		$payload = self::payload( $tag, $a, $post_id );
		$kind    = match ( $tag ) {
			'affilinode_product' => in_array( $a['template'], array( 'compact', 'card', 'horizontal' ), true ) ? $a['template'] : 'box',
			'affilinode_offers'  => 'offers',
			// Produktdetails rendern immer serverseitig; der Platzhalter erscheint nur, wenn die API ausfiel.
			'affilinode_details', 'affilinode_rating', 'affilinode_glance', 'affilinode_energy' => 'compact',
			// Gutscheine (#115): Karten wie die Angebote
			'affilinode_coupons' => 'offers',
			// Werbebanner (#170): eine Fläche wie die kompakte Zeile
			'affilinode_banner'  => 'compact',
			// Shop my Look (#172): Bild und Liste wie die Angebote
			'affilinode_look'    => 'offers',
			// Packungsgrößen (#121): Zeilen wie die Angebote
			'affilinode_packs'   => 'offers',
			'affilinode_tariffs' => 'offers',
			'affilinode_compare', 'affilinode_versus' => 'compare',
			'affilinode_button'  => 'button',
			'affilinode_price_history' => 'history',
			'affilinode_list', 'affilinode_amazon_list' => 'list' === $a['template'] ? 'rows' : 'grid',
			'affilinode_spare_parts' => 'list' === $a['template'] ? 'rows' : 'grid',
			'affilinode_accessories' => 'list' === $a['template'] ? 'rows' : 'grid',
			'affilinode_alternatives' => 'list' === $a['view'] ? 'rows' : 'grid',
			'affilinode_complements' => 'list' === $a['view'] ? 'rows' : 'grid',
			// Bester in der Kategorie (#109): Podium und Karten als Grid, list als Zeilen
			'affilinode_top' => 'list' === ( $a['view'] ?? '' ) ? 'rows' : 'grid',
			// Preis-Leistungs-Diagramm (#111): Skelett wie beim Preisverlauf
			'affilinode_scatter' => 'history',
			default      => 'card' === $a['template'] ? 'grid' : 'rows',
		};
		$html = $renderer->capture(
			'partials/skeleton',
			array(
				'kind'    => $kind,
				'rows'    => in_array( $tag, array( 'affilinode_offers', 'affilinode_tariffs' ), true ) ? max( 1, min( 8, (int) $a['limit'] ) ) : max( 1, (int) ( $a['limit'] ?? 0 ) ),
				'columns' => max( 2, min( 4, (int) ( $a['columns'] ?? 3 ) ) ),
				'scheme'  => $renderer->scheme(),
			)
		);
		$tag_name = 'button' === $kind ? 'span' : 'div';
		return '<' . $tag_name . ' class="acp-live acp-live--ajax" id="' . esc_attr( self::block_id() ) . '" data-acp-block="' . esc_attr( $payload . '.' . self::sign( $payload ) ) . '" data-acp-mode="ajax" aria-busy="true">' . $html . '</' . $tag_name . '>';
	}

	/**
	 * Server-HTML für Hybrid umschließen (Land und Preisstand für die clientseitige Prüfung).
	 *
	 * @param array $a    Attribute.
	 * @param array $meta country, checked, max (Höchstalter der Preise in Sekunden, #125; fehlt = Einstellung).
	 */
	public static function wrap( string $html, string $tag, array $a, int $post_id, array $meta ): string {
		$payload  = self::payload( $tag, $a, $post_id );
		$tag_name = 'affilinode_button' === $tag ? 'span' : 'div';
		$max      = (int) ( $meta['max'] ?? 0 ) > 0 ? ' data-acp-max="' . (int) $meta['max'] . '"' : '';
		return '<' . $tag_name . ' class="acp-live" id="' . esc_attr( self::block_id() ) . '" data-acp-block="' . esc_attr( $payload . '.' . self::sign( $payload ) ) . '" data-acp-mode="hybrid" data-acp-country="' . esc_attr( (string) $meta['country'] ) . '" data-acp-checked="' . (int) $meta['checked'] . '"' . $max . '>' . $html . '</' . $tag_name . '>';
	}

	private static function block_id(): string {
		return 'acp-b-' . ( ++self::$counter );
	}

	public static function register_routes(): void {
		Rest::route(
			'/render',
			array(
				'methods'             => 'GET',
				'callback'            => array( self::class, 'handle' ),
				// Public on purpose: visitors' browsers load the product boxes of (possibly cached) pages, so there is
				// no user and no nonce. Only blocks whose attributes carry the HMAC signature written into the page by
				// the server are rendered (verify()); requests are rate-limited per IP; the route only reads.
				'permission_callback' => '__return_true',
				'args'                => array(
					'b'  => array(
						'type'     => 'object',
						'required' => true,
					),
					'rc' => array( 'type' => 'object' ),
					'st' => array( 'type' => 'object' ),
					'c'  => array( 'type' => 'string' ),
				),
			)
		);
	}

	/**
	 * Mehrere Blöcke einer Seite in einem Request rendern.
	 *
	 * @param \WP_REST_Request $request Anfrage.
	 */
	public static function handle( $request ) {
		if ( ! self::rate_ok() ) {
			return new \WP_Error( 'acp_rate_limited', __( 'Too many requests.', 'affilinode' ), array( 'status' => 429 ) );
		}

		$blocks   = (array) $request->get_param( 'b' );
		$rendered = (array) $request->get_param( 'rc' );
		$stale    = (array) $request->get_param( 'st' );
		$chosen   = strtoupper( sanitize_text_field( (string) $request->get_param( 'c' ) ) );
		$out      = array();
		$geo_used = false;
		$country  = null;

		Shortcodes::$force_server = true;
		$shortcodes               = Plugin::instance()->shortcodes();
		// Der Nachlader läuft nach dem Seitenaufbau im Browser: abgelaufene Daten hier direkt erneuern, statt auf
		// WP-Cron zu warten – sonst bliebe auf voll gecachten Sites alter Stand (oder „nicht gefunden“) stehen.
		Plugin::instance()->repository()->set_sync( true );

		foreach ( array_slice( $blocks, 0, self::MAX_BLOCKS, true ) as $id => $token ) {
			$id = preg_replace( '/[^a-z0-9-]/', '', strtolower( (string) $id ) );
			if ( '' === $id ) {
				continue;
			}
			$data = self::verify( (string) $token );
			if ( null === $data ) {
				$out[ $id ] = null;
				continue;
			}
			$tag     = $data['t'];
			$a       = self::atts( $data );
			$default = I18n::scope( $data['p'] ?: null, (string) $a['locale'], (string) $a['country'] )['country'];
			$allowed = Geo::allowed( $default, (string) $a['countries'] );

			if ( '' !== (string) $a['country'] ) {
				$target = $default; // Land im Shortcode fest vorgegeben.
			} elseif ( preg_match( '/^[A-Z]{2}$/', $chosen ) && in_array( $chosen, $allowed, true ) ) {
				$target = $chosen;
			} else {
				$visitor  = Geo::visitor( $default, $allowed );
				$geo_used = $geo_used || Geo::enabled();
				$target   = $visitor['country'];
			}
			$country = $country ?? $target;

			$was = strtoupper( sanitize_text_field( (string) ( $rendered[ $id ] ?? '' ) ) );
			if ( '' !== $was && $was === $target && empty( $stale[ $id ] ) ) {
				$out[ $id ] = null; // Server-HTML ist aktuell.
				continue;
			}

			$html       = $shortcodes->render( $tag, $a, $data['p'], $target, 'hybrid' );
			$out[ $id ] = array(
				'html'    => $html,
				'country' => $shortcodes->last['country'],
				'checked' => (int) $shortcodes->last['checked'],
				// Höchstalter der Preise dieser Box in Sekunden (#125: max_age, Amazon höchstens 24 h) für loader.js
				'max'     => (int) ( $shortcodes->last['max'] ?? 0 ),
				/*
				 * Ohne diese Angabe sieht eine leere Box von außen gleich aus, ob das Produkt fehlt oder die API
				 * streikte (zu klären wäre das sonst nur als eingeloggter Redakteur).
				 * Keine Details, nur ob: Die Fehlermeldung selbst bleibt Redakteuren vorbehalten.
				 */
				'failed'  => $shortcodes->last_failed(),
			);
		}
		Shortcodes::$force_server = false;
		Plugin::instance()->repository()->set_sync( false );

		$response = new \WP_REST_Response(
			array(
				'country' => $country,
				'blocks'  => (object) $out,
			)
		);
		if ( $geo_used ) {
			$response->header( 'Cache-Control', 'no-store' );
			$response->header( 'Vary', 'Accept-Encoding' . ( '' !== Geo::header_name() ? ', ' . Geo::header_name() : '' ) );
		} else {
			$response->header( 'Cache-Control', 'private, max-age=60' );
			$response->header( 'Vary', 'Accept-Encoding' );
		}
		self::no_server_cache( $response );
		return $response;
	}

	/**
	 * Server-Caches vom Nachlader fernhalten.
	 *
	 * In der Praxis beobachtet: LiteSpeed Cache speichert REST-Antworten und hält sich dabei
	 * NICHT an \`Cache-Control: no-store\` – es gab \`x-litespeed-cache: hit\` mit
	 * \`x-litespeed-cache-control: public,max-age=604800\` zurück. Ein einziger fehlgeschlagener Abruf stand
	 * damit sieben Tage lang als leere Box auf der Seite, für jeden Besucher.
	 *
	 * LiteSpeed hört nur auf seinen eigenen Kopf, deshalb beides: der Kopf für den Webserver, die Aktion für
	 * das WordPress-Plugin (ohne LiteSpeed passiert dabei nichts).
	 *
	 * @param \WP_REST_Response $response Antwort.
	 */
	public static function no_server_cache( \WP_REST_Response $response ): void {
		$response->header( 'X-LiteSpeed-Cache-Control', 'no-cache' );
		do_action( 'litespeed_control_set_nocache', 'affilinode: lazy loader (prices, country, availability)' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache API hook.
	}

	/**
	 * IP des Besuchers: REMOTE_ADDR, hinter einem Proxy oder CDN über den Filter `affilinode_client_ip` (z. B. aus
	 * CF-Connecting-IP, nur wenn der Betreiber dem Kopf vertraut). Ungültige Werte ergeben ''. Für Rate-Limits und die
	 * MaxMind-Abfrage; gespeichert wird die IP nie.
	 */
	public static function client_ip(): string {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$ip = (string) filter_var( $ip, FILTER_VALIDATE_IP );
		$ip = Hooks::filter( 'client_ip', $ip );
		return is_string( $ip ) ? (string) filter_var( trim( $ip ), FILTER_VALIDATE_IP ) : '';
	}

	/**
	 * Einfaches Rate-Limit je IP-Hash (Transient, 60 s). Die IP selbst wird nicht gespeichert. Hinter einem Proxy zählt
	 * die IP aus dem Filter `affilinode_client_ip` (client_ip()) – sonst teilten sich alle Besucher die Grenze des Proxys.
	 */
	public static function rate_ok(): bool {
		$ip  = self::client_ip();
		$key = 'affilinode_rl_' . substr( hash_hmac( 'sha256', $ip, wp_salt( 'nonce' ) ), 0, 24 );
		return self::hit( $key, (int) Hooks::filter( 'render_rate_limit', self::RATE_LIMIT ), self::RATE_TTL );
	}

	/**
	 * Zähler mit Obergrenze: true = noch erlaubt (und gezählt), false = Grenze erreicht (dann wird nichts geschrieben,
	 * die Sperre verlängert sich nicht).
	 *
	 * Mit persistentem Object Cache (Redis, Memcached) im Object Cache (atomar, ohne Zeile in wp_options); ohne ihn
	 * ist der Transient der einzige Speicher, der über Anfragen hinweg hält – der Object Cache des Kerns lebt nur eine
	 * Anfrage lang und zählt nichts.
	 *
	 * @param string $key   Schlüssel (Name des Transients).
	 * @param int    $limit Höchstzahl je Zeitraum.
	 * @param int    $ttl   Zeitraum in Sekunden.
	 */
	public static function hit( string $key, int $limit, int $ttl ): bool {
		if ( function_exists( 'wp_using_ext_object_cache' ) && wp_using_ext_object_cache() && function_exists( 'wp_cache_incr' ) ) {
			wp_cache_add( $key, 0, 'affilinode_rl', $ttl );
			$count = wp_cache_incr( $key, 1, 'affilinode_rl' );
			if ( false !== $count ) {
				return (int) $count <= $limit;
			}
		}
		$hit = (int) get_transient( $key );
		if ( $hit >= $limit ) {
			return false;
		}
		set_transient( $key, $hit + 1, $ttl );
		return true;
	}
}
