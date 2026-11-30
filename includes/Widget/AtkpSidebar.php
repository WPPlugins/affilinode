<?php
/**
 * Hülle des übernommenen Sidebar-Widgets des Affiliate Toolkit um \WP_Widget – Werte und Ausgabe stehen in
 * includes/Atkp.php (Atkp::widget_output()). Dieselbe id_base wie das Original (atkp_widget): Die gespeicherten Widgets und
 * ihre Platzierung in den Seitenleisten bleiben erhalten, solange das Affiliate Toolkit nicht aktiv ist.
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral\Widget;

use AffiliateCentral\Atkp;

defined( 'ABSPATH' ) || exit;

final class AtkpSidebar extends \WP_Widget {

	public function __construct() {
		parent::__construct(
			Atkp::WIDGET_ID_BASE,
			Atkp::widget_name(),
			array(
				'classname'   => 'widget_atkp_widget',
				'description' => Atkp::widget_description(),
			)
		);
	}

	/**
	 * @param array $args     Rahmen des Themes.
	 * @param array $instance Gespeicherte Werte.
	 */
	public function widget( $args, $instance ): void {
		Atkp::print_widget( (array) $args, (array) $instance );
	}

	/**
	 * @param array $instance Gespeicherte Werte.
	 */
	public function form( $instance ): string {
		unset( $instance );
		echo wp_kses_post( Atkp::widget_form() );
		return '';
	}

	/**
	 * Die Werte bleiben unverändert (das Formular hat keine Felder).
	 *
	 * @param array $new_instance Neue Werte.
	 * @param array $old_instance Bisherige Werte.
	 */
	public function update( $new_instance, $old_instance ): array {
		unset( $new_instance );
		return (array) $old_instance;
	}
}
