<?php
/**
 * „Darum passt es“ – Begründungen des Produktberaters (#106) bzw. der Alternativen (#108), „Darum auf diesem Platz“
 * bei „Bester in der Kategorie“ (#109), als Häkchen-Liste in Karten und Zeilen; Abstriche der Alternativen
 * („Abstrich: Ohne NFC“) darunter mit Info-Zeichen statt Häkchen.
 *
 * @var array|null $entry Listeneintrag mit reasons (string[]), optional trade_offs (string[]) und reasons_title
 *                        (Überschrift; '' = keine, fehlt = „Darum passt es“).
 * @package AffiliateCentral
 */

use AffiliateCentral\View;

defined( 'ABSPATH' ) || exit;

$acp_clean   = static fn( $list ) => array_values( array_filter( (array) $list, static fn( $r ) => is_string( $r ) && '' !== trim( $r ) ) );
$acp_reasons = $acp_clean( $entry['reasons'] ?? array() );
$acp_trade   = $acp_clean( $entry['trade_offs'] ?? array() );
if ( ! $acp_reasons && ! $acp_trade ) {
	return;
}
$acp_reasons_title = isset( $entry['reasons_title'] ) ? (string) $entry['reasons_title'] : __( 'Why it fits', 'affilinode' );
?>
<div class="acp-reasons-box">
	<?php if ( '' !== $acp_reasons_title ) : ?>
		<p class="acp-reasons__title"><?php echo esc_html( $acp_reasons_title ); ?></p>
	<?php endif; ?>
	<ul class="acp-reasons">
		<?php foreach ( $acp_reasons as $acp_reason ) : ?>
			<li><?php echo wp_kses( View::icon( 'check' ), View::allowed_html() ); ?><span><?php echo esc_html( $acp_reason ); ?></span></li>
		<?php endforeach; ?>
		<?php foreach ( $acp_trade as $acp_reason ) : ?>
			<li class="acp-reasons__trade"><?php echo wp_kses( View::icon( 'info' ), View::allowed_html() ); ?><span><?php echo esc_html( $acp_reason ); ?></span></li>
		<?php endforeach; ?>
	</ul>
</div>
