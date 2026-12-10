<?php
/**
 * Fast visitor-region lookup for the consent banner.
 *
 * admin-ajax.php loads every plugin and the theme before answering, which can
 * take seconds on a busy site; Google's tags only wait 1.5-2.5 s for the
 * consent update. This endpoint loads only WordPress's core (SHORTINIT:
 * database, options, object cache) and answers from a CDN country header or
 * the IPinfo Lite database. It returns {"success":false} whenever it can't
 * give the same answer as admin-ajax, and the browser then asks admin-ajax.
 *
 * It returns only {mode, gpc}: never the country or the IP.
 *
 * @package RedOlive\CookieOptOut
 */

// phpcs:disable WordPress.Security.ValidatedSanitizedInput, WordPress.PHP.DiscouragedPHPFunctions

define( 'SHORTINIT', true );
// Page caches that run in advanced-cache.php (WP Rocket etc.) must never store this.
define( 'DONOTCACHEPAGE', true );

/**
 * Send a JSON reply that no cache may store, and stop.
 *
 * @param array|null $data Answer, or null for "ask admin-ajax instead".
 */
function rocoo_geo_reply( $data ) {
	if ( ! headers_sent() ) {
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0, private' );
		header( 'Pragma: no-cache' );
		header( 'Expires: Wed, 11 Jan 1984 05:00:00 GMT' );
		header( 'X-LiteSpeed-Cache-Control: no-cache' );
		header( 'X-Robots-Tag: noindex' );
	}
	echo null === $data ? '{"success":false}' : json_encode( array( 'success' => true, 'data' => $data ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions,WordPress.Security.EscapeOutput
	exit;
}

// Find wp-load.php above wp-content/plugins/<this plugin>/. Non-standard
// layouts (wp-content outside the WordPress folder) fall back to admin-ajax.
$rocoo_root = '';
$rocoo_dir  = __DIR__;
for ( $rocoo_i = 0; $rocoo_i < 6; $rocoo_i++ ) {
	$rocoo_dir = dirname( $rocoo_dir );
	if ( is_file( $rocoo_dir . '/wp-load.php' ) ) {
		$rocoo_root = $rocoo_dir . '/wp-load.php';
		break;
	}
}
if ( '' === $rocoo_root ) {
	rocoo_geo_reply( null );
}

require $rocoo_root;

if ( ! defined( 'ROCOO_DIR' ) ) {
	define( 'ROCOO_DIR', __DIR__ . '/' );
}
require_once ROCOO_DIR . 'includes/Ipinfo.php';
require_once ROCOO_DIR . 'includes/Geo.php';

try {
	rocoo_geo_reply( \RedOlive\CookieOptOut\Geo::fast_answer() );
} catch ( \Throwable $e ) {
	rocoo_geo_reply( null );
}
