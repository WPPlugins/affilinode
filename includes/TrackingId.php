<?php
/**
 * Eigene Amazon-Tracking-ID je Shortcode, Block und Beitrag.
 *
 * Vorrang: Attribut `tracking` im Shortcode bzw. Block > Feld „Amazon-Tracking-ID“ am Beitrag (Meta
 * `_affilinode_tracking`) > Tracking-ID der Website bzw. des Shops aus dem affilinode-Dashboard (die setzt die API
 * schon in die Angebots-URL). Ersetzt wird nur der Parameter `tag` von Amazon-Links (View::amazon_tag()); andere
 * Shops, Klickstatistik und Matomo bleiben unverändert. Ungültige Werte fallen weg – Redakteure sehen einen Hinweis
 * an der Box, Besucher nichts.
 *
 * Eingabe am Beitrag: im Block-Editor ein Feld in der Seitenleiste „Beitrag“ (assets/js/tracking.js), im
 * klassischen Editor eine kleine Metabox. Die Meta ist mit show_in_rest registriert und nur für Nutzer
 * schreibbar, die den Beitrag bearbeiten dürfen.
 *
 * Caching: Das Attribut steht in der signierten Nutzlast der Ajax-Platzhalter (Ajax::payload()), die Meta liest
 * das Rendern über die Beitrags-ID der Nutzlast – nachgeladene Boxen bekommen also denselben Tag wie
 * serverseitig gerenderte. Der Vergleichswähler gibt den Tag an /public/compare weiter.
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class TrackingId {

	public const META   = '_affilinode_tracking';
	public const NONCE  = 'affilinode_tracking_meta';
	public const HANDLE = 'affilinode-tracking';

	public static function register_hooks(): void {
		add_action( 'init', array( self::class, 'register_meta' ) );
		if ( is_admin() ) {
			add_action( 'enqueue_block_editor_assets', array( self::class, 'assets' ) );
			add_action( 'add_meta_boxes', array( self::class, 'meta_box' ) );
			add_action( 'save_post', array( self::class, 'save' ), 10, 2 );
		}
	}

	/** Meta für alle Beitragstypen (im Block-Editor nur bei Typen mit „custom-fields“ über REST erreichbar). */
	public static function register_meta(): void {
		if ( ! function_exists( 'register_post_meta' ) ) {
			return;
		}
		register_post_meta(
			'',
			self::META,
			array(
				'type'              => 'string',
				'single'            => true,
				'default'           => '',
				'show_in_rest'      => true,
				'sanitize_callback' => array( self::class, 'clean' ),
				'auth_callback'     => static fn( $allowed, $meta_key = '', $post_id = 0 ): bool => current_user_can( 'edit_post', (int) $post_id ),
			)
		);
	}

	/**
	 * Eingabe speichern, wie sie ist (ohne HTML, höchstens 100 Zeichen) – auch eine ungültige: Dann sieht die Redaktion
	 * an den Boxen, was nicht passt, statt dass der Wert still verschwindet.
	 *
	 * @param mixed $value Eingabe.
	 */
	public static function clean( $value ): string {
		return substr( trim( sanitize_text_field( (string) $value ) ), 0, 100 );
	}

	/** Gespeicherte Tracking-ID eines Beitrags (ungeprüft, '' = keine). */
	public static function for_post( int $post_id ): string {
		return $post_id > 0 && function_exists( 'get_post_meta' ) ? self::clean( get_post_meta( $post_id, self::META, true ) ) : '';
	}

	/**
	 * Wirksame Tracking-ID aus Attribut und Beitrag (reine Funktion, testbar).
	 *
	 * Erst das Attribut, dann der Beitrag; ein ungültiger Wert zählt nicht und landet in `invalid`. Leeres `tag` =
	 * die Tracking-ID der Website bzw. des Shops aus dem Dashboard gilt (die Angebots-URL bleibt, wie sie ist).
	 *
	 * @return array{tag: string, source: string, invalid: array<string, string>} source: shortcode, post oder ''.
	 */
	public static function resolve( string $attribute, string $post_value ): array {
		$out = array(
			'tag'     => '',
			'source'  => '',
			'invalid' => array(),
		);
		foreach ( array(
			'shortcode' => $attribute,
			'post'      => $post_value,
		) as $source => $raw ) {
			$raw = trim( $raw );
			if ( '' === $raw ) {
				continue;
			}
			$tag = View::tracking_tag( $raw );
			if ( '' === $tag ) {
				$out['invalid'][ $source ] = $raw;
				continue;
			}
			$out['tag']    = $tag;
			$out['source'] = $source;
			break;
		}
		return $out;
	}

	/**
	 * Hinweistext für Redakteure zu einem ungültigen Wert.
	 *
	 * @param string $source shortcode oder post.
	 */
	public static function notice( string $source, string $value ): string {
		return 'post' === $source
			/* translators: %s: value entered as Amazon tracking ID of the post */
			? sprintf( __( 'affilinode: “%s” in the field “Amazon tracking ID” of this post is not a valid tracking ID (letters, digits and hyphens, e.g. myblog-21). Amazon links use the tracking ID of the website instead.', 'affilinode' ), $value )
			/* translators: %s: value of tracking="…" */
			: sprintf( __( 'affilinode: tracking="%s" is not a valid Amazon tracking ID (letters, digits and hyphens, e.g. myblog-21). Amazon links use the tracking ID of the post or the website instead.', 'affilinode' ), $value );
	}

	// ─── Eingabe im Editor ───────────────────────────────────────────────────────

	/** Beitragstypen mit Feld: öffentlich sichtbare, ohne Anhänge. */
	private static function supported( string $post_type ): bool {
		return '' !== $post_type && 'attachment' !== $post_type && function_exists( 'is_post_type_viewable' ) && is_post_type_viewable( $post_type );
	}

	/** Seitenleiste im Block-Editor (über die REST-Meta; braucht „custom-fields“ beim Beitragstyp). */
	public static function assets(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'post' !== $screen->base || ! self::supported( (string) $screen->post_type ) || ! post_type_supports( (string) $screen->post_type, 'custom-fields' ) ) {
			return;
		}
		wp_enqueue_script(
			self::HANDLE,
			plugins_url( 'assets/js/tracking.js', FILE ),
			array( 'wp-plugins', 'wp-element', 'wp-components', 'wp-data', 'wp-editor', 'wp-edit-post' ),
			VERSION,
			true
		);
		wp_add_inline_script(
			self::HANDLE,
			'window.affilinodeTracking=' . wp_json_encode(
				array(
					'meta'    => self::META,
					'pattern' => View::TRACKING_PATTERN,
					'max'     => View::TRACKING_MAX,
					'texts'   => self::strings(),
				)
			) . ';',
			'before'
		);
	}

	/**
	 * Metabox für den klassischen Editor. Im Block-Editor übernimmt die Seitenleiste (__back_compat_meta_box) – außer
	 * bei Beitragstypen ohne „custom-fields“: Dort fehlt die Meta im REST-Schema, die Metabox bleibt also stehen.
	 *
	 * @param string $post_type Beitragstyp.
	 */
	public static function meta_box( $post_type = '' ): void {
		$post_type = (string) $post_type;
		if ( ! self::supported( $post_type ) ) {
			return;
		}
		add_meta_box(
			'acp-tracking',
			__( 'affilinode: Amazon tracking ID', 'affilinode' ),
			array( self::class, 'render_meta_box' ),
			$post_type,
			'side',
			'default',
			array( '__back_compat_meta_box' => post_type_supports( $post_type, 'custom-fields' ) )
		);
	}

	/**
	 * @param \WP_Post $post Beitrag.
	 */
	public static function render_meta_box( $post ): void {
		$value   = self::for_post( (int) $post->ID );
		$invalid = '' !== $value && '' === View::tracking_tag( $value );
		$texts   = self::strings();
		wp_nonce_field( self::NONCE, self::NONCE );
		?>
		<p>
			<label for="acp-tracking-id"><?php echo esc_html( $texts['label'] ); ?></label>
			<input type="text" id="acp-tracking-id" name="acp_tracking" class="widefat code" maxlength="100"
				value="<?php echo esc_attr( $value ); ?>" placeholder="<?php echo esc_attr( $texts['placeholder'] ); ?>" spellcheck="false" autocomplete="off">
		</p>
		<?php if ( $invalid ) : ?>
			<p class="notice is-dismissible notice-warning inline"><?php echo esc_html( $texts['invalid'] ); ?></p>
		<?php endif; ?>
		<p class="description"><?php echo esc_html( $texts['help'] ); ?></p>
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
		$value = isset( $_POST['acp_tracking'] ) ? self::clean( sanitize_text_field( wp_unslash( $_POST['acp_tracking'] ) ) ) : '';
		if ( '' === $value ) {
			delete_post_meta( $post_id, self::META );
			return;
		}
		update_post_meta( $post_id, self::META, $value );
	}

	/** Texte für Seitenleiste und Metabox – über PHP übersetzt. */
	private static function strings(): array {
		return array(
			'title'       => __( 'affilinode: Amazon tracking ID', 'affilinode' ),
			'label'       => __( 'Amazon tracking ID for this post', 'affilinode' ),
			'placeholder' => __( 'e.g. myblog-21', 'affilinode' ),
			'help'        => __( 'Applies to all Amazon links of affilinode in this post. Empty = the tracking ID of the website from the affilinode dashboard. A tracking ID in a box (tracking="…") takes precedence.', 'affilinode' ),
			'invalid'     => __( 'Only letters, digits and hyphens (e.g. myblog-21) – this value is ignored.', 'affilinode' ),
		);
	}
}
