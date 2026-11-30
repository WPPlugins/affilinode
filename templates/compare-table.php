<?php
/**
 * Vergleichstabelle mit gewählten Zeilen – gespeicherte Tabelle aus dem Dashboard ([affilinode_compare table="…"])
 * oder ad hoc ([affilinode_compare ids="…" rows="price,rating,field:display_size"]).
 *
 * Bild und Titel stehen im Spaltenkopf (sofern als Zeile gewählt; ohne Titelzeile bleibt der Name für Screenreader),
 * alle übrigen Zeilen in der gewählten Reihenfolge darunter. Eigene Texte werden escaped, Ja/Nein erscheint als
 * Symbol mit Text für Screenreader. Mobil scrollt die Tabelle waagerecht wie die Standard-Vergleichstabelle.
 *
 * @var array<int, array>          $columns   Anzeige-Modelle je Spalte (ggf. ersetzt).
 * @var array<int, array>          $rows      Zeilen (Presenter::table_rows() bzw. adhoc_table_rows()).
 * @var int                        $highlight Spalte des hervorgehobenen Produkts (-1 = keine).
 * @var string                     $badge     Badge der hervorgehobenen Spalte, '' = keiner.
 * @var string                     $summary   Vergleichstext aus affilinode (leer = keiner vorhanden).
 * @var array                      $ctx       Darstellungskontext.
 * @var array<int, array>          $sources   Datenquellen mit Nennungspflicht (Presenter::attributions()).
 * @var \AffiliateCentral\Renderer $renderer  Renderer.
 * @package AffiliateCentral
 */

use AffiliateCentral\Rating;
use AffiliateCentral\View;

defined( 'ABSPATH' ) || exit;

$acp_hl     = (int) ( $highlight ?? -1 );
$acp_badge  = (string) ( $badge ?? '' );
$acp_n      = count( $columns );
$acp_keys   = array_column( $rows, 'key' );
$acp_image  = in_array( 'image', $acp_keys, true );
$acp_title  = in_array( 'title', $acp_keys, true );
$acp_titles = implode( ', ', array_map( static fn( $c ) => $c['product']['title'], $columns ) );
$acp_mark   = (bool) array_filter( array_column( $columns, 'marker' ) );

// Standardbeschriftungen; eigene Beschriftung der Tabelle hat Vorrang
$acp_labels = array(
	'rating'     => __( 'Rating', 'affilinode' ),
	'review'     => __( 'Test rating', 'affilinode' ),
	'price'      => __( 'Price', 'affilinode' ),
	'button'     => __( 'Offer', 'affilinode' ),
	'pros'       => __( 'Pros', 'affilinode' ),
	'cons'       => __( 'Cons', 'affilinode' ),
	'highlights' => __( 'Highlights', 'affilinode' ),
);
$acp_lists  = array(
	'pros'       => array( 'check', static fn( $p ) => (array) ( $p['prosCons']['pros'] ?? array() ) ),
	'cons'       => array( 'cross', static fn( $p ) => (array) ( $p['prosCons']['cons'] ?? array() ) ),
	'highlights' => array( 'check', static fn( $p ) => (array) ( $p['highlights'] ?? array() ) ),
);

// Zeilen im Tabellenkörper: ohne Bild und Titel (Spaltenkopf), Listen nur, wenn ein Produkt Einträge hat
$acp_body = array();
foreach ( $rows as $acp_row ) {
	if ( 'standard' === $acp_row['type'] && in_array( $acp_row['key'], array( 'image', 'title' ), true ) ) {
		continue;
	}
	if ( 'standard' === $acp_row['type'] && isset( $acp_lists[ $acp_row['key'] ] ) ) {
		$acp_has = false;
		foreach ( $columns as $acp_col ) {
			$acp_has = $acp_has || (bool) array_filter( $acp_lists[ $acp_row['key'] ][1]( $acp_col['product'] ), 'is_string' );
		}
		if ( ! $acp_has ) {
			continue;
		}
	}
	// Testnote nur, wenn mindestens ein Produkt eine Testbewertung hat
	if ( 'standard' === $acp_row['type'] && 'review' === $acp_row['key'] && ! array_filter( array_map( static fn( $c ) => Rating::model( $c['product'] ), $columns ) ) ) {
		continue;
	}
	$acp_body[] = $acp_row;
}
$acp_has_same = (bool) array_filter( $acp_body, static fn( $r ) => 'standard' !== $r['type'] && ! $r['differs'] );
$acp_na       = '<span class="acp-na" aria-hidden="true">–</span><span class="acp-sr">' . esc_html__( 'not specified', 'affilinode' ) . '</span>';
?>
<div class="acp-card acp-cmp acp-cmp--table" data-acp-compare>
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
		<table class="acp-cmp__t acp-cmp__t--table<?php echo $acp_mark ? ' has-mark' : ''; ?>" style="--acp-n:<?php echo (int) $acp_n; ?>">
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
								<?php if ( $acp_image ) : ?>
									<div class="acp-cmp__img">
										<?php if ( $acp_p['badge'] ) : ?>
											<span class="<?php echo esc_attr( View::badge_class( (string) $acp_p['badge'], 'acp-badge--sm' ) ); ?>"><?php echo esc_html( $acp_p['badge'] ); ?></span>
										<?php endif; ?>
										<?php echo wp_kses( View::img( $acp_p['images'][0] ?? null, array( 'sizes' => '(max-width: 640px) 160px, 200px', 'alt' => $acp_p['title'] ) ), View::allowed_html(), View::protocols() ); ?>
									</div>
								<?php endif; ?>
								<?php if ( $acp_mark && $acp_col['marker'] ) : ?>
									<span class="acp-cmp__mark"><?php echo wp_kses( View::icon( 'swap' ), View::allowed_html() ); ?><span><?php echo esc_html( $acp_col['marker'] ); ?></span></span>
								<?php endif; ?>
								<span class="acp-cmp__name<?php echo $acp_title ? '' : ' acp-sr is-sr'; ?>"><?php echo esc_html( $acp_p['title'] ); ?></span>
							</div>
						</th>
					<?php endforeach; ?>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $acp_body as $acp_row ) : ?>
					<?php
					$acp_key   = (string) $acp_row['key'];
					$acp_label = '' !== $acp_row['label'] ? $acp_row['label'] : (string) ( $acp_labels[ $acp_key ] ?? $acp_key );
					$acp_class = trim( ( isset( $acp_lists[ $acp_key ] ) ? 'acp-cmp__list' : '' ) . ( 'button' === $acp_key || 'price' === $acp_key ? ' acp-cmp__buyrow' : '' ) );
					?>
					<tr<?php echo ( 'standard' === $acp_row['type'] || $acp_row['differs'] ? '' : ' data-acp-same' ) . ( '' !== $acp_class ? ' class="' . esc_attr( $acp_class ) . '"' : '' ); ?>>
						<th scope="row"><?php echo esc_html( $acp_label ); ?></th>
						<?php foreach ( $columns as $acp_ci => $acp_col ) : ?>
							<?php
							$acp_best = 'field' === $acp_row['type'] && in_array( $acp_ci, $acp_row['best'], true );
							$acp_td   = trim( ( $acp_best ? 'is-best' : '' ) . ( $acp_ci === $acp_hl ? ' is-hl' : '' ) );
							?>
							<td<?php echo '' !== $acp_td ? ' class="' . esc_attr( $acp_td ) . '"' : ''; ?>>
								<?php if ( 'standard' === $acp_row['type'] ) : ?>
									<?php if ( 'price' === $acp_key ) : ?>
										<?php if ( $acp_col['purchasable'] ) : ?>
											<?php $renderer->part( 'partials/price', array( 'offer' => $acp_col['best'] ) ); ?>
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
									<?php elseif ( 'button' === $acp_key ) : ?>
										<?php if ( $acp_col['purchasable'] ) : ?>
											<div class="acp-cmp__buy">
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
											</div>
										<?php else : ?>
											<?php echo wp_kses( $acp_na, View::allowed_html() ); ?>
										<?php endif; ?>
									<?php elseif ( 'rating' === $acp_key ) : ?>
										<?php $acp_stars = View::stars( $acp_col['product']['rating'], false ); ?>
										<?php if ( '' !== $acp_stars ) : ?>
											<?php echo wp_kses( $acp_stars, View::allowed_html() ); ?>
										<?php else : ?>
											<?php echo wp_kses( $acp_na, View::allowed_html() ); ?>
										<?php endif; ?>
									<?php elseif ( 'review' === $acp_key ) : ?>
										<?php $acp_review = Rating::model( $acp_col['product'] ); ?>
										<?php if ( $acp_review ) : ?>
											<?php
											$renderer->part(
												'partials/review-badge',
												array(
													'review'  => $acp_review,
													'compact' => true,
												)
											);
											?>
										<?php else : ?>
											<?php echo wp_kses( $acp_na, View::allowed_html() ); ?>
										<?php endif; ?>
									<?php elseif ( isset( $acp_lists[ $acp_key ] ) ) : ?>
										<?php
										[ $acp_icon, $acp_get ] = $acp_lists[ $acp_key ];
										$acp_entries            = array_filter( (array) $acp_get( $acp_col['product'] ), 'is_string' );
										?>
										<?php if ( $acp_entries ) : ?>
											<ul class="acp-list acp-list--<?php echo 'cross' === $acp_icon ? 'con' : 'pro'; ?>">
												<?php foreach ( $acp_entries as $acp_entry ) : ?>
													<li><?php echo wp_kses( View::icon( $acp_icon ), View::allowed_html() ); ?><span><?php echo esc_html( $acp_entry ); ?></span></li>
												<?php endforeach; ?>
											</ul>
										<?php else : ?>
											<?php echo wp_kses( $acp_na, View::allowed_html() ); ?>
										<?php endif; ?>
									<?php endif; ?>
								<?php else : ?>
									<?php $acp_value = $acp_row['values'][ $acp_ci ] ?? null; ?>
									<?php if ( 'yesno' === $acp_row['kind'] && is_bool( $acp_value ) ) : ?>
										<span class="acp-yn acp-yn--<?php echo $acp_value ? 'yes' : 'no'; ?>">
											<?php echo wp_kses( View::icon( $acp_value ? 'check' : 'cross' ), View::allowed_html() ); ?>
											<span class="acp-sr"><?php echo $acp_value ? esc_html__( 'Yes', 'affilinode' ) : esc_html__( 'No', 'affilinode' ); ?></span>
										</span>
									<?php elseif ( is_string( $acp_value ) && '' !== $acp_value ) : ?>
										<span class="acp-cmp__text"><?php echo esc_html( $acp_value ); ?></span>
										<?php if ( $acp_best ) : ?>
											<?php echo wp_kses( View::icon( 'check' ), View::allowed_html() ); ?><span class="acp-sr"><?php esc_html_e( '(best value)', 'affilinode' ); ?></span>
										<?php endif; ?>
									<?php else : ?>
										<?php echo wp_kses( $acp_na, View::allowed_html() ); ?>
									<?php endif; ?>
								<?php endif; ?>
							</td>
						<?php endforeach; ?>
					</tr>
				<?php endforeach; ?>
			</tbody>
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
