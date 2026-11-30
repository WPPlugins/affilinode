<?php
/**
 * Vergleichswähler [affilinode_compare_picker].
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral\Boxes;

use AffiliateCentral\Amp;
use AffiliateCentral\Assets;
use AffiliateCentral\PublicRoutes;
use AffiliateCentral\Rest;
use AffiliateCentral\Shortcodes;

defined( 'ABSPATH' ) || exit;

final class ComparePickerBox extends Box {

	/**
	 * Vergleichswähler: Besucher suchen Produkte (optional einer Produktart) und vergleichen bis zu `max`.
	 * Vorgewählte Produkte (`ids`) stehen gleich in der Tabelle – auch ohne JavaScript und für Suchmaschinen.
	 *
	 * @param array $a     Attribute.
	 * @param array $scope I18n::scope().
	 */
	public function render( array $a, array $scope ): string {
		$max      = max( 2, min( PublicRoutes::MAX_COMPARE, (int) $a['max'] ) );
		$ids      = array_slice( Shortcodes::ids( (string) $a['ids'] ), 0, $max );
		$selected = array();
		if ( $ids ) {
			$loaded = $this->repository->products( $ids, $scope['locale'], $scope['country'] );
			foreach ( $ids as $id ) {
				if ( isset( $loaded['products'][ $id ] ) ) {
					$selected[] = array(
						'id'    => (string) $loaded['products'][ $id ]['id'],
						// title_style="detailed": der ausführliche Titel, falls vorhanden
						'title' => 'detailed' === (string) ( $a['title_style'] ?? '' ) && '' !== trim( (string) ( $loaded['products'][ $id ]['detailedTitle'] ?? '' ) )
							? (string) $loaded['products'][ $id ]['detailedTitle']
							: (string) $loaded['products'][ $id ]['title'],
					);
				}
			}
		}
		$table = count( $selected ) >= 2
			// Die Überschrift des Wählers (title) steht schon über dem Ganzen: die Tabelle bekommt keine zweite
			? $this->box( CompareBox::class )->render(
				array(
					'ids'   => implode( ',', array_column( $selected, 'id' ) ),
					'title' => '',
				) + $a,
				$scope
			)
			: '';
		self::note_selected( $selected );
		return $this->renderer()->render(
			'compare-picker',
			array(
				'config' => array(
					'rest'     => untrailingslashit( rest_url( Rest::NS ) ),
					'type'     => sanitize_key( (string) $a['type'] ),
					'max'      => $max,
					'locale'   => $scope['locale'],
					'country'  => $scope['country'],
					// Nachgeladene Vergleiche (/public/compare) mit derselben Amazon-Tracking-ID wie die Seite
					'tracking' => $this->tracking(),
					'selected' => $selected,
					'texts'    => array(
						'placeholder' => __( 'Search and add a product …', 'affilinode' ),
						/* translators: %d: number */
						'full'        => sprintf( __( 'At most %d products in the comparison', 'affilinode' ), $max ),
						'oneMore'     => __( 'Choose one more product to compare.', 'affilinode' ),
						'loading'     => __( 'Loading comparison …', 'affilinode' ),
						'none'        => __( 'No results', 'affilinode' ),
						'remove'      => __( 'Remove', 'affilinode' ),
						'error'       => __( 'The comparison could not be loaded.', 'affilinode' ),
					),
				),
				'title'  => sanitize_text_field( (string) $a['title'] ),
				'table'  => $table,
				'ctx'    => $this->ctx( $scope, 'compare' ),
			)
		);
	}

	/**
	 * Voreingestellte Auswahl für compare-picker.js vormerken (Audit H1): Ohne Tabelle vom Server lädt das Skript den
	 * Vergleich nur ohne Klick nach, wenn die Auswahl hier steht – nicht, wenn sie nur im data-Attribut steht (das
	 * kann auch aus dem Beitragstext kommen).
	 *
	 * @param array<int, array{id: string, title: string}> $selected Vorgewählte Produkte.
	 */
	private static function note_selected( array $selected ): void {
		if ( count( $selected ) < 2 || Amp::is_request() || ! function_exists( 'wp_add_inline_script' ) || ! function_exists( 'wp_register_script' ) ) {
			return;
		}
		Assets::register();
		wp_add_inline_script(
			Assets::STYLE . '-picker',
			'(window.affilinodePickerSelected=window.affilinodePickerSelected||[]).push(' . wp_json_encode( implode( ',', array_column( $selected, 'id' ) ) ) . ');',
			'before'
		);
	}
}
