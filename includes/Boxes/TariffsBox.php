<?php
/**
 * Gerät + Tarife [affilinode_tariffs].
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral\Boxes;

use AffiliateCentral\Shortcodes;
use AffiliateCentral\StructuredData;

defined( 'ABSPATH' ) || exit;

final class TariffsBox extends Box {

	/**
	 * Gerät + Tarife: oben das Gerät ohne Vertrag bei den Shops (die besten Angebote wie in [affilinode_offers]), darunter
	 * die Vertragsangebote (Gerät + Mobilfunktarif) in der Reihenfolge der API. Ein gecachter Aufruf liefert beides.
	 *
	 * @param array $a     Attribute.
	 * @param array $scope I18n::scope().
	 */
	public function render( array $a, array $scope ): string {
		$id     = Shortcodes::ids_from( $a, 'id' )[0] ?? '';
		$view   = Shortcodes::tariff_view( $a );
		$limit  = Shortcodes::tariff_limit( $a );
		$result = $this->repository->tariffs( $id, $scope['locale'], $scope['country'], $limit, Shortcodes::tariff_sort( $a ), Shortcodes::tariff_provider( $a ), Shortcodes::tariff_network( $a ) );
		$raw    = is_array( $result['data']['product'] ?? null ) ? $result['data']['product'] : null;
		if ( null === $raw ) {
			return $this->missing( array( $id ), $result['error'] );
		}
		StructuredData::add( $raw );
		$presenter = $this->presenter( $a );
		$item      = $presenter->item( $raw );
		$tariffs   = array_slice( $presenter->tariffs( (array) ( $result['data']['tariffs'] ?? array() ) ), 0, $limit );

		// Shop-Angebote ohne Vertrag: wie in [affilinode_offers] (Bestpreis zuerst), nur lieferbare
		// („Handy + Tarif“ und „Tarifdetails“ zeigen nur das Gerät und die Tarife, keine Shop-Angebote ohne Vertrag)
		$count  = 'full' === $view ? max( 0, min( 10, (int) $a['offers'] ) ) : 0;
		$offers = $count > 0 && $item['purchasable']
			? array_slice( array_values( array_filter( $item['offers'], static fn( $o ) => $o['_available'] ) ), 0, $count )
			: array();

		$custom = trim( sanitize_text_field( (string) $a['title'] ) );
		$ctx    = $this->ctx( $scope, 'tariffs', array( 'offers_wanted' => $count > 0 ) );
		$ctx    = $this->with_disclaimer( $ctx, array_merge( $offers, $tariffs ) );

		return $this->renderer()->render(
			'tariffs',
			array(
				'item'    => $item,
				'offers'  => $offers,
				'tariffs' => $tariffs,
				'title'   => '' !== $custom ? $custom : (string) $item['product']['title'],
				'view'    => $view,
				'ctx'     => $ctx,
			)
		);
	}
}
