<?php
/**
 * Seite „Vorlagen“ (#79): eigene Box-Vorlagen anlegen, bearbeiten, duplizieren, löschen, exportieren und importieren.
 *
 * Bearbeiten mit dem Code-Editor von WordPress (wp_enqueue_code_editor, CodeMirror) für die Vorlage, daneben die
 * Liste der Platzhalter zum Einfügen und darunter die Live-Vorschau mit Demo-Daten im iframe (Preview, wie die Vorschau
 * der Darstellung, #71): template-editor.js holt sie über POST affilinode/v1/template-preview, gespeichert wird nur mit
 * „Vorlage speichern“. Rechte wie die Einstellungen (manage_options). Es gibt kein CSS je Vorlage und kein HTML ohne
 * Filter: Die Ausgabe läuft immer durch wp_kses (CustomTemplates::allowed_html()).
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class TemplatesPage {

	public const SLUG   = 'affilinode-templates';
	public const HANDLE = 'affilinode-template-editor';

	/** Wer Vorlagen verwalten darf. */
	public const CAPABILITY = 'manage_options';

	/** Produkte der Vorschau je Art (Demo-Daten). */
	private const PREVIEW_IDS = array(
		'box'  => 'nw-x5',
		'card' => Admin::PREVIEW_IDS,
		'row'  => 'nw-x5,lm-pixel-s',
	);

	private static string $hook = '';

	public static function register_hooks(): void {
		if ( ! is_admin() || is_network_admin() ) {
			return;
		}
		add_action( 'admin_menu', array( self::class, 'menu' ), 10 );
		add_action( 'admin_enqueue_scripts', array( self::class, 'assets' ) );
		foreach ( array( 'save', 'create', 'duplicate', 'delete', 'export', 'import' ) as $action ) {
			add_action( 'admin_post_affilinode_template_' . $action, array( self::class, $action ) );
		}
	}

	public static function menu(): void {
		self::$hook = Menu::submenu(
			self::SLUG,
			__( 'Templates', 'affilinode' ),
			__( 'Templates', 'affilinode' ),
			self::CAPABILITY,
			array( self::class, 'page' ),
			Menu::ORDER['templates']
		);
	}

	/**
	 * @param string $hook_suffix Admin-Seite.
	 */
	public static function assets( $hook_suffix ): void {
		if ( '' === self::$hook || $hook_suffix !== self::$hook ) {
			return;
		}
		wp_enqueue_style( ProductsPage::HANDLE, plugins_url( 'assets/css/admin.css', FILE ), array(), VERSION );
		$editing = '' !== self::requested_slug();
		$config  = array(
			'url'     => rest_url( Rest::NS . '/template-preview' ),
			'nonce'   => wp_create_nonce( 'wp_rest' ),
			'confirm' => __( 'Delete this template? Boxes that use it show the built-in layout again.', 'affilinode' ),
			/* translators: %d: line number */
			'line'    => __( 'Line %d', 'affilinode' ),
			'valid'   => __( 'No errors.', 'affilinode' ),
		);
		if ( $editing ) {
			// false, wenn der Nutzer die Syntaxhervorhebung abgeschaltet hat – dann bleibt das Textfeld
			$config['html'] = wp_enqueue_code_editor( array( 'type' => 'text/html' ) );
		}
		wp_enqueue_script(
			self::HANDLE,
			plugins_url( 'assets/js/template-editor.js', FILE ),
			array(),
			VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
		wp_add_inline_script( self::HANDLE, 'window.affilinodeTemplateEditor=' . wp_json_encode( $config ) . ';', 'before' );
	}

	/** Slug aus ?edit=… ('' = Liste). */
	private static function requested_slug(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Nur Anzeige.
		return isset( $_GET['edit'] ) ? CustomTemplates::slug( sanitize_text_field( wp_unslash( $_GET['edit'] ) ) ) : '';
	}

	public static function page(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}
		$slug = self::requested_slug();
		$tpl  = '' !== $slug ? CustomTemplates::get( $slug ) : null;
		?>
		<div class="wrap acp-admin">
			<?php Menu::header( self::SLUG, __( 'Templates', 'affilinode' ) ); ?>
			<?php self::notice(); ?>
			<?php LegacyCss::print_notice(); ?>
			<?php
			if ( null !== $tpl ) {
				self::edit_view( $slug, $tpl );
			} else {
				self::list_view();
			}
			?>
		</div>
		<?php
	}

	/** Meldung nach einer Aktion (?acp_msg=…). */
	private static function notice(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Nur Anzeige einer Meldung.
		$msg   = isset( $_GET['acp_msg'] ) ? sanitize_key( wp_unslash( $_GET['acp_msg'] ) ) : '';
		$count = isset( $_GET['acp_count'] ) ? absint( $_GET['acp_count'] ) : 0;
		// phpcs:enable
		$texts = array(
			'saved'     => array( true, __( 'Template saved.', 'affilinode' ) ),
			'created'   => array( true, __( 'Template created.', 'affilinode' ) ),
			'deleted'   => array( true, __( 'Template deleted.', 'affilinode' ) ),
			/* translators: %s: number of templates */
			'imported'  => array( true, sprintf( _n( '%s template imported.', '%s templates imported.', $count, 'affilinode' ), number_format_i18n( $count ) ) ),
			'unchanged' => array( true, __( 'The file would change nothing – all templates are already the same.', 'affilinode' ) ),
			'full'      => array( false, __( 'The maximum number of templates has been reached.', 'affilinode' ) ),
			'nofile'    => array( false, __( 'Please choose a template file (.json).', 'affilinode' ) ),
			'invalid'   => array( false, __( 'The file contains no affilinode templates.', 'affilinode' ) ),
			'missing'   => array( false, __( 'The template does not exist.', 'affilinode' ) ),
		);
		if ( ! isset( $texts[ $msg ] ) ) {
			return;
		}
		[ $ok, $text ] = $texts[ $msg ];
		echo '<div class="notice ' . ( $ok ? 'notice-success' : 'notice-error' ) . ' is-dismissible"><p>' . esc_html( $text ) . '</p></div>';
	}

	/** Liste der Vorlagen mit „Neue Vorlage“, Export und Import. */
	private static function list_view(): void {
		$all   = CustomTemplates::all();
		$types = CustomTemplates::types();
		?>
		<p class="description acp-tpl-intro">
			<?php esc_html_e( 'Design your own product boxes, cards and list entries with HTML and placeholders such as {{title}} – without PHP and without changing your theme. Use them with template="custom:…" in the shortcode or pick them in the block. Affiliate links, tracking, the ad label and the price date stay correct automatically.', 'affilinode' ); ?>
		</p>
		<?php if ( $all ) : ?>
			<table class="widefat striped acp-tpl-list">
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'Name', 'affilinode' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Kind', 'affilinode' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Shortcode attribute', 'affilinode' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Status', 'affilinode' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Actions', 'affilinode' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $all as $slug => $tpl ) : ?>
						<?php $errors = TemplateLanguage::compile( $tpl['source'] )['errors']; ?>
						<tr>
							<td><a href="<?php echo esc_url( self::url( array( 'edit' => $slug ) ) ); ?>"><strong><?php echo esc_html( $tpl['name'] ); ?></strong></a></td>
							<td><?php echo esc_html( $types[ $tpl['type'] ] ?? $tpl['type'] ); ?></td>
							<td><code>template="<?php echo esc_html( CustomTemplates::PREFIX . $slug ); ?>"</code></td>
							<td>
								<?php
								if ( $errors ) {
									/* translators: %s: number of errors */
									echo '<span class="acp-tpl-bad">' . esc_html( sprintf( _n( '%s error – the built-in layout is shown', '%s errors – the built-in layout is shown', count( $errors ), 'affilinode' ), number_format_i18n( count( $errors ) ) ) ) . '</span>';
								} elseif ( ! CustomTemplates::amp_ok( $tpl ) ) {
									esc_html_e( 'Active (built-in layout on AMP pages)', 'affilinode' );
								} else {
									esc_html_e( 'Active', 'affilinode' );
								}
								?>
							</td>
							<td class="acp-tpl-actions">
								<a class="button button-small" href="<?php echo esc_url( self::url( array( 'edit' => $slug ) ) ); ?>"><?php esc_html_e( 'Edit', 'affilinode' ); ?></a>
								<?php self::action_button( 'duplicate', $slug, __( 'Duplicate', 'affilinode' ) ); ?>
								<?php self::action_button( 'export', $slug, __( 'Export', 'affilinode' ) ); ?>
								<?php self::action_button( 'delete', $slug, __( 'Delete', 'affilinode' ) ); ?>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		<?php else : ?>
			<p><strong><?php esc_html_e( 'No templates yet.', 'affilinode' ); ?></strong></p>
		<?php endif; ?>

		<h2><?php esc_html_e( 'New template', 'affilinode' ); ?></h2>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="acp-tpl-new">
			<input type="hidden" name="action" value="affilinode_template_create">
			<?php wp_nonce_field( 'affilinode_template_create' ); ?>
			<p>
				<label for="acp-tpl-new-name"><?php esc_html_e( 'Name', 'affilinode' ); ?></label><br>
				<input type="text" id="acp-tpl-new-name" name="name" class="regular-text" maxlength="<?php echo (int) CustomTemplates::NAME_MAX; ?>" required>
			</p>
			<p>
				<label for="acp-tpl-new-start"><?php esc_html_e( 'Start from', 'affilinode' ); ?></label><br>
				<select id="acp-tpl-new-start" name="start">
					<option value="box"><?php esc_html_e( 'Built-in product box', 'affilinode' ); ?></option>
					<option value="card"><?php esc_html_e( 'Built-in card (grid)', 'affilinode' ); ?></option>
					<option value="row"><?php esc_html_e( 'Built-in list entry (compact row)', 'affilinode' ); ?></option>
					<option value="blank"><?php esc_html_e( 'Empty template', 'affilinode' ); ?></option>
				</select>
			</p>
			<?php submit_button( __( 'Create template', 'affilinode' ), 'primary', 'submit', false ); ?>
		</form>

		<h2><?php esc_html_e( 'Export and import templates', 'affilinode' ); ?></h2>
		<p class="description"><?php esc_html_e( 'Templates are also part of the settings file (Settings → Export and import settings). Here you move only templates, e.g. to another website. Templates with the same slug are replaced.', 'affilinode' ); ?></p>
		<?php if ( $all ) : ?>
			<?php self::action_button( 'export', '', __( 'Download all templates', 'affilinode' ) ); ?>
		<?php endif; ?>
		<form method="post" enctype="multipart/form-data" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="acp-tpl-import">
			<input type="hidden" name="action" value="affilinode_template_import">
			<?php wp_nonce_field( 'affilinode_template_import' ); ?>
			<p>
				<label for="acp-tpl-import-file"><?php esc_html_e( 'Template file or settings file', 'affilinode' ); ?></label>
				<input type="file" id="acp-tpl-import-file" name="acp_file" accept=".json,application/json" required>
			</p>
			<?php submit_button( __( 'Import templates', 'affilinode' ), 'secondary', 'submit', false ); ?>
		</form>
		<?php
	}

	/**
	 * Knopf als kleines Formular (POST mit Nonce).
	 */
	private static function action_button( string $action, string $slug, string $label ): void {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="acp-tpl-inline"<?php echo 'delete' === $action ? ' data-acp-confirm' : ''; ?>>
			<input type="hidden" name="action" value="affilinode_template_<?php echo esc_attr( $action ); ?>">
			<input type="hidden" name="slug" value="<?php echo esc_attr( $slug ); ?>">
			<?php wp_nonce_field( 'affilinode_template_' . $action ); ?>
			<button type="submit" class="button button-small<?php echo 'delete' === $action ? ' button-link-delete' : ''; ?>"><?php echo esc_html( $label ); ?></button>
		</form>
		<?php
	}

	/**
	 * Bearbeiten: Name, Art, Code-Editor für die Vorlage, Platzhalter, Fehler, Live-Vorschau.
	 *
	 * @param array<string, mixed> $tpl Vorlage.
	 */
	private static function edit_view( string $slug, array $tpl ): void {
		$compiled = TemplateLanguage::compile( (string) $tpl['source'] );
		?>
		<p><a href="<?php echo esc_url( self::url() ); ?>">&larr; <?php esc_html_e( 'All templates', 'affilinode' ); ?></a></p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="acp-tpl-form" class="acp-tpl-form">
			<input type="hidden" name="action" value="affilinode_template_save">
			<input type="hidden" name="slug" value="<?php echo esc_attr( $slug ); ?>">
			<?php wp_nonce_field( 'affilinode_template_save' ); ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="acp-tpl-name"><?php esc_html_e( 'Name', 'affilinode' ); ?></label></th>
					<td><input type="text" id="acp-tpl-name" name="name" class="regular-text" maxlength="<?php echo (int) CustomTemplates::NAME_MAX; ?>" value="<?php echo esc_attr( (string) $tpl['name'] ); ?>" required></td>
				</tr>
				<tr>
					<th scope="row"><label for="acp-tpl-type"><?php esc_html_e( 'Kind', 'affilinode' ); ?></label></th>
					<td>
						<select id="acp-tpl-type" name="type">
							<?php foreach ( CustomTemplates::types() as $value => $label ) : ?>
								<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $tpl['type'], $value ); ?>><?php echo esc_html( $label ); ?></option>
							<?php endforeach; ?>
						</select>
						<p class="description"><?php esc_html_e( 'Product box: [affilinode_product] and lists stacked. Card: grids and carousels. List entry: rows in lists. Every kind works in every shortcode – the kind decides the list layout and the preview.', 'affilinode' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Use it', 'affilinode' ); ?></th>
					<td>
						<code>[affilinode_product id="…" template="<?php echo esc_html( CustomTemplates::PREFIX . $slug ); ?>"]</code><br>
						<code>[affilinode_list id="…" template="<?php echo esc_html( CustomTemplates::PREFIX . $slug ); ?>"]</code>
						<p class="description"><?php esc_html_e( 'Also in [affilinode_products], [affilinode_amazon_list], [affilinode_deals] and [affilinode_context], and as “Layout” in the blocks.', 'affilinode' ); ?></p>
					</td>
				</tr>
			</table>

			<div class="acp-tpl-editor">
				<div class="acp-tpl-editor__main">
					<p><label for="acp-tpl-source"><strong><?php esc_html_e( 'Template (HTML with placeholders)', 'affilinode' ); ?></strong></label></p>
					<textarea id="acp-tpl-source" name="source" rows="26" class="large-text code" spellcheck="false"><?php echo esc_textarea( (string) $tpl['source'] ); ?></textarea>
					<div id="acp-tpl-errors" class="acp-tpl-errors" role="status" aria-live="polite">
						<?php self::print_errors( $compiled['errors'] ); ?>
					</div>
					<p class="description">
						<?php esc_html_e( '{{name}} is escaped, {{{name}}} inserts a ready-made part. HTML outside the allowed list (e.g. script, iframe, style, event attributes) is removed on output.', 'affilinode' ); ?>
					</p>
					<p class="description">
						<?php
						/* translators: %s: CSS class of the template, e.g. .acp-tpl--my-box */
						echo esc_html( sprintf( __( 'To style the template, use the classes of your HTML and Appearance → Customize → Additional CSS. Start your selectors with %s so they only affect this template.', 'affilinode' ), '.acp-tpl--' . $slug ) );
						?>
					</p>
				</div>
				<aside class="acp-tpl-editor__vars" aria-labelledby="acp-tpl-vars-title">
					<h2 id="acp-tpl-vars-title"><?php esc_html_e( 'Placeholders', 'affilinode' ); ?></h2>
					<p class="description"><?php esc_html_e( 'Click to insert at the cursor.', 'affilinode' ); ?></p>
					<?php foreach ( CustomTemplates::variables() as $group => [ $title, $vars ] ) : ?>
						<details class="acp-tpl-vars"<?php echo in_array( $group, array( 'product', 'links' ), true ) ? ' open' : ''; ?>>
							<summary><?php echo esc_html( $title ); ?></summary>
							<ul>
								<?php foreach ( $vars as $name => [ $desc, $kind ] ) : ?>
									<?php $snippet = CustomTemplates::snippet( $name, $kind ); ?>
									<li>
										<button type="button" class="button-link acp-tpl-var" data-acp-insert="<?php echo esc_attr( $snippet ); ?>"><code><?php echo esc_html( $snippet ); ?></code></button>
										<span class="description"><?php echo esc_html( $desc ); ?></span>
									</li>
								<?php endforeach; ?>
							</ul>
						</details>
					<?php endforeach; ?>
					<details class="acp-tpl-vars">
						<summary><?php esc_html_e( 'Syntax', 'affilinode' ); ?></summary>
						<ul class="acp-tpl-syntax">
							<li><code>{{#if rating}}…{{else}}…{{/if}}</code> <span class="description"><?php esc_html_e( 'Condition', 'affilinode' ); ?></span></li>
							<li><code>{{#unless stale}}…{{/unless}}</code> <span class="description"><?php esc_html_e( 'Negated condition', 'affilinode' ); ?></span></li>
							<li><code>{{#offers}}…{{/offers}}</code> <span class="description"><?php esc_html_e( 'Loop over a list', 'affilinode' ); ?></span></li>
							<li><code>{{^offers}}…{{/offers}}</code> <span class="description"><?php esc_html_e( 'Only when empty', 'affilinode' ); ?></span></li>
							<li><code>{{@number}} {{@first}} {{@last}}</code> <span class="description"><?php esc_html_e( 'In loops: position, first, last', 'affilinode' ); ?></span></li>
							<li><code>{{! …}}</code> <span class="description"><?php esc_html_e( 'Comment', 'affilinode' ); ?></span></li>
						</ul>
					</details>
				</aside>
			</div>

			<h2><?php esc_html_e( 'Preview', 'affilinode' ); ?></h2>
			<p class="description"><?php esc_html_e( 'Sample products with your template, updated while you edit and saved only with “Save template”. Links lead nowhere here.', 'affilinode' ); ?></p>
			<iframe id="acp-tpl-frame" class="acp-settings__preview acp-tpl-frame" title="<?php esc_attr_e( 'Preview', 'affilinode' ); ?>" sandbox="allow-same-origin" src="<?php echo esc_url( Preview::url( 'template', array( 'slug' => $slug ) ) ); ?>"></iframe>

			<?php submit_button( __( 'Save template', 'affilinode' ) ); ?>
		</form>
		<?php
	}

	/**
	 * Fehlerliste.
	 *
	 * @param array<int, array{line: int, message: string}> $errors Fehler.
	 */
	private static function print_errors( array $errors ): void {
		if ( ! $errors ) {
			echo '<p class="acp-tpl-ok">' . esc_html__( 'No errors.', 'affilinode' ) . '</p>';
			return;
		}
		echo '<ul class="acp-tpl-bad">';
		foreach ( $errors as $error ) {
			/* translators: %d: line number */
			echo '<li><strong>' . esc_html( sprintf( __( 'Line %d', 'affilinode' ), (int) $error['line'] ) ) . ':</strong> ' . esc_html( $error['message'] ) . '</li>';
		}
		echo '</ul>';
	}

	/**
	 * Vorschau einer (ungespeicherten) Vorlage mit Demo-Daten: HTML der Boxen.
	 *
	 * @param array<string, mixed> $tpl Vorlage (name, type, source, css, trusted).
	 */
	public static function preview_html( array $tpl ): string {
		$type                                          = in_array( $tpl['type'] ?? '', CustomTemplates::TYPES, true ) ? (string) $tpl['type'] : 'box';
		CustomTemplates::$override[ CustomTemplates::PREVIEW ] = $tpl;
		try {
			$shortcodes = new Shortcodes( new Repository( array( 'demo_mode' => true ) + Settings::all() ) );
			$tag        = 'box' === $type ? 'affilinode_product' : 'affilinode_products';
			$attrs      = array(
				'box' === $type ? 'id' : 'ids' => self::PREVIEW_IDS[ $type ],
				'template'                     => CustomTemplates::PREFIX . CustomTemplates::PREVIEW,
				'columns'                      => '3',
			) + Shortcodes::defaults( $tag );
			return $shortcodes->render( $tag, $attrs );
		} finally {
			unset( CustomTemplates::$override[ CustomTemplates::PREVIEW ] );
		}
	}

	/**
	 * POST affilinode/v1/template-preview { source, css, type }: Vorschau und Fehler einer ungespeicherten Vorlage.
	 * Speichert nichts.
	 *
	 * @param \WP_REST_Request $request Anfrage.
	 */
	public static function rest_preview( $request ) {
		$slug = CustomTemplates::slug( (string) $request['slug'] );
		$old  = '' !== $slug ? CustomTemplates::get( $slug ) : null;
		$tpl  = CustomTemplates::clean(
			array(
				'name'   => 'preview',
				'type'   => (string) $request['type'],
				'source' => (string) $request['source'],
			),
			$old
		);
		return rest_ensure_response(
			array(
				'html'   => self::preview_html( $tpl ),
				'errors' => TemplateLanguage::compile( $tpl['source'] )['errors'],
			)
		);
	}

	// ─── Aktionen ───────────────────────────────────────────────────────────────

	public static function save(): void {
		self::guard( 'affilinode_template_save' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- guard() hat Recht und Nonce schon geprüft
		$slug = CustomTemplates::slug( sanitize_text_field( wp_unslash( (string) ( $_POST['slug'] ?? '' ) ) ) );
		$old  = CustomTemplates::get( $slug );
		if ( null === $old ) {
			self::back( array( 'acp_msg' => 'missing' ) );
		}
		$tpl = CustomTemplates::clean(
			array(
				'name'   => sanitize_text_field( wp_unslash( (string) ( $_POST['name'] ?? '' ) ) ),
				'type'   => sanitize_key( wp_unslash( (string) ( $_POST['type'] ?? '' ) ) ),
				// Quelltext roh (Platzhalter {{…}} würden ein Filtern vor dem Speichern zerstören): CustomTemplates::clean() kürzt
				// und entfernt Nullbytes; bei der Ausgabe läuft er immer durch wp_kses mit fester Allowlist.
				'source' => wp_unslash( (string) ( $_POST['source'] ?? '' ) ), // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Template source, filtered with wp_kses on every output (CustomTemplates::render_for()).
			),
			$old
		);
		// phpcs:enable
		CustomTemplates::save( $slug, $tpl );
		self::back(
			array(
				'edit'    => $slug,
				'acp_msg' => 'saved',
			)
		);
	}

	public static function create(): void {
		self::guard( 'affilinode_template_create' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- guard() hat Recht und Nonce schon geprüft
		$name  = sanitize_text_field( wp_unslash( (string) ( $_POST['name'] ?? '' ) ) );
		$start = sanitize_key( wp_unslash( (string) ( $_POST['start'] ?? 'box' ) ) );
		// phpcs:enable
		$type = in_array( $start, CustomTemplates::TYPES, true ) ? $start : 'box';
		self::add(
			array(
				'name'   => $name,
				'type'   => $type,
				'source' => CustomTemplates::starter( $start ),
			)
		);
	}

	public static function duplicate(): void {
		self::guard( 'affilinode_template_duplicate' );
		$tpl = CustomTemplates::get( CustomTemplates::slug( sanitize_text_field( wp_unslash( (string) ( $_POST['slug'] ?? '' ) ) ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() hat Recht und Nonce schon geprüft
		if ( null === $tpl ) {
			self::back( array( 'acp_msg' => 'missing' ) );
		}
		/* translators: %s: template name */
		$tpl['name'] = sprintf( __( '%s (copy)', 'affilinode' ), $tpl['name'] );
		self::add( $tpl );
	}

	/**
	 * Neue Vorlage anlegen und zum Bearbeiten öffnen.
	 *
	 * @param array<string, mixed> $raw Vorlage.
	 */
	private static function add( array $raw ): void {
		$all  = CustomTemplates::all();
		$tpl  = CustomTemplates::clean( $raw, null );
		$slug = CustomTemplates::unique_slug( $tpl['name'], $all );
		if ( ! CustomTemplates::save( $slug, $tpl ) ) {
			self::back( array( 'acp_msg' => 'full' ) );
		}
		self::back(
			array(
				'edit'    => $slug,
				'acp_msg' => 'created',
			)
		);
	}

	public static function delete(): void {
		self::guard( 'affilinode_template_delete' );
		CustomTemplates::delete( sanitize_text_field( wp_unslash( (string) ( $_POST['slug'] ?? '' ) ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() hat Recht und Nonce schon geprüft
		self::back( array( 'acp_msg' => 'deleted' ) );
	}

	/** Eine bzw. alle Vorlagen als JSON-Datei. */
	public static function export(): void {
		self::guard( 'affilinode_template_export' );
		$slug = CustomTemplates::slug( sanitize_text_field( wp_unslash( (string) ( $_POST['slug'] ?? '' ) ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() hat Recht und Nonce schon geprüft
		$data = CustomTemplates::export_file( '' !== $slug ? array( $slug ) : null );
		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="affilinode-templates-' . ( '' !== $slug ? $slug . '-' : '' ) . gmdate( 'Y-m-d' ) . '.json"' );
		header( 'X-Content-Type-Options: nosniff' );
		echo wp_json_encode( $data, SettingsTransfer::JSON_FLAGS );
		exit;
	}

	/** Vorlagen aus einer Datei übernehmen (gleicher Slug = ersetzt). */
	public static function import(): void {
		self::guard( 'affilinode_template_import' );
		// Jeder Schlüssel wird einzeln gelesen und gleich bereinigt; den Inhalt der Datei prüft parse_file().
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- guard() (Recht + Nonce) ist oben in import() schon aufgerufen.
		$tmp   = isset( $_FILES['acp_file']['tmp_name'] ) ? sanitize_text_field( wp_unslash( $_FILES['acp_file']['tmp_name'] ) ) : '';
		$error = isset( $_FILES['acp_file']['error'] ) ? (int) $_FILES['acp_file']['error'] : UPLOAD_ERR_NO_FILE;
		// phpcs:enable
		if ( UPLOAD_ERR_OK !== $error || '' === $tmp || ! is_uploaded_file( $tmp ) ) {
			self::back( array( 'acp_msg' => 'nofile' ) );
		}
		$parsed = CustomTemplates::parse_file( (string) file_get_contents( $tmp ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- hochgeladene Datei im Temp-Verzeichnis
		if ( ! $parsed['ok'] ) {
			self::back( array( 'acp_msg' => 'invalid' ) );
		}
		$plan = CustomTemplates::import_plan( $parsed['rows'] );
		if ( null === $plan['templates'] ) {
			self::back( array( 'acp_msg' => 'unchanged' ) );
		}
		CustomTemplates::replace_all( $plan['templates'] );
		self::back(
			array(
				'acp_msg'   => 'imported',
				'acp_count' => count( $plan['changes'] ),
			)
		);
	}

	/**
	 * Adresse der Seite.
	 *
	 * @param array<string, string|int> $args Parameter.
	 */
	public static function url( array $args = array() ): string {
		return add_query_arg( $args, admin_url( 'admin.php?page=' . self::SLUG ) );
	}

	private static function guard( string $nonce ): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'affilinode' ), 403 );
		}
		check_admin_referer( $nonce );
	}

	/**
	 * Zurück zur Seite.
	 *
	 * @param array<string, string|int> $args Parameter.
	 */
	private static function back( array $args ): void {
		wp_safe_redirect( self::url( $args ) );
		exit;
	}
}
