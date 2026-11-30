<?php
/**
 * Einheitliches Karten-Grid für [affilinode_list template="grid"] und [affilinode_products template="card"].
 *
 * Reihen wachsen mit der Anzahl der Einträge; die letzte Reihe bleibt linksbündig, Karten werden nicht gestreckt.
 *
 * @var array<int, array>          $entries  Einträge: item, position, badge, note.
 * @var int                        $columns  Maximale Spalten (2–4).
 * @var bool                       $ranking  Platznummern anzeigen.
 * @var array                      $ctx      Darstellungskontext.
 * @var \AffiliateCentral\Renderer $renderer Renderer.
 * @package AffiliateCentral
 */

defined( 'ABSPATH' ) || exit;

$acp_cols  = max( 2, min( 4, (int) $columns ) );
$acp_sizes = sprintf( '(max-width: 640px) 90vw, (max-width: 1024px) 45vw, %dpx', (int) ceil( 1140 / $acp_cols ) );
?>
<ul class="acp-grid acp-grid--c<?php echo (int) $acp_cols; ?>" role="list">
	<?php foreach ( $entries as $acp_index => $acp_entry ) : ?>
		<li class="acp-grid__item">
			<?php
			$renderer->part(
				'product-card',
				array(
					'item'    => $acp_entry['item'],
					'entry'   => $acp_entry + array( 'ranking' => $ranking ),
					'in_list' => true,
					'ctx'     => array(
						'sizes'    => $acp_sizes,
						'position' => $acp_entry['position'] ?? $acp_index + 1,
					) + $ctx,
				)
			);
			?>
		</li>
	<?php endforeach; ?>
</ul>
