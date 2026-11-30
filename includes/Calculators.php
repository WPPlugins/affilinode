<?php
/**
 * Tarifrechner der Partnerprogramme (CHECK24, Tarifcheck …) als eigene Box.
 *
 * Früher wurde der Einbindungscode des Anbieters (Skript/iframe) gespeichert und ausgeführt. Das verlangt
 * ungefiltertes HTML, lädt fremden Code und ist auf wordpress.org nicht zulässig. Jetzt:
 * - Je Rechner wird ein Ergebnis-Link aus dem Partnerbereich hinterlegt (Deeplink-Generator, Partner-ID steckt
 *   darin). Platzhalter [plz] und [verbrauch] setzt die Box mit den Eingaben des Lesers ein.
 * - Die Box ist eigenes HTML im Stil der Produktboxen: Eingabefelder nur für die Platzhalter, die der Link
 *   enthält, und ein Button, der die Ergebnisse des Anbieters in einem neuen Tab öffnet.
 * - Bis zum Klick wird nichts an den Anbieter übertragen und nichts von ihm geladen.
 *
 * Eingesetzt per [affilinode_calculator key="strom"] bzw. Block „Tarifrechner“ – ein Link, viele Beiträge.
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class Calculators {

	public const SLUG   = 'affiliate-central-calculators';
	public const OPTION = 'affilinode_calculators';

	/** Platzhalter im Ergebnis-Link → Eingabefeld der Box */
	public const PLACEHOLDERS = array( 'plz', 'verbrauch' );

	/** @return array<string, string> */
	public static function providers(): array {
		return array(
			'check24'    => 'CHECK24',
			'tarifcheck' => 'Tarifcheck',
			'other'      => __( 'Other provider', 'affilinode' ),
		);
	}

	/** @return array<string, string> */
	public static function categories(): array {
		return array(
			'strom'        => __( 'Electricity', 'affilinode' ),
			'gas'          => __( 'Gas', 'affilinode' ),
			'dsl'          => __( 'Internet / DSL', 'affilinode' ),
			'mobilfunk'    => __( 'Mobile / phone plans', 'affilinode' ),
			'reise'        => __( 'Travel', 'affilinode' ),
			'flug'         => __( 'Flights', 'affilinode' ),
			'hotel'        => __( 'Hotels', 'affilinode' ),
			'mietwagen'    => __( 'Car rental', 'affilinode' ),
			'kfz'          => __( 'Car insurance', 'affilinode' ),
			'versicherung' => __( 'Insurance', 'affilinode' ),
			'finanzen'     => __( 'Loans / accounts', 'affilinode' ),
			'sonstiges'    => __( 'Miscellaneous', 'affilinode' ),
		);
	}

	public static function register_hooks(): void {
		if ( is_admin() && ! is_network_admin() ) {
			add_action( 'admin_menu', array( self::class, 'menu' ), 10 );
			add_action( 'admin_post_affilinode_calculators', array( self::class, 'save' ) );
		}
	}

	public static function menu(): void {
		Menu::submenu(
			self::SLUG,
			__( 'Tariff calculator', 'affilinode' ),
			__( 'Tariff calculator', 'affilinode' ),
			'manage_options',
			array( self::class, 'page' ),
			Menu::ORDER['calculators']
		);
	}

	/**
	 * Gespeicherte Rechner, Schlüssel → Eintrag. `legacy` = alter Eintrag mit Einbindungscode ohne Link.
	 *
	 * @return array<string, array{key: string, label: string, provider: string, category: string, link: string, legacy: bool}>
	 */
	public static function all(): array {
		$raw = get_option( self::OPTION, array() );
		$out = array();
		foreach ( is_array( $raw ) ? $raw : array() as $row ) {
			if ( ! is_array( $row ) || '' === ( $row['key'] ?? '' ) ) {
				continue;
			}
			$link                        = (string) ( $row['link'] ?? '' );
			$out[ (string) $row['key'] ] = array(
				'key'      => (string) $row['key'],
				'label'    => (string) ( $row['label'] ?? '' ),
				'provider' => (string) ( $row['provider'] ?? 'other' ),
				'category' => (string) ( $row['category'] ?? 'sonstiges' ),
				'link'     => $link,
				'legacy'   => '' === $link && '' !== (string) ( $row['code'] ?? '' ),
			);
		}
		return $out;
	}

	/** Schlüssel wie „strom“, „dsl-check24“: klein, Ziffern und Bindestrich. */
	public static function key( string $raw ): string {
		return substr( trim( (string) preg_replace( '/[^a-z0-9-]+/', '-', strtolower( remove_accents( $raw ) ) ), '-' ), 0, 40 );
	}

	/**
	 * Ergebnis-Link prüfen: nur http(s), Platzhalter in eckigen Klammern bleiben erhalten.
	 */
	public static function link( string $raw ): string {
		$raw = trim( $raw );
		// Aus Gewohnheit eingegebene geschweifte Klammern ({plz}) in die gespeicherte Form [plz] bringen
		$raw = (string) preg_replace( '/\{(' . implode( '|', self::PLACEHOLDERS ) . ')\}/i', '[$1]', $raw );
		if ( ! preg_match( '#^https?://[^\s<>"\']+$#i', $raw ) ) {
			return '';
		}
		return $raw;
	}

	/**
	 * Platzhalter, die ein Link enthält – bestimmen die Eingabefelder der Box.
	 *
	 * @return string[]
	 */
	public static function fields( string $link ): array {
		return array_values( array_filter( self::PLACEHOLDERS, static fn( $p ) => false !== stripos( $link, '[' . $p . ']' ) ) );
	}

	/**
	 * Ergebnis-Link als GET-Formular für AMP-Seiten (#78), wo calculator.js nicht läuft: Adresse ohne Query als
	 * action, feste Parameter als versteckte Felder, die Platzhalter als Eingabefelder mit dem Namen ihres Parameters.
	 *
	 * Geht nur, wenn jeder Platzhalter der ganze Wert eines Query-Parameters ist (…&zipcode=[plz]), der Link https
	 * nutzt (Pflicht für Formulare in AMP) und keinen Anker hat (ginge beim Abschicken verloren) – sonst null; dann
	 * bleibt es beim Button mit dem Link ohne Eingaben.
	 *
	 * @return array{action: string, hidden: array<int, array{0: string, 1: string}>, fields: array<string, string>}|null
	 *         fields: Platzhalter => Name des Parameters.
	 */
	public static function amp_form( string $link ): ?array {
		$parts = explode( '?', $link, 2 );
		if ( 2 !== count( $parts ) || ! preg_match( '#^https://[^\s\[\]]+$#i', $parts[0] ) || str_contains( $parts[1], '#' ) ) {
			return null;
		}
		$hidden = array();
		$fields = array();
		foreach ( explode( '&', $parts[1] ) as $pair ) {
			if ( '' === $pair ) {
				continue;
			}
			[ $name, $value ] = array_pad( explode( '=', $pair, 2 ), 2, '' );
			$name             = urldecode( $name );
			$value            = urldecode( $value );
			if ( '' === $name ) {
				return null;
			}
			if ( preg_match( '/^\[(' . implode( '|', self::PLACEHOLDERS ) . ')\]$/i', $value, $m ) ) {
				$fields[ strtolower( $m[1] ) ] = $name;
				continue;
			}
			if ( preg_match( '/\[(' . implode( '|', self::PLACEHOLDERS ) . ')\]/i', $name . $value ) ) {
				return null; // Platzhalter mitten in einem Wert
			}
			$hidden[] = array( $name, $value );
		}
		return array(
			'action' => $parts[0],
			'hidden' => $hidden,
			'fields' => $fields,
		);
	}

	/**
	 * Einträge aus dem Formular bereinigen. Zeilen ohne gültigen Link fallen weg, doppelte Schlüssel bekommen eine Zahl.
	 *
	 * @param array $rows Formularzeilen.
	 * @return array<int, array<string, string>>
	 */
	public static function sanitize( array $rows ): array {
		$out  = array();
		$seen = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$link  = self::link( (string) ( $row['link'] ?? '' ) );
			$label = sanitize_text_field( (string) ( $row['label'] ?? '' ) );
			if ( '' === $link ) {
				continue;
			}
			$key  = self::key( '' !== trim( (string) ( $row['key'] ?? '' ) ) ? (string) $row['key'] : ( '' !== $label ? $label : 'rechner' ) );
			$key  = '' === $key ? 'rechner' : $key;
			$base = $key;
			for ( $n = 2; isset( $seen[ $key ] ); $n++ ) {
				$key = $base . '-' . $n;
			}
			$seen[ $key ] = true;
			$out[]        = array(
				'key'      => $key,
				'label'    => $label,
				'provider' => array_key_exists( (string) ( $row['provider'] ?? '' ), self::providers() ) ? (string) $row['provider'] : 'other',
				'category' => array_key_exists( (string) ( $row['category'] ?? '' ), self::categories() ) ? (string) $row['category'] : 'sonstiges',
				'link'     => $link,
			);
		}
		return $out;
	}

	public static function save(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'affilinode' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'affilinode_calculators' );
		// Zeilen über ihre Indizes holen, dann jedes bekannte Feld einzeln lesen und bereinigen.
		$rows    = array();
		$indexes = isset( $_POST['calculators'] ) && is_array( $_POST['calculators'] ) ? array_map( 'sanitize_key', array_keys( array_map( 'sanitize_text_field', wp_unslash( $_POST['calculators'] ) ) ) ) : array();
		foreach ( $indexes as $i ) {
			$row = array();
			foreach ( array( 'key', 'label', 'provider', 'category', 'link' ) as $field ) {
				$row[ $field ] = isset( $_POST['calculators'][ $i ][ $field ] ) ? sanitize_text_field( wp_unslash( $_POST['calculators'][ $i ][ $field ] ) ) : '';
			}
			$rows[] = $row;
		}
		update_option( self::OPTION, self::sanitize( $rows ), false );
		wp_safe_redirect(
			add_query_arg(
				array(
					'page'  => self::SLUG,
					'saved' => '1',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Ausgabe eines Rechners.
	 *
	 * @param string $key   Schlüssel.
	 * @param string $_mode Früher click|direct (Laden des Fremdcodes) – ohne Bedeutung, bleibt für alte Shortcodes.
	 * @param array  $texts I18n::texts() – Anzeige-Label.
	 */
	public static function render( string $key, string $_mode, array $texts, Renderer $renderer ): string {
		$calc = self::all()[ self::key( $key ) ] ?? null;
		if ( null === $calc || '' === $calc['link'] ) {
			// Nur Redakteure sehen, dass etwas fehlt – Leser sehen nichts.
			if ( ! current_user_can( 'edit_posts' ) ) {
				return '';
			}
			$message = null !== $calc && $calc['legacy']
				/* translators: %s: key */
				? __( 'affilinode: the tariff calculator “%s” still uses an embed code. Please enter a results link from the partner area under affilinode → Tariff calculators.', 'affilinode' )
				/* translators: %s: key */
				: __( 'affilinode: no tariff calculator “%s” is set up (affilinode → Tariff calculators).', 'affilinode' );
			return '<p class="acp-notice-admin">' . esc_html( sprintf( $message, $key ) ) . '</p>';
		}
		return $renderer->capture(
			'calculator',
			array(
				'calc'     => $calc,
				'fields'   => self::fields( $calc['link'] ),
				'provider' => self::providers()[ $calc['provider'] ] ?? '',
				'category' => self::categories()[ $calc['category'] ] ?? '',
				'texts'    => $texts,
			)
		);
	}

	public static function page(): void {
		$calcs  = array_values( self::all() );
		$legacy = array_filter( $calcs, static fn( $c ) => $c['legacy'] );
		// Zwei leere Zeilen zum Ergänzen
		$calcs[] = array();
		$calcs[] = array();
		?>
		<div class="wrap acp-admin">
			<?php Menu::header( self::SLUG, __( 'Tariff calculator', 'affilinode' ) ); ?>
			<?php if ( isset( $_GET['saved'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nur Anzeige nach dem Speichern. ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Tariff calculators saved.', 'affilinode' ); ?></p></div>
			<?php endif; ?>
			<?php if ( $legacy ) : ?>
				<div class="notice is-dismissible notice-warning"><p><?php esc_html_e( 'Embed codes are no longer executed. Please enter a results link for the marked calculators – until then readers see nothing there.', 'affilinode' ); ?></p></div>
			<?php endif; ?>
			<p class="description">
				<?php esc_html_e( 'Comparison calculators from CHECK24, Tarifcheck & co. as a box of their own: create a link to the results page (deep link) in the partner area and paste it here – it contains your partner ID. Replace the places where the reader’s input belongs with [plz] or [verbrauch]; the box then shows exactly these fields. In a post, use [affilinode_calculator key="…"] or the “Tariff calculator” block.', 'affilinode' ); ?>
			</p>
			<p class="description">
				<?php esc_html_e( 'Privacy: nothing is loaded from or sent to the provider until the button is clicked. The click opens the provider’s results in a new tab.', 'affilinode' ); ?>
			</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="affilinode_calculators">
				<?php wp_nonce_field( 'affilinode_calculators' ); ?>
				<table class="widefat striped acp-calc-table">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Key', 'affilinode' ); ?></th>
							<th><?php esc_html_e( 'Name', 'affilinode' ); ?></th>
							<th><?php esc_html_e( 'Provider', 'affilinode' ); ?></th>
							<th><?php esc_html_e( 'Category', 'affilinode' ); ?></th>
							<th><?php esc_html_e( 'Results link (with [plz], [verbrauch])', 'affilinode' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $calcs as $i => $calc ) : ?>
							<?php $acp_name = 'calculators[' . (int) $i . ']'; ?>
							<tr<?php echo ! empty( $calc['legacy'] ) ? ' class="acp-calc-legacy"' : ''; ?>>
								<td><input type="text" class="regular-text acp-w-9" name="<?php echo esc_attr( $acp_name ); ?>[key]" value="<?php echo esc_attr( (string) ( $calc['key'] ?? '' ) ); ?>" placeholder="strom"></td>
								<td><input type="text" class="regular-text acp-w-12" name="<?php echo esc_attr( $acp_name ); ?>[label]" value="<?php echo esc_attr( (string) ( $calc['label'] ?? '' ) ); ?>" placeholder="<?php esc_attr_e( 'Electricity comparison', 'affilinode' ); ?>"></td>
								<td>
									<select name="<?php echo esc_attr( $acp_name ); ?>[provider]">
										<?php foreach ( self::providers() as $value => $label ) : ?>
											<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $value, $calc['provider'] ?? 'check24' ); ?>><?php echo esc_html( $label ); ?></option>
										<?php endforeach; ?>
									</select>
								</td>
								<td>
									<select name="<?php echo esc_attr( $acp_name ); ?>[category]">
										<?php foreach ( self::categories() as $value => $label ) : ?>
											<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $value, $calc['category'] ?? 'strom' ); ?>><?php echo esc_html( $label ); ?></option>
										<?php endforeach; ?>
									</select>
								</td>
								<td>
									<input type="url" class="large-text code" name="<?php echo esc_attr( $acp_name ); ?>[link]" value="<?php echo esc_attr( (string) ( $calc['link'] ?? '' ) ); ?>" placeholder="https://a.check24.net/misc/click.php?pid=…&amp;zipcode=[plz]&amp;totalconsumption=[verbrauch]">
									<?php if ( ! empty( $calc['legacy'] ) ) : ?>
										<p class="description"><?php esc_html_e( 'Previously used an embed code – please enter a link.', 'affilinode' ); ?></p>
									<?php endif; ?>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
				<p class="description"><?php esc_html_e( 'Rows without a valid link (https://…) are removed when saving. After saving, new empty rows appear for more calculators.', 'affilinode' ); ?></p>
				<?php submit_button( __( 'Save tariff calculators', 'affilinode' ) ); ?>
			</form>
		</div>
		<?php
	}
}
