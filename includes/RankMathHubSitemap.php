<?php
/**
 * Sitemap-Anbieter für Rank Math (#116): die Kategorie-Hubs als eigene Sitemap „affilinodehubs-sitemap.xml“ im
 * Sitemap-Index von Rank Math.
 *
 * Rank Math nimmt eigene Sitemaps über den Filter `rank_math/sitemap/providers` an; jeder Anbieter implementiert
 * `RankMath\Sitemap\Providers\Provider` (handles_type, get_index_links, get_sitemap_links). Diese Datei darf deshalb
 * nur geladen werden, wenn es das Interface gibt – CategoryHubs::rank_math_providers() prüft das mit
 * interface_exists(), bevor die Klasse angefasst wird.
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class RankMathHubSitemap implements \RankMath\Sitemap\Providers\Provider {

	/**
	 * Zuständig für den Sitemap-Typ „affilinodehubs“?
	 *
	 * @param string $type Sitemap-Typ.
	 */
	public function handles_type( $type ) {
		return CategoryHubs::SITEMAP === (string) $type;
	}

	/**
	 * Einträge im Sitemap-Index (je volle Seite eine Sitemap; ohne Hubs keine).
	 *
	 * @param int $max_entries Einträge je Sitemap.
	 * @return array<int, array{loc: string, lastmod: string}>
	 */
	public function get_index_links( $max_entries ) {
		$count = count( CategoryHubs::sitemap_urls() );
		if ( $count < 1 ) {
			return array();
		}
		$max   = max( 1, (int) $max_entries );
		$pages = (int) ceil( $count / $max );
		$links = array();
		for ( $page = 1; $page <= $pages; $page++ ) {
			$links[] = array(
				'loc'     => self::url( CategoryHubs::SITEMAP . '-sitemap' . ( $page > 1 ? $page : '' ) . '.xml' ),
				'lastmod' => '',
			);
		}
		return $links;
	}

	/**
	 * Adressen einer Seite der Sitemap.
	 *
	 * @param string $type         Sitemap-Typ.
	 * @param int    $max_entries  Einträge je Sitemap.
	 * @param int    $current_page Seite (ab 1).
	 * @return array<int, array{loc: string, mod: string}>
	 */
	public function get_sitemap_links( $type, $max_entries, $current_page ) {
		$max   = max( 1, (int) $max_entries );
		$links = array();
		foreach ( array_slice( CategoryHubs::sitemap_urls(), ( max( 1, (int) $current_page ) - 1 ) * $max, $max ) as $url ) {
			$links[] = array(
				'loc' => $url,
				'mod' => '',
			);
		}
		return $links;
	}

	/** Adresse einer Sitemap-Datei – wie Rank Math sie baut (Router), sonst unter der Startseite. */
	private static function url( string $file ): string {
		$router = '\\RankMath\\Sitemap\\Router';
		if ( class_exists( $router ) && method_exists( $router, 'get_base_url' ) ) {
			return (string) call_user_func( array( $router, 'get_base_url' ), $file );
		}
		return (string) home_url( '/' . $file );
	}
}
