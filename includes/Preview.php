<?php
/**
 * Vorschau-Seite für die iframes im Backend: Darstellung (#71), Vorlagen-Editor (#79) und Shortcode-Generator.
 *
 * Statt eines selbst geschriebenen Dokuments mit eingebetteten <style>-Blöcken liefert admin-post.php?action=affilinode_preview
 * eine kleine Seite, deren Stile über die Style-API von WordPress laufen (wp_register_style/wp_enqueue_style,
 * wp_add_inline_style, wp_print_styles) – dieselben registrierten Stylesheets wie im Frontend (Assets::register()).
 * Die iframes bleiben sandboxed ohne Skripte; die Live-Aktualisierung (settings-preview.js, template-editor.js)
 * ersetzt Inhalte von außen.
 *
 * Zugriff: angemeldet, passendes Recht (Generator: edit_posts, Darstellung und Vorlagen: manage_options) und Nonce.
 * Die Seite ändert nichts.
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class Preview {

	public const ACTION = 'affilinode_preview';

	/** Handle der Stile der Vorschau-Seite selbst (Hintergrund, Abstände). */
	public const HANDLE = 'affilinode-preview';

	/** Bereiche und das Recht, das sie brauchen. */
	private const KINDS = array(
		'appearance' => 'manage_options',
		'template'   => 'manage_options',
		'shortcode'  => 'edit_posts',
	);

	public static function register_hooks(): void {
		if ( is_admin() ) {
			add_action( 'admin_post_' . self::ACTION, array( self::class, 'serve' ) );
		}
	}

	/**
	 * Adresse der Vorschau (mit Nonce).
	 *
	 * @param string                    $kind appearance | template | shortcode.
	 * @param array<string, string|int> $args Weitere Parameter (slug; shortcode, locale, post_id).
	 */
	public static function url( string $kind, array $args = array() ): string {
		return add_query_arg(
			urlencode_deep(
				array(
					'action'   => self::ACTION,
					'kind'     => $kind,
					'_wpnonce' => wp_create_nonce( self::ACTION ),
				) + $args
			),
			admin_url( 'admin-post.php' )
		);
	}

	/** Seite ausgeben (Rechte und Nonce zuerst, dann erst Verarbeitung). */
	public static function serve(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Nur die Art wird gelesen, um das Recht zu wählen; das Nonce prüft check_admin_referer() gleich danach, vor jeder weiteren Verarbeitung.
		$kind = isset( $_GET['kind'] ) ? sanitize_key( wp_unslash( $_GET['kind'] ) ) : '';
		if ( ! isset( self::KINDS[ $kind ] ) || ! current_user_can( self::KINDS[ $kind ] ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'affilinode' ), 403 );
		}
		check_admin_referer( self::ACTION );

		$html = '';
		if ( 'appearance' === $kind ) {
			$html = Admin::appearance_preview_html();
		} elseif ( 'template' === $kind ) {
			$slug = isset( $_GET['slug'] ) ? CustomTemplates::slug( sanitize_text_field( wp_unslash( $_GET['slug'] ) ) ) : '';
			$tpl  = '' !== $slug ? CustomTemplates::get( $slug ) : null;
			$html = null !== $tpl ? TemplatesPage::preview_html( $tpl ) : '';
		} else {
			$shortcode = isset( $_GET['shortcode'] ) ? sanitize_text_field( wp_unslash( $_GET['shortcode'] ) ) : '';
			$locale    = isset( $_GET['locale'] ) ? Rest::clean_locale( sanitize_text_field( wp_unslash( $_GET['locale'] ) ) ) : '';
			$post_id   = isset( $_GET['post_id'] ) ? absint( wp_unslash( $_GET['post_id'] ) ) : 0;
			$data      = Rest::preview_data( $shortcode, $locale, $post_id );
			$html      = is_wp_error( $data ) ? '' : (string) $data['html'];
		}
		self::page( $html );
		exit;
	}

	/**
	 * Seite mit den Stilen des Frontends und dem Inhalt.
	 *
	 * @param string $html Fertig gerenderte Boxen (Ausgabe der eigenen Templates, dort escaped).
	 */
	public static function page( string $html ): void {
		Assets::register();
		foreach ( array( '', '-cards', '-offers', '-compare', '-price-history', '-price-alert', '-tariffs' ) as $part ) {
			wp_enqueue_style( Assets::STYLE . $part );
		}
		$dark = 'dark' === (string) Settings::get( 'color_scheme' );
		wp_register_style( self::HANDLE, false, array( Assets::STYLE ), VERSION );
		wp_add_inline_style(
			self::HANDLE,
			'body{margin:0;padding:16px;font:15px/1.5 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;color:' . ( $dark ? '#e8eaf0' : '#151821' ) . ';background:' . ( $dark ? '#0e1015' : '#fff' ) . '}.acp{margin:0 0 16px}'
		);
		wp_enqueue_style( self::HANDLE );

		if ( ! headers_sent() ) {
			nocache_headers();
			header( 'Content-Type: text/html; charset=' . get_option( 'blog_charset' ) );
			header( 'X-Robots-Tag: noindex, nofollow' );
		}
		?>
<!doctype html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="<?php bloginfo( 'charset' ); ?>">
<meta name="robots" content="noindex, nofollow">
<title><?php esc_html_e( 'Preview', 'affilinode' ); ?></title>
		<?php wp_print_styles(); ?>
</head>
<body>
		<?php echo View::kses_page( $html ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Filtered by View::kses_page() (allowed tags and protocols only). ?>
</body>
</html>
		<?php
	}
}
