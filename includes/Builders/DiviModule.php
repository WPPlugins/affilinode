<?php
/**
 * Divi-Modul „affilinode“: jede Darstellung, Auswahl im Einstellungsfenster.
 *
 * Nur eine Hülle um AffiliateCentral\Builders – Felder, Texte und Ausgabe stehen dort. Diese Datei wird erst bei
 * `et_builder_ready` geladen (sie erweitert \ET_Builder_Module); der Konstruktor von Divi registriert das Modul.
 * vb_support „partial“: Der Visual Builder hat keine eigene React-Komponente dafür und rendert das Modul per Ajax
 * über render() – also serverseitig, wie im Frontend.
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral\Builders;

use AffiliateCentral\Builders as Bridge;

defined( 'ABSPATH' ) || exit;

class DiviModule extends \ET_Builder_Module {

	public $slug = Bridge::DIVI_SLUG;

	public $vb_support = 'partial';

	public function init() {
		$this->name                   = Bridge::title();
		$this->settings_modal_toggles = Bridge::divi_toggles();
		$this->advanced_fields        = Bridge::DIVI_ADVANCED;
	}

	public function get_fields() {
		return Bridge::divi_fields();
	}

	/**
	 * @param array       $attrs       Attribute des Shortcodes (ungenutzt – $this->props enthält sie samt Standardwerten).
	 * @param string|null $content     Inhalt (ungenutzt).
	 * @param string      $render_slug Slug des Moduls.
	 */
	public function render( $attrs, $content = null, $render_slug = '' ) {
		return Bridge::render( is_array( $this->props ) ? $this->props : array(), Bridge::divi_editing() );
	}
}
