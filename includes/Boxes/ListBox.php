<?php
/**
 * Liste [affilinode_list] aus dem Dashboard bzw. Kategorie-Sicht (view="…"); das Listen-HTML nutzt auch die Amazon-Liste.
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral\Boxes;

use AffiliateCentral\Policy;
use AffiliateCentral\Presenter;
use AffiliateCentral\Settings;
use AffiliateCentral\Shortcodes;

defined( 'ABSPATH' ) || exit;

final class ListBox extends Box {

	/**
	 * @param array $a     Attribute.
	 * @param array $scope I18n::scope().
	 */
	public function render( array $a, array $scope ): string {
		$view = trim( (string) ( $a['view'] ?? '' ) );
		// view="carousel" ist die Darstellung (#80), keine Sicht – eine Sicht als Karussell: template="carousel"
		if ( '' !== $view && 'carousel' !== strtolower( $view ) ) {
			return $this->view( $view, $a, $scope );
		}
		$id      = Shortcodes::list_id( (string) $a['id'] );
		$replace = Shortcodes::replace_mode( $a );
		$result  = $this->repository->list( $id, $scope['locale'], $scope['country'], Shortcodes::list_fetch_limit( $a ), 'off' !== $replace );
		if ( null === $result['data'] ) {
			return $this->missing( array( '' === $id ? '' : 'list:' . $id ), $result['error'] );
		}
		$html = $this->html( (array) $result['data'], $a, $scope, $replace, $id, Shortcodes::arrangement( $a, 'sort', Policy::amazon_restricted() ), Shortcodes::list_limit( $a ) );
		return null !== $html ? $html : $this->editor_note(
			/* translators: %s: list ID */
			sprintf( __( 'affilinode: the list “%s” currently contains no products.', 'affilinode' ), $id )
		);
	}

	/**
	 * HTML einer Liste aus einer publicListResponse (gemeinsam für [affilinode_list] und [affilinode_amazon_list]).
	 * null, wenn keine Produkte darin stehen.
	 *
	 * @param array  $data    publicListResponse.
	 * @param array  $a       Attribute (template, columns, title, ranking, title_style).
	 * @param array  $scope   I18n::scope().
	 * @param string $replace     Ersatzprodukt-Modus.
	 * @param string $id          Listen-ID bzw. Stichwort (Fallback für die Klick-Zuordnung).
	 * @param array  $arrangement Sortieren und Filtern (arrangement(), #69); leer = wie geliefert.
	 * @param int    $limit       Höchstzahl nach dem Filtern, 0 = alle.
	 */
	public function html( array $data, array $a, array $scope, string $replace, string $id, array $arrangement = array(), int $limit = 0 ): ?string {
		$style     = in_array( (string) ( $a['title_style'] ?? '' ), array( 'short', 'detailed' ), true ) ? (string) $a['title_style'] : (string) Settings::get( 'box_title' );
		$presenter = ( new Presenter( $replace, $this->max_age() ) )->with_title_style( $style );
		$entries   = array();
		foreach ( (array) ( $data['items'] ?? array() ) as $entry ) {
			if ( ! is_array( $entry['product'] ?? null ) ) {
				continue;
			}
			$entries[] = array(
				'item'     => $presenter->item( $entry['product'] ),
				'position' => (int) ( $entry['position'] ?? count( $entries ) + 1 ),
				'badge'    => $entry['badge'] ?? null,
				'note'     => $entry['note'] ?? null,
				'raw'      => $entry['product'],
			);
		}
		$entries = Shortcodes::dedupe( $entries );
		if ( ! $entries ) {
			return null;
		}
		$notes   = $this->ignored_note( (array) ( $arrangement['ignored'] ?? array() ) );
		$entries = Shortcodes::arrange( $entries, $arrangement, $limit );
		if ( ! $entries ) {
			return $notes . $this->editor_note( __( 'affilinode: no product matches the sorting and filter options (only_available, min_discount, brand).', 'affilinode' ) );
		}
		Shortcodes::schema( $entries );

		$layout = Shortcodes::list_layout( $a, 'list' === $a['template'] ? 'rows' : 'grid' );
		$ctx    = $this->ctx( $scope, 'list', array( 'list' => (string) ( $data['list']['id'] ?? $id ) ) );
		$ctx    = $this->with_disclaimer( $ctx, array_map( static fn( $e ) => $e['item']['shown'] ?? $e['item']['best'], $entries ) );

		return $notes . $this->renderer()->render(
			'list',
			array(
				'list'       => (array) ( $data['list'] ?? array() ),
				'entries'    => $entries,
				'layout'     => $layout,
				'row'        => 'horizontal',
				'columns'    => Shortcodes::columns( $a['columns'] ),
				'show_title' => '0' !== $a['title'],
				'ranking'    => 'rows' === $layout || ( '' !== $a['ranking'] ? '1' === $a['ranking'] : (bool) Settings::get( 'list_ranking' ) ),
				'autoplay'   => Shortcodes::autoplay( $a['autoplay'] ?? '' ),
				'ctx'        => $ctx,
			)
		);
	}

	/**
	 * Produkte einer Kategorie-Sicht („Zigbee-Steckdosen“, „Zigbee-Gateways“): Die Sicht liefert die
	 * Reihenfolge, die Darstellung ist dieselbe wie bei einer Liste.
	 *
	 * @param string $view  Kurzname der Sicht.
	 * @param array  $a     Attribute.
	 * @param array  $scope I18n::scope().
	 */
	private function view( string $view, array $a, array $scope ): string {
		$limit       = Shortcodes::list_limit( $a );
		$limit       = $limit > 0 ? $limit : 24;
		$arrangement = Shortcodes::arrangement( $a, 'sort', Policy::amazon_restricted() );
		// Beim Sortieren bzw. Filtern (#69) mehr Produkte der Sicht laden – jedes einzeln über /v1/products, deshalb 48
		$result = $this->repository->view_products( $view, $scope['locale'], $scope['country'], Shortcodes::fetch_limit( $limit, max( $limit, 48 ), $arrangement ) );
		if ( $result['error'] ) {
			return $this->missing( array(), true );
		}
		if ( ! $result['ids'] ) {
			return $this->editor_note(
				/* translators: %s: short name of the view */
				sprintf( __( 'affilinode: the view “%s” currently contains no products.', 'affilinode' ), $view )
			);
		}
		[ $entries, $missing, $error ] = $this->items( $result['ids'], $scope, $this->presenter(), false );
		if ( ! $entries ) {
			return $this->missing( $missing, $error );
		}
		$notes   = $this->ignored_note( $arrangement['ignored'] );
		$entries = Shortcodes::arrange( Shortcodes::dedupe( $entries ), $arrangement, $limit );
		if ( ! $entries ) {
			return $notes . $this->editor_note( __( 'affilinode: no product matches the sorting and filter options (only_available, min_discount, brand).', 'affilinode' ) );
		}
		Shortcodes::schema( $entries );
		$ctx = $this->ctx( $scope, 'list', array( 'view' => $view ) );
		$ctx = $this->with_disclaimer( $ctx, array_map( static fn( $e ) => $e['item']['shown'] ?? $e['item']['best'], $entries ) );

		return $notes . $this->missing( $missing, $error ) . $this->renderer()->render(
			'list',
			array(
				'list'       => array(
					'id'    => $view,
					'title' => $result['title'],
				),
				'entries'    => $entries,
				'layout'     => Shortcodes::list_layout( $a, 'list' === $a['template'] ? 'rows' : 'grid' ),
				'row'        => 'horizontal',
				'columns'    => Shortcodes::columns( $a['columns'] ),
				'show_title' => '0' !== $a['title'] && ! empty( $result['title'] ),
				'ranking'    => '' !== $a['ranking'] ? '1' === $a['ranking'] : false,
				'autoplay'   => Shortcodes::autoplay( $a['autoplay'] ?? '' ),
				'ctx'        => $ctx,
			)
		);
	}
}
