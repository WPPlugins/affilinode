<?php
/**
 * Preisalarm für Leser: „Sag mir Bescheid, wenn das Gerät unter 250 € kostet.“ – und seit #129 dieselbe Maschine für
 * „Sag mir Bescheid, wenn es wieder verfügbar ist.“ (Spalte type: price | stock).
 *
 * Bewusst ganz in WordPress, nicht in der zentralen API: Die Leser-Adresse gehört dem Seitenbetreiber. Sie
 * bleibt in der Datenbank DIESER Site, und die Mail kommt standardmäßig vom Absender der Site (wp_mail). Die
 * zentrale API liefert nur, was sie ohnehin liefert – Preise und Verfügbarkeit. Seit #119 lässt sich der Versand auf
 * affilinode umstellen („Versand der Preisalarme“, AlertMail.php): Dann geht die Adresse je Mail an affilinode
 * (Auftragsverarbeitung), gespeichert bleibt der Alarm weiter hier.
 *
 * Ablauf:
 *   1. Leser trägt Adresse und Wunschpreis ein ([affilinode_price_alert]) bzw. nur die Adresse
 *      ([affilinode_stock_alert], stock_alert="1" an der Produktbox).
 *   2. Bestätigungsmail mit Link (Double-Opt-in) – der Link öffnet eine Seite mit Knopf, erst der Knopf (POST)
 *      bestätigt; ohne ihn passiert nichts, der Eintrag (und mit ihm der Token) verfällt nach sieben Tagen. Läuft
 *      zu Adresse und Produkt schon ein bestätigter Alarm, bleibt er unverändert, bis die neue Anmeldung bestätigt ist.
 *   3. Stündlich (WP-Cron) werden die beobachteten Produkte geprüft. Preisalarm: Fällt der Preis auf den Wunschpreis
 *      oder darunter, geht eine Mail raus. „Wieder verfügbar“: Ist ein Angebot eines Shops, der NICHT Amazon ist,
 *      lieferbar, geht eine Mail mit Link zum Angebot raus (Tracking-ID der Site, Land des Lesers; über
 *      /stock-alert/go, das den Klick zählt). Jeweils genau eine Mail – danach ist der Alarm erledigt.
 *   4. Jede Mail enthält den Abmeldelink; er öffnet eine Seite mit Knopf „Löschen“, der den Eintrag sofort löscht
 *      (danach eine kurze Abmeldebestätigung). Über affilinode tragen die Mails zusätzlich `List-Unsubscribe` mit
 *      One-Click (RFC 8058): Das Mailprogramm ruft denselben Link per POST auf und löscht ohne Seite.
 *   5. Meldet affilinode eine Adresse als dauerhaft unzustellbar oder als Spam-Beschwerde (Webhook
 *      price_alert.mail_failed), werden ihre Alarme deaktiviert (Status bounced) und nach 30 Tagen entfernt.
 *
 * Preisalarm abschaltbar über den Filter `affilinode_price_alerts`. „Wieder verfügbar“ ist Standard aus
 * (Einstellung stock_alerts, Filter `affilinode_stock_alerts`) und mit Amazon-Konto ohne schriftliche Ausnahme immer
 * aus (Amazon-Richtlinie 6(y): keine Alarmfunktionen auf Seiten mit Amazon-Links; Policy.php). Amazon-Angebote
 * lösen nie aus.
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class PriceAlerts {

	/** Stündliche Prüfung. */
	public const HOOK = 'affilinode_price_alert_check';
	/** Schema-Stand der Tabelle (Option je Site). */
	private const SCHEMA_OPTION = 'affilinode_alerts_db';
	/** 2 (#129): Spalten type, offer_url, clicked_at; eindeutig je Adresse, Produkt und Art */
	private const SCHEMA = 2;

	/** Art des Alarms */
	public const PRICE = 'price';
	public const STOCK = 'stock';

	/** Zähler je Art und Monat (ohne Adressen): signups, confirmed, notified, clicks */
	public const STATS_OPTION = 'affilinode_alert_stats';
	/** So viele Monate bleiben die Zähler stehen */
	private const STATS_MONTHS = 13;

	/** Unbestätigte Einträge verfallen (Tage). */
	public const PENDING_DAYS = 7;
	/** Erledigte Einträge werden nach so vielen Tagen entfernt. */
	public const DONE_DAYS = 30;
	/** Höchstens so viele offene Alarme je Adresse. */
	public const MAX_PER_EMAIL = 20;
	/** Höchstens so viele Bestätigungsmails je Adresse und Tag (beide Arten zusammen). */
	public const CONFIRM_MAILS_PER_DAY = 3;
	/** Höchstens so viele Produkte je Prüflauf (ein API-Aufruf je 50). */
	public const CHECK_LIMIT = 200;

	/** Lieferbar im Sinne von „wieder verfügbar“ */
	private const BUYABLE = array( 'in_stock', 'limited', 'preorder' );

	public static function enabled(): bool {
		// Amazon-Richtlinie 6(y): mit Amazon-Konto standardmäßig aus (Policy.php)
		return (bool) Hooks::filter( 'price_alerts', ! Policy::amazon_restricted() );
	}

	/** „Wieder verfügbar“ (#129): Einstellung der Site (Standard aus) und nie mit Amazon-Konto ohne Ausnahme. */
	public static function stock_enabled(): bool {
		$on = ! empty( Settings::get( 'stock_alerts' ) ) && ! Policy::amazon_restricted();
		return (bool) Hooks::filter( 'stock_alerts', $on );
	}

	/** Ist diese Art gerade an? */
	public static function type_enabled( string $type ): bool {
		return self::STOCK === $type ? self::stock_enabled() : self::enabled();
	}

	public static function register_hooks(): void {
		// Datenschutz-Werkzeuge von WordPress (Export/Löschung, Text für die Datenschutzerklärung) – auch wenn der
		// Preisalarm gerade aus ist: Es können noch Einträge in der Tabelle stehen.
		add_filter( 'wp_privacy_personal_data_exporters', array( self::class, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( self::class, 'register_eraser' ) );
		add_action( 'admin_init', array( self::class, 'privacy_policy_content' ) );
		if ( ! self::enabled() && ! self::stock_enabled() ) {
			return;
		}
		add_action( 'init', array( self::class, 'schedule' ) );
		add_action( self::HOOK, array( self::class, 'check' ) );
		add_action( 'rest_api_init', array( self::class, 'routes' ) );
	}

	/** Token aus Bestätigungs-/Abmeldelinks: nur Buchstaben und Ziffern, Groß-/Kleinschreibung bleibt erhalten. */
	public static function clean_token( $value ): string {
		return substr( (string) preg_replace( '/[^A-Za-z0-9]/', '', (string) $value ), 0, 64 );
	}

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'affilinode_price_alerts';
	}

	private static function table_exists(): bool {
		global $wpdb;
		return self::table() === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( self::table() ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- own table, existence check only.
	}

	/**
	 * @param array<string, array> $exporters Registered exporters.
	 * @return array<string, array>
	 */
	public static function register_exporter( array $exporters ): array {
		$exporters['affilinode-price-alerts'] = array(
			'exporter_friendly_name' => __( 'affilinode price alerts', 'affilinode' ),
			'callback'               => array( self::class, 'export_personal_data' ),
		);
		return $exporters;
	}

	/**
	 * @param array<string, array> $erasers Registered erasers.
	 * @return array<string, array>
	 */
	public static function register_eraser( array $erasers ): array {
		$erasers['affilinode-price-alerts'] = array(
			'eraser_friendly_name' => __( 'affilinode price alerts', 'affilinode' ),
			'callback'             => array( self::class, 'erase_personal_data' ),
		);
		return $erasers;
	}

	/**
	 * Personal data export: all price alerts and back-in-stock notifications of this e-mail address.
	 *
	 * @return array{data: array<int, array>, done: bool}
	 */
	public static function export_personal_data( string $email, int $page = 1 ): array {
		global $wpdb;
		if ( ! self::table_exists() ) {
			return array( 'data' => array(), 'done' => true );
		}
		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- own table, privacy export.
			$wpdb->prepare( 'SELECT * FROM %i WHERE email = %s', self::table(), $email ),
			ARRAY_A
		);
		$data = array();
		foreach ( (array) $rows as $row ) {
			$stock  = self::STOCK === ( $row['type'] ?? self::PRICE );
			$fields = array(
				array( 'name' => __( 'Type', 'affilinode' ), 'value' => $stock ? __( 'Back in stock', 'affilinode' ) : __( 'Price alert', 'affilinode' ) ),
				array( 'name' => __( 'Product', 'affilinode' ), 'value' => (string) $row['product_id'] ),
			);
			if ( ! $stock ) {
				$fields[] = array( 'name' => __( 'Target price', 'affilinode' ), 'value' => $row['target'] . ' ' . $row['currency'] );
			}
			$fields[] = array( 'name' => __( 'Status', 'affilinode' ), 'value' => (string) $row['status'] );
			$fields[] = array( 'name' => __( 'Created', 'affilinode' ), 'value' => (string) $row['created_at'] );
			$data[]   = array(
				'group_id'    => 'affilinode-price-alerts',
				'group_label' => __( 'Price alerts', 'affilinode' ),
				'item_id'     => 'price-alert-' . (int) $row['id'],
				'data'        => $fields,
			);
		}
		return array( 'data' => $data, 'done' => true );
	}

	/**
	 * Personal data erasure: delete all alerts of this e-mail address.
	 *
	 * @return array{items_removed: bool, items_retained: bool, messages: string[], done: bool}
	 */
	public static function erase_personal_data( string $email, int $page = 1 ): array {
		global $wpdb;
		$removed = self::table_exists() ? (int) $wpdb->delete( self::table(), array( 'email' => $email ), array( '%s' ) ) : 0; // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- own table, privacy erasure.
		return array(
			'items_removed'  => $removed > 0,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => true,
		);
	}

	/** Suggested text for the site's privacy policy (Settings → Privacy). */
	public static function privacy_policy_content(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		$text = self::privacy_text( AlertMail::route() );
		if ( ! empty( Settings::get( 'stock_alerts' ) ) ) {
			$text .= "\n\n" . self::stock_privacy_text( AlertMail::route() );
		}
		wp_add_privacy_policy_content( 'affilinode', wp_kses_post( wpautop( $text ) ) );
	}

	/** Vorschlag für die Datenschutzerklärung – je nach Versandweg der Mails (#119). */
	public static function privacy_text( string $route ): string {
		if ( AlertMail::AFFILINODE === $route ) {
			return __( 'Price alert: when you set up a price alert, we store your email address, the product and your target price in order to notify you as soon as the price is reached. The sign-up is confirmed by email (double opt-in); every notification contains an unsubscribe link. The emails are sent by our processor affilinode, which receives your email address and the content of the email for this purpose only, keeps a record of delivery for up to 40 days and blocks addresses that cannot be delivered or reported the email as spam. Otherwise the data is not passed on to third parties. Product images are loaded from the servers of affilinode or the retailers; your IP address is transmitted to these servers in the process.', 'affilinode' );
		}
		return __( 'Price alert: when you set up a price alert, we store your email address, the product and your target price in order to notify you as soon as the price is reached. The sign-up is confirmed by email (double opt-in); every notification contains an unsubscribe link. The data is not passed on to third parties. Product images are loaded from the servers of affilinode or the retailers; your IP address is transmitted to these servers in the process.', 'affilinode' );
	}

	/** Vorschlag für die Datenschutzerklärung: „Wieder verfügbar“ (#129) – je nach Versandweg. */
	public static function stock_privacy_text( string $route ): string {
		if ( AlertMail::AFFILINODE === $route ) {
			return __( 'Back-in-stock notification: when you ask to be notified, we store your email address, the product, your language and country in order to send you a single email as soon as the product is available again. The sign-up is confirmed by email (double opt-in); every email contains an unsubscribe link, after the notification the entry is deleted within 30 days. The emails are sent by our processor affilinode, which receives your email address and the content of the email for this purpose only, keeps a record of delivery for up to 40 days and blocks addresses that cannot be delivered or reported the email as spam. We count clicks on the link in the email, without any further data about you.', 'affilinode' );
		}
		return __( 'Back-in-stock notification: when you ask to be notified, we store your email address, the product, your language and country in order to send you a single email as soon as the product is available again. The sign-up is confirmed by email (double opt-in); every email contains an unsubscribe link, after the notification the entry is deleted within 30 days. The data is not passed on to third parties. We count clicks on the link in the email, without any further data about you.', 'affilinode' );
	}

	/** Tabelle anlegen bzw. angleichen – idempotent, nur wenn der Schema-Stand älter ist. */
	public static function install(): void {
		$stored = (int) get_option( self::SCHEMA_OPTION );
		if ( $stored === self::SCHEMA ) {
			return;
		}
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table   = self::table();
		$collate = $wpdb->get_charset_collate();
		// Stand 1 → 2 (#129): Der eindeutige Schlüssel umfasst jetzt auch die Art. dbDelta ändert vorhandene Schlüssel
		// nicht, deshalb den alten vorher entfernen (der neue heißt anders und kommt mit dbDelta).
		if ( 1 === $stored && self::table_exists() ) {
			$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i DROP INDEX email_product', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange -- own table, schema upgrade.
		}
		dbDelta(
			"CREATE TABLE {$table} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				type varchar(10) NOT NULL DEFAULT 'price',
				product_id varchar(64) NOT NULL,
				email varchar(190) NOT NULL,
				target decimal(12,2) NOT NULL DEFAULT 0,
				currency char(3) NOT NULL DEFAULT 'EUR',
				locale varchar(20) NOT NULL DEFAULT '',
				country char(2) NOT NULL DEFAULT '',
				post_id bigint(20) unsigned NOT NULL DEFAULT 0,
				status varchar(12) NOT NULL DEFAULT 'pending',
				token char(32) NOT NULL,
				last_price decimal(12,2) DEFAULT NULL,
				offer_url varchar(2000) DEFAULT NULL,
				created_at datetime NOT NULL,
				confirmed_at datetime DEFAULT NULL,
				notified_at datetime DEFAULT NULL,
				clicked_at datetime DEFAULT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY email_product_type (email,product_id,type),
				KEY token (token),
				KEY status_product (status,product_id)
			) {$collate}"
		);
		update_option( self::SCHEMA_OPTION, self::SCHEMA, true );
	}

	/**
	 * Gibt es die Tabelle (in aktuellem Stand)? Eine Tabelle älteren Stands wird angeglichen – Updates des Plugins
	 * rufen den Aktivierungs-Hook nicht auf. false = keine Tabelle (dort entstand nie ein Alarm).
	 */
	public static function ensure_schema(): bool {
		$stored = (int) get_option( self::SCHEMA_OPTION );
		if ( $stored < 1 ) {
			return false;
		}
		if ( self::SCHEMA !== $stored ) {
			self::install();
		}
		return true;
	}

	/** Stündliche Prüfung planen (einmal je Site). */
	public static function schedule(): void {
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + 15 * MINUTE_IN_SECONDS, 'hourly', self::HOOK );
		}
	}

	// ─── REST ────────────────────────────────────────────────────────────────

	public static function routes(): void {
		$signup = array(
			'id'      => array(
				'type'              => 'string',
				'required'          => true,
				'sanitize_callback' => 'sanitize_text_field',
			),
			'email'   => array(
				'type'              => 'string',
				'required'          => true,
				'sanitize_callback' => 'sanitize_email',
			),
			'post_id' => array(
				'type'    => 'integer',
				'default' => 0,
			),
			'locale'  => array(
				'type'              => 'string',
				'default'           => '',
				'sanitize_callback' => array( Rest::class, 'clean_locale' ),
			),
			'country' => array(
				'type'              => 'string',
				'default'           => '',
				'sanitize_callback' => 'sanitize_text_field',
			),
		);
		if ( self::enabled() ) {
			Rest::route(
				'/price-alert',
				array(
					'methods'             => 'POST',
					'callback'            => array( self::class, 'create' ),
					// Public on purpose: visitors (without an account) sign up for a price alert on (possibly cached)
					// pages, where a nonce would expire. Protected by double opt-in (nothing is sent before the address
					// is confirmed), a limit of open alerts per address and a rate limit per IP.
					'permission_callback' => '__return_true',
					'args'                => $signup + array(
						'target' => array(
							'type'     => 'number',
							'required' => true,
						),
					),
				)
			);
		}
		if ( self::stock_enabled() ) {
			Rest::route(
				'/stock-alert',
				array(
					'methods'             => 'POST',
					'callback'            => array( self::class, 'create_stock' ),
					// Public on purpose, protected like /price-alert: double opt-in, limit per address, rate limit per IP.
					'permission_callback' => '__return_true',
					'args'                => $signup,
				)
			);
		}
		$token = array(
			't' => array(
				'type'              => 'string',
				'required'          => true,
				// Nicht sanitize_key: das macht Kleinbuchstaben, die Tokens (wp_generate_password) sind gemischt –
				// hash_equals schlug dann immer fehl, Bestätigen/Abmelden ging nie (Sicherheitsprüfung 11.10.2026).
				'sanitize_callback' => array( self::class, 'clean_token' ),
			),
		);
		// Bestätigen und Abmelden für beide Arten: Der Token bestimmt den Eintrag.
		foreach ( array( 'confirm', 'cancel' ) as $action ) {
			Rest::route(
				'/price-alert/' . $action,
				array(
					// GET zeigt nur eine Seite mit Knopf, erst POST bestätigt bzw. löscht (Mail-Scanner rufen Links vorab
					// auf). Abmelden per POST ohne Knopf: One-Click aus dem Mailprogramm (List-Unsubscribe-Post, RFC 8058).
					'methods'             => 'GET, POST',
					'callback'            => 'confirm' === $action
						? array( self::class, 'confirm' )
						: array( self::class, 'cancel' ),
					// Public on purpose: links in the e-mails. Authorised by the 32-character random token of the
					// alert (compared with hash_equals); an unknown token changes nothing.
					'permission_callback' => '__return_true',
					'args'                => $token,
				)
			);
		}
		Rest::route(
			'/stock-alert/go',
			array(
				'methods'             => 'GET',
				'callback'            => array( self::class, 'go' ),
				// Public on purpose: link in the back-in-stock email. Authorised by the token; counts the first click
				// and redirects to the offer stored with the notification.
				'permission_callback' => '__return_true',
				'args'                => $token,
			)
		);
	}

	/**
	 * Preisalarm anlegen und Bestätigungsmail schicken.
	 *
	 * @param \WP_REST_Request $request Anfrage.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function create( $request ) {
		return self::signup( $request, self::PRICE );
	}

	/**
	 * „Wieder verfügbar“ anlegen und Bestätigungsmail schicken (#129).
	 *
	 * @param \WP_REST_Request $request Anfrage.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function create_stock( $request ) {
		return self::signup( $request, self::STOCK );
	}

	/**
	 * Alarm anlegen und Bestätigungsmail schicken.
	 *
	 * Die Antwort sagt nie, ob es zu dieser Adresse schon einen Alarm gibt – sonst ließe sich die Route zum
	 * Abfragen fremder Adressen benutzen.
	 *
	 * @param \WP_REST_Request $request Anfrage.
	 * @return \WP_REST_Response|\WP_Error
	 */
	private static function signup( $request, string $type ) {
		if ( ! Ajax::rate_ok() ) {
			return new \WP_Error( 'acp_rate_limited', __( 'Too many requests.', 'affilinode' ), array( 'status' => 429 ) );
		}
		$stock  = self::STOCK === $type;
		$email  = (string) $request->get_param( 'email' );
		$target = $stock ? 0.0 : round( (float) $request->get_param( 'target' ), 2 );
		$id     = trim( (string) $request->get_param( 'id' ) );
		if ( ! is_email( $email ) ) {
			return new \WP_Error( 'acp_email', __( 'This email address does not look right.', 'affilinode' ), array( 'status' => 400 ) );
		}
		if ( '' === $id ) {
			return $stock
				? new \WP_Error( 'acp_product', __( 'Product missing.', 'affilinode' ), array( 'status' => 400 ) )
				: new \WP_Error( 'acp_target', __( 'Please enter a target price greater than 0.', 'affilinode' ), array( 'status' => 400 ) );
		}
		if ( ! $stock && ( $target <= 0 || $target > 1000000 ) ) {
			return new \WP_Error( 'acp_target', __( 'Please enter a target price greater than 0.', 'affilinode' ), array( 'status' => 400 ) );
		}
		self::install();

		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Own table; the limit must see the current state.
		$open = (int) $wpdb->get_var(
			$wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE email = %s AND status <> %s', $table, $email, 'notified' )
		);
		if ( $open >= self::MAX_PER_EMAIL ) {
			return new \WP_Error(
				'acp_too_many',
				__( 'There are already a lot of price alerts for this address.', 'affilinode' ),
				array( 'status' => 429 )
			);
		}

		/*
		 * Schutz gegen Mail-Bombing (Sicherheitsprüfung 11.10.2026): Eine erneute Anmeldung ersetzt den Eintrag und
		 * schickt eine neue Bestätigung – ohne Grenze je Adresse ließen sich so beliebig viele Mails an Fremde
		 * auslösen. Höchstens CONFIRM_MAILS_PER_DAY Bestätigungen je Adresse und Tag; darüber hinaus bleibt alles
		 * unverändert (auch ein bestehender Alarm wird nicht zurückgesetzt). Die Antwort verrät das nicht.
		 */
		$throttle = 'affilinode_pa_mails_' . md5( strtolower( $email ) );
		$sent     = (int) get_transient( $throttle );
		if ( $sent >= self::CONFIRM_MAILS_PER_DAY ) {
			return new \WP_REST_Response(
				array(
					'ok'      => true,
					'message' => $stock
						? __( 'Almost done: we have sent you an email. Please click the link in it to start the notification.', 'affilinode' )
						: __( 'Almost done: we have sent you an email. Please click the link in it to start the price alert.', 'affilinode' ),
				),
				200
			);
		}
		set_transient( $throttle, $sent + 1, DAY_IN_SECONDS );

		$post_id = max( 0, (int) $request->get_param( 'post_id' ) );
		// Nur veröffentlichte Beiträge: sonst landete der Permalink eines privaten/geplanten Beitrags in Mail und Weiterleitung
		if ( $post_id > 0 && function_exists( 'get_post_status' ) && 'publish' !== get_post_status( $post_id ) ) {
			$post_id = 0;
		}
		$scope   = I18n::scope( $post_id ?: null, (string) $request->get_param( 'locale' ), (string) $request->get_param( 'country' ) );
		$token   = wp_generate_password( 32, false, false );
		$now     = current_time( 'mysql', true );
		$row     = array(
			'type'         => $type,
			'product_id'   => substr( $id, 0, 64 ),
			'email'        => $email,
			'target'       => $target,
			'currency'     => 'EUR',
			'locale'       => $scope['locale'],
			'country'      => $scope['country'],
			'post_id'      => $post_id,
			'status'       => 'pending',
			'token'        => $token,
			'created_at'   => $now,
			'confirmed_at' => null,
			'notified_at'  => null,
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Own table, current state needed.
		$existing = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE email = %s AND product_id = %s AND type = %s', $table, $email, $row['product_id'], $type ), ARRAY_A );
		if ( is_array( $existing ) && 'active' === ( $existing['status'] ?? '' ) && (string) ( $existing['email'] ?? '' ) === $email ) {
			/*
			 * Ein laufender Alarm bleibt, bis die neue Anmeldung bestätigt ist (Audit Niedrig 2): Sonst könnte jeder mit
			 * der Adresse eines anderen dessen bestätigten Alarm durch einen unbestätigten ersetzen. Die Änderung
			 * (Wunschpreis, Sprache, Land, Seite) wartet mit eigenem Token auf die Bestätigung und verfällt wie ein
			 * unbestätigter Eintrag.
			 */
			self::remember_change( $token, (int) $existing['id'], $row );
			self::count_stat( $type, 'signups' );
			$row = array_merge( $existing, array_intersect_key( $row, array_flip( array( 'target', 'locale', 'country', 'post_id', 'token' ) ) ) );
		} else {
			// Ein zweiter Versuch zur gleichen Adresse, zum gleichen Produkt und zur gleichen Art ersetzt einen
			// unbestätigten bzw. erledigten Eintrag – so kann jemand seinen Wunschpreis ändern, ohne sich erst abzumelden.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Own table, write.
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE email = %s AND product_id = %s AND type = %s', $table, $email, $row['product_id'], $type ) );
			$wpdb->insert( $table, $row ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Own table, write.
			self::count_stat( $type, 'signups' );
		}

		if ( $stock ) {
			self::mail_stock_confirm( $row );
		} else {
			self::mail_confirm( $row );
		}
		return new \WP_REST_Response(
			array(
				'ok'      => true,
				'message' => $stock
					? __( 'Almost done: we have sent you an email. Please click the link in it to start the notification.', 'affilinode' )
					: __( 'Almost done: we have sent you an email. Please click the link in it to start the price alert.', 'affilinode' ),
			),
			200
		);
	}

	/** Präfix der Rückmeldung (?ac_alert=…) je Art */
	private static function result( array $row, string $result ): string {
		return ( self::STOCK === ( $row['type'] ?? self::PRICE ) ? 'stock_' : '' ) . $result;
	}

	/** Feld des Knopfs auf der Bestätigungsseite (POST): unterscheidet ihn von der One-Click-Abmeldung (RFC 8058). */
	public const FORM_FIELD = 'acp_do';

	/** Transient einer wartenden Änderung eines laufenden Alarms (Audit Niedrig 2), je Token. */
	private const CHANGE = 'affilinode_pa_change_';

	/**
	 * Bestätigen (Link aus der Mail). GET zeigt nur eine Seite mit Knopf – Mail-Scanner, die Links vorab aufrufen,
	 * bestätigen so nichts (Audit Niedrig 3). Erst der Knopf (POST) bestätigt.
	 *
	 * @param \WP_REST_Request $request Anfrage.
	 */
	public static function confirm( $request ) {
		$token = (string) $request->get_param( 't' );
		if ( ! self::is_post( $request ) ) {
			$found = self::resolve( $token );
			if ( null === $found || ( null === $found['change'] && ! self::confirmable( $found['row'] ) ) ) {
				return self::back( null === $found ? 0 : (int) $found['row']['post_id'], null === $found ? 'unknown' : self::result( $found['row'], 'unknown' ) );
			}
			self::page( 'confirm', $found['row'], $token );
		}
		$done = self::do_confirm( $token );
		return self::back( $done['post'], $done['result'] );
	}

	/**
	 * Abmelden (Link aus jeder Mail). GET zeigt eine Seite mit Knopf, der Knopf (POST mit FORM_FIELD) löscht den
	 * Eintrag. Ein POST ohne das Feld ist die One-Click-Abmeldung aus dem Mailprogramm (RFC 8058): löschen, ohne
	 * Weiterleitung und ohne Abmeldebestätigung.
	 *
	 * @param \WP_REST_Request $request Anfrage.
	 */
	public static function cancel( $request ) {
		$token = (string) $request->get_param( 't' );
		if ( ! self::is_post( $request ) ) {
			$found = self::resolve( $token );
			if ( null === $found ) {
				return self::back( 0, 'unknown' );
			}
			self::page( 'cancel', $found['row'], $token );
		}
		$one_click = '' === (string) $request->get_param( self::FORM_FIELD );
		$done      = self::do_cancel( $token, ! $one_click );
		return $one_click ? new \WP_REST_Response( array( 'ok' => true ), 200 ) : self::back( $done['post'], $done['result'] );
	}

	/** POST-Anfrage? */
	private static function is_post( $request ): bool {
		return method_exists( $request, 'get_method' ) && 'POST' === $request->get_method();
	}

	/**
	 * Eintrag zu einem Token: der Alarm selbst oder – bei einer wartenden Änderung eines laufenden Alarms – dieser mit
	 * der Änderung.
	 *
	 * @return array{row: array, change: ?array}|null
	 */
	private static function resolve( string $token ): ?array {
		$row = self::by_token( $token );
		if ( null !== $row ) {
			return array(
				'row'    => $row,
				'change' => null,
			);
		}
		$change = 32 === strlen( $token ) ? get_transient( self::CHANGE . hash( 'sha256', $token ) ) : false;
		if ( ! is_array( $change ) || empty( $change['id'] ) ) {
			return null;
		}
		$row = self::by_id( (int) $change['id'] );
		return null === $row ? null : array(
			'row'    => $row,
			'change' => $change,
		);
	}

	/**
	 * Lässt sich der Eintrag (noch) bestätigen? Laufende ja (nichts ändert sich), unbestätigte nur innerhalb von
	 * PENDING_DAYS – der Token verfällt dann (Audit Niedrig 3). Erledigte und unzustellbare nie: ein alter Link
	 * schaltet sie nicht wieder ein.
	 */
	public static function confirmable( array $row, ?int $now = null ): bool {
		$status = (string) ( $row['status'] ?? '' );
		if ( 'active' === $status ) {
			return true;
		}
		$created = strtotime( (string) ( $row['created_at'] ?? '' ) . ' UTC' );
		return 'pending' === $status && false !== $created && $created >= ( $now ?? time() ) - self::PENDING_DAYS * DAY_IN_SECONDS;
	}

	/**
	 * Bestätigung ausführen (Knopf der Bestätigungsseite).
	 *
	 * @return array{post: int, result: string} Seite und Rückmeldung (?ac_alert=…).
	 */
	public static function do_confirm( string $token ): array {
		$found = self::resolve( $token );
		if ( null === $found ) {
			return array(
				'post'   => 0,
				'result' => 'unknown',
			);
		}
		global $wpdb;
		$row = $found['row'];
		if ( null !== $found['change'] ) {
			// Wartende Änderung eines laufenden Alarms übernehmen; der Token des Alarms bleibt (ältere Links gelten weiter)
			$change = (array) $found['change'];
			$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Own table, write.
				self::table(),
				array(
					'target'       => (float) ( $change['target'] ?? $row['target'] ),
					'locale'       => (string) ( $change['locale'] ?? $row['locale'] ),
					'country'      => (string) ( $change['country'] ?? $row['country'] ),
					'post_id'      => (int) ( $change['post_id'] ?? $row['post_id'] ),
					'confirmed_at' => current_time( 'mysql', true ),
				),
				array( 'id' => (int) $row['id'] )
			);
			delete_transient( self::CHANGE . hash( 'sha256', $token ) );
			return array(
				'post'   => (int) ( $change['post_id'] ?? $row['post_id'] ),
				'result' => self::result( $row, 'confirmed' ),
			);
		}
		if ( ! self::confirmable( $row ) ) {
			return array(
				'post'   => (int) $row['post_id'],
				'result' => self::result( $row, 'unknown' ),
			);
		}
		if ( 'pending' === ( $row['status'] ?? '' ) ) {
			self::count_stat( (string) ( $row['type'] ?? self::PRICE ), 'confirmed' );
		}
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Own table, write.
			self::table(),
			array(
				'status'       => 'active',
				'confirmed_at' => current_time( 'mysql', true ),
			),
			array( 'id' => (int) $row['id'] )
		);
		return array(
			'post'   => (int) $row['post_id'],
			'result' => self::result( $row, 'confirmed' ),
		);
	}

	/**
	 * Abmeldung ausführen: Eintrag löschen (auch über den Token einer wartenden Änderung – er belegt den Zugang zum
	 * Postfach), mit $notify eine kurze Abmeldebestätigung an bestätigte Adressen.
	 *
	 * @return array{post: int, result: string} Seite und Rückmeldung (?ac_alert=…).
	 */
	public static function do_cancel( string $token, bool $notify ): array {
		$found = self::resolve( $token );
		if ( null === $found ) {
			return array(
				'post'   => 0,
				'result' => 'unknown',
			);
		}
		global $wpdb;
		$row = $found['row'];
		$wpdb->delete( self::table(), array( 'id' => (int) $row['id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Own table, write.
		if ( null !== $found['change'] ) {
			delete_transient( self::CHANGE . hash( 'sha256', $token ) );
		}
		// Nur bestätigte Alarme: Wer nie bestätigt hat, bekommt auch keine Abmeldebestätigung
		if ( $notify && ( 'active' === $row['status'] || 'notified' === $row['status'] ) ) {
			self::mail_unsubscribed( $row );
		}
		return array(
			'post'   => (int) $row['post_id'],
			'result' => self::result( $row, 'cancelled' ),
		);
	}

	/**
	 * Änderung eines laufenden Alarms vormerken, bis sie bestätigt ist (verfällt nach PENDING_DAYS).
	 *
	 * @param array<string, mixed> $row Neue Werte (target, locale, country, post_id).
	 */
	private static function remember_change( string $token, int $id, array $row ): void {
		set_transient(
			self::CHANGE . hash( 'sha256', $token ),
			array(
				'id'      => $id,
				'target'  => (float) $row['target'],
				'locale'  => (string) $row['locale'],
				'country' => (string) $row['country'],
				'post_id' => (int) $row['post_id'],
			),
			self::PENDING_DAYS * DAY_IN_SECONDS
		);
	}

	/**
	 * Seite mit Knopf zum Bestätigen bzw. Abmelden ausgeben (auf GET aus der Mail) und beenden.
	 *
	 * @param string $action confirm | cancel
	 * @param array  $row    Alarm-Zeile.
	 * @param string $token  Token aus dem Link (bei einer wartenden Änderung nicht der des Alarms).
	 */
	private static function page( string $action, array $row, string $token ): void {
		if ( ! headers_sent() ) {
			status_header( 200 );
			header( 'Content-Type: text/html; charset=utf-8' );
			header( 'Cache-Control: no-store' );
			header( 'X-Robots-Tag: noindex, nofollow' );
			header( 'X-Frame-Options: DENY' );
			header( "Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; frame-ancestors 'none'" );
			header( 'Referrer-Policy: no-referrer' );
		}
		echo '<!doctype html>' . wp_kses( self::page_html( $action, $row, self::link( $action, $token ) ), self::page_allowed_html(), View::protocols() );
		exit;
	}

	/**
	 * HTML der Seite mit Knopf (reine Funktion bis auf die Übersetzungen). Das Formular schickt an dieselbe Adresse
	 * (Token in der Adresse) mit FORM_FIELD.
	 *
	 * @param string $action confirm | cancel
	 * @param array  $row    Alarm-Zeile.
	 * @param string $url    Adresse des Formulars (Link aus der Mail).
	 */
	public static function page_html( string $action, array $row, string $url ): string {
		$stock = self::STOCK === ( $row['type'] ?? self::PRICE );
		if ( 'confirm' === $action ) {
			$title  = $stock ? __( 'Confirm notification', 'affilinode' ) : __( 'Confirm price alert', 'affilinode' );
			$text   = $stock ? __( 'Please confirm once – only then does the notification start:', 'affilinode' ) : __( 'Please confirm once – only then does the price alert start:', 'affilinode' );
			$button = __( 'Confirm', 'affilinode' );
		} else {
			$title  = $stock ? __( 'Delete notification', 'affilinode' ) : __( 'Delete price alert', 'affilinode' );
			$text   = $stock ? __( 'Do you want to delete this notification? Your address will then be removed.', 'affilinode' ) : __( 'Do you want to delete this price alert? Your address will then be removed.', 'affilinode' );
			$button = __( 'Delete', 'affilinode' );
		}
		$site = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
		// Stile über die Style-API von WordPress (kein eingebettetes <style> im Code)
		if ( ! wp_style_is( 'affilinode-alert-page', 'registered' ) ) {
			wp_register_style( 'affilinode-alert-page', false, array(), VERSION );
			wp_add_inline_style( 'affilinode-alert-page', 'body{font:16px/1.5 system-ui,sans-serif;margin:0;padding:12vh 16px;background:#f6f7f9;color:#111827}main{max-width:28rem;margin:0 auto;background:#fff;border-radius:12px;padding:24px;box-shadow:0 1px 3px rgba(0,0,0,.1)}h1{font-size:1.25rem;margin:0 0 .5rem}button{font:inherit;font-weight:600;padding:.6rem 1.2rem;border:0;border-radius:8px;background:#111827;color:#fff;cursor:pointer}' );
		}
		ob_start();
		wp_print_styles( 'affilinode-alert-page' );
		$styles = (string) ob_get_clean();
		return '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
			. '<meta name="robots" content="noindex,nofollow"><meta name="referrer" content="no-referrer"><title>' . esc_html( $title . ' – ' . $site ) . '</title>'
			. $styles
			. '</head><body><main><h1>' . esc_html( $title ) . '</h1><p>' . esc_html( rtrim( $text, ':' ) . '.' ) . '</p>'
			. '<form method="post" action="' . esc_url( $url ) . '"><input type="hidden" name="' . esc_attr( self::FORM_FIELD ) . '" value="1">'
			. '<button type="submit">' . esc_html( $button ) . '</button></form><p><small>' . esc_html( $site ) . '</small></p></main></body></html>';
	}

	/**
	 * Erlaubtes HTML der Bestätigungsseite: die Elemente der Boxen plus die Hülle des Dokuments (html, head, meta, style, body, main).
	 *
	 * @return array<string, array<string, bool>>
	 */
	private static function page_allowed_html(): array {
		return array_merge(
			View::allowed_page_html(),
			array(
				'html'  => array(
					'lang' => true,
					'dir'  => true,
				),
				'head'  => array(),
				'meta'  => array(
					'charset' => true,
					'name'    => true,
					'content' => true,
				),
				'style' => array(
					'id'    => true,
					'media' => true,
					'type'  => true,
				),
				'body'  => array(),
				'main'  => array(),
			)
		);
	}

	/**
	 * @return array<string, mixed>|null
	 */
	private static function by_id( int $id ): ?array {
		if ( $id < 1 ) {
			return null;
		}
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Own table, lookup by primary key.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', self::table(), $id ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Link der „Wieder verfügbar“-Mail (#129): ersten Klick zählen und zum Angebot weiterleiten, das bei der
	 * Benachrichtigung lieferbar war (mit Tracking-ID der Site). Ohne Angebot zurück zur Seite.
	 *
	 * @param \WP_REST_Request $request Anfrage.
	 */
	public static function go( $request ) {
		$row = self::by_token( (string) $request->get_param( 't' ) );
		$url = is_array( $row ) ? (string) ( $row['offer_url'] ?? '' ) : '';
		if ( ! $row || ! preg_match( '#^https?://#i', $url ) ) {
			return self::back( is_array( $row ) ? (int) $row['post_id'] : 0, 'stock_unknown' );
		}
		if ( empty( $row['clicked_at'] ) ) {
			global $wpdb;
			$wpdb->update( self::table(), array( 'clicked_at' => current_time( 'mysql', true ) ), array( 'id' => (int) $row['id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Own table, write.
			self::count_stat( self::STOCK, 'clicks' );
		}
		// Ziel ist das Angebot eines Shops (fremde Domain) aus der eigenen Tabelle – wp_safe_redirect ginge nur auf
		// die eigene Site. Der Link steht nur in der Mail an die bestätigte Adresse.
		wp_redirect( $url, 302 ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- offer URL stored by the plugin itself.
		exit;
	}

	/**
	 * Alarme dauerhaft unzustellbarer Adressen deaktivieren (Webhook price_alert.mail_failed, #119). Sie werden
	 * nicht mehr geprüft und nach DONE_DAYS entfernt.
	 *
	 * @param string[] $emails Adressen.
	 * @return int Anzahl deaktivierter Alarme.
	 */
	public static function deactivate_emails( array $emails ): int {
		$emails = array_values( array_filter( array_map( 'strval', $emails ), 'is_email' ) );
		if ( ! $emails || (int) get_option( self::SCHEMA_OPTION ) < 1 ) {
			return 0;
		}
		global $wpdb;
		$count = 0;
		foreach ( array_slice( $emails, 0, 100 ) as $email ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Own table, write.
			$count += (int) $wpdb->query(
				$wpdb->prepare(
					"UPDATE %i SET status = 'bounced', notified_at = %s WHERE email = %s AND status <> 'bounced'",
					self::table(),
					current_time( 'mysql', true ),
					$email
				)
			);
		}
		return $count;
	}

	/**
	 * @return array<string, mixed>|null
	 */
	private static function by_token( string $token ): ?array {
		if ( 32 !== strlen( $token ) ) {
			return null;
		}
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Own table, one-time token lookup.
		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE token = %s', $table, $token ),
			ARRAY_A
		);
		// hash_equals gegen Zeitunterschiede – die Abfrage oben ist bereits exakt, das ist die Sorgfalt danach.
		return is_array( $row ) && hash_equals( (string) $row['token'], $token ) ? $row : null;
	}

	/** Zurück zur Seite mit dem Alarm (oder zur Startseite), mit Ergebnis im Query-Parameter. */
	private static function back( int $post_id, string $result ) {
		$url = $post_id > 0 ? (string) get_permalink( $post_id ) : home_url( '/' );
		if ( '' === $url ) {
			$url = home_url( '/' );
		}
		wp_safe_redirect( add_query_arg( 'ac_alert', $result, $url ), 302 );
		exit;
	}

	// ─── Prüfung (WP-Cron) ───────────────────────────────────────────────────

	/**
	 * Preise bzw. Verfügbarkeit der beobachteten Produkte prüfen und fällige Mails schicken.
	 *
	 * @return array{checked: int, notified: int, removed: int}
	 */
	public static function check(): array {
		$result = array(
			'checked'  => 0,
			'notified' => 0,
			'removed'  => 0,
		);
		// Ohne Tabelle nichts tun: Der Lauf liegt auf jeder Site an, auch wenn dort nie ein Alarm entstand.
		if ( ! self::ensure_schema() ) {
			return $result;
		}
		$result['removed'] = self::prune();
		// Nur Arten, die gerade an sind – abgeschaltete bleiben stehen (und verfallen nicht), schicken aber nichts.
		$types = array_values( array_filter( array( self::PRICE, self::STOCK ), array( self::class, 'type_enabled' ) ) );
		if ( ! $types ) {
			return $result;
		}
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Own table, read by the hourly cron job.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE status = %s AND type IN (' . implode( ', ', array_fill( 0, count( $types ), '%s' ) ) . ') ORDER BY id LIMIT %d', // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders for the enabled types.
				$table,
				'active',
				...array_merge( $types, array( self::CHECK_LIMIT ) )
			),
			ARRAY_A
		);
		if ( ! $rows ) {
			return $result;
		}

		// Nach Sprache und Land bündeln: ein Aufruf je Gruppe, nicht je Alarm.
		$groups = array();
		foreach ( $rows as $row ) {
			$key = $row['locale'] . '|' . $row['country'];
			$groups[ $key ][] = $row;
		}
		$repository = Plugin::instance()->repository();
		foreach ( $groups as $key => $group ) {
			[ $locale, $country ] = explode( '|', (string) $key, 2 );
			$ids  = array_values( array_unique( array_column( $group, 'product_id' ) ) );
			$data = $repository->products( $ids, $locale, $country );
			foreach ( $group as $row ) {
				$product = $data['products'][ $row['product_id'] ] ?? null;
				if ( ! is_array( $product ) ) {
					continue;
				}
				++$result['checked'];
				if ( self::STOCK === ( $row['type'] ?? self::PRICE ) ) {
					if ( self::notify_stock( $row, $product ) ) {
						++$result['notified'];
					}
					continue;
				}
				$best = self::best_price( $product );
				if ( null === $best ) {
					continue;
				}
				$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Own table, write.
					$table,
					array( 'last_price' => round( $best['amount'], 2 ) ),
					array( 'id' => (int) $row['id'] )
				);
				if ( ! self::due( $row, $best ) ) {
					continue;
				}
				if ( self::mail_alert( $row, $product, $best ) ) {
					++$result['notified'];
					self::count_stat( self::PRICE, 'notified' );
					$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Own table, write.
						$table,
						array(
							'status'      => 'notified',
							'notified_at' => current_time( 'mysql', true ),
						),
						array( 'id' => (int) $row['id'] )
					);
				}
			}
		}
		return $result;
	}

	/**
	 * „Wieder verfügbar“ (#129): Ist ein Angebot außer Amazon lieferbar, genau eine Mail schicken und den Eintrag mit
	 * dem Angebot als erledigt markieren.
	 *
	 * @param array $row     Alarm-Zeile.
	 * @param array $product Produkt aus /v1/products.
	 */
	private static function notify_stock( array $row, array $product ): bool {
		$offer = self::stock_offer( $product );
		if ( null === $offer ) {
			return false;
		}
		// Link mit Tracking-ID der Site und Zuordnung (Beitrag, Box-Art „stock_alert“) wie in den Boxen
		$url = class_exists( View::class )
			? View::offer_url(
				$offer['offer'],
				array(
					'post' => (int) $row['post_id'],
					'kind' => 'stock_alert',
				),
				array( 'product' => array( 'id' => (string) ( $product['id'] ?? '' ) ) )
			)
			: $offer['url'];
		if ( ! self::mail_stock( $row, $product, $offer ) ) {
			return false;
		}
		global $wpdb;
		$wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Own table, write.
			self::table(),
			array(
				'status'      => 'notified',
				'notified_at' => current_time( 'mysql', true ),
				'offer_url'   => substr( $url, 0, 2000 ),
			),
			array( 'id' => (int) $row['id'] )
		);
		self::count_stat( self::STOCK, 'notified' );
		return true;
	}

	/**
	 * Ist der Alarm fällig? Nur der Vergleich, damit er ohne Datenbank prüfbar ist.
	 *
	 * Ein Zehntelcent Spielraum, weil Beträge über Dezimalspalten und Gleitkommazahlen laufen: 249,99 soll
	 * einen Wunschpreis von 249,99 auslösen.
	 *
	 * @param array $row  Alarm-Zeile (target).
	 * @param array $best Günstigstes Angebot (amount).
	 */
	public static function due( array $row, array $best ): bool {
		$target = (float) ( $row['target'] ?? 0 );
		$amount = (float) ( $best['amount'] ?? 0 );
		return $target > 0 && $amount > 0 && $amount <= $target + 0.001;
	}

	/**
	 * Günstigstes lieferbares Angebot – gerechnet wird mit dem Gesamtpreis (mit Versand), wie im
	 * Preisverlauf.
	 *
	 * @param array $product Produkt aus /v1/products.
	 * @return array{amount: float, currency: string, formatted: string, shop: string}|null
	 */
	public static function best_price( array $product ): ?array {
		$best = null;
		foreach ( (array) ( $product['offers'] ?? array() ) as $offer ) {
			$availability = (string) ( $offer['availability'] ?? '' );
			if ( 'out_of_stock' === $availability || 'unknown' === $availability ) {
				continue;
			}
			$money = is_array( $offer['total'] ?? null ) ? $offer['total'] : ( $offer['price'] ?? null );
			if ( ! is_array( $money ) || ! isset( $money['amount'] ) ) {
				continue;
			}
			$amount = (float) $money['amount'];
			if ( $amount <= 0 ) {
				continue;
			}
			if ( null === $best || $amount < $best['amount'] ) {
				$best = array(
					'amount'    => $amount,
					'currency'  => (string) ( $money['currency'] ?? 'EUR' ),
					'formatted' => (string) ( $money['formatted'] ?? '' ),
					'shop'      => (string) ( $offer['shop']['name'] ?? '' ),
				);
			}
		}
		return $best;
	}

	/**
	 * Das Angebot, das „Wieder verfügbar“ auslöst (#129): lieferbar (auf Lager, wenige, vorbestellbar), NICHT Amazon,
	 * mit Link; das günstigste nach Gesamtpreis, Einzelstücke vor Mehrfachpacks. null = nicht verfügbar.
	 *
	 * @param array $product Produkt aus /v1/products.
	 * @return array{offer: array, url: string, amount: float, currency: string, formatted: string, shop: string}|null
	 */
	public static function stock_offer( array $product ): ?array {
		$candidates = array();
		foreach ( (array) ( $product['offers'] ?? array() ) as $offer ) {
			if ( ! is_array( $offer ) || ! in_array( (string) ( $offer['availability'] ?? '' ), self::BUYABLE, true ) ) {
				continue;
			}
			if ( 'amazon' === (string) ( $offer['shop']['type'] ?? '' ) || '' === (string) ( $offer['url'] ?? '' ) ) {
				continue;
			}
			$money = is_array( $offer['total'] ?? null ) ? $offer['total'] : ( $offer['price'] ?? null );
			if ( ! is_array( $money ) || (float) ( $money['amount'] ?? 0 ) <= 0 ) {
				continue;
			}
			$candidates[] = array( $offer, $money );
		}
		$singles = array_filter( $candidates, static fn( $c ) => (int) ( $c[0]['packQuantity'] ?? 1 ) <= 1 );
		$best    = null;
		foreach ( $singles ? $singles : $candidates as [ $offer, $money ] ) {
			if ( null === $best || (float) $money['amount'] < $best['amount'] ) {
				$best = array(
					'offer'     => $offer,
					'url'       => (string) $offer['url'],
					'amount'    => (float) $money['amount'],
					'currency'  => (string) ( $money['currency'] ?? 'EUR' ),
					'formatted' => (string) ( $money['formatted'] ?? '' ),
					'shop'      => (string) ( $offer['shop']['name'] ?? '' ),
				);
			}
		}
		return $best;
	}

	/** Unbestätigtes und längst Erledigtes entfernen. */
	public static function prune(): int {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Own table, cleanup.
		return (int) $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM %i WHERE (status = 'pending' AND created_at < %s) OR (status IN ('notified', 'bounced') AND notified_at < %s)",
				$table,
				gmdate( 'Y-m-d H:i:s', time() - self::PENDING_DAYS * DAY_IN_SECONDS ),
				gmdate( 'Y-m-d H:i:s', time() - self::DONE_DAYS * DAY_IN_SECONDS )
			)
		);
	}

	// ─── Statistik (ohne Adressen) ───────────────────────────────────────────

	/** Zähler der Art im laufenden Monat erhöhen (signups, confirmed, notified, clicks). */
	public static function count_stat( string $type, string $key ): void {
		$stats = get_option( self::STATS_OPTION, array() );
		$stats = is_array( $stats ) ? $stats : array();
		$month = gmdate( 'Y-m' );
		$type  = self::STOCK === $type ? self::STOCK : self::PRICE;
		$stats[ $type ][ $month ][ $key ] = (int) ( $stats[ $type ][ $month ][ $key ] ?? 0 ) + 1;
		// Nur die letzten Monate behalten
		krsort( $stats[ $type ] );
		$stats[ $type ] = array_slice( $stats[ $type ], 0, self::STATS_MONTHS, true );
		update_option( self::STATS_OPTION, $stats, false );
	}

	/**
	 * Summen der Art über die letzten Monate (einschließlich des laufenden).
	 *
	 * @return array{signups: int, confirmed: int, notified: int, clicks: int}
	 */
	public static function stats( string $type, int $months = 12 ): array {
		$stats  = get_option( self::STATS_OPTION, array() );
		$rows   = is_array( $stats ) && is_array( $stats[ $type ] ?? null ) ? $stats[ $type ] : array();
		$since  = gmdate( 'Y-m', (int) strtotime( '-' . max( 0, $months - 1 ) . ' months', strtotime( gmdate( 'Y-m-01' ) ) ) );
		$totals = array(
			'signups'   => 0,
			'confirmed' => 0,
			'notified'  => 0,
			'clicks'    => 0,
		);
		foreach ( $rows as $month => $counts ) {
			if ( (string) $month < $since || ! is_array( $counts ) ) {
				continue;
			}
			foreach ( array_keys( $totals ) as $key ) {
				$totals[ $key ] += (int) ( $counts[ $key ] ?? 0 );
			}
		}
		return $totals;
	}

	/** Abschnitt in der Auswertung: Preisalarme und „Wieder verfügbar“ der letzten 12 Monate. */
	public static function stats_section(): void {
		$price = self::stats( self::PRICE );
		$stock = self::stats( self::STOCK );
		if ( ! self::enabled() && ! self::stock_enabled() && 0 === array_sum( $price ) + array_sum( $stock ) ) {
			return;
		}
		$rows = array(
			array( __( 'Price alerts', 'affilinode' ), $price, false ),
			array( __( 'Back in stock', 'affilinode' ), $stock, true ),
		);
		echo '<h2>' . esc_html__( 'Price alerts and back-in-stock notifications', 'affilinode' ) . '</h2>';
		echo '<p class="description">' . esc_html__( 'Last 12 months, counted on this website without any data about the readers. Clicks only for back-in-stock emails (link via this website).', 'affilinode' ) . '</p>';
		echo '<table class="widefat striped acp-stats__table" style="max-width:48rem"><thead><tr>';
		echo '<th>' . esc_html__( 'Type', 'affilinode' ) . '</th>';
		echo '<th class="num">' . esc_html__( 'Sign-ups', 'affilinode' ) . '</th>';
		echo '<th class="num">' . esc_html__( 'Confirmed', 'affilinode' ) . '</th>';
		echo '<th class="num">' . esc_html__( 'Emails sent', 'affilinode' ) . '</th>';
		echo '<th class="num">' . esc_html__( 'Clicks', 'affilinode' ) . '</th>';
		echo '</tr></thead><tbody>';
		foreach ( $rows as [ $label, $counts, $clicks ] ) {
			echo '<tr><td>' . esc_html( $label ) . '</td>';
			foreach ( array( 'signups', 'confirmed', 'notified' ) as $key ) {
				echo '<td class="num">' . esc_html( number_format_i18n( $counts[ $key ] ) ) . '</td>';
			}
			echo '<td class="num">' . esc_html( $clicks ? number_format_i18n( $counts['clicks'] ) : '–' ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}

	// ─── Mails ───────────────────────────────────────────────────────────────

	public static function link( string $action, string $token ): string {
		$path = 'go' === $action ? '/stock-alert/go' : '/price-alert/' . $action;
		return add_query_arg( 't', $token, rest_url( Rest::NS . $path ) );
	}

	/**
	 * @param array $row Alarm-Zeile.
	 */
	private static function mail_confirm( array $row ): bool {
		$site   = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
		$target = self::amount( (float) $row['target'], (string) $row['currency'], (string) $row['locale'] );
		$body   = implode(
			"\n",
			array(
				__( 'Hello,', 'affilinode' ),
				'',
				sprintf(
					/* translators: 1: price, 2: site name */
					__( 'you would like to be notified when the price drops to %1$s or below (%2$s).', 'affilinode' ),
					$target,
					$site
				),
				'',
				__( 'Please confirm once – only then does the price alert start:', 'affilinode' ),
				self::link( 'confirm', (string) $row['token'] ),
				'',
				__( 'Wasn’t you? Then simply do nothing; without confirmation nothing happens and the entry expires on its own.', 'affilinode' ),
			)
		);
		return AlertMail::send(
			'confirm',
			(string) $row['email'],
			__( 'Confirm price alert', 'affilinode' ),
			$body,
			array(
				'locale' => (string) $row['locale'],
				'price'  => array( 'target' => $target ),
				'links'  => array(
					'confirm'     => self::link( 'confirm', (string) $row['token'] ),
					'unsubscribe' => self::link( 'cancel', (string) $row['token'] ),
				),
			)
		);
	}

	/** Titel des Produkts für die Mails „Wieder verfügbar“ – aus dem Zwischenspeicher, sonst neutral. */
	private static function product_title( array $row ): string {
		$title = '';
		if ( class_exists( Plugin::class ) && method_exists( Plugin::class, 'instance' ) ) {
			$data  = Plugin::instance()->repository()->products( array( (string) $row['product_id'] ), (string) $row['locale'], (string) $row['country'] );
			$title = (string) ( $data['products'][ (string) $row['product_id'] ]['title'] ?? '' );
		}
		return '' !== $title ? $title : __( 'the product', 'affilinode' );
	}

	/**
	 * Bestätigung „Wieder verfügbar“ (#129).
	 *
	 * @param array $row Alarm-Zeile.
	 */
	private static function mail_stock_confirm( array $row ): bool {
		$site  = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
		$title = self::product_title( $row );
		$body  = implode(
			"\n",
			array(
				__( 'Hello,', 'affilinode' ),
				'',
				sprintf(
					/* translators: 1: product title, 2: site name */
					__( 'you would like to be notified as soon as %1$s is available again (%2$s).', 'affilinode' ),
					$title,
					$site
				),
				'',
				__( 'Please confirm once – only then does the notification start:', 'affilinode' ),
				self::link( 'confirm', (string) $row['token'] ),
				'',
				__( 'Wasn’t you? Then simply do nothing; without confirmation nothing happens and the entry expires on its own.', 'affilinode' ),
			)
		);
		return AlertMail::send(
			'confirm',
			(string) $row['email'],
			__( 'Confirm notification', 'affilinode' ),
			$body,
			array(
				'alert'   => self::STOCK,
				'locale'  => (string) $row['locale'],
				'product' => array( 'title' => $title ),
				'links'   => array(
					'confirm'     => self::link( 'confirm', (string) $row['token'] ),
					'unsubscribe' => self::link( 'cancel', (string) $row['token'] ),
				),
			)
		);
	}

	/**
	 * Kurze Bestätigung nach dem Abmelden (Link aus der Mail).
	 *
	 * @param array $row Alarm-Zeile (schon gelöscht).
	 */
	private static function mail_unsubscribed( array $row ): bool {
		$stock = self::STOCK === ( $row['type'] ?? self::PRICE );
		$body  = implode(
			"\n",
			array(
				__( 'Hello,', 'affilinode' ),
				'',
				$stock
					? __( 'your notification has been deleted. Your address is no longer stored for it.', 'affilinode' )
					: __( 'your price alert has been deleted. Your address is no longer stored for it.', 'affilinode' ),
			)
		);
		return AlertMail::send(
			'unsubscribed',
			(string) $row['email'],
			$stock ? __( 'Notification deleted', 'affilinode' ) : __( 'Price alert deleted', 'affilinode' ),
			$body,
			array(
				'locale' => (string) $row['locale'],
			) + ( $stock ? array( 'alert' => self::STOCK ) : array() )
		);
	}

	/**
	 * @param array $row     Alarm-Zeile.
	 * @param array $product Produkt.
	 * @param array $best    Günstigstes Angebot.
	 */
	private static function mail_alert( array $row, array $product, array $best ): bool {
		$title = (string) ( $product['title'] ?? __( 'The product you are watching', 'affilinode' ) );
		$price = '' !== $best['formatted']
			? $best['formatted']
			: self::amount( (float) $best['amount'], (string) $best['currency'], (string) $row['locale'] );
		$page  = (int) $row['post_id'] > 0 ? (string) get_permalink( (int) $row['post_id'] ) : home_url( '/' );
		$lines = array(
			sprintf(
				/* translators: 1: price, 2: product title */
				__( 'Good news: %1$s for %2$s.', 'affilinode' ),
				$price,
				$title
			),
			'',
		);
		if ( '' !== (string) $best['shop'] ) {
			/* translators: %s: shop name */
			$lines[] = sprintf( __( 'Cheapest shop right now: %s.', 'affilinode' ), (string) $best['shop'] );
		}
		$target  = self::amount( (float) $row['target'], (string) $row['currency'], (string) $row['locale'] );
		$lines[] = sprintf(
			/* translators: %s: target price */
			__( 'Your target price was %s.', 'affilinode' ),
			$target
		);
		$lines[] = '';
		$lines[] = __( 'Go to the product:', 'affilinode' );
		$lines[] = $page;
		$lines[] = '';
		$lines[] = __( 'This price alert is now done – we will not write again. If you want to keep watching, simply set up a new one on the page.', 'affilinode' );
		$lines[] = '';
		$lines[] = __( 'Delete entry:', 'affilinode' );
		$lines[] = self::link( 'cancel', (string) $row['token'] );

		/* translators: %s: product title */
		$subject = sprintf( __( 'Price dropped: %s', 'affilinode' ), $title );
		return AlertMail::send(
			'notify',
			(string) $row['email'],
			$subject,
			implode( "\n", $lines ),
			array(
				'locale'  => (string) $row['locale'],
				// Produkt-ID und Land: affilinode prüft damit, ob die Senkung hält und echt ist (Antwort price_not_confirmed =
				// noch nicht, der Alarm bleibt aktiv). Der Vergleich in der Mail stammt allein aus der Aufzeichnung dort.
				'product' => array(
					'title' => $title,
					'id'    => (string) ( $product['id'] ?? '' ),
				),
				'price'   => array(
					'current' => $price,
					'target'  => $target,
					'shop'    => (string) $best['shop'],
					'country' => (string) ( $row['country'] ?? '' ),
				),
				'links'   => array(
					'page'        => $page,
					'unsubscribe' => self::link( 'cancel', (string) $row['token'] ),
				),
			)
		);
	}

	/**
	 * Benachrichtigung „Wieder verfügbar“ (#129): Shop, Preis und der Link über /stock-alert/go (zählt den Klick).
	 *
	 * @param array $row     Alarm-Zeile.
	 * @param array $product Produkt.
	 * @param array $offer   stock_offer().
	 */
	private static function mail_stock( array $row, array $product, array $offer ): bool {
		$title = (string) ( $product['title'] ?? '' );
		$title = '' !== $title ? $title : __( 'the product', 'affilinode' );
		$price = '' !== $offer['formatted']
			? $offer['formatted']
			: self::amount( (float) $offer['amount'], (string) $offer['currency'], (string) $row['locale'] );
		$go    = self::link( 'go', (string) $row['token'] );
		$lines = array(
			/* translators: %s: product title */
			sprintf( __( 'Good news: %s is available again.', 'affilinode' ), $title ),
			'',
		);
		if ( '' !== $offer['shop'] ) {
			/* translators: 1: shop name, 2: price */
			$lines[] = sprintf( __( 'Right now at %1$s for %2$s.', 'affilinode' ), $offer['shop'], $price );
		}
		$lines[] = '';
		$lines[] = __( 'Go to the offer:', 'affilinode' );
		$lines[] = $go;
		$lines[] = '';
		$lines[] = __( 'This notification is now done – we will not write again. Availability and price can change quickly.', 'affilinode' );
		$lines[] = '';
		$lines[] = __( 'Delete entry:', 'affilinode' );
		$lines[] = self::link( 'cancel', (string) $row['token'] );

		/* translators: %s: product title */
		$subject = sprintf( __( 'Available again: %s', 'affilinode' ), $title );
		return AlertMail::send(
			'notify',
			(string) $row['email'],
			$subject,
			implode( "\n", $lines ),
			array(
				'alert'   => self::STOCK,
				'locale'  => (string) $row['locale'],
				'product' => array( 'title' => $title ),
				'price'   => array(
					'current' => $price,
					'shop'    => $offer['shop'],
				),
				'links'   => array(
					'page'        => $go,
					'unsubscribe' => self::link( 'cancel', (string) $row['token'] ),
				),
			)
		);
	}

	/** Betrag in der Sprache der Seite – dieselbe Darstellung wie im Preisverlauf. */
	public static function amount( float $value, string $currency, string $locale ): string {
		return PriceChart::amount( $value, '' !== $currency ? $currency : 'EUR', '' !== $locale ? $locale : 'de-DE' );
	}

	/**
	 * Rückmeldung zu ?ac_alert=… für die Anzeige am Formular.
	 *
	 * @param string $type Art des Formulars (price | stock): Jedes Formular zeigt nur die Rückmeldungen seiner Art.
	 * @return array{type: string, text: string}|null
	 */
	public static function notice( string $type = self::PRICE ): ?array {
		$value = isset( $_GET['ac_alert'] ) ? sanitize_key( wp_unslash( $_GET['ac_alert'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nur Anzeige der Rückmeldung nach dem Klick in der Mail (match auf feste Werte), ändert nichts.
		if ( self::STOCK === $type ) {
			return match ( $value ) {
				'stock_confirmed' => array(
					'type' => 'ok',
					'text' => __( 'Notification is running. We will get in touch as soon as the product is available again.', 'affilinode' ),
				),
				'stock_cancelled' => array(
					'type' => 'ok',
					'text' => __( 'Notification deleted. Your address is gone.', 'affilinode' ),
				),
				'stock_unknown', 'unknown' => array(
					'type' => 'error',
					'text' => __( 'This link is no longer valid – perhaps the notification was already deleted.', 'affilinode' ),
				),
				default => null,
			};
		}
		return match ( $value ) {
			'confirmed' => array(
				'type' => 'ok',
				'text' => __( 'Price alert is running. We will get in touch as soon as the price drops.', 'affilinode' ),
			),
			'cancelled' => array(
				'type' => 'ok',
				'text' => __( 'Price alert deleted. Your address is gone.', 'affilinode' ),
			),
			'unknown'   => array(
				'type' => 'error',
				'text' => __( 'This link is no longer valid – perhaps the alert was already deleted.', 'affilinode' ),
			),
			default     => null,
		};
	}
}
