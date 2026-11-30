<?php
/**
 * „Bester in der Kategorie“ [affilinode_top] (#109).
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral\Boxes;

use AffiliateCentral\Policy;
use AffiliateCentral\Shortcodes;
use AffiliateCentral\TopBox;
use AffiliateCentral\View;

defined( 'ABSPATH' ) || exit;

final class RankingBox extends Box {

	/**
	 * „Bester in der Kategorie“ ([affilinode_top], #109): automatische Top N einer Produktart nach Testnote,
	 * Preis-Leistung oder einem Datenblattwert – als Podium (Platz 1 in der Mitte), Karten oder Zeilen mit Platz,
	 * Badge („Testsieger“, „Preis-Leistungs-Sieger“, „Bestwert: …“) und Begründung je Platz.
	 *
	 * Die Rangfolge liefert GET /v1/categories/:type/top (kurz im Transient, TopBox::query()), die vollen Produkte
	 * items() – mit Cache, Tracking und Box-Art „top“. So erneuert sich die Box von selbst, wenn sich Noten,
	 * Datenblätter oder Preise ändern. Preis-Leistung (by=value…) beruht auf aktuellen Preisen: Fällt die Website
	 * unter die Amazon-Richtlinie (Policy::amazon_restricted()), bleibt sie für Besucher aus, Redakteure sehen den Grund.
	 *
	 * @param array $a     Attribute.
	 * @param array $scope I18n::scope().
	 */
	public function render( array $a, array $scope ): string {
		$type = TopBox::type( (string) $a['type'] );
		if ( '' === $type ) {
			return $this->editor_note( __( 'affilinode: “Best in category” needs a product type, e.g. type="smartphone".', 'affilinode' ) );
		}
		$by = TopBox::by( (string) $a['by'], (string) $a['field'] );
		if ( '' === $by ) {
			/* translators: %s: value of the attribute by */
			return $this->editor_note( sprintf( __( 'affilinode: unknown ranking by="%s" – use rating, value, value:<field> or field:<field> (or by="field" with field="<field>").', 'affilinode' ), sanitize_text_field( (string) $a['by'] ) ) );
		}
		if ( TopBox::value_based( $by ) && Policy::amazon_restricted() ) {
			return $this->editor_note( __( 'affilinode: the value-for-money ranking (by="value") is not shown – it compares current prices, and the Amazon Associates Program does not allow price comparisons of this kind on websites with Amazon links. Use by="rating" or by="field:…" instead. If Amazon has granted a written exception, you can change this in the settings.', 'affilinode' ) );
		}
		$query  = TopBox::query(
			array(
				'by'    => $by,
				'limit' => TopBox::limit( (string) $a['limit'] ),
				'site'  => 'site' === $a['scope'],
				'all'   => '0' === trim( (string) $a['available'] ),
			)
		);
		$result = $this->repository->category_top( $type, $query, $scope['locale'], $scope['country'] );
		$data   = is_array( $result['data'] ) ? $result['data'] : null;
		if ( null === $data ) {
			if ( '' !== $result['message'] ) {
				/* translators: %s: message of the affilinode API */
				return $this->editor_note( sprintf( __( 'affilinode: the ranking could not be created: %s', 'affilinode' ), $result['message'] ) );
			}
			return $this->missing( array( 'top:' . $type ), $result['error'] );
		}

		$hits = array();
		foreach ( (array) ( $data['items'] ?? array() ) as $hit ) {
			$pid = is_array( $hit ) ? (string) ( $hit['productId'] ?? '' ) : '';
			if ( '' !== $pid ) {
				$hits[ $pid ] = $hit;
			}
		}
		if ( ! $hits ) {
			return $this->editor_note( __( 'affilinode: no product of this type qualifies for the ranking yet – by="rating" needs test ratings, by="value" current prices and technical data, by="field:…" values for the field.', 'affilinode' ) );
		}
		[ $entries, , $error ] = $this->items( array_map( 'strval', array_keys( $hits ) ), $scope, $this->presenter( $a ), false );
		$entries               = Shortcodes::dedupe( $entries );
		if ( ! $entries ) {
			return $this->missing( array( 'top:' . $type ), $error );
		}
		$with_reasons = '0' !== trim( (string) $a['reasons'] );
		$by_rating    = 'rating' === ( $data['by'] ?? '' );
		foreach ( $entries as $i => $entry ) {
			$hit                       = $hits[ (string) $entry['raw']['id'] ] ?? array_values( $hits )[ $i ] ?? array();
			$entries[ $i ]['position'] = max( 1, (int) ( $hit['rank'] ?? $i + 1 ) );
			$entries[ $i ]['badge']    = TopBox::badge( $hit, (string) $a['badge'] );
			$entries[ $i ]['reasons']  = $with_reasons ? TopBox::reasons( $hit['reasons'] ?? array() ) : array();
			$entries[ $i ]['reasons_title'] = __( 'Why it ranks here', 'affilinode' );
			if ( $by_rating ) {
				// Testnote und Urteil an der Karte – wie [affilinode_products rating="1"]
				$entries[ $i ]['item']['review'] = $this->review_for( $entry['item'], array(), false );
			}
		}
		Shortcodes::schema( $entries );
		$ctx  = $this->ctx( $scope, 'top', array( 'list' => 'top' ) );
		$ctx  = $this->with_disclaimer( $ctx, array_map( static fn( $e ) => $e['item']['shown'] ?? $e['item']['best'], $entries ) );
		$view = TopBox::view( (string) $a['view'] );

		return $this->renderer()->render(
			'top',
			array(
				'uid'     => View::uid( 'acp-top' ),
				'title'   => TopBox::title( sanitize_text_field( (string) $a['title'] ), $data ),
				'top'     => array(
					'view' => $view,
					'meta' => TopBox::meta( $data ),
				),
				'entries' => $entries,
				'columns' => 'podium' === $view ? 3 : Shortcodes::columns( $a['columns'] ),
				'ctx'     => $ctx,
			)
		);
	}
}
