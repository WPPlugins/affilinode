<?php
/**
 * Themenideen („worüber sollte ich als Nächstes schreiben?“).
 *
 * Zwei Quellen, beide aus dem, was Leser ohnehin tun:
 *   Oft verglichen     Paare, die Besucher im Vergleichswähler ([affilinode_compare_picker]) gegenüberstellen –
 *                      gezählt in {prefix}affilinode_compare_pairs, ohne Kennung des Besuchers. Steht noch kein
 *                      Beitrag mit beiden Produkten, ist das ein Kandidat für „A oder B?“.
 *   Gefragt, wenig Text Produkte mit vielen Klicks laut Auswertung, die in höchstens einem Beitrag stehen
 *                      (Produkt → Beiträge aus dem Beitrags-Check, PostCheck::WATCH_OPTION).
 *   Wunschpreise       Produkte, auf deren Preis Leser per Preisalarm warten – „fast erreicht“ ist ein Anlass
 *                      für einen Beitrag oder Social-Post (aus {prefix}affilinode_price_alerts, nur aktive Alarme).
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class TopicIdeas {

	public const SLUG = 'affiliate-central-topics';

	private const SCHEMA_OPTION = 'affilinode_compare_pairs_db';
	private const SCHEMA        = 1;

	/** Produkte mit so vielen Klicks (30 Tage) gelten als gefragt. */
	public const MIN_CLICKS = 10;
	/** Paare ab so vielen Vergleichen. */
	public const MIN_PAIRS = 3;

	public static function register_hooks(): void {
		if ( is_admin() ) {
			add_action( 'admin_menu', array( self::class, 'menu' ), 10 );
		}
	}

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'affilinode_compare_pairs';
	}

	public static function install(): void {
		if ( (int) get_option( self::SCHEMA_OPTION ) === self::SCHEMA ) {
			return;
		}
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table   = self::table();
		$collate = $wpdb->get_charset_collate();
		dbDelta(
			"CREATE TABLE {$table} (
				a varchar(80) NOT NULL,
				b varchar(80) NOT NULL,
				hits bigint(20) unsigned NOT NULL DEFAULT 0,
				last_day date NOT NULL,
				PRIMARY KEY  (a,b)
			) {$collate}"
		);
		update_option( self::SCHEMA_OPTION, self::SCHEMA, true );
	}

	/**
	 * Alle Paare einer Auswahl, jedes Paar sortiert (A|B = B|A). Reine Funktion (testbar).
	 *
	 * @param string[] $ids Produkt-IDs der Auswahl.
	 * @return array<int, array{0: string, 1: string}>
	 */
	public static function pairs_of( array $ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'strval', $ids ), static fn( $id ) => '' !== $id && strlen( $id ) <= 80 ) ) );
		sort( $ids );
		$out = array();
		$n   = count( $ids );
		for ( $i = 0; $i < $n; $i++ ) {
			for ( $j = $i + 1; $j < $n; $j++ ) {
				$out[] = array( $ids[ $i ], $ids[ $j ] );
			}
		}
		return $out;
	}

	/**
	 * Vergleich im Vergleichswähler zählen (PublicRoutes::compare).
	 *
	 * @param string[] $ids Produkt-IDs.
	 */
	public static function record( array $ids ): void {
		$pairs = self::pairs_of( array_slice( $ids, 0, PublicRoutes::MAX_COMPARE ) );
		if ( ! $pairs ) {
			return;
		}
		self::install();
		global $wpdb;
		$table = self::table();
		$day   = gmdate( 'Y-m-d' );
		foreach ( $pairs as $pair ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Own counter table, atomic upsert; there is no WordPress API for it and nothing to cache.
			$wpdb->query( $wpdb->prepare( 'INSERT INTO %i (a, b, hits, last_day) VALUES (%s, %s, 1, %s) ON DUPLICATE KEY UPDATE hits = hits + 1, last_day = VALUES(last_day)', $table, $pair[0], $pair[1], $day ) );
		}
	}

	/**
	 * Häufigste Paare.
	 *
	 * @return array<int, array{a: string, b: string, hits: int, last_day: string}>
	 */
	public static function top_pairs( int $limit = 30 ): array {
		if ( (int) get_option( self::SCHEMA_OPTION ) !== self::SCHEMA ) {
			return array();
		}
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Own table, read once per admin page view.
		$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT a, b, hits, last_day FROM %i WHERE hits >= %d ORDER BY hits DESC LIMIT %d', $table, self::MIN_PAIRS, $limit ), ARRAY_A );
		return array_map(
			static fn( $r ) => array(
				'a'        => (string) $r['a'],
				'b'        => (string) $r['b'],
				'hits'     => (int) $r['hits'],
				'last_day' => (string) $r['last_day'],
			),
			$rows
		);
	}

	/**
	 * Gefragte Produkte mit höchstens einem Beitrag. Reine Funktion (testbar).
	 *
	 * @param array<string, int>   $clicks   Produkt-ID → Klicks.
	 * @param array<string, array> $watch    PostCheck::WATCH_OPTION['products'].
	 * @param array<string, string> $labels  Produkt-ID → Name aus der Auswertung.
	 * @return array<int, array{id: string, title: string, clicks: int, posts: int[]}>
	 */
	public static function underserved( array $clicks, array $watch, array $labels = array(), int $limit = 20 ): array {
		$out = array();
		foreach ( $clicks as $id => $count ) {
			$id    = (string) $id;
			$posts = array_map( 'intval', (array) ( $watch[ $id ]['posts'] ?? array() ) );
			if ( $count < self::MIN_CLICKS || count( $posts ) > 1 ) {
				continue;
			}
			$out[] = array(
				'id'     => $id,
				'title'  => (string) ( $watch[ $id ]['title'] ?? $labels[ $id ] ?? $id ),
				'clicks' => (int) $count,
				'posts'  => $posts,
			);
		}
		usort( $out, static fn( $a, $b ) => $b['clicks'] <=> $a['clicks'] );
		return array_slice( $out, 0, $limit );
	}

	/** Ab diesem Abstand (Anteil) gilt ein Wunschpreis als „fast erreicht“. */
	public const NEAR_SHARE = 0.05;

	/**
	 * Wunschpreise je Produkt aus Zeilen der Preisalarme. Reine Funktion (testbar).
	 *
	 * @param array<int, array{product_id: string, target: float|string, last_price: float|string|null, currency: string}> $rows Aktive Alarme.
	 * @return array<int, array{id: string, alerts: int, median: float, lowest: float, price: ?float, currency: string, gap: ?float}>
	 */
	public static function wanted_prices( array $rows, int $limit = 20 ): array {
		$by = array();
		foreach ( $rows as $row ) {
			$id = (string) $row['product_id'];
			$by[ $id ] ??= array(
				'targets'  => array(),
				'price'    => null,
				'currency' => (string) $row['currency'],
			);
			$by[ $id ]['targets'][] = (float) $row['target'];
			if ( null !== $row['last_price'] && '' !== (string) $row['last_price'] ) {
				$by[ $id ]['price'] = (float) $row['last_price'];
			}
		}
		$out = array();
		foreach ( $by as $id => $entry ) {
			$t = $entry['targets'];
			sort( $t );
			$n      = count( $t );
			$median = 1 === $n % 2 ? $t[ intdiv( $n, 2 ) ] : ( $t[ $n / 2 - 1 ] + $t[ $n / 2 ] ) / 2;
			$price  = $entry['price'];
			$out[]  = array(
				'id'       => (string) $id,
				'alerts'   => $n,
				'median'   => $median,
				'lowest'   => $t[0],
				'price'    => $price,
				'currency' => $entry['currency'],
				// Wie weit liegt der Preis noch über dem mittleren Wunschpreis? (0,03 = 3 % darüber)
				'gap'      => null !== $price && $price > 0 ? max( 0.0, ( $price - $median ) / $price ) : null,
			);
		}
		usort(
			$out,
			static fn( $a, $b ) => array( null === $a['gap'] ? 1 : 0, $a['gap'] ?? 0, -$a['alerts'] ) <=> array( null === $b['gap'] ? 1 : 0, $b['gap'] ?? 0, -$b['alerts'] )
		);
		return array_slice( $out, 0, $limit );
	}

	/** Aktive Preisalarme dieser Site (ohne Adressen). */
	private static function alert_rows(): array {
		global $wpdb;
		$table = PriceAlerts::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Existence check of the plugin's own table.
		if ( $table !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) {
			return array();
		}
		// Seit #129 stehen auch „Wieder verfügbar“-Einträge in der Tabelle (ohne Wunschpreis) – nur Preisalarme zählen
		PriceAlerts::ensure_schema();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Own table, read once per admin page view.
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT product_id, target, last_price, currency FROM %i WHERE status = %s AND type = %s LIMIT %d', $table, 'active', PriceAlerts::PRICE, 5000 ), ARRAY_A );
	}

	/**
	 * Beiträge, in denen beide Produkte stehen. Reine Funktion (testbar).
	 *
	 * @param array<string, array> $watch PostCheck::WATCH_OPTION['products'].
	 * @return int[]
	 */
	public static function shared_posts( array $watch, string $a, string $b ): array {
		$pa = array_map( 'intval', (array) ( $watch[ $a ]['posts'] ?? array() ) );
		$pb = array_map( 'intval', (array) ( $watch[ $b ]['posts'] ?? array() ) );
		return array_values( array_intersect( $pa, $pb ) );
	}

	public static function menu(): void {
		Menu::submenu(
			self::SLUG,
			__( 'Topic ideas', 'affilinode' ),
			__( 'Topic ideas', 'affilinode' ),
			'edit_posts',
			array( self::class, 'page' ),
			Menu::ORDER['topics']
		);
	}

	/** Klicks je Produkt der letzten 30 Tage samt Namen (Auswertung, gecacht). */
	private static function product_clicks(): array {
		$result = StatsPage::fetch(
			array(
				'from'    => gmdate( 'Y-m-d', time() - 29 * DAY_IN_SECONDS ),
				'to'      => gmdate( 'Y-m-d' ),
				'groupBy' => 'product',
				'limit'   => 500,
			)
		);
		$clicks = array();
		$labels = array();
		foreach ( (array) ( $result['data']['rows'] ?? array() ) as $row ) {
			$key = (string) ( $row['key'] ?? '' );
			if ( '' === $key ) {
				continue;
			}
			$clicks[ $key ] = ( $clicks[ $key ] ?? 0 ) + (int) ( $row['clicks'] ?? 0 );
			if ( isset( $row['label'] ) && '' !== (string) $row['label'] ) {
				$labels[ $key ] = (string) $row['label'];
			}
		}
		return array( $clicks, $labels, (string) $result['error'] );
	}

	/** Beitragsliste als HTML (verlinkt, escaped). */
	private static function posts_html( array $post_ids ): string {
		if ( ! $post_ids ) {
			return '<em>' . esc_html__( 'none', 'affilinode' ) . '</em>';
		}
		$links = array();
		foreach ( array_slice( $post_ids, 0, 3 ) as $post_id ) {
			$title   = (string) get_the_title( $post_id );
			$link    = (string) ( get_edit_post_link( $post_id ) ?? '' );
			$label   = '' !== $title ? $title : '#' . $post_id;
			$links[] = '' !== $link ? '<a href="' . esc_url( $link ) . '">' . esc_html( $label ) . '</a>' : esc_html( $label );
		}
		return implode( ', ', $links );
	}

	public static function page(): void {
		$watch                      = (array) ( get_option( PostCheck::WATCH_OPTION, array() )['products'] ?? array() );
		[ $clicks, $labels, $error ] = self::product_clicks();
		$pairs                      = self::top_pairs();
		$underserved                = self::underserved( $clicks, $watch, $labels );
		$title_of                   = static fn( string $id ): string => (string) ( $watch[ $id ]['title'] ?? $labels[ $id ] ?? $id );
		$check_ran                  = ! empty( PostCheck::results()['finished_at'] );
		?>
		<div class="wrap acp-admin">
			<?php Menu::header( self::SLUG, __( 'Topic ideas', 'affilinode' ) ); ?>
			<p class="description">
				<?php esc_html_e( 'What is worth the next post? Derived from what readers compare and click.', 'affilinode' ); ?>
			</p>
			<?php if ( ! $check_ran ) : ?>
				<div class="notice is-dismissible notice-info inline"><p>
					<?php esc_html_e( 'The plugin only knows which products are already in posts after a full pass of the post check. Until then, products may appear as “without post” although there is one.', 'affilinode' ); ?>
				</p></div>
			<?php endif; ?>

			<h2><?php esc_html_e( 'Often compared', 'affilinode' ); ?></h2>
			<p class="description">
				<?php
				printf(
					/* translators: %d: minimum number of comparisons */
					esc_html__( 'Product pairs that visitors put side by side in the compare picker (from %d comparisons). Without a shared post, a candidate for “A or B?”.', 'affilinode' ),
					(int) self::MIN_PAIRS
				);
				?>
			</p>
			<?php if ( ! $pairs ) : ?>
				<p><?php esc_html_e( 'No pairs yet. They appear as soon as visitors use the compare picker ([affilinode_compare_picker]).', 'affilinode' ); ?></p>
			<?php else : ?>
				<table class="widefat striped" style="max-width:60rem">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Pair', 'affilinode' ); ?></th>
							<th class="num"><?php esc_html_e( 'Comparisons', 'affilinode' ); ?></th>
							<th><?php esc_html_e( 'Post with both', 'affilinode' ); ?></th>
							<th><?php esc_html_e( 'Shortcode', 'affilinode' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $pairs as $acp_pair ) : ?>
							<?php $acp_shared = self::shared_posts( $watch, $acp_pair['a'], $acp_pair['b'] ); ?>
							<tr>
								<td><?php echo esc_html( $title_of( $acp_pair['a'] ) . ' ↔ ' . $title_of( $acp_pair['b'] ) ); ?></td>
								<td class="num"><?php echo esc_html( number_format_i18n( $acp_pair['hits'] ) ); ?></td>
								<td><?php echo wp_kses_post( self::posts_html( $acp_shared ) ); ?></td>
								<td><code><?php echo esc_html( '[affilinode_compare ids="' . $acp_pair['a'] . ',' . $acp_pair['b'] . '"]' ); ?></code></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>

			<?php
			$acp_wanted = self::wanted_prices( self::alert_rows() );
			$acp_money  = static fn( float $v, string $c ): string => number_format_i18n( $v, 2 ) . ' ' . $c;
			?>
			<h2><?php esc_html_e( 'Readers’ target prices', 'affilinode' ); ?></h2>
			<p class="description">
				<?php
				printf(
					/* translators: %d: percent */
					esc_html__( 'Products whose price readers are waiting for with a price alert. “Almost reached” (at most %d %% above the median target price) is a good reason for an article or social post – many are just waiting for the moment.', 'affilinode' ),
					(int) round( self::NEAR_SHARE * 100 )
				);
				?>
			</p>
			<?php if ( ! $acp_wanted ) : ?>
				<p><?php esc_html_e( 'No active price alerts.', 'affilinode' ); ?></p>
			<?php else : ?>
				<table class="widefat striped" style="max-width:60rem">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Product', 'affilinode' ); ?></th>
							<th class="num"><?php esc_html_e( 'Alerts', 'affilinode' ); ?></th>
							<th class="num"><?php esc_html_e( 'Target price (median)', 'affilinode' ); ?></th>
							<th class="num"><?php esc_html_e( 'Last seen', 'affilinode' ); ?></th>
							<th><?php esc_html_e( 'Gap', 'affilinode' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $acp_wanted as $acp_row ) : ?>
							<tr>
								<td><?php echo esc_html( $title_of( $acp_row['id'] ) ); ?></td>
								<td class="num"><?php echo esc_html( number_format_i18n( $acp_row['alerts'] ) ); ?></td>
								<td class="num"><?php echo esc_html( $acp_money( $acp_row['median'], $acp_row['currency'] ) ); ?></td>
								<td class="num"><?php echo esc_html( null !== $acp_row['price'] ? $acp_money( $acp_row['price'], $acp_row['currency'] ) : '–' ); ?></td>
								<td>
									<?php if ( null === $acp_row['gap'] ) : ?>
										–
									<?php elseif ( $acp_row['gap'] <= self::NEAR_SHARE ) : ?>
										<strong><?php esc_html_e( 'almost reached', 'affilinode' ); ?></strong>
									<?php else : ?>
										<?php echo esc_html( number_format_i18n( $acp_row['gap'] * 100, 1 ) . ' %' ); ?>
									<?php endif; ?>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>

			<h2><?php esc_html_e( 'In demand, but hardly any posts', 'affilinode' ); ?></h2>
			<p class="description">
				<?php
				printf(
					/* translators: %d: minimum number of clicks */
					esc_html__( 'Products with at least %d clicks in 30 days that appear in at most one post.', 'affilinode' ),
					(int) self::MIN_CLICKS
				);
				?>
			</p>
			<?php if ( '' !== $error ) : ?>
				<div class="notice is-dismissible notice-warning inline"><p><?php echo esc_html( $error ); ?></p></div>
			<?php elseif ( ! $underserved ) : ?>
				<p><?php esc_html_e( 'None – all products in demand appear in several posts.', 'affilinode' ); ?></p>
			<?php else : ?>
				<table class="widefat striped" style="max-width:60rem">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Product', 'affilinode' ); ?></th>
							<th class="num"><?php esc_html_e( 'Clicks (30 days)', 'affilinode' ); ?></th>
							<th><?php esc_html_e( 'Posts', 'affilinode' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $underserved as $acp_row ) : ?>
							<tr>
								<td><?php echo esc_html( $acp_row['title'] ); ?></td>
								<td class="num"><?php echo esc_html( number_format_i18n( $acp_row['clicks'] ) ); ?></td>
								<td><?php echo wp_kses_post( self::posts_html( $acp_row['posts'] ) ); ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
		</div>
		<?php
	}
}
