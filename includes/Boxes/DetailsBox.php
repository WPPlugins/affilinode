<?php
/**
 * Produktdetails [affilinode_details]: Beschreibung, Vor- und Nachteile, Datenblatt.
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral\Boxes;

use AffiliateCentral\Presenter;
use AffiliateCentral\Shortcodes;

defined( 'ABSPATH' ) || exit;

final class DetailsBox extends Box {

	/**
	 * Produktdetails: Beschreibung, Vor- und Nachteile und Datenblatt eines Produkts als Fließtext und Tabelle –
	 * für Produktseiten und für Beiträge, die mehr über ein Produkt sagen wollen als die Box.
	 *
	 * Immer die Daten des angefragten Produkts, auch wenn es gerade nicht erhältlich ist: Eine Beschreibung gehört
	 * zum Produkt, ein Ersatz hätte eine andere. Leere Abschnitte fallen weg; bleibt keiner übrig, sehen nur
	 * Redakteure einen Hinweis.
	 *
	 * @param array $a     Attribute.
	 * @param array $scope I18n::scope().
	 */
	public function render( array $a, array $scope ): string {
		$presenter = new Presenter( 'off', $this->max_age() );
		[ $items, $missing, $error ] = $this->items( array_slice( Shortcodes::ids_from( $a, 'id' ), 0, 1 ), $scope, $presenter );
		if ( ! $items ) {
			return $this->missing( $missing, $error );
		}
		$item = $items[0]['item'];
		$html = $this->renderer()->render(
			'product-details',
			array(
				'item' => $item,
				'ctx'  => $this->ctx(
					$scope,
					'details',
					array(
						'show'    => Shortcodes::details_show( (string) $a['show'] ),
						'heading' => '3' === trim( (string) $a['heading'] ) ? 3 : 2,
					)
				),
			)
		);
		if ( '' === $html ) {
			return $this->editor_note(
				/* translators: %s: product title */
				sprintf( __( 'affilinode: there is nothing for “%s” in the chosen sections yet (description, pros and cons, technical data).', 'affilinode' ), (string) $item['product']['title'] )
			);
		}
		return $html;
	}
}
