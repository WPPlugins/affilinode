<?php
/**
 * Produktvergleich – [affilinode_compare ids="a,b,c"].
 *
 * @var array<int, array>          $columns  Anzeige-Modelle je Spalte (ggf. ersetzt).
 * @var array<int, array>          $groups   Vergleichszeilen nach Gruppen (Presenter::compare_groups()).
 * @var string                     $summary  Vergleichstext aus affilinode (leer = keiner vorhanden).
 * @var array                      $ctx      Darstellungskontext.
 * @var array<int, array>          $sources  Datenquellen mit Nennungspflicht (Presenter::attributions()).
 * @var int                        $highlight Spalte des hervorgehobenen Produkts (-1 = keine).
 * @var string                     $badge    Badge der hervorgehobenen Spalte („Testsieger“), '' = keiner.
 * @var \AffiliateCentral\Renderer $renderer Renderer.
 * @package AffiliateCentral
 */

use AffiliateCentral\View;

defined( 'ABSPATH' ) || exit;

$acp_hl       = (int) ( $highlight ?? -1 );
$acp_badge    = (string) ( $badge ?? '' );
$acp_n        = count( $columns );
$acp_has_same = false;
foreach ( $groups as $acp_group ) {
	foreach ( $acp_group['rows'] as $acp_row ) {
		$acp_has_same = $acp_has_same || ! $acp_row['differs'];
	}
}
$acp_has_mark = (bool) array_filter( array_column( $columns, 'marker' ) );
$acp_titles   = implode( ', ', array_map( static fn( $c ) => $c['product']['title'], $columns ) );

// Zusatzzeilen aus den Produktdaten.
$acp_extra = array(
	'highlights' => array( __( 'Highlights', 'affilinode' ), 'check', static fn( $p ) => $p['highlights'] ),
	'pros'       => array( __( 'Pros', 'affilinode' ), 'check', static fn( $p ) => (array) ( $p['prosCons']['pros'] ?? array() ) ),
	'cons'       => array( __( 'Cons', 'affilinode' ), 'cross', static fn( $p ) => (array) ( $p['prosCons']['cons'] ?? array() ) ),
);
foreach ( $acp_extra as $acp_key => $acp_def ) {
	$acp_has = false;
	foreach ( $columns as $acp_col ) {
		$acp_has = $acp_has || (bool) $acp_def[2]( $acp_col['product'] );
	}
	if ( ! $acp_has ) {
		unset( $acp_extra[ $acp_key ] );
	}
}
?>
<div class="acp-card acp-cmp" data-acp-compare>
	<?php /* Eigene Überschrift (Attribut title) */ ?>
	<?php if ( '' !== (string) ( $ctx['heading'] ?? '' ) ) : ?>
		<h3 class="acp-title acp-title--sm acp-cmp__title"><?php echo esc_html( (string) $ctx['heading'] ); ?></h3>
	<?php endif; ?>
	<div class="acp-cmp__bar">
		<p class="acp-cmp__label">
			<?php
			/* translators: %s: number of products */
			echo esc_html( sprintf( _n( '%s product compared', '%s products compared', $acp_n, 'affilinode' ), number_format_i18n( $acp_n ) ) );
			?>
		</p>
		<?php if ( $acp_has_same ) : ?>
			<button type="button" class="acp-switch" aria-pressed="false" data-acp-diff hidden>
				<span class="acp-switch__track" aria-hidden="true"></span>
				<span><?php esc_html_e( 'Show differences only', 'affilinode' ); ?></span>
			</button>
		<?php endif; ?>
	</div>

	<?php if ( '' !== trim( (string) ( $summary ?? '' ) ) ) : ?>
		<p class="acp-cmp__summary"><?php echo esc_html( (string) $summary ); ?></p>
	<?php endif; ?>

	<?php foreach ( $columns as $acp_col ) : ?>
		<?php $renderer->part( 'partials/notice', array( 'item' => $acp_col ) ); ?>
	<?php endforeach; ?>

	<div class="acp-cmp__scroll" role="region" tabindex="0" aria-label="<?php esc_attr_e( 'Comparison table, scrolls horizontally', 'affilinode' ); ?>">
		<table class="acp-cmp__t<?php echo $acp_has_mark ? ' has-mark' : ''; ?>" style="--acp-n:<?php echo (int) $acp_n; ?>">
			<?php /* translators: %s: product titles, comma-separated */ ?>
			<caption class="acp-sr"><?php echo esc_html( sprintf( __( 'Product comparison: %s', 'affilinode' ), $acp_titles ) ); ?></caption>
			<thead>
				<tr>
					<td class="acp-cmp__corner"></td>
					<?php foreach ( $columns as $acp_ci => $acp_col ) : ?>
						<?php $acp_p = $acp_col['product']; ?>
						<th scope="col" class="acp-cmp__col<?php echo ( $acp_col['replaced'] ? ' is-replaced' : '' ) . ( $acp_col['purchasable'] || ! empty( $acp_col['link_offers'] ) ? '' : ' is-unavailable' ) . ( $acp_ci === $acp_hl ? ' is-hl' : '' ); ?>">
							<div class="acp-cmp__head">
								<?php if ( $acp_ci === $acp_hl && '' !== $acp_badge ) : ?>
									<span class="<?php echo esc_attr( View::badge_class( $acp_badge, '', 'acp-cmp__hl' ) ); ?>"><?php echo esc_html( $acp_badge ); ?></span>
								<?php endif; ?>
								<div class="acp-cmp__img">
									<?php if ( $acp_p['badge'] ) : ?>
										<span class="<?php echo esc_attr( View::badge_class( (string) $acp_p['badge'], 'acp-badge--sm' ) ); ?>"><?php echo esc_html( $acp_p['badge'] ); ?></span>
									<?php endif; ?>
									<?php echo wp_kses( View::img( $acp_p['images'][0] ?? null, array( 'sizes' => '(max-width: 640px) 160px, 200px', 'alt' => $acp_p['title'] ) ), View::allowed_html(), View::protocols() ); ?>
								</div>
								<?php if ( $acp_has_mark ) : ?>
									<span class="acp-cmp__mark">
										<?php if ( $acp_col['marker'] ) : ?>
											<?php echo wp_kses( View::icon( 'swap' ), View::allowed_html() ); ?><span><?php echo esc_html( $acp_col['marker'] ); ?></span>
										<?php endif; ?>
									</span>
								<?php endif; ?>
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

			<?php foreach ( $groups as $acp_group ) : ?>
				<tbody>
					<tr class="acp-cmp__grp"<?php echo $acp_group['same'] ? ' data-acp-same' : ''; ?>>
						<th scope="rowgroup" colspan="<?php echo (int) $acp_n + 1; ?>"><span><?php echo esc_html( $acp_group['group'] ); ?></span></th>
					</tr>
					<?php foreach ( $acp_group['rows'] as $acp_row ) : ?>
						<tr<?php echo ( $acp_row['differs'] ? '' : ' data-acp-same' ) . ( 'key' === $acp_row['importance'] ? ' class="is-key"' : '' ); ?>>
							<th scope="row"><?php echo esc_html( $acp_row['label'] ); ?></th>
							<?php foreach ( $acp_row['values'] as $acp_i => $acp_value ) : ?>
								<?php $acp_is_best = in_array( $acp_i, $acp_row['best'], true ); ?>
								<?php $acp_td = trim( ( $acp_is_best ? 'is-best' : '' ) . ( $acp_i === $acp_hl ? ' is-hl' : '' ) ); ?>
								<td<?php echo '' !== $acp_td ? ' class="' . esc_attr( $acp_td ) . '"' : ''; ?>>
									<?php if ( null === $acp_value || '' === $acp_value ) : ?>
										<span class="acp-na" aria-hidden="true">–</span><span class="acp-sr"><?php esc_html_e( 'not specified', 'affilinode' ); ?></span>
									<?php else : ?>
										<?php echo esc_html( $acp_value ); ?>
										<?php if ( $acp_is_best ) : ?>
											<?php echo wp_kses( View::icon( 'check' ), View::allowed_html() ); ?><span class="acp-sr"><?php esc_html_e( '(best value)', 'affilinode' ); ?></span>
										<?php endif; ?>
									<?php endif; ?>
								</td>
							<?php endforeach; ?>
						</tr>
					<?php endforeach; ?>
				</tbody>
			<?php endforeach; ?>

			<?php if ( $acp_extra ) : ?>
				<tbody>
					<tr class="acp-cmp__grp">
						<th scope="rowgroup" colspan="<?php echo (int) $acp_n + 1; ?>"><span><?php esc_html_e( 'Rating', 'affilinode' ); ?></span></th>
					</tr>
					<?php foreach ( $acp_extra as $acp_key => [ $acp_label, $acp_icon, $acp_get ] ) : ?>
						<tr class="acp-cmp__list">
							<th scope="row"><?php echo esc_html( $acp_label ); ?></th>
							<?php foreach ( $columns as $acp_ci => $acp_col ) : ?>
								<td<?php echo $acp_ci === $acp_hl ? ' class="is-hl"' : ''; ?>>
									<?php $acp_entries = array_filter( (array) $acp_get( $acp_col['product'] ), 'is_string' ); ?>
									<?php if ( $acp_entries ) : ?>
										<ul class="acp-list acp-list--<?php echo 'cross' === $acp_icon ? 'con' : 'pro'; ?>">
											<?php foreach ( $acp_entries as $acp_entry ) : ?>
												<li><?php echo wp_kses( View::icon( $acp_icon ), View::allowed_html() ); ?><span><?php echo esc_html( $acp_entry ); ?></span></li>
											<?php endforeach; ?>
										</ul>
									<?php else : ?>
										<span class="acp-na" aria-hidden="true">–</span><span class="acp-sr"><?php esc_html_e( 'not specified', 'affilinode' ); ?></span>
									<?php endif; ?>
								</td>
							<?php endforeach; ?>
						</tr>
					<?php endforeach; ?>
				</tbody>
			<?php endif; ?>
		</table>
	</div>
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
</div>
