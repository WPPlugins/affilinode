<?php
/**
 * Produktbox mit Beschreibung – [affilinode_product id="…" template="box" more="1"].
 *
 * Überschreibbar im Theme: {theme}/affilinode/product-box.php
 *
 * @var array                      $item     Anzeige-Modell (siehe Presenter::item()).
 * @var array                      $ctx      Darstellungskontext.
 * @var \AffiliateCentral\Renderer $renderer Renderer.
 * @package AffiliateCentral
 */

use AffiliateCentral\View;

defined( 'ABSPATH' ) || exit;

$acp_p    = $item['product'];
$acp_best = $item['best'];
// „Mehr erfahren“ entfällt mit more="0" (Produktseite: Beschreibung und Vor-/Nachteile stehen dort darunter).
$acp_more = ( $ctx['more'] ?? true ) && ( ! empty( $acp_p['texts']['long'] ) || ! empty( $acp_p['prosCons']['pros'] ) || ! empty( $acp_p['prosCons']['cons'] ) );
?>
<article class="acp-card acp-box<?php echo $item['purchasable'] || ! empty( $item['link_offers'] ) ? '' : ' is-unavailable'; ?>"<?php View::print_attrs( View::content_attr_list( $item, $ctx ) ); ?>>
	<?php $renderer->part( 'partials/notice', array( 'item' => $item ) ); ?>
	<div class="acp-box__grid">
		<div class="acp-box__media">
			<?php
			$renderer->part(
				'partials/gallery',
				array(
					'product' => $acp_p,
					'thumbs'  => $ctx['thumbs'] ?? true,
					'sizes'   => '(max-width: 640px) 90vw, 260px',
				)
			);
			?>
		</div>

		<div class="acp-box__main">
			<div class="acp-head">
				<?php if ( $acp_p['badge'] || $acp_p['brand'] ) : ?>
					<p class="acp-kicker">
						<?php if ( $acp_p['badge'] ) : ?>
							<span class="<?php echo esc_attr( View::badge_class( (string) $acp_p['badge'] ) ); ?>"><?php echo esc_html( $acp_p['badge'] ); ?></span>
						<?php endif; ?>
						<?php if ( $acp_p['brand'] ) : ?>
							<span class="acp-brand"><?php echo esc_html( $acp_p['brand'] ); ?></span>
						<?php endif; ?>
					</p>
				<?php endif; ?>
				<h3 class="acp-title"<?php View::print_attrs( View::lang( $acp_p, 'title' ) ); ?>><?php echo esc_html( $acp_p['title'] ); ?></h3>
				<?php echo wp_kses( View::stars( $acp_p['rating'] ), View::allowed_html() ); ?>
				<?php $renderer->part( 'partials/review-badge', array( 'review' => $item['review'] ?? null ) ); ?>
			</div>

			<?php
			$renderer->part(
				'partials/variants',
				array(
					'product' => $acp_p,
					'item'    => $item,
					'ctx'     => $ctx,
				)
			);
			?>
			<?php $renderer->part( 'partials/highlights', array( 'product' => $acp_p ) ); ?>

			<?php if ( ! empty( $acp_p['texts']['short'] ) ) : ?>
				<p class="acp-text"<?php View::print_attrs( View::lang( $acp_p, 'short' ) ); ?>><?php echo esc_html( $acp_p['texts']['short'] ); ?></p>
			<?php endif; ?>

			<?php if ( $acp_more ) : ?>
				<details class="acp-more">
					<summary><span><?php esc_html_e( 'Learn more', 'affilinode' ); ?></span><?php echo wp_kses( View::icon( 'chevron' ), View::allowed_html() ); ?></summary>
					<div class="acp-more__body">
						<?php if ( ! empty( $acp_p['texts']['long'] ) ) : ?>
							<div class="acp-prose"<?php View::print_attrs( View::lang( $acp_p, 'long' ) ); ?>><?php echo wp_kses_post( $acp_p['texts']['long'] ); ?></div>
						<?php endif; ?>
						<?php $renderer->part( 'partials/proscons', array( 'pros_cons' => $acp_p['prosCons'] ) ); ?>
					</div>
				</details>
			<?php endif; ?>
		</div>

		<div class="acp-box__buy">
			<?php $renderer->part( 'partials/box-buy', array( 'item' => $item, 'ctx' => $ctx ) ); ?>
		</div>
	</div>
	<?php $renderer->part( 'partials/ebay', array( 'item' => $item, 'ctx' => $ctx ) ); ?>
	<?php
	if ( ! empty( $ctx['spares'] ) ) {
		$renderer->part( 'partials/spare-parts', array( 'spares' => $ctx['spares'], 'ctx' => $ctx ) );
	}
	?>
	<?php if ( empty( $in_list ) ) : ?>
	<div class="acp-foot">
		<?php
		$renderer->part( 'partials/sources', array( 'sources' => $item['sources'] ?? array() ) );
		$renderer->part(
			'partials/disclaimer',
			array(
				'offers' => array( $acp_best ),
				'ctx'    => $ctx,
			)
		);
		?>
	</div>
	<?php endif; ?>
</article>
