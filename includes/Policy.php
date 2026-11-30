<?php
/**
 * Rules of the partner programmes the site has to follow.
 *
 * @package AffiliateCentral
 */

namespace AffiliateCentral;

defined( 'ABSPATH' ) || exit;

/**
 * Amazon Associates Program Policies 6(y): "Unless otherwise agreed by Amazon, your Site must not have price
 * tracking and/or price alerting functionality." As soon as the affilinode account uses an Amazon shop, the API
 * reports it (GET /v1/me → policies.amazonAssociate) and the plugin switches off price history, price alerts, the
 * deal feed/deal lists and price signals – unless the admin confirms a written exception from Amazon.
 */
final class Policy {

	/** Single wp-cron event: ask the API for policies and plan features (#audit P2). */
	public const REFRESH_HOOK = 'affilinode_policy_refresh';

	private const TRANSIENT = 'affilinode_policies';
	private const OPTION    = 'affilinode_policies_last';

	private const TRANSIENT_PLAN = 'affilinode_plan_features';
	private const OPTION_PLAN    = 'affilinode_plan_features_last';

	/** Shops with out-of-date prices from the last GET /v1/me (#125). */
	private const OPTION_STALE = 'affilinode_stale_shops';

	/**
	 * Shops whose prices are out of date (#125): feed stuck for 48 hours or at least 20 % of the offers older than
	 * 24 hours – as reported by the API with the policies (at most every 12 hours).
	 *
	 * @return array<int, array{name: string, type: string, offers: int, stale: int, newestCheck: string, stuck: bool}>
	 */
	public static function stale_shops(): array {
		if ( '' === Settings::api_key() ) {
			return array();
		}
		self::policies(); // refreshes the cache when it has expired
		$stored = get_option( self::OPTION_STALE, array() );
		return is_array( $stored ) ? self::stale_from( $stored ) : array();
	}

	/**
	 * @param mixed $raw staleShops from GET /v1/me.
	 * @return array<int, array{name: string, type: string, offers: int, stale: int, newestCheck: string, stuck: bool}>
	 */
	public static function stale_from( $raw ): array {
		$out = array();
		foreach ( is_array( $raw ) ? $raw : array() as $shop ) {
			if ( ! is_array( $shop ) || '' === trim( (string) ( $shop['name'] ?? '' ) ) ) {
				continue;
			}
			$out[] = array(
				'name'        => trim( (string) $shop['name'] ),
				'type'        => (string) ( $shop['type'] ?? '' ),
				'offers'      => max( 0, (int) ( $shop['offers'] ?? 0 ) ),
				'stale'       => max( 0, (int) ( $shop['stale'] ?? 0 ) ),
				'newestCheck' => (string) ( $shop['newestCheck'] ?? '' ),
				'stuck'       => ! empty( $shop['stuck'] ),
			);
		}
		return array_slice( $out, 0, 10 );
	}

	/** Notice for the settings page (#125): which shops have out-of-date prices; '' if none. */
	public static function stale_message( array $shops ): string {
		if ( ! $shops ) {
			return '';
		}
		$parts = array();
		foreach ( $shops as $shop ) {
			$parts[] = $shop['stuck']
				/* translators: %s: shop name */
				? sprintf( __( '%s (no price updated for more than 48 hours)', 'affilinode' ), $shop['name'] )
				/* translators: 1: shop name, 2: number of out-of-date prices, 3: number of offers */
				: sprintf( __( '%1$s (%2$d of %3$d prices older than 24 hours)', 'affilinode' ), $shop['name'], $shop['stale'], $shop['offers'] );
		}
		/* translators: %s: list of shops */
		return sprintf( __( 'affilinode: prices of these shops are out of date – boxes hide them and show “Check current price” instead: %s. Please check the feed or access data in the affilinode dashboard (Partner programs → Status).', 'affilinode' ), implode( ', ', $parts ) );
	}

	public static function amazon_restricted(): bool {
		if ( Settings::get( 'amazon_exception' ) ) {
			return false;
		}
		return ! empty( self::policies()['amazonAssociate'] );
	}

	/**
	 * Show the small “Made with affilinode” link below the boxes (#168)? Never forced (Plugin Guideline 10), on every plan.
	 *
	 * The choice saved in the plugin settings (Layout → “Show the Made with affilinode link”) wins in both directions.
	 * Without a saved choice, the dashboard switch of the site decides (GET /v1/me → poweredBy) – but only when it is a
	 * real choice: the plan requirement of the free plan (which applies to the embed script only) is ignored here.
	 * Default: off. Without API key and without saved choice (demo mode): off.
	 */
	public static function powered_by(): bool {
		$choice = self::powered_by_choice( Settings::get( 'powered_by' ) );
		if ( '' === Settings::api_key() ) {
			return '1' === $choice;
		}
		return self::powered_by_for( $choice, ! empty( self::policies()['poweredBy'] ), self::powered_by_required() );
	}

	/**
	 * Normalise the stored setting to '' (not chosen), '1' (on) or '0' (off). Older versions stored a boolean: true
	 * stays on, false/unset counts as not chosen (then the dashboard decides, default off).
	 *
	 * @param mixed $value Stored value.
	 */
	public static function powered_by_choice( $value ): string {
		if ( true === $value || 1 === $value || '1' === $value ) {
			return '1';
		}
		return '0' === $value ? '0' : '';
	}

	/**
	 * Decision of powered_by() as a pure function (testable).
	 *
	 * @param string $choice   Plugin setting, see powered_by_choice(): '' = not chosen, '1' on, '0' off.
	 * @param bool   $server   poweredBy from GET /v1/me: plan without hide_powered_by or switched on in the dashboard.
	 * @param bool   $required Plan without hide_powered_by (free plan) – there $server is true without any choice.
	 */
	public static function powered_by_for( string $choice, bool $server, bool $required ): bool {
		if ( '' !== $choice ) {
			return '1' === $choice;
		}
		return $server && ! $required;
	}

	/**
	 * Does the plan require the link (free plan Basis: GET /v1/me → planFeatures without hide_powered_by)? No API key,
	 * no plan or no known state: no.
	 */
	public static function powered_by_required(): bool {
		if ( '' === Settings::api_key() ) {
			return false;
		}
		$features = self::plan_features();
		return null !== $features && ! in_array( 'hide_powered_by', $features, true );
	}

	/**
	 * Forget the cached state so the next request asks the API again – after “Test connection”, so a changed plan or
	 * dashboard setting applies right away instead of after up to 12 hours.
	 */
	public static function forget(): void {
		delete_transient( self::TRANSIENT );
		delete_transient( self::TRANSIENT_PLAN );
	}

	/**
	 * Policies as reported by the API, cached for 12 hours. If the API cannot be reached, the last known state
	 * applies (fail safe: once restricted, stays restricted until the API says otherwise).
	 *
	 * @return array<string, mixed>
	 */
	public static function policies(): array {
		$cached = get_transient( self::TRANSIENT );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		if ( Compat::slow_allowed() ) {
			return self::fetch()['policies'];
		}
		// A visitor never waits for the API: serve the last known state (nothing known yet: no restriction) and refresh in the background.
		self::schedule_refresh();
		$last = get_option( self::OPTION, array() );
		return is_array( $last ) ? $last : array();
	}

	/**
	 * Refresh in the background (wp-cron single event, once): GET /v1/me with the 3 s timeout runs there, not in a
	 * visitor's request.
	 */
	public static function schedule_refresh(): void {
		if ( '' === Settings::api_key() || ! function_exists( 'wp_schedule_single_event' ) ) {
			return;
		}
		if ( ! wp_next_scheduled( self::REFRESH_HOOK ) ) {
			wp_schedule_single_event( time() + 5, self::REFRESH_HOOK );
		}
	}

	public static function register_hooks(): void {
		add_action( self::REFRESH_HOOK, array( self::class, 'refresh_cron' ) );
	}

	/** Cron: ask the API once and store policies and plan features (transients and last known state). */
	public static function refresh_cron(): void {
		self::fetch();
	}

	/**
	 * Does the affilinode plan include this feature (GET /v1/me → planFeatures: high_ticket, migration, …)?
	 * No API key (demo mode), no plan or API unreachable without a known state: allowed – the API enforces the
	 * plan itself, this only replaces a failing box with a clear note.
	 */
	public static function plan_allows( string $feature ): bool {
		$features = self::plan_features();
		return (bool) Hooks::filter( 'plan_allows', null === $features || in_array( $feature, $features, true ), $feature );
	}

	/** @return string[]|null null = no limits */
	public static function plan_features(): ?array {
		$cached = get_transient( self::TRANSIENT_PLAN );
		if ( is_array( $cached ) && array_key_exists( 'features', $cached ) ) {
			return is_array( $cached['features'] ) ? $cached['features'] : null;
		}
		if ( Compat::slow_allowed() ) {
			return self::fetch()['features'];
		}
		self::schedule_refresh();
		$last = get_option( self::OPTION_PLAN, array() );
		return is_array( $last ) && is_array( $last['features'] ?? null ) ? $last['features'] : null;
	}

	/** Shown to editors instead of a box the plan does not include; visitors see nothing. */
	public static function plan_notice( string $feature ): string {
		if ( ! current_user_can( 'edit_posts' ) ) {
			return '';
		}
		return '<p class="acp-policy-notice"><em>' . esc_html( self::plan_message( $feature ) ) . '</em></p>';
	}

	public static function plan_message( string $feature ): string {
		$names = array(
			'high_ticket' => __( 'Device + plans and comparison calculators', 'affilinode' ),
			'migration'   => __( 'Moving over from AAWP, AffiliateTheme and Affiliate Toolkit', 'affilinode' ),
			'contextual_ads' => __( 'Related to this article', 'affilinode' ),
			'banners'     => __( 'Ad banners from partner programs', 'affilinode' ),
			'bio_pages'   => __( 'Shop my look', 'affilinode' ),
		);
		/* translators: %s: name of the feature, e.g. "Device + plans and comparison calculators" */
		return sprintf( __( 'affilinode: “%s” is not included in your plan. You can upgrade under Billing in the affilinode dashboard.', 'affilinode' ), $names[ $feature ] ?? $feature );
	}

	/**
	 * One GET /v1/me for policies and plan features, cached for 12 hours (1 hour after an error). If the API cannot
	 * be reached, the last known state applies.
	 *
	 * @return array{policies: array<string, mixed>, features: string[]|null}
	 */
	private static function fetch(): array {
		$key = Settings::api_key();
		if ( '' === $key ) {
			return array(
				'policies' => array(),
				'features' => null,
			);
		}
		$result   = ( new Client( $key ) )->me();
		$ok       = $result['ok'];
		$policies = $ok && is_array( $result['data']['policies'] ?? null )
			? $result['data']['policies']
			: (array) get_option( self::OPTION, array() );
		if ( $ok ) {
			// Link „Made with affilinode“ (#168): decided by the server, kept with the policies (last known state applies)
			$policies['poweredBy'] = ! empty( $result['data']['poweredBy'] );
			$features = is_array( $result['data']['planFeatures'] ?? null )
				? array_values( array_map( 'strval', $result['data']['planFeatures'] ) )
				: null;
			// Autoload: the last known state is read on every request while the transients are being refreshed
			update_option( self::OPTION, $policies, true );
			update_option( self::OPTION_PLAN, array( 'features' => $features ), true );
			// Shops with out-of-date prices (#125) for the notice in the WordPress admin
			update_option( self::OPTION_STALE, self::stale_from( $result['data']['staleShops'] ?? array() ), false );
		} else {
			$last     = get_option( self::OPTION_PLAN, array() );
			$features = is_array( $last ) && is_array( $last['features'] ?? null ) ? $last['features'] : null;
		}
		$ttl = $ok ? 12 * HOUR_IN_SECONDS : HOUR_IN_SECONDS;
		set_transient( self::TRANSIENT, $policies, $ttl );
		set_transient( self::TRANSIENT_PLAN, array( 'features' => $features ), $ttl );
		return array(
			'policies' => $policies,
			'features' => $features,
		);
	}

	/** Shown to editors instead of a switched-off box; visitors see nothing. */
	public static function editor_notice(): string {
		if ( ! current_user_can( 'edit_posts' ) ) {
			return '';
		}
		return '<p class="acp-policy-notice"><em>' . esc_html__( 'affilinode: price history, price alerts and deals are switched off – the Amazon Associates Program does not allow them on websites with Amazon links (policy 6(y)). If Amazon has granted a written exception, you can change this in the settings.', 'affilinode' ) . '</em></p>';
	}
}
