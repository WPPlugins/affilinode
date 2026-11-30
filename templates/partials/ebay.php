<?php
/**
 * eBay-Angebote als eigener, beschrifteter Block (#83).
 *
 * Das eBay API License Agreement (8.1(b)) verbietet, eBay-Inhalte mit Angeboten anderer Shops zu mischen: Die
 * Angebote stehen deshalb nie im Preisvergleich, zählen nicht für den Bestpreis und tragen keine Preissignale.
 * Gezeigt werden nur Angebote, die höchstens 6 Stunden alt sind (Presenter::ebay_offers).
 *
 * Im Theme überschreibbar: {theme}/affilinode/partials/ebay.php
 *
 * @var array $item Anzeige-Modell (item['ebay']).
 * @var array $ctx  Darstellungskontext.
 * @package AffiliateCentral
 */

use AffiliateCentral\View;

defined( 'ABSPATH' ) || exit;

$acp_ebay = (array) ( $item['ebay'] ?? array() );
if ( ! $acp_ebay ) {
	return;
}
$acp_ebay_note = View::price_note( $acp_ebay, '%s' );
?>
<section class="acp-ebay" aria-label="<?php esc_attr_e( 'Offers on eBay', 'affilinode' ); ?>">
	<p class="acp-ebay__title"><?php esc_html_e( 'On eBay', 'affilinode' ); ?></p>
	<ul class="acp-ebay__list">
		<?php foreach ( $acp_ebay as $acp_i => $acp_offer ) : ?>
			<?php $acp_name = '' !== trim( (string) $acp_offer['title'] ) ? (string) $acp_offer['title'] : (string) $acp_offer['shop']['name']; ?>
			<li class="acp-ebay__row">
				<span class="acp-ebay__name" title="<?php echo esc_attr( $acp_name ); ?>"><?php echo esc_html( $acp_name ); ?><?php if ( 'new' !== $acp_offer['condition'] ) : ?> <span class="acp-cond"><?php echo esc_html( View::condition( $acp_offer ) ); ?></span><?php endif; ?></span>
				<span class="acp-ebay__price"><?php echo esc_html( $acp_offer['price']['formatted'] ); ?><span class="acp-ast" aria-hidden="true">*</span></span>
				<a class="acp-btn acp-btn--sm acp-btn--soft"<?php View::print_attrs( View::link_attr_list( $acp_offer, array( 'position' => $acp_i + 1 ) + $ctx, $item ) ); ?>><span><?php esc_html_e( 'View on eBay', 'affilinode' ); ?></span></a>
			</li>
		<?php endforeach; ?>
	</ul>
	<?php if ( '' !== $acp_ebay_note ) : ?>
		<?php /* translators: %s: date and time of the price check */ ?>
		<p class="acp-ebay__note"><?php echo esc_html( sprintf( __( 'Offers from eBay sellers, shown separately from the price comparison. As of %s.', 'affilinode' ), $acp_ebay_note ) ); ?></p>
	<?php endif; ?>
</section>
