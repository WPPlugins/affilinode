<?php
/**
 * Deal-Box [affilinode_deals].
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral\Boxes;

use AffiliateCentral\Policy;
use AffiliateCentral\Shortcodes;

defined( 'ABSPATH' ) || exit;

final class DealsBox extends Box {

	/**
	 * Deal-Box: Produkte mit nachweislich gesunkenem Bestpreis (API /v1/deals), nach Produktart gefiltert –
	 * dargestellt wie eine Liste, das Badge nennt die Ersparnis („−23 %“).
	 *
	 * @param array $a     Attribute.
	 * @param array $scope I18n::scope().
	 */
	public function render( array $a, array $scope ): string {
		$types = array_values( array_filter( array_map( static fn( $t ) => preg_replace( '/[^a-z0-9_]/', '', strtolower( trim( $t ) ) ), explode( ',', (string) $a['type'] ) ) ) );
		$min   = max( 3, min( 80, (int) $a['min'] ) );
		$limit = max( 1, min( 24, (int) $a['limit'] ) );
		// Sortieren und nach Marke filtern (#69): dann alle 24 Deals laden und danach kürzen
		$arrangement = Shortcodes::arrangement( $a, 'sort', Policy::amazon_restricted() );
		$result      = $this->repository->deals( $types, $min, Shortcodes::fetch_limit( $limit, 24, $arrangement ), $scope['locale'], $scope['country'], '', Shortcodes::deal_filter( $a ), Shortcodes::deal_best( $a ), Shortcodes::deal_min_offers( $a ) );
		if ( $result['error'] ) {
			return $this->missing( array(), true );
		}
		$presenter = $this->presenter( $a );
		$entries   = array();
		foreach ( (array) ( $result['data']['items'] ?? array() ) as $entry ) {
			if ( ! is_array( $entry['product'] ?? null ) ) {
				continue;
			}
			$entries[] = array(
				'item'     => $presenter->item( $entry['product'] ),
				'position' => (int) ( $entry['position'] ?? count( $entries ) + 1 ),
				'badge'    => $entry['badge'] ?? null,
				'note'     => Shortcodes::deal_note( is_array( $entry['deal'] ?? null ) ? $entry['deal'] : array() ),
				'raw'      => $entry['product'],
			);
		}
		$entries = Shortcodes::arrange( $entries, $arrangement, $limit );
		if ( ! $entries ) {
			return $this->editor_note( __( 'affilinode: no deals in this category right now.', 'affilinode' ) );
		}
		Shortcodes::schema( $entries );
		$layout = Shortcodes::list_layout( $a, 'grid' === $a['template'] ? 'grid' : 'rows' );
		$ctx    = $this->ctx( $scope, 'deals' );
		$ctx    = $this->with_disclaimer( $ctx, array_map( static fn( $e ) => $e['item']['shown'] ?? $e['item']['best'], $entries ) );
		$title  = trim( sanitize_text_field( (string) $a['title'] ) );

		return $this->renderer()->render(
			'list',
			array(
				'list'       => array(
					'id'    => 'deals',
					'title' => '' !== $title ? $title : __( 'Current deals', 'affilinode' ),
				),
				'entries'    => $entries,
				'layout'     => $layout,
				'row'        => 'horizontal',
				'columns'    => Shortcodes::columns( $a['columns'] ),
				'show_title' => '0' !== $title,
				'ranking'    => false,
				'autoplay'   => Shortcodes::autoplay( $a['autoplay'] ?? '' ),
				'ctx'        => $ctx,
			)
		);
	}
}
