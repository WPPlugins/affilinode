<?php
/**
 * Grundlage der Fakten-Boxen [affilinode_software], [affilinode_support], [affilinode_buytime] und [affilinode_seals].
 *
 * Alle vier laden einen gecachten Aufruf der Public API zu einem Produkt (Repository), bauen daraus ein Modell mit den
 * fertigen Anzeigewerten und den Texten der Box in der Sprache der Anfrage und geben es mit dem gleichnamigen Template aus.
 * Ohne Daten bleibt die Stelle leer; angemeldete Redakteure sehen einen Hinweis. Keine Angebote, keine Affiliate-Links.
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral\Boxes;

use AffiliateCentral\Facts;
use AffiliateCentral\Shortcodes;

defined( 'ABSPATH' ) || exit;

abstract class FactsBox extends Box {

	/** Name der Darstellung: Template, Box-Art und Schlüssel des Modells (software, support, buytime, seals). */
	abstract protected function kind(): string;

	/** Schlüssel der Standardüberschrift in den Texten der API (swTitle …). */
	abstract protected function title_key(): string;

	/**
	 * Antwort der API zum Produkt aus dem Repository.
	 *
	 * @param array $scope I18n::scope().
	 * @return array{data: ?array, missing: bool, error: bool}
	 */
	abstract protected function load( string $id, array $scope ): array;

	/**
	 * Modell für das Template; null, wenn es nichts zu zeigen gibt.
	 *
	 * @param array $data  Antwort der API.
	 * @param array $texts Texte der Box.
	 * @return array<string, mixed>|null
	 */
	abstract protected function model( array $data, array $texts ): ?array;

	/** Hinweis für Redakteure, wenn es nichts zu zeigen gibt. */
	abstract protected function empty_note( string $id ): string;

	/**
	 * @param array $a     Attribute (id, title, heading).
	 * @param array $scope I18n::scope().
	 */
	public function render( array $a, array $scope ): string {
		$id = Shortcodes::ids_from( $a, 'id' )[0] ?? '';
		if ( '' === $id ) {
			return $this->missing( array( '' ), false );
		}
		$result = $this->load( $id, $scope );
		if ( null === $result['data'] ) {
			return $result['error'] ? $this->missing( array( $id ), true ) : $this->editor_note( $this->empty_note( $id ) );
		}
		$data  = $result['data'];
		$texts = (array) ( $data['texts'] ?? array() );
		$model = $this->model( $data, $texts );
		if ( null === $model ) {
			return $this->editor_note( $this->empty_note( $id ) );
		}
		$heading = Facts::heading( sanitize_text_field( (string) ( $a['title'] ?? '' ) ), Facts::text( $texts, $this->title_key() ) );
		return $this->renderer()->render(
			$this->kind(),
			array(
				'facts' => $model + array(
					'title'      => $heading['title'],
					'show_title' => $heading['show'],
					'level'      => Facts::level( (string) ( $a['heading'] ?? '' ) ),
					'lead'       => (string) ( $data['product']['title'] ?? '' ),
				),
				'ctx'   => $this->ctx( $scope, $this->kind() ),
			)
		);
	}
}
