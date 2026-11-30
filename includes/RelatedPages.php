<?php
/**
 * Interne Verlinkung zwischen Produktseiten (#116): Abschnitt „Verwandte Produktseiten“ am Ende einer Produktseite.
 *
 * Drei Gruppen, je höchstens LIMIT Verweise und nur auf veröffentlichte Produktseiten dieser Website (keine
 * Affiliate-Links – dafür gibt es Box, Preisvergleich und [affilinode_alternatives]):
 * - Alternativen: günstiger, besser ausgestattet, Nachfolger (GET /v1/products/:id/alternatives mit scope=site),
 * - Zubehör und Ersatzteile (GET /v1/products/:id/spare-parts), umgekehrt „Passt zu“ für die Geräte eines Teils,
 * - weitere Produktseiten derselben Produktart, alphabetisch.
 *
 * Welche Seite zu welchem Produkt gehört, steht an der Seite: die Kennung (ProductPost::META, auch asin:… oder
 * gtin:…) und die von der API aufgelöste zentrale ID (ProductPost::REF_META) – die API antwortet mit zentralen IDs.
 *
 * Abschaltbar über die Einstellung „Verwandte Produktseiten verlinken“ (product_related).
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class RelatedPages {

	/** Verweise je Gruppe. */
	public const LIMIT = 6;

	public static function enabled(): bool {
		return (bool) Settings::get( 'product_related' );
	}

	/**
	 * Abschnitt für eine Produktseite.
	 *
	 * @param array $product Produkt der API.
	 * @param array $scope   I18n::scope().
	 */
	public static function render_for( int $post_id, string $id, array $product, array $scope ): string {
		$repository = Plugin::instance()->repository();
		$locale     = (string) $scope['locale'];
		$country    = (string) $scope['country'];

		$alternatives = array();
		$result       = $repository->alternatives( $id, Alternatives::query( Alternatives::KINDS, 2, 'site' ), $locale, $country );
		foreach ( (array) ( $result['data']['items'] ?? array() ) as $item ) {
			$alternatives[] = (string) ( $item['productId'] ?? '' );
		}

		$parts  = array();
		$fits   = array();
		$result = $repository->spare_parts( $id, $locale, $country );
		foreach ( (array) ( $result['data']['groups'] ?? array() ) as $group ) {
			foreach ( (array) ( $group['productIds'] ?? array() ) as $part ) {
				$parts[] = (string) $part;
			}
		}
		foreach ( (array) ( $result['data']['fitsProductIds'] ?? array() ) as $device ) {
			$fits[] = (string) $device;
		}

		$pages = self::pages_for( array_merge( $alternatives, $parts, $fits ), $post_id );

		$type  = (string) ( $product['productType']['key'] ?? '' );
		$label = '';
		foreach ( Seo::index( Seo::categories( $locale ) ) as $key => $node ) {
			if ( (string) $key === $type ) {
				$label = Seo::label( $node );
				break;
			}
		}
		if ( '' === $label ) {
			$label = (string) ( $product['productType']['label'] ?? '' );
		}
		$same = '' !== $type ? CategoryHubs::pages( array( $type ), self::LIMIT, array( $post_id ) ) : array();

		$groups = array(
			array(
				'title' => __( 'Alternatives', 'affilinode' ),
				'links' => self::pick( $alternatives, $pages ),
			),
			array(
				'title' => __( 'Accessories and spare parts', 'affilinode' ),
				'links' => self::pick( $parts, $pages ),
			),
			array(
				'title' => __( 'Fits', 'affilinode' ),
				'links' => self::pick( $fits, $pages ),
			),
			array(
				/* translators: %s: category in plural, e.g. Smartphones */
				'title' => '' !== $label ? sprintf( __( 'More %s', 'affilinode' ), $label ) : __( 'More product pages', 'affilinode' ),
				'links' => $same,
			),
		);
		$html = self::html( $groups );
		if ( '' !== $html ) {
			Seo::enqueue();
		}
		return $html;
	}

	/**
	 * Verweise in der Reihenfolge der IDs, ohne Doppelte, höchstens LIMIT.
	 *
	 * @param string[]                                    $ids   Zentrale IDs.
	 * @param array<string, array{url: string, title: string}> $pages Produktseiten nach ID.
	 * @return array<int, array{url: string, title: string}>
	 */
	public static function pick( array $ids, array $pages ): array {
		$out  = array();
		$seen = array();
		foreach ( $ids as $id ) {
			if ( ! isset( $pages[ $id ] ) || isset( $seen[ $pages[ $id ]['url'] ] ) ) {
				continue;
			}
			$seen[ $pages[ $id ]['url'] ] = true;
			$out[]                        = $pages[ $id ];
			if ( count( $out ) >= self::LIMIT ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * Veröffentlichte Produktseiten zu Produkt-IDs (zentrale ID oder Kennung an der Seite).
	 *
	 * @param string[] $ids     Produkt-IDs.
	 * @param int      $exclude Die aktuelle Seite.
	 * @return array<string, array{url: string, title: string}> nach ID.
	 */
	public static function pages_for( array $ids, int $exclude ): array {
		$ids = array_values( array_unique( array_filter( array_map( array( ProductPost::class, 'clean_id' ), $ids ) ) ) );
		if ( ! $ids || ! function_exists( 'get_posts' ) ) {
			return array();
		}
		$posts = get_posts(
			array(
				'post_type'        => ProductPost::TYPE,
				'post_status'      => 'publish',
				'numberposts'      => count( $ids ) * 2,
				'post__not_in'     => array( $exclude ),
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Lookup of a few product pages by their product ID.
				'meta_query'       => array(
					'relation' => 'OR',
					array(
						'key'     => ProductPost::REF_META,
						'value'   => $ids,
						'compare' => 'IN',
					),
					array(
						'key'     => ProductPost::META,
						'value'   => $ids,
						'compare' => 'IN',
					),
				),
				'no_found_rows'    => true,
				'suppress_filters' => false,
			)
		);
		$out = array();
		foreach ( (array) $posts as $post ) {
			$page = array(
				'url'   => (string) get_permalink( $post ),
				'title' => (string) get_the_title( $post ),
			);
			foreach ( array( ProductPost::REF_META, ProductPost::META ) as $meta ) {
				$value = (string) get_post_meta( (int) $post->ID, $meta, true );
				if ( '' !== $value && ! isset( $out[ $value ] ) ) {
					$out[ $value ] = $page;
				}
			}
		}
		return $out;
	}

	/**
	 * HTML: Überschrift und je Gruppe mit Verweisen eine Liste. Eine Seite erscheint nur in der ersten Gruppe.
	 *
	 * @param array<int, array{title: string, links: array<int, array{url: string, title: string}>}> $groups Gruppen.
	 */
	public static function html( array $groups ): string {
		$body = '';
		$seen = array();
		foreach ( $groups as $group ) {
			$items = '';
			foreach ( $group['links'] as $link ) {
				if ( isset( $seen[ $link['url'] ] ) ) {
					continue;
				}
				$seen[ $link['url'] ] = true;
				$items               .= '<li><a href="' . esc_url( $link['url'] ) . '">' . esc_html( $link['title'] ) . '</a></li>';
			}
			if ( '' === $items ) {
				continue;
			}
			$body .= '<div class="acp-related__group"><h3 class="acp-related__title">' . esc_html( $group['title'] ) . '</h3><ul class="acp-linklist">' . $items . '</ul></div>';
		}
		if ( '' === $body ) {
			return '';
		}
		return '<section class="acp-related"><h2 class="acp-page-heading">' . esc_html__( 'Related product pages', 'affilinode' ) . '</h2>' . $body . '</section>';
	}
}
