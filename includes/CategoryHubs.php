<?php
/**
 * Kategorie-Hubs (#116): je Kategorie des Anzeige-Baums eine Übersichtsseite mit Unterkategorien, „Bester in der
 * Kategorie“, Suche mit Filtern und den Produktseiten der Kategorie – [affilinode_category_hub].
 *
 * Einrichtung: unter Einstellungen → Produktseiten eine WordPress-Seite als „Seite der Kategorie-Hubs“ wählen (z. B.
 * „Kategorien“ unter /kategorien/). Die Seite selbst zeigt die Übersicht aller Kategorien, /kategorien/<schlüssel>/
 * den Hub einer Kategorie (Schlüssel mit Bindestrich, z. B. /kategorien/smart-plug/). Die Seite bleibt eine normale
 * Seite des Themes – Kopf, Fuß und Seitenleiste wie gewohnt; steht der Shortcode nicht im Inhalt, hängt das Plugin
 * ihn an. Ohne gewählte Seite gibt es keine Hubs (und keine Kategorie-Glieder in den Breadcrumbs).
 *
 * Adressen und Canonicals: Jede Kategorie hat genau EINE Adresse, die ihrer Hauptstelle im Anzeige-Baum. Querverweise
 * aus #99 („Autobatterie“ zusätzlich unter „Batterie / Akku“) erscheinen in den Listen, verlinken aber auf die
 * Hauptstelle; eine eigene Adresse bekommen sie nie. Der Canonical eines Hubs ist immer seine saubere Adresse ohne
 * Filter oder Seitenzahl der Suche – für WordPress selbst (get_canonical_url), Yoast SEO und Rank Math. Unbekannte und
 * leere Kategorien ergeben 404 (keine dünnen Seiten).
 *
 * Sitemaps: Hubs mit Produkten stehen in der Sitemap des jeweils aktiven Systems – WordPress-Sitemaps (eigener
 * Anbieter „affilinodehubs“, nur wenn sie eingeschaltet sind), Yoast SEO (in der Seiten-Sitemap) und Rank Math (eigene Sitemap
 * „affilinodehubs-sitemap.xml“ über rank_math/sitemap/providers, RankMathHubSitemap.php).
 * Yoast und Rank Math schalten die WordPress-Sitemaps selbst ab; doppelte Einträge gibt es also nicht.
 *
 * Die Produktliste zeigt veröffentlichte Produktseiten (ProductPost) der Kategorie samt Unterkategorien. Welche Art
 * ein Produkt hat, steht an der Seite (ProductPost::TYPE_META, gepflegt beim Anzeigen und vom automatischen Abgleich).
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class CategoryHubs {

	public const TAG = 'affilinode_category_hub';

	/** Abfragevariable mit dem Schlüssel der Kategorie (Bindestriche statt Unterstrichen). */
	public const VAR = 'affilinode_hub';

	/** Stand der Rewrite-Regel (Seite und Adresse) – ändert er sich, werden die Regeln neu geschrieben. */
	public const RULES_OPTION = 'affilinode_hub_rules';

	/** Produktseiten je Hub (alphabetisch); alles Weitere findet die Suche. */
	public const PAGES_LIMIT = 60;

	/** Name des Anbieters in den WordPress-Sitemaps (nur Kleinbuchstaben, /wp-sitemap-affilinodehubs-1.xml). */
	public const SITEMAP = 'affilinodehubs';

	/** @var array{key: string, node: ?array}|null Hub der aktuellen Anfrage (einmal je Anfrage ermittelt). */
	private static ?array $current = null;

	public static function register_hooks(): void {
		add_action( 'init', array( self::class, 'register' ), 20 );
		add_filter( 'query_vars', array( self::class, 'query_vars' ) );
		add_action( 'template_redirect', array( self::class, 'template_redirect' ), 5 );
		add_filter( 'redirect_canonical', array( self::class, 'redirect_canonical' ) );
		add_filter( 'the_content', array( self::class, 'content' ), 9 );
		add_filter( 'the_title', array( self::class, 'title' ), 10, 2 );
		add_filter( 'document_title_parts', array( self::class, 'document_title' ) );
		add_filter( 'get_canonical_url', array( self::class, 'canonical' ) );
		// Yoast SEO
		add_filter( 'wpseo_canonical', array( self::class, 'canonical' ) );
		add_filter( 'wpseo_opengraph_url', array( self::class, 'canonical' ) );
		add_filter( 'wpseo_title', array( self::class, 'seo_title' ) );
		add_filter( 'wpseo_opengraph_title', array( self::class, 'seo_title' ) );
		add_filter( 'wpseo_sitemap_page_content', array( self::class, 'sitemap_xml' ) );
		// Rank Math
		add_filter( 'rank_math/frontend/canonical', array( self::class, 'canonical' ) );
		add_filter( 'rank_math/opengraph/url', array( self::class, 'canonical' ) );
		add_filter( 'rank_math/frontend/title', array( self::class, 'seo_title' ) );
		add_filter( 'rank_math/sitemap/providers', array( self::class, 'rank_math_providers' ) );
		// WordPress-Sitemaps (nur wenn eingeschaltet; Yoast und Rank Math schalten sie ab)
		add_action( 'wp_sitemaps_init', array( self::class, 'core_sitemap' ) );
		// Mehrsprachig (#126): hreflang und Sprachumschalter zeigen im Hub auf denselben Hub der anderen Sprache
		add_filter( 'pll_rel_hreflang_attributes', array( self::class, 'translation_links' ) );
		add_filter( 'pll_the_language_link', array( self::class, 'translation_link' ) );
		add_filter( 'wpml_hreflangs', array( self::class, 'translation_links' ) );
		add_filter( 'icl_ls_languages', array( self::class, 'wpml_switcher' ) );
	}

	/**
	 * Adresse der Hub-Seite einer Sprache (Polylang/WPML liefern sie für hreflang und Umschalter) → derselbe Hub in
	 * dieser Sprache. Andere Adressen bleiben, ebenso alles außerhalb eines Hubs.
	 */
	public static function translation_link( $url ): string {
		$url  = (string) $url;
		$node = self::current()['node'];
		if ( null === $node || '' === $url ) {
			return $url;
		}
		foreach ( self::page_ids() as $page ) {
			if ( untrailingslashit( (string) get_permalink( $page ) ) === untrailingslashit( strtok( $url, '?#' ) ) ) {
				$own = self::url( (string) $node['key'], $page );
				return '' !== $own ? $own : $url;
			}
		}
		return $url;
	}

	/**
	 * Filter pll_rel_hreflang_attributes / wpml_hreflangs: hreflang → Adresse.
	 *
	 * @param array<string, string> $links Adressen je hreflang.
	 * @return array<string, string>
	 */
	public static function translation_links( $links ): array {
		$links = (array) $links;
		if ( null === self::current()['node'] ) {
			return $links;
		}
		foreach ( $links as $hreflang => $url ) {
			$links[ $hreflang ] = self::translation_link( $url );
		}
		return $links;
	}

	/**
	 * Filter icl_ls_languages (Sprachumschalter von WPML): Sprache → Angaben mit url.
	 *
	 * @param array $languages Sprachen.
	 * @return array
	 */
	public static function wpml_switcher( $languages ): array {
		$languages = (array) $languages;
		if ( null === self::current()['node'] ) {
			return $languages;
		}
		foreach ( $languages as $code => $language ) {
			if ( is_array( $language ) && isset( $language['url'] ) ) {
				$languages[ $code ]['url'] = self::translation_link( $language['url'] );
			}
		}
		return $languages;
	}

	/**
	 * Gewählte Seite der Hubs (0 = keine bzw. nicht veröffentlicht). Mit Polylang/WPML (#126) die Übersetzung in der
	 * Sprache der Anfrage, sonst die gewählte Seite selbst.
	 */
	public static function page_id(): int {
		$id = self::published( (int) Settings::get( 'category_hub_page' ) );
		if ( $id > 0 && Multilingual::per_post() ) {
			$translated = self::published( Multilingual::translated( $id, Multilingual::current_slug() ) );
			if ( $translated > 0 ) {
				return $translated;
			}
		}
		return $id;
	}

	/**
	 * Seite der Hubs in allen Sprachen (#126): Sprachkürzel → Seite; ohne Mehrsprachen-Plugin nur die gewählte
	 * Seite (Schlüssel '').
	 *
	 * @return array<string, int>
	 */
	public static function page_ids(): array {
		$id = self::published( (int) Settings::get( 'category_hub_page' ) );
		if ( $id < 1 ) {
			return array();
		}
		$out = array();
		if ( Multilingual::per_post() ) {
			foreach ( Multilingual::translations( $id, 'page' ) as $slug => $page ) {
				if ( self::published( (int) $page ) > 0 ) {
					$out[ (string) $slug ] = (int) $page;
				}
			}
		}
		return $out ? $out : array( '' => $id );
	}

	/** Veröffentlichte Seite oder 0. */
	private static function published( int $id ): int {
		if ( $id < 1 || ! function_exists( 'get_post' ) ) {
			return 0;
		}
		$post = get_post( $id );
		return $post && 'page' === $post->post_type && 'publish' === $post->post_status ? $id : 0;
	}

	public static function enabled(): bool {
		return self::page_id() > 0;
	}

	/** Teil der Adresse zu einem Schlüssel: smart_plug → smart-plug. */
	public static function slug( string $key ): string {
		return str_replace( '_', '-', $key );
	}

	/** Schlüssel zu einem Teil der Adresse ('' = ungültig). */
	public static function key_from_slug( string $slug ): string {
		$slug = strtolower( trim( $slug ) );
		return preg_match( '/^[a-z0-9-]{1,64}$/', $slug ) ? str_replace( '-', '_', $slug ) : '';
	}

	/** Adresse des Hubs einer Kategorie ('' = keine Hubs); `$page`: Seite der Hubs einer bestimmten Sprache. */
	public static function url( string $key, int $page = 0 ): string {
		$page = $page > 0 ? $page : self::page_id();
		if ( $page < 1 || '' === $key ) {
			return '';
		}
		$base = (string) get_permalink( $page );
		if ( '' === $base ) {
			return '';
		}
		if ( '' === (string) get_option( 'permalink_structure' ) ) {
			return add_query_arg( self::VAR, self::slug( $key ), $base );
		}
		return trailingslashit( $base ) . self::slug( $key ) . '/';
	}

	/** Adresse der Übersicht (die gewählte Seite selbst). */
	public static function overview_url(): string {
		$page = self::page_id();
		return $page > 0 ? (string) get_permalink( $page ) : '';
	}

	/**
	 * Rewrite-Regel <seite>/<schlüssel>/ → Seite mit Abfragevariable. Ändern sich Seite oder ihre Adresse, werden die
	 * Regeln einmal neu geschrieben (auch das Abschalten räumt die Regel wieder ab).
	 */
	public static function register(): void {
		if ( function_exists( 'add_shortcode' ) ) {
			add_shortcode( self::TAG, array( self::class, 'shortcode' ) );
		}
		// Je Sprache eine Regel (#126): die Übersetzungen der Seite haben eigene Adressen.
		$parts = array();
		foreach ( self::page_ids() as $page ) {
			$uri = (string) get_page_uri( $page );
			if ( '' !== $uri ) {
				add_rewrite_rule( '^' . preg_quote( $uri, '#' ) . '/([a-z0-9-]{1,64})/?$', 'index.php?page_id=' . $page . '&' . self::VAR . '=$matches[1]', 'top' );
				$parts[] = $page . '|' . $uri;
			}
		}
		$signature = implode( ',', $parts );
		if ( (string) get_option( self::RULES_OPTION, '' ) !== $signature ) {
			// Mit Autoload: wird bei jeder Anfrage gelesen
			update_option( self::RULES_OPTION, $signature, true );
			flush_rewrite_rules( false );
		}
	}

	/**
	 * @param string[] $vars Öffentliche Abfragevariablen.
	 * @return string[]
	 */
	public static function query_vars( $vars ): array {
		$vars   = (array) $vars;
		$vars[] = self::VAR;
		return $vars;
	}

	/**
	 * Hub der aktuellen Anfrage: Schlüssel und Kategorie (node null = unbekannt oder leer). Leerer Schlüssel = kein Hub
	 * (andere Seite oder die Übersicht).
	 *
	 * @return array{key: string, node: ?array}
	 */
	public static function current(): array {
		if ( null !== self::$current ) {
			return self::$current;
		}
		$none = array(
			'key'  => '',
			'node' => null,
		);
		if ( is_admin() || ! function_exists( 'get_query_var' ) || ! did_action( 'wp' ) ) {
			return $none;
		}
		$key  = self::key_from_slug( (string) get_query_var( self::VAR ) );
		$page = 0;
		foreach ( self::page_ids() as $candidate ) {
			if ( is_page( $candidate ) ) {
				$page = $candidate; // Seite der Hubs in der Sprache der Anfrage (#126)
				break;
			}
		}
		if ( $page < 1 || '' === $key ) {
			self::$current = $none;
			return $none;
		}
		$index         = Seo::index( Seo::categories( I18n::scope( $page )['locale'] ) );
		$node          = $index[ $key ] ?? null;
		self::$current = array(
			'key'  => $key,
			'node' => is_array( $node ) && Seo::ROOT !== $key && (int) ( $node['totalProductCount'] ?? 0 ) > 0 ? $node : null,
		);
		return self::$current;
	}

	/** Nur für Tests: ermittelten Hub vergessen. */
	public static function reset(): void {
		self::$current = null;
	}

	/** Unbekannte oder leere Kategorie: 404 statt einer leeren Seite. */
	public static function template_redirect(): void {
		$current = self::current();
		if ( '' === $current['key'] || null !== $current['node'] ) {
			return;
		}
		global $wp_query;
		if ( $wp_query instanceof \WP_Query ) {
			$wp_query->set_404();
		}
		status_header( 404 );
		nocache_headers();
	}

	/**
	 * Keine Weiterleitung von /kategorien/smart-plug/ auf /kategorien/ (WordPress hielte die Abfragevariable sonst
	 * für überflüssig).
	 *
	 * @param string|false $url Ziel der Weiterleitung.
	 * @return string|false
	 */
	public static function redirect_canonical( $url ) {
		return '' !== self::current()['key'] ? false : $url;
	}

	/**
	 * Steht der Shortcode nicht in der Seite der Hubs, hängt das Plugin ihn an (vor do_shortcode, Priorität 11).
	 *
	 * @param string $content Inhalt.
	 */
	public static function content( $content ): string {
		$content = (string) $content;
		$page    = self::page_id();
		if ( $page < 1 || ! is_page( $page ) || ! in_the_loop() || ! is_main_query() || has_shortcode( $content, self::TAG ) ) {
			return $content;
		}
		// Im Hub einer Kategorie ersetzt der Hub den Einleitungstext der Übersicht.
		return ( '' !== self::current()['key'] ? '' : $content ) . "\n\n[" . self::TAG . "]\n";
	}

	/**
	 * Überschrift der Seite im Hub: Bezeichnung der Kategorie statt „Kategorien“.
	 *
	 * @param string $title   Titel.
	 * @param int    $post_id Beitrag.
	 */
	public static function title( $title, $post_id = 0 ): string {
		$node = self::current()['node'];
		if ( null === $node || (int) $post_id !== self::page_id() ) {
			return (string) $title;
		}
		return esc_html( Seo::label( $node ) );
	}

	/**
	 * @param array $parts Teile des Dokumenttitels.
	 * @return array
	 */
	public static function document_title( $parts ): array {
		$parts = (array) $parts;
		$node  = self::current()['node'];
		if ( null !== $node ) {
			$parts['title'] = Seo::label( $node );
		}
		return $parts;
	}

	/**
	 * Titel aus Yoast SEO bzw. Rank Math: Name der Seite durch die Kategorie ersetzen (sonst davorsetzen).
	 *
	 * @param string $title Titel des SEO-Plugins.
	 */
	public static function seo_title( $title ): string {
		$title = (string) $title;
		$node  = self::current()['node'];
		if ( null === $node ) {
			return $title;
		}
		$label = Seo::label( $node );
		$page  = (string) get_post_field( 'post_title', self::page_id(), 'raw' );
		if ( '' !== $page && str_contains( $title, $page ) ) {
			return str_replace( $page, $label, $title );
		}
		return '' !== $title ? $label . ' – ' . $title : $label;
	}

	/**
	 * Canonical des Hubs: immer die saubere Adresse (ohne Filter und Seitenzahl der Suche).
	 *
	 * @param string $url Canonical von WordPress bzw. SEO-Plugin.
	 */
	public static function canonical( $url ): string {
		$node = self::current()['node'];
		if ( null === $node ) {
			return (string) $url;
		}
		$own = self::url( (string) $node['key'] );
		return '' !== $own ? $own : (string) $url;
	}

	/** Gibt es Adressen für die Sitemaps (Hubs oder Vergleichsseiten, #132)? */
	public static function sitemap_enabled(): bool {
		return self::enabled() || VersusPages::enabled();
	}

	/**
	 * Adressen aller Hubs mit Produkten (für die Sitemaps), in der Sprache der Website – dazu die Vergleichsseiten
	 * „A vs B“ (#132, VersusPages::sitemap_urls()) in derselben Sitemap.
	 *
	 * @return string[]
	 */
	public static function sitemap_urls(): array {
		if ( ! self::enabled() ) {
			return VersusPages::sitemap_urls();
		}
		$urls = array();
		foreach ( Seo::index( Seo::categories( I18n::scope( self::page_id() )['locale'] ) ) as $key => $node ) {
			if ( Seo::ROOT === (string) $key || (int) ( $node['totalProductCount'] ?? 0 ) < 1 ) {
				continue;
			}
			$url = self::url( (string) $key );
			if ( '' !== $url ) {
				$urls[] = $url;
			}
		}
		return array_merge( $urls, VersusPages::sitemap_urls() );
	}

	/**
	 * Rank Math: eigene Sitemap der Hubs als Anbieter (rank_math/sitemap/providers). Die Klasse implementiert das
	 * Interface von Rank Math und wird nur geladen, wenn es dieses gibt.
	 *
	 * @param array $providers Anbieter nach Name.
	 * @return array
	 */
	public static function rank_math_providers( $providers ): array {
		$providers = (array) $providers;
		if ( self::sitemap_enabled() && interface_exists( '\\RankMath\\Sitemap\\Providers\\Provider' ) ) {
			$providers[ self::SITEMAP ] = new RankMathHubSitemap();
		}
		return $providers;
	}

	/**
	 * Zusätzliche Einträge der Seiten-Sitemap von Yoast SEO (wpseo_sitemap_page_content).
	 *
	 * @param string $content Bisheriger Zusatz.
	 */
	public static function sitemap_xml( $content ): string {
		$xml = (string) $content;
		foreach ( self::sitemap_urls() as $url ) {
			$xml .= "\t<url>\n\t\t<loc>" . htmlspecialchars( $url, ENT_XML1 | ENT_QUOTES, 'UTF-8' ) . "</loc>\n\t</url>\n";
		}
		return $xml;
	}

	/**
	 * Eigener Anbieter der WordPress-Sitemaps – nur wenn sie eingeschaltet sind.
	 *
	 * @param \WP_Sitemaps $sitemaps Sitemaps.
	 */
	public static function core_sitemap( $sitemaps ): void {
		if ( ! self::sitemap_enabled() || ! is_object( $sitemaps ) || ! method_exists( $sitemaps, 'sitemaps_enabled' ) || ! $sitemaps->sitemaps_enabled() ) {
			return;
		}
		$sitemaps->registry->add_provider( self::SITEMAP, new HubSitemap() );
	}

	/**
	 * Produktseiten der genannten Produktarten (veröffentlicht, alphabetisch).
	 *
	 * @param string[] $types   Schlüssel der Produktarten.
	 * @param int[]    $exclude Diese Beiträge nicht.
	 * @return array<int, array{url: string, title: string}>
	 */
	public static function pages( array $types, int $limit, array $exclude = array() ): array {
		$types = array_values( array_filter( array_map( array( Seo::class, 'clean_key' ), $types ) ) );
		if ( ! $types || ! ProductPost::enabled() || ! function_exists( 'get_posts' ) ) {
			return array();
		}
		$posts = get_posts(
			array(
				'post_type'        => ProductPost::TYPE,
				'post_status'      => 'publish',
				'numberposts'      => $limit,
				'orderby'          => 'title',
				'order'            => 'ASC',
				'post__not_in'     => array_map( 'intval', $exclude ),
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Small indexed meta lookup, limited to $limit posts.
				'meta_query'       => array(
					array(
						'key'     => ProductPost::TYPE_META,
						'value'   => $types,
						'compare' => 'IN',
					),
				),
				'no_found_rows'    => true,
				'suppress_filters' => false,
			)
		);
		$out = array();
		foreach ( (array) $posts as $post ) {
			$out[] = array(
				'url'   => (string) get_permalink( $post ),
				'title' => (string) get_the_title( $post ),
			);
		}
		return $out;
	}

	/**
	 * Attribute: type (feste Kategorie; leer = aus der Adresse bzw. Übersicht), top / search / pages / versus (0 = Abschnitt
	 * weglassen), by (Wertung der Top-Box, wie [affilinode_top]), locale, country.
	 *
	 * @return array<string, string>
	 */
	public static function defaults(): array {
		return array(
			'type'    => '',
			'top'     => '1',
			'by'      => 'rating',
			'search'  => '1',
			'pages'   => '1',
			// Vergleichsseiten „A vs B“ der Kategorie (#132)
			'versus'  => '1',
			'locale'  => '',
			'country' => '',
		);
	}

	/**
	 * Shortcode-Callback: Hub einer Kategorie oder – ohne Kategorie – die Übersicht aller Kategorien.
	 *
	 * @param array|string $atts Attribute.
	 */
	public static function shortcode( $atts ): string {
		$a          = shortcode_atts( self::defaults(), is_array( $atts ) ? $atts : array(), self::TAG );
		$post_id    = function_exists( 'get_the_ID' ) ? (int) get_the_ID() : 0;
		$scope      = I18n::scope( $post_id ?: null, (string) $a['locale'], (string) $a['country'] );
		$categories = Seo::categories( $scope['locale'] );
		if ( ! $categories ) {
			return '';
		}
		$key = Seo::clean_key( (string) $a['type'] );
		if ( '' === $key ) {
			$current = self::current();
			if ( '' !== $current['key'] ) {
				if ( null === $current['node'] ) {
					return '';
				}
				$key = (string) $current['node']['key'];
			}
		}
		Seo::enqueue();
		if ( '' === $key ) {
			return self::overview( $categories );
		}
		$node = Seo::index( $categories )[ $key ] ?? null;
		if ( null === $node ) {
			return '';
		}
		return self::hub( $categories, $node, $a );
	}

	/**
	 * Übersicht: oberste Kategorien mit ihren Unterkategorien (zwei Ebenen), nur mit Produkten.
	 *
	 * @param array<int, array> $categories Kategorien der API.
	 */
	public static function overview( array $categories ): string {
		$items = '';
		foreach ( Seo::children( $categories, Seo::ROOT ) as $top ) {
			$sub = '';
			foreach ( Seo::children( $categories, (string) $top['key'] ) as $child ) {
				$sub .= '<li>' . self::link( $child ) . '</li>';
			}
			$items .= '<li class="acp-hub__group">' . self::link( $top, 'acp-hub__top' ) . ( '' !== $sub ? '<ul class="acp-hub__sub">' . $sub . '</ul>' : '' ) . '</li>';
		}
		if ( '' === $items ) {
			return '';
		}
		return '<nav class="acp-hub acp-hub--overview" aria-label="' . esc_attr__( 'Categories', 'affilinode' ) . '"><ul class="acp-hub__tree">' . $items . '</ul></nav>';
	}

	/**
	 * Hub einer Kategorie: Unterkategorien, Top-Box, Suche mit Filtern, Produktseiten.
	 *
	 * @param array<int, array>     $categories Kategorien der API.
	 * @param array                 $node       Kategorie.
	 * @param array<string, string> $a          Attribute.
	 */
	public static function hub( array $categories, array $node, array $a ): string {
		$key   = (string) $node['key'];
		$label = Seo::label( $node );
		$html  = '';

		$subs = '';
		foreach ( Seo::children( $categories, $key ) as $child ) {
			$subs .= '<li>' . self::link( $child ) . '</li>';
		}
		if ( '' !== $subs ) {
			$html .= '<nav class="acp-hub__subs" aria-label="' . esc_attr__( 'Subcategories', 'affilinode' ) . '"><ul>' . $subs . '</ul></nav>';
		}

		$shortcodes = Plugin::instance()->shortcodes();
		$scope_atts = array_filter(
			array(
				'locale'  => (string) ( $a['locale'] ?? '' ),
				'country' => (string) ( $a['country'] ?? '' ),
			)
		);
		if ( '0' !== (string) ( $a['top'] ?? '1' ) ) {
			$html .= $shortcodes->shortcode(
				array(
					'type' => $key,
					'by'   => (string) ( $a['by'] ?? 'rating' ),
				) + $scope_atts,
				null,
				'affilinode_top'
			);
		}
		if ( '0' !== (string) ( $a['search'] ?? '1' ) ) {
			$html .= $shortcodes->shortcode(
				array(
					'type'  => $key,
					/* translators: %s: category in plural, e.g. Smartphones */
					'title' => sprintf( __( 'Search all %s', 'affilinode' ), $label ),
				) + $scope_atts,
				null,
				'affilinode_search'
			);
		}
		if ( '0' !== (string) ( $a['pages'] ?? '1' ) ) {
			$html .= self::pages_html( self::pages( Seo::subtree( $categories, $key ), self::PAGES_LIMIT ), $label );
		}
		// Vergleichsseiten „A vs B“ der Kategorie samt Unterkategorien (#132)
		if ( '0' !== (string) ( $a['versus'] ?? '1' ) ) {
			$html .= VersusPages::hub_section( Seo::subtree( $categories, $key ) );
		}
		return '' !== $html ? '<div class="acp-hub" data-acp-hub="' . esc_attr( $key ) . '">' . $html . '</div>' : '';
	}

	/**
	 * Liste der Produktseiten einer Kategorie.
	 *
	 * @param array<int, array{url: string, title: string}> $pages Produktseiten.
	 */
	public static function pages_html( array $pages, string $label ): string {
		if ( ! $pages ) {
			return '';
		}
		$items = '';
		foreach ( $pages as $page ) {
			$items .= '<li><a href="' . esc_url( $page['url'] ) . '">' . esc_html( $page['title'] ) . '</a></li>';
		}
		/* translators: %s: category in plural, e.g. Smartphones */
		$title = sprintf( __( '%s in detail', 'affilinode' ), $label );
		return '<section class="acp-hub__pages"><h2 class="acp-page-heading">' . esc_html( $title ) . '</h2><ul class="acp-linklist">' . $items . '</ul></section>';
	}

	/**
	 * Verweis auf eine Kategorie: immer auf die Hauptstelle; ohne Hubs nur der Text. Mit Anzahl der Produkte.
	 *
	 * @param array $node Kategorie (auch Querverweis).
	 */
	private static function link( array $node, string $class = '' ): string {
		$url   = self::url( Seo::target( $node ) );
		$label = esc_html( Seo::label( $node ) );
		$count = (int) ( $node['totalProductCount'] ?? 0 );
		$attr  = '' !== $class ? ' class="' . esc_attr( $class ) . '"' : '';
		$text  = '' !== $url ? '<a href="' . esc_url( $url ) . '"' . $attr . '>' . $label . '</a>' : '<span' . $attr . '>' . $label . '</span>';
		return $text . ( $count > 0 ? ' <span class="acp-hub__count">(' . esc_html( number_format_i18n( $count ) ) . ')</span>' : '' );
	}
}
