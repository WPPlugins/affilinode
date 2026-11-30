<?php
/**
 * CTA-Button inkl. Preis – [affilinode_button id="…" shop="best|amazon|ebay|awin"].
 *
 * Kurzer Affiliate-Hinweis per Sternchen und title; der vollständige Hinweis optional (Einstellung „Hinweis auch bei Buttons“).
 *
 * @var array                      $item     Anzeige-Modell.
 * @var array|null                 $offer    Gewähltes Angebot (null = nicht kaufbar).
 * @var string                     $label    Eigener Button-Text (optional).
 * @var array                      $ctx      Darstellungskontext.
 * @var \AffiliateCentral\Renderer $renderer Renderer.
 * @package AffiliateCentral
 */

use AffiliateCentral\View;

defined( 'ABSPATH' ) || exit;

$acp_hint = trim( wp_strip_all_tags( (string) ( $ctx['texts']['disclaimer'] ?? '' ) ) );
// Mit „Amazon-Buttons: direkt in den Warenkorb“ (#80) führt der Button in den Warenkorb und sagt das selbst
$acp_ctx   = array( 'cart_button' => true ) + (array) $ctx;
$acp_label = $offer && View::cart_button( $offer, $acp_ctx ) ? '' : (string) ( $label ?? '' );
?>
<?php if ( ! empty( $item['marker'] ) ) : ?>
	<span class="acp-note"><?php echo wp_kses( View::icon( 'swap' ), View::allowed_html() ); ?><?php echo esc_html( $item['marker'] ); ?></span>
<?php endif; ?>
<?php if ( $offer && ! empty( $offer['_link_only'] ) ) : ?>
	<?php /* „Amazon (nur Link)“: Knopf ohne Preis; die Kennzeichnung als Anzeige gehört dazu */ ?>
	<a class="acp-btn acp-btn--lg acp-btn--linkonly"<?php View::print_attrs( View::link_attr_list( $offer, $acp_ctx, $item ) ); ?><?php echo '' !== $acp_hint ? ' title="' . esc_attr( $acp_hint ) . '"' : ''; ?><?php View::print_attrs( View::content_attr_list( $item, $ctx ) ); ?>>
		<span><?php echo esc_html( '' !== $acp_label ? $acp_label : View::link_only_label( $offer ) ); ?></span><?php echo wp_kses( View::icon( 'arrow' ), View::allowed_html() ); ?>
	</a>
	<?php if ( ! empty( $ctx['button_disclaimer'] ) ) : ?>
		<?php $renderer->part( 'partials/disclaimer', array( 'offers' => array( $offer ), 'ctx' => $ctx, 'inline' => true ) ); ?>
	<?php else : ?>
		<span class="acp-ad"><?php echo esc_html( (string) ( $ctx['texts']['ad_label'] ?? '' ) ); ?></span>
	<?php endif; ?>
<?php elseif ( $offer ) : ?>
	<a class="acp-btn acp-btn--lg acp-btn--price"<?php View::print_attrs( View::link_attr_list( $offer, $acp_ctx, $item ) ); ?><?php echo '' !== $acp_hint ? ' title="' . esc_attr( $acp_hint ) . '"' : ''; ?><?php View::print_attrs( View::content_attr_list( $item, $ctx ) ); ?>>
		<?php if ( '' !== $acp_label && empty( $offer['_stale'] ) ) : ?><span><?php echo esc_html( $acp_label ); ?></span><?php else : ?><?php echo wp_kses( View::cta_text( View::cta_label( $offer, $acp_ctx ), $offer, $acp_ctx ), View::allowed_html() ); ?><?php endif; ?>
		<?php if ( empty( $offer['_stale'] ) ) : ?>
			<span class="acp-btn__price"><?php echo esc_html( $offer['price']['formatted'] ); ?><?php if ( '' !== $acp_hint ) : ?><span class="acp-ast" aria-hidden="true">*</span><?php endif; ?></span>
		<?php else : ?>
			<?php echo wp_kses( View::icon( 'arrow' ), View::allowed_html() ); ?>
		<?php endif; ?>
	</a>
	<?php if ( ! empty( $ctx['button_disclaimer'] ) ) : ?>
		<?php
		$renderer->part(
			'partials/disclaimer',
			array(
				'offers' => array( $offer ),
				'ctx'    => $ctx,
				'inline' => true,
			)
		);
		?>
	<?php else : ?>
		<span class="acp-ad"><?php echo esc_html( (string) ( $ctx['texts']['ad_label'] ?? '' ) ); ?></span>
		<?php if ( '' !== $acp_hint ) : ?>
			<span class="acp-sr"><?php echo esc_html( $acp_hint ); ?></span>
		<?php endif; ?>
	<?php endif; ?>
<?php else : ?>
	<span class="acp-btn acp-btn--lg acp-btn--disabled"><?php echo wp_kses( View::icon( 'info' ), View::allowed_html() ); ?><span><?php echo esc_html( (string) ( $item['status_label'] ?? __( 'Currently unavailable', 'affilinode' ) ) ); ?></span></span>
<?php endif; ?>
