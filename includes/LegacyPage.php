<?php
/**
 * Admin-Seite „Alte Shortcodes und Blöcke“ (#147) und der Hinweis auf alte Namen aus der affiliate-central-Zeit.
 *
 * - Seite unter affilinode (gleich hinter „Umzug“), nur für Administratoren (manage_options) und nur, solange es etwas
 *   zu tun oder nachzulesen gibt (Fundstellen, alte Hooks, Protokoll, laufender Durchlauf): Anzahl und Liste der
 *   Beiträge und Widgets mit `[ac_…]`-Shortcodes bzw. `affiliate-central/…`-Blöcken, Knopf „Alle umschreiben“, die
 *   alten Hook-Namen mit Callbacks, das Protokoll mit „Alles rückgängig machen“ und „Rückgängig“ je Beitrag.
 * - Umschreiben nur auf Klick: Legacy::start() über admin-post.php, danach Schübe per WP-Cron und – solange die Seite
 *   offen ist – per AJAX (wp_ajax_affilinode_legacy_step), damit es auch ohne laufendes WP-Cron vorangeht.
 * - Hinweis (admin_notices, wegklickbar) nur auf den affilinode-Seiten, solange alte Shortcodes,
 *   Blöcke oder Hook-Namen im Einsatz sind – mit dem Termin der Entfernung (Legacy::REMOVAL).
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class LegacyPage {

	public const SLUG   = 'affilinode-legacy';
	public const ACTION = 'affilinode_legacy';
	public const AJAX   = 'affilinode_legacy_step';

	/** Ergebnis einer Aktion für die nächste Anzeige (Transient je Benutzer). */
	private const FLASH = 'affilinode_legacy_flash_';

	public static function register_hooks(): void {
		if ( ! is_admin() ) {
			return;
		}
		add_action( 'admin_menu', array( self::class, 'menu' ), 20 );
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'handle' ) );
		add_action( 'wp_ajax_' . self::AJAX, array( self::class, 'ajax_step' ) );
		add_action( 'admin_notices', array( self::class, 'notice' ) );
	}

	public static function menu(): void {
		if ( ! current_user_can( 'manage_options' ) || ! self::relevant() ) {
			return;
		}
		Menu::submenu(
			self::SLUG,
			__( 'Old shortcodes and blocks', 'affilinode' ),
			__( 'Old shortcodes', 'affilinode' ),
			'manage_options',
			array( self::class, 'page' ),
			Menu::ORDER['legacy']
		);
	}

	/** Gibt es etwas zu tun oder nachzulesen? Sonst erscheint die Seite nicht im Menü. */
	public static function relevant(): bool {
		$usage = Legacy::usage();
		return $usage['posts'] + $usage['widgets'] > 0 || $usage['hooks'] || Legacy::entries() || Legacy::state()['running'];
	}

	/** Adresse der Seite. */
	public static function url(): string {
		return admin_url( 'admin.php?page=' . self::SLUG );
	}

	// ─── Hinweis ─────────────────────────────────────────────────────────────

	/** Hinweis auf alte Namen (Dashboard, Plugins, affilinode-Seiten außer dieser). */
	public static function notice(): void {
		if ( ! current_user_can( 'manage_options' ) || ! function_exists( 'get_current_screen' ) ) {
			return;
		}
		$screen = get_current_screen();
		$id     = is_object( $screen ) ? (string) $screen->id : '';
		// Nur auf den Seiten des Plugins (nie auf dem Dashboard oder fremden Seiten), nicht auf der Seite selbst
		if ( str_contains( $id, self::SLUG ) || ! Menu::on_plugin_screen() ) {
			return;
		}
		$text = self::notice_text( Legacy::usage() );
		if ( '' === $text ) {
			return;
		}
		?>
		<div class="notice notice-warning is-dismissible">
			<p>
				<strong><?php esc_html_e( 'affilinode', 'affilinode' ); ?>:</strong>
				<?php echo esc_html( $text ); ?>
				<a href="<?php echo esc_url( self::url() ); ?>"><?php esc_html_e( 'Rewrite old shortcodes and blocks', 'affilinode' ); ?></a>
			</p>
		</div>
		<?php
	}

	/**
	 * Text des Hinweises; '' = nichts mehr im Einsatz.
	 *
	 * @param array{posts: int, widgets: int, hooks: string[]} $usage Legacy::usage().
	 */
	public static function notice_text( array $usage ): string {
		$items = (int) $usage['posts'] + (int) $usage['widgets'];
		$hooks = (array) $usage['hooks'];
		if ( 0 === $items && ! $hooks ) {
			return '';
		}
		$parts = array();
		if ( $items > 0 ) {
			/* translators: %s: number of posts and widgets */
			$parts[] = sprintf( _n( '%s post or widget still uses the old [ac_…] shortcodes or affiliate-central blocks.', '%s posts or widgets still use the old [ac_…] shortcodes or affiliate-central blocks.', $items, 'affilinode' ), number_format_i18n( $items ) );
		}
		if ( $hooks ) {
			/* translators: %s: list of hook names */
			$parts[] = sprintf( __( 'Your theme or a plugin still uses old hook names: %s.', 'affilinode' ), implode( ', ', $hooks ) );
		}
		/* translators: %s: version number */
		$parts[] = sprintf( __( 'Support for the old names will be removed with version %s.', 'affilinode' ), Legacy::REMOVAL );
		return implode( ' ', $parts );
	}

	// ─── Aktionen ────────────────────────────────────────────────────────────

	/** Knöpfe der Seite: rewrite, undo, stop, undo_post, refresh. */
	public static function handle(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'affilinode' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::ACTION );
		$do = isset( $_POST['do'] ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : '';
		switch ( $do ) {
			case 'rewrite':
			case 'undo':
				Legacy::start( $do );
				break;
			case 'stop':
				Legacy::stop();
				break;
			case 'undo_post':
				$post_id = isset( $_POST['post'] ) ? absint( wp_unslash( $_POST['post'] ) ) : 0;
				$result  = current_user_can( 'edit_post', $post_id ) ? Legacy::undo_post( $post_id ) : array(
					'ok'      => false,
					'count'   => 0,
					'message' => __( 'This post cannot be edited.', 'affilinode' ),
				);
				if ( $result['ok'] ) {
					Legacy::log(
						array(
							'at'      => time(),
							'mode'    => 'undo',
							'user'    => (int) get_current_user_id(),
							'posts'   => 1,
							'places'  => (int) $result['count'],
							'widgets' => 0,
							'failed'  => 0,
							'ids'     => array( $post_id ),
						)
					);
					delete_transient( Legacy::USAGE );
				}
				self::flash( $result['ok'] ? __( 'The post was restored.', 'affilinode' ) : (string) ( $result['message'] ?? '' ), (bool) $result['ok'] );
				break;
			case 'refresh':
				Legacy::usage( true );
				break;
		}
		wp_safe_redirect( self::url() );
		exit;
	}

	/** Nächster Schub, solange die Seite offen ist. */
	public static function ajax_step(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'affilinode' ) ), 403 );
		}
		if ( false === check_ajax_referer( self::ACTION, 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Session expired. Please reload the page.', 'affilinode' ) ), 403 );
		}
		$state = Legacy::step();
		wp_send_json_success(
			array(
				'running' => (bool) $state['running'],
				'text'    => self::progress_text( $state ),
			)
		);
	}

	/**
	 * Meldung für die nächste Anzeige der Seite merken.
	 */
	private static function flash( string $message, bool $ok ): void {
		set_transient(
			self::FLASH . (int) get_current_user_id(),
			array(
				'message' => $message,
				'ok'      => $ok,
			),
			MINUTE_IN_SECONDS * 5
		);
	}

	/**
	 * Fortschritt als Text.
	 *
	 * @param array<string, mixed> $state Legacy::state().
	 */
	public static function progress_text( array $state ): string {
		$done  = number_format_i18n( (int) $state['processed'] );
		$total = number_format_i18n( max( (int) $state['total'], (int) $state['processed'] ) );
		return 'undo' === $state['mode']
			/* translators: 1: posts done, 2: posts in total */
			? sprintf( __( 'Restoring: %1$s of %2$s posts – continues in the background.', 'affilinode' ), $done, $total )
			/* translators: 1: posts done, 2: posts in total */
			: sprintf( __( 'Rewriting: %1$s of %2$s posts – continues in the background.', 'affilinode' ), $done, $total );
	}

	// ─── Seite ───────────────────────────────────────────────────────────────

	public static function page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'affilinode' ), 403 );
		}
		$state = Legacy::state();
		$usage = Legacy::usage();
		$flash = get_transient( self::FLASH . (int) get_current_user_id() );
		if ( is_array( $flash ) ) {
			delete_transient( self::FLASH . (int) get_current_user_id() );
		}
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Old shortcodes and blocks', 'affilinode' ); ?></h1>
			<p>
				<?php
				/* translators: %s: version number */
				echo esc_html( sprintf( __( 'Up to version 0.29 the plugin was called “affiliate-central”: the shortcodes were named [ac_product], [ac_list] and so on, the blocks affiliate-central/…, and hooks for developers affiliate_central_…. These old names still work, but support for them will be removed with version %s.', 'affilinode' ), Legacy::REMOVAL ) );
				?>
			</p>
			<p><?php esc_html_e( 'Rewriting only changes the names – [ac_product id="…"] becomes [affilinode_product id="…"], affiliate-central/product becomes affilinode/product; all attributes stay as they are. Posts, pages, reusable blocks, theme templates and text, HTML and block widgets are included. A revision is saved before each post is changed, and every change can be undone as long as the post was not edited afterwards. Nothing happens until you click the button.', 'affilinode' ); ?></p>
			<?php if ( is_array( $flash ) && '' !== (string) ( $flash['message'] ?? '' ) ) : ?>
				<div class="notice is-dismissible <?php echo ! empty( $flash['ok'] ) ? 'notice-success' : 'notice-error'; ?> inline"><p><?php echo esc_html( (string) $flash['message'] ); ?></p></div>
			<?php endif; ?>

			<?php if ( $state['running'] ) : ?>
				<p id="acp-legacy-progress" aria-live="polite"><?php echo esc_html( self::progress_text( $state ) ); ?></p>
				<?php self::button( 'stop', __( 'Stop', 'affilinode' ) ); ?>
				<?php self::poll_script(); ?>
			<?php else : ?>
				<?php self::print_found( $usage ); ?>
			<?php endif; ?>

			<h2><?php esc_html_e( 'Hooks for developers', 'affilinode' ); ?></h2>
			<?php if ( $usage['hooks'] ) : ?>
				<p>
					<?php
					/* translators: %s: version number */
					echo esc_html( sprintf( __( 'Your theme or another plugin still adds callbacks to these old hook names. They keep running until version %s; please rename them in the code (affiliate_central_… → affilinode_…, same arguments):', 'affilinode' ), Legacy::REMOVAL ) );
					?>
				</p>
				<ul class="ul-disc">
					<?php foreach ( $usage['hooks'] as $hook ) : ?>
						<li><code><?php echo esc_html( $hook ); ?></code> → <code><?php echo esc_html( 'affilinode_' . substr( $hook, strlen( Hooks::LEGACY_PREFIX ) ) ); ?></code></li>
					<?php endforeach; ?>
				</ul>
			<?php else : ?>
				<p><?php esc_html_e( 'No theme or plugin uses the old hook names.', 'affilinode' ); ?></p>
			<?php endif; ?>

			<?php self::print_log( $state ); ?>
		</div>
		<?php
	}

	/**
	 * Fundstellen: Anzahl, Liste, Knopf.
	 *
	 * @param array{posts: int, widgets: int, hooks: string[], at: int} $usage Legacy::usage().
	 */
	private static function print_found( array $usage ): void {
		$posts   = Legacy::list_posts( 'rewrite' );
		$widgets = Legacy::widgets();
		?>
		<h2><?php esc_html_e( 'Posts and widgets with old names', 'affilinode' ); ?></h2>
		<?php if ( ! $posts && ! $widgets ) : ?>
			<p><?php esc_html_e( 'No post, page, reusable block or widget uses the old shortcodes or blocks any more.', 'affilinode' ); ?></p>
			<?php
			if ( $usage['posts'] + $usage['widgets'] > 0 ) {
				self::button( 'refresh', __( 'Count again', 'affilinode' ), 'button-secondary' );
			}
			return;
		endif;
		?>
		<p>
			<?php
			/* translators: 1: number of posts, 2: number of widgets */
			echo esc_html( sprintf( __( 'Found: %1$s posts and %2$s widgets.', 'affilinode' ), number_format_i18n( count( $posts ) ) . ( count( $posts ) >= Legacy::LIST_MAX ? '+' : '' ), number_format_i18n( count( $widgets ) ) ) );
			?>
		</p>
		<?php if ( $posts ) : ?>
			<table class="widefat striped">
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'Title', 'affilinode' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Type', 'affilinode' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Status', 'affilinode' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Shortcodes', 'affilinode' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Blocks', 'affilinode' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $posts as $row ) : ?>
						<tr>
							<td><?php self::print_title( $row ); ?></td>
							<td><?php echo esc_html( $row['type'] ); ?></td>
							<td><?php echo esc_html( $row['status'] ); ?></td>
							<td><?php echo esc_html( number_format_i18n( $row['shortcodes'] ) ); ?></td>
							<td><?php echo esc_html( number_format_i18n( $row['blocks'] ) ); ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
			<?php if ( count( $posts ) >= Legacy::LIST_MAX ) : ?>
				<p class="description">
					<?php
					/* translators: %s: number of posts shown */
					echo esc_html( sprintf( __( 'Only the first %s posts are listed; “Rewrite all” includes every post.', 'affilinode' ), number_format_i18n( Legacy::LIST_MAX ) ) );
					?>
				</p>
			<?php endif; ?>
		<?php endif; ?>
		<?php if ( $widgets ) : ?>
			<p>
				<?php
				/* translators: %s: list of widgets, e.g. widget_text #2 */
				echo esc_html( sprintf( __( 'Widgets: %s', 'affilinode' ), implode( ', ', array_map( static fn( array $w ): string => $w['option'] . ' #' . $w['key'], $widgets ) ) ) );
				?>
			</p>
		<?php endif; ?>
		<?php
		self::button( 'rewrite', __( 'Rewrite all', 'affilinode' ), 'button-primary', __( 'Rewrite all old shortcodes and blocks now? A revision is saved before each post is changed.', 'affilinode' ) );
	}

	/**
	 * Protokoll, umgeschriebene Beiträge und „Rückgängig“.
	 *
	 * @param array<string, mixed> $state Legacy::state().
	 */
	private static function print_log( array $state ): void {
		$entries = Legacy::entries();
		if ( ! $entries ) {
			return;
		}
		$format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		?>
		<h2><?php esc_html_e( 'Log', 'affilinode' ); ?></h2>
		<table class="widefat striped">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Date', 'affilinode' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Action', 'affilinode' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Posts', 'affilinode' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Places', 'affilinode' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Widgets', 'affilinode' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Failed', 'affilinode' ); ?></th>
					<th scope="col"><?php esc_html_e( 'By', 'affilinode' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $entries as $entry ) : ?>
					<?php $user = (int) ( $entry['user'] ?? 0 ) > 0 ? get_userdata( (int) $entry['user'] ) : false; ?>
					<tr>
						<td><?php echo esc_html( wp_date( $format, (int) ( $entry['at'] ?? 0 ) ) ); ?></td>
						<td><?php echo esc_html( 'undo' === ( $entry['mode'] ?? '' ) ? __( 'Undone', 'affilinode' ) : __( 'Rewritten', 'affilinode' ) ); ?></td>
						<td><?php echo esc_html( number_format_i18n( (int) ( $entry['posts'] ?? 0 ) ) ); ?></td>
						<td><?php echo esc_html( number_format_i18n( (int) ( $entry['places'] ?? 0 ) ) ); ?></td>
						<td><?php echo esc_html( number_format_i18n( (int) ( $entry['widgets'] ?? 0 ) ) ); ?></td>
						<td><?php echo esc_html( number_format_i18n( (int) ( $entry['failed'] ?? 0 ) ) ); ?></td>
						<td><?php echo esc_html( $user instanceof \WP_User ? $user->display_name : __( 'WP-CLI or scheduled task', 'affilinode' ) ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php if ( ! $state['running'] && $state['errors'] ) : ?>
			<p><?php esc_html_e( 'Not changed in the last run:', 'affilinode' ); ?></p>
			<ul class="ul-disc">
				<?php foreach ( $state['errors'] as $error ) : ?>
					<li>#<?php echo esc_html( (string) (int) $error['id'] ); ?>: <?php echo esc_html( (string) $error['message'] ); ?></li>
				<?php endforeach; ?>
			</ul>
		<?php endif; ?>
		<?php
		if ( $state['running'] ) {
			return;
		}
		$converted = Legacy::list_posts( 'undo' );
		if ( $converted ) :
			?>
			<h3><?php esc_html_e( 'Rewritten posts', 'affilinode' ); ?></h3>
			<table class="widefat striped">
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'Title', 'affilinode' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Date', 'affilinode' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Places', 'affilinode' ); ?></th>
						<th scope="col"><span class="screen-reader-text"><?php esc_html_e( 'Action', 'affilinode' ); ?></span></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $converted as $row ) : ?>
						<tr>
							<td><?php self::print_title( $row ); ?></td>
							<td><?php echo esc_html( wp_date( $format, $row['at'] ) ); ?></td>
							<td><?php echo esc_html( number_format_i18n( $row['shortcodes'] ) ); ?></td>
							<td>
								<?php
								if ( $row['undo'] ) {
									self::button( 'undo_post', __( 'Undo', 'affilinode' ), 'button-link', '', $row['id'] );
								} else {
									esc_html_e( 'Edited since – use “Revisions” in the editor.', 'affilinode' );
								}
								?>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
			<?php
		endif;
		if ( Legacy::can_undo() ) {
			self::button( 'undo', __( 'Undo all rewrites', 'affilinode' ), 'button-secondary', __( 'Restore all rewritten posts and widgets that were not edited since?', 'affilinode' ) );
		}
	}

	/**
	 * Titel mit Link zum Bearbeiten.
	 *
	 * @param array{title: string, edit: string} $row Zeile aus Legacy::list_posts().
	 */
	private static function print_title( array $row ): void {
		if ( '' !== $row['edit'] ) {
			echo '<a href="' . esc_url( $row['edit'] ) . '">' . esc_html( $row['title'] ) . '</a>';
			return;
		}
		echo esc_html( $row['title'] );
	}

	/**
	 * Knopf als eigenes kleines Formular (admin-post.php).
	 *
	 * @param string $confirm Rückfrage vor dem Absenden ('' = keine).
	 */
	private static function button( string $do, string $label, string $class = 'button-secondary', string $confirm = '', int $post_id = 0 ): void {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block;margin:0 .5em .5em 0"<?php echo '' !== $confirm ? ' data-acp-confirm="' . esc_attr( $confirm ) . '"' : ''; ?>>
			<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>">
			<input type="hidden" name="do" value="<?php echo esc_attr( $do ); ?>">
			<?php if ( $post_id > 0 ) : ?>
				<input type="hidden" name="post" value="<?php echo esc_attr( (string) $post_id ); ?>">
			<?php endif; ?>
			<?php wp_nonce_field( self::ACTION ); ?>
			<button type="submit" class="button <?php echo esc_attr( $class ); ?>"><?php echo esc_html( $label ); ?></button>
		</form>
		<?php
		self::confirm_script();
	}

	/** Rückfrage vor dem Absenden: Formulare mit data-acp-confirm fragen nach (einmal je Seite, gilt für alle Knöpfe). */
	private static function confirm_script(): void {
		static $printed = false;
		if ( $printed ) {
			return;
		}
		$printed = true;
		wp_print_inline_script_tag( 'document.addEventListener("submit",function(e){var f=e.target;if(f&&f.matches&&f.matches("form[data-acp-confirm]")&&!window.confirm(f.getAttribute("data-acp-confirm"))){e.preventDefault();}});' );
	}

	/** Solange die Seite offen ist: Schub für Schub per AJAX, am Ende neu laden. */
	private static function poll_script(): void {
		$config = array(
			'url'    => admin_url( 'admin-ajax.php' ),
			'action' => self::AJAX,
			'nonce'  => wp_create_nonce( self::ACTION ),
		);
		$js     = '(function(c){var el=document.getElementById("acp-legacy-progress");if(!el){return;}'
			. 'function tick(){var body=new URLSearchParams();body.append("action",c.action);body.append("nonce",c.nonce);'
			. 'fetch(c.url,{method:"POST",credentials:"same-origin",body:body}).then(function(r){return r.json();}).then(function(res){'
			. 'if(!res||!res.success){setTimeout(tick,5000);return;}el.textContent=res.data.text;'
			. 'if(res.data.running){setTimeout(tick,500);}else{window.location.reload();}'
			. '}).catch(function(){setTimeout(tick,5000);});}tick();})(' . wp_json_encode( $config ) . ');';
		wp_print_inline_script_tag( $js );
	}
}
