<?php
/**
 * Dynamische Amazon-Liste [affilinode_amazon_list] (AAWP [amazon bestseller|new]).
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral\Boxes;

use AffiliateCentral\Policy;
use AffiliateCentral\Shortcodes;

defined( 'ABSPATH' ) || exit;

final class AmazonListBox extends Box {

	/**
	 * Dynamische Amazon-Liste ([affilinode_amazon_list], AAWP [amazon bestseller|new]): GET /v1/lists/amazon legt die
	 * Liste beim ersten Abruf an; bis die Produkte da sind, ist sie leer (Hinweis nur für Redakteure, kurzer Cache).
	 *
	 * @param array $a     Attribute.
	 * @param array $scope I18n::scope().
	 */
	public function render( array $a, array $scope ): string {
		$keyword = Shortcodes::amazon_keyword( (string) $a['keyword'] );
		if ( '' === $keyword ) {
			return $this->editor_note( __( 'affilinode: the Amazon list is missing a search term (keyword="…").', 'affilinode' ) );
		}
		$sort    = in_array( (string) $a['sort'], Shortcodes::AMAZON_LIST['sorts'], true ) ? (string) $a['sort'] : 'bestseller';
		$limit   = (int) $a['limit'] > 0 ? min( Shortcodes::AMAZON_LIST['max'], (int) $a['limit'] ) : Shortcodes::AMAZON_LIST['max'];
		$node    = preg_match( '/^\d{1,20}$/', trim( (string) $a['node'] ) ) ? trim( (string) $a['node'] ) : '';
		$replace = Shortcodes::replace_mode( $a );
		// Sortieren und Filtern (#69): Attribut order (sort ist hier die Listenart), dafür alle 10 Plätze laden
		$arrangement = Shortcodes::arrangement( $a, 'order', Policy::amazon_restricted() );
		$result      = $this->repository->amazon_list( $keyword, $sort, Shortcodes::fetch_limit( $limit, Shortcodes::AMAZON_LIST['max'], $arrangement ), $node, $scope['locale'], $scope['country'], 'off' !== $replace );
		if ( null === $result['data'] ) {
			if ( '' !== $result['message'] ) {
				/* translators: %s: message of the affilinode API */
				return $this->editor_note( sprintf( __( 'affilinode: the Amazon list could not be created: %s', 'affilinode' ), $result['message'] ) );
			}
			return $this->missing( array( 'amazon:' . $keyword ), $result['error'] );
		}
		$html = $this->box( ListBox::class )->html( (array) $result['data'], $a, $scope, $replace, $keyword, $arrangement, $limit );
		if ( null !== $html ) {
			return $html;
		}
		return 'building' === ( $result['data']['list']['source']['status'] ?? '' )
			/* translators: %s: search term */
			? $this->editor_note( sprintf( __( 'affilinode: the Amazon list “%s” is being built – the products appear within a few minutes.', 'affilinode' ), $keyword ) )
			/* translators: %s: search term */
			: $this->editor_note( sprintf( __( 'affilinode: Amazon currently returns no products for “%s”.', 'affilinode' ), $keyword ) );
	}
}
