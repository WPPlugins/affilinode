<?php
/**
 * Produktberater [affilinode_advisor] (#106).
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral\Boxes;

use AffiliateCentral\Advisor;
use AffiliateCentral\Ajax;
use AffiliateCentral\Amp;
use AffiliateCentral\Rest;
use AffiliateCentral\Search;
use AffiliateCentral\Shortcodes;
use AffiliateCentral\View;

defined( 'ABSPATH' ) || exit;

final class AdvisorBox extends Box {

	/**
	 * Produktberater ([affilinode_advisor], #106): Fragen als Formular, passende Produkte als Karten bzw. Zeilen mit
	 * „Darum passt es“ und Badge „Beste Wahl“.
	 *
	 * Fragen liefert GET /v1/advisors/:id, das Ergebnis GET /v1/advisors/:id/result (sobald Antworten in der Adresse
	 * stehen), die vollen Produkte für die Karten items() – mit Cache, Tracking und Box-Art „advisor“. Ohne
	 * JavaScript stehen alle Fragen auf einer Seite (GET-Formular, teilbare Adresse); assets/js/advisor.js führt
	 * Frage für Frage mit Fortschritt und lädt das Ergebnis über die Route affilinode/v1/public/advisor nach.
	 *
	 * @param array $a     Attribute.
	 * @param array $scope I18n::scope().
	 */
	public function render( array $a, array $scope ): string {
		$id = Advisor::id( (string) $a['id'] );
		if ( '' === $id ) {
			return $this->editor_note( __( 'affilinode: the product advisor needs an ID (affilinode dashboard → Product advisors).', 'affilinode' ) );
		}
		$loaded = $this->repository->advisor( $id, $scope['country'] );
		$def    = is_array( $loaded['data'] ) ? $loaded['data'] : null;
		if ( null === $def ) {
			/* translators: %s: advisor ID */
			return $this->editor_note( sprintf( $loaded['missing'] ? __( 'affilinode: the product advisor “%s” was not found.', 'affilinode' ) : __( 'affilinode: the product advisor “%s” could not be loaded (API unreachable or not configured).', 'affilinode' ), $id ) );
		}

		$from_rest = null !== Shortcodes::$advisor_state;
		// Öffentliches, nur lesendes Formular (Besucher, gecachte Seiten, kein Nonce möglich); Advisor::answers() prüft und bereinigt jeden Wert.
		$params    = $from_rest ? (array) Shortcodes::$advisor_state['params'] : View::request_query();
		$uid       = $from_rest && preg_match( '/^acp-advisor-[0-9]{1,6}$/', (string) ( Shortcodes::$advisor_state['uid'] ?? '' ) ) ? (string) Shortcodes::$advisor_state['uid'] : View::uid( 'acp-advisor' );
		$questions = array_values( array_filter( (array) ( $def['questions'] ?? array() ), 'is_array' ) );
		$answers   = Advisor::answers( $params, $questions );
		$count     = ! empty( $params[ Advisor::GO ] );
		$scope_api = 'site' === $a['scope'] ? 'site' : '';

		$result  = null;
		$entries = array();
		$failed  = false;
		if ( $answers || $count ) {
			$response = $this->repository->advisor_result( $id, Advisor::query( $answers, $scope_api, false ), $scope['locale'], $scope['country'], $count );
			$result   = is_array( $response['data'] ) ? $response['data'] : null;
			$failed   = null === $result;
			if ( $failed && '' !== $response['message'] ) {
				/* translators: %s: message of the affilinode API */
				return $this->editor_note( sprintf( __( 'affilinode: the product advisor could not be run: %s', 'affilinode' ), $response['message'] ) );
			}
			$hits = array();
			foreach ( (array) ( $result['items'] ?? array() ) as $hit ) {
				$pid = (string) ( $hit['productId'] ?? '' );
				if ( '' !== $pid ) {
					$hits[ $pid ] = $hit;
				}
			}
			if ( $hits ) {
				[ $entries, , $error ] = $this->items( array_keys( $hits ), $scope, $this->presenter( $a ), false );
				$entries               = Shortcodes::dedupe( $entries );
				$failed                = $failed || ( $error && ! $entries );
				$badge                 = trim( (string) ( $result['bestBadge'] ?? '' ) );
				foreach ( $entries as $i => $entry ) {
					$hit                       = $hits[ (string) $entry['raw']['id'] ] ?? array_values( $hits )[ $i ] ?? array();
					$entries[ $i ]['position'] = $i + 1;
					$entries[ $i ]['reasons']  = array_values( array_filter( array_map( static fn( $r ) => trim( sanitize_text_field( (string) $r ) ), (array) ( $hit['reasons'] ?? array() ) ) ) );
					$entries[ $i ]['badge']    = ! empty( $hit['best'] ) && '' !== $badge ? $badge : null;
					/* translators: %d: match in percent */
					$entries[ $i ]['note'] = isset( $hit['score'] ) ? sprintf( __( '%d %% match', 'affilinode' ), (int) $hit['score'] ) : null;
				}
			}
		}
		$ctx = $this->ctx( $scope, 'advisor', array( 'list' => 'advisor' ) );
		$ctx = $this->with_disclaimer( $ctx, array_map( static fn( $e ) => $e['item']['shown'] ?? $e['item']['best'], $entries ) );
		// Berater ohne Preise (Dashboard → Produktberater → Preise zeigen): partials/price.php gibt dann nichts aus
		if ( isset( $def['result']['showPrices'] ) && false === $def['result']['showPrices'] ) {
			$ctx['hide_prices'] = true;
		}

		$payload = Ajax::payload( 'affilinode_advisor', $a, $this->post_id() );
		// Nur zum Erhalten fremder Parameter als versteckte Felder (nur lesend, Advisor::keep() bereinigt, Ausgabe escaped).
		$keep  = $from_rest ? array() : Advisor::keep( View::request_query() );
		$base  = '';
		if ( ! $from_rest && function_exists( 'remove_query_arg' ) ) {
			$drop = array( Advisor::GO );
			foreach ( $questions as $question ) {
				$drop[] = Advisor::PARAM . (string) ( $question['id'] ?? '' );
			}
			$base = (string) remove_query_arg( $drop );
		}
		$share = '' !== $base && $answers && function_exists( 'add_query_arg' ) ? (string) add_query_arg( Advisor::share( $answers ), $base ) : '';
		$title = trim( sanitize_text_field( (string) $a['title'] ) );

		return $this->renderer()->render(
			'advisor',
			array(
				'uid'       => $uid,
				'title'     => '' !== $title ? $title : (string) ( $def['name'] ?? '' ),
				'advisor'   => $def,
				'questions' => $questions,
				'answers'   => $answers,
				'keep'      => $keep,
				'reset'     => $base,
				'share'     => $share,
				'config'    => array(
					'rest'   => untrailingslashit( rest_url( Rest::NS ) ) . '/public/advisor',
					// Abbruchauswertung: anonyme Ablauf-Ereignisse (nicht auf AMP-Seiten, nicht ohne JavaScript)
					'events' => Amp::is_request() ? '' : untrailingslashit( rest_url( Rest::NS ) ) . '/public/advisor-events',
					'block'  => $payload . '.' . Ajax::sign( $payload ),
					'uid'    => $uid,
					'texts'  => array(
						/* translators: 1: current question, 2: number of questions */
						'step'    => __( 'Question %1$d of %2$d', 'affilinode' ),
						'loading' => __( 'Finding matching products …', 'affilinode' ),
						'error'   => __( 'The product advisor is unavailable right now.', 'affilinode' ),
						'copied'  => __( 'Link copied.', 'affilinode' ),
						'share'   => __( 'Link to these answers', 'affilinode' ),
						/* translators: %d: number of questions */
						'restart' => __( 'Answers reset. Question 1 of %d', 'affilinode' ),
					),
				),
				'result'    => $result,
				'failed'    => $failed,
				'entries'   => $entries,
				'layout'    => 'list' === Search::view( (string) $a['view'] ) ? 'rows' : 'grid',
				'columns'   => Shortcodes::columns( $a['columns'] ),
				'ctx'       => $ctx,
			)
		);
	}
}
