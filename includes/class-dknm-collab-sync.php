<?php
/**
 * Keeps {prefix}dknm_collab_deals in sync with Collaborator API v2 (read-only GETs; deal actions are separate, see class-dknm-collab-actions.php).
 *
 * GET /deal/list-owner returns the most recent activity first (updated_at descending),
 * page/per_page (100), pagination.total_count/page_count.
 *
 * - Full sync (backfill): every page, PAGES_PER_STEP pages per background step, upsert by ID
 *   tagged with a run ID. A deal that changes while the run walks the pages jumps to page 1,
 *   so the last step re-reads the top pages (until a page is older than the run's start)
 *   before pruning rows the run never saw. Runs when a new or changed key is saved, when the
 *   table is empty, weekly, after the 2.0.0 schema upgrade, and when the stored row count
 *   differs from total_count.
 * - Refresh (hourly + refresh buttons): reads from page 1 until a page's oldest activity is
 *   older than the last successful sync (minus SAFETY). Usually 1 request, and unlike v1 it
 *   also catches status changes on old deals.
 * - A 429 sets a back-off from Retry-After (DKNM_COLLAB_API); steps are rescheduled after it.
 *
 * @package DK_Campaigns_For_Collaborator
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Keeps the local deals table in step with Collaborator (backfill, hourly refresh, weekly full walk).
 */
class DKNM_COLLAB_Sync {

	const OPTION         = 'dknm_collab_sync';
	const PER_PAGE       = 100;
	const PAGES_PER_STEP = 3;
	const SAFETY         = HOUR_IN_SECONDS;
	const MAX_REFRESH    = 10; // Pages per refresh before falling back to a full sync.
	const HOOK_HOURLY    = 'dknm_collab_cron_refresh';
	const HOOK_WEEKLY    = 'dknm_collab_cron_full';
	const HOOK_STEP      = 'dknm_collab_cron_backfill_step';

	/**
	 * Register the cron callbacks and key-change hooks.
	 */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'boot' ) );
		add_action( self::HOOK_HOURLY, array( __CLASS__, 'cron_refresh' ) );
		add_action( self::HOOK_WEEKLY, array( __CLASS__, 'start_full' ) );
		add_action( self::HOOK_STEP, array( __CLASS__, 'step' ) );
		add_action( 'add_option_dknm_collab_api_key', array( __CLASS__, 'key_saved' ), 10, 0 );
		add_action( 'update_option_dknm_collab_api_key', array( __CLASS__, 'key_saved' ), 10, 0 );
	}

	/**
	 * Create the table and schedule the hourly and weekly refreshes.
	 */
	public static function boot() {
		DKNM_COLLAB_Store::maybe_install();
		self::schedule();
		self::fix_autoload();
	}

	/**
	 * The key must never autoload, whatever wrote it last. After moving it out of
	 * alloptions, drop its single-option cache entry: with a persistent object cache a
	 * stale '' there would otherwise hide the saved key (seen 2026-10-31).
	 */
	public static function fix_autoload() {
		$all = wp_load_alloptions();
		if ( isset( $all['dknm_collab_api_key'] ) && function_exists( 'wp_set_option_autoload' ) ) {
			wp_set_option_autoload( 'dknm_collab_api_key', false );
			wp_cache_delete( 'dknm_collab_api_key', 'options' );
		}
	}

	/**
	 * Recurring events, guarded so they are never scheduled twice.
	 */
	public static function schedule() {
		if ( ! wp_next_scheduled( self::HOOK_HOURLY ) ) {
			wp_schedule_event( time() + 5 * MINUTE_IN_SECONDS, 'hourly', self::HOOK_HOURLY );
		}
		if ( ! wp_next_scheduled( self::HOOK_WEEKLY ) ) {
			wp_schedule_event( time() + DAY_IN_SECONDS, 'weekly', self::HOOK_WEEKLY );
		}
	}

	/**
	 * Remove the scheduled events.
	 */
	public static function unschedule() {
		wp_clear_scheduled_hook( self::HOOK_HOURLY );
		wp_clear_scheduled_hook( self::HOOK_WEEKLY );
		wp_clear_scheduled_hook( self::HOOK_STEP );
	}

	/**
	 * Sync state with defaults filled in.
	 *
	 * @return array<string,mixed>
	 */
	public static function state() {
		return wp_parse_args(
			(array) get_option( self::OPTION, array() ),
			array(
				'state'        => 'idle',
				'run'          => '',
				'run_start'    => 0,
				'phase'        => 'walk',
				'page'         => 1,
				'total'        => 0,
				'done'         => 0,
				'last_success' => 0,
				'last_full'    => 0,
				'key'          => '',
				'requests'     => 0,
				'api'          => 2,
			)
		);
	}

	/**
	 * Store the sync state.
	 *
	 * @param array $s State to store.
	 */
	private static function save( array $s ) {
		update_option( self::OPTION, $s, false );
	}

	/**
	 * Whether the first import (backfill) is running.
	 *
	 * @return bool
	 */
	public static function importing() {
		return 'backfill' === self::state()['state'];
	}

	/**
	 * Saving a new or changed key (or clearing it) resets the table and starts a backfill.
	 */
	public static function key_saved() {
		self::fix_autoload();
		$s    = self::state();
		$hash = DKNM_COLLAB_API::has_key() ? DKNM_COLLAB_API::key_hash() : '';
		if ( $hash === $s['key'] ) {
			return;
		}
		DKNM_COLLAB_Store::truncate();
		$s['key']          = $hash;
		$s['last_success'] = 0;
		self::save( $s );
		if ( $hash ) {
			self::start_full();
		} else {
			self::save( array_merge( $s, array( 'state' => 'idle' ) ) );
		}
	}

	/**
	 * Called on widget load and by cron: backfill if this site has no rows yet.
	 */
	public static function maybe_backfill() {
		if ( DKNM_COLLAB_API::has_key() && ! self::importing() && 0 === DKNM_COLLAB_Store::count_site() && 0 === DKNM_COLLAB_Store::count_all() ) {
			self::start_full();
		}
	}

	/**
	 * Start a full walk of the account without emptying the table.
	 */
	public static function start_full() {
		if ( ! DKNM_COLLAB_API::has_key() ) {
			return;
		}
		$s = self::state();
		if ( 'backfill' === $s['state'] && $s['run'] ) {
			return; // Already running.
		}
		$s = array_merge(
			$s,
			array(
				'state'     => 'backfill',
				'run'       => wp_generate_password( 12, false ),
				'run_start' => time(),
				'phase'     => 'walk',
				'page'      => 1,
				'done'      => 0,
				'key'       => DKNM_COLLAB_API::key_hash(),
			)
		);
		self::save( $s );
		self::queue_step();
	}

	/**
	 * Schedule the next backfill step.
	 */
	private static function queue_step() {
		if ( ! wp_next_scheduled( self::HOOK_STEP ) ) {
			wp_schedule_single_event( time(), self::HOOK_STEP );
		}
	}

	/**
	 * One background batch of a full sync. Safe to call from cron or the widget's Ajax poll.
	 */
	public static function step() {
		$s = self::state();
		if ( 'backfill' !== $s['state'] ) {
			return;
		}
		if ( get_transient( 'dknm_collab_step_lock' ) ) {
			return;
		}
		set_transient( 'dknm_collab_step_lock', 1, 2 * MINUTE_IN_SECONDS );
		for ( $i = 0; $i < self::PAGES_PER_STEP; $i++ ) {
			$body = DKNM_COLLAB_API::list_page( (int) $s['page'], self::PER_PAGE );
			if ( is_wp_error( $body ) ) {
				DKNM_COLLAB_API::set_status( false, $body->get_error_message(), DKNM_COLLAB_Store::count_all() );
				delete_transient( 'dknm_collab_step_lock' );
				wp_schedule_single_event( time() + max( 5 * MINUTE_IN_SECONDS, DKNM_COLLAB_API::backoff_left() + 5 ), self::HOOK_STEP ); // Retry later.
				return;
			}
			DKNM_COLLAB_Store::upsert( $body['deals'], $s['run'] );
			$s['total'] = $body['total'];
			if ( 'walk' === $s['phase'] ) {
				$s['done'] += count( $body['deals'] );
				$last       = $s['page'] >= $body['pages'] || ! $body['deals'];
				++$s['page'];
				if ( $last ) {
					// Top-up: deals that changed during the walk moved to the first pages.
					$s['phase'] = 'topup';
					$s['page']  = 1;
				}
			} else {
				$oldest = self::oldest_activity( $body['deals'] );
				$last   = ! $body['deals'] || $s['page'] >= $body['pages'] || $oldest < (int) $s['run_start'] - self::SAFETY;
				++$s['page'];
				if ( $last ) {
					DKNM_COLLAB_Store::prune( $s['run'] );
					$s = array_merge(
						$s,
						array(
							'state'        => 'idle',
							'run'          => '',
							'phase'        => 'walk',
							'done'         => (int) $s['total'],
							'last_success' => time(),
							'last_full'    => time(),
						)
					);
					self::save( $s );
					DKNM_COLLAB_API::set_status( true, '', DKNM_COLLAB_Store::count_all() );
					delete_transient( 'dknm_collab_step_lock' );
					return;
				}
			}
			self::save( $s );
		}
		delete_transient( 'dknm_collab_step_lock' );
		self::queue_step();
	}

	/**
	 * Oldest activity time on a page (pages are newest activity first).
	 *
	 * @param array $deals Normalized deals, newest activity first.
	 * @return int
	 */
	private static function oldest_activity( array $deals ) {
		$min = PHP_INT_MAX;
		foreach ( $deals as $d ) {
			$t   = (int) ( $d['updated'] ? $d['updated'] : $d['created'] );
			$min = min( $min, $t );
		}
		return PHP_INT_MAX === $min ? 0 : $min;
	}

	/**
	 * Hourly refresh of recently changed deals.
	 */
	public static function cron_refresh() {
		self::maybe_backfill();
		if ( ! self::importing() ) {
			self::refresh();
		}
	}

	/**
	 * Read the newest-activity pages until they are older than the last successful sync; upsert by ID.
	 *
	 * @return true|WP_Error
	 */
	public static function refresh() {
		if ( ! DKNM_COLLAB_API::has_key() ) {
			return new WP_Error( 'dknm_collab_key', __( 'No API key is saved.', 'dk-campaigns-for-collaborator' ) );
		}
		if ( self::importing() ) {
			return true;
		}
		$s     = self::state();
		$since = (int) $s['last_success'] - self::SAFETY;
		if ( (int) $s['last_success'] <= 0 ) {
			self::start_full();
			return true;
		}
		$calls = 0;
		$total = null;
		$page  = 1;
		do {
			$body = DKNM_COLLAB_API::list_page( $page, self::PER_PAGE );
			++$calls;
			if ( is_wp_error( $body ) ) {
				DKNM_COLLAB_API::set_status( false, $body->get_error_message(), DKNM_COLLAB_Store::count_all() );
				return $body;
			}
			DKNM_COLLAB_Store::upsert( $body['deals'] );
			$total = $body['total'];
			$more  = $body['deals'] && $page < $body['pages'] && self::oldest_activity( $body['deals'] ) >= $since;
			++$page;
		} while ( $more && $calls < self::MAX_REFRESH );
		$s                 = self::state();
		$s['requests']     = $calls;
		$s['last_success'] = time();
		self::save( $s );
		DKNM_COLLAB_API::set_status( true, '', DKNM_COLLAB_Store::count_all() );
		if ( $more || ( null !== $total && DKNM_COLLAB_Store::count_all() !== (int) $total ) ) {
			self::start_full(); // Too much changed, or deals were deleted upstream.
		}
		return true;
	}
}
