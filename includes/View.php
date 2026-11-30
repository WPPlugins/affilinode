<?php
/**
 * Schlanke Template-Helfer.
 *
 * Verwendet ausschließlich: esc_html, esc_attr, esc_url, __, _n, number_format_i18n, wp_date, get_option, wp_kses,
 * wp_allowed_protocols, apply_filters sowie (optional) is_multisite und get_current_blog_id.
 * bin/preview.php bildet genau diese Funktionen als Shims nach.
 *
 * Die Helfer liefern fertig escapte HTML-Schnipsel. Templates geben sie trotzdem erst beim echo frei
 * („escape late“): `echo wp_kses( View::stars( … ), View::allowed_html() );`, Attribute mit
 * `View::print_attrs()`, das jeden Wert beim echo mit esc_attr bzw. esc_url escaped.
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class View {

	private static int $uid = 0;

	/**
	 * Erlaubte Werte des Shortcode-Attributs box_kind: eigene Box-Art für die Auswertung (Awin clickref4, eBay
	 * „~b…“, Klickstatistik) statt des Shortcode-Namens. „widget“ setzt das Sidebar-Widget (Widget.php).
	 */
	public const BOX_KINDS = array( 'widget' );

	/** Maße von Produktbildern ohne Angabe auf AMP-Seiten (#78): Breite, Höhe. */
	public const AMP_IMAGE = array( 600, 600 );

	/** Maße der Shop-Logos auf AMP-Seiten (#78): Breite, Höhe (die Fläche im Stylesheet ist etwa 3:1). */
	public const AMP_LOGO = array( 120, 40 );

	/**
	 * Abfrageparameter der aktuellen Anfrage, aus der Adresse gelesen (REQUEST_URI) statt aus $_GET: öffentliche, nur lesende
	 * Formulare (Suche, Berater, Reise-Boxen) und die Weiterleitung /go/… . Verschachtelte Werte (acp_f[schluessel][]) bleiben
	 * erhalten; die Werte sind nicht bereinigt, das tun die Empfänger (Search::state(), Advisor::answers(), Travel::selection() …).
	 *
	 * @param string|null $uri Adresse (null = REQUEST_URI der Anfrage); nur für Tests.
	 * @return array<string, mixed>
	 */
	public static function request_query( ?string $uri = null ): array {
		if ( null === $uri ) {
			$uri = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		} else {
			$uri = esc_url_raw( $uri );
		}
		$query = wp_parse_url( $uri, PHP_URL_QUERY );
		$q     = array();
		if ( is_string( $query ) && '' !== $query ) {
			wp_parse_str( $query, $q );
		}
		return $q;
	}

	/** Eindeutige ID pro Seitenaufruf (Galerie-Radios, ARIA-Verknüpfungen). */
	public static function uid( string $prefix = 'acp' ): string {
		return $prefix . '-' . ( ++self::$uid );
	}

	/**
	 * URL für src/href – erlaubt zusätzlich Bild-Data-URIs (Demo-Daten). Rückgabe ist attributsicher escaped.
	 */
	public static function url( ?string $url ): string {
		$url = trim( (string) $url );
		if ( preg_match( '#^data:image/(png|jpe?g|gif|webp|avif|svg\+xml);base64,[a-z0-9+/=]+$#i', $url ) ) {
			return esc_attr( $url );
		}
		return esc_url( $url );
	}

	/** `srcset` Kandidat für Kandidat escapen. */
	public static function srcset( ?string $srcset ): string {
		$out = array();
		foreach ( preg_split( '/,\s+/', trim( (string) $srcset ) ) as $candidate ) {
			if ( preg_match( '/^(\S+)\s+(\d+(?:\.\d+)?[wx])$/', trim( $candidate ), $m ) ) {
				$url = self::url( $m[1] );
				if ( '' !== $url ) {
					$out[] = $url . ' ' . $m[2];
				}
			}
		}
		return implode( ', ', $out );
	}

	/**
	 * Bild als Daten für Skripte (variants.js baut daraus ein <img> per DOM): Adressen unescaped für JSON, nur http(s)
	 * bzw. Bild-Data-URIs. null ohne brauchbares Bild.
	 *
	 * @param array|null $image publicImage.
	 * @param array      $opt   sizes, alt.
	 * @return array{src: string, srcset: string, sizes: string, alt: string, width: int, height: int}|null
	 */
	public static function img_data( ?array $image, array $opt = array() ): ?array {
		$raw = trim( (string) ( $image['url'] ?? '' ) );
		$src = preg_match( '#^data:image/(png|jpe?g|gif|webp|avif|svg\+xml);base64,[a-z0-9+/=]+$#i', $raw ) ? $raw : esc_url_raw( $raw, array( 'http', 'https' ) );
		if ( '' === $src ) {
			return null;
		}
		$srcset = array();
		foreach ( preg_split( '/,\s+/', trim( (string) ( $image['srcset'] ?? '' ) ) ) as $candidate ) {
			if ( preg_match( '/^(\S+)\s+(\d+(?:\.\d+)?[wx])$/', trim( $candidate ), $m ) ) {
				$url = esc_url_raw( $m[1], array( 'http', 'https' ) );
				if ( '' !== $url ) {
					$srcset[] = $url . ' ' . $m[2];
				}
			}
		}
		return array(
			'src'    => $src,
			'srcset' => implode( ', ', $srcset ),
			'sizes'  => (string) ( $opt['sizes'] ?? '' ),
			'alt'    => (string) ( $opt['alt'] ?? $image['alt'] ?? '' ),
			'width'  => (int) ( $opt['width'] ?? $image['width'] ?? 0 ),
			'height' => (int) ( $opt['height'] ?? $image['height'] ?? 0 ),
		);
	}

	/**
	 * <img> mit width/height, lazy loading und – falls geliefert – srcset/sizes.
	 *
	 * @param array|null $image publicImage.
	 * @param array      $opt   class, sizes, eager, alt, width, height.
	 */
	public static function img( ?array $image, array $opt = array() ): string {
		if ( ! $image || empty( $image['url'] ) ) {
			return '';
		}
		$src = self::url( $image['url'] );
		if ( '' === $src ) {
			return '';
		}
		$width  = $opt['width'] ?? $image['width'] ?? null;
		$height = $opt['height'] ?? $image['height'] ?? null;
		$amp    = Amp::is_request();
		if ( $amp && ( ! $width || ! $height ) ) {
			// AMP (#78): Das AMP-Plugin macht aus <img> ein <amp-img> und braucht dafür Maße. Produktbilder stehen in
			// Rahmen mit festem Seitenverhältnis (object-fit: contain) – quadratisch passt dort immer.
			[ $width, $height ] = self::AMP_IMAGE;
		}
		$html = '<img src="' . $src . '" alt="' . esc_attr( $opt['alt'] ?? $image['alt'] ?? '' ) . '"';
		if ( $width && $height ) {
			$html .= ' width="' . (int) $width . '" height="' . (int) $height . '"';
		}
		$srcset = self::srcset( $image['srcset'] ?? null );
		if ( '' !== $srcset && ! empty( $opt['sizes'] ) ) {
			$html .= ' srcset="' . $srcset . '" sizes="' . esc_attr( $opt['sizes'] ) . '"';
		}
		// AMP kennt bei <img> nur loading="lazy" – das erste Bild lädt dort ohne Angabe sofort
		if ( empty( $opt['eager'] ) || ! $amp ) {
			$html .= ' loading="' . ( empty( $opt['eager'] ) ? 'lazy' : 'eager' ) . '"';
		}
		$html .= ' decoding="async"';
		if ( ! empty( $opt['class'] ) ) {
			$html .= ' class="' . esc_attr( $opt['class'] ) . '"';
		}
		return $html . '>';
	}

	/**
	 * Attribute, deren Wert eine URL ist (Ausgabe mit esc_url statt esc_attr).
	 */
	private const URL_ATTRS = array( 'href', 'src', 'data-content-target' );

	/**
	 * href, rel, target und Tracking-Daten für Affiliate-Links als Liste Name => Wert (unescaped).
	 * Ausgabe im Template mit View::print_attrs(), das jeden Wert beim echo escaped.
	 *
	 * @param array      $offer publicOffer.
	 * @param array      $ctx   Darstellungskontext (new_tab, track, position, list, country, post).
	 * @param array|null $item  Anzeige-Modell (für Tracking).
	 * @return array<string, string>
	 */
	public static function link_attr_list( array $offer, array $ctx, ?array $item = null ): array {
		$url   = self::offer_url( $offer, $ctx, $item );
		// „In den Amazon-Warenkorb“ (#80): nur Buttons, nur mit Einstellung, nur aktuelle Amazon-Angebote
		if ( self::cart_button( $offer, $ctx ) ) {
			$url = self::amazon_cart_url( $url );
		}
		$href  = self::go( $url, $offer, $ctx, $item );
		$attrs = array(
			'href' => $href,
			'rel'  => 'sponsored nofollow noopener',
		);
		// Über die eigene Weiterleitung (/go/…): Ziel-Domain für die Analytics-Meldung (track.js, link_domain)
		if ( $href !== $url ) {
			$attrs['data-acp-dest'] = strtolower( (string) parse_url( $url, PHP_URL_HOST ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- View runs without WordPress in bin/preview.php.
		}
		if ( ! empty( $ctx['new_tab'] ) ) {
			$attrs['target'] = '_blank';
		}
		if ( $item && Amp::is_request() ) {
			// AMP (#78): kein track.js. Stattdessen Variablen für eine eigene amp-analytics-Konfiguration der Website
			// (Klick-Auslöser auf a[data-vars-affilinode-shop], ${affilinodeShop}, ${affilinodeProduct}, ${affilinodeKind}).
			$attrs['data-vars-affilinode-shop']    = self::shop_name( $offer );
			$attrs['data-vars-affilinode-product'] = (string) $item['product']['id'];
			$attrs['data-vars-affilinode-kind']    = in_array( $ctx['kind'] ?? '', self::BOX_KINDS, true ) ? (string) $ctx['kind'] : (string) ( $ctx['template'] ?? '' );
		} elseif ( ! empty( $ctx['track']['on'] ) && $item ) {
			// Nur Werte, die ohnehin sichtbar sind: Shopname (ersatzweise Shoptyp) und die zentrale Produkt-ID.
			$attrs['data-acp-shop']    = self::shop_name( $offer );
			$attrs['data-acp-product'] = (string) $item['product']['id'];
			$attrs['data-acp-track']   = self::track_json( $offer, $ctx, $item );
		}
		if ( ! empty( $ctx['track']['content'] ) ) {
			$attrs['data-content-target'] = $url;
		}
		// Klickstatistik je Box-Art und Titel (BoxStats.php): nur Darstellungsart, keine Kennung des Lesers. Das
		// Sidebar-Widget zählt als eigene Art (BOX_KINDS), gleich welche Darstellung es zeigt.
		if ( ! empty( $ctx['box_stats'] ) ) {
			$attrs['data-acp-kind']  = in_array( $ctx['kind'] ?? '', self::BOX_KINDS, true ) ? (string) $ctx['kind'] : (string) ( $ctx['template'] ?? '' );
			$attrs['data-acp-title'] = (string) ( $item['title_style'] ?? 'short' );
		}
		return $attrs;
	}

	/**
	 * href, rel, target und Tracking-Daten für Affiliate-Links als fertiger, escapter Attribut-String
	 * (ohne führendes Leerzeichen). Für Code, der HTML als String zusammensetzt; Templates nehmen
	 * View::print_attrs( View::link_attr_list( … ) ).
	 *
	 * @param array      $offer publicOffer.
	 * @param array      $ctx   Darstellungskontext (new_tab, track, position, list, country, post).
	 * @param array|null $item  Anzeige-Modell (für Tracking).
	 */
	public static function link_attrs( array $offer, array $ctx, ?array $item = null ): string {
		return ltrim( self::attrs_html( self::link_attr_list( $offer, $ctx, $item ) ) );
	}

	/**
	 * lang-Attribut für einen Produkttext (#126), wenn er nicht in der angefragten Sprache kam: Fehlte die
	 * Übersetzung, liefert die API die Grundsprache (textLocales je Feld) – Screenreader und Suchmaschinen lesen
	 * den Text dann richtig. Für print_attrs().
	 *
	 * @param array  $product Produkt (Presenter::normalize()).
	 * @param string $field   title, detailedTitle, short oder long.
	 * @return array<string, string>
	 */
	public static function lang( array $product, string $field ): array {
		$text   = (string) ( $product['textLocales'][ $field ] ?? '' );
		$wanted = (string) ( $product['locale'] ?? '' );
		$lang   = static fn( string $l ): string => strtolower( substr( str_replace( '_', '-', $l ), 0, 2 ) );
		if ( '' === $text || '' === $wanted || $lang( $text ) === $lang( $wanted ) || ! preg_match( '/^[a-zA-Z]{2,3}(-[a-zA-Z0-9]{2,8})*$/', $text ) ) {
			return array();
		}
		return array( 'lang' => $text );
	}

	/**
	 * Attribute ausgeben, jeder Wert direkt beim echo escaped (URLs mit esc_url, alles andere mit esc_attr).
	 * Jedes Attribut beginnt mit einem Leerzeichen. `true` steht für ein Attribut ohne Wert.
	 *
	 * @param array<string, string|bool> $attrs Name => Wert (unescaped).
	 */
	public static function print_attrs( array $attrs ): void {
		foreach ( $attrs as $name => $value ) {
			if ( null === $value || false === $value ) {
				continue;
			}
			if ( true === $value ) {
				echo ' ' . esc_attr( $name );
			} elseif ( in_array( $name, self::URL_ATTRS, true ) ) {
				echo ' ' . esc_attr( $name ) . '="' . esc_url( (string) $value ) . '"';
			} else {
				echo ' ' . esc_attr( $name ) . '="' . esc_attr( (string) $value ) . '"';
			}
		}
	}

	/**
	 * Wie print_attrs(), aber als String.
	 *
	 * @param array<string, string|bool> $attrs Name => Wert (unescaped).
	 */
	public static function attrs_html( array $attrs ): string {
		ob_start();
		self::print_attrs( $attrs );
		return (string) ob_get_clean();
	}

	/**
	 * Endgültige Ziel-URL eines Angebots – einzige Stelle, an der ein Affiliate-Link entsteht.
	 *
	 * Awin-Links bekommen die Zuordnung je Produkt, Artikel und Box-Art (clickref2/clickref3/clickref4); der von
	 * der API gesetzte `clickref` (Site-Kennung) bleibt unverändert, damit alte Awin-Statistiken vergleichbar bleiben.
	 * Amazon-Links bekommen – falls im Shortcode bzw. am Beitrag eine eigene Tracking-ID steht – deren Partner-Tag
	 * statt des Tags der Website (`tracking`, siehe TrackingId::resolve()).
	 *
	 * @param array      $offer publicOffer.
	 * @param array      $ctx   Darstellungskontext (post, kind = Box-Art aus dem Shortcode, tracking = Amazon-Tag).
	 * @param array|null $item  Anzeige-Modell (Produkt-ID).
	 */
	public static function offer_url( array $offer, array $ctx, ?array $item = null ): string {
		$url     = (string) ( $offer['url'] ?? '' );
		$product = (string) ( $item['product']['id'] ?? '' );
		$post    = (int) ( $ctx['post'] ?? 0 );
		$kind    = self::box_kind( (string) ( $ctx['kind'] ?? '' ) );
		$url     = self::amazon_tag( $url, (string) ( $ctx['tracking'] ?? '' ) );
		$url     = self::awin_clickrefs( $url, $product, self::article_key( $post ), $kind );
		$url     = self::ebay_customid( $url, self::article_key( $post ), $product, $kind );
		$url     = self::network_subid( $url, self::article_key( $post ), $product, $kind );

		/**
		 * Ziel-URL eines Angebots vor der Ausgabe anpassen (eigene Parameter, eigene Zuordnung).
		 *
		 * @param string $url     Fertige URL.
		 * @param array  $offer   Angebot inkl. shop (id, type, name).
		 * @param string $product Zentrale Produkt-ID, wie gerendert.
		 * @param int    $post    Beitrag, in dem die Darstellung steht (0 = kein Beitragskontext).
		 */
		return (string) Hooks::filter( 'offer_url', $url, $offer, $product, $post );
	}

	/**
	 * Adresse für den Besucher: der fertige Link oder – mit „Eigene Weiterleitungen“ – /go/… auf der eigenen Website
	 * (GoLinks.php; nie bei Amazon). Ohne GoLinks (bin/preview.php, Tests ohne Autoloader) der Link selbst.
	 *
	 * @param string     $url   Fertiger Link (offer_url()).
	 * @param array      $offer publicOffer.
	 * @param array      $ctx   Darstellungskontext.
	 * @param array|null $item  Anzeige-Modell.
	 */
	public static function go( string $url, array $offer, array $ctx, ?array $item = null ): string {
		return class_exists( GoLinks::class ) ? GoLinks::href( $url, $offer, $ctx, $item ) : $url;
	}

	/** href eines Angebots für den Besucher (offer_url() und ggf. /go/…), z. B. für [affilinode_field field="url"]. */
	public static function href( array $offer, array $ctx, ?array $item = null ): string {
		return self::go( self::offer_url( $offer, $ctx, $item ), $offer, $ctx, $item );
	}

	/**
	 * Kennung des Artikels für clickref3: `<Blog-ID>:<Post-ID>` im Netzwerk, sonst die Post-ID.
	 * Ohne Beitragskontext leer – dann wird kein clickref3 gesetzt.
	 */
	public static function article_key( int $post_id ): string {
		if ( $post_id < 1 ) {
			return '';
		}
		$blog = function_exists( 'is_multisite' ) && is_multisite() && function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 0;
		return $blog > 0 ? $blog . ':' . $post_id : (string) $post_id;
	}

	/**
	 * Box-Art für die Auswertung (Awin clickref4, eBay „~b…“): Shortcode ohne „affilinode_“, klein, Bindestrich als
	 * Unterstrich, nur [a-z_], höchstens 20 Zeichen – sonst leer. Gleiche Regel wie normalizeBoxKind() im Server.
	 *
	 * @param string $kind Shortcode-Name bzw. Darstellung (z. B. „affilinode_compare“, „price-history“).
	 */
	public static function box_kind( string $kind ): string {
		$kind = str_replace( '-', '_', strtolower( trim( $kind ) ) );
		if ( str_starts_with( $kind, 'affilinode_' ) ) {
			$kind = substr( $kind, strlen( 'affilinode_' ) );
		}
		return strlen( $kind ) <= 20 && preg_match( '/^[a-z_]*[a-z][a-z_]*$/', $kind ) ? $kind : '';
	}

	/**
	 * Awin-Link (awin1.com) um clickref2 = Produkt, clickref3 = Artikel und clickref4 = Box-Art ergänzen.
	 *
	 * Vorhandene Parameter bleiben unangetastet – auch ein von der API bereits gesetztes clickref2/3/4.
	 * Andere Shops (Amazon, eBay, eigene Shops) werden nie verändert.
	 *
	 * @param string $url     Angebots-URL.
	 * @param string $product Produkt-ID.
	 * @param string $article Artikel-Kennung.
	 * @param string $kind    Box-Art (View::box_kind), optional.
	 */
	public static function awin_clickrefs( string $url, string $product, string $article, string $kind = '' ): string {
		if ( ! preg_match( '#^https?://(?:www\.)?awin1\.com(?:[:/?\#]|$)#i', $url ) ) {
			return $url;
		}
		$hash = '';
		$cut  = strpos( $url, '#' );
		if ( false !== $cut ) {
			$hash = substr( $url, $cut );
			$url  = substr( $url, 0, $cut );
		}
		$query = (string) strstr( $url, '?' );
		foreach ( array(
			'clickref2' => $product,
			'clickref3' => $article,
			'clickref4' => self::box_kind( $kind ),
		) as $key => $value ) {
			$value = self::clickref( $value );
			if ( '' === $value || preg_match( '/[?&]' . $key . '=/i', $query ) ) {
				continue;
			}
			$url   .= ( str_contains( $url, '?' ) ? '&' : '?' ) . $key . '=' . rawurlencode( $value );
			$query .= '&' . $key . '=';
		}
		return $url . $hash;
	}

	/**
	 * eBay-Partnerlink (Parameter campid) um Artikel, Produkt und Box-Art in der customid ergänzen (Auswertung je
	 * Artikel und Box-Art). Angehängt wird „~a<Artikel>~p<Produkt>~b<Box-Art>“; eine von der API gesetzte
	 * Site-Kennung bleibt vorn stehen, damit bisherige Auswertungen je Site vergleichbar bleiben. Ohne customid
	 * beginnt der Wert direkt mit der Artikel- bzw. Produkt-Kennung. Die Box-Art allein reicht dann nicht: vorn
	 * liest der Server immer die Site-Kennung (die mit „b“ beginnen darf).
	 *
	 * @param string $url     Angebots-URL.
	 * @param string $article Artikel-Kennung.
	 * @param string $product Produkt-ID (UUID), optional.
	 * @param string $kind    Box-Art (View::box_kind), optional.
	 */
	public static function ebay_customid( string $url, string $article, string $product = '', string $kind = '' ): string {
		$article = self::clickref( $article );
		$product = substr( (string) preg_replace( '/[^0-9a-f]/', '', strtolower( $product ) ), 0, 32 );
		if ( strlen( $product ) < 8 ) {
			$product = '';
		}
		$kind = self::box_kind( $kind );
		$ids  = ( '' !== $article ? '~a' . $article : '' ) . ( '' !== $product ? '~p' . $product : '' );
		$tail = $ids . ( '' !== $kind ? '~b' . $kind : '' );
		if ( '' === $tail || ! preg_match( '#^https?://(?:[a-z0-9-]+\.)*ebay\.[a-z]{2,3}(?:\.[a-z]{2})?/#i', $url ) || ! preg_match( '/[?&]campid=/i', $url ) ) {
			return $url;
		}
		$hash = '';
		$cut  = strpos( $url, '#' );
		if ( false !== $cut ) {
			$hash = substr( $url, $cut );
			$url  = substr( $url, 0, $cut );
		}
		if ( preg_match( '/([?&]customid=)([^&]*)/i', $url, $m ) ) {
			$current = rawurldecode( $m[2] );
			if ( str_contains( $current, '~a' ) || str_contains( $current, '~p' ) || str_contains( $current, '~b' ) ) {
				return $url . $hash; // Schon je Artikel gesetzt.
			}
			$value = substr( $current . $tail, 0, 256 );
			return str_replace( $m[0], $m[1] . rawurlencode( $value ), $url ) . $hash;
		}
		if ( '' === $ids ) {
			return $url . $hash; // Nur die Box-Art: sie stünde vorn und gälte als Site-Kennung.
		}
		return $url . ( str_contains( $url, '?' ) ? '&' : '?' ) . 'customid=' . rawurlencode( ltrim( $tail, '~' ) ) . $hash;
	}

	/**
	 * Netzwerke mit Sub-ID (Umsatz je Beitrag, #131): Host-Muster und Parameter, an den affilinode die Site-Kennung
	 * hängt (NETWORK_PLUGINS[…].subIdParam im Server). Muss zu packages/shared/src/networks.ts passen.
	 */
	private const NETWORK_SUBIDS = array(
		'#^https?://(?:[a-z0-9-]+\.)*tradedoubler\.com(?:[:/?\#]|$)#i' => 'epi',
		'#^https?://(?:[a-z0-9-]+\.)*adcell\.(?:de|com)(?:[:/?\#]|$)#i' => 'subId',
		'#^https?://(?:[a-z0-9-]+\.)*webgains\.com(?:[:/?\#]|$)#i' => 'clickref',
		'#^https?://(?:[a-z0-9-]+\.)*(?:anrdoezrs\.net|jdoqocy\.com|tkqlhce\.com|dpbolvw\.net|kqzyfj\.com)(?:[:/?\#]|$)#i' => 'sid',
	);

	/** Höchstlänge der Sub-ID bei den Netzwerken – sicher für alle vier Netzwerke (#131). */
	public const NETWORK_SUBID_MAX = 50;

	/** Erlaubte Zeichen der Sub-ID bei den Netzwerken – nichts, was ein Netzwerk filtern oder kodieren müsste. */
	public const NETWORK_SUBID_PATTERN = '/^[A-Za-z0-9_-]*$/';

	/**
	 * Sub-ID der Netzwerke (Tradedoubler epi, ADCELL subId, Webgains clickref, CJ sid) um Artikel, Produkt und Box-Art
	 * ergänzen: „<Site-Kennung>_a<Artikel>_p<Produkt>_b<Box-Art>“. Nur [A-Za-z0-9_-] und höchstens NETWORK_SUBID_MAX
	 * Zeichen, damit kein Netzwerk den Link verändert. Der Server liest die Teile von rechts
	 * (packages/catalog/src/reporting/mapping.ts, parseNetworkSubId) – die Site-Kennung darf selbst „_“ enthalten.
	 * Kodierung: Artikel „3:1187“ (Multisite) als „a3-1187“, Produkt gekürzt auf 12 Hex-Zeichen (der Server nimmt es
	 * nur, wenn genau ein Produkt passt), Box-Art mit „-“ statt „_“ („bprice-history“). Wird es zu lang, fällt erst die
	 * Box-Art, dann das Produkt weg; Site-Kennung und Artikel bleiben zuletzt – passen auch sie nicht, bleibt der Link
	 * unverändert. Eine Site-Kennung mit anderen Zeichen (z. B. „.“) bleibt ebenfalls unverändert. Ohne Sub-ID der Site
	 * entsteht nur eine, wenn ein Artikel oder Produkt bekannt ist. eBay behält sein Format (ebay_customid()).
	 *
	 * @param string $url     Angebots-URL.
	 * @param string $article Artikel-Kennung.
	 * @param string $product Produkt-ID (UUID), optional.
	 * @param string $kind    Box-Art (View::box_kind), optional.
	 */
	public static function network_subid( string $url, string $article, string $product = '', string $kind = '' ): string {
		$param = '';
		foreach ( self::NETWORK_SUBIDS as $pattern => $name ) {
			if ( preg_match( $pattern, $url ) ) {
				$param = $name;
				break;
			}
		}
		if ( '' === $param ) {
			return $url;
		}
		$article = preg_match( '/^\d{1,10}(?::\d{1,10})?$/', $article ) ? '_a' . str_replace( ':', '-', $article ) : '';
		$product = substr( (string) preg_replace( '/[^0-9a-f]/', '', strtolower( $product ) ), 0, 12 );
		$product = strlen( $product ) >= 8 ? '_p' . $product : '';
		$kind    = self::box_kind( $kind );
		$kind    = '' !== $kind ? '_b' . str_replace( '_', '-', $kind ) : '';
		$hash    = '';
		$cut     = strpos( $url, '#' );
		if ( false !== $cut ) {
			$hash = substr( $url, $cut );
			$url  = substr( $url, 0, $cut );
		}
		$fit = static function ( string $head ) use ( $article, $product, $kind ): string {
			foreach ( array( $article . $product . $kind, $article . $product, $article ) as $tail ) {
				$value = $head . $tail;
				if ( '' !== $tail && strlen( $value ) <= self::NETWORK_SUBID_MAX && preg_match( self::NETWORK_SUBID_PATTERN, $value ) ) {
					return $value;
				}
			}
			return '';
		};
		if ( preg_match( '/([?&]' . preg_quote( $param, '/' ) . '=)([^&]*)/i', $url, $m ) ) {
			$current = rawurldecode( $m[2] );
			if ( str_contains( $current, '~' ) || self::network_subid_tagged( $current ) ) {
				return $url . $hash; // Schon zugeordnet (Plugin, API).
			}
			$value = $fit( $current );
			return ( '' === $value ? $url : str_replace( $m[0], $m[1] . rawurlencode( $value ), $url ) ) . $hash;
		}
		if ( '' === $article . $product ) {
			return $url . $hash;
		}
		$value = ltrim( $fit( '' ), '_' );
		return ( '' === $value ? $url : $url . ( str_contains( $url, '?' ) ? '&' : '?' ) . $param . '=' . rawurlencode( $value ) ) . $hash;
	}

	/** Trägt die Sub-ID schon Artikel, Produkt oder Box-Art am Ende („…_a1187“, „…_p0f9a1b2c“, „…_bcompare“)? */
	public static function network_subid_tagged( string $value ): bool {
		// Hinten hinter „_“, oder ganz vorn ohne Site-Kennung (vom Plugin neu angelegt: „a1187…“, „p0f9a…“)
		return (bool) preg_match( '/_(?:a\d{1,10}(?:-\d{1,10})?|p[0-9a-f]{8,32}|b[a-z][a-z-]{0,19})$/', $value )
			|| (bool) preg_match( '/^(?:a\d{1,10}(?:-\d{1,10})?|p[0-9a-f]{8,32})(?:_|$)/', $value );
	}

	/** Höchstlänge einer Amazon-Tracking-ID (wie das Feld „Partner-Tag“ der Tracking-IDs im Dashboard). */
	public const TRACKING_MAX = 64;

	/** Erlaubte Zeichen einer Amazon-Tracking-ID (ohne Begrenzer – auch für die Prüfung im Editor-Skript). */
	public const TRACKING_PATTERN = '^[A-Za-z0-9][A-Za-z0-9-]*[A-Za-z0-9]$';

	/**
	 * Amazon-Tracking-ID (Partner-Tag) prüfen: bewusst locker – Buchstaben, Ziffern und Bindestrich, vorn und hinten
	 * kein Bindestrich, 2–64 Zeichen. Amazon vergibt Tags wie „meinblog-21“ (Europa), „meinblog-20“ (USA, Kanada)
	 * oder „meinblog-22“ (Japan); weitere Tracking-IDs legt man in Associates Central selbst an, auch ohne diese
	 * Endung. Rückgabe: der getrimmte Tag oder '' (ungültig bzw. leer).
	 */
	public static function tracking_tag( string $raw ): string {
		$tag = trim( $raw );
		return strlen( $tag ) <= self::TRACKING_MAX && preg_match( '/' . self::TRACKING_PATTERN . '/', $tag ) ? $tag : '';
	}

	/**
	 * Link eines Amazon-Seller-Netzwerks (Levanta lvnta.com, PartnerBoost pboost.me bzw. partnerboost.com/smart, oder
	 * Amazon-Adresse mit Attribution-Parametern maas / aa_* / ref=aa_…)? Solche Links werden nie verändert: kein
	 * Partner-Tag der Website oder des Beitrags, keine Weiterleitung, keine Zusatzparameter (Gegenstück zu
	 * sellerNetworkOfUrl() im Server).
	 *
	 * @param string $url Angebots-URL.
	 */
	public static function is_seller_network_url( string $url ): bool {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) || ! in_array( strtolower( (string) ( $parts['scheme'] ?? '' ) ), array( 'http', 'https' ), true ) ) {
			return false;
		}
		$host = strtolower( (string) $parts['host'] );
		$path = (string) ( $parts['path'] ?? '' );
		if ( preg_match( '/(^|\.)(lvnta\.com|pboost\.me)$/', $host ) ) {
			return true;
		}
		if ( preg_match( '/(^|\.)partnerboost\.com$/', $host ) && 0 === stripos( $path, '/smart/' ) ) {
			return true;
		}
		if ( ! preg_match( '/(^|\.)amazon\.[a-z]{2,3}(\.[a-z]{2})?$/', $host ) ) {
			return false;
		}
		if ( preg_match( '#/ref=aa_#i', $path ) ) {
			return true;
		}
		foreach ( explode( '&', (string) ( $parts['query'] ?? '' ) ) as $pair ) {
			$kv    = explode( '=', $pair, 2 );
			$key   = strtolower( rawurldecode( $kv[0] ) );
			$value = rawurldecode( (string) ( $kv[1] ?? '' ) );
			if ( in_array( $key, array( 'maas', 'aa_campaignid', 'aa_adgroupid', 'aa_creativeid' ), true ) || ( in_array( $key, array( 'ref', 'ref_' ), true ) && 0 === stripos( $value, 'aa_' ) ) ) {
				return true;
			}
		}
		return false;
	}

	/** Stammt das Angebot aus dem eigenen Shop des Betreibers (shop.own)? Dann ist es kein Affiliate-Link. */
	public static function is_own_offer( array $offer ): bool {
		return ! empty( $offer['shop']['own'] );
	}

	/**
	 * Eigene Angebote unter den gezeigten: all = nur eigene, some = mindestens eines.
	 *
	 * @param array<int, array|null> $offers Gezeigte Angebote.
	 * @return array{all: bool, some: bool}
	 */
	public static function own_offers( array $offers ): array {
		$offers = array_values( array_filter( $offers ) );
		$own    = count( array_filter( $offers, array( self::class, 'is_own_offer' ) ) );
		return array(
			'all'  => $own > 0 && count( $offers ) === $own,
			'some' => $own > 0,
		);
	}

	/**
	 * Läuft dieses Angebot über die Amazon-Associates (Pflichthinweis „Als Amazon-Partner …“)? Amazon-Angebote mit dem
	 * Link eines Seller-Netzwerks laufen über das Netzwerk: für sie gilt nur der allgemeine Hinweis auf Affiliate-Links.
	 *
	 * @param array $offer publicOffer (shop.type, url).
	 */
	public static function is_associates_offer( array $offer ): bool {
		if ( 'amazon' !== (string) ( $offer['shop']['type'] ?? '' ) ) {
			return false;
		}
		$url = (string) ( $offer['url'] ?? '' );
		return '' === $url || ! self::is_seller_network_url( $url ) || (bool) preg_match( '/[?&]tag=[^&#]/i', $url );
	}

	/**
	 * Partner-Tag eines Amazon-Links ersetzen (Parameter `tag`, jede Schreibweise, auch mehrfach). Andere Parameter
	 * bleiben in ihrer Reihenfolge, der Anker auch. Nur Amazon-Marktplätze (amazon.de, amazon.co.uk, amazon.com.be …);
	 * Kurzlinks (amzn.to) und andere Shops bleiben unverändert, ebenso ohne bzw. mit ungültigem Tag.
	 *
	 * @param string $url Angebots-URL.
	 * @param string $tag Tracking-ID (wird mit tracking_tag() geprüft).
	 */
	public static function amazon_tag( string $url, string $tag ): string {
		$tag = self::tracking_tag( $tag );
		// Links von Seller-Netzwerken (Levanta, PartnerBoost, Archer) kommen fertig aus der API und bleiben, wie sie sind
		if ( '' === $tag || self::is_seller_network_url( $url ) || ! preg_match( '#^https?://(?:[a-z0-9-]+\.)*amazon\.[a-z]{2,3}(?:\.[a-z]{2})?(?:[:/?\#]|$)#i', $url ) ) {
			return $url;
		}
		$hash = '';
		$cut  = strpos( $url, '#' );
		if ( false !== $cut ) {
			$hash = substr( $url, $cut );
			$url  = substr( $url, 0, $cut );
		}
		$pairs = array();
		$cut   = strpos( $url, '?' );
		if ( false !== $cut ) {
			foreach ( explode( '&', substr( $url, $cut + 1 ) ) as $pair ) {
				if ( '' !== $pair && 'tag' !== strtolower( rawurldecode( explode( '=', $pair, 2 )[0] ) ) ) {
					$pairs[] = $pair;
				}
			}
			$url = substr( $url, 0, $cut );
		}
		$pairs[] = 'tag=' . rawurlencode( $tag );
		return $url . '?' . implode( '&', $pairs ) . $hash;
	}

	/**
	 * Führt dieser Button direkt in den Amazon-Warenkorb (#80)? Einstellung „Amazon-Buttons: direkt in den
	 * Warenkorb“ (ctx amazon_cart), Link ist ein Button (ctx cart_button aus den Button-Templates), Angebot von
	 * Amazon, aktuell und lieferbar. Textlinks, Bilder und Titel bleiben immer normale Links.
	 *
	 * @param array $offer publicOffer.
	 * @param array $ctx   Darstellungskontext.
	 */
	public static function cart_button( array $offer, array $ctx ): bool {
		if ( empty( $ctx['amazon_cart'] )
			|| empty( $ctx['cart_button'] )
			|| 'amazon' !== ( $offer['shop']['type'] ?? '' )
			// „Amazon (nur Link)“ kennt den Bestand nicht: nie in den Warenkorb legen
			|| ! empty( $offer['_link_only'] )
			|| ! empty( $offer['_stale'] )
			|| ( array_key_exists( '_available', $offer ) && empty( $offer['_available'] ) ) ) {
			return false;
		}
		// Ohne Partner-Tag der Website, ohne ASIN und bei Links über ein Seller-Netzwerk gibt es keinen Warenkorb-Link (#50):
		// Der Button bleibt dann ein normaler Link und sagt auch nichts anderes.
		$url = (string) ( $offer['url'] ?? '' );
		return '' !== $url && ( ! self::is_seller_network_url( $url ) && self::amazon_cart_url( self::amazon_tag( $url, (string) ( $ctx['tracking'] ?? '' ) ) ) !== self::amazon_tag( $url, (string) ( $ctx['tracking'] ?? '' ) ) );
	}

	/**
	 * Amazon-Link → „Add to Cart“-Formular von Amazon (GET /gp/aws/cart/add.html mit AssociateTag, ASIN.1 und
	 * Quantity.1=1) auf demselben Marktplatz. Amazon zeigt dort eine Bestätigung, der Besucher legt den Artikel selbst
	 * in den Warenkorb. Ohne ASIN im Link oder ohne Partner-Tag bleibt der Link unverändert (sonst ginge die Provision
	 * verloren).
	 *
	 * @param string $url Fertiger Amazon-Link (offer_url(), Tag bereits ersetzt).
	 */
	public static function amazon_cart_url( string $url ): string {
		if ( ! preg_match( '#^https?://(?:www\.)?(amazon\.[a-z]{2,3}(?:\.[a-z]{2})?)(/[^?\#]*)?(\?[^\#]*)?#i', $url, $m ) ) {
			return $url;
		}
		if ( ! preg_match( '#/(?:dp|gp/product|gp/aw/d|o/ASIN|exec/obidos/ASIN)/([A-Z0-9]{10})(?:[/?]|$)#i', (string) ( $m[2] ?? '' ) . '?', $asin ) ) {
			return $url;
		}
		$tag = '';
		foreach ( explode( '&', ltrim( (string) ( $m[3] ?? '' ), '?' ) ) as $pair ) {
			$kv = explode( '=', $pair, 2 );
			if ( 'tag' === strtolower( rawurldecode( $kv[0] ) ) ) {
				$tag = self::tracking_tag( rawurldecode( (string) ( $kv[1] ?? '' ) ) );
			}
		}
		if ( '' === $tag ) {
			return $url;
		}
		return 'https://www.' . strtolower( $m[1] ) . '/gp/aws/cart/add.html?AssociateTag=' . rawurlencode( $tag ) . '&ASIN.1=' . strtoupper( $asin[1] ) . '&Quantity.1=1';
	}

	/**
	 * Kurzer, URL-sicherer clickref-Wert (Awin erlaubt 100 Zeichen).
	 */
	public static function clickref( string $value ): string {
		return substr( (string) preg_replace( '/[^A-Za-z0-9._:-]/', '', $value ), 0, 100 );
	}

	/** Shopname, ersatzweise der Shoptyp. */
	public static function shop_name( array $offer ): string {
		$name = trim( (string) ( $offer['shop']['name'] ?? '' ) );
		return '' !== $name ? $name : (string) ( $offer['shop']['type'] ?? '' );
	}

	/**
	 * Tracking-Payload ohne personenbezogene Daten.
	 */
	public static function track_json( array $offer, array $ctx, array $item ): string {
		$data = array(
			'productId'   => (string) $item['product']['id'],
			'product'     => (string) $item['product']['title'],
			'shop'        => self::shop_name( $offer ),
			'shopType'    => (string) $offer['shop']['type'],
			// Angebot aus dem eigenen Shop: Ereignis own_shop_click statt Affiliate-Klick (track.js)
			'own'         => self::is_own_offer( $offer ),
			'template'    => (string) ( $ctx['template'] ?? '' ),
			'position'    => isset( $ctx['position'] ) ? (int) $ctx['position'] : null,
			'listId'      => isset( $ctx['list'] ) ? (string) $ctx['list'] : null,
			'price'       => empty( $offer['_stale'] ) && empty( $offer['_link_only'] ) ? (float) $offer['price']['amount'] : null,
			'currency'    => (string) $offer['price']['currency'],
			'replacement' => (bool) $item['replaced'],
			'country'     => (string) ( $ctx['country'] ?? $offer['country'] ?? '' ),
			// Beitrag der Box (auch bei Ajax/Hybrid aus der signierten Nutzlast) – post_id für GA4, GTM, Umami
			'postId'      => ! empty( $ctx['post'] ) ? (int) $ctx['post'] : null,
		);
		return (string) json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
	}

	/**
	 * Matomo-Content-Tracking-Attribute für den Wurzel-Container einer Darstellung als Liste Name => Wert
	 * (unescaped; Ausgabe mit View::print_attrs()).
	 *
	 * @return array<string, string|bool>
	 */
	public static function content_attr_list( array $item, array $ctx ): array {
		if ( empty( $ctx['track']['content'] ) ) {
			return array();
		}
		return array(
			'data-track-content' => true,
			'data-content-name'  => (string) $item['product']['title'],
			'data-content-piece' => (string) ( $ctx['template'] ?? '' ),
		);
	}

	/**
	 * Matomo-Content-Tracking-Attribute als fertiger, escapter String (mit führendem Leerzeichen).
	 */
	public static function content_attrs( array $item, array $ctx ): string {
		return self::attrs_html( self::content_attr_list( $item, $ctx ) );
	}

	/**
	 * CTA-Text: veraltet → „Aktuellen Preis ansehen“, sonst eigener Text ({shop}) oder Standard.
	 */
	public static function cta_label( array $offer, array $ctx = array() ): string {
		// „Amazon (nur Link)“: kein Preis, kein Bestand – der Button sagt nur, wohin er führt
		if ( ! empty( $offer['_link_only'] ) ) {
			return self::link_only_label( $offer );
		}
		if ( ! empty( $offer['_stale'] ) ) {
			return __( 'Check current price', 'affilinode' );
		}
		// Der Button legt den Artikel in den Warenkorb – das sagt er auch (vor einem eigenen Button-Text)
		if ( self::cart_button( $offer, $ctx ) ) {
			return __( 'Add to the Amazon cart', 'affilinode' );
		}
		if ( ! empty( $ctx['texts']['cta_label'] ) ) {
			return str_replace( '{shop}', (string) $offer['shop']['name'], (string) $ctx['texts']['cta_label'] );
		}
		/*
		 * Standard mit Verb (30.09.2026, vorher „Zum Angebot bei …“): Eine Handlung im Button klickt sich
		 * besser als eine Ortsangabe. „ansehen“ statt „kaufen“, weil der Leser beim Shop erst entscheidet.
		 */
		/* translators: %s: shop name */
		return sprintf( __( 'View now at %s', 'affilinode' ), $offer['shop']['name'] );
	}

	/**
	 * Beschriftung eines Links ohne Preis („Amazon (nur Link)“): „Bei Amazon ansehen“.
	 *
	 * @param array $offer Eintrag aus Presenter::link_offers().
	 */
	public static function link_only_label( array $offer ): string {
		/* translators: %s: shop name, e.g. Amazon */
		return sprintf( __( 'View at %s', 'affilinode' ), self::shop_name( $offer ) );
	}

	/**
	 * Button-Beschriftung, im A/B-Test mit beiden Varianten (CSS blendet je nach Variante eine aus).
	 *
	 * @param string $text  Text der Variante A (bereits bestimmt).
	 * @param array  $offer Angebot.
	 * @param array  $ctx   Darstellungskontext.
	 */
	public static function cta_text( string $text, array $offer, array $ctx ): string {
		$b = (string) ( $ctx['texts']['cta_label_b'] ?? '' );
		if ( '' === $b || ! empty( $offer['_stale'] ) || ! empty( $offer['_link_only'] ) || self::cart_button( $offer, $ctx ) ) {
			return '<span>' . esc_html( $text ) . '</span>';
		}
		$b = str_replace( '{shop}', (string) $offer['shop']['name'], $b );
		return '<span class="acp-v-a">' . esc_html( $text ) . '</span><span class="acp-v-b">' . esc_html( $b ) . '</span>';
	}

	/**
	 * Preissignal unter dem Preis: „Preis gesunken −12 %“ oder „Tiefstpreis der letzten 30 Tage“ (aus der
	 * Preisaufzeichnung der affilinode-API). Leer ohne Anlass.
	 *
	 * @param array $offer Angebot.
	 * @param array $ctx   Darstellungskontext.
	 */
	public static function price_signal( array $offer, array $ctx = array() ): string {
		$insight = $offer['priceInsight'] ?? null;
		if ( ! is_array( $insight ) || ! empty( $offer['_stale'] ) || empty( $ctx['signals']['on'] ) ) {
			return '';
		}
		$row   = '<span class="acp-signal-row' . ( ! empty( $ctx['signals']['hide_b'] ) ? ' acp-v-a' : '' ) . '">';
		$class = 'acp-signal';
		$drop  = (int) ( $insight['dropPercent'] ?? 0 );
		if ( $drop > 0 ) {
			$since = ! empty( $insight['dropSince'] ) ? strtotime( (string) $insight['dropSince'] . ' 00:00:00 UTC' ) : false;
			$title = $since
				/* translators: %s: date of the price drop */
				? sprintf( __( 'Compared with the lowest price in the 30 days before %s', 'affilinode' ), wp_date( get_option( 'date_format' ), $since ) )
				: __( 'Compared with the lowest price in the previous 30 days', 'affilinode' );
			/* translators: %d: saving in percent */
			$text = sprintf( __( 'Price dropped −%d %%', 'affilinode' ), $drop );
			return $row . '<span class="' . esc_attr( $class . ' acp-signal--drop' ) . '" title="' . esc_attr( $title ) . '">' . self::icon( 'bolt' ) . esc_html( $text ) . '</span></span>';
		}
		if ( ! empty( $insight['lowestInDays'] ) ) {
			/* translators: %d: number of days */
			$text = sprintf( __( 'Lowest price in %d days', 'affilinode' ), (int) $insight['lowestInDays'] );
			return $row . '<span class="' . esc_attr( $class . ' acp-signal--low' ) . '">' . self::icon( 'check' ) . esc_html( $text ) . '</span></span>';
		}
		return '';
	}

	/**
	 * Sternebewertung (CSS-Maske) mit aria-label.
	 *
	 * @param array|null $rating {value, count, source}.
	 */
	public static function stars( ?array $rating, bool $with_count = true ): string {
		if ( ! $rating || ! isset( $rating['value'] ) ) {
			return '';
		}
		$value = max( 0.0, min( 5.0, (float) $rating['value'] ) );
		/* translators: %s: rating, e.g. 4.5 */
		$label = sprintf( __( 'Rating: %s out of 5 stars', 'affilinode' ), number_format_i18n( $value, 1 ) );
		$html  = '<span class="acp-stars">'
			. '<span class="acp-stars__bar" role="img" aria-label="' . esc_attr( $label ) . '" style="--acp-r:' . esc_attr( sprintf( '%.2F', $value ) ) . '"></span>'
			. '<span class="acp-stars__num" aria-hidden="true">' . esc_html( number_format_i18n( $value, 1 ) ) . '</span>';
		if ( $with_count && ! empty( $rating['count'] ) ) {
			$count = (int) $rating['count'];
			/* translators: %s: number of ratings */
			$text  = sprintf( _n( '%s rating', '%s ratings', $count, 'affilinode' ), number_format_i18n( $count ) );
			$html .= '<span class="acp-stars__count"><span aria-hidden="true">(' . esc_html( number_format_i18n( $count ) ) . ')</span><span class="acp-sr">' . esc_html( $text ) . '</span></span>';
		}
		$html .= '</span>';
		// Quellenvermerk (Quelle, Stand, Anzahl, Hinweis zur Echtheit) gehört immer zu den Sternen (#178). Die
		// Bewertung kommt nur vom Server, wenn Quelle und Website freigegeben sind; ohne Vermerk zeigen wir keine Sterne.
		$note = isset( $rating['note'] ) ? trim( (string) $rating['note'] ) : '';
		if ( '' === $note ) {
			return '';
		}
		return $html . '<small class="acp-note">' . esc_html( $note ) . '</small>';
	}

	/** Verfügbarkeit mit farbigem Punkt. */
	public static function availability( array $offer ): string {
		$map   = array(
			'in_stock'     => array( 'ok', __( 'In stock', 'affilinode' ) ),
			'limited'      => array( 'warn', __( 'Only a few left', 'affilinode' ) ),
			'preorder'     => array( 'info', __( 'Available for pre-order', 'affilinode' ) ),
			'out_of_stock' => array( 'bad', __( 'Unavailable', 'affilinode' ) ),
			'unknown'      => array( 'muted', __( 'Availability unknown', 'affilinode' ) ),
		);
		[ $tone, $label ] = $map[ $offer['availability'] ] ?? $map['unknown'];
		$label            = ! empty( $offer['availabilityText'] ) ? (string) $offer['availabilityText'] : $label;
		return '<span class="acp-avail acp-tone-' . $tone . '">' . esc_html( $label ) . '</span>';
	}

	/**
	 * Lieferzeit mit Schnell-Badge; ohne Lieferzeit (oder bei nicht lieferbar) die Verfügbarkeit.
	 */
	public static function delivery( array $offer ): string {
		if ( empty( $offer['delivery'] ) || 'out_of_stock' === $offer['availability'] ) {
			return self::availability( $offer );
		}
		$html = '<span class="acp-deliv">' . esc_html( (string) $offer['delivery']['text'] );
		if ( ! empty( $offer['delivery']['fast'] ) ) {
			$html .= ' <span class="acp-fast">' . self::icon( 'bolt' ) . esc_html__( 'Fast', 'affilinode' ) . '</span>';
		}
		return $html . '</span>';
	}

	/**
	 * Badge-Arten mit eigener Farbe (#71): Badges sind freier Text (Produkt-Badge aus affilinode, Listeneintrag,
	 * Vergleichstabelle, Testbewertung). Die Art ergibt sich aus Stichwörtern (deutsch und englisch, ohne Groß-/
	 * Kleinschreibung); „Preis-Leistungs-Sieger“ zählt als Preis-Leistung, weil die vor dem Sieger geprüft wird.
	 */
	public const BADGE_TYPES = array(
		'value'  => array( 'preis-leistung', 'preisleistung', 'preis/leistung', 'preistipp', 'spartipp', 'budget-tipp', 'best value', 'value for money', 'price-performance', 'price/performance', 'best buy' ),
		'winner' => array( 'testsieger', 'test winner', 'testwinner', 'sieger', 'winner', 'gewinner' ),
	);

	/**
	 * Art eines Badges: winner (Testsieger), value (Preis-Leistung) oder '' (eigener Text). Anpassbar mit dem Filter
	 * affilinode_badge_type (Rückgabe winner, value oder '').
	 */
	public static function badge_type( string $text ): string {
		$folded = function_exists( 'mb_strtolower' ) ? mb_strtolower( $text, 'UTF-8' ) : strtolower( $text );
		$type   = '';
		foreach ( self::BADGE_TYPES as $key => $words ) {
			foreach ( $words as $word ) {
				if ( str_contains( $folded, $word ) ) {
					$type = $key;
					break 2;
				}
			}
		}
		/**
		 * Art eines Badges für seine Farbe (Einstellungen → Darstellung → Badge-Farben).
		 *
		 * @param string $type winner, value oder ''.
		 * @param string $text Text des Badges.
		 */
		$type = (string) Hooks::filter( 'badge_type', $type, $text );
		return in_array( $type, array( 'winner', 'value' ), true ) ? $type : '';
	}

	/**
	 * Klassen eines Badges mit Art-Modifikator, z. B. „acp-badge acp-badge--winner acp-badge--sm“. Die Farben kommen
	 * aus CSS-Variablen (--acp-badge-winner, --acp-badge-value, --acp-badge; Assets::inline_css()).
	 *
	 * @param string $text  Text des Badges.
	 * @param string $extra Weitere Klassen (z. B. acp-badge--sm).
	 * @param string $base  Grundklasse; acp-cmp__hl für die Hervorhebung im Produktvergleich.
	 */
	public static function badge_class( string $text, string $extra = '', string $base = 'acp-badge' ): string {
		$type = self::badge_type( $text );
		return trim( $base . ( '' !== $type ? ' ' . $base . '--' . $type : '' ) . ( '' !== $extra ? ' ' . $extra : '' ) );
	}

	/** Höchstalter des Amazon-Verkaufsrangs in Sekunden: Amazon-Inhalte höchstens 24 h (Associates Program Policies). */
	public const SALES_RANK_MAX_AGE = 86400;

	/**
	 * Amazon-Verkaufsrang eines Angebots als Text (#70), z. B. „Amazon-Bestseller-Rang: Nr. 197 in Elektronik & Foto“
	 * bzw. ohne Beschriftung „Nr. 197 in Elektronik & Foto“. '' bei anderen Shops, ohne Rang, bei veraltetem Preis
	 * oder wenn die Prüfung älter als 24 Stunden ist (auch aus dem Cache). Unescaped – Aufrufer escapen.
	 *
	 * @param array    $offer Angebot (Presenter::offers()).
	 * @param int|null $now   Zeitpunkt (Tests), sonst jetzt.
	 */
	public static function sales_rank( array $offer, bool $label = true, ?int $now = null ): string {
		$rank    = is_array( $offer['salesRank'] ?? null ) ? $offer['salesRank'] : array();
		$number  = (int) ( $rank['rank'] ?? 0 );
		$checked = (int) ( $offer['_checked'] ?? 0 );
		if ( $number < 1 || 'amazon' !== ( $offer['shop']['type'] ?? '' ) || ! empty( $offer['_stale'] ) || $checked <= 0 || ( $now ?? time() ) - $checked > self::SALES_RANK_MAX_AGE ) {
			return '';
		}
		$category = trim( (string) ( $rank['category'] ?? '' ) );
		$text     = '' !== $category
			/* translators: 1: sales rank, e.g. 197, 2: Amazon category, e.g. Electronics */
			? sprintf( __( 'No. %1$s in %2$s', 'affilinode' ), number_format_i18n( $number ), $category )
			/* translators: %s: sales rank, e.g. 197 */
			: sprintf( __( 'No. %s', 'affilinode' ), number_format_i18n( $number ) );
		/* translators: %s: rank with category, e.g. “No. 197 in Electronics” */
		return $label ? sprintf( __( 'Amazon Best Sellers Rank: %s', 'affilinode' ), $text ) : $text;
	}

	/**
	 * Erstes Amazon-Angebot eines Produkts mit anzeigbarem Verkaufsrang (für [affilinode_field field="sales_rank"]).
	 *
	 * @param array $item Anzeige-Modell (Presenter::item()).
	 */
	public static function sales_rank_offer( array $item, ?int $now = null ): ?array {
		foreach ( (array) ( $item['offers'] ?? array() ) as $offer ) {
			if ( is_array( $offer ) && '' !== self::sales_rank( $offer, false, $now ) ) {
				return $offer;
			}
		}
		return null;
	}

	/**
	 * Versand + Lieferzeit in einer Zeile („Kostenloser Versand · Morgen da“).
	 */
	public static function ship_line( array $offer ): string {
		$parts = array();
		if ( empty( $offer['_stale'] ) ) {
			$parts[] = '<span>' . esc_html( self::shipping( $offer ) ) . '</span>';
		}
		if ( ! empty( $offer['delivery'] ) && 'out_of_stock' !== $offer['availability'] ) {
			$parts[] = self::delivery( $offer );
		} elseif ( ! $parts || 'in_stock' !== $offer['availability'] ) {
			$parts[] = self::availability( $offer );
		}
		return implode( '<span class="acp-dot" aria-hidden="true">·</span>', $parts );
	}

	public static function condition( array $offer ): string {
		$labels = array(
			'new'         => __( 'New', 'affilinode' ),
			'used'        => __( 'Used', 'affilinode' ),
			'refurbished' => __( 'Refurbished', 'affilinode' ),
		);
		$details = array(
			'open_box'   => __( 'Open box', 'affilinode' ),
			'b_stock'    => __( 'B-stock', 'affilinode' ),
			'returned'   => __( 'Returned item', 'affilinode' ),
			'demo'       => __( 'Demo unit', 'affilinode' ),
			'like_new'   => __( 'Like new', 'affilinode' ),
			'very_good'  => __( 'Very good', 'affilinode' ),
			'good'       => __( 'Good', 'affilinode' ),
			'acceptable' => __( 'Acceptable', 'affilinode' ),
			'for_parts'  => __( 'For parts', 'affilinode' ),
		);
		$main    = $labels[ $offer['condition'] ] ?? $labels['new'];
		$key     = (string) ( $offer['conditionDetail'] ?? '' );
		$detail  = 'new' !== ( $offer['condition'] ?? 'new' ) ? ( $details[ $key ] ?? '' ) : '';
		if ( '' === $detail ) {
			return $main;
		}
		// Open Box, B-Ware, Retoure und Vorführgerät stehen für sich; Güteklassen ergänzen „Gebraucht/Generalüberholt“
		return in_array( $key, array( 'open_box', 'b_stock', 'returned', 'demo' ), true ) ? $detail : $main . ' · ' . $detail;
	}

	/**
	 * Versandtext.
	 *
	 * @param string $form long („Kostenloser Versand“) | short („kostenlos“, „4,99 €“, „siehe Shop“).
	 */
	public static function shipping( array $offer, string $form = 'long' ): string {
		if ( ! is_array( $offer['shipping'] ?? null ) ) {
			return 'short' === $form ? __( 'see shop', 'affilinode' ) : __( 'Shipping: see shop', 'affilinode' );
		}
		if ( (float) $offer['shipping']['amount'] <= 0 ) {
			return 'short' === $form ? __( 'free', 'affilinode' ) : __( 'Free shipping', 'affilinode' );
		}
		/* translators: %s: shipping costs */
		return 'short' === $form ? (string) $offer['shipping']['formatted'] : sprintf( __( '+ %s shipping', 'affilinode' ), $offer['shipping']['formatted'] );
	}

	/** Shop-Logo oder -Name. */
	public static function shop( array $offer ): string {
		$shop = $offer['shop'];
		if ( ! empty( $shop['logoUrl'] ) && '' !== self::url( $shop['logoUrl'] ) ) {
			// AMP (#78): Maße für <amp-img>; das Logo steht in einer festen Fläche (object-fit: contain)
			$size = Amp::is_request() ? ' width="' . self::AMP_LOGO[0] . '" height="' . self::AMP_LOGO[1] . '"' : '';
			return '<img class="acp-shop__logo" src="' . self::url( $shop['logoUrl'] ) . '" alt="' . esc_attr( $shop['name'] ) . '"' . $size . ' loading="lazy" decoding="async">';
		}
		return '<span class="acp-shop__name">' . esc_html( $shop['name'] ) . '</span>';
	}

	/** Lokalisierte Datums-/Zeitangabe. */
	public static function datetime( ?int $timestamp ): string {
		if ( ! $timestamp ) {
			return '';
		}
		return (string) wp_date( get_option( 'date_format' ) . ', ' . get_option( 'time_format' ), $timestamp );
	}

	/**
	 * Preisangabe mit Stand; maßgeblich ist die älteste Preisprüfung der gezeigten Angebote.
	 *
	 * @param array<int, array|null> $offers   Angezeigte Angebote.
	 * @param string                 $template Text mit %s für Datum/Uhrzeit.
	 */
	public static function price_note( array $offers, string $template ): string {
		$oldest = self::oldest_check( $offers );
		return $oldest ? sprintf( $template, self::datetime( $oldest ) ) : '';
	}

	/**
	 * Format für „Preis aktualisiert vor …“ (#125): Attribut price_age vor der Einstellung – relative|datetime|off.
	 * 0/false/no schalten aus; unbekannte Werte gelten als leer (Einstellung).
	 */
	public static function price_age_format( string $raw ): string {
		$raw = strtolower( trim( $raw ) );
		if ( in_array( $raw, array( 'relative', 'datetime', 'off' ), true ) ) {
			return $raw;
		}
		if ( in_array( $raw, array( '0', 'false', 'no', 'nein' ), true ) ) {
			return 'off';
		}
		$setting = (string) Settings::get( 'price_age' );
		return in_array( $setting, array( 'relative', 'datetime', 'off' ), true ) ? $setting : 'relative';
	}

	/**
	 * Zeitpunkt der letzten Preisbestätigung als <time> (#125). Der Server schreibt Datum und Uhrzeit – das gilt ohne
	 * JavaScript und auf AMP-Seiten –, price-age.js rechnet im Browser aus dem Zeitstempel das Alter („vor 2 Std.“), damit
	 * es auch aus einem Seiten-Cache stimmt, und blendet den Preis aus, sobald er älter als data-acp-max Sekunden ist.
	 *
	 * @param int    $timestamp Zeitpunkt der Preisprüfung.
	 * @param string $absolute  Text mit %s für Datum und Uhrzeit (steht im HTML).
	 * @param string $relative  Text mit %s für das Alter („vor 2 Std.“, im Browser); '' = Datum und Uhrzeit bleiben.
	 * @param int    $max       Maximales Preisalter in Sekunden (0 = nicht im Browser ausblenden).
	 */
	public static function age_time( int $timestamp, string $absolute, string $relative = '', int $max = 0 ): string {
		$attrs = ' datetime="' . esc_attr( gmdate( 'Y-m-d\TH:i:s\Z', $timestamp ) ) . '"';
		if ( '' !== $relative && ! Amp::is_request() ) {
			$attrs .= ' data-acp-age="' . esc_attr( $relative ) . '"';
		}
		if ( $max > 0 && ! Amp::is_request() ) {
			$attrs .= ' data-acp-max="' . $max . '"';
		}
		return '<time' . $attrs . '>' . esc_html( sprintf( $absolute, self::datetime( $timestamp ) ) ) . '</time>';
	}

	/**
	 * „Preis aktualisiert vor 2 Std.“ unter dem Preis eines Angebots (#125) – nur mit Position „am Preis“, nicht bei
	 * veralteten Preisen (die stehen gar nicht da). ctx.price_age: {format, position, max}.
	 *
	 * @param array $offer Angebot (_checked, _stale, shop.type).
	 * @param array $ctx   Darstellungskontext.
	 */
	public static function price_age( array $offer, array $ctx ): string {
		$cfg    = (array) ( $ctx['price_age'] ?? array() );
		$format = (string) ( $cfg['format'] ?? 'off' );
		if ( 'off' === $format || 'price' !== ( $cfg['position'] ?? 'price' ) || ! empty( $offer['_stale'] ) || empty( $offer['_checked'] ) ) {
			return '';
		}
		$max = (int) ( $cfg['max'] ?? 0 );
		/* translators: %s: age of the price, e.g. "2 hr. ago" (calculated in the browser) */
		$relative = __( 'Price updated %s', 'affilinode' );
		/* translators: %s: date and time of the last price check */
		$absolute = __( 'Price updated: %s', 'affilinode' );
		$time     = self::age_time( (int) $offer['_checked'], $absolute, 'relative' === $format ? $relative : '', $max > 0 ? Presenter::max_age_for( $offer, $max ) : 0 );
		return '<span class="acp-age">' . $time . '</span>';
	}

	/**
	 * Preisangabe mit Stand als HTML (#125, Position „im Preishinweis“): wie price_note(), das Datum als <time>, das
	 * price-age.js bei relativem Format durch das Alter ersetzt.
	 *
	 * @param array<int, array|null> $offers   Angezeigte Angebote.
	 * @param string                 $template Text mit %s für Datum/Uhrzeit.
	 * @param array                  $ctx      Darstellungskontext (price_age).
	 */
	public static function price_note_html( array $offers, string $template, array $ctx ): string {
		$oldest = self::oldest_check( $offers );
		if ( ! $oldest ) {
			return '';
		}
		$cfg = (array) ( $ctx['price_age'] ?? array() );
		if ( 'note' !== ( $cfg['position'] ?? '' ) || 'relative' !== ( $cfg['format'] ?? '' ) || ! str_contains( $template, '%s' ) ) {
			return esc_html( self::price_note( $offers, $template ) );
		}
		$parts = explode( '%s', $template, 2 );
		return esc_html( $parts[0] ) . self::age_time( $oldest, '%s', '%s' ) . esc_html( $parts[1] );
	}

	/**
	 * @param array<int, array|null> $offers Angebote.
	 */
	public static function oldest_check( array $offers ): ?int {
		$times = array();
		foreach ( $offers as $offer ) {
			if ( $offer && empty( $offer['_stale'] ) && ! empty( $offer['_checked'] ) ) {
				$times[] = (int) $offer['_checked'];
			}
		}
		return $times ? min( $times ) : null;
	}

	/** Ersparnis-Pill (Prozent aus offer.savings). */
	public static function savings( array $offer ): string {
		if ( empty( $offer['_savings'] ) ) {
			return '';
		}
		$pct = (int) $offer['_savings'];
		/* translators: %d: saving in percent, short form */
		$short = sprintf( __( '−%d%%', 'affilinode' ), $pct );
		/* translators: %d: saving in percent, for screen readers */
		$long = sprintf( __( '%d %% cheaper', 'affilinode' ), $pct );
		return '<span class="acp-save"><span aria-hidden="true">' . esc_html( $short ) . '</span><span class="acp-sr">' . esc_html( $long ) . '</span></span>';
	}

	/**
	 * Erlaubtes HTML für Hinweistexte aus den Einstellungen (a, strong, em).
	 *
	 * @return array<string, array<string, bool>>
	 */
	public static function text_html(): array {
		return array(
			'a'      => array(
				'href'   => true,
				'target' => true,
				'rel'    => true,
			),
			'strong' => array(),
			'em'     => array(),
		);
	}

	/** Hinweistext (erlaubt a, strong, em). */
	public static function kses( string $html ): string {
		return wp_kses( $html, self::text_html() );
	}

	/**
	 * Erlaubtes HTML für die Ausgabe der Helfer (img, stars, icon, availability, delivery, shop, ship_line,
	 * savings, price_signal, cta_text) und fertig gerenderter Darstellungen: alle Elemente und Attribute,
	 * die die Templates erzeugen, einschließlich der Inline-SVG-Icons. Templates geben damit aus:
	 * `echo wp_kses( View::img( … ), View::allowed_html(), View::protocols() );`
	 *
	 * @return array<string, array<string, bool>>
	 */
	public static function allowed_html(): array {
		static $allowed = null;
		if ( null !== $allowed ) {
			return $allowed;
		}
		// Überall erlaubt (wie die globalen Attribute von WordPress, ergänzt um die von den Boxen genutzten).
		$global = array_fill_keys(
			array(
				'class',
				'id',
				'style',
				'title',
				'role',
				'hidden',
				'tabindex',
				'lang',
				'dir',
				'data-*',
				'aria-label',
				'aria-labelledby',
				'aria-describedby',
				'aria-hidden',
				'aria-live',
				'aria-current',
				'aria-pressed',
				'aria-expanded',
				'aria-controls',
			),
			true
		);
		$elements = array(
			'a'          => array( 'href', 'rel', 'target', 'hreflang', 'download' ),
			'abbr'       => array(),
			'article'    => array(),
			'aside'      => array(),
			'b'          => array(),
			'br'         => array(),
			'button'     => array( 'type', 'name', 'value', 'disabled' ),
			'caption'    => array(),
			'circle'     => array( 'cx', 'cy', 'r', 'fill', 'stroke', 'stroke-width', 'opacity' ),
			'code'       => array(),
			'dd'         => array(),
			'del'        => array(),
			'details'    => array( 'open' ),
			'div'        => array(),
			'dl'         => array(),
			'dt'         => array(),
			'em'         => array(),
			'figcaption' => array(),
			'figure'     => array(),
			'footer'     => array(),
			'g'          => array( 'fill', 'stroke', 'stroke-width', 'stroke-linecap', 'stroke-linejoin', 'transform', 'opacity' ),
			'h2'         => array(),
			'h3'         => array(),
			'h4'         => array(),
			'header'     => array(),
			'i'          => array(),
			'img'        => array( 'src', 'srcset', 'sizes', 'alt', 'width', 'height', 'loading', 'decoding', 'fetchpriority' ),
			'input'      => array( 'type', 'name', 'value', 'checked', 'disabled', 'placeholder', 'autocomplete', 'inputmode', 'min', 'max', 'step', 'required', 'pattern', 'maxlength' ),
			'label'      => array( 'for' ),
			'li'         => array(),
			'line'       => array( 'x1', 'y1', 'x2', 'y2', 'stroke', 'stroke-width', 'stroke-dasharray', 'stroke-linecap', 'vector-effect' ),
			'ol'         => array( 'start', 'reversed' ),
			'option'     => array( 'value', 'selected' ),
			'p'          => array(),
			'path'       => array( 'd', 'fill', 'stroke', 'stroke-width', 'stroke-linecap', 'stroke-linejoin', 'stroke-dasharray', 'opacity', 'vector-effect' ),
			'polyline'   => array( 'points', 'fill', 'stroke', 'stroke-width', 'stroke-linecap', 'stroke-linejoin', 'vector-effect' ),
			'rect'       => array( 'x', 'y', 'width', 'height', 'rx', 'ry', 'fill', 'stroke', 'opacity' ),
			's'          => array(),
			'section'    => array(),
			'select'     => array( 'name', 'disabled' ),
			'small'      => array(),
			'span'       => array(),
			'strong'     => array(),
			'sub'        => array(),
			'summary'    => array(),
			'sup'        => array(),
			'svg'        => array( 'viewbox', 'width', 'height', 'focusable', 'preserveaspectratio', 'xmlns', 'fill' ),
			'table'      => array(),
			'tbody'      => array(),
			'td'         => array( 'colspan', 'rowspan', 'headers' ),
			'text'       => array( 'x', 'y', 'dx', 'dy', 'text-anchor', 'dominant-baseline', 'fill' ),
			'tfoot'      => array(),
			'th'         => array( 'colspan', 'rowspan', 'headers', 'scope' ),
			'thead'      => array(),
			'time'       => array( 'datetime' ),
			'title'      => array(),
			'tr'         => array(),
			'ul'         => array(),
		);
		$allowed = array();
		foreach ( $elements as $tag => $attrs ) {
			$allowed[ $tag ] = array_fill_keys( $attrs, true ) + $global;
		}
		return $allowed;
	}

	/**
	 * Erlaubtes HTML für fertig gerenderte Boxen, Vorschau und Seiten des Plugins: allowed_html() plus Formulare, Dialoge,
	 * Bildquellen und die zusätzlichen ARIA-Attribute der Templates. Kein script, style, iframe und kein Ereignis-Attribut.
	 *
	 * @return array<string, array<string, bool>>
	 */
	public static function allowed_page_html(): array {
		static $allowed = null;
		if ( null !== $allowed ) {
			return $allowed;
		}
		$allowed = self::allowed_html();
		$base    = $allowed['div'];
		$aria    = array_fill_keys(
			array( 'aria-atomic', 'aria-valuenow', 'aria-valuemin', 'aria-valuemax', 'aria-modal', 'aria-haspopup', 'aria-selected', 'aria-checked', 'aria-disabled', 'aria-invalid', 'aria-required', 'aria-roledescription', 'aria-busy', 'enterkeyhint', 'inputmode', 'spellcheck', 'translate' ),
			true
		);
		$extra = array(
			'form'     => array( 'action', 'action-xhr', 'method', 'enctype', 'novalidate', 'autocomplete', 'target' ),
			'fieldset' => array( 'disabled', 'form', 'name' ),
			'legend'   => array(),
			'source'   => array( 'src', 'srcset', 'sizes', 'type', 'media', 'width', 'height' ),
			'picture'  => array(),
			'nav'      => array(),
			'dialog'   => array( 'open' ),
			'optgroup' => array( 'label', 'disabled' ),
			'noscript' => array(),
			'template' => array(),
			'textarea' => array( 'name', 'rows', 'cols', 'placeholder', 'maxlength', 'required', 'readonly', 'disabled' ),
			'h1'       => array(),
			'h5'       => array(),
			'h6'       => array(),
			'hr'       => array(),
			'mark'     => array(),
		);
		foreach ( $extra as $tag => $attrs ) {
			$allowed[ $tag ] = array_fill_keys( $attrs, true ) + $base;
		}
		$more = array(
			'div'    => array( 'submit-success', 'submit-error' ), // AMP-Formulare (Preis- und Verfügbarkeitsalarm): Bereiche für die Rückmeldung
			'input'  => array( 'multiple', 'size', 'list', 'readonly', 'accept', 'form', 'minlength' ),
			'select' => array( 'multiple', 'size', 'required', 'form' ),
			'option' => array( 'disabled', 'label' ),
			'button' => array( 'form', 'formaction' ),
		);
		foreach ( $more as $tag => $attrs ) {
			$allowed[ $tag ] = array_fill_keys( $attrs, true ) + ( $allowed[ $tag ] ?? $base );
		}
		foreach ( $allowed as $tag => $attrs ) {
			$allowed[ $tag ] = $attrs + $aria;
		}
		return $allowed;
	}

	/**
	 * CSS-Eigenschaften, die die Templates in style-Attributen setzen (Positionen von Diagrammen, Breiten, eigene Variablen).
	 * wp_kses entfernt sonst alles außer der Standardliste von WordPress.
	 *
	 * @return string[]
	 */
	public static function style_properties(): array {
		return array(
			'--acp-n',
			'--acp-v',
			'--acp-r',
			'--acp-sc-h',
			'--acp-ph-h',
			'--acp-cols',
			'aspect-ratio',
			'max-width',
			'width',
			'height',
			'top',
			'left',
			'display',
			'float',
			'clear',
			'margin',
			'margin-top',
			'margin-right',
			'margin-bottom',
			'margin-left',
			'padding',
			'font-size',
			'font-weight',
			'vertical-align',
			'list-style',
			'border',
			'border-radius',
			'color',
		);
	}

	/**
	 * Ausgabe fertig gerenderter Boxen filtern (Vorschau, Widget, Page-Builder): allowed_page_html(), die Protokolle des
	 * Plugins und die Stil-Eigenschaften der Templates. Jeder Wert ist in den Templates schon beim Ausgeben escaped; dies
	 * ist die zweite, unabhängige Sicherung am Ende.
	 *
	 * @param string $html Fertiges HTML.
	 */
	public static function kses_page( string $html ): string {
		$styles = static fn( $properties ): array => array_values( array_unique( array_merge( (array) $properties, self::style_properties() ) ) );
		add_filter( 'safe_style_css', $styles );
		$out = wp_kses( $html, self::allowed_page_html(), self::protocols() );
		remove_filter( 'safe_style_css', $styles );
		return self::drop_data_links( $out );
	}

	/**
	 * Entfernt data:-Adressen aus allem außer Bildquellen: protocols() lässt data: für Bilder (src, srcset) zu, wp_kses kann das
	 * aber nicht je Attribut einschränken. Links, Formularziele und ähnliche Attribute behalten data: nie.
	 *
	 * @param string $html Von wp_kses gefiltertes HTML (Attribute stehen dort immer in doppelten Anführungszeichen).
	 */
	public static function drop_data_links( string $html ): string {
		$clean = preg_replace( '/\s(?:href|action|action-xhr|formaction|cite|poster|background|data|xlink:href)="\s*data:[^"]*"/i', '', $html );
		return is_string( $clean ) ? $clean : $html;
	}

	/**
	 * Wie kses_page(), zusätzlich mit allem, was WordPress in Beiträgen erlaubt: Widgets liefern die Rahmen des Themes
	 * (before_widget, before_title …) mit.
	 *
	 * @param string $html Fertiges HTML.
	 */
	public static function kses_widget( string $html ): string {
		$styles = static fn( $properties ): array => array_values( array_unique( array_merge( (array) $properties, self::style_properties() ) ) );
		add_filter( 'safe_style_css', $styles );
		$allowed = array_replace_recursive( wp_kses_allowed_html( 'post' ), self::allowed_page_html() );
		$out     = wp_kses( $html, $allowed, self::protocols() );
		remove_filter( 'safe_style_css', $styles );
		return self::drop_data_links( $out );
	}

	/**
	 * Erlaubte URL-Protokolle für View::allowed_html(): die von WordPress plus `data` für Bild-Data-URIs
	 * (Demo-Daten; View::url() lässt nur data:image/… durch).
	 *
	 * @return string[]
	 */
	public static function protocols(): array {
		return array_merge( wp_allowed_protocols(), array( 'data' ) );
	}

	/**
	 * Inline-SVG-Icons (dekorativ, aria-hidden).
	 */
	public static function icon( string $name ): string {
		$paths = array(
			'check'   => '<circle cx="10" cy="10" r="10" fill="currentColor" opacity=".14"/><path d="M6.2 10.3l2.5 2.5 5.1-5.4" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>',
			'cross'   => '<circle cx="10" cy="10" r="10" fill="currentColor" opacity=".14"/><path d="M7.3 7.3l5.4 5.4m0-5.4l-5.4 5.4" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"/>',
			'arrow'   => '<path d="M5 10h10m-4-4.5L15.5 10 11 14.5" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>',
			'chevron' => '<path d="M5.5 8l4.5 4.5L14.5 8" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>',
			'swap'    => '<path d="M4 7.5h11l-3-3M16 12.5H5l3 3" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>',
			'info'    => '<circle cx="10" cy="10" r="8" fill="none" stroke="currentColor" stroke-width="1.8"/><path d="M10 9v5" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/><circle cx="10" cy="6.3" r="1.1" fill="currentColor"/>',
			'bolt'    => '<path d="M11.2 1.8L4 11.2h5l-1.2 7 7.2-9.4h-5z" fill="currentColor"/>',
			// Karussell (#80): automatischen Wechsel anhalten bzw. starten
			'pause'   => '<path d="M7 5v10m6-10v10" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"/>',
			'play'    => '<path d="M7 4.8v10.4L15.5 10z" fill="currentColor"/>',
		);
		if ( ! isset( $paths[ $name ] ) ) {
			return '';
		}
		return '<svg class="acp-i acp-i--' . $name . '" viewBox="0 0 20 20" width="20" height="20" aria-hidden="true" focusable="false">' . $paths[ $name ] . '</svg>';
	}
}
