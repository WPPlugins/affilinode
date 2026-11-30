<?php
/**
 * Gutscheine [affilinode_coupons] (#115) – auch unter der Produktbox.
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral\Boxes;

use AffiliateCentral\Coupons;
use AffiliateCentral\Shortcodes;
use AffiliateCentral\View;

defined( 'ABSPATH' ) || exit;

final class CouponsBox extends Box {

	/**
	 * Gutschein-Box (#115, Coupons.php): Gutscheine und Aktionen der Händler aus den Netzwerken (bzw. eigene des Kontos)
	 * über GET /v1/coupons – nach Shop, Händler, Produkt und Art, kurz gecacht. Ohne Treffer sehen nur Redakteure einen
	 * Hinweis; Besucher sehen nichts (keine leere Box).
	 *
	 * @param array $a     Attribute.
	 * @param array $scope I18n::scope().
	 */
	public function render( array $a, array $scope ): string {
		$shop_raw = trim( (string) $a['shop'] );
		$shop     = Coupons::shop( $shop_raw );
		if ( '' !== $shop_raw && '' === $shop ) {
			/* translators: %s: value of the attribute shop */
			return $this->editor_note( sprintf( __( 'affilinode: shop="%s" is not a shop ID of your affilinode account (affilinode dashboard → Vouchers or Partner programs).', 'affilinode' ), sanitize_text_field( $shop_raw ) ) );
		}
		$product = Shortcodes::ids( (string) $a['product'] )[0] ?? '';
		$query   = Coupons::query(
			array(
				'shop'     => $shop,
				'merchant' => Coupons::merchant( (string) $a['merchant'] ),
				'product'  => $product,
				'kinds'    => Coupons::kinds( (string) $a['kind'] ),
				'limit'    => Coupons::limit( (string) $a['limit'] ),
			)
		);
		$result = $this->repository->coupons( $query, $scope['locale'], $scope['country'] );
		if ( null === $result['data'] ) {
			if ( '' !== $result['message'] ) {
				/* translators: %s: message of the affilinode API */
				return $this->editor_note( sprintf( __( 'affilinode: the vouchers could not be loaded: %s', 'affilinode' ), $result['message'] ) );
			}
			$this->shortcodes->mark_failed( $result['error'] );
			return $result['error'] ? $this->editor_note( __( 'affilinode: the vouchers could not be loaded (API unreachable or not configured).', 'affilinode' ) ) : '';
		}
		$html = $this->html( $result['data'], $a, $scope, false, '' );
		if ( '' === $html ) {
			return $this->editor_note( __( 'affilinode: there are no current vouchers for this selection – the networks deliver them every 6 hours (affilinode dashboard → Vouchers).', 'affilinode' ) );
		}
		return $html;
	}

	/**
	 * Gutscheine unter der Produktbox (coupons="1" bzw. Einstellung): beim Shop des besten Angebots (Ein-Händler-Shops),
	 * sonst bei allen Händlern mit einem Angebot des Produkts – höchstens Coupons::LIMIT['box']. Ohne Gutscheine oder
	 * bei einem API-Fehler bleibt es still; die Box selbst steht.
	 *
	 * @param array $item  Anzeige-Modell der Produktbox.
	 * @param array $scope I18n::scope().
	 */
	public function below( array $item, array $scope ): string {
		$best = is_array( $item['best'] ?? null ) ? $item['best'] : null;
		$type = (string) ( $best['shop']['type'] ?? '' );
		// Netzwerke mit vielen Händlern je Shop (CJ, Tradedoubler) und Amazon/eBay: über das Produkt statt den Shop
		$by_shop = null !== $best && '' !== (string) ( $best['shop']['id'] ?? '' ) && ! in_array( $type, array( 'amazon', 'ebay', 'cj', 'tradedoubler' ), true );
		$query   = Coupons::query(
			array(
				'shop'    => $by_shop ? (string) $best['shop']['id'] : '',
				'product' => $by_shop ? '' : (string) ( $item['product']['id'] ?? '' ),
				'limit'   => Coupons::LIMIT['box'],
			)
		);
		if ( ! isset( $query['shop'] ) && ! isset( $query['product'] ) ) {
			return '';
		}
		$result = $this->repository->coupons( $query, $scope['locale'], $scope['country'] );
		if ( ! is_array( $result['data'] ) ) {
			return '';
		}
		return $this->html( $result['data'], array( 'heading' => '3' ), $scope, true, $by_shop ? View::shop_name( $best ) : '' );
	}

	/**
	 * Karten samt Überschrift; '' ohne zeigbare Gutscheine.
	 *
	 * @param array  $data     publicCouponsResponse.
	 * @param array  $a        Attribute (title, heading).
	 * @param array  $scope    I18n::scope().
	 * @param bool   $below    Unter der Produktbox (Überschrift „Gutscheine für …“, eine Ebene tiefer).
	 * @param string $merchant Händler für die Überschrift unter der Box.
	 */
	private function html( array $data, array $a, array $scope, bool $below, string $merchant ): string {
		$cards = Coupons::cards( $data );
		if ( ! $cards ) {
			return '';
		}
		$custom = trim( sanitize_text_field( (string) ( $a['title'] ?? '' ) ) );
		// Box-Art der Links (Awin clickref4, Klickstatistik), auch unter der Produktbox
		return $this->shortcodes->in_kind(
			Coupons::KIND,
			fn(): string => $this->renderer()->render(
				'coupons',
				array(
					'coupons' => array(
						'cards'      => $cards,
						'title'      => Coupons::heading( $below ? '' : $custom, $merchant ),
						'show_title' => $below || '0' !== $custom,
					),
					'heading' => $below || '3' === trim( (string) ( $a['heading'] ?? '' ) ) ? 3 : 2,
					'ctx'     => $this->ctx( $scope, Coupons::KIND ),
				)
			)
		);
	}
}
