<?php
/**
 * Exercise the actual uninstall lifecycle on the disposable CI browser site.
 *
 * @package CampaignBridge\Tests
 */

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	exit;
}

if ( 'seed' === ( $args[0] ?? '' ) ) {
	update_option( 'campaignbridge_uninstall_probe', 'plugin data' );
	update_option( 'campaignbridge_provider_webhooks_mailchimp', array( 'fixture' => true ) );
	update_option( 'cb_uninstall_probe_unrelated', 'keep me' );
	$published = wp_insert_post( array( 'post_type' => 'cb_templates', 'post_status' => 'publish', 'post_title' => 'Uninstall probe' ) );
	$trashed   = wp_insert_post( array( 'post_type' => 'cb_templates', 'post_status' => 'publish', 'post_title' => 'Uninstall trash probe' ) );
	wp_trash_post( $trashed );
	$ordinary = wp_insert_post( array( 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Unrelated post' ) );
	$user_id  = wp_insert_user( array( 'user_login' => 'uninstall-probe', 'user_pass' => wp_generate_password(), 'role' => 'subscriber' ) );
	$user     = new WP_User( $user_id );
	$user->add_cap( 'campaignbridge_edit_templates' );
	update_user_meta( $user_id, 'campaignbridge_uninstall_probe', 'plugin user data' );
	update_user_meta( $user_id, 'cb_unrelated_user_meta', 'keep me' );
	$log_file = \CampaignBridge\Core\Error_Handler::debug_log_path();
	file_put_contents( $log_file, 'Synthetic uninstall diagnostic' );
	update_option( 'cb_uninstall_probe_ids', array( $published, $trashed, $ordinary, $user_id, $log_file, \CampaignBridge\Repository\Schema_Manager::table_names() ) );
	WP_CLI::success( 'Seeded uninstall fixture.' );
} elseif ( 'verify' === ( $args[0] ?? '' ) ) {
	list( $published, $trashed, $ordinary, $user_id, $log_file, $tables ) = get_option( 'cb_uninstall_probe_ids' );
	global $wpdb;
	$options = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'campaignbridge_' ) . '%' ) );
	foreach ( $tables as $table ) {
		if ( $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) {
			WP_CLI::error( 'Uninstall left a plugin table behind.' );
		}
	}
	$user = new WP_User( $user_id );
	if ( ! empty( $options ) || is_file( $log_file ) || metadata_exists( 'user', $user_id, 'campaignbridge_uninstall_probe' ) || get_post( $published ) || get_post( $trashed ) || get_role( 'administrator' )->has_cap( 'campaignbridge_manage' ) || $user->has_cap( 'campaignbridge_edit_templates' ) ) {
		WP_CLI::error( 'Uninstall left plugin records or capabilities behind.' );
	}
	if ( 'keep me' !== get_option( 'cb_uninstall_probe_unrelated' ) || ! get_post( $ordinary ) || ! $user->exists() || 'keep me' !== get_user_meta( $user_id, 'cb_unrelated_user_meta', true ) ) {
		WP_CLI::error( 'Uninstall removed unrelated site data.' );
	}
	WP_CLI::success( 'Real uninstall removed plugin data and preserved unrelated records.' );
} else {
	WP_CLI::error( 'Expected seed or verify.' );
}
