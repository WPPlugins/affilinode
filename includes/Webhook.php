<?php
/**
 * Webhook-Empfänger für die Cache-Invalidierung.
 *
 * POST affilinode/v1/webhook
 *   X-AC-Event:     product.updated | product.deleted | list.updated | list.deleted | compare_table.updated |
 *                   compare_table.deleted | price_alert.mail_failed | ping
 *   X-AC-Delivery:  <uuid>
 *   X-AC-Signature: t=<unix>,v1=<hex(hmac_sha256(secret, "<t>.<body>"))>
 *   Body:           { id, event, createdAt, data: { siteId, ids: [...] } }
 *
 * Betroffene Cache-Einträge werden nur als abgelaufen markiert: Besucher sehen weiter die letzten Daten,
 * die Aktualisierung läuft im Hintergrund (Stale-while-revalidate).
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class Webhook {

	/** Maximal akzeptierte Abweichung des Zeitstempels (Replay-Schutz). */
	public const TOLERANCE = 300;
	/** Größter akzeptierter Body (500 IDs passen bequem hinein). */
	private const MAX_BODY = 128 * 1024;

	public static function register_routes(): void {
		Rest::route(
			'/webhook',
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'receive' ),
				// Public on purpose: the affilinode service calls it, not a logged-in WordPress user. Access is
				// granted only with a valid HMAC signature over the body (shared webhook secret, 5-minute window).
				'permission_callback' => array( self::class, 'permission' ),
			)
		);
	}

	public static function url(): string {
		// Vor `init` (Plugins werden geladen, Einstellungen schon gelesen) gibt es $wp_rewrite noch nicht –
		// rest_url() bricht dann mit einem Fatal Error ab. Dann die Adresse der REST-API ohne schöne Permalinks
		// (?rest_route=…), die auf jeder Site funktioniert.
		if ( ! ( ( $GLOBALS['wp_rewrite'] ?? null ) instanceof \WP_Rewrite ) || ! function_exists( 'rest_url' ) ) {
			$route = '/' . Rest::NS . '/webhook';
			return function_exists( 'home_url' ) ? home_url( '/?rest_route=' . $route ) : '?rest_route=' . $route;
		}
		return rest_url( Rest::NS . '/webhook' );
	}

	/**
	 * Prüft eine Signatur im Format t=…,v1=….
	 */
	public static function verify( string $secret, string $header, string $body, ?int $now = null ): bool {
		if ( '' === $secret || '' === $header ) {
			return false;
		}
		$parts = array();
		foreach ( explode( ',', $header ) as $part ) {
			$pair = explode( '=', trim( $part ), 2 );
			if ( 2 === count( $pair ) ) {
				$parts[ $pair[0] ] = $pair[1];
			}
		}
		if ( ! isset( $parts['t'], $parts['v1'] ) || ! ctype_digit( $parts['t'] ) ) {
			return false;
		}
		$timestamp = (int) $parts['t'];
		if ( abs( ( $now ?? time() ) - $timestamp ) > self::TOLERANCE ) {
			return false;
		}
		return hash_equals( hash_hmac( 'sha256', $timestamp . '.' . $body, $secret ), $parts['v1'] );
	}

	/**
	 * Zugriff nur mit gültiger Signatur (permission_callback der Route).
	 *
	 * @param \WP_REST_Request $request Anfrage.
	 * @return true|\WP_Error
	 */
	public static function permission( $request ) {
		$body   = (string) $request->get_body();
		$secret = Settings::decrypt( (string) Settings::get( 'webhook_secret' ) );
		if ( '' === $secret ) {
			return new \WP_Error( 'acp_webhook_disabled', 'Webhooks are not configured.', array( 'status' => 404 ) );
		}
		if ( strlen( $body ) > self::MAX_BODY || ! self::verify( $secret, (string) $request->get_header( 'x_ac_signature' ), $body ) ) {
			return new \WP_Error( 'acp_webhook_signature', 'Invalid signature.', array( 'status' => 401 ) );
		}
		return true;
	}

	/**
	 * @param \WP_REST_Request $request Anfrage.
	 */
	public static function receive( $request ) {
		// Die Route prüft die Signatur schon in permission(); hier noch einmal, falls receive() direkt aufgerufen wird.
		$allowed = self::permission( $request );
		if ( true !== $allowed ) {
			return $allowed;
		}
		$body = (string) $request->get_body();

		$payload = json_decode( $body, true );
		if ( ! is_array( $payload ) ) {
			return new \WP_Error( 'acp_webhook_payload', 'Invalid payload.', array( 'status' => 400 ) );
		}

		// Doppelte Zustellung (Wiederholung nach Timeout) nur einmal verarbeiten.
		$delivery = preg_replace( '/[^a-f0-9-]/', '', strtolower( (string) ( $payload['id'] ?? '' ) ) );
		if ( '' !== $delivery ) {
			$seen = 'affilinode_wh_' . md5( $delivery );
			if ( get_transient( $seen ) ) {
				return rest_ensure_response( array( 'ok' => true, 'duplicate' => true ) );
			}
			set_transient( $seen, 1, 2 * self::TOLERANCE );
		}

		$event = (string) ( $payload['event'] ?? '' );
		$ids   = array_values( array_filter( array_map( 'strval', (array) ( $payload['data']['ids'] ?? array() ) ), array( self::class, 'valid_id' ) ) );
		$count = 0;

		switch ( $event ) {
			case 'product.updated':
			case 'product.deleted':
				$count = Plugin::instance()->repository()->invalidate( 'product', $ids );
				break;
			case 'list.updated':
			case 'list.deleted':
				$count = Plugin::instance()->repository()->invalidate( 'list', $ids );
				break;
			// Gespeicherte Vergleichstabellen (seit affilinode-Migration 0127)
			case 'compare_table.updated':
			case 'compare_table.deleted':
				$count = Plugin::instance()->repository()->invalidate( 'compare_table', $ids );
				break;
			// Preisalarm-Mail über affilinode dauerhaft unzustellbar bzw. als Spam gemeldet (#119): Alarme der Adresse aus
			case 'price_alert.mail_failed':
				$emails = array_values( array_filter( array_map( 'strval', (array) ( $payload['data']['emails'] ?? array() ) ), 'is_email' ) );
				$count  = PriceAlerts::deactivate_emails( $emails );
				break;
			case 'ping':
				break;
			default:
				// Unbekannte Events bestätigen, damit neue Events ältere Plugin-Versionen nicht in Wiederholungen treiben.
				return rest_ensure_response( array( 'ok' => true, 'ignored' => true ) );
		}

		/**
		 * Nach der Verarbeitung eines Webhooks (z. B. um Seiten-Caches zu leeren).
		 *
		 * @param string   $event Event-Name.
		 * @param string[] $ids   Produkt- bzw. Listen-IDs.
		 */
		Hooks::action( 'webhook', $event, $ids );

		return rest_ensure_response(
			array(
				'ok'          => true,
				'invalidated' => $count,
			)
		);
	}

	public static function valid_id( string $id ): bool {
		return '' !== $id && strlen( $id ) <= 64 && (bool) preg_match( '/^[A-Za-z0-9_.:-]+$/', $id );
	}
}
