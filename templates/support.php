<?php
/**
 * „Bis wann gibt es Updates?“ – [affilinode_support id="…"].
 *
 * Je Zusage des Herstellers eine Plakette (vorbei, läuft bald aus, zeitlich begrenzt, lange zugesagt) und ein Satz mit
 * Restzeit und Datum. Die Stufe steht als Text da, nicht nur als Farbe; „vorbei“ und „läuft bald aus“ sind zusätzlich als
 * Hinweis (role="note") gekennzeichnet. Keine Angebote, keine Links.
 *
 * Überschreibbar im Theme: {theme}/affilinode/support.php
 *
 * @var array                      $facts    Modell (Boxes\SupportBox): title, show_title, level, lead, items, last, note.
 * @var array                      $ctx      Darstellungskontext.
 * @var \AffiliateCentral\Renderer $renderer Renderer.
 * @package AffiliateCentral
 */

use AffiliateCentral\View;

defined( 'ABSPATH' ) || exit;

$acp_uid = View::uid( 'acp-sp' );
?>
<section class="acp-fact acp-fact--support"<?php echo ! empty( $facts['show_title'] ) ? ' aria-labelledby="' . esc_attr( $acp_uid ) . '"' : ' aria-label="' . esc_attr( (string) $facts['title'] ) . '"'; ?>>
	<?php $renderer->part( 'partials/fact-head', array( 'head' => array( 'uid' => $acp_uid ) + $facts ) ); ?>
	<ul class="acp-fact__stages" role="list">
		<?php foreach ( $facts['items'] as $acp_item ) : ?>
			<li class="acp-fact__stage acp-fact__stage--<?php echo esc_attr( (string) $acp_item['stage'] ); ?>">
				<p class="acp-fact__stage-head">
					<span class="acp-fact__badge"><?php echo esc_html( (string) $acp_item['badge'] ); ?></span>
					<strong><?php echo esc_html( (string) $acp_item['label'] ); ?></strong>
				</p>
				<p class="acp-fact__stage-text"<?php echo ! empty( $acp_item['warn'] ) ? ' role="note"' : ''; ?>><?php echo esc_html( (string) $acp_item['sentence'] ); ?></p>
			</li>
		<?php endforeach; ?>
	</ul>
	<?php if ( '' !== $facts['last'] ) : ?>
		<p class="acp-fact__note"><?php echo esc_html( (string) $facts['last'] ); ?></p>
	<?php endif; ?>
	<?php if ( '' !== $facts['note'] ) : ?>
		<p class="acp-fact__note"><?php echo esc_html( (string) $facts['note'] ); ?></p>
	<?php endif; ?>
</section>
