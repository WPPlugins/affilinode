<?php
/**
 * Werbebanner [affilinode_banner] (#170).
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral\Boxes;

use AffiliateCentral\Amp;
use AffiliateCentral\Banners;

defined( 'ABSPATH' ) || exit;

final class BannerBox extends Box {

	/**
	 * Bannerbox (#170, Banners.php): ein Werbebanner aus den Partnerprogrammen über GET /v1/banners – festes Banner
	 * (id, mehrere mit Komma = das erste ausspielbare) oder eines Shops, Programms bzw. Netzwerks, kurz gecacht. Ohne
	 * Treffer sehen nur Redakteure einen Hinweis; Besucher sehen nichts.
	 *
	 * @param array $a     Attribute.
	 * @param array $scope I18n::scope().
	 */
	public function render( array $a, array $scope ): string {
		$ids = Banners::ids( (string) $a['id'] );
		if ( $ids['invalid'] ) {
			/* translators: %s: value of the attribute id */
			return $this->editor_note( sprintf( __( 'affilinode: id="%s" is not a banner ID (affilinode dashboard → Banners).', 'affilinode' ), sanitize_text_field( implode( ',', $ids['invalid'] ) ) ) );
		}
		$shop_raw = trim( (string) $a['shop'] );
		$shop     = Banners::shop( $shop_raw );
		if ( '' !== $shop_raw && '' === $shop ) {
			/* translators: %s: value of the attribute shop */
			return $this->editor_note( sprintf( __( 'affilinode: shop="%s" is not a shop ID of your affilinode account (affilinode dashboard → Banners or Partner programs).', 'affilinode' ), sanitize_text_field( $shop_raw ) ) );
		}
		$network_raw = trim( (string) $a['network'] );
		$network     = Banners::network( $network_raw );
		$format      = Banners::format( (string) $a['format'] );
		if ( ( '' !== $network_raw && '' === $network ) || null === $format ) {
			/* translators: 1: value of the attribute network, 2: value of the attribute format */
			return $this->editor_note( sprintf( __( 'affilinode: network="%1$s" or format="%2$s" is not valid (networks: adcell, webgains, awin, tradedoubler, ebay, cj, other; formats: e.g. 300x250, horizontal, vertical, square).', 'affilinode' ), sanitize_text_field( $network_raw ), sanitize_text_field( (string) $a['format'] ) ) );
		}
		$query  = Banners::query(
			array(
				'ids'     => $ids['ids'],
				'shop'    => $shop,
				'program' => Banners::program( (string) $a['program'] ),
				'network' => $network,
			)
		);
		$result = $this->repository->banners( $query, $scope['locale'], $scope['country'] );
		if ( null === $result['data'] ) {
			if ( '' !== $result['message'] ) {
				/* translators: %s: message of the affilinode API */
				return $this->editor_note( sprintf( __( 'affilinode: the banner could not be loaded: %s', 'affilinode' ), $result['message'] ) );
			}
			$this->shortcodes->mark_failed( $result['error'] );
			return $result['error'] ? $this->editor_note( __( 'affilinode: the banner could not be loaded (API unreachable or not configured).', 'affilinode' ) ) : '';
		}
		$max    = Banners::max_width( (string) $a['max_width'] );
		$chosen = Banners::choose( $result['data'], $format, $max, Amp::is_request() );
		if ( null === $chosen ) {
			return $this->editor_note( __( 'affilinode: there is no current banner in a suitable format for this selection (affilinode dashboard → Banners).', 'affilinode' ) );
		}
		$ctx = $this->ctx( $scope, Banners::KIND );
		return $this->renderer()->render(
			'banner',
			array(
				'banner' => $chosen + array(
					'label'   => Banners::label( (string) $a['label'], (array) $ctx['texts'] ),
					'consent' => Banners::consent( (string) $a['consent'] ),
				),
				'ctx'    => $ctx,
			)
		);
	}
}
