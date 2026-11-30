<?php
/**
 * Preis mit Streichpreis und Ersparnis, darunter ggf. „Preis aktualisiert vor …“ (#125). Bei veraltetem Preis
 * (Maximalalter überschritten) keine Ausgabe; data-acp-price: diesen Teil blendet price-age.js aus, wenn der Preis im
 * Browser (Seiten-Cache) zu alt wird.
 *
 * @var array|null $offer Angebot.
 * @package AffiliateCentral
 */

use AffiliateCentral\View;

defined( 'ABSPATH' ) || exit;

// ctx.hide_prices: Der Produktberater kann Preise abschalten (Ergebnis nur mit Produkt, Begründung und Knopf zum Angebot)
if ( empty( $offer ) || ! empty( $offer['_stale'] ) || ! empty( $ctx['hide_prices'] ) ) {
	return;
}
?>
<span class="acp-prices" data-acp-price>
	<?php if ( ! empty( $offer['_from'] ) ) : ?>
		<?php /* Modellprodukt: niedrigster Preis über alle Varianten (docs/modellprodukte.md) */ ?>
		<small class="acp-from"><?php esc_html_e( 'from', 'affilinode' ); ?></small>
	<?php endif; ?>
	<span class="acp-price"><?php echo esc_html( $offer['price']['formatted'] ); ?></span>
	<?php if ( ! empty( $offer['_savings'] ) ) : ?>
		<s class="acp-old"><span class="acp-sr"><?php esc_html_e( 'instead of', 'affilinode' ); ?> </span><?php echo esc_html( $offer['oldPrice']['formatted'] ); ?></s>
		<?php echo wp_kses( View::savings( $offer ), View::allowed_html() ); ?>
	<?php endif; ?>
	<?php if ( (int) ( $offer['packQuantity'] ?? 1 ) > 1 && ! empty( $offer['unitPrice']['formatted'] ) ) : ?>
		<?php /* translators: 1: number of pieces, 2: price per piece */ ?>
		<span class="acp-pack"><?php echo esc_html( sprintf( __( '%1$s pieces · %2$s each', 'affilinode' ), number_format_i18n( (int) $offer['packQuantity'] ), $offer['unitPrice']['formatted'] ) ); ?></span>
	<?php endif; ?>
	<?php echo wp_kses( View::price_signal( $offer, $ctx ?? array() ), View::allowed_html() ); ?>
	<?php echo wp_kses( View::price_age( $offer, $ctx ?? array() ), View::allowed_html() ); ?>
</span>
