<?php
/**
 * Migration vom Affiliate Toolkit: zusätzliche Kennzahlen der Analyse („Vorschau“) einer Unterseite – eigene Bewertungen,
 * dynamische Listen, manuelle Angebote, Beiträge mit Shortcodes und Blöcken, Widgets. Nur Aggregat-Abfragen bzw. Lesen
 * in kleinen Häppchen; nichts davon verlässt die Website. Die Zuordnung der Shortcodes steht in Atkp/AtkpUsage.
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class AtkpAnalysis {

	/** Höchstens so viele Beiträge liest die Vorschau (danach „mindestens“). */
	public const MAX_POSTS = 5000;

	/** Beiträge je Abfrage der Vorschau. */
	private const CHUNK = 100;

	/**
	 * Alle zusätzlichen Kennzahlen.
	 *
	 * @return array<string, mixed>
	 */
	public static function extra(): array {
		return array(
			'reviews'      => self::reviews(),
			'dynamicLists' => self::dynamic_lists(),
			'notTaken'     => self::not_taken(),
			'usage'        => self::usage(),
			'widgets'      => self::widgets(),
		);
	}

	/**
	 * Produkte mit eigener Bewertung (Testnote, Testergebnis, Vor- und Nachteile, Badge) und wie viele davon sich ohne Raten
	 * übernehmen lassen (Note mit eindeutiger Skala, siehe AtkpReview::score()). Gelesen in kleinen Häppchen.
	 *
	 * @return array{withTest: int, withPros: int, withBadge: int, importable: int, unclear: int, checked: int, capped: bool}
	 */
	public static function reviews(): array {
		global $wpdb;
		$result = array(
			'withTest'   => 0,
			'withPros'   => 0,
			'withBadge'  => 0,
			'importable' => 0,
			'unclear'    => 0,
			'checked'    => 0,
			'capped'     => false,
		);
		$keys   = AtkpReview::META;
		$cursor = 0;
		while ( true ) {
			if ( $result['checked'] >= self::MAX_POSTS ) {
				$result['capped'] = true;
				break;
			}
			// One-off read in small chunks (keyset pagination by ID) for the preview; the data changes while the move runs, so nothing is cached.
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- The IN lists consist of placeholders only (array_fill), all values go through prepare().
			$ids = array_map(
				'intval',
				(array) $wpdb->get_col(
					$wpdb->prepare(
						"SELECT DISTINCT p.ID FROM %i p JOIN %i m ON m.post_id = p.ID AND m.meta_value <> '' AND m.meta_key IN (" . implode( ',', array_fill( 0, count( $keys ), '%s' ) ) . ") WHERE p.post_type = %s AND p.post_status NOT IN ('trash', 'auto-draft') AND p.ID > %d ORDER BY p.ID ASC LIMIT %d",
						array_merge( array( $wpdb->posts, $wpdb->postmeta ), $keys, array( AtkpMigration::PRODUCT_TYPE, $cursor, self::CHUNK ) )
					)
				)
			);
			if ( ! $ids ) {
				break;
			}
			$rows = (array) $wpdb->get_results(
				$wpdb->prepare(
					'SELECT post_id, meta_key, meta_value FROM %i WHERE post_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ') AND meta_key IN (' . implode( ',', array_fill( 0, count( $keys ), '%s' ) ) . ') ORDER BY meta_id ASC',
					array_merge( array( $wpdb->postmeta ), $ids, $keys )
				),
				ARRAY_A
			);
			// phpcs:enable
			$by_post = array();
			foreach ( $rows as $row ) {
				$by_post[ (int) $row['post_id'] ][ $row['meta_key'] ] ??= $row['meta_value'];
			}
			foreach ( $ids as $post_id ) {
				$cursor = max( $cursor, $post_id );
				$meta   = $by_post[ $post_id ] ?? array();
				++$result['checked'];
				$built = AtkpReview::build( $meta, array(), 'de' );
				$test  = ! empty( $meta['atkp_product_testrating'] ) || ! empty( $meta['atkp_product_testresult'] );
				$result['withTest']  += $test ? 1 : 0;
				$result['withPros']  += ! empty( $meta['atkp_product_pro'] ) || ! empty( $meta['atkp_product_contra'] ) ? 1 : 0;
				$result['withBadge'] += ! empty( $meta['atkp_product_predicate'] ) && '0' !== (string) $meta['atkp_product_predicate'] ? 1 : 0;
				if ( isset( $built['review']['score'] ) ) {
					++$result['importable'];
				} elseif ( $test ) {
					++$result['unclear'];
				}
			}
			if ( count( $ids ) < self::CHUNK ) {
				break;
			}
		}
		return $result;
	}

	/**
	 * Dynamische Listen (mit Shop) und wie viele davon ein gespeichertes Ergebnis haben. Nur diese Momentaufnahme lässt sich
	 * übernehmen; die Quelle (Bestseller, Suche …) lädt affilinode nicht nach.
	 *
	 * @return array{total: int, withEntries: int, entries: int, tablePresent: bool}
	 */
	public static function dynamic_lists(): array {
		global $wpdb;
		$result = array(
			'total'        => 0,
			'withEntries'  => 0,
			'entries'      => 0,
			'tablePresent' => AtkpListTable::exists(),
		);
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One-off aggregates for the preview; the numbers change while the move runs.
		$result['total'] = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(DISTINCT p.ID) FROM %i p JOIN %i m ON m.post_id = p.ID AND m.meta_key = 'atkp_list_shopid' AND m.meta_value NOT IN ('', '0') WHERE p.post_type = %s AND p.post_status NOT IN ('trash', 'auto-draft')",
				$wpdb->posts,
				$wpdb->postmeta,
				AtkpMigration::LIST_TYPE
			)
		);
		if ( $result['tablePresent'] && $result['total'] > 0 ) {
			$row = $wpdb->get_row(
				$wpdb->prepare(
					"SELECT COUNT(DISTINCT l.list_id) AS lists, COUNT(*) AS entries FROM %i l JOIN %i p ON p.ID = l.list_id AND p.post_type = %s AND p.post_status NOT IN ('trash', 'auto-draft') JOIN %i m ON m.post_id = p.ID AND m.meta_key = 'atkp_list_shopid' AND m.meta_value NOT IN ('', '0') WHERE l.list_idx >= 1",
					$wpdb->prefix . AtkpListTable::TABLE,
					$wpdb->posts,
					AtkpMigration::LIST_TYPE,
					$wpdb->postmeta
				),
				ARRAY_A
			);
			$result['withEntries'] = (int) ( $row['lists'] ?? 0 );
			$result['entries']     = (int) ( $row['entries'] ?? 0 );
		}
		// phpcs:enable
		return $result;
	}

	/**
	 * Inhalte, für die affilinode kein Gegenstück übernimmt: manuelle Angebote und Varianten der Produkte, eigene Vorlagen.
	 *
	 * @return array{manualOffers: int, variations: int, templates: int}
	 */
	public static function not_taken(): array {
		global $wpdb;
		$offer_keys = array();
		foreach ( array( 'name', 'url', 'price' ) as $field ) {
			for ( $i = 0; $i < 3; $i++ ) {
				$offer_keys[] = 'atkp_product_manualoffer_' . $field . '_' . $i;
			}
		}
		$variation_keys = array();
		for ( $i = 0; $i < 5; $i++ ) {
			$variation_keys[] = 'atkp_product_variation_name_' . $i;
		}
		$count = static function ( array $keys ) use ( $wpdb ): int {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- One-off aggregate for the preview; the IN list consists of %s placeholders only (array_fill).
			return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT m.post_id) FROM %i m JOIN %i p ON p.ID = m.post_id WHERE p.post_type = %s AND p.post_status NOT IN ('trash', 'auto-draft') AND m.meta_value <> '' AND m.meta_key IN (" . implode( ',', array_fill( 0, count( $keys ), '%s' ) ) . ')', array_merge( array( $wpdb->postmeta, $wpdb->posts, AtkpMigration::PRODUCT_TYPE ), $keys ) ) );
		};
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One-off count for the preview.
		$templates = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE post_type = %s AND post_status NOT IN ('trash', 'auto-draft')", $wpdb->posts, 'atkp_template' ) );
		return array(
			'manualOffers' => $count( $offer_keys ),
			'variations'   => $count( $variation_keys ),
			'templates'    => $templates,
		);
	}

	/**
	 * Beiträge mit Shortcodes und Blöcken des Affiliate Toolkit und wie sie übernommen werden (AtkpUsage). Liest nur
	 * Beiträge mit [atkp bzw. wp:atkp/ in kleinen Häppchen, höchstens MAX_POSTS.
	 *
	 * @return array<string, mixed> AtkpUsage::blank() plus capped.
	 */
	public static function usage(): array {
		global $wpdb;
		$total  = AtkpUsage::blank();
		$cursor = 0;
		$read   = 0;
		$capped = false;
		while ( true ) {
			if ( $read >= self::MAX_POSTS ) {
				$capped = true;
				break;
			}
			// One-off read in small chunks (keyset pagination by ID); WP_Query cannot filter post_content with LIKE.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows = (array) $wpdb->get_results(
				$wpdb->prepare(
					"SELECT ID, post_content FROM %i WHERE post_status IN ('publish', 'future', 'draft', 'pending', 'private') AND post_type NOT IN ('revision', 'nav_menu_item', 'customize_changeset') AND ID > %d AND (post_content LIKE %s OR post_content LIKE %s) ORDER BY ID ASC LIMIT %d",
					$wpdb->posts,
					$cursor,
					'%' . $wpdb->esc_like( '[atkp' ) . '%',
					'%' . $wpdb->esc_like( 'wp:atkp/' ) . '%',
					self::CHUNK
				),
				ARRAY_A
			);
			if ( ! $rows ) {
				break;
			}
			foreach ( $rows as $row ) {
				$cursor = (int) $row['ID'];
				++$read;
				$total = AtkpUsage::add( $total, (string) $row['post_content'] );
			}
			if ( count( $rows ) < self::CHUNK ) {
				break;
			}
		}
		$total           = AtkpUsage::summary( $total );
		$total['capped'] = $capped;
		return $total;
	}

	/**
	 * Texte der Vorschau und der Hinweise für migration.js (zusätzlich zu MigrationPage::i18n()).
	 *
	 * @return array<string, string>
	 */
	public static function strings(): array {
		return array(
			'newReleases'          => __( 'new releases', 'affilinode' ),
			/* translators: %d: number of products */
			'reviewsPending'       => __( '%d test ratings follow as soon as their products are available.', 'affilinode' ),
			'previewTitle'         => __( 'Preview: ratings, lists and posts', 'affilinode' ),
			/* translators: 1: products with a test rating, 2: of them takeable, 3: products with pros or cons, 4: products with a badge */
			'previewReviews'       => __( '%1$d products have a test rating of their own; %2$d of them can be taken over (clear score and scale). Pros and cons: %3$d products, badge: %4$d.', 'affilinode' ),
			/* translators: %d: number of products */
			'previewReviewsUnclear' => __( '%d have a test result without a clear score and are skipped.', 'affilinode' ),
			/* translators: 1: dynamic lists, 2: lists with a stored result, 3: entries in total */
			'previewDynamic'       => __( '%1$d dynamic lists (bestsellers, new releases, search): %2$d have a stored result with %3$d entries. affilinode takes over this result as a fixed list; it is no longer reloaded from the shop.', 'affilinode' ),
			'previewDynamicNoTable' => __( 'The stored results were not found – these lists stay empty.', 'affilinode' ),
			/* translators: 1: products with manual offers, 2: products with variations, 3: own templates */
			'previewNotTaken'      => __( 'Not taken over (no equivalent): %1$d products with manual offers, %2$d with variations, %3$d own templates.', 'affilinode' ),
			/* translators: %d: number of widgets */
			'previewWidgets'       => __( '%d Affiliate Toolkit widgets in sidebars keep showing the data from affilinode.', 'affilinode' ),
			/* translators: 1: posts, 2: [atkp_product], 3: [atkp_list], 4: [atkp], 5: product blocks, 6: list blocks */
			'previewUsage'         => __( '%1$d posts use Affiliate Toolkit shortcodes or blocks: [atkp_product] %2$d, [atkp_list] %3$d, [atkp] %4$d, product blocks %5$d, list blocks %6$d.', 'affilinode' ),
			/* translators: %d: number of posts */
			'previewLost'          => __( '%d posts use options without an equivalent (editors see a note at that place, the rest is shown):', 'affilinode' ),
			'previewTemplates'     => __( 'Unknown or own templates are shown as the standard box or grid:', 'affilinode' ),
			'previewIgnored'       => __( 'Design options without effect on the content (ignored):', 'affilinode' ),
			'reviewList'           => __( 'snapshot of a dynamic list – no longer reloads from the shop, please review', 'affilinode' ),
			/* translators: 1: taken over, 2: skipped */
			'noteReviewsResult'    => __( 'Test ratings: %1$d taken over, %2$d skipped (the product already has one)', 'affilinode' ),
			/* translators: 1: taken over, 2: skipped */
			'noteProConsResult'    => __( 'Pros, cons and badge: %1$d products taken over, %2$d skipped (already present)', 'affilinode' ),
			/* translators: %d: number of products */
			'note.reviewRatingMissing' => __( '%d products have a test result without a score – no rating taken over.', 'affilinode' ),
			/* translators: %d: number of products */
			'note.reviewRatingUnclear' => __( '%d scores could not be assigned to a scale clearly and were skipped.', 'affilinode' ),
			/* translators: %d: number of products */
			'note.reviewScaleAssumed' => __( '%d scores were taken over as school grades (the scale was not stated).', 'affilinode' ),
			/* translators: %d: number of products */
			'note.reviewLevelDiffers' => __( '%d scores differ from the stored test result (1–5); the score was taken over.', 'affilinode' ),
			/* translators: %d: number of products */
			'note.reviewTextLong'  => __( '%d review texts are longer than 1,000 characters and were not taken over as the conclusion.', 'affilinode' ),
			/* translators: %d: number of products */
			'note.reviewOnlyText'  => __( '%d review texts without a score were not taken over.', 'affilinode' ),
			/* translators: %d: number of products */
			'note.linesCut'        => __( '%d products have more than 10 pros or cons or very long lines; they were shortened.', 'affilinode' ),
			/* translators: %d: number of lists */
			'note.listsDynamic'    => __( '%d dynamic lists were taken over as a snapshot and no longer reload from the shop.', 'affilinode' ),
			/* translators: %d: number of lists */
			'note.listsEmpty'      => __( '%d dynamic lists had no stored result and are empty.', 'affilinode' ),
			/* translators: %d: number of lists */
			'note.listsCut'        => __( '%d lists have more entries than can be taken over; the first ones were taken over.', 'affilinode' ),
			/* translators: %d: number of lists */
			'note.listsMissing'    => __( '%d lists contain entries that no longer exist or have no ASIN; they were skipped.', 'affilinode' ),
			'attr.randomsort'      => __( 'random order', 'affilinode' ),
			'attr.itemsperpage'    => __( 'pagination', 'affilinode' ),
			'attr.filter'          => __( 'filter', 'affilinode' ),
			'attr.parseparams'     => __( 'filter from the address', 'affilinode' ),
			'attr.keyword'         => __( 'list from a keyword', 'affilinode' ),
			'attr.field'           => __( 'field without equivalent', 'affilinode' ),
			'attr.elementcss'      => __( 'CSS class of the element', 'affilinode' ),
			'attr.containercss'    => __( 'CSS class of the container', 'affilinode' ),
			'attr.buttontype'      => __( 'button type', 'affilinode' ),
			'attr.hidedisclaimer'  => __( 'hide disclaimer', 'affilinode' ),
			'attr.offerstemplate'  => __( 'offers template', 'affilinode' ),
			'attr.imagetemplate'   => __( 'image template', 'affilinode' ),
			'attr.ajax_mode'       => __( 'loading mode', 'affilinode' ),
			'attr.shopid'          => __( 'shop', 'affilinode' ),
		);
	}

	/**
	 * Anzahl der Widgets des Affiliate Toolkit in den Seitenleisten dieser Unterseite (Option widget_atkp_widget).
	 */
	public static function widgets(): int {
		$option = get_option( 'widget_' . Atkp::WIDGET_ID_BASE, array() );
		return is_array( $option ) ? count( array_filter( array_keys( $option ), 'is_int' ) ) : 0;
	}
}
