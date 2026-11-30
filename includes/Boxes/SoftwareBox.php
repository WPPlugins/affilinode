<?php
/**
 * Software-Steckbrief [affilinode_software].
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral\Boxes;

use AffiliateCentral\Facts;

defined( 'ABSPATH' ) || exit;

final class SoftwareBox extends FactsBox {

	protected function kind(): string {
		return 'software';
	}

	protected function title_key(): string {
		return 'swTitle';
	}

	protected function load( string $id, array $scope ): array {
		return $this->repository->software( $id, $scope['locale'] );
	}

	/**
	 * Aktuelle Version, Stand, Lizenz und Neuerungen in Kürze, dazu Links zur offiziellen Seite, zum Changelog und zum
	 * Quellcode (nur https). '' ohne jede Angabe.
	 */
	protected function model( array $data, array $texts ): ?array {
		$rows = array();
		foreach ( (array) ( $data['rows'] ?? array() ) as $row ) {
			if ( is_array( $row ) && '' !== trim( (string) ( $row['label'] ?? '' ) ) && '' !== trim( (string) ( $row['value'] ?? '' ) ) ) {
				$rows[] = array(
					'label' => (string) $row['label'],
					'value' => (string) $row['value'],
				);
			}
		}
		$keys  = Facts::software_link_keys();
		$links = array();
		foreach ( (array) ( $data['links'] ?? array() ) as $link ) {
			$url = Facts::https_url( is_array( $link ) ? ( $link['url'] ?? '' ) : '' );
			$key = $keys[ (string) ( $link['kind'] ?? '' ) ] ?? '';
			if ( '' !== $url && '' !== $key && '' !== Facts::text( $texts, $key ) ) {
				$links[] = array(
					'label' => Facts::text( $texts, $key ),
					'url'   => $url,
				);
			}
		}
		$notes = trim( (string) ( $data['notes'] ?? '' ) );
		if ( ! $rows && '' === $notes && ! $links ) {
			return null;
		}
		return array(
			'rows'        => $rows,
			'notes'       => $notes,
			'notes_label' => Facts::text( $texts, 'swNotes' ),
			'links'       => $links,
			'note'        => Facts::text( $texts, 'swNote' ),
		);
	}

	protected function empty_note( string $id ): string {
		/* translators: %s: product ID */
		return sprintf( __( 'affilinode: there are no software details for “%s” yet.', 'affilinode' ), $id );
	}
}
