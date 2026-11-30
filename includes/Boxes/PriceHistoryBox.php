<?php
/**
 * Preisverlauf [affilinode_price_history].
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral\Boxes;

use AffiliateCentral\PriceChart;
use AffiliateCentral\Settings;
use AffiliateCentral\Shortcodes;

defined( 'ABSPATH' ) || exit;

final class PriceHistoryBox extends Box {

	/**
	 * Preisverlauf als Inline-SVG (Ersatz für das ATKP-Template pricehistory_lastxdays).
	 *
	 * @param array $a     Attribute.
	 * @param array $scope I18n::scope().
	 */
	public function render( array $a, array $scope ): string {
		$id     = Shortcodes::ids_from( $a, 'id' )[0] ?? '';
		$result = $this->repository->price_history( $id, $scope['locale'], $scope['country'], Shortcodes::history_days( $a ) );
		if ( null === $result['data'] ) {
			return $this->missing( array( $id ), $result['error'] );
		}
		// title überschreibt den Titel aus affilinode; title_style (short|detailed, sonst Einstellung) wählt zwischen kurz und ausführlich
		$style = (string) ( $a['title_style'] ?? '' );
		$chart = PriceChart::model(
			$result['data'],
			array(
				'locale'      => $scope['locale'],
				'title'       => sanitize_text_field( (string) ( $a['title'] ?? '' ) ),
				'title_style' => in_array( $style, array( 'short', 'detailed' ), true ) ? $style : (string) Settings::get( 'box_title' ),
			)
		);
		if ( null === $chart ) {
			return $this->editor_note(
				/* translators: %s: product ID */
				sprintf( __( 'affilinode: there is no price data for “%s” in the selected period yet.', 'affilinode' ), $id )
			);
		}
		$height = (int) $a['height'];
		$ctx    = $this->ctx( $scope, 'history', array( 'height' => $height > 0 ? max( 120, min( 600, $height ) ) : 0 ) );
		$ctx    = $this->with_disclaimer( $ctx, $chart['offers'] );

		return $this->renderer()->render(
			'price-history',
			array(
				'chart' => $chart,
				'ctx'   => $ctx,
			)
		);
	}
}
