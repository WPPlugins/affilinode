<?php
/**
 * Produktseiten als eigener Beitragstyp (wie im Affiliate Toolkit).
 *
 * Je Produkt eine eigene Seite mit Bildern, Beschreibung und Angeboten – mit eigener URL, im Menü
 * verlinkbar, in der Suche und in der Sitemap. Der Beitrag hält nur die Kennung des Produkts
 * (`_affilinode_product`); alles Übrige kommt zur Laufzeit aus der API, damit Preise und Angebote nie veralten.
 *
 * Bewusst `affilinode_product` (bis 0.29 `ac_product`) und nicht `product`: Letzteres gehört WooCommerce. Die Adresse ist über die
 * Einstellungen frei wählbar (Standard `/produkt/…`).
 *
 * Angelegt werden die Seiten einzeln aus der Produktliste (create_page()) oder – auf Wunsch – für jedes Produkt
 * automatisch (ProductPagesSync.php).
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class ProductPost {

	public const TYPE = 'affilinode_product';
	public const META = '_affilinode_product';
	public const NONCE = 'affilinode_product_meta';

	/** Produktart des Produkts (productType.key) – für Kategorie-Hubs und verwandte Seiten (#116). */
	public const TYPE_META = '_affilinode_product_type';

	/** Von der API aufgelöste zentrale ID (die Kennung kann asin:… oder gtin:… sein) – für interne Verweise (#116). */
	public const REF_META = '_affilinode_product_ref';

	/** @var array<int, ?array> Produktdaten je Beitrag in dieser Anfrage. */
	private static array $data = array();

	public static function register_hooks(): void {
		add_action( 'init', array( self::class, 'register' ) );
		add_filter( 'the_content', array( self::class, 'content' ) );
		if ( is_admin() ) {
			add_action( 'add_meta_boxes', array( self::class, 'meta_box' ) );
			add_action( 'save_post_' . self::TYPE, array( self::class, 'save' ), 10, 2 );
			add_filter( 'manage_' . self::TYPE . '_posts_columns', array( self::class, 'columns' ) );
			add_action( 'manage_' . self::TYPE . '_posts_custom_column', array( self::class, 'column' ), 10, 2 );
			add_action( 'admin_enqueue_scripts', array( self::class, 'assets' ) );
			add_action( 'admin_post_affilinode_create_product_page', array( self::class, 'create_page' ) );
		}
	}

	/** Ist der Beitragstyp eingeschaltet? */
	public static function enabled(): bool {
		return (bool) Settings::get( 'product_pages' );
	}

	public static function register(): void {
		if ( ! self::enabled() || ! function_exists( 'register_post_type' ) ) {
			return;
		}
		$slug    = self::slug();
		$archive = trim( (string) Settings::get( 'product_archive_slug' ) );
		register_post_type(
			self::TYPE,
			array(
				'labels'       => array(
					'name'               => __( 'Product pages', 'affilinode' ),
					'singular_name'      => __( 'Product page', 'affilinode' ),
					'add_new_item'       => __( 'New product page', 'affilinode' ),
					'edit_item'          => __( 'Edit product page', 'affilinode' ),
					'search_items'       => __( 'Search product pages', 'affilinode' ),
					'not_found'          => __( 'No product pages found', 'affilinode' ),
					'not_found_in_trash' => __( 'No product pages in the trash', 'affilinode' ),
				),
				'public'       => true,
				'has_archive'  => '' !== $archive ? $archive : false,
				'menu_icon'    => 'dashicons-cart',
				'menu_position' => 26,
				'supports'     => array( 'title', 'editor', 'excerpt', 'thumbnail', 'revisions', 'custom-fields' ),
				'rewrite'      => array(
					'slug'       => $slug,
					'with_front' => false,
				),
				'show_in_rest' => true,
			)
		);
		register_post_meta(
			self::TYPE,
			self::META,
			array(
				'type'              => 'string',
				'single'            => true,
				'show_in_rest'      => true,
				'sanitize_callback' => array( self::class, 'clean_id' ),
				'auth_callback'     => static fn() => current_user_can( 'edit_posts' ),
			)
		);
	}

	/** Adresse der Produktseiten, Standard „produkt“. */
	public static function slug(): string {
		$slug = sanitize_title( (string) Settings::get( 'product_slug' ) );
		return '' === $slug ? 'produkt' : $slug;
	}

	/** Produkt-Kennung: zentrale ID, `asin:…` oder `gtin:…`. */
	public static function clean_id( $value ): string {
		$value = trim( (string) $value );
		return preg_match( '/^[A-Za-z0-9:_-]{1,100}$/', $value ) ? $value : '';
	}

	/** Kennung des Produkts an einem Beitrag (leer = keine). */
	public static function product_id( int $post_id ): string {
		return self::clean_id( (string) get_post_meta( $post_id, self::META, true ) );
	}

	/** Angebote im Preisvergleich der Produktseite (der Shortcode zeigt standardmäßig 5). */
	public const OFFERS = 10;

	/**
	 * Produktseite ausgeben, von oben nach unten:
	 *
	 * 1. Box mit Bildern und Preis (ohne „Mehr erfahren“, wenn die Beschreibung als eigener Abschnitt folgt),
	 * 2. „Beschreibung“: Text und Vor-/Nachteile aus affilinode (Einstellung product_description),
	 * 3. der eigene Text des Autors,
	 * 4. „Preisvergleich“ mit bis zu zehn Angeboten (product_offers),
	 * 5. „Technische Daten“ als Tabelle (product_specs),
	 * 6. „Häufige Fragen“ aus dem Datenblatt mit schema.org/FAQPage (product_faq, Faq.php, #116),
	 * 7. Preisverlauf (product_history; die Amazon-Richtlinie prüft der Shortcode selbst),
	 * 8. „Verwandte Produktseiten“: Alternativen, Zubehör, dieselbe Kategorie (product_related, RelatedPages.php, #116).
	 *
	 * Der Autor bestimmt mit dem Editor, was er selbst dazu schreibt – der Rest ist immer aktuell.
	 *
	 * @param string $content Beitragsinhalt.
	 */
	public static function content( $content ): string {
		$content = (string) $content;
		if (
			! self::enabled()
			|| ! function_exists( 'is_singular' )
			|| ! is_singular( self::TYPE )
			|| ! in_the_loop()
			|| ! is_main_query()
		) {
			return $content;
		}
		$id = self::product_id( (int) get_the_ID() );
		if ( '' === $id ) {
			return $content;
		}
		$shortcodes  = Plugin::instance()->shortcodes();
		$description = (bool) Settings::get( 'product_description' );
		$box         = $shortcodes->shortcode(
			array(
				'id'          => $id,
				'template'    => 'box',
				'thumbs'      => '1',
				'variants'    => Settings::get( 'product_variants' ) ? '1' : '',
				'spare_parts' => Settings::get( 'product_spare_parts' ) ? '1' : '',
				'more'        => $description ? '0' : '1',
			),
			null,
			'affilinode_product'
		);
		$details = $description
			? $shortcodes->shortcode(
				array(
					'id'   => $id,
					'show' => 'description,proscons',
				),
				null,
				'affilinode_details'
			)
			: '';
		$offers  = Settings::get( 'product_offers' )
			? self::section(
				__( 'Price comparison', 'affilinode' ),
				$shortcodes->shortcode(
					array(
						'id'     => $id,
						'limit'  => (string) self::OFFERS,
						// Bild und Titel stehen schon in der Box darüber.
						'header' => '0',
					),
					null,
					'affilinode_offers'
				)
			)
			: '';
		$specs   = Settings::get( 'product_specs' )
			? $shortcodes->shortcode(
				array(
					'id'   => $id,
					'show' => 'specs',
				),
				null,
				'affilinode_details'
			)
			: '';
		$history = Settings::get( 'product_history' )
			? $shortcodes->shortcode( array( 'id' => $id ), null, 'affilinode_price_history' )
			: '';
		$post_id = (int) get_the_ID();
		$product = self::data( $post_id );
		$faq     = '';
		$related = '';
		if ( null !== $product ) {
			self::sync_meta( $post_id, $product );
			// Product-JSON-LD auch im Ajax-Modus: Dort rendert der Server die Box nicht und meldet das Produkt deshalb
			// nicht an (StructuredData::add). Doppelte Anmeldungen ignoriert StructuredData selbst; Amazon-Angebote
			// bleiben wie überall außen vor.
			StructuredData::add( $product );
			if ( Settings::get( 'product_faq' ) ) {
				$faq = Faq::output( $product, Faq::LIMIT['default'], '', 2, Faq::schema_wanted( '' ) );
			}
			if ( RelatedPages::enabled() ) {
				$related = RelatedPages::render_for( $post_id, $id, $product, I18n::scope( $post_id ?: null ) );
			}
		}
		return $box . $details . $content . $offers . $specs . $faq . $history . $related;
	}

	/**
	 * Produktdaten zur Seite (aus dem Cache des Repositorys, je Anfrage gemerkt) – null ohne Kennung oder Produkt.
	 */
	public static function data( int $post_id ): ?array {
		if ( array_key_exists( $post_id, self::$data ) ) {
			return self::$data[ $post_id ];
		}
		$id = $post_id > 0 ? self::product_id( $post_id ) : '';
		if ( '' === $id ) {
			self::$data[ $post_id ] = null;
			return null;
		}
		$scope                  = I18n::scope( $post_id );
		$product                = Plugin::instance()->repository()->products( array( $id ), $scope['locale'], $scope['country'] )['products'][ $id ] ?? null;
		self::$data[ $post_id ] = is_array( $product ) ? $product : null;
		return self::$data[ $post_id ];
	}

	/**
	 * Produktart und zentrale ID an der Seite nachführen (nur bei Änderung ein Schreibvorgang) – Grundlage für die
	 * Produktliste der Kategorie-Hubs und die Verweise zwischen Produktseiten.
	 *
	 * @param array $product Produkt der API.
	 */
	public static function sync_meta( int $post_id, array $product ): void {
		if ( $post_id < 1 ) {
			return;
		}
		$values = array(
			self::TYPE_META => (string) ( $product['productType']['key'] ?? '' ),
			self::REF_META  => self::clean_id( (string) ( $product['id'] ?? '' ) ),
		);
		foreach ( $values as $key => $value ) {
			if ( '' !== $value && (string) get_post_meta( $post_id, $key, true ) !== $value ) {
				update_post_meta( $post_id, $key, $value );
			}
		}
	}

	/**
	 * Abschnitt mit Überschrift – nur, wenn darunter etwas steht.
	 *
	 * @param string $html Ausgabe des Shortcodes.
	 */
	private static function section( string $title, string $html ): string {
		if ( '' === trim( $html ) ) {
			return '';
		}
		return '<h2 class="acp-page-heading">' . esc_html( $title ) . '</h2>' . $html;
	}

	public static function meta_box(): void {
		add_meta_box(
			'acp-product',
			__( 'affilinode product', 'affilinode' ),
			array( self::class, 'render_meta_box' ),
			self::TYPE,
			'side',
			'high'
		);
	}

	/**
	 * @param \WP_Post $post Beitrag.
	 */
	public static function render_meta_box( $post ): void {
		$value = self::product_id( (int) $post->ID );
		wp_nonce_field( self::NONCE, self::NONCE );
		?>
		<div class="acp-productmeta" data-nonce="<?php echo esc_attr( wp_create_nonce( 'wp_rest' ) ); ?>">
			<p>
				<label for="acp-product-id"><?php esc_html_e( 'Product identifier', 'affilinode' ); ?></label>
				<input type="text" id="acp-product-id" name="acp_product" class="widefat code"
					value="<?php echo esc_attr( $value ); ?>" spellcheck="false" autocomplete="off">
			</p>
			<p class="description">
				<?php esc_html_e( 'Central ID, ASIN (asin:…) or EAN (gtin:…). Search below and apply.', 'affilinode' ); ?>
			</p>
			<p>
				<input type="search" id="acp-product-search" class="widefat"
					placeholder="<?php esc_attr_e( 'Search product', 'affilinode' ); ?>">
			</p>
			<ul id="acp-product-hits" class="acp-productmeta__hits"></ul>
		</div>
		<?php
	}

	/**
	 * @param int      $post_id Beitrag.
	 * @param \WP_Post $post    Beitrag.
	 */
	public static function save( $post_id, $post ): void {
		unset( $post );
		// Erst das Recht, dann das Nonce, erst danach wird irgendein weiterer Wert gelesen.
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		$nonce = isset( $_POST[ self::NONCE ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::NONCE ] ) ) : '';
		if ( '' === $nonce || false === wp_verify_nonce( $nonce, self::NONCE ) ) {
			return;
		}
		$value = isset( $_POST['acp_product'] )
			? self::clean_id( sanitize_text_field( wp_unslash( $_POST['acp_product'] ) ) )
			: '';
		if ( '' === $value ) {
			delete_post_meta( $post_id, self::META );
			return;
		}
		update_post_meta( $post_id, self::META, $value );
	}

	/**
	 * @param array $columns Spalten.
	 * @return array
	 */
	public static function columns( $columns ): array {
		$columns = (array) $columns;
		$out     = array();
		foreach ( $columns as $key => $label ) {
			$out[ $key ] = $label;
			if ( 'title' === $key ) {
				$out['acp_product'] = __( 'Product', 'affilinode' );
			}
		}
		return $out;
	}

	/**
	 * @param string $column  Spalte.
	 * @param int    $post_id Beitrag.
	 */
	public static function column( $column, $post_id ): void {
		if ( 'acp_product' !== $column ) {
			return;
		}
		$id = self::product_id( (int) $post_id );
		echo '' === $id
			? '<span class="acp-muted">' . esc_html__( 'not linked', 'affilinode' ) . '</span>'
			: '<code>' . esc_html( $id ) . '</code>';
	}

	/**
	 * @param string $hook_suffix Admin-Seite.
	 */
	public static function assets( $hook_suffix ): void {
		if ( ! in_array( $hook_suffix, array( 'post.php', 'post-new.php' ), true ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || self::TYPE !== $screen->post_type ) {
			return;
		}
		wp_enqueue_script(
			'affilinode-product-meta',
			plugins_url( 'assets/js/product-meta.js', FILE ),
			array( 'wp-i18n' ),
			VERSION,
			true
		);
		wp_set_script_translations( 'affilinode-product-meta', 'affilinode', dirname( FILE ) . '/languages' );
		wp_add_inline_script(
			'affilinode-product-meta',
			'window.affilinodeProductMeta=' . wp_json_encode( array( 'rest' => esc_url_raw( rest_url( Rest::NS . '/' ) ) ) ) . ';',
			'before'
		);
		wp_enqueue_style( Generator::HANDLE, plugins_url( 'assets/css/generator.css', FILE ), array(), VERSION );
	}

	/**
	 * Produktseite aus der Produktliste des Plugins anlegen: Beitrag als Entwurf mit Titel und Kennung,
	 * danach direkt im Editor öffnen.
	 */
	public static function create_page(): void {
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'affilinode' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'affilinode_create_product_page' );
		$id    = isset( $_POST['product'] ) ? self::clean_id( sanitize_text_field( wp_unslash( $_POST['product'] ) ) ) : '';
		$title = isset( $_POST['title'] ) ? sanitize_text_field( wp_unslash( $_POST['title'] ) ) : '';
		if ( '' === $id ) {
			wp_safe_redirect( admin_url( 'admin.php?page=' . ProductsPage::SLUG . '&acp_error=product' ) );
			exit;
		}
		$existing = self::find( $id );
		if ( $existing > 0 ) {
			wp_safe_redirect( get_edit_post_link( $existing, 'url' ) ?: admin_url() );
			exit;
		}
		$post_id = wp_insert_post(
			array(
				'post_type'   => self::TYPE,
				'post_status' => 'draft',
				'post_title'  => '' !== $title ? $title : $id,
			),
			true
		);
		if ( is_wp_error( $post_id ) ) {
			wp_safe_redirect( admin_url( 'admin.php?page=' . ProductsPage::SLUG . '&acp_error=create' ) );
			exit;
		}
		update_post_meta( $post_id, self::META, $id );
		wp_safe_redirect( get_edit_post_link( $post_id, 'url' ) ?: admin_url() );
		exit;
	}

	/**
	 * Vorhandene Produktseite zu einer Kennung (0 = keine). Der automatische Abgleich nimmt dafür einen eigenen,
	 * gebündelten Index samt Papierkorb (ProductPagesSync::pages()).
	 */
	public static function find( string $product ): int {
		$posts = get_posts(
			array(
				'post_type'        => self::TYPE,
				'post_status'      => array( 'publish', 'draft', 'pending', 'future', 'private' ),
				'numberposts'      => 1,
				'fields'           => 'ids',
				'meta_key'         => self::META,
				'meta_value'       => $product,
				'suppress_filters' => false,
			)
		);
		return $posts ? (int) $posts[0] : 0;
	}
}
