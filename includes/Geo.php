<?php
/**
 * Geo: resolve the visitor's consent mode (opt-in vs opt-out) and read the
 * Global Privacy Control signal.
 *
 * Cache safety: the per-visitor decision (country, GPC) is never baked into
 * page HTML, because a full-page cache (WP Rocket, Varnish, a CDN) would serve
 * the first visitor's region to everyone. Pages only say whether a lookup is
 * needed (client_geo()); the browser then asks the uncached rocoo_geo AJAX
 * endpoint, which answers for this one request.
 *
 * @package RedOlive\CookieOptOut
 */

namespace RedOlive\CookieOptOut;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Geo {

	const AJAX_ACTION = 'rocoo_geo';
	const COOKIE      = 'rocoo_geo';
	const FAST_OPTION = 'rocoo_geo_fast';

	/**
	 * Register the uncached geo lookup endpoint (logged-in and anonymous).
	 */
	public static function init() {
		add_action( 'wp_ajax_' . self::AJAX_ACTION, array( __CLASS__, 'ajax_lookup' ) );
		add_action( 'wp_ajax_nopriv_' . self::AJAX_ACTION, array( __CLASS__, 'ajax_lookup' ) );
		add_action( 'wp_loaded', array( __CLASS__, 'sync_fast_config' ) );
	}

	/**
	 * What the fast endpoint (geo.php) needs, computed with all of WordPress
	 * loaded: the page-level geo answer, the IPinfo database path, and whether
	 * the fast path gives the same answer as admin-ajax. It doesn't when
	 * another plugin filters the visitor IP or country, because geo.php loads
	 * no plugins.
	 *
	 * @return array{geo:string,db:string,ok:bool}
	 */
	public static function fast_config() {
		$settings = Settings::all();
		$ok       = ! has_filter( 'rocoo_visitor_ip' ) && ! has_filter( 'rocoo_country' );
		/**
		 * Whether the browser may use the fast geo endpoint (geo.php), which
		 * answers without loading plugins. Return false to always use admin-ajax.
		 *
		 * @param bool $ok Default: true unless the IP or country is filtered.
		 */
		$ok = (bool) apply_filters( 'rocoo_fast_geo', $ok );
		return array(
			'geo' => self::client_geo( $settings ),
			'db'  => Ipinfo::available() ? Ipinfo::path() : '',
			'ok'  => $ok,
		);
	}

	/**
	 * Keep the fast endpoint's option in step. Cheap: writes only on change.
	 */
	public static function sync_fast_config() {
		$want = self::fast_config();
		if ( get_option( self::FAST_OPTION ) !== $want ) {
			update_option( self::FAST_OPTION, $want, true );
		}
	}

	/**
	 * URL of the fast endpoint, or '' when the browser should use admin-ajax only.
	 *
	 * @return string
	 */
	public static function fast_url() {
		$c = get_option( self::FAST_OPTION );
		if ( ! is_array( $c ) || empty( $c['ok'] ) ) {
			return '';
		}
		return plugins_url( 'geo.php', ROCOO_FILE );
	}

	/**
	 * The fast endpoint's answer, for geo.php. Runs under SHORTINIT: options,
	 * filters registered by core and plain PHP only, no plugins or theme.
	 * Answers from a CDN country header or the IPinfo database; returns null
	 * when neither is there, so the browser falls back to admin-ajax (which
	 * can also try WooCommerce's MaxMind database).
	 *
	 * @return array{mode:string,gpc:bool}|null
	 */
	public static function fast_answer() {
		$c = get_option( self::FAST_OPTION );
		if ( ! is_array( $c ) || empty( $c['ok'] ) || empty( $c['geo'] ) ) {
			return null;
		}
		if ( 'optin' === $c['geo'] || 'optout' === $c['geo'] ) {
			return array(
				'mode' => $c['geo'],
				'gpc'  => self::gpc(),
			);
		}
		$country = self::country();
		if ( '' === $country ) {
			if ( empty( $c['db'] ) || ! is_readable( $c['db'] ) ) {
				return null;
			}
			$country = Ipinfo::lookup_file( $c['db'], self::visitor_ip() );
		}
		return array(
			'mode' => self::mode_for_country( $country ),
			'gpc'  => self::gpc(),
		);
	}

	/**
	 * Opt-in for EU/EEA/UK/CH and unknown countries, opt-out elsewhere.
	 *
	 * @param string $country Two-letter code or ''.
	 * @return string
	 */
	public static function mode_for_country( $country ) {
		if ( '' === $country || in_array( $country, self::OPTIN_COUNTRIES, true ) ) {
			return 'optin';
		}
		return 'optout';
	}

	/**
	 * What a (possibly cached) page tells the browser about geo: a fixed mode
	 * when the answer is the same for every visitor, or 'lookup' when the
	 * browser must ask the rocoo_geo endpoint.
	 *
	 * @param array $settings Settings.
	 * @return string 'optin' | 'optout' | 'lookup'.
	 */
	public static function client_geo( $settings ) {
		if ( ! empty( $settings['force_mode'] ) && in_array( $settings['force_mode'], array( 'optin', 'optout' ), true ) ) {
			return $settings['force_mode'];
		}
		if ( empty( $settings['geo_enabled'] ) ) {
			return 'optin';
		}
		return 'lookup';
	}

	/**
	 * AJAX: answer opt-in/opt-out for the requesting visitor. Never cacheable.
	 * Returns only the mode and the GPC header, not the country or IP.
	 */
	public static function ajax_lookup() {
		nocache_headers();
		header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0, private' );
		header( 'X-LiteSpeed-Cache-Control: no-cache' );

		$settings = Settings::all();
		wp_send_json_success(
			array(
				'mode' => self::mode( $settings, true ),
				'gpc'  => self::gpc(),
			)
		);
	}

	/**
	 * Countries treated as opt-in (EU/EEA + UK).
	 *
	 * @var string[]
	 */
	const OPTIN_COUNTRIES = array(
		// EU.
		'AT', 'BE', 'BG', 'HR', 'CY', 'CZ', 'DK', 'EE', 'FI', 'FR', 'DE', 'GR',
		'HU', 'IE', 'IT', 'LV', 'LT', 'LU', 'MT', 'NL', 'PL', 'PT', 'RO', 'SK',
		'SI', 'ES', 'SE',
		// EEA (non-EU).
		'IS', 'LI', 'NO',
		// UK + Switzerland (FADP mirrors GDPR closely).
		'GB', 'CH',
	);

	/**
	 * Resolve the effective consent mode for this request.
	 *
	 * @param array $settings Settings.
	 * @param bool  $lookup   Also try slower local sources (WooCommerce's MaxMind
	 *                        database). Only for the uncached endpoint and admin.
	 * @return string 'optin' | 'optout'.
	 */
	public static function mode( $settings, $lookup = false ) {
		// Explicit override wins.
		if ( ! empty( $settings['force_mode'] ) && in_array( $settings['force_mode'], array( 'optin', 'optout' ), true ) ) {
			return $settings['force_mode'];
		}

		// Geo disabled and no override => strict opt-in everywhere.
		if ( empty( $settings['geo_enabled'] ) ) {
			return 'optin';
		}

		$country = $lookup ? self::lookup_country() : self::country();

		// Unknown country => strict (opt-in); EU/EEA/UK/CH opt-in; everyone
		// else (incl. US) opt-out.
		return self::mode_for_country( $country );
	}

	/**
	 * Best-effort ISO country code from common CDN/host headers.
	 *
	 * @return string Two-letter uppercase code, or '' if unknown.
	 */
	public static function country() {
		$headers = array(
			'HTTP_CF_IPCOUNTRY',      // Cloudflare.
			'HTTP_X_GEO_COUNTRY',
			'HTTP_X_COUNTRY_CODE',
			'HTTP_GEOIP_COUNTRY_CODE',
			'GEOIP_COUNTRY_CODE',     // Apache mod_geoip / some hosts.
			'HTTP_X_APPENGINE_COUNTRY',
		);

		foreach ( $headers as $key ) {
			if ( ! empty( $_SERVER[ $key ] ) ) {
				$code = strtoupper( substr( preg_replace( '/[^A-Za-z]/', '', wp_unslash( $_SERVER[ $key ] ) ), 0, 2 ) );
				// Cloudflare sends 'XX' or 'T1' for unknown/Tor.
				if ( 2 === strlen( $code ) && 'XX' !== $code && 'T1' !== $code ) {
					/**
					 * Filter the detected country code.
					 *
					 * @param string $code Two-letter code.
					 */
					return apply_filters( 'rocoo_country', $code );
				}
			}
		}

		return apply_filters( 'rocoo_country', '' );
	}

	/**
	 * Country from a CDN/host header, falling back to local databases: IPinfo
	 * Lite (Setup › Visitor location) and then WooCommerce's MaxMind database
	 * (WooCommerce › Settings › Integration › MaxMind Geolocation). Never calls
	 * an external API: the visitor's IP is not sent anywhere before consent.
	 *
	 * @return string Two-letter uppercase code, or '' if unknown.
	 */
	public static function lookup_country() {
		$code = self::country();
		if ( '' !== $code ) {
			return $code;
		}
		$found = Ipinfo::country( self::visitor_ip() );
		if ( '' === $found ) {
			$found = self::woocommerce_country();
		}
		return '' !== $found ? apply_filters( 'rocoo_country', $found ) : '';
	}

	/**
	 * Which country source this server has: 'header', 'ipinfo', 'woocommerce' or ''.
	 *
	 * @return string
	 */
	public static function source() {
		if ( '' !== self::country() ) {
			return 'header';
		}
		if ( Ipinfo::available() ) {
			return 'ipinfo';
		}
		return self::woocommerce_db_available() ? 'woocommerce' : '';
	}

	/**
	 * The visitor's IP for local database lookups. REMOTE_ADDR, which the host
	 * sets from the connection and visitors can't spoof; filterable for setups
	 * behind a proxy that only passes the client IP in a header.
	 *
	 * @return string
	 */
	public static function visitor_ip() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? trim( (string) wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		/**
		 * Filter the IP used for local country lookups.
		 *
		 * @param string $ip IP address.
		 */
		$ip = (string) apply_filters( 'rocoo_visitor_ip', $ip );
		// Some servers report IPv4 visitors as IPv4-mapped IPv6 (::ffff:8.8.8.8).
		if ( 0 === stripos( $ip, '::ffff:' ) && filter_var( substr( $ip, 7 ), FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
			$ip = substr( $ip, 7 );
		}
		return filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '';
	}

	/**
	 * Whether WooCommerce's MaxMind integration has a database to read.
	 *
	 * @return bool
	 */
	public static function woocommerce_db_available() {
		if ( ! class_exists( 'WC_Geolocation' ) || ! function_exists( 'WC' ) ) {
			return false;
		}
		$integrations = WC()->integrations ? WC()->integrations->get_integrations() : array();
		if ( empty( $integrations['maxmind_geolocation'] ) || ! method_exists( $integrations['maxmind_geolocation'], 'get_database_service' ) ) {
			return false;
		}
		$service = $integrations['maxmind_geolocation']->get_database_service();
		$path    = $service ? $service->get_database_path() : '';
		return '' !== $path && file_exists( $path );
	}

	/**
	 * Country from WooCommerce's MaxMind database, with its API fallback off.
	 *
	 * @return string Two-letter uppercase code, or ''.
	 */
	private static function woocommerce_country() {
		if ( ! self::woocommerce_db_available() ) {
			return '';
		}
		$geo  = \WC_Geolocation::geolocate_ip( '', false, false );
		$code = isset( $geo['country'] ) ? strtoupper( (string) $geo['country'] ) : '';
		return preg_match( '/^[A-Z]{2}$/', $code ) && 'XX' !== $code ? $code : '';
	}

	/**
	 * Whether the request carries a Global Privacy Control opt-out signal.
	 *
	 * @return bool
	 */
	public static function gpc() {
		return isset( $_SERVER['HTTP_SEC_GPC'] ) && '1' === (string) $_SERVER['HTTP_SEC_GPC'];
	}
}
