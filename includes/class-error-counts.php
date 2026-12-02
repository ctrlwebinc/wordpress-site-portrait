<?php
/**
 * PHP error counts added to the portrait (plugins scope, extension
 * "ctrlweb-errors"), for the paired service only, when the administrator
 * allows it.
 *
 * @package Site_Portrait
 */

namespace Site_Portrait;

defined( 'ABSPATH' ) || exit;

/**
 * Wires Error_Recorder into WordPress and builds the shared format:
 *
 *   {"version": 1, "enabled": false}
 *
 * or, when allowed for the paired service:
 *
 *   {"version": 1, "enabled": true, "collecting_since": "…Z",
 *    "days": [today, yesterday], "site_health": {"critical": n, "recommended": n} | null}
 *
 * Nothing is counted until the administrator ticks the box; unticking it or
 * disconnecting stops the counting and deletes the counters.
 */
final class Error_Counts {

	/**
	 * Extension key in the plugins scope (shared with the Laravel package).
	 */
	const EXTENSION = 'ctrlweb-errors';

	/**
	 * Version of the extension format.
	 */
	const FORMAT_VERSION = 1;

	/**
	 * Authorization: {origin, since} or an empty array. Autoloaded on single
	 * sites, because it is read on every request.
	 */
	const OPTION = 'site_portrait_error_counts';

	/**
	 * Random key of the message hashes, private to the site.
	 */
	const KEY_OPTION = 'site_portrait_error_key';

	/**
	 * Recorder of the current request, when counting.
	 *
	 * @var Error_Recorder|null
	 */
	private static $recorder = null;

	/**
	 * Start of the authorization the current request counts for.
	 *
	 * @var int|null
	 */
	private static $since = null;

	/**
	 * Starts counting for this request if allowed. Called as soon as the
	 * plugin file is loaded, so that errors of plugins loaded later count.
	 */
	public static function start() {
		if ( null !== self::$recorder || ! Plugin::is_available() ) {
			return;
		}
		$authorization = self::authorization();
		if ( null === $authorization ) {
			return;
		}
		self::$since    = $authorization['since'];
		self::$recorder = new Error_Recorder( self::key() );
		self::$recorder->start();
		register_shutdown_function( array( self::class, 'shutdown' ) );
	}

	/**
	 * Shutdown: reads the fatal error, if any, then writes the counters once,
	 * unless the authorization changed during the request (box unticked,
	 * disconnection or new authorization), so that its counts do not reappear
	 * after the counters were deleted.
	 */
	public static function shutdown() {
		if ( null === self::$recorder ) {
			return;
		}
		try {
			self::$recorder->record_fatal( error_get_last() );
			if ( self::$recorder->has_counts() && self::still_authorized( self::$since, self::authorization() ) ) {
				self::$recorder->flush( new Error_Storage_Wpdb(), self::roots() );
			}
		} catch ( \Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- Counting must never disturb the request.
		}
	}

	/**
	 * Whether the counts of a request may still be written: the authorization
	 * it started with is still the current one.
	 *
	 * @param int|null   $since         Start of the authorization at the start of the request.
	 * @param array|null $authorization Current authorization.
	 * @return bool
	 */
	public static function still_authorized( $since, $authorization ) {
		return null !== $since && null !== $authorization && (int) $authorization['since'] === (int) $since;
	}

	/**
	 * Filter callback for site_portrait_scope_data.
	 *
	 * @param array  $extensions Extensions so far.
	 * @param string $scope      Scope.
	 * @return array
	 */
	public static function scope_data( $extensions, $scope ) {
		if ( 'plugins' !== $scope || ! is_array( $extensions ) ) {
			return $extensions;
		}
		$extensions[ self::EXTENSION ] = self::payload( Pairing::get() );
		return $extensions;
	}

	/**
	 * Content of the extension for a pairing.
	 *
	 * @param array|null $pairing Active pairing.
	 * @return array
	 */
	public static function payload( $pairing ) {
		$authorization = self::authorization();
		if ( ! self::allowed( $authorization, $pairing ) ) {
			return array(
				'version' => self::FORMAT_VERSION,
				'enabled' => false,
			);
		}

		$days    = Error_Recorder::days( microtime( true ) );
		$storage = new Error_Storage_Wpdb();
		return array(
			'version'          => self::FORMAT_VERSION,
			'enabled'          => true,
			'collecting_since' => gmdate( 'Y-m-d\TH:i:s\Z', (int) $authorization['since'] ),
			'days'             => Error_Recorder::format_days( $storage->read( $days ), $days, array( self::class, 'component_version' ) ),
			'site_health'      => self::site_health(),
		);
	}

	/**
	 * Whether the counts may be sent to the paired service.
	 *
	 * @param array|null $authorization Authorization.
	 * @param array|null $pairing       Active pairing.
	 * @return bool
	 */
	public static function allowed( $authorization, $pairing ) {
		if ( null === $authorization || ! is_array( $pairing ) || empty( $pairing['service']['origin'] ) ) {
			return false;
		}
		$paired     = self::normalize_origin( (string) $pairing['service']['origin'] );
		$authorized = self::normalize_origin( $authorization['origin'] );
		return null !== $paired && $authorized === $paired;
	}

	/**
	 * Whether counting is allowed for the active pairing (settings checkbox).
	 *
	 * @return bool
	 */
	public static function enabled() {
		return self::allowed( self::authorization(), Pairing::get() );
	}

	/**
	 * Allows counting for a service. Counting starts from zero.
	 *
	 * @param string $origin Origin of the paired service.
	 */
	public static function authorize( $origin ) {
		$origin = self::normalize_origin( $origin );
		if ( null === $origin ) {
			return;
		}
		self::key();
		( new Error_Storage_Wpdb() )->clear();
		self::save(
			array(
				'origin' => $origin,
				'since'  => time(),
			)
		);
	}

	/**
	 * Stops counting and deletes the counters (unticked box or disconnection).
	 */
	public static function revoke() {
		if ( null === self::authorization() ) {
			return;
		}
		self::save( array() );
		( new Error_Storage_Wpdb() )->clear();
	}

	/**
	 * Current authorization, or null.
	 *
	 * @return array{origin: string, since: int}|null
	 */
	public static function authorization() {
		$value = Plugin::is_network_mode() ? get_site_option( self::OPTION, array() ) : get_option( self::OPTION, array() );
		if ( ! is_array( $value ) || empty( $value['origin'] ) || ! is_string( $value['origin'] ) || empty( $value['since'] ) ) {
			return null;
		}
		return array(
			'origin' => $value['origin'],
			'since'  => (int) $value['since'],
		);
	}

	/**
	 * Creates the authorization option empty and autoloaded, so that reading
	 * it on every request costs no query.
	 */
	public static function install() {
		if ( Plugin::is_network_mode() ) {
			add_site_option( self::OPTION, array() );
		} else {
			add_option( self::OPTION, array(), '', true );
		}
	}

	/**
	 * Normalises a service origin: lower-case scheme and host, port only when
	 * it is not the default one, no path and no trailing slash.
	 *
	 * @param string $url URL or origin.
	 * @return string|null
	 */
	public static function normalize_origin( $url ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Pure helper, also unit tested without WordPress; wp_parse_url() only adds PHP < 5.4.7 support.
		$parts = parse_url( trim( (string) $url ) );
		if ( empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return null;
		}
		$scheme = strtolower( $parts['scheme'] );
		return $scheme . '://' . Http_Signature::authority( $scheme, $parts['host'], $parts['port'] ?? null );
	}

	/**
	 * Version of a component, read when the portrait is built.
	 *
	 * @param string $type Component type.
	 * @param string $slug Component slug.
	 * @return string|null
	 */
	public static function component_version( $type, $slug ) {
		$version = '';
		switch ( $type ) {
			case 'core':
				$version = (string) get_bloginfo( 'version' );
				break;
			case 'plugin':
				foreach ( get_plugins() as $file => $data ) {
					if ( 0 === strpos( $file, $slug . '/' ) || $slug . '.php' === $file ) {
						$version = (string) $data['Version'];
						break;
					}
				}
				break;
			case 'mu-plugin':
				$mu = get_mu_plugins();
				if ( isset( $mu[ $slug . '.php' ] ) ) {
					$version = (string) $mu[ $slug . '.php' ]['Version'];
				}
				break;
			case 'theme':
				$theme = wp_get_theme( $slug );
				if ( $theme->exists() ) {
					$version = (string) $theme->get( 'Version' );
				}
				break;
		}
		return '' === $version ? null : $version;
	}

	/**
	 * Counts of the last Site Health run, as WordPress stored them. The tests
	 * are not run again (some make network requests).
	 *
	 * @return array{critical: int, recommended: int}|null
	 */
	public static function site_health() {
		$stored = get_option( 'health-check-site-status-result' );
		$data   = is_string( $stored ) ? json_decode( $stored, true ) : null;
		if ( ! is_array( $data ) || ! isset( $data['critical'], $data['recommended'] ) ) {
			return null;
		}
		return array(
			'critical'    => (int) $data['critical'],
			'recommended' => (int) $data['recommended'],
		);
	}

	/**
	 * Directories used to attribute a file, real paths included (PHP reports
	 * resolved paths).
	 *
	 * @return array
	 */
	private static function roots() {
		$themes = array();
		foreach ( (array) ( $GLOBALS['wp_theme_directories'] ?? array() ) as $dir ) {
			$themes[] = self::real( $dir );
		}
		if ( empty( $themes ) && defined( 'WP_CONTENT_DIR' ) ) {
			$themes[] = self::real( WP_CONTENT_DIR . '/themes' );
		}
		return array(
			'plugins'    => defined( 'WP_PLUGIN_DIR' ) ? self::real( WP_PLUGIN_DIR ) : '',
			'mu_plugins' => defined( 'WPMU_PLUGIN_DIR' ) ? self::real( WPMU_PLUGIN_DIR ) : '',
			'themes'     => $themes,
			'abspath'    => self::real( ABSPATH ),
		);
	}

	/**
	 * Real, normalised path of a directory.
	 *
	 * @param string $dir Directory.
	 * @return string
	 */
	private static function real( $dir ) {
		$real = realpath( $dir );
		return Error_Fingerprint::normalize_path( false !== $real ? $real : $dir );
	}

	/**
	 * Key of the message hashes, created on first use.
	 *
	 * @return string
	 */
	private static function key() {
		$getter = Plugin::is_network_mode() ? 'get_site_option' : 'get_option';
		$key    = call_user_func( $getter, self::KEY_OPTION );
		if ( is_string( $key ) && 64 === strlen( $key ) ) {
			return $key;
		}
		$key = bin2hex( random_bytes( 32 ) );
		Store::set( self::KEY_OPTION, $key );
		return $key;
	}

	/**
	 * Saves the authorization (autoloaded on single sites).
	 *
	 * @param array $value Value.
	 */
	private static function save( array $value ) {
		if ( Plugin::is_network_mode() ) {
			update_site_option( self::OPTION, $value );
		} else {
			update_option( self::OPTION, $value, true );
		}
	}
}
