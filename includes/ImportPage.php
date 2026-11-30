<?php
/**
 * „Produkt-Import“: Produkte anfordern, die der Katalog noch nicht kennt.
 *
 * Eine Zeile je Produkt – ASIN, EAN/GTIN, Amazon-Adresse oder schlicht der Name. affilinode sucht
 * daraufhin in den angebundenen Shops (`POST /v1/product-requests`) und legt eindeutige Treffer an.
 *
 * Zwei Dinge, die diese Seite bewusst deutlich macht:
 *
 * 1. **Ein Auftrag kostet etwas.** Er löst echte Shop-Anfragen aus und zählt gegen ein Tageskontingent,
 *    das sich alle Sites des Mandanten teilen. Deshalb gibt es kein „alles importieren“, sondern eine
 *    sichtbare Obergrenze je Durchgang.
 * 2. **Mehrdeutiges wird nicht geraten.** Findet die Suche mehrere gleich gute Treffer, steht die Zeile
 *    auf „Auswahl nötig“ und zeigt die Kandidaten – entschieden wird von einem Menschen.
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class ImportPage {

	public const SLUG   = 'affiliate-central-import';
	public const HANDLE = 'affilinode-import';
	public const NONCE  = 'affilinode_import';

	/** Gemeinsamer Import-Kern (assets/js/import-core.js) für diese Seite und den Shortcode-Generator. */
	public const CORE_HANDLE = 'affilinode-import-core';

	/**
	 * Höchstens so viele Zeilen je Durchgang. Nicht technisch begründet, sondern als Bremse: Das
	 * Tageskontingent für Aufträge liegt bei einigen Hundert und gilt für den ganzen Mandanten.
	 */
	public const MAX_LINES = 50;

	/** Sekunden, die der Server auf ein Ergebnis wartet, bevor er den Auftrag als „läuft“ zurückgibt. */
	private const WAIT = 12;

	private static string $hook = '';

	public static function register_hooks(): void {
		if ( ! is_admin() || is_network_admin() ) {
			return;
		}
		add_action( 'admin_menu', array( self::class, 'menu' ), 10 );
		add_action( 'admin_enqueue_scripts', array( self::class, 'assets' ) );
		add_action( 'wp_ajax_affilinode_import', array( self::class, 'ajax_import' ) );
		add_action( 'wp_ajax_affilinode_import_status', array( self::class, 'ajax_status' ) );
		add_action( 'wp_ajax_affilinode_import_select', array( self::class, 'ajax_select' ) );
		add_action( 'wp_ajax_affilinode_import_pending', array( self::class, 'ajax_pending' ) );
		add_action( 'wp_ajax_affilinode_import_reject', array( self::class, 'ajax_reject' ) );
	}

	public static function menu(): void {
		self::$hook = Menu::submenu(
			self::SLUG,
			__( 'Product import', 'affilinode' ),
			__( 'Product import', 'affilinode' ),
			'edit_posts',
			array( self::class, 'page' ),
			Menu::ORDER['import']
		);
	}

	public static function page(): void {
		$settings  = Settings::all();
		$connected = '' !== Settings::api_key( $settings );
		?>
		<div class="wrap acp-admin">
			<?php Menu::header( self::SLUG, __( 'Product import', 'affilinode' ) ); ?>

			<?php if ( ! $connected ) : ?>
				<div class="notice is-dismissible notice-warning">
					<p>
						<?php esc_html_e( 'Not connected to affilinode yet: the API key is missing.', 'affilinode' ); ?>
						<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . Admin::SLUG ) ); ?>"><?php esc_html_e( 'Set up now', 'affilinode' ); ?></a>
					</p>
				</div>
			<?php else : ?>
				<h2 class="nav-tab-wrapper acp-settings__tabs">
					<a href="#acp-import-new" class="nav-tab nav-tab-active" data-acp-view="new"><?php esc_html_e( 'New products', 'affilinode' ); ?></a>
					<a href="#acp-import-open" class="nav-tab" data-acp-view="open"><?php esc_html_e( 'Open choices', 'affilinode' ); ?></a>
				</h2>
				<div class="acp-settings__panel">
					<div id="acp-import-root" class="acp-import"></div>
					<div id="acp-pending-root" class="acp-import" hidden></div>
				</div>
				<noscript><p><?php esc_html_e( 'The import requires JavaScript.', 'affilinode' ); ?></p></noscript>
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
		wp_enqueue_style( ProductsPage::HANDLE, plugins_url( 'assets/css/admin.css', FILE ), array(), VERSION );
		self::enqueue_core();
		wp_enqueue_script( self::HANDLE, plugins_url( 'assets/js/admin-import.js', FILE ), array( self::CORE_HANDLE ), VERSION, true );
		wp_enqueue_script( self::HANDLE . '-pending', plugins_url( 'assets/js/admin-pending.js', FILE ), array( self::HANDLE ), VERSION, true );
	}

	/**
	 * Gemeinsamer Kern des Imports (assets/js/import-core.js, #117): Aufträge anlegen, verfolgen, auswählen,
	 * ablehnen – für diese Seite und für den Shortcode-Generator (Block, klassischer Editor, Format-Knopf).
	 * Nur mit API-Schlüssel und für Benutzer, die importieren dürfen (wie die AJAX-Aktionen unten).
	 *
	 * @return bool Ob der Kern bereitsteht.
	 */
	public static function enqueue_core(): bool {
		if ( ! self::can_import() ) {
			return false;
		}
		if ( wp_script_is( self::CORE_HANDLE, 'enqueued' ) ) {
			return true;
		}
		$settings = Settings::all();
		wp_enqueue_script( self::CORE_HANDLE, plugins_url( 'assets/js/import-core.js', FILE ), array(), VERSION, true );
		wp_localize_script(
			self::CORE_HANDLE,
			'affilinodeImport',
			array(
				'ajaxUrl'  => admin_url( 'admin-ajax.php' ),
				'nonce'    => wp_create_nonce( self::NONCE ),
				'maxLines'  => self::MAX_LINES,
				'country'   => (string) $settings['country'],
				// Übernehmen und Ablehnen (alle Aufträge des Schlüssels) nur mit publish_posts – wie ajax_select/ajax_reject
				'canDecide' => self::can_decide(),
				'i18n'      => self::i18n(),
			)
		);
		return true;
	}

	/** Darf der aktuelle Benutzer Produkte importieren? (verbunden + edit_posts, wie die AJAX-Aktionen) */
	public static function can_import(): bool {
		return current_user_can( 'edit_posts' ) && '' !== Settings::api_key();
	}

	/**
	 * Darf der aktuelle Benutzer Aufträge entscheiden (Treffer übernehmen, ablehnen)? Die Aufträge gehören dem
	 * API-Schlüssel der Site, nicht dem Benutzer – Mitarbeiter (edit_posts) entschieden sonst auch über Aufträge
	 * anderer (Audit Niedrig 5). Deshalb publish_posts (Autoren, Redakteure, Administratoren).
	 */
	public static function can_decide(): bool {
		return current_user_can( 'publish_posts' );
	}

	/**
	 * @return array<string, string>
	 */
	private static function i18n(): array {
		return array(
			'placeholder'  => __( "B0CXYZ1234\n4059952512345\nhttps://www.amazon.com/dp/B0…\nAqara water leak sensor", 'affilinode' ),
			'start'        => __( 'Start import', 'affilinode' ),
			'running'      => __( 'Running …', 'affilinode' ),
			'queued'       => __( 'Queued', 'affilinode' ),
			'searching'    => __( 'Searching', 'affilinode' ),
			'selecting'    => __( 'AI is checking the matches', 'affilinode' ),
			'completed'    => __( 'Created', 'affilinode' ),
			'needsChoice'  => __( 'Choice needed', 'affilinode' ),
			'notFound'     => __( 'Not found', 'affilinode' ),
			'failed'       => __( 'Failed', 'affilinode' ),
			'choose'       => __( 'Use this one', 'affilinode' ),
			'shortcode'    => __( 'Shortcode', 'affilinode' ),
			'copy'         => __( 'Copy', 'affilinode' ),
			'copied'       => __( 'Copied', 'affilinode' ),
			/* translators: %d: maximum number of lines */
			'tooMany'      => __( 'At most %d lines per run.', 'affilinode' ),
			'empty'        => __( 'Please enter at least one line.', 'affilinode' ),
			'quota'        => __( 'The daily quota for requests is used up. It continues tomorrow.', 'affilinode' ),
			'error'        => __( 'The request failed.', 'affilinode' ),
			'stillRunning' => __( 'The request keeps running. You may close the page – the result then appears under “Open choices” or in the dashboard.', 'affilinode' ),
			'openTitle'    => __( 'Requests where several matches fit equally well. Our automatic selection deliberately left these open.', 'affilinode' ),
			'openEmpty'    => __( 'Nothing open – all requests are decided.', 'affilinode' ),
			'openReload'   => __( 'Reload', 'affilinode' ),
			'reject'       => __( 'None fits', 'affilinode' ),
			'rejected'     => __( 'Rejected', 'affilinode' ),
			'rejectAsk'    => __( 'Close this request without a product?', 'affilinode' ),
			'aiSays'       => __( 'AI assessment', 'affilinode' ),
			'created'      => __( 'Requested', 'affilinode' ),
			/* translators: %d: number of items in a multipack, e.g. 2 */
			'pack'         => __( '%d-pack', 'affilinode' ),
			'packChoose'   => __( 'Add as multipack', 'affilinode' ),
			'packSingle'   => __( 'Single product', 'affilinode' ),
			'packAuto'     => __( 'Matching single product in the account', 'affilinode' ),
			'noDecide'     => __( 'Only users who may publish posts can choose a match. The request stays under “Open choices”.', 'affilinode' ),
			'packNeedsSingle' => __( 'A multipack never becomes a product of its own. There is no matching single product in the account yet – choose the single product in the list or import it first.', 'affilinode' ),
		);
	}

	/**
	 * Eine Eingabezeile zu einem `input`-Objekt der API machen.
	 *
	 * Die Erkennung ist absichtlich streng: Eine ASIN hat genau zehn Zeichen, eine GTIN 8, 12, 13 oder
	 * 14 Ziffern. Alles andere geht als Freitext durch – lieber eine unnötige Suche als eine Zeile, die
	 * als falsche Kennung interpretiert wird und ein fremdes Produkt anlegt.
	 *
	 * @return array<string, string>
	 */
	public static function parse_line( string $line ): array {
		$line = trim( $line );
		if ( '' === $line ) {
			return array();
		}
		if ( preg_match( '#^https?://#i', $line ) ) {
			return array( 'url' => $line );
		}
		$digits = preg_replace( '/[\s-]+/', '', $line );
		if ( is_string( $digits ) && preg_match( '/^\d{8}$|^\d{12,14}$/', $digits ) ) {
			return array( 'gtin' => $digits );
		}
		if ( preg_match( '/^B0[A-Z0-9]{8}$/', strtoupper( $line ) ) ) {
			return array( 'asin' => strtoupper( $line ) );
		}
		return array( 'query' => $line );
	}

	/** AJAX: einen Auftrag anlegen (eine Zeile). */
	public static function ajax_import(): void {
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'affilinode' ) ), 403 );
		}
		check_ajax_referer( self::NONCE );
		$line =isset( $_POST['line'] ) ? sanitize_text_field( wp_unslash( $_POST['line'] ) ) : '';
		$input = self::parse_line( $line );
		if ( ! $input ) {
			wp_send_json_error( array( 'message' => __( 'Empty line.', 'affilinode' ) ), 200 );
		}

		$settings = Settings::all();
		$client   = new Client( Settings::api_key( $settings ), self::WAIT + 8 );

		$options = array(
			// `auto`: nur eindeutige Treffer werden angelegt, Mehrdeutiges kommt als Auswahl zurück.
			'selection' => 'auto',
			'countries' => array( (string) $settings['country'] ),
		);

		/*
		 * Idempotenz-Schlüssel aus Site und Zeile: Wer denselben Import zweimal startet (Neuladen,
		 * doppelter Klick), bekommt denselben Auftrag zurück statt eines zweiten, der erneut Kontingent
		 * kostet. Der Hash hält den Schlüssel kurz und gibt nichts über den Inhalt preis.
		 */
		$key = 'wp-' . substr( md5( home_url( '/' ) . '|' . $line ), 0, 24 );

		$result = $client->create_request( $input, $options, $key, self::WAIT );
		if ( ! $result['ok'] ) {
			$message = 429 === (int) $result['code']
				? __( 'The daily quota for requests is used up.', 'affilinode' )
				: (string) ( $result['error'] ?? '' );
			wp_send_json_error(
				array(
					'message' => $message,
					'code'    => (int) $result['code'],
					'reason'  => self::reason( $result ),
				),
				200
			);
		}
		wp_send_json_success( $result['data'] ?? array() );
	}

	/** AJAX: Stand eines laufenden Auftrags. */
	public static function ajax_status(): void {
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'affilinode' ) ), 403 );
		}
		check_ajax_referer( self::NONCE );
		$id =isset( $_POST['id'] ) ? sanitize_text_field( wp_unslash( $_POST['id'] ) ) : '';
		if ( ! preg_match( '/^[0-9a-f-]{36}$/i', $id ) ) {
			wp_send_json_error( array( 'message' => __( 'Unknown request.', 'affilinode' ) ), 200 );
		}
		$settings = Settings::all();
		$result   = ( new Client( Settings::api_key( $settings ), 15 ) )->request_status( $id );
		if ( ! $result['ok'] ) {
			wp_send_json_error( array( 'message' => (string) ( $result['error'] ?? '' ) ), 200 );
		}
		wp_send_json_success( $result['data'] ?? array() );
	}

	/**
	 * AJAX: offene Auswahlfälle holen.
	 *
	 * Nur `needs_selection` – das sind die Aufträge, bei denen ohne einen Menschen nichts weitergeht.
	 * Alles andere ist entweder erledigt oder läuft noch von allein.
	 */
	public static function ajax_pending(): void {
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'affilinode' ) ), 403 );
		}
		check_ajax_referer( self::NONCE );
		$settings = Settings::all();
		$cursor  = isset( $_POST['cursor'] ) ? sanitize_text_field( wp_unslash( $_POST['cursor'] ) ) : '';
		$result   = ( new Client( Settings::api_key( $settings ), 15 ) )
			->list_requests( 'needs_selection', 25, $cursor );
		if ( ! $result['ok'] ) {
			wp_send_json_error(
				array(
					'message' => (string) ( $result['error'] ?? '' ),
					// 404 heißt hier: Der Server ist älter als dieser Endpunkt.
					'code'    => (int) $result['code'],
				),
				200
			);
		}
		wp_send_json_success( $result['data'] ?? array() );
	}

	/** AJAX: einen Auftrag abschließen, ohne einen Treffer zu übernehmen. */
	public static function ajax_reject(): void {
		if ( ! self::can_decide() ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'affilinode' ) ), 403 );
		}
		check_ajax_referer( self::NONCE );
		$id =isset( $_POST['id'] ) ? sanitize_text_field( wp_unslash( $_POST['id'] ) ) : '';
		if ( ! preg_match( '/^[0-9a-f-]{36}$/i', $id ) ) {
			wp_send_json_error( array( 'message' => __( 'Unknown request.', 'affilinode' ) ), 200 );
		}
		$settings = Settings::all();
		$result   = ( new Client( Settings::api_key( $settings ), 15 ) )
			->reject_request( $id, __( 'Rejected in the WordPress import', 'affilinode' ) );
		if ( ! $result['ok'] ) {
			wp_send_json_error( array( 'message' => (string) ( $result['error'] ?? '' ) ), 200 );
		}
		wp_send_json_success( $result['data'] ?? array() );
	}

	/** AJAX: bei „Auswahl nötig“ einen Kandidaten übernehmen. */
	public static function ajax_select(): void {
		if ( ! self::can_decide() ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'affilinode' ) ), 403 );
		}
		check_ajax_referer( self::NONCE );
		$id        =isset( $_POST['id'] ) ? sanitize_text_field( wp_unslash( $_POST['id'] ) ) : '';
		$candidate = isset( $_POST['candidate'] ) ? sanitize_text_field( wp_unslash( $_POST['candidate'] ) ) : '';
		// Mehrstück-Kandidat (#117): Einzelkandidat derselben Auswahl, dem das Pack zugeordnet wird
		$single = isset( $_POST['single'] ) ? sanitize_text_field( wp_unslash( $_POST['single'] ) ) : '';
		if ( ! preg_match( '/^[0-9a-f-]{36}$/i', $id ) || '' === $candidate ) {
			wp_send_json_error( array( 'message' => __( 'Unknown request or candidate.', 'affilinode' ) ), 200 );
		}
		$settings = Settings::all();
		$result   = ( new Client( Settings::api_key( $settings ), 20 ) )->select_candidate( $id, $candidate, '', $single );
		if ( ! $result['ok'] ) {
			wp_send_json_error(
				array(
					'message' => (string) ( $result['error'] ?? '' ),
					'code'    => (int) $result['code'],
					'reason'  => self::reason( $result ),
				),
				200
			);
		}
		wp_send_json_success( $result['data'] ?? array() );
	}

	/**
	 * Fehlercode der API (z. B. `pack_needs_single`, `quota_exceeded`), damit Oberflächen eigene, übersetzte
	 * Hinweise zeigen können statt den Text des Servers.
	 *
	 * @param array<string, mixed> $result Antwort von Client::send().
	 */
	public static function reason( array $result ): string {
		$code = is_array( $result['data'] ?? null ) && is_array( $result['data']['error'] ?? null ) ? ( $result['data']['error']['code'] ?? '' ) : '';
		return is_string( $code ) ? sanitize_key( $code ) : '';
	}
}
