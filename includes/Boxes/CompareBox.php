<?php
/**
 * Produktvergleich [affilinode_compare]: Ad-hoc-Vergleich, gewählte Zeilen und gespeicherte Vergleichstabelle.
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral\Boxes;

use AffiliateCentral\Presenter;
use AffiliateCentral\Shortcodes;

defined( 'ABSPATH' ) || exit;

final class CompareBox extends Box {

	/**
	 * @param array $a     Attribute.
	 * @param array $scope I18n::scope().
	 */
	public function render( array $a, array $scope ): string {
		$table = Shortcodes::table_id( (string) ( $a['table'] ?? '' ) );
		if ( '' !== $table ) {
			return $this->table( $table, $a, $scope );
		}
		$ids = Shortcodes::ids_from( $a, 'ids' );
		// Vergleichstabellen: kurzer Titel, solange title_style nichts anderes sagt – lange Titel sprengen die Spaltenköpfe
		$presenter = $this->presenter( '' === (string) ( $a['title_style'] ?? '' ) ? array( 'title_style' => 'short' ) + $a : $a );
		$response  = $ids ? $this->repository->compare( $ids, $scope['locale'], $scope['country'], 'off' !== $presenter->mode() ) : null;
		$products  = $response['products'] ?? null;
		$missing   = array();
		$error     = false;

		if ( ! is_array( $products ) ) {
			// Fallback ohne /v1/compare: Produkte laden, Zeilen aus Specs.
			$result   = $this->repository->products( $ids, $scope['locale'], $scope['country'] );
			$products = array_values( $result['products'] );
			$missing  = $result['missing'];
			$error    = $result['error'];
			$response = null;
		}

		$columns = array();
		$seen    = array();
		foreach ( $products as $i => $product ) {
			$item = $presenter->item( (array) $product );
			if ( '' === $item['product']['id'] || isset( $seen[ $item['product']['id'] ] ) ) {
				continue; // Original und Ersatz nur einmal zeigen.
			}
			$seen[ $item['product']['id'] ] = true;
			$columns[]                      = $item + array( 'src' => $i );
		}
		if ( ! $columns ) {
			return $this->missing( $missing ? $missing : $ids, $error || ( $ids && null === $response && ! $missing ) );
		}

		$ctx = $this->ctx( $scope, 'compare', array( 'heading' => trim( sanitize_text_field( (string) ( $a['title'] ?? '' ) ) ) ) );
		$ctx = $this->with_disclaimer( $ctx, array_map( static fn( $c ) => $c['shown'] ?? $c['best'], $columns ) );

		$highlight = Shortcodes::highlight_column( (string) ( $a['highlight'] ?? '' ), $columns, $response );
		$badge     = $highlight >= 0 ? Shortcodes::compare_badge( (string) ( $a['badge'] ?? '' ) ) : '';
		$summary   = is_string( $response['comparisonText'] ?? null ) ? $response['comparisonText'] : '';
		$rows      = Shortcodes::compare_rows( (string) ( $a['rows'] ?? '' ) );
		if ( $rows ) {
			// Ad-hoc-Tabelle mit gewählten Zeilen (rows="price,rating,field:display_size")
			return $this->renderer()->render(
				'compare-table',
				array(
					'columns'   => $columns,
					'rows'      => Presenter::adhoc_table_rows( $rows, $columns, $response ),
					'highlight' => $highlight,
					'badge'     => $badge,
					'sources'   => Presenter::attributions( (array) $products ),
					'summary'   => $summary,
					'ctx'       => $ctx,
				)
			);
		}

		return $this->renderer()->render(
			'compare',
			array(
				'columns'   => $columns,
				'groups'    => Presenter::compare_groups( $columns, $response ),
				'sources'   => Presenter::attributions( (array) $products ),
				// Vergleichstext aus der zentralen Datenbank – nur bei genau zwei Produkten vorhanden.
				'summary'   => $summary,
				'highlight' => $highlight,
				'badge'     => $badge,
				'ctx'       => $ctx,
			)
		);
	}

	/**
	 * Gespeicherte Vergleichstabelle aus dem Dashboard ([affilinode_compare table="…"], GET /v1/compare-tables/:id):
	 * Produkte, Zeilen, eigene Werte und Hervorhebung kommen aus affilinode. highlight und badge im Shortcode
	 * überschreiben die gespeicherte Hervorhebung.
	 *
	 * @param array $a     Attribute.
	 * @param array $scope I18n::scope().
	 */
	private function table( string $id, array $a, array $scope ): string {
		$presenter = $this->presenter( '' === (string) ( $a['title_style'] ?? '' ) ? array( 'title_style' => 'short' ) + $a : $a );
		$result    = $this->repository->compare_table( $id, $scope['locale'], $scope['country'], 'off' !== $presenter->mode() );
		$data      = $result['data'];
		if ( ! is_array( $data ) ) {
			return $this->missing( array( 'table:' . $id ), $result['error'] );
		}

		$products = (array) ( $data['products'] ?? array() );
		$columns  = array();
		$seen     = array();
		foreach ( $products as $i => $product ) {
			$item = $presenter->item( (array) $product );
			if ( '' === $item['product']['id'] || isset( $seen[ $item['product']['id'] ] ) ) {
				continue;
			}
			$seen[ $item['product']['id'] ] = true;
			$columns[]                      = $item + array( 'src' => $i );
		}
		if ( ! $columns ) {
			return $this->editor_note(
				/* translators: %s: comparison table ID */
				sprintf( __( 'affilinode: the comparison table “%s” contains no products.', 'affilinode' ), $id )
			);
		}

		$saved     = is_array( $data['table']['highlight'] ?? null ) ? $data['table']['highlight'] : null;
		$raw       = trim( (string) ( $a['highlight'] ?? '' ) );
		$highlight = Shortcodes::highlight_column( '' !== $raw ? $raw : (string) ( $saved['productId'] ?? '' ), $columns, $data );
		$badge     = trim( (string) ( $a['badge'] ?? '' ) );
		$badge     = $highlight >= 0 ? Shortcodes::compare_badge( '' !== $badge ? $badge : (string) ( $saved['badge'] ?? '' ) ) : '';

		$ctx = $this->ctx( $scope, 'compare', array( 'heading' => trim( sanitize_text_field( (string) ( $a['title'] ?? '' ) ) ) ) );
		$ctx = $this->with_disclaimer( $ctx, array_map( static fn( $c ) => $c['shown'] ?? $c['best'], $columns ) );
		return $this->renderer()->render(
			'compare-table',
			array(
				'columns'   => $columns,
				'rows'      => Presenter::table_rows( (array) ( $data['rows'] ?? array() ), $columns ),
				'highlight' => $highlight,
				'badge'     => $badge,
				'sources'   => Presenter::attributions( $products ),
				'summary'   => is_string( $data['comparisonText'] ?? null ) ? $data['comparisonText'] : '',
				'ctx'       => $ctx,
			)
		);
	}
}
