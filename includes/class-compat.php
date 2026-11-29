<?php
/**
 * Compatibility with security plugins.
 *
 * @package Site_Portrait
 */

namespace Site_Portrait;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * WP Defender's "Prevent user enumeration" tweak (REST API option) refuses,
 * for visitors who are not logged in, every REST request whose address
 * contains "users". Portrait reads carry the users_counts scope in their
 * query string, so they are refused with rest_cannot_access before reaching
 * this plugin.
 *
 * When the setting is on (the default), that one refusal is lifted for this
 * plugin's own routes only. They still require a valid service signature
 * (Rest_Api::authenticate), and users_counts never returns names, logins or
 * email addresses. Any other authentication error is kept.
 */
final class Compat {

	/**
	 * Error code WP Defender returns for the user enumeration refusal.
	 */
	const DEFENDER_ERROR = 'rest_cannot_access';

	/**
	 * Hooks after WP Defender (10) and application passwords (90), before the
	 * cookie check (100), so the request continues as if the refusal never
	 * happened.
	 */
	public static function init() {
		add_filter( 'rest_authentication_errors', array( self::class, 'lift_defender_refusal' ), 99 );
	}

	/**
	 * Whether WP Defender is active.
	 *
	 * @return bool
	 */
	public static function defender_active() {
		return defined( 'DEFENDER_VERSION' );
	}

	/**
	 * Filter callback for rest_authentication_errors.
	 *
	 * @param WP_Error|null|true $errors Authentication result so far.
	 * @return WP_Error|null|true
	 */
	public static function lift_defender_refusal( $errors ) {
		if ( ! $errors instanceof WP_Error ) {
			return $errors;
		}

		$settings = Store::settings();
		$route    = isset( $GLOBALS['wp']->query_vars['rest_route'] ) ? (string) $GLOBALS['wp']->query_vars['rest_route'] : '';

		return self::should_lift( $errors->get_error_codes(), $route, ! empty( $settings['defender_compat'] ), self::defender_active() )
			? null
			: $errors;
	}

	/**
	 * Lifts only WP Defender's refusal, alone, on this plugin's routes, with
	 * the setting on.
	 *
	 * @param string[] $codes           Error codes of the authentication result.
	 * @param string   $route           REST route of the request.
	 * @param bool     $enabled         Setting value.
	 * @param bool     $defender_active Whether WP Defender is active.
	 * @return bool
	 */
	public static function should_lift( array $codes, $route, $enabled, $defender_active ) {
		return $enabled
			&& $defender_active
			&& array( self::DEFENDER_ERROR ) === array_values( $codes )
			&& 0 === strpos( '/' . ltrim( (string) $route, '/' ), '/' . Rest_Api::NAMESPACE_V1 . '/' );
	}
}
