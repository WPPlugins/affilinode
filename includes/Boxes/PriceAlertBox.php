<?php
/**
 * Preisalarm [affilinode_price_alert].
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral\Boxes;

use AffiliateCentral\PriceAlerts;
use AffiliateCentral\Rest;
use AffiliateCentral\Shortcodes;

defined( 'ABSPATH' ) || exit;

final class PriceAlertBox extends Box {

	/**
	 * Preisalarm: Formular mit aktuellem Preis und Wunschpreis-Vorschlag.
	 *
	 * Die Adresse nimmt WordPress selbst entgegen (PriceAlerts) – an die zentrale API geht sie nie. Ohne
	 * Produkt-ID oder bei unbekanntem Produkt steht der übliche Hinweis für Redakteure da; ist nur die API
	 * gerade nicht erreichbar, bleibt das Formular (der Alarm braucht den Preis nicht, um eingerichtet zu
	 * werden).
	 *
	 * @param array $a     Attribute.
	 * @param array $scope I18n::scope().
	 */
	public function render( array $a, array $scope ): string {
		$id = Shortcodes::ids_from( $a, 'id' )[0] ?? '';
		if ( '' === $id ) {
			return $this->missing( array( '' ), false );
		}
		if ( ! PriceAlerts::enabled() ) {
			return $this->editor_note( __( 'affilinode: price alerts are switched off on this website.', 'affilinode' ) );
		}
		$loaded  = $this->repository->products( array( $id ), $scope['locale'], $scope['country'] );
		$product = $loaded['products'][ $id ] ?? null;
		if ( null === $product && ! $loaded['error'] ) {
			return $this->missing( $loaded['missing'], false );
		}
		$best    = is_array( $product ) ? PriceAlerts::best_price( $product ) : null;
		$current = null !== $best && '' !== $best['formatted']
			? $best['formatted']
			: ( null !== $best ? PriceAlerts::amount( $best['amount'], $best['currency'], $scope['locale'] ) : '' );
		// Vorschlag: der eingetragene Wert, sonst 5 % unter dem aktuellen Preis (auf 10 Cent abgerundet).
		$given   = (float) str_replace( ',', '.', (string) $a['target'] );
		$suggest = $given > 0
			? number_format( round( $given, 2 ), 2, '.', '' )
			: ( null !== $best ? number_format( floor( $best['amount'] * 0.95 * 10 ) / 10, 2, '.', '' ) : '' );
		$title   = sanitize_text_field( (string) $a['title'] );

		return $this->renderer()->render(
			'price-alert',
			array(
				'config'  => array(
					'rest'    => untrailingslashit( rest_url( Rest::NS ) ),
					'id'      => $id,
					'post'    => $this->post_id(),
					'locale'  => $scope['locale'],
					'country' => $scope['country'],
					'texts'   => array(
						'sending'    => __( 'Setting up …', 'affilinode' ),
						'done'       => __( 'Please click the link in the email.', 'affilinode' ),
						'incomplete' => __( 'Please enter a target price and an email address.', 'affilinode' ),
						'error'      => __( 'That did not work. Please try again later.', 'affilinode' ),
					),
				),
				'title'   => '' !== $title ? $title : __( 'Price alert', 'affilinode' ),
				'current' => $current,
				'suggest' => $suggest,
				'notice'  => PriceAlerts::notice(),
				'privacy' => function_exists( 'get_privacy_policy_url' ) ? (string) get_privacy_policy_url() : '',
				'ctx'     => $this->ctx( $scope, 'price-alert' ),
			)
		);
	}
}
