<?php
/**
 * Kompatibilitäts-Check – [affilinode_compat system="…" type="…" product="…"] (#107).
 *
 * Ein GET-Formular: Ohne JavaScript schicken Systemauswahl und Seitenknöpfe die Seite mit acc_system bzw. acc_page
 * neu ab (teilbare Adresse). assets/js/compat.js blendet nur ein Suchfeld über der Auswahl ein, das die Liste der
 * Systeme beim Tippen eingrenzt.
 *
 * @var string                     $uid     Kennung der Instanz (Präfix aller IDs).
 * @var string                     $title   Überschrift.
 * @var array<string, string>      $keep    Fremde Adress-Parameter, die erhalten bleiben.
 * @var array<int, array>          $groups  CompatCheck::groups() – wählbare Systeme nach Art.
 * @var array                      $compat  mode (list|check), choose, system, system_label, check (verdict, reason,
 *                                          sources) oder null, product_title.
 * @var string                     $notice  Hinweis für Besucher (z. B. unbekanntes System).
 * @var bool                       $failed  Die API war nicht erreichbar.
 * @var int                        $total   Trefferzahl (Liste).
 * @var int                        $page    Aktuelle Seite.
 * @var int[]                      $pages   Seitenknöpfe (0 = Lücke).
 * @var int                        $last    Letzte Seite.
 * @var array<int, array>          $entries Treffer bzw. das geprüfte Produkt (Einträge wie bei Listen, badge = Beleg).
 * @var string                     $layout  grid|rows
 * @var int                        $columns Spalten im Grid.
 * @var array                      $ctx     Darstellungskontext.
 * @var \AffiliateCentral\Renderer $renderer Renderer.
 * @package AffiliateCentral
 */

use AffiliateCentral\Amp;
use AffiliateCentral\CompatCheck;

defined( 'ABSPATH' ) || exit;

$acp_p      = CompatCheck::PARAM;
$acp_mode   = (string) ( $compat['mode'] ?? 'list' );
$acp_system = (string) ( $compat['system'] ?? '' );
$acp_label  = (string) ( $compat['system_label'] ?? $acp_system );
$acp_check  = is_array( $compat['check'] ?? null ) ? $compat['check'] : null;
$acp_choose = ! empty( $compat['choose'] );
$acp_status = '';
if ( 'list' === $acp_mode && '' !== $acp_system ) {
	if ( $failed ) {
		$acp_status = __( 'The compatibility check is unavailable right now.', 'affilinode' );
	} else {
		/* translators: 1: number of products, 2: system, e.g. Zigbee2MQTT */
		$acp_status = sprintf( _n( '%1$s product compatible with %2$s', '%1$s products compatible with %2$s', $total, 'affilinode' ), number_format_i18n( $total ), $acp_label );
		if ( $last > 1 ) {
			/* translators: 1: current page, 2: number of pages */
			$acp_status .= ' · ' . sprintf( __( 'page %1$d of %2$d', 'affilinode' ), $page, $last );
		}
	}
}
?>
<section class="acp-compat" id="<?php echo esc_attr( $uid ); ?>" aria-labelledby="<?php echo esc_attr( $uid ); ?>-t">
	<h2 class="acp-list__title acp-compat__title" id="<?php echo esc_attr( $uid ); ?>-t"><?php echo esc_html( $title ); ?></h2>
	<form class="acp-compat__form" method="get"<?php Amp::print_form_attrs(); ?>>
		<?php foreach ( $keep as $acp_name => $acp_value ) : ?>
			<input type="hidden" name="<?php echo esc_attr( $acp_name ); ?>" value="<?php echo esc_attr( $acp_value ); ?>">
		<?php endforeach; ?>
		<?php if ( $acp_choose && $groups ) : ?>
			<div class="acp-compat__pick" data-acp-compat>
				<label class="acp-compat__label" for="<?php echo esc_attr( $uid ); ?>-s"><?php esc_html_e( 'Your system', 'affilinode' ); ?></label>
				<?php // Ohne JavaScript unsichtbar; compat.js zeigt es und grenzt die Auswahl beim Tippen ein. ?>
				<input class="acp-compat__filter" id="<?php echo esc_attr( $uid ); ?>-f" type="search" hidden autocomplete="off"
					placeholder="<?php esc_attr_e( 'Search systems …', 'affilinode' ); ?>" aria-label="<?php esc_attr_e( 'Search systems', 'affilinode' ); ?>" aria-controls="<?php echo esc_attr( $uid ); ?>-s" data-acp-compat-filter>
				<div class="acp-compat__row">
					<select class="acp-compat__select" id="<?php echo esc_attr( $uid ); ?>-s" name="<?php echo esc_attr( $acp_p ); ?>system" required>
						<option value=""><?php esc_html_e( '— Choose your system —', 'affilinode' ); ?></option>
						<?php foreach ( $groups as $acp_group ) : ?>
							<optgroup label="<?php echo esc_attr( (string) $acp_group['label'] ); ?>">
								<?php foreach ( (array) $acp_group['systems'] as $acp_option ) : ?>
									<option value="<?php echo esc_attr( (string) $acp_option['key'] ); ?>"<?php selected( (string) $acp_option['key'], $acp_system ); ?>><?php echo esc_html( 'list' === $acp_mode && $acp_option['count'] > 0 ? sprintf( '%s (%s)', $acp_option['label'], number_format_i18n( (int) $acp_option['count'] ) ) : (string) $acp_option['label'] ); ?></option>
								<?php endforeach; ?>
							</optgroup>
						<?php endforeach; ?>
					</select>
					<button class="acp-btn acp-compat__submit" type="submit"><?php echo 'check' === $acp_mode ? esc_html__( 'Check', 'affilinode' ) : esc_html__( 'Show products', 'affilinode' ); ?></button>
				</div>
			</div>
		<?php elseif ( $acp_choose && $failed && '' === $acp_system ) : ?>
			<p class="acp-compat__empty"><?php esc_html_e( 'The compatibility check is unavailable right now.', 'affilinode' ); ?></p>
		<?php endif; ?>
		<?php if ( '' !== $notice ) : ?>
			<p class="acp-compat__notice" role="alert"><?php echo esc_html( $notice ); ?></p>
		<?php endif; ?>

		<?php if ( 'check' === $acp_mode ) : ?>
			<?php if ( $acp_check ) : ?>
				<?php
				$acp_verdict = CompatCheck::verdict( $acp_check['verdict'] ?? '' );
				$acp_icon    = array(
					'yes'     => '✓',
					'no'      => '✕',
					'unknown' => '?',
				)[ $acp_verdict ];
				?>
				<div class="acp-compat__verdict acp-compat__verdict--<?php echo esc_attr( $acp_verdict ); ?>">
					<p class="acp-compat__answer"><span class="acp-compat__icon" aria-hidden="true"><?php echo esc_html( $acp_icon ); ?></span><strong><?php echo esc_html( CompatCheck::verdict_title( $acp_verdict, $acp_label ) ); ?></strong></p>
					<?php if ( '' !== (string) ( $acp_check['reason'] ?? '' ) ) : ?>
						<p class="acp-compat__reason"><?php echo esc_html( (string) $acp_check['reason'] ); ?></p>
					<?php endif; ?>
					<?php if ( ! empty( $acp_check['sources'] ) ) : ?>
						<p class="acp-compat__sources">
							<?php echo esc_html( _n( 'Source:', 'Sources:', count( $acp_check['sources'] ), 'affilinode' ) ); ?>
							<?php foreach ( $acp_check['sources'] as $acp_i => $acp_source ) : ?>
								<?php echo $acp_i > 0 ? ', ' : ''; ?>
								<?php if ( '' !== $acp_source['url'] ) : ?>
									<a href="<?php echo esc_url( $acp_source['url'] ); ?>" rel="nofollow noopener" target="_blank"><?php echo esc_html( $acp_source['label'] ); ?><span class="acp-sr"> <?php esc_html_e( '(opens in a new tab)', 'affilinode' ); ?></span></a><?php else : ?><?php echo esc_html( $acp_source['label'] ); ?><?php endif; ?>
							<?php endforeach; ?>
						</p>
					<?php endif; ?>
				</div>
			<?php elseif ( '' === $acp_system && $acp_choose && $groups ) : ?>
				<p class="acp-compat__hint"><?php esc_html_e( 'Choose your system to check whether this product fits.', 'affilinode' ); ?></p>
			<?php elseif ( $failed ) : ?>
				<p class="acp-compat__empty"><?php esc_html_e( 'The compatibility check is unavailable right now.', 'affilinode' ); ?></p>
			<?php endif; ?>
			<?php if ( $entries ) : ?>
				<?php
				$renderer->part(
					'list',
					array(
						'list'       => null,
						'entries'    => $entries,
						'layout'     => 'rows',
						'row'        => 'horizontal',
						'columns'    => $columns,
						'show_title' => false,
						'ranking'    => false,
						'ctx'        => $ctx,
					)
				);
				?>
			<?php endif; ?>
		<?php elseif ( '' !== $acp_system ) : ?>
			<p class="acp-compat__status" role="status"><?php echo esc_html( $acp_status ); ?></p>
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
				<p class="acp-compat__empty"><?php esc_html_e( 'No products with compatibility information for this system yet.', 'affilinode' ); ?></p>
			<?php endif; ?>
			<?php if ( $pages ) : ?>
				<nav class="acp-search__pages acp-compat__pages" aria-label="<?php esc_attr_e( 'Pages', 'affilinode' ); ?>">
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
				</nav>
			<?php endif; ?>
		<?php elseif ( $acp_choose && $groups ) : ?>
			<p class="acp-compat__hint"><?php esc_html_e( 'Choose your system to see the products that fit it.', 'affilinode' ); ?></p>
		<?php endif; ?>
	</form>
</section>
