<?php
/**
 * Reiseplan – [affilinode_trip_plan id="…"] (Reise).
 *
 * Bausteine (Flug, Unterkunft, Bahn, Rückflug …) mit Reisezeiträumen zum Ausprobieren. Es gibt keine Preise: Jeder Baustein
 * führt mit vorbelegten Daten (Orte, Termine, Personen) zum Partner, der Preis und Verfügbarkeit zeigt. Den Zeitraum wählen
 * Besucher in einem GET-Formular (die Adresse mit der Auswahl lässt sich teilen, ohne Cookie); travel.js schickt die Auswahl
 * beim Ändern gleich ab. Die Partnerlinks sind als Werbung gekennzeichnet (rel="sponsored").
 *
 * Überschreibbar im Theme: {theme}/affilinode/trip-plan.php
 *
 * @var array                      $trip     Modell (Boxes\TripPlanBox): uid, code, title, show_title, level, lead,
 *                                           description, form, period, legs, ad, search, note.
 * @var array                      $ctx      Darstellungskontext.
 * @var \AffiliateCentral\Renderer $renderer Renderer.
 * @package AffiliateCentral
 */

use AffiliateCentral\Amp;
use AffiliateCentral\Travel;

defined( 'ABSPATH' ) || exit;

$acp_uid  = (string) $trip['uid'];
$acp_form = is_array( $trip['form'] ) ? $trip['form'] : null;
?>
<section class="acp-fact acp-fact--trip" id="<?php echo esc_attr( $acp_uid ); ?>"<?php echo ! empty( $trip['show_title'] ) ? ' aria-labelledby="' . esc_attr( $acp_uid ) . '-t"' : ' aria-label="' . esc_attr( (string) $trip['title'] ) . '"'; ?>>
	<?php $renderer->part( 'partials/fact-head', array( 'head' => array( 'uid' => $acp_uid . '-t' ) + $trip ) ); ?>
	<?php if ( '' !== $trip['description'] ) : ?>
		<p class="acp-fact__lead"><?php echo esc_html( (string) $trip['description'] ); ?></p>
	<?php endif; ?>
	<?php if ( '' !== $trip['period'] ) : ?>
		<p class="acp-fact__lead"><?php echo esc_html( (string) $trip['period'] ); ?></p>
	<?php endif; ?>
	<?php if ( '' !== $trip['ad'] ) : ?>
		<p class="acp-fact__note"><span class="acp-ad"><?php echo esc_html( (string) $trip['ad'] ); ?></span></p>
	<?php endif; ?>
	<?php if ( $acp_form ) : ?>
		<form class="acp-fact__form" method="get"<?php Amp::print_form_attrs(); ?> data-acp-travel>
			<?php foreach ( $acp_form['keep'] as $acp_name => $acp_value ) : ?>
				<input type="hidden" name="<?php echo esc_attr( $acp_name ); ?>" value="<?php echo esc_attr( $acp_value ); ?>">
			<?php endforeach; ?>
			<input type="hidden" name="<?php echo esc_attr( Travel::PARAM_BOX ); ?>" value="<?php echo esc_attr( (string) $trip['code'] ); ?>">
			<div class="acp-fact__pick">
				<label for="<?php echo esc_attr( $acp_uid . '-period' ); ?>"><?php echo esc_html( (string) $acp_form['label'] ); ?></label>
				<select id="<?php echo esc_attr( $acp_uid . '-period' ); ?>" name="<?php echo esc_attr( Travel::PARAM_PERIOD ); ?>">
					<?php foreach ( $acp_form['choices'] as $acp_option ) : ?>
						<option value="<?php echo esc_attr( (string) $acp_option[0] ); ?>"<?php selected( (string) $acp_option[0], (string) $acp_form['current'] ); ?>><?php echo esc_html( (string) $acp_option[1] ); ?></option>
					<?php endforeach; ?>
				</select>
			</div>
			<button class="acp-btn acp-btn--soft acp-btn--sm acp-fact__apply" type="submit"><?php esc_html_e( 'Update plan', 'affilinode' ); ?></button>
		</form>
	<?php endif; ?>
	<ol class="acp-fact__legs" role="list">
		<?php foreach ( $trip['legs'] as $acp_leg ) : ?>
			<li class="acp-fact__leg">
				<div class="acp-fact__when">
					<strong><?php echo esc_html( (string) $acp_leg['day'] ); ?></strong>
					<?php if ( '' !== $acp_leg['when'] ) : ?>
						<span class="acp-fact__lead"><?php echo esc_html( (string) $acp_leg['when'] ); ?></span>
					<?php endif; ?>
				</div>
				<div class="acp-fact__body">
					<p class="acp-fact__item-head">
						<span class="acp-fact__badge"><?php echo esc_html( (string) $acp_leg['kind'] ); ?></span>
						<strong><?php echo esc_html( (string) $acp_leg['label'] ); ?></strong>
					</p>
					<?php if ( '' !== $acp_leg['meta'] ) : ?>
						<p class="acp-fact__lead"><?php echo esc_html( (string) $acp_leg['meta'] ); ?></p>
					<?php endif; ?>
					<?php if ( '' !== $acp_leg['note'] ) : ?>
						<p class="acp-fact__lead"><?php echo esc_html( (string) $acp_leg['note'] ); ?></p>
					<?php endif; ?>
					<?php if ( '' !== $acp_leg['beyond'] ) : ?>
						<p class="acp-fact__warn"><?php echo esc_html( (string) $acp_leg['beyond'] ); ?></p>
					<?php endif; ?>
				</div>
				<?php if ( '' !== $acp_leg['url'] && '' !== $trip['search'] ) : ?>
					<a class="acp-btn acp-btn--soft acp-btn--sm" href="<?php echo esc_url( (string) $acp_leg['url'], array( 'https' ) ); ?>" rel="sponsored nofollow noopener"<?php echo ! empty( $ctx['new_tab'] ) ? ' target="_blank"' : ''; ?><?php echo ! empty( $ctx['box_stats'] ) ? ' data-acp-kind="trip-plan" data-acp-title="short"' : ''; ?>><?php echo esc_html( (string) $trip['search'] ); ?><span class="acp-sr"> – <?php echo esc_html( (string) $acp_leg['label'] ); ?></span></a>
				<?php endif; ?>
			</li>
		<?php endforeach; ?>
	</ol>
	<?php if ( '' !== $trip['note'] ) : ?>
		<p class="acp-fact__note"><?php echo esc_html( (string) $trip['note'] ); ?></p>
	<?php endif; ?>
</section>
