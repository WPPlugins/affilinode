<?php
/**
 * Übergangscode aus der affiliate-central-Zeit (bis 0.29) ablösen (#147), Schritt 1: Inhalte umschreiben und Nutzung
 * melden. Schritt 2 – das Entfernen der alten Namen mit Version 1.0 (REMOVAL) – steht als Liste in LEGACY.md.
 *
 * - convert(): reine Funktion. Alte Shortcodes `[ac_…]` werden zu `[affilinode_…]` (Shortcodes::LEGACY), alte Blöcke
 *   `<!-- wp:affiliate-central/… -->` zu `<!-- wp:affilinode/… -->` (Blocks::LEGACY_PREFIX → Blocks::PREFIX, darunter
 *   Generator::LEGACY_BLOCK → Generator::BLOCK). Nur die Namen ändern sich – Attribute, Inhalt und Verschachtelung
 *   bleiben Zeichen für Zeichen gleich. Ein zweiter Durchlauf findet nichts mehr (idempotent).
 * - Umschreiben nur auf Klick (LegacyPage) bzw. per `wp affilinode legacy rewrite`, nie automatisch: Beiträge, Seiten,
 *   eigene Beitragstypen, wiederverwendbare Blöcke (wp_block), Vorlagen des Block-Themes und Text-, HTML- und
 *   Block-Widgets. In Schüben (CHUNK Beiträge je Schritt) per WP-Cron, solange die Seite offen ist zusätzlich per AJAX.
 * - Je Beitrag: Stand davor als Revision (PostRewrite::save_revision(); ohne Revisionen als Meta BACKUP_META), Vermerk
 *   META mit Zeitpunkt, Anzahl und Prüfsumme. Widgets: alter Wert der Option in WIDGETS_BACKUP.
 * - Rückgängig je Beitrag oder für alles (Protokoll in LOG) – nur, solange der Inhalt seit dem Umschreiben unverändert
 *   ist (sonst über „Revisionen“ im Editor).
 * - Nutzung: usage() zählt Beiträge und Widgets mit alten Namen (einen Tag gecacht) und nennt die alten Hook-Namen, an
 *   denen noch Callbacks hängen (has_filter()). LegacyPage zeigt daraus den Hinweis im Admin.
 *
 * Shortcode-Namen, die ein anderes Plugin belegt, bleiben unangetastet (tags()) – wie bei der Registrierung in
 * Shortcodes::register().
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class Legacy {

	/** Version, mit der die alten Namen (Shortcodes, Blöcke, Hooks, REST-Namensraum …) entfernt werden. */
	public const REMOVAL = '1.0';

	/** Vermerk am Beitrag: at, count, revision, hash (Prüfsumme des umgeschriebenen Inhalts). */
	public const META = '_affilinode_legacy';

	/** Inhalt vor dem Umschreiben, wenn der Beitragstyp keine Revisionen hat. */
	public const BACKUP_META = '_affilinode_legacy_backup';

	/** Stand des laufenden bzw. letzten Durchlaufs (ohne Autoload). */
	public const STATE = 'affilinode_legacy_rewrite';

	/** Protokoll der Durchläufe, neuester zuerst (ohne Autoload). */
	public const LOG = 'affilinode_legacy_log';

	/** Widget-Optionen vor dem Umschreiben: Option → before, hash, at, count (ohne Autoload). */
	public const WIDGETS_BACKUP = 'affilinode_legacy_widgets';

	/** Gecachte Zählung für den Hinweis (Transient, ein Tag). */
	public const USAGE = 'affilinode_legacy_usage';

	/** WP-Cron: nächster Schub. */
	public const HOOK = 'affilinode_legacy_step';

	/** Sperre gegen gleichzeitige Schübe (Cron und AJAX). */
	public const LOCK = 'affilinode_legacy_lock';

	/** Beiträge je Schub. */
	public const CHUNK = 20;

	/** Einträge im Protokoll. */
	public const LOG_MAX = 20;

	/** Gemerkte Beitrags-IDs je Protokolleintrag. */
	public const LOG_IDS = 1000;

	/** Höchstens so viele Beiträge zeigt die Liste. */
	public const LIST_MAX = 200;

	/** Widget-Optionen und das Feld mit dem Text: Text-Widget, HTML-Widget, Block-Widget. */
	public const WIDGETS = array(
		'widget_text'        => 'text',
		'widget_custom_html' => 'content',
		'widget_block'       => 'content',
	);

	/** Post-Status, deren Inhalte durchsucht werden (wie beim Umzug). */
	private const CONTENT_STATUS = array( 'publish', 'future', 'draft', 'pending', 'private' );

	/** @var array<string, true> Schon gemeldete veraltete Shortcodes und Blöcke (einmal je Aufruf). */
	private static array $notified = array();

	public static function register_hooks(): void {
		add_action( self::HOOK, array( self::class, 'step' ) );
		add_action( 'save_post', array( self::class, 'saved' ), 10, 2 );
		add_action( 'updated_option', array( self::class, 'option_updated' ) );
	}

	// ─── Umschreiben (reine Funktionen) ──────────────────────────────────────

	/**
	 * Alte Namen in einem Inhalt umschreiben.
	 *
	 * Shortcodes: `[ac_x`, `[/ac_x` und – in Block-Attributen als JSON – `[\/ac_x`; nach dem Namen muss Leerraum, `]`,
	 * `/` oder `\` folgen (sonst wäre es ein anderer Name). Blöcke: öffnende, schließende und selbstschließende
	 * Kommentare `<!-- wp:affiliate-central/x`, auch verschachtelt in anderen Blöcken.
	 *
	 * @param string[]|null $tags Alte Shortcode-Namen, die umgeschrieben werden (null = alle aus Shortcodes::LEGACY).
	 * @return array{0: string, 1: int, 2: int} [neuer Inhalt, Anzahl Shortcodes, Anzahl Blöcke] – ohne schließende Tags.
	 */
	public static function convert( string $content, ?array $tags = null ): array {
		$tags   = $tags ?? array_keys( Shortcodes::LEGACY );
		$codes  = 0;
		$blocks = 0;
		if ( $tags && str_contains( $content, 'ac_' ) ) {
			$content = (string) preg_replace_callback(
				'#\[(\\\\?/)?(ac_[a-z0-9_]+)(?=[\s\]/\\\\])#',
				static function ( array $m ) use ( $tags, &$codes ): string {
					$new = Shortcodes::LEGACY[ $m[2] ] ?? '';
					if ( '' === $new || ! in_array( $m[2], $tags, true ) ) {
						return $m[0];
					}
					if ( '' === $m[1] ) {
						++$codes;
					}
					return '[' . $m[1] . $new;
				},
				$content
			);
		}
		if ( str_contains( $content, Blocks::LEGACY_PREFIX ) ) {
			$content = (string) preg_replace_callback(
				'#<!--(\s+)(/?)wp:' . preg_quote( Blocks::LEGACY_PREFIX, '#' ) . '([a-z][a-z0-9_-]*)#',
				static function ( array $m ) use ( &$blocks ): string {
					if ( '' === $m[2] ) {
						++$blocks;
					}
					return '<!--' . $m[1] . $m[2] . 'wp:' . Blocks::PREFIX . $m[3];
				},
				$content
			);
		}
		return array( $content, $codes, $blocks );
	}

	/**
	 * Alte Shortcode-Namen, die dieses Plugin umschreiben darf: alle aus Shortcodes::LEGACY außer denen, die ein
	 * anderes Plugin registriert hat (dessen Inhalte bleiben, wie sie sind).
	 *
	 * @return string[]
	 */
	public static function tags(): array {
		global $shortcode_tags;
		$registered = is_array( $shortcode_tags ?? null ) ? $shortcode_tags : array();
		$out        = array();
		foreach ( array_keys( Shortcodes::LEGACY ) as $tag ) {
			$callback = $registered[ $tag ] ?? null;
			if ( null === $callback || ( is_array( $callback ) && ( $callback[0] ?? null ) instanceof Shortcodes ) ) {
				$out[] = $tag;
			}
		}
		return $out;
	}

	/**
	 * Textstellen, an denen Beiträge mit alten Namen zu erkennen sind (SQL LIKE).
	 *
	 * @param string[] $tags Alte Shortcode-Namen (tags()).
	 * @return string[]
	 */
	public static function needles( array $tags ): array {
		$out = array_map( static fn( string $tag ): string => '[' . $tag, $tags );
		// [ac_compare findet auch [ac_compare_picker – kürzere Präfixe genügen
		$out = array_values(
			array_filter(
				$out,
				static function ( string $needle ) use ( $out ): bool {
					foreach ( $out as $other ) {
						if ( $other !== $needle && str_starts_with( $needle, $other ) ) {
							return false;
						}
					}
					return true;
				}
			)
		);
		$out[] = '<!-- wp:' . Blocks::LEGACY_PREFIX;
		return $out;
	}

	/** Prüfsumme eines Widget-Werts (Rückgängig nur, solange die Widgets unverändert sind). */
	public static function widget_hash( $value ): string {
		return md5( (string) wp_json_encode( $value ) );
	}

	// ─── Suchen ──────────────────────────────────────────────────────────────

	/**
	 * IDs der Beiträge ab $after (nach ID): 'rewrite' = mit alten Namen, 'undo' = mit Vermerk META.
	 *
	 * @return int[]
	 */
	public static function post_ids( string $mode, int $after, int $limit ): array {
		global $wpdb;
		$status = implode( ',', array_fill( 0, count( self::CONTENT_STATUS ), '%s' ) );
		if ( 'undo' === $mode ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Undo in batches (keyset pagination by ID).
			return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT post_id FROM %i WHERE meta_key = %s AND post_id > %d ORDER BY post_id ASC LIMIT %d', $wpdb->postmeta, self::META, $after, $limit ) ) );
		}
		$needles = self::needles( self::tags() );
		$where   = implode( ' OR ', array_fill( 0, count( $needles ), 'post_content LIKE %s' ) );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Rewrite in batches (keyset pagination by ID); WP_Query cannot filter post_content with LIKE. $status and $where hold only placeholders (array_fill), all values go through prepare().
		return array_map(
			'intval',
			(array) $wpdb->get_col(
				$wpdb->prepare(
					"SELECT ID FROM %i WHERE ID > %d AND post_status IN ($status) AND post_type NOT IN ('revision', 'nav_menu_item', 'customize_changeset') AND ($where) ORDER BY ID ASC LIMIT %d",
					array_merge(
						array( $wpdb->posts, $after ),
						self::CONTENT_STATUS,
						array_map( static fn( string $n ): string => '%' . $wpdb->esc_like( $n ) . '%', $needles ),
						array( $limit )
					)
				)
			)
		);
		// phpcs:enable
	}

	/** Anzahl der Beiträge mit alten Namen ('rewrite') bzw. mit Vermerk ('undo'). */
	public static function count_posts( string $mode = 'rewrite' ): int {
		global $wpdb;
		if ( 'undo' === $mode ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Count for the page and the progress.
			return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(DISTINCT post_id) FROM %i WHERE meta_key = %s', $wpdb->postmeta, self::META ) );
		}
		$status  = implode( ',', array_fill( 0, count( self::CONTENT_STATUS ), '%s' ) );
		$needles = self::needles( self::tags() );
		$where   = implode( ' OR ', array_fill( 0, count( $needles ), 'post_content LIKE %s' ) );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Count for the notice (cached a day) and the progress. $status and $where hold only placeholders (array_fill), all values go through prepare().
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i WHERE post_status IN ($status) AND post_type NOT IN ('revision', 'nav_menu_item', 'customize_changeset') AND ($where)",
				array_merge(
					array( $wpdb->posts ),
					self::CONTENT_STATUS,
					array_map( static fn( string $n ): string => '%' . $wpdb->esc_like( $n ) . '%', $needles )
				)
			)
		);
		// phpcs:enable
	}

	/**
	 * Beiträge für die Liste: mit alten Namen ('rewrite', samt Anzahl je Art) bzw. umgeschrieben ('undo').
	 *
	 * @return array<int, array{id: int, title: string, type: string, status: string, edit: string, shortcodes: int, blocks: int, at: int, undo: bool}>
	 */
	public static function list_posts( string $mode, int $max = self::LIST_MAX ): array {
		$out   = array();
		$after = 0;
		$tags  = self::tags();
		for ( $round = 0; $round < 100 && count( $out ) < $max; $round++ ) {
			$ids = self::post_ids( $mode, $after, 100 );
			foreach ( $ids as $id ) {
				$after = $id;
				$post  = get_post( $id );
				if ( ! $post instanceof \WP_Post ) {
					continue;
				}
				$content               = (string) $post->post_content;
				[ , $codes, $blocks ]  = self::convert( $content, $tags );
				$meta                  = get_post_meta( $id, self::META, true );
				$meta                  = is_array( $meta ) ? $meta : array();
				if ( 'rewrite' === $mode && 0 === $codes + $blocks ) {
					continue; // Treffer der Suche, aber nichts umzuschreiben (z. B. [ac_…] eines anderen Plugins)
				}
				$out[] = array(
					'id'         => $id,
					'title'      => '' !== (string) $post->post_title ? (string) $post->post_title : '#' . $id,
					'type'       => (string) $post->post_type,
					'status'     => (string) $post->post_status,
					'edit'       => function_exists( 'get_edit_post_link' ) ? (string) get_edit_post_link( $id, 'raw' ) : '',
					'shortcodes' => 'rewrite' === $mode ? $codes : (int) ( $meta['count'] ?? 0 ),
					'blocks'     => 'rewrite' === $mode ? $blocks : 0,
					'at'         => (int) ( $meta['at'] ?? 0 ),
					'undo'       => $meta && MigrationRewrite::hash( $content ) === (string) ( $meta['hash'] ?? '' ),
				);
				if ( count( $out ) >= $max ) {
					break;
				}
			}
			if ( count( $ids ) < 100 ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * Widgets mit alten Namen.
	 *
	 * @return array<int, array{option: string, key: string, shortcodes: int, blocks: int}>
	 */
	public static function widgets(): array {
		$tags = self::tags();
		$out  = array();
		foreach ( self::WIDGETS as $option => $field ) {
			$value = get_option( $option );
			if ( ! is_array( $value ) ) {
				continue;
			}
			foreach ( $value as $key => $instance ) {
				if ( ! is_array( $instance ) || ! is_string( $instance[ $field ] ?? null ) ) {
					continue;
				}
				[ , $codes, $blocks ] = self::convert( $instance[ $field ], $tags );
				if ( $codes + $blocks > 0 ) {
					$out[] = array(
						'option'     => $option,
						'key'        => (string) $key,
						'shortcodes' => $codes,
						'blocks'     => $blocks,
					);
				}
			}
		}
		return $out;
	}

	// ─── Nutzung melden ──────────────────────────────────────────────────────

	/**
	 * Alte Hook-Namen (affiliate_central_…), an denen noch Callbacks hängen.
	 *
	 * @return string[]
	 */
	public static function hooks_in_use(): array {
		if ( ! function_exists( 'has_filter' ) ) {
			return array();
		}
		$out = array();
		foreach ( Hooks::NAMES as $name ) {
			if ( false !== has_filter( Hooks::LEGACY_PREFIX . $name ) ) {
				$out[] = Hooks::LEGACY_PREFIX . $name;
			}
		}
		return $out;
	}

	/**
	 * Was noch alte Namen benutzt: Beiträge und Widgets (einen Tag gecacht, $fresh zählt neu) und Hooks (immer frisch).
	 *
	 * @return array{posts: int, widgets: int, hooks: string[], at: int}
	 */
	public static function usage( bool $fresh = false ): array {
		$cached = $fresh ? false : get_transient( self::USAGE );
		if ( ! is_array( $cached ) ) {
			$cached = array(
				'posts'   => self::count_posts(),
				'widgets' => count( self::widgets() ),
				'at'      => time(),
			);
			set_transient( self::USAGE, $cached, DAY_IN_SECONDS );
		}
		return array(
			'posts'   => (int) ( $cached['posts'] ?? 0 ),
			'widgets' => (int) ( $cached['widgets'] ?? 0 ),
			'hooks'   => self::hooks_in_use(),
			'at'      => (int) ( $cached['at'] ?? 0 ),
		);
	}

	/**
	 * Beim Speichern: Zählung verwerfen, wenn sie sich ändern kann (es gab noch Fundstellen oder der Beitrag enthält
	 * alte Namen).
	 *
	 * @param int      $post_id Beitrag.
	 * @param \WP_Post $post    Beitrag.
	 */
	public static function saved( $post_id, $post = null ): void {
		$cached = get_transient( self::USAGE );
		if ( ! is_array( $cached ) ) {
			return;
		}
		$content = $post instanceof \WP_Post ? (string) $post->post_content : '';
		if ( (int) ( $cached['posts'] ?? 0 ) > 0 || str_contains( $content, '[ac_' ) || str_contains( $content, Blocks::LEGACY_PREFIX ) ) {
			delete_transient( self::USAGE );
		}
	}

	/**
	 * Widgets gespeichert: Zählung verwerfen.
	 *
	 * @param string $option Name der Option.
	 */
	public static function option_updated( $option ): void {
		if ( isset( self::WIDGETS[ (string) $option ] ) ) {
			delete_transient( self::USAGE );
		}
	}

	/**
	 * Veralteten Shortcode melden (einmal je Aufruf und Name; sichtbar nur mit WP_DEBUG).
	 *
	 * @param string $tag Alter Name, z. B. ac_product.
	 */
	public static function deprecated_shortcode( string $tag ): void {
		$new = Shortcodes::LEGACY[ $tag ] ?? '';
		if ( '' === $new || isset( self::$notified[ $tag ] ) || ! function_exists( '_deprecated_function' ) ) {
			return;
		}
		self::$notified[ $tag ] = true;
		_deprecated_function( esc_html( '[' . $tag . ']' ), esc_html( Hooks::SINCE ), esc_html( '[' . $new . '] – ' . Hooks::MESSAGE ) );
	}

	/**
	 * Veralteten Blocknamen melden (einmal je Aufruf und Name; sichtbar nur mit WP_DEBUG).
	 *
	 * @param string $name Alter Blockname ohne Präfix, z. B. product.
	 */
	public static function deprecated_block( string $name ): void {
		$key = 'block:' . $name;
		if ( isset( self::$notified[ $key ] ) || ! function_exists( '_deprecated_function' ) ) {
			return;
		}
		self::$notified[ $key ] = true;
		_deprecated_function( esc_html( 'Block ' . Blocks::LEGACY_PREFIX . $name ), esc_html( Hooks::SINCE ), esc_html( Blocks::PREFIX . $name . ' – ' . Hooks::MESSAGE ) );
	}

	// ─── Einen Beitrag umschreiben bzw. zurücksetzen ─────────────────────────

	/**
	 * Einen Beitrag umschreiben (bzw. mit $dry nur zählen). Rechte prüft der Aufrufer (Seite, AJAX, WP-CLI) – im
	 * Cron-Schub gibt es keinen angemeldeten Benutzer.
	 *
	 * @return array{ok: bool, id: int, count: int, message?: string}
	 */
	public static function rewrite_post( int $post_id, bool $dry = false ): array {
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post ) {
			return self::fail( $post_id, __( 'This post no longer exists.', 'affilinode' ) );
		}
		$before                         = (string) $post->post_content;
		[ $content, $codes, $blocks ]   = self::convert( $before, self::tags() );
		$count                          = $codes + $blocks;
		if ( $dry || 0 === $count || $content === $before ) {
			return array(
				'ok'    => true,
				'id'    => $post_id,
				'count' => $dry ? $count : 0,
			);
		}
		$revision = PostRewrite::save_revision( $post );
		if ( 0 === $revision ) {
			update_post_meta( $post_id, self::BACKUP_META, wp_slash( $before ) );
		} else {
			delete_post_meta( $post_id, self::BACKUP_META );
		}
		$result = PostRewrite::save_content( $post_id, $content );
		if ( is_wp_error( $result ) ) {
			return self::fail( $post_id, $result->get_error_message() );
		}
		$saved = get_post( $post_id );
		update_post_meta(
			$post_id,
			self::META,
			array(
				'at'       => time(),
				'count'    => $count,
				'revision' => $revision,
				'hash'     => MigrationRewrite::hash( $saved instanceof \WP_Post ? (string) $saved->post_content : $content ),
			)
		);
		return array(
			'ok'    => true,
			'id'    => $post_id,
			'count' => $count,
		);
	}

	/**
	 * Umschreiben eines Beitrags rückgängig machen: Inhalt aus der Revision (bzw. BACKUP_META) zurücksetzen – nur,
	 * solange der Beitrag seit dem Umschreiben unverändert ist.
	 *
	 * @return array{ok: bool, id: int, count: int, message?: string}
	 */
	public static function undo_post( int $post_id ): array {
		$post = get_post( $post_id );
		$meta = get_post_meta( $post_id, self::META, true );
		if ( ! $post instanceof \WP_Post || ! is_array( $meta ) ) {
			return self::fail( $post_id, __( 'There is nothing to undo for this post.', 'affilinode' ) );
		}
		if ( MigrationRewrite::hash( (string) $post->post_content ) !== (string) ( $meta['hash'] ?? '' ) ) {
			return self::fail( $post_id, __( 'The post was edited after the conversion. Please restore an earlier version under “Revisions” in the editor.', 'affilinode' ) );
		}
		$before   = null;
		$revision = (int) ( $meta['revision'] ?? 0 );
		if ( $revision > 0 ) {
			$rev = wp_get_post_revision( $revision );
			if ( $rev instanceof \WP_Post && (int) $rev->post_parent === $post_id ) {
				$before = (string) $rev->post_content;
			}
		} else {
			$backup = get_post_meta( $post_id, self::BACKUP_META, true );
			$before = is_string( $backup ) && '' !== $backup ? $backup : null;
		}
		if ( null === $before ) {
			return self::fail( $post_id, __( 'The saved version before the conversion no longer exists. Please use “Revisions” in the editor.', 'affilinode' ) );
		}
		$result = PostRewrite::save_content( $post_id, $before );
		if ( is_wp_error( $result ) ) {
			return self::fail( $post_id, $result->get_error_message() );
		}
		delete_post_meta( $post_id, self::META );
		delete_post_meta( $post_id, self::BACKUP_META );
		return array(
			'ok'    => true,
			'id'    => $post_id,
			'count' => (int) ( $meta['count'] ?? 0 ),
		);
	}

	/**
	 * @return array{ok: bool, id: int, count: int, message: string}
	 */
	private static function fail( int $post_id, string $message ): array {
		return array(
			'ok'      => false,
			'id'      => $post_id,
			'count'   => 0,
			'message' => $message,
		);
	}

	// ─── Widgets ─────────────────────────────────────────────────────────────

	/**
	 * Text-, HTML- und Block-Widgets umschreiben (bzw. mit $dry nur zählen); der alte Wert jeder geänderten Option
	 * kommt nach WIDGETS_BACKUP.
	 *
	 * @return int Anzahl umgeschriebener Stellen.
	 */
	public static function rewrite_widgets( bool $dry = false ): int {
		$tags   = self::tags();
		$backup = get_option( self::WIDGETS_BACKUP, array() );
		$backup = is_array( $backup ) ? $backup : array();
		$total  = 0;
		foreach ( self::WIDGETS as $option => $field ) {
			$value = get_option( $option );
			if ( ! is_array( $value ) ) {
				continue;
			}
			$new     = $value;
			$changed = 0;
			foreach ( $value as $key => $instance ) {
				if ( ! is_array( $instance ) || ! is_string( $instance[ $field ] ?? null ) ) {
					continue;
				}
				[ $text, $codes, $blocks ] = self::convert( $instance[ $field ], $tags );
				if ( $codes + $blocks > 0 ) {
					$new[ $key ][ $field ] = $text;
					$changed              += $codes + $blocks;
				}
			}
			if ( $changed > 0 && ! $dry ) {
				$backup[ $option ] = array(
					'before' => $value,
					'hash'   => self::widget_hash( $new ),
					'at'     => time(),
					'count'  => $changed,
				);
				update_option( $option, $new );
			}
			$total += $changed;
		}
		if ( $total > 0 && ! $dry ) {
			update_option( self::WIDGETS_BACKUP, $backup, false );
		}
		return $total;
	}

	/**
	 * Widgets zurücksetzen, soweit sie seit dem Umschreiben unverändert sind.
	 *
	 * @return array{0: int, 1: int} [zurückgesetzte Stellen, übersprungene Optionen (inzwischen geändert)]
	 */
	public static function undo_widgets(): array {
		$backup = get_option( self::WIDGETS_BACKUP, array() );
		if ( ! is_array( $backup ) || ! $backup ) {
			return array( 0, 0 );
		}
		$restored = 0;
		$skipped  = 0;
		foreach ( $backup as $option => $entry ) {
			if ( ! isset( self::WIDGETS[ $option ] ) || ! is_array( $entry ) ) {
				unset( $backup[ $option ] );
				continue;
			}
			if ( self::widget_hash( get_option( $option ) ) !== (string) ( $entry['hash'] ?? '' ) ) {
				++$skipped;
				continue;
			}
			update_option( $option, $entry['before'] ?? array() );
			$restored += (int) ( $entry['count'] ?? 0 );
			unset( $backup[ $option ] );
		}
		if ( $backup ) {
			update_option( self::WIDGETS_BACKUP, $backup, false );
		} else {
			delete_option( self::WIDGETS_BACKUP );
		}
		return array( $restored, $skipped );
	}

	// ─── Durchlauf in Schüben ────────────────────────────────────────────────

	/**
	 * Stand des Durchlaufs.
	 *
	 * @return array{mode: string, running: bool, after: int, processed: int, changed: int, places: int, failed: int, widgets: int, total: int, started: int, finished: int, user: int, errors: array<int, array{id: int, message: string}>, ids: int[]}
	 */
	public static function state(): array {
		$state = get_option( self::STATE, array() );
		$state = is_array( $state ) ? $state : array();
		return array(
			'mode'      => 'undo' === ( $state['mode'] ?? '' ) ? 'undo' : 'rewrite',
			'running'   => ! empty( $state['running'] ),
			'after'     => (int) ( $state['after'] ?? 0 ),
			'processed' => (int) ( $state['processed'] ?? 0 ),
			'changed'   => (int) ( $state['changed'] ?? 0 ),
			'places'    => (int) ( $state['places'] ?? 0 ),
			'failed'    => (int) ( $state['failed'] ?? 0 ),
			'widgets'   => (int) ( $state['widgets'] ?? 0 ),
			'total'     => (int) ( $state['total'] ?? 0 ),
			'started'   => (int) ( $state['started'] ?? 0 ),
			'finished'  => (int) ( $state['finished'] ?? 0 ),
			'user'      => (int) ( $state['user'] ?? 0 ),
			'errors'    => array_values( (array) ( $state['errors'] ?? array() ) ),
			'ids'       => array_values( array_map( 'intval', (array) ( $state['ids'] ?? array() ) ) ),
		);
	}

	/**
	 * Durchlauf beginnen ('rewrite' oder 'undo'): Widgets sofort, Beiträge in Schüben. Läuft schon einer, bleibt er.
	 *
	 * @return array<string, mixed> Stand nach dem ersten Schub.
	 */
	public static function start( string $mode ): array {
		$current = self::state();
		if ( $current['running'] ) {
			return $current;
		}
		$mode    = 'undo' === $mode ? 'undo' : 'rewrite';
		$widgets = 'undo' === $mode ? self::undo_widgets()[0] : self::rewrite_widgets();
		update_option(
			self::STATE,
			array(
				'mode'      => $mode,
				'running'   => true,
				'after'     => 0,
				'processed' => 0,
				'changed'   => 0,
				'places'    => 0,
				'failed'    => 0,
				'widgets'   => $widgets,
				'total'     => self::count_posts( $mode ),
				'started'   => time(),
				'finished'  => 0,
				'user'      => function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0,
				'errors'    => array(),
				'ids'       => array(),
			),
			false
		);
		return self::step();
	}

	/** Laufenden Durchlauf anhalten (Bisheriges bleibt, steht im Protokoll). */
	public static function stop(): array {
		$state = self::state();
		if ( $state['running'] ) {
			self::finish( $state );
		}
		return self::state();
	}

	/**
	 * Ein Schub: die nächsten CHUNK Beiträge umschreiben bzw. zurücksetzen. Weiter per WP-Cron in 5 s (bzw. sofort per
	 * AJAX, solange die Seite offen ist); am Ende ein Eintrag im Protokoll.
	 *
	 * @return array<string, mixed> Stand danach; 'locked' => true, wenn gerade ein anderer Schub läuft.
	 */
	public static function step(): array {
		$state = self::state();
		if ( ! $state['running'] ) {
			return $state;
		}
		if ( get_transient( self::LOCK ) ) {
			return $state + array( 'locked' => true );
		}
		set_transient( self::LOCK, 1, MINUTE_IN_SECONDS );
		try {
			$ids = self::post_ids( $state['mode'], $state['after'], self::CHUNK );
			foreach ( $ids as $id ) {
				$state['after'] = $id;
				++$state['processed'];
				$result = 'undo' === $state['mode'] ? self::undo_post( $id ) : self::rewrite_post( $id );
				if ( ! $result['ok'] ) {
					++$state['failed'];
					if ( count( $state['errors'] ) < 50 ) {
						$state['errors'][] = array(
							'id'      => $id,
							'message' => (string) ( $result['message'] ?? '' ),
						);
					}
				} elseif ( $result['count'] > 0 ) {
					++$state['changed'];
					$state['places'] += $result['count'];
					if ( count( $state['ids'] ) < self::LOG_IDS ) {
						$state['ids'][] = $id;
					}
				}
			}
			if ( count( $ids ) < self::CHUNK ) {
				self::finish( $state );
			} else {
				update_option( self::STATE, $state, false );
				if ( ! wp_next_scheduled( self::HOOK ) ) {
					wp_schedule_single_event( time() + 5, self::HOOK );
				}
			}
		} finally {
			delete_transient( self::LOCK );
		}
		return self::state();
	}

	/**
	 * Durchlauf abschließen: Stand speichern, Protokoll ergänzen, Zählung verwerfen.
	 *
	 * @param array<string, mixed> $state Stand.
	 */
	private static function finish( array $state ): void {
		$state['running']  = false;
		$state['finished'] = time();
		update_option( self::STATE, $state, false );
		wp_clear_scheduled_hook( self::HOOK );
		self::log(
			array(
				'at'      => time(),
				'mode'    => (string) $state['mode'],
				'user'    => (int) $state['user'],
				'posts'   => (int) $state['changed'],
				'places'  => (int) $state['places'],
				'widgets' => (int) $state['widgets'],
				'failed'  => (int) $state['failed'],
				'ids'     => array_slice( array_map( 'intval', (array) $state['ids'] ), 0, self::LOG_IDS ),
			)
		);
		delete_transient( self::USAGE );
	}

	/**
	 * Eintrag im Protokoll (neuester zuerst, höchstens LOG_MAX).
	 *
	 * @param array<string, mixed> $entry Eintrag.
	 */
	public static function log( array $entry ): void {
		$log = self::entries();
		array_unshift( $log, $entry );
		update_option( self::LOG, array_slice( $log, 0, self::LOG_MAX ), false );
	}

	/**
	 * Protokoll, neuester Eintrag zuerst.
	 *
	 * @return array<int, array{at: int, mode: string, user: int, posts: int, places: int, widgets: int, failed: int, ids: int[]}>
	 */
	public static function entries(): array {
		$log = get_option( self::LOG, array() );
		return is_array( $log ) ? array_values( array_filter( $log, 'is_array' ) ) : array();
	}

	/** Gibt es etwas zurückzusetzen (Beiträge mit Vermerk oder gesicherte Widgets)? */
	public static function can_undo(): bool {
		$backup = get_option( self::WIDGETS_BACKUP, array() );
		return ( is_array( $backup ) && $backup ) || self::count_posts( 'undo' ) > 0;
	}
}
