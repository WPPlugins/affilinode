<?php
/**
 * Hülle des Sidebar-Widgets „affilinode“ um \WP_Widget – Werte, Formular und Ausgabe stehen in includes/Widget.php.
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral\Widget;

use AffiliateCentral\Widget;

defined( 'ABSPATH' ) || exit;

final class Sidebar extends \WP_Widget {

	public function __construct() {
		parent::__construct(
			Widget::ID_BASE,
			Widget::name(),
			array(
				'classname'                   => 'widget_affilinode',
				'description'                 => Widget::description(),
				// Block-Widget-Editor: Vorschau und Umwandlung brauchen die Werte im REST-Schema
				'show_instance_in_rest'       => true,
				'customize_selective_refresh' => true,
			)
		);
	}

	/**
	 * @param array $args     Rahmen des Themes.
	 * @param array $instance Gespeicherte Werte.
	 */
	public function widget( $args, $instance ): void {
		echo \AffiliateCentral\View::kses_widget( Widget::output( (array) $args, (array) $instance ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Filtered by View::kses_widget() (allowed tags and protocols only).
	}

	/**
	 * @param array $instance Gespeicherte Werte.
	 */
	public function form( $instance ): string {
		echo \AffiliateCentral\View::kses_page( Widget::form( (array) $instance, array( $this, 'get_field_id' ), array( $this, 'get_field_name' ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Filtered by View::kses_page() (allowed tags and protocols only).
		return '';
	}

	/**
	 * @param array $new_instance Neue Werte.
	 * @param array $old_instance Bisherige Werte.
	 */
	public function update( $new_instance, $old_instance ): array {
		unset( $old_instance );
		return Widget::sanitize( (array) $new_instance );
	}
}
