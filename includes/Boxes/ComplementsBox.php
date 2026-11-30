<?php
/**
 * „Dazu passt auch“ [affilinode_complements] (Issue #231).
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral\Boxes;

use AffiliateCentral\Complements;
use AffiliateCentral\Shortcodes;

defined( 'ABSPATH' ) || exit;

final class ComplementsBox extends Box {

	/**
	 * Andere Geräte, die man zu einem Produkt oft zusätzlich kauft – nur bestätigte Paare „Passt dazu“ aus dem eigenen
	 * Katalog, als Karten bzw. Zeilen. Ohne Treffer sehen nur Redakteure einen Hinweis.
	 *
	 * @param array $a     Attribute.
	 * @param array $scope I18n::scope().
	 */
	public function render( array $a, array $scope ): string {
		$id     = Shortcodes::ids_from( $a, 'id' )[0] ?? '';
		$result = $this->data( $id, $a, $scope );
		if ( null === $result['data'] ) {
			return $this->missing( array( $id ), $result['error'] );
		}
		$html = $this->html( $a, $scope, $result['data'] );
		if ( '' === $html ) {
			return $this->editor_note(
				/* translators: %s: product ID */
				sprintf( __( 'affilinode: there are no confirmed “goes well with” devices for “%s” in your catalogue right now.', 'affilinode' ), $id )
			);
		}
		return $html;
	}

	/**
	 * @param array $a     Attribute (limit, scope).
	 * @param array $scope I18n::scope().
	 * @return array{data: ?array, missing: bool, error: bool}
	 */
	private function data( string $id, array $a, array $scope ): array {
		$query = Complements::query(
			Complements::limit( (string) ( $a['limit'] ?? '' ) ),
			'site' === (string) ( $a['scope'] ?? '' ) ? 'site' : ''
		);
		return $this->repository->complements( $id, $query, $scope['locale'], $scope['country'] );
	}

	/**
	 * Karten der Geräte: Produkte in einem gecachten Aufruf, ohne Etikett und Begründung (die interne Begründung liefert die
	 * API nicht). '' ohne zeigbare Treffer.
	 *
	 * @param array $a     Attribute.
	 * @param array $scope I18n::scope().
	 * @param array $data  productComplementsResponse.
	 */
	private function html( array $a, array $scope, array $data ): string {
		$hits = array_values( array_filter( (array) ( $data['items'] ?? array() ), static fn( $i ) => is_array( $i ) && '' !== (string) ( $i['productId'] ?? '' ) ) );
		if ( ! $hits ) {
			return '';
		}
		$base      = (string) ( $data['productId'] ?? '' );
		$presenter = $this->presenter( $a );
		$loaded    = $this->repository->products( array_values( array_unique( array_map( static fn( $i ) => (string) $i['productId'], $hits ) ) ), $scope['locale'], $scope['country'] );
		$entries   = array();
		foreach ( $hits as $hit ) {
			$raw = $loaded['products'][ (string) $hit['productId'] ] ?? null;
			if ( ! is_array( $raw ) ) {
				continue;
			}
			$item = $presenter->item( $raw );
			// Ein Gerät darf nicht das Ausgangsprodukt selbst sein
			if ( '' !== $base && (string) ( $item['product']['id'] ?? '' ) === $base ) {
				continue;
			}
			$entries[] = array(
				'item'          => $item,
				'position'      => null,
				'badge'         => null,
				'note'          => null,
				'kind'          => 'complement',
				'reasons'       => array(),
				'trade_offs'    => array(),
				'reasons_title' => '',
				'highlights'    => false,
			);
		}
		$entries = Shortcodes::dedupe( $entries );
		if ( ! $entries ) {
			return '';
		}
		$custom = trim( sanitize_text_field( (string) ( $a['title'] ?? '' ) ) );
		$grid   = 'list' !== (string) ( $a['view'] ?? 'grid' );
		$ctx    = $this->ctx( $scope, 'complements', array( 'list' => 'complements' ) );
		$ctx    = $this->with_disclaimer( $ctx, array_map( static fn( $e ) => $e['item']['shown'] ?? $e['item']['best'], $entries ) );

		return $this->renderer()->render(
			'complements',
			array(
				'entries'    => $entries,
				'layout'     => $grid ? 'grid' : 'rows',
				'columns'    => Shortcodes::columns( $a['columns'] ?? 3 ),
				'title'      => Complements::heading( $custom ),
				'show_title' => '0' !== $custom,
				'ctx'        => $ctx,
			)
		);
	}
}
