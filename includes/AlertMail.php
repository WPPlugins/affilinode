<?php
/**
 * Versand der Preisalarm-Mails (#119): über WordPress (wp_mail der Site, wie bisher) oder über affilinode.
 *
 * Einstellung „Versand der Preisalarme“ (alert_mail):
 *   wordpress   wp_mail – nutzt auch SMTP-Plugins wie WP Mail SMTP. Adressen bleiben in WordPress.
 *   affilinode  POST /v1/mail/price-alert: affilinode baut die Mail aus Vorlagen (Sprache der Site) und verschickt sie
 *               über den im Konto eingestellten Weg – affilinode-Mailserver (optional mit eigener Absender-Domain)
 *               oder den eigenen SMTP-Server des Kontos. Die Adresse geht dafür an affilinode
 *               (Auftragsverarbeitung, siehe Datenschutztext in PriceAlerts.php).
 *
 * Lehnt affilinode ab, weil der Versand gerade nicht geht (nicht eingerichtet, pausiert, Kontingent, Netzwerk), geht
 * die Mail per wp_mail – abschaltbar über alert_mail_fallback. Gesperrte Adressen (unzustellbar, Spam-Meldung) und
 * Rate-Limits weichen NICHT aus: Sonst wäre die Sperrliste wirkungslos.
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class AlertMail {

	public const WORDPRESS  = 'wordpress';
	public const AFFILINODE = 'affilinode';

	/** Fehlercodes der API, bei denen wp_mail einspringen darf (siehe Dateikopf). */
	public const FALLBACK_CODES = array( 'mail_not_configured', 'mail_paused', 'quota_exceeded' );

	/** Zwischenspeicher für GET /v1/mail/status (Anzeige in den Einstellungen). */
	private const STATUS_TRANSIENT = 'affilinode_mail_status';

	/** Eingestellter Versandweg; ohne API-Schlüssel immer WordPress. */
	public static function route(): string {
		$route = (string) Settings::get( 'alert_mail' );
		return self::AFFILINODE === $route && '' !== Settings::api_key() ? self::AFFILINODE : self::WORDPRESS;
	}

	/**
	 * Eine Preisalarm-Mail verschicken.
	 *
	 * @param string               $kind    confirm | notify | unsubscribed | test.
	 * @param string               $to      Empfänger.
	 * @param string               $subject Betreff für wp_mail.
	 * @param string               $body    Text für wp_mail.
	 * @param array<string, mixed> $data    Daten für affilinode: alert (stock für „Wieder verfügbar“, #129), locale,
	 *                                      product, price, links.
	 */
	public static function send( string $kind, string $to, string $subject, string $body, array $data = array() ): bool {
		if ( self::AFFILINODE !== self::route() ) {
			return self::wp_mail( $to, $subject, $body );
		}
		$result = self::client()->price_alert_mail( self::payload( $kind, $to, $data ) );
		if ( $result['ok'] ) {
			return true;
		}
		if ( self::may_fallback( $result ) && ! empty( Settings::get( 'alert_mail_fallback' ) ) ) {
			return self::wp_mail( $to, $subject, $body );
		}
		return false;
	}

	/**
	 * Nutzlast für POST /v1/mail/price-alert – nur, was die Vorlage braucht.
	 *
	 * @param array<string, mixed> $data Daten des Alarms.
	 * @return array<string, mixed>
	 */
	public static function payload( string $kind, string $to, array $data ): array {
		$site    = function_exists( 'get_bloginfo' ) ? wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ) : '';
		$payload = array(
			'kind'  => $kind,
			'to'    => $to,
			'links' => array(),
		);
		// „Wieder verfügbar“ (#129): eigene Vorlagen beim Server; ohne Angabe Preisalarm
		if ( 'stock' === ( $data['alert'] ?? '' ) ) {
			$payload['alert'] = 'stock';
		}
		$locale = (string) ( $data['locale'] ?? '' );
		if ( '' !== $locale ) {
			$payload['locale'] = substr( $locale, 0, 20 );
		}
		if ( '' !== trim( $site ) ) {
			$payload['siteName'] = self::cut( trim( $site ), 120 );
		}
		$product = is_array( $data['product'] ?? null ) ? $data['product'] : array();
		if ( '' !== (string) ( $product['title'] ?? '' ) ) {
			$payload['product'] = array( 'title' => self::cut( wp_strip_all_tags( (string) $product['title'] ), 200 ) );
			if ( self::url_ok( (string) ( $product['url'] ?? '' ) ) ) {
				$payload['product']['url'] = (string) $product['url'];
			}
			// Kennung des Produkts in affilinode: damit prüft der Server die Preissenkung gegen die eigene Aufzeichnung
			if ( 1 === preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', (string) ( $product['id'] ?? '' ) ) ) {
				$payload['product']['id'] = strtolower( (string) $product['id'] );
			}
		}
		$price = array();
		foreach ( array( 'current' => 40, 'target' => 40, 'shop' => 80 ) as $key => $max ) {
			$value = trim( (string) ( $data['price'][ $key ] ?? '' ) );
			if ( '' !== $value ) {
				$price[ $key ] = self::cut( $value, $max );
			}
		}
		$country = strtoupper( trim( (string) ( $data['price']['country'] ?? '' ) ) );
		if ( 1 === preg_match( '/^[A-Z]{2}$/', $country ) ) {
			$price['country'] = $country;
		}
		if ( $price ) {
			$payload['price'] = $price;
		}
		foreach ( array( 'confirm', 'unsubscribe', 'page' ) as $key ) {
			$url = (string) ( $data['links'][ $key ] ?? '' );
			if ( self::url_ok( $url ) ) {
				$payload['links'][ $key ] = $url;
			}
		}
		$payload['links'] = (object) $payload['links'];
		return $payload;
	}

	/**
	 * Darf nach einer Ablehnung wp_mail einspringen? Ja bei Netzwerkfehlern, Serverfehlern und den FALLBACK_CODES;
	 * nein bei gesperrten Adressen, Rate-Limits und ungültigen Eingaben.
	 *
	 * @param array{ok: bool, code: int, data: ?array, error: ?string} $result Antwort des Clients.
	 */
	public static function may_fallback( array $result ): bool {
		$code = (int) ( $result['code'] ?? 0 );
		if ( 0 === $code || $code >= 500 ) {
			return true;
		}
		$error = is_array( $result['data']['error'] ?? null ) ? (string) ( $result['data']['error']['code'] ?? '' ) : '';
		return in_array( $error, self::FALLBACK_CODES, true );
	}

	/**
	 * Im Konto eingestellter Versandweg (GET /v1/mail/status), 10 Minuten zwischengespeichert.
	 *
	 * @return array<string, mixed>|null null = keine Antwort (Fehler steht in 'error').
	 */
	public static function status( bool $refresh = false ): ?array {
		if ( ! $refresh ) {
			$cached = get_transient( self::STATUS_TRANSIENT );
			if ( is_array( $cached ) ) {
				return $cached;
			}
		}
		if ( '' === Settings::api_key() ) {
			return null;
		}
		$result = self::client()->mail_status();
		$status = $result['ok'] && is_array( $result['data'] )
			? $result['data']
			: array( 'error' => (string) $result['error'] );
		set_transient( self::STATUS_TRANSIENT, $status, 10 * MINUTE_IN_SECONDS );
		return $status;
	}

	/**
	 * Lesbare Zusammenfassung des Kontowegs für die Einstellungen.
	 *
	 * @param array<string, mixed>|null $status Antwort von status().
	 */
	public static function describe( ?array $status ): string {
		if ( null === $status ) {
			return __( 'Enter the API key first.', 'affilinode' );
		}
		if ( isset( $status['error'] ) ) {
			/* translators: %s: error message */
			return sprintf( __( 'Status not available: %s', 'affilinode' ), (string) $status['error'] );
		}
		$way  = 'tenant_smtp' === ( $status['transport'] ?? '' )
			? __( 'your own SMTP server (set up in the affilinode account)', 'affilinode' )
			: __( 'the affilinode mail server', 'affilinode' );
		$text = sprintf(
			/* translators: 1: sending route, 2: sender */
			__( 'affilinode sends via %1$s, sender: %2$s.', 'affilinode' ),
			$way,
			(string) ( $status['from'] ?? '' )
		);
		$quota = is_array( $status['quota'] ?? null ) ? $status['quota'] : array();
		if ( isset( $quota['used'] ) ) {
			$text .= ' ' . ( null === ( $quota['limit'] ?? null )
				/* translators: %d: number of emails */
				? sprintf( __( '%d emails this month.', 'affilinode' ), (int) $quota['used'] )
				/* translators: 1: number of emails, 2: monthly limit */
				: sprintf( __( '%1$d of %2$d emails this month.', 'affilinode' ), (int) $quota['used'], (int) $quota['limit'] ) );
		}
		if ( ! empty( $status['reason'] ) ) {
			/* translators: %s: reason */
			$text .= ' ' . sprintf( __( 'Currently not possible: %s', 'affilinode' ), (string) $status['reason'] );
		}
		return $text;
	}

	/**
	 * Testmail an die Adresse des angemeldeten Admins (Knopf in den Einstellungen) – über den eingestellten Weg.
	 *
	 * @return array{ok: bool, message: string}
	 */
	public static function test( string $to ): array {
		if ( ! is_email( $to ) ) {
			return array(
				'ok'      => false,
				'message' => __( 'Your user account has no valid email address.', 'affilinode' ),
			);
		}
		$subject = __( 'Test email: price alerts', 'affilinode' );
		$body    = __( 'This test email shows that price alert emails of this website arrive.', 'affilinode' );
		if ( self::AFFILINODE !== self::route() ) {
			$ok = self::wp_mail( $to, $subject, $body );
			return array(
				'ok'      => $ok,
				/* translators: %s: email address */
				'message' => $ok ? sprintf( __( 'Test email sent via WordPress to %s.', 'affilinode' ), $to ) : __( 'WordPress could not send the email (wp_mail).', 'affilinode' ),
			);
		}
		$result = self::client()->price_alert_mail( self::payload( 'test', $to, array( 'locale' => function_exists( 'get_locale' ) ? str_replace( '_', '-', (string) get_locale() ) : '' ) ) );
		delete_transient( self::STATUS_TRANSIENT );
		return $result['ok']
			? array(
				'ok'      => true,
				/* translators: %s: email address */
				'message' => sprintf( __( 'Test email handed over to affilinode for %s – it arrives within about a minute.', 'affilinode' ), $to ),
			)
			: array(
				'ok'      => false,
				/* translators: %s: error message */
				'message' => sprintf( __( 'affilinode did not accept the test email: %s', 'affilinode' ), (string) $result['error'] ),
			);
	}

	/** Auf Zeichen (nicht Bytes) kürzen; ohne mbstring byteweise – die API kürzt nicht, sie lehnt Überlanges ab. */
	private static function cut( string $value, int $max ): string {
		return function_exists( 'mb_substr' ) ? mb_substr( $value, 0, $max, 'UTF-8' ) : substr( $value, 0, $max );
	}

	private static function url_ok( string $url ): bool {
		return '' !== $url && strlen( $url ) <= 2000 && (bool) preg_match( '#^https?://#i', $url );
	}

	private static function wp_mail( string $to, string $subject, string $body ): bool {
		return (bool) wp_mail( $to, $subject, $body, array( 'Content-Type: text/plain; charset=UTF-8' ) );
	}

	/** Eigener Client mit längerem Zeitlimit – Mails laufen im Hintergrund (Cron) oder nach einem Formular. */
	private static function client(): Client {
		return new Client( Settings::api_key(), 8 );
	}
}
