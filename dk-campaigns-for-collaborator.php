<?php
/**
 * Plugin Name:       DK Campaigns for Collaborator
 * Description:       Collaborator.pro revenue dashboard and Campaigns list, with confirmed accept, reject, and submit actions, using your own API key.
 * Version:           1.2.1
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            DK New Media
 * Author URI:        https://dknewmedia.com/?utm_source=wordpress.org&utm_medium=plugin&utm_campaign=dk-campaigns-for-collaborator&utm_content=author
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       dk-campaigns-for-collaborator
 * Domain Path:       /languages
 *
 * @package DK_Campaigns_For_Collaborator
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'DKNM_COLLAB_VERSION', '1.2.1' );
define( 'DKNM_COLLAB_FILE', __FILE__ );
define( 'DKNM_COLLAB_DIR', plugin_dir_path( __FILE__ ) );
define( 'DKNM_COLLAB_URL', plugin_dir_url( __FILE__ ) );

require_once DKNM_COLLAB_DIR . 'includes/legacy.php';
require_once DKNM_COLLAB_DIR . 'includes/class-dknm-collab-api.php';
require_once DKNM_COLLAB_DIR . 'includes/class-dknm-collab-stats.php';
require_once DKNM_COLLAB_DIR . 'includes/class-dknm-collab-store.php';
require_once DKNM_COLLAB_DIR . 'includes/class-dknm-collab-sync.php';
require_once DKNM_COLLAB_DIR . 'includes/class-dknm-collab-settings.php';
require_once DKNM_COLLAB_DIR . 'includes/class-dknm-collab-campaigns.php';
require_once DKNM_COLLAB_DIR . 'includes/class-dknm-collab-widget.php';
require_once DKNM_COLLAB_DIR . 'includes/class-dknm-collab-actions.php';

/**
 * Link markup for the Collaborator brand in body text.
 *
 * @return string
 */
function dknm_collab_link() {
	return '<a href="https://collaborator.pro/" target="_blank" rel="noopener noreferrer">Collaborator</a>';
}

/**
 * Escape a translated string, swap its %s placeholders for the Collaborator link, and allow only that link.
 *
 * @param string $text Translated text whose placeholders are all the Collaborator link.
 * @return string
 */
function dknm_collab_linked( $text ) {
	$out = str_replace( array( '%1$s', '%s' ), dknm_collab_link(), esc_html( $text ) );
	return wp_kses( $out, dknm_collab_link_allowed_html() );
}

/**
 * Allowed HTML for the Collaborator brand link.
 *
 * @return array<string,array<string,bool>>
 */
function dknm_collab_link_allowed_html() {
	return array(
		'a' => array(
			'href'   => true,
			'target' => true,
			'rel'    => true,
		),
	);
}


/**
 * Capability required to see the widget, the DK Campaigns for Collaborator menu, and Ajax data.
 *
 * @return string
 */
function dknm_collab_capability() {
	return (string) dknm_collab_apply_filters( 'dknm_collab_capability', 'manage_options' );
}

/**
 * Suggest text for the site's privacy policy (Settings > Privacy > Policy Guide).
 */
function dknm_collab_privacy_policy() {
	if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
		return;
	}
	$content = '<h2>' . esc_html__( 'Collaborator', 'dk-campaigns-for-collaborator' ) . '</h2>'
		. '<p class="privacy-policy-tutorial">' . esc_html__( 'DK Campaigns for Collaborator sends requests from your server to collaborator.pro. It does not collect or send any data about your site visitors.', 'dk-campaigns-for-collaborator' ) . '</p>'
		. '<p><strong class="privacy-policy-tutorial">' . esc_html__( 'Suggested text:', 'dk-campaigns-for-collaborator' ) . '</strong> '
		. esc_html__( 'Our administrators connect this site to their Collaborator account with an API key. Deal details from that account (such as customer company names, prices, and article titles) are copied into this site\'s database and are visible only to administrators. When an administrator accepts, rejects, or submits a deal, that action and the details they enter are sent to collaborator.pro. No visitor data is sent to Collaborator.', 'dk-campaigns-for-collaborator' )
		. '</p>';
	wp_add_privacy_policy_content( __( 'DK Campaigns for Collaborator', 'dk-campaigns-for-collaborator' ), wp_kses_post( wpautop( $content, false ) ) );
}
add_action( 'admin_init', 'dknm_collab_privacy_policy' );

/**
 * Activation: migrate leftover MTZ data, then create the table and schedule sync.
 */
function dknm_collab_activate() {
	dknm_collab_migrate_legacy();
	DKNM_COLLAB_Sync::boot();
}

register_activation_hook( __FILE__, 'dknm_collab_activate' );
register_deactivation_hook( __FILE__, array( 'DKNM_COLLAB_Sync', 'unschedule' ) ); // Table and options stay until uninstall.

DKNM_COLLAB_Sync::init();
DKNM_COLLAB_Campaigns::init();
DKNM_COLLAB_Settings::init();
DKNM_COLLAB_Widget::init();
DKNM_COLLAB_Actions::init();
