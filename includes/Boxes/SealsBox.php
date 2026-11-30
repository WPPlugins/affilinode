<?php
/**
 * Siegel und Zertifikate [affilinode_seals].
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral\Boxes;

use AffiliateCentral\Facts;

defined( 'ABSPATH' ) || exit;

final class SealsBox extends FactsBox {

	protected function kind(): string {
		return 'seals';
	}

	protected function title_key(): string {
		return 'slTitle';
	}

	protected function load( string $id, array $scope ): array {
		return $this->repository->seals( $id, $scope['locale'] );
	}

	/**
	 * Siegel nach Gruppen (Umwelt, Sicherheit, Funk-Standards, Kennzeichen für den Verkauf) mit kurzer Erklärung, darunter
	 * die Quellen mit Nennungspflicht oder Lizenz.
	 */
	protected function model( array $data, array $texts ): ?array {
		$groups = array();
		foreach ( (array) ( $data['seals']['groups'] ?? array() ) as $group ) {
			if ( ! is_array( $group ) ) {
				continue;
			}
			$seals = array();
			foreach ( (array) ( $group['seals'] ?? array() ) as $seal ) {
				if ( is_array( $seal ) && '' !== trim( (string) ( $seal['label'] ?? '' ) ) ) {
					$seals[] = array(
						'label' => (string) $seal['label'],
						'text'  => (string) ( $seal['text'] ?? '' ),
					);
				}
			}
			if ( $seals ) {
				$name     = in_array( (string) ( $group['group'] ?? '' ), Facts::SEAL_GROUPS, true ) ? (string) $group['group'] : 'conformity';
				$groups[] = array(
					'label' => Facts::text( $texts, Facts::seal_group_key( $name ) ),
					'seals' => $seals,
				);
			}
		}
		if ( ! $groups ) {
			return null;
		}
		$sources = array();
		foreach ( (array) ( $data['sources'] ?? array() ) as $source ) {
			if ( ! is_array( $source ) || '' === trim( (string) ( $source['name'] ?? '' ) ) ) {
				continue;
			}
			$sources[] = array(
				'text'    => Facts::fill( Facts::text( $texts, 'slSource' ), array( 'name' => (string) $source['name'] ) ),
				'url'     => Facts::https_url( $source['url'] ?? '' ),
				'license' => trim( (string) ( $source['license'] ?? '' ) ),
			);
		}
		return array(
			'groups'  => $groups,
			'sources' => $sources,
			'note'    => Facts::text( $texts, 'slNote' ),
		);
	}

	protected function empty_note( string $id ): string {
		/* translators: %s: product ID */
		return sprintf( __( 'affilinode: there are no seals recorded for “%s” yet.', 'affilinode' ), $id );
	}
}
