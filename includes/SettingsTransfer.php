<?php
/**
 * Einstellungen exportieren und importieren (#80).
 *
 * Eine JSON-Datei mit allen affilinode-Einstellungen: die Einstellungsseite (Netzwerk oder Site), dazu je Site die
 * automatische Verlinkung, die Tarifrechner und die eigenen Vorlagen (#79). Geheimnisse (API-Schlüssel, Webhook-Secret, MaxMind-Lizenzschlüssel)
 * nur auf ausdrücklichen Wunsch – dann im Klartext, weil verschlüsselte Werte an den Salts dieser Installation hängen
 * und sich anderswo nicht entschlüsseln ließen.
 *
 * Import in zwei Schritten: Datei hochladen → Vorschau, welche Werte sich ändern → „Übernehmen“. Jeder Wert läuft durch
 * dieselbe Bereinigung wie das Formular (Settings::sanitize(), Autolink::sanitize(), Calculators::sanitize()). Werte,
 * die nicht in der Datei stehen, bleiben; leere Geheimnisse überschreiben nie einen gespeicherten Schlüssel.
 *
 * Multisite: Netzwerk und Unterseiten getrennt. Die Netzwerkverwaltung exportiert und importiert die Netzwerk-Werte
 * (get_site_option), eine Unterseite nur ihre eigenen Abweichungen; Felder, die nur im Netzwerk gelten (MaxMind),
 * übernimmt eine Unterseite nie. Rechte wie die Einstellungsseite: manage_options bzw. manage_network_options.
 *
 * Auch für WP-CLI: `wp affilinode settings export|import` (Cli.php).
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class SettingsTransfer {

	/** Kennung der Datei. */
	public const FORMAT = 'affilinode-settings';

	/** Aufbau der Datei; neuere Dateien lehnt der Import ab. */
	public const SCHEMA = 1;

	/** Höchstgröße der Datei (Bytes). */
	public const MAX_BYTES = 1048576;

	/** JSON-Flags der Exportdateien. */
	public const JSON_FLAGS = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

	/** Transient mit der hochgeladenen Datei bis zum Übernehmen (je Nutzer, verschlüsselt). */
	private const PREVIEW = 'affilinode_import_';

	/** So lange wartet die Vorschau auf „Übernehmen“ (Sekunden). */
	private const PREVIEW_TTL = 1800;

	/** Anker des Abschnitts auf der Einstellungsseite. */
	public const ANCHOR = 'acp-transfer';

	public static function register_hooks(): void {
		foreach ( array( 'export', 'import', 'import_apply' ) as $action ) {
			add_action( 'admin_post_affilinode_' . $action, array( self::class, $action . '_site' ) );
			if ( is_multisite() ) {
				add_action( 'network_admin_edit_affilinode_' . $action, array( self::class, $action . '_network' ) );
			}
		}
	}

	// ─── Kern (auch für WP-CLI) ─────────────────────────────────────────────────

	/**
	 * Felder, die der Kontext aus einer Datei übernimmt: eine Unterseite im Multisite ohne die Netzwerk-Felder.
	 *
	 * @param string $context site|network
	 * @return array<string, array<string, mixed>>
	 */
	public static function fields_for( string $context ): array {
		$fields = Settings::fields();
		if ( 'network' !== $context && is_multisite() ) {
			$fields = array_diff_key( $fields, Settings::network_only() );
		}
		return $fields;
	}

	/**
	 * Schlüssel der Geheimnisse (Feldtyp secret).
	 *
	 * @return string[]
	 */
	public static function secret_keys(): array {
		return array_keys( array_filter( Settings::fields(), static fn( array $field ): bool => 'secret' === $field['type'] ) );
	}

	/** Gespeicherte Werte des Kontexts (ohne Standards). */
	private static function stored( string $context ): array {
		return Settings::stored( 'network' === $context ? get_site_option( Settings::OPTION, array() ) : get_option( Settings::OPTION, array() ) );
	}

	/** Erbt der Kontext vom Netzwerk (Unterseite im Multisite)? */
	private static function inherits( string $context ): bool {
		return 'network' !== $context && is_multisite();
	}

	/** Geheimnis im Klartext (verschlüsselt gespeicherte entschlüsselt, der API-Schlüssel wie Settings::api_key()). */
	private static function plain_secret( string $key, string $stored ): string {
		return Settings::plain_secret( $key, $stored );
	}

	/**
	 * Inhalt der Exportdatei.
	 *
	 * Ohne Multisite und im Netzwerk alle Werte (samt Standards), auf einer Unterseite nur ihre Abweichungen vom
	 * Netzwerk („inherit“). Geheimnisse nur mit $secrets, sonst stehen ihre Schlüssel unter „excluded“.
	 *
	 * @param string $context site|network
	 * @param bool   $secrets Geheimnisse im Klartext mitnehmen.
	 * @return array<string, mixed>
	 */
	public static function export( string $context, bool $secrets = false ): array {
		$network = 'network' === $context;
		$inherit = self::inherits( $context );
		$stored  = self::stored( $context );
		$values  = array_intersect_key( $inherit ? $stored : array_merge( Settings::defaults(), $stored ), self::fields_for( $context ) );

		$excluded = array();
		foreach ( self::secret_keys() as $key ) {
			if ( ! array_key_exists( $key, $values ) ) {
				continue;
			}
			$plain = self::plain_secret( $key, (string) $values[ $key ] );
			if ( $secrets && '' !== $plain ) {
				$values[ $key ] = $plain;
				continue;
			}
			if ( '' !== $plain ) {
				$excluded[] = $key;
			}
			unset( $values[ $key ] );
		}
		ksort( $values );

		$data = array(
			'format'   => self::FORMAT,
			'schema'   => self::SCHEMA,
			'plugin'   => VERSION,
			'exported' => gmdate( 'c' ),
			'site'     => $network && function_exists( 'network_home_url' ) ? network_home_url( '/' ) : home_url( '/' ),
			'context'  => $network ? 'network' : 'site',
			'inherit'  => $inherit,
			// Enthält die Datei Geheimnisse im Klartext?
			'secrets'  => (bool) array_intersect( self::secret_keys(), array_keys( $values ) ),
			'excluded' => $excluded,
			'settings' => $values,
		);
		if ( ! $network ) {
			$data['autolink']    = Autolink::sanitize( Autolink::settings() );
			$data['calculators'] = self::calculator_rows( get_option( Calculators::OPTION, array() ) );
			// Eigene Box-Vorlagen (#79): Quelltext, Art und CSS – ob ohne Filter, entscheidet der Importierende
			$data['templates'] = CustomTemplates::export_rows();
		}
		return $data;
	}

	/**
	 * Gespeicherte Tarifrechner für die Datei (nur die Felder, die das Formular kennt).
	 *
	 * @param mixed $raw Optionswert.
	 * @return array<int, array<string, string>>
	 */
	private static function calculator_rows( $raw ): array {
		$out = array();
		foreach ( is_array( $raw ) ? $raw : array() as $row ) {
			if ( ! is_array( $row ) || '' === (string) ( $row['link'] ?? '' ) ) {
				continue;
			}
			$out[] = array(
				'key'      => (string) ( $row['key'] ?? '' ),
				'label'    => (string) ( $row['label'] ?? '' ),
				'provider' => (string) ( $row['provider'] ?? 'other' ),
				'category' => (string) ( $row['category'] ?? 'sonstiges' ),
				'link'     => (string) $row['link'],
			);
		}
		return $out;
	}

	/** Dateiname des Exports: affilinode-settings-<host>-<Datum>.json */
	public static function filename( array $data ): string {
		$host = strtolower( (string) preg_replace( '/[^A-Za-z0-9.-]+/', '-', (string) wp_parse_url( (string) ( $data['site'] ?? '' ), PHP_URL_HOST ) ) );
		return 'affilinode-settings-' . ( 'network' === ( $data['context'] ?? '' ) ? 'network-' : '' ) . ( '' !== $host ? $host . '-' : '' ) . gmdate( 'Y-m-d' ) . '.json';
	}

	/** Exportdatei als JSON-Text. */
	public static function encode( array $data ): string {
		return (string) wp_json_encode( $data, self::JSON_FLAGS );
	}

	/**
	 * Datei lesen und den Aufbau prüfen.
	 *
	 * @return array{ok: bool, error: string, data: array<string, mixed>}
	 */
	public static function parse( string $json ): array {
		$fail = static fn( string $error ): array => array(
			'ok'    => false,
			'error' => $error,
			'data'  => array(),
		);
		if ( strlen( $json ) > self::MAX_BYTES ) {
			return $fail( __( 'The file is too large for a settings file.', 'affilinode' ) );
		}
		// Byte Order Mark (Windows-Editoren) stört json_decode
		$data = json_decode( (string) preg_replace( '/^\xEF\xBB\xBF/', '', $json ), true );
		if ( ! is_array( $data ) || self::FORMAT !== ( $data['format'] ?? '' ) ) {
			return $fail( __( 'This is not an affilinode settings file.', 'affilinode' ) );
		}
		if ( (int) ( $data['schema'] ?? 0 ) > self::SCHEMA ) {
			return $fail( __( 'This file was exported by a newer version of affilinode. Please update the plugin first.', 'affilinode' ) );
		}
		if ( ! is_array( $data['settings'] ?? null ) ) {
			return $fail( __( 'The file contains no settings.', 'affilinode' ) );
		}
		return array(
			'ok'    => true,
			'error' => '',
			'data'  => $data,
		);
	}

	/**
	 * Was ein Import ändern würde – bereinigt wie das Formular, ohne etwas zu speichern.
	 *
	 * settings ist der vollständige neue Optionswert (bisherige Werte samt den geänderten), autolink und calculators
	 * nur bei Änderungen (sonst null). skipped: bekannte Felder, die dieser Kontext nicht übernimmt (Netzwerk-Felder
	 * auf einer Unterseite, eigenes CSS ohne Recht), ignored: unbekannte Schlüssel.
	 *
	 * @param array<string, mixed> $data    Gelesene Datei (parse()).
	 * @param string               $context site|network
	 * @param bool                 $trusted Alle Felder ohne Prüfung der Benutzerrechte (WP-CLI).
	 * @return array{changes: array<int, array{key: string, label: string, old: string, new: string}>, settings: array<string, mixed>, autolink: ?array, calculators: ?array, templates: ?array, skipped: string[], ignored: string[], notes: string[]}
	 */
	public static function plan( array $data, string $context, bool $trusted = false ): array {
		$network = 'network' === $context;
		$stored  = self::stored( $context );
		$current = array_merge( Settings::network(), $stored );
		$all     = Settings::fields();
		$fields  = self::fields_for( $context );
		$new     = $stored;
		$changes = array();
		$skipped = array();
		$ignored = array();
		$notes   = array();

		foreach ( (array) ( $data['settings'] ?? array() ) as $key => $value ) {
			$key = (string) $key;
			if ( ! isset( $all[ $key ] ) ) {
				$ignored[] = $key;
				continue;
			}
			$field = $all[ $key ];
			if ( ! isset( $fields[ $key ] ) || ( ! $trusted && ! Settings::may_edit( $field ) ) ) {
				$skipped[] = $key;
				continue;
			}
			if ( 'secret' === $field['type'] ) {
				$plain = is_scalar( $value ) ? trim( (string) $value ) : '';
				$old   = self::plain_secret( $key, (string) ( $current[ $key ] ?? '' ) );
				if ( '' === $plain || $plain === $old ) {
					continue;
				}
				$new[ $key ] = Settings::sanitize( $key, $plain );
				$changes[]   = array(
					'key'   => $key,
					'label' => (string) $field['label'],
					'old'   => '' !== $old ? __( 'key set', 'affilinode' ) : __( 'not set', 'affilinode' ),
					'new'   => __( 'new key from the file', 'affilinode' ),
				);
				continue;
			}
			$clean = Settings::sanitize( $key, $value );
			if ( self::same( $clean, $current[ $key ] ?? null ) ) {
				continue;
			}
			$new[ $key ] = $clean;
			$changes[]   = array(
				'key'   => $key,
				'label' => (string) $field['label'],
				'old'   => self::display( $key, $current[ $key ] ?? '' ),
				'new'   => self::display( $key, $clean ),
			);
		}

		$autolink    = null;
		$calculators = null;
		$templates   = null;
		if ( $network ) {
			if ( isset( $data['autolink'] ) || isset( $data['calculators'] ) || ! empty( $data['templates'] ) ) {
				$notes[] = __( 'Automatic linking, tariff calculators and templates are set per site – import this file in the settings of a site to take them over.', 'affilinode' );
			}
		} else {
			if ( is_array( $data['templates'] ?? null ) && $data['templates'] ) {
				// Eigene Vorlagen (#79): immer gefiltert (wp_kses), ohne CSS
				$tpl_plan  = CustomTemplates::import_plan( $data['templates'] );
				$templates = $tpl_plan['templates'];
				$changes   = array_merge( $changes, $tpl_plan['changes'] );
				$notes     = array_merge( $notes, $tpl_plan['notes'] );
			}
			if ( is_array( $data['autolink'] ?? null ) ) {
				$before = Autolink::sanitize( Autolink::settings() );
				$after  = Autolink::sanitize( array_merge( $before, $data['autolink'] ) );
				foreach ( $after as $key => $value ) {
					if ( ! self::same( $value, $before[ $key ] ?? null ) ) {
						$autolink  = $after;
						$changes[] = array(
							'key'   => 'autolink.' . $key,
							/* translators: %s: name of the option, e.g. max_links */
							'label' => sprintf( __( 'Automatic linking: %s', 'affilinode' ), $key ),
							'old'   => self::display_plain( $before[ $key ] ?? '' ),
							'new'   => self::display_plain( $value ),
						);
					}
				}
			}
			if ( is_array( $data['calculators'] ?? null ) ) {
				$before = Calculators::sanitize( self::calculator_rows( get_option( Calculators::OPTION, array() ) ) );
				$after  = Calculators::sanitize( $data['calculators'] );
				if ( ! self::same( $after, $before ) ) {
					$calculators = $after;
					$changes[]   = array(
						'key'   => 'calculators',
						'label' => __( 'Tariff calculators', 'affilinode' ),
						'old'   => self::calculator_summary( $before ),
						'new'   => self::calculator_summary( $after ),
					);
				}
			}
		}

		$from = (string) ( $data['context'] ?? 'site' );
		if ( $network && 'network' !== $from ) {
			$notes[] = __( 'This file was exported from a site. Its values become the network values for all sites that do not override them.', 'affilinode' );
		} elseif ( ! $network && 'network' === $from ) {
			$notes[] = __( 'This file was exported from the network settings. Its values are saved for this site only.', 'affilinode' );
		}
		$excluded = array_values( array_intersect( array_map( 'strval', (array) ( $data['excluded'] ?? array() ) ), self::secret_keys() ) );
		if ( $excluded ) {
			$notes[] = sprintf(
				/* translators: %s: names of the settings, e.g. "API key, Webhook secret" */
				__( 'The file contains no secret keys (%s); the keys saved here are kept.', 'affilinode' ),
				implode( ', ', array_map( static fn( string $key ): string => (string) $all[ $key ]['label'], $excluded ) )
			);
		}
		if ( $skipped ) {
			$notes[] = sprintf(
				/* translators: %s: names of the settings */
				__( 'Not taken over here: %s (only in the network settings or without permission).', 'affilinode' ),
				implode( ', ', array_map( static fn( string $key ): string => (string) $all[ $key ]['label'], $skipped ) )
			);
		}
		if ( $ignored ) {
			$notes[] = sprintf(
				/* translators: %s: keys from the file */
				__( 'Unknown entries are ignored: %s', 'affilinode' ),
				implode( ', ', array_slice( $ignored, 0, 20 ) )
			);
		}

		return array(
			'changes'     => $changes,
			'settings'    => $new,
			'autolink'    => $autolink,
			'calculators' => $calculators,
			'templates'   => $templates,
			'skipped'     => $skipped,
			'ignored'     => $ignored,
			'notes'       => $notes,
		);
	}

	/**
	 * Geplante Änderungen speichern.
	 *
	 * @param array  $plan    plan().
	 * @param string $context site|network
	 */
	public static function apply( array $plan, string $context ): void {
		if ( 'network' === $context ) {
			update_site_option( Settings::OPTION, (array) $plan['settings'] );
			Plugin::instance()->reset();
			return;
		}
		$before = Settings::all();
		update_option( Settings::OPTION, (array) $plan['settings'], true );
		if ( null !== $plan['autolink'] ) {
			Autolink::save( (array) $plan['autolink'] );
		}
		if ( null !== $plan['calculators'] ) {
			update_option( Calculators::OPTION, (array) $plan['calculators'], false );
		}
		if ( null !== ( $plan['templates'] ?? null ) ) {
			CustomTemplates::replace_all( (array) $plan['templates'] );
		}
		Plugin::instance()->reset();
		Admin::rewrite_if_needed( $before );
	}

	/**
	 * Gleiche Werte? (Zahlen und Texte wie im Formular, Listen samt Reihenfolge.)
	 *
	 * @param mixed $a Wert.
	 * @param mixed $b Wert.
	 */
	private static function same( $a, $b ): bool {
		if ( is_bool( $a ) || is_bool( $b ) ) {
			return (bool) $a === (bool) $b;
		}
		if ( is_scalar( $a ) && is_scalar( $b ) ) {
			return (string) $a === (string) $b;
		}
		return wp_json_encode( $a ) === wp_json_encode( $b );
	}

	/**
	 * Wert lesbar wie „(Netzwerk: …)“ auf der Einstellungsseite.
	 *
	 * @param mixed $value Wert.
	 */
	public static function display( string $key, $value ): string {
		return isset( Settings::fields()[ $key ] ) ? Admin::display_value( $key, $value ) : self::display_plain( $value );
	}

	/**
	 * Wert ohne Felddefinition lesbar machen.
	 *
	 * @param mixed $value Wert.
	 */
	private static function display_plain( $value ): string {
		if ( is_bool( $value ) ) {
			return $value ? __( 'active', 'affilinode' ) : __( 'inactive', 'affilinode' );
		}
		if ( is_array( $value ) ) {
			if ( ! $value ) {
				return __( 'empty', 'affilinode' );
			}
			if ( array_is_list( $value ) && ! is_array( $value[0] ) ) {
				return implode( ', ', array_map( 'strval', $value ) );
			}
			/* translators: %s: number of entries */
			return sprintf( _n( '%s entry', '%s entries', count( $value ), 'affilinode' ), number_format_i18n( count( $value ) ) );
		}
		return '' !== (string) $value ? (string) $value : __( 'empty', 'affilinode' );
	}

	/**
	 * Tarifrechner kurz: „strom, dsl“.
	 *
	 * @param array<int, array<string, string>> $rows Rechner.
	 */
	private static function calculator_summary( array $rows ): string {
		return $rows ? implode( ', ', array_map( static fn( array $row ): string => (string) $row['key'], $rows ) ) : __( 'empty', 'affilinode' );
	}

	// ─── Einstellungsseite ──────────────────────────────────────────────────────

	public static function export_site(): void {
		self::guard( 'affilinode_export', 'manage_options' );
		self::download( 'site' );
	}

	public static function export_network(): void {
		self::guard( 'affilinode_export', 'manage_network_options' );
		self::download( 'network' );
	}

	public static function import_site(): void {
		self::guard( 'affilinode_import', 'manage_options' );
		self::upload( false );
	}

	public static function import_network(): void {
		self::guard( 'affilinode_import', 'manage_network_options' );
		self::upload( true );
	}

	public static function import_apply_site(): void {
		self::guard( 'affilinode_import_apply', 'manage_options' );
		self::finish( false );
	}

	public static function import_apply_network(): void {
		self::guard( 'affilinode_import_apply', 'manage_network_options' );
		self::finish( true );
	}

	/** Datei ausliefern (Download). */
	private static function download( string $context ): void {
		$secrets = ! empty( $_POST['acp_secrets'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() hat Recht und Nonce schon geprüft
		$data    = self::export( $context, $secrets );
		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . self::filename( $data ) . '"' );
		header( 'X-Content-Type-Options: nosniff' );
		echo wp_json_encode( $data, self::JSON_FLAGS );
		exit;
	}

	/** Hochgeladene Datei prüfen und für die Vorschau merken. */
	private static function upload( bool $network ): void {
		// Jeder Schlüssel wird einzeln gelesen und gleich bereinigt; der Inhalt der Datei wird in parse() geprüft.
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Aufrufer ist nur import_site()/import_network(), beide rufen vorher guard() (Recht + Nonce).
		$tmp  = isset( $_FILES['acp_file']['tmp_name'] ) ? sanitize_text_field( wp_unslash( $_FILES['acp_file']['tmp_name'] ) ) : '';
		$file = array(
			'error' => isset( $_FILES['acp_file']['error'] ) ? (int) $_FILES['acp_file']['error'] : UPLOAD_ERR_NO_FILE,
			'size'  => isset( $_FILES['acp_file']['size'] ) ? (int) $_FILES['acp_file']['size'] : 0,
			'name'  => isset( $_FILES['acp_file']['name'] ) ? sanitize_file_name( wp_unslash( $_FILES['acp_file']['name'] ) ) : '',
		);
		// phpcs:enable
		if ( UPLOAD_ERR_OK !== $file['error'] || '' === $tmp || ! is_uploaded_file( $tmp ) ) {
			self::remember( $network, array( 'error' => __( 'Please choose a settings file (.json).', 'affilinode' ) ) );
			self::back( $network );
		}
		if ( $file['size'] > self::MAX_BYTES ) {
			self::remember( $network, array( 'error' => __( 'The file is too large for a settings file.', 'affilinode' ) ) );
			self::back( $network );
		}
		$parsed = self::parse( (string) file_get_contents( $tmp ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- hochgeladene Datei im Temp-Verzeichnis
		self::remember(
			$network,
			$parsed['ok']
				? array(
					'data' => $parsed['data'],
					'name' => $file['name'],
				)
				: array( 'error' => $parsed['error'] )
		);
		self::back( $network );
	}

	/** „Übernehmen“ oder „Abbrechen“. */
	private static function finish( bool $network ): void {
		$context = $network ? 'network' : 'site';
		$pending = self::pending( $network );
		self::forget( $network );
		if ( ! empty( $_POST['acp_cancel'] ) || ! is_array( $pending['data'] ?? null ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() hat Recht und Nonce schon geprüft
			self::back( $network );
		}
		$plan = self::plan( $pending['data'], $context );
		self::apply( $plan, $context );
		self::remember(
			$network,
			array(
				'done' => sprintf(
					/* translators: %s: number of changed settings */
					_n( 'Settings imported: %s value changed.', 'Settings imported: %s values changed.', count( $plan['changes'] ), 'affilinode' ),
					number_format_i18n( count( $plan['changes'] ) )
				),
			)
		);
		self::back( $network );
	}

	/**
	 * Abschnitt „Exportieren und importieren“ unter den Werkzeugen der Einstellungsseite (mit Vorschau eines Imports).
	 *
	 * @param bool $network Netzwerkverwaltung.
	 */
	public static function print_section( bool $network ): void {
		$context = $network ? 'network' : 'site';
		$pending = self::pending( $network );
		if ( isset( $pending['error'] ) || isset( $pending['done'] ) ) {
			// Meldungen nur einmal zeigen; eine Vorschau bleibt bis „Übernehmen“ oder „Abbrechen“
			self::forget( $network );
		}
		?>
		<h2 class="title" id="<?php echo esc_attr( self::ANCHOR ); ?>"><?php esc_html_e( 'Export and import settings', 'affilinode' ); ?></h2>
		<?php if ( isset( $pending['error'] ) ) : ?>
			<div class="notice is-dismissible notice-error inline"><p><?php echo esc_html( (string) $pending['error'] ); ?></p></div>
		<?php elseif ( isset( $pending['done'] ) ) : ?>
			<div class="notice is-dismissible notice-success inline"><p><?php echo esc_html( (string) $pending['done'] ); ?></p></div>
		<?php endif; ?>
		<?php if ( is_array( $pending['data'] ?? null ) ) : ?>
			<?php self::print_preview( $pending, $context, $network ); ?>
		<?php endif; ?>
		<p class="description">
			<?php
			echo esc_html(
				$network
					? __( 'Saves the network settings as a JSON file, e.g. to move them to another network or as a backup.', 'affilinode' )
					: __( 'Saves the settings of this site – including automatic linking, tariff calculators and templates – as a JSON file, e.g. to set up another website the same way or as a backup.', 'affilinode' )
			);
			?>
		</p>
		<form method="post" action="<?php echo esc_url( self::action_url( 'export', $network ) ); ?>" class="acp-settings__transfer">
			<input type="hidden" name="action" value="affilinode_export">
			<?php wp_nonce_field( 'affilinode_export' ); ?>
			<p>
				<label>
					<input type="checkbox" name="acp_secrets" value="1">
					<?php esc_html_e( 'Include secret keys (API key, webhook secret, Cloudflare token, MaxMind licence key)', 'affilinode' ); ?>
				</label>
				<br><span class="description"><?php esc_html_e( 'Off by default: the file then contains no keys. With this option it contains them in plain text – keep it safe and never send it to anyone.', 'affilinode' ); ?></span>
			</p>
			<?php submit_button( __( 'Download settings', 'affilinode' ), 'secondary', 'submit', false ); ?>
		</form>
		<form method="post" enctype="multipart/form-data" action="<?php echo esc_url( self::action_url( 'import', $network ) ); ?>" class="acp-settings__transfer">
			<input type="hidden" name="action" value="affilinode_import">
			<?php wp_nonce_field( 'affilinode_import' ); ?>
			<p>
				<label for="acp-import-file"><?php esc_html_e( 'Settings file', 'affilinode' ); ?></label>
				<input type="file" id="acp-import-file" name="acp_file" accept=".json,application/json" required>
			</p>
			<p class="description"><?php esc_html_e( 'You see which values would change before anything is saved. Values that are not in the file stay as they are.', 'affilinode' ); ?></p>
			<?php submit_button( __( 'Check file', 'affilinode' ), 'secondary', 'submit', false ); ?>
		</form>
		<?php
	}

	/**
	 * Vorschau des Imports: Tabelle der Änderungen, Hinweise, „Übernehmen“ und „Abbrechen“.
	 *
	 * @param array  $pending Gemerkte Datei.
	 * @param string $context site|network
	 */
	private static function print_preview( array $pending, string $context, bool $network ): void {
		$data = (array) $pending['data'];
		$plan = self::plan( $data, $context );
		?>
		<div class="acp-settings__import-preview">
			<h3><?php esc_html_e( 'Preview of the import', 'affilinode' ); ?></h3>
			<p class="description">
				<?php
				echo esc_html(
					sprintf(
						/* translators: 1: file name, 2: website address, 3: plugin version */
						__( 'File %1$s from %2$s (affilinode %3$s).', 'affilinode' ),
						'' !== (string) ( $pending['name'] ?? '' ) ? (string) $pending['name'] : '–',
						'' !== (string) ( $data['site'] ?? '' ) ? (string) $data['site'] : '–',
						'' !== (string) ( $data['plugin'] ?? '' ) ? (string) $data['plugin'] : '–'
					)
				);
				?>
			</p>
			<?php foreach ( $plan['notes'] as $note ) : ?>
				<div class="notice is-dismissible notice-info inline"><p><?php echo esc_html( $note ); ?></p></div>
			<?php endforeach; ?>
			<?php if ( $plan['changes'] ) : ?>
				<table class="widefat striped">
					<thead>
						<tr>
							<th scope="col"><?php esc_html_e( 'Setting', 'affilinode' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Current value', 'affilinode' ); ?></th>
							<th scope="col"><?php esc_html_e( 'New value', 'affilinode' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $plan['changes'] as $change ) : ?>
							<tr>
								<th scope="row"><?php echo esc_html( $change['label'] ); ?></th>
								<td><?php echo esc_html( $change['old'] ); ?></td>
								<td><strong><?php echo esc_html( $change['new'] ); ?></strong></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php else : ?>
				<p><strong><?php esc_html_e( 'The file would change nothing – all values are already the same.', 'affilinode' ); ?></strong></p>
			<?php endif; ?>
			<form method="post" action="<?php echo esc_url( self::action_url( 'import_apply', $network ) ); ?>">
				<input type="hidden" name="action" value="affilinode_import_apply">
				<?php wp_nonce_field( 'affilinode_import_apply' ); ?>
				<p>
					<?php if ( $plan['changes'] ) : ?>
						<?php submit_button( __( 'Apply changes', 'affilinode' ), 'primary', 'acp_apply', false ); ?>
					<?php endif; ?>
					<?php submit_button( __( 'Cancel', 'affilinode' ), 'secondary', 'acp_cancel', false ); ?>
				</p>
			</form>
		</div>
		<?php
	}

	/** Schlüssel des Vorschau-Transients (je Nutzer). */
	private static function preview_key(): string {
		return self::PREVIEW . get_current_user_id();
	}

	/**
	 * Datei bzw. Meldung bis zum nächsten Seitenaufruf merken – verschlüsselt, weil die Datei Schlüssel enthalten kann.
	 *
	 * @param array<string, mixed> $value data+name, error oder done.
	 */
	private static function remember( bool $network, array $value ): void {
		$stored = Settings::encrypt( (string) wp_json_encode( $value ) );
		$network ? set_site_transient( self::preview_key(), $stored, self::PREVIEW_TTL ) : set_transient( self::preview_key(), $stored, self::PREVIEW_TTL );
	}

	/** @return array<string, mixed> */
	private static function pending( bool $network ): array {
		$stored = $network ? get_site_transient( self::preview_key() ) : get_transient( self::preview_key() );
		if ( ! is_string( $stored ) || '' === $stored ) {
			return array();
		}
		$value = json_decode( Settings::decrypt( $stored ), true );
		return is_array( $value ) ? $value : array();
	}

	private static function forget( bool $network ): void {
		$network ? delete_site_transient( self::preview_key() ) : delete_transient( self::preview_key() );
	}

	private static function action_url( string $action, bool $network ): string {
		return $network ? network_admin_url( 'edit.php?action=affilinode_' . $action ) : admin_url( 'admin-post.php' );
	}

	private static function guard( string $nonce, string $capability ): void {
		if ( ! current_user_can( $capability ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'affilinode' ), 403 );
		}
		check_admin_referer( $nonce );
	}

	/** Zurück zur Einstellungsseite, Abschnitt „Exportieren und importieren“. */
	private static function back( bool $network ): void {
		$url = $network ? network_admin_url( 'admin.php?page=' . Admin::SLUG ) : admin_url( 'admin.php?page=' . Admin::SLUG );
		wp_safe_redirect( $url . '#' . self::ANCHOR );
		exit;
	}
}
