<?php
/**
 * „Wieder verfügbar“ [affilinode_stock_alert] (#129) – auch unter der Produktbox.
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral\Boxes;

use AffiliateCentral\Policy;
use AffiliateCentral\PriceAlerts;
use AffiliateCentral\Rest;
use AffiliateCentral\Shortcodes;

defined( 'ABSPATH' ) || exit;

final class StockAlertBox extends Box {

	/**
	 * „Wieder verfügbar“ (#129): Formular für die Adresse, solange das Produkt bei keinem Shop außer Amazon lieferbar
	 * ist. Die Adresse nimmt WordPress selbst entgegen (PriceAlerts, Typ stock). Ist das Produkt lieferbar, steht nichts
	 * da (unter der Box ohnehin nicht, als eigener Shortcode nur für Redakteure ein Hinweis) – außer der Rückmeldung
	 * nach Bestätigen/Abmelden. Ist die API gerade nicht erreichbar, bleibt das Formular.
	 *
	 * @param array $a     Attribute (id, title).
	 * @param array $scope I18n::scope().
	 * @param bool  $below Unter der Produktbox (stock_alert="1"): kleinere Überschrift, keine Hinweise für Redakteure.
	 */
	public function render( array $a, array $scope, bool $below = false ): string {
		$id = Shortcodes::ids_from( $a, 'id' )[0] ?? '';
		if ( '' === $id ) {
			return $below ? '' : $this->missing( array( '' ), false );
		}
		if ( ! PriceAlerts::stock_enabled() ) {
			return $below ? '' : $this->editor_note(
				Policy::amazon_restricted()
					? __( 'affilinode: back-in-stock notifications are switched off – the Amazon Associates Program does not allow alert functions on websites with Amazon links (policy 6(y)).', 'affilinode' )
					: __( 'affilinode: back-in-stock notifications are switched off on this website (Settings → Price alerts).', 'affilinode' )
			);
		}
		$loaded  = $this->repository->products( array( $id ), $scope['locale'], $scope['country'] );
		$product = $loaded['products'][ $id ] ?? null;
		if ( null === $product && ! $loaded['error'] ) {
			return $below ? '' : $this->missing( $loaded['missing'], false );
		}
		$notice = PriceAlerts::notice( PriceAlerts::STOCK );
		if ( is_array( $product ) && null !== PriceAlerts::stock_offer( $product ) && null === $notice ) {
			return $below ? '' : $this->editor_note( __( 'affilinode: the product is available right now – the back-in-stock form appears as soon as no shop (other than Amazon) has it.', 'affilinode' ) );
		}
		$title = sanitize_text_field( (string) ( $a['title'] ?? '' ) );
		return $this->renderer()->render(
			'stock-alert',
			array(
				'config'    => array(
					'rest'     => untrailingslashit( rest_url( Rest::NS ) ),
					'endpoint' => '/stock-alert',
					'id'       => $id,
					'post'     => $this->post_id(),
					'locale'   => $scope['locale'],
					'country'  => $scope['country'],
					'texts'    => array(
						'sending'    => __( 'Setting up …', 'affilinode' ),
						'done'       => __( 'Please click the link in the email.', 'affilinode' ),
						'incomplete' => __( 'Please enter an email address.', 'affilinode' ),
						'error'      => __( 'That did not work. Please try again later.', 'affilinode' ),
					),
				),
				'title'     => '' !== $title ? $title : __( 'Notify me when available', 'affilinode' ),
				'available' => is_array( $product ) && null !== PriceAlerts::stock_offer( $product ),
				'below'     => $below,
				'notice'    => $notice,
				'privacy'   => function_exists( 'get_privacy_policy_url' ) ? (string) get_privacy_policy_url() : '',
				'ctx'       => $this->ctx( $scope, 'stock-alert' ),
			)
		);
	}
}
