<?php
/**
 * SEO-Bausteine für Produktseiten (#116): gemeinsame Helfer für FAQ (Faq.php), Breadcrumbs (Breadcrumbs.php),
 * Kategorie-Hubs (CategoryHubs.php), verwandte Produktseiten (RelatedPages.php) und Vergleichsseiten (VersusPages.php,
 * #132).
 *
 * - Welches SEO-Plugin ist aktiv? Yoast SEO und Rank Math bekommen unsere Kategorie-Glieder über ihre eigenen Filter
 *   (keine zweite BreadcrumbList); bei anderen SEO-Plugins mit eigener BreadcrumbList (All in One SEO, SEOPress,
 *   The SEO Framework) gibt das Plugin gar keine aus.
 * - Kategorien des Anzeige-Baums samt Querverweisen (#99) aus GET /v1/categories?links=true und reine Baum-Helfer:
 *   Kette von oben bis zu einer Produktart, Unterkategorien, Teilbaum. Querverweise (`link`) haben nie eine eigene
 *   Adresse – sie zeigen immer auf ihre Hauptstelle (`canonicalKey`).
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class Seo {

	/** Wurzel des Anzeige-Baums (DISPLAY_ROOT in @ac/catalog) – nie ein eigenes Glied. */
	public const ROOT = 'product';

	public static function register_hooks(): void {
		Faq::register_hooks();
		Breadcrumbs::register_hooks();
		CategoryHubs::register_hooks();
		// Vergleichsseiten „A vs B“ (#132)
		VersusPages::register_hooks();
	}

	/**
	 * Aktives SEO-Plugin: 'yoast', 'rank_math', 'other' (gibt selbst Breadcrumbs als JSON-LD aus, ohne passenden
	 * Filter) oder '' (keins). Filter `affilinode_seo_plugin` für Sonderfälle.
	 */
	public static function plugin(): string {
		$plugin = '';
		if ( defined( 'WPSEO_VERSION' ) ) {
			$plugin = 'yoast';
		} elseif ( defined( 'RANK_MATH_VERSION' ) || class_exists( 'RankMath', false ) ) {
			$plugin = 'rank_math';
		} elseif ( defined( 'AIOSEO_VERSION' ) || defined( 'SEOPRESS_VERSION' ) || defined( 'THE_SEO_FRAMEWORK_VERSION' ) ) {
			$plugin = 'other';
		}
		return (string) Hooks::filter( 'seo_plugin', $plugin );
	}

	/**
	 * Stile der Bausteine laden (auch mitten im Inhalt – sie landen dann im Footer); auf AMP-Seiten als kompakter
	 * Inline-Stil (Amp::PART_FILES['seo']).
	 */
	public static function enqueue(): void {
		if ( ! function_exists( 'wp_enqueue_style' ) ) {
			return;
		}
		Assets::enqueue_parts( array( 'base', 'seo' ) );
	}

	/**
	 * Kategorien des Anzeige-Baums samt Querverweisen (zwischengespeichert im Repository).
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function categories( string $locale ): array {
		/**
		 * Kategorien für Hubs, Breadcrumbs und Sitemaps ändern – z. B. einzelne ausblenden.
		 *
		 * @param array  $categories Kategorien der API (key, parentKey, label, labelPlural, totalProductCount, link …).
		 * @param string $locale     Sprache.
		 */
		return (array) Hooks::filter( 'hub_categories', Plugin::instance()->repository()->categories( $locale, true ), $locale );
	}

	/** Gültiger Schlüssel einer Produktart ('' = keiner). */
	public static function clean_key( string $key ): string {
		$key = strtolower( trim( $key ) );
		return preg_match( '/^[a-z0-9_]{1,64}$/', $key ) ? $key : '';
	}

	/**
	 * Echte Kategorien (ohne Querverweise) nach Schlüssel.
	 *
	 * @param array<int, array> $categories Kategorien der API.
	 * @return array<string, array>
	 */
	public static function index( array $categories ): array {
		$out = array();
		foreach ( $categories as $node ) {
			if ( ! is_array( $node ) || ! empty( $node['link'] ) ) {
				continue;
			}
			$key = (string) ( $node['key'] ?? '' );
			if ( '' !== $key ) {
				$out[ $key ] = $node;
			}
		}
		return $out;
	}

	/** Bezeichnung einer Kategorie für Navigation und Überschriften: Mehrzahl, sonst Einzahl. */
	public static function label( array $node ): string {
		$plural = trim( (string) ( $node['labelPlural'] ?? '' ) );
		return '' !== $plural ? $plural : trim( (string) ( $node['label'] ?? '' ) );
	}

	/** Schlüssel, unter dem eine Kategorie eine Adresse hat: bei Querverweisen die Hauptstelle. */
	public static function target( array $node ): string {
		return ! empty( $node['link'] ) ? (string) ( $node['canonicalKey'] ?? '' ) : (string) ( $node['key'] ?? '' );
	}

	/**
	 * Kette der Kategorien von oben bis zur Produktart (ohne Wurzel), immer entlang der Hauptstellen. Ist die Art
	 * selbst ausgeblendet (fehlt in der Liste), zählt der nächste sichtbare Vorfahr aus ihrem Taxonomie-Pfad.
	 *
	 * @param array<int, array> $categories Kategorien der API.
	 * @param string[]          $path       Taxonomie-Pfad der Produktart (productType.path), optional.
	 * @return array<int, array> Kategorien von oben nach unten.
	 */
	public static function chain( array $categories, string $type, array $path = array() ): array {
		$index = self::index( $categories );
		if ( ! isset( $index[ $type ] ) ) {
			$type = '';
			foreach ( array_reverse( array_map( 'strval', $path ) ) as $candidate ) {
				if ( isset( $index[ $candidate ] ) ) {
					$type = $candidate;
					break;
				}
			}
		}
		$out  = array();
		$seen = array();
		for ( $key = $type; '' !== $key && self::ROOT !== $key && ! isset( $seen[ $key ] ) && isset( $index[ $key ] ); ) {
			$seen[ $key ] = true;
			array_unshift( $out, $index[ $key ] );
			$key = (string) ( $index[ $key ]['parentKey'] ?? '' );
		}
		return $out;
	}

	/**
	 * Unterkategorien (mit Querverweisen) mit mindestens einem Produkt, nach Bezeichnung sortiert.
	 *
	 * @param array<int, array> $categories Kategorien der API.
	 * @return array<int, array>
	 */
	public static function children( array $categories, string $parent ): array {
		$out = array();
		foreach ( $categories as $node ) {
			if ( ! is_array( $node ) || (string) ( $node['parentKey'] ?? '' ) !== $parent || (int) ( $node['totalProductCount'] ?? 0 ) < 1 ) {
				continue;
			}
			if ( '' === self::target( $node ) ) {
				continue;
			}
			$out[] = $node;
		}
		usort( $out, static fn( array $a, array $b ): int => strnatcasecmp( self::label( $a ), self::label( $b ) ) );
		return $out;
	}

	/**
	 * Schlüssel des Teilbaums einer Kategorie (sie selbst und alle echten Unterkategorien, ohne Querverweise).
	 *
	 * @param array<int, array> $categories Kategorien der API.
	 * @return string[]
	 */
	public static function subtree( array $categories, string $key ): array {
		$index = self::index( $categories );
		if ( ! isset( $index[ $key ] ) ) {
			return array();
		}
		$children = array();
		foreach ( $index as $child => $node ) {
			$children[ (string) ( $node['parentKey'] ?? '' ) ][] = (string) $child;
		}
		$out   = array();
		$queue = array( $key );
		while ( $queue ) {
			$current = array_shift( $queue );
			if ( isset( $out[ $current ] ) ) {
				continue;
			}
			$out[ $current ] = true;
			foreach ( $children[ $current ] ?? array() as $child ) {
				$queue[] = $child;
			}
		}
		return array_keys( $out );
	}
}
