<?php
/**
 * Produktdetails – [affilinode_details id="…" show="description,proscons,specs" heading="2"].
 *
 * Beschreibung (langer Text, sonst der kurze), Vor- und Nachteile und das Datenblatt als Tabelle je Gruppe.
 * Leere Abschnitte fallen weg; ist alles leer, gibt das Template nichts aus (Redakteure sehen dann einen Hinweis).
 *
 * Überschreibbar im Theme: {theme}/affilinode/product-details.php
 *
 * @var array                      $item     Anzeige-Modell (siehe Presenter::item()).
 * @var array                      $ctx      Darstellungskontext (show: Abschnitte, heading: Ebene der Überschriften 2|3).
 * @var \AffiliateCentral\Renderer $renderer Renderer.
 * @package AffiliateCentral
 */

defined( 'ABSPATH' ) || exit;

$acp_p     = $item['product'];
$acp_show  = (array) ( $ctx['show'] ?? array( 'description', 'proscons', 'specs' ) );
$acp_level = 3 === (int) ( $ctx['heading'] ?? 2 ) ? 3 : 2;
$acp_h     = 'h' . $acp_level;
$acp_sub   = 'h' . ( $acp_level + 1 );

// Beschreibung: der lange Text (HTML aus affilinode, gefiltert wie in der Box), sonst der kurze.
$acp_long  = '';
$acp_short = '';
if ( in_array( 'description', $acp_show, true ) ) {
	$acp_long  = trim( (string) ( $acp_p['texts']['long'] ?? '' ) );
	$acp_long  = '' !== trim( wp_strip_all_tags( $acp_long ) ) ? $acp_long : '';
	$acp_short = '' === $acp_long ? trim( (string) ( $acp_p['texts']['short'] ?? '' ) ) : '';
}
$acp_text = '' !== $acp_long || '' !== $acp_short;

$acp_pc = null;
if ( in_array( 'proscons', $acp_show, true ) ) {
	$acp_pros = array_filter( (array) ( $acp_p['prosCons']['pros'] ?? array() ), static fn( $v ) => is_string( $v ) && '' !== trim( $v ) );
	$acp_cons = array_filter( (array) ( $acp_p['prosCons']['cons'] ?? array() ), static fn( $v ) => is_string( $v ) && '' !== trim( $v ) );
	$acp_pc   = $acp_pros || $acp_cons ? array(
		'pros' => array_values( $acp_pros ),
		'cons' => array_values( $acp_cons ),
	) : null;
}

// Datenblatt: nur Zeilen mit Bezeichnung und Wert, nur Gruppen mit Zeilen.
$acp_groups = array();
if ( in_array( 'specs', $acp_show, true ) ) {
	foreach ( (array) ( $acp_p['specs'] ?? array() ) as $acp_group ) {
		$acp_rows = array();
		foreach ( (array) ( $acp_group['items'] ?? array() ) as $acp_spec ) {
			$acp_label = trim( (string) ( $acp_spec['label'] ?? '' ) );
			$acp_value = trim( (string) ( $acp_spec['value'] ?? '' ) );
			if ( '' !== $acp_label && '' !== $acp_value ) {
				$acp_rows[] = array(
					'label' => $acp_label,
					'value' => $acp_value,
					'key'   => 'key' === ( $acp_spec['importance'] ?? '' ),
				);
			}
		}
		if ( $acp_rows ) {
			$acp_groups[] = array(
				'label' => trim( (string) ( $acp_group['group'] ?? '' ) ),
				'rows'  => $acp_rows,
			);
		}
	}
}

if ( ! $acp_text && ! $acp_pc && ! $acp_groups ) {
	return;
}
?>
<div class="acp-details">
	<?php if ( $acp_text || $acp_pc ) : ?>
		<section class="acp-details__sec acp-details__sec--text">
			<<?php echo esc_attr( $acp_h ); ?> class="acp-details__h"><?php echo esc_html( $acp_text ? __( 'Description', 'affilinode' ) : __( 'Pros and cons', 'affilinode' ) ); ?></<?php echo esc_attr( $acp_h ); ?>>
			<?php if ( '' !== $acp_long ) : ?>
				<div class="acp-prose"<?php \AffiliateCentral\View::print_attrs( \AffiliateCentral\View::lang( $acp_p, 'long' ) ); ?>><?php echo wp_kses_post( $acp_long ); ?></div>
			<?php elseif ( '' !== $acp_short ) : ?>
				<div class="acp-prose"<?php \AffiliateCentral\View::print_attrs( \AffiliateCentral\View::lang( $acp_p, 'short' ) ); ?>><p><?php echo esc_html( $acp_short ); ?></p></div>
			<?php endif; ?>
			<?php
			if ( $acp_pc ) {
				$renderer->part( 'partials/proscons', array( 'pros_cons' => $acp_pc ) );
			}
			?>
		</section>
	<?php endif; ?>

	<?php if ( $acp_groups ) : ?>
		<section class="acp-details__sec acp-details__sec--specs">
			<<?php echo esc_attr( $acp_h ); ?> class="acp-details__h"><?php esc_html_e( 'Technical data', 'affilinode' ); ?></<?php echo esc_attr( $acp_h ); ?>>
			<?php foreach ( $acp_groups as $acp_group ) : ?>
				<div class="acp-specs">
					<?php if ( '' !== $acp_group['label'] ) : ?>
						<<?php echo esc_attr( $acp_sub ); ?> class="acp-specs__h"><?php echo esc_html( $acp_group['label'] ); ?></<?php echo esc_attr( $acp_sub ); ?>>
					<?php endif; ?>
					<table class="acp-specs__t">
						<?php /* translators: %s: product title */ ?>
						<caption class="acp-sr"><?php echo esc_html( '' !== $acp_group['label'] ? $acp_group['label'] : sprintf( __( 'Technical data: %s', 'affilinode' ), $acp_p['title'] ) ); ?></caption>
						<tbody>
							<?php foreach ( $acp_group['rows'] as $acp_row ) : ?>
								<tr<?php echo $acp_row['key'] ? ' class="is-key"' : ''; ?>>
									<th scope="row"><?php echo esc_html( $acp_row['label'] ); ?></th>
									<td><?php echo esc_html( $acp_row['value'] ); ?></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				</div>
			<?php endforeach; ?>
			<?php $renderer->part( 'partials/sources', array( 'sources' => $item['sources'] ?? array() ) ); ?>
		</section>
	<?php endif; ?>
</div>
