<?php
/**
 * Hinweis auf ein Ersatzprodukt.
 *
 * @var array $item Anzeige-Modell.
 * @package AffiliateCentral
 */

use AffiliateCentral\View;

defined( 'ABSPATH' ) || exit;

if ( empty( $item['notice'] ) ) {
	return;
}
?>
<p class="acp-notice"><?php echo wp_kses( View::icon( 'swap' ), View::allowed_html() ); ?><span><?php echo esc_html( $item['notice'] ); ?></span></p>
