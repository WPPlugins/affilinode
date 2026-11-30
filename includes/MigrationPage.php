<?php
/**
 * Admin-Seite „Umzug“: Wechsel vom Affiliate Toolkit (ATKP), von AAWP oder von AffiliateTheme.
 * Je Quelle und Unterseite: Analyse, Übertragung in Häppchen (fortsetzbar, mit Fortschritt und Stopp), Reset.
 *
 * - ATKP: POST /v1/migration/atkp mit Produkten und Listen, Stand aus GET /v1/migration/atkp/status.
 * - AAWP und AffiliateTheme: Der ATKP-Endpunkt ist nicht generisch (Kennungen atkp:<Post-ID>, ATKP-Slots und -Shops,
 *   siehe MigrationRequests.php). Diese Quellen brauchen keine Zuordnung auf dem Server, weil ihre Shortcodes lokal
 *   auf asin:/gtin: aufgelöst werden. Übertragen wird deshalb über Produkt-Aufträge (POST /v1/product-requests, wie
 *   der Produkt-Import): eine ASIN/EAN – ersatzweise der Produkttitel – je Auftrag, mit Idempotenz-Schlüssel.
 *   Mehrdeutige Treffer landen im Produkt-Import unter „Offene Auswahl“; das Tageskontingent der Aufträge gilt.
 *
 * Multisite: Netzwerkverwaltung → affilinode → Umzug (manage_network_options), ein gemeinsamer API-Key aus den
 * Netzwerk-Einstellungen. Einzelseite: affilinode → Umzug (manage_options).
 * Beitragsinhalte werden nicht verändert – die Kompatibilitäts-Shortcodes (Atkp.php, Aawp.php, AffiliateTheme.php)
 * zeigen die alten Shortcodes mit Daten aus affilinode.
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class MigrationPage {

	public const SLUG     = 'affiliate-central-atkp-migration';
	public const HANDLE   = 'affilinode-migration';
	private const NONCE   = 'affilinode_atkp';
	private const PROGRESS = 'affilinode_atkp_migration';
	private const ACTIONS = array( 'analyse', 'transfer', 'status', 'reset', 'scan', 'rewrite', 'undo', 'resolve' );

	/**
	 * Quellen des Umzugs; atkp überträgt über den eigenen Endpunkt, die übrigen über Produkt-Aufträge. Lasso, AmaLinks
	 * Pro, ASA und Amazon-Links (#77) lassen sich zusätzlich in den Beiträgen umschreiben (PostRewrite.php).
	 */
	public const SOURCES = array( 'atkp', 'aawp', 'affiliatetheme', 'lasso', 'amalinks', 'asa', 'sitestripe' );

	/** Beiträge je Abfrage beim Durchsuchen der Inhalte. */
	private const SCAN_CHUNK = 200;

	/** Höchstens so viele Beiträge durchsucht die Analyse (danach „mindestens“). */
	private const SCAN_MAX = 20000;

	/** Post-Status, deren Inhalte durchsucht werden. */
	private const CONTENT_STATUS = array( 'publish', 'future', 'draft', 'pending', 'private' );

	private static string $hook = '';

	public static function register_hooks(): void {
		if ( ! is_admin() ) {
			return;
		}
		if ( is_multisite() ) {
			add_action( 'network_admin_menu', array( self::class, 'network_menu' ) );
		} else {
			add_action( 'admin_menu', array( self::class, 'site_menu' ), 10 );
		}
		add_action( 'admin_enqueue_scripts', array( self::class, 'assets' ) );
		foreach ( self::ACTIONS as $action ) {
			add_action( 'wp_ajax_affilinode_atkp_' . $action, array( self::class, 'ajax_' . $action ) );
		}
	}

	/**
	 * Im Netzwerk-Admin ist die Migration der erste Eintrag und bekommt deshalb den Slug des
	 * Hauptmenüs (siehe Menu::SLUG) – Produkte gibt es dort nicht, die gehören einer Site.
	 */
	public static function network_menu(): void {
		self::$hook = Menu::submenu(
			Menu::SLUG,
			__( 'Move to affilinode', 'affilinode' ),
			__( 'Move', 'affilinode' ),
			'manage_network_options',
			array( self::class, 'page' ),
			Menu::ORDER['migration']
		);
	}

	public static function site_menu(): void {
		self::$hook = Menu::submenu(
			self::SLUG,
			__( 'Move to affilinode', 'affilinode' ),
			__( 'Move', 'affilinode' ),
			'manage_options',
			array( self::class, 'page' ),
			Menu::ORDER['migration']
		);
	}

	public static function capability(): string {
		return is_multisite() ? 'manage_network_options' : 'manage_options';
	}

	/** Einstellungen mit dem API-Key für die Migration: im Multisite die Netzwerk-Werte (ein Key für alle Unterseiten). */
	private static function client(): Client {
		$settings = is_multisite() ? Settings::network() : Settings::all();
		return new Client( Settings::api_key( $settings ), 60 );
	}

	/**
	 * @param string $hook_suffix Admin-Seite.
	 */
	public static function assets( $hook_suffix ): void {
		if ( '' === self::$hook || $hook_suffix !== self::$hook ) {
			return;
		}
		wp_enqueue_script( self::HANDLE, plugins_url( 'assets/js/migration.js', FILE ), array(), VERSION, true );
		wp_localize_script(
			self::HANDLE,
			'affilinodeMigration',
			array(
				'ajaxUrl'   => admin_url( 'admin-ajax.php' ),
				'nonce'     => wp_create_nonce( self::NONCE ),
				'multisite' => is_multisite(),
				'blogs'     => self::blogs(),
				'sources'   => self::sources(),
				'progress'  => array_combine(
					self::SOURCES,
					array_map( static fn( string $source ) => (object) array_map( array( self::class, 'public_state' ), self::progress( $source ) ), self::SOURCES )
				),
				'i18n'      => self::i18n(),
			)
		);
	}

	/**
	 * Quellen für die Auswahl auf der Seite.
	 *
	 * @return array<int, array{key: string, label: string, intro: string, details: string, phases: string[], status: bool}>
	 */
	private static function sources(): array {
		return array(
			array(
				'key'     => 'atkp',
				'label'   => __( 'Affiliate Toolkit (ATKP)', 'affilinode' ),
				'intro'   => __( 'Transfers ATKP products and lists to affilinode. Products are merged by ASIN; affilinode loads unknown ASINs from Amazon in the background. Post content stays unchanged: the shortcodes [atkp_product] and [atkp_list] then show the data from affilinode (compatibility mode).', 'affilinode' ),
				'details' => __( 'Transferred are titles, ASINs or feed product IDs, EANs, ISBNs, lists and, optionally, the descriptions of the product posts. Credentials, API keys and feed URLs of the ATKP shops are neither read nor transferred. Awin shops are not created: data feed products are assigned to existing Awin shops with the same advertiser ID. The tracking IDs of the ATKP shops (Amazon tracking ID, Awin clickref, eBay campaign ID) are reported to affilinode so that the reports assign sales with them to this subsite; the most used one becomes the tracking ID of the links if none is set there yet.', 'affilinode' ),
				'phases'  => array( 'products', 'lists' ),
				'status'  => true,
			),
			array(
				'key'     => 'aawp',
				'label'   => __( 'AAWP', 'affilinode' ),
				'intro'   => __( 'Searches all posts for [amazon …] shortcodes and AAWP blocks and the AAWP tables for ASINs, and requests unknown products from affilinode. Post content stays unchanged: once AAWP is deactivated, affilinode shows boxes, text links, fields and tables with its own layouts. Bestseller and new release lists become dynamic Amazon lists: affilinode creates them on first view and updates them at most every 24 hours via your Amazon account.', 'affilinode' ),
				'details' => __( 'Only ASINs are transferred (one product request per ASIN, counted against the daily request quota). Ambiguous matches then appear under Product import → “Open choices”. AAWP credentials and other settings are neither read nor transferred. The tracking ID from the AAWP settings and every tracking_id="…" in [amazon …] shortcodes are reported to affilinode so that the reports assign sales with them to this subsite; the standard tracking ID becomes the tracking ID of the links if none is set there yet. A tracking_id="…" in a shortcode keeps applying to that shortcode.', 'affilinode' ),
				'phases'  => array( 'products' ),
				'status'  => false,
			),
			array(
				'key'     => 'affiliatetheme',
				'label'   => __( 'AffiliateTheme', 'affilinode' ),
				'intro'   => __( 'Reads the AffiliateTheme products (title, ASIN, EAN, shops) and requests them from affilinode. Post content stays unchanged: once another theme is active, affilinode shows [produkte], [produktvergleich], [preisvergleich], [infobox] and [price] with its own layouts.', 'affilinode' ),
				'details' => __( 'One product request per product: ASIN before EAN, without either the product title as a search (counted against the daily request quota). Ambiguous matches then appear under Product import → “Open choices”. Affiliate links, prices and tracking parameters are not transferred.', 'affilinode' ),
				'phases'  => array( 'products' ),
				'status'  => false,
			),
			array(
				'key'         => 'lasso',
				'label'       => __( 'Lasso', 'affilinode' ),
				'intro'       => __( 'Reads the Lasso links (Lasso and Lasso Lite) and requests the Amazon products among them from affilinode. Post content stays unchanged: once Lasso is deactivated, affilinode shows [lasso …] and Lasso blocks with its own boxes, buttons and images. Links to other shops stay links with exactly the same target – affilinode never replaces your other affiliate links.', 'affilinode' ),
				'details'     => __( 'Only ASINs are transferred (one product request per ASIN, counted against the daily request quota). Target URLs of other shops, prices, keys and Lasso settings are neither transferred nor changed. The Amazon tracking IDs found in Lasso links are reported to affilinode for the reports and stay the tracking ID of the respective box.', 'affilinode' ),
				'phases'      => array( 'products' ),
				'status'      => false,
				'rewrite'     => true,
				'rewriteHelp' => __( 'Optional: replace [lasso …], Lasso blocks and Lasso links in the text (data-lasso-id) by affilinode shortcodes for good. Amazon products become affilinode boxes, links to other shops become normal links to the same target (without Lasso the site’s Lasso addresses no longer redirect). A revision is saved before each change; “Undo” restores it as long as the post was not edited afterwards.', 'affilinode' ),
			),
			array(
				'key'         => 'amalinks',
				'label'       => __( 'AmaLinks Pro', 'affilinode' ),
				'intro'       => __( 'Searches all posts for [amalinkspro …] and [amalinkspro_autoshowcase …] and requests their ASINs from affilinode. Post content stays unchanged: once AmaLinks Pro is deactivated, affilinode shows showcases, buttons, text and image links with its own layouts.', 'affilinode' ),
				'details'     => __( 'Only ASINs are transferred (one product request per ASIN, counted against the daily request quota). AmaLinks Pro keys and settings are not transferred. The tracking IDs of the shortcodes (associate-id) and the standard tracking ID from the AmaLinks settings are reported to affilinode for the reports. Comparison tables of AmaLinks Pro are not taken over.', 'affilinode' ),
				'phases'      => array( 'products' ),
				'status'      => false,
				'rewrite'     => true,
				'rewriteHelp' => __( 'Optional: replace the AmaLinks Pro shortcodes by affilinode shortcodes for good. A revision is saved before each change; “Undo” restores it as long as the post was not edited afterwards.', 'affilinode' ),
			),
			array(
				'key'         => 'asa',
				'label'       => __( 'ASA1 / ASA2', 'affilinode' ),
				'intro'       => __( 'Searches all posts for [asa]ASIN[/asa], [asa2 …] and their variants, reads the ASA1 collections and requests the ASINs from affilinode. Post content stays unchanged: once AmazonSimpleAdmin (ASA1) or ASA2 is deactivated, affilinode shows the shortcodes with its own layouts, chosen by the template name.', 'affilinode' ),
				'details'     => __( 'Only ASINs are transferred (one product request per ASIN, counted against the daily request quota). The standard tracking ID from the ASA1 settings and every tracking_id="…" of ASA2 are reported to affilinode for the reports. ASA2 collections and smart collections are not taken over.', 'affilinode' ),
				'phases'      => array( 'products' ),
				'status'      => false,
				'rewrite'     => true,
				'rewriteHelp' => __( 'Optional: replace the ASA shortcodes by affilinode shortcodes for good. A revision is saved before each change; “Undo” restores it as long as the post was not edited afterwards.', 'affilinode' ),
			),
			array(
				'key'         => 'sitestripe',
				'label'       => __( 'Amazon links (SiteStripe)', 'affilinode' ),
				'intro'       => __( 'Finds Amazon links in your posts: text and image links from SiteStripe, old iframe image links, amzn.to short links and Amazon addresses on their own line. The transfer requests their ASINs from affilinode; the links themselves keep working unchanged.', 'affilinode' ),
				'details'     => __( 'Only ASINs are transferred. The tracking IDs of the links (tag=…) are reported to affilinode, so sales with them are assigned to this website. Short links only reveal their product after resolving them (button below).', 'affilinode' ),
				'phases'      => array( 'products' ),
				'status'      => false,
				'rewrite'     => true,
				'rewriteHelp' => __( 'Optional: convert the links into affilinode text links or boxes with current prices – one by one or several at once. Text links stay text links (with the same link text), image and iframe links become boxes. A revision is saved before each change; “Undo” restores it as long as the post was not edited afterwards.', 'affilinode' ),
			),
		);
	}

	public static function page(): void {
		if ( ! current_user_can( self::capability() ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'affilinode' ), 403 );
		}
		$settings = is_multisite() ? Settings::network() : Settings::all();
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Move to affilinode', 'affilinode' ); ?></h1>
			<p><?php esc_html_e( 'Switching from Affiliate Toolkit, AAWP, AffiliateTheme, Lasso, AmaLinks Pro or ASA, or taking over Amazon links: choose the source, analyse, transfer. The old shortcodes stay in the posts and show the data from affilinode once the old plugin or theme is deactivated.', 'affilinode' ); ?></p>
			<?php if ( '' === Settings::api_key( $settings ) ) : ?>
				<div class="notice is-dismissible notice-error"><p><?php esc_html_e( 'The API key is missing. Please enter it in the settings first.', 'affilinode' ); ?></p></div>
			<?php elseif ( ! Policy::plan_allows( 'migration' ) ) : ?>
				<div class="notice is-dismissible notice-warning"><p><?php echo esc_html( Policy::plan_message( 'migration' ) . ' ' . __( 'The analysis still shows what would be transferred.', 'affilinode' ) ); ?></p></div>
			<?php endif; ?>
			<?php if ( Atkp::toolkit_active() ) : ?>
				<div class="notice is-dismissible notice-info"><p><?php esc_html_e( 'Affiliate Toolkit is still active. The transfer works anyway; compatibility mode only takes effect after deactivating it.', 'affilinode' ); ?></p></div>
			<?php endif; ?>
			<?php if ( Aawp::plugin_active() ) : ?>
				<div class="notice is-dismissible notice-info"><p><?php esc_html_e( 'AAWP is still active. The transfer works anyway; affilinode only takes over the [amazon] shortcodes after AAWP is deactivated.', 'affilinode' ); ?></p></div>
			<?php endif; ?>
			<?php if ( AffiliateTheme::theme_active() ) : ?>
				<div class="notice is-dismissible notice-info"><p><?php esc_html_e( 'AffiliateTheme is the active theme. The transfer works anyway; affilinode only takes over the theme’s shortcodes after switching themes.', 'affilinode' ); ?></p></div>
			<?php endif; ?>
			<?php if ( Lasso::plugin_active() || AmaLinks::plugin_active() || Asa::plugin_active( 'asa1' ) || Asa::plugin_active( 'asa2' ) ) : ?>
				<div class="notice is-dismissible notice-info"><p><?php esc_html_e( 'Lasso, AmaLinks Pro or ASA is still active. The transfer works anyway; affilinode only takes over their shortcodes after the plugin is deactivated.', 'affilinode' ); ?></p></div>
			<?php endif; ?>
			<?php self::print_tracking_status(); ?>
			<div id="acp-migration-root"></div>
			<noscript><p><?php esc_html_e( 'The move requires JavaScript.', 'affilinode' ); ?></p></noscript>
		</div>
		<?php
	}

	/**
	 * Stand der gemeldeten Tracking-IDs je Unterseite (TrackingSync): „x Tracking-IDs an affilinode gemeldet, y offen –
	 * Grund“. Nur Unterseiten, für die schon etwas gesammelt wurde; höchstens 50 Zeilen.
	 */
	private static function print_tracking_status(): void {
		$lines = array();
		foreach ( array_slice( self::blogs(), 0, 200 ) as $blog ) {
			$summary = self::in_blog( (int) $blog['id'], static fn() => TrackingSync::summary() );
			if ( $summary['sent'] + $summary['pending'] + $summary['rejected'] > 0 ) {
				$lines[] = array( $blog, $summary );
			}
			if ( count( $lines ) >= 50 ) {
				break;
			}
		}
		if ( ! $lines ) {
			return;
		}
		$multisite = is_multisite();
		?>
		<div class="notice is-dismissible notice-info inline">
			<p><strong><?php esc_html_e( 'Tracking IDs for the reports', 'affilinode' ); ?></strong></p>
			<?php foreach ( $lines as [ $blog, $summary ] ) : ?>
				<p>
					<?php
					echo esc_html( ( $multisite ? $blog['name'] . ': ' : '' ) . TrackingSync::summary_text( $summary ) );
					if ( $summary['conflicts'] > 0 ) {
						echo ' ';
						/* translators: %s: number of values */
						echo esc_html( sprintf( __( '%s also belong to another website in your affilinode account – sales with them stay unassigned.', 'affilinode' ), number_format_i18n( $summary['conflicts'] ) ) );
					}
					?>
				</p>
			<?php endforeach; ?>
			<p class="description"><?php esc_html_e( 'affilinode only uses them to assign sales in the reports. You see and edit them under Sites → Tracking IDs in the affilinode dashboard.', 'affilinode' ); ?></p>
		</div>
		<?php
	}

	// ─── AJAX ────────────────────────────────────────────────────────────────

	private static function guard(): void {
		if ( ! current_user_can( self::capability() ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'affilinode' ) ), 403 );
		}
		if ( false === check_ajax_referer( self::NONCE, 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Session expired. Please reload the page.', 'affilinode' ) ), 403 );
		}
	}

	/** Blog-ID aus der Anfrage; muss zu den bekannten Unterseiten gehören. */
	private static function requested_blog(): int {
		$blog_id = isset( $_POST['blog'] ) ? absint( wp_unslash( $_POST['blog'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() hat Recht und Nonce schon geprüft
		$known   = array_column( self::blogs(), 'id' );
		if ( ! in_array( $blog_id, $known, true ) ) {
			wp_send_json_error( array( 'message' => __( 'Unknown subsite.', 'affilinode' ) ), 400 );
		}
		return $blog_id;
	}

	/** Quelle aus der Anfrage (atkp, aawp, affiliatetheme); ohne Angabe atkp wie bisher. */
	private static function requested_source(): string {
		$source = isset( $_POST['source'] ) ? sanitize_key( wp_unslash( $_POST['source'] ) ) : 'atkp'; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() hat Recht und Nonce schon geprüft
		if ( ! in_array( $source, self::SOURCES, true ) ) {
			wp_send_json_error( array( 'message' => __( 'Unknown source.', 'affilinode' ) ), 400 );
		}
		return $source;
	}

	public static function ajax_analyse(): void {
		self::guard();
		wp_send_json_success( self::analyse_source( self::requested_blog(), self::requested_source() ) );
	}

	/**
	 * Analyse einer Quelle für eine Unterseite (Seite und WP-CLI `wp affilinode migrate --analyse`).
	 *
	 * @return array<string, mixed>
	 */
	public static function analyse_source( int $blog_id, string $source ): array {
		return self::in_blog(
			$blog_id,
			static fn() => match ( $source ) {
				'aawp'           => self::analyse_aawp(),
				'affiliatetheme' => self::analyse_affiliatetheme(),
				'lasso', 'amalinks', 'asa', 'sitestripe' => self::analyse_links( $source ),
				default          => self::analyse(),
			}
		);
	}

	/**
	 * Nächstes Häppchen übertragen (Seite und WP-CLI). Die Prüfung des Tarifs macht der Aufrufer.
	 *
	 * @param string    $phase        products|lists (Listen nur beim Affiliate Toolkit).
	 * @param bool|null $with_content Beschreibungen der Produkt-Beiträge mit übertragen (nur Affiliate Toolkit, Phase products); null = Standard (an, Filter affilinode_atkp_with_content).
	 * @return array<string, mixed> ok, code, done, progress, open bzw. message.
	 */
	public static function transfer_step( int $blog_id, string $source, string $phase = 'products', ?bool $with_content = null, bool $link_only = false ): array {
		$with_content = $with_content ?? (bool) Hooks::filter( 'atkp_with_content', true );
		return self::in_blog( $blog_id, static fn() => 'atkp' === $source ? self::transfer( $blog_id, 'lists' === $phase ? 'lists' : 'products', $with_content ) : self::transfer_requests( $blog_id, $source, $link_only ) );
	}

	/**
	 * Amazon-Links ohne Amazon-Schnittstelle übernehmen („Amazon (nur Link)“): bis zu 50 ASINs der Warteschlange in einem
	 * Aufruf. Das Land stammt aus der Adresse, sonst aus der Endung der Tracking-ID – nur, wo es unter den Ländern der
	 * Website eindeutig ist (AmazonLinks::country_of_tag()); sonst gilt das Land der Website. Der Server ordnet die ASIN
	 * einem vorhandenen oder zentralen Produkt zu und legt nie ein Produkt mit erfundenem Titel an.
	 *
	 * @param Client                            $client Client.
	 * @param array<int, array<string, string>> $queue  Warteschlange (id, title, country, tag).
	 * @param int                               $limit  Einträge je Aufruf (höchstens 50).
	 * @return array{0: array, 1: array, 2: array<string, int>, 3: int, 4: ?array} Rest der Warteschlange, Einträge, Zähler, Anzahl, Fehler.
	 */
	private static function transfer_link_only( Client $client, array $queue, int $limit ): array {
		$take      = array_splice( $queue, 0, max( 1, min( 50, $limit ) ) );
		$countries = Geo::allowed( (string) Settings::get( 'country' ) );
		$send      = array();
		foreach ( $take as $entry ) {
			$asin = strtoupper( (string) preg_replace( '/^asin:/i', '', (string) $entry['id'] ) );
			if ( ! MigrationRequests::is_asin( $asin ) ) {
				continue;
			}
			$country = strtoupper( (string) ( $entry['country'] ?? '' ) );
			if ( '' === $country ) {
				$country = AmazonLinks::country_of_tag( (string) ( $entry['tag'] ?? '' ), $countries );
			}
			$send[ $asin ] = array( 'asin' => $asin ) + ( '' !== $country ? array( 'country' => $country ) : array() );
		}
		if ( ! $send ) {
			return array( $queue, array(), array(), count( $take ), null );
		}
		$response = $client->amazon_links( array_values( $send ) );
		if ( ! $response['ok'] ) {
			$code = (int) $response['code'];
			if ( 429 === $code || 0 === $code || $code >= 500 || 401 === $code || 402 === $code || 403 === $code ) {
				// Einträge bleiben in der Warteschlange – „Fortsetzen“ macht genau hier weiter
				return array(
					array_merge( $take, $queue ),
					array(),
					array(),
					0,
					array(
						'ok'      => false,
						'code'    => 0 === $code ? 502 : $code,
						'quota'   => 429 === $code,
						'message' => (string) $response['error'],
					),
				);
			}
			// Eingabe abgelehnt: als nicht zugeordnet zählen und weiter
			$results = array();
			foreach ( array_keys( $send ) as $asin ) {
				$results[] = array(
					'asin'   => (string) $asin,
					'status' => 'failed',
					'reason' => 'invalid',
				);
			}
		} else {
			$results = (array) ( $response['data']['results'] ?? array() );
		}
		$items   = array();
		$summary = array();
		foreach ( $results as $result ) {
			$status = 'mapped' === ( $result['status'] ?? '' ) ? 'mapped' : 'unmapped';
			$reason = 'mapped' === $status ? null : ( 'needs_name' === ( $result['status'] ?? '' ) ? 'link_needs_name' : 'link_failed' );
			$item   = array(
				'kind'      => 'product',
				'legacyId'  => 'asin:' . (string) ( $result['asin'] ?? '' ),
				'title'     => null,
				'status'    => $status,
				'reason'    => $reason,
				'notes'     => array(),
				'productId' => isset( $result['productId'] ) && is_string( $result['productId'] ) ? $result['productId'] : null,
			);
			$summary[ $status ] = ( $summary[ $status ] ?? 0 ) + 1;
			$items[]            = $item;
		}
		return array( $queue, $items, $summary, count( $take ), null );
	}

	/**
	 * Gespeicherter Fortschritt einer Unterseite (ohne Warteschlange).
	 *
	 * @return array<string, mixed>
	 */
	public static function source_progress( int $blog_id, string $source ): array {
		$state = (array) ( self::progress( $source )[ $blog_id ] ?? array() );
		return $state ? self::public_state( $state ) : array();
	}

	/** „Neu beginnen“: Fortschritt und (außer ATKP) die Liste der bereits angeforderten Kennungen vergessen. */
	public static function reset_source( int $blog_id, string $source ): void {
		$progress = self::progress( $source );
		unset( $progress[ $blog_id ] );
		self::save_progress( $progress, $source );
		if ( 'atkp' !== $source ) {
			// Auch die Liste der bereits angeforderten Kennungen: „Neu beginnen“ fragt alles erneut an
			// (der Server erkennt Wiederholungen am Idempotenz-Schlüssel und zählt sie nicht doppelt).
			$seen = self::seen( $source );
			unset( $seen[ $blog_id ] );
			self::save_seen( $seen, $source );
		}
	}

	/**
	 * IDs der Unterseiten (ohne Multisite: die eine Site).
	 *
	 * @return int[]
	 */
	public static function blog_ids(): array {
		return array_column( self::blogs(), 'id' );
	}

	public static function ajax_transfer(): void {
		self::guard();
		// Analysieren geht immer (zeigt, was umziehen würde), übertragen nur mit Umzug im Tarif
		if ( ! Policy::plan_allows( 'migration' ) ) {
			wp_send_json_error( array( 'message' => Policy::plan_message( 'migration' ) ), 402 );
		}
		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( 120 );
		}
		$blog_id = self::requested_blog();
		$source  = self::requested_source();
		$phase   = isset( $_POST['phase'] ) && 'lists' === sanitize_key( wp_unslash( $_POST['phase'] ) ) ? 'lists' : 'products'; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in guard()
		// Beschreibungen der Produkt-Beiträge mit übertragen: Schalter der Seite, ohne Angabe der Standard
		$content = isset( $_POST['content'] ) ? '1' === sanitize_key( wp_unslash( $_POST['content'] ) ) : null; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in guard()
		// Amazon-Links ohne Amazon-Schnittstelle als „nur Link“ übernehmen (nur SiteStripe)
		$link_only = isset( $_POST['link_only'] ) && '1' === sanitize_key( wp_unslash( $_POST['link_only'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in guard()
		$result    = self::transfer_step( $blog_id, $source, $phase, $content, $link_only );
		if ( ! $result['ok'] ) {
			wp_send_json_error( $result, $result['code'] >= 400 ? min( 599, $result['code'] ) : 502 );
		}
		wp_send_json_success( $result );
	}

	public static function ajax_status(): void {
		self::guard();
		if ( 'atkp' !== self::requested_source() ) {
			wp_send_json_error( array( 'message' => __( 'The status is only available for the move from Affiliate Toolkit. Open requests are listed in the product import under “Open choices”.', 'affilinode' ) ), 400 );
		}
		$query = array( 'limit' => '200' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- guard() hat Recht und Nonce schon geprüft
		if ( ! empty( $_POST['blog'] ) ) {
			$query['blogId'] = (string) absint( wp_unslash( $_POST['blog'] ) );
		}
		$status = ! empty( $_POST['status'] ) ? sanitize_key( wp_unslash( $_POST['status'] ) ) : '';
		if ( in_array( $status, array( 'pending', 'mapped', 'unmapped', 'conflict' ), true ) ) {
			$query['status'] = $status;
		}
		// phpcs:enable
		$response = self::client()->migration_status( $query );
		if ( ! $response['ok'] ) {
			wp_send_json_error( array( 'message' => (string) $response['error'] ), 502 );
		}
		wp_send_json_success( $response['data'] );
	}

	public static function ajax_reset(): void {
		self::guard();
		self::reset_source( self::requested_blog(), self::requested_source() );
		wp_send_json_success( array( 'progress' => null ) );
	}

	// ─── Beiträge umschreiben (#77, PostRewrite.php) ─────────────────────────

	/** Quelle für das Umschreiben (nur PostRewrite::SOURCES). */
	private static function rewrite_source(): string {
		$source = self::requested_source();
		if ( ! in_array( $source, PostRewrite::SOURCES, true ) ) {
			wp_send_json_error( array( 'message' => __( 'Posts cannot be converted for this source.', 'affilinode' ) ), 400 );
		}
		return $source;
	}

	/**
	 * Optionen der Umwandlung von Amazon-Links aus der Anfrage.
	 *
	 * @return array{mode: string, keep_tag: bool}
	 */
	private static function rewrite_options(): array {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- guard() hat Recht und Nonce schon geprüft
		$mode = isset( $_POST['mode'] ) ? sanitize_key( wp_unslash( $_POST['mode'] ) ) : 'auto';
		$keep = ! isset( $_POST['keep'] ) || '0' !== sanitize_key( wp_unslash( $_POST['keep'] ) );
		// phpcs:enable
		return array(
			'mode'     => in_array( $mode, MigrationRewrite::MODES, true ) ? $mode : 'auto',
			'keep_tag' => $keep,
		);
	}

	/** Vorschau: nächste Beiträge mit Fundstellen ab cursor. */
	public static function ajax_scan(): void {
		self::guard();
		$blog_id = self::requested_blog();
		$source  = self::rewrite_source();
		$cursor  = isset( $_POST['cursor'] ) ? absint( wp_unslash( $_POST['cursor'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() hat Recht und Nonce schon geprüft
		$opt     = self::rewrite_options();
		wp_send_json_success( self::in_blog( $blog_id, static fn() => PostRewrite::scan( $source, $cursor, $opt ) ) );
	}

	/** Umschreiben: bis zu PostRewrite::REWRITE_MAX Beiträge je Aufruf; Antwort mit den neu gelesenen Zeilen. */
	public static function ajax_rewrite(): void {
		self::guard();
		$blog_id = self::requested_blog();
		$source  = self::rewrite_source();
		$opt     = self::rewrite_options();
		$raw     = isset( $_POST['posts'] ) ? sanitize_text_field( wp_unslash( $_POST['posts'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() hat Recht und Nonce schon geprüft
		$ids     = array_slice( array_values( array_unique( array_filter( array_map( 'absint', explode( ',', $raw ) ) ) ) ), 0, PostRewrite::REWRITE_MAX );
		if ( ! $ids ) {
			wp_send_json_error( array( 'message' => __( 'No posts selected.', 'affilinode' ) ), 400 );
		}
		$result = self::in_blog(
			$blog_id,
			static function () use ( $ids, $source, $opt ): array {
				$results = array_map( static fn( int $id ) => PostRewrite::rewrite( $id, $source, $opt ), $ids );
				return array(
					'results' => $results,
					'posts'   => self::rows_for( $source, $ids, $opt ),
				);
			}
		);
		wp_send_json_success( $result );
	}

	/** Rückgängig für einen Beitrag. */
	public static function ajax_undo(): void {
		self::guard();
		$blog_id = self::requested_blog();
		$source  = self::rewrite_source();
		$opt     = self::rewrite_options();
		$post_id = isset( $_POST['post'] ) ? absint( wp_unslash( $_POST['post'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() hat Recht und Nonce schon geprüft
		$result  = self::in_blog(
			$blog_id,
			static fn(): array => array(
				'result' => PostRewrite::undo( $post_id ),
				'posts'  => self::rows_for( $source, array( $post_id ), $opt ),
			)
		);
		wp_send_json_success( $result );
	}

	/** Kurzlinks auflösen (nur Amazon-Links, nur auf Knopfdruck, gedrosselt – siehe PostRewrite::resolve_short()). */
	public static function ajax_resolve(): void {
		self::guard();
		$blog_id = self::requested_blog();
		if ( 'sitestripe' !== self::requested_source() ) {
			wp_send_json_error( array( 'message' => __( 'Unknown source.', 'affilinode' ) ), 400 );
		}
		$retry = ! empty( $_POST['retry'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() hat Recht und Nonce schon geprüft
		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( 90 );
		}
		wp_send_json_success( self::in_blog( $blog_id, static fn() => PostRewrite::resolve_short( $retry ) ) );
	}

	/**
	 * Zeilen der Vorschau für bestimmte Beiträge (nach dem Umschreiben bzw. Rückgängig neu gelesen).
	 *
	 * @param int[]                $ids Beiträge.
	 * @param array<string, mixed> $opt Optionen.
	 * @return array<int, array<string, mixed>>
	 */
	private static function rows_for( string $source, array $ids, array $opt ): array {
		return array_values( array_filter( array_map( static fn( int $id ) => PostRewrite::row_for( $source, $id, $opt ), $ids ) ) );
	}

	// ─── Analyse ─────────────────────────────────────────────────────────────

	/**
	 * Kennzahlen der aktuellen Unterseite, nur mit Aggregat-Abfragen (lädt keine Beiträge in den Speicher).
	 *
	 * @return array<string, mixed>
	 */
	public static function analyse(): array {
		global $wpdb;
		$types  = array( AtkpMigration::PRODUCT_TYPE, AtkpMigration::LIST_TYPE, AtkpMigration::SHOP_TYPE );
		$counts = array_fill_keys( $types, array( 'total' => 0, 'trash' => 0 ) );
		/*
		 * Aggregates over the posts of the plugin being migrated from (one-off, admin only). WordPress has no API for
		 * counts by meta value; nothing is cached because the numbers change while the migration runs.
		 * $in and $slot_in below contain nothing but %s placeholders (array_fill), the values go through prepare().
		 */
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT post_type, post_status, COUNT(*) AS n FROM %i WHERE post_type IN (%s, %s, %s) GROUP BY post_type, post_status', $wpdb->posts, ...$types ), ARRAY_A );
		foreach ( (array) $rows as $row ) {
			$key = 'trash' === $row['post_status'] ? 'trash' : ( 'auto-draft' === $row['post_status'] ? null : 'total' );
			if ( $key ) {
				$counts[ $row['post_type'] ][ $key ] += (int) $row['n'];
			}
		}

		$shops      = self::load_shops();
		$shop_types = array( 'api' => 0, 'datafeed' => 0 );
		foreach ( $shops as $shop ) {
			if ( ! $shop['trashed'] ) {
				++$shop_types[ $shop['type'] ];
			}
		}

		$slot_keys = array();
		for ( $slot = 2; $slot <= AtkpMigration::PRODUCT_SLOTS; $slot++ ) {
			$slot_keys[] = 'atkp_product_asin_' . $slot;
		}
		$meta_keys = array_merge( array( 'atkp_product_asin', 'atkp_product_ean', 'atkp_product_gtin', 'atkp_product_isbn', 'atkp_product_title' ), $slot_keys );
		$in        = implode( ',', array_fill( 0, count( $meta_keys ), '%s' ) );
		$slot_in   = implode( ',', array_fill( 0, count( $slot_keys ), '%s' ) );
		$ids       = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT
					SUM(m.meta_key = 'atkp_product_asin' AND m.meta_value <> '') AS with_asin,
					SUM(m.meta_key = 'atkp_product_ean' AND m.meta_value <> '') AS with_ean,
					SUM(m.meta_key = 'atkp_product_ean' AND m.meta_value LIKE %s) AS multi_ean,
					SUM(m.meta_key = 'atkp_product_gtin' AND m.meta_value <> '') AS with_gtin,
					SUM(m.meta_key = 'atkp_product_isbn' AND m.meta_value <> '') AS with_isbn,
					SUM(m.meta_key = 'atkp_product_title' AND m.meta_value <> '') AS with_title,
					COUNT(DISTINCT CASE WHEN m.meta_key IN ($slot_in) AND m.meta_value <> '' THEN p.ID END) AS with_more_offers
				FROM %i p
				JOIN %i m ON m.post_id = p.ID AND m.meta_key IN ($in)
				WHERE p.post_type = %s AND p.post_status NOT IN ('trash', 'auto-draft')",
				array_merge( array( '%,%' ), $slot_keys, array( $wpdb->posts, $wpdb->postmeta ), $meta_keys, array( AtkpMigration::PRODUCT_TYPE ) )
			),
			ARRAY_A
		);

		$by_shop  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT m.meta_value AS shop_id, COUNT(*) AS n FROM %i p
				JOIN %i m ON m.post_id = p.ID AND m.meta_key = 'atkp_product_shopid'
				WHERE p.post_type = %s AND p.post_status NOT IN ('trash', 'auto-draft') GROUP BY m.meta_value",
				$wpdb->posts,
				$wpdb->postmeta,
				AtkpMigration::PRODUCT_TYPE
			),
			ARRAY_A
		);
		$products = array( 'api' => 0, 'datafeed' => 0, 'missingShop' => 0 );
		foreach ( (array) $by_shop as $row ) {
			$shop = $shops[ (int) $row['shop_id'] ] ?? null;
			$products[ $shop ? $shop['type'] : 'missingShop' ] += (int) $row['n'];
		}

		// Art der Liste: atkp_list_shopid leer = manuell, sonst dynamisch mit der Quelle aus atkp_list_source (Zahl)
		$sources = array( 'manual' => 0, 'search' => 0, 'bestseller' => 0, 'other' => 0, 'newReleases' => 0 );
		$rows    = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT COALESCE(m.meta_value, '') AS source, (COALESCE(s.meta_value, '') NOT IN ('', '0')) AS dynamic, COUNT(*) AS n FROM %i p
				LEFT JOIN %i m ON m.post_id = p.ID AND m.meta_key = 'atkp_list_source'
				LEFT JOIN %i s ON s.post_id = p.ID AND s.meta_key = 'atkp_list_shopid'
				WHERE p.post_type = %s AND p.post_status NOT IN ('trash', 'auto-draft') GROUP BY m.meta_value, dynamic",
				$wpdb->posts,
				$wpdb->postmeta,
				$wpdb->postmeta,
				AtkpMigration::LIST_TYPE
			),
			ARRAY_A
		);
		foreach ( (array) $rows as $row ) {
			$kind = self::list_source( (string) $row['source'], (bool) (int) $row['dynamic'] );
			// Neuerscheinungen (Quelle 11) getrennt ausweisen; übertragen werden sie wie „other“
			$sources['other' === $kind && AtkpMigration::SOURCE_NEWRELEASES === (int) $row['source'] ? 'newReleases' : $kind] += (int) $row['n'];
		}

		$like      = '%' . $wpdb->esc_like( '[atkp_' ) . '%';
		$shortcode = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT COUNT(*) AS posts,
					SUM(post_content LIKE %s) AS in_shortcode_block,
					SUM(FLOOR((CHAR_LENGTH(post_content) - CHAR_LENGTH(REPLACE(post_content, %s, ''))) / CHAR_LENGTH(%s))) AS product_codes,
					SUM(FLOOR((CHAR_LENGTH(post_content) - CHAR_LENGTH(REPLACE(post_content, %s, ''))) / CHAR_LENGTH(%s))) AS list_codes
				FROM %i
				WHERE post_status IN ('publish', 'future', 'draft', 'pending', 'private')
					AND post_type NOT IN ('revision', 'nav_menu_item', 'customize_changeset')
					AND post_content LIKE %s",
				'%' . $wpdb->esc_like( '<!-- wp:shortcode -->' ) . '%',
				'[atkp_product',
				'[atkp_product',
				'[atkp_list',
				'[atkp_list',
				$wpdb->posts,
				$like
			),
			ARRAY_A
		);
		// phpcs:enable

		return array(
			'products'    => $counts[ AtkpMigration::PRODUCT_TYPE ]['total'],
			'lists'       => $counts[ AtkpMigration::LIST_TYPE ]['total'],
			'shops'       => $counts[ AtkpMigration::SHOP_TYPE ]['total'],
			'trashed'     => array(
				'products' => $counts[ AtkpMigration::PRODUCT_TYPE ]['trash'],
				'lists'    => $counts[ AtkpMigration::LIST_TYPE ]['trash'],
				'shops'    => $counts[ AtkpMigration::SHOP_TYPE ]['trash'],
			),
			'shopTypes'   => $shop_types,
			'productsBy'  => $products,
			'identifiers' => array_map( 'intval', (array) $ids ),
			'listSources' => $sources,
			'shortcodes'  => array_map( 'intval', (array) $shortcode ),
			'descriptions' => self::analyse_descriptions(),
		) + AtkpAnalysis::extra();
	}

	/** Höchstens so viele Produkt-Beiträge liest die Vorschau der Beschreibungen (danach „mindestens“). */
	private const DESCRIPTION_SCAN_MAX = 3000;

	/**
	 * Vorschau der Beschreibungen: Wie viele Produkt-Beiträge haben nach der Bereinigung einen Text, wie groß ist er
	 * zusammen, und drei Beispiele. Liest in kleinen Häppchen nur Beiträge der Art atkp_product (nicht
	 * passwortgeschützt), nichts davon verlässt die Website.
	 *
	 * @return array{posts: int, withText: int, tooShort: int, protected: int, bytes: int, capped: bool, examples: array<int, array{id: int, title: string, text: string}>}
	 */
	public static function analyse_descriptions(): array {
		global $wpdb;
		$result = array(
			'posts'     => 0,
			'withText'  => 0,
			'tooShort'  => 0,
			'protected' => 0,
			'bytes'     => 0,
			'capped'    => false,
			'examples'  => array(),
		);
		$cursor = 0;
		while ( $result['posts'] < self::DESCRIPTION_SCAN_MAX ) {
			// One-off read in small chunks (keyset pagination by ID) for the preview; the data changes while the move runs, so nothing is cached.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows = (array) $wpdb->get_results(
				$wpdb->prepare(
					"SELECT ID, post_title, post_content, post_password FROM %i WHERE post_type = %s AND post_status NOT IN ('trash', 'auto-draft') AND post_content <> '' AND ID > %d ORDER BY ID ASC LIMIT %d",
					$wpdb->posts,
					AtkpMigration::PRODUCT_TYPE,
					$cursor,
					200
				),
				ARRAY_A
			);
			if ( ! $rows ) {
				break;
			}
			foreach ( $rows as $row ) {
				$cursor = (int) $row['ID'];
				++$result['posts'];
				if ( '' !== (string) $row['post_password'] ) {
					++$result['protected'];
					continue;
				}
				$cleaned = AtkpContent::clean( (string) $row['post_content'] );
				if ( '' === trim( $cleaned['plain'] ) ) {
					continue;
				}
				if ( ! AtkpContent::is_text( $cleaned['plain'] ) ) {
					++$result['tooShort'];
					continue;
				}
				++$result['withText'];
				$result['bytes'] += strlen( $cleaned['html'] );
				if ( count( $result['examples'] ) < 3 ) {
					$plain                = trim( (string) preg_replace( '/\s+/u', ' ', $cleaned['plain'] ) );
					$result['examples'][] = array(
						'id'    => $cursor,
						'title' => (string) $row['post_title'],
						'text'  => function_exists( 'mb_substr' ) ? mb_substr( $plain, 0, 200 ) : substr( $plain, 0, 200 ),
					);
				}
			}
			if ( count( $rows ) < 200 ) {
				break;
			}
			if ( $result['posts'] >= self::DESCRIPTION_SCAN_MAX ) {
				$result['capped'] = true;
			}
		}
		return $result;
	}

	/**
	 * Alle ATKP-Shops inkl. Papierkorb (für Typ und programid gelöschter Shops). Die Feed-URL verlässt die Datenbank
	 * nicht: Die Abfrage liefert nur, ob sie gesetzt ist.
	 *
	 * @return array<int, array{type: string, programid: ?string, parent: int, title: string, trashed: bool}>
	 */
	private static function load_shops(): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One-off migration read; pivots the shop meta in one query.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.ID, p.post_title, p.post_status,
					MAX(CASE WHEN m.meta_key = 'atkp_shop_programid' THEN m.meta_value END) AS programid,
					MAX(CASE WHEN m.meta_key = 'atkp_shop_shopid' THEN m.meta_value END) AS parent,
					MAX(CASE WHEN m.meta_key = 'atkp_shop_access_website' THEN m.meta_value END) AS website,
					MAX(CASE WHEN m.meta_key = 'atkp_shop_feedurl' AND m.meta_value <> '' THEN 1 ELSE 0 END) AS has_feed
				FROM %i p
				LEFT JOIN %i m ON m.post_id = p.ID AND m.meta_key IN ('atkp_shop_programid', 'atkp_shop_shopid', 'atkp_shop_feedurl', 'atkp_shop_access_website')
				WHERE p.post_type = %s
				GROUP BY p.ID, p.post_title, p.post_status",
				$wpdb->posts,
				$wpdb->postmeta,
				AtkpMigration::SHOP_TYPE
			),
			ARRAY_A
		);
		return AtkpMigration::shops( (array) $rows );
	}

	private static function list_source( string $raw, ?bool $dynamic = null ): string {
		return (string) Hooks::filter( 'atkp_list_source', AtkpMigration::list_source( $raw, $dynamic ), $raw );
	}

	// ─── Übertragung ─────────────────────────────────────────────────────────

	/**
	 * Nächstes Häppchen der aktuellen Unterseite senden und den Fortschritt speichern.
	 *
	 * @return array<string, mixed>
	 */
	private static function transfer( int $blog_id, string $phase, bool $with_content = false ): array {
		global $wpdb;
		$progress     = self::progress();
		$state        = $progress[ $blog_id ] ?? array();
		$cursor       = (int) ( $state[ $phase ]['cursor'] ?? 0 );
		$with_content = $with_content && 'products' === $phase;
		$limit        = AtkpMigration::batch_size( (int) Hooks::filter( 'atkp_batch_size', AtkpMigration::BATCH_SIZE ), $with_content );
		$type     = 'lists' === $phase ? AtkpMigration::LIST_TYPE : AtkpMigration::PRODUCT_TYPE;

		// Beim ersten Häppchen: Tracking-Werte der ATKP-Shops vormerken (TrackingSync, gesendet am Ende bzw. per Cron)
		if ( 'products' === $phase && 0 === $cursor ) {
			TrackingSync::collect_atkp();
		}

		// One-off migration in batches (keyset pagination by ID); the data changes while it runs, so nothing is cached.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- The IN lists are built from placeholders only (array_fill), all values go through prepare().
		$posts = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT ID, post_title FROM %i WHERE post_type = %s AND post_status NOT IN ('trash', 'auto-draft') AND ID > %d ORDER BY ID ASC LIMIT %d",
				$wpdb->posts,
				$type,
				$cursor,
				$limit
			),
			ARRAY_A
		);
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE post_type = %s AND post_status NOT IN ('trash', 'auto-draft')", $wpdb->posts, $type ) );

		$meta    = array();
		$content = array();
		if ( $posts ) {
			$ids  = array_map( static fn( $p ) => (int) $p['ID'], $posts );
			$keys = 'lists' === $phase ? AtkpMigration::LIST_META : AtkpMigration::PRODUCT_META;
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT post_id, meta_key, meta_value FROM %i WHERE post_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') AND meta_key IN (' . implode( ',', array_fill( 0, count( $keys ), '%s' ) ) . ') ORDER BY meta_id ASC',
					array_merge( array( $wpdb->postmeta ), $ids, $keys )
				),
				ARRAY_A
			);
			foreach ( (array) $rows as $row ) {
				$meta[ (int) $row['post_id'] ][ $row['meta_key'] ] ??= $row['meta_value'];
			}
			// Beschreibung (Beitragsinhalt und Auszug) der Produkt-Beiträge: nur diese Beitragsart, nie passwortgeschützte
			// Beiträge, vor der Übertragung bereinigt (AtkpContent) – an affilinode geht kein Rohinhalt.
			if ( $with_content ) {
				$rows = $wpdb->get_results(
					$wpdb->prepare(
						'SELECT ID, post_content, post_excerpt FROM %i WHERE post_type = %s AND post_password = %s AND ID IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')',
						array_merge( array( $wpdb->posts, AtkpMigration::PRODUCT_TYPE, '' ), $ids )
					),
					ARRAY_A
				);
				foreach ( (array) $rows as $row ) {
					$prepared = AtkpContent::prepare( (string) $row['post_content'], (string) $row['post_excerpt'] );
					if ( $prepared ) {
						$content[ (int) $row['ID'] ] = $prepared;
					}
				}
			}
		}
		// phpcs:enable

		$sent  = count( $posts );
		$done  = $sent < $limit;
		$notes = array();
		if ( 0 === $sent ) {
			$data = array(
				'items'   => array(),
				'summary' => array(),
			);
		} else {
			$multisite = is_multisite();
			if ( 'lists' === $phase ) {
				// Dynamische Listen: Das Ergebnis steht in der Tabelle {Präfix}atkp_lists (AtkpListTable), nicht in der Post-Meta
				$list_ids = array_map( static fn( $p ) => (int) $p['ID'], $posts );
				$tables   = AtkpListTable::rows( $list_ids );
				$wanted   = array();
				foreach ( $list_ids as $list_id ) {
					$wanted = array_merge( $wanted, AtkpMigration::list_post_ids( $meta[ $list_id ] ?? array(), $tables[ $list_id ] ?? null ) );
				}
				$existing = AtkpListTable::existing_products( $wanted );
				$items    = array();
				foreach ( $posts as $p ) {
					$list_id         = (int) $p['ID'];
					$list_meta       = $meta[ $list_id ] ?? array();
					$list            = AtkpMigration::list( $list_id, (string) $p['post_title'], $list_meta, $tables[ $list_id ] ?? null, $existing );
					$list['source']  = (string) Hooks::filter( 'atkp_list_source', $list['source'], (string) $list['rawSource'] );
					$items[]         = $list;
					$notes           = AtkpMigration::add_notes( $notes, AtkpMigration::list_notes( $list_meta, $tables[ $list_id ] ?? null, $existing ) );
				}
				$payload = AtkpMigration::payload( $multisite ? $blog_id : null, array(), $items );
			} else {
				$shops   = self::load_shops();
				// Eigene Bewertung (Testnote, Pro/Contra, Badge): Texte der Badge-Stufen aus den Einstellungen des Affiliate Toolkit
				$badges  = AtkpReview::options();
				$locale  = function_exists( 'determine_locale' ) ? (string) determine_locale() : 'en_US';
				$items   = array();
				foreach ( $posts as $p ) {
					$product_id = (int) $p['ID'];
					$product_meta = $meta[ $product_id ] ?? array();
					$built      = AtkpMigration::review( $product_meta, $badges, $locale );
					$notes      = AtkpMigration::add_notes( $notes, $built['notes'] );
					$items[]    = AtkpMigration::product( $product_id, (string) $p['post_title'], $product_meta, $shops, $content[ $product_id ] ?? null, $built['review'] );
				}
				$payload = AtkpMigration::payload( $multisite ? $blog_id : null, $items, array() );
			}
			$payload  = (array) Hooks::filter( 'atkp_migration_payload', $payload, $blog_id, $phase );
			$response = self::client()->migrate_atkp( $payload );
			if ( ! $response['ok'] ) {
				return array(
					'ok'      => false,
					'code'    => (int) $response['code'],
					'message' => (string) $response['error'],
				);
			}
			$data = (array) $response['data'];
		}

		$phase_state = array(
			'cursor' => $sent > 0 ? (int) end( $posts )['ID'] : $cursor,
			'sent'   => (int) ( $state[ $phase ]['sent'] ?? 0 ) + $sent,
			'total'  => $total,
			'done'   => $done,
		);
		$state[ $phase ]    = $phase_state;
		$state['summary']   = AtkpMigration::add_summary( (array) ( $state['summary'] ?? array() ), (array) ( $data['summary'] ?? array() ) );
		$state['requests']  = (int) ( $state['requests'] ?? 0 ) + (int) ( $data['requestsQueued'] ?? 0 );
		$state['texts']     = AtkpMigration::add_texts( (array) ( $state['texts'] ?? array() ), $data );
		// Hinweise (dynamische Listen, Bewertungen) und die Zähler des Servers zu den Bewertungen
		$state['notes']     = AtkpMigration::add_notes( (array) ( $state['notes'] ?? array() ), $notes );
		$state['reviews']   = AtkpMigration::add_reviews( (array) ( $state['reviews'] ?? array() ), $data );
		$state['updatedAt'] = time();
		$progress[ $blog_id ] = $state;
		self::save_progress( $progress );
		if ( $done && 'lists' === $phase ) {
			// Umzug der Unterseite fertig: Tracking-Werte gleich melden statt auf den Cron zu warten
			TrackingSync::push();
		}

		$open = array_values(
			array_filter( (array) ( $data['items'] ?? array() ), static fn( $item ) => 'mapped' !== ( $item['status'] ?? '' ) || ! empty( $item['review'] ) )
		);
		return array(
			'ok'       => true,
			'code'     => 200,
			'phase'    => $phase,
			'done'     => $done,
			'progress' => $state,
			'open'     => array_slice( $open, 0, 50 ),
		);
	}

	// ─── AAWP und AffiliateTheme: Analyse ────────────────────────────────────

	/**
	 * AAWP: Beiträge mit [amazon …] bzw. AAWP-Blöcken, Shortcodes je Art, Tabellen und eindeutige ASINs.
	 *
	 * @return array<string, mixed>
	 */
	public static function analyse_aawp(): array {
		$asins  = array();
		$codes  = array_fill_keys( AawpMigration::KINDS, 0 );
		$used   = array();
		$posts  = 0;
		$blocks = 0;
		$cursor = 0;
		$capped = false;
		do {
			$rows = self::aawp_posts( $cursor, self::SCAN_CHUNK );
			foreach ( $rows as $row ) {
				$cursor = (int) $row['ID'];
				++$posts;
				$scan    = AawpMigration::scan( (string) $row['post_content'], self::aawp_blocks( (string) $row['post_content'] ) );
				$blocks += $scan['blocks'];
				foreach ( $scan['asins'] as $asin ) {
					$asins[ $asin ] = true;
				}
				foreach ( $scan['tables'] as $table ) {
					$used[ $table ] = true;
				}
				foreach ( $scan['codes'] as $kind => $n ) {
					$codes[ $kind ] += $n;
				}
			}
			if ( $posts >= self::SCAN_MAX ) {
				$capped = true;
				break;
			}
		} while ( count( $rows ) === self::SCAN_CHUNK );

		$tables      = self::aawp_tables( 0, 5000 );
		$table_asins = 0;
		foreach ( $tables as $table_id ) {
			$found        = Aawp::table_asins( $table_id );
			$table_asins += count( $found );
			foreach ( $found as $asin ) {
				$asins[ $asin ] = true;
			}
		}
		return array(
			'posts'      => $posts,
			'capped'     => $capped,
			'codes'      => $codes,
			'blocks'     => $blocks,
			'tables'     => count( $tables ),
			'tablesUsed' => count( $used ),
			'tableAsins' => $table_asins,
			'asins'      => count( $asins ),
			'active'     => Aawp::plugin_active(),
		);
	}

	/**
	 * AffiliateTheme: Produkte nach Kennung (ASIN, EAN, nur Titel), Shops und Beiträge mit Theme-Shortcodes.
	 *
	 * @return array<string, mixed>
	 */
	public static function analyse_affiliatetheme(): array {
		$products = array(
			'total' => 0,
			'asin'  => 0,
			'ean'   => 0,
			'title' => 0,
			'none'  => 0,
		);
		$portals  = array();
		$cursor   = 0;
		do {
			$chunk = self::at_products( $cursor, 500 );
			foreach ( $chunk as $product ) {
				$cursor = (int) $product['postId'];
				++$products['total'];
				$key = match ( true ) {
					array() !== $product['asins'] => 'asin',
					array() !== $product['eans']  => 'ean',
					'' !== AffiliateThemeMigration::request_identifier( $product ) => 'title',
					default                       => 'none',
				};
				++$products[ $key ];
				foreach ( $product['shops'] as $shop ) {
					$portal             = '' !== $shop['portal'] ? $shop['portal'] : '?';
					$portals[ $portal ] = ( $portals[ $portal ] ?? 0 ) + 1;
				}
			}
		} while ( count( $chunk ) === 500 && $products['total'] < 100000 );
		arsort( $portals );

		global $wpdb;
		$codes  = array_fill_keys( array_unique( array_values( AffiliateThemeMigration::SHORTCODES ) ), 0 );
		$posts  = 0;
		$cursor = 0;
		$capped = false;
		$likes  = array( '[produkt', '[product', '[preisvergleich', '[price', '[infobox', '[top_rated' );
		$where  = implode( ' OR ', array_fill( 0, count( $likes ), 'post_content LIKE %s' ) );
		$status = implode( ',', array_fill( 0, count( self::CONTENT_STATUS ), '%s' ) );
		do {
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- One-off migration scan in batches. $status and $where hold only placeholders (array_fill), all values go through prepare().
			$rows = (array) $wpdb->get_results(
				$wpdb->prepare(
					"SELECT ID, post_content FROM %i WHERE ID > %d AND post_status IN ($status) AND post_type NOT IN ('revision', 'nav_menu_item', 'customize_changeset') AND ($where) ORDER BY ID ASC LIMIT %d",
					array_merge( array( $wpdb->posts, $cursor ), self::CONTENT_STATUS, array_map( static fn( $l ) => '%' . $wpdb->esc_like( $l ) . '%', $likes ), array( self::SCAN_CHUNK ) )
				),
				ARRAY_A
			);
			// phpcs:enable
			foreach ( $rows as $row ) {
				$cursor = (int) $row['ID'];
				$found  = AffiliateThemeMigration::count_shortcodes( (string) $row['post_content'] );
				if ( array_sum( $found ) > 0 ) {
					++$posts;
				}
				foreach ( $found as $kind => $n ) {
					$codes[ $kind ] += $n;
				}
			}
			if ( $cursor > 0 && $posts >= self::SCAN_MAX ) {
				$capped = true;
				break;
			}
		} while ( count( $rows ) === self::SCAN_CHUNK );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Count for the migration overview (one-off, admin only).
		$shops = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE post_type = %s AND post_status NOT IN ('trash', 'auto-draft')", $wpdb->posts, AffiliateThemeMigration::SHOP_TYPE ) );
		return array(
			'products' => $products,
			'portals'  => array_slice( $portals, 0, 8, true ),
			'shops'    => $shops,
			'posts'    => $posts,
			'capped'   => $capped,
			'codes'    => $codes,
			'active'   => AffiliateTheme::theme_active(),
		);
	}

	/**
	 * Lasso, AmaLinks Pro, ASA und Amazon-Links (#77): Beiträge, Fundstellen je Art, eindeutige ASINs und
	 * Tracking-IDs; Lasso zusätzlich die Links (Amazon/andere Shops), Amazon-Links die Kurzlinks.
	 *
	 * @return array<string, mixed>
	 */
	public static function analyse_links( string $source ): array {
		$asins    = array();
		$tags     = array();
		$codes    = array();
		$posts    = 0;
		$blocks   = 0;
		$short    = 0;
		$open     = 0;
		$cursor   = 0;
		$capped   = false;
		$resolved = 'sitestripe' === $source ? PostRewrite::resolved_map() : array();
		do {
			$rows = PostRewrite::posts( $source, $cursor, self::SCAN_CHUNK );
			foreach ( $rows as $row ) {
				$cursor = (int) $row['ID'];
				$scan   = self::scan_links( $source, PostRewrite::scan_content( $source, $row ), $resolved );
				if ( ! array_sum( $scan['codes'] ) ) {
					continue;
				}
				++$posts;
				foreach ( $scan['codes'] as $kind => $n ) {
					$codes[ $kind ] = ( $codes[ $kind ] ?? 0 ) + $n;
				}
				foreach ( $scan['asins'] as $asin ) {
					$asins[ $asin ] = true;
				}
				foreach ( $scan['tags'] as $tag ) {
					$tags[ strtolower( $tag ) ] = true;
				}
				$blocks += $scan['blocks'];
				$short  += $scan['short'];
				$open   += $scan['unresolved'];
			}
			if ( $posts >= self::SCAN_MAX ) {
				$capped = true;
				break;
			}
		} while ( count( $rows ) === self::SCAN_CHUNK );

		$out = array(
			'posts'      => $posts,
			'capped'     => $capped,
			'codes'      => $codes,
			'blocks'     => $blocks,
			'short'      => $short,
			'unresolved' => $open,
			'tags'       => array_slice( array_map( 'strval', array_keys( $tags ) ), 0, 10 ),
			'active'     => match ( $source ) {
				'lasso'    => Lasso::plugin_active(),
				'amalinks' => AmaLinks::plugin_active(),
				'asa'      => Asa::plugin_active( 'asa1' ) || Asa::plugin_active( 'asa2' ),
				default    => false,
			},
		);
		if ( 'lasso' === $source ) {
			$links  = array(
				'total'  => 0,
				'amazon' => 0,
				'other'  => 0,
			);
			$cursor = 0;
			do {
				$ids = Lasso::record_ids( $cursor, 500 );
				foreach ( $ids as $id ) {
					$cursor = $id;
					$record = Lasso::record( $id );
					++$links['total'];
					if ( null !== $record && '' !== $record['asin'] ) {
						++$links['amazon'];
						$asins[ $record['asin'] ] = true;
					} else {
						++$links['other'];
					}
				}
			} while ( count( $ids ) === 500 && $links['total'] < 50000 );
			$out['links'] = $links;
		} elseif ( 'asa' === $source ) {
			foreach ( Asa::all_collection_asins() as $asin ) {
				$asins[ $asin ] = true;
			}
		}
		$out['asins'] = count( $asins );
		return $out;
	}

	/**
	 * Fundstellen eines Beitrags je Quelle (Analyse und Umzug).
	 *
	 * @param array<string, string> $resolved Aufgelöste Kurzlinks (nur Amazon-Links).
	 * @return array{codes: array<string, int>, asins: string[], tags: string[], blocks: int, short: int, unresolved: int}
	 */
	private static function scan_links( string $source, string $content, array $resolved = array() ): array {
		$out = array(
			'codes'      => array(),
			'asins'      => array(),
			'tags'       => array(),
			'blocks'     => 0,
			'short'      => 0,
			'unresolved' => 0,
			'countries'  => array(),
			'tag_of'     => array(),
		);
		switch ( $source ) {
			case 'lasso':
				$scan          = LassoMigration::scan( $content );
				$out['codes']  = $scan['codes'];
				$out['blocks'] = (int) ( $scan['codes']['block'] ?? 0 );
				foreach ( $scan['ids'] as $id ) {
					$record = Lasso::record( (int) $id );
					if ( null !== $record && '' !== $record['asin'] ) {
						$out['asins'][] = $record['asin'];
					}
					if ( null !== $record && '' !== $record['tag'] ) {
						$out['tags'][] = $record['tag'];
					}
				}
				foreach ( $scan['groups'] as $slug ) {
					foreach ( Lasso::group( $slug ) as $record ) {
						if ( '' !== (string) $record['asin'] ) {
							$out['asins'][] = (string) $record['asin'];
						}
					}
				}
				break;
			case 'amalinks':
				$scan          = AmaLinksMigration::scan( $content );
				$out['codes']  = $scan['codes'];
				$out['asins']  = $scan['asins'];
				$out['tags']   = $scan['tags'];
				$out['blocks'] = count( MigrationRewrite::blocks( $content, AmaLinksMigration::BLOCK_PREFIX ) ) + count( MigrationRewrite::blocks( $content, AmaLinksMigration::BLOCK_PREFIX_MAIN ) );
				break;
			case 'asa':
				$scan         = AsaMigration::scan( $content );
				$out['codes'] = $scan['codes'];
				$out['asins'] = $scan['asins'];
				$out['tags']  = $scan['tags'];
				foreach ( $scan['repo'] as $ref ) {
					$asin = Asa::repo_asin( $ref );
					if ( '' !== $asin ) {
						$out['asins'][] = $asin;
					}
				}
				foreach ( $scan['collections'] as $label ) {
					$out['asins'] = array_merge( $out['asins'], Asa::collection_asins( $label, AsaMigration::LIST_MAX ) );
				}
				break;
			case 'sitestripe':
				$scan              = AmazonLinks::scan( $content, $resolved );
				$out['codes']      = $scan['links'];
				$out['asins']      = $scan['asins'];
				$out['tags']       = $scan['tags'];
				$out['short']      = $scan['short'];
				$out['unresolved'] = $scan['unresolved'];
				// Land und Tracking-ID je ASIN (Übernahme als „Amazon (nur Link)“ ohne Amazon-Schnittstelle)
				$out['countries'] = $scan['countries'];
				$out['tag_of']    = $scan['tag_of'];
				break;
		}
		return $out;
	}

	/**
	 * Beiträge mit [amazon bzw. AAWP-Block, nach ID.
	 *
	 * @return array<int, array{ID: string, post_content: string}>
	 */
	private static function aawp_posts( int $after, int $limit ): array {
		global $wpdb;
		$status = implode( ',', array_fill( 0, count( self::CONTENT_STATUS ), '%s' ) );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- One-off migration in batches. $status holds only placeholders (array_fill), all values go through prepare().
		return (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT ID, post_content FROM %i WHERE ID > %d AND post_status IN ($status) AND post_type NOT IN ('revision', 'nav_menu_item', 'customize_changeset') AND (post_content LIKE %s OR post_content LIKE %s) ORDER BY ID ASC LIMIT %d",
				array_merge(
					array( $wpdb->posts, $after ),
					self::CONTENT_STATUS,
					array( '%' . $wpdb->esc_like( '[amazon' ) . '%', '%' . $wpdb->esc_like( '<!-- wp:aawp/' ) . '%', $limit )
				)
			),
			ARRAY_A
		);
		// phpcs:enable
	}

	/** Anzahl der Beiträge mit AAWP-Inhalten (für den Fortschritt). */
	private static function aawp_post_count(): int {
		global $wpdb;
		$status = implode( ',', array_fill( 0, count( self::CONTENT_STATUS ), '%s' ) );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Progress count of the migration. $status holds only placeholders (array_fill), all values go through prepare().
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i WHERE post_status IN ($status) AND post_type NOT IN ('revision', 'nav_menu_item', 'customize_changeset') AND (post_content LIKE %s OR post_content LIKE %s)",
				array_merge(
					array( $wpdb->posts ),
					self::CONTENT_STATUS,
					array( '%' . $wpdb->esc_like( '[amazon' ) . '%', '%' . $wpdb->esc_like( '<!-- wp:aawp/' ) . '%' )
				)
			)
		);
		// phpcs:enable
	}

	/**
	 * IDs der AAWP-Tabellen nach $after.
	 *
	 * @return int[]
	 */
	private static function aawp_tables( int $after, int $limit ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One-off migration in batches (keyset pagination by ID).
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM %i WHERE post_type = %s AND post_status NOT IN ('trash', 'auto-draft') AND ID > %d ORDER BY ID ASC LIMIT %d", $wpdb->posts, AawpMigration::TABLE_TYPE, $after, $limit ) );
		return array_map( 'intval', (array) $ids );
	}

	/**
	 * AAWP-Blöcke eines Beitrags (auch verschachtelt) als [blockName, attrs].
	 *
	 * @return array<int, array{blockName: string, attrs: array}>
	 */
	private static function aawp_blocks( string $content ): array {
		if ( ! str_contains( $content, '<!-- wp:aawp/' ) || ! function_exists( 'parse_blocks' ) ) {
			return array();
		}
		$out  = array();
		$walk = static function ( array $blocks ) use ( &$walk, &$out ): void {
			foreach ( $blocks as $block ) {
				$name = (string) ( $block['blockName'] ?? '' );
				if ( str_starts_with( $name, 'aawp/' ) ) {
					$out[] = array(
						'blockName' => $name,
						'attrs'     => (array) ( $block['attrs'] ?? array() ),
					);
				}
				if ( ! empty( $block['innerBlocks'] ) ) {
					$walk( (array) $block['innerBlocks'] );
				}
			}
		};
		$walk( parse_blocks( $content ) );
		return $out;
	}

	/**
	 * AffiliateTheme-Produkte nach $after, mit den gelesenen Meta (AffiliateThemeMigration::wanted_key()).
	 *
	 * @return array<int, array<string, mixed>> Ergebnisse von AffiliateThemeMigration::product().
	 */
	private static function at_products( int $after, int $limit ): array {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- One-off migration in batches. The IN lists are built from placeholders only (array_fill), all values go through prepare().
		$posts = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.ID, p.post_title FROM %i p JOIN %i m ON m.post_id = p.ID AND m.meta_key = %s WHERE p.post_type = %s AND p.post_status NOT IN ('trash', 'auto-draft') AND p.ID > %d GROUP BY p.ID, p.post_title ORDER BY p.ID ASC LIMIT %d",
				$wpdb->posts,
				$wpdb->postmeta,
				AffiliateThemeMigration::MARKER_META,
				AffiliateThemeMigration::PRODUCT_TYPE,
				$after,
				$limit
			),
			ARRAY_A
		);
		if ( ! $posts ) {
			return array();
		}
		$ids  = array_map( static fn( $p ) => (int) $p['ID'], $posts );
		$keys = AffiliateThemeMigration::PRODUCT_META;
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				'SELECT post_id, meta_key, meta_value FROM %i WHERE post_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') AND (meta_key IN (' . implode( ',', array_fill( 0, count( $keys ), '%s' ) ) . ') OR meta_key LIKE %s) ORDER BY meta_id ASC',
				array_merge( array( $wpdb->postmeta ), $ids, $keys, array( $wpdb->esc_like( 'product_shops_' ) . '%' ) )
			),
			ARRAY_A
		);
		// phpcs:enable
		$meta = array();
		foreach ( $rows as $row ) {
			$key = (string) $row['meta_key'];
			if ( AffiliateThemeMigration::wanted_key( $key ) && strlen( (string) $row['meta_value'] ) <= 4096 ) {
				$meta[ (int) $row['post_id'] ][ $key ] ??= (string) $row['meta_value'];
			}
		}
		return array_map( static fn( $p ) => AffiliateThemeMigration::product( (int) $p['ID'], (string) $p['post_title'], $meta[ (int) $p['ID'] ] ?? array() ), $posts );
	}

	/** Anzahl der AffiliateTheme-Produkte (für den Fortschritt). */
	private static function at_product_count(): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Progress count of the migration (one-off, admin only).
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT p.ID) FROM %i p JOIN %i m ON m.post_id = p.ID AND m.meta_key = %s WHERE p.post_type = %s AND p.post_status NOT IN ('trash', 'auto-draft')", $wpdb->posts, $wpdb->postmeta, AffiliateThemeMigration::MARKER_META, AffiliateThemeMigration::PRODUCT_TYPE ) );
	}

	// ─── AAWP und AffiliateTheme: Übertragung über Produkt-Aufträge ──────────

	/**
	 * Nächste Einheiten der Quelle lesen (AAWP: erst Tabellen, dann Beiträge; AffiliateTheme: Produkt-Posts).
	 *
	 * @param array<string, mixed> $phase Zustand (stage, cursor).
	 * @return array{0: array<int, array{id: string, title: string}>, 1: array<string, mixed>, 2: int} [Kennungen, Zustand, gelesene Einheiten]
	 */
	private static function next_units( string $source, array $phase ): array {
		$chunk   = 25;
		$stage   = (string) ( $phase['stage'] ?? match ( $source ) {
			'aawp'                   => 'tables',
			'lasso'                  => 'links',
			'asa'                    => 'collections',
			'amalinks', 'sitestripe' => 'posts',
			default                  => 'products',
		} );
		$cursor  = (int) ( $phase['cursor'] ?? 0 );
		$entries = array();
		$units   = 0;

		if ( 'aawp' === $source && 'tables' === $stage ) {
			$tables = self::aawp_tables( $cursor, $chunk );
			foreach ( $tables as $table_id ) {
				$cursor = $table_id;
				++$units;
				foreach ( Aawp::table_asins( $table_id ) as $asin ) {
					$entries[] = array( 'id' => 'asin:' . $asin, 'title' => '' );
				}
			}
			if ( count( $tables ) < $chunk ) {
				$stage  = 'posts';
				$cursor = 0;
			}
		} elseif ( 'aawp' === $source && 'posts' === $stage ) {
			$rows = self::aawp_posts( $cursor, $chunk );
			foreach ( $rows as $row ) {
				$cursor = (int) $row['ID'];
				++$units;
				$scan = AawpMigration::scan( (string) $row['post_content'], self::aawp_blocks( (string) $row['post_content'] ) );
				foreach ( $scan['asins'] as $asin ) {
					$entries[] = array( 'id' => 'asin:' . $asin, 'title' => '' );
				}
				// tracking_id="…" der Shortcodes und Blöcke, Links mit tag=/clickref=/campid= (TrackingSync)
				TrackingSync::collect_found( TrackingSync::scan_content( (string) $row['post_content'] ), 'aawp' );
				// Tabellen, die erst über den Beitrag gefunden werden, sind schon in der Tabellen-Phase dran gewesen
			}
			if ( count( $rows ) < $chunk ) {
				$stage = 'done';
			}
		} elseif ( 'affiliatetheme' === $source && 'products' === $stage ) {
			$products = self::at_products( $cursor, $chunk );
			foreach ( $products as $product ) {
				$cursor = (int) $product['postId'];
				++$units;
				$id = AffiliateThemeMigration::request_identifier( $product );
				if ( '' !== $id ) {
					$entries[] = array( 'id' => $id, 'title' => (string) $product['title'] );
				}
			}
			if ( count( $products ) < $chunk ) {
				$stage = 'done';
			}
		} elseif ( 'lasso' === $source && 'links' === $stage ) {
			// Lasso: die ASINs stehen in den Links (Post-Types lasso-urls/surl), nicht in den Beiträgen
			$ids  = Lasso::record_ids( $cursor, $chunk );
			$tags = array();
			foreach ( $ids as $id ) {
				$cursor = $id;
				++$units;
				$record = Lasso::record( $id );
				if ( null !== $record && '' !== $record['asin'] ) {
					$entries[] = array(
						'id'    => 'asin:' . $record['asin'],
						'title' => $record['title'],
					);
					$tags[]    = $record['tag'];
				}
			}
			// Tracking-IDs der Amazon-Links für die Auswertung (TrackingSync), nie Ziele anderer Shops
			TrackingSync::collect( 'amazon', array_filter( $tags ), 'post' );
			if ( count( $ids ) < $chunk ) {
				$stage = 'done';
			}
		} elseif ( 'asa' === $source && 'collections' === $stage ) {
			// ASA1-Sammlungen in einem Schritt (höchstens 5000 ASINs), danach die Beiträge
			foreach ( Asa::all_collection_asins() as $asin ) {
				$entries[] = array(
					'id'    => 'asin:' . $asin,
					'title' => '',
				);
			}
			$stage  = 'posts';
			$cursor = 0;
		} elseif ( in_array( $source, array( 'amalinks', 'asa', 'sitestripe' ), true ) && 'posts' === $stage ) {
			$rows     = PostRewrite::posts( $source, $cursor, $chunk );
			$resolved = 'sitestripe' === $source ? PostRewrite::resolved_map() : array();
			foreach ( $rows as $row ) {
				$cursor = (int) $row['ID'];
				++$units;
				$scan = self::scan_links( $source, PostRewrite::scan_content( $source, $row ), $resolved );
				foreach ( array_unique( $scan['asins'] ) as $asin ) {
					$entries[] = array(
						'id'      => 'asin:' . $asin,
						'title'   => '',
						// Nur für „Amazon (nur Link)“: Land aus der Adresse, Tracking-ID für die Ableitung aus der Endung
						'country' => (string) ( $scan['countries'][ $asin ] ?? '' ),
						'tag'     => (string) ( $scan['tag_of'][ $asin ] ?? '' ),
					);
				}
				// Tracking-IDs der Shortcodes und Links für die Auswertung (TrackingSync)
				TrackingSync::collect( 'amazon', $scan['tags'], 'sitestripe' === $source ? 'post' : 'shortcode' );
			}
			if ( count( $rows ) < $chunk ) {
				$stage = 'done';
			}
		} else {
			$stage = 'done';
		}
		$phase['stage']  = $stage;
		$phase['cursor'] = $cursor;
		return array( $entries, $phase, $units );
	}

	/**
	 * Nächstes Häppchen Produkt-Aufträge (AAWP, AffiliateTheme) senden und den Fortschritt speichern.
	 *
	 * @return array<string, mixed>
	 */
	private static function transfer_requests( int $blog_id, string $source, bool $link_only = false ): array {
		$progress = self::progress( $source );
		$state    = (array) ( $progress[ $blog_id ] ?? array() );
		$phase    = (array) ( $state['products'] ?? array() );
		$queue    = array_values( (array) ( $state['queue'] ?? array() ) );
		$seen_all = self::seen( $source );
		$seen     = array_values( (array) ( $seen_all[ $blog_id ] ?? array() ) );
		$batch    = max( 1, min( 50, (int) Hooks::filter( 'migration_request_batch', MigrationRequests::BATCH_SIZE, $source ) ) );

		if ( ! isset( $phase['total'] ) ) {
			$phase['total'] = match ( $source ) {
				'aawp'           => count( self::aawp_tables( 0, 5000 ) ) + self::aawp_post_count(),
				'affiliatetheme' => self::at_product_count(),
				'lasso'          => count( Lasso::record_ids( 0, 50000 ) ),
				default          => PostRewrite::count_posts( $source ),
			};
			if ( 'aawp' === $source ) {
				// Standard-Tracking-ID aus den AAWP-Einstellungen (TrackingSync)
				TrackingSync::collect_aawp_defaults();
			} elseif ( 'asa' === $source || 'amalinks' === $source ) {
				// Standard-Tracking-ID aus den Einstellungen von ASA1 bzw. AmaLinks Pro (TrackingSync, Herkunft plugin)
				TrackingSync::collect_plugin_defaults( $source );
			}
		}

		// Warteschlange auffüllen: Einheiten lesen, bis genug neue Kennungen da sind oder die Quelle erschöpft ist
		$rounds = 0;
		while ( count( $queue ) < $batch && 'done' !== ( $phase['stage'] ?? '' ) && $rounds++ < 8 ) {
			[ $entries, $phase, $units ] = self::next_units( $source, $phase );
			$phase['sent']               = (int) ( $phase['sent'] ?? 0 ) + $units;
			$titles                      = array();
			$extras                      = array();
			foreach ( $entries as $entry ) {
				$titles[ $entry['id'] ] ??= $entry['title'];
				$extras[ $entry['id'] ] ??= array(
					'country' => (string) ( $entry['country'] ?? '' ),
					'tag'     => (string) ( $entry['tag'] ?? '' ),
				);
			}
			[ $new, $seen ] = MigrationRequests::unseen( array_keys( $titles ), $seen );
			foreach ( $new as $id ) {
				$queue[] = array(
					'id'    => $id,
					'title' => (string) $titles[ $id ],
				) + ( $extras[ $id ] ?? array() );
			}
		}

		$client   = self::client();
		$site     = (string) home_url( '/' );
		$items    = array();
		$summary  = array();
		$requests = 0;
		$error    = null;
		// „Amazon nur als Link“ (ohne Amazon-Schnittstelle): ASINs gehen gesammelt an den Link-Endpunkt statt als Produkt-Aufträge
		$state['link_only'] = $link_only && 'sitestripe' === $source;
		if ( $state['link_only'] ) {
			[ $queue, $items, $summary, $requests, $error ] = self::transfer_link_only( $client, $queue, max( $batch, 20 ) );
		}
		while ( ! $state['link_only'] && $queue && $requests < $batch ) {
			$entry = $queue[0];
			$input = MigrationRequests::input( (string) $entry['id'] );
			if ( ! $input ) {
				array_shift( $queue );
				continue;
			}
			// selection auto: nur eindeutige Treffer werden angelegt, Mehrdeutiges kommt in die „Offene Auswahl“.
			// Ohne countries nimmt der Server das Standardland der Site.
			$response = $client->create_request( $input, array( 'selection' => 'auto' ), MigrationRequests::idempotency_key( $site, $source, (string) $entry['id'] ) );
			if ( ! $response['ok'] ) {
				$code = (int) $response['code'];
				if ( 429 === $code || 0 === $code || $code >= 500 || 401 === $code || 403 === $code ) {
					// Eintrag bleibt in der Warteschlange – „Fortsetzen“ macht genau hier weiter
					$error = array(
						'ok'      => false,
						'code'    => 0 === $code ? 502 : $code,
						'quota'   => 429 === $code,
						'message' => 429 === $code ? __( 'The daily quota for product requests is used up. Continue tomorrow with “Resume”.', 'affilinode' ) : (string) $response['error'],
					);
					break;
				}
				// Eingabe abgelehnt (z. B. ungültige EAN): als nicht zugeordnet zählen und weiter
				$item = MigrationRequests::item( (string) $entry['id'], (string) $entry['title'], array( 'status' => 'failed' ) );
			} else {
				$item = MigrationRequests::item( (string) $entry['id'], (string) $entry['title'], (array) $response['data'] );
			}
			array_shift( $queue );
			++$requests;
			$summary[ $item['status'] ] = ( $summary[ $item['status'] ] ?? 0 ) + 1;
			$items[]                    = $item;
		}

		$phase['done']      = 'done' === ( $phase['stage'] ?? '' ) && ! $queue;
		$phase['sent']      = $phase['done'] ? max( (int) $phase['sent'], (int) $phase['total'] ) : min( (int) $phase['sent'], (int) $phase['total'] );
		$state['products']  = $phase;
		$state['queue']     = array_slice( $queue, 0, 5000 );
		$state['summary']   = AtkpMigration::add_summary( (array) ( $state['summary'] ?? array() ), $summary );
		$state['requests']  = (int) ( $state['requests'] ?? 0 ) + $requests;
		$state['updatedAt'] = time();
		$progress[ $blog_id ] = $state;
		self::save_progress( $progress, $source );
		$seen_all[ $blog_id ] = $seen;
		self::save_seen( $seen_all, $source );
		if ( $phase['done'] && 'affiliatetheme' !== $source ) {
			// Umzug der Unterseite fertig: gesammelte Tracking-IDs gleich melden statt auf den Cron zu warten
			TrackingSync::push();
		}

		if ( $error ) {
			return $error + array( 'progress' => self::public_state( $state ) );
		}
		return array(
			'ok'       => true,
			'code'     => 200,
			'phase'    => 'products',
			'done'     => $phase['done'],
			'progress' => self::public_state( $state ),
			'open'     => array_slice( array_values( array_filter( $items, static fn( $i ) => 'mapped' !== $i['status'] ) ), 0, 50 ),
		);
	}

	/**
	 * Fortschritt für die Seite (ohne Warteschlange).
	 *
	 * @param array<string, mixed> $state Zustand einer Unterseite.
	 * @return array<string, mixed>
	 */
	private static function public_state( array $state ): array {
		$state['queued'] = count( (array) ( $state['queue'] ?? array() ) );
		unset( $state['queue'] );
		return $state;
	}

	// ─── Hilfsfunktionen ─────────────────────────────────────────────────────

	/**
	 * Unterseiten (Multisite) bzw. die eine Site.
	 *
	 * @return array<int, array{id: int, name: string, url: string}>
	 */
	private static function blogs(): array {
		if ( ! is_multisite() ) {
			return array(
				array(
					'id'   => (int) get_current_blog_id(),
					'name' => (string) get_bloginfo( 'name' ),
					'url'  => home_url( '/' ),
				),
			);
		}
		$blogs = array();
		foreach ( get_sites( array( 'number' => 0, 'deleted' => 0, 'fields' => 'ids' ) ) as $blog_id ) {
			$details = get_blog_details( (int) $blog_id );
			$blogs[] = array(
				'id'   => (int) $blog_id,
				'name' => $details ? (string) $details->blogname : '#' . $blog_id,
				'url'  => $details ? (string) $details->siteurl : '',
			);
		}
		return $blogs;
	}

	/**
	 * @template T
	 * @param callable(): T $callback
	 * @return T
	 */
	private static function in_blog( int $blog_id, callable $callback ) {
		if ( ! is_multisite() ) {
			return $callback();
		}
		switch_to_blog( $blog_id );
		try {
			return $callback();
		} finally {
			restore_current_blog();
		}
	}

	/** Option des Fortschritts: affilinode_<Quelle>_migration (ATKP wie bisher). */
	private static function progress_option( string $source ): string {
		return 'atkp' === $source ? self::PROGRESS : 'affilinode_' . $source . '_migration';
	}

	/** @return array<int, array<string, mixed>> */
	private static function progress( string $source = 'atkp' ): array {
		$option = self::progress_option( $source );
		$value  = is_multisite() ? get_site_option( $option, array() ) : get_option( $option, array() );
		return is_array( $value ) ? $value : array();
	}

	/** @param array<int, array<string, mixed>> $progress Fortschritt je Blog. */
	private static function save_progress( array $progress, string $source = 'atkp' ): void {
		$option = self::progress_option( $source );
		if ( is_multisite() ) {
			update_site_option( $option, $progress );
		} else {
			update_option( $option, $progress, false );
		}
	}

	/**
	 * Bereits angeforderte Kennungen je Blog (eigene Option, damit die Seite sie nicht mit ausliefert).
	 *
	 * @return array<int, string[]>
	 */
	private static function seen( string $source ): array {
		$option = self::progress_option( $source ) . '_seen';
		$value  = is_multisite() ? get_site_option( $option, array() ) : get_option( $option, array() );
		return is_array( $value ) ? $value : array();
	}

	/** @param array<int, string[]> $seen Kennungen je Blog. */
	private static function save_seen( array $seen, string $source ): void {
		$option = self::progress_option( $source ) . '_seen';
		if ( is_multisite() ) {
			update_site_option( $option, $seen );
		} else {
			update_option( $option, $seen, false );
		}
	}

	/** @return array<string, string> */
	private static function i18n(): array {
		return array(
			'analysis'        => __( '1. Analysis', 'affilinode' ),
			'analyseAll'      => __( 'Analyse all subsites', 'affilinode' ),
			'analyse'         => __( 'Analyse', 'affilinode' ),
			'transferTitle'   => __( '2. Transfer', 'affilinode' ),
			'transferHelp'    => __( 'For each subsite, first products, then lists, in small batches. You can stop at any time; “Resume” continues where it left off. Transferring again creates no duplicates.', 'affilinode' ),
			'transferAll'     => __( 'Transfer all subsites', 'affilinode' ),
			'transfer'        => __( 'Transfer', 'affilinode' ),
			'resume'          => __( 'Resume', 'affilinode' ),
			'restart'         => __( 'Start over', 'affilinode' ),
			'stop'            => __( 'Stop', 'affilinode' ),
			'stopping'        => __( 'Stopping after the current batch …', 'affilinode' ),
			'statusTitle'     => __( '3. Status in affilinode', 'affilinode' ),
			'statusHelp'      => __( 'Open entries: products whose Amazon data is still loading (pending), products that cannot be assigned, and conflicts. When refreshing, affilinode reconciles finished requests and synchronised Awin feeds.', 'affilinode' ),
			'refresh'         => __( 'Refresh status', 'affilinode' ),
			'blog'            => __( 'Subsite', 'affilinode' ),
			'products'        => __( 'Products', 'affilinode' ),
			'lists'           => __( 'Lists', 'affilinode' ),
			'shops'           => __( 'Shops', 'affilinode' ),
			'identifiers'     => __( 'Identifiers', 'affilinode' ),
			'shortcodes'      => __( 'Shortcodes', 'affilinode' ),
			'progress'        => __( 'Progress', 'affilinode' ),
			'result'          => __( 'Result', 'affilinode' ),
			'actions'         => __( 'Actions', 'affilinode' ),
			'kind'            => __( 'Type', 'affilinode' ),
			'legacyId'        => __( 'ATKP ID', 'affilinode' ),
			'title'           => __( 'Title', 'affilinode' ),
			'status'          => __( 'Status', 'affilinode' ),
			'reason'          => __( 'Reason / notes', 'affilinode' ),
			'pending'         => __( 'in progress', 'affilinode' ),
			'mapped'          => __( 'assigned', 'affilinode' ),
			'unmapped'        => __( 'not assigned', 'affilinode' ),
			'conflict'        => __( 'conflict', 'affilinode' ),
			'review'          => __( 'review', 'affilinode' ),
			'none'            => __( 'No open entries.', 'affilinode' ),
			'error'           => __( 'Error', 'affilinode' ),
			/* translators: %d: waiting time in seconds */
			'retrying'        => __( 'Error, retrying in %d s …', 'affilinode' ),
			'done'            => __( 'done', 'affilinode' ),
			'notStarted'      => __( 'not started', 'affilinode' ),
			'confirmRestart'  => __( 'Reset the progress of this subsite and transfer from the start? Nothing is deleted in affilinode.', 'affilinode' ),
			'reason.request_queued'          => __( 'Amazon data is loading', 'affilinode' ),
			'reason.request_needs_selection' => __( 'Request is waiting for a choice (Admin → Requests)', 'affilinode' ),
			'reason.request_not_found'       => __( 'ASIN not found on Amazon', 'affilinode' ),
			'reason.request_failed'          => __( 'Amazon lookup failed', 'affilinode' ),
			'reason.awin_shop_missing'       => __( 'no Awin shop with this advertiser ID (activate it in the admin)', 'affilinode' ),
			'reason.awin_feed_pending'       => __( 'Awin feed not synchronised yet', 'affilinode' ),
			'reason.awin_item_not_in_feed'   => __( 'Product not (or no longer) in the Awin feed', 'affilinode' ),
			'reason.awin_item_unmatched'     => __( 'Awin item not assigned to a product (review list)', 'affilinode' ),
			'reason.datafeed_shop_missing'   => __( 'Data feed shop without programid or deleted', 'affilinode' ),
			'reason.no_identifier'           => __( 'no ASIN or feed ID', 'affilinode' ),
			'reason.identifier_conflict'     => __( 'ATKP ID already belongs to another product', 'affilinode' ),
			// Quellen AAWP und AffiliateTheme (Übertragung über Produkt-Aufträge)
			'sourceTitle'          => __( 'Source', 'affilinode' ),
			'posts'                => __( 'Posts', 'affilinode' ),
			'postsShort'           => __( 'Posts', 'affilinode' ),
			'postsAndTables'       => __( 'Tables and posts', 'affilinode' ),
			'tables'               => __( 'Tables', 'affilinode' ),
			'asins'                => __( 'ASINs (unique)', 'affilinode' ),
			'blocks'               => __( 'Blocks', 'affilinode' ),
			'used'                 => __( 'used', 'affilinode' ),
			'titleOnly'            => __( 'title only', 'affilinode' ),
			'noIdentifier'         => __( 'without identifier', 'affilinode' ),
			'requests'             => __( 'Requests', 'affilinode' ),
			'queued'               => __( 'waiting', 'affilinode' ),
			'req.mapped'           => __( 'known or created', 'affilinode' ),
			'req.pending'          => __( 'in progress', 'affilinode' ),
			'req.conflict'         => __( 'Choice needed', 'affilinode' ),
			'req.unmapped'         => __( 'not found', 'affilinode' ),
			'transferHelpRequests' => __( 'For each subsite in small batches: read identifiers and request unknown products from affilinode. You can stop at any time; “Resume” continues where it left off. The server recognises repeated requests and does not count them twice. When the daily quota is used up, the transfer pauses – “Resume” the next day.', 'affilinode' ),
			'statusRequests'       => __( 'Products for which several matches fit equally well are listed in the product import of the respective site under “Open choices”. Requests “in progress” keep running in the background.', 'affilinode' ),
			'reason.request_searching'      => __( 'searching', 'affilinode' ),
			'reason.request_selecting'      => __( 'AI is checking the matches', 'affilinode' ),
			'reason.request_open_selection' => __( 'several matches – Product import → “Open choices”', 'affilinode' ),
			'reason.request_rejected'       => __( 'rejected', 'affilinode' ),
			// Amazon nur als Link (ohne Amazon-Schnittstelle)
			'linkOnlyLabel'                 => __( 'No Amazon interface yet: take over the links only (no prices from Amazon)', 'affilinode' ),
			'linkOnlyHelp'                  => __( 'Amazon shows prices only to websites with enough sales. Until then, each link is attached to the matching product you already have (or one from other shops) and appears as “View at Amazon” without a price. Links without a matching product are not turned into products – add them in the dashboard under Products → “Add Amazon link”, where you give them a name. Nothing is taken from Amazon.', 'affilinode' ),
			'reason.link_needs_name'        => __( 'no matching product yet – add it in the dashboard (Products → Add Amazon link)', 'affilinode' ),
			'reason.link_failed'            => __( 'could not be taken over', 'affilinode' ),
			// Lasso, AmaLinks Pro, ASA, Amazon-Links (#77): Analyse und Umschreiben
			'links'                => __( 'Links', 'affilinode' ),
			'lassoLinks'           => __( 'Lasso links', 'affilinode' ),
			'shortLinks'           => __( 'Short links', 'affilinode' ),
			'otherShops'           => __( 'other shops', 'affilinode' ),
			'unresolved'           => __( 'not resolved', 'affilinode' ),
			'stillActive'          => __( 'plugin still active', 'affilinode' ),
			'tag'                  => __( 'Tracking ID', 'affilinode' ),
			'rewriteTitle'         => __( '4. Convert posts (optional)', 'affilinode' ),
			'rewriteFind'          => __( 'Find posts (preview)', 'affilinode' ),
			'rewriteSelected'      => __( 'Convert selected', 'affilinode' ),
			/* translators: %d: number of posts */
			'rewriteFound'         => __( '%d posts with matches. Nothing has been changed yet.', 'affilinode' ),
			'rewriteNone'          => __( 'No posts with matches found.', 'affilinode' ),
			'loadMore'             => __( 'Load more', 'affilinode' ),
			'selectAll'            => __( 'Select all', 'affilinode' ),
			'selectFirst'          => __( 'Please select at least one post.', 'affilinode' ),
			'post'                 => __( 'Post', 'affilinode' ),
			'found'                => __( 'Found → replacement', 'affilinode' ),
			'unchanged'            => __( 'stays unchanged', 'affilinode' ),
			'convert'              => __( 'Convert', 'affilinode' ),
			'undo'                 => __( 'Undo', 'affilinode' ),
			/* translators: %d: number of replaced places */
			'rewritten'            => __( 'Converted (%d places).', 'affilinode' ),
			'editedSince'          => __( 'Edited since – undo via “Revisions” in the editor.', 'affilinode' ),
			/* translators: %d: number of places without replacement */
			'openItems'            => __( '%d places stay unchanged.', 'affilinode' ),
			/* translators: 1: posts done, 2: posts in total */
			'converting'           => __( 'Converting … %1$d of %2$d posts', 'affilinode' ),
			/* translators: %d: number of replaced places */
			'converted'            => __( 'Done: %d places converted.', 'affilinode' ),
			/* translators: %d: number of posts */
			'confirmRewrite'       => __( 'Convert %d posts now? A revision is saved before each change; you can undo it here.', 'affilinode' ),
			'confirmUndo'          => __( 'Restore the version before the conversion?', 'affilinode' ),
			'convertTo'            => __( 'Convert to', 'affilinode' ),
			'mode.auto'            => __( 'automatic (text link stays text link, image → box)', 'affilinode' ),
			'mode.box'             => __( 'always a box', 'affilinode' ),
			'mode.link'            => __( 'always a text link', 'affilinode' ),
			'keepTag'              => __( 'Keep the tracking ID of the link', 'affilinode' ),
			'kind.shortcode'       => __( 'Shortcode', 'affilinode' ),
			'kind.block'           => __( 'Block', 'affilinode' ),
			'kind.link'            => __( 'Link in the text', 'affilinode' ),
			'kind.text'            => __( 'Text link', 'affilinode' ),
			'kind.image'           => __( 'Image link', 'affilinode' ),
			'kind.iframe'          => __( 'iframe image link', 'affilinode' ),
			'kind.url'             => __( 'Address on its own line', 'affilinode' ),
			'kind.short'           => __( 'Short link', 'affilinode' ),
			'shortTitle'           => __( 'Short links (amzn.to, amzn.eu)', 'affilinode' ),
			'shortHelp'            => __( 'Which product a short link leads to is only known after asking the short link service. Only when you click: at most 5 links per step with a pause, one request without following the redirect, identified as affilinode, after checking the robots.txt of the service. Only targets on Amazon are taken over; nothing else about your site is sent.', 'affilinode' ),
			'shortResolve'         => __( 'Resolve short links', 'affilinode' ),
			'shortRetry'           => __( 'Retry failed ones', 'affilinode' ),
			/* translators: 1: resolved, 2: waiting, 3: failed or not allowed */
			'shortStatus'          => __( '%1$d resolved, %2$d waiting, %3$d failed or not allowed', 'affilinode' ),
			// Zusätze in der ATKP-Analyse
			'trash'                => __( 'trash', 'affilinode' ),
			'manual'               => __( 'manual', 'affilinode' ),
			'search'               => __( 'search', 'affilinode' ),
			'bestseller'           => __( 'bestseller', 'affilinode' ),
			'other'                => __( 'other', 'affilinode' ),
			'withoutShop'          => __( 'without shop', 'affilinode' ),
			'moreOffers'           => __( 'further offers', 'affilinode' ),
			// Beschreibungen der Produkt-Beiträge (Affiliate Toolkit)
			'descriptionsTitle'    => __( 'Descriptions of the product posts', 'affilinode' ),
			'descriptionsLabel'    => __( 'Also take over the descriptions of the product posts', 'affilinode' ),
			'descriptionsHelp'     => __( 'The text of each product post becomes the description of the product in affilinode. It is cleaned first: shortcodes, scripts, images and links to Amazon or affiliate networks are removed, only simple formatting stays (paragraphs, lists, bold text, headings, links). A product that already has a text keeps it, and your posts and pages stay unchanged.', 'affilinode' ),
			'descriptionsRights'   => __( 'Only take over texts you wrote yourself or may use – you are responsible for the rights to your texts.', 'affilinode' ),
			/* translators: 1: product posts with a description, 2: product posts in total, 3: size in KB */
			'descriptionsPreview'  => __( '%1$d of %2$d product posts have a description (%3$s KB in total).', 'affilinode' ),
			'descriptionsCapped'   => __( 'Only the first posts were checked.', 'affilinode' ),
			/* translators: %d: number of product posts */
			'descriptionsShort'    => __( '%d more are too short (under 80 characters) and are skipped.', 'affilinode' ),
			/* translators: %d: number of product posts */
			'descriptionsProtected' => __( '%d password-protected posts are skipped.', 'affilinode' ),
			'examples'             => __( 'Examples', 'affilinode' ),
			/* translators: 1: descriptions taken over, 2: skipped, 3: too short */
			'textsResult'          => __( 'Descriptions: %1$d taken over, %2$d skipped (the product already has a text), %3$d too short', 'affilinode' ),
			/* translators: %d: number of descriptions */
			'textsPending'         => __( '%d descriptions follow as soon as their products are available.', 'affilinode' ),
		) + AtkpAnalysis::strings();
	}
}
