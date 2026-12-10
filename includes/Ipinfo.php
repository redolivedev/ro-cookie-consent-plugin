<?php
/**
 * Ipinfo: IPinfo Lite as a local country source.
 *
 * IPinfo Lite is a free country database (CC BY-SA 4.0, attribution required).
 * With a token from a free ipinfo.io account, this downloads the .mmdb file
 * weekly into uploads/rocoo/ and looks visitors up locally, so the visitor's IP
 * never leaves the server. Used only by the uncached geo endpoint (Geo) and the
 * admin readiness panel, never while rendering a (cacheable) page.
 *
 * @package RedOlive\CookieOptOut
 */

namespace RedOlive\CookieOptOut;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Ipinfo {

	const HOOK   = 'rocoo_ipinfo_update';
	const OPTION = 'rocoo_ipinfo'; // { file, updated, error, size }.
	const URL    = 'https://ipinfo.io/data/ipinfo_lite.mmdb?token=%s';

	/**
	 * Register the cron handler and keep the weekly schedule in step with the token.
	 */
	public static function init() {
		add_action( self::HOOK, array( __CLASS__, 'update' ) );
		add_action( 'init', array( __CLASS__, 'ensure_schedule' ) );
	}

	/**
	 * The saved token, or ''.
	 *
	 * @return string
	 */
	public static function token() {
		$s = Settings::all();
		return isset( $s['ipinfo_token'] ) ? trim( (string) $s['ipinfo_token'] ) : '';
	}

	/**
	 * Download status.
	 *
	 * @return array{file:string,updated:int,error:string,size:int}
	 */
	public static function status() {
		$o = get_option( self::OPTION, array() );
		return wp_parse_args(
			is_array( $o ) ? $o : array(),
			array(
				'file'    => '',
				'updated' => 0,
				'error'   => '',
				'size'    => 0,
			)
		);
	}

	/**
	 * Absolute path of the database file ('' before the first download).
	 *
	 * @return string
	 */
	public static function path() {
		$st = self::status();
		if ( '' === $st['file'] ) {
			return '';
		}
		return trailingslashit( self::dir() ) . basename( $st['file'] );
	}

	/**
	 * Whether a database file is in place.
	 *
	 * @return bool
	 */
	public static function available() {
		$path = self::path();
		return '' !== $path && is_readable( $path );
	}

	/**
	 * uploads/rocoo, created on demand with directory-listing and direct-access guards.
	 *
	 * @return string
	 */
	private static function dir() {
		$up  = wp_upload_dir( null, false );
		$dir = trailingslashit( $up['basedir'] ) . 'rocoo';
		if ( ! is_dir( $dir ) && wp_mkdir_p( $dir ) ) {
			@file_put_contents( $dir . '/index.php', "<?php\n// Silence is golden.\n" ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions
			@file_put_contents( $dir . '/.htaccess', "Require all denied\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n" ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions
		}
		return $dir;
	}

	/**
	 * Keep cron in step with the token: weekly refresh while a token is set; no
	 * schedule and no file once it is removed. Cheap: runs on init but only
	 * touches cron when the state is wrong.
	 */
	public static function ensure_schedule() {
		$token = self::token();
		$next  = wp_next_scheduled( self::HOOK );
		if ( '' !== $token && ! $next ) {
			// First run soon after a token is added; weekly after that.
			wp_schedule_event( time() + MINUTE_IN_SECONDS, 'weekly', self::HOOK );
		} elseif ( '' === $token && $next ) {
			wp_clear_scheduled_hook( self::HOOK );
			self::remove();
		}
	}

	/**
	 * React to a token change from the settings screen: fetch right away so the
	 * owner sees the result on the next page load.
	 *
	 * @param string $old Previous token.
	 * @param string $new New token.
	 */
	public static function token_changed( $old, $new ) {
		if ( $old === $new ) {
			return;
		}
		wp_clear_scheduled_hook( self::HOOK );
		if ( '' === $new ) {
			self::remove();
			return;
		}
		update_option( self::OPTION, array_merge( self::status(), array( 'error' => '' ) ), false );
		self::update();
		wp_schedule_event( time() + WEEK_IN_SECONDS, 'weekly', self::HOOK );
	}

	/**
	 * Download, validate and swap in the database. On any failure the previous
	 * file stays in place and the error is recorded for the readiness panel.
	 *
	 * @return bool
	 */
	public static function update() {
		$token = self::token();
		if ( '' === $token ) {
			return false;
		}
		if ( ! function_exists( 'download_url' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		/**
		 * Filter the IPinfo Lite download URL (e.g. for testing).
		 *
		 * @param string $url   URL including the token.
		 * @param string $token Token.
		 */
		$url = apply_filters( 'rocoo_ipinfo_url', sprintf( self::URL, rawurlencode( $token ) ), $token );
		$tmp = download_url( $url, 300 );
		if ( is_wp_error( $tmp ) ) {
			// Never store the token-bearing URL in the error.
			return self::fail( sprintf( /* translators: %s: error message. */ __( 'Download failed: %s', 'red-olive-cookie-opt-out' ), str_replace( $token, '***', $tmp->get_error_message() ) ) );
		}

		$check = self::validate( $tmp );
		if ( true !== $check ) {
			@unlink( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions
			return self::fail( $check );
		}

		$st   = self::status();
		$name = '' !== $st['file'] ? basename( $st['file'] ) : 'ipinfo-lite-' . wp_generate_password( 12, false, false ) . '.mmdb';
		$dest = trailingslashit( self::dir() ) . $name;
		$size = (int) filesize( $tmp );
		if ( ! @rename( $tmp, $dest ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions
			if ( ! @copy( $tmp, $dest ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors
				@unlink( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions
				return self::fail( __( 'Could not write the database to the uploads folder.', 'red-olive-cookie-opt-out' ) );
			}
			@unlink( $tmp ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions
		}

		update_option(
			self::OPTION,
			array(
				'file'    => $name,
				'updated' => time(),
				'error'   => '',
				'size'    => $size,
			),
			false
		);
		return true;
	}

	/**
	 * Record an error, keeping the previous file.
	 *
	 * @param string $message Message.
	 * @return false
	 */
	private static function fail( $message ) {
		update_option( self::OPTION, array_merge( self::status(), array( 'error' => (string) $message ) ), false );
		return false;
	}

	/**
	 * Check a downloaded file is a readable MMDB that knows 8.8.8.8 is in the US.
	 *
	 * @param string $file Path.
	 * @return true|string True, or an error message.
	 */
	private static function validate( $file ) {
		if ( ! self::load_reader() ) {
			return __( 'No MMDB reader available.', 'red-olive-cookie-opt-out' );
		}
		try {
			$reader = new \MaxMind\Db\Reader( $file );
			$code   = self::code_from_record( $reader->get( '8.8.8.8' ) );
			$reader->close();
		} catch ( \Exception $e ) {
			return sprintf( /* translators: %s: error message. */ __( 'Downloaded file is not a valid database: %s', 'red-olive-cookie-opt-out' ), $e->getMessage() );
		}
		if ( 'US' !== $code ) {
			return __( 'Downloaded file did not pass the sanity check (8.8.8.8 should be US).', 'red-olive-cookie-opt-out' );
		}
		return true;
	}

	/**
	 * Country for an IP from the local database.
	 *
	 * @param string $ip IP address.
	 * @return string Two-letter uppercase code, or ''.
	 */
	public static function country( $ip ) {
		if ( '' === $ip || ! self::available() || ! self::load_reader() ) {
			return '';
		}
		return self::lookup_file( self::path(), $ip );
	}

	/**
	 * Country for an IP from a given database file. Needs no WordPress beyond
	 * plain PHP, so the fast endpoint (geo.php, SHORTINIT) can use it too.
	 *
	 * @param string $path Absolute path of the .mmdb file.
	 * @param string $ip   IP address.
	 * @return string Two-letter uppercase code, or ''.
	 */
	public static function lookup_file( $path, $ip ) {
		if ( '' === $ip || '' === $path || ! is_readable( $path ) || ! self::load_reader() ) {
			return '';
		}
		try {
			$reader = new \MaxMind\Db\Reader( $path );
			$code   = self::code_from_record( $reader->get( $ip ) );
			$reader->close();
		} catch ( \Exception $e ) {
			return '';
		}
		return $code;
	}

	/**
	 * IPinfo Lite stores a flat country_code; MaxMind-layout files nest it under
	 * country.iso_code. Accept either.
	 *
	 * @param mixed $rec Record.
	 * @return string
	 */
	private static function code_from_record( $rec ) {
		$code = '';
		if ( is_array( $rec ) ) {
			if ( ! empty( $rec['country_code'] ) && is_string( $rec['country_code'] ) ) {
				$code = $rec['country_code'];
			} elseif ( ! empty( $rec['country']['iso_code'] ) && is_string( $rec['country']['iso_code'] ) ) {
				$code = $rec['country']['iso_code'];
			}
		}
		$code = strtoupper( $code );
		return preg_match( '/^[A-Z]{2}$/', $code ) ? $code : '';
	}

	/**
	 * Make \MaxMind\Db\Reader available: use an already-loaded copy (WooCommerce
	 * bundles one) or our bundled copy (Apache-2.0, includes/vendor).
	 *
	 * @return bool
	 */
	private static function load_reader() {
		if ( class_exists( 'MaxMind\Db\Reader' ) ) {
			return true;
		}
		$base = ROCOO_DIR . 'includes/vendor/maxmind-db-reader/src/MaxMind/Db/';
		foreach ( array( 'Reader/Util.php', 'Reader/InvalidDatabaseException.php', 'Reader/Metadata.php', 'Reader/Decoder.php', 'Reader.php' ) as $f ) {
			if ( ! is_readable( $base . $f ) ) {
				return false;
			}
		}
		foreach ( array( 'Reader/Util.php', 'Reader/InvalidDatabaseException.php', 'Reader/Metadata.php', 'Reader/Decoder.php', 'Reader.php' ) as $f ) {
			if ( ! class_exists( 'MaxMind\Db\\' . str_replace( array( '/', '.php' ), array( '\\', '' ), $f ), false ) ) {
				require_once $base . $f;
			}
		}
		return class_exists( 'MaxMind\Db\Reader', false );
	}

	/**
	 * Delete the database file and status (token removed, or uninstall).
	 */
	public static function remove() {
		$path = self::path();
		if ( '' !== $path && file_exists( $path ) ) {
			@unlink( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions
		}
		delete_option( self::OPTION );
	}
}
