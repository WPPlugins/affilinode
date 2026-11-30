<?php
/**
 * Mehrere Produkte [affilinode_products] als Karten, Zeilen oder Karussell.
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral\Boxes;

use AffiliateCentral\Policy;
use AffiliateCentral\Shortcodes;

defined( 'ABSPATH' ) || exit;

final class ProductsBox extends Box {

	/**
	 * @param array $a     Attribute.
	 * @param array $scope I18n::scope().
	 */
	public function render( array $a, array $scope ): string {
		$template = in_array( $a['template'], array( 'box', 'compact', 'card', 'horizontal' ), true ) ? $a['template'] : 'card';
		[ $entries, $missing, $error ] = $this->items( Shortcodes::ids_from( $a, 'ids' ), $scope, $this->presenter( $a ), false );
		if ( ! $entries ) {
			return $this->missing( $missing, $error );
		}
		// Sortieren und Filtern (#69): die Produkte sind alle geladen, limit kürzt danach
		$arrangement = Shortcodes::arrangement( $a, 'sort', Policy::amazon_restricted() );
		$notes       = $this->ignored_note( $arrangement['ignored'] );
		$entries     = Shortcodes::arrange( Shortcodes::dedupe( $entries ), $arrangement, Shortcodes::list_limit( $a ) );
		if ( ! $entries ) {
			return $notes . $this->missing( $missing, $error ) . $this->editor_note( __( 'affilinode: no product matches the sorting and filter options (only_available, min_discount, brand).', 'affilinode' ) );
		}
		Shortcodes::schema( $entries );
		if ( Shortcodes::flag( (string) ( $a['rating'] ?? '' ) ) ) {
			foreach ( $entries as $i => $entry ) {
				$entries[ $i ]['item']['review'] = $this->review_for( $entry['item'], array(), false );
			}
		}
		$ctx = $this->ctx( $scope, 'card' === $template ? 'grid' : $template );
		$ctx = $this->with_disclaimer( $ctx, array_map( static fn( $e ) => $e['item']['shown'] ?? $e['item']['best'], $entries ) );

		// Eigene Überschrift über den Produkten (title); ohne Text keine
		$heading = trim( sanitize_text_field( (string) ( $a['title'] ?? '' ) ) );

		return $notes . $this->missing( $missing, $error ) . $this->renderer()->render(
			'list',
			array(
				'list'       => '' !== $heading
					? array(
						'id'          => 'products',
						'title'       => $heading,
						'description' => '',
					)
					: null,
				'entries'    => $entries,
				'layout'     => Shortcodes::list_layout( $a, 'card' === $template ? 'grid' : 'rows' ),
				'row'        => $template,
				'columns'    => Shortcodes::columns( $a['columns'] ),
				'show_title' => '' !== $heading,
				'ranking'    => false,
				'autoplay'   => Shortcodes::autoplay( $a['autoplay'] ?? '' ),
				'ctx'        => $ctx,
			)
		);
	}
}
