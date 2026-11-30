<?php
/**
 * Reiseplan [affilinode_trip_plan] (Reise).
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral\Boxes;

use AffiliateCentral\Facts;
use AffiliateCentral\Travel;
use AffiliateCentral\View;

defined( 'ABSPATH' ) || exit;

final class TripPlanBox extends Box {

	/**
	 * Reiseplan aus dem Dashboard (Kürzel in id): Bausteine (Flug, Unterkunft, Bahn, Rückflug …) mit Reisezeiträumen zum
	 * Ausprobieren. Es gibt keine Preise – jeder Baustein führt mit vorbelegten Daten (Orte, Termine, Personen) zum Partner,
	 * der Preis und Verfügbarkeit zeigt. Der gewählte Zeitraum steht in der Adresse (affilinode_box, affilinode_period;
	 * teilbar, ohne Cookie). Die Partnerlinks sind als Werbung gekennzeichnet (rel="sponsored"), nur https-Adressen werden
	 * Links. Ohne Treffer sehen nur Redakteure einen Hinweis.
	 *
	 * @param array $a     Attribute.
	 * @param array $scope I18n::scope().
	 */
	public function render( array $a, array $scope ): string {
		$code = Travel::code( (string) $a['id'] );
		if ( '' === $code ) {
			/* translators: %s: value of the attribute id */
			return $this->editor_note( sprintf( __( 'affilinode: id="%s" is not the code of a trip plan (affilinode dashboard → Travel → Trip plans).', 'affilinode' ), sanitize_text_field( (string) $a['id'] ) ) );
		}
		// Öffentliches, nur lesendes Formular (Besucher, gecachte Seiten, kein Nonce möglich); Travel::period() prüft den Wert gegen die Zahl der Zeiträume.
		$params = View::request_query();
		$result = $this->repository->trip_plan( $code, $scope['locale'] );
		if ( null === $result['data'] ) {
			$this->shortcodes->mark_failed( $result['error'] );
			return $result['error']
				? $this->editor_note( __( 'affilinode: the trip plan could not be loaded (API unreachable or not configured).', 'affilinode' ) )
				/* translators: %s: code of the trip plan */
				: $this->editor_note( sprintf( __( 'affilinode: the trip plan “%s” was not found. Is it published?', 'affilinode' ), $code ) );
		}
		$data  = $result['data'];
		$plan  = (array) ( $data['plan'] ?? array() );
		$texts = (array) ( $data['texts'] ?? array() );
		$legs  = array_values( array_filter( (array) ( $plan['legs'] ?? array() ), static fn( $leg ) => is_array( $leg ) && '' !== trim( (string) ( $leg['label'] ?? '' ) ) ) );
		if ( ! $legs ) {
			/* translators: %s: code of the trip plan */
			return $this->editor_note( sprintf( __( 'affilinode: the trip plan “%s” has no building blocks yet.', 'affilinode' ), $code ) );
		}
		$periods   = Travel::periods( (array) ( $plan['periods'] ?? array() ) );
		$current   = Travel::period( $code, $params, count( $periods ) );
		$period    = $periods[ $current ] ?? null;
		$travelers = max( 1, (int) ( $plan['travelers'] ?? 1 ) );
		$range     = static fn( array $p ): string => Facts::fill(
			Facts::text( $texts, 'tpPeriodRange' ),
			array(
				'start' => Facts::date_text( $p['start'] ),
				'end'   => Facts::date_text( $p['end'] ),
			)
		);
		$from_to   = static fn( string $from, string $to ): string => Facts::fill(
			Facts::text( $texts, 'tpFromTo' ),
			array(
				'from' => '' !== $from ? $from : '…',
				'to'   => '' !== $to ? $to : '…',
			)
		);

		$rows = array();
		foreach ( $legs as $leg ) {
			$from   = trim( (string) ( $leg['fromPlace'] ?? '' ) );
			$to     = trim( (string) ( $leg['toPlace'] ?? '' ) );
			$nights = (int) ( $leg['nights'] ?? 0 );
			$dates  = $period ? Travel::leg_dates( $period, $leg ) : null;
			$meta   = array();
			if ( '' !== $from || '' !== $to ) {
				$meta[] = $from_to( $from, $to );
			}
			if ( $nights > 0 ) {
				$meta[] = Facts::plural( $texts['tpNights'] ?? '', $nights );
			}
			if ( '' !== trim( (string) ( $leg['provider'] ?? '' ) ) ) {
				$meta[] = trim( (string) $leg['provider'] );
			}
			$kind   = in_array( (string) ( $leg['kind'] ?? '' ), Travel::LEG_KINDS, true ) ? (string) $leg['kind'] : 'other';
			$rows[] = array(
				'day'    => Facts::fill( Facts::text( $texts, 'tpDay' ), array( 'n' => (int) ( $leg['dayOffset'] ?? 0 ) + 1 ) ),
				'when'   => $dates ? ( $dates['end'] === $dates['start'] ? Facts::date_text( $dates['start'] ) : $range( $dates ) ) : '',
				'kind'   => Facts::text( $texts, Travel::text_key( 'tpKind', $kind ), $kind ),
				'label'  => trim( (string) $leg['label'] ),
				'meta'   => implode( ' · ', $meta ),
				'note'   => trim( (string) ( $leg['note'] ?? '' ) ),
				'beyond' => $dates && $dates['beyond'] ? Facts::text( $texts, 'tpBeyond' ) : '',
				'url'    => Travel::fill_link(
					(string) ( $leg['linkTemplate'] ?? '' ),
					array(
						'from'      => $from,
						'to'        => $to,
						'start'     => $dates['start'] ?? '',
						'end'       => $dates['end'] ?? '',
						'nights'    => $nights > 0 ? (string) $nights : '',
						'travelers' => (string) $travelers,
					)
				),
			);
		}

		$lead = array();
		if ( '' !== trim( (string) ( $plan['origin'] ?? '' ) ) || '' !== trim( (string) ( $plan['destination'] ?? '' ) ) ) {
			$lead[] = $from_to( trim( (string) ( $plan['origin'] ?? '' ) ), trim( (string) ( $plan['destination'] ?? '' ) ) );
		}
		$lead[] = Facts::plural( $texts['tpTravelers'] ?? '', $travelers );

		$heading = Facts::heading( sanitize_text_field( (string) ( $a['title'] ?? '' ) ), (string) ( $plan['title'] ?? '' ) );
		$ctx     = $this->ctx( $scope, 'trip-plan' );
		$choices = array();
		foreach ( $periods as $i => $p ) {
			$choices[] = array( (string) $i, '' !== $p['label'] ? $p['label'] . ' (' . $range( $p ) . ')' : $range( $p ) );
		}

		return $this->renderer()->render(
			'trip-plan',
			array(
				'trip' => array(
					'uid'         => View::uid( 'acp-tp' ),
					'code'        => $code,
					'title'       => $heading['title'],
					'show_title'  => $heading['show'],
					'level'       => Facts::level( (string) ( $a['heading'] ?? '' ) ),
					'lead'        => implode( ' · ', $lead ),
					'description' => trim( (string) ( $plan['description'] ?? '' ) ),
					'form'        => count( $choices ) > 1 ? array(
						'label'   => Facts::text( $texts, 'tpPeriod' ),
						'choices' => $choices,
						'current' => (string) $current,
						'keep'    => Travel::keep( $params ),
					) : null,
					'period'      => 1 === count( $choices ) ? Facts::text( $texts, 'tpPeriod' ) . ': ' . $choices[0][1] : '',
					'legs'        => $rows,
					'ad'          => (string) ( $ctx['texts']['ad_label'] ?? '' ),
					'search'      => Facts::text( $texts, 'tpSearch' ),
					'note'        => Facts::text( $texts, 'tpNote' ),
				),
				'ctx'  => $ctx,
			)
		);
	}
}
