<?php
/**
 * Passend zum Inhalt [affilinode_context].
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral\Boxes;

use AffiliateCentral\Shortcodes;
use AffiliateCentral\StructuredData;

defined( 'ABSPATH' ) || exit;

final class ContextBox extends Box {

	/**
	 * Passend zum Inhalt ([affilinode_context limit=3]): serverseitig über GET /v1/content/context mit der Adresse
	 * des Beitrags – setzt voraus, dass der Beitrag übermittelt wurde (Einstellung „Beiträge … übermitteln“). Die
	 * Begründung („Passt: Zigbee, unter 50 €“, mit Contextual Ads+) steht als Notiz am Produkt. Als Anzeige
	 * gekennzeichnet wie die Kontext-Box des Skripts.
	 *
	 * @param array $a     Attribute.
	 * @param array $scope I18n::scope().
	 */
	public function render( array $a, array $scope ): string {
		$url = $this->post_id() > 0 && function_exists( 'get_permalink' ) ? (string) get_permalink( $this->post_id() ) : '';
		if ( '' === $url ) {
			return $this->editor_note( __( 'affilinode: [affilinode_context] only works inside a post.', 'affilinode' ) );
		}
		$limit  = max( 1, min( 12, (int) $a['limit'] ) );
		$result = $this->repository->content_context( $url, $limit, $scope['locale'], $scope['country'] );
		if ( $result['error'] ) {
			return $this->missing( array(), true );
		}
		$presenter = $this->presenter( $a );
		$reasons   = (array) ( $result['data']['reasons'] ?? array() );
		$entries   = array();
		foreach ( (array) ( $result['data']['products'] ?? array() ) as $product ) {
			if ( ! is_array( $product ) ) {
				continue;
			}
			StructuredData::add( $product );
			$reason    = $reasons[ (string) ( $product['id'] ?? '' ) ] ?? null;
			$entries[] = array(
				'item'     => $presenter->item( $product ),
				'position' => count( $entries ) + 1,
				'badge'    => null,
				'note'     => is_string( $reason ) && '' !== $reason ? sanitize_text_field( $reason ) : null,
			);
		}
		if ( ! $entries ) {
			return $this->editor_note(
				empty( $result['data']['found'] )
					? __( 'affilinode: this post is not known to affilinode yet – switch on “Send posts to affilinode” or wait for the next transfer.', 'affilinode' )
					: __( 'affilinode: no matching products for this post right now.', 'affilinode' )
			);
		}
		$ctx   = $this->ctx( $scope, 'context' );
		$ctx   = $this->with_disclaimer( $ctx, array_map( static fn( $e ) => $e['item']['shown'] ?? $e['item']['best'], $entries ) );
		$title = trim( sanitize_text_field( (string) $a['title'] ) );

		return $this->renderer()->render(
			'list',
			array(
				'list'       => array(
					'id'    => 'context',
					'title' => '' !== $title ? $title : __( 'Related to this article', 'affilinode' ),
				),
				'entries'    => $entries,
				'layout'     => Shortcodes::list_layout( $a, 'list' === $a['template'] ? 'rows' : 'grid' ),
				'autoplay'   => Shortcodes::autoplay( $a['autoplay'] ?? '' ),
				'row'        => 'horizontal',
				'columns'    => Shortcodes::columns( $a['columns'] ),
				'show_title' => '0' !== $title,
				'ranking'    => false,
				'ctx'        => $ctx,
			)
		);
	}
}
