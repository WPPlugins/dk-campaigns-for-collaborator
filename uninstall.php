<?php
/**
 * Removes everything this plugin stores: the deals table, options (including
 * the API key), cron events, transients, user meta, and leftover MTZ data.
 * On multisite it does this for every site.
 *
 * @package DK_Campaigns_For_Collaborator
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

if ( ! function_exists( 'dknm_collab_uninstall_site' ) ) {
	/**
	 * Remove this plugin's data from the current site.
	 *
	 * Touches only names that start with dknm_collab_ (or the retired mtzcd_
	 * prefix from MTZ Collaborator Dashboard). Nothing else is removed.
	 */
	function dknm_collab_uninstall_site() {
		global $wpdb;

		$tables = array( $wpdb->prefix . 'dknm_collab_deals', $wpdb->prefix . 'mtzcd_deals' );
		foreach ( $tables as $table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- One-time cleanup on uninstall, plugin table only.
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) );
		}

		$options = array(
			'dknm_collab_api_key',
			'dknm_collab_status',
			'dknm_collab_schema',
			'dknm_collab_sync',
			'dknm_collab_rate',
			'dknm_collab_rate_write',
			'dknm_collab_action_log',
			'dknm_collab_store_rev',
			'dknm_collab_legacy_migrated',
			'mtzcd_api_key',
			'mtzcd_status',
			'mtzcd_schema',
			'mtzcd_sync',
			'mtzcd_rate',
		);
		foreach ( $options as $option ) {
			delete_option( $option );
		}

		$hooks = array(
			'dknm_collab_cron_refresh',
			'dknm_collab_cron_full',
			'dknm_collab_cron_backfill_step',
			'mtzcd_cron_refresh',
			'mtzcd_cron_full',
			'mtzcd_cron_backfill_step',
		);
		foreach ( $hooks as $hook ) {
			wp_clear_scheduled_hook( $hook );
		}

		$transients = array(
			'dknm_collab_deals',
			'dknm_collab_deals_stale',
			'dknm_collab_refresh_lock',
			'dknm_collab_step_lock',
			'dknm_collab_caps',
			'dknm_collab_backoff',
			'dknm_collab_write_backoff',
			'dknm_collab_write_times',
			'dknm_collab_reject_reasons',
			'mtzcd_deals',
			'mtzcd_deals_stale',
			'mtzcd_refresh_lock',
			'mtzcd_step_lock',
			'mtzcd_caps',
			'mtzcd_backoff',
		);
		foreach ( $transients as $transient ) {
			delete_transient( $transient );
		}

		// Per-user form state, flash notices, per-deal retry timers and facet caches carry a suffix, so match the prefix.
		foreach ( array( 'dknm_collab_', 'mtzcd_' ) as $prefix ) {
			$like_value   = '_transient_' . $wpdb->esc_like( $prefix ) . '%';
			$like_timeout = '_transient_timeout_' . $wpdb->esc_like( $prefix ) . '%';
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time cleanup on uninstall, plugin-prefixed rows only.
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name LIKE %s OR option_name LIKE %s', $wpdb->options, $like_value, $like_timeout ) );
		}

		// Screen options, saved period, and the Campaigns screen's hidden columns (all keyed to this plugin).
		$user_meta = array(
			'dknm_collab_period',
			'dknm_collab_campaigns_per_page',
			'managetoplevel_page_dk-campaigns-for-collaboratorcolumnshidden',
			'mtzcd_period',
			'mtzcd_campaigns_per_page',
		);
		foreach ( $user_meta as $meta_key ) {
			delete_metadata( 'user', 0, $meta_key, '', true );
		}

		wp_cache_flush();
	}
}

if ( is_multisite() ) {
	$dknm_collab_site_ids = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);
	foreach ( $dknm_collab_site_ids as $dknm_collab_site_id ) {
		switch_to_blog( (int) $dknm_collab_site_id );
		dknm_collab_uninstall_site();
		restore_current_blog();
	}
} else {
	dknm_collab_uninstall_site();
}
