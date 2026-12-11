<?php
/**
 * Consent_Mode: Google Consent Mode v2 integration.
 *
 * When advanced mode is enabled, this prints the consent "default" state in
 * <head> before any Google tag loads, loads gtag.js for the configured GA4 and
 * Google Ads IDs in a consent-aware state, and lets banner.js push a consent
 * "update" when the visitor chooses. On denial the Google tags fall back to
 * cookieless pings, so Google can model the lost conversions and sessions
 * instead of recording nothing.
 *
 * @package RedOlive\CookieOptOut
 */

namespace RedOlive\CookieOptOut;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Consent_Mode {

	/**
	 * Register hooks.
	 */
	public function init() {
		// Must run before any Google tag. Priority 1 prints it as early in <head>
		// as WordPress allows.
		add_action( 'wp_head', array( $this, 'print_head' ), 1 );
	}

	/**
	 * Whether advanced consent mode is on.
	 *
	 * @param array $settings Settings.
	 * @return bool
	 */
	public static function is_advanced( $settings ) {
		return 'advanced' === ( $settings['consent_mode'] ?? 'off' );
	}

	/**
	 * Print the consent default block (and load gtag.js) in <head>.
	 */
	public function print_head() {
		if ( is_admin() ) {
			return;
		}
		$settings = Settings::all();
		if ( ! self::is_advanced( $settings ) ) {
			return;
		}
		// Mirror Frontend::should_render() so the head block and banner stay in sync.
		if ( ! apply_filters( 'rocoo_should_render', true ) ) {
			return;
		}

		// The default is computed in the browser, not here: this page may come
		// from a full-page cache, so the visitor's stored choice, region and GPC
		// signal must be read client-side. See self::head_default_js().
		$cfg = array(
			'cookie'    => Consent::COOKIE,
			'v'         => (int) $settings['consent_version'],
			'geo'       => Geo::client_geo( $settings ),
			'geoCookie' => Geo::COOKIE,
			'od'        => Modes::optout_defaults( $settings ),
			'gpcScope'  => array_values( Modes::gpc_scope( $settings ) ),
			'honorGpc'  => ! empty( $settings['honor_gpc'] ),
			/**
			 * How long (ms) Google's tags wait for the consent update on a
			 * visitor's first page, while the region lookup is running.
			 *
			 * @param int $ms Default 2500.
			 */
			'wait'      => max( 500, min( 10000, (int) apply_filters( 'rocoo_geo_wait_ms', 2500 ) ) ),
		);

		$ids = array();
		if ( ! empty( $settings['ga4_id'] ) ) {
			$ids[] = $settings['ga4_id'];
		}
		if ( ! empty( $settings['ads_id'] ) ) {
			$ids[] = $settings['ads_id'];
		}

		// nowprocket / data-no-optimize / data-cfasync opt these tags out of
		// page-optimizer deferral (WP Rocket, LiteSpeed, Cloudflare Rocket
		// Loader). The consent default MUST run before any Google tag and
		// before banner.js pushes its update; a deferred shim inverts that
		// order and Google keeps the denied default after the visitor accepts.
		$attrs = 'nowprocket data-no-optimize="1" data-cfasync="false"';

		echo "\n<!-- Red Olive Cookie Opt-Out: Google Consent Mode v2 -->\n";
		echo '<script ' . $attrs . ">\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static attribute string.
		echo "window.dataLayer=window.dataLayer||[];function gtag(){dataLayer.push(arguments);}\n";
		echo self::head_default_js( $cfg ) . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static JS + wp_json_encode'd config.
		if ( ! empty( $settings['url_passthrough'] ) ) {
			echo "gtag('set','url_passthrough',true);\n";
		}
		echo "gtag('set','ads_data_redaction',true);\n";
		echo "</script>\n";

		if ( ! empty( $ids ) ) {
			echo '<script ' . $attrs . ' async src="https://www.googletagmanager.com/gtag/js?id=' . esc_js( $ids[0] ) . "\"></script>\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static attribute string.
			echo '<script ' . $attrs . ">\ngtag('js',new Date());\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static attribute string.
			foreach ( $ids as $id ) {
				echo "gtag('config','" . esc_js( $id ) . "');\n";
			}
			echo "</script>\n";
		}
	}

	/**
	 * JS that sets the Consent Mode default from client-side state, in order:
	 * a current stored choice; else the region (fixed, or the cached rocoo_geo
	 * answer) with GPC applied; else everything denied while the geo lookup is
	 * pending. In that last case it also waits on the lookup (window.rocooGeo,
	 * started just above in <head>) and pushes the update itself the moment the
	 * answer arrives: the opt-out defaults for an opt-out region, or "denied"
	 * otherwise so Google's tags stop waiting. banner.js loads at the end of
	 * the page, often too late for wait_for_update. Mirrors banner.js; keep
	 * them in step.
	 *
	 * @param array $cfg Config.
	 * @return string
	 */
	private static function head_default_js( $cfg ) {
		return '(function(c){var s,w=500,p=false,g,m;'
			. 'function rd(){try{var m=document.cookie.match(new RegExp("(?:^|; )"+c.cookie+"=([^;]*)"));'
			. 'if(m){var d=JSON.parse(decodeURIComponent(m[1]));if(d&&String(d.v)===String(c.v)&&d.cats){return d.cats;}}}catch(e){}return null;}'
			. 'function od(gpc){var s={analytics:!!c.od.analytics,marketing:!!c.od.marketing};'
			. 'if(c.honorGpc&&gpc){c.gpcScope.forEach(function(k){s[k]=false;});}return s;}'
			. 'function q(b){return b?"granted":"denied";}'
			. 'function sig(s){return{ad_storage:q(s.marketing),ad_user_data:q(s.marketing),ad_personalization:q(s.marketing),'
			. 'analytics_storage:q(s.analytics),functionality_storage:q(s.functional),personalization_storage:q(s.functional),'
			. 'security_storage:"granted"};}'
			. 's=rd();'
			. 'if(!s){g=c.geo;if(g==="lookup"){m=document.cookie.match(new RegExp("(?:^|; )"+c.geoCookie+"=(optin|optout)"));'
			. 'g=m?m[1]:null;if(!g){w=c.wait;p=true;}}'
			. 's=g==="optout"?od(navigator.globalPrivacyControl===true):{analytics:false,marketing:false};}'
			. 'var d=sig(s);d.wait_for_update=w;gtag("consent","default",d);'
			. 'if(p&&window.rocooGeo&&window.rocooGeo.then){window.rocooGeo.then(function(r){'
			. 'if(rd()){return;}'
			. 'gtag("consent","update",sig(r&&r.mode==="optout"?od(navigator.globalPrivacyControl===true||r.gpc===true):{analytics:false,marketing:false}));'
			. '});}'
			. '})(' . wp_json_encode( $cfg ) . ');';
	}

	/**
	 * Server-side equivalent of head_default_js(), kept for integrations that
	 * call it. Not used for page output (it would be frozen by page caches).
	 *
	 * Compute the initial consent signals for this request: the returning
	 * visitor's stored choice if present and current, otherwise the geo default.
	 *
	 * @param array $settings Settings.
	 * @return array<string,string> signal => granted|denied.
	 */
	public static function initial_signals( $settings ) {
		$cats = self::stored_cats( $settings );

		if ( null === $cats ) {
			// No valid stored choice: derive from geo + the active compliance mode.
			if ( 'optout' === Geo::mode( $settings ) ) {
				// US/opt-out: the mode decides which categories are on by default.
				$cats = Modes::optout_defaults( $settings );
			} else {
				// Opt-in (EU/UK, or High Compliance everywhere): nothing until chosen.
				$cats = array(
					'analytics' => false,
					'marketing' => false,
				);
			}
			// Honor GPC: opt out of the categories this mode maps the signal to.
			if ( ! empty( $settings['honor_gpc'] ) && Geo::gpc() ) {
				foreach ( Modes::gpc_scope( $settings ) as $gcat ) {
					$cats[ $gcat ] = false;
				}
			}
		}

		return self::signals_from_cats( $cats );
	}

	/**
	 * Read the visitor's stored consent cookie if it matches the current
	 * consent version.
	 *
	 * @param array $settings Settings.
	 * @return array<string,bool>|null Per-category booleans, or null when absent/stale.
	 */
	private static function stored_cats( $settings ) {
		if ( empty( $_COOKIE[ Consent::COOKIE ] ) ) {
			return null;
		}
		$data = json_decode( (string) wp_unslash( $_COOKIE[ Consent::COOKIE ] ), true );
		if ( ! is_array( $data ) || empty( $data['cats'] ) || ! is_array( $data['cats'] ) ) {
			return null;
		}
		// Ignore a stale choice from a previous category version.
		if ( (int) ( $data['v'] ?? 0 ) !== (int) $settings['consent_version'] ) {
			return null;
		}
		$out = array();
		foreach ( $data['cats'] as $key => $val ) {
			$out[ sanitize_key( $key ) ] = (bool) $val;
		}
		return $out;
	}

	/**
	 * Map category booleans to Google Consent Mode v2 signals. This mirrors the
	 * same mapping in assets/js/banner.js; keep them in step.
	 *
	 * @param array<string,bool> $cats Per-category booleans.
	 * @return array<string,string> signal => granted|denied.
	 */
	public static function signals_from_cats( $cats ) {
		$marketing = ! empty( $cats['marketing'] ) ? 'granted' : 'denied';
		$functional = ! empty( $cats['functional'] ) ? 'granted' : 'denied';

		return array(
			'ad_storage'              => $marketing,
			'ad_user_data'            => $marketing,
			'ad_personalization'      => $marketing,
			'analytics_storage'       => ! empty( $cats['analytics'] ) ? 'granted' : 'denied',
			'functionality_storage'   => $functional,
			'personalization_storage' => $functional,
			'security_storage'        => 'granted',
		);
	}
}
