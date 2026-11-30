<?php
/**
 * Platzhalter mit reservierter Höhe für den Ajax-Modus (kein Layout-Shift).
 *
 * @var string $kind    box|horizontal|compact|card|grid|rows|offers|compare|button|history
 * @var int    $rows    Zeilen/Einträge (Preisvergleich, Listen).
 * @var int    $columns Spalten (Grid).
 * @var string $scheme  Farbschema.
 * @package AffiliateCentral
 */

defined( 'ABSPATH' ) || exit;

$acp_label = __( 'Loading product data …', 'affilinode' );

if ( 'button' === $kind ) : ?>
	<span class="acp acp--skel acp--<?php echo esc_attr( $scheme ); ?>"><span class="acp-skel acp-skel--button"><span class="acp-sr"><?php echo esc_html( $acp_label ); ?></span></span></span>
	<?php
	return;
endif;

$acp_count = match ( $kind ) {
	'grid'   => max( 1, min( 12, $rows > 1 ? $rows : (int) $columns ) ),
	'rows'   => max( 1, min( 10, $rows > 1 ? $rows : 3 ) ),
	'offers' => max( 1, $rows ),
	default  => 1,
};
?>
<div class="acp acp--skel acp--<?php echo esc_attr( $scheme ); ?>">
	<div class="acp-skel acp-skel--<?php echo esc_attr( $kind ); ?>" style="--acp-cols:<?php echo (int) $columns; ?>">
		<span class="acp-sr"><?php echo esc_html( $acp_label ); ?></span>
		<?php for ( $acp_i = 0; $acp_i < $acp_count; $acp_i++ ) : ?>
			<div class="acp-skel__item" aria-hidden="true">
				<span class="acp-skel__media"></span>
				<span class="acp-skel__lines"><span></span><span></span><span></span></span>
				<span class="acp-skel__btn"></span>
			</div>
		<?php endfor; ?>
	</div>
</div>
