<?php
/**
 * Ausgabe des Beaver-Builder-Moduls „affilinode“ (Builders\BeaverModule). Beaver bindet die Datei ein und stellt
 * $module und $settings (stdClass) bereit.
 *
 * @package AffiliateCentral
 */

defined( 'ABSPATH' ) || exit;

echo \AffiliateCentral\View::kses_page( \AffiliateCentral\Builders::render( \AffiliateCentral\Builders::beaver_settings( $settings ?? null ), \AffiliateCentral\Builders::beaver_editing() ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Filtered by View::kses_page() (allowed tags and protocols only).
