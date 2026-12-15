<?php
/**
 * Client for the Collaborator.pro API v2 (https://collaborator.pro/api/v2/docs).
 *
 * Reads (GET) keep the deals table in sync. The only write is POST /deal/action-owner, sent
 * from DKNM_COLLAB_Actions after an admin confirms it (never from cron or in bulk).
 * Rate limits (100 reads and 20 writes per minute per key) are respected: a 429 sets a back-off
 * transient from Retry-After (separate for reads and writes), and the last quota headers are kept.
 *
 * @package DK_Campaigns_For_Collaborator
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Collaborator.pro API v2 client: key handling, rate limits, requests and normalizing.
 */
class DKNM_COLLAB_API {

	const BASE      = 'https://collaborator.pro/api/v2/public';
	const CACHE     = 'dknm_collab_deals';        // Pre-1.1.0 prefix; see flush_cache().
	const STALE     = 'dknm_collab_deals_stale';  // Pre-1.1.0 prefix; see flush_cache().
	const LOCK      = 'dknm_collab_refresh_lock'; // Manual refresh throttle.
	const BACKOFF   = 'dknm_collab_backoff';      // Set from Retry-After on 429.
	const CAPS      = 'dknm_collab_caps';         // Cached /me/capabilities.
	const RATE      = 'dknm_collab_rate';         // Last seen read quota headers (option).
	const RATE_W    = 'dknm_collab_rate_write';   // Last seen write quota headers (option).
	const BACKOFF_W = 'dknm_collab_write_backoff'; // Set from Retry-After on a write 429.
	const REASONS   = 'dknm_collab_reject_reasons'; // Cached /dictionary/deal-reject-reasons.
	const THROTTLE  = 60;
	const LANGUAGE  = 'en';                 // Status labels stay stable (Posted, Pending approval, …).
	const DEAL_URL  = 'https://collaborator.pro/deal/default/show-info-article?id=';

	/**
	 * Statuses whose full article details are kept (open requests). Final statuses keep only the summary.
	 *
	 * @return string[]
	 */
	public static function open_statuses() {
		return (array) dknm_collab_apply_filters( 'dknm_collab_open_statuses', array( 'Pending approval', 'In arbitration', 'New', 'New request', 'In progress', 'Awaiting publication' ) );
	}

	/**
	 * Whether the API key comes from a wp-config.php constant.
	 *
	 * @return bool
	 */
	public static function key_from_constant() {
		if ( defined( 'DKNM_COLLAB_API_KEY' ) && '' !== (string) DKNM_COLLAB_API_KEY ) {
			return true;
		}
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Legacy constant from MTZ Collaborator Dashboard.
		return defined( 'MTZ_COLLABORATOR_API_KEY' ) && '' !== (string) MTZ_COLLABORATOR_API_KEY;
	}

	/**
	 * The API key: the wp-config.php constant if defined, otherwise the saved option.
	 *
	 * @return string Never print this.
	 */
	private static function key() {
		if ( defined( 'DKNM_COLLAB_API_KEY' ) && '' !== (string) DKNM_COLLAB_API_KEY ) {
			return (string) DKNM_COLLAB_API_KEY;
		}
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Legacy constant from MTZ Collaborator Dashboard.
		if ( defined( 'MTZ_COLLABORATOR_API_KEY' ) && '' !== (string) MTZ_COLLABORATOR_API_KEY ) {
			return (string) MTZ_COLLABORATOR_API_KEY;
		}
		return (string) get_option( 'dknm_collab_api_key', '' );
	}

	/**
	 * Whether an API key is configured.
	 *
	 * @return bool
	 */
	public static function has_key() {
		return '' !== self::key();
	}

	/**
	 * Short hash of the API key, used to tie cached data to one key.
	 *
	 * @return string
	 */
	public static function key_hash() {
		return substr( md5( self::key() ), 0, 12 );
	}

	/**
	 * Per-site, per-key cache name (the key identifies the account).
	 *
	 * @param string $prefix Transient name prefix.
	 * @return string
	 */
	public static function cache_key( $prefix ) {
		return $prefix . '_' . get_current_blog_id() . '_' . self::key_hash();
	}

	/**
	 * Remove old deal transients and the cached capabilities.
	 */
	public static function flush_cache() {
		delete_transient( self::cache_key( self::CACHE ) );
		delete_transient( self::cache_key( self::STALE ) );
		delete_transient( self::CACHE );
		delete_transient( self::STALE );
		delete_transient( self::CAPS );
		delete_transient( self::BACKOFF );
		delete_transient( self::REASONS );
	}

	/**
	 * A manual refresh is allowed for anyone who can see the data, once every THROTTLE seconds per site.
	 *
	 * @return bool
	 */
	public static function can_force() {
		return current_user_can( dknm_collab_capability() ) && false === get_transient( self::LOCK );
	}

	/**
	 * Fallback zone for timestamps without an offset (v2 sends ISO 8601 with an offset).
	 *
	 * @return DateTimeZone
	 */
	public static function api_timezone() {
		try {
			return new DateTimeZone( (string) dknm_collab_apply_filters( 'dknm_collab_api_timezone', 'UTC' ) );
		} catch ( Exception $e ) {
			return new DateTimeZone( 'UTC' );
		}
	}

	/**
	 * Remember the result of the latest API call for the settings screen.
	 *
	 * @param bool   $ok Whether the call succeeded.
	 * @param string $message Error message, or an empty string.
	 * @param int    $count Deals stored locally.
	 */
	public static function set_status( $ok, $message, $count ) {
		update_option(
			'dknm_collab_status',
			array(
				'ok'      => (bool) $ok,
				'message' => sanitize_text_field( (string) $message ),
				'count'   => (int) $count,
				'time'    => time(),
			),
			false
		);
	}

	/**
	 * Seconds left on a 429 back-off, 0 when requests may go out.
	 *
	 * @return int
	 */
	public static function backoff_left() {
		$until = (int) get_transient( self::BACKOFF );
		return $until > time() ? $until - time() : 0;
	}

	/**
	 * Seconds left on a write 429 back-off.
	 *
	 * @return int
	 */
	public static function write_backoff_left() {
		$until = (int) get_transient( self::BACKOFF_W );
		return $until > time() ? $until - time() : 0;
	}

	/**
	 * Last quota seen in the RateLimit headers.
	 *
	 * @param string $which read or write.
	 * @return array{remaining:int,limit:int,reset:int,time:int}|array{}
	 */
	public static function rate( $which = 'read' ) {
		$r = get_option( 'write' === $which ? self::RATE_W : self::RATE, array() );
		return is_array( $r ) ? $r : array();
	}

	/**
	 * GET /dictionary/deal-reject-reasons as code => name (English). Cached 1 day per key.
	 *
	 * @param bool $force Bypass the cache.
	 * @return array<string,string>|WP_Error
	 */
	public static function reject_reasons( $force = false ) {
		$cached = get_transient( self::REASONS );
		if ( ! $force && is_array( $cached ) && isset( $cached['key'], $cached['items'] ) && self::key_hash() === $cached['key'] && $cached['items'] ) {
			return $cached['items'];
		}
		$body = self::get( '/dictionary/deal-reject-reasons', array( 'language' => self::LANGUAGE ) );
		if ( is_wp_error( $body ) ) {
			return $body;
		}
		$items = array();
		foreach ( (array) ( $body['items'] ?? array() ) as $r ) {
			if ( is_array( $r ) && isset( $r['code'] ) && is_string( $r['code'] ) && '' !== $r['code'] ) {
				$code           = sanitize_key( $r['code'] );
				$items[ $code ] = sanitize_text_field( (string) ( $r['name'] ?? $code ) );
			}
		}
		if ( ! $items ) {
			return new WP_Error( 'dknm_collab_reasons', __( 'Collaborator returned no reject reasons.', 'dk-campaigns-for-collaborator' ) );
		}
		set_transient(
			self::REASONS,
			array(
				'key'   => self::key_hash(),
				'items' => $items,
			),
			DAY_IN_SECONDS
		);
		return $items;
	}

	/**
	 * POST a JSON write. Returns the raw outcome so the caller can explain each status.
	 * The key goes only in the X-Api-Key header; it is never logged or returned.
	 *
	 * @param string              $path Endpoint path, e.g. /deal/action-owner.
	 * @param array<string,mixed> $body JSON body.
	 * @param string              $idem Idempotency-Key (UUID v4).
	 * @return array{code:int,body:array<string,mixed>,retry_after:int,transport:string}
	 */
	public static function post( $path, array $body, $idem ) {
		$out = array(
			'code'        => 0,
			'body'        => array(),
			'retry_after' => 0,
			'transport'   => '',
		);
		if ( ! self::has_key() ) {
			$out['transport'] = __( 'No API key is saved.', 'dk-campaigns-for-collaborator' );
			return $out;
		}
		$response = wp_remote_post(
			add_query_arg( array( 'language' => self::LANGUAGE ), self::BASE . $path ),
			array(
				'timeout'     => 60, // Submit makes Collaborator load the published page.
				'redirection' => 0,
				'user-agent'  => 'DK-Campaigns-for-Collaborator/' . DKNM_COLLAB_VERSION . '; ' . home_url( '/' ),
				'headers'     => array(
					'X-Api-Key'       => self::key(),
					'Content-Type'    => 'application/json',
					'Accept'          => 'application/json',
					'Idempotency-Key' => (string) $idem,
				),
				'body'        => wp_json_encode( $body ),
			)
		);
		if ( is_wp_error( $response ) ) {
			$out['transport'] = $response->get_error_message();
			return $out;
		}
		self::remember_rate( $response );
		$out['code']        = (int) wp_remote_retrieve_response_code( $response );
		$decoded            = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$out['body']        = is_array( $decoded ) ? $decoded : array();
		$out['retry_after'] = max( 0, (int) wp_remote_retrieve_header( $response, 'retry-after' ) );
		if ( 429 === $out['code'] ) {
			$retry = $out['retry_after'] > 0 ? min( $out['retry_after'], 600 ) : 10;
			set_transient( self::BACKOFF_W, time() + $retry, $retry );
		}
		return $out;
	}

	/**
	 * One page of GET /deal/list-owner (most recent activity first), normalized.
	 *
	 * @param int $page Page number, from 1.
	 * @param int $per_page Deals per page.
	 * @return array{deals:array,total:int,pages:int}|WP_Error
	 */
	public static function list_page( $page, $per_page = 100 ) {
		$per_page = in_array( (int) $per_page, array( 20, 40, 60, 100 ), true ) ? (int) $per_page : 100;
		$body     = self::get(
			'/deal/list-owner',
			array(
				'page'     => min( 5000, max( 1, (int) $page ) ),
				'per_page' => $per_page,
				'language' => self::LANGUAGE,
			)
		);
		if ( is_wp_error( $body ) ) {
			return $body;
		}
		$deals = array();
		foreach ( ( isset( $body['items'] ) && is_array( $body['items'] ) ) ? $body['items'] : array() as $item ) {
			if ( is_array( $item ) && ! empty( $item['id'] ) ) {
				$deals[] = self::normalize( $item );
			}
		}
		$pg = isset( $body['pagination'] ) && is_array( $body['pagination'] ) ? $body['pagination'] : array();
		return array(
			'deals' => $deals,
			'total' => isset( $pg['total_count'] ) ? (int) $pg['total_count'] : count( $deals ),
			'pages' => isset( $pg['page_count'] ) ? (int) $pg['page_count'] : 1,
		);
	}

	/**
	 * GET /me/capabilities: account role and tool codes. Cached 12 hours.
	 *
	 * @param bool $force Bypass the cache.
	 * @return array{account_role:string,tools:string[],time:int}|WP_Error
	 */
	public static function capabilities( $force = false ) {
		$cached = get_transient( self::CAPS );
		if ( ! $force && is_array( $cached ) && isset( $cached['key'] ) && self::key_hash() === $cached['key'] ) {
			return $cached;
		}
		$body = self::get( '/me/capabilities', array( 'language' => self::LANGUAGE ) );
		if ( is_wp_error( $body ) ) {
			return $body;
		}
		$caps = array(
			'account_role' => sanitize_key( (string) ( $body['account_role'] ?? '' ) ),
			'tools'        => array_values( array_map( 'sanitize_key', array_filter( (array) ( $body['tools'] ?? array() ), 'is_string' ) ) ),
			'time'         => time(),
			'key'          => self::key_hash(),
		);
		set_transient( self::CAPS, $caps, 12 * HOUR_IN_SECONDS );
		return $caps;
	}

	/**
	 * Connection test via /me/capabilities (needs nothing but the key).
	 *
	 * @return true|WP_Error
	 */
	public static function test() {
		$caps = self::capabilities( true );
		if ( is_wp_error( $caps ) ) {
			self::set_status( false, $caps->get_error_message(), DKNM_COLLAB_Store::count_all() );
			return $caps;
		}
		return true;
	}

	/**
	 * Get.
	 *
	 * @param string $path Endpoint path, e.g. /deal/list-owner.
	 * @param array  $args Query arguments.
	 * @return array<string,mixed>|WP_Error
	 */
	private static function get( $path, array $args ) {
		if ( ! self::has_key() ) {
			return new WP_Error( 'dknm_collab_key', __( 'No API key is saved.', 'dk-campaigns-for-collaborator' ) );
		}
		$wait = self::backoff_left();
		if ( $wait > 0 ) {
			/* translators: %d: seconds */
			return new WP_Error( 'dknm_collab_backoff', sprintf( __( 'Collaborator rate limit reached. Retrying in %d seconds.', 'dk-campaigns-for-collaborator' ), $wait ) );
		}
		$response = wp_remote_get(
			add_query_arg( $args, self::BASE . $path ),
			array(
				'timeout'     => 20,
				'redirection' => 0,
				'user-agent'  => 'DK-Campaigns-for-Collaborator/' . DKNM_COLLAB_VERSION . '; ' . home_url( '/' ),
				'headers'     => array(
					'X-Api-Key' => self::key(),
					'Accept'    => 'application/json',
				),
			)
		);
		if ( is_wp_error( $response ) ) {
			/* translators: %s: error */
			return new WP_Error( 'dknm_collab_http', sprintf( __( 'Could not reach Collaborator: %s', 'dk-campaigns-for-collaborator' ), $response->get_error_message() ) );
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		self::remember_rate( $response );
		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( 429 === $code ) {
			$retry = (int) wp_remote_retrieve_header( $response, 'retry-after' );
			$retry = $retry > 0 ? min( $retry, 600 ) : 10;
			set_transient( self::BACKOFF, time() + $retry, $retry );
		}
		if ( 200 !== $code ) {
			$detail = is_array( $body ) && ! empty( $body['detail'] ) ? sanitize_text_field( (string) $body['detail'] ) : '';
			if ( 401 === $code ) {
				$detail = __( 'The API key is missing or invalid.', 'dk-campaigns-for-collaborator' );
			}
			/* translators: 1: HTTP status, 2: Collaborator's explanation */
			return new WP_Error( 'dknm_collab_status', trim( sprintf( __( 'Collaborator returned HTTP %1$d. %2$s', 'dk-campaigns-for-collaborator' ), $code, $detail ) ), array( 'status' => $code ) );
		}
		if ( ! is_array( $body ) ) {
			return new WP_Error( 'dknm_collab_json', __( 'Collaborator returned a response that is not JSON.', 'dk-campaigns-for-collaborator' ) );
		}
		return $body;
	}

	/**
	 * Keep RateLimit (r, t) and RateLimit-Policy (q) or the X-RateLimit-* fallbacks.
	 *
	 * @param array|WP_Error $response HTTP response.
	 */
	private static function remember_rate( $response ) {
		$rl  = (string) wp_remote_retrieve_header( $response, 'ratelimit' );
		$pol = (string) wp_remote_retrieve_header( $response, 'ratelimit-policy' );
		$out = array();
		if ( preg_match( '/\br=(\d+)/', $rl, $m ) ) {
			$out['remaining'] = (int) $m[1];
		} elseif ( '' !== (string) wp_remote_retrieve_header( $response, 'x-ratelimit-remaining' ) ) {
			$out['remaining'] = (int) wp_remote_retrieve_header( $response, 'x-ratelimit-remaining' );
		}
		if ( preg_match( '/\bt=(\d+)/', $rl, $m ) ) {
			$out['reset'] = (int) $m[1];
		}
		if ( preg_match( '/\bq=(\d+)/', $pol, $m ) ) {
			$out['limit'] = (int) $m[1];
		} elseif ( '' !== (string) wp_remote_retrieve_header( $response, 'x-ratelimit-limit' ) ) {
			$out['limit'] = (int) wp_remote_retrieve_header( $response, 'x-ratelimit-limit' );
		}
		if ( $out ) {
			$out['time'] = time();
			update_option( false !== stripos( $pol . ' ' . $rl, 'write' ) ? self::RATE_W : self::RATE, $out, false );
		}
	}

	/**
	 * V2 Money {amount:"99.00",currency:"USD"} (or a v1 "99.00 USD" string) → [99.0, 'USD'].
	 *
	 * @param mixed $raw Money object or string.
	 * @return array{0:float,1:string}
	 */
	public static function parse_price( $raw ) {
		if ( is_array( $raw ) ) {
			$cur = isset( $raw['currency'] ) ? strtoupper( preg_replace( '/[^A-Za-z]/', '', (string) $raw['currency'] ) ) : '';
			return array( isset( $raw['amount'] ) ? (float) $raw['amount'] : 0.0, substr( $cur, 0, 3 ) );
		}
		if ( ! is_string( $raw ) || ! preg_match( '/(-?[\d.,]+)\s*([A-Z]{3})?/', $raw, $m ) ) {
			return array( 0.0, '' );
		}
		return array( (float) str_replace( ',', '', $m[1] ), isset( $m[2] ) ? $m[2] : '' );
	}

	/**
	 * Money → "99.00 USD" (the display format stored since 1.0), '' for null.
	 *
	 * @param mixed $raw Money object or string.
	 * @return string
	 */
	public static function money_text( $raw ) {
		if ( null === $raw || '' === $raw ) {
			return '';
		}
		list( $amount, $currency ) = self::parse_price( $raw );
		return trim( number_format( $amount, 2, '.', '' ) . ' ' . $currency );
	}

	/**
	 * Parse an ISO 8601 date from the API into a timestamp.
	 *
	 * @param mixed $raw ISO 8601 date string.
	 * @return int
	 */
	private static function ts( $raw ) {
		if ( ! is_string( $raw ) || '' === $raw ) {
			return 0;
		}
		try {
			return ( new DateTimeImmutable( $raw, self::api_timezone() ) )->getTimestamp();
		} catch ( Exception $e ) {
			return 0;
		}
	}

	/**
	 * Keep only what the widget and the Campaigns screen need (v2 OwnerDeal).
	 *
	 * @param array<string,mixed> $item Raw deal.
	 * @return array<string,mixed>
	 */
	public static function normalize( array $item ) {
		$status                    = sanitize_text_field( (string) ( $item['status'] ?? '' ) );
		$code                      = sanitize_key( (string) ( $item['status_code'] ?? '' ) );
		list( $amount, $currency ) = self::parse_price( $item['price'] ?? null );
		$prices                    = array();
		$map                       = array(
			'price_publication'      => 'pricePublication',
			'price_spelling'         => 'priceSpelling',
			'price_announcement'     => 'priceAnnouncement',
			'price_anchor_edits'     => 'priceAnchorEdits',
			'price_contr_categories' => 'priceContrCategories',
		);
		foreach ( $map as $field => $label_key ) {
			if ( isset( $item[ $field ] ) && null !== $item[ $field ] ) {
				$prices[ $label_key ] = sanitize_text_field( self::money_text( $item[ $field ] ) );
			}
		}
		$task    = isset( $item['task'] ) && is_array( $item['task'] ) ? $item['task'] : array();
		$anchors = array();
		foreach ( (array) ( $task['anchors'] ?? array() ) as $a ) {
			if ( is_array( $a ) ) {
				$anchors[] = array(
					'anchor' => sanitize_text_field( (string) ( $a['anchor'] ?? '' ) ),
					'url'    => esc_url_raw( (string) ( $a['url'] ?? '' ) ),
				);
			}
		}
		$deal = array(
			'id'          => (int) $item['id'],
			'status'      => $status,
			'status_code' => $code,
			'created'     => self::ts( $item['created_at'] ?? '' ),
			'updated'     => self::ts( $item['updated_at'] ?? '' ),
			'site'        => sanitize_text_field( (string) ( $item['site'] ?? '' ) ),
			'customer'    => sanitize_text_field( (string) ( $item['customer_name'] ?? '' ) ),
			'format'      => sanitize_text_field( (string) ( $item['format'] ?? '' ) ),
			'price'       => sanitize_text_field( self::money_text( $item['price'] ?? null ) ),
			'amount'      => $amount,
			'currency'    => $currency,
			'prices'      => $prices,
			'publication' => esc_url_raw( (string) ( $item['publication_url'] ?? '' ) ),
			'title'       => sanitize_text_field( (string) ( $task['title'] ?? ( $task['task'] ?? '' ) ) ),
			'found'       => ! empty( $item['found'] ) ? 1 : 0,
			'index'       => isset( $item['index_google'] ) ? max( 0, (int) $item['index_google'] ) : 0,
			'extra'       => array(
				'publication_type' => sanitize_key( (string) ( $item['publication_type_code'] ?? '' ) ),
				'article_url'      => esc_url_raw( (string) ( $item['article_url'] ?? '' ) ),
				'announcement_url' => esc_url_raw( (string) ( $item['announcement_url'] ?? '' ) ),
				'rework_reason'    => sanitize_textarea_field( (string) ( $item['rework_reason'] ?? '' ) ),
				'anchors'          => $anchors,
			),
		);
		if ( ! in_array( $status, DKNM_COLLAB_Stats::final_statuses(), true ) || in_array( $status, self::open_statuses(), true ) ) {
			$deal['task'] = array(
				'url'             => sanitize_text_field( (string) ( $task['url'] ?? '' ) ),
				'metaTitle'       => sanitize_text_field( (string) ( $task['meta_title'] ?? '' ) ),
				'metaDescription' => sanitize_textarea_field( (string) ( $task['meta_description'] ?? '' ) ),
				'keywords'        => sanitize_text_field( (string) ( $task['keywords'] ?? '' ) ),
				'language'        => sanitize_text_field( (string) ( $task['language'] ?? '' ) ),
				'brief'           => sanitize_textarea_field( (string) ( $task['task'] ?? '' ) ),
				'contentHtml'     => wp_kses_post( (string) ( $task['content_html'] ?? '' ) ),
				'anchors'         => $anchors ? sanitize_text_field( wp_json_encode( $anchors ) ) : '',
			);
		}
		return $deal;
	}

	/**
	 * Link to a deal on Collaborator.
	 *
	 * @param int $id Deal ID.
	 * @return string
	 */
	public static function deal_url( $id ) {
		return self::DEAL_URL . (int) $id;
	}
}
