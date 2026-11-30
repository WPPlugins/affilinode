<?php
/**
 * Frontend-Assets: nur laden, wenn ein Shortcode auf der Seite ist.
 *
 * frontend.css  Basis, Produktbox, Kompakt, Button, Hinweis, Produktdetails (jede Darstellung)
 * cards.css     Karte, waagerechte Box, Grid, Liste
 * offers.css    Preisvergleich
 * compare.css   Produktvergleich (+ compare.js)
 * price-history.css Preisverlauf (Inline-SVG, ohne JavaScript)
 * tariffs.css   Gerät + Tarife
 * search.css    Produktsuche mit Facetten (+ search.js)
 * compat.css    Kompatibilitäts-Check (+ compat.js, Seitenknöpfe aus search.css)
 * advisor.css   Produktberater (+ advisor.js)
 * top.css       Bester in der Kategorie (Podium; Begründungen aus advisor.css)
 * scatter.css   Preis-Leistungs-Diagramm (Inline-SVG; + scatter.js für den Tooltip)
 * carousel.js   Karussell für Listen und Raster (Stile in cards.css)
 * link-preview.css/.js Mini-Karte an Textlinks bei Zeiger/Fokus (Einstellung, Standard aus)
 * energy.js     Folgekosten: rechnet geänderte Annahmen live nach (Stile in frontend.css)
 * coupons.js    Gutscheine: Code aufdecken, kopieren, ggf. Shop öffnen (Stile in frontend.css; ohne JS steht der Code da)
 * banners.js    Bannerbox: Original des Netzwerks nach Einwilligung, Awin-cons, Statistik je Banner (Stile in frontend.css)
 * packs.js      Packungsgrößen im Preisvergleich: Abschnitte je Größe → Reiter (Stile in frontend.css; ohne JS untereinander)
 * travel.js     Reise-Boxen (Packliste, Reiseplan): schickt die Auswahl beim Ändern ab (Stile in frontend.css; ohne JS bleibt der Knopf)
 * variants.js   Variantenwähler eines Modellprodukts: Chips für Farbe/Speicher schalten Bild und Kaufbereich um (Stile in
 *               frontend.css; ohne JS bleibt die Linkliste); wird erst beim Rendern einer solchen Box eingereiht
 * live.css      Ajax-Skeleton und Länderumschalter (mit loader.js)
 * loader.js     Ajax/Hybrid-Nachladen (nur wenn solche Blöcke vorkommen)
 * track.js      Affiliate-Klicks an Matomo, GA4, GTM, Umami (nur wenn ein Ziel an ist; sendet nichts ohne Tracker)
 * ab.js         A/B-Test: sichtbare Buttons und Klicks je Variante (nur wenn der Test läuft, AbTest.php)
 *
 * Auf AMP-Seiten (#78) kein JavaScript; das CSS derselben Teile kommt kompakt und AMP-konform als Inline-Stil (Amp.php).
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class Assets {

	/** Handle des Basis-Stylesheets; alle übrigen Handles hängen „-<Teil>“ an. */
	public const STYLE = 'affilinode';

	/** Origin der CDN-Bilder für <link rel="preconnect"> (einmal pro Seite). */
	private static ?string $preconnect = null;

	/** @var array<string, bool> Vom Prefetch vorgemerkte Teile (Handles ohne Präfix). */
	public static array $found = array();

	public static function register_hooks(): void {
		add_action( 'wp_enqueue_scripts', array( self::class, 'enqueue_for_page' ) );
		add_filter( 'wp_resource_hints', array( self::class, 'resource_hints' ), 10, 2 );
	}

	public static function register(): void {
		if ( wp_style_is( self::STYLE, 'registered' ) ) {
			return;
		}
		$base = plugins_url( 'assets/', FILE );
		wp_register_style( self::STYLE, $base . 'css/frontend.css', array(), VERSION );
		wp_add_inline_style( self::STYLE, wp_strip_all_tags( self::inline_css( Settings::all() ) ) );
		foreach ( array( 'cards', 'offers', 'compare', 'live', 'price-history', 'price-alert', 'tariffs' ) as $name ) {
			wp_register_style( self::STYLE . '-' . $name, $base . 'css/' . $name . '.css', array( self::STYLE ), VERSION );
		}
		// SEO-Bausteine (#116): FAQ, Breadcrumbs, Kategorie-Hubs, verwandte Produktseiten
		wp_register_style( self::STYLE . '-seo', $base . 'css/seo.css', array( self::STYLE ), VERSION );
		wp_register_style( self::STYLE . '-search', $base . 'css/search.css', array( self::STYLE, self::STYLE . '-cards' ), VERSION );
		wp_register_style( self::STYLE . '-compat', $base . 'css/compat.css', array( self::STYLE, self::STYLE . '-cards', self::STYLE . '-search' ), VERSION );
		wp_register_style( self::STYLE . '-advisor', $base . 'css/advisor.css', array( self::STYLE, self::STYLE . '-cards' ), VERSION );
		// Begründungen („Darum auf diesem Platz“) teilt sich die Box mit dem Produktberater (advisor.css)
		wp_register_style( self::STYLE . '-top', $base . 'css/top.css', array( self::STYLE, self::STYLE . '-cards', self::STYLE . '-advisor' ), VERSION );
		wp_register_style( self::STYLE . '-scatter', $base . 'css/scatter.css', array( self::STYLE ), VERSION );
		$script = array(
			'in_footer' => true,
			'strategy'  => 'defer',
		);
		// Adresse der REST-Routen für die Skripte, die mit dem Server sprechen (Audit H1): nur aus dieser Konfiguration,
		// nie aus data-Attributen im Beitrag. Ohne Nonce – die Skripte senden keine Cookies, Seiten-Caches bleiben gültig.
		wp_register_script( self::STYLE . '-rest', $base . 'js/rest.js', array(), VERSION, $script );
		wp_add_inline_script( self::STYLE . '-rest', 'window.affilinodeRestConfig=' . wp_json_encode( self::rest_config() ) . ';', 'before' );
		$rest = array( self::STYLE . '-rest' );
		wp_register_script( self::STYLE . '-compare', $base . 'js/compare.js', array(), VERSION, $script );
		wp_register_script( self::STYLE . '-picker', $base . 'js/compare-picker.js', array( self::STYLE . '-compare', self::STYLE . '-rest' ), VERSION, $script );
		wp_register_script( self::STYLE . '-loader', $base . 'js/loader.js', array(), VERSION, $script );
		wp_register_script( self::STYLE . '-alert', $base . 'js/price-alert.js', $rest, VERSION, $script );
		wp_register_script( self::STYLE . '-track', $base . 'js/track.js', array(), VERSION, $script );
		wp_register_script( self::STYLE . '-ab', $base . 'js/ab.js', array(), VERSION, $script );
		wp_register_script( self::STYLE . '-box-stats', $base . 'js/box-stats.js', array(), VERSION, $script );
		wp_register_script( self::STYLE . '-calculator', $base . 'js/calculator.js', array(), VERSION, $script );
		wp_register_script( self::STYLE . '-search', $base . 'js/search.js', $rest, VERSION, $script );
		wp_register_script( self::STYLE . '-compat', $base . 'js/compat.js', array(), VERSION, $script );
		// Reise-Boxen: Auswahl von Packliste und Reiseplan beim Ändern absenden (Formular mit Adress-Parametern)
		wp_register_script( self::STYLE . '-travel', $base . 'js/travel.js', array(), VERSION, $script );
		wp_register_script( self::STYLE . '-advisor', $base . 'js/advisor.js', $rest, VERSION, $script );
		wp_register_script( self::STYLE . '-scatter', $base . 'js/scatter.js', array(), VERSION, $script );
		wp_register_script( self::STYLE . '-carousel', $base . 'js/carousel.js', array(), VERSION, $script );
		// Mini-Karte an Textlinks (#80): Stile hängen am Basis-Stylesheet (Variablen), auch für Autolinks ohne Box
		wp_register_style( self::STYLE . '-link-preview', $base . 'css/link-preview.css', array( self::STYLE ), VERSION );
		wp_register_script( self::STYLE . '-link-preview', $base . 'js/link-preview.js', array(), VERSION, $script );
		wp_register_script( self::STYLE . '-energy', $base . 'js/energy.js', array(), VERSION, $script );
		wp_register_script( self::STYLE . '-coupons', $base . 'js/coupons.js', $rest, VERSION, $script );
		wp_register_script( self::STYLE . '-banners', $base . 'js/banners.js', array(), VERSION, $script );
		wp_register_script( self::STYLE . '-packs',$base . 'js/packs.js', array(), VERSION, $script );
		wp_register_style( self::STYLE . '-popup', $base . 'css/popup.css', array( self::STYLE ), VERSION );
		wp_register_script( self::STYLE . '-popup', $base . 'js/popup.js', array(), VERSION, $script );
		wp_register_script( self::STYLE . '-condition', $base . 'js/condition.js', array(), VERSION, $script );
		wp_register_script( self::STYLE . '-variants', $base . 'js/variants.js', array(), VERSION, $script );
		wp_register_script( self::STYLE . '-price-age', $base . 'js/price-age.js', array(), VERSION, $script );
	}

	/**
	 * Teile, die ein Shortcode braucht.
	 *
	 * @param array $a Attribute.
	 * @return string[]
	 */
	public static function parts( string $tag, array $a, string $mode ): array {
		$parts = array( 'base' );
		$tpl   = (string) ( $a['template'] ?? '' );
		$with_spares = 'affilinode_product' === $tag && in_array( strtolower( (string) ( $a['spare_parts'] ?? '' ) ), array( '1', 'true', 'yes', 'ja' ), true );
		// Alternativen unter der Box (#108): Karten wie [affilinode_alternatives]
		$with_alternatives = 'affilinode_product' === $tag && 'compact' !== $tpl && Alternatives::in_box( (string) ( $a['alternatives'] ?? '' ), (bool) Settings::get( 'box_alternatives' ) );
		if ( in_array( $tag, array( 'affilinode_products', 'affilinode_list', 'affilinode_amazon_list', 'affilinode_spare_parts', 'affilinode_accessories', 'affilinode_deals', 'affilinode_context', 'affilinode_search', 'affilinode_advisor', 'affilinode_compat', 'affilinode_alternatives', 'affilinode_complements', 'affilinode_top', 'affilinode_packing' ), true ) || $with_spares || $with_alternatives || ( 'affilinode_product' === $tag && in_array( $tpl, array( 'card', 'horizontal' ), true ) ) || '' !== CustomTemplates::requested( $tpl ) ) {
			$parts[] = 'cards';
		}
		if ( 'affilinode_offers' === $tag ) {
			$parts[] = 'offers';
		}
		if ( 'affilinode_compare' === $tag || 'affilinode_compare_picker' === $tag ) {
			$parts[] = 'compare';
			$parts[] = 'compare-js';
		}
		if ( 'affilinode_compare_picker' === $tag ) {
			$parts[] = 'picker';
		}
		if ( 'affilinode_price_history' === $tag ) {
			$parts[] = 'price-history';
		}
		// „Wieder verfügbar“ (#129): dasselbe Formular, Stylesheet und Skript wie der Preisalarm – auch unter der Produktbox
		$with_stock = 'affilinode_product' === $tag && 'compact' !== $tpl && in_array( strtolower( (string) ( $a['stock_alert'] ?? '' ) ), array( '1', 'true', 'yes', 'ja' ), true );
		if ( 'affilinode_price_alert' === $tag || 'affilinode_stock_alert' === $tag || $with_stock ) {
			$parts[] = 'price-alert';
		}
		if ( 'affilinode_tariffs' === $tag ) {
			$parts[] = 'tariffs';
		}
		if ( 'affilinode_calculator' === $tag ) {
			$parts[] = 'calculator';
		}
		if ( 'affilinode_search' === $tag ) {
			$parts[] = 'search';
		}
		if ( 'affilinode_advisor' === $tag ) {
			$parts[] = 'advisor';
		}
		if ( 'affilinode_compat' === $tag ) {
			$parts[] = 'compat';
		}
		if ( 'affilinode_top' === $tag ) {
			$parts[] = 'top';
		}
		// Reise-Boxen: Stile im Basis-Stylesheet, travel.js schickt die Auswahl beim Ändern ab (ohne Skript der Knopf)
		if ( 'affilinode_packing' === $tag || 'affilinode_trip_plan' === $tag ) {
			$parts[] = 'travel';
		}
		if ( 'affilinode_scatter' === $tag ) {
			$parts[] = 'scatter';
		}
		// „A vs B“ (#132): Tabelle mit den Stilen der Vergleichstabelle (ohne deren Skript), FAQ aus den SEO-Bausteinen
		if ( 'affilinode_versus' === $tag ) {
			$parts[] = 'compare';
			$parts[] = 'seo';
		}
		// Karussell (#80): Knöpfe, Tasten und Wechsel (ohne Skript bleibt eine scrollbare Reihe)
		if ( in_array( $tag, array( 'affilinode_products', 'affilinode_list', 'affilinode_amazon_list', 'affilinode_deals', 'affilinode_context' ), true ) && Shortcodes::carousel( $a ) ) {
			$parts[] = 'carousel';
		}
		// Mini-Karte an Textlinks (#80): Attribut preview vor der Einstellung
		$text_link = 'affilinode_link' === $tag || ( 'affilinode_field' === $tag && 'link' === strtolower( trim( (string) ( $a['field'] ?? '' ) ) ) );
		if ( $text_link && LinkPreview::enabled( (string) ( $a['preview'] ?? '' ) ) ) {
			$parts[] = 'link-preview';
		}
		// Folgekosten (#112): Stile im Basis-Stylesheet, energy.js rechnet geänderte Annahmen nach
		if ( 'affilinode_energy' === $tag ) {
			$parts[] = 'energy';
		}
		// Gutscheine (#115): Stile im Basis-Stylesheet, coupons.js deckt Codes auf und kopiert sie – auch unter Produktboxen
		$with_coupons = 'affilinode_product' === $tag && 'compact' !== $tpl && Coupons::in_box( (string) ( $a['coupons'] ?? '' ), (bool) Settings::get( 'box_coupons' ) );
		if ( 'affilinode_coupons' === $tag || $with_coupons ) {
			$parts[] = 'coupons';
		}
		// Werbebanner (#170): Stile im Basis-Stylesheet, banners.js lädt Originale nach Einwilligung und zählt je Banner
		if ( 'affilinode_banner' === $tag ) {
			$parts[] = 'banners';
		}
		// Packungsgrößen im Preisvergleich (#121): Stile im Basis-Stylesheet, packs.js macht aus den Abschnitten Reiter
		if ( 'affilinode_offers' === $tag && 'tabs' === Packs::mode( (string) ( $a['packs'] ?? '' ), (string) Settings::get( 'offers_packs' ) ) ) {
			$parts[] = 'packs';
		}
		// Variantenwähler eines Modellprodukts: im Server-Modus reiht ihn das Template selbst ein, sobald die Box eines
		// Modells entsteht; beim Nachladen (Ajax/Hybrid) entsteht sie erst später – dann muss das Skript schon da sein.
		if ( 'affilinode_product' === $tag && 'server' !== $mode && in_array( $tpl, array( '', 'box' ), true ) && '0' !== (string) ( $a['variants'] ?? '' ) ) {
			$parts[] = 'variants';
		}
		// „Alle Preise vergleichen“ (Attribut popup): im Server-Modus reiht ProductBox::popup() Stil und Skript selbst ein; beim
		// Nachladen (Ajax/Hybrid) kommt der Dialog erst per innerHTML – dann müssen Dialog, Preisvergleich und Reiter schon da sein.
		if ( 'affilinode_product' === $tag && 'server' !== $mode && 'compact' !== $tpl && Shortcodes::flag( (string) ( $a['popup'] ?? '' ) ) ) {
			array_push( $parts, 'popup', 'offers', 'packs' );
		}
		// „Preis aktualisiert vor …“ (#125): Alter im Browser aus dem Zeitstempel – nicht bei Darstellungen ohne Angebotspreis
		if ( 'off' !== View::price_age_format( (string) ( $a['price_age'] ?? '' ) ) && ! in_array( $tag, array( 'affilinode_price_alert', 'affilinode_stock_alert', 'affilinode_calculator', 'affilinode_details', 'affilinode_compare_picker', 'affilinode_price_history', 'affilinode_energy', 'affilinode_glance', 'affilinode_software', 'affilinode_support', 'affilinode_buytime', 'affilinode_seals', 'affilinode_trip_plan' ), true ) ) {
			$parts[] = 'price-age';
		}
		if ( 'server' !== $mode ) {
			$parts[] = 'loader';
		}
		if ( Settings::track_clicks() ) {
			$parts[] = 'track';
		}
		if ( AbTest::enabled() ) {
			$parts[] = 'ab';
		}
		// Preisalarm, Rechner und Produktdetails haben keine Affiliate-Buttons – nichts zu zählen.
		if ( BoxStats::enabled() && ! in_array( $tag, array( 'affilinode_price_alert', 'affilinode_stock_alert', 'affilinode_calculator', 'affilinode_details', 'affilinode_software', 'affilinode_support', 'affilinode_buytime', 'affilinode_seals' ), true ) ) {
			$parts[] = 'box-stats';
		}
		return $parts;
	}

	/**
	 * Früh im Head laden, wenn der Hauptinhalt Shortcodes enthält (sonst Fallback im Shortcode-Callback).
	 */
	public static function enqueue_for_page(): void {
		$parts = array_keys( self::$found + array_fill_keys( self::page_parts(), true ) );
		// Seiten ohne affilinode-Ausgabe: nichts registrieren (Einstellungs-CSS, Vorlagen-CSS, Handles) – enqueue_parts()
		// holt es nach, sobald ein Shortcode, Block oder Widget später doch etwas braucht.
		if ( $parts ) {
			self::register();
			self::enqueue_parts( $parts );
		}
	}

	/**
	 * Teile für die Shortcodes im Hauptbeitrag (Einzelseite), ohne Attribute – auch Amp::page_parts().
	 *
	 * @return string[]
	 */
	public static function page_parts(): array {
		$found = array();
		$post  = function_exists( 'is_singular' ) && is_singular() ? get_post() : null;
		if ( $post instanceof \WP_Post && ( str_contains( $post->post_content, '[affilinode_' ) || str_contains( $post->post_content, '[ac_' ) ) ) {
			// Nur Kennungen prüfen, die im Text vorkommen: has_shortcode() baut je Aufruf den Ausdruck über alle
			// registrierten Shortcodes und durchsucht den ganzen Beitrag – bei 80+ Kennungen spürbar bei langen Beiträgen.
			preg_match_all( '/\[(?:affilinode|ac)_[a-z0-9_]+/', $post->post_content, $named );
			$used = array_flip( array_map( static fn( string $match ): string => substr( $match, 1 ), $named[0] ) );
			foreach ( Shortcodes::tags() as $tag ) {
				if ( isset( $used[ $tag ] ) && has_shortcode( $post->post_content, $tag ) ) {
					foreach ( self::parts( Shortcodes::canonical( $tag ), array(), (string) Settings::get( 'render_mode' ) ) as $part ) {
						$found[ $part ] = true;
					}
				}
			}
		}
		return array_keys( $found );
	}

	/**
	 * Assets für einen Shortcode einreihen (auch spät aus dem Callback – WordPress gibt sie dann im Footer aus).
	 *
	 * @param array $a Attribute.
	 */
	public static function enqueue( string $tag, array $a, string $mode ): void {
		self::enqueue_parts( self::parts( $tag, $a, $mode ) );
	}

	/**
	 * @param string[] $parts Teile.
	 */
	public static function enqueue_parts( array $parts ): void {
		if ( ! $parts ) {
			return;
		}
		// AMP (#78): kein eigenes JavaScript, CSS kompakt als Inline-Stil (Amp.php)
		if ( Amp::is_request() ) {
			Amp::enqueue( $parts );
			return;
		}
		self::register();
		foreach ( $parts as $part ) {
			switch ( $part ) {
				case 'base':
					wp_enqueue_style( self::STYLE );
					break;
				case 'cards':
				case 'offers':
				case 'compare':
				case 'price-history':
				case 'tariffs':
				case 'seo':
					wp_enqueue_style( self::STYLE . '-' . $part );
					break;
				case 'price-alert':
					wp_enqueue_style( self::STYLE . '-price-alert' );
					wp_enqueue_script( self::STYLE . '-alert' );
					break;
				case 'compare-js':
					wp_enqueue_script( self::STYLE . '-compare' );
					break;
				case 'picker':
					wp_enqueue_script( self::STYLE . '-picker' );
					break;
				case 'loader':
					wp_enqueue_style( self::STYLE . '-live' );
					self::enqueue_script_once( 'loader', 'window.affilinodeLoader=' . wp_json_encode( self::loader_config() ) . ';' );
					break;
				case 'track':
					self::enqueue_script_once( 'track', 'window.affilinodeTrack=' . wp_json_encode( self::track_config() ) . ';' );
					break;
				case 'calculator':
					wp_enqueue_script( self::STYLE . '-calculator' );
					break;
				case 'energy':
					wp_enqueue_script( self::STYLE . '-energy' );
					break;
				case 'coupons':
					wp_enqueue_script( self::STYLE . '-coupons' );
					break;
				case 'packs':
					wp_enqueue_script( self::STYLE . '-packs' );
					break;
				case 'variants':
					wp_enqueue_script( self::STYLE . '-variants' );
					break;
				case 'popup':
					wp_enqueue_style( self::STYLE . '-popup' );
					wp_enqueue_script( self::STYLE . '-popup' );
					break;
				case 'banners':
					// Statistik je Banner nur mit Box-Statistik (stats = '' schaltet sie in banners.js ab)
					self::enqueue_script_once( 'banners', 'window.affilinodeBanners=' . wp_json_encode( array( 'stats' => BoxStats::banner_url() ) ) . ';' );
					break;
				case 'price-age':
					wp_enqueue_script( self::STYLE . '-price-age' );
					break;
				case 'search':
					wp_enqueue_style( self::STYLE . '-search' );
					wp_enqueue_script( self::STYLE . '-search' );
					break;
				case 'advisor':
					wp_enqueue_style( self::STYLE . '-advisor' );
					wp_enqueue_script( self::STYLE . '-advisor' );
					break;
				case 'top':
					wp_enqueue_style( self::STYLE . '-top' );
					break;
				case 'scatter':
					wp_enqueue_style( self::STYLE . '-scatter' );
					wp_enqueue_script( self::STYLE . '-scatter' );
					break;
				case 'carousel':
					wp_enqueue_script( self::STYLE . '-carousel' );
					break;
				case 'link-preview':
					wp_enqueue_style( self::STYLE . '-link-preview' );
					self::enqueue_script_once( 'link-preview', 'window.affilinodeLinkPreviewConfig=' . wp_json_encode( self::link_preview_config() ) . ';' );
					break;
				case 'travel':
					wp_enqueue_script( self::STYLE . '-travel' );
					break;
				case 'compat':
					wp_enqueue_style( self::STYLE . '-compat' );
					wp_enqueue_script( self::STYLE . '-compat' );
					break;
				case 'ab':
					self::enqueue_script_once( 'ab', 'window.affilinodeAb=' . wp_json_encode( AbTest::config() ) . ';' );
					break;
				case 'box-stats':
					self::enqueue_script_once( 'box-stats', 'window.affilinodeBoxStats=' . wp_json_encode( BoxStats::config() ) . ';' );
					break;
			}
		}
	}

	private static function enqueue_script_once( string $name, string $inline ): void {
		$handle = self::STYLE . '-' . $name;
		if ( ! wp_script_is( $handle, 'enqueued' ) ) {
			// Die Zeilen sind feste Zuweisungen mit wp_json_encode(); ein </script in einem Wert darf den Block nie beenden.
			wp_add_inline_script( $handle, str_ireplace( '</script', '<\/script', $inline ), 'before' );
			wp_enqueue_script( $handle );
		}
	}

	/**
	 * Konfiguration der Mini-Karte an Textlinks (#80): Farbschema der Boxen und „bei %s“ in der Sprache der Seite.
	 *
	 * @return array<string, string>
	 */
	public static function link_preview_config(): array {
		$scheme = (string) Settings::get( 'color_scheme' );
		return array(
			'scheme' => in_array( $scheme, array( 'light', 'dark', 'auto' ), true ) ? $scheme : 'light',
			/* translators: %s: shop name, e.g. "at Amazon" */
			'at'     => __( 'at %s', 'affilinode' ),
		);
	}

	/**
	 * Konfiguration von rest.js: Grundadresse der Routen des Plugins und REST-Präfix der Site (rest.js prüft damit
	 * Origin und Pfad). Ohne Nonce: Die Skripte rufen nur öffentliche Routen ohne Cookies auf.
	 *
	 * @return array{base: string, prefix: string}
	 */
	public static function rest_config(): array {
		return array(
			'base'   => untrailingslashit( esc_url_raw( rest_url( Rest::NS ) ) ),
			'prefix' => trim( (string) rest_get_url_prefix(), '/' ),
		);
	}

	/**
	 * Öffentliche Konfiguration des Nachlade-Scripts (ohne Nonce, damit Seiten-Caches funktionieren).
	 *
	 * @return array<string, mixed>
	 */
	public static function loader_config(): array {
		return array(
			'url'    => rest_url( Rest::NS . '/render' ),
			'margin' => (int) Settings::get( 'lazy_margin' ),
			'maxAge' => (int) Settings::get( 'price_max_age' ) * 3600,
			'geo'    => Geo::enabled(),
		);
	}

	/**
	 * Tracking-Konfiguration in der Sprache der aktuellen Seite.
	 *
	 * matomo: Matomo an/aus (fehlt bei Konfigurationen bis 0.38 im Seiten-Cache – track.js nimmt dann „an“);
	 * ga4, gtm, umami: Ereignisname, '' = Ziel aus. post: Beitrag der Seite als Rückfall für post_id.
	 *
	 * @return array<string, mixed>
	 */
	public static function track_config(): array {
		$object  = function_exists( 'get_queried_object_id' ) ? (int) get_queried_object_id() : 0;
		$lang    = I18n::scope( $object ?: null )['lang'];
		$targets = Settings::analytics_targets();
		$config  = array(
			'matomo'   => in_array( 'matomo', $targets, true ),
			'target'   => (string) Settings::get( 'tracking_target' ),
			'category' => I18n::setting_text( 'tracking_category', $lang, 'Affiliate' ),
			'action'   => I18n::setting_text( 'tracking_action', $lang, 'Klick {shop}' ),
			'name'     => I18n::setting_text( 'tracking_name', $lang, '{product}' ),
			'value'    => 'price' === Settings::get( 'tracking_value' ),
		);
		foreach ( array( 'ga4', 'gtm', 'umami' ) as $target ) {
			$config[ $target ] = in_array( $target, $targets, true ) ? Settings::analytics_event( $target ) : '';
		}
		$config['post'] = function_exists( 'is_singular' ) && is_singular() ? $object : 0;
		return $config;
	}

	/** Buttongrößen (#71): Höhe, Schriftgröße und Innenabstand je Größe; m = Standard aus frontend.css. */
	public const BUTTON_SIZES = array(
		's' => array(
			'--acp-btn-h'  => '40px',
			'--acp-btn-fs' => '.875rem',
			'--acp-btn-px' => '.95rem',
		),
		'l' => array(
			'--acp-btn-h'  => '52px',
			'--acp-btn-fs' => '1.0625rem',
			'--acp-btn-px' => '1.35rem',
		),
	);

	/** Einstellungen, die die Darstellung bestimmen – Live-Vorschau in den Einstellungen (Rest::appearance()). */
	public const APPEARANCE_KEYS = array( 'accent_color', 'cta_color', 'cta_hover_color', 'button_size', 'corner_radius', 'badge_winner_color', 'badge_value_color', 'badge_color' );

	/**
	 * Darstellung aus den Einstellungen als CSS-Variablen: Farben auf :root, Größen und Radien auf :where(.acp)
	 * (gleiche Spezifität wie in frontend.css, danach ausgegeben – Regeln des Themes auf .acp gehen weiter vor).
	 *
	 * Textfarben (Button, Hover, Badges) wählt text_on() für ausreichenden Kontrast. Hover „automatisch“ bleibt ein
	 * color-mix() der Buttonfarbe im Stylesheet (folgt so auch einer im Theme überschriebenen --acp-cta); nur bei
	 * sehr dunklen Farben wird aufgehellt statt abgedunkelt.
	 *
	 * @param array<string, mixed> $settings Effektive Einstellungen.
	 */
	public static function inline_css( array $settings ): string {
		$defaults = Settings::defaults();
		$color    = static fn( string $key ): ?string => Settings::hex( (string) ( $settings[ $key ] ?? '' ) );
		$accent   = $color( 'accent_color' ) ?? $defaults['accent_color'];
		$cta      = $color( 'cta_color' ) ?? $defaults['cta_color'];
		$root     = array(
			'--acp-accent'   => $accent,
			'--acp-cta'      => $cta,
			'--acp-cta-text' => self::text_on( $cta ),
		);

		$hover = $color( 'cta_hover_color' );
		if ( null === $hover ) {
			$lighten = self::luminance( $cta ) < 0.03;
			if ( $lighten ) {
				$root['--acp-cta-hover'] = 'color-mix(in srgb,var(--acp-cta) 80%,#fff)';
			}
			$root['--acp-cta-hover-text'] = self::text_on( $lighten ? self::mix( $cta, '#ffffff', 0.2 ) : self::mix( $cta, '#000000', 0.15 ) );
		} else {
			$root['--acp-cta-hover']      = $hover;
			$root['--acp-cta-hover-text'] = self::text_on( $hover );
		}

		// Badges: andere = eigene Farbe oder Akzentfarbe; Testsieger/Preis-Leistung fallen im Stylesheet darauf zurück
		$badge                    = $color( 'badge_color' );
		$root['--acp-badge-text'] = self::text_on( $badge ?? $accent );
		if ( null !== $badge ) {
			$root['--acp-badge'] = $badge;
		}
		foreach ( array( 'winner', 'value' ) as $type ) {
			$own = $color( 'badge_' . $type . '_color' );
			if ( null !== $own ) {
				$root[ '--acp-badge-' . $type ]           = $own;
				$root[ '--acp-badge-' . $type . '-text' ] = self::text_on( $own );
			}
		}

		$box    = self::BUTTON_SIZES[ (string) ( $settings['button_size'] ?? '' ) ] ?? array();
		$radius = max( 0, min( 32, (int) ( $settings['corner_radius'] ?? Settings::RADIUS ) ) );
		if ( Settings::RADIUS !== $radius ) {
			// Verhältnisse wie im Standard: Box 16, innen 11, Button 12
			$box += array(
				'--acp-radius'     => $radius . 'px',
				'--acp-radius-sm'  => (int) round( $radius * 11 / 16 ) . 'px',
				'--acp-btn-radius' => (int) round( $radius * 12 / 16 ) . 'px',
			);
		}

		$css = ':root{' . self::declarations( $root ) . '}';
		return $box ? $css . ':where(.acp){' . self::declarations( $box ) . '}' : $css;
	}

	/**
	 * @param array<string, string> $vars Variable => Wert.
	 */
	private static function declarations( array $vars ): string {
		return implode( ';', array_map( static fn( $name, $value ) => $name . ':' . $value, array_keys( $vars ), $vars ) );
	}

	/** Relative Leuchtdichte (WCAG) einer Hex-Farbe. */
	public static function luminance( string $hex ): float {
		$hex = ltrim( $hex, '#' );
		if ( 3 === strlen( $hex ) ) {
			$hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
		}
		$channel = static function ( string $part ): float {
			$c = hexdec( $part ) / 255;
			return $c <= 0.03928 ? $c / 12.92 : ( ( $c + 0.055 ) / 1.055 ) ** 2.4;
		};
		return 0.2126 * $channel( substr( $hex, 0, 2 ) ) + 0.7152 * $channel( substr( $hex, 2, 2 ) ) + 0.0722 * $channel( substr( $hex, 4, 2 ) );
	}

	/** Kontrastverhältnis zweier Hex-Farben nach WCAG (1–21). */
	public static function contrast( string $a, string $b ): float {
		$la = self::luminance( $a );
		$lb = self::luminance( $b );
		return ( max( $la, $lb ) + 0.05 ) / ( min( $la, $lb ) + 0.05 );
	}

	/**
	 * Zwei Hex-Farben mischen wie color-mix(in srgb, …): $share Anteil von $with (0–1). Ergebnis #rrggbb.
	 */
	public static function mix( string $hex, string $with, float $share ): string {
		$rgb = static function ( string $value ): array {
			$value = ltrim( $value, '#' );
			if ( 3 === strlen( $value ) ) {
				$value = $value[0] . $value[0] . $value[1] . $value[1] . $value[2] . $value[2];
			}
			return array( hexdec( substr( $value, 0, 2 ) ), hexdec( substr( $value, 2, 2 ) ), hexdec( substr( $value, 4, 2 ) ) );
		};
		$a   = $rgb( $hex );
		$b   = $rgb( $with );
		$out = '#';
		for ( $i = 0; $i < 3; $i++ ) {
			$out .= sprintf( '%02x', (int) round( $a[ $i ] * ( 1 - $share ) + $b[ $i ] * $share ) );
		}
		return $out;
	}

	/**
	 * Weiß oder Fast-Schwarz – je nachdem, was auf der Hintergrundfarbe mehr Kontrast hat.
	 */
	public static function text_on( string $hex ): string {
		$lum   = self::luminance( $hex );
		$white = 1.05 / ( $lum + 0.05 );
		$dark  = ( $lum + 0.05 ) / ( 0.0137 + 0.05 ); // #111827
		return $white >= $dark ? '#ffffff' : '#111827';
	}

	/**
	 * Erstes CDN-Bild der Seite merken (für preconnect).
	 *
	 * @param array<int|string, array> $products Produkte (inkl. replacement).
	 */
	public static function note_images( array $products ): void {
		if ( null !== self::$preconnect ) {
			return;
		}
		foreach ( $products as $product ) {
			$candidates = array_merge( (array) ( $product['images'] ?? array() ), (array) ( $product['replacement']['product']['images'] ?? array() ) );
			foreach ( $candidates as $image ) {
				if ( 'cdn' !== ( $image['source'] ?? '' ) ) {
					continue;
				}
				$parts = wp_parse_url( (string) ( $image['url'] ?? '' ) );
				if ( ! empty( $parts['host'] ) && in_array( $parts['scheme'] ?? '', array( 'http', 'https' ), true ) ) {
					self::$preconnect = $parts['scheme'] . '://' . $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' );
					return;
				}
			}
		}
	}

	/**
	 * @param array  $urls     Bestehende Hints.
	 * @param string $relation dns-prefetch|preconnect|…
	 */
	public static function resource_hints( $urls, $relation ) {
		if ( 'preconnect' === $relation && self::$preconnect ) {
			$urls[] = array( 'href' => self::$preconnect );
		}
		return $urls;
	}
}
