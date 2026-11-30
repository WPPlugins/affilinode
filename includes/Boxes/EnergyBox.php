<?php
/**
 * Folgekosten [affilinode_energy] (#112).
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral\Boxes;

use AffiliateCentral\Energy;
use AffiliateCentral\Presenter;
use AffiliateCentral\Settings;
use AffiliateCentral\Shortcodes;

defined( 'ABSPATH' ) || exit;

final class EnergyBox extends Box {

	/**
	 * Folgekosten (#112, Energy.php): Strom- (und Wasser-)kosten pro Jahr und für den Zeitraum nach dem EU-Energielabel,
	 * auf Wunsch gegenüber einem zweiten Produkt. Immer die angefragten Produkte, nie ein Ersatz – dessen Verbrauch wäre
	 * ein anderer. Ohne Verbrauchswerte sehen nur Redakteure einen Hinweis; ein Vergleichsprodukt ohne Werte oder mit
	 * anderer Rechenregel fällt mit Hinweis weg, die Box bleibt.
	 *
	 * Rechnet nie mit Angebotspreisen (kein Preisvergleich im Sinne der Amazon-Richtlinie, siehe Energy.php).
	 *
	 * @param array $a     Attribute.
	 * @param array $scope I18n::scope().
	 */
	public function render( array $a, array $scope ): string {
		$id    = Shortcodes::ids_from( $a, 'id' )[0] ?? '';
		$other = Shortcodes::ids( (string) ( $a['compare'] ?? '' ) )[0] ?? '';
		if ( '' === $id ) {
			return $this->missing( array( '' ), false );
		}
		$present = new Presenter( 'off', $this->max_age() );
		[ $items, $missing, $error ] = $this->items( '' !== $other ? array( $id, $other ) : array( $id ), $scope, $present, false );
		// items() hält die Reihenfolge der Kennungen ein und lässt fehlende weg
		if ( in_array( $id, $missing, true ) || ! $items ) {
			return $this->missing( array( $id ), $error );
		}
		$main = $items[0];
		$title = static fn( array $entry ): string => (string) ( $entry['item']['product']['title'] ?? $entry['raw']['title'] ?? '' );
		$mine  = Energy::consumption( $main['raw'] );
		if ( null === $mine ) {
			return $this->editor_note(
				/* translators: %s: product title */
				sprintf( __( 'affilinode: there are no consumption values for “%s” yet (EU energy label or power consumption in the technical data).', 'affilinode' ), $title( $main ) )
			);
		}
		$cols = array(
			array(
				'title'       => $title( $main ),
				'consumption' => $mine,
			),
		);
		$note = '';
		if ( '' !== $other ) {
			$second = $items[1] ?? null;
			$theirs = null !== $second ? Energy::consumption( $second['raw'] ) : null;
			if ( null !== $theirs && Energy::comparable( $mine, $theirs ) ) {
				$cols[] = array(
					'title'       => $title( $second ),
					'consumption' => $theirs,
				);
			} elseif ( null === $second ) {
				$note = $this->missing( array( $other ), $error );
			} else {
				$note = $this->editor_note(
					/* translators: %s: product title */
					sprintf( __( 'affilinode: “%s” cannot be compared here – it has no consumption values or is a different kind of device.', 'affilinode' ), $title( $second ) )
				);
			}
		}
		$rule   = $mine['rule'];
		$assume = Energy::assumptions( $rule, $a, (float) Settings::get( 'energy_price' ), (float) Settings::get( 'water_price' ) );
		$custom = trim( sanitize_text_field( (string) ( $a['title'] ?? '' ) ) );
		$model  = Energy::model( $cols, $assume, Energy::lang( (string) $scope['locale'] ) ) + array(
			'title'      => Energy::heading( $custom ),
			'show_title' => '0' !== $custom,
		);
		$item  = null;
		$offer = null;
		$ctx   = $this->ctx( $scope, 'energy' );
		if ( Shortcodes::flag( (string) ( $a['button'] ?? '' ) ) ) {
			$item  = $main['item'];
			$offer = is_array( $item['best'] ?? null ) ? $item['best'] : null;
			$ctx   = $this->with_disclaimer( $ctx, array( $offer ) );
		}
		return $note . $this->renderer()->render(
			'energy',
			array(
				'energy'  => $model,
				'heading' => '3' === trim( (string) ( $a['heading'] ?? '' ) ) ? 3 : 2,
				'item'    => $offer ? $item : null,
				'offer'   => $offer,
				'ctx'     => $ctx,
			)
		);
	}
}
