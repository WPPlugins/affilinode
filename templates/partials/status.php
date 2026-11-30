<?php
/**
 * Nicht-verfügbar-Darstellung (ohne Kauf-CTA).
 *
 * Gibt es für das Produkt „Amazon (nur Link)“ (item['link_offers']), steht statt des Hinweises der Knopf
 * „Bei Amazon ansehen“ – ohne Preis (partials/link-only).
 *
 * @var array $item    Anzeige-Modell.
 * @var array $ctx     Darstellungskontext (für den Link).
 * @var bool  $compact Nur Label ohne Erklärtext.
 * @package AffiliateCentral
 */

use AffiliateCentral\View;

defined( 'ABSPATH' ) || exit;

if ( ! empty( $item['link_offers'] ) && isset( $renderer ) ) {
	$renderer->part(
		'partials/link-only',
		array(
			'item'  => $item,
			'ctx'   => (array) $ctx,
			'class' => empty( $compact ) ? 'acp-btn--block acp-btn--lg' : 'acp-btn--block',
		)
	);
	return;
}

$acp_text = 'discontinued' === $item['product']['status']
	? __( 'This product has been discontinued and is no longer available from our partner shops.', 'affilinode' )
	: __( 'None of our partner shops currently has this product in stock.', 'affilinode' );
?>
<div class="acp-status">
	<p class="acp-status__label"><?php echo wp_kses( View::icon( 'info' ), View::allowed_html() ); ?><span><?php echo esc_html( (string) $item['status_label'] ); ?></span></p>
	<?php if ( empty( $compact ) ) : ?>
		<p class="acp-status__text"><?php echo esc_html( $acp_text ); ?></p>
	<?php endif; ?>
</div>
