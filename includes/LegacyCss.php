<?php
/**
 * Altbestand an eigenem CSS (bis 0.70): nicht mehr ausgeben, nur noch zum Kopieren anzeigen.
 *
 * Bis 0.70 gab es ein freies CSS-Feld in den Einstellungen („Eigenes CSS“) und ein CSS-Feld je eigener Vorlage. Beides
 * entfällt (WordPress.org erlaubt keine frei eingegebenen CSS/JS/PHP-Felder in Plugins). Beim Update legt Upgrade den
 * bisherigen Text in die Option affilinode_legacy_css; er wird nirgends ausgegeben. Auf den Seiten „Einstellungen“ und
 * „Vorlagen“ steht ein Hinweis mit dem Text zum Kopieren nach „Zusätzliches CSS“ (Customizer bzw. Site-Editor) und einem
 * Knopf, der den Text endgültig löscht.
 *
 * Aufbau der Option: array( 'settings' => string, 'templates' => array( slug => array( name, css ) ) ).
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class LegacyCss {

	public const OPTION = 'affilinode_legacy_css';

	public const ACTION = 'affilinode_legacy_css_dismiss';

	public static function register_hooks(): void {
		if ( is_admin() ) {
			add_action( 'admin_post_' . self::ACTION, array( self::class, 'dismiss' ) );
			add_action( 'network_admin_edit_' . self::ACTION, array( self::class, 'dismiss' ) );
		}
	}

	/**
	 * Altbestand der aktuellen Site aus Einstellungen und Vorlagen herausnehmen (Upgrade, Stand 4).
	 *
	 * @return bool Es gab etwas.
	 */
	public static function stash_site(): bool {
		$found    = array(
			'settings'  => '',
			'templates' => array(),
		);
		$settings = get_option( Settings::OPTION, null );
		if ( is_array( $settings ) && array_key_exists( 'custom_css', $settings ) ) {
			$found['settings'] = is_string( $settings['custom_css'] ) ? trim( $settings['custom_css'] ) : '';
			unset( $settings['custom_css'] );
			update_option( Settings::OPTION, $settings );
			Settings::flush();
		}
		$templates = get_option( CustomTemplates::OPTION, null );
		if ( is_array( $templates ) ) {
			$changed = false;
			foreach ( $templates as $slug => $tpl ) {
				if ( ! is_array( $tpl ) || ( ! array_key_exists( 'css', $tpl ) && ! array_key_exists( 'trusted', $tpl ) ) ) {
					continue;
				}
				$css = is_string( $tpl['css'] ?? null ) ? trim( $tpl['css'] ) : '';
				if ( '' !== $css ) {
					$found['templates'][ (string) $slug ] = array(
						'name' => (string) ( $tpl['name'] ?? $slug ),
						'css'  => $css,
					);
				}
				unset( $templates[ $slug ]['css'], $templates[ $slug ]['trusted'] );
				$changed = true;
			}
			if ( $changed ) {
				update_option( CustomTemplates::OPTION, $templates, true );
			}
		}
		if ( '' === $found['settings'] && ! $found['templates'] ) {
			return false;
		}
		$old = get_option( self::OPTION, array() );
		$old = is_array( $old ) ? $old : array();
		update_option(
			self::OPTION,
			array(
				'settings'  => '' !== $found['settings'] ? $found['settings'] : (string) ( $old['settings'] ?? '' ),
				'templates' => $found['templates'] + (array) ( $old['templates'] ?? array() ),
			),
			false
		);
		return true;
	}

	/**
	 * Altbestand der Netzwerk-Einstellungen herausnehmen (Multisite).
	 *
	 * @return bool Es gab etwas.
	 */
	public static function stash_network(): bool {
		$settings = get_site_option( Settings::OPTION, null );
		if ( ! is_array( $settings ) || ! array_key_exists( 'custom_css', $settings ) ) {
			return false;
		}
		$css = is_string( $settings['custom_css'] ) ? trim( $settings['custom_css'] ) : '';
		unset( $settings['custom_css'] );
		update_site_option( Settings::OPTION, $settings );
		Settings::flush();
		if ( '' === $css ) {
			return false;
		}
		update_site_option(
			self::OPTION,
			array(
				'settings'  => $css,
				'templates' => array(),
			)
		);
		return true;
	}

	/**
	 * Gemerkter Altbestand.
	 *
	 * @return array{settings: string, templates: array<string, array{name: string, css: string}>}
	 */
	public static function pending( bool $network = false ): array {
		$raw = $network ? get_site_option( self::OPTION, array() ) : get_option( self::OPTION, array() );
		$raw = is_array( $raw ) ? $raw : array();
		$out = array(
			'settings'  => is_string( $raw['settings'] ?? null ) ? $raw['settings'] : '',
			'templates' => array(),
		);
		foreach ( (array) ( $raw['templates'] ?? array() ) as $slug => $row ) {
			if ( is_array( $row ) && is_string( $row['css'] ?? null ) && '' !== $row['css'] ) {
				$out['templates'][ (string) $slug ] = array(
					'name' => (string) ( $row['name'] ?? $slug ),
					'css'  => $row['css'],
				);
			}
		}
		return $out;
	}

	/**
	 * Hinweis auf den Seiten des Plugins (Einstellungen, Vorlagen), solange es Altbestand gibt.
	 */
	public static function print_notice( bool $network = false ): void {
		if ( ! current_user_can( $network ? 'manage_network_options' : 'manage_options' ) ) {
			return;
		}
		$data = self::pending( $network );
		if ( '' === $data['settings'] && ! $data['templates'] ) {
			return;
		}
		$action = $network ? network_admin_url( 'edit.php?action=' . self::ACTION ) : admin_url( 'admin-post.php' );
		?>
		<div class="notice notice-warning is-dismissible acp-legacy-css">
			<p><strong><?php esc_html_e( 'Your earlier custom CSS is no longer applied.', 'affilinode' ); ?></strong></p>
			<p><?php esc_html_e( 'The fields for custom CSS have been removed from affilinode. If you still need these styles, copy them to Appearance → Customize → Additional CSS (or Styles → Additional CSS in the Site Editor). Colours, button size, corner radius and badge colours can be set in the settings.', 'affilinode' ); ?></p>
			<?php if ( '' !== $data['settings'] ) : ?>
				<p><label for="acp-legacy-css-settings"><strong><?php esc_html_e( 'From the settings', 'affilinode' ); ?></strong></label></p>
				<textarea id="acp-legacy-css-settings" class="large-text code" rows="6" readonly><?php echo esc_textarea( $data['settings'] ); ?></textarea>
			<?php endif; ?>
			<?php foreach ( $data['templates'] as $slug => $row ) : ?>
				<p>
					<label for="<?php echo esc_attr( 'acp-legacy-css-' . $slug ); ?>">
						<strong>
							<?php
							/* translators: %s: template name */
							echo esc_html( sprintf( __( 'From the template “%s”', 'affilinode' ), $row['name'] ) );
							?>
						</strong>
					</label>
				</p>
				<textarea id="<?php echo esc_attr( 'acp-legacy-css-' . $slug ); ?>" class="large-text code" rows="6" readonly><?php echo esc_textarea( $row['css'] ); ?></textarea>
			<?php endforeach; ?>
			<form method="post" action="<?php echo esc_url( $action ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>">
				<?php wp_nonce_field( self::ACTION ); ?>
				<p><?php submit_button( __( 'I have copied it – remove this notice', 'affilinode' ), 'secondary', 'submit', false ); ?></p>
			</form>
		</div>
		<?php
	}

	/** Knopf „Hinweis entfernen“: löscht den Altbestand endgültig. */
	public static function dismiss(): void {
		$network = function_exists( 'is_network_admin' ) && is_network_admin();
		if ( ! current_user_can( $network ? 'manage_network_options' : 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'affilinode' ), 403 );
		}
		check_admin_referer( self::ACTION );
		if ( $network ) {
			delete_site_option( self::OPTION );
			wp_safe_redirect( network_admin_url( 'admin.php?page=' . Admin::SLUG ) );
		} else {
			delete_option( self::OPTION );
			wp_safe_redirect( admin_url( 'admin.php?page=' . Admin::SLUG ) );
		}
		exit;
	}
}
