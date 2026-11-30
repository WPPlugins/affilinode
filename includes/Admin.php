<?php
/**
 * Einstellungsseiten: Netzwerk (Multisite) und pro Site mit „Netzwerk-Wert verwenden“.
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class Admin {

	/** Hook-Suffix der eigenen Seite – nur dort werden die Stile geladen. */
	private string $hook = '';

	/**
	 * Eigener Slug, seit die Einstellungen unter „affilinode“ statt unter „Einstellungen“ hängen.
	 * Die alte Adresse (`options-general.php?page=affiliate-central`) leitet hierher weiter,
	 * siehe Menu::redirect_old_settings.
	 */
	public const SLUG = 'affiliate-central-settings';

	/** Formular des Knopfs „Jetzt abgleichen“ (Produktseiten) – steht außerhalb des Einstellungsformulars. */
	private const SYNC_FORM = 'acp-product-pages-sync';
	/** Knopf „Alle Beiträge jetzt übermitteln“ (ContentSync.php) */
	private const CONTENT_FORM = 'acp-content-backfill';
	/** Knopf „Tracking-IDs jetzt abgleichen“ (TrackingSync.php) */
	private const TRACKING_FORM = 'acp-tracking-scan';
	/** Knopf „Testmail senden“ der Preisalarme (AlertMail.php, #119) */
	private const ALERT_MAIL_FORM = 'acp-alert-mail-test';
	/** Knopf „Seiten-Caches jetzt leeren“ (PageCache.php, #134) */
	private const PAGE_CACHE_FORM = 'acp-page-cache-purge';

	public function register(): void {
		add_action( 'admin_menu', array( $this, 'site_menu' ), 10 );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
		foreach ( array( 'save', 'test', 'flush', 'geodb', 'alertmail' ) as $action ) {
			add_action( 'admin_post_affilinode_' . $action, array( $this, $action . '_site' ) );
		}
		add_filter( 'plugin_action_links_' . plugin_basename( FILE ), array( $this, 'action_links' ) );
		// Einstellungen exportieren und importieren (#80), auch im Netzwerk
		SettingsTransfer::register_hooks();

		// Gespeicherter API-Schlüssel nicht mehr lesbar (#149)
		add_action( 'admin_notices', array( self::class, 'unreadable_key_notice' ) );

		if ( is_multisite() ) {
			add_action( 'network_admin_notices', array( self::class, 'unreadable_key_notice' ) );
			add_action( 'network_admin_menu', array( $this, 'network_menu' ) );
			foreach ( array( 'save', 'test', 'flush', 'geodb' ) as $action ) {
				add_action( 'network_admin_edit_affilinode_' . $action, array( $this, $action . '_network' ) );
			}
		}
	}

	/** Text des Hinweises, wenn sich der gespeicherte API-Schlüssel nicht entschlüsseln lässt (#149). */
	public static function unreadable_key_message(): string {
		return __( 'The saved API key can no longer be decrypted – probably the security keys (salts) in wp-config.php have changed. Please enter the API key again in the affilinode settings.', 'affilinode' );
	}

	/**
	 * Hinweis im Admin (Site bzw. Netzwerk), solange der gespeicherte API-Schlüssel unlesbar ist (#149). Statt eines
	 * stillen Leerwerts: Die Boxen verhalten sich wie ohne Schlüssel, der Betreiber erfährt, warum.
	 */
	public static function unreadable_key_notice(): void {
		$network = function_exists( 'is_network_admin' ) && is_network_admin();
		if ( ! current_user_can( $network ? 'manage_network_options' : 'manage_options' ) || ! Menu::on_plugin_screen( true ) ) {
			return;
		}
		if ( ! Settings::api_key_unreadable( $network ? Settings::network() : null ) ) {
			return;
		}
		$url = $network ? network_admin_url( 'admin.php?page=' . self::SLUG ) : admin_url( 'admin.php?page=' . self::SLUG );
		printf(
			'<div class="notice notice-error is-dismissible"><p><strong>affilinode:</strong> %1$s <a href="%2$s">%3$s</a></p></div>',
			esc_html( self::unreadable_key_message() ),
			esc_url( $url ),
			esc_html__( 'Enter API key', 'affilinode' )
		);
	}

	public function site_menu(): void {
		$this->hook = Menu::submenu(
			self::SLUG,
			__( 'Settings', 'affilinode' ),
			__( 'Settings', 'affilinode' ),
			'manage_options',
			fn() => $this->page( 'site' ),
			Menu::ORDER['settings']
		);
	}

	public function network_menu(): void {
		$this->hook = Menu::submenu(
			self::SLUG,
			__( 'Settings', 'affilinode' ),
			__( 'Settings', 'affilinode' ),
			'manage_network_options',
			fn() => $this->page( 'network' ),
			Menu::ORDER['settings']
		);
	}

	/**
	 * @param string $hook_suffix Admin-Seite.
	 */
	public function assets( $hook_suffix ): void {
		if ( '' === $this->hook || $hook_suffix !== $this->hook ) {
			return;
		}
		wp_enqueue_style( ProductsPage::HANDLE, plugins_url( 'assets/css/admin.css', FILE ), array(), VERSION );
		// Live-Vorschau der Darstellung (#71)
		$handle = 'affilinode-settings-preview';
		wp_enqueue_script(
			$handle,
			plugins_url( 'assets/js/settings-preview.js', FILE ),
			array(),
			VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
		// Reiter der Einstellungen
		wp_enqueue_script(
			'affilinode-settings-tabs',
			plugins_url( 'assets/js/settings-tabs.js', FILE ),
			array(),
			VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
		// Suche, „Erweitert“ und Abschnitt zurücksetzen (#218) – setzt die Reiter voraus
		wp_enqueue_script(
			'affilinode-settings-tools',
			plugins_url( 'assets/js/settings-tools.js', FILE ),
			array( 'affilinode-settings-tabs' ),
			VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
		wp_add_inline_script(
			$handle,
			'window.affilinodeAppearance=' . wp_json_encode(
				array(
					'url'   => rest_url( Rest::NS . '/appearance' ),
					'nonce' => wp_create_nonce( 'wp_rest' ),
					'keys'  => Assets::APPEARANCE_KEYS,
				)
			) . ';',
			'before'
		);
	}

	/**
	 * @param string[] $links Plugin-Links.
	 * @return string[]
	 */
	public function action_links( array $links ): array {
		$links[] = '<a href="' . esc_url( admin_url( 'admin.php?page=' . self::SLUG ) ) . '">' . esc_html__( 'Settings', 'affilinode' ) . '</a>';
		$links[] = '<a href="' . esc_url( admin_url( 'admin.php?page=' . Generator::SLUG ) ) . '">' . esc_html__( 'Shortcode generator', 'affilinode' ) . '</a>';
		return $links;
	}

	/**
	 * @param string $context site|network
	 */
	private function page( string $context ): void {
		$network  = 'network' === $context;
		$inherit  = ! $network && is_multisite();
		$stored   = Settings::stored( $network ? get_site_option( Settings::OPTION, array() ) : get_option( Settings::OPTION, array() ) );
		$parent   = Settings::network();
		$values   = array_merge( $parent, $stored );
		$fields   = Settings::fields();
		$only_net = Settings::network_only();
		$result   = $this->pull_notice( $network );
		?>
		<div class="wrap acp-admin">
			<?php
			if ( $network ) {
				echo '<h1>' . esc_html__( 'affilinode – Network', 'affilinode' ) . '</h1>';
			} else {
				Menu::header( self::SLUG, __( 'Settings', 'affilinode' ) );
			}
			?>

			<?php if ( isset( $_GET['updated'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nur Anzeige des Hinweises nach dem Speichern. ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Settings saved.', 'affilinode' ); ?></p></div>
			<?php endif; ?>
			<?php if ( isset( $_GET['flushed'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nur Anzeige des Hinweises nach dem Leeren. ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Cache cleared. Data is loaded again on the next request.', 'affilinode' ); ?></p></div>
			<?php endif; ?>
			<?php LegacyCss::print_notice( $network ); ?>
			<?php if ( $result ) : ?>
				<div class="notice is-dismissible <?php echo $result['ok'] ? 'notice-success' : 'notice-error'; ?>"><p><?php echo esc_html( $result['message'] ); ?></p></div>
			<?php endif; ?>
			<?php $acp_stale = $network ? '' : Policy::stale_message( Policy::stale_shops() ); // Veraltete Preise je Shop (#125) ?>
			<?php if ( '' !== $acp_stale ) : ?>
				<div class="notice notice-warning is-dismissible"><p><?php echo esc_html( $acp_stale ); ?></p></div>
			<?php endif; ?>

			<?php if ( $network ) : ?>
				<p><?php esc_html_e( 'These values apply to all sites in the network. Each site can override individual values in its own settings (except MaxMind).', 'affilinode' ); ?></p>
			<?php elseif ( $inherit ) : ?>
				<p><?php esc_html_e( 'Fields set to “Use network value” automatically take the network settings.', 'affilinode' ); ?></p>
			<?php endif; ?>

			<?php
			// Nur Abschnitte, die überhaupt Felder haben – ein leerer Reiter ist eine Sackgasse.
			$panels = array();
			foreach ( Settings::sections() as $section => $title ) {
				if ( 'maxmind' === $section && $inherit ) {
					continue;
				}
				$rows = array_filter( $fields, static fn( $f, $k ) => $f['section'] === $section && ! ( $inherit && isset( $only_net[ $k ] ) ), ARRAY_FILTER_USE_BOTH );
				if ( $rows ) {
					$panels[ $section ] = array(
						'title' => $title,
						'rows'  => $rows,
					);
				}
			}
			$first    = (string) array_key_first( $panels );
			$defaults = Settings::defaults();
			$has_adv  = false;
			foreach ( $panels as $panel ) {
				foreach ( array_keys( $panel['rows'] ) as $key ) {
					$has_adv = $has_adv || Settings::is_advanced( (string) $key );
				}
			}
			?>

			<?php
			/*
			 * Suche und „Erweitert“ (#218): bewusst außerhalb des Formulars, damit die Eingabetaste im Suchfeld nicht
			 * speichert und die Bedienelemente keine Werte mitschicken. Ohne Skript bleibt alles verborgen und alle
			 * Felder sichtbar; settings-tools.js zeigt die Leiste.
			 */
			?>
			<div class="acp-settings__toolbar" id="acp-settings-tools" role="search" hidden
				data-found-one="<?php echo esc_attr__( 'One setting found.', 'affilinode' ); ?>"
				data-found-many="<?php /* translators: %d: number of settings found */ echo esc_attr__( '%d settings found.', 'affilinode' ); ?>"
				data-found-none="<?php echo esc_attr__( 'No settings found.', 'affilinode' ); ?>"
				data-reset-confirm="<?php echo esc_attr__( 'Reset all settings in this section to their defaults? Nothing is saved until you click “Save settings”.', 'affilinode' ); ?>"
				data-reset-done="<?php echo esc_attr__( 'Section reset. Click “Save settings” to apply.', 'affilinode' ); ?>">
				<label for="acp-settings-search" class="screen-reader-text"><?php esc_html_e( 'Search settings', 'affilinode' ); ?></label>
				<input type="search" id="acp-settings-search" class="regular-text" autocomplete="off" placeholder="<?php echo esc_attr__( 'Search settings…', 'affilinode' ); ?>">
				<?php if ( $has_adv ) : ?>
					<label class="acp-settings__advanced-toggle">
						<input type="checkbox" id="acp-settings-advanced">
						<?php esc_html_e( 'Show advanced settings', 'affilinode' ); ?>
					</label>
				<?php endif; ?>
				<span class="description acp-settings__found" id="acp-settings-found" role="status" aria-live="polite"></span>
			</div>

			<form method="post" action="<?php echo esc_url( $this->action_url( 'save', $network ) ); ?>" class="acp-settings" id="acp-settings">
				<input type="hidden" name="action" value="affilinode_save">
				<?php wp_nonce_field( 'affilinode_save' ); ?>

				<?php /* Ohne Skript: Sprunglinks, der aktuelle Abschnitt per aria-current. Mit Skript macht settings-tabs.js daraus Reiter (role=tablist, aria-selected, Pfeiltasten). */ ?>
				<div class="nav-tab-wrapper acp-settings__tabs" role="group" aria-label="<?php esc_attr_e( 'Settings sections', 'affilinode' ); ?>">
					<?php foreach ( $panels as $section => $panel ) : ?>
						<a
							href="#acp-sec-<?php echo esc_attr( $section ); ?>"
							id="acp-tab-<?php echo esc_attr( $section ); ?>"
							class="nav-tab<?php echo $section === $first ? ' nav-tab-active' : ''; ?>"
							data-acp-tab="<?php echo esc_attr( $section ); ?>"
							<?php echo $section === $first ? 'aria-current="true"' : ''; ?>
						><?php echo esc_html( $panel['title'] ); ?></a>
					<?php endforeach; ?>
				</div>

				<?php foreach ( $panels as $section => $panel ) : ?>
					<?php $rows = $panel['rows']; ?>
					<div class="acp-settings__panel" id="acp-sec-<?php echo esc_attr( $section ); ?>" data-acp-panel="<?php echo esc_attr( $section ); ?>">
					<h3 class="acp-settings__panel-title" hidden><?php echo esc_html( $panel['title'] ); ?></h3>
					<table class="form-table" role="presentation">
						<?php foreach ( $rows as $key => $field ) : ?>
							<?php
							$id         = 'acp-' . $key;
							$overridden = ! $inherit || array_key_exists( $key, $stored );
							// Standardwert für „Abschnitt zurücksetzen“; Schlüssel (Geheimnisse) werden nie zurückgesetzt.
							$default = 'secret' === $field['type'] ? null : $defaults[ $key ] ?? '';
							$default = is_bool( $default ) ? ( $default ? '1' : '0' ) : ( is_scalar( $default ) ? (string) $default : '' );
							?>
							<tr
								data-acp-key="<?php echo esc_attr( $key ); ?>"
								<?php echo 'secret' === $field['type'] ? '' : 'data-acp-default="' . esc_attr( $default ) . '"'; ?>
								<?php echo Settings::is_advanced( $key ) ? 'data-acp-advanced="1"' : ''; ?>
							>
								<th scope="row"><label for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $field['label'] ); ?></label></th>
								<td>
									<?php if ( $inherit ) : ?>
										<p style="margin:0 0 6px">
											<label>
												<input type="checkbox" name="acp_inherit[<?php echo esc_attr( $key ); ?>]" value="1" <?php checked( ! $overridden ); ?>>
												<?php esc_html_e( 'Use network value', 'affilinode' ); ?>
												<span class="description">(<?php echo esc_html( self::display_value( $key, $parent[ $key ] ) ); ?>)</span>
											</label>
										</p>
									<?php endif; ?>
									<?php $this->input( $id, $key, $field, $values[ $key ], '' !== (string) ( is_scalar( $stored[ $key ] ?? '' ) ? ( $stored[ $key ] ?? '' ) : '' ) ); ?>
									<?php if ( ! empty( $field['help'] ) ) : ?>
										<p class="description"><?php echo esc_html( $field['help'] ); ?></p>
									<?php endif; ?>
								</td>
							</tr>
						<?php endforeach; ?>
					</table>
					<p class="acp-settings__reset" hidden>
						<button type="button" class="button-link" data-acp-reset="<?php echo esc_attr( $section ); ?>"><?php esc_html_e( 'Reset this section to defaults', 'affilinode' ); ?></button>
					</p>
					<?php if ( 'display' === $section ) : ?>
						<?php $this->appearance_preview(); ?>
					<?php endif; ?>
					<?php if ( 'cache' === $section && ! $network ) : ?>
						<?php PageCache::print_status( self::PAGE_CACHE_FORM ); ?>
					<?php endif; ?>
					<?php if ( 'maxmind' === $section ) : ?>
						<?php $this->geodb_status(); ?>
					<?php endif; ?>
					<?php if ( 'products' === $section && ! $network ) : ?>
						<h3><?php esc_html_e( 'Product pages for every product', 'affilinode' ); ?></h3>
						<?php ProductPagesSync::print_status( 'settings', self::SYNC_FORM ); ?>
					<?php endif; ?>
					<?php if ( 'content' === $section && ! $network ) : ?>
						<?php ContentSync::print_status( self::CONTENT_FORM ); ?>
					<?php endif; ?>
					<?php if ( 'tracking' === $section && ! $network ) : ?>
						<?php TrackingSync::print_status( self::TRACKING_FORM ); ?>
					<?php endif; ?>
					<?php if ( 'alerts' === $section && ! $network ) : ?>
						<?php $this->alert_mail_status(); ?>
					<?php endif; ?>
					</div>
				<?php endforeach; ?>

				<?php submit_button( __( 'Save settings', 'affilinode' ) ); ?>
			</form>
			<?php
			if ( ! $network ) {
				ProductPagesSync::print_form( self::SYNC_FORM );
				ContentSync::print_form( self::CONTENT_FORM );
				TrackingSync::print_form( self::TRACKING_FORM );
				PageCache::print_form( self::PAGE_CACHE_FORM );
				// Testmail der Preisalarme (#119) – eigenes Formular, der Knopf steht im Reiter „Preisalarme“
				?>
				<form id="<?php echo esc_attr( self::ALERT_MAIL_FORM ); ?>" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="affilinode_alertmail">
					<?php wp_nonce_field( 'affilinode_alertmail' ); ?>
				</form>
				<?php
			}
			?>

			<h2 class="title"><?php esc_html_e( 'Tools', 'affilinode' ); ?></h2>
			<p class="description"><?php esc_html_e( '“Test connection” checks the saved settings and shows the account and site.', 'affilinode' ); ?></p>
			<div class="acp-settings__tools">
				<?php $this->tool_button( 'test', __( 'Test connection', 'affilinode' ), $network ); ?>
				<?php $this->tool_button( 'flush', __( 'Clear cache', 'affilinode' ), $network ); ?>
				<?php if ( $network || ! is_multisite() ) : ?>
					<?php $this->tool_button( 'geodb', __( 'Update the MaxMind database now', 'affilinode' ), $network ); ?>
				<?php endif; ?>
			</div>
			<?php SettingsTransfer::print_section( $network ); ?>
		</div>
		<?php
	}

	/** Beispielprodukte der Vorschau (Demo-Daten): Badges „Testsieger“, „Preistipp“ und „Beste Kamera“. */
	public const PREVIEW_IDS = 'nw-x5,lm-pixel-s,ks-one-pro';

	/**
	 * Live-Vorschau der Darstellung (#71): drei Karten aus den Demo-Daten mit den echten Templates, im iframe mit
	 * dem Frontend-CSS (Seite der Klasse Preview). Änderungen an Farben, Buttongröße, Radius und Badge-Farben holt
	 * settings-preview.js über Rest::appearance() – dieselbe Berechnung (inkl. Textkontrast) wie im Frontend.
	 * Der iframe ist sandboxed (keine Skripte, Links führen nirgendwohin).
	 */
	private function appearance_preview(): void {
		?>
		<h3><?php esc_html_e( 'Preview', 'affilinode' ); ?></h3>
		<p class="description"><?php esc_html_e( 'Sample products with your colours, button size, corner radius and badge colours – updated while you edit, saved only with “Save settings”. Hover over a button to see its hover colour.', 'affilinode' ); ?></p>
		<iframe id="acp-appearance-frame" class="acp-settings__preview" title="<?php esc_attr_e( 'Preview', 'affilinode' ); ?>" sandbox="allow-same-origin" src="<?php echo esc_url( Preview::url( 'appearance' ) ); ?>"></iframe>
		<?php
	}

	/** Beispielkarten der Vorschau (HTML der echten Templates mit Demo-Daten und den gespeicherten Einstellungen). */
	public static function appearance_preview_html(): string {
		$shortcodes = new Shortcodes( new Repository( array( 'demo_mode' => true ) + Settings::all() ) );
		return $shortcodes->render(
			'affilinode_products',
			array(
				'ids'      => self::PREVIEW_IDS,
				'template' => 'card',
				'columns'  => '3',
			) + Shortcodes::defaults( 'affilinode_products' )
		);
	}

	private function tool_button( string $action, string $label, bool $network ): void {
		?>
		<form method="post" action="<?php echo esc_url( $this->action_url( $action, $network ) ); ?>" style="display:inline-block;margin-right:8px">
			<input type="hidden" name="action" value="affilinode_<?php echo esc_attr( $action ); ?>">
			<?php wp_nonce_field( 'affilinode_' . $action ); ?>
			<?php submit_button( $label, 'secondary', 'submit', false ); ?>
		</form>
		<?php
	}

	private function action_url( string $action, bool $network ): string {
		return $network ? network_admin_url( 'edit.php?action=affilinode_' . $action ) : admin_url( 'admin-post.php' );
	}

	private function geodb_status(): void {
		$status = Geo::status();
		$exists = is_readable( Geo::db_path() );
		echo '<p class="description">';
		if ( $exists && $status['updated'] ) {
			/* translators: 1: date, 2: file size */
			echo esc_html( sprintf( __( 'Database available: updated on %1$s, %2$s. Updated automatically every week.', 'affilinode' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $status['updated'] ), size_format( (int) $status['size'] ) ) );
		} else {
			esc_html_e( 'No database downloaded yet.', 'affilinode' );
		}
		if ( '' !== $status['error'] ) {
			/* translators: %s: error message */
			echo '<br><strong>' . esc_html( sprintf( __( 'Last error: %s', 'affilinode' ), $status['error'] ) ) . '</strong>';
		}
		echo '</p>';
	}

	/**
	 * @param array<string, mixed> $field   Felddefinition.
	 * @param mixed                $value   Aktueller Wert.
	 * @param bool                 $has_key Es ist bereits ein Geheimnis gespeichert.
	 */
	private function input( string $id, string $key, array $field, $value, bool $has_key ): void {
		$name = 'acp[' . $key . ']';
		switch ( $field['type'] ) {
			case 'bool':
				printf( '<label><input type="checkbox" id="%1$s" name="%2$s" value="1" %3$s> %4$s</label>', esc_attr( $id ), esc_attr( $name ), checked( (bool) $value, true, false ), esc_html__( 'Active', 'affilinode' ) );
				break;
			case 'select':
				printf( '<select id="%1$s" name="%2$s">', esc_attr( $id ), esc_attr( $name ) );
				foreach ( $field['choices'] as $option => $label ) {
					printf( '<option value="%1$s" %2$s>%3$s</option>', esc_attr( (string) $option ), selected( (string) $value, (string) $option, false ), esc_html( $label ) );
				}
				echo '</select>';
				break;
			case 'secret':
				printf(
					'<input type="password" class="regular-text" id="%1$s" name="%2$s" value="" autocomplete="new-password" placeholder="%3$s">',
					esc_attr( $id ),
					esc_attr( $name ),
					esc_attr( $has_key ? __( 'saved – leave empty to keep it', 'affilinode' ) : '' )
				);
				if ( $has_key ) {
					printf( '<br><label><input type="checkbox" name="acp_clear[%1$s]" value="1"> %2$s</label>', esc_attr( $key ), esc_html__( 'Remove the saved key', 'affilinode' ) );
				}
				break;
			case 'int':
				printf( '<input type="number" class="small-text" id="%1$s" name="%2$s" value="%3$d" min="%4$d" max="%5$d">', esc_attr( $id ), esc_attr( $name ), (int) $value, (int) $field['min'], (int) $field['max'] );
				break;
			case 'page':
				// Seitenauswahl (#116); im Netzwerk-Admin gäbe es nur die Seiten der Hauptseite – dort keine Auswahl.
				if ( function_exists( 'is_network_admin' ) && is_network_admin() ) {
					echo '<p class="description">' . esc_html__( 'Selected in the settings of each site.', 'affilinode' ) . '</p>';
					break;
				}
				echo wp_kses(
					(string) wp_dropdown_pages(
						array(
							'name'              => $name,
							'id'                => $id,
							'selected'          => (int) $value,
							'show_option_none'  => __( '— None —', 'affilinode' ),
							'option_none_value' => '0',
							'post_status'       => array( 'publish' ),
							'echo'              => 0,
						)
					),
					array(
						'select' => array(
							'name'  => true,
							'id'    => true,
							'class' => true,
						),
						'option' => array(
							'value'    => true,
							'selected' => true,
							'class'    => true,
						),
					)
				);
				break;
			case 'decimal':
				printf( '<input type="number" class="small-text" id="%1$s" name="%2$s" value="%3$s" min="%4$s" max="%5$s" step="%6$s" inputmode="decimal">', esc_attr( $id ), esc_attr( $name ), esc_attr( (string) (float) $value ), esc_attr( (string) $field['min'] ), esc_attr( (string) $field['max'] ), esc_attr( (string) ( $field['step'] ?? 'any' ) ) );
				break;
			case 'color':
				printf( '<input type="color" id="%1$s" name="%2$s" value="%3$s">', esc_attr( $id ), esc_attr( $name ), esc_attr( (string) $value ) );
				break;
			case 'color_auto':
				// '' = automatisch; die Farbauswahl zeigt dann die Ausgangsfarbe (Akzent- bzw. Buttonfarbe)
				$hex = Settings::hex( (string) $value );
				printf(
					'<label><input type="checkbox" name="%1$s[auto]" value="1" %2$s> %3$s</label> <input type="color" id="%4$s" name="%1$s[color]" value="%5$s" aria-label="%6$s">',
					esc_attr( $name ),
					checked( null === $hex, true, false ),
					esc_html__( 'Automatic', 'affilinode' ),
					esc_attr( $id ),
					esc_attr( $hex ?? ( Settings::hex( (string) Settings::get( (string) ( $field['auto_from'] ?? 'accent_color' ) ) ) ?? '#2f5bd3' ) ),
					esc_attr( (string) $field['label'] )
				);
				break;
			case 'country':
				printf( '<input type="text" class="small-text" id="%1$s" name="%2$s" value="%3$s" maxlength="2" pattern="[A-Za-z]{2}">', esc_attr( $id ), esc_attr( $name ), esc_attr( (string) $value ) );
				break;
			case 'textarea':
				printf( '<textarea class="large-text" rows="3" id="%1$s" name="%2$s">%3$s</textarea>', esc_attr( $id ), esc_attr( $name ), esc_textarea( (string) $value ) );
				break;
			case 'pairs':
				// Vergleichspaare (#132): je Zeile ein Paar, darunter Vorschläge der API für diese Website
				printf( '<textarea class="large-text code" rows="6" spellcheck="false" id="%1$s" name="%2$s" placeholder="%3$s">%4$s</textarea>', esc_attr( $id ), esc_attr( $name ), esc_attr( 'asin:B0CXYZ1234, asin:B0CABC5678' ), esc_textarea( (string) $value ) );
				if ( ! ( function_exists( 'is_network_admin' ) && is_network_admin() ) ) {
					echo wp_kses_post( VersusPages::suggestions_html() );
				}
				break;
			case 'countrymap':
				echo '<table class="widefat striped" style="max-width:420px" id="' . esc_attr( $id ) . '"><thead><tr><th>' . esc_html__( 'Language', 'affilinode' ) . '</th><th>' . esc_html__( 'Country', 'affilinode' ) . '</th></tr></thead><tbody>';
				foreach ( I18n::languages() as $language ) {
					$region = I18n::region( $language['locale'] );
					printf(
						'<tr><td>%1$s <code>%2$s</code></td><td><input type="text" class="small-text" name="%3$s[%2$s]" value="%4$s" maxlength="2" pattern="[A-Za-z]{2}" placeholder="%5$s" aria-label="%6$s"></td></tr>',
						esc_html( $language['name'] ),
						esc_attr( $language['locale'] ),
						esc_attr( $name ),
						esc_attr( (string) ( ( (array) $value )[ $language['locale'] ] ?? '' ) ),
						esc_attr( '' !== $region && I18n::polylang() ? $region : (string) Settings::get( 'country' ) ),
						/* translators: %s: language */
						esc_attr( sprintf( __( 'Country for %s', 'affilinode' ), $language['name'] ) )
					);
				}
				echo '</tbody></table>';
				break;
			case 'url':
				printf( '<input type="url" class="regular-text" id="%1$s" name="%2$s" value="%3$s" placeholder="https://">', esc_attr( $id ), esc_attr( $name ), esc_attr( (string) $value ) );
				break;
			default:
				printf( '<input type="text" class="regular-text" id="%1$s" name="%2$s" value="%3$s">', esc_attr( $id ), esc_attr( $name ), esc_attr( (string) $value ) );
		}
	}

	/**
	 * Wert lesbar für „(Netzwerk: …)“ und die Vorschau des Imports (SettingsTransfer).
	 *
	 * @param mixed $value Wert.
	 */
	public static function display_value( string $key, $value ): string {
		$field = Settings::fields()[ $key ];
		return match ( $field['type'] ) {
			'secret'     => '' !== $value ? __( 'key set', 'affilinode' ) : __( 'not set', 'affilinode' ),
			'bool'       => $value ? __( 'active', 'affilinode' ) : __( 'inactive', 'affilinode' ),
			'select'     => (string) ( $field['choices'][ $value ] ?? $value ),
			'countrymap' => $value ? implode( ', ', array_map( static fn( $l, $c ) => $l . '→' . $c, array_keys( (array) $value ), (array) $value ) ) : __( 'automatic', 'affilinode' ),
			'textarea'   => '' !== (string) $value ? wp_trim_words( wp_strip_all_tags( (string) $value ), 8 ) : __( 'default text', 'affilinode' ),
			/* translators: %d: number of comparison pairs */
			'pairs'      => sprintf( _n( '%d pair', '%d pairs', count( VersusPages::pairs( (string) $value ) ), 'affilinode' ), count( VersusPages::pairs( (string) $value ) ) ),
			'color_auto' => '' !== (string) $value ? (string) $value : __( 'automatic', 'affilinode' ),
			'page'       => (int) $value > 0 ? (string) get_the_title( (int) $value ) : __( 'no page', 'affilinode' ),
			default     => '' !== (string) $value ? (string) $value : __( 'empty', 'affilinode' ),
		};
	}

	public function save_site(): void {
		$this->guard( 'affilinode_save', 'manage_options' );
		$before = Settings::all();
		update_option( Settings::OPTION, $this->collect( Settings::stored( get_option( Settings::OPTION, array() ) ), is_multisite() ), true );
		Plugin::instance()->reset();
		self::rewrite_if_needed( $before );
		$this->back( 'updated', false );
	}

	/**
	 * Adressen der Produktseiten neu aufbauen, wenn sich daran etwas geändert hat – sonst liefe die
	 * frisch eingeschaltete Seite in einen 404, bis jemand die Permalinks speichert.
	 *
	 * @param array $before Einstellungen vor dem Speichern.
	 */
	public static function rewrite_if_needed( array $before ): void {
		$keys  = array( 'product_pages', 'product_slug', 'product_archive_slug' );
		$after = Settings::all();
		foreach ( $keys as $key ) {
			if ( ( $before[ $key ] ?? null ) !== ( $after[ $key ] ?? null ) ) {
				ProductPost::register();
				flush_rewrite_rules( false );
				return;
			}
		}
	}

	public function save_network(): void {
		$this->guard( 'affilinode_save', 'manage_network_options' );
		update_site_option( Settings::OPTION, $this->collect( Settings::stored( get_site_option( Settings::OPTION, array() ) ), false ) );
		Plugin::instance()->reset();
		$this->back( 'updated', true );
	}

	/**
	 * Formularwerte bereinigen.
	 *
	 * @param array<string, mixed> $old     Bisher gespeicherte Werte.
	 * @param bool                 $inherit Vererbung aktiv (Site in Multisite).
	 * @return array<string, mixed>
	 */
	private function collect( array $old, bool $inherit ): array {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Nonce in guard() geprüft.
		// Jedes Feld einzeln lesen und je nach Typ gleich beim Lesen bereinigen; Settings::sanitize() prüft danach den Inhalt.
		$input = array();
		foreach ( Settings::fields() as $key => $field ) {
			if ( ! isset( $_POST['acp'][ $key ] ) ) {
				continue;
			}
			$input[ $key ] = match ( $field['type'] ) {
				// Zuordnungen und Farbe mit „Automatisch“: Wert für Wert
				'countrymap', 'color_auto' => is_array( $_POST['acp'][ $key ] ) ? array_map( 'sanitize_text_field', wp_unslash( $_POST['acp'][ $key ] ) ) : sanitize_text_field( wp_unslash( $_POST['acp'][ $key ] ) ),
				// Offenlegungstexte dürfen <a>, <strong> und <em> enthalten (Settings::KSES)
				'textarea'                 => is_array( $_POST['acp'][ $key ] ) ? '' : wp_kses( wp_unslash( $_POST['acp'][ $key ] ), Settings::KSES ),
				// Mehrzeilig, ohne HTML
				'pairs'                    => is_array( $_POST['acp'][ $key ] ) ? '' : sanitize_textarea_field( wp_unslash( $_POST['acp'][ $key ] ) ),
				// Adressen behalten ihre Prozentkodierung
				'url'                      => is_array( $_POST['acp'][ $key ] ) ? '' : esc_url_raw( trim( wp_unslash( $_POST['acp'][ $key ] ) ), array( 'https', 'http' ) ), // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized by esc_url_raw(); trim() first, because esc_url_raw() would turn trailing spaces into %20.
				default                    => sanitize_text_field( wp_unslash( $_POST['acp'][ $key ] ) ),
			};
		}
		$inherited = isset( $_POST['acp_inherit'] ) && is_array( $_POST['acp_inherit'] ) ? array_map( 'sanitize_key', array_keys( array_map( 'sanitize_text_field', wp_unslash( $_POST['acp_inherit'] ) ) ) ) : array();
		$clear     = isset( $_POST['acp_clear'] ) && is_array( $_POST['acp_clear'] ) ? array_map( 'sanitize_key', array_keys( array_map( 'sanitize_text_field', wp_unslash( $_POST['acp_clear'] ) ) ) ) : array();
		// phpcs:enable
		$new      = array();
		$only_net = Settings::network_only();

		foreach ( Settings::fields() as $key => $field ) {
			// Felder mit eigenem Recht ('capability'): ohne das Recht bleibt der gespeicherte Stand (auch die Vererbung) unverändert
			if ( ! Settings::may_edit( $field ) ) {
				if ( array_key_exists( $key, $old ) ) {
					$new[ $key ] = $old[ $key ];
				}
				continue;
			}
			if ( $inherit && ( in_array( $key, $inherited, true ) || isset( $only_net[ $key ] ) ) ) {
				continue;
			}
			if ( 'secret' === $field['type'] ) {
				$raw = (string) ( $input[ $key ] ?? '' );
				if ( in_array( $key, $clear, true ) ) {
					$new[ $key ] = '';
				} elseif ( '' !== trim( $raw ) ) {
					$new[ $key ] = Settings::sanitize( $key, $raw );
				} elseif ( array_key_exists( $key, $old ) ) {
					$new[ $key ] = $old[ $key ];
				} elseif ( ! $inherit ) {
					$new[ $key ] = '';
				}
				continue;
			}
			$fallback    = match ( $field['type'] ) {
				'bool'       => '',
				'countrymap' => array(),
				default      => Settings::defaults()[ $key ],
			};
			$new[ $key ] = Settings::sanitize( $key, $input[ $key ] ?? $fallback );
		}
		return $new;
	}

	public function test_site(): void {
		$this->guard( 'affilinode_test', 'manage_options' );
		$this->run_test( Settings::all(), false );
		$this->back( 'tested', false );
	}

	public function test_network(): void {
		$this->guard( 'affilinode_test', 'manage_network_options' );
		$this->run_test( Settings::network(), true );
		$this->back( 'tested', true );
	}

	/** Testmail der Preisalarme an die Adresse des angemeldeten Benutzers – über den eingestellten Weg (#119). */
	public function alertmail_site(): void {
		$this->guard( 'affilinode_alertmail', 'manage_options' );
		$user   = wp_get_current_user();
		$result = AlertMail::test( (string) $user->user_email );
		AlertMail::status( true );
		$this->push_notice( false, $result['ok'], $result['message'] );
		$this->back( 'tested', false );
	}

	/** Reiter „Preisalarme“: gewählter Weg im Konto, Datenschutzhinweis, Testmail (#119). */
	private function alert_mail_status(): void {
		echo '<h3>' . esc_html__( 'Sending status', 'affilinode' ) . '</h3>';
		if ( ! PriceAlerts::enabled() ) {
			echo '<p class="description">' . esc_html__( 'Price alerts are currently switched off (Amazon policy or filter affilinode_price_alerts).', 'affilinode' ) . '</p>';
		}
		if ( ! empty( Settings::get( 'stock_alerts' ) ) && ! PriceAlerts::stock_enabled() ) {
			echo '<p class="description">' . esc_html__( 'Back-in-stock notifications are switched on but currently inactive (Amazon policy or filter affilinode_stock_alerts).', 'affilinode' ) . '</p>';
		}
		if ( AlertMail::AFFILINODE === AlertMail::route() ) {
			echo '<p>' . esc_html( AlertMail::describe( AlertMail::status() ) ) . '</p>';
		} else {
			echo '<p>' . esc_html__( 'Emails are sent by WordPress (wp_mail) – with the sender and SMTP settings of this site.', 'affilinode' ) . '</p>';
		}
		echo '<p class="description">' . esc_html__( 'Privacy: the suggested text for your privacy policy (Settings → Privacy) follows the chosen route – with affilinode it names affilinode as processor.', 'affilinode' ) . '</p>';
		printf(
			'<p><button type="submit" class="button" form="%1$s">%2$s</button></p>',
			esc_attr( self::ALERT_MAIL_FORM ),
			esc_html__( 'Send test email to me', 'affilinode' )
		);
		echo '<p class="description">' . esc_html__( 'Uses the saved setting – save changes first.', 'affilinode' ) . '</p>';
	}

	public function flush_site(): void {
		$this->guard( 'affilinode_flush', 'manage_options' );
		update_option( Settings::CACHE_GEN, (int) get_option( Settings::CACHE_GEN, 0 ) + 1, true );
		$this->back( 'flushed', false );
	}

	public function flush_network(): void {
		$this->guard( 'affilinode_flush', 'manage_network_options' );
		update_site_option( Settings::CACHE_GEN, (int) get_site_option( Settings::CACHE_GEN, 0 ) + 1 );
		$this->back( 'flushed', true );
	}

	public function geodb_site(): void {
		$this->guard( 'affilinode_geodb', is_multisite() ? 'manage_network_options' : 'manage_options' );
		$this->run_geodb( false );
	}

	public function geodb_network(): void {
		$this->guard( 'affilinode_geodb', 'manage_network_options' );
		$this->run_geodb( true );
	}

	private function run_geodb( bool $network ): void {
		$result = Geo::update();
		$this->push_notice(
			$network,
			true === $result,
			true === $result ? __( 'MaxMind database updated.', 'affilinode' ) : (string) $result
		);
		$this->back( 'tested', $network );
	}

	/**
	 * @param array<string, mixed> $settings Einstellungen des Kontexts.
	 */
	private function run_test( array $settings, bool $network ): void {
		if ( Settings::api_key_unreadable( $settings ) ) {
			$this->push_notice( $network, false, self::unreadable_key_message() );
			return;
		}
		$response = ( new Client( Settings::api_key( $settings ), 10 ) )->me();
		if ( $response['ok'] ) {
			// Plan, policies and “Made with affilinode” (#168) fresh from the API on the next request
			Policy::forget();
			$tenant    = (string) ( $response['data']['tenant']['name'] ?? '?' );
			$principal = $response['data']['principal'] ?? array();
			$site      = 'site' === ( $principal['type'] ?? '' )
				/* translators: 1: site name, 2: country, 3: locale */
				? sprintf( __( 'Site “%1$s” (default: %2$s, %3$s)', 'affilinode' ), $principal['name'] ?? '?', $principal['defaultCountry'] ?? '?', $principal['defaultLocale'] ?? '?' )
				/* translators: %s: name of the API client */
				: sprintf( __( 'API client “%s”', 'affilinode' ), $principal['name'] ?? '?' );
			/* translators: 1: account, 2: site description */
			$message = sprintf( __( 'Connection successful. Account: %1$s · %2$s', 'affilinode' ), $tenant, $site );
		} else {
			/* translators: %s: error message */
			$message = sprintf( __( 'Connection failed: %s', 'affilinode' ), (string) $response['error'] );
		}
		if ( ! empty( $settings['demo_mode'] ) ) {
			$message .= ' ' . __( 'Note: demo mode is active, the front end shows sample data.', 'affilinode' );
		}
		$this->push_notice( $network, $response['ok'], $message );
	}

	private function push_notice( bool $network, bool $ok, string $message ): void {
		$payload = array(
			'ok'      => $ok,
			'message' => $message,
		);
		$key     = 'affilinode_test_' . get_current_user_id();
		$network ? set_site_transient( $key, $payload, 120 ) : set_transient( $key, $payload, 120 );
	}

	private function pull_notice( bool $network ): ?array {
		$key    = 'affilinode_test_' . get_current_user_id();
		$result = $network ? get_site_transient( $key ) : get_transient( $key );
		if ( ! is_array( $result ) ) {
			return null;
		}
		$network ? delete_site_transient( $key ) : delete_transient( $key );
		return $result;
	}

	private function guard( string $nonce, string $capability ): void {
		if ( ! current_user_can( $capability ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'affilinode' ), 403 );
		}
		check_admin_referer( $nonce );
	}

	private function back( string $flag, bool $network ): void {
		// Seit 0.6.0 liegen die Einstellungen im eigenen Menü (admin.php), auch im Netzwerk-Admin. Die alte
		// Adresse settings.php?page=… gibt es dort nicht mehr – WordPress meldet dann „keine Berechtigung“.
		$url = $network ? network_admin_url( 'admin.php?page=' . self::SLUG ) : admin_url( 'admin.php?page=' . self::SLUG );
		wp_safe_redirect( add_query_arg( $flag, '1', $url ) );
		exit;
	}
}
