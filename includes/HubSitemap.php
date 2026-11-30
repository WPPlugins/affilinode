<?php
/**
 * Anbieter der WordPress-Sitemaps für die Kategorie-Hubs (#116): /wp-sitemap-affilinodehubs-1.xml.
 *
 * Wird nur geladen, wenn WordPress die Sitemaps aufbaut (CategoryHubs::core_sitemap()) – dann gibt es
 * WP_Sitemaps_Provider sicher.
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class HubSitemap extends \WP_Sitemaps_Provider {

	public function __construct() {
		$this->name        = CategoryHubs::SITEMAP;
		$this->object_type = CategoryHubs::SITEMAP;
	}

	/**
	 * @param int    $page_num       Seite der Sitemap (ab 1).
	 * @param string $object_subtype Unbenutzt.
	 * @return array<int, array{loc: string}>
	 */
	public function get_url_list( $page_num, $object_subtype = '' ) {
		$max = max( 1, (int) wp_sitemaps_get_max_urls( $this->object_type ) );
		$out = array();
		foreach ( array_slice( CategoryHubs::sitemap_urls(), ( max( 1, (int) $page_num ) - 1 ) * $max, $max ) as $url ) {
			$out[] = array( 'loc' => $url );
		}
		return $out;
	}

	/**
	 * @param string $object_subtype Unbenutzt.
	 */
	public function get_max_num_pages( $object_subtype = '' ) {
		$max = max( 1, (int) wp_sitemaps_get_max_urls( $this->object_type ) );
		return (int) ceil( count( CategoryHubs::sitemap_urls() ) / $max );
	}
}
