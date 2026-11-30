<?php
/**
 * „Jetzt kaufen oder warten?“ [affilinode_buytime].
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral\Boxes;

use AffiliateCentral\Facts;

defined( 'ABSPATH' ) || exit;

final class BuytimeBox extends FactsBox {

	protected function kind(): string {
		return 'buytime';
	}

	protected function title_key(): string {
		return 'btTitle';
	}

	protected function load( string $id, array $scope ): array {
		return $this->repository->buytime( $id, $scope['locale'], $scope['country'] );
	}

	/**
	 * Einordnung des letzten Preises aus dem eigenen Preisverlauf (nahe am Tiefstpreis, üblich, über dem üblichen Preis,
	 * stabil) mit Lage in der Spanne, Eckwerten und der Herleitung, dazu die nächsten Aktionstage und die geschätzten
	 * Betriebskosten pro Jahr. Ohne Preisverlauf und ohne Betriebskosten gibt es nichts zu zeigen. Keine Angebotspreise,
	 * keine Links; die Box rät nicht zum Kauf (Hinweis darunter).
	 */
	protected function model( array $data, array $texts ): ?array {
		$history = is_array( $data['history'] ?? null ) ? $data['history'] : null;
		$running = is_array( $data['running'] ?? null ) ? $data['running'] : null;
		if ( ! $history && ! $running ) {
			return null;
		}
		$rules = (array) ( $data['rules'] ?? array() );
		$out   = array(
			'verdict'      => null,
			'meter'        => 0,
			'points'       => array(),
			'how'          => null,
			'insufficient' => '',
			'events'       => array(),
			'running'      => null,
			'note'         => Facts::text( $texts, 'btNoAdvice' ),
		);
		if ( $history ) {
			$level = in_array( (string) ( $history['level'] ?? '' ), Facts::BUYTIME_LEVELS, true ) ? (string) $history['level'] : 'normal';
			$days  = (int) ( $history['days'] ?? 0 );
			[ $badge, $sentence ] = Facts::buytime_keys( $level );
			$out['verdict'] = array(
				'level' => $level,
				'badge' => Facts::text( $texts, $badge ),
				'text'  => Facts::fill( Facts::text( $texts, $sentence ), array( 'n' => $days ) ),
			);
			$out['meter']   = Facts::meter( $history['position'] ?? 0 );
			$point          = static fn( string $field ): array => (array) ( $history[ $field ] ?? array() );
			$out['points']  = array(
				array(
					'label' => Facts::fill( Facts::text( $texts, 'btCurrent' ), array( 'date' => Facts::date_text( (string) ( $point( 'current' )['date'] ?? '' ) ) ) ),
					'value' => (string) ( $point( 'current' )['price'] ?? '' ),
				),
				array(
					'label' => Facts::fill( Facts::text( $texts, 'btMin' ), array( 'date' => Facts::date_text( (string) ( $point( 'min' )['date'] ?? '' ) ) ) ),
					'value' => (string) ( $point( 'min' )['price'] ?? '' ),
				),
				array(
					'label' => Facts::fill( Facts::text( $texts, 'btMax' ), array( 'date' => Facts::date_text( (string) ( $point( 'max' )['date'] ?? '' ) ) ) ),
					'value' => (string) ( $point( 'max' )['price'] ?? '' ),
				),
				array(
					'label' => Facts::text( $texts, 'btMedian' ),
					'value' => (string) ( $history['median'] ?? '' ),
				),
			);
			$out['how']     = array(
				'summary' => Facts::text( $texts, 'btHow' ),
				'basis'   => Facts::fill(
					Facts::text( $texts, 'btBasis' ),
					array(
						'from' => Facts::date_text( (string) ( $history['from'] ?? '' ) ),
						'to'   => Facts::date_text( (string) ( $history['to'] ?? '' ) ),
						'n'    => $days,
					)
				),
				'rules'   => array(
					Facts::text( $texts, 'btRuleLow' ),
					Facts::fill(
						Facts::text( $texts, 'btRuleHigh' ),
						array(
							'share' => (int) ( $rules['highShare'] ?? 0 ),
							'over'  => (int) ( $rules['highOverMedian'] ?? 0 ),
						)
					),
					Facts::fill( Facts::text( $texts, 'btRuleStable' ), array( 'pct' => (int) ( $rules['stableRange'] ?? 0 ) ) ),
				),
			);
		} else {
			$out['insufficient'] = Facts::fill( Facts::text( $texts, 'btInsufficient' ), array( 'n' => (int) ( $rules['minDays'] ?? 0 ) ) );
		}
		foreach ( (array) ( $data['events'] ?? array() ) as $event ) {
			if ( ! is_array( $event ) ) {
				continue;
			}
			$name            = 'cyber_monday' === ( $event['kind'] ?? '' ) ? 'btEventCyberMonday' : 'btEventBlackFriday';
			$out['events'][] = Facts::fill(
				Facts::text( $texts, 'btEvent' ),
				array(
					'event' => Facts::text( $texts, $name ),
					'date'  => Facts::date_text( (string) ( $event['date'] ?? '' ) ),
				)
			);
		}
		if ( $running ) {
			$kind  = (string) ( $running['kind'] ?? '' );
			$lines = array(
				Facts::fill(
					Facts::text( $texts, 'btRunningPower' ),
					array(
						'kwh'   => number_format_i18n( (float) ( $running['kwh'] ?? 0 ) ),
						'price' => (string) ( $running['priceCt'] ?? '' ),
					)
				),
			);
			if ( ! empty( $running['water'] ) ) {
				$lines[] = Facts::fill( Facts::text( $texts, 'btRunningWater' ), array( 'amount' => (string) $running['water'] ) );
			}
			if ( 'cycles' === $kind && ! empty( $running['cycles'] ) ) {
				$lines[] = Facts::fill( Facts::text( $texts, 'btRunningCycles' ), array( 'n' => (string) $running['cycles'] ) );
			}
			if ( 'hours' === $kind && ! empty( $running['hours'] ) ) {
				$lines[] = Facts::fill( Facts::text( $texts, 'btRunningHours' ), array( 'n' => (string) $running['hours'] ) );
			}
			if ( ! empty( $running['rough'] ) ) {
				$lines[] = Facts::text( $texts, 'btRunningRough' );
			}
			$out['running'] = array(
				'title' => Facts::text( $texts, 'btRunning' ),
				'value' => Facts::fill( Facts::text( $texts, 'btRunningValue' ), array( 'amount' => (string) ( $running['total'] ?? '' ) ) ),
				'lines' => $lines,
				'note'  => Facts::text( $texts, 'btRunningNote' ),
			);
		}
		return $out;
	}

	protected function empty_note( string $id ): string {
		/* translators: %s: product ID */
		return sprintf( __( 'affilinode: there is not enough price history for “%s” yet to say whether now is a good time to buy.', 'affilinode' ), $id );
	}
}
