<?php
/**
 * Produktsuche mit Facetten – [affilinode_search type="…" facets="brand,price,field:…" per_page="12" view="grid"].
 *
 * Ein GET-Formular: Ohne JavaScript schicken Suchfeld, Filter und Seitenknöpfe die Seite mit den Parametern
 * acs_* neu ab (teilbare Adresse). assets/js/search.js lädt stattdessen live nach und ersetzt nur die Teile mit
 * data-acp-part. Auf schmalen Bildschirmen stehen die Filter in einem ausklappbaren Dialog.
 *
 * @var string                     $uid     Kennung der Instanz (Präfix aller IDs).
 * @var string                     $title   Überschrift (optional).
 * @var array                      $state   Search::state().
 * @var array<string, string>      $keep    Fremde Adress-Parameter, die erhalten bleiben.
 * @var string                     $reset   Adresse ohne Suchparameter ('' = nur per JavaScript).
 * @var array                      $config  Konfiguration für assets/js/search.js.
 * @var array<int, array>          $facets  Facetten der API (productSearchFacet).
 * @var string                     $type    Name der Produktart ('' = alle).
 * @var int                        $total   Trefferzahl.
 * @var int                        $page    Aktuelle Seite.
 * @var int[]                      $pages   Seitenknöpfe (0 = Lücke).
 * @var int                        $last    Letzte Seite.
 * @var array<string, string>      $sorts   Sortierungen (Wert => Beschriftung).
 * @var string                     $sort    Gewählte Sortierung.
 * @var bool                       $failed  Die Suche war nicht erreichbar.
 * @var array<int, array>          $entries Treffer (Einträge wie bei Listen).
 * @var string                     $layout  grid|rows
 * @var int                        $columns Spalten im Grid.
 * @var int                        $active  Anzahl gesetzter Filter.
 * @var array                      $ctx     Darstellungskontext.
 * @var \AffiliateCentral\Renderer $renderer Renderer.
 * @package AffiliateCentral
 */

use AffiliateCentral\Amp;
use AffiliateCentral\Search;

defined( 'ABSPATH' ) || exit;

$acp_p        = Search::PARAM;
$acp_panel    = Amp::is_request() ? 'div' : 'dialog';
$acp_currency = static fn( ?string $code ): string => match ( (string) $code ) {
	'EUR' => '€',
	'GBP' => '£',
	'USD' => '$',
	default => (string) $code,
};
$acp_q = (string) $state['q'];
if ( $failed ) {
	$acp_status = __( 'Search is unavailable right now.', 'affilinode' );
} elseif ( '' !== $acp_q ) {
	/* translators: 1: number of products, 2: search term */
	$acp_status = sprintf( _n( '%1$s product for “%2$s”', '%1$s products for “%2$s”', $total, 'affilinode' ), number_format_i18n( $total ), $acp_q );
} else {
	/* translators: %s: number of products */
	$acp_status = sprintf( _n( '%s product', '%s products', $total, 'affilinode' ), number_format_i18n( $total ) );
}
if ( ! $failed && $last > 1 ) {
	/* translators: 1: current page, 2: number of pages */
	$acp_status .= ' · ' . sprintf( __( 'page %1$d of %2$d', 'affilinode' ), $page, $last );
}
?>
<section class="acp-search" id="<?php echo esc_attr( $uid ); ?>" data-acp-search="<?php echo esc_attr( (string) wp_json_encode( $config ) ); ?>"<?php echo '' !== $title ? ' aria-labelledby="' . esc_attr( $uid ) . '-t"' : ' aria-label="' . esc_attr__( 'Product search', 'affilinode' ) . '"'; ?>>
	<?php if ( '' !== $title ) : ?>
		<h2 class="acp-list__title" id="<?php echo esc_attr( $uid ); ?>-t"><?php echo esc_html( $title ); ?></h2>
	<?php endif; ?>
	<form class="acp-search__form" method="get"<?php Amp::print_form_attrs(); ?> role="search">
		<?php foreach ( $keep as $acp_name => $acp_value ) : ?>
			<input type="hidden" name="<?php echo esc_attr( $acp_name ); ?>" value="<?php echo esc_attr( $acp_value ); ?>">
		<?php endforeach; ?>
		<div class="acp-search__bar">
			<label class="acp-sr" for="<?php echo esc_attr( $uid ); ?>-q"><?php echo '' !== $type ? esc_html( sprintf( /* translators: %s: product type, e.g. Smartphones */ __( 'Search %s', 'affilinode' ), $type ) ) : esc_html__( 'Search products', 'affilinode' ); ?></label>
			<input class="acp-search__input" id="<?php echo esc_attr( $uid ); ?>-q" type="search" name="<?php echo esc_attr( $acp_p ); ?>q" value="<?php echo esc_attr( $acp_q ); ?>" maxlength="200" autocomplete="off" enterkeyhint="search"
				placeholder="<?php echo '' !== $type ? esc_attr( sprintf( /* translators: %s: product type, e.g. Smartphones */ __( 'Search %s …', 'affilinode' ), $type ) ) : esc_attr__( 'Search products …', 'affilinode' ); ?>"
				aria-controls="<?php echo esc_attr( $uid ); ?>-r">
			<button class="acp-btn acp-search__submit" type="submit"><?php esc_html_e( 'Search', 'affilinode' ); ?></button>
		</div>
		<div class="acp-search__body">
			<?php // Ein <dialog>: auf schmalen Bildschirmen modal (oberste Ebene, Rest inert), sonst offen in der Seitenleiste. AMP kennt kein <dialog> – dort ein <div> (immer offen, ohne search.js). ?>
			<<?php echo esc_html( $acp_panel ); ?> class="acp-search__panel" id="<?php echo esc_attr( $uid ); ?>-panel" aria-labelledby="<?php echo esc_attr( $uid ); ?>-pt"<?php echo 'dialog' === $acp_panel ? ' open' : ''; ?>>
				<div class="acp-search__panel-head">
					<h3 class="acp-search__panel-title" id="<?php echo esc_attr( $uid ); ?>-pt" tabindex="-1"><?php esc_html_e( 'Filter', 'affilinode' ); ?></h3>
					<button type="button" class="acp-search__close" data-acp-close aria-label="<?php esc_attr_e( 'Close filters', 'affilinode' ); ?>">×</button>
				</div>
				<div class="acp-search__facets" data-acp-part="facets">
					<?php foreach ( $facets as $acp_facet ) : ?>
						<?php
						$acp_key  = (string) ( $acp_facet['key'] ?? '' );
						$acp_name = $acp_p . 'f[' . $acp_key . ']';
						$acp_fid  = $uid . '-f-' . $acp_key;
						if ( '' === $acp_key || ! preg_match( '/^[a-z0-9_]{1,64}$/', $acp_key ) ) {
							continue;
						}
						?>
						<?php if ( 'range' === ( $acp_facet['type'] ?? '' ) ) : ?>
							<?php
							$acp_range = Search::range( $state, $acp_key );
							$acp_unit  = 'price' === $acp_key ? $acp_currency( $acp_facet['currency'] ?? null ) : (string) ( $acp_facet['unitSymbol'] ?? '' );
							if ( 0 === (int) ( $acp_facet['count'] ?? 0 ) && '' === $acp_range['min'] && '' === $acp_range['max'] ) {
								continue;
							}
							?>
							<fieldset class="acp-search__facet acp-search__facet--range">
								<legend class="acp-search__legend"><?php echo esc_html( (string) $acp_facet['label'] ); ?><?php echo '' !== $acp_unit ? ' <span class="acp-search__unit">(' . esc_html( $acp_unit ) . ')</span>' : ''; ?></legend>
								<div class="acp-search__range">
									<label class="acp-search__bound" for="<?php echo esc_attr( $acp_fid ); ?>-min">
										<span><?php esc_html_e( 'From', 'affilinode' ); ?></span>
										<input id="<?php echo esc_attr( $acp_fid ); ?>-min" type="number" inputmode="decimal" step="any" min="0" name="<?php echo esc_attr( $acp_name ); ?>[min]" value="<?php echo esc_attr( $acp_range['min'] ); ?>" placeholder="<?php echo esc_attr( Search::plain( $acp_facet['min'] ?? null ) ); ?>">
									</label>
									<label class="acp-search__bound" for="<?php echo esc_attr( $acp_fid ); ?>-max">
										<span><?php esc_html_e( 'To', 'affilinode' ); ?></span>
										<input id="<?php echo esc_attr( $acp_fid ); ?>-max" type="number" inputmode="decimal" step="any" min="0" name="<?php echo esc_attr( $acp_name ); ?>[max]" value="<?php echo esc_attr( $acp_range['max'] ); ?>" placeholder="<?php echo esc_attr( Search::plain( $acp_facet['max'] ?? null ) ); ?>">
									</label>
								</div>
							</fieldset>
						<?php else : ?>
							<?php
							$acp_chosen = Search::selected( $state, $acp_key );
							$acp_values = (array) ( $acp_facet['values'] ?? array() );
							if ( ! $acp_values ) {
								continue;
							}
							?>
							<fieldset class="acp-search__facet">
								<legend class="acp-search__legend"><?php echo esc_html( (string) $acp_facet['label'] ); ?></legend>
								<ul class="acp-search__options<?php echo count( $acp_values ) > 8 ? ' acp-search__options--long' : ''; ?>">
									<?php foreach ( $acp_values as $acp_i => $acp_value ) : ?>
										<?php
										$acp_v       = (string) ( $acp_value['value'] ?? '' );
										$acp_checked = ! empty( $acp_value['selected'] ) || in_array( $acp_v, $acp_chosen, true );
										$acp_count   = (int) ( $acp_value['count'] ?? 0 );
										?>
										<li>
											<label class="acp-search__option<?php echo 0 === $acp_count && ! $acp_checked ? ' is-empty' : ''; ?>" for="<?php echo esc_attr( $acp_fid . '-' . $acp_i ); ?>">
												<input id="<?php echo esc_attr( $acp_fid . '-' . $acp_i ); ?>" type="checkbox" name="<?php echo esc_attr( $acp_name ); ?>[]" value="<?php echo esc_attr( $acp_v ); ?>"<?php checked( $acp_checked ); ?><?php disabled( 0 === $acp_count && ! $acp_checked ); ?>>
												<span class="acp-search__label"><?php echo esc_html( (string) ( $acp_value['label'] ?? $acp_v ) ); ?></span>
												<span class="acp-search__count"><?php echo esc_html( number_format_i18n( $acp_count ) ); ?></span>
											</label>
										</li>
									<?php endforeach; ?>
								</ul>
							</fieldset>
						<?php endif; ?>
					<?php endforeach; ?>
				</div>
				<div class="acp-search__panel-foot">
					<button class="acp-btn acp-search__apply" type="submit"><?php esc_html_e( 'Show results', 'affilinode' ); ?></button>
					<a class="acp-search__reset" href="<?php echo esc_url( '' !== $reset ? $reset : '?' ); ?>" data-acp-reset><?php esc_html_e( 'Reset filters', 'affilinode' ); ?></a>
				</div>
			</<?php echo esc_html( $acp_panel ); ?>>
			<div class="acp-search__main" id="<?php echo esc_attr( $uid ); ?>-r">
				<div class="acp-search__toolbar">
					<button type="button" class="acp-search__toggle" aria-expanded="false" aria-controls="<?php echo esc_attr( $uid ); ?>-panel" hidden>
						<?php esc_html_e( 'Filter', 'affilinode' ); ?>
						<span class="acp-search__badge" data-acp-part="active"><?php echo $active > 0 ? (int) $active : ''; ?></span>
					</button>
					<p class="acp-search__status" role="status" aria-live="polite" aria-atomic="true" data-acp-part="status"><?php echo esc_html( $acp_status ); ?></p>
					<label class="acp-search__sort" data-acp-part="sort">
						<span><?php esc_html_e( 'Sort by', 'affilinode' ); ?></span>
						<?php // data-acp-auto: Standard-Sortierung, nicht gewählt – search.js schickt sie nicht mit (mit Suchbegriff gilt dann „Beste Treffer“). ?>
						<select name="<?php echo esc_attr( $acp_p ); ?>sort"<?php echo '' === (string) $state['sort'] ? ' data-acp-auto' : ''; ?>>
							<?php foreach ( $sorts as $acp_value => $acp_label ) : ?>
								<option value="<?php echo esc_attr( (string) $acp_value ); ?>"<?php selected( (string) $acp_value, $sort ); ?>><?php echo esc_html( $acp_label ); ?></option>
							<?php endforeach; ?>
						</select>
					</label>
				</div>
				<div class="acp-search__results" data-acp-part="results">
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
								'ranking'    => false,
								'ctx'        => $ctx,
							)
						);
						?>
					<?php elseif ( ! $failed ) : ?>
						<p class="acp-search__empty"><?php esc_html_e( 'No products match your search. Try fewer filters or another search term.', 'affilinode' ); ?></p>
					<?php endif; ?>
				</div>
				<nav class="acp-search__pages" data-acp-part="pages" aria-label="<?php esc_attr_e( 'Pages', 'affilinode' ); ?>">
					<?php if ( $pages ) : ?>
						<?php if ( $page > 1 ) : ?>
							<button type="submit" class="acp-search__page" name="<?php echo esc_attr( $acp_p ); ?>page" value="<?php echo (int) ( $page - 1 ); ?>" aria-label="<?php esc_attr_e( 'Previous page', 'affilinode' ); ?>">‹</button>
						<?php endif; ?>
						<?php foreach ( $pages as $acp_n ) : ?>
							<?php if ( 0 === $acp_n ) : ?>
								<span class="acp-search__gap" aria-hidden="true">…</span>
							<?php elseif ( $acp_n === $page ) : ?>
								<span class="acp-search__page is-current" aria-current="page"><?php echo (int) $acp_n; ?></span>
							<?php else : ?>
								<button type="submit" class="acp-search__page" name="<?php echo esc_attr( $acp_p ); ?>page" value="<?php echo (int) $acp_n; ?>"><?php echo (int) $acp_n; ?></button>
							<?php endif; ?>
						<?php endforeach; ?>
						<?php if ( $page < $last ) : ?>
							<button type="submit" class="acp-search__page" name="<?php echo esc_attr( $acp_p ); ?>page" value="<?php echo (int) ( $page + 1 ); ?>" aria-label="<?php esc_attr_e( 'Next page', 'affilinode' ); ?>">›</button>
						<?php endif; ?>
					<?php endif; ?>
				</nav>
			</div>
		</div>
	</form>
</section>
