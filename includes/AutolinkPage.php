<?php
/**
 * Einstellungsseite „Automatische Verlinkung“ (affilinode → Automatische Verlinkung, Autolink.php): Schalter,
 * Quellen, Ziele, Grenzen, Ausschlüsse, eigene Schlagwörter, Stand der Begriffe, Vorschau mit Beispieltext und die
 * Klicks auf automatische Links aus der Klickstatistik.
 *
 * Speichern und „Begriffe jetzt abrufen“ laufen über admin-post.php (wie die Tarifrechner), die Vorschau über
 * admin-ajax.php (assets/js/admin-autolink.js) – mit den gespeicherten Regeln.
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class AutolinkPage {

	public const SLUG   = 'affilinode-autolink';
	public const HANDLE = 'affilinode-autolink-admin';

	/** Leere Zeilen für neue Schlagwörter. */
	private const EMPTY_ROWS = 3;

	private static string $hook = '';

	public static function register_hooks(): void {
		if ( ! is_admin() || is_network_admin() ) {
			return;
		}
		add_action( 'admin_menu', array( self::class, 'menu' ), 10 );
		add_action( 'admin_enqueue_scripts', array( self::class, 'assets' ) );
		add_action( 'admin_post_affilinode_autolink_save', array( self::class, 'handle_save' ) );
		add_action( 'admin_post_affilinode_autolink_refresh', array( self::class, 'handle_refresh' ) );
		add_action( 'wp_ajax_affilinode_autolink_preview', array( self::class, 'ajax_preview' ) );
	}

	public static function menu(): void {
		self::$hook = Menu::submenu(
			self::SLUG,
			__( 'Automatic links', 'affilinode' ),
			__( 'Automatic links', 'affilinode' ),
			'manage_options',
			array( self::class, 'page' ),
			Menu::ORDER['autolink']
		);
	}

	/**
	 * @param string $hook_suffix Admin-Seite.
	 */
	public static function assets( $hook_suffix ): void {
		if ( '' === self::$hook || $hook_suffix !== self::$hook ) {
			return;
		}
		wp_enqueue_style( self::HANDLE, plugins_url( 'assets/css/admin.css', FILE ), array(), VERSION );
		wp_enqueue_script( self::HANDLE, plugins_url( 'assets/js/admin-autolink.js', FILE ), array(), VERSION, true );
		wp_localize_script(
			self::HANDLE,
			'affilinodeAutolinkAdmin',
			array(
				'ajax'  => admin_url( 'admin-ajax.php' ),
				'nonce' => wp_create_nonce( 'affilinode_autolink_preview' ),
				'texts' => array(
					'busy'  => __( 'Checking …', 'affilinode' ),
					'none'  => __( 'No term recognised – check sources, minimum length and the term list.', 'affilinode' ),
					'error' => __( 'The preview could not be created.', 'affilinode' ),
					/* translators: %d: number of links */
					'count' => __( 'Links: %d', 'affilinode' ),
				),
			)
		);
	}

	public static function handle_save(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'affilinode' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'affilinode_autolink_save' );
		// Jedes bekannte Feld einzeln lesen und gleich bereinigen; Autolink::sanitize() prüft danach den Inhalt.
		$raw = array();
		foreach ( array( 'enabled', 'products', 'categories', 'custom', 'product_target', 'shop_fallback', 'category_target', 'max_links', 'min_length', 'case_sensitive', 'exclude_posts' ) as $key ) {
			if ( isset( $_POST['autolink'][ $key ] ) && ! is_array( $_POST['autolink'][ $key ] ) ) {
				$raw[ $key ] = sanitize_text_field( wp_unslash( $_POST['autolink'][ $key ] ) );
			}
		}
		// Listen (Shops, Beitragstypen, ausgeschlossene Kategorien)
		foreach ( array( 'shops', 'post_types', 'exclude_terms' ) as $key ) {
			if ( isset( $_POST['autolink'][ $key ] ) && is_array( $_POST['autolink'][ $key ] ) ) {
				$raw[ $key ] = array_map( 'sanitize_text_field', wp_unslash( $_POST['autolink'][ $key ] ) );
			}
		}
		// Eigene Schlagwörter: Zeilen über ihre Indizes holen, dann je Feld lesen
		$raw['keywords'] = array();
		$indexes         = isset( $_POST['autolink']['keywords'] ) && is_array( $_POST['autolink']['keywords'] ) ? array_map( 'sanitize_key', array_keys( array_map( 'sanitize_text_field', wp_unslash( $_POST['autolink']['keywords'] ) ) ) ) : array();
		foreach ( $indexes as $i ) {
			$type = isset( $_POST['autolink']['keywords'][ $i ]['type'] ) ? sanitize_text_field( wp_unslash( $_POST['autolink']['keywords'][ $i ]['type'] ) ) : '';
			$raw['keywords'][ $i ] = array(
				'term'   => isset( $_POST['autolink']['keywords'][ $i ]['term'] ) ? sanitize_text_field( wp_unslash( $_POST['autolink']['keywords'][ $i ]['term'] ) ) : '',
				'type'   => $type,
				'remove' => isset( $_POST['autolink']['keywords'][ $i ]['remove'] ) ? sanitize_text_field( wp_unslash( $_POST['autolink']['keywords'][ $i ]['remove'] ) ) : '',
				// Adressen nicht durch sanitize_text_field schicken (Prozentkodierung bleibt) – Autolink::url() prüft sie.
				'target' => ! isset( $_POST['autolink']['keywords'][ $i ]['target'] ) ? '' : ( 'url' === $type && is_string( $_POST['autolink']['keywords'][ $i ]['target'] )
					? esc_url_raw( trim( wp_unslash( $_POST['autolink']['keywords'][ $i ]['target'] ) ), array( 'http', 'https' ) ) // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized by esc_url_raw(); trim() first, because esc_url_raw() would turn trailing spaces into %20.
					: sanitize_text_field( wp_unslash( $_POST['autolink']['keywords'][ $i ]['target'] ) ) ),
			);
		}
		Autolink::save( $raw );
		$args = array(
			'page'  => self::SLUG,
			'saved' => '1',
		);
		// Beim ersten Einschalten gleich die Begriffe holen, damit die Vorschau etwas zeigt
		if ( Autolink::enabled() && 0 === Autolink::terms()['fetched'] ) {
			$args['refreshed'] = Autolink::refresh()['ok'] ? '1' : '0';
		}
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ) );
		exit;
	}

	public static function handle_refresh(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'affilinode' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'affilinode_autolink_refresh' );
		$result = Autolink::refresh();
		wp_safe_redirect(
			add_query_arg(
				array(
					'page'      => self::SLUG,
					'refreshed' => $result['ok'] ? '1' : '0',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/** Vorschau: Beispieltext (HTML erlaubt wie im Beitrag) → markierte Treffer mit Ziel. */
	public static function ajax_preview(): void {
		if ( ! current_user_can( 'manage_options' ) || ! check_ajax_referer( 'affilinode_autolink_preview', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'affilinode' ) ), 403 );
		}
		$text = isset( $_POST['text'] ) ? wp_kses_post( wp_unslash( $_POST['text'] ) ) : '';
		$text = function_exists( 'mb_substr' ) ? mb_substr( $text, 0, 20000 ) : substr( $text, 0, 20000 );
		$out  = Autolink::preview( wpautop( $text ) );
		wp_send_json_success(
			array(
				'html'  => wp_kses_post( $out['html'] ),
				'links' => count( $out['links'] ),
			)
		);
	}

	public static function page(): void {
		$settings = Autolink::settings();
		$terms    = Autolink::terms();
		$shops    = self::shop_choices( $terms );
		$keywords = array_values( (array) $settings['keywords'] );
		for ( $i = 0; $i < self::EMPTY_ROWS; $i++ ) {
			$keywords[] = array();
		}
		$field = static fn( string $key ): string => 'autolink[' . $key . ']';
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- nur Anzeige nach dem Speichern bzw. Abrufen.
		$saved     = isset( $_GET['saved'] );
		$refreshed = isset( $_GET['refreshed'] ) ? sanitize_key( wp_unslash( $_GET['refreshed'] ) ) : '';
		// phpcs:enable
		?>
		<div class="wrap acp-admin acp-autolink-page">
			<?php Menu::header( self::SLUG, __( 'Automatic links', 'affilinode' ) ); ?>
			<?php if ( $saved ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Settings saved.', 'affilinode' ); ?></p></div>
			<?php endif; ?>
			<?php if ( '1' === $refreshed ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Terms fetched from affilinode.', 'affilinode' ); ?></p></div>
			<?php elseif ( '0' === $refreshed ) : ?>
				<div class="notice is-dismissible notice-error"><p><?php echo esc_html( '' !== $terms['error'] ? $terms['error'] : __( 'The terms could not be fetched.', 'affilinode' ) ); ?></p></div>
			<?php endif; ?>

			<p class="description">
				<?php esc_html_e( 'Links product names and category names in your posts automatically – for example “Galaxy A55” to the best offer or “smartphone” to the Amazon search with your tracking ID. Only whole words, never in headings, existing links, code, captions, tables of contents or affilinode boxes. Links get the same attributes as text links (rel="sponsored nofollow noopener", click statistics, affiliate notice) and never show a price.', 'affilinode' ); ?>
			</p>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="affilinode_autolink_save">
				<?php wp_nonce_field( 'affilinode_autolink_save' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Automatic links', 'affilinode' ); ?></th>
						<td>
							<label><input type="checkbox" name="<?php echo esc_attr( $field( 'enabled' ) ); ?>" value="1" <?php checked( $settings['enabled'] ); ?>> <?php esc_html_e( 'Link terms in posts automatically', 'affilinode' ); ?></label>
							<p class="description"><?php esc_html_e( 'Off by default. Only affects the main content of single posts and pages, not feeds, excerpts or the editor.', 'affilinode' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Sources', 'affilinode' ); ?></th>
						<td>
							<fieldset>
								<label><input type="checkbox" name="<?php echo esc_attr( $field( 'products' ) ); ?>" value="1" <?php checked( $settings['products'] ); ?>> <?php esc_html_e( 'Products in your catalogue (title, short title, brand and model)', 'affilinode' ); ?></label><br>
								<label><input type="checkbox" name="<?php echo esc_attr( $field( 'categories' ) ); ?>" value="1" <?php checked( $settings['categories'] ); ?>> <?php esc_html_e( 'Categories with your products (name, plural and synonyms)', 'affilinode' ); ?></label><br>
								<label><input type="checkbox" name="<?php echo esc_attr( $field( 'custom' ) ); ?>" value="1" <?php checked( $settings['custom'] ); ?>> <?php esc_html_e( 'Your own keywords (list below)', 'affilinode' ); ?></label>
							</fieldset>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Product links go to', 'affilinode' ); ?></th>
						<td>
							<fieldset>
								<label><input type="radio" name="<?php echo esc_attr( $field( 'product_target' ) ); ?>" value="best" <?php checked( 'best', $settings['product_target'] ); ?>> <?php esc_html_e( 'the best offer', 'affilinode' ); ?></label><br>
								<label><input type="radio" name="<?php echo esc_attr( $field( 'product_target' ) ); ?>" value="shops" <?php checked( 'shops', $settings['product_target'] ); ?>> <?php esc_html_e( 'the first offer of these shops, in this order:', 'affilinode' ); ?></label>
							</fieldset>
							<p class="acp-autolink-shops">
								<?php for ( $i = 0; $i < Autolink::MAX_SHOPS; $i++ ) : ?>
									<?php $acp_current = (string) ( $settings['shops'][ $i ] ?? '' ); ?>
									<label>
										<span class="screen-reader-text">
											<?php
											/* translators: %d: position 1, 2 or 3 */
											echo esc_html( sprintf( __( 'Shop %d', 'affilinode' ), $i + 1 ) );
											?>
										</span>
										<select name="<?php echo esc_attr( $field( 'shops' ) ); ?>[]">
											<option value=""><?php echo esc_html( 0 === $i ? __( '— choose a shop —', 'affilinode' ) : __( '— then —', 'affilinode' ) ); ?></option>
											<?php foreach ( $shops as $acp_value => $acp_label ) : ?>
												<option value="<?php echo esc_attr( $acp_value ); ?>" <?php selected( $acp_value, $acp_current ); ?>><?php echo esc_html( $acp_label ); ?></option>
											<?php endforeach; ?>
										</select>
									</label>
								<?php endfor; ?>
							</p>
							<label><input type="checkbox" name="<?php echo esc_attr( $field( 'shop_fallback' ) ); ?>" value="1" <?php checked( $settings['shop_fallback'] ); ?>> <?php esc_html_e( 'otherwise the best offer', 'affilinode' ); ?></label>
							<p class="description"><?php esc_html_e( 'Without an offer from these shops (and without “otherwise the best offer”) the product name stays unlinked. Prices are never shown in automatic links.', 'affilinode' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="acp-autolink-category"><?php esc_html_e( 'Category links go to', 'affilinode' ); ?></label></th>
						<td>
							<select id="acp-autolink-category" name="<?php echo esc_attr( $field( 'category_target' ) ); ?>">
								<option value="amazon" <?php selected( 'amazon', $settings['category_target'] ); ?>><?php esc_html_e( 'Amazon search with your tracking ID', 'affilinode' ); ?></option>
								<option value="page" <?php selected( 'page', $settings['category_target'] ); ?>><?php esc_html_e( 'Your own page with this name (category, tag or page)', 'affilinode' ); ?></option>
								<option value="none" <?php selected( 'none', $settings['category_target'] ); ?>><?php esc_html_e( 'No link', 'affilinode' ); ?></option>
							</select>
							<p class="description"><?php esc_html_e( 'Amazon search needs an Amazon shop and the Amazon tracking ID of this website in the affilinode dashboard; a tracking ID in the post field takes precedence. “Your own page” links to a category or tag archive or a published page whose name is the category name (e.g. “Smartphones”).', 'affilinode' ); ?></p>
							<?php if ( 'amazon' === $settings['category_target'] && $terms['fetched'] > 0 && ! $terms['amazonSearch'] ) : ?>
								<p class="notice is-dismissible notice-warning inline"><?php esc_html_e( 'No Amazon search available: there is no Amazon shop with a tracking ID for this website. Category names are not linked.', 'affilinode' ); ?></p>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Limits', 'affilinode' ); ?></th>
						<td>
							<p>
								<label><?php esc_html_e( 'At most', 'affilinode' ); ?> <input type="number" class="small-text" min="1" max="50" name="<?php echo esc_attr( $field( 'max_links' ) ); ?>" value="<?php echo esc_attr( (string) $settings['max_links'] ); ?>"> <?php esc_html_e( 'automatic links per post', 'affilinode' ); ?></label>
							</p>
							<p>
								<label><?php esc_html_e( 'Terms with at least', 'affilinode' ); ?> <input type="number" class="small-text" min="2" max="50" name="<?php echo esc_attr( $field( 'min_length' ) ); ?>" value="<?php echo esc_attr( (string) $settings['min_length'] ); ?>"> <?php esc_html_e( 'characters', 'affilinode' ); ?></label>
							</p>
							<p><label><input type="checkbox" name="<?php echo esc_attr( $field( 'case_sensitive' ) ); ?>" value="1" <?php checked( $settings['case_sensitive'] ); ?>> <?php esc_html_e( 'Match upper and lower case exactly', 'affilinode' ); ?></label></p>
							<p class="description"><?php esc_html_e( 'Each product, category or keyword is linked only at its first occurrence. Only whole words count: “Smartphone” is not linked inside compounds such as “Smartphonehülle” or “Smartphone-Hülle”.', 'affilinode' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Where', 'affilinode' ); ?></th>
						<td>
							<fieldset>
								<?php foreach ( self::post_types() as $acp_type => $acp_label ) : ?>
									<label><input type="checkbox" name="<?php echo esc_attr( $field( 'post_types' ) ); ?>[]" value="<?php echo esc_attr( $acp_type ); ?>" <?php checked( in_array( $acp_type, (array) $settings['post_types'], true ) ); ?>> <?php echo esc_html( $acp_label ); ?></label><br>
								<?php endforeach; ?>
							</fieldset>
							<p>
								<label for="acp-autolink-exclude"><?php esc_html_e( 'Never in these posts (IDs, comma-separated):', 'affilinode' ); ?></label><br>
								<input type="text" id="acp-autolink-exclude" class="regular-text" name="<?php echo esc_attr( $field( 'exclude_posts' ) ); ?>" value="<?php echo esc_attr( implode( ', ', (array) $settings['exclude_posts'] ) ); ?>" placeholder="12, 345">
							</p>
							<?php $acp_categories = get_categories( array( 'hide_empty' => false ) ); ?>
							<?php if ( $acp_categories ) : ?>
								<p>
									<label for="acp-autolink-terms"><?php esc_html_e( 'Never in posts of these categories:', 'affilinode' ); ?></label><br>
									<select id="acp-autolink-terms" name="<?php echo esc_attr( $field( 'exclude_terms' ) ); ?>[]" multiple size="<?php echo esc_attr( (string) min( 8, max( 3, count( $acp_categories ) ) ) ); ?>" class="acp-w-20">
										<?php foreach ( $acp_categories as $acp_cat ) : ?>
											<option value="<?php echo esc_attr( (string) $acp_cat->term_id ); ?>" <?php selected( in_array( (int) $acp_cat->term_id, (array) $settings['exclude_terms'], true ) ); ?>><?php echo esc_html( $acp_cat->name ); ?></option>
										<?php endforeach; ?>
									</select>
								</p>
							<?php endif; ?>
							<p class="description"><?php esc_html_e( 'A single post can be excluded in the editor sidebar (“affilinode: automatic links”). Text inside an element with the class “no-autolink” is never linked.', 'affilinode' ); ?></p>
						</td>
					</tr>
				</table>

				<h2><?php esc_html_e( 'Your own keywords', 'affilinode' ); ?></h2>
				<p class="description"><?php esc_html_e( 'A term and its target: a product (affilinode ID, asin:… or gtin:…), a category key (e.g. smartphone) or an address. Your own keywords take precedence over product and category names. Rows without a term or with an invalid target are removed when saving.', 'affilinode' ); ?></p>
				<table class="widefat striped acp-autolink-keywords">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Term', 'affilinode' ); ?></th>
							<th><?php esc_html_e( 'Target', 'affilinode' ); ?></th>
							<th><?php esc_html_e( 'Product ID, category key or address', 'affilinode' ); ?></th>
							<th><?php esc_html_e( 'Remove', 'affilinode' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $keywords as $i => $acp_row ) : ?>
							<?php $acp_name = $field( 'keywords' ) . '[' . (int) $i . ']'; ?>
							<tr>
								<td><input type="text" class="regular-text acp-w-12" maxlength="100" name="<?php echo esc_attr( $acp_name ); ?>[term]" value="<?php echo esc_attr( (string) ( $acp_row['term'] ?? '' ) ); ?>" placeholder="<?php esc_attr_e( 'e.g. Galaxy A55', 'affilinode' ); ?>"></td>
								<td>
									<select name="<?php echo esc_attr( $acp_name ); ?>[type]">
										<option value="product" <?php selected( 'product', $acp_row['type'] ?? 'product' ); ?>><?php esc_html_e( 'Product', 'affilinode' ); ?></option>
										<option value="category" <?php selected( 'category', $acp_row['type'] ?? '' ); ?>><?php esc_html_e( 'Product category', 'affilinode' ); ?></option>
										<option value="url" <?php selected( 'url', $acp_row['type'] ?? '' ); ?>><?php esc_html_e( 'Address (URL)', 'affilinode' ); ?></option>
									</select>
								</td>
								<td><input type="text" class="large-text code" name="<?php echo esc_attr( $acp_name ); ?>[target]" value="<?php echo esc_attr( (string) ( $acp_row['target'] ?? '' ) ); ?>" list="acp-autolink-targets" spellcheck="false"></td>
								<td><?php if ( ! empty( $acp_row ) ) : ?><label><input type="checkbox" name="<?php echo esc_attr( $acp_name ); ?>[remove]" value="1"> <span class="screen-reader-text"><?php esc_html_e( 'Remove', 'affilinode' ); ?></span></label><?php endif; ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
				<datalist id="acp-autolink-targets">
					<?php foreach ( array_slice( $terms['categories'], 0, 300 ) as $acp_cat ) : ?>
						<option value="<?php echo esc_attr( (string) ( $acp_cat['key'] ?? '' ) ); ?>"><?php echo esc_html( (string) ( $acp_cat['label'] ?? '' ) ); ?></option>
					<?php endforeach; ?>
					<?php foreach ( array_slice( $terms['products'], 0, 500 ) as $acp_product ) : ?>
						<option value="<?php echo esc_attr( (string) ( $acp_product['id'] ?? '' ) ); ?>"><?php echo esc_html( (string) ( $acp_product['title'] ?? '' ) ); ?></option>
					<?php endforeach; ?>
				</datalist>
				<?php submit_button( __( 'Save settings', 'affilinode' ) ); ?>
			</form>

			<h2><?php esc_html_e( 'Terms from affilinode', 'affilinode' ); ?></h2>
			<p>
				<?php
				echo esc_html(
					sprintf(
						/* translators: 1: number of products, 2: number of categories, 3: number of shops */
						__( '%1$s products, %2$s categories, %3$s shops.', 'affilinode' ),
						number_format_i18n( count( $terms['products'] ) ),
						number_format_i18n( count( $terms['categories'] ) ),
						number_format_i18n( count( $terms['shops'] ) )
					)
				);
				?>
				<?php if ( $terms['fetched'] > 0 ) : ?>
					<?php
					/* translators: %s: date and time */
					echo esc_html( sprintf( __( 'Last fetched: %s.', 'affilinode' ), wp_date( (string) get_option( 'date_format' ) . ' ' . (string) get_option( 'time_format' ), $terms['fetched'] ) ) );
					?>
				<?php else : ?>
					<?php esc_html_e( 'Not fetched yet.', 'affilinode' ); ?>
				<?php endif; ?>
			</p>
			<?php if ( $terms['truncated'] ) : ?>
				<p class="description"><?php esc_html_e( 'Your catalogue has more active products than are used for automatic links; the most recently requested ones are used.', 'affilinode' ); ?></p>
			<?php endif; ?>
			<?php if ( '' !== $terms['error'] && '0' !== $refreshed ) : ?>
				<p class="notice is-dismissible notice-warning inline"><?php echo esc_html( $terms['error'] ); ?></p>
			<?php endif; ?>
			<p class="description"><?php esc_html_e( 'Fetched once a day while automatic links are on. Only the list of terms is fetched – posts are not sent anywhere.', 'affilinode' ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="affilinode_autolink_refresh">
				<?php wp_nonce_field( 'affilinode_autolink_refresh' ); ?>
				<?php submit_button( __( 'Fetch terms now', 'affilinode' ), 'secondary', 'submit', false ); ?>
			</form>

			<h2><?php esc_html_e( 'Preview', 'affilinode' ); ?></h2>
			<p class="description"><?php esc_html_e( 'Paste a sample text: recognised terms are highlighted with their target (hover over them). Uses the saved settings – save first after changes. Grey: recognised but not linked (e.g. no offer from the chosen shops).', 'affilinode' ); ?></p>
			<p>
				<label for="acp-autolink-sample" class="screen-reader-text"><?php esc_html_e( 'Sample text', 'affilinode' ); ?></label>
				<textarea id="acp-autolink-sample" class="large-text" rows="6"><?php echo esc_textarea( __( 'The Galaxy A55 is a good smartphone. In our smartphone comparison it beats many other smartphones.', 'affilinode' ) ); ?></textarea>
			</p>
			<p><button type="button" class="button" id="acp-autolink-preview-run"><?php esc_html_e( 'Show preview', 'affilinode' ); ?></button> <span id="acp-autolink-preview-status" aria-live="polite"></span></p>
			<div id="acp-autolink-preview" class="acp-autolink-preview-box" hidden></div>
			<noscript><p><?php esc_html_e( 'The preview requires JavaScript.', 'affilinode' ); ?></p></noscript>

			<?php self::stats(); ?>
		</div>
		<?php
	}

	/** Klicks auf automatische Links (Klickstatistik je Box-Art, letzte 30 Tage). */
	private static function stats(): void {
		$views  = 0;
		$clicks = 0;
		foreach ( BoxStats::totals( 30 ) as $row ) {
			if ( Autolink::KIND === $row['kind'] ) {
				$views  += $row['views'];
				$clicks += $row['clicks'];
			}
		}
		?>
		<h2><?php esc_html_e( 'Clicks on automatic links', 'affilinode' ); ?></h2>
		<p>
			<?php
			echo esc_html(
				sprintf(
					/* translators: 1: visible links, 2: clicks */
					__( 'Last 30 days: %1$s visible links, %2$s clicks.', 'affilinode' ),
					number_format_i18n( $views ),
					number_format_i18n( $clicks )
				)
			);
			?>
			<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . StatsPage::SLUG ) ); ?>"><?php esc_html_e( 'All statistics', 'affilinode' ); ?></a>
		</p>
		<?php if ( ! BoxStats::enabled() ) : ?>
			<p class="description"><?php esc_html_e( 'The click statistics are switched off (Settings → Layout).', 'affilinode' ); ?></p>
		<?php endif; ?>
		<?php
	}

	/**
	 * Auswahl der Shops: je Art („Amazon (alle)“) und – bei mehreren Shops einer Art – jeder Shop einzeln.
	 *
	 * @param array $terms Autolink::terms().
	 * @return array<string, string> Wert => Bezeichnung.
	 */
	public static function shop_choices( array $terms ): array {
		$names  = array(
			'amazon' => 'Amazon',
			'ebay'   => 'eBay',
			'awin'   => 'Awin',
		);
		$byType = array();
		foreach ( $terms['shops'] as $shop ) {
			$type = (string) ( $shop['type'] ?? '' );
			if ( '' !== $type ) {
				$byType[ $type ][] = $shop;
			}
		}
		if ( ! $byType ) {
			$byType = array_fill_keys( array_keys( $names ), array() );
		}
		$out = array();
		foreach ( $byType as $type => $list ) {
			$label = $names[ $type ] ?? ucfirst( $type );
			/* translators: %s: shop type, e.g. Amazon */
			$out[ 'type:' . $type ] = count( $list ) > 1 ? sprintf( __( '%s (any shop)', 'affilinode' ), $label ) : ( $list ? (string) $list[0]['name'] : $label );
			if ( count( $list ) > 1 ) {
				foreach ( $list as $shop ) {
					$out[ 'id:' . (string) $shop['id'] ] = '— ' . (string) $shop['name'];
				}
			}
		}
		return $out;
	}

	/**
	 * Öffentliche Beitragstypen ohne Anhänge.
	 *
	 * @return array<string, string>
	 */
	private static function post_types(): array {
		$out = array();
		foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $type ) {
			if ( 'attachment' !== $type->name ) {
				$out[ $type->name ] = (string) $type->labels->name;
			}
		}
		return $out;
	}
}
