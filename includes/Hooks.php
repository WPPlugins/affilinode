<?php
/**
 * Eigene Action- und Filter-Hooks mit dem Präfix `affilinode_`.
 *
 * Bis Version 0.29 hießen die Hooks `affiliate_central_…`. Callbacks, die Dritte (Theme, eigenes Plugin) noch
 * unter dem alten Namen registriert haben, laufen weiter – WordPress meldet sie über `apply_filters_deprecated()`
 * bzw. `do_action_deprecated()` als veraltet (nur mit WP_DEBUG sichtbar). Mit Version 1.0 fallen die alten Namen weg
 * (#147, siehe LEGACY.md); Legacy::hooks_in_use() meldet vorher im Admin, welche alten Namen noch belegt sind.
 *
 * Ohne WordPress-Funktionen (bin/preview.php, Tests) wird der Wert unverändert zurückgegeben.
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

final class Hooks {

	/** Version, seit der die alten Hook-Namen veraltet sind. */
	public const SINCE = '0.30.0';

	/** Präfix der alten Hook-Namen (bis 0.29). Entfällt mit Version 1.0 (Legacy::REMOVAL). */
	public const LEGACY_PREFIX = 'affiliate_central_';

	/** Zusatz der Deprecation-Meldung (englisch wie die Meldungen von WordPress selbst). */
	public const MESSAGE = 'The old affiliate-central names will be removed in affilinode 1.0.';

	/**
	 * Alle Hook-Namen ohne Präfix, die das Plugin über filter()/action() auslöst – für die Nutzungs-Erkennung der
	 * alten Namen (Legacy::hooks_in_use()). bin/legacy-test.php prüft, dass die Liste zu den Aufrufen passt.
	 */
	public const NAMES = array(
		'aawp_active',
		'aawp_shortcode',
		'aawp_table_asins',
		'affiliatetheme_active',
		'affiliatetheme_identifier',
		'affiliatetheme_shortcode',
		'amalinks_active',
		'amalinks_shortcode',
		'asa_active',
		'asa_shortcode',
		'atkp_batch_size',
		'atkp_blog_scoped',
		'atkp_identifier',
		'atkp_list_source',
		'atkp_migration_payload',
		'atkp_post_types',
		'atkp_shortcode',
		'atkp_template_map',
		'atkp_toolkit_active',
		'atkp_with_content',
		'autolink_active',
		'autolink_category_url',
		'badge_type',
		'banner_consent',
		'client_ip',
		'disclosure_hosts',
		'disclosure_site_notice',
		'faq_items',
		'go_link',
		'hub_categories',
		'is_amp',
		'lasso_active',
		'lasso_record',
		'lasso_shortcode',
		'matomo_detected',
		'migration_meta_keys',
		'migration_request_batch',
		'offer_url',
		'page_cache_interval',
		'page_cache_layers',
		'page_locale',
		'plan_allows',
		'price_alerts',
		'product_data',
		'public_routes',
		'purge_site',
		'purge_urls',
		'query_budget',
		'render_rate_limit',
		'reporting_capability',
		'seo_plugin',
		'short_cache_ttl',
		'stock_alerts',
		'template_path',
		'track_clicks',
		'webhook',
	);

	/**
	 * Filter `affilinode_{$name}` anwenden (vorher den veralteten `affiliate_central_{$name}`).
	 *
	 * @param string $name  Hook-Name ohne Präfix, z. B. `template_path`.
	 * @param mixed  $value Zu filternder Wert.
	 * @param mixed  ...$args Weitere Argumente.
	 * @return mixed
	 */
	public static function filter( string $name, $value, ...$args ) {
		if ( function_exists( 'apply_filters_deprecated' ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Old hook name (up to 0.29), kept as deprecated alias for existing callbacks until 1.0.
			$value = apply_filters_deprecated( self::LEGACY_PREFIX . $name, array_merge( array( $value ), $args ), self::SINCE, 'affilinode_' . $name, self::MESSAGE );
		}
		return function_exists( 'apply_filters' ) ? apply_filters( 'affilinode_' . $name, $value, ...$args ) : $value;
	}

	/**
	 * Action `affilinode_{$name}` auslösen (vorher den veralteten `affiliate_central_{$name}`).
	 *
	 * @param string $name Hook-Name ohne Präfix, z. B. `webhook`.
	 * @param mixed  ...$args Argumente.
	 */
	public static function action( string $name, ...$args ): void {
		if ( function_exists( 'do_action_deprecated' ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Old hook name (up to 0.29), kept as deprecated alias for existing callbacks until 1.0.
			do_action_deprecated( self::LEGACY_PREFIX . $name, $args, self::SINCE, 'affilinode_' . $name, self::MESSAGE );
		}
		if ( function_exists( 'do_action' ) ) {
			do_action( 'affilinode_' . $name, ...$args );
		}
	}
}
