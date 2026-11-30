<?php
/**
 * „Produkte“: Übersicht über den Katalog, der dieser Site zur Verfügung steht.
 *
 * Bisher sah man die eigenen Produkte nur im affilinode-Dashboard – wer einen Beitrag schrieb, musste
 * das Fenster wechseln, um nachzusehen, ob ein Gerät überhaupt vorhanden ist. Diese Seite holt die
 * Liste dorthin, wo geschrieben wird, und gibt zu jedem Produkt den fertigen Shortcode aus.
 *
 * Die Daten kommen aus `/v1/categories/:type/products` (blätterbar, auch ohne Suchbegriff) bzw. aus
 * `/v1/search`, sobald jemand etwas eingibt.
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class ProductsPage {

	public const HANDLE = 'affilinode-products';
	public const NONCE  = 'affilinode_products';

	/** Produkte je Seite. 24 füllt ein Raster aus drei oder vier Spalten sauber. */
	private const PER_PAGE = 24;

	private static string $hook = '';

	public static function register_hooks(): void {
		if ( ! is_admin() || is_network_admin() ) {
			return;
		}
		add_action( 'admin_menu', array( self::class, 'menu' ), 10 );
		add_action( 'admin_enqueue_scripts', array( self::class, 'assets' ) );
		add_action( 'wp_ajax_affilinode_products', array( self::class, 'ajax_products' ) );
	}

	public static function menu(): void {
		// Gleicher Slug wie das Hauptmenü: ersetzt den sonst doppelten Eintrag „affilinode“.
		self::$hook = Menu::submenu(
			Menu::SLUG,
			__( 'Products', 'affilinode' ),
			__( 'Products', 'affilinode' ),
			'edit_posts',
			array( self::class, 'page' ),
			Menu::ORDER['products']
		);
	}

	public static function page(): void {
		$settings  = Settings::all();
		$connected = '' !== Settings::api_key( $settings );
		?>
		<div class="wrap acp-admin">
			<?php Menu::header( Menu::SLUG, __( 'Products', 'affilinode' ) ); ?>

			<?php if ( ! $connected ) : ?>
				<div class="notice is-dismissible notice-warning">
					<p>
						<?php esc_html_e( 'Not connected to affilinode yet: the API key is missing.', 'affilinode' ); ?>
						<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . Admin::SLUG ) ); ?>"><?php esc_html_e( 'Set up now', 'affilinode' ); ?></a>
					</p>
				</div>
			<?php else : ?>
				<?php self::product_pages(); ?>
				<div id="acp-products-root" class="acp-products"
					data-empty="<?php esc_attr_e( 'No products found.', 'affilinode' ); ?>"></div>
				<noscript><p><?php esc_html_e( 'The product overview requires JavaScript.', 'affilinode' ); ?></p></noscript>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Produktseiten für den ganzen Katalog auf einmal (ProductPagesSync) – nur für Admins, denn der Knopf legt unter
	 * Umständen tausende Seiten an. Sind Produktseiten aus, steht stattdessen der Weg zur Einstellung da.
	 */
	private static function product_pages(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$settings = admin_url( 'admin.php?page=' . Admin::SLUG ) . '#acp-sec-products';
		?>
		<div class="acp-products__pages">
			<?php if ( ! ProductPost::enabled() ) : ?>
				<p class="description">
					<?php esc_html_e( 'Product pages are switched off: with them, every product gets its own page with description, price comparison and technical data.', 'affilinode' ); ?>
					<a href="<?php echo esc_url( $settings ); ?>"><?php esc_html_e( 'Switch on in the settings', 'affilinode' ); ?></a>
				</p>
			<?php else : ?>
				<p class="description">
					<?php
					echo esc_html(
						ProductPagesSync::auto()
							? __( 'Product pages are created automatically every hour for new products. The button starts the next run right away.', 'affilinode' )
							: __( 'Creates a product page for every active product that has none yet – existing pages stay as they are. Large catalogues are worked through in the background.', 'affilinode' )
					);
					?>
					<a href="<?php echo esc_url( $settings ); ?>"><?php esc_html_e( 'Settings', 'affilinode' ); ?></a>
				</p>
				<?php ProductPagesSync::print_status( 'products' ); ?>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * @param string $hook_suffix Admin-Seite.
	 */
	public static function assets( $hook_suffix ): void {
		if ( '' === self::$hook || $hook_suffix !== self::$hook ) {
			return;
		}
		$settings = Settings::all();
		wp_enqueue_style( self::HANDLE, plugins_url( 'assets/css/admin.css', FILE ), array(), VERSION );
		wp_enqueue_script( self::HANDLE, plugins_url( 'assets/js/admin-products.js', FILE ), array(), VERSION, true );
		wp_localize_script(
			self::HANDLE,
			'affilinodeProducts',
			array(
				'ajaxUrl'   => admin_url( 'admin-ajax.php' ),
				'nonce'     => wp_create_nonce( self::NONCE ),
				'perPage'   => self::PER_PAGE,
				'country'   => (string) $settings['country'],
				'dashboard' => self::dashboard_url( Upstream::url() ),
				// Produktseiten (eigener Beitragstyp): nur wenn eingeschaltet, sonst kein Knopf.
				'pageAction' => ProductPost::enabled() ? admin_url( 'admin-post.php' ) : '',
				'pageNonce'  => ProductPost::enabled() ? wp_create_nonce( 'affilinode_create_product_page' ) : '',
				// Social-Assistent (#124): Geo-Kurzlink je Produkt
				'channels'   => self::SHORT_LINK_CHANNELS,
				'i18n'      => self::i18n(),
			)
		);
	}

	/**
	 * Adresse des affilinode-Dashboards, abgeleitet aus der API-Adresse (api.… → dash.…).
	 * Passt das Muster nicht, gibt es eben keinen Link – geraten wird nicht.
	 */
	public static function dashboard_url( string $api_url ): string {
		$host = (string) parse_url( $api_url, PHP_URL_HOST ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- pure function, also used in the search box and its self-test.
		if ( '' === $host || ! str_starts_with( $host, 'api.' ) ) {
			return '';
		}
		return 'https://dash.' . substr( $host, 4 );
	}

	/**
	 * @return array<string, string>
	 */
	private static function i18n(): array {
		return array(
			'search'      => __( 'Search products …', 'affilinode' ),
			'allTypes'    => __( 'All product types', 'affilinode' ),
			'loading'     => __( 'Loading …', 'affilinode' ),
			'more'        => __( 'Load more', 'affilinode' ),
			'copy'        => __( 'Copy shortcode', 'affilinode' ),
			'copied'      => __( 'Copied', 'affilinode' ),
			'noOffer'     => __( 'No offer in this country', 'affilinode' ),
			'openInDash'  => __( 'Open in the dashboard', 'affilinode' ),
			'searchHint'  => __( 'At least two characters.', 'affilinode' ),
			'error'       => __( 'The request failed.', 'affilinode' ),
			'resultCount' => __( 'Results', 'affilinode' ),
			'catalogOnly' => __( 'Catalogue only', 'affilinode' ),
			'createPage'  => __( 'Create product page', 'affilinode' ),
			'geoLink'     => __( 'Geo short link', 'affilinode' ),
			'geoLinkHint' => __( 'One link for social media that leads every visitor to the right offer in their country. Rules and clicks: affilinode dashboard → Links.', 'affilinode' ),
			'channel'     => __( 'Channel', 'affilinode' ),
			'create'      => __( 'Create', 'affilinode' ),
			'creating'    => __( 'Creating …', 'affilinode' ),
			'overview'    => __( 'Always show the overview page', 'affilinode' ),
			'copyLink'    => __( 'Copy link', 'affilinode' ),
			// Eigene Rabattcodes (#175) als Textbaustein
			'codeSnippet' => __( 'Text with your discount code', 'affilinode' ),
			'copyText'    => __( 'Copy text', 'affilinode' ),
		);
	}

	/**
	 * AJAX: Produktarten und Produkte holen. Der API-Schlüssel bleibt dabei auf dem Server – das
	 * Browser-Skript sieht ihn nie.
	 */
	public static function ajax_products(): void {
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'affilinode' ) ), 403 );
		}
		check_ajax_referer( self::NONCE );

		$settings = Settings::all();
		$client   = new Client( Settings::api_key( $settings ), 15 );
		$locale   = self::locale();
		$country  = (string) $settings['country'];

		$what = isset( $_POST['what'] ) ? sanitize_key( wp_unslash( $_POST['what'] ) ) : '';
		if ( 'shortlink' === $what ) {
			// Geo-Kurzlink für Social Media (#124): Ziel je Land des Besuchers, Regeln und Statistik im Dashboard
			$payload = self::short_link_payload(
				isset( $_POST['product'] ) ? sanitize_text_field( wp_unslash( $_POST['product'] ) ) : '',
				isset( $_POST['channel'] ) ? sanitize_text_field( wp_unslash( $_POST['channel'] ) ) : '',
				! empty( $_POST['overview'] )
			);
			if ( null === $payload ) {
				wp_send_json_error( array( 'message' => __( 'Choose a product and a channel.', 'affilinode' ) ), 200 );
			}
			self::respond( $client->create_short_link( $payload ) );
		}
		if ( 'categories' === $what ) {
			$result = $client->categories( $locale );
			self::respond( $result );
		}

		$q      = isset( $_POST['q'] ) ? sanitize_text_field( wp_unslash( $_POST['q'] ) ) : '';
		$type   = isset( $_POST['type'] ) ? sanitize_key( wp_unslash( $_POST['type'] ) ) : '';
		$cursor = isset( $_POST['cursor'] ) ? sanitize_text_field( wp_unslash( $_POST['cursor'] ) ) : '';

		/*
		 * Zwei Quellen, weil keine allein beides kann: `/v1/search` sucht über alle Produktarten, liefert
		 * aber keinen Cursor; die Kategorie-Liste blättert, braucht aber eine Produktart. Ohne beides
		 * müsste man entweder auf die Suche oder auf das Blättern verzichten.
		 */
		if ( '' !== $q && '' === $type ) {
			self::respond( $client->search( $q, '', self::PER_PAGE, $locale, $country ) );
		}

		if ( '' === $type ) {
			wp_send_json_success( array( 'products' => array(), 'needsType' => true ) );
		}

		$extra = array();
		if ( '' !== $q ) {
			$extra['q'] = $q;
		}
		if ( '' !== $cursor ) {
			$extra['cursor'] = $cursor;
		}
		self::respond( $client->category_products( $type, $locale, $country, self::PER_PAGE, $extra ) );
	}

	/** Kanäle des Social-Assistenten – wie SHORT_LINK_CHANNEL_PRESETS im Server. */
	public const SHORT_LINK_CHANNELS = array( 'instagram', 'tiktok', 'youtube', 'pinterest', 'newsletter', 'whatsapp' );

	/**
	 * Anfrage für POST /v1/short-links prüfen und bauen; ungültig → null.
	 *
	 * @return array{product: string, channel: string, overview?: bool}|null
	 */
	public static function short_link_payload( string $product, string $channel, bool $overview = false ): ?array {
		$product = trim( $product );
		$channel = strtolower( trim( $channel ) );
		if ( '' === $product || strlen( $product ) > 100 || ! preg_match( '/^[A-Za-z0-9._:-]+$/', $product ) ) {
			return null;
		}
		if ( ! in_array( $channel, self::SHORT_LINK_CHANNELS, true ) ) {
			return null;
		}
		$payload = array(
			'product' => $product,
			'channel' => $channel,
		);
		if ( $overview ) {
			$payload['overview'] = true;
		}
		return $payload;
	}

	/**
	 * Locale der Site im Format der API (de-DE statt de_DE).
	 */
	private static function locale(): string {
		$locale = (string) get_locale();
		return '' === $locale ? '' : str_replace( '_', '-', $locale );
	}

	/**
	 * Antwort des Clients an den Browser weiterreichen – beendet die Anfrage.
	 *
	 * @param array{ok: bool, code: int, data: ?array, error: ?string} $result Antwort von Client.
	 */
	private static function respond( array $result ): void {
		if ( ! $result['ok'] ) {
			wp_send_json_error(
				array( 'message' => (string) ( $result['error'] ?? '' ), 'code' => (int) $result['code'] ),
				200
			);
		}
		wp_send_json_success( $result['data'] ?? array() );
	}
}
