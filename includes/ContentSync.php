<?php
/**
 * Beiträge für „Passend zum Inhalt“ an affilinode übermitteln (Inhalte per API, seit 0.34.0).
 *
 * Mit der Einstellung „Beiträge für ‚Passend zum Inhalt‘ an affilinode übermitteln“ (Standard aus) schickt das
 * Plugin Titel, Adresse und Text (ohne HTML und Shortcodes, gekürzt) öffentlicher Beiträge an `POST /v1/content`:
 *
 * - beim Veröffentlichen und Aktualisieren – gesammelt und gebündelt per WP-Cron (höchstens 50 je Aufruf),
 * - beim Löschen, Zurückziehen (Entwurf, privat) oder Schützen per Passwort als „deleted“,
 * - einmalig für alle vorhandenen Beiträge per Knopf („Alle Beiträge jetzt übermitteln“), in Häppchen im
 *   Hintergrund mit Fortschritt.
 *
 * affilinode analysiert jede Fassung genau einmal (mit Contextual Ads+ per eigenem Sprachmodell); das
 * Kontext-Skript und [affilinode_context] fragen danach nur noch mit der Adresse. Produktseiten des Plugins
 * (affilinode_product) und Anhänge werden nie übermittelt. Im Multisite läuft alles je Site; die Kennung des
 * Beitrags enthält dann die Blog-ID, weil sich alle Sites einen API-Schlüssel teilen können.
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class ContentSync {

	/** Warteschlange: Beitrags-ID => 1 (übermitteln) bzw. 0 (als gelöscht melden). Ohne Autoload. */
	public const QUEUE = 'affilinode_content_queue';
	/** Stand: letzter Lauf, Fehler, Zähler, einmaliger Abgleich. Ohne Autoload. */
	public const STATE = 'affilinode_content_state';
	public const CRON_HOOK     = 'affilinode_content_push';
	public const BACKFILL_HOOK = 'affilinode_content_backfill';
	public const ACTION        = 'affilinode_content_backfill';
	public const LOCK          = 'affilinode_content_lock';

	/** Einträge je Aufruf (API: höchstens 50). */
	public const BATCH = 50;
	/** Gesendeter Text: affilinode speichert höchstens 12.000 Zeichen, nimmt bis 60.000 an. */
	public const TEXT_MAX = 20000;
	/** Warteschlange höchstens so groß – darüber hilft nur der einmalige Abgleich. */
	public const QUEUE_MAX = 5000;
	public const LOCK_TTL  = 300;

	/** @var object|null Gegenstelle mit push_content() wie Client – nur Tests setzen sie. */
	public static ?object $client = null;

	public static function register_hooks(): void {
		add_action( 'transition_post_status', array( self::class, 'transition' ), 10, 3 );
		add_action( 'before_delete_post', array( self::class, 'removed' ) );
		add_action( self::CRON_HOOK, array( self::class, 'push' ) );
		add_action( self::BACKFILL_HOOK, array( self::class, 'backfill_step' ) );
		if ( is_admin() ) {
			add_action( 'admin_post_' . self::ACTION, array( self::class, 'handle_backfill' ) );
		}
	}

	/** Übermitteln eingeschaltet und ein echter Zugang (nicht der Demo-Modus) hinterlegt. */
	public static function enabled(): bool {
		return (bool) Settings::get( 'content_push' ) && '' !== Settings::api_key() && ! Settings::get( 'demo_mode' );
	}

	/** Öffentliche, aufrufbare Beitragsarten außer Produktseiten und Anhängen. */
	public static function eligible_type( string $type ): bool {
		if ( '' === $type || ProductPost::TYPE === $type || 'attachment' === $type ) {
			return false;
		}
		return function_exists( 'is_post_type_viewable' ) ? (bool) is_post_type_viewable( $type ) : in_array( $type, array( 'post', 'page' ), true );
	}

	/** @return string[] */
	public static function eligible_types(): array {
		$types = function_exists( 'get_post_types' ) ? array_values( (array) get_post_types( array( 'public' => true ) ) ) : array( 'post', 'page' );
		return array_values( array_filter( $types, static fn( $type ) => self::eligible_type( (string) $type ) ) );
	}

	/**
	 * Statuswechsel eines Beitrags: veröffentlicht (auch erneut gespeichert) → übermitteln; vorher veröffentlicht,
	 * jetzt nicht mehr (Entwurf, privat, Papierkorb) → als gelöscht melden.
	 *
	 * @param string   $new  Neuer Status.
	 * @param string   $old  Alter Status.
	 * @param \WP_Post $post Beitrag.
	 */
	public static function transition( $new, $old, $post ): void {
		if ( ! self::enabled() || ! is_object( $post ) || ! self::eligible_type( (string) $post->post_type ) ) {
			return;
		}
		if ( 'publish' === $new ) {
			self::queue( (int) $post->ID, true );
		} elseif ( 'publish' === $old ) {
			self::queue( (int) $post->ID, false );
		}
	}

	/**
	 * Endgültig gelöscht.
	 *
	 * @param int $post_id Beitrag.
	 */
	public static function removed( $post_id ): void {
		$post = get_post( (int) $post_id );
		if ( self::enabled() && $post && self::eligible_type( (string) $post->post_type ) ) {
			self::queue( (int) $post_id, false );
		}
	}

	/** In die Warteschlange; der Versand folgt gebündelt eine Minute später. */
	public static function queue( int $post_id, bool $upsert ): void {
		if ( $post_id < 1 ) {
			return;
		}
		$queue = self::pending();
		unset( $queue[ $post_id ] );
		$queue[ $post_id ] = $upsert ? 1 : 0;
		if ( count( $queue ) > self::QUEUE_MAX ) {
			$queue = array_slice( $queue, -self::QUEUE_MAX, null, true );
		}
		update_option( self::QUEUE, $queue, false );
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_single_event( time() + 60, self::CRON_HOOK );
		}
	}

	/** @return array<int, int> */
	public static function pending(): array {
		$queue = get_option( self::QUEUE, array() );
		return is_array( $queue ) ? $queue : array();
	}

	// ─── Versand ─────────────────────────────────────────────────────────────────

	/** Cron: ein Bündel aus der Warteschlange senden; Rest folgt 30 s später, nach einem Fehler in 10 Minuten. */
	public static function push(): void {
		if ( ! self::enabled() ) {
			return;
		}
		if ( get_transient( self::LOCK ) ) {
			wp_schedule_single_event( time() + 60, self::CRON_HOOK );
			return;
		}
		set_transient( self::LOCK, time(), self::LOCK_TTL );
		try {
			$queue = self::pending();
			$batch = array_slice( $queue, 0, self::BATCH, true );
			if ( ! $batch ) {
				return;
			}
			$items = array();
			foreach ( $batch as $post_id => $upsert ) {
				$items[] = $upsert ? self::item( (int) $post_id ) : self::gone( (int) $post_id );
			}
			$error = self::send( $items );
			$state = self::state();
			$state['last_run'] = time();
			if ( '' !== $error ) {
				$state['last_error'] = $error;
				self::save( $state );
				wp_schedule_single_event( time() + 600, self::CRON_HOOK );
				return;
			}
			$state['last_error'] = '';
			$state['sent']       = (int) $state['sent'] + count( $items );
			self::save( $state );
			// Nur die gesendeten entfernen – was inzwischen dazukam, bleibt
			$rest = self::pending();
			foreach ( $batch as $post_id => $upsert ) {
				if ( isset( $rest[ $post_id ] ) && $rest[ $post_id ] === $upsert ) {
					unset( $rest[ $post_id ] );
				}
			}
			update_option( self::QUEUE, $rest, false );
			if ( $rest && ! wp_next_scheduled( self::CRON_HOOK ) ) {
				wp_schedule_single_event( time() + 30, self::CRON_HOOK );
			}
		} finally {
			delete_transient( self::LOCK );
		}
	}

	/**
	 * @param array<int, array<string, mixed>> $items Einträge.
	 * @return string Fehlermeldung oder ''.
	 */
	private static function send( array $items ): string {
		$client   = self::$client ?? new Client( Settings::api_key(), 20 );
		$response = $client->push_content( $items );
		if ( ! empty( $response['ok'] ) ) {
			return '';
		}
		return '' !== (string) ( $response['error'] ?? '' ) ? (string) $response['error'] : __( 'The request failed.', 'affilinode' );
	}

	/** Kennung des Beitrags bei affilinode (Multisite: mit Blog-ID). */
	public static function external_id( int $post_id ): string {
		$blog = function_exists( 'is_multisite' ) && is_multisite() && function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 0;
		return $blog > 0 ? $blog . ':' . $post_id : (string) $post_id;
	}

	/** @return array<string, mixed> */
	public static function gone( int $post_id ): array {
		return array(
			'externalId' => self::external_id( $post_id ),
			'deleted'    => true,
		);
	}

	/**
	 * Ein Beitrag als Eintrag: Titel, Adresse, Text ohne HTML und Shortcodes. Nicht (mehr) öffentlich → gelöscht.
	 *
	 * @return array<string, mixed>
	 */
	public static function item( int $post_id ): array {
		$post = get_post( $post_id );
		if ( ! $post || 'publish' !== $post->post_status || '' !== (string) $post->post_password || ! self::eligible_type( (string) $post->post_type ) ) {
			return self::gone( $post_id );
		}
		$url = (string) get_permalink( $post );
		if ( '' === $url ) {
			return self::gone( $post_id );
		}
		$content = (string) $post->post_content;
		if ( function_exists( 'strip_shortcodes' ) ) {
			$content = strip_shortcodes( $content );
		}
		// Blöcke und Absätze als Zeilen, damit Wörter nicht zusammenkleben
		$content = (string) preg_replace( '#</(p|div|li|h[1-6]|blockquote|tr)>|<br\s*/?>#i', "$0\n", $content );
		$text    = html_entity_decode( wp_strip_all_tags( $content ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$lines   = array();
		foreach ( explode( "\n", $text ) as $line ) {
			$line = trim( (string) preg_replace( '/[\s\x{00A0}]+/u', ' ', $line ) );
			if ( '' !== $line ) {
				$lines[] = $line;
			}
		}
		return array(
			'externalId'  => self::external_id( $post_id ),
			'url'         => $url,
			'title'       => html_entity_decode( wp_strip_all_tags( (string) get_the_title( $post ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
			'text'        => mb_substr( implode( "\n", $lines ), 0, self::TEXT_MAX ),
			'publishedAt' => self::iso( (string) $post->post_date_gmt ),
			'updatedAt'   => self::iso( (string) $post->post_modified_gmt ),
			'deleted'     => false,
		);
	}

	private static function iso( string $gmt ): ?string {
		if ( '' === $gmt || str_starts_with( $gmt, '0000-00-00' ) ) {
			return null;
		}
		$time = strtotime( $gmt . ' UTC' );
		return false === $time ? null : gmdate( 'Y-m-d\TH:i:s\Z', $time );
	}

	// ─── Einmaliger Abgleich aller Beiträge ─────────────────────────────────────

	/** @return array<string, mixed> */
	public static function defaults(): array {
		return array(
			'last_run'   => 0,
			'last_error' => '',
			'sent'       => 0,
			'backfill'   => array(
				'running' => false,
				'after'   => 0,
				'sent'    => 0,
				'total'   => 0,
				'started' => 0,
				'done'    => 0,
			),
		);
	}

	/** @return array<string, mixed> */
	public static function state(): array {
		$stored = get_option( self::STATE, array() );
		$state  = array_merge( self::defaults(), is_array( $stored ) ? array_intersect_key( $stored, self::defaults() ) : array() );
		$state['backfill'] = array_merge( self::defaults()['backfill'], (array) $state['backfill'] );
		return $state;
	}

	/** @param array<string, mixed> $state Stand. */
	private static function save( array $state ): void {
		update_option( self::STATE, array_intersect_key( $state, self::defaults() ), false );
	}

	/**
	 * IDs veröffentlichter Beiträge ohne Passwort nach `$after`, aufsteigend.
	 *
	 * @return int[]
	 */
	public static function published_after( int $after, int $limit ): array {
		global $wpdb;
		$types = self::eligible_types();
		if ( ! $types ) {
			return array();
		}
		$in = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Platzhalter für die Typen
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_password = '' AND post_type IN ($in) AND ID > %d ORDER BY ID ASC LIMIT %d", array_merge( $types, array( $after, $limit ) ) ) );
		return array_map( 'intval', (array) $ids );
	}

	public static function count_published(): int {
		global $wpdb;
		$types = self::eligible_types();
		if ( ! $types ) {
			return 0;
		}
		$in = implode( ',', array_fill( 0, count( $types ), '%s' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Platzhalter für die Typen
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_password = '' AND post_type IN ($in)", $types ) );
	}

	/** Abgleich beginnen (Knopf): Zähler auf null, erster Schritt sofort. */
	public static function start_backfill(): array {
		$state             = self::state();
		$state['backfill'] = array(
			'running' => true,
			'after'   => 0,
			'sent'    => 0,
			'total'   => self::count_published(),
			'started' => time(),
			'done'    => 0,
		);
		self::save( $state );
		return self::backfill_step();
	}

	/**
	 * Ein Häppchen des Abgleichs: die nächsten 50 Beiträge senden. Weiter in 5 s, bis alle durch sind; nach einem
	 * Fehler in 10 Minuten noch einmal ab derselben Stelle.
	 *
	 * @return array<string, mixed> Stand danach.
	 */
	public static function backfill_step(): array {
		$state = self::state();
		$run   = $state['backfill'];
		if ( empty( $run['running'] ) || ! self::enabled() ) {
			return $state;
		}
		$ids = self::published_after( (int) $run['after'], self::BATCH );
		if ( $ids ) {
			$error = self::send( array_map( array( self::class, 'item' ), $ids ) );
			$state['last_run'] = time();
			if ( '' !== $error ) {
				$state['last_error'] = $error;
				self::save( $state );
				wp_schedule_single_event( time() + 600, self::BACKFILL_HOOK );
				return $state;
			}
			$state['last_error'] = '';
			$run['after']        = max( $ids );
			$run['sent']         = (int) $run['sent'] + count( $ids );
		}
		if ( count( $ids ) < self::BATCH ) {
			$run['running'] = false;
			$run['done']    = time();
		} elseif ( ! wp_next_scheduled( self::BACKFILL_HOOK ) ) {
			wp_schedule_single_event( time() + 5, self::BACKFILL_HOOK );
		}
		$state['backfill'] = $run;
		self::save( $state );
		return $state;
	}

	// ─── Admin ───────────────────────────────────────────────────────────────────

	public static function handle_backfill(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'affilinode' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::ACTION );
		if ( self::enabled() ) {
			self::start_backfill();
		}
		wp_safe_redirect( admin_url( 'admin.php?page=' . Admin::SLUG ) . '#acp-sec-content' );
		exit;
	}

	/**
	 * Stand in den Einstellungen (Abschnitt „Passend zum Inhalt“).
	 *
	 * @param string $form Formular des Knopfs (id), außerhalb des Einstellungsformulars.
	 */
	public static function print_status( string $form ): void {
		$state  = self::state();
		$run    = $state['backfill'];
		$format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		?>
		<div class="acp-sync">
			<p class="description">
				<?php
				if ( ! self::enabled() ) {
					esc_html_e( 'Switch on “Send posts to affilinode” and save to use this.', 'affilinode' );
				} else {
					/* translators: %s: number of posts waiting */
					echo esc_html( sprintf( __( 'Waiting to be sent: %s', 'affilinode' ), number_format_i18n( count( self::pending() ) ) ) );
					if ( (int) $state['last_run'] > 0 ) {
						echo '<br>';
						/* translators: 1: date and time, 2: number of posts sent so far */
						echo esc_html( sprintf( __( 'Last transfer: %1$s – %2$s posts sent so far.', 'affilinode' ), wp_date( $format, (int) $state['last_run'] ), number_format_i18n( (int) $state['sent'] + (int) $run['sent'] ) ) );
					}
					if ( ! empty( $run['running'] ) ) {
						echo '<br>';
						/* translators: 1: posts sent, 2: posts in total */
						echo esc_html( sprintf( __( 'Sending all posts: %1$s of %2$s – continues in the background.', 'affilinode' ), number_format_i18n( (int) $run['sent'] ), number_format_i18n( (int) $run['total'] ) ) );
					} elseif ( (int) $run['done'] > 0 ) {
						echo '<br>';
						/* translators: 1: number of posts, 2: date and time */
						echo esc_html( sprintf( __( 'All %1$s posts sent on %2$s.', 'affilinode' ), number_format_i18n( (int) $run['sent'] ), wp_date( $format, (int) $run['done'] ) ) );
					}
					if ( '' !== (string) $state['last_error'] ) {
						/* translators: %s: error message */
						echo '<br><strong>' . esc_html( sprintf( __( 'Last error: %s', 'affilinode' ), (string) $state['last_error'] ) ) . '</strong>';
					}
				}
				?>
			</p>
			<?php if ( self::enabled() ) : ?>
				<p><button type="submit" class="button" form="<?php echo esc_attr( $form ); ?>"><?php esc_html_e( 'Send all posts now', 'affilinode' ); ?></button></p>
			<?php endif; ?>
		</div>
		<?php
	}

	/** Eigenes Formular für den Knopf – außerhalb des Einstellungsformulars. */
	public static function print_form( string $id ): void {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="<?php echo esc_attr( $id ); ?>" hidden>
			<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>">
			<?php wp_nonce_field( self::ACTION, '_wpnonce', true ); ?>
		</form>
		<?php
	}
}
