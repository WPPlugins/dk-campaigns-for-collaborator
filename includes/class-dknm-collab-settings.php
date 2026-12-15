<?php
/**
 * Collaborator → Settings: API key, connection, account, quota, and sync status.
 *
 * @package DK_Campaigns_For_Collaborator
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Settings screen: API key, connection test and re-sync.
 */
class DKNM_COLLAB_Settings {

	const PAGE = 'dk-campaigns-for-collaborator-settings';

	/**
	 * Hook suffix of the Settings screen, returned by add_submenu_page().
	 *
	 * @var string
	 */
	private static $hook = '';

	/**
	 * Register the settings screen hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 20 );
		add_action( 'admin_init', array( __CLASS__, 'register' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'admin_post_dknm_collab_test', array( __CLASS__, 'handle_test' ) );
		add_action( 'admin_post_dknm_collab_resync', array( __CLASS__, 'handle_resync' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( DKNM_COLLAB_FILE ), array( __CLASS__, 'action_link' ) );
	}

	/**
	 * URL of the settings screen.
	 *
	 * @return string
	 */
	public static function url() {
		return admin_url( 'admin.php?page=' . self::PAGE );
	}

	/**
	 * Add a Settings link on the Plugins screen.
	 *
	 * @param array $links Existing action links.
	 * @return array
	 */
	public static function action_link( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Settings', 'dk-campaigns-for-collaborator' ) . '</a>' );
		return $links;
	}

	/**
	 * Add the settings screen to the admin menu.
	 */
	public static function menu() {
		self::$hook = (string) add_submenu_page(
			DKNM_COLLAB_Campaigns::PAGE,
			__( 'DK Campaigns for Collaborator Settings', 'dk-campaigns-for-collaborator' ),
			__( 'Settings', 'dk-campaigns-for-collaborator' ),
			dknm_collab_capability(),
			self::PAGE,
			array( __CLASS__, 'render' )
		);
		// Old locations from MTZ Collaborator Dashboard now live under DK Campaigns for Collaborator → Settings.
		global $pagenow;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$page            = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		$legacy_settings = ( 'options-general.php' === $pagenow && in_array( $page, array( 'mtz-collaborator', 'dk-collaborator' ), true ) )
			|| ( 'admin.php' === $pagenow && in_array( $page, array( 'mtz-collaborator-settings', 'dk-collaborator-settings' ), true ) );
		if ( $legacy_settings ) {
			wp_safe_redirect( self::url() );
			exit;
		}
	}

	/**
	 * Enqueue the Settings screen CSS and JS, only on that screen.
	 *
	 * @param string $hook Current admin page hook suffix.
	 */
	public static function assets( $hook ) {
		if ( '' === self::$hook || $hook !== self::$hook || ! current_user_can( dknm_collab_capability() ) ) {
			return;
		}
		wp_enqueue_style( 'dashicons' );
		wp_enqueue_style( 'dknm-collab-settings', DKNM_COLLAB_URL . 'assets/settings.css', array( 'dashicons' ), DKNM_COLLAB_VERSION );
		wp_enqueue_script( 'dknm-collab-settings', DKNM_COLLAB_URL . 'assets/settings.js', array(), DKNM_COLLAB_VERSION, true );
	}

	/**
	 * Register the API key setting.
	 */
	public static function register() {
		if ( false === get_option( 'dknm_collab_api_key', false ) ) {
			add_option( 'dknm_collab_api_key', '', '', false );
		}
		register_setting(
			'dknm_collab',
			'dknm_collab_api_key',
			array(
				'type'              => 'string',
				'sanitize_callback' => array( __CLASS__, 'sanitize_key_field' ),
				'show_in_rest'      => false,
				'default'           => '',
			)
		);
	}

	/**
	 * The field is never pre-filled with the saved key. An empty value keeps
	 * the current key; a "remove" checkbox clears it; any other value replaces it.
	 *
	 * @param mixed $value Submitted key.
	 * @return string
	 */
	public static function sanitize_key_field( $value ) {
		$old = (string) get_option( 'dknm_collab_api_key', '' );
		if ( ! current_user_can( dknm_collab_capability() ) || DKNM_COLLAB_API::key_from_constant() ) {
			return $old;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- settings_fields() verified the nonce before sanitize_callback runs.
		$remove = ! empty( $_POST['dknm_collab_remove_key'] );
		if ( $remove ) {
			if ( '' !== $old ) {
				self::flush();
			}
			return '';
		}
		$value = trim( sanitize_text_field( (string) $value ) );
		if ( '' === $value ) {
			return $old;
		}
		if ( $value !== $old ) {
			self::flush();
		}
		return $value;
	}

	/**
	 * Drop cached API data and the saved connection status.
	 */
	private static function flush() {
		DKNM_COLLAB_API::flush_cache();
		delete_option( 'dknm_collab_status' );
	}

	/**
	 * Handle the Test connection button.
	 */
	public static function handle_test() {
		if ( ! current_user_can( dknm_collab_capability() ) ) {
			wp_die( esc_html__( 'You cannot change these settings.', 'dk-campaigns-for-collaborator' ), 403 );
		}
		check_admin_referer( 'dknm_collab_test' );
		$ok = false;
		if ( DKNM_COLLAB_API::has_key() ) {
			$ok = true;
			if ( DKNM_COLLAB_API::can_force() && ! DKNM_COLLAB_Sync::importing() ) {
				set_transient( DKNM_COLLAB_API::LOCK, time(), DKNM_COLLAB_API::THROTTLE );
				$ok = ! is_wp_error( DKNM_COLLAB_Sync::refresh() );
			}
		}
		if ( $ok ) {
			$ok = ! is_wp_error( DKNM_COLLAB_API::test() );
		}
		$flag = $ok ? 'ok' : 'fail';
		wp_safe_redirect( add_query_arg( 'dknm_collab_test', $flag, self::url() ) );
		exit;
	}

	/**
	 * Handle the Re-sync button.
	 */
	public static function handle_resync() {
		if ( ! current_user_can( dknm_collab_capability() ) ) {
			wp_die( esc_html__( 'You cannot change these settings.', 'dk-campaigns-for-collaborator' ), 403 );
		}
		check_admin_referer( 'dknm_collab_resync' );
		if ( DKNM_COLLAB_API::has_key() ) {
			DKNM_COLLAB_Sync::start_full();
		}
		wp_safe_redirect( add_query_arg( 'dknm_collab_test', 'resync', self::url() ) );
		exit;
	}

	/**
	 * Render the settings screen.
	 */
	public static function render() {
		if ( ! current_user_can( dknm_collab_capability() ) ) {
			return;
		}
		$constant = DKNM_COLLAB_API::key_from_constant();
		$has_key  = DKNM_COLLAB_API::has_key();
		$status   = get_option( 'dknm_collab_status', array() );
		echo '<div class="wrap"><h1>' . esc_html__( 'DK Campaigns for Collaborator Settings', 'dk-campaigns-for-collaborator' ) . '</h1>';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$test = isset( $_GET['dknm_collab_test'] ) ? sanitize_key( wp_unslash( $_GET['dknm_collab_test'] ) ) : '';
		if ( 'ok' === $test ) {
			echo '<div class="notice notice-success"><p>' . esc_html__( 'Connected. Deals were refreshed.', 'dk-campaigns-for-collaborator' ) . '</p></div>';
		} elseif ( 'fail' === $test ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'The connection test failed. See the status below.', 'dk-campaigns-for-collaborator' ) . '</p></div>';
		} elseif ( 'resync' === $test ) {
			echo '<div class="notice notice-info"><p>' . esc_html__( 'A full resync started. It runs in the background.', 'dk-campaigns-for-collaborator' ) . '</p></div>';
		}
		echo '<p>' . wp_kses( dknm_collab_linked( /* translators: %1$s: link to Collaborator (used twice) */ __( 'The dashboard widget and the Campaigns screen read your site-owner deals from the %1$s API v2. Administrators can accept, reject, or submit a deal from Campaigns or the dashboard; each action needs a confirm step and is logged below. Everything else still happens on %1$s.', 'dk-campaigns-for-collaborator' ) ), dknm_collab_link_allowed_html() ) . '</p>';
		echo '<p class="description dknm-collab-disclaimer">' . esc_html__( 'DK Campaigns for Collaborator is an independent plugin by DK New Media and is not affiliated with, endorsed by, or supported by Collaborator (collaborator.pro). Collaborator is a trademark of its owner. Data comes from the Collaborator API using your own API key.', 'dk-campaigns-for-collaborator' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'options.php' ) ) . '">';
		settings_fields( 'dknm_collab' );
		echo '<table class="form-table" role="presentation"><tr><th scope="row"><label for="dknm_collab_api_key">' . esc_html__( 'API key', 'dk-campaigns-for-collaborator' ) . '</label></th><td>';
		if ( $constant ) {
			echo '<input type="password" id="dknm_collab_api_key" class="regular-text" value="" disabled placeholder="' . esc_attr__( 'Set in wp-config.php', 'dk-campaigns-for-collaborator' ) . '" autocomplete="off" />';
			echo '<p class="description">' . esc_html__( 'The key comes from the DKNM_COLLAB_API_KEY constant (or the legacy MTZ_COLLABORATOR_API_KEY constant), so this field is disabled.', 'dk-campaigns-for-collaborator' ) . '</p>';
		} else {
			$saved       = (string) get_option( 'dknm_collab_api_key', '' );
			$placeholder = $saved ? __( 'A key is saved. Paste a new key to replace it.', 'dk-campaigns-for-collaborator' ) : __( 'Paste your Collaborator API key', 'dk-campaigns-for-collaborator' );
			echo '<span class="dknm-collab-key-wrap"><input type="password" id="dknm_collab_api_key" name="dknm_collab_api_key" class="regular-text" value="" autocomplete="new-password" spellcheck="false" placeholder="' . esc_attr( $placeholder ) . '" />';
			echo '<button type="button" class="dknm-collab-key-toggle" aria-controls="dknm_collab_api_key" aria-pressed="false" aria-label="' . esc_attr__( 'Show API key', 'dk-campaigns-for-collaborator' ) . '" data-show="' . esc_attr__( 'Show API key', 'dk-campaigns-for-collaborator' ) . '" data-hide="' . esc_attr__( 'Hide API key', 'dk-campaigns-for-collaborator' ) . '"><span class="dashicons dashicons-visibility" aria-hidden="true"></span></button></span>';
			if ( $saved ) {
				echo '<p><label><input type="checkbox" name="dknm_collab_remove_key" value="1" /> ' . esc_html__( 'Remove the saved API key', 'dk-campaigns-for-collaborator' ) . '</label></p>';
				echo '<p class="description">' . esc_html__( 'A key is already saved on this server. Leave the field blank to keep it, paste a new key to replace it, or check the box above to remove it. The saved key is never shown here.', 'dk-campaigns-for-collaborator' ) . '</p>';
			} else {
				echo '<p class="description">' . wp_kses( dknm_collab_linked( /* translators: %s: link to Collaborator */ __( 'Find it on %s under your account’s API settings. It is stored on this server only. You can also define DKNM_COLLAB_API_KEY in wp-config.php.', 'dk-campaigns-for-collaborator' ) ), dknm_collab_link_allowed_html() ) . '</p>';
			}
			echo '<p class="description">' . esc_html__( 'Collaborator’s API documentation says: “Copy the key from the API settings page and keep it secret - anyone who has it can act on your account.”', 'dk-campaigns-for-collaborator' ) . '</p>';
		}
		echo '</td></tr><tr><th scope="row">' . esc_html__( 'Connection', 'dk-campaigns-for-collaborator' ) . '</th><td>';
		$sync = DKNM_COLLAB_Sync::state();
		if ( $has_key && 'backfill' === $sync['state'] ) {
			/* translators: 1: deals imported so far, 2: total deals on Collaborator */
			echo '<p>' . esc_html( $sync['total'] ? sprintf( __( 'Importing… %1$s of %2$s', 'dk-campaigns-for-collaborator' ), number_format_i18n( min( (int) $sync['done'], (int) $sync['total'] ) ), number_format_i18n( (int) $sync['total'] ) ) : __( 'Importing…', 'dk-campaigns-for-collaborator' ) ) . '</p>';
		}
		if ( ! $has_key ) {
			echo '<span>' . esc_html__( 'No API key yet.', 'dk-campaigns-for-collaborator' ) . '</span>';
		} elseif ( empty( $status['time'] ) ) {
			echo '<span>' . esc_html__( 'Key saved. Not fetched yet.', 'dk-campaigns-for-collaborator' ) . '</span>';
		} else {
			$when = wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $status['time'] );
			if ( ! empty( $status['ok'] ) ) {
				/* translators: 1: date and time, 2: number of deals */
				echo '<span class="dknm-collab-status-ok">● ' . esc_html( sprintf( __( 'OK. Last fetch %1$s, %2$s deals.', 'dk-campaigns-for-collaborator' ), $when, number_format_i18n( (int) $status['count'] ) ) ) . '</span>';
			} else {
				/* translators: 1: date and time, 2: error message */
				echo '<span class="dknm-collab-status-error">● ' . esc_html( sprintf( __( 'Error at %1$s: %2$s', 'dk-campaigns-for-collaborator' ), $when, (string) $status['message'] ) ) . '</span>';
			}
		}
		echo '</td></tr>';
		if ( $has_key ) {
			self::account_rows( $sync );
		}
		echo '</table>';
		if ( ! $constant ) {
			submit_button( __( 'Save key', 'dk-campaigns-for-collaborator' ) );
		}
		echo '</form>';
		if ( $has_key ) {
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="dknm_collab_test" />';
			wp_nonce_field( 'dknm_collab_test' );
			submit_button( __( 'Test connection and refresh deals', 'dk-campaigns-for-collaborator' ), 'secondary', 'submit', false );
			echo '</form>';
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="dknm-collab-resync-form"><input type="hidden" name="action" value="dknm_collab_resync" />';
			wp_nonce_field( 'dknm_collab_resync' );
			submit_button( __( 'Run a full resync', 'dk-campaigns-for-collaborator' ), 'secondary', 'submit', false );
			echo '<p class="description">' . esc_html__( 'Re-reads every deal on the account in the background and removes deals that no longer exist. Normally this runs weekly by itself.', 'dk-campaigns-for-collaborator' ) . '</p>';
			echo '</form>';
		}
		self::action_log();
		echo '</div>';
	}

	/**
	 * Last owner actions (accept, reject, submit) and what Collaborator answered.
	 */
	private static function action_log() {
		$log = DKNM_COLLAB_Actions::log_entries( 25 );
		echo '<h2>' . esc_html__( 'Deal action log', 'dk-campaigns-for-collaborator' ) . '</h2>';
		if ( ! $log ) {
			echo '<p class="description">' . esc_html__( 'No deal actions have been sent from this site.', 'dk-campaigns-for-collaborator' ) . '</p>';
			return;
		}
		$fmt = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'When', 'dk-campaigns-for-collaborator' ) . '</th><th>' . esc_html__( 'User', 'dk-campaigns-for-collaborator' ) . '</th><th>' . esc_html__( 'Deal', 'dk-campaigns-for-collaborator' ) . '</th><th>' . esc_html__( 'Action', 'dk-campaigns-for-collaborator' ) . '</th><th>' . esc_html__( 'HTTP', 'dk-campaigns-for-collaborator' ) . '</th><th>' . esc_html__( 'Result', 'dk-campaigns-for-collaborator' ) . '</th></tr></thead><tbody>';
		foreach ( $log as $e ) {
			echo '<tr><td>' . esc_html( wp_date( $fmt, (int) $e['time'] ) ) . '</td><td>' . esc_html( (string) $e['user'] ) . '</td><td>#' . esc_html( (string) $e['deal_id'] ) . ' ' . esc_html( (string) $e['title'] ) . '</td><td>' . esc_html( (string) $e['action'] ) . '</td><td>' . esc_html( $e['http'] ? (string) $e['http'] : '—' ) . '</td><td>' . esc_html( (string) $e['message'] ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * Account role, API quota, sync details, and sites (rows inside the form table).
	 *
	 * @param array<string,mixed> $sync DKNM_COLLAB_Sync::state().
	 */
	private static function account_rows( array $sync ) {
		$fmt  = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		$caps = DKNM_COLLAB_API::capabilities();
		echo '<tr><th scope="row">' . esc_html__( 'Account', 'dk-campaigns-for-collaborator' ) . '</th><td>';
		if ( is_wp_error( $caps ) ) {
			echo '<span class="dknm-collab-status-error">' . esc_html( $caps->get_error_message() ) . '</span>';
		} else {
			$roles = array(
				'owner'    => __( 'Site owner', 'dk-campaigns-for-collaborator' ),
				'customer' => __( 'Customer', 'dk-campaigns-for-collaborator' ),
			);
			$role  = isset( $roles[ $caps['account_role'] ] ) ? $roles[ $caps['account_role'] ] : $caps['account_role'];
			/* translators: %s: account role */
			echo '<p>' . esc_html( sprintf( __( 'Role: %s', 'dk-campaigns-for-collaborator' ), $role ) ) . '</p>';
			if ( 'owner' !== $caps['account_role'] ) {
				echo '<p class="description">' . esc_html__( 'This plugin reads the deals placed on your sites, so it needs a site-owner account.', 'dk-campaigns-for-collaborator' ) . '</p>';
			}
			if ( $caps['tools'] ) {
				/* translators: %s: comma-separated capability codes */
				echo '<p class="description">' . esc_html( sprintf( __( 'API tools: %s', 'dk-campaigns-for-collaborator' ), implode( ', ', $caps['tools'] ) ) ) . '</p>';
			}
		}
		echo '</td></tr>';

		$rate = DKNM_COLLAB_API::rate();
		echo '<tr><th scope="row">' . esc_html__( 'API quota', 'dk-campaigns-for-collaborator' ) . '</th><td>';
		if ( isset( $rate['remaining'], $rate['time'] ) ) {
			/* translators: 1: requests left, 2: requests per minute, 3: date and time */
			echo esc_html( sprintf( __( '%1$s of %2$s read requests left in the minute at %3$s.', 'dk-campaigns-for-collaborator' ), number_format_i18n( (int) $rate['remaining'] ), isset( $rate['limit'] ) ? number_format_i18n( (int) $rate['limit'] ) : '?', wp_date( $fmt, (int) $rate['time'] ) ) );
		} else {
			echo esc_html__( 'Not seen yet.', 'dk-campaigns-for-collaborator' );
		}
		$wait = DKNM_COLLAB_API::backoff_left();
		if ( $wait ) {
			/* translators: %d: seconds */
			echo '<p class="dknm-collab-status-warn">' . esc_html( sprintf( __( 'Rate limited: requests resume in %d seconds.', 'dk-campaigns-for-collaborator' ), $wait ) ) . '</p>';
		}
		echo '</td></tr>';

		echo '<tr><th scope="row">' . esc_html__( 'Sync', 'dk-campaigns-for-collaborator' ) . '</th><td>';
		if ( ! empty( $sync['last_success'] ) ) {
			/* translators: %s: date and time */
			echo '<p>' . esc_html( sprintf( __( 'Last successful sync: %s', 'dk-campaigns-for-collaborator' ), wp_date( $fmt, (int) $sync['last_success'] ) ) ) . '</p>';
		}
		if ( ! empty( $sync['last_full'] ) ) {
			/* translators: %s: date and time */
			echo '<p>' . esc_html( sprintf( __( 'Last full resync: %s', 'dk-campaigns-for-collaborator' ), wp_date( $fmt, (int) $sync['last_full'] ) ) ) . '</p>';
		}
		$next = wp_next_scheduled( DKNM_COLLAB_Sync::HOOK_HOURLY );
		if ( $next ) {
			/* translators: %s: date and time */
			echo '<p class="description">' . esc_html( sprintf( __( 'Next hourly refresh: %s', 'dk-campaigns-for-collaborator' ), wp_date( $fmt, (int) $next ) ) ) . '</p>';
		}
		echo '</td></tr>';

		$facets = DKNM_COLLAB_Store::facets();
		echo '<tr><th scope="row">' . esc_html__( 'Sites', 'dk-campaigns-for-collaborator' ) . '</th><td>';
		if ( $facets['sites'] ) {
			echo '<ul class="dknm-collab-sites">';
			foreach ( $facets['sites'] as $site => $n ) {
				$url = add_query_arg( 'site', rawurlencode( $site ), DKNM_COLLAB_Campaigns::url() );
				/* translators: 1: site domain, 2: number of deals */
				echo '<li><a href="' . esc_url( $url ) . '">' . esc_html( $site ) . '</a> · ' . esc_html( sprintf( _n( '%s deal', '%s deals', $n, 'dk-campaigns-for-collaborator' ), number_format_i18n( $n ) ) ) . '</li>';
			}
			echo '</ul>';
			/* translators: %s: comma-separated domains */
			echo '<p class="description">' . esc_html( sprintf( __( 'The dashboard widget shows this site only (%s). The Campaigns screen shows every site on the account.', 'dk-campaigns-for-collaborator' ), implode( ', ', DKNM_COLLAB_Store::sites() ) ) ) . '</p>';
		} else {
			echo esc_html__( 'No deals stored yet.', 'dk-campaigns-for-collaborator' );
		}
		echo '</td></tr>';
	}
}
