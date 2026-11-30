<?php
/**
 * Software-Steckbrief – [affilinode_software id="…"].
 *
 * Aktuelle Version, Stand, Lizenz und Neuerungen in Kürze, dazu Links zur offiziellen Seite, zum Changelog und zum
 * Quellcode des Herstellers (nur https, in neuem Tab). Keine Angebote, keine Affiliate-Links.
 *
 * Überschreibbar im Theme: {theme}/affilinode/software.php
 *
 * @var array                      $facts    Modell (Boxes\SoftwareBox): title, show_title, level, lead, rows, notes,
 *                                           notes_label, links, note.
 * @var array                      $ctx      Darstellungskontext.
 * @var \AffiliateCentral\Renderer $renderer Renderer.
 * @package AffiliateCentral
 */

use AffiliateCentral\View;

defined( 'ABSPATH' ) || exit;

$acp_uid = View::uid( 'acp-sw' );
?>
<section class="acp-fact acp-fact--software"<?php echo ! empty( $facts['show_title'] ) ? ' aria-labelledby="' . esc_attr( $acp_uid ) . '"' : ' aria-label="' . esc_attr( (string) $facts['title'] ) . '"'; ?>>
	<?php $renderer->part( 'partials/fact-head', array( 'head' => array( 'uid' => $acp_uid ) + $facts ) ); ?>
	<?php if ( $facts['rows'] ) : ?>
		<dl class="acp-fact__rows">
			<?php foreach ( $facts['rows'] as $acp_row ) : ?>
				<div class="acp-fact__row">
					<dt><?php echo esc_html( (string) $acp_row['label'] ); ?></dt>
					<dd><?php echo esc_html( (string) $acp_row['value'] ); ?></dd>
				</div>
			<?php endforeach; ?>
		</dl>
	<?php endif; ?>
	<?php if ( '' !== $facts['notes'] ) : ?>
		<div class="acp-fact__block">
			<?php if ( '' !== $facts['notes_label'] ) : ?>
				<p class="acp-fact__sub"><?php echo esc_html( (string) $facts['notes_label'] ); ?></p>
			<?php endif; ?>
			<p><?php echo esc_html( (string) $facts['notes'] ); ?></p>
		</div>
	<?php endif; ?>
	<?php if ( $facts['links'] ) : ?>
		<div class="acp-fact__links">
			<?php foreach ( $facts['links'] as $acp_link ) : ?>
				<a class="acp-btn acp-btn--soft" href="<?php echo esc_url( (string) $acp_link['url'], array( 'https' ) ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( (string) $acp_link['label'] ); ?><span class="acp-sr"> <?php esc_html_e( '(opens in a new tab)', 'affilinode' ); ?></span></a>
			<?php endforeach; ?>
		</div>
	<?php endif; ?>
	<?php if ( '' !== $facts['note'] ) : ?>
		<p class="acp-fact__note"><?php echo esc_html( (string) $facts['note'] ); ?></p>
	<?php endif; ?>
</section>
