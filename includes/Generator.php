<?php
/**
 * Shortcode-Generator: Admin-Seite, Button im klassischen Editor, Block im Block-Editor und Knopf in der
 * Format-Leiste von Absätzen (Textlink bzw. Einzelfeld im Fließtext).
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class Generator {

	public const SLUG   = 'affiliate-central-generator';
	public const HANDLE = 'affilinode-generator';
	public const BLOCK  = 'affilinode/shortcode';

	/** Name bis 0.29 – bleibt (im Inserter versteckt) registriert, damit vorhandene Beiträge weiter rendern. */
	public const LEGACY_BLOCK = 'affiliate-central/shortcode';

	public const BLOCK_HANDLE = 'affilinode-block';

	/** Knopf „affilinode-Link“ in der Format-Leiste (assets/js/format.js). */
	public const FORMAT_HANDLE = 'affilinode-format';

	private static string $hook = '';

	public static function register_hooks(): void {
		add_action( 'init', array( self::class, 'register_block' ) );
		if ( is_admin() ) {
			add_action( 'admin_menu', array( self::class, 'menu' ) );
			add_action( 'admin_enqueue_scripts', array( self::class, 'admin_assets' ) );
			add_action( 'media_buttons', array( self::class, 'media_button' ), 15 );
			add_action( 'enqueue_block_editor_assets', array( self::class, 'block_editor_assets' ) );
		}
	}

	public static function menu(): void {
		// Das Hauptmenü gehört Menu; hier hängt nur noch der Generator als Unterseite darin.
		self::$hook = Menu::submenu(
			self::SLUG,
			__( 'Shortcode generator', 'affilinode' ),
			__( 'Shortcode generator', 'affilinode' ),
			'edit_posts',
			array( self::class, 'page' ),
			Menu::ORDER['generator']
		);
	}

	public static function page(): void {
		?>
		<div class="wrap acp-admin">
			<?php Menu::header( self::SLUG, __( 'Shortcode generator', 'affilinode' ) ); ?>
			<p class="description"><?php esc_html_e( 'Choose a view, pick products or a list, set the options – the finished shortcode and a live preview appear below.', 'affilinode' ); ?></p>
			<div id="acp-generator-root" class="acp-gen-page"></div>
			<noscript><p><?php esc_html_e( 'The generator requires JavaScript.', 'affilinode' ); ?></p></noscript>
		</div>
		<?php
	}

	/**
	 * @param string $hook_suffix Admin-Seite.
	 */
	public static function admin_assets( $hook_suffix ): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( '' !== self::$hook && $hook_suffix === self::$hook ) {
			wp_enqueue_style( ProductsPage::HANDLE, plugins_url( 'assets/css/admin.css', FILE ), array(), VERSION );
			self::enqueue( 0 );
			wp_add_inline_script( self::HANDLE, 'document.addEventListener("DOMContentLoaded",function(){var r=document.getElementById("acp-generator-root");if(r){window.affilinodeGenerator.mount(r,{});}});' );
			return;
		}
		// Klassischer Editor (post.php/post-new.php ohne Block-Editor).
		if ( $screen && 'post' === $screen->base && ! ( method_exists( $screen, 'is_block_editor' ) && $screen->is_block_editor() ) && current_user_can( 'edit_posts' ) ) {
			global $post;
			self::enqueue( $post instanceof \WP_Post ? (int) $post->ID : 0 );
		}
	}

	/** Button „affilinode“ neben „Dateien hinzufügen“. */
	public static function media_button( $editor_id = 'content' ): void {
		if ( ! current_user_can( 'edit_posts' ) ) {
			return;
		}
		printf(
			'<button type="button" class="button acp-gen-open" data-editor="%1$s"><span class="dashicons dashicons-cart" style="vertical-align:text-top" aria-hidden="true"></span> %2$s</button>',
			esc_attr( (string) $editor_id ),
			esc_html__( 'affilinode', 'affilinode' )
		);
	}

	public static function block_editor_assets(): void {
		if ( ! current_user_can( 'edit_posts' ) ) {
			return;
		}
		global $post;
		self::enqueue( $post instanceof \WP_Post ? (int) $post->ID : 0 );
		// „affilinode-Link“ in der Format-Leiste von Absätzen: Textlink bzw. Einzelfeld mitten im Text (öffnet den Generator)
		wp_enqueue_script( self::FORMAT_HANDLE, plugins_url( 'assets/js/format.js', FILE ), array( self::HANDLE, 'wp-rich-text', 'wp-block-editor', 'wp-element', 'wp-i18n', 'wp-data' ), VERSION, true );
		wp_set_script_translations( self::FORMAT_HANDLE, 'affilinode', dirname( FILE ) . '/languages' );
	}

	/**
	 * Generator-Script, -Styles und Konfiguration.
	 */
	public static function enqueue( int $post_id ): void {
		$base = plugins_url( 'assets/', FILE );
		wp_enqueue_style( self::HANDLE, $base . 'css/generator.css', array(), VERSION );
		/*
		 * „Neu importieren“ im Generator (#117): derselbe Import-Kern wie die Seite „Produktimport“ – nur mit
		 * API-Schlüssel und Recht zum Importieren (ImportPage::can_import()), sonst fehlt der Abschnitt.
		 */
		$deps = array( 'wp-i18n' );
		if ( ImportPage::enqueue_core() ) {
			$deps[] = ImportPage::CORE_HANDLE;
		}
		wp_enqueue_script( self::HANDLE, $base . 'js/generator.js', $deps, VERSION, true );
		wp_set_script_translations( self::HANDLE, 'affilinode', dirname( FILE ) . '/languages' );

		$scope     = I18n::scope( $post_id ?: null );
		$languages = array();
		foreach ( I18n::languages() as $language ) {
			$languages[] = array(
				'locale' => I18n::bcp47( $language['locale'] ),
				'name'   => $language['name'],
			);
		}
		$config = array(
			'rest'      => esc_url_raw( rest_url( Rest::NS . '/' ) ),
			'nonce'     => wp_create_nonce( 'wp_rest' ),
			// Vorschau-Seite für den iframe (Preview): Shortcode, Sprache und Beitrag hängt generator.js an
			'preview'   => Preview::url( 'shortcode' ),
			'postId'    => $post_id,
			'locale'    => $scope['locale'],
			'country'   => $scope['country'],
			'languages' => $languages,
			'polylang'  => I18n::polylang(),
			// Tarifrechner (Calculators.php) für die Auswahl im Generator
			'calculators' => array_values(
				array_map(
					static fn( array $c ): array => array(
						'key'   => $c['key'],
						'label' => '' !== $c['label'] ? $c['label'] : $c['key'],
					),
					Calculators::all()
				)
			),
			// Eigene Vorlagen (#79): [ template="custom:<slug>", „Eigene Vorlage: Name“ ] für die Auswahl „Layout“
			'templates' => CustomTemplates::choices(),
			'defaults'  => array(
				'columns' => '3',
				'ranking' => (bool) Settings::get( 'list_ranking' ),
			),
			// Darstellungen mit Attribut tracking (eigene Amazon-Tracking-ID, TrackingId.php) und dessen Prüfmuster
			'tracking'  => array(
				'tags'    => array_values( array_filter( Shortcodes::TAGS, static fn( string $tag ): bool => array_key_exists( 'tracking', Shortcodes::defaults( $tag ) ) ) ),
				'pattern' => View::TRACKING_PATTERN,
				'max'     => View::TRACKING_MAX,
			),
		);
		wp_add_inline_script( self::HANDLE, 'window.affilinodeGeneratorConfig=' . wp_json_encode( $config ) . ';', 'before' );
	}

	/** Block „affilinode“ ohne Build-Schritt. */
	public static function register_block(): void {
		if ( ! function_exists( 'register_block_type' ) ) {
			return;
		}
		$base = plugins_url( 'assets/', FILE );
		wp_register_script( self::BLOCK_HANDLE, $base . 'js/block.js', array( 'wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components', 'wp-server-side-render', 'wp-i18n', 'wp-data' ), VERSION, true );
		wp_set_script_translations( self::BLOCK_HANDLE, 'affilinode', dirname( FILE ) . '/languages' );
		Assets::register();

		foreach ( array( self::BLOCK => true, self::LEGACY_BLOCK => false ) as $name => $current ) {
			register_block_type(
				$name,
				array(
					'api_version'     => 3,
					'editor_script'   => self::BLOCK_HANDLE,
					'editor_style'    => array( Assets::STYLE, Assets::STYLE . '-cards', Assets::STYLE . '-offers', Assets::STYLE . '-compare', Assets::STYLE . '-price-history', Assets::STYLE . '-tariffs' ),
					'attributes'      => array(
						'shortcode' => array(
							'type'    => 'string',
							'default' => '',
						),
					),
					'render_callback' => array( self::class, 'render_block' ),
					// Der alte Name erscheint nicht mehr im Inserter; vorhandene Blöcke rendern und lassen sich umwandeln.
					'supports'        => array(
						'html'     => false,
						'inserter' => $current,
					),
				)
			);
		}
	}

	/**
	 * Block-Ausgabe: nur eigene Shortcodes rendern.
	 *
	 * @param array          $attributes Block-Attribute.
	 * @param string         $content    Inhalt (ungenutzt).
	 * @param \WP_Block|null $block      Block – am Namen ist der alte Block zu erkennen.
	 */
	public static function render_block( $attributes, $content = '', $block = null ): string {
		if ( $block instanceof \WP_Block && self::LEGACY_BLOCK === $block->name ) {
			// Alter Name affiliate-central/shortcode: als veraltet melden (nur mit WP_DEBUG), entfällt mit 1.0 (#147)
			Legacy::deprecated_block( substr( self::LEGACY_BLOCK, strlen( Blocks::LEGACY_PREFIX ) ) );
		}
		$parsed = Rest::parse( (string) ( $attributes['shortcode'] ?? '' ) );
		if ( null === $parsed ) {
			return '';
		}
		return Plugin::instance()->shortcodes()->shortcode( $parsed[1], null, $parsed[0] );
	}
}
