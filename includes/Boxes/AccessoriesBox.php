<?php
/**
 * Zubehör [affilinode_accessories] – Hülle, Ladegerät, Kabel, Halterung zum Produkt (kein Ersatzteil).
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral\Boxes;

use AffiliateCentral\Shortcodes;

defined( 'ABSPATH' ) || exit;

final class AccessoriesBox extends Box {

	/**
	 * Zubehör eines Produkts, nach Art gruppiert (z. B. „Smartphone-Hülle“). Jedes Zubehör erscheint wie in
	 * [affilinode_products] mit Preis und Button; einzeln bleibt es über [affilinode_product] einbindbar. Für
	 * Varianten liefert die API auch das Zubehör des Hauptprodukts. Eine Notiz des Betreibers („passt zu allen
	 * Varianten“) steht als Hinweis unter dem Eintrag.
	 *
	 * @param array $a     Attribute.
	 * @param array $scope I18n::scope().
	 */
	public function render( array $a, array $scope ): string {
		$id     = Shortcodes::ids_from( $a, 'id' )[0] ?? '';
		$result = $this->repository->accessories( $id, $scope['locale'], $scope['country'] );
		if ( null === $result['data'] ) {
			return $this->missing( array( $id ), $result['error'] );
		}
		$limit  = max( 0, min( 50, (int) $a['limit'] ) );
		$groups = array();
		$ids    = array();
		$notes  = array();
		foreach ( (array) ( $result['data']['groups'] ?? array() ) as $group ) {
			$group_ids = array_values( array_filter( array_map( 'strval', (array) ( $group['productIds'] ?? array() ) ) ) );
			$group_ids = $limit > 0 ? array_slice( $group_ids, 0, $limit ) : $group_ids;
			foreach ( (array) ( $group['items'] ?? array() ) as $item ) {
				if ( is_array( $item ) && ! empty( $item['note'] ) ) {
					$notes[ (string) ( $item['productId'] ?? '' ) ] = (string) $item['note'];
				}
			}
			if ( $group_ids ) {
				$groups[] = array(
					'label' => (string) ( $group['label'] ?? '' ),
					'ids'   => $group_ids,
				);
				$ids      = array_merge( $ids, $group_ids );
			}
		}
		if ( ! $groups ) {
			return $this->editor_note(
				/* translators: %s: product ID */
				sprintf( __( 'affilinode: no accessories are assigned to “%s” yet.', 'affilinode' ), $id )
			);
		}

		// Produkt (für die Überschrift) und alles Zubehör in einem Aufruf.
		$presenter = $this->presenter( $a );
		$loaded    = $this->repository->products( array_values( array_unique( array_merge( array( $id ), $ids ) ) ), $scope['locale'], $scope['country'] );
		$sections  = array();
		$offers    = array();
		foreach ( $groups as $group ) {
			$entries = array();
			foreach ( $group['ids'] as $accessory_id ) {
				if ( ! isset( $loaded['products'][ $accessory_id ] ) ) {
					continue;
				}
				$item      = $presenter->item( $loaded['products'][ $accessory_id ] );
				$entries[] = array(
					'item'     => $item,
					'position' => null,
					'badge'    => null,
					'note'     => $notes[ $accessory_id ] ?? null,
				);
				$offers[]  = $item['shown'] ?? $item['best'];
			}
			$entries = Shortcodes::dedupe( $entries );
			if ( $entries ) {
				$sections[] = array(
					'label'   => $group['label'],
					'entries' => $entries,
				);
			}
		}
		if ( ! $sections ) {
			return $this->missing( $ids, $loaded['error'] );
		}

		$product = isset( $loaded['products'][ $id ] ) ? (string) ( $loaded['products'][ $id ]['title'] ?? '' ) : '';
		$grid    = 'list' !== $a['template'];
		$ctx     = $this->ctx( $scope, $grid ? 'grid' : 'horizontal' );
		$ctx     = $this->with_disclaimer( $ctx, $offers );

		return $this->renderer()->render(
			'accessories',
			array(
				'product'    => $product,
				'sections'   => $sections,
				'layout'     => $grid ? 'grid' : 'rows',
				'columns'    => Shortcodes::columns( $a['columns'] ),
				'show_title' => '0' !== $a['title'],
				// title="Eigener Text" ersetzt die Überschrift („1“ und „0“ bleiben Schalter)
				'title'      => in_array( trim( (string) $a['title'] ), array( '', '0', '1' ), true ) ? '' : sanitize_text_field( (string) $a['title'] ),
				'ctx'        => $ctx,
			)
		);
	}
}
