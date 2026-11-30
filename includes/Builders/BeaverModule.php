<?php
/**
 * Beaver-Builder-Modul „affilinode“: jede Darstellung, Auswahl im Einstellungsfenster.
 *
 * Nur eine Hülle um AffiliateCentral\Builders – Formular, Texte und Ausgabe stehen dort. Diese Datei wird erst
 * geladen, wenn Builders::beaver() das Modul registriert (sie erweitert \FLBuilderModule). Die Ausgabe steht in
 * beaver/includes/frontend.php (Beaver lädt sie aus dem Ordner „dir“).
 *
 * editor_export aus: Beaver schriebe sonst das gerenderte HTML samt Preis in den Beitragstext (für den Fall, dass
 * der Builder abgeschaltet wird) – dort veraltete der Preis unbemerkt.
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral\Builders;

use AffiliateCentral\Builders as Bridge;

defined( 'ABSPATH' ) || exit;

class BeaverModule extends \FLBuilderModule {

	public function __construct() {
		parent::__construct(
			array(
				'name'            => Bridge::title(),
				'description'     => Bridge::description(),
				'category'        => Bridge::title(),
				'slug'            => Bridge::BEAVER_SLUG,
				'dir'             => Bridge::beaver_dir(),
				'url'             => Bridge::beaver_url(),
				'partial_refresh' => true,
				'editor_export'   => false,
			)
		);
	}
}
