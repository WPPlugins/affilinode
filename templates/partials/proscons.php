<?php
/**
 * Vorteile und Nachteile.
 *
 * @var array|null $pros_cons {pros: string[], cons: string[]}.
 * @package AffiliateCentral
 */

use AffiliateCentral\View;

defined( 'ABSPATH' ) || exit;

$acp_lists = array(
	'pro' => array( __( 'Pros', 'affilinode' ), 'check', array_filter( (array) ( $pros_cons['pros'] ?? array() ), 'is_string' ) ),
	'con' => array( __( 'Cons', 'affilinode' ), 'cross', array_filter( (array) ( $pros_cons['cons'] ?? array() ), 'is_string' ) ),
);
if ( ! $acp_lists['pro'][2] && ! $acp_lists['con'][2] ) {
	return;
}
?>
<div class="acp-pc">
	<?php foreach ( $acp_lists as $acp_type => [ $acp_title, $acp_icon, $acp_entries ] ) : ?>
		<?php if ( $acp_entries ) : ?>
			<div class="acp-pc__col">
				<p class="acp-pc__title"><?php echo esc_html( $acp_title ); ?></p>
				<ul class="acp-list acp-list--<?php echo esc_attr( $acp_type ); ?>">
					<?php foreach ( $acp_entries as $acp_entry ) : ?>
						<li><?php echo wp_kses( View::icon( $acp_icon ), View::allowed_html() ); ?><span><?php echo esc_html( $acp_entry ); ?></span></li>
					<?php endforeach; ?>
				</ul>
			</div>
		<?php endif; ?>
	<?php endforeach; ?>
</div>
