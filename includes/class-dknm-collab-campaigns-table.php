<?php
/**
 * WP_List_Table for Collaborator → Campaigns.
 *
 * @package DK_Campaigns_For_Collaborator
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * List table for the Campaigns screen.
 */
class DKNM_COLLAB_Campaigns_Table extends WP_List_Table {

	/**
	 * Sanitized filters for this request.
	 *
	 * @var array<string,string>
	 */
	private $args = array();

	/**
	 * Filter dropdown values and view counts.
	 *
	 * @var array<string,mixed>
	 */
	private $facets = array();

	/**
	 * Set up the list table.
	 */
	public function __construct() {
		parent::__construct(
			array(
				'singular' => 'dknm_collab_deal',
				'plural'   => 'dknm_collab_deals',
				'ajax'     => false,
			)
		);
	}

	/**
	 * Sanitized filters for this request.
	 *
	 * @return array<string,string>
	 */
	public function args() {
		if ( ! $this->args ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only list filters, whitelisted in args().
			$this->args = DKNM_COLLAB_Campaigns::args( $_GET );
		}
		return $this->args;
	}

	/**
	 * Columns of the Campaigns list.
	 *
	 * @return array<string,string>
	 */
	public function get_columns() {
		return array(
			'title'    => __( 'Title', 'dk-campaigns-for-collaborator' ),
			'id'       => __( 'Deal', 'dk-campaigns-for-collaborator' ),
			'site'     => __( 'Site', 'dk-campaigns-for-collaborator' ),
			'customer' => __( 'Customer', 'dk-campaigns-for-collaborator' ),
			'status'   => __( 'Status', 'dk-campaigns-for-collaborator' ),
			'format'   => __( 'Format', 'dk-campaigns-for-collaborator' ),
			'price'    => __( 'Price', 'dk-campaigns-for-collaborator' ),
			'index'    => __( 'Google index', 'dk-campaigns-for-collaborator' ),
			'created'  => __( 'Created', 'dk-campaigns-for-collaborator' ),
			'updated'  => __( 'Last activity', 'dk-campaigns-for-collaborator' ),
		);
	}

	/**
	 * Columns the list can be sorted by.
	 *
	 * @return array<string,array>
	 */
	protected function get_sortable_columns() {
		return array(
			'title'    => array( 'title', false ),
			'id'       => array( 'id', true ),
			'site'     => array( 'site', false ),
			'customer' => array( 'customer', false ),
			'status'   => array( 'status', false ),
			'price'    => array( 'price', true ),
			'index'    => array( 'index', true ),
			'created'  => array( 'created', true ),
			'updated'  => array( 'updated', true ),
		);
	}

	/**
	 * Column that carries the row actions.
	 *
	 * @return string
	 */
	protected function get_default_primary_column_name() {
		return 'title';
	}

	/**
	 * Message shown when no deal matches.
	 */
	public function no_items() {
		if ( DKNM_COLLAB_Sync::importing() ) {
			esc_html_e( 'Importing…', 'dk-campaigns-for-collaborator' );
			return;
		}
		esc_html_e( 'No deals match these filters.', 'dk-campaigns-for-collaborator' );
	}

	/**
	 * Load the current page of deals for the active filters.
	 */
	public function prepare_items() {
		$args         = $this->args();
		$this->facets = DKNM_COLLAB_Store::facets();
		$per_page     = $this->get_items_per_page( DKNM_COLLAB_Campaigns::OPTION, 20 );
		$page         = $this->get_pagenum();
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only sorting, whitelisted in DKNM_COLLAB_Store::campaigns().
		$orderby = isset( $_GET['orderby'] ) ? sanitize_key( wp_unslash( $_GET['orderby'] ) ) : 'created';
		$order   = isset( $_GET['order'] ) && 'asc' === sanitize_key( wp_unslash( $_GET['order'] ) ) ? 'asc' : 'desc';
		// phpcs:enable
		$total       = DKNM_COLLAB_Store::campaign_count( $args );
		$pages       = max( 1, (int) ceil( $total / $per_page ) );
		$page        = min( $page, $pages );
		$this->items = DKNM_COLLAB_Store::campaigns( $args, $orderby, $order, $per_page, ( $page - 1 ) * $per_page );
		$this->set_pagination_args(
			array(
				'total_items' => $total,
				'per_page'    => $per_page,
				'total_pages' => $pages,
			)
		);
		$this->_column_headers = array( $this->get_columns(), get_hidden_columns( $this->screen ), $this->get_sortable_columns(), 'title' );
	}

	/**
	 * Status views (All, Posted, In progress, ...) with counts.
	 *
	 * @return array<string,string>
	 */
	protected function get_views() {
		$args         = $this->args();
		$labels       = array(
			'posted'      => __( 'Posted', 'dk-campaigns-for-collaborator' ),
			'in_progress' => __( 'In progress', 'dk-campaigns-for-collaborator' ),
			'arbitration' => __( 'Arbitration', 'dk-campaigns-for-collaborator' ),
			'rejected'    => __( 'Rejected or withdrawn', 'dk-campaigns-for-collaborator' ),
		);
		$base         = DKNM_COLLAB_Campaigns::url( array_filter( array( 'site' => $args['site'] ), 'strlen' ) );
		$views        = array();
		$current      = '' === $args['view'];
		$views['all'] = sprintf(
			'<a href="%1$s"%2$s>%3$s <span class="count">(%4$s)</span></a>',
			esc_url( $base ),
			$current ? ' class="current" aria-current="page"' : '',
			esc_html__( 'All', 'dk-campaigns-for-collaborator' ),
			esc_html( number_format_i18n( (int) $this->facets['all'] ) )
		);
		foreach ( $labels as $key => $label ) {
			$n = isset( $this->facets['views'][ $key ] ) ? (int) $this->facets['views'][ $key ] : 0;
			if ( ! $n && $key !== $args['view'] ) {
				continue;
			}
			$current       = $key === $args['view'];
			$views[ $key ] = sprintf(
				'<a href="%1$s"%2$s>%3$s <span class="count">(%4$s)</span></a>',
				esc_url( add_query_arg( 'view', $key, $base ) ),
				$current ? ' class="current" aria-current="page"' : '',
				esc_html( $label ),
				esc_html( number_format_i18n( $n ) )
			);
		}
		return $views;
	}

	/**
	 * Filter dropdowns above and below the table.
	 *
	 * @param string $which Which tablenav: top or bottom.
	 */
	protected function extra_tablenav( $which ) {
		if ( 'top' !== $which ) {
			return;
		}
		$args = $this->args();
		echo '<div class="alignleft actions">';
		$this->select( 'site', __( 'Filter by site', 'dk-campaigns-for-collaborator' ), __( 'All sites', 'dk-campaigns-for-collaborator' ), $this->counted( $this->facets['sites'] ), $args['site'] );
		$months = array();
		foreach ( $this->facets['months'] as $ym ) {
			$ts            = gmmktime( 0, 0, 0, (int) substr( $ym, 4, 2 ), 1, (int) substr( $ym, 0, 4 ) );
			$months[ $ym ] = wp_date( 'F Y', $ts, new DateTimeZone( 'UTC' ) );
		}
		$this->select( 'm', __( 'Filter by month created', 'dk-campaigns-for-collaborator' ), __( 'All dates', 'dk-campaigns-for-collaborator' ), $months, $args['month'] );
		$this->select( 'status', __( 'Filter by status', 'dk-campaigns-for-collaborator' ), __( 'All statuses', 'dk-campaigns-for-collaborator' ), $this->counted( $this->facets['statuses'] ), $args['status'] );
		if ( count( $this->facets['formats'] ) > 1 || '' !== $args['format'] ) {
			$this->select( 'format', __( 'Filter by format', 'dk-campaigns-for-collaborator' ), __( 'All formats', 'dk-campaigns-for-collaborator' ), $this->counted( $this->facets['formats'] ), $args['format'] );
		}
		$this->select(
			'indexed',
			__( 'Filter by Google index', 'dk-campaigns-for-collaborator' ),
			__( 'Any index state', 'dk-campaigns-for-collaborator' ),
			array(
				'yes' => __( 'Indexed by Google', 'dk-campaigns-for-collaborator' ),
				'no'  => __( 'Posted, not indexed', 'dk-campaigns-for-collaborator' ),
			),
			$args['indexed']
		);
		submit_button( __( 'Filter', 'dk-campaigns-for-collaborator' ), '', 'filter_action', false, array( 'id' => 'dknm-collab-filter-submit' ) );
		if ( $args['site'] || $args['month'] || $args['status'] || $args['format'] || $args['indexed'] || '' !== $args['s'] ) {
			echo ' <a class="button-link dknm-collab-clear" href="' . esc_url( DKNM_COLLAB_Campaigns::url( array_filter( array( 'view' => $args['view'] ), 'strlen' ) ) ) . '">' . esc_html__( 'Clear filters', 'dk-campaigns-for-collaborator' ) . '</a>';
		}
		echo '</div>';
	}

	/**
	 * Add each value's count to its label.
	 *
	 * @param array<string,int> $values Value => count.
	 * @return array<string,string>
	 */
	private function counted( array $values ) {
		$out = array();
		foreach ( $values as $v => $n ) {
			$out[ (string) $v ] = sprintf( '%s (%s)', $v, number_format_i18n( (int) $n ) );
		}
		return $out;
	}

	/**
	 * Print one filter dropdown.
	 *
	 * @param string               $name Query argument and field name.
	 * @param string               $label Screen-reader label.
	 * @param string               $all Label of the empty choice.
	 * @param array<string,string> $options Value => label.
	 * @param string               $current Selected value.
	 */
	private function select( $name, $label, $all, array $options, $current ) {
		$id = 'dknm-collab-filter-' . $name;
		echo '<label class="screen-reader-text" for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label>';
		echo '<select name="' . esc_attr( $name ) . '" id="' . esc_attr( $id ) . '"><option value="">' . esc_html( $all ) . '</option>';
		foreach ( $options as $value => $text ) {
			echo '<option value="' . esc_attr( (string) $value ) . '"' . selected( (string) $current, (string) $value, false ) . '>' . esc_html( $text ) . '</option>';
		}
		echo '</select>';
	}

	/**
	 * Title cell with the deal's row actions.
	 *
	 * @param array $item Deal for this row.
	 * @return string
	 */
	protected function column_title( $item ) {
		$title = '' !== $item['title'] ? $item['title'] : sprintf( /* translators: %d: deal ID */ __( 'Deal #%d', 'dk-campaigns-for-collaborator' ), (int) $item['id'] );
		$out   = '<strong><button type="button" class="button-link dknm-collab-deal-open row-title" data-id="' . esc_attr( (string) $item['id'] ) . '">' . esc_html( $title ) . '</button></strong>';
		$extra = isset( $item['extra'] ) && is_array( $item['extra'] ) ? $item['extra'] : array();
		if ( ! empty( $extra['rework_reason'] ) ) {
			/* translators: %s: reason the customer gave */
			$out .= '<p class="dknm-collab-muted">' . esc_html( sprintf( __( 'Rework: %s', 'dk-campaigns-for-collaborator' ), $extra['rework_reason'] ) ) . '</p>';
		}
		$actions = array(
			'details'      => '<button type="button" class="button-link dknm-collab-deal-open" data-id="' . esc_attr( (string) $item['id'] ) . '">' . esc_html__( 'Details', 'dk-campaigns-for-collaborator' ) . '</button>',
			'collaborator' => '<a href="' . esc_url( DKNM_COLLAB_API::deal_url( $item['id'] ) ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Review on Collaborator', 'dk-campaigns-for-collaborator' ) . '</a>',
		);
		$actions = array_merge( $actions, DKNM_COLLAB_Actions::links( $item ) );
		if ( ! empty( $item['publication'] ) ) {
			$actions['view'] = '<a href="' . esc_url( $item['publication'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'View article', 'dk-campaigns-for-collaborator' ) . '</a>';
		}
		return $out . $this->row_actions( $actions );
	}

	/**
	 * Deal ID cell.
	 *
	 * @param array $item Deal for this row.
	 * @return string
	 */
	protected function column_id( $item ) {
		return '<span class="dknm-collab-muted">#' . esc_html( (string) $item['id'] ) . '</span>';
	}

	/**
	 * Status cell.
	 *
	 * @param array $item Deal for this row.
	 * @return string
	 */
	protected function column_status( $item ) {
		return '<span class="dknm-collab-pill ' . esc_attr( DKNM_COLLAB_Widget::status_class( $item['status'] ) ) . '">' . esc_html( $item['status'] ) . '</span>';
	}

	/**
	 * Price cell.
	 *
	 * @param array $item Deal for this row.
	 * @return string
	 */
	protected function column_price( $item ) {
		return '' !== $item['price'] ? esc_html( DKNM_COLLAB_Widget::money( (float) $item['amount'], $item['currency'] ? $item['currency'] : 'USD' ) ) : '—';
	}

	/**
	 * Google index cell.
	 *
	 * @param array $item Deal for this row.
	 * @return string
	 */
	protected function column_index( $item ) {
		if ( 'complete' !== ( $item['status_code'] ?? '' ) ) {
			return '<span aria-hidden="true">—</span><span class="screen-reader-text">' . esc_html__( 'Not posted', 'dk-campaigns-for-collaborator' ) . '</span>';
		}
		$idx   = ! empty( $item['index'] );
		$found = ! empty( $item['found'] );
		$out   = '<span class="dknm-collab-check ' . ( $idx ? 'is-yes' : 'is-no' ) . '"><span class="dashicons ' . ( $idx ? 'dashicons-yes-alt' : 'dashicons-minus' ) . '" aria-hidden="true"></span> ' . esc_html( $idx ? __( 'Indexed', 'dk-campaigns-for-collaborator' ) : __( 'Not indexed', 'dk-campaigns-for-collaborator' ) ) . '</span>';
		if ( ! $found ) {
			$out .= '<br><span class="dknm-collab-muted">' . esc_html__( 'Link not found', 'dk-campaigns-for-collaborator' ) . '</span>';
		}
		return $out;
	}

	/**
	 * A date cell with the full date and time as its tooltip.
	 *
	 * @param int $ts Unix timestamp, or 0 when unknown.
	 * @return string
	 */
	private function date_cell( $ts ) {
		if ( ! $ts ) {
			return '—';
		}
		$full = wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $ts );
		return '<time datetime="' . esc_attr( gmdate( 'c', (int) $ts ) ) . '" title="' . esc_attr( $full ) . '">' . esc_html( wp_date( get_option( 'date_format' ), (int) $ts ) ) . '</time>';
	}

	/**
	 * Created date cell.
	 *
	 * @param array $item Deal for this row.
	 * @return string
	 */
	protected function column_created( $item ) {
		return $this->date_cell( $item['created'] );
	}

	/**
	 * Updated date cell.
	 *
	 * @param array $item Deal for this row.
	 * @return string
	 */
	protected function column_updated( $item ) {
		return $this->date_cell( $item['updated'] );
	}

	/**
	 * Fallback cell for columns without their own method.
	 *
	 * @param array  $item Deal for this row.
	 * @param string $column_name Column key.
	 * @return string
	 */
	protected function column_default( $item, $column_name ) {
		$v = isset( $item[ $column_name ] ) ? (string) $item[ $column_name ] : '';
		return '' !== $v ? esc_html( $v ) : '—';
	}
}
