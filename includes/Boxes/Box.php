<?php
/**
 * Grundlage der Darstellungen: je Box-Art (bzw. eng verwandter Gruppe) eine Klasse in includes/Boxes/, ausgegeben über
 * Shortcodes::render() – für Shortcodes, Blöcke, Page-Builder, REST (Ajax/Vorschau) und die Kompatibilitäts-Shortcodes.
 *
 * Den Zustand der aktuellen Ausgabe (Beitrag, Box-Art, Tracking-ID, eigene Vorlage, Preisalter, Preisstand für Hybrid)
 * und die gemeinsamen Hilfen (Darstellungskontext, Produkte laden, Hinweise für Redakteure, Renderer) hält Shortcodes.
 * Die Methoden hier reichen nur dorthin weiter, damit die Darstellungen sie wie bisher als $this->ctx() usw. aufrufen.
 * Je Shortcodes-Objekt gibt es jede Box einmal (Shortcodes::box()).
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral\Boxes;

use AffiliateCentral\Presenter;
use AffiliateCentral\Renderer;
use AffiliateCentral\Repository;
use AffiliateCentral\Shortcodes;

defined( 'ABSPATH' ) || exit;

abstract class Box {

	protected Repository $repository;

	public function __construct( protected Shortcodes $shortcodes ) {
		$this->repository = $shortcodes->repository();
	}

	/**
	 * Eine andere Darstellung, etwa die Ersatzteile in der Produktbox.
	 *
	 * @template T of Box
	 * @param class-string<T> $class Box-Klasse.
	 * @return T
	 */
	protected function box( string $class ): Box {
		return $this->shortcodes->box( $class );
	}

	/**
	 * Anzeige-Modelle laden (Shortcodes::items()).
	 *
	 * @param string[] $ids Kennungen.
	 * @param array    $scope I18n::scope().
	 * @return array{0: array<int, array>, 1: string[], 2: bool}
	 */
	protected function items( array $ids, array $scope, Presenter $presenter, bool $schema = true ): array {
		return $this->shortcodes->items( $ids, $scope, $presenter, $schema );
	}

	/**
	 * Darstellungskontext (Shortcodes::ctx()).
	 *
	 * @param array $scope I18n::scope().
	 * @param array $extra Zusätzliche Werte.
	 */
	protected function ctx( array $scope, string $template, array $extra = array() ): array {
		return $this->shortcodes->ctx( $scope, $template, $extra );
	}

	/**
	 * Hinweis-Modus und Preisstand für Hybrid (Shortcodes::with_disclaimer()).
	 *
	 * @param array                  $ctx    Kontext.
	 * @param array<int, array|null> $offers Gezeigte Angebote.
	 */
	protected function with_disclaimer( array $ctx, array $offers ): array {
		return $this->shortcodes->with_disclaimer( $ctx, $offers );
	}

	/**
	 * Hinweis zu fehlenden Daten, nur für Redakteure (Shortcodes::missing()).
	 *
	 * @param string[] $ids IDs ohne Daten.
	 */
	protected function missing( array $ids, bool $error ): string {
		return $this->shortcodes->missing( $ids, $error );
	}

	/** Hinweis nur für Redakteure; Besucher sehen nichts (Shortcodes::note()). */
	protected function editor_note( string $message ): string {
		return $this->shortcodes->note( $message );
	}

	/**
	 * Ausgeblendete Einzeldarstellung (Shortcodes::hidden_note()).
	 *
	 * @param array $item Presenter::item().
	 */
	protected function hidden_note( array $item ): string {
		return $this->shortcodes->hidden_note( $item );
	}

	/**
	 * Hinweis zu ignorierten Preissignalen (Shortcodes::ignored_note()).
	 *
	 * @param string[] $ignored Verworfene Attribute.
	 */
	protected function ignored_note( array $ignored ): string {
		return $this->shortcodes->ignored_note( $ignored );
	}

	/**
	 * Testbewertung eines Anzeige-Modells (Shortcodes::review_for()).
	 *
	 * @param array    $item Anzeige-Modell.
	 * @param string[] $ids  Kennungen aus dem Shortcode.
	 * @return array<string, mixed>|null
	 */
	protected function review_for( array $item, array $ids, bool $single ): ?array {
		return $this->shortcodes->review_for( $item, $ids, $single );
	}

	/**
	 * Presenter mit Ersatzprodukt-Modus, Preisalter und Titel der Ausgabe (Shortcodes::presenter()).
	 *
	 * @param array $a Attribute (title_style überschreibt die Einstellung).
	 */
	protected function presenter( array $a = array() ): Presenter {
		return $this->shortcodes->presenter( $a );
	}

	/** Preisalter der aktuellen Ausgabe in Sekunden (Shortcodes::max_age()). */
	protected function max_age(): int {
		return $this->shortcodes->max_age();
	}

	/**
	 * Länder für den Umschalter (Shortcodes::switcher()).
	 *
	 * @return array{current: string, countries: string[]}|null
	 */
	protected function switcher( string $current ): ?array {
		return $this->shortcodes->switcher( $current );
	}

	/** Beitrag der aktuellen Ausgabe. */
	protected function post_id(): int {
		return $this->shortcodes->post_id();
	}

	/** Eigene Amazon-Tracking-ID der aktuellen Ausgabe ('' = die der Website). */
	protected function tracking(): string {
		return $this->shortcodes->tracking();
	}

	protected function renderer(): Renderer {
		return $this->shortcodes->renderer();
	}
}
