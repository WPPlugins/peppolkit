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

global $wpdb;
// phpcs:ignore WordPress.DB.DirectDatabaseQuery
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_peppolkit\\_%' OR option_name LIKE '\\_transient\\_timeout\\_peppolkit\\_%'" );

if ( function_exists( 'as_unschedule_all_actions' ) ) {
	foreach ( array( 'peppolkit_send_order', 'peppolkit_send_refund' ) as $peppolkit_hook ) {
		as_unschedule_all_actions( $peppolkit_hook );
	}
	as_unschedule_all_actions( '', array(), 'peppolkit' );
}
