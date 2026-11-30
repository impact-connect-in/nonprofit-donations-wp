<?php
/**
 * Plugin Name:       Impact Connect Nonprofits Donation
 * Description:       Donations go straight to your NGO bank account by UPI. No middleman, no cut, no WooCommerce. Built for Indian nonprofits.
 * Version: 1.0.7
 * Requires at least: 6.6
 * Requires PHP:      7.4
 * Author:            Impact Connect
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       impact-connect-nonprofits-donation
 *
 * @package Nonprofit_Donations
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'ICND_VERSION', '1.0.7' );
define( 'ICND_FILE', __FILE__ );
define( 'ICND_DIR', plugin_dir_path( __FILE__ ) );
define( 'ICND_URL', plugin_dir_url( __FILE__ ) );

require_once ICND_DIR . 'class-icnd-assets.php';
require_once ICND_DIR . 'class-icnd-db.php';
require_once ICND_DIR . 'class-icnd-settings.php';
require_once ICND_DIR . 'class-icnd-rest.php';
require_once ICND_DIR . 'class-icnd-block.php';
require_once ICND_DIR . 'class-icnd-admin.php';
require_once ICND_DIR . 'class-icnd-reg.php';
require_once ICND_DIR . 'class-icnd-receipt.php';
require_once ICND_DIR . 'class-icnd-cause.php';
require_once ICND_DIR . 'class-icnd-alerts.php';
require_once ICND_DIR . 'class-icnd-access.php';
require_once ICND_DIR . 'class-icnd-reports.php';
require_once ICND_DIR . 'class-icnd-bank.php';
require_once ICND_DIR . 'class-icnd-record.php';
require_once ICND_DIR . 'class-icnd-proof.php';
require_once ICND_DIR . 'class-icnd-tpl.php';
require_once ICND_DIR . 'class-icnd-mail.php';
require_once ICND_DIR . 'class-icnd-mailbox.php';
require_once ICND_DIR . 'class-icnd-flow.php';
require_once ICND_DIR . 'class-icnd-ui.php';

register_activation_hook( __FILE__, array( 'ICND_DB', 'install' ) );

add_action(
	'plugins_loaded',
	function () {
		ICND_DB::maybe_upgrade();
		ICND_REST::init();
		ICND_Block::init();
		ICND_Reg::init();
		ICND_Receipt::init();
		ICND_Cause::init();
		// Not admin-only: the donor alert fires from the public REST call and the cron jobs run outside wp-admin.
		ICND_Alerts::init();
		ICND_Tpl::init();
		ICND_Mailbox::init();
		ICND_Flow::init();
		ICND_Proof::boot();
		ICND_Mail::init();
		if ( is_admin() ) {
			ICND_Admin::init();
			ICND_Access::init();
			ICND_Reports::init();
			ICND_Bank::init();
			ICND_Record::init();
			ICND_Proof::init();
			ICND_UI::init();
		}
	}
);
