<?php
/**
 * Removes plugin data only when the owner turned on "Delete all data on uninstall".
 *
 * @package Nonprofit_Donations
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

wp_clear_scheduled_hook( 'icnd_stale_daily' );
wp_clear_scheduled_hook( 'icnd_mail_poll' );
delete_option( 'icnd_mailbox' ); // Mailbox password is always removed.
$icnd_settings = get_option( 'icnd_settings', array() );
if ( ! empty( $icnd_settings['delete_on_uninstall'] ) ) {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}icnd_donations, {$wpdb->prefix}icnd_donors, {$wpdb->prefix}icnd_events" );
	delete_option( 'icnd_settings' );
	delete_option( 'icnd_db_version' );
}
