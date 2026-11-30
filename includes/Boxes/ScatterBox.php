<?php
/**
 * Preis-Leistungs-Diagramm [affilinode_scatter] (#111).
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral\Boxes;

use AffiliateCentral\Policy;
use AffiliateCentral\ScatterChart;
use AffiliateCentral\View;

defined( 'ABSPATH' ) || exit;

final class ScatterBox extends Box {

	/**
	 * Preis-Leistungs-Diagramm ([affilinode_scatter], #111): Streudiagramm einer Produktart – x = aktueller Bestpreis,
	 * y = ein Zahlenfeld des Datenblatts, ein Punkt je Produkt, auf Wunsch ein Produkt hervorgehoben. Inline-SVG ohne
	 * Bibliothek (templates/scatter.php), Tooltip bei Zeiger und Fokus (scatter.js), Tabelle zum Aufklappen.
	 *
	 * Die Punkte liefert GET /v1/categories/:type/scatter (kurz im Transient), die Produkte für die Links items() – mit
	 * Cache, Tracking und Box-Art „scatter“. Jeder Punkt verlinkt auf das Angebot der Shop-Art, aus der sein Preis
	 * stammt (ScatterChart::offer_for()).
	 *
	 * Amazon-Richtlinie: Das Diagramm vergleicht aktuelle Preise. Fällt die Website unter Policy::amazon_restricted()
	 * und stammt ein Preis darin von Amazon, bleibt es für Besucher aus; Redakteure sehen den Grund.
	 *
	 * @param array $a     Attribute.
	 * @param array $scope I18n::scope().
	 */
	public function render( array $a, array $scope ): string {
		$type  = ScatterChart::type( (string) $a['type'] );
		$field = ScatterChart::field( (string) $a['field'] );
		if ( '' === $type || '' === $field ) {
			return $this->editor_note( __( 'affilinode: the price-performance chart needs a product type and a numeric field, e.g. type="smartphone" field="battery_capacity".', 'affilinode' ) );
		}
		$query  = ScatterChart::query(
			array(
				'field'     => $field,
				'limit'     => (string) $a['limit'],
				'site'      => 'site' === $a['scope'],
				'highlight' => (string) $a['highlight'],
			)
		);
		$result = $this->repository->category_scatter( $type, $query, $scope['locale'], $scope['country'] );
		$data   = is_array( $result['data'] ) ? $result['data'] : null;
		if ( null === $data ) {
			if ( '' !== $result['message'] ) {
				/* translators: %s: message of the affilinode API */
				return $this->editor_note( sprintf( __( 'affilinode: the chart could not be created: %s', 'affilinode' ), $result['message'] ) );
			}
			return $this->missing( array( 'scatter:' . $type ), $result['error'] );
		}
		if ( Policy::amazon_restricted() && ScatterChart::amazon_prices( $data ) ) {
			return $this->editor_note( __( 'affilinode: the price-performance chart is not shown – it contains current Amazon prices, and the Amazon Associates Program does not allow price comparisons of this kind on websites with Amazon links. It appears as soon as no product in it has its best price at Amazon (e.g. with scope="site"). If Amazon has granted a written exception, you can change this in the settings.', 'affilinode' ) );
		}
		$chart = ScatterChart::model( $data, array( 'locale' => $scope['locale'] ) );
		if ( null === $chart ) {
			return $this->editor_note( __( 'affilinode: no product of this type has a current price and a value for this field yet.', 'affilinode' ) );
		}

		// Produkte für die Links zum Angebot (Cache, Tracking); Ersatzprodukte verlinken nicht – sie sind nicht der Punkt
		$ctx  = $this->ctx( $scope, 'scatter', array( 'list' => 'scatter' ) );
		$shop = array_column( $chart['points'], 'shop', 'id' );
		[ $entries ] = $this->items( array_column( $chart['points'], 'id' ), $scope, $this->presenter( $a ), false );
		$links  = array();
		$offers = array();
		foreach ( $entries as $entry ) {
			$pid = (string) ( $entry['raw']['id'] ?? '' );
			if ( ! isset( $shop[ $pid ] ) || ! empty( $entry['item']['replaced'] ) ) {
				continue;
			}
			$offer = ScatterChart::offer_for( $entry['item'], (string) $shop[ $pid ] );
			if ( null === $offer ) {
				continue;
			}
			$offers[]      = $offer;
			$links[ $pid ] = array(
				'attrs' => View::link_attr_list( $offer, $ctx, $entry['item'] ),
				// Shopname nur, wenn der Preis im Diagramm aus diesem Shop stammt
				'shop'  => (string) $shop[ $pid ] === (string) ( $offer['shop']['type'] ?? '' ) ? View::shop_name( $offer ) : '',
			);
		}
		$ctx  = $this->with_disclaimer( $ctx, $offers );
		$note = ScatterChart::highlight_note( $data );

		return ( '' !== $note ? $this->editor_note( $note ) : '' ) . $this->renderer()->render(
			'scatter',
			array(
				'uid'     => View::uid( 'acp-sc' ),
				'title'   => ScatterChart::title( sanitize_text_field( (string) $a['title'] ), $data ),
				'scatter' => $chart + array(
					'links'  => $links,
					'height' => ScatterChart::height( (string) $a['height'] ),
					'open'   => in_array( strtolower( trim( (string) $a['table'] ) ), array( '1', 'true', 'yes', 'ja' ), true ),
					'offers' => $offers,
				),
				'ctx'     => $ctx,
			)
		);
	}
}
