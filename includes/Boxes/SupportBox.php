<?php
/**
 * „Bis wann gibt es Updates?“ [affilinode_support].
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral\Boxes;

use AffiliateCentral\Facts;

defined( 'ABSPATH' ) || exit;

final class SupportBox extends FactsBox {

	protected function kind(): string {
		return 'support';
	}

	protected function title_key(): string {
		return 'spTitle';
	}

	protected function load( string $id, array $scope ): array {
		return $this->repository->support( $id, $scope['locale'] );
	}

	/**
	 * Je Zusage des Herstellers eine Plakette (Stufe) und ein Satz mit Restzeit und Datum; „vorbei“ und „läuft bald aus“
	 * sind für Screenreader als Hinweis (role="note") gekennzeichnet, nicht nur an der Farbe erkennbar.
	 */
	protected function model( array $data, array $texts ): ?array {
		$support = (array) ( $data['support'] ?? array() );
		$items   = array();
		foreach ( (array) ( $support['items'] ?? array() ) as $item ) {
			if ( ! is_array( $item ) || '' === trim( (string) ( $item['label'] ?? '' ) ) ) {
				continue;
			}
			$stage   = in_array( (string) ( $item['stage'] ?? '' ), Facts::SUPPORT_STAGES, true ) ? (string) $item['stage'] : 'ok';
			$items[] = array(
				'stage'    => $stage,
				'badge'    => Facts::text( $texts, Facts::support_badge( $stage ) ),
				'label'    => (string) $item['label'],
				'sentence' => Facts::support_sentence( array( 'stage' => $stage ) + $item, $texts ),
				'warn'     => in_array( $stage, array( 'ended', 'ending' ), true ),
			);
		}
		if ( ! $items ) {
			return null;
		}
		$last = (array) ( $support['lastUpdate'] ?? array() );
		return array(
			'items' => $items,
			'last'  => '' !== trim( (string) ( $last['label'] ?? '' ) ) && '' !== trim( (string) ( $last['value'] ?? '' ) ) ? $last['label'] . ': ' . $last['value'] : '',
			'note'  => Facts::text( $texts, 'spNote' ),
		);
	}

	protected function empty_note( string $id ): string {
		/* translators: %s: product ID */
		return sprintf( __( 'affilinode: there is no update promise for “%s” yet.', 'affilinode' ), $id );
	}
}
