<?php
/**
 * Highlights als Häkchen-Liste.
 *
 * @var array $product Produkt.
 * @var int   $limit   Maximale Anzahl (0 = alle).
 * @package AffiliateCentral
 */

use AffiliateCentral\View;

defined( 'ABSPATH' ) || exit;

$acp_list = empty( $limit ) ? $product['highlights'] : array_slice( $product['highlights'], 0, (int) $limit );
if ( ! $acp_list ) {
	return;
}
?>
<ul class="acp-list acp-list--pro acp-highlights">
	<?php foreach ( $acp_list as $acp_entry ) : ?>
		<li><?php echo wp_kses( View::icon( 'check' ), View::allowed_html() ); ?><span><?php echo esc_html( $acp_entry ); ?></span></li>
	<?php endforeach; ?>
</ul>
