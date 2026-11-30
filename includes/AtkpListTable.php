<?php
/**
 * Migration vom Affiliate Toolkit: Inhalt der Listen aus der Tabelle {Präfix}atkp_lists.
 *
 * Das Affiliate Toolkit legt das Ergebnis jeder Liste dort ab (eine Zeile je Eintrag, Spalten list_id, list_idx,
 * product_id, shop_id, asin …): bei dynamischen Listen (Bestseller, Neuerscheinungen, Suche) die vom Shop gelieferten
 * Produkte, bei manuellen Listen die Produkt-Beiträge. Die Post-Meta der Liste enthält das Ergebnis dynamischer Listen
 * nicht. Gelesen werden nur die Spalten aus COLUMNS, mit Prepared Statements und dem Tabellenpräfix der gerade
 * gewählten Unterseite ($wpdb->prefix).
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class AtkpListTable {

	/** Name der Tabelle ohne Präfix. */
	public const TABLE = 'atkp_lists';

	/** Einzige gelesene Spalten (id nur zum seitenweisen Lesen). */
	public const COLUMNS = array( 'id', 'list_id', 'list_idx', 'product_id', 'shop_id', 'asin' );

	/** Höchstens so viele Zeilen je Liste (das Affiliate Toolkit speichert bis zu 1000 Einträge). */
	public const MAX_ROWS = 1000;

	/** Höchstens so viele Zeilen in einer Abfrage (Speicher). */
	private const CHUNK = 20000;

	/** Gibt es die Tabelle auf der aktuellen Unterseite? */
	public static function exists(): bool {
		global $wpdb;
		if ( ! isset( $wpdb ) ) {
			return false;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- One-off existence check of the table of the plugin being migrated from.
		return (string) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . self::TABLE ) ) ) === $wpdb->prefix . self::TABLE;
	}

	/**
	 * Einträge der Listen in Listenreihenfolge.
	 *
	 * @param int[] $list_ids Post-IDs der Listen.
	 * @return array<int, array<int, array{idx: int, product_id: int, shop_id: int, asin: string}>|null> Liste → Einträge; null = es gibt die Tabelle nicht (nichts gelesen)
	 */
	public static function rows( array $list_ids ): array {
		global $wpdb;
		$list_ids = array_values( array_unique( array_filter( array_map( 'absint', $list_ids ) ) ) );
		if ( ! $list_ids || ! self::exists() ) {
			return array_fill_keys( $list_ids, null );
		}
		$out = array_fill_keys( $list_ids, array() );
		$table = $wpdb->prefix . self::TABLE;
		$last  = 0;
		do {
			// One-off migration read in chunks (keyset by list and position); the table changes while the plugin being migrated from still runs, so nothing is cached.
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- The IN list consists of %d placeholders only (array_fill), all values go through prepare().
			$rows = (array) $wpdb->get_results(
				$wpdb->prepare(
					'SELECT id, list_id, list_idx, product_id, shop_id, asin FROM %i WHERE list_id IN (' . implode( ',', array_fill( 0, count( $list_ids ), '%d' ) ) . ') AND id > %d ORDER BY id ASC LIMIT %d',
					array_merge( array( $table ), $list_ids, array( $last, self::CHUNK ) )
				),
				ARRAY_A
			);
			// phpcs:enable
			foreach ( $rows as $row ) {
				$list_id = (int) $row['list_id'];
				if ( count( $out[ $list_id ] ?? array() ) < self::MAX_ROWS + 1 ) {
					$out[ $list_id ][] = array(
						'idx'        => (int) $row['list_idx'],
						'product_id' => (int) $row['product_id'],
						'shop_id'    => (int) $row['shop_id'],
						'asin'       => (string) $row['asin'],
					);
				}
			}
			$last = $rows ? (int) end( $rows )['id'] : 0;
		} while ( count( $rows ) >= self::CHUNK && $last > 0 );
		// Listenreihenfolge (list_idx; bei gleichem Wert bleibt die Reihenfolge der Zeilen, PHP sortiert stabil)
		foreach ( $out as $list_id => $entries ) {
			usort( $entries, static fn( array $a, array $b ): int => $a['idx'] <=> $b['idx'] );
			$out[ $list_id ] = $entries;
		}
		return $out;
	}

	/**
	 * Welche dieser Produkt-Beiträge gibt es als atkp_product in Veröffentlicht oder Entwurf? (Beiträge im Papierkorb
	 * und gelöschte Beiträge werden vom Affiliate Toolkit in Listen nicht angezeigt und nicht übertragen.)
	 *
	 * @param int[] $post_ids Post-IDs.
	 * @return array<int, true> Post-ID → true
	 */
	public static function existing_products( array $post_ids ): array {
		global $wpdb;
		$post_ids = array_values( array_unique( array_filter( array_map( 'absint', $post_ids ) ) ) );
		$found    = array();
		foreach ( array_chunk( $post_ids, 500 ) as $chunk ) {
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared -- One-off read; the IN list consists of %d placeholders only.
			$rows = (array) $wpdb->get_col(
				$wpdb->prepare(
					"SELECT ID FROM %i WHERE post_type = %s AND post_status IN ('publish', 'draft') AND ID IN (" . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ')',
					array_merge( array( $wpdb->posts, AtkpMigration::PRODUCT_TYPE ), $chunk )
				)
			);
			// phpcs:enable
			foreach ( $rows as $id ) {
				$found[ (int) $id ] = true;
			}
		}
		return $found;
	}
}
