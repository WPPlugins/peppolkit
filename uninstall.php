<?php
/**
 * Removes PeppolKit's options, transients and scheduled actions, and tells PeppolKit the store left
 * (its account is deleted 30 days later).
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

// Tell PeppolKit the plugin is gone; the account is removed 30 days later.
$peppolkit_key = get_option( 'peppolkit_api_key' );
if ( $peppolkit_key ) {
	wp_remote_post(
		( defined( 'PEPPOLKIT_API_URL' ) ? PEPPOLKIT_API_URL : 'https://app.peppolkit.com/api/v1' ) . '/disconnect',
		array(
			'timeout'  => 5,
			'blocking' => false,
			'headers'  => array( 'Authorization' => 'Bearer ' . $peppolkit_key ),
		)
	);
}

delete_option( 'peppolkit_api_key' );
delete_option( 'peppolkit_settings_cache' );
delete_option( 'peppolkit_mail_via' );
delete_option( 'peppolkit_compat' );
delete_metadata( 'user', 0, 'peppolkit_dismissed_pdf', '', true );

global $wpdb;
// phpcs:ignore WordPress.DB.DirectDatabaseQuery
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_peppolkit\\_%' OR option_name LIKE '\\_transient\\_timeout\\_peppolkit\\_%'" );

// PDFs that were waiting to go out as e-mail attachments.
$peppolkit_uploads = wp_upload_dir( null, false );
if ( ! empty( $peppolkit_uploads['basedir'] ) && is_dir( $peppolkit_uploads['basedir'] . '/peppolkit-tmp' ) ) {
	require_once ABSPATH . 'wp-admin/includes/file.php';
	if ( WP_Filesystem() ) {
		global $wp_filesystem;
		$wp_filesystem->rmdir( $peppolkit_uploads['basedir'] . '/peppolkit-tmp', true );
	}
}

if ( function_exists( 'as_unschedule_all_actions' ) ) {
	foreach ( array( 'peppolkit_send_order', 'peppolkit_send_refund', 'peppolkit_refresh_mail_via', 'peppolkit_cleanup_tmp' ) as $peppolkit_hook ) {
		as_unschedule_all_actions( $peppolkit_hook );
	}
	as_unschedule_all_actions( '', array(), 'peppolkit' );
}
