<?php
/**
 * Ersatzteile in der Produktbox – [affilinode_product id="…" spare_parts="1"].
 *
 * Aufklappbar, damit die Box schlank bleibt: je Art eine Überschrift, darunter die Teile als kompakte
 * Zeilen mit Preis und Button. Am Ersatzteil selbst steht stattdessen, zu welchen Geräten es passt.
 *
 * @var array                      $spares   { groups: [{label, entries}], fits: string[] }
 * @var array                      $ctx      Darstellungskontext.
 * @var \AffiliateCentral\Renderer $renderer Renderer.
 * @package AffiliateCentral
 */

use AffiliateCentral\View;

defined( 'ABSPATH' ) || exit;

$acp_groups = (array) ( $spares['groups'] ?? array() );
$acp_fits   = (array) ( $spares['fits'] ?? array() );
if ( ! $acp_groups && ! $acp_fits ) {
	return;
}
$acp_count = array_sum( array_map( static fn( $g ) => count( $g['entries'] ), $acp_groups ) );
$acp_id    = View::uid( 'acp-sp' );
?>
<?php if ( $acp_fits ) : ?>
	<p class="acp-spares__fits">
		<span class="acp-spares__fits-label"><?php esc_html_e( 'Fits:', 'affilinode' ); ?></span>
		<?php echo esc_html( implode( ', ', $acp_fits ) ); ?>
	</p>
<?php endif; ?>
<?php if ( $acp_groups ) : ?>
	<details class="acp-spares" id="<?php echo esc_attr( $acp_id ); ?>">
		<summary class="acp-spares__summary">
			<?php
			/* translators: %s: number of spare parts */
			echo esc_html( sprintf( _n( '%s spare part', '%s spare parts', $acp_count, 'affilinode' ), number_format_i18n( $acp_count ) ) );
			?>
		</summary>
		<?php foreach ( $acp_groups as $acp_group ) : ?>
			<div class="acp-spares__group">
				<h4 class="acp-spares__label"><?php echo esc_html( (string) $acp_group['label'] ); ?></h4>
				<?php
				$renderer->part(
					'list-rows',
					array(
						'entries' => $acp_group['entries'],
						'row'     => 'compact',
						'columns' => 1,
						'ranking' => false,
						'ctx'     => $ctx,
					)
				);
				?>
			</div>
		<?php endforeach; ?>
	</details>
<?php endif; ?>
