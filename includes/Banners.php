<?php
/**
 * Bannerbox – [affilinode_banner id="…" shop="…" program="…" network="…" format="…" max_width="…"] (#170).
 *
 * Reine Helfer (ohne WordPress-Zustand außer Übersetzungen und dem Filter banner_consent, testbar in
 * bin/banners-test.php): Attribute lesen und prüfen, die Anfrage an GET /v1/banners bauen, Banner und Varianten aus der
 * Antwort wählen (Format, Breite – Regel wie pickBannerVariant in @ac/shared), Link-Attribute samt Tracking setzen.
 *
 * Ein Banner ist ein Motiv mit mehreren Formaten. Auslieferung `cdn`: Bild von unserem CDN, als <picture> mit einer
 * Quelle je Breite – bis zum Klick kein Zugriff Dritter. Auslieferung `network`: das Original des Netzwerks erst nach
 * Einwilligung (Platzhalter mit „Banner laden“, assets/js/banners.js); auf AMP-Seiten entfällt es. Nie Amazon.
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class Banners {

	/** Netzwerke wie BANNER_NETWORKS in @ac/shared. */
	public const NETWORKS = array( 'adcell', 'webgains', 'awin', 'tradedoubler', 'ebay', 'cj', 'other' );

	/** Format-Angabe wie BANNER_FORMAT_PATTERN in @ac/shared. */
	public const FORMAT_PATTERN = '/^(\d{2,4}x\d{2,4}|horizontal|vertical|square)$/';

	/** Höchstzahl der Banner-IDs und Banner je Anfrage (BANNER_LIMITS.publicLimit). */
	public const PUBLIC_LIMIT = 20;

	/** Banner je Anfrage ohne feste IDs – das erste mit passender Variante wird gezeigt. */
	public const QUERY_LIMIT = 5;

	/** Varianten im <picture> bzw. zur Auswahl im Browser (Auslieferung network). */
	public const MAX_SOURCES = 6;

	/** Grenzen von max_width in px. */
	public const WIDTH = array(
		'min' => 50,
		'max' => 4000,
	);

	/** Quellen im <picture> erst ab Fensterbreite = Bannerbreite + so viel (Ränder der Seite). */
	public const VIEWPORT_MARGIN = 32;

	/** Box-Art für Tracking, Awin clickref4 (#131) und Klickstatistik. */
	public const KIND = 'banner';

	/** Anzeigenamen der Netzwerke (BANNER_NETWORKS_META.label). */
	public const LABELS = array(
		'adcell'       => 'ADCELL',
		'webgains'     => 'Webgains',
		'awin'         => 'Awin',
		'tradedoubler' => 'Tradedoubler',
		'ebay'         => 'eBay Partner Network',
		'cj'           => 'CJ Affiliate',
	);

	private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/';

	/** Ist der Wert eine UUID (klein geschrieben)? */
	public static function is_uuid( string $value ): bool {
		return (bool) preg_match( self::UUID, $value );
	}

	/**
	 * Banner-IDs aus dem Attribut id (Komma, Reihenfolge bleibt, ohne Doppelte, höchstens PUBLIC_LIMIT).
	 *
	 * @return array{ids: string[], invalid: string[]}
	 */
	public static function ids( string $raw ): array {
		$ids     = array();
		$invalid = array();
		foreach ( explode( ',', strtolower( $raw ) ) as $id ) {
			$id = trim( $id );
			if ( '' === $id ) {
				continue;
			}
			if ( ! self::is_uuid( $id ) ) {
				$invalid[] = $id;
				continue;
			}
			if ( ! in_array( $id, $ids, true ) ) {
				$ids[] = $id;
			}
		}
		return array(
			'ids'     => array_slice( $ids, 0, self::PUBLIC_LIMIT ),
			'invalid' => $invalid,
		);
	}

	/** Shop-ID des Kontos (UUID) aus dem Attribut shop, sonst ''. */
	public static function shop( string $raw ): string {
		$raw = strtolower( trim( $raw ) );
		return self::is_uuid( $raw ) ? $raw : '';
	}

	/** Programm (ID oder Name) aus dem Attribut program: ohne HTML, höchstens 200 Zeichen. */
	public static function program( string $raw ): string {
		$raw = trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $raw ) ) );
		return function_exists( 'mb_substr' ) ? mb_substr( $raw, 0, 200 ) : substr( $raw, 0, 200 );
	}

	/** Netzwerk aus dem Attribut network (NETWORKS), sonst ''. */
	public static function network( string $raw ): string {
		$raw = strtolower( trim( $raw ) );
		return in_array( $raw, self::NETWORKS, true ) ? $raw : '';
	}

	/**
	 * Format aus dem Attribut format: „300x250“ (auch „300×250“, „300 x 250“), horizontal, vertical, square; leer =
	 * automatisch. null = ungültig.
	 */
	public static function format( string $raw ): ?string {
		$raw = strtolower( (string) preg_replace( '/\s+/', '', str_replace( array( '×', '*' ), 'x', trim( $raw ) ) ) );
		$raw = (string) preg_replace( '/px$/', '', $raw );
		$raw = match ( $raw ) {
			'quer', 'landscape' => 'horizontal',
			'hoch', 'portrait'  => 'vertical',
			'quadratisch'       => 'square',
			default             => $raw,
		};
		if ( '' === $raw ) {
			return '';
		}
		return preg_match( self::FORMAT_PATTERN, $raw ) ? $raw : null;
	}

	/** Größte Breite in px aus dem Attribut max_width (50–4000), sonst 0 = ohne Grenze. */
	public static function max_width( string $raw ): int {
		$n = (int) trim( (string) preg_replace( '/px$/i', '', trim( $raw ) ) );
		return $n >= self::WIDTH['min'] ? min( self::WIDTH['max'], $n ) : 0;
	}

	/** Laden des Originals (Auslieferung network): click (Standard) oder direct (Consent-Tool der Seite regelt das). */
	public static function consent( string $raw ): string {
		return 'direct' === strtolower( trim( $raw ) ) ? 'direct' : 'click';
	}

	/**
	 * Kennzeichnung am Banner: eigener Text (ohne HTML, höchstens 40 Zeichen), sonst die Anzeige-Kennzeichnung der
	 * Website (I18n::texts ad_label) bzw. „Ad“. Nie leer – Werbung bleibt gekennzeichnet.
	 *
	 * @param array $texts I18n::texts().
	 */
	public static function label( string $raw, array $texts ): string {
		$raw = trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $raw ) ) );
		$raw = function_exists( 'mb_substr' ) ? mb_substr( $raw, 0, 40 ) : substr( $raw, 0, 40 );
		if ( '' !== $raw && '0' !== $raw ) {
			return $raw;
		}
		$ad = trim( (string) ( $texts['ad_label'] ?? '' ) );
		return '' !== $ad ? $ad : __( 'Ad', 'affilinode' );
	}

	/**
	 * Anfrage an GET /v1/banners (ohne leere Werte). Mit festen IDs ohne limit (die API liefert sie alle), sonst
	 * QUERY_LIMIT Banner – das erste mit passender Variante wird gezeigt.
	 *
	 * @param array{ids?: string[], shop?: string, program?: string, network?: string} $opt Werte.
	 * @return array<string, string>
	 */
	public static function query( array $opt ): array {
		$query = array();
		$ids   = array_values( array_filter( (array) ( $opt['ids'] ?? array() ), array( self::class, 'is_uuid' ) ) );
		if ( $ids ) {
			$query['id'] = implode( ',', array_slice( $ids, 0, self::PUBLIC_LIMIT ) );
		}
		foreach ( array( 'shop', 'program', 'network' ) as $key ) {
			$value = trim( (string) ( $opt[ $key ] ?? '' ) );
			if ( '' !== $value ) {
				$query[ $key ] = $value;
			}
		}
		$query['limit'] = (string) ( $ids ? min( self::PUBLIC_LIMIT, count( $ids ) ) : self::QUERY_LIMIT );
		return $query;
	}

	/** Ausrichtung eines Formats wie bannerOrientation in @ac/shared: ab 1,5 : 1 quer, ab 1 : 1,5 hoch. */
	public static function orientation( int $width, int $height ): string {
		$ratio = $width / max( 1, $height );
		if ( $ratio >= 1.5 ) {
			return 'horizontal';
		}
		return $ratio <= 1 / 1.5 ? 'vertical' : 'square';
	}

	/** http(s)-Adresse, sonst ''. */
	private static function http( $url ): string {
		$url = trim( (string) $url );
		return preg_match( '#^https?://[^\s<>"\']+$#i', $url ) ? $url : '';
	}

	/**
	 * Ausspielbare Varianten eines Banners: cdn mit CDN-Bild (http(s), Demo-Daten auch data:image), network mit
	 * Original-Bild (http(s)) oder Original-Code; Maße 1–4000 px.
	 *
	 * @param array $banner publicBanner.
	 * @return array<int, array{id: string, width: int, height: int, kind: string, url: string, original: string, code: string, click: string}>
	 */
	public static function variants( array $banner ): array {
		$cdn = 'network' !== ( $banner['delivery'] ?? 'cdn' );
		$out = array();
		foreach ( (array) ( $banner['variants'] ?? array() ) as $v ) {
			if ( ! is_array( $v ) ) {
				continue;
			}
			$width  = (int) ( $v['width'] ?? 0 );
			$height = (int) ( $v['height'] ?? 0 );
			if ( $width < 1 || $height < 1 || $width > 4000 || $height > 4000 ) {
				continue;
			}
			$url      = (string) ( $v['url'] ?? '' );
			$url      = preg_match( '#^data:image/(png|jpe?g|gif|webp|svg\+xml);base64,[a-z0-9+/=]+$#i', $url ) ? $url : self::http( $url );
			$original = self::http( $v['originalUrl'] ?? '' );
			$code     = trim( (string) ( $v['code'] ?? '' ) );
			if ( $cdn ? '' === $url : ( '' === $original && '' === $code ) ) {
				continue;
			}
			$out[] = array(
				'id'       => (string) ( $v['id'] ?? '' ),
				'width'    => $width,
				'height'   => $height,
				'kind'     => 'html' === ( $v['kind'] ?? '' ) ? 'html' : 'image',
				'url'      => $cdn ? $url : '',
				'original' => $cdn ? '' : $original,
				'code'     => $cdn ? '' : $code,
				'click'    => self::http( $v['clickUrl'] ?? '' ),
			);
		}
		return $out;
	}

	/**
	 * Varianten für einen Platz, absteigend nach Breite (je Breite eine, die mit der größeren Fläche): die zum Format
	 * bzw. zur Ausrichtung passenden (ohne Treffer alle), davon die bis max_width (0 = alle); passt keine, nur die
	 * schmalste. Die erste ist die Wahl von pickBannerVariant in @ac/shared (breiteste passende, bei gleicher Breite die
	 * größere Fläche) – im <picture> folgen die schmaleren für kleinere Fenster.
	 *
	 * @param array<int, array> $variants variants().
	 * @return array<int, array>
	 */
	public static function candidates( array $variants, string $format = '', int $max_width = 0 ): array {
		$format = strtolower( $format );
		$exact  = preg_match( '/^(\d{2,4})x(\d{2,4})$/', $format, $m ) ? array( (int) $m[1], (int) $m[2] ) : null;
		$pool   = array_values(
			array_filter(
				$variants,
				static function ( array $v ) use ( $format, $exact ): bool {
					if ( null !== $exact ) {
						return $v['width'] === $exact[0] && $v['height'] === $exact[1];
					}
					return in_array( $format, array( 'horizontal', 'vertical', 'square' ), true ) ? self::orientation( $v['width'], $v['height'] ) === $format : true;
				}
			)
		);
		if ( ! $pool ) {
			$pool = array_values( $variants );
		}
		if ( ! $pool ) {
			return array();
		}
		$fitting = $max_width > 0 ? array_values( array_filter( $pool, static fn( array $v ): bool => $v['width'] <= $max_width ) ) : $pool;
		if ( ! $fitting ) {
			usort( $pool, static fn( array $a, array $b ): int => $a['width'] <=> $b['width'] );
			return array( $pool[0] );
		}
		usort( $fitting, static fn( array $a, array $b ): int => ( $b['width'] <=> $a['width'] ) ?: ( $b['width'] * $b['height'] <=> $a['width'] * $a['height'] ) );
		$out = array();
		foreach ( $fitting as $v ) {
			if ( ! isset( $out[ $v['width'] ] ) ) {
				$out[ $v['width'] ] = $v;
			}
		}
		return array_slice( array_values( $out ), 0, self::MAX_SOURCES );
	}

	/**
	 * Gewählte Variante wie pickBannerVariant in @ac/shared (erste der candidates()); null ohne Variante.
	 *
	 * @param array<int, array> $variants variants().
	 */
	public static function pick( array $variants, string $format = '', int $max_width = 0 ): ?array {
		return self::candidates( $variants, $format, $max_width )[0] ?? null;
	}

	/**
	 * Das erste ausspielbare Banner der Antwort (Reihenfolge der API bzw. der IDs) samt Varianten für den Platz: nie
	 * Amazon, nicht abgelaufen bzw. noch nicht gestartet (seit der Cache entstand), auf AMP-Seiten nur Auslieferung cdn.
	 *
	 * @param array    $data publicBannersResponse.
	 * @param int|null $now  Zeitpunkt (Tests).
	 * @return array{banner: array, candidates: array<int, array>, network: string}|null
	 */
	public static function choose( array $data, string $format, int $max_width, bool $amp = false, ?int $now = null ): ?array {
		$now = $now ?? time();
		foreach ( (array) ( $data['items'] ?? array() ) as $banner ) {
			if ( ! is_array( $banner ) || '' === (string) ( $banner['id'] ?? '' ) ) {
				continue;
			}
			if ( 'amazon' === ( $banner['shop']['type'] ?? '' ) || 'amazon' === ( $banner['network'] ?? '' ) ) {
				continue;
			}
			$ends   = (string) ( $banner['endsAt'] ?? '' );
			$starts = (string) ( $banner['startsAt'] ?? '' );
			if ( ( '' !== $ends && false !== strtotime( $ends ) && strtotime( $ends ) <= $now ) || ( '' !== $starts && false !== strtotime( $starts ) && strtotime( $starts ) > $now ) ) {
				continue;
			}
			if ( $amp && 'network' === ( $banner['delivery'] ?? '' ) ) {
				continue;
			}
			$candidates = self::candidates( self::variants( $banner ), $format, $max_width );
			if ( $candidates ) {
				return array(
					'banner'     => $banner,
					'candidates' => $candidates,
					'network'    => self::network_label( $banner ),
				);
			}
		}
		return null;
	}

	/** Name des Netzwerks für den Hinweis im Platzhalter: Netzwerk, sonst Shop, sonst „dem Partnerprogramm“. */
	public static function network_label( array $banner ): string {
		$network = (string) ( $banner['network'] ?? '' );
		if ( isset( self::LABELS[ $network ] ) ) {
			return self::LABELS[ $network ];
		}
		$shop = trim( (string) ( $banner['shop']['name'] ?? '' ) );
		return '' !== $shop ? $shop : __( 'the affiliate network', 'affilinode' );
	}

	/**
	 * Awin-Link (awin1.com) mit der Einwilligung der Seite als cons=1/0 – nur mit bekannter Einwilligung (true/false)
	 * und wenn der Link noch keinen Wert trägt. Wie withConsent() der Einbettung (embed-src/boxes/banner.ts).
	 */
	public static function with_consent( string $url, ?bool $consent ): string {
		if ( null === $consent || ! preg_match( '#^https?://(?:www\.)?awin1\.com(?:[:/?\#]|$)#i', $url ) || preg_match( '/[?&]cons=/i', $url ) ) {
			return $url;
		}
		$hash = '';
		$cut  = strpos( $url, '#' );
		if ( false !== $cut ) {
			$hash = substr( $url, $cut );
			$url  = substr( $url, 0, $cut );
		}
		return $url . ( str_contains( $url, '?' ) ? '&' : '?' ) . 'cons=' . ( $consent ? '1' : '0' ) . $hash;
	}

	/**
	 * Einwilligung für Awin-Links (Parameter cons) über den Filter `affilinode_banner_consent`: null = nichts anhängen
	 * (Standard), true → cons=1, false → cons=0. Kennt die Seite die Einwilligung erst im Browser, setzt banners.js
	 * cons beim Klick nach window.affilinodeConsent.
	 *
	 * @param array $banner publicBanner.
	 */
	public static function consent_flag( array $banner ): ?bool {
		/**
		 * Einwilligung des Besuchers für Awin-Bannerlinks (cons=1/0).
		 *
		 * @param bool|null $consent null = unbekannt (kein cons), true = eingewilligt, false = abgelehnt.
		 * @param array     $banner  Banner (publicBanner).
		 */
		$consent = Hooks::filter( 'banner_consent', null, $banner );
		return is_bool( $consent ) ? $consent : null;
	}

	/**
	 * Klick-Link einer Variante: Tracking-Link der Variante mit Box-Art „banner“ (Awin clickref4, eBay, Sub-ID, #131)
	 * und Filter offer_url wie bei Angeboten, dazu cons nach consent_flag(); '' ohne Link.
	 *
	 * @param array $banner  publicBanner.
	 * @param array $variant Variante aus variants().
	 * @param array $ctx     Darstellungskontext (Shortcodes::ctx()).
	 */
	public static function href( array $banner, array $variant, array $ctx ): string {
		if ( '' === (string) ( $variant['click'] ?? '' ) ) {
			return '';
		}
		$offer = array(
			'url'  => (string) $variant['click'],
			'shop' => (array) ( $banner['shop'] ?? array() ),
		);
		return self::with_consent( View::offer_url( $offer, array( 'kind' => self::KIND ) + $ctx ), self::consent_flag( $banner ) );
	}

	/**
	 * Attribute des Bannerlinks: href (href()), rel sponsored, target, Tracking (track.js), Klickstatistik je Box-Art
	 * (box-stats.js, „banner“) und je Banner (data-acp-banner für banners.js).
	 *
	 * @param array $banner  publicBanner.
	 * @param array $variant Variante aus variants().
	 * @param array $ctx     Darstellungskontext (Shortcodes::ctx()).
	 * @return array<string, string>
	 */
	public static function link_attrs( array $banner, array $variant, array $ctx ): array {
		$attrs = array(
			'href' => self::href( $banner, $variant, $ctx ),
			'rel'  => 'sponsored nofollow noopener',
		);
		if ( ! empty( $ctx['new_tab'] ) ) {
			$attrs['target'] = '_blank';
		}
		$shop = (string) ( $banner['shop']['name'] ?? '' );
		if ( Amp::is_request() ) {
			$attrs['data-vars-affilinode-shop'] = $shop;
			$attrs['data-vars-affilinode-kind'] = self::KIND;
		} elseif ( ! empty( $ctx['track']['on'] ) ) {
			$attrs['data-acp-shop']  = $shop;
			$attrs['data-acp-track'] = (string) wp_json_encode(
				array(
					'productId' => '',
					'product'   => (string) ( $banner['name'] ?? '' ),
					'shop'      => $shop,
					'shopType'  => (string) ( $banner['shop']['type'] ?? '' ),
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
		if ( ! Amp::is_request() ) {
			$attrs['data-acp-banner'] = (string) ( $banner['id'] ?? '' );
		}
		return $attrs;
	}

	/**
	 * Varianten für banners.js (Auslieferung network, im Attribut data-acp-banner-variants): Maße, Original-Bild bzw.
	 * -Code und Klick-Link. Das Skript nimmt die breiteste, die in den Platz passt (sonst die schmalste) – Reihenfolge
	 * wie candidates().
	 *
	 * @param array $banner     publicBanner.
	 * @param array $candidates candidates().
	 * @param array $ctx        Darstellungskontext.
	 * @return array<int, array{w: int, h: int, src: string, code: string, href: string}>
	 */
	public static function script_variants( array $banner, array $candidates, array $ctx ): array {
		return array_map(
			static fn( array $v ): array => array(
				'w'    => (int) $v['width'],
				'h'    => (int) $v['height'],
				// Bild vor Code: ein Bild braucht keinen iframe
				'src'  => (string) $v['original'],
				'code' => '' === (string) $v['original'] ? (string) $v['code'] : '',
				'href' => self::href( $banner, $v, $ctx ),
			),
			$candidates
		);
	}

	/**
	 * Media-Abfrage der <source> einer Variante: ab Fensterbreite = Bannerbreite + VIEWPORT_MARGIN.
	 */
	public static function media( int $width ): string {
		return '(min-width: ' . ( $width + self::VIEWPORT_MARGIN ) . 'px)';
	}

	// ─── Statistik je Banner (BoxStats::record_banners, POST /v1/banners/stats) ─────

	/** Höchstwerte je Meldung eines Browsers und Banner. */
	public const REPORT_MAX = array(
		'v'   => 10,
		'c'   => 5,
		'ids' => 20,
	);

	/** Höchstwerte je gesammeltem Banner bis zur Weiterleitung (Grenzen von bannerStatsReport) und Banner je Meldung. */
	public const PENDING_MAX = array(
		'v'   => 1000,
		'c'   => 100,
		'ids' => 50,
	);

	/** Höchstens so oft (Sekunden) an affilinode weiterleiten. */
	public const FORWARD_INTERVAL = 600;

	/**
	 * Meldung eines Browsers prüfen: nur UUIDs, Werte gedeckelt, gleiche Banner zusammengefasst, leere weg.
	 *
	 * @param array $rows Rohe Zeilen [{id, v, c}, …].
	 * @return array<string, array{v: int, c: int}> Banner-ID => Summen.
	 */
	public static function clean_stats( array $rows ): array {
		$out = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$id = strtolower( trim( (string) ( $row['id'] ?? '' ) ) );
			if ( ! self::is_uuid( $id ) || ( ! isset( $out[ $id ] ) && count( $out ) >= self::REPORT_MAX['ids'] ) ) {
				continue;
			}
			$out[ $id ] ??= array(
				'v' => 0,
				'c' => 0,
			);
			$out[ $id ]['v'] = min( self::REPORT_MAX['v'], $out[ $id ]['v'] + max( 0, (int) ( $row['v'] ?? 0 ) ) );
			$out[ $id ]['c'] = min( self::REPORT_MAX['c'], $out[ $id ]['c'] + max( 0, (int) ( $row['c'] ?? 0 ) ) );
		}
		return array_filter( $out, static fn( array $r ): bool => $r['v'] > 0 || $r['c'] > 0 );
	}

	/**
	 * Meldung zu den gesammelten Summen des Tages addieren (Option BoxStats::BANNER_OPTION) und entscheiden, ob
	 * weitergeleitet wird: höchstens alle FORWARD_INTERVAL Sekunden bzw. sofort bei neuem Tag. Neue Banner über
	 * PENDING_MAX['ids'] hinaus und Werte über die Grenzen fallen weg.
	 *
	 * @param array                              $state Gespeicherter Stand {day, rows, sent}.
	 * @param array<string, array{v: int, c: int}> $clean clean_stats().
	 * @return array{state: array{day: string, rows: array<string, array{v: int, c: int}>, sent: int}, send: array<int, array{id: string, v: int, c: int}>}
	 */
	public static function merge_stats( array $state, array $clean, int $now ): array {
		$day   = gmdate( 'Y-m-d', $now );
		$rows  = is_array( $state['rows'] ?? null ) ? $state['rows'] : array();
		$sent  = (int) ( $state['sent'] ?? 0 );
		$send  = array();
		$fresh = ( $state['day'] ?? $day ) !== $day;
		// Neuer Tag: die Summen des Vortags zuerst weiterleiten, dann neu sammeln
		if ( $fresh && $rows ) {
			$send = self::rows_of( $rows );
			$rows = array();
			$sent = $now;
		}
		foreach ( $clean as $id => $sum ) {
			if ( ! isset( $rows[ $id ] ) && count( $rows ) >= self::PENDING_MAX['ids'] ) {
				continue;
			}
			$rows[ $id ] ??= array(
				'v' => 0,
				'c' => 0,
			);
			$rows[ $id ]['v'] = min( self::PENDING_MAX['v'], (int) $rows[ $id ]['v'] + $sum['v'] );
			$rows[ $id ]['c'] = min( self::PENDING_MAX['c'], (int) $rows[ $id ]['c'] + $sum['c'] );
		}
		if ( ! $send && $rows && $now - $sent >= self::FORWARD_INTERVAL ) {
			$send = self::rows_of( $rows );
			$rows = array();
			$sent = $now;
		}
		return array(
			'state' => array(
				'day'  => $day,
				'rows' => $rows,
				'sent' => $sent,
			),
			'send'  => $send,
		);
	}

	/**
	 * Zeilen für POST /v1/banners/stats.
	 *
	 * @param array<string, array{v: int, c: int}> $rows Summen je Banner.
	 * @return array<int, array{id: string, v: int, c: int}>
	 */
	private static function rows_of( array $rows ): array {
		$out = array();
		foreach ( $rows as $id => $sum ) {
			$out[] = array(
				'id' => (string) $id,
				'v'  => (int) $sum['v'],
				'c'  => (int) $sum['c'],
			);
		}
		return array_slice( $out, 0, self::PENDING_MAX['ids'] );
	}
}
