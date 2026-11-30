<?php
/**
 * Siegel und Zertifikate – [affilinode_seals id="…"].
 *
 * Prüfzeichen und Umweltsiegel des Produkts nach Gruppen, je Siegel mit kurzer Erklärung; darunter die Quellen mit
 * Nennungspflicht oder Lizenz (https-Links). Keine Angebote.
 *
 * Überschreibbar im Theme: {theme}/affilinode/seals.php
 *
 * @var array                      $facts    Modell (Boxes\SealsBox): title, show_title, level, lead, groups, sources, note.
 * @var array                      $ctx      Darstellungskontext.
 * @var \AffiliateCentral\Renderer $renderer Renderer.
 * @package AffiliateCentral
 */

use AffiliateCentral\View;

defined( 'ABSPATH' ) || exit;

$acp_uid = View::uid( 'acp-sl' );
?>
<section class="acp-fact acp-fact--seals"<?php echo ! empty( $facts['show_title'] ) ? ' aria-labelledby="' . esc_attr( $acp_uid ) . '"' : ' aria-label="' . esc_attr( (string) $facts['title'] ) . '"'; ?>>
	<?php $renderer->part( 'partials/fact-head', array( 'head' => array( 'uid' => $acp_uid ) + $facts ) ); ?>
	<?php foreach ( $facts['groups'] as $acp_group ) : ?>
		<div class="acp-fact__block">
			<?php if ( '' !== $acp_group['label'] ) : ?>
				<p class="acp-fact__sub"><?php echo esc_html( (string) $acp_group['label'] ); ?></p>
			<?php endif; ?>
			<ul class="acp-fact__seals" role="list">
				<?php foreach ( $acp_group['seals'] as $acp_seal ) : ?>
					<li class="acp-fact__seal">
						<strong><?php echo esc_html( (string) $acp_seal['label'] ); ?></strong>
						<?php if ( '' !== $acp_seal['text'] ) : ?>
							<span><?php echo esc_html( (string) $acp_seal['text'] ); ?></span>
						<?php endif; ?>
					</li>
				<?php endforeach; ?>
			</ul>
		</div>
	<?php endforeach; ?>
	<?php foreach ( $facts['sources'] as $acp_source ) : ?>
		<p class="acp-fact__note">
			<?php if ( '' !== $acp_source['url'] ) : ?>
				<a href="<?php echo esc_url( (string) $acp_source['url'], array( 'https' ) ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( (string) $acp_source['text'] ); ?><span class="acp-sr"> <?php esc_html_e( '(opens in a new tab)', 'affilinode' ); ?></span></a>
			<?php else : ?>
				<?php echo esc_html( (string) $acp_source['text'] ); ?>
			<?php endif; ?>
			<?php if ( '' !== $acp_source['license'] ) : ?>
				(<?php echo esc_html( (string) $acp_source['license'] ); ?>)
			<?php endif; ?>
		</p>
	<?php endforeach; ?>
	<?php if ( '' !== $facts['note'] ) : ?>
		<p class="acp-fact__note"><?php echo esc_html( (string) $facts['note'] ); ?></p>
	<?php endif; ?>
</section>
