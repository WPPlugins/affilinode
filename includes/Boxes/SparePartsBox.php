<?php
/**
 * Ersatzteile [affilinode_spare_parts] – auch in der Produktbox (spare_parts="1").
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral\Boxes;

use AffiliateCentral\Shortcodes;

defined( 'ABSPATH' ) || exit;

final class SparePartsBox extends Box {

	/**
	 * Ersatzteile und „Passt zu“ für die Produktbox: gruppierte Teile mit Preis, dazu die Geräte, für die
	 * das Produkt selbst ein Ersatzteil ist. Alles über die gecachten Endpunkte; leere Gruppen fallen weg.
	 *
	 * @param string $id    Kennung des Produkts.
	 * @param array  $scope I18n::scope().
	 * @return array{groups: array<int, array>, fits: array<int, array>}
	 */
	public function for_box( string $id, array $scope ): array {
		$empty = array(
			'groups' => array(),
			'fits'   => array(),
		);
		if ( '' === $id ) {
			return $empty;
		}
		$result = $this->repository->spare_parts( $id, $scope['locale'], $scope['country'] );
		$data   = $result['data'];
		if ( ! is_array( $data ) ) {
			return $empty;
		}
		$ids = array();
		foreach ( (array) ( $data['groups'] ?? array() ) as $group ) {
			$ids = array_merge( $ids, array_map( 'strval', (array) ( $group['productIds'] ?? array() ) ) );
		}
		// fitsProductIds gibt es erst ab dieser API-Fassung – ältere Server liefern es nicht.
		$fits_ids = array_map( 'strval', (array) ( $data['fitsProductIds'] ?? array() ) );
		if ( ! $ids && ! $fits_ids ) {
			return $empty;
		}
		$loaded    = $this->repository->products(
			array_values( array_unique( array_merge( $ids, $fits_ids ) ) ),
			$scope['locale'],
			$scope['country']
		);
		$presenter = $this->presenter();
		$groups    = array();
		foreach ( (array) ( $data['groups'] ?? array() ) as $group ) {
			$entries = array();
			foreach ( (array) ( $group['productIds'] ?? array() ) as $part_id ) {
				if ( isset( $loaded['products'][ (string) $part_id ] ) ) {
					$entries[] = array(
						'item'     => $presenter->item( $loaded['products'][ (string) $part_id ] ),
						'position' => null,
						'badge'    => null,
						'note'     => null,
					);
				}
			}
			if ( $entries ) {
				$groups[] = array(
					'label'   => (string) ( $group['label'] ?? '' ),
					'entries' => $entries,
				);
			}
		}
		$fits = array();
		foreach ( $fits_ids as $device_id ) {
			if ( isset( $loaded['products'][ $device_id ] ) ) {
				$fits[] = (string) ( $loaded['products'][ $device_id ]['title'] ?? '' );
			}
		}
		return array(
			'groups' => $groups,
			'fits'   => array_values( array_filter( $fits ) ),
		);
	}

	/**
	 * Ersatzteile eines Geräts, nach Art gruppiert (z. B. „Luftreiniger-Filter · HEPA-Filter“). Jedes Teil
	 * erscheint wie in [affilinode_products] mit Preis und Button; einzeln bleibt es über [affilinode_product] einbindbar.
	 *
	 * @param array $a     Attribute.
	 * @param array $scope I18n::scope().
	 */
	public function render( array $a, array $scope ): string {
		$id     = Shortcodes::ids_from( $a, 'id' )[0] ?? '';
		$result = $this->repository->spare_parts( $id, $scope['locale'], $scope['country'] );
		if ( null === $result['data'] ) {
			return $this->missing( array( $id ), $result['error'] );
		}
		$limit  = max( 0, min( 50, (int) $a['limit'] ) );
		$groups = array();
		$ids    = array();
		foreach ( (array) ( $result['data']['groups'] ?? array() ) as $group ) {
			$group_ids = array_values( array_filter( array_map( 'strval', (array) ( $group['productIds'] ?? array() ) ) ) );
			$group_ids = $limit > 0 ? array_slice( $group_ids, 0, $limit ) : $group_ids;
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
				sprintf( __( 'affilinode: no spare parts from your catalogue are assigned to “%s” yet.', 'affilinode' ), $id )
			);
		}

		// Gerät (für die Überschrift) und alle Teile in einem Aufruf.
		$presenter = $this->presenter( $a );
		$loaded    = $this->repository->products( array_values( array_unique( array_merge( array( $id ), $ids ) ) ), $scope['locale'], $scope['country'] );
		$sections  = array();
		$offers    = array();
		foreach ( $groups as $group ) {
			$entries = array();
			foreach ( $group['ids'] as $part_id ) {
				if ( ! isset( $loaded['products'][ $part_id ] ) ) {
					continue;
				}
				$item      = $presenter->item( $loaded['products'][ $part_id ] );
				$entries[] = array(
					'item'     => $item,
					'position' => null,
					'badge'    => null,
					'note'     => null,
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

		$device = isset( $loaded['products'][ $id ] ) ? (string) ( $loaded['products'][ $id ]['title'] ?? '' ) : '';
		$grid   = 'list' !== $a['template'];
		$ctx    = $this->ctx( $scope, $grid ? 'grid' : 'horizontal' );
		$ctx    = $this->with_disclaimer( $ctx, $offers );

		return $this->renderer()->render(
			'spare-parts',
			array(
				'device'     => $device,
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
