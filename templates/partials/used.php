<?php
/**
 * Gebrauchte und aufbereitete Angebote (Reiter „Gebraucht“ im Preisvergleich, docs/gebraucht-refurbished.md).
 *
 * Getrennt von der Neuware: nie Bestpreis, keine Ersparnis, keine Preissignale. Jede Zeile nennt den Zustand
 * (Gebraucht, Generalüberholt, Open Box, B-Ware …); die Preise tragen den gleichen Preisstand wie alle Angebote.
 *
 * Im Theme überschreibbar: {theme}/affilinode/partials/used.php
 *
 * @var array $item Anzeige-Modell (item['used']).
 * @var array $ctx  Darstellungskontext.
 * @package AffiliateCentral
 */

use AffiliateCentral\View;

defined( 'ABSPATH' ) || exit;

$acp_used = array_slice( (array) ( $item['used'] ?? array() ), 0, max( 1, (int) ( $ctx['limit'] ?? 5 ) ) );
if ( ! $acp_used ) {
	return;
}
?>
<p class="acp-ebay__note"><?php esc_html_e( 'Used and refurbished items: please check condition, warranty and returns with the seller. These prices do not count towards the new price.', 'affilinode' ); ?></p>
<ul class="acp-ebay__list">
	<?php foreach ( $acp_used as $acp_i => $acp_offer ) : ?>
		<?php $acp_name = '' !== trim( (string) $acp_offer['title'] ) ? (string) $acp_offer['title'] : (string) $item['product']['title']; ?>
		<li class="acp-ebay__row">
			<span class="acp-ebay__name" title="<?php echo esc_attr( $acp_name ); ?>"><?php echo esc_html( $acp_offer['shop']['name'] ); ?>: <?php echo esc_html( $acp_name ); ?> <span class="acp-cond"><?php echo esc_html( View::condition( $acp_offer ) ); ?></span></span>
			<span class="acp-ebay__price" data-acp-price><?php echo esc_html( $acp_offer['price']['formatted'] ); ?><span class="acp-ast" aria-hidden="true">*</span> <?php echo wp_kses( View::price_age( $acp_offer, $ctx ), View::allowed_html() ); ?></span>
			<a class="acp-btn acp-btn--sm acp-btn--soft"<?php View::print_attrs( View::link_attr_list( $acp_offer, array( 'position' => $acp_i + 1 ) + $ctx, $item ) ); ?>><span><?php esc_html_e( 'View offer', 'affilinode' ); ?><span class="acp-sr"> <?php /* translators: %s: shop name */ echo esc_html( sprintf( __( 'at %s', 'affilinode' ), $acp_offer['shop']['name'] ) ); ?></span></span></a>
		</li>
	<?php endforeach; ?>
</ul>
