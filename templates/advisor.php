<?php
/**
 * Produktberater / Kaufberater-Quiz – [affilinode_advisor id="…" view="grid" columns="3"] (#106).
 *
 * Ein GET-Formular mit allen Fragen als Fieldsets: Ohne JavaScript schickt es die Antworten als aca_* ab (teilbare
 * Adresse) und die Seite zeigt das Ergebnis. assets/js/advisor.js zeigt stattdessen eine Frage nach der anderen mit
 * Fortschritt, Zurück und Neu starten und lädt das Ergebnis nach (ersetzt die Teile mit data-acp-part).
 *
 * @var string                     $uid       Kennung der Instanz (Präfix aller IDs).
 * @var string                     $title     Überschrift (Name des Beraters oder eigene).
 * @var array                      $advisor   publicAdvisorResponse.
 * @var array<int, array>          $questions Fragen.
 * @var array                      $answers   Advisor::answers().
 * @var array<string, string>      $keep      Fremde Adress-Parameter, die erhalten bleiben.
 * @var string                     $reset     Adresse ohne Antworten ('' = nur per JavaScript).
 * @var string                     $share     Teilbare Adresse mit den Antworten ('' = keine).
 * @var array                      $config    Konfiguration für assets/js/advisor.js.
 * @var array|null                 $result    advisorResultResponse (null = noch nicht abgeschickt).
 * @var bool                       $failed    Der Berater war nicht erreichbar.
 * @var array<int, array>          $entries   Treffer (Einträge wie bei Listen, mit reasons).
 * @var string                     $layout    grid|rows
 * @var int                        $columns   Spalten im Grid.
 * @var array                      $ctx       Darstellungskontext.
 * @var \AffiliateCentral\Renderer $renderer  Renderer.
 * @package AffiliateCentral
 */

use AffiliateCentral\Advisor;
use AffiliateCentral\Amp;
use AffiliateCentral\View;

defined( 'ABSPATH' ) || exit;

$acp_p     = Advisor::PARAM;
$acp_count = count( $questions );
$acp_intro = trim( (string) ( $advisor['intro'] ?? '' ) );
$acp_rel   = Advisor::relaxed_text( (array) ( $result['relaxed'] ?? array() ) );
if ( null === $result && ! $failed ) {
	$acp_status = '';
} elseif ( $failed ) {
	$acp_status = __( 'The product advisor is unavailable right now.', 'affilinode' );
} elseif ( $entries ) {
	/* translators: %s: number of products */
	$acp_status = sprintf( _n( '%s matching product', '%s matching products', count( $entries ), 'affilinode' ), number_format_i18n( count( $entries ) ) );
} else {
	$acp_status = (string) ( $result['message'] ?? '' );
}
?>
<section class="acp-advisor" id="<?php echo esc_attr( $uid ); ?>" data-acp-advisor="<?php echo esc_attr( (string) wp_json_encode( $config ) ); ?>" aria-labelledby="<?php echo esc_attr( $uid ); ?>-t">
	<header class="acp-advisor__head">
		<h2 class="acp-list__title" id="<?php echo esc_attr( $uid ); ?>-t"><?php echo esc_html( '' !== $title ? $title : __( 'Product advisor', 'affilinode' ) ); ?></h2>
		<?php if ( '' !== $acp_intro ) : ?>
			<p class="acp-advisor__intro"><?php echo esc_html( $acp_intro ); ?></p>
		<?php endif; ?>
	</header>
	<form class="acp-advisor__form" method="get"<?php Amp::print_form_attrs(); ?>>
		<?php foreach ( $keep as $acp_name => $acp_value ) : ?>
			<input type="hidden" name="<?php echo esc_attr( $acp_name ); ?>" value="<?php echo esc_attr( $acp_value ); ?>">
		<?php endforeach; ?>
		<div class="acp-advisor__progress" data-acp-progress hidden>
			<p class="acp-advisor__step-label" data-acp-step-label><?php echo esc_html( sprintf( /* translators: 1: current question, 2: number of questions */ __( 'Question %1$d of %2$d', 'affilinode' ), 1, $acp_count ) ); ?></p>
			<div class="acp-advisor__bar" role="progressbar" aria-labelledby="<?php echo esc_attr( $uid ); ?>-t" aria-valuemin="1" aria-valuemax="<?php echo (int) $acp_count; ?>" aria-valuenow="1"><span class="acp-advisor__fill"></span></div>
		</div>
		<ol class="acp-advisor__questions">
			<?php foreach ( $questions as $acp_i => $acp_q ) : ?>
				<?php
				$acp_qid  = (string) ( $acp_q['id'] ?? '' );
				$acp_name = $acp_p . $acp_qid;
				$acp_fid  = $uid . '-' . $acp_qid;
				$acp_type = (string) ( $acp_q['type'] ?? 'single' );
				$acp_help = trim( (string) ( $acp_q['help'] ?? '' ) );
				$acp_any  = null !== ( $acp_q['any'] ?? null ) ? (string) $acp_q['any'] : null;
				if ( ! preg_match( '/^[a-z0-9]{1,16}$/', $acp_qid ) ) {
					continue;
				}
				?>
				<?php
				// Bedingte Frage (Entscheidungsbaum): advisor.js stellt sie nur, wenn die Antwort passt; ohne JavaScript
				// stehen alle Fragen auf der Seite, Advisor::answers() wertet nur gestellte aus.
				$acp_show_if = is_array( $acp_q['showIf'] ?? null ) ? array(
					'q' => (string) ( $acp_q['showIf']['question'] ?? '' ),
					'a' => array_values( array_map( 'strval', (array) ( $acp_q['showIf']['answers'] ?? array() ) ) ),
				) : null;
				?>
				<li class="acp-advisor__step" data-acp-step="<?php echo (int) $acp_i; ?>" data-acp-q="<?php echo esc_attr( $acp_qid ); ?>"<?php
				if ( $acp_show_if ) {
					View::print_attrs( array( 'data-acp-show-if' => (string) wp_json_encode( $acp_show_if ) ) );
				}
				?>>
					<fieldset class="acp-advisor__fieldset"<?php echo '' !== $acp_help ? ' aria-describedby="' . esc_attr( $acp_fid ) . '-h"' : ''; ?>>
						<legend class="acp-advisor__legend" tabindex="-1"><span class="acp-advisor__num" aria-hidden="true"><?php echo (int) $acp_i + 1; ?></span> <?php echo esc_html( (string) ( $acp_q['title'] ?? '' ) ); ?></legend>
						<?php if ( '' !== $acp_help ) : ?>
							<p class="acp-advisor__help" id="<?php echo esc_attr( $acp_fid ); ?>-h"><?php echo esc_html( $acp_help ); ?></p>
						<?php endif; ?>
						<?php if ( 'range' === $acp_type && is_array( $acp_q['range'] ?? null ) ) : ?>
							<?php
							$acp_range = $acp_q['range'];
							$acp_unit  = Advisor::unit( $acp_range );
							$acp_value = Advisor::range_value( $answers, $acp_q );
							$acp_isany = Advisor::chosen( $answers, $acp_qid, Advisor::ANY );
							?>
							<div class="acp-advisor__range">
								<label class="acp-advisor__value" for="<?php echo esc_attr( $acp_fid ); ?>-n">
									<span><?php echo esc_html( 'max' === ( $acp_range['op'] ?? 'max' ) ? __( 'At most', 'affilinode' ) : __( 'At least', 'affilinode' ) ); ?></span>
									<input id="<?php echo esc_attr( $acp_fid ); ?>-n" type="number" inputmode="decimal" name="<?php echo esc_attr( $acp_name ); ?>" min="<?php echo esc_attr( Advisor::value( (float) $acp_range['min'] ) ); ?>" max="<?php echo esc_attr( Advisor::value( (float) $acp_range['max'] ) ); ?>" step="<?php echo esc_attr( Advisor::value( (float) ( $acp_range['step'] ?? 1 ) ) ); ?>" value="<?php echo esc_attr( $acp_value ); ?>"<?php disabled( $acp_isany ); ?>>
									<?php if ( '' !== $acp_unit ) : ?>
										<span class="acp-advisor__unit"><?php echo esc_html( $acp_unit ); ?></span>
									<?php endif; ?>
								</label>
								<?php // Zweites Bedienelement nur mit JavaScript (CSS); der Wert steht im Zahlenfeld. ?>
								<input class="acp-advisor__slider" type="range" aria-hidden="true" tabindex="-1" data-acp-slider="<?php echo esc_attr( $acp_fid ); ?>-n" min="<?php echo esc_attr( Advisor::value( (float) $acp_range['min'] ) ); ?>" max="<?php echo esc_attr( Advisor::value( (float) $acp_range['max'] ) ); ?>" step="<?php echo esc_attr( Advisor::value( (float) ( $acp_range['step'] ?? 1 ) ) ); ?>" value="<?php echo esc_attr( $acp_value ); ?>"<?php disabled( $acp_isany ); ?>>
								<?php if ( null !== $acp_any ) : ?>
									<?php // Nach dem Zahlenfeld: Gleichnamiger Parameter, der letzte gilt – angehakt also „egal“. ?>
									<label class="acp-advisor__option acp-advisor__option--any">
										<input type="checkbox" name="<?php echo esc_attr( $acp_name ); ?>" value="<?php echo esc_attr( Advisor::ANY ); ?>" data-acp-any<?php checked( $acp_isany ); ?>>
										<span><?php echo esc_html( $acp_any ); ?></span>
									</label>
								<?php endif; ?>
							</div>
						<?php else : ?>
							<?php $acp_multi = 'multi' === $acp_type; ?>
							<ul class="acp-advisor__options" role="list">
								<?php foreach ( (array) ( $acp_q['answers'] ?? array() ) as $acp_answer ) : ?>
									<?php $acp_aid = (string) ( $acp_answer['id'] ?? '' ); ?>
									<li>
										<label class="acp-advisor__option">
											<input type="<?php echo $acp_multi ? 'checkbox' : 'radio'; ?>" name="<?php echo esc_attr( $acp_name . ( $acp_multi ? '[]' : '' ) ); ?>" value="<?php echo esc_attr( $acp_aid ); ?>"<?php checked( Advisor::chosen( $answers, $acp_qid, $acp_aid ) ); ?>>
											<span><?php echo esc_html( (string) ( $acp_answer['label'] ?? $acp_aid ) ); ?></span>
										</label>
									</li>
								<?php endforeach; ?>
								<?php if ( null !== $acp_any ) : ?>
									<li>
										<label class="acp-advisor__option acp-advisor__option--any">
											<input type="<?php echo $acp_multi ? 'checkbox' : 'radio'; ?>" name="<?php echo esc_attr( $acp_name . ( $acp_multi ? '[]' : '' ) ); ?>" value="<?php echo esc_attr( Advisor::ANY ); ?>"<?php echo $acp_multi ? ' data-acp-any' : ''; ?><?php checked( Advisor::chosen( $answers, $acp_qid, Advisor::ANY ) ); ?>>
											<span><?php echo esc_html( $acp_any ); ?></span>
										</label>
									</li>
								<?php endif; ?>
							</ul>
						<?php endif; ?>
					</fieldset>
				</li>
			<?php endforeach; ?>
		</ol>
		<div class="acp-advisor__nav">
			<button type="button" class="acp-btn acp-btn--soft acp-advisor__back" data-acp-back hidden><?php esc_html_e( 'Back', 'affilinode' ); ?></button>
			<button type="button" class="acp-btn acp-advisor__next" data-acp-next hidden><?php esc_html_e( 'Next', 'affilinode' ); ?></button>
			<button type="submit" class="acp-btn acp-advisor__submit" name="<?php echo esc_attr( Advisor::GO ); ?>" value="1"><?php esc_html_e( 'Show matching products', 'affilinode' ); ?></button>
			<a class="acp-advisor__restart" href="<?php echo esc_url( '' !== $reset ? $reset : '?' ); ?>" data-acp-restart><?php esc_html_e( 'Start over', 'affilinode' ); ?></a>
		</div>
	</form>
	<p class="acp-sr" role="status" aria-live="polite" aria-atomic="true" data-acp-part="status"><?php echo esc_html( $acp_status ); ?></p>
	<div class="acp-advisor__results" data-acp-part="results" tabindex="-1"<?php echo null === $result && ! $failed ? ' hidden' : ''; ?> aria-labelledby="<?php echo esc_attr( $uid ); ?>-rt">
		<?php if ( null !== $result || $failed ) : ?>
			<h3 class="acp-advisor__result-title" id="<?php echo esc_attr( $uid ); ?>-rt"><?php esc_html_e( 'Our recommendation for you', 'affilinode' ); ?></h3>
			<?php if ( $failed ) : ?>
				<p class="acp-advisor__empty"><?php esc_html_e( 'The product advisor is unavailable right now.', 'affilinode' ); ?></p>
			<?php else : ?>
				<?php if ( '' !== $acp_rel && $entries ) : ?>
					<p class="acp-advisor__relaxed" role="note">
						<?php
						/* translators: %s: relaxed questions with answers, e.g. "Brand (Makita)" */
						echo esc_html( sprintf( __( 'No product matched all your answers. We relaxed: %s – these now only count as a plus.', 'affilinode' ), $acp_rel ) );
						?>
					</p>
				<?php endif; ?>
				<?php if ( $entries ) : ?>
					<?php
					$renderer->part(
						'list',
						array(
							'list'       => null,
							'entries'    => $entries,
							'layout'     => $layout,
							'row'        => 'horizontal',
							'columns'    => $columns,
							'show_title' => false,
							'ranking'    => true,
							'ctx'        => $ctx,
						)
					);
					?>
				<?php else : ?>
					<p class="acp-advisor__empty"><?php echo esc_html( '' !== (string) ( $result['message'] ?? '' ) ? (string) $result['message'] : __( 'Unfortunately no product matches your answers. Try less strict answers.', 'affilinode' ) ); ?></p>
				<?php endif; ?>
				<?php if ( '' !== $share ) : ?>
					<p class="acp-advisor__share"><a href="<?php echo esc_url( $share ); ?>" data-acp-share rel="nofollow"><?php esc_html_e( 'Link to these answers', 'affilinode' ); ?></a></p>
				<?php endif; ?>
			<?php endif; ?>
		<?php endif; ?>
	</div>
</section>
