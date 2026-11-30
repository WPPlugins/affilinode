<?php
/**
 * Address of the affilinode API.
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

/**
 * The plugin always talks to the affilinode API at this fixed address. It is intentionally not configurable
 * (no setting, option or filter): every site connects to the same service and only enters its API key.
 */
final class Upstream {

	public const API_URL = 'https://api.affilinode.com';

	public static function url(): string {
		return self::API_URL;
	}
}
