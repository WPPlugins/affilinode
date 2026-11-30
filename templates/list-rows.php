<?php
/**
 * Einträge untereinander – [affilinode_list template="list"] (waagerechte Boxen mit Platznummer) und [affilinode_products template="horizontal|compact|box"].
 *
 * @var array<int, array>          $entries  Einträge: item, position, badge, note.
 * @var string                     $row      horizontal|compact|box
 * @var bool                       $ranking  Platznummern anzeigen.
 * @var array                      $ctx      Darstellungskontext.
 * @var \AffiliateCentral\Renderer $renderer Renderer.
 * @package AffiliateCentral
 */

defined( 'ABSPATH' ) || exit;

$acp_row = in_array( $row, array( 'horizontal', 'compact', 'box' ), true ) ? $row : 'horizontal';
?>
<ol class="acp-rows acp-rows--<?php echo esc_attr( $acp_row ); ?>" role="list">
	<?php foreach ( $entries as $acp_index => $acp_entry ) : ?>
		<li class="acp-rows__item">
			<?php
			$renderer->part(
				'product-' . $acp_row,
				array(
					'item'    => $acp_entry['item'],
					'entry'   => $acp_entry + array( 'ranking' => $ranking ),
					'in_list' => true,
					'ctx'     => array(
						'position' => $acp_entry['position'] ?? $acp_index + 1,
					) + $ctx,
				)
			);
			?>
		</li>
	<?php endforeach; ?>
</ol>
