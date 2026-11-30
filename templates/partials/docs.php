<?php
/**
 * Downloads: data sheet, manual, energy label … with a link to the source (docs="1"). Links only – third-party
 * documents are not hosted. Deliberately without classes of its own: the AMP stylesheet has no room left.
 * Can be overridden in the theme: {theme}/affilinode/partials/docs.php
 *
 * @var array<int, array{type: string, title: string, language: string, url: string, pageCount: int, eprelUrl: string}> $documents
 * @package AffiliateCentral
 */

defined( 'ABSPATH' ) || exit;

$documents = (array) ( $args['documents'] ?? array() );
if ( empty( $documents ) ) {
	return;
}

$acp_labels = array(
	'datasheet'    => __( 'Datasheet', 'affilinode' ),
	'manual'       => __( 'User manual', 'affilinode' ),
	'quick_start'  => __( 'Quick start guide', 'affilinode' ),
	'declaration'  => __( 'Declaration of conformity', 'affilinode' ),
	'safety'       => __( 'Safety information', 'affilinode' ),
	'energy_label' => __( 'Energy label', 'affilinode' ),
	'brochure'     => __( 'Brochure', 'affilinode' ),
);
?>
<section class="acp-docs">
	<h4><?php esc_html_e( 'Downloads', 'affilinode' ); ?></h4>
	<ul>
		<?php foreach ( $documents as $acp_doc ) : ?>
			<?php
			$acp_type  = (string) $acp_doc['type'];
			$acp_label = $acp_labels[ $acp_type ] ?? __( 'Document', 'affilinode' );
			$acp_title = '' !== $acp_doc['title'] ? $acp_doc['title'] : $acp_label;
			$acp_note  = array_filter(
				array(
					$acp_label,
					'' !== $acp_doc['language'] ? strtoupper( $acp_doc['language'] ) : '',
					$acp_doc['pageCount'] > 0 ? sprintf( /* translators: %d: number of pages */ _n( '%d page', '%d pages', $acp_doc['pageCount'], 'affilinode' ), $acp_doc['pageCount'] ) : '',
				)
			);
			?>
			<li>
				<a href="<?php echo esc_url( $acp_doc['url'] ); ?>" rel="nofollow noopener" target="_blank"><?php echo esc_html( $acp_title ); ?></a>
				<small><?php echo esc_html( implode( ' · ', $acp_note ) ); ?></small>
				<?php if ( '' !== $acp_doc['eprelUrl'] ) : ?>
					<a href="<?php echo esc_url( $acp_doc['eprelUrl'] ); ?>" rel="nofollow noopener" target="_blank"><?php esc_html_e( 'EPREL entry', 'affilinode' ); ?></a>
				<?php endif; ?>
			</li>
		<?php endforeach; ?>
	</ul>
</section>
