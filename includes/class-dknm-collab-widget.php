<?php
/**
 * Dashboard widget: Collaborator revenue, deals, and new requests.
 *
 * @package DK_Campaigns_For_Collaborator
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Dashboard widget with revenue by period, a chart and pending requests.
 */
class DKNM_COLLAB_Widget {

	const ID       = 'dknm_collab_collaborator';
	const PER_PAGE = 10;

	/**
	 * Register the dashboard widget and its Ajax handlers.
	 */
	public static function init() {
		add_action( 'wp_dashboard_setup', array( __CLASS__, 'register' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'wp_ajax_dknm_collab_widget', array( __CLASS__, 'ajax_widget' ) );
		add_action( 'wp_ajax_dknm_collab_deal', array( __CLASS__, 'ajax_deal' ) );
	}

	/**
	 * Add the dashboard widget for users who may see it.
	 */
	public static function register() {
		if ( ! current_user_can( dknm_collab_capability() ) ) {
			return;
		}
		wp_add_dashboard_widget( self::ID, __( 'DK Campaigns for Collaborator', 'dk-campaigns-for-collaborator' ), array( __CLASS__, 'render' ), null, null, 'normal' );
	}

	/**
	 * Enqueue the dashboard widget assets.
	 *
	 * @param string $hook Current admin page hook suffix.
	 */
	public static function assets( $hook ) {
		if ( 'index.php' !== $hook || ! current_user_can( dknm_collab_capability() ) ) {
			return;
		}
		wp_enqueue_style( 'dknm-collab-widget', DKNM_COLLAB_URL . 'assets/widget.css', array(), DKNM_COLLAB_VERSION );
		wp_enqueue_script( 'dknm-collab-widget', DKNM_COLLAB_URL . 'assets/widget.js', array(), DKNM_COLLAB_VERSION, true );
		wp_localize_script(
			'dknm-collab-widget',
			'dknmCollabDash',
			array(
				'ajax'  => admin_url( 'admin-ajax.php' ),
				'nonce' => wp_create_nonce( 'dknm_collab_widget' ),
				'demo'  => self::demo_requested() ? 1 : 0,
				'i18n'  => array(
					'loading' => __( 'Loading…', 'dk-campaigns-for-collaborator' ),
					'error'   => __( 'Could not load Collaborator data. Try again.', 'dk-campaigns-for-collaborator' ),
					'close'   => __( 'Close', 'dk-campaigns-for-collaborator' ),
				),
			)
		);
	}

	/**
	 * Whether the request asks for demo data.
	 *
	 * @return bool
	 */
	private static function demo_requested() {
		// phpcs:ignore WordPress.Security.NonceVerification
		$flag = isset( $_REQUEST['dknm_collab_demo'] ) ? sanitize_key( wp_unslash( $_REQUEST['dknm_collab_demo'] ) ) : '';
		return '1' === $flag && current_user_can( dknm_collab_capability() );
	}

	/**
	 * The period the current user last chose.
	 *
	 * @return string
	 */
	private static function period_for_user() {
		$p = (string) get_user_meta( get_current_user_id(), 'dknm_collab_period', true );
		return DKNM_COLLAB_Stats::period( $p ? $p : 'month' );
	}

	/**
	 * Data source for one request: sample deals in memory (demo) or SQL against {prefix}dknm_collab_deals.
	 *
	 * @param bool $demo Use sample deals.
	 * @param bool $force Bypass the cache.
	 * @return array<string,mixed>
	 */
	private static function data( $demo, $force = false ) {
		if ( $demo ) {
			return array(
				'demo'      => true,
				'deals'     => DKNM_COLLAB_Stats::demo_deals(),
				'fetched'   => time(),
				'error'     => '',
				'throttled' => false,
				'importing' => false,
			);
		}
		if ( ! DKNM_COLLAB_API::has_key() ) {
			return array(
				'demo'      => false,
				'fetched'   => 0,
				'error'     => __( 'Add your Collaborator API key under DK Campaigns for Collaborator → Settings.', 'dk-campaigns-for-collaborator' ),
				'throttled' => false,
				'importing' => false,
			);
		}
		DKNM_COLLAB_Sync::maybe_backfill();
		$error     = '';
		$throttled = false;
		if ( DKNM_COLLAB_Sync::importing() ) {
			DKNM_COLLAB_Sync::step(); // Keeps the import moving while the widget is open.
		} elseif ( $force ) {
			if ( DKNM_COLLAB_API::can_force() ) {
				set_transient( DKNM_COLLAB_API::LOCK, time(), DKNM_COLLAB_API::THROTTLE );
				$r = DKNM_COLLAB_Sync::refresh();
				if ( is_wp_error( $r ) ) {
					$error = $r->get_error_message();
				}
			} else {
				$throttled = true;
			}
		}
		$state  = DKNM_COLLAB_Sync::state();
		$status = (array) get_option( 'dknm_collab_status', array() );
		if ( '' === $error && isset( $status['ok'] ) && ! $status['ok'] ) {
			$error = (string) $status['message'];
		}
		return array(
			'demo'      => false,
			'fetched'   => (int) $state['last_success'],
			'error'     => $error,
			'throttled' => $throttled,
			'importing' => 'backfill' === $state['state'],
			'done'      => (int) $state['done'],
			'total'     => (int) $state['total'],
		);
	}

	/**
	 * Chart series from live or demo data.
	 *
	 * @param array  $data Data from self::data().
	 * @param string $period Period key: today, week, month, year or all.
	 * @return array
	 */
	private static function src_series( array $data, $period ) {
		return $data['demo'] ? DKNM_COLLAB_Stats::series( $period, $data['deals'] ) : DKNM_COLLAB_Store::series( $period );
	}

	/**
	 * Primary currency from live or demo data.
	 *
	 * @param array $data Data from self::data().
	 * @return string
	 */
	private static function src_currency( array $data ) {
		return $data['demo'] ? DKNM_COLLAB_Stats::primary_currency( $data['deals'] ) : DKNM_COLLAB_Store::primary_currency();
	}

	/**
	 * Pending requests from live or demo data.
	 *
	 * @param array $data Data from self::data().
	 * @return array
	 */
	private static function src_requests( array $data ) {
		return $data['demo'] ? array_values( array_filter( $data['deals'], array( 'DKNM_COLLAB_Stats', 'is_request' ) ) ) : DKNM_COLLAB_Store::requests();
	}

	/**
	 * One deal from live or demo data.
	 *
	 * @param array $data Data from self::data().
	 * @param int   $id Deal ID.
	 * @return array|null
	 */
	private static function src_deal( array $data, $id ) {
		if ( ! $data['demo'] ) {
			return DKNM_COLLAB_Store::deal( $id );
		}
		foreach ( $data['deals'] as $deal ) {
			if ( (int) $deal['id'] === (int) $id ) {
				return $deal;
			}
		}
		return null;
	}

	/**
	 * Render the dashboard widget.
	 */
	public static function render() {
		if ( ! current_user_can( dknm_collab_capability() ) ) {
			return;
		}
		echo '<div class="dknm-collab" data-period="' . esc_attr( self::period_for_user() ) . '">';
		self::body( self::period_for_user(), self::demo_requested(), false );
		echo '</div>';
		self::modal_shell();
	}

	/**
	 * Render the widget body: period tabs, totals, chart and pending requests.
	 *
	 * @param string $period Period key: today, week, month, year or all.
	 * @param bool   $demo Use sample deals.
	 * @param bool   $force Bypass the cache.
	 */
	private static function body( $period, $demo, $force ) {
		$data = self::data( $demo, $force );
		if ( $data['demo'] ) {
			echo '<p class="dknm-collab-demo-banner">' . wp_kses( dknm_collab_linked( /* translators: %s: link to Collaborator */ __( 'Sample data: this preview uses made-up deals, not your %s account.', 'dk-campaigns-for-collaborator' ) ), dknm_collab_link_allowed_html() ) . '</p>';
		}
		self::periods( $period );
		if ( ! empty( $data['importing'] ) ) {
			/* translators: 1: deals imported so far, 2: total deals on Collaborator */
			echo '<p class="dknm-collab-importing" data-importing="1"><span class="spinner is-active" aria-hidden="true"></span> ' . esc_html( $data['total'] ? sprintf( __( 'Importing… %1$s of %2$s', 'dk-campaigns-for-collaborator' ), number_format_i18n( min( $data['done'], $data['total'] ) ), number_format_i18n( $data['total'] ) ) : __( 'Importing…', 'dk-campaigns-for-collaborator' ) ) . '</p>';
		}
		if ( '' !== $data['error'] ) {
			if ( ! DKNM_COLLAB_API::has_key() ) {
				echo '<div class="dknm-collab-error"><p>' . wp_kses( dknm_collab_linked( /* translators: %s: link to Collaborator */ __( 'Add your %s API key under DK Campaigns for Collaborator → Settings.', 'dk-campaigns-for-collaborator' ) ), dknm_collab_link_allowed_html() ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped by wp_kses().
			} else {
				echo '<div class="dknm-collab-error"><p>' . esc_html( $data['error'] );
			}
			if ( ! DKNM_COLLAB_API::has_key() ) {
				echo ' <a href="' . esc_url( DKNM_COLLAB_Settings::url() ) . '">' . esc_html__( 'Open settings', 'dk-campaigns-for-collaborator' ) . '</a>';
			}
			echo '</p></div>';
			if ( ! DKNM_COLLAB_API::has_key() ) {
				return;
			}
		}
		$currency = self::src_currency( $data );
		$series   = self::src_series( $data, $period );
		$parts    = array();
		foreach ( $series['totals'] as $cur => $sum ) {
			$parts[] = self::money( $sum, $cur );
		}
		if ( ! $parts ) {
			$parts[] = self::money( 0, $currency );
		}
		echo '<p class="dknm-collab-total"><span class="dknm-collab-total-label">' . esc_html__( 'Total Revenue', 'dk-campaigns-for-collaborator' ) . '</span> <strong>' . esc_html( implode( ' + ', $parts ) ) . '</strong> ';
		/* translators: %s: number of paid deals */
		echo '<span class="dknm-collab-total-note">' . esc_html( sprintf( _n( 'from %s posted deal', 'from %s posted deals', $series['count'], 'dk-campaigns-for-collaborator' ), number_format_i18n( $series['count'] ) ) ) . '</span></p>';
		self::chart( $series['points'], $currency );

		$requests = self::src_requests( $data );
		echo '<h3 class="dknm-collab-heading dknm-collab-section">' . esc_html__( 'New Requests', 'dk-campaigns-for-collaborator' ) . '</h3>';
		if ( $requests ) {
			echo '<p class="description">' . wp_kses( dknm_collab_linked( /* translators: %s: link to Collaborator */ __( 'Click a request to read its details. Approve or decline it on %s.', 'dk-campaigns-for-collaborator' ) ), dknm_collab_link_allowed_html() ) . '</p>';
			echo '<ul class="dknm-collab-deals dknm-collab-requests">';
			foreach ( $requests as $deal ) {
				self::row( $deal );
			}
			echo '</ul>';
		} else {
			echo '<p>' . esc_html__( 'No new requests.', 'dk-campaigns-for-collaborator' ) . '</p>';
		}

		echo '<p class="dknm-collab-foot">';
		if ( ! empty( $data['throttled'] ) ) {
			echo '<span class="dknm-collab-throttled">' . esc_html__( 'Refreshed less than a minute ago, so this is the cached data.', 'dk-campaigns-for-collaborator' ) . '</span> ';
		}
		if ( $data['fetched'] ) {
			$when = wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $data['fetched'] );
			/* translators: %s: human-readable time difference, e.g. "12 mins" */
			echo '<span title="' . esc_attr( $when ) . '">' . esc_html( sprintf( __( 'Updated %s ago.', 'dk-campaigns-for-collaborator' ), human_time_diff( (int) $data['fetched'], time() ) ) ) . '</span> ';
		}
		echo '<button type="button" class="button-link dknm-collab-refresh" aria-label="' . esc_attr__( 'Refresh', 'dk-campaigns-for-collaborator' ) . '" title="' . esc_attr__( 'Refresh', 'dk-campaigns-for-collaborator' ) . '"><span class="dashicons dashicons-update" aria-hidden="true"></span></button>';
		echo ' · <a href="' . esc_url( DKNM_COLLAB_Campaigns::url() ) . '">' . esc_html__( 'Campaigns', 'dk-campaigns-for-collaborator' ) . '</a>';
		echo ' · <a href="' . esc_url( DKNM_COLLAB_Settings::url() ) . '">' . esc_html__( 'Settings', 'dk-campaigns-for-collaborator' ) . '</a></p>';
	}

	/**
	 * Format an amount in a currency.
	 *
	 * @param float  $amount Amount.
	 * @param string $currency Currency code.
	 * @return string
	 */
	public static function money( $amount, $currency ) {
		$num = number_format_i18n( (float) $amount, 2 );
		return 'USD' === $currency ? '$' . $num : $num . ' ' . $currency;
	}

	/**
	 * Render the period tabs.
	 *
	 * @param string $period Period key: today, week, month, year or all.
	 */
	private static function periods( $period ) {
		echo '<nav class="dknm-collab-periods" aria-label="' . esc_attr__( 'Date range', 'dk-campaigns-for-collaborator' ) . '">';
		foreach ( DKNM_COLLAB_Stats::periods() as $key => $label ) {
			$current = $key === $period;
			echo '<a class="dknm-collab-period' . ( $current ? ' is-current' : '' ) . '" data-period="' . esc_attr( $key ) . '" href="#"' . ( $current ? ' aria-current="true"' : '' ) . '>' . esc_html( $label ) . '</a>';
		}
		echo '</nav>';
	}

	/**
	 * CSS class for a deal status.
	 *
	 * @param string $status Status label.
	 * @return string
	 */
	public static function status_class( $status ) {
		if ( DKNM_COLLAB_Stats::is_paid( array( 'status' => $status ) ) ) {
			return 'is-paid';
		}
		if ( DKNM_COLLAB_Stats::is_request( array( 'status' => $status ) ) ) {
			return 'is-request';
		}
		if ( false !== stripos( $status, 'arbitra' ) ) {
			return 'is-dispute';
		}
		if ( in_array( $status, DKNM_COLLAB_Stats::final_statuses(), true ) ) {
			return 'is-closed';
		}
		return 'is-open';
	}

	/**
	 * Render one pending request as a list item.
	 *
	 * @param array $deal Deal in the shape DKNM_COLLAB_API::normalize() returns.
	 */
	private static function row( array $deal ) {
		$date  = wp_date( get_option( 'date_format' ), (int) $deal['created'] );
		$title = '' !== $deal['title'] ? $deal['title'] : sprintf( /* translators: %d: deal ID */ __( 'Deal #%d', 'dk-campaigns-for-collaborator' ), (int) $deal['id'] );
		echo '<li><button type="button" class="dknm-collab-deal-open" data-id="' . esc_attr( (string) $deal['id'] ) . '">';
		echo '<span class="dknm-collab-deal-title">' . esc_html( $title ) . '</span>';
		echo '<span class="dknm-collab-deal-meta">' . esc_html( $deal['customer'] . ' · ' . $date . ' · ' . $deal['price'] ) . '</span>';
		echo '</button><span class="dknm-collab-pill ' . esc_attr( self::status_class( $deal['status'] ) ) . '">' . esc_html( $deal['status'] ) . '</span></li>';
	}

	/**
	 * Render the revenue chart.
	 *
	 * @param array  $points Chart points from the series.
	 * @param string $currency Primary currency code.
	 */
	private static function chart( array $points, $currency ) {
		if ( ! $points ) {
			return;
		}
		$values = wp_list_pluck( $points, 'value' );
		$max    = (float) max( $values );
		$span   = $max > 0 ? $max : 1;
		$width  = 640;
		$left   = 56;
		$right  = 8;
		$top    = 12;
		$plot_h = 128;
		$base   = $top + $plot_h;
		$height = $base + 24;
		$count  = count( $points );
		$gap    = $count > 40 ? 2 : 4;
		$bar    = ( $width - $left - $right - ( $gap * max( 0, $count - 1 ) ) ) / max( 1, $count );
		$ticks  = array_values( array_unique( array( 0, round( $max / 2 ), $max ) ) );
		$shown  = self::label_indexes( $count );
		echo '<div class="dknm-collab-chart-frame"><svg class="dknm-collab-chart" viewBox="0 0 ' . esc_attr( "$width $height" ) . '" role="group" aria-label="' . esc_attr__( 'Posted revenue for the selected range', 'dk-campaigns-for-collaborator' ) . '">';
		echo '<line x1="' . esc_attr( (string) $left ) . '" y1="' . esc_attr( (string) $top ) . '" x2="' . esc_attr( (string) $left ) . '" y2="' . esc_attr( (string) $base ) . '" stroke="#c3c4c7"/>';
		echo '<line x1="' . esc_attr( (string) $left ) . '" y1="' . esc_attr( (string) $base ) . '" x2="' . esc_attr( (string) ( $width - $right ) ) . '" y2="' . esc_attr( (string) $base ) . '" stroke="#c3c4c7"/>';
		foreach ( $ticks as $tick ) {
			$y = $base - ( ( $tick / $span ) * $plot_h );
			echo '<text x="' . esc_attr( (string) ( $left - 8 ) ) . '" y="' . esc_attr( (string) round( $y + 4, 1 ) ) . '" text-anchor="end" font-size="11" font-family="Arial, sans-serif" fill="#50575e">' . esc_html( self::money( $tick, $currency ) ) . '</text>';
		}
		$x = $left;
		foreach ( $points as $i => $p ) {
			$h   = $p['value'] > 0 ? max( 2, (int) round( ( $p['value'] / $span ) * $plot_h ) ) : 0;
			$tip = sprintf(
				/* translators: 1: period such as "March 2026" or "Oct 14", 2: revenue, 3: number of posted deals */
				_n( '%1$s: %2$s from %3$s posted deal', '%1$s: %2$s from %3$s posted deals', (int) $p['count'], 'dk-campaigns-for-collaborator' ),
				self::long_label( $p ),
				self::money( $p['value'], $currency ),
				number_format_i18n( (int) $p['count'] )
			);
			$w = round( max( 1, $bar - 0.5 ), 2 );
			echo '<g class="dknm-collab-bar" tabindex="0" role="img" aria-label="' . esc_attr( $tip ) . '" data-tip="' . esc_attr( $tip ) . '">';
			echo '<rect class="dknm-collab-bar-hit" x="' . esc_attr( (string) round( $x, 2 ) ) . '" y="' . esc_attr( (string) $top ) . '" width="' . esc_attr( (string) $w ) . '" height="' . esc_attr( (string) $plot_h ) . '" fill="transparent"/>';
			if ( $h > 0 ) {
				echo '<rect class="dknm-collab-bar-fill" x="' . esc_attr( (string) round( $x, 2 ) ) . '" y="' . esc_attr( (string) ( $base - $h ) ) . '" width="' . esc_attr( (string) $w ) . '" height="' . esc_attr( (string) $h ) . '" fill="#1d4e89"/>';
			}
			echo '</g>';
			if ( in_array( $i, $shown, true ) ) {
				echo '<text x="' . esc_attr( (string) round( $x + $bar / 2, 2 ) ) . '" y="' . esc_attr( (string) ( $base + 16 ) ) . '" text-anchor="middle" font-size="11" font-family="Arial, sans-serif" fill="#50575e">' . esc_html( $p['label'] ) . '</text>';
			}
			$x += $bar + $gap;
		}
		echo '</svg><div class="dknm-collab-tip" role="tooltip" hidden></div></div>';
		echo '<table class="dknm-collab-chart-data"><caption>' . esc_html__( 'Revenue by period', 'dk-campaigns-for-collaborator' ) . '</caption><tbody>';
		foreach ( $points as $p ) {
			echo '<tr><th scope="row">' . esc_html( $p['label'] ) . '</th><td>' . esc_html( self::money( $p['value'], $currency ) ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * Full period name for tooltips: hour "Oct 31, 3 PM", day "Oct 14", month "March 2026", year "2026".
	 *
	 * @param array $p Chart point.
	 * @return string
	 */
	private static function long_label( array $p ) {
		$formats = array(
			'hour'  => 'M j, g A',
			'day'   => 'M j',
			'month' => 'F Y',
			'year'  => 'Y',
		);
		$fmt     = $formats[ $p['unit'] ?? '' ] ?? 'M j';
		return wp_date( $fmt, (int) $p['start'], wp_timezone() );
	}

	/**
	 * Indexes of the chart points that get an axis label.
	 *
	 * @param int $count Number of chart points.
	 * @return int[]
	 */
	private static function label_indexes( $count ) {
		if ( $count < 1 ) {
			return array();
		}
		if ( $count <= 8 ) {
			return range( 0, $count - 1 );
		}
		$idx = array( 0, $count - 1 );
		for ( $i = 1; $i <= 4; $i++ ) {
			$idx[] = (int) round( ( $count - 1 ) * ( $i / 5 ) );
		}
		$idx = array_values( array_unique( $idx ) );
		sort( $idx );
		return $idx;
	}

	/**
	 * Print the empty deal modal.
	 */
	public static function modal_shell() {
		echo '<dialog class="dknm-collab-modal" aria-labelledby="dknm-collab-modal-title"><div class="dknm-collab-modal-inner"><button type="button" class="dknm-collab-modal-close" aria-label="' . esc_attr__( 'Close', 'dk-campaigns-for-collaborator' ) . '">×</button><div class="dknm-collab-modal-body"></div></div></dialog>';
	}

	/**
	 * Render a deal's details for the modal.
	 *
	 * @param array $deal Deal in the shape DKNM_COLLAB_API::normalize() returns.
	 * @param bool  $actions Show the action buttons.
	 */
	public static function modal( array $deal, $actions = false ) {
		$task = isset( $deal['task'] ) && is_array( $deal['task'] ) ? $deal['task'] : array();
		$fmt  = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		echo '<h2 id="dknm-collab-modal-title">' . esc_html( '' !== $deal['title'] ? $deal['title'] : sprintf( /* translators: %d: deal ID */ __( 'Deal #%d', 'dk-campaigns-for-collaborator' ), (int) $deal['id'] ) ) . '</h2>';
		echo '<p><span class="dknm-collab-pill ' . esc_attr( self::status_class( $deal['status'] ) ) . '">' . esc_html( $deal['status'] ) . '</span> <span class="dknm-collab-muted">#' . esc_html( (string) $deal['id'] ) . '</span></p>';
		$rows   = array(
			__( 'Site', 'dk-campaigns-for-collaborator' )  => $deal['site'],
			__( 'Customer', 'dk-campaigns-for-collaborator' ) => $deal['customer'],
			__( 'Format', 'dk-campaigns-for-collaborator' ) => $deal['format'],
			__( 'Price', 'dk-campaigns-for-collaborator' ) => $deal['price'],
		);
		$labels = array(
			'pricePublication'     => __( 'Publication', 'dk-campaigns-for-collaborator' ),
			'priceSpelling'        => __( 'Copywriting', 'dk-campaigns-for-collaborator' ),
			'priceAnnouncement'    => __( 'Announcement', 'dk-campaigns-for-collaborator' ),
			'priceInsurance'       => __( 'Insurance', 'dk-campaigns-for-collaborator' ),
			'priceAnchorEdits'     => __( 'Anchor edits', 'dk-campaigns-for-collaborator' ),
			'priceContrCategories' => __( 'Restricted category', 'dk-campaigns-for-collaborator' ),
		);
		foreach ( (array) $deal['prices'] as $k => $v ) {
			/* translators: %s: price component */
			$rows[ sprintf( __( '— %s', 'dk-campaigns-for-collaborator' ), $labels[ $k ] ?? $k ) ] = $v;
		}
		$rows[ __( 'Created', 'dk-campaigns-for-collaborator' ) ] = $deal['created'] ? wp_date( $fmt, (int) $deal['created'] ) : '';
		$rows[ __( 'Updated', 'dk-campaigns-for-collaborator' ) ] = $deal['updated'] ? wp_date( $fmt, (int) $deal['updated'] ) : '';
		if ( $task ) {
			$rows[ __( 'URL slug', 'dk-campaigns-for-collaborator' ) ]         = $task['url'];
			$rows[ __( 'Meta title', 'dk-campaigns-for-collaborator' ) ]       = $task['metaTitle'];
			$rows[ __( 'Meta description', 'dk-campaigns-for-collaborator' ) ] = $task['metaDescription'];
			$rows[ __( 'Keywords', 'dk-campaigns-for-collaborator' ) ]         = $task['keywords'];
			$rows[ __( 'Language', 'dk-campaigns-for-collaborator' ) ]         = $task['language'];
		}
		$extra = isset( $deal['extra'] ) && is_array( $deal['extra'] ) ? $deal['extra'] : array();
		if ( ! empty( $extra['rework_reason'] ) ) {
			$rows[ __( 'Rework reason', 'dk-campaigns-for-collaborator' ) ] = $extra['rework_reason'];
		}
		if ( ! empty( $task['brief'] ) ) {
			$rows[ __( 'Brief', 'dk-campaigns-for-collaborator' ) ] = $task['brief'];
		}
		if ( ! empty( $extra['publication_type'] ) ) {
			$rows[ __( 'Article by', 'dk-campaigns-for-collaborator' ) ] = 'owner_article' === $extra['publication_type'] ? __( 'Site owner (you write it)', 'dk-campaigns-for-collaborator' ) : __( 'Customer', 'dk-campaigns-for-collaborator' );
		}
		if ( isset( $deal['status_code'] ) && 'complete' === $deal['status_code'] ) {
			$rows[ __( 'Google index', 'dk-campaigns-for-collaborator' ) ] = ! empty( $deal['index'] ) ? __( 'Indexed', 'dk-campaigns-for-collaborator' ) : __( 'Not indexed', 'dk-campaigns-for-collaborator' );
			$rows[ __( 'Link check', 'dk-campaigns-for-collaborator' ) ]   = ! empty( $deal['found'] ) ? __( 'Article and links found', 'dk-campaigns-for-collaborator' ) : __( 'Not found or not checked yet', 'dk-campaigns-for-collaborator' );
		}
		echo '<table class="widefat striped dknm-collab-detail"><tbody>';
		foreach ( $rows as $label => $value ) {
			if ( '' === (string) $value ) {
				continue;
			}
			echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td>' . esc_html( (string) $value ) . '</td></tr>';
		}
		if ( $deal['publication'] ) {
			echo '<tr><th scope="row">' . esc_html__( 'Published at', 'dk-campaigns-for-collaborator' ) . '</th><td><a href="' . esc_url( $deal['publication'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $deal['publication'] ) . '</a></td></tr>';
		}
		if ( ! empty( $extra['announcement_url'] ) ) {
			echo '<tr><th scope="row">' . esc_html__( 'Announcement', 'dk-campaigns-for-collaborator' ) . '</th><td><a href="' . esc_url( $extra['announcement_url'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $extra['announcement_url'] ) . '</a></td></tr>';
		}
		if ( ! empty( $extra['anchors'] ) && is_array( $extra['anchors'] ) ) {
			echo '<tr><th scope="row">' . esc_html__( 'Anchors', 'dk-campaigns-for-collaborator' ) . '</th><td><ul class="dknm-collab-anchors">';
			foreach ( $extra['anchors'] as $a ) {
				$text = isset( $a['anchor'] ) ? (string) $a['anchor'] : '';
				$url  = isset( $a['url'] ) ? (string) $a['url'] : '';
				echo '<li>' . esc_html( $text ) . ( $url ? ' → <a href="' . esc_url( $url ) . '" target="_blank" rel="noopener noreferrer nofollow">' . esc_html( $url ) . '</a>' : '' ) . '</li>';
			}
			echo '</ul></td></tr>';
		}
		echo '</tbody></table>';
		if ( ! empty( $task['contentHtml'] ) ) {
			$doc = '<!doctype html><html><head><meta charset="utf-8"><base target="_blank"><style>body{font:14px/1.6 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;color:#1d2327;margin:12px}img{max-width:100%;height:auto}</style></head><body>' . wp_kses_post( $task['contentHtml'] ) . '</body></html>';
			echo '<h3 class="dknm-collab-heading">' . esc_html__( 'Article content', 'dk-campaigns-for-collaborator' ) . '</h3>';
			echo '<iframe class="dknm-collab-content" sandbox="allow-popups allow-popups-to-escape-sandbox" referrerpolicy="no-referrer" title="' . esc_attr__( 'Article content', 'dk-campaigns-for-collaborator' ) . '" srcdoc="' . esc_attr( $doc ) . '"></iframe>';
		} elseif ( ! $task ) {
			echo '<p class="description">' . esc_html__( 'Article details are kept only for open requests.', 'dk-campaigns-for-collaborator' ) . '</p>';
		}
		$links = $actions ? DKNM_COLLAB_Actions::links( $deal, is_string( $actions ) ? $actions : '', 'button' ) : array();
		echo '<div class="dknm-collab-modal-actions">' . wp_kses( implode( ' ', $links ), DKNM_COLLAB_Actions::allowed_html() ) . ( $links ? ' ' : '' ) . '<a class="button' . ( $links ? '' : ' button-primary' ) . '" href="' . esc_url( DKNM_COLLAB_API::deal_url( $deal['id'] ) ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Review on Collaborator', 'dk-campaigns-for-collaborator' ) . ' ↗</a>';
		if ( $links ) {
			echo '<p class="description">' . esc_html__( 'Each action opens a confirm screen first; nothing is sent to Collaborator until you confirm.', 'dk-campaigns-for-collaborator' ) . '</p></div>';
		} else {
			echo '<p class="description">' . wp_kses( dknm_collab_linked( /* translators: %s: link to Collaborator */ __( 'Open the deal on %s for anything else.', 'dk-campaigns-for-collaborator' ) ), dknm_collab_link_allowed_html() ) . '</p></div>';
		}
	}

	/**
	 * Check the Ajax nonce and capability, and read the period.
	 *
	 * @return array{0:string,1:bool} Period key and whether demo data was requested.
	 */
	private static function guard() {
		check_ajax_referer( 'dknm_collab_widget', 'nonce' );
		if ( ! current_user_can( dknm_collab_capability() ) ) {
			wp_send_json_error( array( 'message' => __( 'You cannot view DK Campaigns for Collaborator data.', 'dk-campaigns-for-collaborator' ) ), 403 );
		}
		$period = DKNM_COLLAB_Stats::period( isset( $_POST['period'] ) ? sanitize_key( wp_unslash( $_POST['period'] ) ) : '' );
		return array( $period, self::demo_requested() );
	}

	/**
	 * Ajax: return the widget body for a period.
	 */
	public static function ajax_widget() {
		list( $period, $demo ) = self::guard();
		$force                 = ! empty( $_POST['refresh'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() checked it.
		update_user_meta( get_current_user_id(), 'dknm_collab_period', $period );
		ob_start();
		self::body( $period, $demo, $force && ! $demo );
		wp_send_json_success( array( 'html' => (string) ob_get_clean() ) );
	}

	/**
	 * Ajax: return one deal's modal content.
	 */
	public static function ajax_deal() {
		list( , $demo ) = self::guard();
		$id             = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$scope          = isset( $_POST['scope'] ) ? sanitize_key( wp_unslash( $_POST['scope'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$deal           = ( 'all' === $scope && ! $demo ) ? DKNM_COLLAB_Store::deal( $id, true ) : self::src_deal( self::data( $demo ), $id );
		if ( $deal ) {
			ob_start();
			self::modal( $deal, $demo ? false : ( 'all' === $scope ? 'campaigns' : 'dashboard' ) );
			wp_send_json_success( array( 'html' => (string) ob_get_clean() ) );
		}
		wp_send_json_error( array( 'message' => __( 'That deal is not in the cached list. Refresh and try again.', 'dk-campaigns-for-collaborator' ) ), 404 );
	}
}
