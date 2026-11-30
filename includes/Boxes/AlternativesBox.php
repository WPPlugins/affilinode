<?php
/**
 * Alternativen [affilinode_alternatives] (#108) – auch unter der Produktbox.
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral\Boxes;

use AffiliateCentral\Alternatives;
use AffiliateCentral\Policy;
use AffiliateCentral\Shortcodes;

defined( 'ABSPATH' ) || exit;

final class AlternativesBox extends Box {

	/**
	 * Alternativen zu einem Produkt (#108): günstigere bei ähnlicher Ausstattung, besser ausgestattete, Nachfolger –
	 * als kleine Karten bzw. Zeilen mit Etikett und Begründung. Ohne Treffer sehen nur Redakteure einen Hinweis.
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
		$html = $this->html( $id, $a, $scope, $result['data'], false );
		if ( '' === $html ) {
			return $this->editor_note(
				/* translators: %s: product ID */
				sprintf( __( 'affilinode: there are no alternatives for “%s” in your catalogue right now (cheaper with similar features, better equipped or successor).', 'affilinode' ), $id )
			);
		}
		return $html;
	}

	/**
	 * Alternativen unter der Produktbox (alternatives="1" bzw. Einstellung „Alternativen unter Produktboxen“). Ohne
	 * Treffer oder bei einem API-Fehler bleibt es still – die Box selbst steht.
	 *
	 * @param array $a     Attribute der Produktbox.
	 * @param array $scope I18n::scope().
	 */
	public function below( string $id, array $a, array $scope ): string {
		$defaults = Shortcodes::defaults( 'affilinode_alternatives' );
		$alt      = array_intersect_key( $a, array_flip( array( 'title_style', 'tracking', 'asin', 'ean' ) ) ) + $defaults;
		$result   = $this->data( $id, $alt, $scope );
		if ( ! is_array( $result['data'] ) ) {
			return '';
		}
		// Box-Art der Karten (Awin clickref4, eBay), nicht die der Produktbox. Eigenständig: Die Karten der Alternativen
		// bleiben eingebaut, auch unter einer eigenen Vorlage (#79); der Preisstand für Hybrid bleibt der der Box.
		return $this->shortcodes->in_kind(
			'alternatives',
			fn(): string => $this->html( $id, $alt, $scope, $result['data'], true ),
			true
		);
	}

	/**
	 * @param array $a     Attribute (kinds, limit, scope).
	 * @param array $scope I18n::scope().
	 * @return array{data: ?array, missing: bool, error: bool}
	 */
	private function data( string $id, array $a, array $scope ): array {
		$query = Alternatives::query(
			Alternatives::kinds( (string) ( $a['kinds'] ?? '' ) ),
			Alternatives::limit( (string) ( $a['limit'] ?? '' ) ),
			'site' === (string) ( $a['scope'] ?? '' ) ? 'site' : ''
		);
		return $this->repository->alternatives( $id, $query, $scope['locale'], $scope['country'] );
	}

	/**
	 * Karten der Alternativen: Produkte (samt dem Ausgangsprodukt für die Überschrift) in einem gecachten Aufruf,
	 * Etikett je Karte (Alternatives::label(), Amazon-Regel), Begründungen und Abstriche statt der Kernaussagen.
	 * '' ohne zeigbare Treffer.
	 *
	 * @param array $a     Attribute.
	 * @param array $scope I18n::scope().
	 * @param array $data  productAlternativesResponse.
	 * @param bool  $below Unter der Produktbox (Überschrift eine Ebene tiefer, immer „Alternativen“).
	 */
	private function html( string $id, array $a, array $scope, array $data, bool $below ): string {
		$hits = array_values( array_filter( (array) ( $data['items'] ?? array() ), static fn( $i ) => is_array( $i ) && '' !== (string) ( $i['productId'] ?? '' ) ) );
		if ( ! $hits ) {
			return '';
		}
		$base      = (string) ( $data['productId'] ?? '' );
		$presenter = $this->presenter( $a );
		$loaded    = $this->repository->products( array_values( array_unique( array_filter( array_merge( array( $base ), array_map( static fn( $i ) => (string) $i['productId'], $hits ) ) ) ) ), $scope['locale'], $scope['country'] );
		$restricted = Policy::amazon_restricted();
		$entries    = array();
		foreach ( $hits as $hit ) {
			$raw = $loaded['products'][ (string) $hit['productId'] ] ?? null;
			if ( ! is_array( $raw ) ) {
				continue;
			}
			$item = $presenter->item( $raw );
			// Ein Ersatz darf nicht das Ausgangsprodukt selbst sein
			if ( '' !== $base && (string) ( $item['product']['id'] ?? '' ) === $base ) {
				continue;
			}
			$entries[] = array(
				'item'          => $item,
				'position'      => null,
				'badge'         => Alternatives::label( $hit, $restricted ),
				'note'          => null,
				'kind'          => (string) ( $hit['kind'] ?? '' ),
				'reasons'       => array_map( 'strval', (array) ( $hit['reasons'] ?? array() ) ),
				'trade_offs'    => array_map( 'strval', (array) ( $hit['tradeOffs'] ?? array() ) ),
				'reasons_title' => '',
				'highlights'    => false,
			);
		}
		$entries = Shortcodes::dedupe( $entries );
		if ( ! $entries ) {
			return '';
		}
		$product = isset( $loaded['products'][ $base ] ) ? (string) ( $presenter->item( $loaded['products'][ $base ] )['product']['title'] ?? '' ) : '';
		$custom  = trim( sanitize_text_field( (string) ( $a['title'] ?? '' ) ) );
		$grid    = 'list' !== (string) ( $a['view'] ?? 'grid' );
		$ctx     = $this->ctx( $scope, 'alternatives', array( 'list' => 'alternatives' ) );
		$ctx     = $this->with_disclaimer( $ctx, array_map( static fn( $e ) => $e['item']['shown'] ?? $e['item']['best'], $entries ) );

		return $this->renderer()->render(
			'alternatives',
			array(
				'entries'    => $entries,
				'layout'     => $grid ? 'grid' : 'rows',
				'columns'    => Shortcodes::columns( $a['columns'] ?? 3 ),
				'title'      => $below ? __( 'Alternatives', 'affilinode' ) : Alternatives::heading( $custom, $product ),
				'show_title' => $below || '0' !== $custom,
				'heading'    => $below ? 3 : 2,
				'ctx'        => $ctx,
			)
		);
	}
}
