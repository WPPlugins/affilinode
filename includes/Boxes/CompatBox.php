<?php
/**
 * Kompatibilitäts-Check [affilinode_compat] (#107).
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral\Boxes;

use AffiliateCentral\CompatCheck;
use AffiliateCentral\Search;
use AffiliateCentral\Shortcodes;
use AffiliateCentral\View;

defined( 'ABSPATH' ) || exit;

final class CompatBox extends Box {

	/**
	 * Kompatibilitäts-Check „Passt das zu meinem …?“ ([affilinode_compat], #107).
	 *
	 * Ohne product: Der Besucher wählt sein System (Auswahl aus GET /v1/compatibility/systems, nur Systeme mit
	 * Treffern), darunter die passenden Produkte als Karten bzw. Zeilen mit Badge „Kompatibel laut <Quelle>“. Mit
	 * product: Ja/Nein/Unbekannt-Box mit Begründung und Quellen, darunter das Produkt. Zustand in der Adresse
	 * (CompatCheck::state()), ohne JavaScript ein GET-Formular; Box-Art „compat“ für Tracking und Auswertung.
	 *
	 * @param array $a     Attribute.
	 * @param array $scope I18n::scope().
	 */
	public function render( array $a, array $scope ): string {
		// Öffentliches, nur lesendes Formular (Besucher, gecachte Seiten, kein Nonce möglich); jeder Wert wird bereinigt.
		$params  = array_map( 'sanitize_text_field', View::request_query() );
		$state   = CompatCheck::state( $params );
		$product = Shortcodes::ids_from( $a, 'product' )[0] ?? '';
		$config  = array(
			'system'   => CompatCheck::system( $a['system'] ),
			'choose'   => '0' !== trim( (string) $a['choose'] ),
			'kind'     => CompatCheck::kinds( (string) $a['kind'] ),
			'type'     => CompatCheck::type( (string) $a['type'] ),
			'product'  => $product,
			'per_page' => (string) CompatCheck::per_page( (string) $a['per_page'] ),
			'sort'     => CompatCheck::sort( (string) $a['sort'] ),
		);
		if ( ! $config['choose'] && '' === $config['system'] ) {
			return $this->editor_note( __( 'affilinode: with choose="0" the compatibility check needs a system, e.g. system="hub:zigbee2mqtt".', 'affilinode' ) );
		}

		$failed  = false;
		$systems = array();
		if ( $config['choose'] ) {
			$result = $this->repository->compat_systems( CompatCheck::systems_query( $config ), $scope['locale'] );
			if ( null === $result['data'] && '' !== $result['message'] ) {
				/* translators: %s: message of the affilinode API */
				return $this->editor_note( sprintf( __( 'affilinode: the compatibility check could not be run: %s', 'affilinode' ), $result['message'] ) );
			}
			$systems = (array) ( $result['data']['systems'] ?? array() );
			$failed  = null === $result['data'];
			if ( ! $systems && ! $failed && '' === CompatCheck::chosen( $config, $state ) ) {
				return $this->editor_note( __( 'affilinode: none of your products has compatibility information for these systems yet.', 'affilinode' ) );
			}
		}

		$system = CompatCheck::chosen( $config, $state );
		$data   = null;
		$notice = '';
		if ( '' !== $system ) {
			$result = $this->repository->compatibility( CompatCheck::query( $config, $state, $system ), $scope['locale'], $scope['country'] );
			$data   = is_array( $result['data'] ) ? $result['data'] : null;
			$failed = $failed || $result['error'];
			if ( null === $data && '' !== $result['message'] ) {
				if ( $system === $config['system'] ) {
					/* translators: %s: message of the affilinode API */
					return $this->editor_note( sprintf( __( 'affilinode: the compatibility check could not be run: %s', 'affilinode' ), $result['message'] ) );
				}
				// Vom Besucher gewähltes System, das es (nicht mehr) gibt – z. B. aus einer alten Adresse
				$notice = __( 'This system is not available. Please choose one from the list.', 'affilinode' );
			}
		}

		$presenter = $this->presenter( $a );
		$entries   = array();
		$check     = null;
		$mode      = '' === $config['product'] ? 'list' : 'check';
		if ( is_array( $data ) && 'list' === ( $data['mode'] ?? '' ) ) {
			$evidence = array();
			foreach ( (array) ( $data['items'] ?? array() ) as $hit ) {
				$id = (string) ( $hit['id'] ?? '' );
				if ( '' !== $id ) {
					$evidence[ $id ] = $hit['evidence'] ?? array();
				}
			}
			if ( $evidence ) {
				// Wie items(), aber mit der Kennung der Trefferliste – an ihr hängen die Belege
				$loaded = $this->repository->products( array_map( 'strval', array_keys( $evidence ) ), $scope['locale'], $scope['country'] );
				foreach ( $evidence as $id => $found ) {
					$raw = $loaded['products'][ (string) $id ] ?? null;
					if ( is_array( $raw ) ) {
						$entries[] = array(
							'item'     => $presenter->item( $raw ),
							'position' => ( (int) $state['page'] - 1 ) * (int) $config['per_page'] + count( $entries ) + 1,
							'badge'    => CompatCheck::badge( $found ),
							'note'     => null,
							'raw'      => $raw,
						);
					}
				}
				$entries = Shortcodes::dedupe( $entries );
				$failed  = $failed || ( $loaded['error'] && ! $entries );
			}
		} elseif ( is_array( $data ) && 'check' === ( $data['mode'] ?? '' ) ) {
			$check = array(
				'verdict' => CompatCheck::verdict( $data['verdict'] ?? '' ),
				'reason'  => (string) ( $data['reason'] ?? '' ),
				'sources' => CompatCheck::sources( $data['evidence'] ?? array() ),
			);
		}
		$product_title = '';
		if ( 'check' === $mode ) {
			// Das geprüfte Produkt steht immer unter dem Urteil – auch vor der Wahl eines Systems
			[ $entries, $missing, $error ] = $this->items( array( $config['product'] ), $scope, $presenter );
			if ( ! $entries ) {
				return $this->missing( $missing, $error );
			}
			$product_title = (string) ( $entries[0]['item']['product']['title'] ?? '' );
		}

		$system_label = is_array( $data['system'] ?? null ) ? (string) ( $data['system']['label'] ?? '' ) : CompatCheck::label_of( $systems, $system );
		$ctx          = $this->ctx( $scope, 'compat', array( 'list' => 'compat' ) );
		$ctx          = $this->with_disclaimer( $ctx, array_map( static fn( $e ) => $e['item']['shown'] ?? $e['item']['best'], $entries ) );
		$title        = trim( sanitize_text_field( (string) $a['title'] ) );
		if ( '' === $title ) {
			$title = '' !== $product_title
				/* translators: %s: product title */
				? sprintf( __( 'Does “%s” fit your system?', 'affilinode' ), $product_title )
				: __( 'What fits your system?', 'affilinode' );
		}
		$total = (int) ( $data['total'] ?? 0 );
		$last  = min( CompatCheck::LIMITS['pages'], (int) ( $data['pages'] ?? 0 ) );
		$page  = (int) ( $data['page'] ?? $state['page'] );

		return $this->renderer()->render(
			'compat',
			array(
				'uid'     => View::uid( 'acp-compat' ),
				'title'   => $title,
				'keep'    => CompatCheck::keep( $params ),
				'groups'  => CompatCheck::groups( $systems ),
				'compat'  => array(
					'mode'          => $mode,
					'choose'        => $config['choose'],
					'system'        => $system,
					'system_label'  => '' !== $system_label ? $system_label : $system,
					'check'         => $check,
					'product_title' => $product_title,
				),
				'notice'  => $notice,
				'failed'  => $failed && null === $data,
				'total'   => $total,
				'page'    => $page,
				'pages'   => CompatCheck::pages( $page, $last ),
				'last'    => $last,
				'entries' => $entries,
				'layout'  => 'list' === Search::view( (string) $a['view'] ) || 'check' === $mode ? 'rows' : 'grid',
				'columns' => Shortcodes::columns( $a['columns'] ),
				'ctx'     => $ctx,
			)
		);
	}
}
