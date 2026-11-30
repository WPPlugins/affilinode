<?php
/**
 * „A vs B“ [affilinode_versus] (#132).
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral\Boxes;

use AffiliateCentral\Faq;
use AffiliateCentral\Policy;
use AffiliateCentral\Presenter;
use AffiliateCentral\Seo;
use AffiliateCentral\StructuredData;
use AffiliateCentral\Versus;

defined( 'ABSPATH' ) || exit;

final class VersusBox extends Box {

	/**
	 * „A vs B“ (#132, Versus.php): zwei oder drei Produkte gegenübergestellt – Karten mit Preis und Button, Urteil je
	 * Bereich mit den Werten nebeneinander (bessere hervorgehoben), „Wer welches kaufen sollte“, Vergleichstext, FAQ
	 * (FAQPage wie [affilinode_faq]) und die Grundlage der Urteile. Immer die angefragten Produkte, nie ein Ersatz – die
	 * Urteile gehören zu ihnen. Ein gecachter Aufruf (GET /v1/versus) liefert alles.
	 *
	 * @param array $a     Attribute.
	 * @param array $scope I18n::scope().
	 */
	public function render( array $a, array $scope ): string {
		$ids = Versus::ids( $a );
		if ( count( $ids ) < Versus::PRODUCTS['min'] ) {
			return $this->editor_note( __( 'affilinode: “A vs B” needs two or three products (a="…" b="…" or ids="…").', 'affilinode' ) );
		}
		$faq    = Versus::faq_limit( (string) ( $a['faq'] ?? '' ) );
		$result = $this->repository->versus( $ids, Versus::query( $faq, Policy::amazon_restricted() ), $scope['locale'], $scope['country'] );
		$data   = $result['data'];
		if ( ! is_array( $data ) ) {
			return $this->missing( $ids, $result['error'] );
		}
		// Vergleich: kurzer Titel, solange title_style nichts anderes sagt (wie [affilinode_compare])
		$presenter = $this->presenter( '' === (string) ( $a['title_style'] ?? '' ) ? array( 'title_style' => 'short' ) + $a : $a );
		$columns   = array();
		foreach ( array_slice( (array) ( $data['products'] ?? array() ), 0, Versus::PRODUCTS['max'] ) as $product ) {
			$columns[] = $presenter->item( (array) $product );
		}
		if ( count( $columns ) < Versus::PRODUCTS['min'] ) {
			return $this->missing( (array) ( $data['missing'] ?? $ids ), false );
		}
		$model = Versus::model( $data, count( $columns ) );
		$level = '3' === trim( (string) ( $a['heading'] ?? '' ) ) ? 3 : 2;
		$items = Versus::faq_items( $data, $faq );
		$faq_html = '';
		if ( $items ) {
			if ( Faq::schema_wanted( (string) ( $a['schema'] ?? '' ) ) ) {
				StructuredData::faq( $items );
			}
			Seo::enqueue();
			$faq_html = Faq::render( $items, '', 3 );
		}
		$custom = trim( sanitize_text_field( (string) ( $a['title'] ?? '' ) ) );
		$ctx    = $this->ctx( $scope, 'versus' );
		$ctx    = $this->with_disclaimer( $ctx, array_map( static fn( $c ) => $c['shown'] ?? $c['best'], $columns ) );
		return $this->renderer()->render(
			'versus',
			array(
				'columns' => $columns,
				'versus'  => $model + array(
					'heading'    => Versus::heading( $custom, $model['title'] ),
					'show_title' => '0' !== $custom,
				),
				'heading' => $level,
				'summary' => is_string( $data['comparisonText'] ?? null ) ? $data['comparisonText'] : '',
				'faq'     => $faq_html,
				'sources' => Presenter::attributions( (array) ( $data['products'] ?? array() ) ),
				'ctx'     => $ctx,
			)
		);
	}
}
