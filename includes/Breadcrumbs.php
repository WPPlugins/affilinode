<?php
/**
 * Breadcrumbs für Produktseiten und Kategorie-Hubs entlang des Anzeige-Baums (#116).
 *
 * Produktseite: Startseite › Kategorien › Elektronik › Smartphones › Galaxy A55. Hub: Startseite › Kategorien ›
 * Elektronik › Smartphones. Die Kategorie-Glieder folgen immer der Hauptstelle (nie einem Querverweis aus #99) und
 * erscheinen nur mit Kategorie-Hubs – ohne Hub hätten sie keine Adresse, und Google verlangt eine je Glied.
 *
 * Kein doppeltes JSON-LD:
 * - Yoast SEO gibt auf jeder Seite eine BreadcrumbList aus – das Plugin ergänzt nur deren Glieder
 *   (`wpseo_breadcrumb_links`; wirkt auf das HTML von yoast_breadcrumb() und das Schema gleichermaßen).
 * - Rank Math ebenso über `rank_math/frontend/breadcrumb/items` (Schema nur mit eingeschalteten Breadcrumbs; sind sie
 *   aus, gibt das Plugin die eigene BreadcrumbList aus).
 * - Andere SEO-Plugins mit eigener BreadcrumbList (All in One SEO, SEOPress, The SEO Framework): keine eigene Ausgabe.
 * - Ohne SEO-Plugin: eigene BreadcrumbList in den strukturierten Daten des Plugins (StructuredData::breadcrumbs()).
 *
 * Sichtbar: [affilinode_breadcrumbs] bzw. affilinode_breadcrumbs() im Theme. Abschaltbar über die Einstellung
 * „Breadcrumbs entlang der Kategorien“ (seo_breadcrumbs).
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class Breadcrumbs {

	public const TAG = 'affilinode_breadcrumbs';

	/** @var array|false|null Zusammenhang der aktuellen Seite (null = noch nicht ermittelt, false = keiner). */
	private static $context = null;

	public static function register_hooks(): void {
		add_action( 'init', array( self::class, 'register' ) );
		add_filter( 'wpseo_breadcrumb_links', array( self::class, 'yoast' ), 20 );
		add_filter( 'rank_math/frontend/breadcrumb/items', array( self::class, 'rank_math' ), 20 );
		// Nach CategoryHubs::template_redirect() (404 für unbekannte Kategorien)
		add_action( 'template_redirect', array( self::class, 'schema' ), 20 );
	}

	public static function register(): void {
		if ( function_exists( 'add_shortcode' ) ) {
			add_shortcode( self::TAG, array( self::class, 'shortcode' ) );
		}
	}

	public static function enabled(): bool {
		return (bool) Settings::get( 'seo_breadcrumbs' );
	}

	/** Nur für Tests: ermittelten Zusammenhang vergessen. */
	public static function reset(): void {
		self::$context = null;
	}

	/**
	 * Zusammenhang der aktuellen Seite: Art (product oder hub), Seite der Hubs, Kategorie-Glieder und die Seite selbst.
	 *
	 * @return array{mode: string, host: ?array, categories: array, current: array}|null
	 */
	public static function context(): ?array {
		if ( null !== self::$context ) {
			return self::$context ?: null;
		}
		if ( ! self::enabled() || is_admin() || ! function_exists( 'is_singular' ) || ! did_action( 'wp' ) ) {
			return null;
		}
		self::$context = false;
		$host          = null;
		if ( CategoryHubs::enabled() ) {
			$host = array(
				'name' => wp_strip_all_tags( (string) get_post_field( 'post_title', CategoryHubs::page_id(), 'raw' ) ),
				'url'  => CategoryHubs::overview_url(),
			);
		}

		$hub = CategoryHubs::current();
		if ( null !== $hub['node'] ) {
			$page       = CategoryHubs::page_id();
			$chain      = Seo::chain( Seo::categories( I18n::scope( $page )['locale'] ), (string) $hub['node']['key'] );
			$current    = array_pop( $chain );
			$categories = self::crumbs( $chain );
			if ( is_array( $current ) ) {
				self::$context = array(
					'mode'       => 'hub',
					'host'       => $host,
					'categories' => $categories,
					'current'    => array(
						'name' => Seo::label( $current ),
						'url'  => CategoryHubs::url( (string) $current['key'] ),
					),
				);
			}
			return self::$context ?: null;
		}

		// Vergleichsseite „A vs B“ (#132): mit Hubs entlang der Kategorie des Paares, sonst unter der Seite der Vergleiche
		$versus = VersusPages::current();
		if ( null !== $versus['pair'] ) {
			$categories = array();
			$drop       = '';
			$vs_host    = $host;
			if ( null !== $host ) {
				$categories = self::crumbs( Seo::chain( Seo::categories( I18n::scope( VersusPages::page_id() )['locale'] ), (string) $versus['pair']['type'], (array) $versus['pair']['path'] ) );
				$drop       = VersusPages::overview_url();
			} else {
				$vs_host = array(
					'name' => wp_strip_all_tags( (string) get_post_field( 'post_title', VersusPages::page_id(), 'raw' ) ),
					'url'  => VersusPages::overview_url(),
				);
			}
			self::$context = array(
				'mode'       => 'versus',
				'host'       => $vs_host,
				'categories' => $categories,
				'current'    => array(
					'name' => (string) $versus['pair']['title'],
					'url'  => VersusPages::url( $versus['slug'] ),
				),
				// Mit Hubs ersetzt die Kategorie-Kette die Seite der Vergleiche
				'drop'       => $drop,
			);
			return self::$context;
		}

		if ( ProductPost::enabled() && is_singular( ProductPost::TYPE ) ) {
			$post_id    = (int) get_queried_object_id();
			$product    = ProductPost::data( $post_id );
			$categories = array();
			if ( null !== $host && is_array( $product ) ) {
				$type       = (string) ( $product['productType']['key'] ?? '' );
				$path       = (array) ( $product['productType']['path'] ?? array() );
				$categories = self::crumbs( Seo::chain( Seo::categories( I18n::scope( $post_id )['locale'] ), $type, $path ) );
			}
			self::$context = array(
				'mode'       => 'product',
				'host'       => $host,
				'categories' => $categories,
				'current'    => array(
					'name' => wp_strip_all_tags( (string) get_the_title( $post_id ) ),
					'url'  => (string) get_permalink( $post_id ),
				),
			);
		}
		return self::$context ?: null;
	}

	/**
	 * Kategorien als Glieder (nur mit Adresse).
	 *
	 * @param array<int, array> $chain Kategorien von oben nach unten.
	 * @return array<int, array{name: string, url: string}>
	 */
	public static function crumbs( array $chain ): array {
		$out = array();
		foreach ( $chain as $node ) {
			$url = CategoryHubs::url( (string) ( $node['key'] ?? '' ) );
			if ( '' !== $url ) {
				$out[] = array(
					'name' => Seo::label( $node ),
					'url'  => $url,
				);
			}
		}
		return $out;
	}

	/**
	 * Alle Glieder der aktuellen Seite für die eigene Ausgabe: Startseite, Seite der Hubs, Kategorien, Seite.
	 *
	 * @return array<int, array{name: string, url: string}>
	 */
	public static function items(): array {
		$context = self::context();
		if ( null === $context ) {
			return array();
		}
		return self::merge(
			array(
				array(
					'name' => __( 'Home', 'affilinode' ),
					'url'  => (string) home_url( '/' ),
				),
				$context['current'],
			),
			$context
		);
	}

	/**
	 * Glieder in eine vorhandene Kette einfügen (eigene Ausgabe, Yoast, Rank Math). Produktseite: Seite der Hubs und
	 * Kategorien vor das letzte Glied. Hub: Die Kette des SEO-Plugins endet mit der Seite der Hubs (deren Adresse) –
	 * Kategorien und Hub kommen dahinter.
	 *
	 * @param array<int, array{name: string, url: string}>                                           $links   Vorhandene Glieder.
	 * @param array{mode: string, host: ?array, categories: array, current: array{name: string, url: string}} $context context().
	 * @return array<int, array{name: string, url: string}>
	 */
	public static function merge( array $links, array $context ): array {
		$links = array_values( $links );
		$urls  = array();
		foreach ( $links as $link ) {
			$urls[ untrailingslashit( (string) ( $link['url'] ?? '' ) ) ] = true;
		}
		$insert = array();
		if ( null !== $context['host'] && '' !== (string) $context['host']['url'] && ! isset( $urls[ untrailingslashit( (string) $context['host']['url'] ) ] ) ) {
			$insert[] = $context['host'];
		}
		foreach ( $context['categories'] as $crumb ) {
			if ( ! isset( $urls[ untrailingslashit( (string) $crumb['url'] ) ] ) ) {
				$insert[] = $crumb;
			}
		}
		if ( 'versus' === $context['mode'] ) {
			// Vergleich (#132): die Seite selbst und – mit Hubs – die Seite der Vergleiche weg, Kategorien und Vergleich dahinter
			$drop = array( untrailingslashit( (string) $context['current']['url'] ) => true );
			if ( '' !== (string) ( $context['drop'] ?? '' ) ) {
				$drop[ untrailingslashit( (string) $context['drop'] ) ] = true;
			}
			$links = array_values( array_filter( $links, static fn( $link ): bool => ! isset( $drop[ untrailingslashit( (string) ( $link['url'] ?? '' ) ) ] ) ) );
			return array_merge( $links, $insert, array( $context['current'] ) );
		}
		if ( 'hub' === $context['mode'] ) {
			// Die Seite der Hubs ist hier das letzte Glied des SEO-Plugins (bzw. das eigene „Seite“-Glied).
			$last = end( $links );
			if ( is_array( $last ) && untrailingslashit( (string) ( $last['url'] ?? '' ) ) === untrailingslashit( (string) $context['current']['url'] ) ) {
				array_pop( $links );
			}
			return array_merge( $links, $insert, array( $context['current'] ) );
		}
		if ( ! $insert ) {
			return $links;
		}
		$last = array_pop( $links );
		return array_merge( $links, $insert, null !== $last ? array( $last ) : array() );
	}

	/**
	 * Yoast SEO: Glieder als array( url, text ).
	 *
	 * @param array $links Glieder von Yoast.
	 * @return array
	 */
	public static function yoast( $links ): array {
		$links   = (array) $links;
		$context = self::context();
		if ( null === $context ) {
			return $links;
		}
		$plain  = array();
		$origin = array();
		foreach ( $links as $index => $link ) {
			$plain[ $index ]  = array(
				'name' => (string) ( $link['text'] ?? '' ),
				'url'  => (string) ( $link['url'] ?? '' ),
			);
			$origin[ $index ] = $link;
		}
		return self::rebuild( $plain, $origin, $context, static fn( array $crumb ): array => array( 'url' => $crumb['url'], 'text' => $crumb['name'] ) );
	}

	/**
	 * Rank Math: Glieder als array( 0 => Text, 1 => Adresse, 'hide_in_schema' => bool ).
	 *
	 * @param array $crumbs Glieder von Rank Math.
	 * @return array
	 */
	public static function rank_math( $crumbs ): array {
		$crumbs  = (array) $crumbs;
		$context = self::context();
		if ( null === $context ) {
			return $crumbs;
		}
		$plain  = array();
		$origin = array();
		foreach ( $crumbs as $index => $crumb ) {
			$plain[ $index ]  = array(
				'name' => (string) ( $crumb[0] ?? '' ),
				'url'  => (string) ( $crumb[1] ?? '' ),
			);
			$origin[ $index ] = $crumb;
		}
		return self::rebuild(
			$plain,
			$origin,
			$context,
			static fn( array $crumb ): array => array(
				0                => $crumb['name'],
				1                => $crumb['url'],
				'hide_in_schema' => false,
			)
		);
	}

	/**
	 * Kette eines SEO-Plugins neu aufbauen: vorhandene Glieder bleiben in ihrer Form, neue entstehen mit $make.
	 *
	 * @param array<int, array> $plain   Vorhandene Glieder als name/url.
	 * @param array<int, array> $origin  Vorhandene Glieder in der Form des Plugins.
	 * @param array             $context context().
	 * @param callable          $make    Neues Glied in der Form des Plugins.
	 */
	private static function rebuild( array $plain, array $origin, array $context, callable $make ): array {
		$plain  = array_values( $plain );
		$origin = array_values( $origin );
		$out    = array();
		foreach ( self::merge( $plain, $context ) as $crumb ) {
			$found = array_search( $crumb, $plain, true );
			$out[] = false !== $found ? $origin[ $found ] : $make( $crumb );
		}
		return $out;
	}

	/**
	 * Eigene BreadcrumbList nötig? Nur ohne SEO-Plugin, das selbst eine ausgibt (Rank Math nur mit eingeschalteten
	 * Breadcrumbs).
	 */
	public static function own_schema(): bool {
		$plugin = Seo::plugin();
		if ( '' === $plugin ) {
			return true;
		}
		if ( 'rank_math' === $plugin ) {
			return ! self::rank_math_enabled();
		}
		return false;
	}

	/** Breadcrumbs in Rank Math eingeschaltet (Einstellung „general.breadcrumbs“)? Unbekannt = ja. */
	private static function rank_math_enabled(): bool {
		$helper = '\\RankMath\\Helper';
		if ( class_exists( $helper ) && method_exists( $helper, 'get_settings' ) ) {
			return (bool) call_user_func( array( $helper, 'get_settings' ), 'general.breadcrumbs' );
		}
		return true;
	}

	/** Eigene BreadcrumbList anmelden (template_redirect). */
	public static function schema(): void {
		if ( ! self::own_schema() ) {
			return;
		}
		$items = self::items();
		if ( $items ) {
			StructuredData::breadcrumbs( $items );
		}
	}

	/**
	 * Sichtbare Breadcrumbs.
	 *
	 * @param array<int, array{name: string, url: string}> $items Glieder.
	 */
	public static function render( array $items ): string {
		if ( count( $items ) < 2 ) {
			return '';
		}
		$html = '';
		$last = count( $items ) - 1;
		foreach ( array_values( $items ) as $index => $item ) {
			$name  = esc_html( (string) $item['name'] );
			$html .= $index === $last || '' === (string) $item['url']
				? '<li><span' . ( $index === $last ? ' aria-current="page"' : '' ) . '>' . $name . '</span></li>'
				: '<li><a href="' . esc_url( (string) $item['url'] ) . '">' . $name . '</a></li>';
		}
		return '<nav class="acp-breadcrumbs" aria-label="' . esc_attr__( 'Breadcrumb', 'affilinode' ) . '"><ol>' . $html . '</ol></nav>';
	}

	/** Shortcode-Callback [affilinode_breadcrumbs] (ohne Attribute). */
	public static function shortcode(): string {
		$html = self::render( self::items() );
		if ( '' !== $html ) {
			Seo::enqueue();
		}
		return $html;
	}
}
