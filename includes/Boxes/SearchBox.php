<?php
/**
 * Produktsuche mit Facetten [affilinode_search] (#74).
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral\Boxes;

use AffiliateCentral\Ajax;
use AffiliateCentral\ProductsPage;
use AffiliateCentral\Rest;
use AffiliateCentral\Search;
use AffiliateCentral\Shortcodes;
use AffiliateCentral\Upstream;
use AffiliateCentral\View;

defined( 'ABSPATH' ) || exit;

final class SearchBox extends Box {

	/**
	 * Produktsuche mit Facetten ([affilinode_search], #74): Suchfeld, Facetten und Treffer als Karten bzw. Zeilen.
	 *
	 * Der Zustand kommt aus der Adresse der Seite (Search::state()) bzw. beim Nachladen aus PublicRoutes::search().
	 * Treffer und Facetten liefert GET /v1/products/search, die vollen Produkte für die Karten holt items() – mit
	 * Cache, Tracking und Box-Art „search“ wie jede andere Darstellung. Ohne JavaScript ist alles ein normales
	 * GET-Formular; assets/js/search.js lädt Treffer und Facetten live nach und schreibt den Zustand in die Adresse.
	 *
	 * @param array $a     Attribute.
	 * @param array $scope I18n::scope().
	 */
	public function render( array $a, array $scope ): string {
		$from_rest = null !== Shortcodes::$search_state;
		// Öffentliche, nur lesende Suche (Besucher, gecachte Seiten, kein Nonce möglich); Search::state() prüft und bereinigt jeden Wert.
		$state  = $from_rest ? Shortcodes::$search_state : Search::state( View::request_query() );
		$uid    = $from_rest && preg_match( '/^acp-search-[0-9]{1,6}$/', (string) ( $state['uid'] ?? '' ) ) ? (string) $state['uid'] : View::uid( 'acp-search' );
		$config = array(
			'type'     => Search::type( (string) $a['type'] ),
			'facets'   => Search::facets( (string) $a['facets'] ),
			'per_page' => (string) Search::per_page( (string) $a['per_page'] ),
			'scope'    => 'site' === $a['scope'] ? 'site' : '',
		);
		$result = $this->repository->product_search( Search::query( $config, $state ), $scope['locale'], $scope['country'] );
		$data   = is_array( $result['data'] ) ? $result['data'] : null;
		if ( null === $data && '' !== $result['message'] ) {
			/* translators: %s: message of the affilinode API */
			return $this->editor_note( sprintf( __( 'affilinode: the product search could not be run: %s', 'affilinode' ), $result['message'] ) );
		}

		$ids = array();
		foreach ( (array) ( $data['items'] ?? array() ) as $hit ) {
			$id = (string) ( $hit['id'] ?? '' );
			if ( '' !== $id ) {
				$ids[] = $id;
			}
		}
		$entries = array();
		$failed  = null === $data;
		if ( $ids ) {
			[ $entries, , $error ] = $this->items( $ids, $scope, $this->presenter( $a ), false );
			$entries               = Shortcodes::dedupe( $entries );
			$failed                = $failed || ( $error && ! $entries );
			foreach ( $entries as $i => $entry ) {
				$entries[ $i ]['position'] = ( max( 1, (int) $state['page'] ) - 1 ) * (int) $config['per_page'] + $i + 1;
			}
		}
		$ctx = $this->ctx( $scope, 'search', array( 'list' => 'search' ) );
		$ctx = $this->with_disclaimer( $ctx, array_map( static fn( $e ) => $e['item']['shown'] ?? $e['item']['best'], $entries ) );

		$total   = (int) ( $data['total'] ?? 0 );
		$payload = Ajax::payload( 'affilinode_search', $a, $this->post_id() );
		$has_q   = ( function_exists( 'mb_strlen' ) ? mb_strlen( (string) $state['q'] ) : strlen( (string) $state['q'] ) ) >= 2;
		$sorts   = array(
			'popular' => __( 'Popularity', 'affilinode' ),
			'price'   => __( 'Price: low to high', 'affilinode' ),
			'-price'  => __( 'Price: high to low', 'affilinode' ),
			'title'   => __( 'Name (A–Z)', 'affilinode' ),
		);
		if ( $has_q ) {
			$sorts = array( 'relevance' => __( 'Best match', 'affilinode' ) ) + $sorts;
		}
		$sort = (string) ( $data['sort'] ?? $state['sort'] );
		if ( '' !== $sort && ! isset( $sorts[ $sort ] ) ) {
			$sorts[ $sort ] = $sort; // field:… aus einer geteilten Adresse – wählbar lassen
		}
		// Nur zum Erhalten fremder Parameter als versteckte Felder (nur lesend, Search::keep() bereinigt, Ausgabe escaped).
		$keep  = $from_rest ? array() : Search::keep( View::request_query() );
		$reset = ! $from_rest && function_exists( 'remove_query_arg' ) ? (string) remove_query_arg( array( Search::PARAM . 'q', Search::PARAM . 'sort', Search::PARAM . 'page', Search::PARAM . 'f' ) ) : '';
		$title = trim( sanitize_text_field( (string) $a['title'] ) );

		return $this->renderer()->render(
			'search',
			array(
				'uid'     => $uid,
				'title'   => $title,
				'state'   => $state,
				'keep'    => $keep,
				'reset'   => $reset,
				'config'  => array(
					'rest'  => untrailingslashit( rest_url( Rest::NS ) ) . '/public/search',
					'block' => $payload . '.' . Ajax::sign( $payload ),
					'uid'   => $uid,
					'texts' => array(
						'loading' => __( 'Loading results …', 'affilinode' ),
						'error'   => __( 'Search is unavailable right now.', 'affilinode' ),
					),
				),
				'facets'  => (array) ( $data['facets'] ?? array() ),
				'type'    => is_array( $data['productType'] ?? null ) ? (string) ( $data['productType']['label'] ?? '' ) : '',
				'total'   => $total,
				'page'    => (int) ( $data['page'] ?? $state['page'] ),
				'pages'   => Search::pages( (int) ( $data['page'] ?? $state['page'] ), (int) ( $data['pages'] ?? 0 ) ),
				'last'    => (int) ( $data['pages'] ?? 0 ),
				'sorts'   => $sorts,
				'sort'    => $sort,
				'failed'  => $failed,
				'entries' => $entries,
				'layout'  => 'list' === Search::view( (string) $a['view'] ) ? 'rows' : 'grid',
				'columns' => Shortcodes::columns( $a['columns'] ),
				'active'  => Search::active_count( $state ),
				'ctx'     => $ctx,
			)
		) . ( $from_rest ? '' : $this->dashboard_link( $config['type'], $data, $state ) );
	}

	/**
	 * „Als Vergleichstabelle speichern“ (#130) – nur für angemeldete Redakteure, unter der Suche (außerhalb der
	 * Vorlage, damit eigene Vorlagen und das Nachladen per REST es nicht berühren). Führt ins Dashboard, das aus
	 * dem Suchzustand eine selbstaktualisierende Vergleichstabelle anlegt.
	 *
	 * @param string     $type  Produktart aus dem Attribut.
	 * @param array|null $data  Antwort der Suche (Produktart, falls das Attribut fehlt).
	 * @param array      $state Search::state().
	 */
	private function dashboard_link( string $type, ?array $data, array $state ): string {
		if ( ! function_exists( 'current_user_can' ) || ! current_user_can( 'edit_posts' ) ) {
			return '';
		}
		if ( '' === $type && is_array( $data['productType'] ?? null ) ) {
			$type = (string) ( $data['productType']['key'] ?? '' );
		}
		$url = Search::dashboard_link( ProductsPage::dashboard_url( Upstream::url() ), $type, $state );
		if ( '' === $url ) {
			return '';
		}
		$base = Search::dashboard_link( ProductsPage::dashboard_url( Upstream::url() ), $type, array() );
		return '<p class="acp-missing acp-search__dash" role="note"><a href="' . esc_url( $url ) . '" data-acs-dash="' . esc_attr( $base ) . '" target="_blank" rel="noopener">'
			. esc_html__( 'Save as comparison table', 'affilinode' ) . '</a> <small>'
			. esc_html__( 'Opens the affilinode dashboard with these filters; the table updates itself. Only visible to logged-in editors.', 'affilinode' )
			. '</small></p>';
	}
}
