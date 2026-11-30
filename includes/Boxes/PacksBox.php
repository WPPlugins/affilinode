<?php
/**
 * Packungsgrößen [affilinode_packs] (#121) – auch unter der Produktbox und als Hinweis in Produktbox und Preisvergleich.
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral\Boxes;

use AffiliateCentral\Packs;
use AffiliateCentral\Presenter;
use AffiliateCentral\Settings;
use AffiliateCentral\Shortcodes;

defined( 'ABSPATH' ) || exit;

final class PacksBox extends Box {

	/**
	 * Hinweis „Im 3er-Pack kostet ein Stück …“ (#121) für Produktbox und Preisvergleich: nur, wenn Packungsgrößen laut
	 * Attribut bzw. Einstellung an sind und ein Pack je Stück mindestens die eingestellte Schwelle günstiger ist.
	 *
	 * @param array  $item Anzeige-Modell (Presenter::item()).
	 * @param string $attr Attribut packs.
	 * @return array{text: string, quantity: int}|null
	 */
	public function hint( array $item, string $attr ): ?array {
		if ( 'off' === Packs::mode( $attr, (string) Settings::get( 'offers_packs' ) ) ) {
			return null;
		}
		$hint = Packs::hint( (array) ( $item['offers'] ?? array() ), Packs::min_percent( Settings::get( 'packs_hint_min' ) ) );
		return $hint ? array(
			'text'     => Packs::hint_text( $hint ),
			'quantity' => (int) $hint['quantity'],
		) : null;
	}

	/**
	 * Packungsgrößen (#121, Packs.php): je Stückzahl das günstigste kaufbare Angebot des Produkts mit Gesamtpreis,
	 * Stückpreis und Ersparnis je Stück gegenüber dem günstigsten Einzelstück. Immer das angefragte Produkt, nie ein
	 * Ersatz – die Packs gehören zu ihm. Ohne Mehrstück-Angebote sehen nur Redakteure einen Hinweis.
	 *
	 * @param array $a     Attribute.
	 * @param array $scope I18n::scope().
	 */
	public function render( array $a, array $scope ): string {
		$ids = array_slice( Shortcodes::ids_from( $a, 'id' ), 0, 1 );
		[ $items, $missing, $error ] = $this->items( $ids, $scope, new Presenter( 'off', $this->max_age() ), false );
		if ( ! $items ) {
			return $this->missing( $missing, $error );
		}
		$html = $this->html( $items[0]['item'], $a, $scope, false );
		if ( '' === $html ) {
			return $this->editor_note(
				/* translators: %s: product ID */
				sprintf( __( 'affilinode: “%s” has no multipack offers (2-pack, 3-pack …) yet.', 'affilinode' ), (string) ( $ids[0] ?? '' ) )
			);
		}
		return $html;
	}

	/**
	 * Zeilen je Packungsgröße samt Überschrift; '' ohne Mehrstück-Angebote.
	 *
	 * @param array $item  Anzeige-Modell (Presenter::item()).
	 * @param array $a     Attribute (sort, only_available, title, heading).
	 * @param array $scope I18n::scope().
	 * @param bool  $below Unter der Produktbox (Überschrift eine Ebene tiefer).
	 */
	public function html( array $item, array $a, array $scope, bool $below ): string {
		$sizes = Packs::sizes( (array) ( $item['offers'] ?? array() ), Shortcodes::flag( (string) ( $a['only_available'] ?? '' ) ), Packs::sort( (string) ( $a['sort'] ?? '' ) ) );
		if ( ! $sizes ) {
			return '';
		}
		$custom = trim( sanitize_text_field( (string) ( $a['title'] ?? '' ) ) );
		// Box-Art der Links (Awin clickref4, Klickstatistik), auch unter der Produktbox
		return $this->shortcodes->in_kind(
			Packs::KIND,
			function () use ( $item, $a, $scope, $below, $sizes, $custom ): string {
				$ctx = $this->ctx( $scope, Packs::KIND );
				$ctx = $this->with_disclaimer( $ctx, array_column( $sizes, 'offer' ) );
				return $this->renderer()->render(
					'packs',
					array(
						'item'    => $item,
						'packs'   => array(
							'sizes'      => array_map( array( Packs::class, 'view' ), $sizes ),
							'title'      => Packs::heading( $below ? '' : $custom ),
							'show_title' => $below || '0' !== $custom,
						),
						'heading' => $below || '3' === trim( (string) ( $a['heading'] ?? '' ) ) ? 3 : 2,
						'ctx'     => $ctx,
					)
				);
			}
		);
	}
}
