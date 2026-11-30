<?php
/**
 * „Jetzt kaufen oder warten?“ – [affilinode_buytime id="…"].
 *
 * Einordnung des letzten Preises aus dem eigenen Preisverlauf (ohne Amazon-Preise) in vier Stufen, Lage zwischen
 * niedrigstem und höchstem Preis, Eckwerte, die Herleitung zum Aufklappen, die nächsten Aktionstage und die geschätzten
 * Betriebskosten pro Jahr. Keine Angebote, keine Links; die Box rät nicht zum Kauf (Hinweis darunter).
 *
 * Überschreibbar im Theme: {theme}/affilinode/buytime.php
 *
 * @var array                      $facts    Modell (Boxes\BuytimeBox): title, show_title, level, lead, verdict, meter,
 *                                           points, how, insufficient, events, running, note.
 * @var array                      $ctx      Darstellungskontext.
 * @var \AffiliateCentral\Renderer $renderer Renderer.
 * @package AffiliateCentral
 */

use AffiliateCentral\View;

defined( 'ABSPATH' ) || exit;

$acp_uid = View::uid( 'acp-bt' );
?>
<section class="acp-fact acp-fact--buytime"<?php echo ! empty( $facts['show_title'] ) ? ' aria-labelledby="' . esc_attr( $acp_uid ) . '"' : ' aria-label="' . esc_attr( (string) $facts['title'] ) . '"'; ?>>
	<?php $renderer->part( 'partials/fact-head', array( 'head' => array( 'uid' => $acp_uid ) + $facts ) ); ?>
	<?php if ( is_array( $facts['verdict'] ) ) : ?>
		<div class="acp-fact__verdict acp-fact__verdict--<?php echo esc_attr( (string) $facts['verdict']['level'] ); ?>" role="status">
			<strong><?php echo esc_html( (string) $facts['verdict']['badge'] ); ?></strong>
			<p><?php echo esc_html( (string) $facts['verdict']['text'] ); ?></p>
		</div>
		<?php // Lage des letzten Preises zwischen niedrigstem und höchstem Preis; die Zahlen stehen darunter. ?>
		<div class="acp-fact__meter" aria-hidden="true"><span style="<?php echo esc_attr( 'width:' . (int) $facts['meter'] . '%' ); ?>"></span></div>
		<dl class="acp-fact__rows">
			<?php foreach ( $facts['points'] as $acp_point ) : ?>
				<div class="acp-fact__row">
					<dt><?php echo esc_html( (string) $acp_point['label'] ); ?></dt>
					<dd><?php echo esc_html( (string) $acp_point['value'] ); ?></dd>
				</div>
			<?php endforeach; ?>
		</dl>
		<?php if ( is_array( $facts['how'] ) ) : ?>
			<details class="acp-fact__how">
				<summary><?php echo esc_html( (string) $facts['how']['summary'] ); ?></summary>
				<p class="acp-fact__note"><?php echo esc_html( (string) $facts['how']['basis'] ); ?></p>
				<ul class="acp-fact__list">
					<?php foreach ( $facts['how']['rules'] as $acp_rule ) : ?>
						<li><?php echo esc_html( (string) $acp_rule ); ?></li>
					<?php endforeach; ?>
				</ul>
			</details>
		<?php endif; ?>
	<?php elseif ( '' !== $facts['insufficient'] ) : ?>
		<p class="acp-fact__notice"><?php echo esc_html( (string) $facts['insufficient'] ); ?></p>
	<?php endif; ?>
	<?php foreach ( $facts['events'] as $acp_event ) : ?>
		<p class="acp-fact__note"><?php echo esc_html( (string) $acp_event ); ?></p>
	<?php endforeach; ?>
	<?php if ( is_array( $facts['running'] ) ) : ?>
		<div class="acp-fact__block">
			<p class="acp-fact__sub"><?php echo esc_html( (string) $facts['running']['title'] ); ?></p>
			<p class="acp-fact__value"><?php echo esc_html( (string) $facts['running']['value'] ); ?></p>
			<ul class="acp-fact__list">
				<?php foreach ( $facts['running']['lines'] as $acp_line ) : ?>
					<li><?php echo esc_html( (string) $acp_line ); ?></li>
				<?php endforeach; ?>
			</ul>
			<?php if ( '' !== $facts['running']['note'] ) : ?>
				<p class="acp-fact__note"><?php echo esc_html( (string) $facts['running']['note'] ); ?></p>
			<?php endif; ?>
		</div>
	<?php endif; ?>
	<?php if ( '' !== $facts['note'] ) : ?>
		<p class="acp-fact__note"><?php echo esc_html( (string) $facts['note'] ); ?></p>
	<?php endif; ?>
</section>
