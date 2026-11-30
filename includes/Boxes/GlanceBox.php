<?php
/**
 * „Auf einen Blick“ [affilinode_glance] (#110) – auch unter der Produktbox.
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral\Boxes;

use AffiliateCentral\Glance;
use AffiliateCentral\Shortcodes;

defined( 'ABSPATH' ) || exit;

final class GlanceBox extends Box {

	/**
	 * „Auf einen Blick“ (#110): die wichtigsten Kernwerte eines Produkts als Kacheln, je Wert eingeordnet gegenüber der
	 * Produktart („besser als 80 % der Smartphones“). Immer das angefragte Produkt, nie ein Ersatz – dessen Werte wären
	 * andere. Ohne Kernwerte sehen nur Redakteure einen Hinweis.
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
				sprintf( __( 'affilinode: there are no key values for “%s” yet (technical data of the product type).', 'affilinode' ), $id )
			);
		}
		return $html;
	}

	/**
	 * „Auf einen Blick“ unter der Produktbox (glance="1" bzw. Einstellung). Ohne Kernwerte oder bei einem API-Fehler
	 * bleibt es still – die Box selbst steht. Ohne eigenen Button (den hat die Box).
	 *
	 * @param array $a     Attribute der Produktbox.
	 * @param array $scope I18n::scope().
	 */
	public function below( string $id, array $a, array $scope ): string {
		$glance = array_intersect_key( $a, array_flip( array( 'asin', 'ean' ) ) ) + Shortcodes::defaults( 'affilinode_glance' );
		$result = $this->data( $id, $glance, $scope );
		return is_array( $result['data'] ) ? $this->html( $id, $glance, $scope, $result['data'], true ) : '';
	}

	/**
	 * @param array $a     Attribute (count, fields).
	 * @param array $scope I18n::scope().
	 * @return array{data: ?array, missing: bool, error: bool}
	 */
	private function data( string $id, array $a, array $scope ): array {
		$query = Glance::query( Glance::count( (string) ( $a['count'] ?? '' ) ), Glance::fields( (string) ( $a['fields'] ?? '' ) ) );
		return $this->repository->glance( $id, $query, $scope['locale'], $scope['country'] );
	}

	/**
	 * Kacheln samt Überschrift und optionalem Button zum besten Angebot (das Produkt kommt dann aus dem Produkt-Cache).
	 * '' ohne zeigbare Kernwerte.
	 *
	 * @param array $a     Attribute.
	 * @param array $scope I18n::scope().
	 * @param array $data  productGlanceResponse.
	 * @param bool  $below In der Produktbox (Überschrift eine Ebene tiefer, ohne Button).
	 */
	private function html( string $id, array $a, array $scope, array $data, bool $below ): string {
		$tiles = Glance::tiles( $data );
		if ( ! $tiles ) {
			return '';
		}
		$custom = trim( sanitize_text_field( (string) ( $a['title'] ?? '' ) ) );
		// Box-Art des Buttons (Awin clickref4, eBay), auch in der Produktbox
		return $this->shortcodes->in_kind(
			'glance',
			function () use ( $id, $a, $scope, $data, $below, $tiles, $custom ): string {
				$item  = null;
				$offer = null;
				$ctx   = $this->ctx( $scope, 'glance' );
				if ( ! $below && Shortcodes::flag( (string) ( $a['button'] ?? '' ) ) ) {
					$product = (string) ( $data['productId'] ?? '' );
					[ $items ] = $this->items( array( '' !== $product ? $product : $id ), $scope, $this->presenter( $a ), false );
					if ( $items ) {
						$item  = $items[0]['item'];
						$offer = is_array( $item['best'] ?? null ) ? $item['best'] : null;
						$ctx   = $this->with_disclaimer( $ctx, array( $offer ) );
					}
				}
				return $this->renderer()->render(
					'glance',
					array(
						'glance'  => array(
							'tiles'      => $tiles,
							'title'      => $below ? __( 'At a glance', 'affilinode' ) : Glance::heading( $custom ),
							'show_title' => $below || '0' !== $custom,
						),
						'heading' => $below || '3' === trim( (string) ( $a['heading'] ?? '' ) ) ? 3 : 2,
						'item'    => $offer ? $item : null,
						'offer'   => $offer,
						'ctx'     => $ctx,
					)
				);
			}
		);
	}
}
