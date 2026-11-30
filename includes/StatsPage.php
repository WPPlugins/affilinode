<?php
/**
 * „Auswertung“: Was die Beiträge dieser Site einbringen – Klicks, Bestellungen, Umsatz, Provision.
 *
 * Die Zahlen kommen aus affilinode (`GET /v1/reporting/summary`) und stammen aus den Berichten der
 * Netzwerke (Amazon, Awin, eBay). Der Site-API-Key sieht dabei ausschließlich die eigene Site – das
 * erzwingt der Server, nicht dieses Plugin.
 *
 * Die Zuordnung zum Beitrag entsteht beim Klick: Das Plugin schreibt die Artikel-Kennung in die
 * Affiliate-Links (Awin `clickref3`, eBay `customid`), und affilinode führt sie in den Tageszeilen
 * mit. Ohne diese Kennung bleiben Zahlen der Site erhalten, lassen sich aber keinem Beitrag zuordnen.
 * Ebenso die Box-Art (Awin `clickref4`, eBay „~b…“ in der `customid`) – Grundlage der Gruppierung „Je Box-Art“.
 *
 * Bewusst im Admin und nicht im Frontend: Es sind Zahlen für Redakteure, keine Inhalte für Leser.
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class StatsPage {

	public const SLUG   = 'affiliate-central-stats';
	public const HANDLE = 'affilinode-stats';

	/** Zeiträume zur Auswahl (Tage). */
	private const RANGES = array( 7, 30, 90, 365 );

	/** So lange werden Antworten zwischengespeichert – die Berichte ändern sich höchstens täglich. */
	private const TTL = 900;

	private static string $hook = '';

	public static function register_hooks(): void {
		if ( ! is_admin() || is_network_admin() ) {
			return;
		}
		add_action( 'admin_menu', array( self::class, 'menu' ), 10 );
		add_action( 'admin_enqueue_scripts', array( self::class, 'assets' ) );
		add_action( 'add_meta_boxes', array( self::class, 'meta_box' ) );
		// Spalte „Provision (30 Tage)“ in den Beitragslisten (#131)
		add_filter( 'manage_posts_columns', array( self::class, 'columns' ) );
		add_filter( 'manage_pages_columns', array( self::class, 'columns' ) );
		add_action( 'manage_posts_custom_column', array( self::class, 'column' ), 10, 2 );
		add_action( 'manage_pages_custom_column', array( self::class, 'column' ), 10, 2 );
	}

	/** Spaltenname der Provision in der Beitragsliste. */
	public const COLUMN = 'affilinode_commission';

	/** Zeitraum der Spalte und der Box im Editor (Tage). */
	public const COMMISSION_DAYS = 30;

	/**
	 * Spalte „Provision (30 Tage)“ ergänzen – nur für Benutzer, die die Auswertung sehen dürfen.
	 *
	 * @param array<string, string> $columns Spalten der Liste.
	 * @return array<string, string>
	 */
	/**
	 * Wer Auswertung und Provisionsspalte sieht: Umsatz und Provision der ganzen Site sind Geschäftszahlen – nicht
	 * für Mitarbeiter (edit_posts), sondern ab Redakteur. Filter `affilinode_reporting_capability`.
	 */
	public static function capability(): string {
		return (string) Hooks::filter( 'reporting_capability', 'edit_others_posts' );
	}

	public static function columns( $columns ): array {
		$columns = is_array( $columns ) ? $columns : array();
		if ( ! current_user_can( self::capability() ) ) {
			return $columns;
		}
		/* translators: %d: number of days */
		$columns[ self::COLUMN ] = sprintf( __( 'Commission (%d days)', 'affilinode' ), self::COMMISSION_DAYS );
		return $columns;
	}

	/**
	 * Provision der letzten 30 Tage je Artikel-Kennung und Währung – EIN Abruf je Seitenaufruf der Liste
	 * (GET /v1/reporting/revenue, groupBy=article), zwischengespeichert wie die übrigen Zahlen.
	 *
	 * @return array{rows: array<string, array<string, array{commission: float, pending: float, declined: float}>>, error: string}
	 */
	public static function commission_by_article(): array {
		static $memo = null;
		if ( null !== $memo ) {
			return $memo;
		}
		$result = self::fetch(
			array(
				'from'    => gmdate( 'Y-m-d', time() - ( self::COMMISSION_DAYS - 1 ) * DAY_IN_SECONDS ),
				'to'      => gmdate( 'Y-m-d' ),
				'groupBy' => 'article',
				'limit'   => 500,
			),
			'revenue'
		);
		$memo = array(
			'rows'  => self::group_commission( (array) ( $result['data']['rows'] ?? array() ) ),
			'error' => $result['error'],
		);
		return $memo;
	}

	/**
	 * Zeilen „je Artikel“ nach Artikel-Kennung und Währung ordnen.
	 *
	 * @param array $rows Zeilen der Antwort.
	 * @return array<string, array<string, array{commission: float, pending: float, declined: float}>>
	 */
	public static function group_commission( array $rows ): array {
		$out = array();
		foreach ( $rows as $row ) {
			$key      = (string) ( $row['key'] ?? '' );
			$currency = (string) ( $row['currency'] ?? '' );
			if ( '' === $key ) {
				continue;
			}
			$out[ $key ][ $currency ] = array(
				'commission' => (float) ( $row['commission'] ?? 0 ),
				'pending'    => (float) ( $row['pendingCommission'] ?? 0 ),
				'declined'   => (float) ( $row['declinedCommission'] ?? 0 ),
			);
		}
		return $out;
	}

	/**
	 * Inhalt der Spalte: Provision je Währung, darunter offen und storniert.
	 *
	 * @param string $column  Spalte.
	 * @param int    $post_id Beitrag.
	 */
	public static function column( $column, $post_id ): void {
		if ( self::COLUMN !== $column ) {
			return;
		}
		$data = self::commission_by_article();
		echo wp_kses(
			self::commission_cell( $data['rows'][ self::article_key( (int) $post_id ) ] ?? array(), $data['error'] ),
			array(
				'span'   => array(
					'aria-hidden' => true,
					'title'       => true,
					'class'       => true,
				),
				'strong' => array(),
				'small'  => array(),
				'br'     => array(),
			)
		);
	}

	/**
	 * HTML der Spalte (maskiert).
	 *
	 * @param array<string, array{commission: float, pending: float, declined: float}> $by_currency Werte je Währung.
	 * @param string                                                                     $error       Fehlermeldung des Abrufs.
	 */
	public static function commission_cell( array $by_currency, string $error = '' ): string {
		if ( ! $by_currency ) {
			return '' !== $error
				? '<span aria-hidden="true" title="' . esc_attr( $error ) . '">–</span><span class="screen-reader-text">' . esc_html( $error ) . '</span>'
				: '<span aria-hidden="true">–</span>';
		}
		$parts = array();
		foreach ( $by_currency as $currency => $values ) {
			$line = '<strong>' . esc_html( self::money( $values['commission'], (string) $currency ) ) . '</strong>';
			$more = array();
			if ( $values['pending'] > 0 ) {
				/* translators: %s: amount */
				$more[] = sprintf( __( '%s open', 'affilinode' ), self::money( $values['pending'], (string) $currency ) );
			}
			if ( $values['declined'] > 0 ) {
				/* translators: %s: amount */
				$more[] = sprintf( __( '%s cancelled', 'affilinode' ), self::money( $values['declined'], (string) $currency ) );
			}
			if ( $more ) {
				$line .= '<br><small>' . esc_html( implode( ' · ', $more ) ) . '</small>';
			}
			$parts[] = $line;
		}
		return implode( '<br>', $parts );
	}

	public static function menu(): void {
		self::$hook = Menu::submenu(
			self::SLUG,
			__( 'Reporting', 'affilinode' ),
			__( 'Reporting', 'affilinode' ),
			self::capability(),
			array( self::class, 'page' ),
			Menu::ORDER['stats']
		);
	}

	/**
	 * @param string $hook_suffix Admin-Seite.
	 */
	public static function assets( $hook_suffix ): void {
		if ( '' === self::$hook || $hook_suffix !== self::$hook ) {
			return;
		}
		wp_enqueue_style( self::HANDLE, plugins_url( 'assets/css/admin.css', FILE ), array(), VERSION );
	}

	/**
	 * Zahlen holen (zwischengespeichert).
	 *
	 * @param array<string, string|int> $query    from, to, groupBy, articleKey, limit.
	 * @param string                    $endpoint „summary“ (alle Quellen) oder „revenue“ (Umsatz der Netzwerke, #131).
	 * @return array{data: ?array, error: string}
	 */
	public static function fetch( array $query, string $endpoint = 'summary' ): array {
		ksort( $query );
		$endpoint = 'revenue' === $endpoint ? 'revenue' : 'summary';
		$key      = 'affilinode_stats_' . md5( wp_json_encode( $query ) . '|' . $endpoint . '|' . Upstream::url() );
		$cached = get_transient( $key );
		if ( is_array( $cached ) ) {
			return array(
				'data'  => $cached,
				'error' => '',
			);
		}
		$repository = Plugin::instance()->repository();
		$response   = 'revenue' === $endpoint
			? $repository->revenue( array_map( 'strval', $query ) )
			: $repository->reporting( array_map( 'strval', $query ) );
		if ( ! $response['ok'] || ! is_array( $response['data'] ?? null ) ) {
			$message = 403 === $response['code']
				? __( 'The API key lacks permission for reporting.', 'affilinode' )
				: __( 'The figures are unavailable right now.', 'affilinode' );
			return array(
				'data'  => null,
				'error' => $message,
			);
		}
		set_transient( $key, $response['data'], self::TTL );
		return array(
			'data'  => $response['data'],
			'error' => '',
		);
	}

	/** Zeitraum aus der Anfrage (Standard 30 Tage). */
	private static function days(): int {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nur Anzeige, keine Änderung.
		$days = isset( $_GET['acp_days'] ) ? (int) $_GET['acp_days'] : 30;
		return in_array( $days, self::RANGES, true ) ? $days : 30;
	}

	/** Gruppierung aus der Anfrage (Standard: je Artikel). */
	private static function group(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nur Anzeige, keine Änderung.
		$group = isset( $_GET['acp_group'] ) ? sanitize_key( wp_unslash( $_GET['acp_group'] ) ) : 'article';
		return in_array( $group, array( 'article', 'box', 'day', 'shop', 'product' ), true ) ? $group : 'article';
	}

	/** Artikel-Kennung eines Beitrags – wie sie in den Links steht. */
	public static function article_key( int $post_id ): string {
		return View::article_key( $post_id );
	}

	/**
	 * Beitrag zu einer Artikel-Kennung („3:1187“ oder „1187“), sofern er zu dieser Site gehört.
	 *
	 * @return array{title: string, link: string}|null
	 */
	public static function post_of( string $key ): ?array {
		$parts = explode( ':', $key );
		$blog  = count( $parts ) > 1 ? (int) $parts[0] : 0;
		$post  = (int) end( $parts );
		if ( $post < 1 ) {
			return null;
		}
		$current = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 0;
		if ( $blog > 0 && $current > 0 && $blog !== $current ) {
			return null;
		}
		$title = get_the_title( $post );
		if ( '' === (string) $title ) {
			return null;
		}
		return array(
			'title' => (string) $title,
			'link'  => (string) ( get_edit_post_link( $post ) ?? '' ),
		);
	}

	public static function page(): void {
		$days  = self::days();
		$group = self::group();
		$to    = gmdate( 'Y-m-d' );
		$from  = gmdate( 'Y-m-d', time() - ( $days - 1 ) * DAY_IN_SECONDS );
		$result = self::fetch(
			array(
				'from'    => $from,
				'to'      => $to,
				'groupBy' => $group,
				'limit'   => 100,
			)
		);
		?>
		<div class="wrap acp-admin">
			<?php Menu::header( self::SLUG, __( 'Reporting', 'affilinode' ) ); ?>
			<p class="description">
				<?php esc_html_e( 'Clicks, orders, revenue and commission of this site – from the network reports in affilinode. Amounts are never converted, so each currency stands on its own.', 'affilinode' ); ?>
			</p>

			<form method="get" class="acp-stats__bar">
				<input type="hidden" name="page" value="<?php echo esc_attr( self::SLUG ); ?>">
				<label for="acp-days"><?php esc_html_e( 'Period', 'affilinode' ); ?></label>
				<select name="acp_days" id="acp-days">
					<?php foreach ( self::RANGES as $range ) : ?>
						<option value="<?php echo esc_attr( (string) $range ); ?>" <?php selected( $range, $days ); ?>>
							<?php
							/* translators: %d: number of days */
							echo esc_html( sprintf( _n( '%d day', '%d days', $range, 'affilinode' ), $range ) );
							?>
						</option>
					<?php endforeach; ?>
				</select>
				<label for="acp-group"><?php esc_html_e( 'Group by', 'affilinode' ); ?></label>
				<select name="acp_group" id="acp-group">
					<?php foreach ( self::groups() as $value => $label ) : ?>
						<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $value, $group ); ?>>
							<?php echo esc_html( $label ); ?>
						</option>
					<?php endforeach; ?>
				</select>
				<button type="submit" class="button"><?php esc_html_e( 'Show', 'affilinode' ); ?></button>
			</form>

			<?php if ( '' !== $result['error'] ) : ?>
				<div class="notice is-dismissible notice-warning"><p><?php echo esc_html( $result['error'] ); ?></p></div>
			<?php else : ?>
				<?php self::totals( (array) ( $result['data']['totals'] ?? array() ) ); ?>
				<?php self::table( (array) ( $result['data']['rows'] ?? array() ), $group ); ?>
				<?php self::unmatched( (array) ( $result['data']['unmatched'] ?? array() ) ); ?>
			<?php endif; ?>
			<?php self::box_section( $days ); ?>
			<?php PriceAlerts::stats_section(); ?>
			<?php GoLinks::stats_section( $days ); ?>
			<?php self::post_section( $days, $from, $to, 'article' === $group && '' === $result['error'] ? (array) ( $result['data']['rows'] ?? array() ) : null ); ?>
			<?php self::ab_section(); ?>
		</div>
		<?php
	}

	/** Beitrags-ID aus einer Artikel-Kennung („3:1187“ oder „1187“) – nur Beiträge dieser Site. */
	private static function post_id_of( string $key ): int {
		$parts   = explode( ':', $key );
		$blog    = count( $parts ) > 1 ? (int) $parts[0] : 0;
		$current = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 0;
		if ( $blog > 0 && $current > 0 && $blog !== $current ) {
			return 0;
		}
		return max( 0, (int) end( $parts ) );
	}

	/**
	 * Beiträge: die zehn mit der meisten Provision samt Box-Klicks, und Boxen,
	 * die auf einem Beitrag deutlich schlechter laufen als dieselbe Darstellung anderswo (BoxStats::weak).
	 *
	 * @param array|null $article_rows Zeilen „je Beitrag“, falls schon geladen.
	 */
	private static function post_section( int $days, string $from, string $to, ?array $article_rows ): void {
		if ( null === $article_rows ) {
			$fetched      = self::fetch(
				array(
					'from'    => $from,
					'to'      => $to,
					'groupBy' => 'article',
					'limit'   => 100,
				)
			);
			$article_rows = '' === $fetched['error'] ? (array) ( $fetched['data']['rows'] ?? array() ) : array();
		}
		$box = array();
		$stats = BoxStats::post_totals( $days );
		foreach ( $stats as $row ) {
			$box[ $row['post_id'] ] ??= array(
				'views'  => 0,
				'clicks' => 0,
			);
			$box[ $row['post_id'] ]['views']  += $row['views'];
			$box[ $row['post_id'] ]['clicks'] += $row['clicks'];
		}
		$top = array();
		foreach ( $article_rows as $row ) {
			$post_id = self::post_id_of( (string) ( $row['key'] ?? '' ) );
			if ( $post_id < 1 || (float) ( $row['commission'] ?? 0 ) <= 0 ) {
				continue;
			}
			$top[] = array(
				'post_id'    => $post_id,
				'commission' => (float) $row['commission'],
				'currency'   => (string) ( $row['currency'] ?? '' ),
				'orders'     => (int) ( $row['orders'] ?? 0 ),
				'clicks'     => (int) ( $row['clicks'] ?? 0 ),
			);
		}
		usort( $top, static fn( $a, $b ) => $b['commission'] <=> $a['commission'] );
		$top  = array_slice( $top, 0, 10 );
		$weak = BoxStats::weak( $stats );
		if ( ! $top && ! $weak ) {
			return;
		}
		$pct   = static fn( float $v ): string => number_format_i18n( $v * 100, 2 ) . ' %';
		$title = static function ( int $post_id ): string {
			$link  = (string) ( get_edit_post_link( $post_id ) ?? '' );
			$label = (string) get_the_title( $post_id );
			$label = '' !== $label ? $label : '#' . $post_id;
			return '' !== $link ? '<a href="' . esc_url( $link ) . '">' . esc_html( $label ) . '</a>' : esc_html( $label );
		};
		?>
		<h2><?php esc_html_e( 'Posts', 'affilinode' ); ?></h2>
		<?php if ( $top ) : ?>
			<h3><?php esc_html_e( 'Highest commission', 'affilinode' ); ?></h3>
			<table class="widefat striped acp-stats__table" style="max-width:56rem">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Post', 'affilinode' ); ?></th>
						<th class="num"><?php esc_html_e( 'Commission', 'affilinode' ); ?></th>
						<th class="num"><?php esc_html_e( 'Orders', 'affilinode' ); ?></th>
						<th class="num"><?php esc_html_e( 'Visible buttons', 'affilinode' ); ?></th>
						<th class="num"><?php esc_html_e( 'Click rate of the boxes', 'affilinode' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $top as $acp_row ) : ?>
						<?php $acp_box = $box[ $acp_row['post_id'] ] ?? array( 'views' => 0, 'clicks' => 0 ); ?>
						<tr>
							<td><?php echo wp_kses_post( $title( $acp_row['post_id'] ) ); ?></td>
							<td class="num"><?php echo esc_html( self::money( $acp_row['commission'], $acp_row['currency'] ) ); ?></td>
							<td class="num"><?php echo esc_html( number_format_i18n( $acp_row['orders'] ) ); ?></td>
							<td class="num"><?php echo esc_html( $acp_box['views'] > 0 ? number_format_i18n( $acp_box['views'] ) : '–' ); ?></td>
							<td class="num"><?php echo esc_html( $acp_box['views'] >= 50 ? $pct( $acp_box['clicks'] / $acp_box['views'] ) : '–' ); ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>
		<?php if ( $weak ) : ?>
			<h3><?php esc_html_e( 'Weak boxes', 'affilinode' ); ?></h3>
			<p class="description">
				<?php
				printf(
					/* translators: %d: minimum number of visible buttons */
					esc_html__( 'Boxes that are clicked at most half as often on this post as the same layout on the other posts (from %d visible buttons). A different position, product or layout often helps.', 'affilinode' ),
					(int) BoxStats::WEAK_MIN_VIEWS
				);
				?>
			</p>
			<table class="widefat striped acp-stats__table" style="max-width:56rem">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Post', 'affilinode' ); ?></th>
						<th><?php esc_html_e( 'Layout', 'affilinode' ); ?></th>
						<th class="num"><?php esc_html_e( 'Visible buttons', 'affilinode' ); ?></th>
						<th class="num"><?php esc_html_e( 'Click rate', 'affilinode' ); ?></th>
						<th class="num"><?php esc_html_e( 'Usual elsewhere', 'affilinode' ); ?></th>
						<th class="num"><?php esc_html_e( 'Missed clicks', 'affilinode' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $weak as $acp_row ) : ?>
						<tr>
							<td><?php echo wp_kses_post( $title( $acp_row['post_id'] ) ); ?></td>
							<td><?php echo esc_html( BoxStats::kind_label( $acp_row['kind'] ) ); ?></td>
							<td class="num"><?php echo esc_html( number_format_i18n( $acp_row['views'] ) ); ?></td>
							<td class="num"><?php echo esc_html( $pct( $acp_row['rate'] ) ); ?></td>
							<td class="num"><?php echo esc_html( $pct( $acp_row['average'] ) ); ?></td>
							<td class="num"><?php echo esc_html( number_format_i18n( $acp_row['missed'] ) ); ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>
		<?php
	}

	/**
	 * Klickrate je Box-Art und Titel (BoxStats.php) im gewählten Zeitraum. Kein Signifikanztest – die Arten
	 * stehen auf verschiedenen Seiten an verschiedenen Stellen; die Zahlen zeigen eine Richtung, keinen Beweis.
	 */
	private static function box_section( int $days ): void {
		$rows = BoxStats::totals( $days );
		if ( ! BoxStats::enabled() && ! $rows ) {
			return;
		}
		$pct = static fn( float $v ): string => number_format_i18n( $v * 100, 2 ) . ' %';
		?>
		<h2><?php esc_html_e( 'Clicks per box type', 'affilinode' ); ?></h2>
		<p class="description">
			<?php esc_html_e( 'Visible buttons and clicks on them, by layout and title. The layouts sit in different places on different pages – the click rate shows a tendency, not a clean comparison. For a clean comparison of a difference, use the A/B test.', 'affilinode' ); ?>
		</p>
		<?php if ( ! $rows ) : ?>
			<p><?php esc_html_e( 'No figures in this period yet.', 'affilinode' ); ?></p>
		<?php else : ?>
			<table class="widefat striped acp-stats__table" style="max-width:48rem">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Layout', 'affilinode' ); ?></th>
						<th><?php esc_html_e( 'Title', 'affilinode' ); ?></th>
						<th class="num"><?php esc_html_e( 'Visible buttons', 'affilinode' ); ?></th>
						<th class="num"><?php esc_html_e( 'Clicks', 'affilinode' ); ?></th>
						<th class="num"><?php esc_html_e( 'Click rate', 'affilinode' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $rows as $acp_row ) : ?>
						<tr>
							<td><?php echo esc_html( BoxStats::kind_label( $acp_row['kind'] ) ); ?></td>
							<td><?php echo esc_html( 'detailed' === $acp_row['title'] ? __( 'detailed', 'affilinode' ) : __( 'short', 'affilinode' ) ); ?></td>
							<td class="num"><?php echo esc_html( number_format_i18n( $acp_row['views'] ) ); ?></td>
							<td class="num"><?php echo esc_html( number_format_i18n( $acp_row['clicks'] ) ); ?></td>
							<td class="num"><?php echo esc_html( $acp_row['views'] >= 50 ? $pct( $acp_row['rate'] ) : '–' ); ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
			<p class="description"><?php esc_html_e( 'Click rate only from 50 visible buttons.', 'affilinode' ); ?></p>
		<?php endif; ?>
		<?php
	}

	/** Ergebnis des A/B-Tests (AbTest.php): Klickrate je Variante und ob der Unterschied trägt. */
	private static function ab_section(): void {
		$totals = AbTest::totals();
		if ( ! AbTest::enabled() && 0 === $totals['a']['views'] + $totals['b']['views'] ) {
			return;
		}
		$result   = AbTest::evaluate( $totals['a'], $totals['b'] );
		$cta_b    = trim( (string) Settings::get( 'ab_cta_label' ) );
		$verdicts = array(
			/* translators: %d: minimum number of visible buttons per variant */
			'too_few' => sprintf( __( 'Not enough data yet – evaluated from %d visible buttons per variant.', 'affilinode' ), AbTest::MIN_VIEWS ),
			'open'    => __( 'No reliable difference (95 %). Keep collecting or end the test – then both are equally good.', 'affilinode' ),
			'a'       => __( 'Variant A is reliably better (95 %). Do not adopt variant B.', 'affilinode' ),
			'b'       => __( 'Variant B is reliably better (95 %). Its settings are worth adopting.', 'affilinode' ),
		);
		$pct = static fn( float $v ): string => number_format_i18n( $v * 100, 2 ) . ' %';
		?>
		<h2><?php esc_html_e( 'A/B test', 'affilinode' ); ?></h2>
		<?php if ( isset( $_GET['acp_ab'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nur Anzeige des Hinweises nach Übernehmen/Zurücksetzen (admin_post-Handler prüfen Recht und Nonce). ?>
			<div class="notice notice-success is-dismissible"><p>
				<?php
				// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nur Auswahl des Hinweistextes, ändert nichts.
				echo 'adopted' === sanitize_key( wp_unslash( $_GET['acp_ab'] ) )
					? esc_html__( 'Variant B now applies to all boxes; the test has ended. For a new test, set a new variant B in the settings.', 'affilinode' )
					: esc_html__( 'The test starts counting again from now.', 'affilinode' );
				?>
			</p></div>
		<?php endif; ?>
		<p class="description">
			<?php
			echo esc_html(
				sprintf(
					/* translators: 1: start date, 2: button text B, 3: on/off */
					__( 'Since %1$s. Variant B: button text “%2$s”, price signals %3$s. Visible buttons and clicks on them are counted; the networks do not report orders per variant.', 'affilinode' ),
					$totals['since'] > 0 ? wp_date( get_option( 'date_format' ), $totals['since'] ) : '–',
					'' !== $cta_b ? $cta_b : __( 'as in A', 'affilinode' ),
					Settings::get( 'ab_hide_signals' ) ? __( 'off', 'affilinode' ) : __( 'as in A', 'affilinode' )
				)
			);
			?>
		</p>
		<table class="widefat striped acp-stats__table" style="max-width:40rem">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Variant', 'affilinode' ); ?></th>
					<th class="num"><?php esc_html_e( 'Visible buttons', 'affilinode' ); ?></th>
					<th class="num"><?php esc_html_e( 'Clicks', 'affilinode' ); ?></th>
					<th class="num"><?php esc_html_e( 'Click rate', 'affilinode' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( array( 'a', 'b' ) as $acp_v ) : ?>
					<tr>
						<td><?php echo esc_html( strtoupper( $acp_v ) ); ?></td>
						<td class="num"><?php echo esc_html( number_format_i18n( $totals[ $acp_v ]['views'] ) ); ?></td>
						<td class="num"><?php echo esc_html( number_format_i18n( $totals[ $acp_v ]['clicks'] ) ); ?></td>
						<td class="num"><?php echo esc_html( $pct( $result[ 'rate_' . $acp_v ] ) ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<p>
			<strong><?php echo esc_html( $verdicts[ $result['verdict'] ] ); ?></strong>
			<?php if ( null !== $result['lift'] && 'too_few' !== $result['verdict'] ) : ?>
				<?php
				/* translators: %s: relative change of the click rate, e.g. +12.5 % */
				echo esc_html( sprintf( __( 'B compared with A: %s', 'affilinode' ), ( $result['lift'] >= 0 ? '+' : '' ) . number_format_i18n( $result['lift'] * 100, 1 ) . ' %' ) );
				?>
			<?php endif; ?>
		</p>
		<?php if ( current_user_can( 'manage_options' ) && 'b' === $result['verdict'] ) : ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-bottom:.5rem">
				<input type="hidden" name="action" value="affilinode_ab_adopt">
				<?php wp_nonce_field( 'affilinode_ab_adopt' ); ?>
				<button type="submit" class="button button-primary"><?php esc_html_e( 'Adopt variant B', 'affilinode' ); ?></button>
				<span class="description"><?php esc_html_e( 'B’s button text and price signals then apply to all boxes; the test ends.', 'affilinode' ); ?></span>
			</form>
		<?php endif; ?>
		<?php if ( current_user_can( 'manage_options' ) ) : ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="affilinode_ab_reset">
				<?php wp_nonce_field( 'affilinode_ab_reset' ); ?>
				<button type="submit" class="button"><?php esc_html_e( 'Restart test', 'affilinode' ); ?></button>
				<span class="description"><?php esc_html_e( 'Restart after changing variant B, otherwise old and new figures get mixed.', 'affilinode' ); ?></span>
			</form>
		<?php endif; ?>
		<?php
	}

	/** @return array<string, string> */
	private static function groups(): array {
		return array(
			'article' => __( 'By post', 'affilinode' ),
			'box'     => __( 'By box type', 'affilinode' ),
			'day'     => __( 'By day', 'affilinode' ),
			'shop'    => __( 'By shop', 'affilinode' ),
			'product' => __( 'By product', 'affilinode' ),
		);
	}

	/**
	 * @param array $totals Summen je Währung.
	 */
	private static function totals( array $totals ): void {
		if ( ! $totals ) {
			return;
		}
		echo '<ul class="acp-stats__totals">';
		foreach ( $totals as $total ) {
			$currency = (string) ( $total['currency'] ?? '' );
			printf(
				'<li><strong>%s</strong> %s · %s · %s</li>',
				esc_html( $currency ),
				esc_html(
					sprintf(
						/* translators: %s: number of clicks */
						__( '%s clicks', 'affilinode' ),
						number_format_i18n( (int) ( $total['clicks'] ?? 0 ) )
					)
				),
				esc_html(
					sprintf(
						/* translators: %s: number of orders */
						__( '%s orders', 'affilinode' ),
						number_format_i18n( (int) ( $total['orders'] ?? 0 ) )
					)
				),
				esc_html(
					sprintf(
						/* translators: 1: commission, 2: revenue */
						__( 'Commission %1$s (revenue %2$s)', 'affilinode' ),
						self::money( $total['commission'] ?? '0', $currency ),
						self::money( $total['revenue'] ?? '0', $currency )
					)
				)
			);
		}
		echo '</ul>';
	}

	/**
	 * @param array  $rows  Zeilen.
	 * @param string $group Gruppierung.
	 */
	private static function table( array $rows, string $group ): void {
		if ( ! $rows ) {
			echo '<p>' . esc_html__( 'No figures for this period yet.', 'affilinode' ) . '</p>';
			return;
		}
		?>
		<table class="widefat striped acp-stats__table">
			<thead>
				<tr>
					<th><?php echo esc_html( self::groups()[ $group ] ); ?></th>
					<th class="num"><?php esc_html_e( 'Clicks', 'affilinode' ); ?></th>
					<th class="num"><?php esc_html_e( 'Orders', 'affilinode' ); ?></th>
					<th class="num"><?php esc_html_e( 'Revenue', 'affilinode' ); ?></th>
					<th class="num"><?php esc_html_e( 'Commission', 'affilinode' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $rows as $row ) : ?>
					<?php
					$currency = (string) ( $row['currency'] ?? '' );
					$label    = (string) ( $row['label'] ?? $row['key'] ?? '' );
					$label    = 'box' === $group && '' !== $label ? self::box_label( $label ) : $label;
					$post     = 'article' === $group ? self::post_of( (string) ( $row['key'] ?? '' ) ) : null;
					?>
					<tr>
						<td>
							<?php if ( $post && '' !== $post['link'] ) : ?>
								<a href="<?php echo esc_url( $post['link'] ); ?>"><?php echo esc_html( $post['title'] ); ?></a>
							<?php elseif ( $post ) : ?>
								<?php echo esc_html( $post['title'] ); ?>
							<?php else : ?>
								<?php echo esc_html( '' !== $label ? $label : __( 'unassigned', 'affilinode' ) ); ?>
							<?php endif; ?>
						</td>
						<td class="num"><?php echo esc_html( number_format_i18n( (int) ( $row['clicks'] ?? 0 ) ) ); ?></td>
						<td class="num"><?php echo esc_html( number_format_i18n( (int) ( $row['orders'] ?? 0 ) ) ); ?></td>
						<td class="num"><?php echo esc_html( self::money( $row['revenue'] ?? '0', $currency ) ); ?></td>
						<td class="num"><?php echo esc_html( self::money( $row['commission'] ?? '0', $currency ) ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Anzeigename einer Box-Art aus der Auswertung (groupBy=box). Die Werte sind die Shortcodes ohne „affilinode_“
	 * (View::box_kind) bzw. die Darstellungen der Einbettung (embed.js); unbekannte Werte erscheinen roh.
	 *
	 * @param string $kind Box-Art, z. B. „compare“ oder „price_history“.
	 */
	public static function box_label( string $kind ): string {
		return match ( $kind ) {
			'product' => BoxStats::kind_label( 'box' ),
			'products' => __( 'Several products', 'affilinode' ),
			'card', 'compact', 'grid', 'list', 'compare', 'offers', 'button', 'deals', 'tariffs' => BoxStats::kind_label( $kind ),
			'price_history' => BoxStats::kind_label( 'price-history' ),
			'spare_parts' => BoxStats::kind_label( 'spare-parts' ),
			'accessories' => BoxStats::kind_label( 'accessories' ),
			'compare_picker' => BoxStats::kind_label( 'picker' ),
			'price_alert' => __( 'Price alert', 'affilinode' ),
			'stock_alert' => __( 'Back in stock', 'affilinode' ),
			'link', 'field', 'autolink', 'widget', 'search', 'advisor', 'compat', 'alternatives', 'complements', 'top', 'glance', 'scatter', 'energy', 'coupons', 'packs', 'versus', 'banner', 'look', 'packing' => BoxStats::kind_label( $kind ),
			'trip_plan' => BoxStats::kind_label( 'trip-plan' ),
			default => $kind,
		};
	}

	/**
	 * @param array $unmatched Zeilen ohne Site-Zuordnung.
	 */
	private static function unmatched( array $unmatched ): void {
		$rows = (int) ( $unmatched['rows'] ?? 0 );
		if ( $rows < 1 ) {
			return;
		}
		echo '<p class="description">' . esc_html(
			sprintf(
				/* translators: %s: number of rows */
				__( '%s rows could not be assigned to a site. This is almost always due to missing tracking IDs in the network account.', 'affilinode' ),
				number_format_i18n( $rows )
			)
		) . '</p>';
	}

	/**
	 * Betrag mit Währung, ohne Umrechnung.
	 *
	 * @param mixed  $value    Betrag als Dezimalzahl im String.
	 * @param string $currency Währung.
	 */
	private static function money( $value, string $currency ): string {
		$number = number_format_i18n( (float) $value, 2 );
		return '' === $currency ? $number : $number . ' ' . $currency;
	}

	/**
	 * Box im Editor (#131): Provision der Netzwerke nach Status (bestätigt, offen, storniert) und EPC, wo das
	 * Netzwerk Klicks liefert. Fehlt der Endpunkt (älterer Server), bleibt der Abschnitt einfach weg.
	 *
	 * @param string $key Artikel-Kennung.
	 */
	private static function meta_box_status( string $key ): void {
		$result = self::fetch(
			array(
				'from'       => gmdate( 'Y-m-d', time() - ( self::COMMISSION_DAYS - 1 ) * DAY_IN_SECONDS ),
				'to'         => gmdate( 'Y-m-d' ),
				'groupBy'    => 'source',
				'articleKey' => $key,
				'limit'      => 50,
			),
			'revenue'
		);
		$totals = '' === $result['error'] ? (array) ( $result['data']['totals'] ?? array() ) : array();
		if ( ! $totals ) {
			return;
		}
		echo '<p class="description">' . esc_html__( 'Commission by status (affiliate networks):', 'affilinode' ) . '</p><ul class="acp-stats__totals">';
		foreach ( $totals as $total ) {
			$currency = (string) ( $total['currency'] ?? '' );
			$line     = sprintf(
				/* translators: 1: confirmed amount, 2: open amount, 3: cancelled amount */
				__( 'confirmed %1$s · open %2$s · cancelled %3$s', 'affilinode' ),
				self::money( $total['approvedCommission'] ?? '0', $currency ),
				self::money( $total['pendingCommission'] ?? '0', $currency ),
				self::money( $total['declinedCommission'] ?? '0', $currency )
			);
			echo '<li>' . esc_html( $line );
			if ( null !== ( $total['epc'] ?? null ) ) {
				/* translators: %s: earnings per click */
				echo '<br><small>' . esc_html( sprintf( __( 'EPC %s', 'affilinode' ), self::money( $total['epc'], $currency ) ) ) . '</small>';
			}
			echo '</li>';
		}
		echo '</ul>';
	}

	public static function meta_box(): void {
		foreach ( get_post_types( array( 'public' => true ) ) as $type ) {
			add_meta_box(
				'acp-stats',
				__( 'affilinode: figures for this post', 'affilinode' ),
				array( self::class, 'render_meta_box' ),
				$type,
				'side',
				'low'
			);
		}
	}

	/**
	 * @param \WP_Post $post Beitrag.
	 */
	public static function render_meta_box( $post ): void {
		$key = self::article_key( (int) $post->ID );
		if ( '' === $key || 'auto-draft' === $post->post_status ) {
			echo '<p class="description">' . esc_html__( 'Once the post is published and gets clicks, the figures appear here.', 'affilinode' ) . '</p>';
			return;
		}
		$result = self::fetch(
			array(
				'from'       => gmdate( 'Y-m-d', time() - 29 * DAY_IN_SECONDS ),
				'to'         => gmdate( 'Y-m-d' ),
				'groupBy'    => 'day',
				'articleKey' => $key,
				'limit'      => 100,
			)
		);
		if ( '' !== $result['error'] ) {
			echo '<p class="description">' . esc_html( $result['error'] ) . '</p>';
			return;
		}
		$totals = (array) ( $result['data']['totals'] ?? array() );
		if ( ! $totals ) {
			echo '<p class="description">' . esc_html__( 'No figures for the last 30 days yet.', 'affilinode' ) . '</p>';
			return;
		}
		echo '<ul class="acp-stats__totals">';
		foreach ( $totals as $total ) {
			$currency = (string) ( $total['currency'] ?? '' );
			printf(
				'<li>%s<br><small>%s</small></li>',
				esc_html(
					sprintf(
						/* translators: 1: clicks, 2: orders */
						__( '%1$s clicks · %2$s orders', 'affilinode' ),
						number_format_i18n( (int) ( $total['clicks'] ?? 0 ) ),
						number_format_i18n( (int) ( $total['orders'] ?? 0 ) )
					)
				),
				esc_html(
					sprintf(
						/* translators: 1: commission, 2: revenue */
						__( 'Commission %1$s (revenue %2$s)', 'affilinode' ),
						self::money( $total['commission'] ?? '0', $currency ),
						self::money( $total['revenue'] ?? '0', $currency )
					)
				)
			);
		}
		echo '</ul>';
		self::meta_box_status( $key );
		printf(
			'<p><a href="%s">%s</a></p>',
			esc_url( admin_url( 'admin.php?page=' . self::SLUG ) ),
			esc_html__( 'See all figures', 'affilinode' )
		);
	}
}
