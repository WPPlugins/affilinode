<?php
/**
 * Prüfung im Editor: eine Seitenleiste „Produkte in diesem Beitrag“ im
 * Block-Editor. Sie zeigt beim Schreiben, was der stündliche Beitrags-Check sonst erst später meldet –
 * lieferbar, nur noch Ersatz bzw. Nachfolger, Preis gesunken – und schlägt interne Links vor: andere Beiträge,
 * in denen dieselben Produkte stehen (Produkt → Beiträge aus dem Beitrags-Check, PostCheck::WATCH_OPTION).
 *
 * Geprüft wird der aktuelle Inhalt im Editor, auch ungespeichert; die Daten kommen aus den gecachten
 * API-Aufrufen wie beim Rendern. Am Wochenbericht ändert die Prüfung nichts.
 *
 * Nachfolger-Hinweis (#127): Beim Öffnen eines Beitrags mit abgelösten Produkten (Link-Wächter-Funde mit belegtem
 * Nachfolger) erscheint ein Hinweis oben im Editor; die Seitenleiste zeigt den Vergleich und ersetzt bzw. ergänzt
 * den Nachfolger direkt im Editor (ungespeichert, die Revision legt WordPress beim Speichern an).
 *
 * POST affilinode/v1/editor-check { content, post_id } → { items: [...], successors: [...], disclosure: {...} }
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class EditorCheck {

	/** Höchstens so viele Verlinkungsvorschläge je Produkt. */
	private const MAX_LINKS = 5;

	public static function register_hooks(): void {
		add_action( 'rest_api_init', array( self::class, 'routes' ) );
		if ( is_admin() ) {
			add_action( 'enqueue_block_editor_assets', array( self::class, 'assets' ) );
		}
	}

	public static function routes(): void {
		Rest::route(
			'/editor-check',
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'check' ),
				'permission_callback' => array( self::class, 'can_check' ),
				'args'                => array(
					'content' => array(
						'type'     => 'string',
						'required' => true,
					),
					'post_id' => array(
						'type'    => 'integer',
						'default' => 0,
					),
				),
			)
		);
	}

	/**
	 * Nur wer den Beitrag bearbeiten darf (Nonce prüft Rest::can_edit).
	 *
	 * @param \WP_REST_Request $request Anfrage.
	 */
	public static function can_check( $request ): bool {
		$post_id = (int) $request['post_id'];
		return Rest::can_edit( $request ) && ( $post_id < 1 || current_user_can( 'edit_post', $post_id ) );
	}

	public static function assets(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'post' !== $screen->base ) {
			return;
		}
		wp_enqueue_script(
			'affilinode-editor-check',
			plugins_url( 'assets/js/editor-check.js', FILE ),
			array( 'wp-plugins', 'wp-element', 'wp-components', 'wp-data', 'wp-api-fetch', 'wp-editor', 'wp-edit-post', 'wp-blocks', 'wp-notices' ),
			VERSION,
			true
		);
		wp_add_inline_script(
			'affilinode-editor-check',
			'window.affilinodeEditorCheck=' . wp_json_encode(
				array(
					'texts'      => self::strings(),
					'disclosure' => array(
						'texts' => Disclosure::editor_strings(),
						'warn'  => Disclosure::warn(),
					),
				)
			) . ';',
			'before'
		);
	}

	/**
	 * @param \WP_REST_Request $request Anfrage.
	 */
	public static function check( $request ) {
		$content = (string) $request['content'];
		$post_id = max( 0, (int) $request['post_id'] );
		if ( strlen( $content ) > 2 * 1024 * 1024 ) {
			return new \WP_Error( 'acp_too_large', __( 'The post is too large to be checked.', 'affilinode' ), array( 'status' => 413 ) );
		}
		$items    = PostCheck::items_of( $content, $post_id );
		$watch    = (array) ( get_option( PostCheck::WATCH_OPTION, array() )['products'] ?? array() );
		$findings = $post_id > 0 ? (array) ( LinkGuard::state()['posts'][ $post_id ] ?? array() ) : array();
		return rest_ensure_response(
			array(
				'items'      => self::summarize( $items, $watch, $content, $post_id ),
				'successors' => self::successors( $findings, $content ),
				// Kennzeichnungs-Check (#133) mit denselben Produkten
				'disclosure' => Disclosure::check_content( $content, $post_id, $items ),
			)
		);
	}

	/**
	 * Nachfolger-Hinweis (#127): offene Link-Wächter-Funde dieses Beitrags mit belegtem Nachfolger, deren Produkt
	 * noch im (auch ungespeicherten) Inhalt steht und deren Nachfolger dort noch fehlt. Rein (testbar).
	 *
	 * @param array $findings LinkGuard::state()['posts'][ Beitrag ].
	 * @return array<int, array{ref: string, title: string, reason: string, successor: array}>
	 */
	public static function successors( array $findings, string $content ): array {
		$out = array();
		foreach ( $findings as $f ) {
			$s = $f['successor'] ?? null;
			if ( 'open' !== ( $f['status'] ?? '' ) || 'box' !== ( $f['placement'] ?? 'box' ) || ! is_array( $s ) || '' === (string) ( $s['productId'] ?? '' ) ) {
				continue;
			}
			$ref   = (string) ( $f['ref'] ?? '' );
			$value = preg_replace( '/^[a-z]+:/', '', $ref );
			if ( '' === $value || false === stripos( $content, (string) $value ) || str_contains( $content, (string) $s['productId'] ) ) {
				continue;
			}
			$out[] = array(
				'ref'       => $ref,
				'title'     => (string) ( $f['title'] ?? '' ),
				'reason'    => (string) ( $f['reason'] ?? '' ),
				'successor' => $s,
			);
		}
		return $out;
	}

	/**
	 * Ergebnis je Produkt. Reine Funktion bis auf die Beitragstitel (testbar über $post_info).
	 *
	 * @param array<int, array>    $items     Presenter-Items.
	 * @param array<string, array> $watch     PostCheck::WATCH_OPTION['products'].
	 * @param callable|null        $post_info Beitrags-ID → array{title, link}|null (Standard: WordPress).
	 * @return array<int, array>
	 */
	public static function summarize( array $items, array $watch, string $content, int $post_id, ?callable $post_info = null ): array {
		$post_info ??= static function ( int $id ): ?array {
			if ( 'publish' !== get_post_status( $id ) ) {
				return null;
			}
			return array(
				'title' => (string) get_the_title( $id ),
				'link'  => (string) get_permalink( $id ),
			);
		};
		$out  = array();
		$seen = array();
		foreach ( $items as $item ) {
			$id = (string) ( $item['original']['id'] ?? $item['product']['id'] ?? '' );
			if ( '' === $id || isset( $seen[ $id ] ) ) {
				continue;
			}
			$seen[ $id ] = true;
			$best        = is_array( $item['best'] ?? null ) ? $item['best'] : null;
			$status      = empty( $item['purchasable'] ) ? 'dead' : ( ! empty( $item['replaced'] ) ? (string) ( $item['relation'] ?? 'replacement' ) : 'ok' );
			$links       = array();
			foreach ( array_map( 'intval', (array) ( $watch[ $id ]['posts'] ?? array() ) ) as $other ) {
				if ( $other === $post_id || count( $links ) >= self::MAX_LINKS ) {
					continue;
				}
				$info = $post_info( $other );
				if ( ! $info || '' === $info['link'] ) {
					continue;
				}
				// Schon verlinkt? Dann kein Vorschlag (Permalink oder ?p=ID im Inhalt)
				$linked  = str_contains( $content, $info['link'] ) || (bool) preg_match( '/[?&]p=' . $other . '\b/', $content );
				$links[] = array(
					'id'     => $other,
					'title'  => $info['title'],
					'link'   => $info['link'],
					'linked' => $linked,
				);
			}
			$out[] = array(
				'id'        => $id,
				'title'     => (string) ( $item['original']['title'] ?? $item['product']['title'] ?? $id ),
				'status'    => $status,
				'statusText' => (string) ( $item['status_label'] ?? '' ),
				'shownAs'   => ! empty( $item['replaced'] ) ? (string) ( $item['product']['title'] ?? '' ) : '',
				// Kennung des Ersatzes – für „Nachfolger einsetzen“ in der Seitenleiste
				'shownAsId' => ! empty( $item['replaced'] ) ? (string) ( $item['product']['id'] ?? '' ) : '',
				'price'     => $best ? (string) ( $best['price']['formatted'] ?? '' ) : '',
				'shop'      => $best ? (string) ( $best['shop']['name'] ?? '' ) : '',
				'drop'      => $best && isset( $best['priceInsight']['dropPercent'] ) ? (int) $best['priceInsight']['dropPercent'] : null,
				'posts'     => $links,
			);
		}
		// Probleme zuerst
		$rank = static fn( array $r ): int => 'dead' === $r['status'] ? 0 : ( 'ok' === $r['status'] ? 2 : 1 );
		usort( $out, static fn( $a, $b ) => $rank( $a ) <=> $rank( $b ) );
		return $out;
	}

	/** Texte der Seitenleiste – über PHP übersetzt. */
	private static function strings(): array {
		return array(
			'title'      => __( 'affilinode: products in this post', 'affilinode' ),
			'check'      => __( 'Check now', 'affilinode' ),
			'checking'   => __( 'Checking …', 'affilinode' ),
			'none'       => __( 'No affilinode boxes in this post.', 'affilinode' ),
			'failed'     => __( 'Check failed:', 'affilinode' ),
			'ok'         => __( 'in stock', 'affilinode' ),
			'dead'       => __( 'no offer in stock', 'affilinode' ),
			'successor'  => __( 'successor is shown', 'affilinode' ),
			'replacement' => __( 'replacement is shown', 'affilinode' ),
			'dropped'    => __( 'Price dropped', 'affilinode' ),
			'links'      => __( 'Also in these posts – link to them?', 'affilinode' ),
			'linked'     => __( 'already linked', 'affilinode' ),
			'copy'       => __( 'Copy link', 'affilinode' ),
			'copied'     => __( 'Link copied', 'affilinode' ),
			'hint'       => __( 'Link suggestions are available after the post check has run once.', 'affilinode' ),
			'replace'    => __( 'Replace with the replacement shown', 'affilinode' ),
			/* translators: %d: number of replaced boxes (singular; the script picks the form by the number) */
			'replaced'     => _n( 'Replaced in %d box. Remember to save.', 'Replaced in %d boxes. Remember to save.', 1, 'affilinode' ),
			/* translators: %d: number of replaced boxes (plural; the script picks the form by the number) */
			'replacedMany' => _n( 'Replaced in %d box. Remember to save.', 'Replaced in %d boxes. Remember to save.', 2, 'affilinode' ),
			'notFound'   => __( 'The identifier is not in the post in this form (e.g. entered as ASIN or EAN) – please change it in the box by hand.', 'affilinode' ),
			// Nachfolger-Hinweis (#127)
			/* translators: %d: number of products (singular; the script picks the form by the number) */
			'succNotice'     => _n( 'affilinode: A successor is available for %d product in this post.', 'affilinode: A successor is available for %d products in this post.', 1, 'affilinode' ),
			/* translators: %d: number of products (plural; the script picks the form by the number) */
			'succNoticeMany' => _n( 'affilinode: A successor is available for %d product in this post.', 'affilinode: A successor is available for %d products in this post.', 2, 'affilinode' ),
			'succShow'       => __( 'Show in the sidebar', 'affilinode' ),
			'succTitle'      => __( 'Successor available', 'affilinode' ),
			'succReleased'   => __( 'Release date', 'affilinode' ),
			'succPrice'      => __( 'Best price', 'affilinode' ),
			'succEvidence'   => __( 'Evidence:', 'affilinode' ),
			'succReplace'    => __( 'Replace with successor', 'affilinode' ),
			'succAdd'        => __( 'Add successor box', 'affilinode' ),
			'succAdded'      => __( 'Successor box added below. Remember to save.', 'affilinode' ),
			'succHide'       => __( 'Ignore', 'affilinode' ),
			'succHidden'     => __( 'Hidden – it will no longer be suggested for this post.', 'affilinode' ),
			'noOffer'        => __( 'no offer', 'affilinode' ),
		);
	}
}
