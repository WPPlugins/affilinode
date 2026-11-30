<?php
/**
 * Elementor-Widget „affilinode box“: jede Darstellung, Auswahl im Panel.
 *
 * Nur eine Hülle um AffiliateCentral\Elementor – Felder, Texte und Ausgabe stehen dort. Diese Datei wird erst
 * geladen, wenn Elementor seine Widgets registriert (sie erweitert \Elementor\Widget_Base).
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral\Elementor;

use AffiliateCentral\Elementor as Bridge;

defined( 'ABSPATH' ) || exit;

class BoxWidget extends \Elementor\Widget_Base {

	/** Feste Darstellung (Schlüssel aus Blocks::spec()); '' = Auswahl im Panel. */
	protected const DISPLAY = '';

	public function get_name() {
		return Bridge::widget_name( static::DISPLAY );
	}

	public function get_title() {
		return Bridge::widget_title( static::DISPLAY );
	}

	public function get_icon() {
		return Bridge::widget_icon( static::DISPLAY );
	}

	public function get_categories() {
		return array( Bridge::CATEGORY );
	}

	public function get_keywords() {
		return Bridge::keywords( static::DISPLAY );
	}

	/** Preise ändern sich – die Ausgabe darf nicht in Elementors Element-Cache landen. */
	protected function is_dynamic_content(): bool {
		return true;
	}

	protected function register_controls() {
		foreach ( Bridge::sections( static::DISPLAY ) as $section ) {
			$this->start_controls_section(
				$section['id'],
				array(
					'label' => $section['label'],
					'tab'   => \Elementor\Controls_Manager::TAB_CONTENT,
				)
			);
			foreach ( $section['controls'] as $name => $control ) {
				$control['type'] = constant( \Elementor\Controls_Manager::class . '::' . $control['type'] );
				$this->add_control( $name, $control );
			}
			$this->end_controls_section();
		}
	}

	protected function render() {
		$settings = $this->get_settings_for_display();
		echo \AffiliateCentral\View::kses_page( Bridge::render( static::DISPLAY, is_array( $settings ) ? $settings : array(), Bridge::editing() ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Filtered by View::kses_page() (allowed tags and protocols only).
	}

	/** Klartext für post_content: der passende Shortcode (wie Elementors eigenes Shortcode-Widget). */
	public function render_plain_content() {
		$settings = $this->get_settings_for_display();
		echo wp_kses( Bridge::shortcode( static::DISPLAY, is_array( $settings ) ? $settings : array() ), array() );
	}
}
