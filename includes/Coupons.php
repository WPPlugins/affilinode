<?php
/**
 * Gutschein-Box – [affilinode_coupons shop="…" merchant="…" product="…" limit="…"] (#115).
 *
 * Reine Helfer (ohne WordPress-Zustand außer Übersetzungen und Optionen, testbar in bin/coupons-test.php): Attribute
 * lesen, die Anfrage an GET /v1/coupons bauen, die Antwort in Karten für templates/coupons.php übersetzen (Wert,
 * Gültigkeit, Mindestbestellwert, verdeckter Code) und die Link-Attribute samt Tracking setzen.
 *
 * Gutscheine kommen aus den Netzwerken (Awin, Tradedoubler, Webgains, CJ) bzw. sind eigene des Kontos; Amazon nie.
 * „Code anzeigen“ deckt den Code auf, kopiert ihn und öffnet – wenn das Netzwerk es erlaubt (revealOpensLink) – den
 * Tracking-Link in einem neuen Tab (assets/js/coupons.js). Ohne JavaScript und auf AMP-Seiten steht der Code
 * sichtbar neben dem Link „Zum Shop“.
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class Coupons {

	/** Anzahl der Gutscheine (COUPON_LIMITS.publicLimit in @ac/shared ist die Obergrenze der API). */
	public const LIMIT = array(
		'default' => 6,
		'min'     => 1,
		'max'     => 50,
		// Unter einer Produktbox
		'box'     => 3,
	);

	/** Arten wie COUPON_KINDS in @ac/shared. */
	public const KINDS = array( 'code', 'offer', 'free_shipping' );

	/** Box-Art für Tracking und Klickstatistik. */
	public const KIND = 'coupons';

	/** Höchstzahl gemeldeter Kopien je IP und Stunde (#175) – schützt die Zähler vor Unsinn. */
	public const COPY_RATE_LIMIT = 30;

	public static function register_hooks(): void {
		add_action( 'rest_api_init', array( self::class, 'routes' ) );
	}

	/**
	 * POST affilinode/v1/code-copied { id } – „Code kopiert“ für eigene Rabattcodes (#175). coupons.js meldet das erste
	 * Kopieren einer Karte; die Site reicht es mit ihrem API-Schlüssel an POST /v1/creator-codes/:id/copied weiter.
	 */
	public static function routes(): void {
		Rest::route(
			'/code-copied',
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'record_copy' ),
				// Public on purpose: visitors' browsers report that they copied a discount code (no cookie, no IP
				// stored, only the code ID). Pages may be cached, so a nonce would expire. The ID must be a UUID,
				// requests are rate-limited per IP and the server ignores unknown or foreign codes.
				'permission_callback' => '__return_true',
				'args'                => array(
					'id' => array(
						'type'     => 'string',
						'required' => true,
					),
				),
			)
		);
	}

	/**
	 * Kopie an affilinode melden; antwortet immer 204 (Zählen darf die Seite nie stören).
	 *
	 * @param \WP_REST_Request $request Anfrage.
	 */
	public static function record_copy( $request ) {
		$response = new \WP_REST_Response( null, 204 );
		Ajax::no_server_cache( $response );
		$id = strtolower( trim( (string) $request->get_param( 'id' ) ) );
		if ( ! self::is_uuid( $id ) || ! self::copy_rate_ok() ) {
			return $response;
		}
		( new Client( Settings::api_key( Settings::all() ), 3 ) )->code_copied( $id );
		return $response;
	}

	/** Je IP höchstens COPY_RATE_LIMIT Meldungen je Stunde (IP nur als Hash im Transient-Namen). */
	private static function copy_rate_ok(): bool {
		$ip  = Ajax::client_ip();
		$key = 'affilinode_cc_' . substr( hash_hmac( 'sha256', $ip, wp_salt( 'nonce' ) ), 0, 24 );
		return Ajax::hit( $key, self::COPY_RATE_LIMIT, HOUR_IN_SECONDS );
	}

	/** UUID (Kennung eines eigenen Rabattcodes)? */
	public static function is_uuid( string $raw ): bool {
		return 1 === preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $raw );
	}

	/** Shop-ID des Kontos (UUID) aus dem Attribut shop, sonst ''. */
	public static function shop( string $raw ): string {
		$raw = strtolower( trim( $raw ) );
		return preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $raw ) ? $raw : '';
	}

	/** Händler (Name oder Kennung im Netzwerk) aus dem Attribut merchant: ohne HTML, höchstens 200 Zeichen. */
	public static function merchant( string $raw ): string {
		$raw = trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $raw ) ) );
		return function_exists( 'mb_substr' ) ? mb_substr( $raw, 0, 200 ) : substr( $raw, 0, 200 );
	}

	/** Anzahl aus dem Attribut limit (1–50, sonst Standard). */
	public static function limit( string $raw, int $default = self::LIMIT['default'] ): int {
		$n = (int) trim( $raw );
		return $n >= self::LIMIT['min'] ? min( self::LIMIT['max'], $n ) : $default;
	}

	/**
	 * Arten aus dem Attribut kind (code, offer, free_shipping mit Komma; „aktion“ und „versand“ als Alias).
	 *
	 * @return string[]
	 */
	public static function kinds( string $raw ): array {
		$alias = array(
			'codes'         => 'code',
			'gutschein'     => 'code',
			'aktion'        => 'offer',
			'offers'        => 'offer',
			'versand'       => 'free_shipping',
			'shipping'      => 'free_shipping',
			'free-shipping' => 'free_shipping',
		);
		$out   = array();
		foreach ( explode( ',', strtolower( $raw ) ) as $kind ) {
			$kind = trim( $kind );
			$kind = $alias[ $kind ] ?? $kind;
			if ( in_array( $kind, self::KINDS, true ) && ! in_array( $kind, $out, true ) ) {
				$out[] = $kind;
			}
		}
		return $out;
	}

	/**
	 * Anfrage an GET /v1/coupons (ohne leere Werte).
	 *
	 * @param array{shop?: string, merchant?: string, product?: string, kinds?: string[], limit?: int} $opt Werte.
	 * @return array<string, string>
	 */
	public static function query( array $opt ): array {
		$query = array();
		foreach ( array( 'shop', 'merchant', 'product' ) as $key ) {
			$value = trim( (string) ( $opt[ $key ] ?? '' ) );
			if ( '' !== $value ) {
				$query[ $key ] = $value;
			}
		}
		if ( ! empty( $opt['kinds'] ) ) {
			$query['kind'] = implode( ',', (array) $opt['kinds'] );
		}
		$query['limit'] = (string) max( self::LIMIT['min'], min( self::LIMIT['max'], (int) ( $opt['limit'] ?? self::LIMIT['default'] ) ) );
		return $query;
	}

	/** Gutscheine unter der Produktbox? Attribut coupons (1/0) vor der Einstellung. */
	public static function in_box( string $attr, bool $setting ): bool {
		$attr = strtolower( trim( $attr ) );
		if ( in_array( $attr, array( '1', 'true', 'yes', 'ja' ), true ) ) {
			return true;
		}
		if ( in_array( $attr, array( '0', 'false', 'no', 'nein' ), true ) ) {
			return false;
		}
		return $setting;
	}

	/** Überschrift: eigener Text, sonst „Gutscheine und Aktionen“ (unter der Box: „Gutscheine für …“). */
	public static function heading( string $custom, string $merchant = '' ): string {
		$custom = trim( $custom );
		if ( '' !== $custom && '0' !== $custom && '1' !== $custom ) {
			return $custom;
		}
		/* translators: %s: name of the shop or merchant */
		return '' !== $merchant ? sprintf( __( 'Vouchers for %s', 'affilinode' ), $merchant ) : __( 'Vouchers and deals', 'affilinode' );
	}

	/**
	 * Verdeckter Code für „Code anzeigen“: die ersten zwei Zeichen, der Rest als Punkte (höchstens sechs).
	 */
	public static function mask( string $code ): string {
		$chars = preg_split( '//u', $code, -1, PREG_SPLIT_NO_EMPTY ) ?: array();
		if ( count( $chars ) <= 2 ) {
			return str_repeat( '•', max( 3, count( $chars ) ) );
		}
		return implode( '', array_slice( $chars, 0, 2 ) ) . str_repeat( '•', min( 6, count( $chars ) - 2 ) );
	}

	/**
	 * Gültigkeit als Text: „Gültig bis 31.10.2026“, „Gültig ab 01.11.2026“, „Endet heute“, „Unbefristet“ ('' wenn
	 * ohne Ende und ohne Beginn – dann sagt die Box nichts dazu).
	 */
	public static function validity( ?string $starts, ?string $ends, ?int $now = null ): string {
		$now    = $now ?? time();
		$start  = null !== $starts && '' !== $starts ? strtotime( $starts ) : false;
		$end    = null !== $ends && '' !== $ends ? strtotime( $ends ) : false;
		$format = (string) get_option( 'date_format', 'd.m.Y' );
		if ( false !== $start && $start > $now ) {
			/* translators: %s: date */
			return sprintf( __( 'Valid from %s', 'affilinode' ), (string) wp_date( $format, $start ) ) . ( false !== $end ? ' ' . sprintf( /* translators: %s: date */ __( 'until %s', 'affilinode' ), (string) wp_date( $format, $end ) ) : '' );
		}
		if ( false === $end ) {
			return '';
		}
		if ( wp_date( 'Y-m-d', $end ) === wp_date( 'Y-m-d', $now ) ) {
			return __( 'Ends today', 'affilinode' );
		}
		/* translators: %s: date */
		return sprintf( __( 'Valid until %s', 'affilinode' ), (string) wp_date( $format, $end ) );
	}

	/** Wert für die Marke der Karte: „10 %“, „5,00 €“, sonst je Art („Gratis-Versand“, „Aktion“, „Gutschein“). */
	public static function badge( array $coupon ): string {
		$discount = is_array( $coupon['discount'] ?? null ) ? (string) ( $coupon['discount']['formatted'] ?? '' ) : '';
		if ( '' !== trim( $discount ) ) {
			return trim( $discount );
		}
		return match ( (string) ( $coupon['kind'] ?? '' ) ) {
			'free_shipping' => __( 'Free shipping', 'affilinode' ),
			'offer'         => __( 'Deal', 'affilinode' ),
			default         => __( 'Voucher', 'affilinode' ),
		};
	}

	/**
	 * Karten aus der Antwort der API: nur Einträge mit Titel; nie Amazon; Codes ohne Steuerzeichen; nur http(s)-Links.
	 *
	 * @param array    $data publicCouponsResponse.
	 * @param int|null $now  Zeitpunkt (Tests).
	 * @return array<int, array<string, mixed>>
	 */
	public static function cards( array $data, ?int $now = null ): array {
		$now   = $now ?? time();
		$cards = array();
		foreach ( (array) ( $data['items'] ?? array() ) as $coupon ) {
			if ( ! is_array( $coupon ) ) {
				continue;
			}
			$title = trim( wp_strip_all_tags( (string) ( $coupon['title'] ?? '' ) ) );
			$type  = (string) ( $coupon['shop']['type'] ?? '' );
			if ( '' === $title || 'amazon' === $type ) {
				continue;
			}
			// Abgelaufen, seit der Cache entstand: weglassen
			$ends = (string) ( $coupon['endsAt'] ?? '' );
			if ( '' !== $ends && false !== strtotime( $ends ) && strtotime( $ends ) <= $now ) {
				continue;
			}
			$code = trim( (string) preg_replace( '/[\x00-\x1F\x7F]/', '', (string) ( $coupon['code'] ?? '' ) ) );
			$url  = trim( (string) ( $coupon['url'] ?? '' ) );
			if ( '' !== $url && ! preg_match( '#^https?://#i', $url ) ) {
				$url = '';
			}
			$shop     = trim( (string) ( $coupon['shop']['name'] ?? '' ) );
			$merchant = trim( (string) ( $coupon['merchant']['name'] ?? '' ) );
			$min      = is_array( $coupon['minOrderValue'] ?? null ) ? trim( (string) ( $coupon['minOrderValue']['formatted'] ?? '' ) ) : '';
			$cards[]  = array(
				'id'          => (string) ( $coupon['id'] ?? '' ),
				'title'       => $title,
				'description' => trim( wp_strip_all_tags( (string) ( $coupon['description'] ?? '' ) ) ),
				'terms'       => trim( wp_strip_all_tags( (string) ( $coupon['terms'] ?? '' ) ) ),
				'kind'        => in_array( $coupon['kind'] ?? '', self::KINDS, true ) ? (string) $coupon['kind'] : 'offer',
				'code'        => $code,
				'masked'      => '' !== $code ? self::mask( $code ) : '',
				'badge'       => self::badge( $coupon ),
				'merchant'    => '' !== $merchant ? $merchant : $shop,
				'shop'        => array(
					'id'      => (string) ( $coupon['shop']['id'] ?? '' ),
					'type'    => $type,
					'name'    => $shop,
					'logoUrl' => (string) ( $coupon['shop']['logoUrl'] ?? '' ),
				),
				/* translators: %s: minimum order value with currency */
				'minimum'     => '' !== $min ? sprintf( __( 'Minimum order value %s', 'affilinode' ), $min ) : '',
				'validity'    => self::validity( isset( $coupon['startsAt'] ) ? (string) $coupon['startsAt'] : null, '' !== $ends ? $ends : null, $now ),
				'exclusive'   => ! empty( $coupon['exclusive'] ),
				'url'         => $url,
				// Kopieren öffnet den Link nur, wenn es einen gibt und das Netzwerk es erlaubt
				'opens'       => '' !== $url && ! empty( $coupon['revealOpensLink'] ),
				// Eigener Rabattcode des Creators (#175): „Code kopiert“ wird gezählt (coupons.js → /code-copied)
				'creator'     => 'creator' === ( $coupon['source'] ?? '' ) && self::is_uuid( (string) ( $coupon['id'] ?? '' ) ),
			);
		}
		return $cards;
	}

	/**
	 * Attribute des Links „Zum Shop“: href (mit Awin-Clickrefs, eigener Amazon-Tag-Logik und Filter offer_url wie bei
	 * Angeboten), rel sponsored, target, Tracking (track.js) und Klickstatistik (box-stats.js) mit Box-Art „coupons“.
	 *
	 * @param array $card Karte aus cards().
	 * @param array $ctx  Darstellungskontext (Shortcodes::ctx()).
	 * @return array<string, string>
	 */
	public static function link_attrs( array $card, array $ctx ): array {
		$offer = array(
			'url'  => (string) $card['url'],
			'shop' => (array) $card['shop'],
		);
		$url   = View::offer_url( $offer, array( 'kind' => self::KIND ) + $ctx );
		$attrs = array(
			'href' => $url,
			'rel'  => 'sponsored nofollow noopener',
		);
		if ( ! empty( $ctx['new_tab'] ) || ! empty( $card['opens'] ) ) {
			// Mit „Code kopieren und Shop öffnen“ immer neuer Tab – die Seite mit dem Code bleibt offen
			$attrs['target'] = '_blank';
		}
		if ( Amp::is_request() ) {
			$attrs['data-vars-affilinode-shop'] = (string) ( $card['shop']['name'] ?? '' );
			$attrs['data-vars-affilinode-kind'] = self::KIND;
		} elseif ( ! empty( $ctx['track']['on'] ) ) {
			$attrs['data-acp-shop']  = (string) ( $card['shop']['name'] ?? '' );
			$attrs['data-acp-track'] = (string) wp_json_encode(
				array(
					'productId' => '',
					'product'   => (string) $card['title'],
					'shop'      => (string) ( $card['shop']['name'] ?? '' ),
					'shopType'  => (string) ( $card['shop']['type'] ?? '' ),
					'template'  => self::KIND,
					'country'   => (string) ( $ctx['country'] ?? '' ),
					'postId'    => ! empty( $ctx['post'] ) ? (int) $ctx['post'] : null,
				)
			);
		}
		if ( ! empty( $ctx['box_stats'] ) ) {
			$attrs['data-acp-kind']  = self::KIND;
			$attrs['data-acp-title'] = 'short';
		}
		return $attrs;
	}
}
