<?php
/**
 * Werbekennzeichnung, Affiliate-Hinweis, Preisangabe mit Stand und ggf. Amazon-Partnerhinweis.
 *
 * Im Theme überschreibbar: {theme}/affilinode/partials/disclaimer.php
 *
 * @var array<int, array|null> $offers Gezeigte Angebote (Preisstand, Amazon-Erkennung).
 * @var array                  $ctx    Kontext mit texts und disc {mode: full|price|end|none, amazon: bool}.
 * @var bool                   $inline Als Inline-Elemente (Button).
 * @package AffiliateCentral
 */

use AffiliateCentral\View;

defined( 'ABSPATH' ) || exit;

$acp_mode  = (string) ( $ctx['disc']['mode'] ?? 'none' );
$acp_texts = (array) ( $ctx['texts'] ?? array() );
if ( 'none' === $acp_mode ) {
	return;
}
$acp_note   = 'end' === $acp_mode ? '' : View::price_note( array_filter( (array) ( $offers ?? array() ) ), (string) ( $acp_texts['price_note'] ?? '' ) );
// Position „im Preishinweis“ (#125): Datum als <time>, das price-age.js durch das Alter ersetzt
$acp_note_html = '' === $acp_note ? '' : View::price_note_html( array_filter( (array) ( $offers ?? array() ) ), (string) ( $acp_texts['price_note'] ?? '' ), (array) ( $ctx ?? array() ) );
$acp_full   = in_array( $acp_mode, array( 'full', 'end' ), true );
$acp_amazon = $acp_full && ! empty( $ctx['disc']['amazon'] ) && '' !== (string) ( $acp_texts['amazon'] ?? '' );
$acp_el     = empty( $inline ) ? 'p' : 'span';
// Eigener Shop: kein Affiliate-Link – nur Eigenwerbung. Nur eigene Angebote: statt Anzeige-Label und Affiliate-Hinweis;
// gemischt: der Affiliate-Hinweis bleibt, eine Zeile nennt die eigenen Angebote.
$acp_own     = View::own_offers( (array) ( $offers ?? array() ) );
$acp_own_all = $acp_own['all'] && 'end' !== $acp_mode;
$acp_own_mix = $acp_own['some'] && ! $acp_own['all'] && $acp_full;
?>
<<?php echo empty( $inline ) ? 'div' : 'span'; ?> class="acp-disc<?php echo 'end' === $acp_mode ? ' acp-disc--end' : ''; ?><?php echo empty( $inline ) ? '' : ' acp-disc--inline'; ?>">
	<<?php echo esc_html( $acp_el ); ?> class="acp-disc__line">
		<?php if ( 'end' !== $acp_mode ) : ?>
			<span class="acp-ad"><?php echo $acp_own_all ? esc_html__( 'Own advertising', 'affilinode' ) : esc_html( (string) ( $acp_texts['ad_label'] ?? '' ) ); ?></span>
		<?php endif; ?>
		<?php if ( $acp_own_all ) : ?>
			<span><?php esc_html_e( 'Offer from our own shop, not an affiliate link.', 'affilinode' ); ?></span>
			<?php $acp_note = ''; ?>
			<?php if ( '' !== $acp_note_html ) : ?>
				<span><?php echo wp_kses( $acp_note_html, View::allowed_html() ); ?></span>
			<?php endif; ?>
		<?php elseif ( $acp_full && '' !== (string) ( $acp_texts['disclaimer'] ?? '' ) ) : ?>
			<span><?php echo wp_kses( (string) $acp_texts['disclaimer'], View::text_html() ); ?><?php if ( ! empty( $acp_texts['privacy'] ) ) : ?> <a href="<?php echo esc_url( (string) $acp_texts['privacy'] ); ?>"><?php esc_html_e( 'Learn more', 'affilinode' ); ?></a><?php endif; ?></span>
		<?php elseif ( '' !== $acp_note ) : ?>
			<span><?php echo wp_kses( $acp_note_html, View::allowed_html() ); ?></span>
			<?php $acp_note = ''; ?>
		<?php endif; ?>
	</<?php echo esc_html( $acp_el ); ?>>
	<?php if ( '' !== $acp_note ) : ?>
		<<?php echo esc_html( $acp_el ); ?> class="acp-disc__line"><?php echo wp_kses( $acp_note_html, View::allowed_html() ); ?></<?php echo esc_html( $acp_el ); ?>>
	<?php endif; ?>
	<?php if ( $acp_own_mix ) : ?>
		<<?php echo esc_html( $acp_el ); ?> class="acp-disc__line"><?php esc_html_e( 'Offers from our own shop are our own advertising, not affiliate links.', 'affilinode' ); ?></<?php echo esc_html( $acp_el ); ?>>
	<?php endif; ?>
	<?php if ( $acp_amazon ) : ?>
		<<?php echo esc_html( $acp_el ); ?> class="acp-disc__line"><?php echo wp_kses( (string) $acp_texts['amazon'], View::text_html() ); ?></<?php echo esc_html( $acp_el ); ?>>
	<?php endif; ?>
</<?php echo empty( $inline ) ? 'div' : 'span'; ?>>
