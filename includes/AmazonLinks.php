<?php
/**
 * Amazon-Links in Beitragsinhalten erkennen (SiteStripe-Text- und -Bildlinks, Kurzlinks, alte iframe-Bildlinks):
 * reine Funktionen ohne WordPress, damit bin/sitestripe-migration-test.php sie prüfen kann. Genutzt vom Umzug
 * (MigrationPage: ASINs als Produkt-Aufträge, Tags an TrackingSync), vom Umschreiben (MigrationRewrite, PostRewrite)
 * und von LassoMigration (Ziel-URL eines Lasso-Links → ASIN).
 *
 * Quellen (Stand 10/2026): BELEGT – Amazon-Hilfe „Linking to Amazon“ (affiliate-program.amazon.com bzw.
 * partnernet.amazon.de, Thema GP38PJ6EUR6PFBEC: /dp/ASIN?tag=…) und „SiteStripe“ (GJMMT7G4C8K4Y3AY: Kurzlinks mit
 * eingebauter Tracking-ID); Bild- und iframe-Links samt Zählpixel aus veröffentlichten Beispielen (Amazon hat
 * SiteStripe-„Bild“ Ende 2023 eingestellt, alte Beiträge enthalten sie noch). Widget-Hosts ws-na/ws-eu/ws-fe laut
 * Konfiguration der Associates-Hilfeseiten. ANGENOMMEN – Pixel-Hosts außer ir-na (ir-de, ir-uk …), weitere Pfade
 * (/gp/aw/d/, /product-reviews/) und die Bedeutung von linkCode/ref_ (für uns ohne Belang).
 *
 * Formate:
 *   Produktlinks   https://www.amazon.<tld>/dp/<ASIN>?tag=<Tracking-ID>&linkCode=…&linkId=…, ebenso /gp/product/<ASIN>,
 *                  /gp/aw/d/<ASIN>, /exec/obidos/ASIN/<ASIN>, /product-reviews/<ASIN> und /<Slug>/dp/<ASIN>
 *   Kurzlinks      https://amzn.to/<Code>, https://amzn.eu/d/<Code> (auch amzn.asia, a.co) – Ziel nur durch Auflösen
 *                  (HTTP-Weiterleitung, PostRewrite::resolve_short()), nie automatisch
 *   Bildlinks      <a href="…/dp/<ASIN>?tag=…"><img src="//ws-eu.amazon-adsystem.com/widgets/q?…ASIN=<ASIN>…&tag=…"></a>
 *                  plus Zählpixel <img src="//ir-de.amazon-adsystem.com/e/ir?t=<Tag>&…&a=<ASIN>" …> direkt dahinter
 *   iframe-Links   <iframe src="//ws-eu.amazon-adsystem.com/widgets/q?ServiceVersion=20070822&OneJS=1&Operation=GetAdHtml
 *                  &MarketPlace=DE&…&tracking_id=<Tag>&…&asins=<ASIN>…"></iframe>, ältere rcm-*.amazon-adsystem.com/e/cm?…
 *   Tracking-ID    tag (Links und Bild-Widget), tracking_id (iframe), t (Zählpixel)
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class AmazonLinks {

	/** Hosts der Amazon-Kurzlinks (wie GoLinks::AMAZON_SHORT). */
	public const SHORT_HOSTS = array( 'amzn.to', 'amzn.eu', 'amzn.asia', 'a.co' );

	/** Arten eines Fundes: Textlink, Bildlink, iframe-Bildlink, allein stehende Adresse. */
	public const KINDS = array( 'text', 'image', 'iframe', 'url' );

	/** Höchstens so viele Funde je Beitrag (Schutz vor riesigen Inhalten). */
	public const MAX_FOUND = 500;

	/**
	 * Land eines Amazon-Marktplatzes nach der Endung (amazon.de → DE, amazon.co.uk → GB). Dieselbe Zuordnung wie die
	 * Marktplätze der Amazon-Schnittstelle im Server; amazon.at gibt es nicht (Österreich kauft bei amazon.de).
	 */
	public const TLD_COUNTRY = array(
		'de'     => 'DE',
		'fr'     => 'FR',
		'it'     => 'IT',
		'es'     => 'ES',
		'nl'     => 'NL',
		'se'     => 'SE',
		'pl'     => 'PL',
		'ie'     => 'IE',
		'co.uk'  => 'GB',
		'com.be' => 'BE',
		'com.tr' => 'TR',
		'ae'     => 'AE',
		'sa'     => 'SA',
		'eg'     => 'EG',
		'in'     => 'IN',
		'co.jp'  => 'JP',
		'sg'     => 'SG',
		'com.au' => 'AU',
		'ca'     => 'CA',
		'com.mx' => 'MX',
		'com.br' => 'BR',
		'com'    => 'US',
	);

	/**
	 * Länder, zu denen die Endung einer Tracking-ID passen kann. Amazon vergibt die Endung je Region, nicht je Land:
	 * -21 Europa und Indien (Deutschland, Großbritannien, Frankreich … tragen alle -21), -20 Nordamerika und Südamerika,
	 * -22 Japan, Australien, Singapur. Das Land folgt daraus nur, wenn die Website genau eines dieser Länder bedient
	 * (country_of_tag()) – sonst bleibt es offen.
	 */
	public const TAG_REGIONS = array(
		'21' => array( 'DE', 'FR', 'IT', 'ES', 'NL', 'SE', 'PL', 'IE', 'GB', 'BE', 'TR', 'AE', 'SA', 'EG', 'IN' ),
		'20' => array( 'US', 'CA', 'MX', 'BR' ),
		'22' => array( 'JP', 'AU', 'SG' ),
	);

	/**
	 * Land zu einer Tracking-ID aus ihrer Endung – nur, wenn es unter den Ländern der Website eindeutig ist.
	 *
	 * @param string   $tag       Tracking-ID, z. B. „meinblog-21“.
	 * @param string[] $countries Länder, die die Website bedient (Großbuchstaben).
	 * @return string Ländercode oder '' (Endung unbekannt, kein oder mehrere passende Länder).
	 */
	public static function country_of_tag( string $tag, array $countries ): string {
		if ( ! preg_match( '/-(\d{2})$/', trim( $tag ), $m ) || ! isset( self::TAG_REGIONS[ $m[1] ] ) ) {
			return '';
		}
		$fitting = array_values( array_unique( array_intersect( array_map( 'strtoupper', $countries ), self::TAG_REGIONS[ $m[1] ] ) ) );
		return 1 === count( $fitting ) ? $fitting[0] : '';
	}

	/** amazon.<tld> mit optionalem www./smile./m. – amazon.de, amazon.co.uk, amazon.com.be, amazon.com … */
	public static function is_amazon_host( string $host ): bool {
		return 1 === preg_match( '/^(?:(?:www|smile|m)\.)?amazon\.(?:com?\.)?[a-z]{2,3}$/', strtolower( $host ) );
	}

	public static function is_short_host( string $host ): bool {
		return in_array( strtolower( $host ), self::SHORT_HOSTS, true );
	}

	/** Widget-, iframe- und Pixel-Hosts: ws-eu/ws-na/ws-fe, rcm-eu/rcm-na/rcm-fe, ir-de/ir-na/… .amazon-adsystem.com */
	public static function is_widget_host( string $host ): bool {
		return 1 === preg_match( '/^(?:ws|rcm|ir)-[a-z]{2}\.amazon-adsystem\.com$/', strtolower( $host ) );
	}

	/**
	 * Eine Adresse lesen.
	 *
	 * @return array{type: string, asin: string, tag: string, host: string, url: string}|null type: product (Shop-Link),
	 *         short (Kurzlink, ASIN unbekannt), widget (Bild/iframe/Pixel) – null = keine Amazon-Adresse.
	 */
	public static function parse_url( string $url ): ?array {
		$url = trim( html_entity_decode( $url, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		if ( str_starts_with( $url, '//' ) ) {
			$url = 'https:' . $url;
		}
		if ( ! preg_match( '#^https?://#i', $url ) ) {
			return null;
		}
		$host = strtolower( (string) parse_url( $url, PHP_URL_HOST ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- pure function, also used without WordPress.
		$path = (string) parse_url( $url, PHP_URL_PATH ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- see above.
		$type = match ( true ) {
			self::is_amazon_host( $host ) => 'product',
			self::is_short_host( $host )  => 'short',
			self::is_widget_host( $host ) => 'widget',
			default                       => '',
		};
		if ( '' === $type ) {
			return null;
		}
		$params = self::query( $url );
		$asin   = '';
		if ( 'product' === $type && preg_match( '~/(?:dp|gp/product|gp/aw/d|exec/obidos/asin|o/asin|product-reviews|dp/product)/([A-Z0-9]{10})(?:[/?&#;]|$)~i', $path, $m ) ) {
			$asin = strtoupper( $m[1] );
		} elseif ( 'widget' === $type ) {
			// iframe: asins=…, Bild-Widget: ASIN=…, Zählpixel: a=…
			foreach ( array( 'asins', 'asin', 'a' ) as $key ) {
				$first = strtoupper( trim( explode( ',', $params[ $key ] ?? '' )[0] ) );
				if ( '' !== $first ) {
					$asin = $first;
					break;
				}
			}
		}
		if ( '' !== $asin && ! MigrationRequests::is_asin( $asin ) ) {
			$asin = '';
		}
		$tag = '';
		foreach ( 'widget' === $type ? array( 'tag', 'tracking_id', 't' ) : array( 'tag' ) as $key ) {
			if ( '' !== trim( $params[ $key ] ?? '' ) ) {
				$tag = trim( $params[ $key ] );
				break;
			}
		}
		return array(
			'type'    => $type,
			'asin'    => $asin,
			'tag'     => $tag,
			'host'    => $host,
			'url'     => $url,
			// Land aus der Adresse selbst (Endung, Host des Zählpixels, region=…) – '' bei Kurzlinks und amazon-Hosts ohne Land
			'country' => self::country_of_url( $type, $host, $params ),
		);
	}

	/**
	 * Land einer Amazon-Adresse (nur was die Adresse selbst sagt): Endung des Shops, Host des Zählpixels (ir-de), region
	 * bzw. MarketPlace im Bild- und iframe-Widget. Kurzlinks tragen kein Land.
	 *
	 * @param array<string, string> $params Parameter (Schlüssel klein, erster Wert).
	 */
	private static function country_of_url( string $type, string $host, array $params ): string {
		if ( 'product' === $type && preg_match( '/amazon\.((?:com?\.)?[a-z]{2,3})$/', $host, $m ) ) {
			return self::TLD_COUNTRY[ $m[1] ] ?? '';
		}
		if ( 'widget' !== $type ) {
			return '';
		}
		$codes = array();
		if ( preg_match( '/^(?:ws|rcm|ir)-([a-z]{2})\.amazon-adsystem\.com$/', $host, $m ) ) {
			$codes[] = strtoupper( $m[1] );
		}
		foreach ( array( 'region', 'marketplace' ) as $key ) {
			$codes[] = strtoupper( trim( $params[ $key ] ?? '' ) );
		}
		foreach ( $codes as $code ) {
			$code = 'UK' === $code ? 'GB' : $code;
			if ( 2 === strlen( $code ) && in_array( $code, self::TLD_COUNTRY, true ) ) {
				return $code;
			}
		}
		return '';
	}

	/**
	 * Parameter einer Adresse (Schlüssel klein, erster Wert gewinnt).
	 *
	 * @return array<string, string>
	 */
	public static function query( string $url ): array {
		$query  = (string) parse_url( $url, PHP_URL_QUERY ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- pure function.
		$params = array();
		foreach ( explode( '&', $query ) as $pair ) {
			$parts = explode( '=', $pair, 2 );
			$key   = strtolower( rawurldecode( $parts[0] ) );
			if ( '' !== $key && ! isset( $params[ $key ] ) ) {
				$params[ $key ] = rawurldecode( str_replace( '+', ' ', $parts[1] ?? '' ) );
			}
		}
		return $params;
	}

	/** Schlüssel eines Kurzlinks für den Speicher der aufgelösten Ziele: https://<host>/<Pfad> ohne Parameter. */
	public static function short_key( string $url ): string {
		$parsed = self::parse_url( $url );
		if ( null === $parsed || 'short' !== $parsed['type'] ) {
			return '';
		}
		$path = rtrim( (string) parse_url( $parsed['url'], PHP_URL_PATH ), '/' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- pure function.
		return '' === $path || ! preg_match( '#^/[A-Za-z0-9/_-]{2,64}$#', $path ) ? '' : 'https://' . $parsed['host'] . $path;
	}

	/**
	 * Amazon-Links eines Inhalts in der Reihenfolge ihres Auftretens.
	 *
	 * Erkannt werden <a href> auf Amazon-Produkte bzw. Kurzlinks (Text- oder Bildlink, ein direkt folgendes Zählpixel
	 * gehört dazu), iframe-Bildlinks von amazon-adsystem.com und Produkt- bzw. Kurzlinks, die allein in einer Zeile
	 * oder einem Absatz stehen. Adressen mitten im Text ohne Link bleiben außen vor.
	 *
	 * @param array<string, string> $resolved Kurzlink-Schlüssel (short_key()) → aufgelöste Zieladresse.
	 * @return array<int, array{html: string, kind: string, url: string, asin: string, tag: string, host: string, text: string, short: bool, offset: int}>
	 */
	public static function find( string $content, array $resolved = array() ): array {
		if ( ! preg_match( '/amazon\.|amzn\.|a\.co\/|amazon-adsystem/i', $content ) ) {
			return array();
		}
		$out = array();
		// iframe-Bildlinks (vor den Links: ein iframe enthält keinen Link, aber als Fallback oft eine Adresse)
		if ( preg_match_all( '#<iframe\b[^>]*?\bsrc\s*=\s*(["\'])([^"\']*amazon-adsystem\.com[^"\']*)\1[^>]*>.*?</iframe>#is', $content, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
			foreach ( $matches as $m ) {
				$parsed = self::parse_url( (string) $m[2][0] );
				if ( null !== $parsed ) {
					$out[] = self::entry( (string) $m[0][0], 'iframe', $parsed, '', (int) $m[0][1], $resolved );
				}
			}
		}
		// <a href="…">…</a>, optional gefolgt vom Zählpixel
		if ( preg_match_all( '#<a\b[^>]*?\bhref\s*=\s*(["\'])([^"\']+)\1[^>]*>(.*?)</a>(\s*(?:<br\s*/?>\s*)?<img\b[^>]*?amazon-adsystem\.com/e/ir\b[^>]*>)?#is', $content, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
			foreach ( $matches as $m ) {
				$parsed = self::parse_url( (string) $m[2][0] );
				if ( null === $parsed || 'widget' === $parsed['type'] || self::inside( $out, (int) $m[0][1] ) ) {
					continue;
				}
				$inner = (string) $m[3][0];
				$kind  = preg_match( '/<img\b/i', $inner ) ? 'image' : 'text';
				$text  = 'text' === $kind ? self::text( $inner ) : '';
				if ( 'image' === $kind && '' === $parsed['asin'] && preg_match( '#<img\b[^>]*?\bsrc\s*=\s*(["\'])([^"\']+)\1#i', $inner, $img ) ) {
					// Bild-Widget: ASIN steht notfalls nur im Bild (ASIN=…)
					$widget = self::parse_url( $img[2] );
					if ( null !== $widget && '' !== $widget['asin'] ) {
						$parsed['asin'] = $widget['asin'];
						$parsed['tag']  = '' !== $parsed['tag'] ? $parsed['tag'] : $widget['tag'];
					}
				}
				$out[] = self::entry( (string) $m[0][0], $kind, $parsed, $text, (int) $m[0][1], $resolved );
			}
		}
		// Adresse allein in einer Zeile bzw. einem Absatz (WordPress bettet sie sonst als Link ein)
		if ( preg_match_all( '#^[ \t]*(?:<p>)?[ \t]*(https?://[^\s<>"\'\[\]]+)[ \t]*(?:</p>)?[ \t]*$#mi', $content, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
			foreach ( $matches as $m ) {
				$parsed = self::parse_url( (string) $m[1][0] );
				if ( null === $parsed || 'widget' === $parsed['type'] || self::inside( $out, (int) $m[0][1] ) ) {
					continue;
				}
				$out[] = self::entry( trim( (string) $m[0][0] ), 'url', $parsed, '', (int) $m[0][1], $resolved );
			}
		}
		usort( $out, static fn( $a, $b ) => $a['offset'] <=> $b['offset'] );
		return array_slice( $out, 0, self::MAX_FOUND );
	}

	/**
	 * Zählpixel der alten SiteStripe-Ausgabe (1×1-Bild von ir-xx.amazon-adsystem.com/e/ir) im Inhalt. find() nimmt ein
	 * Pixel direkt hinter einem Link schon mit; hier stehen alle, auch die, die nicht unmittelbar hinter einem Link
	 * stehen (Zeilenumbruch, anderer Absatz, Seitenbauer). Das Umschreiben entfernt sie, sobald der Link ersetzt wird.
	 *
	 * @return array<int, array{html: string, kind: string, asin: string, tag: string, country: string, offset: int}>
	 */
	public static function pixels( string $content ): array {
		$out = array();
		if ( ! preg_match_all( '#<img\b[^>]*?\bsrc\s*=\s*(["\'])((?:https?:)?//ir-[a-z]{2}\.amazon-adsystem\.com/e/ir[^"\']*)\1[^>]*>#i', $content, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
			return $out;
		}
		foreach ( $matches as $m ) {
			$parsed = self::parse_url( (string) $m[2][0] );
			if ( null === $parsed || 'widget' !== $parsed['type'] ) {
				continue;
			}
			$out[] = array(
				'html'    => (string) $m[0][0],
				'kind'    => 'pixel',
				'asin'    => $parsed['asin'],
				'tag'     => $parsed['tag'],
				'country' => $parsed['country'],
				'offset'  => (int) $m[0][1],
			);
		}
		return array_slice( $out, 0, self::MAX_FOUND );
	}

	/**
	 * Alle Kurzlinks eines Inhalts (Schlüssel wie short_key()), ohne Dubletten.
	 *
	 * @return string[]
	 */
	public static function short_links( string $content ): array {
		$out = array();
		if ( ! preg_match_all( '#https?://(?:amzn\.to|amzn\.eu|amzn\.asia|a\.co)/[A-Za-z0-9/_-]+#i', $content, $matches ) ) {
			return $out;
		}
		foreach ( $matches[0] as $url ) {
			$key = self::short_key( (string) $url );
			if ( '' !== $key ) {
				$out[ $key ] = true;
			}
		}
		return array_keys( $out );
	}

	/**
	 * Ziel eines aufgelösten Kurzlinks prüfen: nur Amazon-Produktadressen zählen (eine Weiterleitung woandershin
	 * wird nie übernommen).
	 *
	 * @return array{asin: string, tag: string, url: string}|null
	 */
	public static function target( string $location ): ?array {
		$parsed = self::parse_url( $location );
		if ( null === $parsed || 'product' !== $parsed['type'] ) {
			return null;
		}
		return array(
			'asin'    => $parsed['asin'],
			'tag'     => $parsed['tag'],
			'url'     => $parsed['url'],
			'country' => $parsed['country'],
		);
	}

	/**
	 * Kennzahlen eines Inhalts für die Analyse: Links je Art, Kurzlinks (offen/aufgelöst), ASINs und Tags.
	 *
	 * @param array<string, string> $resolved Aufgelöste Kurzlinks.
	 * @return array{links: array<string, int>, short: int, unresolved: int, asins: string[], tags: string[], countries: array<string, string>, tag_of: array<string, string>}
	 */
	public static function scan( string $content, array $resolved = array() ): array {
		$links     = array_fill_keys( self::KINDS, 0 );
		$asins     = array();
		$tags      = array();
		$countries = array();
		$tag_of    = array();
		$short     = 0;
		$open      = 0;
		foreach ( self::find( $content, $resolved ) as $found ) {
			++$links[ $found['kind'] ];
			if ( $found['short'] ) {
				++$short;
				$open += '' === $found['asin'] ? 1 : 0;
			}
			if ( '' !== $found['asin'] ) {
				$asins[ $found['asin'] ] = true;
				// Land der ersten Fundstelle, die eines nennt; Tracking-ID für die Ableitung aus der Endung
				if ( '' !== $found['country'] && ! isset( $countries[ $found['asin'] ] ) ) {
					$countries[ $found['asin'] ] = $found['country'];
				}
				if ( '' !== $found['tag'] && ! isset( $tag_of[ $found['asin'] ] ) ) {
					$tag_of[ $found['asin'] ] = $found['tag'];
				}
			}
			if ( '' !== $found['tag'] ) {
				$tags[ $found['tag'] ] = true;
			}
		}
		return array(
			'links'      => $links,
			'short'      => $short,
			'unresolved' => $open,
			'asins'      => array_map( 'strval', array_keys( $asins ) ),
			'tags'       => array_map( 'strval', array_keys( $tags ) ),
			'countries'  => array_map( 'strval', $countries ),
			'tag_of'     => array_map( 'strval', $tag_of ),
		);
	}

	/**
	 * Erlaubt eine robots.txt den Abruf eines Pfads? Gruppe des eigenen User-Agent-Namens, sonst „*“; längste
	 * passende Regel gewinnt, bei Gleichstand Allow (RFC 9309); * und $ als Platzhalter. Ohne passende Gruppe erlaubt.
	 */
	public static function robots_allows( string $robots, string $path, string $agent = 'affilinode' ): bool {
		$groups  = array();
		$current = null;
		$last_ua = false;
		foreach ( preg_split( '/\r\n|\r|\n/', $robots ) ?: array() as $line ) {
			$line = trim( (string) preg_replace( '/#.*$/', '', $line ) );
			if ( ! preg_match( '/^([a-z-]+)\s*:\s*(.*)$/i', $line, $m ) ) {
				continue;
			}
			$field = strtolower( $m[1] );
			$value = trim( $m[2] );
			if ( 'user-agent' === $field ) {
				if ( ! $last_ua || null === $current ) {
					$groups[] = array(
						'agents' => array(),
						'rules'  => array(),
					);
					$current  = count( $groups ) - 1;
				}
				$groups[ $current ]['agents'][] = strtolower( $value );
				$last_ua                         = true;
			} elseif ( ( 'allow' === $field || 'disallow' === $field ) && null !== $current ) {
				$last_ua = false;
				if ( '' !== $value ) {
					$groups[ $current ]['rules'][] = array( 'allow' === $field, $value );
				}
			} else {
				$last_ua = false;
			}
		}
		$rules = null;
		foreach ( array( strtolower( $agent ), '*' ) as $wanted ) {
			foreach ( $groups as $group ) {
				if ( in_array( $wanted, $group['agents'], true ) ) {
					$rules = array_merge( $rules ?? array(), $group['rules'] );
				}
			}
			if ( null !== $rules ) {
				break;
			}
		}
		$best    = -1;
		$allowed = true;
		foreach ( $rules ?? array() as [ $allow, $pattern ] ) {
			$regex = '#^' . str_replace( array( '\*', '\$' ), array( '.*', '$' ), preg_quote( $pattern, '#' ) ) . '#';
			if ( preg_match( $regex, $path ) && ( strlen( $pattern ) > $best || ( strlen( $pattern ) === $best && $allow ) ) ) {
				$best    = strlen( $pattern );
				$allowed = $allow;
			}
		}
		return $allowed;
	}

	/**
	 * @param array{type: string, asin: string, tag: string, host: string, url: string, country: string} $parsed   parse_url().
	 * @param array<string, string>                                                                      $resolved Aufgelöste Kurzlinks.
	 * @return array{html: string, kind: string, url: string, asin: string, tag: string, host: string, country: string, text: string, short: bool, offset: int}
	 */
	private static function entry( string $html, string $kind, array $parsed, string $text, int $offset, array $resolved ): array {
		$short = 'short' === $parsed['type'];
		if ( $short ) {
			$target = self::target( (string) ( $resolved[ self::short_key( $parsed['url'] ) ] ?? '' ) );
			if ( null !== $target ) {
				$parsed['asin']    = $target['asin'];
				$parsed['tag']     = $target['tag'];
				$parsed['country'] = $target['country'];
			}
		}
		return array(
			'html'    => $html,
			'kind'    => $kind,
			'url'     => $parsed['url'],
			'asin'    => $parsed['asin'],
			'tag'     => $parsed['tag'],
			'host'    => $parsed['host'],
			'country' => (string) ( $parsed['country'] ?? '' ),
			'text'    => $text,
			'short'   => $short,
			'offset'  => $offset,
		);
	}

	/**
	 * Liegt die Stelle in einem schon gefundenen Abschnitt (z. B. Fallback-Link im iframe)?
	 *
	 * @param array<int, array{html: string, offset: int}> $found Bisherige Funde.
	 */
	private static function inside( array $found, int $offset ): bool {
		foreach ( $found as $item ) {
			if ( $offset >= $item['offset'] && $offset < $item['offset'] + strlen( $item['html'] ) ) {
				return true;
			}
		}
		return false;
	}

	/** Linktext ohne HTML, Leerraum zusammengefasst, höchstens 200 Zeichen. */
	private static function text( string $html ): string {
		$text = trim( (string) preg_replace( '/\s+/u', ' ', html_entity_decode( strip_tags( $html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- pure function, also used without WordPress.
		return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, 200 ) : substr( $text, 0, 200 );
	}
}
