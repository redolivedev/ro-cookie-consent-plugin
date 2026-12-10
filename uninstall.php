<?php
/**
 * Uninstall: remove all plugin data.
 *
 * @package RedOlive\CookieOptOut
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'rocoo_settings' );
delete_option( 'rocoo_consent_log' );

// IPinfo Lite database (uploads/rocoo) and its status.
wp_clear_scheduled_hook( 'rocoo_ipinfo_update' );
$rocoo_up  = wp_upload_dir( null, false );
$rocoo_dir = trailingslashit( $rocoo_up['basedir'] ) . 'rocoo';
if ( is_dir( $rocoo_dir ) ) {
	foreach ( (array) glob( $rocoo_dir . '/{*,.htaccess}', GLOB_BRACE ) as $rocoo_file ) {
		if ( is_file( $rocoo_file ) ) {
			unlink( $rocoo_file ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}
	}
	rmdir( $rocoo_dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions
}
delete_option( 'rocoo_ipinfo' );
delete_option( 'rocoo_geo_fast' );
