<?php
/**
 * „A vs B“ (#132) – [affilinode_versus a="…" b="…" (c="…")] und die Vergleichsseiten (VersusPages.php).
 *
 * Aufbau wie die Vergleichstabelle (compare.php, gleiche Stile): im Spaltenkopf je Produkt Bild, Titel, Bewertung,
 * Preis und Button (das Produkt, das in den meisten Bereichen vorn liegt, hervorgehoben), darunter je Bereich das
 * Kurzurteil und die Werte nebeneinander – der bessere hervorgehoben und für Screenreader als Text genannt. Dann
 * „Wer welches kaufen sollte“, der Vergleichstext aus affilinode, die häufigen Fragen und die Grundlage der Urteile.
 * Alle Urteile kommen aus der API (nur Datenblattwerte, siehe Versus.php).
 *
 * Überschreibbar im Theme: {theme}/affilinode/versus.php
 *
 * @var array<int, array>          $columns  Anzeige-Modelle je Produkt (Presenter::item()).
 * @var array                      $versus   Versus::model() plus heading, show_title.
 * @var int                        $heading  Ebene der Überschrift (2 oder 3).
 * @var string                     $summary  Vergleichstext aus affilinode (leer = keiner, nur bei zwei Produkten).
 * @var string                     $faq      Fertige FAQ (Faq::render()), leer = keine.
 * @var array<int, array>          $sources  Datenquellen mit Nennungspflicht (Presenter::attributions()).
 * @var array                      $ctx      Darstellungskontext.
 * @var \AffiliateCentral\Renderer $renderer Renderer.
 * @package AffiliateCentral
 */

use AffiliateCentral\Versus;
use AffiliateCentral\View;

defined( 'ABSPATH' ) || exit;

$acp_n     = count( $columns );
$acp_id    = View::uid( 'acp-vs' );
$acp_level = 3 === (int) $heading ? 'h3' : 'h2';
$acp_sub   = 'h2' === $acp_level ? 'h3' : 'h4';
$acp_title = (string) ( $versus['heading'] ?? '' );
$acp_show  = ! empty( $versus['show_title'] ) && '' !== $acp_title;
$acp_hl    = $versus['overall']['winner'] ?? null;
$acp_hl    = is_int( $acp_hl ) ? $acp_hl : -1;
?>
<section class="acp-card acp-cmp acp-vs"<?php echo $acp_show ? ' aria-labelledby="' . esc_attr( $acp_id ) . '"' : ' aria-label="' . esc_attr( $acp_title ) . '"'; ?>>
	<?php if ( $acp_show ) : ?>
		<<?php echo esc_attr( $acp_level ); ?> class="acp-vs__title" id="<?php echo esc_attr( $acp_id ); ?>"><?php echo esc_html( $acp_title ); ?></<?php echo esc_attr( $acp_level ); ?>>
	<?php endif; ?>

	<?php if ( '' !== (string) ( $versus['overall']['summary'] ?? '' ) ) : ?>
		<p class="acp-vs__overall"><?php echo esc_html( (string) $versus['overall']['summary'] ); ?></p>
	<?php endif; ?>

	<?php foreach ( $columns as $acp_col ) : ?>
		<?php $renderer->part( 'partials/notice', array( 'item' => $acp_col ) ); ?>
	<?php endforeach; ?>

	<div class="acp-cmp__scroll" role="region" tabindex="0" aria-label="<?php esc_attr_e( 'Verdict by area, scrolls horizontally', 'affilinode' ); ?>">
		<table class="acp-cmp__t" style="--acp-n:<?php echo (int) $acp_n; ?>">
			<?php /* translators: %s: comparison title, e.g. Galaxy A55 vs. Pixel 8a */ ?>
			<caption class="acp-sr"><?php echo esc_html( sprintf( __( 'Verdict by area: %s', 'affilinode' ), (string) ( $versus['title'] ?? '' ) ) ); ?></caption>
			<thead>
				<tr>
					<td class="acp-cmp__corner"></td>
					<?php foreach ( $columns as $acp_ci => $acp_col ) : ?>
						<?php $acp_p = $acp_col['product']; ?>
						<th scope="col" class="acp-cmp__col<?php echo ( $acp_col['purchasable'] || ! empty( $acp_col['link_offers'] ) ? '' : ' is-unavailable' ) . ( $acp_ci === $acp_hl ? ' is-hl' : '' ); ?>">
							<div class="acp-cmp__head">
								<?php if ( $acp_ci === $acp_hl ) : ?>
									<span class="<?php echo esc_attr( View::badge_class( __( 'Ahead overall', 'affilinode' ), '', 'acp-cmp__hl' ) ); ?>"><?php esc_html_e( 'Ahead overall', 'affilinode' ); ?></span>
								<?php endif; ?>
								<div class="acp-cmp__img">
									<?php echo wp_kses( View::img( $acp_p['images'][0] ?? null, array( 'sizes' => '(max-width: 640px) 160px, 200px', 'alt' => $acp_p['title'] ) ), View::allowed_html(), View::protocols() ); ?>
								</div>
								<span class="acp-cmp__name"><?php echo esc_html( $acp_p['title'] ); ?></span>
								<?php echo wp_kses( View::stars( $acp_p['rating'], false ), View::allowed_html() ); ?>
								<div class="acp-cmp__buy">
									<?php if ( $acp_col['purchasable'] ) : ?>
										<?php $renderer->part( 'partials/price', array( 'offer' => $acp_col['best'] ) ); ?>
										<?php
										$renderer->part(
											'partials/cta',
											array(
												'offer' => $acp_col['best'],
												'item'  => $acp_col,
												'ctx'   => array( 'position' => $acp_ci + 1 ) + $ctx,
												'class' => 'acp-btn--sm acp-btn--block',
												'label' => $acp_col['best']['_stale'] ? '' : $acp_col['best']['shop']['name'],
											)
										);
										?>
									<?php else : ?>
										<?php
										$renderer->part(
											'partials/status',
											array(
												'item'    => $acp_col,
												'compact' => true,
												'ctx'     => $ctx,
											)
										);
										?>
									<?php endif; ?>
								</div>
							</div>
						</th>
					<?php endforeach; ?>
				</tr>
			</thead>
			<?php foreach ( $versus['areas'] as $acp_area ) : ?>
				<tbody data-acp-area="<?php echo esc_attr( (string) $acp_area['key'] ); ?>">
					<tr class="acp-cmp__grp">
						<th scope="rowgroup" colspan="<?php echo (int) $acp_n + 1; ?>">
							<span><?php echo esc_html( (string) $acp_area['label'] ); ?></span>
							<?php if ( '' !== (string) $acp_area['summary'] ) : ?>
								<span class="acp-vs__verdict<?php echo null === $acp_area['winner'] ? ' is-tie' : ''; ?>"><?php echo esc_html( (string) $acp_area['summary'] ); ?></span>
							<?php endif; ?>
						</th>
					</tr>
					<?php foreach ( $acp_area['fields'] as $acp_field ) : ?>
						<tr>
							<th scope="row"><?php echo esc_html( (string) $acp_field['label'] ); ?></th>
							<?php foreach ( $acp_field['values'] as $acp_i => $acp_value ) : ?>
								<?php $acp_better = in_array( $acp_i, $acp_field['winners'], true ); ?>
								<?php $acp_td = trim( ( $acp_better ? 'is-best' : '' ) . ( $acp_i === $acp_hl ? ' is-hl' : '' ) ); ?>
								<td<?php echo '' !== $acp_td ? ' class="' . esc_attr( $acp_td ) . '"' : ''; ?>>
									<?php if ( null === $acp_value ) : ?>
										<span class="acp-na" aria-hidden="true">–</span><span class="acp-sr"><?php esc_html_e( 'not specified', 'affilinode' ); ?></span>
									<?php elseif ( $acp_better ) : ?>
										<span aria-hidden="true"><?php echo esc_html( $acp_value ); ?></span><?php echo wp_kses( View::icon( 'check' ), View::allowed_html() ); ?><span class="acp-sr"><?php echo esc_html( Versus::sr_value( $acp_value, true ) ); ?></span>
									<?php else : ?>
										<?php echo esc_html( $acp_value ); ?>
									<?php endif; ?>
								</td>
							<?php endforeach; ?>
						</tr>
					<?php endforeach; ?>
				</tbody>
			<?php endforeach; ?>
		</table>
	</div>

	<?php if ( $versus['buyers'] ) : ?>
		<<?php echo esc_attr( $acp_sub ); ?> class="acp-vs__h"><?php esc_html_e( 'Who should buy which', 'affilinode' ); ?></<?php echo esc_attr( $acp_sub ); ?>>
		<ul class="acp-vs__who">
			<?php foreach ( $versus['buyers'] as $acp_buyer ) : ?>
				<li><?php echo esc_html( (string) $acp_buyer['text'] ); ?></li>
			<?php endforeach; ?>
		</ul>
	<?php endif; ?>

	<?php if ( '' !== trim( (string) ( $summary ?? '' ) ) ) : ?>
		<p class="acp-cmp__summary"><?php echo esc_html( (string) $summary ); ?></p>
	<?php endif; ?>

	<?php
	// Fertige FAQ aus Faq::render() (Texte bereits maskiert)
	echo wp_kses( (string) ( $faq ?? '' ), View::allowed_html() );
	?>

	<?php if ( '' !== (string) ( $versus['basis'] ?? '' ) ) : ?>
		<p class="acp-vs__basis"><?php echo esc_html( (string) $versus['basis'] ); ?></p>
	<?php endif; ?>

	<div class="acp-foot">
		<?php
		$renderer->part( 'partials/sources', array( 'sources' => $sources ?? array() ) );
		$renderer->part(
			'partials/disclaimer',
			array(
				'offers' => array_column( $columns, 'best' ),
				'ctx'    => $ctx,
			)
		);
		?>
	</div>
</section>
