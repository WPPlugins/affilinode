<?php
/**
 * Call-to-Action-Link zu einem Angebot.
 *
 * @var array  $offer Angebot.
 * @var array  $item  Anzeige-Modell (Tracking).
 * @var array  $ctx   Darstellungskontext.
 * @var string $class Zusätzliche Klassen.
 * @var string $label Optionaler eigener Text.
 * @package AffiliateCentral
 */

use AffiliateCentral\View;

defined( 'ABSPATH' ) || exit;

// Button: darf mit der Einstellung „Amazon-Buttons: direkt in den Warenkorb“ in den Warenkorb führen (#80) – dann
// mit eigenem Text („In den Amazon-Warenkorb“) statt eines eigenen Button-Texts
$acp_ctx   = array( 'cart_button' => true ) + (array) $ctx;
$acp_cart  = View::cart_button( $offer, $acp_ctx );
$acp_label = $acp_cart ? '' : (string) ( $label ?? '' );
$acp_text  = '' !== $acp_label && empty( $offer['_stale'] ) ? $acp_label : View::cta_label( $offer, $acp_ctx );
?>
<a class="acp-btn <?php echo esc_attr( $class ?? '' ); ?>"<?php View::print_attrs( View::link_attr_list( $offer, $acp_ctx, $item ?? null ) ); ?>><?php if ( '' !== $acp_label ) : ?><span><?php echo esc_html( $acp_text ); ?></span><?php else : ?><?php echo wp_kses( View::cta_text( $acp_text, $offer, $acp_ctx ), View::allowed_html() ); ?><?php endif; ?><?php echo wp_kses( View::icon( 'arrow' ), View::allowed_html() ); ?></a>
