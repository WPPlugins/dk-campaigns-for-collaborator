<?php
/**
 * Site-owner deal actions: accept, reject, submit (POST /deal/action-owner, API v2).
 *
 * Every action is an explicit admin step: manage_options, a confirm screen that shows the deal and
 * what will happen, a nonce, and one outbound POST with an Idempotency-Key. Nothing here runs from
 * cron, AJAX polling, or in bulk. Each attempt and its result is written to the action log.
 * Never use POST /deal/action (the customer endpoint).
 *
 * @package DK_Campaigns_For_Collaborator
 */

defined( 'ABSPATH' ) || exit;

/**
 * Confirmed accept, reject and submit actions for deals.
 */
final class DKNM_COLLAB_Actions {

	const ENDPOINT  = '/deal/action-owner';
	const LOG       = 'dknm_collab_action_log';  // Option, not autoloaded, newest first.
	const LOG_MAX   = 200;
	const WRITES    = 'dknm_collab_write_times'; // Transient: timestamps of writes in the last minute.
	const WRITE_MAX = 20;                  // Collaborator allows 20 writes per minute per key.
	const PARAM     = 'dknm_collab_do';          // Campaigns-screen query arg that opens the confirm screen.

	/** Status codes each action accepts (from the v2 schema). */
	const VALID = array(
		'accept' => array( 'new' ),
		'reject' => array( 'new', 'in_work' ),
		'submit' => array( 'in_work', 'rework_ready' ),
	);

	/**
	 * Register the admin-post handler and the result notice.
	 */
	public static function init() {
		add_action( 'admin_post_dknm_collab_deal_action', array( __CLASS__, 'handle' ) );
		add_action( 'admin_notices', array( __CLASS__, 'flash' ) );
	}

	/**
	 * Writes need manage_options even if the view capability was widened by the filter.
	 *
	 * @return string
	 */
	public static function capability() {
		return 'manage_options';
	}

	/**
	 * Whether the current user may change deals.
	 *
	 * @return bool
	 */
	public static function can() {
		return current_user_can( self::capability() ) && current_user_can( dknm_collab_capability() );
	}

	/**
	 * Actions valid for a deal's current (stored) status.
	 *
	 * @param array $deal Deal in the shape DKNM_COLLAB_API::normalize() returns.
	 * @return string[]
	 */
	public static function allowed( array $deal ) {
		$code = (string) ( $deal['status_code'] ?? '' );
		$out  = array();
		foreach ( self::VALID as $action => $codes ) {
			if ( in_array( $code, $codes, true ) ) {
				$out[] = $action;
			}
		}
		return $out;
	}

	/**
	 * Button and heading labels for each action.
	 *
	 * @return array<string,string>
	 */
	public static function labels() {
		return array(
			'accept' => __( 'Accept', 'dk-campaigns-for-collaborator' ),
			'reject' => __( 'Reject', 'dk-campaigns-for-collaborator' ),
			'submit' => __( 'Submit article', 'dk-campaigns-for-collaborator' ),
		);
	}

	/**
	 * Link to the confirm screen. Opening it changes nothing.
	 *
	 * @param int    $deal_id Deal ID.
	 * @param string $action Action: accept, reject or submit.
	 * @param string $back Where to return afterwards: campaigns or dashboard.
	 * @return string
	 */
	public static function url( $deal_id, $action, $back = '' ) {
		$args = array(
			self::PARAM => $action,
			'deal'      => (int) $deal_id,
		);
		if ( '' !== $back ) {
			$args['return'] = $back;
		}
		return DKNM_COLLAB_Campaigns::url( $args );
	}

	/**
	 * Links for every valid action, or an empty array.
	 *
	 * @param array  $deal Deal in the shape DKNM_COLLAB_API::normalize() returns.
	 * @param string $back Where to return afterwards: campaigns or dashboard.
	 * @param string $css_class Extra CSS classes for each link.
	 * @return array<string,string> action => HTML.
	 */
	public static function links( array $deal, $back = '', $css_class = '' ) {
		if ( ! self::can() || ! DKNM_COLLAB_API::has_key() ) {
			return array();
		}
		$labels = self::labels();
		$out    = array();
		foreach ( self::allowed( $deal ) as $action ) {
			$out[ 'dknm_collab_' . $action ] = '<a class="' . esc_attr( trim( $css_class . ' dknm-collab-act-' . $action ) ) . '" href="' . esc_url( self::url( $deal['id'], $action, $back ) ) . '">' . esc_html( $labels[ $action ] ) . '</a>';
		}
		return $out;
	}

	/* ---------- Confirm screen ---------- */

	/**
	 * True when the Campaigns screen should show a confirm screen instead of the list.
	 *
	 * @return bool
	 */
	public static function requested() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- opening the confirm screen changes nothing.
		return isset( $_GET[ self::PARAM ], $_GET['deal'] );
	}

	/**
	 * Where to go after the action: the dashboard or the Campaigns screen.
	 *
	 * @return string
	 */
	private static function return_to() {
		// phpcs:ignore WordPress.Security.NonceVerification
		$r = isset( $_REQUEST['return'] ) ? sanitize_key( wp_unslash( $_REQUEST['return'] ) ) : '';
		return 'dashboard' === $r ? 'dashboard' : 'campaigns';
	}

	/**
	 * URL of a return target.
	 *
	 * @param string $back Return target: campaigns or dashboard.
	 * @return string
	 */
	private static function return_url( $back ) {
		return 'dashboard' === $back ? admin_url( 'index.php' ) : DKNM_COLLAB_Campaigns::url();
	}

	/**
	 * Render the confirm screen for one action on one deal.
	 */
	public static function render_confirm() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only confirm screen; the POST is nonce-checked.
		$action  = isset( $_GET[ self::PARAM ] ) ? sanitize_key( wp_unslash( $_GET[ self::PARAM ] ) ) : '';
		$deal_id = isset( $_GET['deal'] ) ? absint( $_GET['deal'] ) : 0;
		$from    = isset( $_GET['from_post'] ) ? sanitize_text_field( wp_unslash( $_GET['from_post'] ) ) : '';
		// phpcs:enable
		$return = self::return_to();
		$labels = self::labels();
		echo '<div class="wrap dknm-collab-campaigns dknm-collab-confirm">';
		if ( ! self::can() ) {
			echo '<h1>' . esc_html__( 'Deal action', 'dk-campaigns-for-collaborator' ) . '</h1><div class="notice notice-error"><p>' . esc_html__( 'Only administrators can change deals on Collaborator.', 'dk-campaigns-for-collaborator' ) . '</p></div></div>';
			return;
		}
		$deal = $deal_id ? DKNM_COLLAB_Store::deal( $deal_id, true ) : null;
		if ( ! isset( $labels[ $action ] ) || ! $deal ) {
			echo '<h1>' . esc_html__( 'Deal action', 'dk-campaigns-for-collaborator' ) . '</h1><div class="notice notice-error"><p>' . esc_html__( 'That deal or action was not found. Sync and try again.', 'dk-campaigns-for-collaborator' ) . '</p></div>';
			echo '<p><a class="button" href="' . esc_url( self::return_url( $return ) ) . '">' . esc_html__( 'Back', 'dk-campaigns-for-collaborator' ) . '</a></p></div>';
			return;
		}
		$title = '' !== $deal['title'] ? $deal['title'] : sprintf( /* translators: %d: deal ID */ __( 'Deal #%d', 'dk-campaigns-for-collaborator' ), (int) $deal['id'] );
		/* translators: 1: action, e.g. Accept, 2: deal title */
		echo '<h1>' . esc_html( sprintf( __( '%1$s: %2$s', 'dk-campaigns-for-collaborator' ), $labels[ $action ], $title ) ) . '</h1>';

		$state = self::take_state( $deal_id, $action );
		if ( ! empty( $state['error'] ) ) {
			echo '<div class="notice notice-error"><p>' . esc_html( $state['error'] ) . '</p>';
			if ( ! empty( $state['fields'] ) ) {
				echo '<ul class="ul-disc">';
				foreach ( (array) $state['fields'] as $field => $msgs ) {
					foreach ( (array) $msgs as $m ) {
						echo '<li><code>' . esc_html( (string) $field ) . '</code> ' . esc_html( (string) $m ) . '</li>';
					}
				}
				echo '</ul>';
			}
			echo '</div>';
		}

		if ( ! in_array( $action, self::allowed( $deal ), true ) ) {
			/* translators: 1: action, 2: current status */
			echo '<div class="notice notice-warning"><p>' . esc_html( sprintf( __( '%1$s is not available while the deal is “%2$s”. Sync now if Collaborator shows a different status.', 'dk-campaigns-for-collaborator' ), $labels[ $action ], $deal['status'] ) ) . '</p></div>';
			self::summary( $deal );
			echo '<p><a class="button" href="' . esc_url( self::return_url( $return ) ) . '">' . esc_html__( 'Back', 'dk-campaigns-for-collaborator' ) . '</a></p></div>';
			return;
		}
		$wait = self::wait_left( $deal_id );
		if ( $wait ) {
			/* translators: %s: number of seconds */
			echo '<div class="notice notice-info"><p>' . esc_html( sprintf( __( 'Collaborator asked to wait %s more seconds before submitting this deal again.', 'dk-campaigns-for-collaborator' ), number_format_i18n( $wait ) ) ) . '</p></div>';
		}

		self::summary( $deal );
		echo '<h2>' . esc_html__( 'What will happen', 'dk-campaigns-for-collaborator' ) . '</h2>';
		echo '<form method="post" class="dknm-collab-action-form" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="dknm_collab_deal_action" />';
		echo '<input type="hidden" name="deal_id" value="' . esc_attr( (string) $deal_id ) . '" />';
		echo '<input type="hidden" name="deal_action" value="' . esc_attr( $action ) . '" />';
		echo '<input type="hidden" name="return" value="' . esc_attr( $return ) . '" />';
		// A transport failure keeps the same key so a retry can't apply twice; anything else gets a fresh one.
		$idem = ! empty( $state['idem'] ) && self::valid_uuid( $state['idem'] ) ? $state['idem'] : wp_generate_uuid4();
		echo '<input type="hidden" name="idempotency_key" value="' . esc_attr( $idem ) . '" />';
		wp_nonce_field( 'dknm_collab_deal_action_' . $deal_id . '_' . $action );
		$values = isset( $state['values'] ) && is_array( $state['values'] ) ? $state['values'] : array();

		$ok = true;
		if ( 'accept' === $action ) {
			echo '<p>' . esc_html__( 'Collaborator moves the deal to “In work”. You then publish the article on your site and come back to submit its URL. The customer’s payment stays reserved until they approve the publication.', 'dk-campaigns-for-collaborator' ) . '</p>';
		} elseif ( 'reject' === $action ) {
			$ok = self::reject_fields( $values );
		} else {
			self::submit_fields( $deal, $values, $from, $deal_id, $return );
		}
		if ( $ok ) {
			echo '<p><label><input type="checkbox" name="confirm" value="1" required /> ' . esc_html( self::confirm_text( $action, $deal ) ) . '</label></p>';
			echo '<p class="submit"><button type="submit" class="button button-primary' . ( 'reject' === $action ? ' dknm-collab-danger' : '' ) . '"' . ( $wait ? ' disabled' : '' ) . '>' . esc_html( sprintf( /* translators: %1$s: action, %2$d: deal ID */ __( '%1$s deal #%2$d on Collaborator', 'dk-campaigns-for-collaborator' ), $labels[ $action ], $deal_id ) ) . '</button> ';
			echo '<a class="button" href="' . esc_url( self::return_url( $return ) ) . '">' . esc_html__( 'Cancel', 'dk-campaigns-for-collaborator' ) . '</a></p>';
		} else {
			echo '<p><a class="button" href="' . esc_url( self::return_url( $return ) ) . '">' . esc_html__( 'Back', 'dk-campaigns-for-collaborator' ) . '</a></p>';
		}
		echo '</form></div>';
		self::enqueue_js();
	}

	/**
	 * Plain-language sentence that says what the action will do.
	 *
	 * @param string $action Action: accept, reject or submit.
	 * @param array  $deal Deal in the shape DKNM_COLLAB_API::normalize() returns.
	 * @return string
	 */
	private static function confirm_text( $action, array $deal ) {
		if ( 'accept' === $action ) {
			/* translators: %s: customer */
			return sprintf( __( 'Accept this deal from %s on Collaborator now.', 'dk-campaigns-for-collaborator' ), $deal['customer'] ? $deal['customer'] : __( 'the customer', 'dk-campaigns-for-collaborator' ) );
		}
		if ( 'reject' === $action ) {
			return __( 'Reject this deal on Collaborator now. This cannot be undone.', 'dk-campaigns-for-collaborator' );
		}
		return __( 'Submit this publication to the customer for approval on Collaborator now.', 'dk-campaigns-for-collaborator' );
	}

	/**
	 * Render the deal summary shown on the confirm screen.
	 *
	 * @param array $deal Deal in the shape DKNM_COLLAB_API::normalize() returns.
	 */
	private static function summary( array $deal ) {
		$fmt  = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		$rows = array(
			__( 'Deal', 'dk-campaigns-for-collaborator' )  => '#' . $deal['id'],
			__( 'Status', 'dk-campaigns-for-collaborator' ) => $deal['status'],
			__( 'Site', 'dk-campaigns-for-collaborator' )  => $deal['site'],
			__( 'Customer', 'dk-campaigns-for-collaborator' ) => $deal['customer'],
			__( 'Format', 'dk-campaigns-for-collaborator' ) => $deal['format'],
			__( 'Price', 'dk-campaigns-for-collaborator' ) => '' !== $deal['price'] ? DKNM_COLLAB_Widget::money( (float) $deal['amount'], $deal['currency'] ? $deal['currency'] : 'USD' ) : '',
			__( 'Article by', 'dk-campaigns-for-collaborator' ) => self::owner_writes( $deal ) ? __( 'Site owner (you write it)', 'dk-campaigns-for-collaborator' ) : __( 'Customer', 'dk-campaigns-for-collaborator' ),
			__( 'Updated', 'dk-campaigns-for-collaborator' ) => $deal['updated'] ? wp_date( $fmt, (int) $deal['updated'] ) : '',
		);
		if ( self::needs_announcement( $deal ) ) {
			$rows[ __( 'Announcement', 'dk-campaigns-for-collaborator' ) ] = __( 'Included in this deal', 'dk-campaigns-for-collaborator' );
		}
		$extra = isset( $deal['extra'] ) && is_array( $deal['extra'] ) ? $deal['extra'] : array();
		if ( ! empty( $extra['rework_reason'] ) ) {
			$rows[ __( 'Rework reason', 'dk-campaigns-for-collaborator' ) ] = $extra['rework_reason'];
		}
		echo '<table class="widefat striped dknm-collab-detail"><tbody>';
		foreach ( $rows as $label => $value ) {
			if ( '' !== (string) $value ) {
				echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td>' . esc_html( (string) $value ) . '</td></tr>';
			}
		}
		if ( ! empty( $extra['anchors'] ) && is_array( $extra['anchors'] ) ) {
			echo '<tr><th scope="row">' . esc_html__( 'Anchors', 'dk-campaigns-for-collaborator' ) . '</th><td><ul class="dknm-collab-anchors">';
			foreach ( $extra['anchors'] as $a ) {
				$text = isset( $a['anchor'] ) ? (string) $a['anchor'] : '';
				$url  = isset( $a['url'] ) ? (string) $a['url'] : '';
				echo '<li>' . esc_html( $text ) . ( $url ? ' → ' . esc_html( $url ) : '' ) . '</li>';
			}
			echo '</ul></td></tr>';
		}
		echo '<tr><th scope="row">' . esc_html__( 'On Collaborator', 'dk-campaigns-for-collaborator' ) . '</th><td><a href="' . esc_url( DKNM_COLLAB_API::deal_url( $deal['id'] ) ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Open the deal', 'dk-campaigns-for-collaborator' ) . ' ↗</a></td></tr>';
		echo '</tbody></table>';
	}

	/**
	 * Render the reason fields of the reject form.
	 *
	 * @param array $values Submitted values, used to refill the form.
	 * @return bool True when the fields were printed; false when the reasons could not be loaded.
	 */
	private static function reject_fields( array $values ) {
		$reasons = DKNM_COLLAB_API::reject_reasons();
		if ( is_wp_error( $reasons ) ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html( sprintf( /* translators: %s: error */ __( 'Could not load the reject reasons from Collaborator: %s', 'dk-campaigns-for-collaborator' ), $reasons->get_error_message() ) ) . '</p></div>';
			return false;
		}
		echo '<p>' . esc_html__( 'Collaborator cancels the deal and returns the reserved payment to the customer. The reason you choose is shown to them.', 'dk-campaigns-for-collaborator' ) . '</p>';
		$sel = isset( $values['reason'] ) ? (string) $values['reason'] : '';
		echo '<table class="form-table" role="presentation"><tr><th scope="row"><label for="dknm-collab-reason">' . esc_html__( 'Reason', 'dk-campaigns-for-collaborator' ) . '</label></th><td><select id="dknm-collab-reason" name="reason" required><option value="">' . esc_html__( '— Select —', 'dk-campaigns-for-collaborator' ) . '</option>';
		foreach ( $reasons as $code => $name ) {
			echo '<option value="' . esc_attr( $code ) . '"' . selected( $sel, $code, false ) . '>' . esc_html( $name ) . '</option>';
		}
		echo '</select></td></tr>';
		echo '<tr><th scope="row"><label for="dknm-collab-reason-other">' . esc_html__( 'Note to the customer', 'dk-campaigns-for-collaborator' ) . '</label></th><td><textarea id="dknm-collab-reason-other" name="reason_other" rows="3" class="large-text" maxlength="200">' . esc_textarea( (string) ( $values['reason_other'] ?? '' ) ) . '</textarea><p class="description">' . esc_html__( 'Required when the reason is “Other”. Up to 200 characters, plain text, no emoji.', 'dk-campaigns-for-collaborator' ) . '</p></td></tr></table>';
		return true;
	}

	/**
	 * Render the published URL and article fields of the submit form.
	 *
	 * @param array  $deal Deal in the shape DKNM_COLLAB_API::normalize() returns.
	 * @param array  $values Submitted values, used to refill the form.
	 * @param string $from Post ID or URL the request came from, if any.
	 * @param int    $deal_id Deal ID.
	 * @param string $back Return target: campaigns or dashboard.
	 */
	private static function submit_fields( array $deal, array $values, $from, $deal_id, $back ) {
		$owner = self::owner_writes( $deal );
		$ann   = self::needs_announcement( $deal );
		$post  = self::match_post( $deal, $from );
		$pre   = array(
			'published_url'    => $post && 'publish' === $post->post_status ? (string) get_permalink( $post ) : (string) $deal['publication'],
			'announcement_url' => home_url( '/' ), // We announce every post on the home page; editable, still required.
			'name'             => $post ? html_entity_decode( get_the_title( $post ), ENT_QUOTES, 'UTF-8' ) : '',
			'content_html'     => $post && $owner ? self::post_html( $post ) : '',
		);
		foreach ( $pre as $k => $v ) {
			if ( isset( $values[ $k ] ) && '' !== $values[ $k ] ) {
				$pre[ $k ] = (string) $values[ $k ];
			}
		}
		echo '<p>' . esc_html__( 'Collaborator loads the published page, checks that it is on the deal’s site (a subdomain counts as another site) and that it contains every anchor link listed above, then moves the deal to “Pending approval” for the customer. If a check fails, nothing changes and you can fix the page and submit again.', 'dk-campaigns-for-collaborator' ) . '</p>';
		if ( $ann ) {
			echo '<p>' . esc_html__( 'This deal includes an announcement, so its URL is required and the announcement page must link to the article.', 'dk-campaigns-for-collaborator' ) . '</p>';
		}
		$lookup = DKNM_COLLAB_Campaigns::url(
			array(
				self::PARAM => 'submit',
				'deal'      => $deal_id,
				'return'    => $back,
			)
		);
		echo '<table class="form-table" role="presentation">';
		echo '<tr><th scope="row">' . esc_html__( 'WordPress post', 'dk-campaigns-for-collaborator' ) . '</th><td>';
		if ( $post ) {
			/* translators: 1: post title, 2: post status */
			echo '<p>' . esc_html( sprintf( __( 'Prefilled from “%1$s” (%2$s).', 'dk-campaigns-for-collaborator' ), get_the_title( $post ), $post->post_status ) ) . ' <a href="' . esc_url( (string) get_edit_post_link( $post->ID ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'Edit post', 'dk-campaigns-for-collaborator' ) . '</a></p>';
			if ( 'publish' !== $post->post_status ) {
				echo '<p class="description">' . esc_html__( 'The post is not published yet. Publish it first; this plugin never publishes or changes posts.', 'dk-campaigns-for-collaborator' ) . '</p>';
			}
		} else {
			echo '<p class="description">' . esc_html__( 'No matching post found. Enter a post ID or URL to prefill the fields.', 'dk-campaigns-for-collaborator' ) . '</p>';
		}
		echo '<input type="text" class="regular-text" id="dknm-collab-from-post" value="' . esc_attr( $from ) . '" placeholder="' . esc_attr__( 'Post ID or URL', 'dk-campaigns-for-collaborator' ) . '" /> <button type="button" class="button" id="dknm-collab-prefill" data-url="' . esc_url( $lookup ) . '">' . esc_html__( 'Prefill', 'dk-campaigns-for-collaborator' ) . '</button></td></tr>';
		echo '<tr><th scope="row"><label for="dknm-collab-published-url">' . esc_html__( 'Published URL', 'dk-campaigns-for-collaborator' ) . '</label></th><td><input type="url" id="dknm-collab-published-url" name="published_url" class="large-text" maxlength="1000" required value="' . esc_attr( $pre['published_url'] ) . '" />';
		/* translators: %s: site domain */
		echo '<p class="description">' . esc_html( sprintf( __( 'Full URL including https://, on %s.', 'dk-campaigns-for-collaborator' ), $deal['site'] ) ) . '</p></td></tr>';
		if ( $ann ) {
			echo '<tr><th scope="row"><label for="dknm-collab-announcement-url">' . esc_html__( 'Announcement URL', 'dk-campaigns-for-collaborator' ) . '</label></th><td><input type="url" id="dknm-collab-announcement-url" name="announcement_url" class="large-text" maxlength="255" required value="' . esc_url( $pre['announcement_url'] ) . '" /><p class="description">' . esc_html__( 'Prefilled with your home page; change it if the announcement lives elsewhere. Required.', 'dk-campaigns-for-collaborator' ) . '</p></td></tr>';
		}
		if ( $owner ) {
			echo '<tr><th scope="row"><label for="dknm-collab-name">' . esc_html__( 'Article title', 'dk-campaigns-for-collaborator' ) . '</label></th><td><input type="text" id="dknm-collab-name" name="name" class="large-text" maxlength="255" required value="' . esc_attr( $pre['name'] ) . '" /></td></tr>';
			echo '<tr><th scope="row"><label for="dknm-collab-content">' . esc_html__( 'Article HTML', 'dk-campaigns-for-collaborator' ) . '</label></th><td><textarea id="dknm-collab-content" name="content_html" rows="14" class="large-text code" required>' . esc_textarea( $pre['content_html'] ) . '</textarea><p class="description">' . esc_html__( 'You wrote this article, so Collaborator needs its title and HTML (up to 64 KB). Links must be full http(s) URLs; no emoji.', 'dk-campaigns-for-collaborator' ) . '</p></td></tr>';
		}
		echo '</table>';
	}

	/**
	 * Enqueue the confirm screen's script.
	 */
	private static function enqueue_js() {
		wp_enqueue_script( 'dknm-collab-actions', DKNM_COLLAB_URL . 'assets/actions.js', array(), DKNM_COLLAB_VERSION, true );
	}

	/**
	 * HTML the action links may contain (for wp_kses at the call site).
	 *
	 * @return array<string,array<string,bool>>
	 */
	public static function allowed_html() {
		return array(
			'a' => array(
				'class' => true,
				'href'  => true,
			),
		);
	}

	/* ---------- Deal helpers ---------- */

	/**
	 * Whether the deal needs an article written by the site owner.
	 *
	 * @param array $deal Deal in the shape DKNM_COLLAB_API::normalize() returns.
	 * @return bool
	 */
	public static function owner_writes( array $deal ) {
		return 'owner_article' === ( $deal['extra']['publication_type'] ?? '' );
	}

	/**
	 * Null price components are omitted, so presence (even 0.00) means an announcement is included.
	 *
	 * @param array $deal Deal in the shape DKNM_COLLAB_API::normalize() returns.
	 * @return bool
	 */
	public static function needs_announcement( array $deal ) {
		return is_array( $deal['prices'] ?? null ) && array_key_exists( 'priceAnnouncement', $deal['prices'] );
	}

	/**
	 * The WordPress post that most likely holds this deal: an explicit ID/URL, the published URL,
	 * the task slug, then an exact title match. Read-only.
	 *
	 * @param array  $deal Deal in the shape DKNM_COLLAB_API::normalize() returns.
	 * @param string $from Post ID or URL the request came from, if any.
	 * @return WP_Post|null
	 */
	public static function match_post( array $deal, $from = '' ) {
		$from = trim( (string) $from );
		$id   = 0;
		if ( '' !== $from ) {
			$id = ctype_digit( $from ) ? (int) $from : url_to_postid( esc_url_raw( $from ) );
		}
		if ( ! $id && ! empty( $deal['publication'] ) ) {
			$id = url_to_postid( (string) $deal['publication'] );
		}
		if ( ! $id && ! empty( $deal['task']['url'] ) ) {
			$slug = sanitize_title( basename( untrailingslashit( (string) wp_parse_url( (string) $deal['task']['url'], PHP_URL_PATH ) ) ) );
			if ( '' !== $slug ) {
				$found = get_posts(
					array(
						'name'        => $slug,
						'post_type'   => 'post',
						'post_status' => array( 'publish', 'future', 'draft', 'pending', 'private' ),
						'numberposts' => 1,
						'fields'      => 'ids',
					)
				);
				$id    = $found ? (int) $found[0] : 0;
			}
		}
		if ( ! $id && '' !== (string) $deal['title'] ) {
			$found = get_posts(
				array(
					'title'       => (string) $deal['title'],
					'post_type'   => 'post',
					'post_status' => array( 'publish', 'future', 'draft', 'pending', 'private' ),
					'numberposts' => 1,
					'fields'      => 'ids',
				)
			);
			$id    = $found ? (int) $found[0] : 0;
		}
		$post = $id ? get_post( $id ) : null;
		return ( $post instanceof WP_Post && current_user_can( 'edit_post', $post->ID ) ) ? $post : null;
	}

	/**
	 * Rendered body without theme/plugin content filters (no ads, CTAs or tracking).
	 *
	 * @param WP_Post $post Post to render.
	 * @return string
	 */
	private static function post_html( WP_Post $post ) {
		$html = has_blocks( $post->post_content ) ? do_blocks( $post->post_content ) : wpautop( $post->post_content );
		$html = preg_replace( '/<!--.*?-->/s', '', (string) $html );
		return trim( wp_kses_post( (string) $html ) );
	}

	/* ---------- POST handler ---------- */

	/**
	 * Handle the confirm form: validate, send one POST to Collaborator, store the result, and redirect.
	 */
	public static function handle() {
		$deal_id = isset( $_POST['deal_id'] ) ? absint( $_POST['deal_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified below.
		$action  = isset( $_POST['deal_action'] ) ? sanitize_key( wp_unslash( $_POST['deal_action'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( ! self::can() ) {
			wp_die( esc_html__( 'Only administrators can change deals on Collaborator.', 'dk-campaigns-for-collaborator' ), 403 );
		}
		check_admin_referer( 'dknm_collab_deal_action_' . $deal_id . '_' . $action );
		$return = self::return_to();
		$back   = self::url( $deal_id, $action, $return );
		$values = self::posted_values( $action );

		$fail = function ( $message, array $fields = array(), $keep_key = '' ) use ( $deal_id, $action, $values, $back ) {
			self::put_state(
				$deal_id,
				$action,
				array(
					'error'  => $message,
					'fields' => $fields,
					'values' => $values,
					'idem'   => $keep_key,
				)
			);
			wp_safe_redirect( $back );
			exit;
		};

		if ( empty( $_POST['confirm'] ) ) {
			$fail( __( 'Tick the confirmation box to send this action.', 'dk-campaigns-for-collaborator' ) );
		}
		$deal = DKNM_COLLAB_Store::deal( $deal_id, true );
		if ( ! $deal || ! isset( self::VALID[ $action ] ) ) {
			$fail( __( 'That deal or action was not found. Sync and try again.', 'dk-campaigns-for-collaborator' ) );
		}
		if ( ! in_array( $action, self::allowed( $deal ), true ) ) {
			/* translators: %s: status */
			$fail( sprintf( __( 'This action is not available while the deal is “%s”.', 'dk-campaigns-for-collaborator' ), $deal['status'] ) );
		}
		$idem = isset( $_POST['idempotency_key'] ) ? sanitize_text_field( wp_unslash( $_POST['idempotency_key'] ) ) : '';
		if ( ! self::valid_uuid( $idem ) ) {
			$fail( __( 'The form expired. Review it and send again.', 'dk-campaigns-for-collaborator' ) );
		}
		$body = self::build_body( $deal, $action, $values );
		if ( is_wp_error( $body ) ) {
			$fail( $body->get_error_message(), (array) $body->get_error_data() );
		}
		$wait = max( DKNM_COLLAB_API::write_backoff_left(), self::local_write_wait(), 'submit' === $action ? self::wait_left( $deal_id ) : 0 );
		if ( $wait ) {
			/* translators: %s: seconds */
			$fail( sprintf( __( 'Collaborator’s write limit was reached. Nothing was sent. Try again in %s seconds.', 'dk-campaigns-for-collaborator' ), number_format_i18n( $wait ) ) );
		}

		self::note_write();
		$res     = DKNM_COLLAB_API::post( self::ENDPOINT, $body, $idem );
		$outcome = self::interpret( $res, $action );
		self::log( $deal, $action, $body, $idem, $res, $outcome );

		if ( 'ok' === $outcome['type'] ) {
			DKNM_COLLAB_Store::set_status( $deal_id, $outcome['code'], $outcome['label'] );
			if ( 'submit' === $action ) {
				DKNM_COLLAB_Store::set_publication( $deal_id, (string) ( $body['published_url'] ?? '' ) );
				DKNM_COLLAB_Store::set_extra( $deal_id, array_filter( array( 'announcement_url' => $body['announcement_url'] ?? '' ) ) );
			}
			delete_transient( 'dknm_collab_retry_' . $deal_id );
			self::flash_set( 'success', $outcome['message'] );
			wp_safe_redirect( self::return_url( $return ) );
			exit;
		}
		if ( 'stale' === $outcome['type'] ) {
			DKNM_COLLAB_Sync::refresh(); // One read so the list shows Collaborator's real status.
		}
		if ( 'retry' === $outcome['type'] && $outcome['wait'] ) {
			set_transient( 'dknm_collab_retry_' . $deal_id, time() + $outcome['wait'], $outcome['wait'] );
		}
		$fail( $outcome['message'], $outcome['fields'], 'unknown' === $outcome['type'] ? $idem : '' );
	}

	/**
	 * Sanitized form values for an action (kept to refill the form after an error).
	 *
	 * @param string $action Action: accept, reject or submit.
	 * @return array<string,string>
	 */
	private static function posted_values( $action ) {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- handle() verifies the nonce before using these.
		$v = array();
		if ( 'reject' === $action ) {
			$v['reason']       = isset( $_POST['reason'] ) ? sanitize_key( wp_unslash( $_POST['reason'] ) ) : '';
			$v['reason_other'] = isset( $_POST['reason_other'] ) ? trim( sanitize_textarea_field( wp_unslash( $_POST['reason_other'] ) ) ) : '';
		} elseif ( 'submit' === $action ) {
			$v['published_url']    = isset( $_POST['published_url'] ) ? self::clean_url( sanitize_text_field( wp_unslash( $_POST['published_url'] ) ) ) : '';
			$v['announcement_url'] = isset( $_POST['announcement_url'] ) ? self::clean_url( sanitize_text_field( wp_unslash( $_POST['announcement_url'] ) ) ) : '';
			$v['name']             = isset( $_POST['name'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['name'] ) ) ) : '';
			$v['content_html']     = isset( $_POST['content_html'] ) ? trim( wp_kses_post( wp_unslash( $_POST['content_html'] ) ) ) : '';
		}
		// phpcs:enable
		return $v;
	}

	/**
	 * A full http(s) URL or an empty string (so a missing or malformed value fails the required check).
	 *
	 * @param string $raw Posted value (unslashed and sanitized).
	 * @return string
	 */
	private static function clean_url( $raw ) {
		$raw = trim( (string) $raw );
		if ( ! preg_match( '#^https?://[^\s/?\#]+#i', $raw ) ) {
			return '';
		}
		return esc_url_raw( $raw, array( 'http', 'https' ) );
	}

	/**
	 * The JSON body for POST /deal/action-owner, validated against the v2 schema limits.
	 *
	 * @param array  $deal Deal in the shape DKNM_COLLAB_API::normalize() returns.
	 * @param string $action Action: accept, reject or submit.
	 * @param array  $v Sanitized form values.
	 * @return array<string,mixed>|WP_Error Error data holds per-field messages.
	 */
	public static function build_body( array $deal, $action, array $v ) {
		$body = array(
			'deal_id' => (int) $deal['id'],
			'action'  => $action,
		);
		$err  = array();
		if ( 'reject' === $action ) {
			$reasons = DKNM_COLLAB_API::reject_reasons();
			if ( is_wp_error( $reasons ) ) {
				return new WP_Error( 'dknm_collab_reasons', $reasons->get_error_message() );
			}
			if ( '' === $v['reason'] || ! isset( $reasons[ $v['reason'] ] ) ) {
				$err['reason'][] = __( 'Choose a reason.', 'dk-campaigns-for-collaborator' );
			}
			$body['reason'] = $v['reason'];
			if ( 'other' === $v['reason'] ) { // reason_other is sent only with the "other" reason.
				if ( '' === $v['reason_other'] ) {
					$err['reason_other'][] = __( 'Explain the reason when you choose “Other”.', 'dk-campaigns-for-collaborator' );
				}
				if ( mb_strlen( $v['reason_other'] ) > 200 ) {
					$err['reason_other'][] = __( 'Use 200 characters or fewer.', 'dk-campaigns-for-collaborator' );
				}
				if ( self::has_emoji( $v['reason_other'] ) ) {
					$err['reason_other'][] = __( 'Remove emoji.', 'dk-campaigns-for-collaborator' );
				}
				$body['reason_other'] = $v['reason_other'];
			}
		} elseif ( 'submit' === $action ) {
			if ( '' === $v['published_url'] ) {
				$err['published_url'][] = __( 'Enter the full URL of the published article.', 'dk-campaigns-for-collaborator' );
			} elseif ( strlen( $v['published_url'] ) > 1000 ) {
				$err['published_url'][] = __( 'The URL is longer than 1000 characters.', 'dk-campaigns-for-collaborator' );
			}
			$body['published_url'] = $v['published_url'];
			if ( self::needs_announcement( $deal ) ) {
				if ( '' === $v['announcement_url'] ) {
					$err['announcement_url'][] = __( 'This deal includes an announcement; enter its URL.', 'dk-campaigns-for-collaborator' );
				} elseif ( strlen( $v['announcement_url'] ) > 255 ) {
					$err['announcement_url'][] = __( 'The URL is longer than 255 characters.', 'dk-campaigns-for-collaborator' );
				}
				$body['announcement_url'] = $v['announcement_url'];
			}
			if ( self::owner_writes( $deal ) ) {
				if ( '' === $v['name'] ) {
					$err['name'][] = __( 'Enter the article title.', 'dk-campaigns-for-collaborator' );
				} elseif ( mb_strlen( $v['name'] ) > 255 ) {
					$err['name'][] = __( 'Use 255 characters or fewer.', 'dk-campaigns-for-collaborator' );
				}
				if ( '' === $v['content_html'] ) {
					$err['content_html'][] = __( 'Paste the article HTML.', 'dk-campaigns-for-collaborator' );
				} elseif ( strlen( $v['content_html'] ) > 65535 ) {
					$err['content_html'][] = __( 'The article HTML is larger than 64 KB.', 'dk-campaigns-for-collaborator' );
				}
				foreach ( array( 'name', 'content_html' ) as $k ) {
					if ( self::has_emoji( $v[ $k ] ) ) {
						$err[ $k ][] = __( 'Remove emoji.', 'dk-campaigns-for-collaborator' );
					}
				}
				$body['name']         = $v['name'];
				$body['content_html'] = $v['content_html'];
			}
			foreach ( array( 'published_url', 'announcement_url' ) as $k ) {
				if ( ! empty( $body[ $k ] ) && self::has_emoji( $body[ $k ] ) ) {
					$err[ $k ][] = __( 'Remove emoji.', 'dk-campaigns-for-collaborator' );
				}
			}
		}
		if ( $err ) {
			return new WP_Error( 'dknm_collab_invalid', __( 'Fix the highlighted fields. Nothing was sent to Collaborator.', 'dk-campaigns-for-collaborator' ), $err );
		}
		return $body;
	}

	/**
	 * Map an HTTP outcome to what the admin sees.
	 *
	 * @param array  $res Outcome of DKNM_COLLAB_API::post().
	 * @param string $action Action: accept, reject or submit.
	 * @return array{type:string,message:string,fields:array,code:string,label:string,wait:int}
	 */
	public static function interpret( array $res, $action ) {
		$out    = array(
			'type'    => 'error',
			'message' => '',
			'fields'  => array(),
			'code'    => '',
			'label'   => '',
			'wait'    => 0,
		);
		$b      = $res['body'];
		$detail = isset( $b['detail'] ) && is_string( $b['detail'] ) ? sanitize_text_field( $b['detail'] ) : '';
		$codes  = array( 'new', 'in_work', 'ready', 'rework_ready', 'arbitration', 'complete', 'reject', 'reject_client', 'reject_arbitration' );
		if ( isset( $b['errors'] ) && is_array( $b['errors'] ) ) {
			foreach ( $b['errors'] as $field => $msgs ) {
				$out['fields'][ sanitize_key( (string) $field ) ] = array_map( 'sanitize_text_field', array_map( 'strval', (array) $msgs ) );
			}
		}
		$code = (int) $res['code'];
		if ( 0 === $code ) {
			$out['type']    = 'unknown';
			$out['message'] = sprintf( /* translators: %s: transport error */ __( 'No answer from Collaborator (%s). The action may or may not have been applied. Open the deal on Collaborator or Sync now before trying again; sending this same form again is safe because it reuses the same request key.', 'dk-campaigns-for-collaborator' ), sanitize_text_field( $res['transport'] ) );
			return $out;
		}
		if ( 200 === $code && ! empty( $b['success'] ) && isset( $b['new_status_code'] ) && in_array( $b['new_status_code'], $codes, true ) ) {
			$labels       = array(
				'accept' => __( 'accepted', 'dk-campaigns-for-collaborator' ),
				'reject' => __( 'rejected', 'dk-campaigns-for-collaborator' ),
				'submit' => __( 'submitted', 'dk-campaigns-for-collaborator' ),
			);
			$out['type']  = 'ok';
			$out['code']  = (string) $b['new_status_code'];
			$out['label'] = isset( $b['new_status'] ) && is_string( $b['new_status'] ) && '' !== $b['new_status'] ? sanitize_text_field( $b['new_status'] ) : $out['code'];
			/* translators: 1: deal ID, 2: accepted/rejected/submitted, 3: new status */
			$out['message'] = sprintf( __( 'Deal #%1$d was %2$s. Collaborator status: %3$s.', 'dk-campaigns-for-collaborator' ), (int) ( $b['deal_id'] ?? 0 ), $labels[ $action ] ?? $action, $out['label'] );
			return $out;
		}
		switch ( $code ) {
			case 200:
				$out['type']    = 'unknown';
				$out['message'] = __( 'Collaborator answered without a clear result. Sync now and check the deal before trying again.', 'dk-campaigns-for-collaborator' );
				break;
			case 409:
				$out['type']    = 'stale';
				$out['message'] = __( 'Collaborator refused the action and nothing changed: the deal’s status does not allow it, the offer is inactive, or another change is pending. The list was refreshed.', 'dk-campaigns-for-collaborator' );
				break;
			case 422:
				$out['message'] = __( 'Collaborator rejected the request and nothing changed. Fix the page or the fields below, then submit again.', 'dk-campaigns-for-collaborator' );
				break;
			case 503:
				$out['type'] = 'retry';
				$out['wait'] = max( 1, min( 3600, (int) $res['retry_after'] ) );
				/* translators: %s: seconds */
				$out['message'] = sprintf( __( 'Collaborator could not load the published or announcement page, so nothing changed. Make sure it is public and try again in %s seconds.', 'dk-campaigns-for-collaborator' ), number_format_i18n( $out['wait'] ) );
				break;
			case 429:
				$out['type'] = 'retry';
				/* translators: %s: seconds */
				$out['message'] = sprintf( __( 'Collaborator’s write limit (20 per minute) was reached. Nothing changed. Try again in %s seconds.', 'dk-campaigns-for-collaborator' ), number_format_i18n( max( 1, DKNM_COLLAB_API::write_backoff_left() ) ) );
				break;
			case 401:
				$out['message'] = __( 'Collaborator did not accept the API key. Check it under Collaborator → Settings.', 'dk-campaigns-for-collaborator' );
				break;
			case 403:
				$out['message'] = __( 'Collaborator refused access: API access is unavailable, the account is blocked or paused, or the email is not confirmed.', 'dk-campaigns-for-collaborator' );
				break;
			case 404:
				$out['message'] = __( 'Collaborator does not know this deal on your account. Sync now.', 'dk-campaigns-for-collaborator' );
				break;
			default:
				/* translators: %d: HTTP status */
				$out['message'] = $code >= 500 ? __( 'Collaborator hit an error and rolled the action back. Sync now and check the deal before trying again.', 'dk-campaigns-for-collaborator' ) : sprintf( __( 'Collaborator returned HTTP %d. Nothing was changed.', 'dk-campaigns-for-collaborator' ), $code );
		}
		if ( '' !== $detail ) {
			$out['message'] .= ' ' . $detail;
		}
		return $out;
	}

	/* ---------- Rate, state, log ---------- */

	/**
	 * Whether a string is a version 4 UUID.
	 *
	 * @param mixed $s Value to test.
	 * @return bool
	 */
	public static function valid_uuid( $s ) {
		return is_string( $s ) && (bool) preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $s );
	}

	/**
	 * Whether a string contains an emoji, which Collaborator rejects in notes.
	 *
	 * @param string $s Text to test.
	 * @return bool
	 */
	public static function has_emoji( $s ) {
		return (bool) preg_match( '/[\x{1F000}-\x{1FAFF}\x{2600}-\x{27BF}\x{FE0F}\x{200D}\x{1F1E6}-\x{1F1FF}]/u', (string) $s );
	}

	/**
	 * Seconds to wait before another write is allowed by the local 20-per-minute limit.
	 *
	 * @return int
	 */
	private static function local_write_wait() {
		$times = array_filter(
			(array) get_transient( self::WRITES ),
			static function ( $t ) {
				return (int) $t > time() - 60;
			}
		);
		if ( count( $times ) < self::WRITE_MAX ) {
			return 0;
		}
		return max( 1, (int) min( $times ) + 60 - time() );
	}

	/**
	 * Record a write for the local per-minute limit.
	 */
	private static function note_write() {
		$times   = array_filter(
			(array) get_transient( self::WRITES ),
			static function ( $t ) {
				return (int) $t > time() - 60;
			}
		);
		$times[] = time();
		set_transient( self::WRITES, array_values( $times ), MINUTE_IN_SECONDS );
	}

	/**
	 * Seconds left on a deal's retry wait.
	 *
	 * @param int $deal_id Deal ID.
	 * @return int
	 */
	private static function wait_left( $deal_id ) {
		$until = (int) get_transient( 'dknm_collab_retry_' . (int) $deal_id );
		return $until > time() ? $until - time() : 0;
	}

	/**
	 * Transient key that keeps one user's confirm form state for a deal and action.
	 *
	 * @param int    $deal_id Deal ID.
	 * @param string $action Action: accept, reject or submit.
	 * @return string
	 */
	private static function state_key( $deal_id, $action ) {
		return 'dknm_collab_act_' . get_current_user_id() . '_' . (int) $deal_id . '_' . $action;
	}

	/**
	 * Keep the confirm form state (errors, values, idempotency key) for the next render.
	 *
	 * @param int    $deal_id Deal ID.
	 * @param string $action Action: accept, reject or submit.
	 * @param array  $state Form state to keep: error, fields, values, idempotency key.
	 */
	private static function put_state( $deal_id, $action, array $state ) {
		set_transient( self::state_key( $deal_id, $action ), $state, 30 * MINUTE_IN_SECONDS );
	}

	/**
	 * Read and clear the saved confirm form state.
	 *
	 * @param int    $deal_id Deal ID.
	 * @param string $action Action: accept, reject or submit.
	 * @return array
	 */
	private static function take_state( $deal_id, $action ) {
		$key   = self::state_key( $deal_id, $action );
		$state = get_transient( $key );
		delete_transient( $key );
		return is_array( $state ) ? $state : array();
	}

	/**
	 * Queue a result notice for the current user.
	 *
	 * @param string $type Notice type: success or error.
	 * @param string $message Notice text.
	 */
	public static function flash_set( $type, $message ) {
		set_transient(
			'dknm_collab_flash_' . get_current_user_id(),
			array(
				'type'    => $type,
				'message' => $message,
			),
			10 * MINUTE_IN_SECONDS
		);
	}

	/**
	 * Show and clear the queued result notice.
	 */
	public static function flash() {
		if ( ! is_user_logged_in() ) {
			return;
		}
		$key = 'dknm_collab_flash_' . get_current_user_id();
		$f   = get_transient( $key );
		if ( ! is_array( $f ) || empty( $f['message'] ) ) {
			return;
		}
		delete_transient( $key );
		echo '<div class="notice notice-' . esc_attr( 'success' === $f['type'] ? 'success' : 'error' ) . ' is-dismissible"><p>' . esc_html( (string) $f['message'] ) . '</p></div>';
	}

	/**
	 * Audit entry: who, what, when, the result. Article HTML and the API key are never stored.
	 *
	 * @param array  $deal Deal in the shape DKNM_COLLAB_API::normalize() returns.
	 * @param string $action Action: accept, reject or submit.
	 * @param array  $body JSON body that was sent.
	 * @param string $idem Idempotency-Key that was sent.
	 * @param array  $res Outcome of DKNM_COLLAB_API::post().
	 * @param array  $outcome Result of self::interpret().
	 */
	private static function log( array $deal, $action, array $body, $idem, array $res, array $outcome ) {
		$user = wp_get_current_user();
		$sent = array_intersect_key( $body, array_flip( array( 'reason', 'reason_other', 'published_url', 'announcement_url', 'name' ) ) );
		if ( isset( $body['content_html'] ) ) {
			$sent['content_html_bytes'] = strlen( (string) $body['content_html'] );
		}
		$entry = array(
			'time'        => time(),
			'user_id'     => (int) $user->ID,
			'user'        => (string) $user->user_login,
			'deal_id'     => (int) $deal['id'],
			'site'        => (string) $deal['site'],
			'title'       => mb_substr( (string) $deal['title'], 0, 200 ),
			'action'      => $action,
			'from_status' => (string) $deal['status_code'],
			'sent'        => $sent,
			'idem'        => $idem,
			'http'        => (int) $res['code'],
			'result'      => $outcome['type'],
			'new_status'  => $outcome['code'],
			'message'     => mb_substr( $outcome['message'], 0, 500 ),
		);
		$log   = get_option( self::LOG, array() );
		$log   = is_array( $log ) ? $log : array();
		array_unshift( $log, $entry );
		update_option( self::LOG, array_slice( $log, 0, self::LOG_MAX ), false );
		/**
		 * Fires after every owner action attempt (success or not).
		 *
		 * @param array $entry Audit entry.
		 */
		do_action( 'dknm_collab_deal_action_logged', $entry );
	}

	/**
	 * Entries of the action log, newest first.
	 *
	 * @param int $limit Maximum number of entries.
	 * @return array<int,array<string,mixed>> Newest first.
	 */
	public static function log_entries( $limit = 25 ) {
		$log = get_option( self::LOG, array() );
		return is_array( $log ) ? array_slice( $log, 0, $limit ) : array();
	}
}
