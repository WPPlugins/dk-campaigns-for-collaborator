<?php
/**
 * Collaborator (top-level menu) → Campaigns: every deal on the account in a WP_List_Table.
 *
 * Data comes from {prefix}dknm_collab_deals (kept in sync by DKNM_COLLAB_Sync), never straight from the
 * API, so paging, sorting, searching and filtering cost no API requests. Facets are cached
 * in a transient until the next sync. "Sync now" is throttled to once a minute per site.
 *
 * @package DK_Campaigns_For_Collaborator
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Campaigns screen: menu, filters, screen options and the list.
 */
class DKNM_COLLAB_Campaigns {

	const PAGE   = 'dk-campaigns-for-collaborator';
	const OPTION = 'dknm_collab_campaigns_per_page';

	/**
	 * Page hook suffix of the Campaigns screen.
	 *
	 * @var string
	 */
	private static $hook = '';

	/**
	 * The list table for this request.
	 *
	 * @var DKNM_COLLAB_Campaigns_Table|null
	 */
	private static $table = null;

	/**
	 * Register the Campaigns menu, screen options and assets.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 10 );
		add_filter( 'set-screen-option', array( __CLASS__, 'save_screen_option' ), 10, 3 );
		add_filter( 'set_screen_option_' . self::OPTION, array( __CLASS__, 'save_screen_option' ), 10, 3 );
		add_action( 'admin_post_dknm_collab_export', array( __CLASS__, 'export' ) );
		add_action( 'admin_post_dknm_collab_sync_now', array( __CLASS__, 'sync_now' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
	}

	/**
	 * URL of the Campaigns screen.
	 *
	 * @param array $args Query arguments to add.
	 * @return string
	 */
	public static function url( array $args = array() ) {
		return add_query_arg( $args, admin_url( 'admin.php?page=' . self::PAGE ) );
	}

	/**
	 * Add the Campaigns screen to the admin menu.
	 */
	public static function menu() {
		$icon = 'data:image/svg+xml;base64,' . base64_encode( '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20"><path fill="black" d="M7 3a3 3 0 1 1 0 6 3 3 0 0 1 0-6zm6.5 1a2.5 2.5 0 1 1 0 5 2.5 2.5 0 0 1 0-5zM1 16c0-3 2.7-5 6-5s6 2 6 5v1H1v-1zm13 1v-1c0-1.6-.6-3-1.7-4 .4-.1.8-.1 1.2-.1 2.8 0 4.5 1.6 4.5 4v1.1h-4z"/></svg>' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
		add_menu_page(
			__( 'DK Campaigns for Collaborator', 'dk-campaigns-for-collaborator' ),
			__( 'DK Campaigns for Collaborator', 'dk-campaigns-for-collaborator' ),
			dknm_collab_capability(),
			self::PAGE,
			array( __CLASS__, 'render' ),
			$icon,
			58.7
		);
		self::$hook = (string) add_submenu_page(
			self::PAGE,
			__( 'DK Campaigns for Collaborator', 'dk-campaigns-for-collaborator' ),
			__( 'Campaigns', 'dk-campaigns-for-collaborator' ),
			dknm_collab_capability(),
			self::PAGE,
			array( __CLASS__, 'render' )
		);
		add_action( 'load-' . self::$hook, array( __CLASS__, 'load' ) );
		self::redirect_legacy();
	}

	/**
	 * Send bookmarks for the old MTZ menu slug to this screen.
	 */
	private static function redirect_legacy() {
		global $pagenow;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		if ( 'admin.php' === $pagenow && in_array( $page, array( 'mtz-collaborator', 'dk-collaborator' ), true ) ) {
			wp_safe_redirect( self::url() );
			exit;
		}
	}

	/**
	 * Screen options (per page + columns) and the table instance, before any output.
	 */
	public static function load() {
		if ( ! current_user_can( dknm_collab_capability() ) ) {
			wp_die( esc_html__( 'You cannot view DK Campaigns for Collaborator data.', 'dk-campaigns-for-collaborator' ), 403 );
		}
		// The list form submits by GET; drop the bulk nonce/referer it carries, as edit.php does.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! empty( $_GET['_wp_http_referer'] ) && isset( $_SERVER['REQUEST_URI'] ) ) {
			wp_safe_redirect( remove_query_arg( array( '_wp_http_referer', '_wpnonce', 'filter_action' ), esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) ) );
			exit;
		}
		add_screen_option(
			'per_page',
			array(
				'label'   => __( 'Deals per page', 'dk-campaigns-for-collaborator' ),
				'default' => 20,
				'option'  => self::OPTION,
			)
		);
		if ( DKNM_COLLAB_Actions::requested() ) {
			return; // Confirm screen: no list table, no sync step.
		}
		require_once DKNM_COLLAB_DIR . 'includes/class-dknm-collab-campaigns-table.php';
		self::$table = new DKNM_COLLAB_Campaigns_Table();
		get_current_screen()->add_help_tab(
			array(
				'id'      => 'dknm-collab-campaigns',
				'title'   => __( 'Overview', 'dk-campaigns-for-collaborator' ),
				'content' => '<p>' . esc_html__( 'Every deal on your Collaborator account, for every site. Data is stored on this server and refreshed hourly, so browsing does not use API requests. Revenue counts Posted deals only; rejected and withdrawn deals never count.', 'dk-campaigns-for-collaborator' ) . '</p><p>' . esc_html__( 'Administrators can accept, reject, or submit a deal from its row actions. Each one opens a confirm screen first; nothing is sent to Collaborator until you confirm, and nothing runs automatically or in bulk.', 'dk-campaigns-for-collaborator' ) . '</p>',
			)
		);
		DKNM_COLLAB_Sync::maybe_backfill();
		if ( DKNM_COLLAB_Sync::importing() ) {
			DKNM_COLLAB_Sync::step();
		}
	}

	/**
	 * Save the per-page screen option.
	 *
	 * @param mixed  $status Current value; false when not handled.
	 * @param string $option Option name.
	 * @param mixed  $value Submitted value.
	 * @return mixed The per-page value, or the unchanged status.
	 */
	public static function save_screen_option( $status, $option, $value ) {
		if ( self::OPTION === $option ) {
			return max( 1, min( 500, absint( $value ) ) );
		}
		return $status;
	}

	/**
	 * Enqueue the Campaigns screen assets.
	 *
	 * @param string $hook Current admin page hook suffix.
	 */
	public static function assets( $hook ) {
		if ( '' === self::$hook || $hook !== self::$hook || ! current_user_can( dknm_collab_capability() ) ) {
			return;
		}
		wp_enqueue_style( 'dknm-collab-widget', DKNM_COLLAB_URL . 'assets/widget.css', array(), DKNM_COLLAB_VERSION );
		wp_enqueue_style( 'dknm-collab-campaigns', DKNM_COLLAB_URL . 'assets/campaigns.css', array( 'dknm-collab-widget' ), DKNM_COLLAB_VERSION );
		wp_enqueue_script( 'dknm-collab-campaigns', DKNM_COLLAB_URL . 'assets/campaigns.js', array(), DKNM_COLLAB_VERSION, true );
		wp_localize_script(
			'dknm-collab-campaigns',
			'dknmCollabCampaigns',
			array(
				'ajax'  => admin_url( 'admin-ajax.php' ),
				'nonce' => wp_create_nonce( 'dknm_collab_widget' ),
				'i18n'  => array(
					'loading' => __( 'Loading…', 'dk-campaigns-for-collaborator' ),
					'error'   => __( 'Could not load Collaborator data. Try again.', 'dk-campaigns-for-collaborator' ),
				),
			)
		);
	}

	/**
	 * Sanitized list arguments from the request, whitelisted against stored values.
	 *
	 * @param array $src Request arguments, e.g. $_GET.
	 * @return array<string,string>
	 */
	public static function args( array $src ) {
		$facets = DKNM_COLLAB_Store::facets();
		$get    = static function ( $k ) use ( $src ) {
			return isset( $src[ $k ] ) && is_scalar( $src[ $k ] ) ? sanitize_text_field( wp_unslash( (string) $src[ $k ] ) ) : '';
		};
		$a      = array(
			'view'    => sanitize_key( $get( 'view' ) ),
			'site'    => strtolower( $get( 'site' ) ),
			'status'  => $get( 'status' ),
			'format'  => $get( 'format' ),
			'month'   => preg_replace( '/\D/', '', $get( 'm' ) ),
			'indexed' => sanitize_key( $get( 'indexed' ) ),
			's'       => mb_substr( trim( $get( 's' ) ), 0, 100 ),
		);
		if ( ! isset( DKNM_COLLAB_Store::view_codes()[ $a['view'] ] ) ) {
			$a['view'] = '';
		}
		foreach ( array(
			'site'   => 'sites',
			'status' => 'statuses',
			'format' => 'formats',
		) as $k => $f ) {
			if ( '' !== $a[ $k ] && ! isset( $facets[ $f ][ $a[ $k ] ] ) ) {
				$a[ $k ] = '';
			}
		}
		if ( ! in_array( $a['month'], $facets['months'], true ) ) {
			$a['month'] = '';
		}
		if ( ! in_array( $a['indexed'], array( 'yes', 'no' ), true ) ) {
			$a['indexed'] = '';
		}
		return $a;
	}

	/**
	 * Render the Campaigns screen, or the confirm screen when an action was requested.
	 */
	public static function render() {
		if ( ! current_user_can( dknm_collab_capability() ) ) {
			return;
		}
		if ( ! self::$table ) {
			require_once DKNM_COLLAB_DIR . 'includes/class-dknm-collab-campaigns-table.php';
			self::$table = new DKNM_COLLAB_Campaigns_Table();
		}
		if ( DKNM_COLLAB_Actions::requested() ) {
			DKNM_COLLAB_Actions::render_confirm();
			return;
		}
		$table = self::$table;
		$table->prepare_items();
		$args = $table->args();

		echo '<div class="wrap dknm-collab-campaigns"><h1 class="wp-heading-inline">' . esc_html__( 'Campaigns', 'dk-campaigns-for-collaborator' ) . '</h1>';
		if ( DKNM_COLLAB_API::has_key() ) {
			$export = wp_nonce_url( add_query_arg( array_merge( array( 'action' => 'dknm_collab_export' ), self::query_args( $args ) ), admin_url( 'admin-post.php' ) ), 'dknm_collab_export' );
			echo ' <a class="page-title-action" href="' . esc_url( $export ) . '">' . esc_html__( 'Export CSV', 'dk-campaigns-for-collaborator' ) . '</a>';
		}
		if ( '' !== $args['s'] ) {
			/* translators: %s: search terms */
			echo '<span class="subtitle">' . esc_html( sprintf( __( 'Search results for: %s', 'dk-campaigns-for-collaborator' ), $args['s'] ) ) . '</span>';
		}
		echo '<hr class="wp-header-end">';
		self::notices();

		if ( ! DKNM_COLLAB_API::has_key() ) {
			echo '<div class="notice notice-warning"><p>' . wp_kses( dknm_collab_linked( /* translators: %s: link to Collaborator */ __( 'Add your %s API key under DK Campaigns for Collaborator → Settings.', 'dk-campaigns-for-collaborator' ) ), dknm_collab_link_allowed_html() ) . ' <a href="' . esc_url( DKNM_COLLAB_Settings::url() ) . '">' . esc_html__( 'Open settings', 'dk-campaigns-for-collaborator' ) . '</a></p></div></div>'; // phpcs:ignore WordPress.Security.EscapeOutput -- escaped by wp_kses().
			return;
		}

		self::summary( $args );
		$table->views();
		echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '">';
		echo '<input type="hidden" name="page" value="' . esc_attr( self::PAGE ) . '" />';
		if ( '' !== $args['view'] ) {
			echo '<input type="hidden" name="view" value="' . esc_attr( $args['view'] ) . '" />';
		}
		$table->search_box( __( 'Search deals', 'dk-campaigns-for-collaborator' ), 'dknm-collab-search' );
		$table->display();
		echo '</form>';
		self::foot();
		echo '</div>';
		DKNM_COLLAB_Widget::modal_shell();
	}

	/**
	 * Filters that survive into export links.
	 *
	 * @param array<string,string> $args From args().
	 * @return array<string,string>
	 */
	public static function query_args( array $args ) {
		$q = array(
			'view'    => $args['view'],
			'site'    => $args['site'],
			'status'  => $args['status'],
			'format'  => $args['format'],
			'm'       => $args['month'],
			'indexed' => $args['indexed'],
			's'       => $args['s'],
		);
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only sort parameters, whitelisted in the table.
		if ( isset( $_GET['orderby'] ) ) {
			$q['orderby'] = sanitize_key( wp_unslash( $_GET['orderby'] ) );
		}
		if ( isset( $_GET['order'] ) ) {
			$q['order'] = 'asc' === sanitize_key( wp_unslash( $_GET['order'] ) ) ? 'asc' : 'desc';
		}
		// phpcs:enable
		return array_filter( $q, 'strlen' );
	}

	/**
	 * Print the result notice after a manual refresh.
	 */
	private static function notices() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$flag = isset( $_GET['dknm_collab_sync'] ) ? sanitize_key( wp_unslash( $_GET['dknm_collab_sync'] ) ) : '';
		if ( 'ok' === $flag ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Deals were refreshed from Collaborator.', 'dk-campaigns-for-collaborator' ) . '</p></div>';
		} elseif ( 'throttled' === $flag ) {
			echo '<div class="notice notice-info is-dismissible"><p>' . esc_html__( 'Refreshed less than a minute ago, so this is the cached data.', 'dk-campaigns-for-collaborator' ) . '</p></div>';
		} elseif ( 'fail' === $flag ) {
			$status = (array) get_option( 'dknm_collab_status', array() );
			echo '<div class="notice notice-error is-dismissible"><p>' . esc_html( ! empty( $status['message'] ) ? (string) $status['message'] : __( 'Could not load Collaborator data. Try again.', 'dk-campaigns-for-collaborator' ) ) . '</p></div>';
		}
		$sync = DKNM_COLLAB_Sync::state();
		if ( 'backfill' === $sync['state'] ) {
			/* translators: 1: deals imported so far, 2: total deals on Collaborator */
			echo '<div class="notice notice-info"><p>' . esc_html( $sync['total'] ? sprintf( __( 'Importing… %1$s of %2$s', 'dk-campaigns-for-collaborator' ), number_format_i18n( min( (int) $sync['done'], (int) $sync['total'] ) ), number_format_i18n( (int) $sync['total'] ) ) : __( 'Importing…', 'dk-campaigns-for-collaborator' ) ) . '</p></div>';
		}
	}

	/**
	 * Posted revenue for the current filters (Posted only, never rejected).
	 *
	 * @param array $args Sanitized filters.
	 */
	private static function summary( array $args ) {
		$rev   = DKNM_COLLAB_Store::campaign_revenue( $args );
		$parts = array();
		foreach ( $rev['totals'] as $cur => $sum ) {
			$parts[] = DKNM_COLLAB_Widget::money( $sum, $cur );
		}
		if ( ! $parts ) {
			$parts[] = DKNM_COLLAB_Widget::money( 0, DKNM_COLLAB_Store::primary_currency() );
		}
		echo '<p class="dknm-collab-summary"><span class="dknm-collab-total-label">' . esc_html__( 'Posted revenue in this view', 'dk-campaigns-for-collaborator' ) . '</span> <strong>' . esc_html( implode( ' + ', $parts ) ) . '</strong> ';
		/* translators: %s: number of paid deals */
		echo '<span class="dknm-collab-total-note">' . esc_html( sprintf( _n( 'from %s posted deal', 'from %s posted deals', $rev['count'], 'dk-campaigns-for-collaborator' ), number_format_i18n( $rev['count'] ) ) ) . '</span></p>';
	}

	/**
	 * Print the refresh button and the time of the last update.
	 */
	private static function foot() {
		$sync = DKNM_COLLAB_Sync::state();
		echo '<form class="dknm-collab-foot" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="dknm_collab_sync_now" />';
		wp_nonce_field( 'dknm_collab_sync_now' );
		if ( $sync['last_success'] ) {
			$when = wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $sync['last_success'] );
			/* translators: %s: human-readable time difference, e.g. "12 mins" */
			echo '<span title="' . esc_attr( $when ) . '">' . esc_html( sprintf( __( 'Updated %s ago.', 'dk-campaigns-for-collaborator' ), human_time_diff( (int) $sync['last_success'], time() ) ) ) . '</span> ';
		}
		echo '<button type="submit" class="button button-small">' . esc_html__( 'Sync now', 'dk-campaigns-for-collaborator' ) . '</button> · ';
		echo '<a href="' . esc_url( DKNM_COLLAB_Settings::url() ) . '">' . esc_html__( 'Settings', 'dk-campaigns-for-collaborator' ) . '</a> · ';
		echo wp_kses( dknm_collab_linked( /* translators: %s: link to Collaborator */ __( 'Data from %s.', 'dk-campaigns-for-collaborator' ) ), dknm_collab_link_allowed_html() ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped by wp_kses().
		echo '</form>';
	}

	/**
	 * Refresh deals from Collaborator now (manual, throttled).
	 */
	public static function sync_now() {
		if ( ! current_user_can( dknm_collab_capability() ) ) {
			wp_die( esc_html__( 'You cannot view DK Campaigns for Collaborator data.', 'dk-campaigns-for-collaborator' ), 403 );
		}
		check_admin_referer( 'dknm_collab_sync_now' );
		$flag = 'throttled';
		if ( DKNM_COLLAB_API::has_key() && DKNM_COLLAB_API::can_force() ) {
			set_transient( DKNM_COLLAB_API::LOCK, time(), DKNM_COLLAB_API::THROTTLE );
			if ( DKNM_COLLAB_Sync::importing() ) {
				DKNM_COLLAB_Sync::step();
				$flag = 'ok';
			} else {
				$flag = is_wp_error( DKNM_COLLAB_Sync::refresh() ) ? 'fail' : 'ok';
			}
		}
		$back = wp_get_referer();
		$back = $back && 0 === strpos( $back, admin_url() ) ? $back : self::url();
		wp_safe_redirect( add_query_arg( 'dknm_collab_sync', $flag, remove_query_arg( 'dknm_collab_sync', $back ) ) );
		exit;
	}

	/**
	 * CSV of the current filters (all pages). Cells that start with = + - @ are prefixed with ' (CSV injection).
	 */
	public static function export() {
		if ( ! current_user_can( dknm_collab_capability() ) ) {
			wp_die( esc_html__( 'You cannot view DK Campaigns for Collaborator data.', 'dk-campaigns-for-collaborator' ), 403 );
		}
		check_admin_referer( 'dknm_collab_export' );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- checked above.
		$args = self::args( $_GET );
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$orderby = isset( $_GET['orderby'] ) ? sanitize_key( wp_unslash( $_GET['orderby'] ) ) : 'created';
		$order   = isset( $_GET['order'] ) && 'asc' === sanitize_key( wp_unslash( $_GET['order'] ) ) ? 'asc' : 'desc';
		// phpcs:enable
		$rows = DKNM_COLLAB_Store::campaigns( $args, $orderby, $order, 0, 0 );
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="collaborator-campaigns-' . gmdate( 'Y-m-d' ) . '.csv"' );
		header( 'X-Content-Type-Options: nosniff' );
		$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		fputcsv( $out, array( 'ID', 'Title', 'Site', 'Customer', 'Status', 'Status code', 'Format', 'Price', 'Amount', 'Currency', 'Created (UTC)', 'Updated (UTC)', 'Published URL', 'Google index', 'Link found', 'Collaborator URL' ), ',', '"', '' );
		foreach ( $rows as $d ) {
			$line = array(
				$d['id'],
				$d['title'],
				$d['site'],
				$d['customer'],
				$d['status'],
				$d['status_code'],
				$d['format'],
				$d['price'],
				number_format( (float) $d['amount'], 2, '.', '' ),
				$d['currency'],
				$d['created'] ? gmdate( 'Y-m-d H:i:s', $d['created'] ) : '',
				$d['updated'] ? gmdate( 'Y-m-d H:i:s', $d['updated'] ) : '',
				$d['publication'],
				(int) $d['index'],
				$d['found'] ? 'yes' : 'no',
				DKNM_COLLAB_API::deal_url( $d['id'] ),
			);
			fputcsv(
				$out,
				array_map(
					static function ( $v ) {
						$v = (string) $v;
						return ( '' !== $v && in_array( $v[0], array( '=', '+', '-', '@', "\t", "\r" ), true ) ) ? "'" . $v : $v;
					},
					$line
				),
				',',
				'"',
				''
			);
		}
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		exit;
	}
}
