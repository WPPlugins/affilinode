<?php
/**
 * Packliste – [affilinode_packing id="…" climate="…" season="…"] (Reise).
 *
 * Einträge nach Gruppen (Dokumente, Kleidung, Technik …), je Eintrag mit Hinweis und – wo hinterlegt – Produktvorschlägen
 * als Zeilen. Klima und Jahreszeit wählen Besucher in einem GET-Formular: Die Seite lädt mit der Auswahl in der Adresse neu
 * (teilbar, ohne Cookie); assets/js/travel.js schickt die Auswahl beim Ändern gleich ab. Kennzeichnung „Anzeige“ über den
 * Vorschlägen, Hinweis zu Preisen darunter.
 *
 * Überschreibbar im Theme: {theme}/affilinode/packing.php
 *
 * @var array                      $packing  Modell (Boxes\PackingBox): uid, code, title, show_title, level, lead, form,
 *                                           groups, empty, ad, note.
 * @var array                      $ctx      Darstellungskontext.
 * @var \AffiliateCentral\Renderer $renderer Renderer.
 * @package AffiliateCentral
 */

use AffiliateCentral\Amp;
use AffiliateCentral\Travel;

defined( 'ABSPATH' ) || exit;

$acp_uid  = (string) $packing['uid'];
$acp_form = is_array( $packing['form'] ) ? $packing['form'] : null;
?>
<section class="acp-fact acp-fact--packing" id="<?php echo esc_attr( $acp_uid ); ?>"<?php echo ! empty( $packing['show_title'] ) ? ' aria-labelledby="' . esc_attr( $acp_uid ) . '-t"' : ' aria-label="' . esc_attr( (string) $packing['title'] ) . '"'; ?>>
	<?php $renderer->part( 'partials/fact-head', array( 'head' => array( 'uid' => $acp_uid . '-t' ) + $packing ) ); ?>
	<?php if ( $acp_form ) : ?>
		<form class="acp-fact__form" method="get"<?php Amp::print_form_attrs(); ?> data-acp-travel>
			<?php foreach ( $acp_form['keep'] as $acp_name => $acp_value ) : ?>
				<input type="hidden" name="<?php echo esc_attr( $acp_name ); ?>" value="<?php echo esc_attr( $acp_value ); ?>">
			<?php endforeach; ?>
			<input type="hidden" name="<?php echo esc_attr( Travel::PARAM_BOX ); ?>" value="<?php echo esc_attr( (string) $packing['code'] ); ?>">
			<?php foreach ( array( 'climate' => Travel::PARAM_CLIMATE, 'season' => Travel::PARAM_SEASON ) as $acp_key => $acp_param ) : ?>
				<?php if ( $acp_form[ $acp_key . 's' ] ) : ?>
					<div class="acp-fact__pick">
						<label for="<?php echo esc_attr( $acp_uid . '-' . $acp_key ); ?>"><?php echo esc_html( (string) $acp_form['labels'][ $acp_key ] ); ?></label>
						<select id="<?php echo esc_attr( $acp_uid . '-' . $acp_key ); ?>" name="<?php echo esc_attr( $acp_param ); ?>">
							<option value=""><?php echo esc_html( (string) $acp_form['labels']['any'] ); ?></option>
							<?php foreach ( $acp_form[ $acp_key . 's' ] as $acp_option ) : ?>
								<option value="<?php echo esc_attr( (string) $acp_option[0] ); ?>"<?php selected( (string) $acp_option[0], (string) $acp_form[ $acp_key ] ); ?>><?php echo esc_html( (string) $acp_option[1] ); ?></option>
							<?php endforeach; ?>
						</select>
					</div>
				<?php endif; ?>
			<?php endforeach; ?>
			<?php // Ohne JavaScript schickt dieser Knopf die Auswahl ab; travel.js blendet ihn aus und sendet beim Ändern. ?>
			<button class="acp-btn acp-btn--soft acp-btn--sm acp-fact__apply" type="submit"><?php esc_html_e( 'Update list', 'affilinode' ); ?></button>
		</form>
	<?php endif; ?>
	<?php if ( '' !== $packing['empty'] ) : ?>
		<p class="acp-fact__lead"><?php echo esc_html( (string) $packing['empty'] ); ?></p>
	<?php endif; ?>
	<?php if ( '' !== $packing['ad'] ) : ?>
		<p class="acp-fact__note"><?php echo esc_html( (string) $packing['ad'] ); ?></p>
	<?php endif; ?>
	<?php foreach ( $packing['groups'] as $acp_g => $acp_group ) : ?>
		<section class="acp-fact__group" aria-labelledby="<?php echo esc_attr( $acp_uid . '-g' . (int) $acp_g ); ?>">
			<h3 class="acp-fact__group-title" id="<?php echo esc_attr( $acp_uid . '-g' . (int) $acp_g ); ?>"><?php echo esc_html( (string) $acp_group['label'] ); ?></h3>
			<ul class="acp-fact__items" role="list">
				<?php foreach ( $acp_group['items'] as $acp_item ) : ?>
					<li class="acp-fact__item">
						<p class="acp-fact__item-head">
							<strong><?php echo esc_html( (string) $acp_item['label'] ); ?></strong>
							<?php if ( $acp_item['required'] ) : ?>
								<span class="acp-fact__badge"><?php echo esc_html( (string) ( $acp_item['required_label'] ?? '' ) ); ?></span>
							<?php endif; ?>
						</p>
						<?php if ( '' !== $acp_item['note'] ) : ?>
							<p class="acp-fact__lead"><?php echo esc_html( (string) $acp_item['note'] ); ?></p>
						<?php endif; ?>
						<?php
						if ( ! empty( $acp_item['entries'] ) ) {
							$renderer->part(
								'list-rows',
								array(
									'entries' => $acp_item['entries'],
									'row'     => 'compact',
									'ranking' => false,
									'ctx'     => $ctx,
								)
							);
						}
						?>
					</li>
				<?php endforeach; ?>
			</ul>
		</section>
	<?php endforeach; ?>
	<?php
	// Hinweis zu Affiliate-Links und Preisen nur, wenn Produkte gezeigt werden
	if ( ! empty( $packing['offers'] ) ) {
		$renderer->part(
			'partials/disclaimer',
			array(
				'offers' => $packing['offers'],
				'ctx'    => $ctx,
			)
		);
	}
	?>
	<?php if ( '' !== $packing['note'] ) : ?>
		<p class="acp-fact__note"><?php echo esc_html( (string) $packing['note'] ); ?></p>
	<?php endif; ?>
</section>
