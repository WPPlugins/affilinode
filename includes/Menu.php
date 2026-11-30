<?php
/**
 * Das Menü „affilinode“ und die Reihenfolge seiner Unterseiten.
 *
 * Vorher legten Generator und Migration jeweils ihr eigenes Hauptmenü an und die Einstellungen saßen
 * unter „Einstellungen → affilinode“. Wer das Plugin benutzte, suchte seine Seiten an drei Stellen.
 * Jetzt gibt es genau ein Menü, und diese Datei bestimmt, was darin in welcher Reihenfolge steht.
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class Menu {

	/**
	 * Slug des Hauptmenüs – und zugleich der Slug seines ERSTEN Eintrags.
	 *
	 * WordPress legt zu jedem Hauptmenü automatisch einen gleichnamigen Unterpunkt an. Registriert man
	 * eine Unterseite mit demselben Slug, ersetzt deren Titel diesen Eintrag. Nur so steht dort
	 * „Produkte“ statt einem zweiten „affilinode“.
	 */
	public const SLUG = 'affiliate-central';

	/**
	 * Menüsymbol: der Knotenbogen aus dem Logo (brand/svg/affilinode-zeichen-schwarz.svg) als Fläche.
	 * WordPress färbt SVG-Symbole über fill passend zum Farbschema um – deshalb schwarz und ohne Striche.
	 */
	private const ICON = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="12 11.5 40 40"><path d="M15.5 42V28A16.5 16.5 0 0 1 48.5 28V42H39.5V28A7.5 7.5 0 0 0 24.5 28V42Z" fill="black"/><circle cx="20" cy="44" r="7.5" fill="black"/><circle cx="44" cy="44" r="7.5" fill="black"/></svg>';

	/**
	 * Position im Admin-Menü: unter Kommentaren (25) und den Inhaltstypen, über Design (60).
	 * Die Nachkommastelle verringert die Gefahr, mit einem anderen Plugin auf derselben Position zu landen.
	 */
	private const POSITION = 58.4;

	/** Reihenfolge der Einträge – an einer Stelle, statt verteilt über fünf Dateien. */
	public const ORDER = array(
		'products'  => 10,
		'import'    => 20,
		'generator' => 30,
		'stats'     => 35,
		'post_check' => 36,
		'calculators' => 37,
		'topics'    => 38,
		'migration' => 40,
		'legacy'    => 41,
		'autolink'  => 85,
		'templates' => 88,
		'settings'  => 90,
	);

	public static function register_hooks(): void {
		if ( ! is_admin() ) {
			return;
		}
		// Priorität 5: vor allen Unterseiten – sonst legt WordPress deren Elternmenü selbst an.
		add_action( 'admin_menu', array( self::class, 'menu' ), 5 );
		add_action( 'network_admin_menu', array( self::class, 'menu' ), 5 );
		/*
		 * Nicht admin_init: Eine Seite, die es nicht (mehr) gibt, weist WordPress schon in menu.php ab –
		 * VOR admin_init – mit „keine Berechtigung“. admin_page_access_denied läuft genau davor.
		 */
		add_action( 'admin_page_access_denied', array( self::class, 'redirect_old_settings' ) );
	}

	public static function menu(): void {
		add_menu_page(
			__( 'affilinode', 'affilinode' ),
			__( 'affilinode', 'affilinode' ),
			self::capability(),
			self::SLUG,
			self::first_page(),
			'data:image/svg+xml;base64,' . base64_encode( self::ICON ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Data-URI des Menüsymbols
			self::POSITION
		);
	}

	/**
	 * Wer das Menü überhaupt sieht. Im Netzwerk-Admin geht es nur um Migration und Einstellungen,
	 * auf einer Site auch um Produkte und Shortcodes – deshalb dort die niedrigere Schwelle.
	 */
	public static function capability(): string {
		return is_network_admin() ? 'manage_network_options' : 'edit_posts';
	}

	/**
	 * Wer den Slug des Hauptmenüs bekommt. Im Netzwerk-Admin gibt es keine Produkte einer Site,
	 * dort führt die Migration die Liste an.
	 *
	 * @return callable
	 */
	private static function first_page(): callable {
		return is_network_admin()
			? array( MigrationPage::class, 'page' )
			: array( ProductsPage::class, 'page' );
	}

	/**
	 * Unterseite anmelden. Die `$order`-Angabe ist Absicht: Sonst sortiert WordPress nach der
	 * Reihenfolge der Registrierung, und die hängt davon ab, in welcher Reihenfolge Klassen ihre Hooks
	 * setzen – also von etwas, das mit der Bedienung nichts zu tun hat.
	 *
	 * @param callable|string $callback Ausgabe der Seite.
	 */
	public static function submenu(
		string $slug,
		string $page_title,
		string $menu_title,
		string $capability,
		$callback,
		int $order
	): string {
		$hook = add_submenu_page( self::SLUG, $page_title, $menu_title, $capability, $slug, $callback, $order );
		return is_string( $hook ) ? $hook : '';
	}

	/**
	 * Die Einstellungen lagen bisher unter „Einstellungen → affilinode“
	 * (`options-general.php?page=affiliate-central`). Gespeicherte Lesezeichen und Links aus älteren
	 * Anleitungen zeigen weiterhin dorthin; ohne Weiterleitung landet man kommentarlos auf den
	 * allgemeinen WordPress-Einstellungen und sucht.
	 */
	public static function redirect_old_settings(): void {
		global $pagenow;
		// Im Netzwerk-Admin lagen sie unter settings.php?page=… – dieselbe Weiterleitung, andere Adresse.
		$network = is_network_admin();
		if ( ( $network ? 'settings.php' : 'options-general.php' ) !== $pagenow || ! current_user_can( $network ? 'manage_network_options' : 'manage_options' ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Nur ein Seitenwechsel, keine Änderung.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		if ( ! in_array( $page, array( self::SLUG, Admin::SLUG ), true ) ) {
			return;
		}
		wp_safe_redirect( $network ? network_admin_url( 'admin.php?page=' . Admin::SLUG ) : admin_url( 'admin.php?page=' . Admin::SLUG ) );
		exit;
	}

	/** Gemeinsame Kopfzeile aller Seiten: Titel, Reiter-Leiste, Hinweis auf den Verbindungszustand. */
	/**
	 * Zeigt der Admin-Bildschirm eine Seite des Plugins (oder, mit $plugins_list, die Plugin-Liste)? Hinweise des Plugins
	 * erscheinen nur dort, nie auf dem Dashboard oder fremden Seiten. Ohne Bildschirm-Funktion (Tests, frühe Aufrufe) gilt
	 * die Prüfung als erfüllt.
	 *
	 * @param bool $plugins_list Auch die Seite „Plugins“ zählt.
	 */
	public static function on_plugin_screen( bool $plugins_list = false ): bool {
		if ( ! function_exists( 'get_current_screen' ) ) {
			return true;
		}
		$screen = get_current_screen();
		$id     = is_object( $screen ) ? (string) $screen->id : '';
		if ( '' === $id ) {
			return false;
		}
		return ( $plugins_list && 'plugins' === $id ) || str_contains( $id, self::SLUG ) || str_contains( $id, 'affilinode' );
	}

	public static function header( string $current, string $title ): void {
		?>
		<div class="acp-admin-head">
			<h1 class="wp-heading-inline"><?php echo esc_html( $title ); ?></h1>
			<nav class="acp-admin-nav" aria-label="<?php esc_attr_e( 'affilinode sections', 'affilinode' ); ?>">
				<?php foreach ( self::nav_items() as $slug => $label ) : ?>
					<a
						class="acp-admin-nav__item<?php echo $slug === $current ? ' is-current' : ''; ?>"
						href="<?php echo esc_url( admin_url( 'admin.php?page=' . $slug ) ); ?>"
						<?php echo $slug === $current ? 'aria-current="page"' : ''; ?>
					><?php echo esc_html( $label ); ?></a>
				<?php endforeach; ?>
			</nav>
		</div>
		<?php
	}

	/**
	 * Einträge der Kopfzeile – nur die, die der angemeldete Mensch auch aufrufen darf.
	 *
	 * @return array<string, string>
	 */
	private static function nav_items(): array {
		$items = array();
		if ( current_user_can( 'edit_posts' ) ) {
			$items[ self::SLUG ]           = __( 'Products', 'affilinode' );
			$items[ ImportPage::SLUG ]     = __( 'Product import', 'affilinode' );
			$items[ Generator::SLUG ]      = __( 'Shortcode generator', 'affilinode' );
		}
		if ( current_user_can( 'manage_options' ) ) {
			$items[ TemplatesPage::SLUG ] = __( 'Templates', 'affilinode' );
			$items[ Admin::SLUG ]         = __( 'Settings', 'affilinode' );
		}
		return $items;
	}
}
