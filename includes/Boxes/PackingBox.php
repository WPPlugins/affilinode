<?php
/**
 * Packliste [affilinode_packing] (Reise).
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral\Boxes;

use AffiliateCentral\Facts;
use AffiliateCentral\Shortcodes;
use AffiliateCentral\Travel;
use AffiliateCentral\View;

defined( 'ABSPATH' ) || exit;

final class PackingBox extends Box {

	/**
	 * Packliste aus dem Dashboard (Kürzel in id): Einträge nach Gruppen für Klima und Jahreszeit, je Eintrag mit Hinweis
	 * und – wo hinterlegt – Produktvorschlägen (Karten wie in den übrigen Listen, mit Preis und Button). Die Auswahl
	 * steht in der Adresse (affilinode_box, affilinode_climate, affilinode_season; teilbar, ohne Cookie) und kommt sonst aus den
	 * Attributen climate und season bzw. der Voreinstellung der Liste; controls="0" blendet die Auswahl aus. Ohne Treffer
	 * sehen nur Redakteure einen Hinweis.
	 *
	 * @param array $a     Attribute.
	 * @param array $scope I18n::scope().
	 */
	public function render( array $a, array $scope ): string {
		$code = Travel::code( (string) $a['id'] );
		if ( '' === $code ) {
			/* translators: %s: value of the attribute id */
			return $this->editor_note( sprintf( __( 'affilinode: id="%s" is not the code of a packing list (affilinode dashboard → Travel → Packing lists).', 'affilinode' ), sanitize_text_field( (string) $a['id'] ) ) );
		}
		// Öffentliches, nur lesendes Formular (Besucher, gecachte Seiten, kein Nonce möglich); Travel::selection() prüft jeden Wert gegen feste Listen.
		$params = View::request_query();
		$chosen = Travel::selection( $code, $params, $a );
		$result = $this->repository->packing( $code, Travel::packing_query( $chosen['climate'], $chosen['season'] ), $scope['locale'], $scope['country'] );
		if ( null === $result['data'] ) {
			$this->shortcodes->mark_failed( $result['error'] );
			return $result['error']
				? $this->editor_note( __( 'affilinode: the packing list could not be loaded (API unreachable or not configured).', 'affilinode' ) )
				/* translators: %s: code of the packing list */
				: $this->editor_note( sprintf( __( 'affilinode: the packing list “%s” was not found. Is it published?', 'affilinode' ), $code ) );
		}
		$data   = $result['data'];
		$texts  = (array) ( $data['texts'] ?? array() );
		$groups = Travel::groups( (array) ( $data['groups'] ?? array() ) );

		// Alle Produkte der Liste in einem Aufruf (gemeinsamer Produkt-Cache), je Eintrag in der Reihenfolge der API
		$presenter = $this->presenter( $a );
		$loaded    = $this->repository->products( Travel::product_ids( $groups ), $scope['locale'], $scope['country'] );
		$offers    = array();
		$shown     = false;
		foreach ( $groups as $g => $group ) {
			foreach ( $group['items'] as $i => $item ) {
				$entries = array();
				foreach ( $item['product_ids'] as $product_id ) {
					$raw = $loaded['products'][ $product_id ] ?? null;
					if ( ! is_array( $raw ) ) {
						continue;
					}
					$product   = $presenter->item( $raw );
					$entries[] = array(
						'item'     => $product,
						'position' => null,
						'badge'    => null,
						'note'     => null,
					);
					$offers[]  = $product['shown'] ?? $product['best'];
				}
				$groups[ $g ]['items'][ $i ]['entries'] = Shortcodes::dedupe( $entries );
				$shown                                  = $shown || (bool) $entries;
			}
			foreach ( $groups[ $g ]['items'] as $i => $item ) {
				$groups[ $g ]['items'][ $i ]['required_label'] = Facts::text( $texts, 'pkRequired' );
			}
			$groups[ $g ]['label'] = Facts::text( $texts, Travel::text_key( 'pkGroup', $group['group'] ), $group['group'] );
		}

		$choice  = (array) ( $data['selection'] ?? array() );
		$climate = Travel::climate( (string) ( $choice['climate'] ?? '' ) );
		$season  = Travel::season( (string) ( $choice['season'] ?? '' ) );
		$options = static function ( array $values, array $allowed, string $prefix ) use ( $texts ): array {
			$out = array();
			foreach ( $allowed as $value ) {
				if ( in_array( $value, $values, true ) ) {
					$out[] = array( $value, Facts::text( $texts, Travel::text_key( $prefix, $value ), $value ) );
				}
			}
			return $out;
		};
		$choices   = (array) ( $data['choices'] ?? array() );
		$climates  = $options( (array) ( $choices['climates'] ?? array() ), Travel::CLIMATES, 'pkClimate' );
		$seasons   = $options( (array) ( $choices['seasons'] ?? array() ), Travel::SEASONS, 'pkSeason' );
		$controls  = '0' !== trim( (string) ( $a['controls'] ?? '1' ) ) && ( $climates || $seasons );
		$place     = trim( (string) ( $data['destination'] ?? '' ) );
		$fallback  = '' !== $place ? Facts::fill( Facts::text( $texts, 'pkTitleFor' ), array( 'place' => $place ) ) : (string) ( $data['title'] ?? '' );
		$heading   = Facts::heading( sanitize_text_field( (string) ( $a['title'] ?? '' ) ), $fallback );
		$ctx       = $this->with_disclaimer( $this->ctx( $scope, 'packing' ), $offers );
		$ad        = (string) ( $ctx['texts']['ad_label'] ?? '' );

		return $this->renderer()->render(
			'packing',
			array(
				'packing' => array(
					'uid'        => View::uid( 'acp-pk' ),
					'code'       => $code,
					'title'      => $heading['title'],
					'show_title' => $heading['show'],
					'level'      => Facts::level( (string) ( $a['heading'] ?? '' ) ),
					'lead'       => trim( (string) ( $data['description'] ?? '' ) ),
					'form'       => $controls ? array(
						'climates' => $climates,
						'seasons'  => $seasons,
						'climate'  => $climate,
						'season'   => $season,
						'labels'   => array(
							'climate' => Facts::text( $texts, 'pkClimate' ),
							'season'  => Facts::text( $texts, 'pkSeason' ),
							'any'     => Facts::text( $texts, 'pkAny' ),
						),
						'keep'     => Travel::keep( $params ),
					) : null,
					'groups'     => $groups,
					'offers'     => array_values( array_filter( $offers ) ),
					'empty'    => $groups ? '' : Facts::text( $texts, 'pkEmpty' ),
					'ad'         => $shown ? trim( $ad . ' · ' . Facts::text( $texts, 'pkSuggestions' ), ' ·' ) : '',
					'note'       => Facts::text( $texts, 'pkNote' ),
				),
				'ctx'     => $ctx,
			)
		);
	}
}
