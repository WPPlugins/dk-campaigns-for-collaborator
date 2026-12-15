<?php
/**
 * Backward compatibility with MTZ Collaborator Dashboard (mtzcd_ prefix).
 *
 * Migrates options, the deals table, user meta, and cron events once. Public
 * filters keep their old mtzcd_* names as deprecated aliases. The
 * MTZ_COLLABORATOR_API_KEY constant is still honored when
 * DKNM_COLLAB_API_KEY is not defined (see DKNM_COLLAB_API).
 *
 * @package DK_Campaigns_For_Collaborator
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Apply a plugin filter and, if hooked, the deprecated mtzcd_* alias.
 *
 * @param string $hook New hook name (dknm_collab_*).
 * @param mixed  $value Value to filter.
 * @return mixed
 */
function dknm_collab_apply_filters( $hook, $value ) {
	$legacy = 'mtzcd_' . substr( $hook, strlen( 'dknm_collab_' ) );
	if ( has_filter( $legacy ) ) {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Legacy MTZ filter kept for backward compatibility.
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- $hook is a dknm_collab_* name; $legacy is the deprecated mtzcd_* alias.
		$value = apply_filters_deprecated( $legacy, array( $value ), '1.0.0', $hook );
	}
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- $hook is always a dknm_collab_* name.
	return apply_filters( $hook, $value );
}

/**
 * Whether a table exists.
 *
 * @param string $table Table name.
 * @return bool
 */
function dknm_collab_table_exists( $table ) {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Schema check during a one-time migration.
	return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
}

/**
 * Migrate leftover MTZ Collaborator Dashboard data. Runs once.
 */
function dknm_collab_migrate_legacy() {
	if ( get_option( 'dknm_collab_legacy_migrated' ) ) {
		return;
	}

	global $wpdb;

	$options = array(
		'mtzcd_api_key' => 'dknm_collab_api_key',
		'mtzcd_status'  => 'dknm_collab_status',
		'mtzcd_schema'  => 'dknm_collab_schema',
		'mtzcd_sync'    => 'dknm_collab_sync',
		'mtzcd_rate'    => 'dknm_collab_rate',
	);
	foreach ( $options as $old => $new ) {
		if ( false === get_option( $new, false ) ) {
			$val = get_option( $old, false );
			if ( false !== $val ) {
				add_option( $new, $val, '', false );
			}
		}
		delete_option( $old );
	}

	$old_table = $wpdb->prefix . 'mtzcd_deals';
	$new_table = $wpdb->prefix . 'dknm_collab_deals';
	if ( dknm_collab_table_exists( $old_table ) ) {
		if ( ! dknm_collab_table_exists( $new_table ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- One-time table rename.
			$wpdb->query( $wpdb->prepare( 'RENAME TABLE %i TO %i', $old_table, $new_table ) );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Count before deciding whether to replace an empty new table.
			$new_count = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $new_table ) );
			if ( 0 === $new_count ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Drop the empty new table so the legacy table can take its name.
				$wpdb->query( $wpdb->prepare( 'DROP TABLE %i', $new_table ) );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- One-time table rename.
				$wpdb->query( $wpdb->prepare( 'RENAME TABLE %i TO %i', $old_table, $new_table ) );
			} else {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- New table already has data; drop the leftover legacy table.
				$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $old_table ) );
			}
		}
	}

	foreach ( array(
		'mtzcd_period'             => 'dknm_collab_period',
		'mtzcd_campaigns_per_page' => 'dknm_collab_campaigns_per_page',
	) as $old => $new ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- One-time key rename.
		$wpdb->update( $wpdb->usermeta, array( 'meta_key' => $new ), array( 'meta_key' => $old ), array( '%s' ), array( '%s' ) );
	}

	foreach ( array( 'mtzcd_cron_refresh', 'mtzcd_cron_full', 'mtzcd_cron_backfill_step' ) as $hook ) {
		wp_clear_scheduled_hook( $hook );
	}

	foreach ( array( 'mtzcd_deals', 'mtzcd_deals_stale', 'mtzcd_refresh_lock', 'mtzcd_step_lock', 'mtzcd_caps', 'mtzcd_backoff' ) as $t ) {
		delete_transient( $t );
	}
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time cleanup of leftover MTZ transients.
	$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_%mtzcd\\_%' OR option_name LIKE '\\_transient\\_timeout\\_%mtzcd\\_%'" );

	update_option( 'dknm_collab_legacy_migrated', DKNM_COLLAB_VERSION, false );
}
add_action( 'init', 'dknm_collab_migrate_legacy', 1 );
