<?php
/**
 * Testbewertung [affilinode_rating] (#68).
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral\Boxes;

use AffiliateCentral\Presenter;
use AffiliateCentral\Rating;
use AffiliateCentral\Settings;
use AffiliateCentral\Shortcodes;
use AffiliateCentral\StructuredData;

defined( 'ABSPATH' ) || exit;

final class RatingBox extends Box {

	/**
	 * Testbewertung ([affilinode_rating], Block „Testbewertung“, #68): Note groß mit Skala und Urteil, Testdatum,
	 * Fazit, Kriterien als Balken, Pro/Contra, Badge und Button zum besten Angebot. Die Bewertung des Beitrags
	 * (Rating.php) geht der aus dem Dashboard vor; ohne id gilt das Produkt, das im Beitrag eingetragen ist.
	 *
	 * Immer das getestete Produkt, nie ein Ersatz – dessen Note wäre eine andere. Ohne Bewertung sehen nur
	 * Redakteure einen Hinweis. Mit „Testbewertungen als Review“ (Einstellungen) kommt die Bewertung ins JSON-LD.
	 *
	 * @param array $a     Attribute.
	 * @param array $scope I18n::scope().
	 */
	public function render( array $a, array $scope ): string {
		$override = Rating::for_post( $this->post_id() );
		$ids      = array_slice( Shortcodes::ids_from( $a, 'id' ), 0, 1 );
		if ( ! $ids && $override && '' !== $override['product'] ) {
			$ids = array( $override['product'] );
		}
		$style     = (string) ( $a['title_style'] ?? '' );
		$presenter = ( new Presenter( 'off', $this->max_age() ) )->with_title_style( in_array( $style, array( 'short', 'detailed' ), true ) ? $style : (string) Settings::get( 'box_title' ) );
		[ $items, $missing, $error ] = $this->items( $ids, $scope, $presenter );
		if ( ! $items ) {
			return $this->missing( $missing, $error );
		}
		$item   = $items[0]['item'];
		$review = $this->review_for( $item, $ids, true );
		if ( ! $review ) {
			return $this->editor_note(
				/* translators: %s: product title */
				sprintf( __( 'affilinode: there is no test rating for “%s” yet – add it in the affilinode dashboard (product → Test review) or in this post (sidebar “affilinode: test rating”).', 'affilinode' ), (string) $item['product']['title'] )
			);
		}
		if ( Rating::schema_enabled() ) {
			StructuredData::review(
				(string) $item['product']['id'],
				Rating::schema( $review, Rating::author( $this->post_id() ), Rating::post_date( $this->post_id() ) )
			);
		}
		$ctx = $this->ctx(
			$scope,
			'rating',
			array(
				'rating_title' => trim( sanitize_text_field( (string) ( $a['title'] ?? '' ) ) ),
				'criteria'     => '0' !== trim( (string) ( $a['criteria'] ?? '1' ) ),
				'proscons'     => '0' !== trim( (string) ( $a['proscons'] ?? '1' ) ),
				'button'       => '0' !== trim( (string) ( $a['button'] ?? '1' ) ),
			)
		);
		$ctx = $this->with_disclaimer( $ctx, $ctx['button'] ? array( $item['shown'] ?? $item['best'] ) : array() );
		return $this->renderer()->render(
			'rating',
			array(
				'item'   => $item,
				'review' => $review,
				'ctx'    => $ctx,
			)
		);
	}
}
