<?php
/**
 * Produktbox [affilinode_product]: Box, Karte, waagerechte Box und kompakte Zeile – auf Wunsch mit Ersatzteilen,
 * „Auf einen Blick“, Alternativen, Gutscheinen, Packungsgrößen und „Wieder verfügbar“ darunter.
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral\Boxes;

use AffiliateCentral\Alternatives;
use AffiliateCentral\Amp;
use AffiliateCentral\Coupons;
use AffiliateCentral\Glance;
use AffiliateCentral\Packs;
use AffiliateCentral\Presenter;
use AffiliateCentral\Settings;
use AffiliateCentral\Shortcodes;

defined( 'ABSPATH' ) || exit;

final class ProductBox extends Box {

	/**
	 * @param array $a     Attribute.
	 * @param array $scope I18n::scope().
	 */
	public function render( array $a, array $scope ): string {
		$presenter = $this->presenter( $a );
		$ids       = array_slice( Shortcodes::ids_from( $a, 'id' ), 0, 1 );
		[ $items, $missing, $error ] = $this->items( $ids, $scope, $presenter, false );
		if ( ! $items ) {
			return $this->missing( $missing, $error );
		}
		$template = in_array( $a['template'], array( 'box', 'compact', 'card', 'horizontal' ), true ) ? $a['template'] : 'box';
		$item     = $items[0]['item'];
		// Nicht verfügbar und kein verfügbarer Ersatz (Presenter::item() hat ihn schon eingesetzt): ausblenden (#69).
		// Die große Box zeigt auch eBay-Angebote – mit ihnen ist sie nicht leer.
		if ( Shortcodes::hide_unavailable( 'affilinode_product', $a, (bool) Settings::get( 'hide_unavailable' ) ) && ! Shortcodes::available( $item, 'box' === $template ) ) {
			return $this->hidden_note( $item );
		}
		Shortcodes::schema( $items );
		// Eigener Titel für genau diese Box
		$custom = trim( sanitize_text_field( (string) ( $a['title'] ?? '' ) ) );
		if ( '' !== $custom ) {
			$item['product']['title'] = $custom;
		}
		// Testnote im Kopf der Box (rating="1")
		if ( Shortcodes::flag( (string) ( $a['rating'] ?? '' ) ) ) {
			$item['review'] = $this->review_for( $item, $ids, true );
		}
		$ctx      = $this->ctx(
			$scope,
			$template,
			array(
				'thumbs'   => '0' !== $a['thumbs'],
				// Varianten-Wähler nur auf Wunsch: bestehende Boxen sollen sich nicht plötzlich ändern (#42). Bei einem
				// Modellprodukt (docs/modellprodukte.md) ist er der Zweck des Produkts und steht von selbst da –
				// variants="0" schaltet ihn ab.
				'variants' => $this->variants_on( (string) $a['variants'], $item ),
				// „Mehr erfahren“ (langer Text, Vor- und Nachteile) – auf der Produktseite stehen sie darunter.
				'more'     => '0' !== (string) $a['more'],
			)
		);
		// Ersatzteile in der Box – ebenfalls nur auf Wunsch (zwei zusätzliche, gecachte API-Aufrufe).
		if ( in_array( strtolower( (string) $a['spare_parts'] ), array( '1', 'true', 'yes', 'ja' ), true ) ) {
			$ctx['spares'] = $this->box( SparePartsBox::class )->for_box( $ids[0] ?? '', $scope );
		}
		// Packungsgrößen (#121): Hinweis auf den günstigeren Stückpreis im Pack (packs="hint|tabs" bzw. Einstellung)
		$ctx['pack_hint'] = $this->box( PacksBox::class )->hint( $item, (string) ( $a['packs'] ?? '' ) );
		$ctx      = $this->with_disclaimer( $ctx, array( $item['shown'] ?? $item['best'] ) );

		$html = $this->renderer()->render(
			'product-' . $template,
			array(
				'item' => $item,
				'ctx'  => $ctx,
			)
		);
		// „Auf einen Blick“ unter der Box (#110) – auf Wunsch bzw. laut Einstellung, nicht bei der Zeile im Fließtext
		if ( 'compact' !== $template && Glance::in_box( (string) ( $a['glance'] ?? '' ), (bool) Settings::get( 'box_glance' ) ) ) {
			$html .= $this->box( GlanceBox::class )->below( $ids[0] ?? '', $a, $scope );
		}
		// Alternativen unter der Box (#108) – auf Wunsch bzw. laut Einstellung, nicht bei der Zeile im Fließtext
		if ( 'compact' !== $template && Alternatives::in_box( (string) ( $a['alternatives'] ?? '' ), (bool) Settings::get( 'box_alternatives' ) ) ) {
			$html .= $this->box( AlternativesBox::class )->below( $ids[0] ?? '', $a, $scope );
		}
		// Gutscheine der Händler unter der Box (#115) – auf Wunsch bzw. laut Einstellung (Standard aus)
		if ( 'compact' !== $template && Coupons::in_box( (string) ( $a['coupons'] ?? '' ), (bool) Settings::get( 'box_coupons' ) ) ) {
			$html .= $this->box( CouponsBox::class )->below( $item, $scope );
		}
		// Packungsgrößen unter der Box (#121) – auf Wunsch bzw. laut Einstellung (Standard aus), nur mit Mehrstück-Angeboten
		if ( 'compact' !== $template && Packs::in_box( (string) ( $a['packs_box'] ?? '' ), (bool) Settings::get( 'box_packs' ) ) ) {
			$html .= $this->box( PacksBox::class )->html( $item, Shortcodes::defaults( 'affilinode_packs' ), $scope, true );
		}
		// Downloads (Datenblatt, Anleitung, Energielabel) als Links zur Quelle – nur auf Wunsch (docs="1"), ohne eigenes CSS
		if ( 'compact' !== $template && Shortcodes::flag( (string) ( $a['docs'] ?? '' ) ) ) {
			$html .= $this->renderer()->capture( 'partials/docs', array( 'documents' => (array) ( $item['product']['documents'] ?? array() ) ) );
		}
		// „Auch gebraucht ab …“ unter dem Neupreis (Gebrauchtes ist nie der Preis des Produkts)
		if ( 'compact' !== $template && ! empty( $item['used'] ) ) {
			/* translators: %s: lowest total price of the used offers */
			$html .= '<p class="acp-ebay__note">' . esc_html( sprintf( __( 'Also available used from %s', 'affilinode' ), $item['used'][0]['total']['formatted'] ) ) . '</p>';
		}
		// Preisvergleich im Dialog (popup="1", Standard aus): Knopf in der Box, der Dialog zeigt den Preisvergleich mit Reitern
		// je Packungsgröße. Natives <dialog>: Tastaturbedienung, Fokusfalle und Esc kommen vom Browser.
		if ( 'compact' !== $template && Shortcodes::flag( (string) ( $a['popup'] ?? '' ) ) && ! empty( $item['purchasable'] ) && ! Amp::is_request() ) {
			$html .= $this->popup( $ids[0] ?? '', $scope );
		}
		// „Wieder verfügbar“ unter der Box (#129) – nur auf Wunsch (stock_alert="1"), nur solange nicht lieferbar
		if ( 'compact' !== $template && Shortcodes::flag( (string) ( $a['stock_alert'] ?? '' ) ) ) {
			$html .= $this->box( StockAlertBox::class )->render( array( 'id' => $ids[0] ?? '' ) + Shortcodes::defaults( 'affilinode_stock_alert' ), $scope, true );
		}
		return $html;
	}

	/**
	 * Knopf „Alle Preise vergleichen“ mit Dialog (natives <dialog>, modal).
	 *
	 * @param string $id    Produkt-ID.
	 * @param array  $scope I18n::scope().
	 */
	private function popup( string $id, array $scope ): string {
		$inner = $this->box( OffersBox::class )->render( array( 'id' => $id, 'limit' => '10', 'packs' => 'tabs' ) + Shortcodes::defaults( 'affilinode_offers' ), $scope );
		if ( '' === trim( $inner ) ) {
			return '';
		}
		// Stile nur, wenn der Dialog auch ausgegeben wird (popup.css)
		if ( function_exists( 'wp_enqueue_style' ) ) {
			wp_enqueue_style( 'affilinode-popup' );
			wp_enqueue_script( 'affilinode-popup' );
		}
		return '<div class="acp-popup"><button type="button" class="acp-popup-open">'
			. esc_html__( 'Compare all prices', 'affilinode' ) . '</button>'
			. '<dialog class="acp-popup-dialog" aria-label="' . esc_attr__( 'Price comparison', 'affilinode' ) . '">'
			. $inner
			. '<form method="dialog"><button type="submit" class="acp-popup-close">' . esc_html__( 'Close', 'affilinode' ) . '</button></form></dialog></div>';
	}

	/**
	 * Varianten-Wähler an? Ausdrücklich per variants="1"; bei einem Modellprodukt auch ohne Angabe, außer mit
	 * variants="0" (aus). Bei Elternprodukten ohne Modell bleibt er aus, solange er nicht verlangt wird.
	 *
	 * @param string $flag Wert des Attributs variants.
	 * @param array  $item Anzeige-Modell.
	 */
	private function variants_on( string $flag, array $item ): bool {
		$flag = strtolower( trim( $flag ) );
		if ( in_array( $flag, array( '1', 'true', 'yes', 'ja', 'on' ), true ) ) {
			return true;
		}
		if ( in_array( $flag, array( '0', 'false', 'no', 'nein', 'off' ), true ) ) {
			return false;
		}
		return Presenter::is_model( (array) $item['product'] );
	}
}
