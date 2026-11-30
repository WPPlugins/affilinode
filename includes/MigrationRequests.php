<?php
/**
 * Shared, WordPress-free helpers for migrations that go through product requests (AAWP, AffiliateTheme).
 *
 * Why product requests and not POST /v1/migration/atkp: that endpoint is specific to the Affiliate Toolkit. It stores
 * legacy mappings under the ATKP post ID ("atkp:<Blog-ID>:<Post-ID>"), validates ATKP slots/shops and lists, and
 * its status endpoint only knows ATKP mappings. Sending AAWP ASINs or AffiliateTheme post IDs there would
 * collide with real ATKP IDs. AAWP and AffiliateTheme don't need a server-side legacy mapping anyway: their
 * shortcodes are resolved locally to asin:/gtin: identifiers (Aawp.php, AffiliateTheme.php). The transfer only has to
 * make sure the catalog knows these products – exactly what POST /v1/product-requests does (same as Produkt-Import).
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class MigrationRequests {

	/** Product requests per AJAX call (each is one HTTP call to the API). */
	public const BATCH_SIZE = 20;

	/** Remembered identifiers per site (dedupe across batches); older ones fall out first. */
	public const SEEN_MAX = 20000;

	/**
	 * Strict ASIN check: B0… (10 characters) or ISBN-10 (books use their ISBN-10 as ASIN).
	 */
	public static function is_asin( string $value ): bool {
		return 1 === preg_match( '/^(?:B0[0-9A-Z]{8}|\d{9}[\dX])$/', $value );
	}

	/** GTIN-8/12/13/14 (digits only). The server checks the check digit. */
	public static function is_gtin( string $value ): bool {
		return 1 === preg_match( '/^(?:\d{8}|\d{12,14})$/', $value );
	}

	/**
	 * ASINs from a comma/space separated attribute value, uppercase, unique, in order.
	 *
	 * @return string[]
	 */
	public static function asin_list( string $raw, int $max = 100 ): array {
		$out = array();
		foreach ( preg_split( '/[\s,;|]+/', strtoupper( $raw ), -1, PREG_SPLIT_NO_EMPTY ) ?: array() as $token ) {
			$token = trim( $token, " \t\"'" );
			if ( self::is_asin( $token ) ) {
				$out[ $token ] = true;
			}
		}
		// Numerische Schlüssel (ISBN-10) werden in PHP zu int – zurück in Zeichenketten
		return array_slice( array_map( 'strval', array_keys( $out ) ), 0, $max );
	}

	/**
	 * Input object for POST /v1/product-requests from an identifier "asin:…", "gtin:…" or "query:…".
	 *
	 * @return array<string, string>
	 */
	public static function input( string $identifier ): array {
		[ $type, $value ] = array_pad( explode( ':', $identifier, 2 ), 2, '' );
		$value            = trim( $value );
		return match ( $type ) {
			'asin'  => self::is_asin( strtoupper( $value ) ) ? array( 'asin' => strtoupper( $value ) ) : array(),
			'gtin'  => self::is_gtin( $value ) ? array( 'gtin' => $value ) : array(),
			'query' => self::length( $value ) >= 2 ? array( 'query' => self::truncate( $value, 200 ) ) : array(),
			default => array(),
		};
	}

	/**
	 * Idempotency key: same site + source + identifier → same request on the server (no second quota hit when a
	 * batch is repeated). The hash keeps the key short and reveals nothing about the content.
	 */
	public static function idempotency_key( string $site, string $source, string $identifier ): string {
		return 'wp-mig-' . substr( md5( $site . '|' . $source . '|' . $identifier ), 0, 24 );
	}

	/**
	 * Request status → bucket of the migration summary (same buckets as the ATKP migration, so the admin page can
	 * show both the same way): completed → mapped, still running → pending, choice needed → conflict, rest → unmapped.
	 */
	public static function bucket( string $status ): string {
		return match ( $status ) {
			'completed'                       => 'mapped',
			'queued', 'searching', 'selecting' => 'pending',
			'needs_selection'                 => 'conflict',
			default                           => 'unmapped',
		};
	}

	/**
	 * Entry for the log of the admin page (same shape as the items of the ATKP migration response).
	 *
	 * @param array<string, mixed> $response productRequestResponse.
	 * @return array<string, mixed>
	 */
	public static function item( string $identifier, string $title, array $response ): array {
		$status = (string) ( $response['status'] ?? 'failed' );
		return array(
			'kind'      => 'product',
			'legacyId'  => $identifier,
			'title'     => '' !== $title ? $title : null,
			'status'    => self::bucket( $status ),
			'reason'    => 'completed' === $status ? null : 'request_' . ( 'needs_selection' === $status ? 'open_selection' : $status ),
			'notes'     => array(),
			'productId' => isset( $response['productId'] ) && is_string( $response['productId'] ) ? $response['productId'] : null,
		);
	}

	/**
	 * Unseen identifiers (in order) and the updated "seen" list (newest last, capped).
	 *
	 * @param string[] $identifiers Candidates.
	 * @param string[] $seen        Already requested.
	 * @return array{0: string[], 1: string[]}
	 */
	public static function unseen( array $identifiers, array $seen ): array {
		$known = array_flip( $seen );
		$new   = array();
		foreach ( $identifiers as $identifier ) {
			if ( '' === $identifier || isset( $known[ $identifier ] ) ) {
				continue;
			}
			$known[ $identifier ] = true;
			$new[]                = $identifier;
		}
		$seen = array_merge( $seen, $new );
		if ( count( $seen ) > self::SEEN_MAX ) {
			$seen = array_slice( $seen, -self::SEEN_MAX );
		}
		return array( $new, $seen );
	}

	private static function length( string $text ): int {
		return function_exists( 'mb_strlen' ) ? mb_strlen( $text ) : strlen( $text );
	}

	private static function truncate( string $text, int $max ): string {
		return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, $max ) : substr( $text, 0, $max );
	}
}
