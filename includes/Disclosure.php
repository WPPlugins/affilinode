<?php
/**
 * Kennzeichnungs-Check (#133): Ist ein Beitrag mit Affiliate-Links richtig gekennzeichnet?
 *
 * Geprüft wird der Inhalt eines Beitrags – auch ungespeichert im Editor (EditorCheck, Seitenleiste und
 * Vorab-Prüfung beim Veröffentlichen), gespeichert im klassischen Editor (Hinweis über dem Editor) und stündlich
 * im Hintergrund (Übersicht auf der Seite „Beitrags-Check“):
 *
 *  1. label          Affiliate-Links ohne sichtbare Kennzeichnung: „Anzeige“/„Werbung“ (bzw. die Entsprechung der
 *                    Seitensprache oder das eigene „Anzeige“-Label) am Anfang des Beitrags – oder jeder Link mit
 *                    Sternchen und eine Erklärung des Sternchens. Boxen von affilinode tragen ihr Label selbst.
 *  2. amazon_notice  Amazon-Links ohne den Pflichthinweis „Als Amazon-Partner verdiene ich an qualifizierten
 *                    Verkäufen“ auf der Seite: weder im Beitrag noch unter einer affilinode-Box mit Amazon-Angebot
 *                    noch in Widgets, Footer-Vorlagen oder dem Footer der Startseite (site_notice(), 12 h gecacht).
 *  3. rel            Affiliate-Links ohne rel="sponsored" (nur nofollow: Warnung, gar nichts: Fehler) – auch von
 *                    Hand eingefügte Links zu Amazon (mit Partner-Tag, amzn.to …), Awin, Tradedoubler, ADCELL,
 *                    Webgains, CJ, eBay Partner Network, AliExpress, affilinode-Kurzlinks, /go/-Weiterleitungen
 *                    dieser Website und eigenen Kurz-Domains (Einstellung „Weitere Affiliate-Domains“).
 *  4. price_features Amazon-Links und Preisverlauf, Preisalarm, Deals oder Wieder-verfügbar-Benachrichtigung von
 *                    affilinode auf derselben Seite, ohne dass Policy::amazon_restricted() sie abschaltet und ohne
 *                    schriftliche Ausnahme (Amazon Associates Program Policies 6(y)).
 *  5. price_date     Preise im Text ohne Datum (Hinweis): Preise ändern sich, Boxen zeigen ihren Stand selbst.
 *
 * Korrekturen nur auf Klick („Hinweis einfügen“, „rel ergänzen“): im Block-Editor im ungespeicherten Inhalt (die
 * Revision entsteht beim Speichern), sonst über POST affilinode/v1/disclosure/fix mit Revision vorher. Das
 * Veröffentlichen wird nie blockiert; die Warnung beim Veröffentlichen ist abschaltbar (disclosure_warn).
 *
 * Die eingefügten Hinweise stehen in der Sprache der Seite (I18n::scope(), #126) mit eigenen Fassungen für
 * Deutschland, Österreich und die Schweiz – unabhängig von der Sprache des Redakteurs.
 *
 * Reine Funktionen (network, links, fix_rel, analyze, texts, insert_notice …) laufen ohne WordPress
 * (bin/disclosure-test.php).
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class Disclosure {

	public const STATE_OPTION   = 'affilinode_disclosure_check';
	public const SITE_TRANSIENT = 'affilinode_disclosure_site';

	/** CSS-Klasse des eingefügten Hinweises (auch zum Wiedererkennen). */
	public const CSS_CLASS = 'affilinode-disclosure';

	/** Beiträge je stündlichem Lauf – die Prüfung braucht nur für Boxen die (gecachte) API. */
	public const BATCH = 100;

	/** So viele Zeichen Text am Anfang gelten als „am Anfang“. */
	public const LEAD_CHARS = 400;

	/** Höchstens so viele Links je Beitrag (Schutz vor riesigen Inhalten). */
	private const MAX_LINKS = 500;

	/** Klick-Domains von CJ (Commission Junction). */
	private const CJ_HOSTS = array( 'anrdoezrs.net', 'jdoqocy.com', 'tkqlhce.com', 'dpbolvw.net', 'kqzyfj.com', 'emjcd.com', 'qksrv.net' );

	/** Shortcodes mit Preisverfolgung bzw. Alarmen (Amazon-Richtlinie 6(y), wie Shortcodes::render()). */
	private const PRICE_TAGS = array( 'affilinode_price_history', 'affilinode_price_alert', 'affilinode_deals', 'affilinode_stock_alert' );

	/**
	 * Kennzeichnungen (reguläre Ausdrücke, ohne Groß-/Kleinschreibung). „Affiliate…“ zählt in jeder Form
	 * (Affiliate-Link, Affiliatelinks), „Ad“ nur großgeschrieben (LABEL_CASE).
	 */
	private const LABEL_WORDS = array(
		'anzeige',
		'werbung',
		'werbe-?links?',
		'affiliate\p{L}*',
		'partner-?links?',
		'provisions-?links?',
		'gesponsert',
		'sponsored',
		'advertisement',
		'advertising',
		'entgeltliche einschaltung',
		'bezahlte partnerschaft',
		'paid partnership',
		'publicit[ée]',
		'liens? d[\'’]affiliation',
		'publicidad',
		'enlaces? de afiliad[oa]s?',
		'pubblicit[àa]',
		'link di affiliazione',
		'advertentie',
		'reclame',
	);

	private const LABEL_CASE = array( 'Ad', 'AD', 'Ads' );

	/** Amazon-Pflichthinweis in den Sprachen der Amazon-Partnerprogramme (gekürzt auf den Kern). */
	private const AMAZON_RE = '/amazon[\s\-‑–]*(?:partner|associate)|partenaire amazon|afiliado de amazon|affiliato amazon/iu';

	/**
	 * Eingefügte Hinweise je Sprache bzw. Land (Schlüssel wie texts()). Bewusst feste Texte statt Übersetzungen:
	 * Sie erscheinen in der Sprache der Seite, nicht in der des Redakteurs, und unterscheiden DE/AT/CH. Der
	 * Amazon-Satz folgt den Vorgaben der jeweiligen Partnerprogramme (amazon.de gilt für DE, AT und CH).
	 */
	private const TEXTS = array(
		'de_DE'        => array(
			'label'  => 'Anzeige',
			'text'   => 'Dieser Beitrag enthält Affiliate-Links. Kaufst du über einen dieser Links ein, erhalten wir eine Provision – für dich ändert sich am Preis nichts.',
			'amazon' => 'Als Amazon-Partner verdiene ich an qualifizierten Verkäufen.',
		),
		'de_DE_formal' => array(
			'label'  => 'Anzeige',
			'text'   => 'Dieser Beitrag enthält Affiliate-Links. Wenn Sie über einen dieser Links einkaufen, erhalten wir eine Provision – für Sie ändert sich am Preis nichts.',
			'amazon' => 'Als Amazon-Partner verdiene ich an qualifizierten Verkäufen.',
		),
		// Österreich: „Werbung“ bzw. „Anzeige“ (§ 26 MedienG), üblich ist „Werbung“
		'de_AT'        => array(
			'label'  => 'Werbung',
			'text'   => 'Dieser Beitrag enthält Affiliate-Links. Kaufst du über einen dieser Links ein, erhalten wir eine Provision – am Preis ändert sich für dich nichts.',
			'amazon' => 'Als Amazon-Partner verdiene ich an qualifizierten Verkäufen.',
		),
		// Schweiz: „Werbung“, Sie-Form wie die Locale de_CH (de_CH_informal: du)
		'de_CH'        => array(
			'label'  => 'Werbung',
			'text'   => 'Dieser Beitrag enthält Affiliate-Links. Wenn Sie über einen dieser Links einkaufen, erhalten wir eine Provision – am Preis ändert sich für Sie nichts.',
			'amazon' => 'Als Amazon-Partner verdiene ich an qualifizierten Verkäufen.',
		),
		'de_CH_informal' => array(
			'label'  => 'Werbung',
			'text'   => 'Dieser Beitrag enthält Affiliate-Links. Kaufst du über einen dieser Links ein, erhalten wir eine Provision – am Preis ändert sich für dich nichts.',
			'amazon' => 'Als Amazon-Partner verdiene ich an qualifizierten Verkäufen.',
		),
		'en'           => array(
			'label'  => 'Advertisement',
			'text'   => 'This post contains affiliate links. If you buy through one of these links, we earn a commission at no extra cost to you.',
			'amazon' => 'As an Amazon Associate I earn from qualifying purchases.',
		),
		'fr'           => array(
			'label'  => 'Publicité',
			'text'   => 'Cet article contient des liens d’affiliation. Si vous achetez via l’un de ces liens, nous touchons une commission, sans surcoût pour vous.',
			'amazon' => 'En tant que Partenaire Amazon, je réalise un bénéfice sur les achats remplissant les conditions requises.',
		),
		'es'           => array(
			'label'  => 'Publicidad',
			'text'   => 'Este artículo contiene enlaces de afiliado. Si compras a través de uno de ellos, recibimos una comisión sin coste adicional para ti.',
			'amazon' => 'En calidad de Afiliado de Amazon, obtengo ingresos por las compras adscritas que cumplen los requisitos aplicables.',
		),
		'it'           => array(
			'label'  => 'Pubblicità',
			'text'   => 'Questo articolo contiene link di affiliazione. Se acquisti tramite uno di questi link, riceviamo una commissione senza costi aggiuntivi per te.',
			'amazon' => 'In qualità di Affiliato Amazon io ricevo un guadagno dagli acquisti idonei.',
		),
		'nl'           => array(
			'label'  => 'Advertentie',
			'text'   => 'Dit artikel bevat affiliatelinks. Koop je via een van deze links, dan ontvangen wij een commissie – voor jou verandert de prijs niet.',
			'amazon' => 'Als Amazon Associate verdien ik aan in aanmerking komende aankopen.',
		),
	);

	public static function register_hooks(): void {
		// Nach dem Beitrags-Check im selben stündlichen Lauf
		add_action( PostCheck::CRON_HOOK, array( self::class, 'run_batch' ), 20 );
		add_action( 'rest_api_init', array( self::class, 'routes' ) );
		// Hinweis in Widgets, Footer-Vorlagen oder Customizer geändert: Website neu prüfen
		foreach ( array( 'customize_save_after', 'update_option_sidebars_widgets', 'update_option_widget_block', 'update_option_widget_text', 'update_option_widget_custom_html', 'save_post_wp_template_part' ) as $hook ) {
			add_action( $hook, array( self::class, 'forget_site' ) );
		}
		if ( is_admin() ) {
			add_action( 'admin_notices', array( self::class, 'classic_notice' ) );
		}
	}

	/** Beim Veröffentlichen warnen (Vorab-Prüfung im Block-Editor, Hinweis im klassischen Editor)? */
	public static function warn(): bool {
		return (bool) Settings::get( 'disclosure_warn' );
	}

	// ─── Erkennen (reine Funktionen) ─────────────────────────────────────────────

	/**
	 * Affiliate-Netzwerk einer Adresse ('' = kein Affiliate-Link): amazon, awin, tradedoubler, adcell, webgains, cj,
	 * ebay, aliexpress, affilinode (Kurzlinks), own (/go/ dieser Website, eigene Kurz-Domains).
	 *
	 * Amazon nur mit Partner-Tag oder als Kurzlink (amzn.to …, SiteStripe trägt den Tag), eBay nur über rover bzw.
	 * mit campid/mkcid, AliExpress nur über s.click bzw. mit aff_-Parametern – ein Link auf die Startseite eines
	 * Netzwerks (www.awin.com) ist kein Affiliate-Link.
	 *
	 * @param string   $url       Adresse (auch mit HTML-Entities, relativ oder ohne Schema).
	 * @param string   $home_host Host dieser Website.
	 * @param string[] $own_hosts Weitere eigene Affiliate-Domains (Kurz-Domains).
	 */
	public static function network( string $url, string $home_host = '', array $own_hosts = array() ): string {
		$url = trim( html_entity_decode( $url, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		if ( '' === $url || '#' === $url[0] || preg_match( '/^(?:mailto|tel|javascript|data):/i', $url ) ) {
			return '';
		}
		if ( str_starts_with( $url, '//' ) ) {
			$url = 'https:' . $url;
		} elseif ( ! preg_match( '#^[a-z][a-z0-9+.\-]*://#i', $url ) ) {
			if ( '/' !== $url[0] && '?' !== $url[0] ) {
				return '';
			}
			$url = 'https://' . ( '' !== $home_host ? $home_host : 'localhost' ) . ( '?' === $url[0] ? '/' : '' ) . $url;
		}
		$parts = parse_url( $url ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Pure function, runs without WordPress in bin/disclosure-test.php.
		$host  = strtolower( (string) ( $parts['host'] ?? '' ) );
		if ( '' === $host ) {
			return '';
		}
		$path  = (string) ( $parts['path'] ?? '' );
		$query = array();
		parse_str( (string) ( $parts['query'] ?? '' ), $query );
		$bare = (string) preg_replace( '/^www\./', '', $host );
		$home = (string) preg_replace( '/^www\./', '', strtolower( $home_host ) );

		if ( '' !== $home && $bare === $home ) {
			// Eigene Weiterleitungen (GoLinks): /go/<slug> bzw. ?affilinode_go=<slug>
			return preg_match( '#/' . GoLinks::PREFIX . '/[^/?\#]+/?$#', $path ) || isset( $query[ GoLinks::QUERY_VAR ] ) ? 'own' : '';
		}
		foreach ( $own_hosts as $own ) {
			$own = (string) preg_replace( '/^www\./', '', strtolower( trim( (string) $own ) ) );
			if ( '' !== $own && ( $bare === $own || str_ends_with( $bare, '.' . $own ) ) ) {
				return 'own';
			}
		}
		// Seller-Netzwerke (Levanta, PartnerBoost, Archer): Affiliate-Link, aber nicht über die Amazon-Associates –
		// kein Amazon-Partnerhinweis, nur die allgemeine Kennzeichnung (mit Partner-Tag zusätzlich wie Amazon)
		if ( View::is_seller_network_url( $url ) ) {
			return isset( $query['tag'] ) && '' !== $query['tag'] ? 'amazon' : 'seller';
		}
		if ( AmazonLinks::is_short_host( $bare ) ) {
			return 'amazon';
		}
		if ( AmazonLinks::is_amazon_host( $host ) ) {
			return isset( $query['tag'] ) && '' !== $query['tag'] ? 'amazon' : '';
		}
		if ( preg_match( '/(?:^|\.)awin1\.com$/', $bare ) ) {
			return 'awin';
		}
		if ( preg_match( '/\.tradedoubler\.com$/', $bare ) ) {
			return 'tradedoubler';
		}
		if ( preg_match( '/\.adcell\.(?:de|com)$/', $bare ) ) {
			return 'adcell';
		}
		if ( preg_match( '/\.webgains\.com$/', $bare ) ) {
			return 'webgains';
		}
		foreach ( self::CJ_HOSTS as $cj ) {
			if ( $bare === $cj || str_ends_with( $bare, '.' . $cj ) ) {
				return 'cj';
			}
		}
		if ( preg_match( '/^rover\.ebay\./', $bare ) || 'ebay.us' === $bare ) {
			return 'ebay';
		}
		if ( preg_match( '/(?:^|\.)ebay\.(?:com?\.)?[a-z]{2,3}$/', $bare ) && ( isset( $query['campid'] ) || isset( $query['mkcid'] ) ) ) {
			return 'ebay';
		}
		if ( preg_match( '/^(?:s\.)?click\.aliexpress\.com$/', $bare ) ) {
			return 'aliexpress';
		}
		if ( preg_match( '/(?:^|\.)aliexpress\.(?:com|[a-z]{2}|com\.[a-z]{2})$/', $bare ) && array_intersect( array_keys( $query ), array( 'aff_fcid', 'aff_platform', 'aff_trace_key', 'aff_short_key' ) ) ) {
			return 'aliexpress';
		}
		// affilinode-Kurzlinks: <api>/s/<code>, Kurz-Domain afn.li/<code> (Bio-Seiten /@name sind keine Links)
		if ( preg_match( '/^(?:www\.)?afn\.li$/', $bare ) && preg_match( '#^/[A-Za-z0-9_-]+/?$#', $path ) ) {
			return 'affilinode';
		}
		if ( preg_match( '/(?:^|\.)affilinode\.com$/', $bare ) ) {
			if ( str_starts_with( $path, '/s/' ) && ! str_starts_with( $path, '/s/bio/' ) ) {
				return 'affilinode';
			}
			if ( preg_match( '/^links\./', $bare ) && preg_match( '#^/[A-Za-z0-9_-]+/?$#', $path ) ) {
				return 'affilinode';
			}
		}
		return '';
	}

	/**
	 * Wert eines HTML-Attributs aus dem Inneren eines Tags (null = fehlt).
	 */
	public static function attr( string $attrs, string $name ): ?string {
		if ( ! preg_match( '/(?:^|\s)' . preg_quote( $name, '/' ) . '\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+))/i', $attrs, $m ) ) {
			return null;
		}
		if ( isset( $m[3] ) ) {
			return $m[3];
		}
		return isset( $m[2] ) && '' !== $m[2] ? $m[2] : $m[1];
	}

	/**
	 * Affiliate-Links im HTML.
	 *
	 * @param string[] $own_hosts Eigene Affiliate-Domains.
	 * @return array<int, array{href: string, network: string, sponsored: bool, nofollow: bool, starred: bool}>
	 */
	public static function links( string $html, string $home_host = '', array $own_hosts = array() ): array {
		$out = array();
		if ( ! preg_match_all( '/<a\b([^>]*)>(.*?)<\/a\s*>/is', $html, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
			return $out;
		}
		foreach ( $matches as $m ) {
			$href = self::attr( $m[1][0], 'href' );
			if ( null === $href ) {
				continue;
			}
			$network = self::network( $href, $home_host, $own_hosts );
			if ( '' === $network ) {
				continue;
			}
			$rel   = preg_split( '/\s+/', strtolower( (string) self::attr( $m[1][0], 'rel' ) ), -1, PREG_SPLIT_NO_EMPTY );
			$inner = trim( self::plain( $m[2][0] ) );
			// Sternchen am Linktext oder direkt dahinter (auch <sup>*</sup>)
			$after   = ltrim( self::plain( substr( $html, $m[0][1] + strlen( $m[0][0] ), 40 ) ), " \t\n\r\0\x0B\u{00A0}" );
			$starred = str_ends_with( $inner, '*' ) || str_starts_with( $inner, '*' ) || str_starts_with( $after, '*' );
			$out[]   = array(
				'href'      => html_entity_decode( $href, ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
				'network'   => $network,
				'sponsored' => in_array( 'sponsored', $rel, true ),
				'nofollow'  => in_array( 'nofollow', $rel, true ),
				'starred'   => $starred,
			);
			if ( count( $out ) >= self::MAX_LINKS ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * rel="sponsored nofollow" an allen Affiliate-Links ergänzen (vorhandene Werte bleiben, z. B. noopener).
	 * Block-Markup bleibt gültig: Button- und Bild-Blöcke lesen rel aus dem HTML.
	 *
	 * @param string[] $own_hosts Eigene Affiliate-Domains.
	 * @return array{0: string, 1: int} Neuer Inhalt, Zahl der geänderten Links.
	 */
	public static function fix_rel( string $html, string $home_host = '', array $own_hosts = array() ): array {
		$count = 0;
		$out   = preg_replace_callback(
			// Attribute mit „>“ in Anführungszeichen gehören zum Tag (sonst landete rel mitten in einem Attributwert)
			'/<a\b((?:[^>"\']|"[^"]*"|\'[^\']*\')*)>/i',
			static function ( array $m ) use ( $home_host, $own_hosts, &$count ): string {
				$href = self::attr( $m[1], 'href' );
				if ( null === $href || '' === self::network( $href, $home_host, $own_hosts ) ) {
					return $m[0];
				}
				$rel    = self::attr( $m[1], 'rel' );
				$tokens = self::rel_tokens( (string) $rel );
				$add    = array_values( array_diff( array( 'sponsored', 'nofollow' ), $tokens ) );
				if ( ! $add ) {
					return $m[0];
				}
				++$count;
				// Nur geprüfte Tokens, escaped (Audit H2): rel='x" onmouseover=…' ergab sonst ein aktives Attribut
				$value = esc_attr( implode( ' ', array_merge( $tokens, $add ) ) );
				if ( null === $rel ) {
					return '<a' . rtrim( $m[1] ) . ' rel="' . $value . '">';
				}
				$attrs = preg_replace_callback( '/(^|\s)rel\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s"\'>]+)/i', static fn( array $r ): string => $r[1] . 'rel="' . $value . '"', $m[1], 1 );
				return '<a' . $attrs . '>';
			},
			$html
		);
		return array( is_string( $out ) ? $out : $html, $count );
	}

	/**
	 * Tokens eines rel-Werts: nur Buchstaben, Ziffern, - und _ (wie TemplateLanguage::with_rel), klein geschrieben,
	 * ohne Doppelte. Alles andere (Anführungszeichen, Gleichheitszeichen, Entities) fällt weg.
	 *
	 * @return string[]
	 */
	public static function rel_tokens( string $rel ): array {
		$tokens = preg_split( '/\s+/', strtolower( html_entity_decode( $rel, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ), -1, PREG_SPLIT_NO_EMPTY );
		return array_values( array_unique( array_filter( (array) $tokens, static fn( string $t ): bool => 1 === preg_match( '/^[a-z0-9_-]+$/', $t ) ) ) );
	}

	/** Lesbarer Text: ohne Block-Kommentare, Shortcodes und Tags, Entities aufgelöst, Leerraum zusammengefasst. */
	public static function plain( string $html ): string {
		$text = (string) preg_replace( '/<!--.*?-->/s', ' ', $html );
		$text = (string) preg_replace( '/<(script|style)\b.*?<\/\1>/is', ' ', $text );
		// Shortcodes (Name mit „_“ oder mit Attributen, schließende Tags) – „[Anzeige]“ bzw. „[Werbung]“ bleiben Text
		$text = (string) preg_replace( '/\[(?:[a-z][a-z0-9-]*_[a-z0-9_-]*(?:\s[^\]]*)?|[a-z][a-z0-9_-]*\s[^\]]*=[^\]]*|\/[a-z][a-z0-9_-]*)\]/', ' ', $text );
		$text = (string) preg_replace( '/<\/?(?:p|div|h[1-6]|li|br|figure|figcaption|td|th|section|blockquote)\b[^>]*>/i', ' ', $text );
		$text = html_entity_decode( strip_tags( $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- Pure function without WordPress.
		return trim( (string) preg_replace( '/[\s\x{00A0}]+/u', ' ', $text ) );
	}

	/**
	 * Steht eine Kennzeichnung im Text?
	 *
	 * @param string[] $extra Weitere Kennzeichnungen (eigenes „Anzeige“-Label der Einstellungen).
	 */
	public static function has_label( string $text, array $extra = array() ): bool {
		$words = self::LABEL_WORDS;
		foreach ( $extra as $word ) {
			$word = trim( (string) $word );
			if ( '' !== $word ) {
				$words[] = preg_quote( $word, '/' );
			}
		}
		if ( preg_match( '/(?<!\p{L})(?:' . implode( '|', $words ) . ')(?!\p{L})/iu', $text ) ) {
			return true;
		}
		return (bool) preg_match( '/(?<!\p{L})(?:' . implode( '|', self::LABEL_CASE ) . ')(?!\p{L})/u', $text );
	}

	/** Wird das Sternchen erklärt („* Affiliate-Link …“, „Mit * gekennzeichnete Links sind Werbelinks“)? */
	public static function explains_asterisk( string $text, array $extra = array() ): bool {
		$offset = 0;
		// WordPress ersetzt nur mb_substr() und mb_strlen(), nicht mb_strpos(): ohne mbstring zeichenweise über PCRE
		$chars = function_exists( 'mb_strpos' ) ? null : (array) preg_split( '//u', $text, -1, PREG_SPLIT_NO_EMPTY );
		while ( false !== ( $pos = null === $chars ? mb_strpos( $text, '*', $offset ) : array_search( '*', array_slice( $chars, $offset ), true ) ) ) {
			$pos += null === $chars ? 0 : $offset;
			if ( self::has_label( mb_substr( $text, max( 0, $pos - 60 ), 160 ), $extra ) ) {
				return true;
			}
			$offset = $pos + 1;
		}
		return false;
	}

	/** Steht der Amazon-Pflichthinweis im Text (Standardsätze oder der eigene Text der Einstellungen)? */
	public static function has_amazon_notice( string $text, string $own = '' ): bool {
		if ( preg_match( self::AMAZON_RE, $text ) ) {
			return true;
		}
		$own = trim( self::plain( $own ) );
		if ( mb_strlen( $own ) < 20 ) {
			return false;
		}
		$needle = mb_substr( $own, 0, 40 );
		return false !== ( function_exists( 'mb_stripos' ) ? mb_stripos( $text, $needle ) : stripos( $text, $needle ) );
	}

	/** Preise im Text, wenn nirgends ein Stand bzw. Datum steht (sonst 0). */
	public static function undated_prices( string $text ): int {
		$amount = '\d{1,3}(?:[.\'’\x{2009}\x{202F}]\d{3})*(?:[.,]\d{1,2}|,[-–])?';
		$found  = preg_match_all( '/(?:€|EUR|CHF|Fr\.|£|\$)\s?' . $amount . '(?!\d)|(?<![\d.,])' . $amount . '\s?(?:€|EUR|CHF|Euro|Franken)(?!\p{L})/u', $text );
		if ( ! $found ) {
			return 0;
		}
		$dated = '/(?<!\p{L})(?:stand|preisstand|aktualisiert|as of|last updated|updated|mis à jour|actualizado|aggiornato)(?!\p{L})|\b\d{1,2}\.\s?\d{1,2}\.\s?\d{2,4}\b|\b\d{4}-\d{2}-\d{2}\b|\b\d{1,2}\/\d{1,2}\/\d{2,4}\b/iu';
		return preg_match( $dated, $text ) ? 0 : (int) $found;
	}

	/**
	 * Platzierungen mit Preisverfolgung oder Alarmen (Preisverlauf, Preisalarm, Deals, Wieder-verfügbar).
	 *
	 * @param array<int, array{0: string, 1: array}> $placements PostCheck::placements().
	 */
	public static function price_features( array $placements ): bool {
		foreach ( $placements as [ $tag, $atts ] ) {
			if ( in_array( $tag, self::PRICE_TAGS, true ) ) {
				return true;
			}
			foreach ( array( 'stock_alert', 'price_alert', 'history' ) as $key ) {
				if ( in_array( strtolower( (string) ( $atts[ $key ] ?? '' ) ), array( '1', 'true', 'yes', 'on' ), true ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Einen Inhalt prüfen. Reine Funktion; den Zusammenhang (Boxen, Einstellungen, Website) liefert context().
	 *
	 * @param array $ctx {
	 *     @type string   $home           Host der Website.
	 *     @type string[] $own_hosts      Eigene Affiliate-Domains.
	 *     @type bool     $boxes          affilinode-Boxen im Beitrag.
	 *     @type bool     $box_amazon     Eine Box zeigt ein Amazon-Angebot.
	 *     @type bool     $box_notice     Boxen zeigen den Amazon-Hinweis (Einstellungen).
	 *     @type bool     $box_disclaimer Boxen zeigen den Affiliate-Hinweis „* …“ (Einstellungen).
	 *     @type bool     $site_notice    Amazon-Hinweis steht seitenweit (Widget, Footer).
	 *     @type bool     $price_features Preisverlauf/-alarm/Deals sind auf der Seite aktiv.
	 *     @type string[] $labels         Eigene Kennzeichnungen (Einstellung „Anzeige“-Label).
	 *     @type string   $amazon_text    Eigener Amazon-Hinweis (Einstellungen).
	 * }
	 * @return array{links: int, amazon: bool, networks: string[], issues: array<int, array>}
	 */
	public static function analyze( string $content, array $ctx ): array {
		$links  = self::links( $content, (string) ( $ctx['home'] ?? '' ), (array) ( $ctx['own_hosts'] ?? array() ) );
		$text   = self::plain( $content );
		$labels = (array) ( $ctx['labels'] ?? array() );
		$amazon = ! empty( $ctx['box_amazon'] ) || in_array( 'amazon', array_column( $links, 'network' ), true );
		$issues = array();

		if ( $links ) {
			$labelled = self::has_label( mb_substr( $text, 0, self::LEAD_CHARS ), $labels );
			if ( ! $labelled ) {
				$starred   = ! array_filter( $links, static fn( array $l ): bool => ! $l['starred'] );
				$explained = self::explains_asterisk( $text, $labels ) || ( ! empty( $ctx['boxes'] ) && ! empty( $ctx['box_disclaimer'] ) );
				$labelled  = $starred && $explained;
			}
			if ( ! $labelled ) {
				$issues[] = array(
					'code'     => 'label',
					'severity' => 'error',
					'count'    => count( $links ),
				);
			}
			$unsponsored = array_values( array_filter( $links, static fn( array $l ): bool => ! $l['sponsored'] ) );
			if ( $unsponsored ) {
				$bare     = array_filter( $unsponsored, static fn( array $l ): bool => ! $l['nofollow'] );
				$issues[] = array(
					'code'     => 'rel',
					'severity' => $bare ? 'error' : 'warning',
					'count'    => count( $unsponsored ),
					'hrefs'    => array_values( array_unique( array_column( $unsponsored, 'href' ) ) ),
				);
			}
		}
		if ( $amazon ) {
			$noticed = self::has_amazon_notice( $text, (string) ( $ctx['amazon_text'] ?? '' ) )
				|| ( ! empty( $ctx['box_amazon'] ) && ! empty( $ctx['box_notice'] ) )
				|| ! empty( $ctx['site_notice'] );
			if ( ! $noticed ) {
				$issues[] = array(
					'code'     => 'amazon_notice',
					'severity' => 'error',
				);
			}
			if ( ! empty( $ctx['price_features'] ) ) {
				$issues[] = array(
					'code'     => 'price_features',
					'severity' => 'error',
				);
			}
		}
		if ( $links || ! empty( $ctx['boxes'] ) ) {
			$prices = self::undated_prices( $text );
			if ( $prices ) {
				$issues[] = array(
					'code'     => 'price_date',
					'severity' => 'info',
					'count'    => $prices,
				);
			}
		}
		return array(
			'links'    => count( $links ),
			'amazon'   => $amazon,
			'networks' => array_values( array_unique( array_column( $links, 'network' ) ) ),
			'issues'   => $issues,
		);
	}

	/**
	 * Texte des eingefügten Hinweises für eine Seite: Sprache aus der Locale, für Deutsch das Land (Region der
	 * Locale, sonst das Land der Seite) – de_AT/de_CH bzw. AT/CH bekommen ihre eigene Fassung.
	 *
	 * @return array{label: string, text: string, amazon: string}
	 */
	public static function texts( string $wp_locale, string $country = '' ): array {
		$lang = strtolower( substr( $wp_locale, 0, 2 ) );
		if ( 'de' !== $lang ) {
			return self::TEXTS[ $lang ] ?? self::TEXTS['en'];
		}
		$region  = strtoupper( (string) substr( $wp_locale, 3, 2 ) );
		$country = in_array( $region, array( 'AT', 'CH' ), true ) ? $region : strtoupper( $country );
		if ( 'AT' === $country ) {
			return self::TEXTS['de_AT'];
		}
		if ( 'CH' === $country ) {
			return str_contains( $wp_locale, 'informal' ) || ( 'CH' !== $region && ! str_contains( $wp_locale, 'formal' ) ) ? self::TEXTS['de_CH_informal'] : self::TEXTS['de_CH'];
		}
		return str_contains( $wp_locale, 'formal' ) && ! str_contains( $wp_locale, 'informal' ) ? self::TEXTS['de_DE_formal'] : self::TEXTS['de_DE'];
	}

	/**
	 * Inneres HTML des Hinweises: Kennzeichnung mit Erklärung und/oder Amazon-Satz.
	 *
	 * @param array{label: string, text: string, amazon: string} $texts texts().
	 */
	public static function notice_inner( array $texts, bool $label, bool $amazon ): string {
		$parts = array();
		if ( $label ) {
			$parts[] = '<strong>' . esc_html( $texts['label'] ) . ':</strong> ' . esc_html( $texts['text'] );
		}
		if ( $amazon ) {
			$parts[] = esc_html( $texts['amazon'] );
		}
		return implode( ' ', $parts );
	}

	/**
	 * Hinweis als Absatz an den Anfang bzw. ans Ende setzen – als Absatz-Block, wenn der Inhalt Blöcke hat.
	 *
	 * @param string $where top oder end.
	 */
	public static function insert_notice( string $content, string $inner, string $where = 'top' ): string {
		$p = '<p class="' . self::CSS_CLASS . '">' . $inner . '</p>';
		if ( str_contains( $content, '<!-- wp:' ) ) {
			$p = '<!-- wp:paragraph {"className":"' . self::CSS_CLASS . '"} -->' . "\n" . $p . "\n" . '<!-- /wp:paragraph -->';
		}
		return 'end' === $where ? rtrim( $content ) . "\n\n" . $p . "\n" : $p . "\n\n" . ltrim( $content );
	}

	/**
	 * Inhalt korrigieren. Reine Funktion.
	 *
	 * @param string $fix    notice (Kennzeichnung oben, ggf. mit Amazon-Satz; nur Amazon fehlt: Satz ans Ende) oder rel.
	 * @param array  $result analyze() des Inhalts.
	 * @param array  $texts  texts().
	 * @return array{0: string, 1: int} Neuer Inhalt, Zahl der Änderungen (0 = nichts zu tun).
	 */
	public static function apply_fix( string $content, string $fix, array $result, array $texts, array $ctx ): array {
		$codes = array_column( (array) $result['issues'], 'code' );
		if ( 'rel' === $fix ) {
			return self::fix_rel( $content, (string) ( $ctx['home'] ?? '' ), (array) ( $ctx['own_hosts'] ?? array() ) );
		}
		if ( 'notice' !== $fix ) {
			return array( $content, 0 );
		}
		$label  = in_array( 'label', $codes, true );
		$amazon = in_array( 'amazon_notice', $codes, true );
		if ( $label ) {
			return array( self::insert_notice( $content, self::notice_inner( $texts, true, $amazon ), 'top' ), 1 );
		}
		if ( $amazon ) {
			return array( self::insert_notice( $content, self::notice_inner( $texts, false, true ), 'end' ), 1 );
		}
		return array( $content, 0 );
	}

	/** Welche Korrektur passt zu einem Befund ('' = keine)? */
	public static function fix_of( string $code ): string {
		return match ( $code ) {
			'label', 'amazon_notice' => 'notice',
			'rel'                    => 'rel',
			default                  => '',
		};
	}

	/**
	 * Teile einer Seite, die überall stehen (Footer, Seitenleisten), als Text – ohne die Hinweise der
	 * affilinode-Boxen, die nur auf dieser einen Seite stehen.
	 */
	public static function site_text( string $html ): string {
		$html  = (string) preg_replace( '/<(div|span)\s+class="acp-disc[^"]*"[^>]*>.*?<\/\1>/is', ' ', $html );
		$parts = array();
		$start = stripos( $html, '<footer' );
		if ( false === $start && preg_match( '/<[a-z]+[^>]+(?:id|class)="[^"]*footer[^"]*"/i', $html, $m, PREG_OFFSET_CAPTURE ) ) {
			$start = $m[0][1];
		}
		if ( false !== $start ) {
			$parts[] = substr( $html, (int) $start );
		}
		if ( preg_match_all( '/<aside\b.*?<\/aside>/is', $html, $asides ) ) {
			$parts = array_merge( $parts, $asides[0] );
		}
		return self::plain( implode( ' ', $parts ) );
	}

	// ─── WordPress ───────────────────────────────────────────────────────────────

	/**
	 * Eigene Affiliate-Domains aus den Einstellungen (Komma, Leerzeichen oder Zeilen getrennt) – Filter
	 * `affilinode_disclosure_hosts` für weitere.
	 *
	 * @return string[]
	 */
	public static function own_hosts(): array {
		$hosts = array();
		foreach ( preg_split( '/[\s,;]+/', strtolower( (string) Settings::get( 'disclosure_hosts' ) ), -1, PREG_SPLIT_NO_EMPTY ) as $host ) {
			$host = (string) preg_replace( '#^[a-z]+://#', '', $host );
			$host = explode( '/', $host )[0];
			if ( preg_match( '/^[a-z0-9.-]+\.[a-z]{2,}$/', $host ) ) {
				$hosts[] = $host;
			}
		}
		return array_values( array_unique( (array) Hooks::filter( 'disclosure_hosts', $hosts ) ) );
	}

	/**
	 * Zusammenhang für analyze(): Boxen des Beitrags, Einstellungen, seitenweiter Amazon-Hinweis, Amazon-Richtlinie.
	 *
	 * @param array<int, array>|null $items Presenter-Items, wenn schon geladen (EditorCheck).
	 */
	public static function context( string $content, int $post_id, ?array $items = null ): array {
		$placements = PostCheck::may_contain( $content ) ? PostCheck::placements( $content, $post_id ) : array();
		if ( null === $items ) {
			$items = $placements ? PostCheck::items_of_placements( $placements, $post_id ) : array();
		}
		$box_amazon = false;
		foreach ( $items as $item ) {
			$box_amazon = $box_amazon || View::is_associates_offer( (array) ( $item['shown'] ?? $item['best'] ?? array() ) );
		}
		$scope = I18n::scope( $post_id > 0 ? $post_id : null );
		$texts = I18n::texts( $scope );
		return array(
			'home'           => (string) wp_parse_url( home_url(), PHP_URL_HOST ),
			'own_hosts'      => self::own_hosts(),
			'boxes'          => (bool) $placements,
			'box_amazon'     => $box_amazon,
			'box_notice'     => '' !== (string) $texts['amazon'],
			'box_disclaimer' => '' !== (string) $texts['disclaimer'],
			'site_notice'    => self::site_notice(),
			// Schaltet die Richtlinie die Funktionen ab, ist nichts zu tun; mit schriftlicher Ausnahme auch nicht
			'price_features' => self::price_features( $placements ) && ! Policy::amazon_restricted() && ! Settings::get( 'amazon_exception' ),
			'labels'         => array_unique( array( (string) $texts['ad_label'], I18n::setting_text( 'ad_label', $scope['lang'], '' ) ) ),
			'amazon_text'    => I18n::setting_text( 'amazon_text', $scope['lang'], '' ),
			'scope'          => $scope,
		);
	}

	/**
	 * Texte des einzufügenden Hinweises in der Sprache der Seite; eigenes „Anzeige“-Label und eigener Amazon-Text
	 * aus den Einstellungen (übersetzt mit Polylang/WPML) gehen vor.
	 *
	 * @return array{label: string, text: string, amazon: string}
	 */
	public static function page_texts( array $scope ): array {
		$texts  = self::texts( (string) $scope['wp_locale'], (string) $scope['country'] );
		$label  = trim( wp_strip_all_tags( I18n::setting_text( 'ad_label', (string) $scope['lang'], '' ) ) );
		$amazon = trim( wp_strip_all_tags( I18n::setting_text( 'amazon_text', (string) $scope['lang'], '' ) ) );
		if ( '' !== $label ) {
			$texts['label'] = $label;
		}
		if ( '' !== $amazon ) {
			$texts['amazon'] = $amazon;
		}
		return $texts;
	}

	/**
	 * Prüfen mit Texten für die Anzeige – für Editor, klassischen Editor und Übersicht.
	 *
	 * @param array<int, array>|null $items Presenter-Items, wenn schon geladen.
	 * @return array{links: int, amazon: bool, issues: array, notice: array{top: string, end: string}, warn: bool}
	 */
	public static function check_content( string $content, int $post_id, ?array $items = null ): array {
		$ctx    = self::context( $content, $post_id, $items );
		$result = self::analyze( $content, $ctx );
		$texts  = self::page_texts( $ctx['scope'] );
		$codes  = array_column( $result['issues'], 'code' );
		foreach ( $result['issues'] as $i => $issue ) {
			$result['issues'][ $i ]['message'] = self::message( $issue );
			$result['issues'][ $i ]['fix']     = self::fix_of( (string) $issue['code'] );
		}
		$result['notice'] = array(
			// Kennzeichnung fehlt: Hinweis oben (mit Amazon-Satz, falls der auch fehlt); sonst Amazon-Satz am Ende
			'top' => in_array( 'label', $codes, true ) ? self::notice_inner( $texts, true, in_array( 'amazon_notice', $codes, true ) ) : '',
			'end' => ! in_array( 'label', $codes, true ) && in_array( 'amazon_notice', $codes, true ) ? self::notice_inner( $texts, false, true ) : '',
		);
		$result['warn'] = self::warn();
		return $result;
	}

	/** Text eines Befunds (in der Sprache des Redakteurs). */
	public static function message( array $issue ): string {
		$n = (int) ( $issue['count'] ?? 0 );
		switch ( $issue['code'] ) {
			case 'label':
				return __( 'Affiliate links without a visible label: put “Ad” (in German “Anzeige” or “Werbung”) at the beginning of the post, or mark every link with an asterisk and explain the asterisk.', 'affilinode' );
			case 'amazon_notice':
				return __( 'Amazon links without the required Amazon Associates disclosure (“As an Amazon Associate I earn from qualifying purchases.”) on the page – neither in the post, below an affilinode box nor in a widget or the footer.', 'affilinode' );
			case 'rel':
				return 'warning' === ( $issue['severity'] ?? '' )
					/* translators: %d: number of links */
					? sprintf( _n( '%d affiliate link only has rel="nofollow" – rel="sponsored" is the value for paid links.', '%d affiliate links only have rel="nofollow" – rel="sponsored" is the value for paid links.', $n, 'affilinode' ), $n )
					/* translators: %d: number of links */
					: sprintf( _n( '%d affiliate link without rel="sponsored" – search engines expect paid links to be marked.', '%d affiliate links without rel="sponsored" – search engines expect paid links to be marked.', $n, 'affilinode' ), $n );
			case 'price_features':
				return __( 'Amazon links together with affilinode price history, price alerts or deals: the Amazon Associates Program does not allow price tracking or alerts on such pages (policy 6(y)) unless Amazon has granted a written exception. Remove these boxes or the Amazon links.', 'affilinode' );
			case 'price_date':
				/* translators: %d: number of prices */
				return sprintf( _n( '%d price in the text without a date. Prices change – add “as of” with a date, or use an affilinode box, which shows the date by itself.', '%d prices in the text without a date. Prices change – add “as of” with a date, or use an affilinode box, which shows the date by itself.', $n, 'affilinode' ), $n );
		}
		return (string) $issue['code'];
	}

	/** Texte der Prüfung im Block-Editor (EditorCheck::assets()). */
	public static function editor_strings(): array {
		return array(
			'title'      => __( 'Disclosure', 'affilinode' ),
			'ok'         => __( 'Disclosure: everything is labelled.', 'affilinode' ),
			'noLinks'    => __( 'No affiliate links in this post.', 'affilinode' ),
			'prePublish' => __( 'affilinode: disclosure check', 'affilinode' ),
			'hint'       => __( 'Publishing is not blocked. Fixes change the post in the editor – they are kept as a revision when you save.', 'affilinode' ),
			'notice'     => __( 'Insert notice', 'affilinode' ),
			'rel'        => __( 'Add rel="sponsored"', 'affilinode' ),
			'inserted'   => __( 'Notice inserted. Remember to save.', 'affilinode' ),
			/* translators: %d: number of changed links (singular; the script picks the form by the number) */
			'relDone'     => _n( 'rel="sponsored" added to %d link. Remember to save.', 'rel="sponsored" added to %d links. Remember to save.', 1, 'affilinode' ),
			/* translators: %d: number of changed links (plural; the script picks the form by the number) */
			'relDoneMany' => _n( 'rel="sponsored" added to %d link. Remember to save.', 'rel="sponsored" added to %d links. Remember to save.', 2, 'affilinode' ),
			'relNone'    => __( 'The links could not be changed automatically (e.g. in a shortcode or a block of another plugin) – please add rel="sponsored" by hand.', 'affilinode' ),
		);
	}

	// ─── Korrektur gespeicherter Beiträge (Übersicht, klassischer Editor) ────────

	public static function routes(): void {
		Rest::route(
			'/disclosure/fix',
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'rest_fix' ),
				'permission_callback' => array( LinkGuard::class, 'can_edit_post' ),
				'args'                => array(
					'post' => array(
						'type'     => 'integer',
						'required' => true,
						'minimum'  => 1,
					),
					'fix'  => array(
						'type'     => 'string',
						'required' => true,
						'enum'     => array( 'notice', 'rel' ),
					),
				),
			)
		);
	}

	/**
	 * @param \WP_REST_Request $request Anfrage.
	 */
	public static function rest_fix( $request ) {
		$result = self::fix_post( (int) $request['post'], (string) $request['fix'] );
		return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
	}

	/**
	 * Gespeicherten Beitrag korrigieren: vorher den Stand als Revision sichern, dann speichern (neue Revision).
	 *
	 * @return array|\WP_Error
	 */
	public static function fix_post( int $post_id, string $fix ) {
		$post = get_post( $post_id );
		if ( ! $post ) {
			return new \WP_Error( 'acp_not_found', __( 'The post does not exist.', 'affilinode' ), array( 'status' => 404 ) );
		}
		$content = (string) $post->post_content;
		$ctx     = self::context( $content, $post_id );
		$result  = self::analyze( $content, $ctx );
		[ $after, $n ] = self::apply_fix( $content, $fix, $result, self::page_texts( $ctx['scope'] ), $ctx );
		if ( 0 === $n ) {
			return new \WP_Error( 'acp_nothing', __( 'Nothing to fix in this post (anymore).', 'affilinode' ), array( 'status' => 409 ) );
		}
		if ( function_exists( 'wp_save_post_revision' ) && wp_revisions_enabled( $post ) ) {
			wp_save_post_revision( $post_id );
		}
		// Geändert werden nur rel-Attribute (geprüfte Tokens) bzw. ein eigener Absatz. Ohne kses nur, wenn Benutzer
		// oder Autor unfiltered_html haben; sonst bereinigt wp_kses_post den Inhalt (Audit H2, PostRewrite::save_content()).
		$saved = PostRewrite::save_content( $post_id, $after );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}
		$state = self::state();
		$left  = self::analyze( $after, $ctx )['issues'];
		self::store( $state, $post_id, $left );
		update_option( self::STATE_OPTION, $state, false );
		return array(
			'ok'     => true,
			'count'  => $n,
			'issues' => count( $left ),
		);
	}

	// ─── Hintergrundprüfung und Übersicht ─────────────────────────────────────────

	public static function state(): array {
		$state = get_option( self::STATE_OPTION, array() );
		return is_array( $state ) ? $state : array();
	}

	/** Befunde eines Beitrags festhalten (ohne Hinweise, die nur informieren, kein Eintrag). */
	private static function store( array &$state, int $post_id, array $issues ): void {
		$keep = array();
		foreach ( $issues as $issue ) {
			$keep[] = array_intersect_key( $issue, array_flip( array( 'code', 'severity', 'count' ) ) );
		}
		if ( $keep ) {
			$state['posts'][ $post_id ] = array(
				'issues'     => $keep,
				'checked_at' => time(),
			);
		} else {
			unset( $state['posts'][ $post_id ] );
		}
	}

	/** Nächsten Schwung veröffentlichter Beiträge prüfen (stündlich mit dem Beitrags-Check). */
	public static function run_batch(): void {
		if ( ! PostCheck::enabled() ) {
			return;
		}
		$state  = self::state();
		$cursor = (int) ( $state['cursor'] ?? 0 );
		$ids    = self::post_ids( $cursor, self::BATCH );
		if ( ! $ids ) {
			$state['cursor']      = 0;
			$state['finished_at'] = time();
			foreach ( array( 'posts', 'amazon' ) as $key ) {
				foreach ( array_keys( (array) ( $state[ $key ] ?? array() ) ) as $post_id ) {
					if ( 'publish' !== get_post_status( (int) $post_id ) ) {
						unset( $state[ $key ][ $post_id ] );
					}
				}
			}
			update_option( self::STATE_OPTION, $state, false );
			return;
		}
		foreach ( $ids as $post_id ) {
			$post = get_post( $post_id );
			if ( $post ) {
				$content = (string) $post->post_content;
				$result  = self::analyze( $content, self::context( $content, (int) $post_id ) );
				self::store( $state, (int) $post_id, $result['issues'] );
				// Beiträge mit Amazon-Links merken: Die Richtlinie 6(y) gilt für die ganze Website (render_section)
				if ( $result['amazon'] ) {
					$state['amazon'][ (int) $post_id ] = 1;
				} else {
					unset( $state['amazon'][ (int) $post_id ] );
				}
			}
		}
		$state['cursor']     = max( $ids );
		$state['checked_at'] = time();
		update_option( self::STATE_OPTION, $state, false );
	}

	/**
	 * Veröffentlichte Beiträge mit Links oder affilinode-Inhalten nach `$after`, aufsteigend.
	 *
	 * @return int[]
	 */
	public static function post_ids( int $after, int $limit ): array {
		global $wpdb;
		$needles = array_merge( array( 'href=' ), PostCheck::needles() );
		$likes   = array_map( static fn( string $needle ): string => '%' . $wpdb->esc_like( $needle ) . '%', $needles );
		$where   = implode( ' OR ', array_fill( 0, count( $likes ), 'post_content LIKE %s' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Background check in batches (keyset pagination by ID) like PostCheck::post_ids(); $where holds only placeholders.
		$rows = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT ID FROM %i WHERE post_status = 'publish' AND ID > %d AND post_type NOT IN ('revision', 'nav_menu_item', 'attachment', 'wp_template', 'wp_template_part', 'wp_block', 'wp_navigation', 'wp_global_styles') AND ($where) ORDER BY ID ASC LIMIT %d",
				array_merge( array( $wpdb->posts, $after ), $likes, array( $limit ) )
			)
		);
		return array_map( 'intval', (array) $rows );
	}

	/**
	 * Steht der Amazon-Hinweis seitenweit? Widgets, Footer-Vorlagen (Block-Themes), Theme-Einstellungen und – falls
	 * dort nicht gefunden – Footer und Seitenleisten der Startseite (einmal abgerufen). 12 Stunden gecacht; Filter
	 * `affilinode_disclosure_site_notice` für Hinweise, die das Plugin nicht findet.
	 */
	public static function site_notice(): bool {
		static $memo = null;
		if ( null === $memo ) {
			$cached = get_transient( self::SITE_TRANSIENT );
			if ( is_array( $cached ) ) {
				$memo = ! empty( $cached['found'] );
			} else {
				$memo = self::scan_site();
				set_transient(
					self::SITE_TRANSIENT,
					array(
						'found' => $memo,
						'at'    => time(),
					),
					12 * HOUR_IN_SECONDS
				);
			}
		}
		return (bool) Hooks::filter( 'disclosure_site_notice', $memo );
	}

	public static function forget_site(): void {
		delete_transient( self::SITE_TRANSIENT );
	}

	private static function scan_site(): bool {
		$own     = I18n::setting_text( 'amazon_text', I18n::scope()['lang'], '' );
		$strings = array();
		$collect = static function ( $value ) use ( &$strings ): void {
			if ( is_array( $value ) ) {
				array_walk_recursive(
					$value,
					static function ( $v ) use ( &$strings ): void {
						if ( is_string( $v ) && '' !== $v ) {
							$strings[] = $v;
						}
					}
				);
			} elseif ( is_string( $value ) ) {
				$strings[] = $value;
			}
		};
		foreach ( array( 'widget_text', 'widget_custom_html', 'widget_block', 'astra-settings', 'generate_settings' ) as $option ) {
			$collect( get_option( $option, array() ) );
		}
		$collect( (array) get_theme_mods() );
		foreach ( get_posts( array( 'post_type' => 'wp_template_part', 'post_status' => 'publish', 'numberposts' => 20, 'suppress_filters' => true ) ) as $part ) { // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.SuppressFilters_suppress_filters -- Reads the site's own template parts (at most 20) for the disclosure check; language/query filters of other plugins must not hide any.
			$strings[] = (string) $part->post_content;
		}
		if ( self::has_amazon_notice( self::plain( implode( ' ', $strings ) ), $own ) ) {
			return true;
		}
		$response = wp_remote_get(
			home_url( '/' ),
			array(
				'timeout'     => 5,
				'redirection' => 3,
				'user-agent'  => 'affilinode/' . VERSION . ' (disclosure check)',
			)
		);
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return false;
		}
		return self::has_amazon_notice( self::site_text( (string) wp_remote_retrieve_body( $response ) ), $own );
	}

	/** Hinweis über dem klassischen Editor (nur mit Befunden, nur mit „beim Veröffentlichen warnen“). */
	public static function classic_notice(): void {
		if ( ! self::warn() || ! function_exists( 'get_current_screen' ) ) {
			return;
		}
		$screen = get_current_screen();
		if ( ! $screen || 'post' !== $screen->base || ( method_exists( $screen, 'is_block_editor' ) && $screen->is_block_editor() ) ) {
			return;
		}
		$post = get_post();
		if ( ! $post || '' === trim( (string) $post->post_content ) || ! current_user_can( 'edit_post', $post->ID ) ) {
			return;
		}
		$result = self::check_content( (string) $post->post_content, (int) $post->ID );
		if ( ! $result['issues'] ) {
			return;
		}
		?>
		<div class="notice notice-warning is-dismissible acp-disclosure" data-post="<?php echo esc_attr( (string) $post->ID ); ?>">
			<p><strong><?php esc_html_e( 'affilinode: disclosure check', 'affilinode' ); ?></strong></p>
			<?php self::render_issues( $result['issues'], (int) $post->ID ); ?>
			<p class="description"><?php esc_html_e( 'Checked: the saved version. Publishing is not blocked. Fixes save the post – the previous version is kept as a revision; save your own changes first.', 'affilinode' ); ?></p>
		</div>
		<?php
		self::fix_script();
	}

	/**
	 * Befunde mit Korrektur-Knöpfen.
	 *
	 * @param array<int, array> $issues Befunde (mit message, fix).
	 */
	private static function render_issues( array $issues, int $post_id ): void {
		echo '<ul style="list-style:disc;margin-left:1.5em">';
		$buttons = array();
		foreach ( $issues as $issue ) {
			echo '<li>' . esc_html( $issue['message'] ?? self::message( $issue ) ) . '</li>';
			$fix = $issue['fix'] ?? self::fix_of( (string) $issue['code'] );
			if ( '' !== $fix ) {
				$buttons[ $fix ] = true;
			}
		}
		echo '</ul>';
		if ( $buttons ) {
			echo '<p>';
			foreach ( array_keys( $buttons ) as $fix ) {
				printf(
					'<button type="button" class="button button-small" data-acp-disc-fix="%1$s" data-post="%2$d">%3$s</button> ',
					esc_attr( $fix ),
					(int) $post_id,
					esc_html( 'rel' === $fix ? __( 'Add rel="sponsored"', 'affilinode' ) : __( 'Insert notice', 'affilinode' ) )
				);
			}
			echo '</p>';
		}
	}

	/** Knöpfe „Hinweis einfügen“ / „rel ergänzen“ → POST disclosure/fix, danach neu laden. */
	private static function fix_script(): void {
		$handle = 'affilinode-disclosure-fix';
		wp_enqueue_script( $handle, plugins_url( 'assets/js/disclosure-fix.js', FILE ), array(), VERSION, true );
		wp_add_inline_script(
			$handle,
			'window.affilinodeDisclosure=' . wp_json_encode(
				array(
					'url'   => esc_url_raw( rest_url( Rest::NS . '/disclosure/fix' ) ),
					'nonce' => wp_create_nonce( 'wp_rest' ),
				)
			) . ';',
			'before'
		);
	}

	/** Abschnitt „Kennzeichnung“ auf der Seite „Beitrags-Check“. */
	public static function render_section( array $clicks ): void {
		$state = self::state();
		$rank  = array(
			'error'   => 0,
			'warning' => 1,
			'info'    => 2,
		);
		$rows  = array();
		foreach ( (array) ( $state['posts'] ?? array() ) as $post_id => $entry ) {
			$issues = (array) ( $entry['issues'] ?? array() );
			$worst  = 3;
			foreach ( $issues as $issue ) {
				$worst = min( $worst, $rank[ $issue['severity'] ?? 'info' ] ?? 2 );
			}
			$rows[] = array(
				'post'   => (int) $post_id,
				'issues' => $issues,
				'worst'  => $worst,
				'clicks' => (int) ( $clicks[ View::article_key( (int) $post_id ) ] ?? 0 ),
			);
		}
		usort( $rows, static fn( $a, $b ) => $a['worst'] <=> $b['worst'] ?: $b['clicks'] <=> $a['clicks'] );
		?>
		<h2 style="margin-top:2rem"><?php esc_html_e( 'Disclosure', 'affilinode' ); ?></h2>
		<p class="description">
			<?php esc_html_e( 'Posts with affiliate links – also links inserted by hand to Amazon, Awin, Tradedoubler, ADCELL, Webgains, CJ, eBay, AliExpress and your own short domains – that lack the “Ad” label, the Amazon Associates disclosure or rel="sponsored", or that combine Amazon links with price tracking. Fixes only on click: the previous version is kept as a revision. A notice in a widget or the footer counts for every page.', 'affilinode' ); ?>
		</p>
		<?php if ( ! empty( $state['amazon'] ) && ! Policy::amazon_restricted() && ! Settings::get( 'amazon_exception' ) && ( PriceAlerts::enabled() || PriceAlerts::stock_enabled() || Settings::get( 'deals_feed' ) ) ) : ?>
			<div class="notice is-dismissible notice-warning inline"><p>
				<?php
				/* translators: %d: number of posts with Amazon links */
				echo esc_html( sprintf( _n( '%d post contains Amazon links, but price alerts or deals of affilinode are switched on for this website. The Amazon Associates Program does not allow price tracking or alerts on a website with Amazon links (policy 6(y)) unless Amazon has granted a written exception – switch them off in the settings or confirm the exception there.', '%d posts contain Amazon links, but price alerts or deals of affilinode are switched on for this website. The Amazon Associates Program does not allow price tracking or alerts on a website with Amazon links (policy 6(y)) unless Amazon has granted a written exception – switch them off in the settings or confirm the exception there.', count( $state['amazon'] ), 'affilinode' ), count( $state['amazon'] ) ) );
				?>
			</p></div>
		<?php endif; ?>
		<?php if ( ! $rows ) : ?>
			<p><strong><?php echo esc_html( empty( $state['finished_at'] ) && empty( $state['checked_at'] ) ? __( 'The first pass is still running.', 'affilinode' ) : __( 'No disclosure problems found in the posts checked so far.', 'affilinode' ) ); ?></strong></p>
		<?php else : ?>
			<table class="widefat striped acp-stats__table">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Post', 'affilinode' ); ?></th>
						<th class="num"><?php esc_html_e( 'Clicks (30 days)', 'affilinode' ); ?></th>
						<th><?php esc_html_e( 'Findings', 'affilinode' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $rows as $acp_row ) : ?>
						<tr>
							<td>
								<a href="<?php echo esc_url( (string) get_edit_post_link( $acp_row['post'] ) ); ?>"><?php echo esc_html( get_the_title( $acp_row['post'] ) ?: '#' . $acp_row['post'] ); ?></a>
								· <a href="<?php echo esc_url( (string) get_permalink( $acp_row['post'] ) ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'view', 'affilinode' ); ?></a>
							</td>
							<td class="num"><?php echo esc_html( number_format_i18n( $acp_row['clicks'] ) ); ?></td>
							<td><?php self::render_issues( $acp_row['issues'], $acp_row['post'] ); ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
			<?php self::fix_script(); ?>
		<?php endif; ?>
		<?php
	}
}
