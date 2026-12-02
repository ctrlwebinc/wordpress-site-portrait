<?php
/**
 * Pure helpers of the error counts: levels, message fingerprints, group
 * identifiers and attribution of a file to a plugin, theme or core.
 *
 * @package Site_Portrait
 */

namespace Site_Portrait;

defined( 'ABSPATH' ) || exit;

/**
 * Stateless functions, kept free of WordPress calls so they can be unit tested.
 */
final class Error_Fingerprint {

	/**
	 * Length of message hashes and group identifiers (hexadecimal characters).
	 */
	const HASH_LENGTH = 16;

	/**
	 * WordPress deprecation actions counted as deprecations. They fire even
	 * without WP_DEBUG.
	 */
	const WP_DEPRECATION_HOOKS = array(
		'deprecated_function_run',
		'deprecated_constructor_run',
		'deprecated_class_run',
		'deprecated_file_included',
		'deprecated_argument_run',
		'deprecated_hook_run',
		'doing_it_wrong_run',
	);

	/**
	 * Core functions that report the deprecations above. With WP_DEBUG on,
	 * they also raise an E_USER_DEPRECATED (or E_USER_NOTICE) through
	 * wp_trigger_error(), which must not be counted a second time.
	 */
	const WP_DEPRECATION_FUNCTIONS = array(
		'_deprecated_function',
		'_deprecated_constructor',
		'_deprecated_class',
		'_deprecated_file',
		'_deprecated_argument',
		'_deprecated_hook',
		'_doing_it_wrong',
	);

	/**
	 * Name of a PHP error constant.
	 *
	 * @param int $errno Error number.
	 * @return string
	 */
	public static function type_name( $errno ) {
		$names = array(
			E_ERROR             => 'E_ERROR',
			E_WARNING           => 'E_WARNING',
			E_PARSE             => 'E_PARSE',
			E_NOTICE            => 'E_NOTICE',
			E_CORE_ERROR        => 'E_CORE_ERROR',
			E_CORE_WARNING      => 'E_CORE_WARNING',
			E_COMPILE_ERROR     => 'E_COMPILE_ERROR',
			E_COMPILE_WARNING   => 'E_COMPILE_WARNING',
			E_USER_ERROR        => 'E_USER_ERROR',
			E_USER_WARNING      => 'E_USER_WARNING',
			E_USER_NOTICE       => 'E_USER_NOTICE',
			E_RECOVERABLE_ERROR => 'E_RECOVERABLE_ERROR',
			E_DEPRECATED        => 'E_DEPRECATED',
			E_USER_DEPRECATED   => 'E_USER_DEPRECATED',
		);
		return $names[ $errno ] ?? 'E_UNKNOWN';
	}

	/**
	 * Level of a PHP error in the shared format, or null when it is not counted
	 * (notices).
	 *
	 * @param int $errno Error number.
	 * @return string|null warning|error|critical|deprecated|null
	 */
	public static function level( $errno ) {
		switch ( $errno ) {
			case E_WARNING:
			case E_USER_WARNING:
			case E_CORE_WARNING:
			case E_COMPILE_WARNING:
				return 'warning';
			case E_USER_ERROR:
			case E_RECOVERABLE_ERROR:
				return 'error';
			case E_ERROR:
			case E_PARSE:
			case E_CORE_ERROR:
			case E_COMPILE_ERROR:
				return 'critical';
			case E_DEPRECATED:
			case E_USER_DEPRECATED:
				return 'deprecated';
			default:
				return null;
		}
	}

	/**
	 * Fatal errors that only show up at shutdown (error_get_last()). The other
	 * counted levels go through the error handler, so they are not taken from
	 * error_get_last() again.
	 *
	 * @param int $errno Error number.
	 * @return bool
	 */
	public static function is_shutdown_only( $errno ) {
		return in_array( $errno, array( E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_CORE_WARNING, E_COMPILE_WARNING ), true );
	}

	/**
	 * Class of an uncaught exception, read from the message PHP writes for it
	 * ("Uncaught Foo\Bar: message in …"). Null for other fatal errors.
	 *
	 * @param string $message Fatal error message.
	 * @return string|null
	 */
	public static function uncaught_class( $message ) {
		if ( preg_match( '/^Uncaught ([A-Za-z_\x80-\xff\\\\][A-Za-z0-9_\x80-\xff\\\\]*)/', (string) $message, $m ) ) {
			return ltrim( $m[1], '\\' );
		}
		return null;
	}

	/**
	 * Replaces the variable parts of a message so that occurrences that only
	 * differ by a value fall in the same group. The result never leaves the
	 * site: only its keyed hash does.
	 *
	 * @param string $message Message.
	 * @return string
	 */
	public static function normalize( $message ) {
		$message = (string) $message;
		// An uncaught exception message ends with "in /path:line" and a stack trace.
		$message = preg_replace( '/\s+Stack trace:.*$/s', '', $message );
		// Order matters: quoted strings first, numbers last.
		$patterns = array(
			array( '/"(?:[^"\\\\]|\\\\.)*"/s', '<str>' ),
			array( "/'(?:[^'\\\\]|\\\\.)*'/s", '<str>' ),
			array( '/\b[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\b/i', '<uuid>' ),
			array( '/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/', '<email>' ),
			array( '#(?:[A-Za-z]:)?(?:[\\\\/][^\\\\/\s:;,()\'"<>]+){2,}#', '<path>' ),
			array( '/\b0x[0-9a-f]+\b/i', '<hex>' ),
			array( '/\b(?=[0-9a-f]*[a-f])(?=[0-9a-f]*[0-9])[0-9a-f]{8,}\b/i', '<hex>' ),
			array( '/-?\d+(?:\.\d+)?/', '<n>' ),
		);
		foreach ( $patterns as $pattern ) {
			$message = preg_replace( $pattern[0], $pattern[1], $message );
		}
		return trim( preg_replace( '/\s+/', ' ', $message ) );
	}

	/**
	 * Keyed hash of a normalised message (HMAC-SHA256, truncated). The key is
	 * private to the site, so a short message cannot be recovered by trying
	 * candidates.
	 *
	 * @param string $message Raw message.
	 * @param string $key     Site key.
	 * @return string
	 */
	public static function message_hash( $message, $key ) {
		return substr( hash_hmac( 'sha256', self::normalize( $message ), $key ), 0, self::HASH_LENGTH );
	}

	/**
	 * Stable group identifier, identical from one day to the next.
	 *
	 * @param array $group Group with level, type, code, file, line, message_hash and component.
	 * @return string
	 */
	public static function group_id( array $group ) {
		$parts = array(
			$group['level'],
			$group['type'],
			null === $group['code'] ? '' : (string) $group['code'],
			null === $group['file'] ? '' : (string) $group['file'],
			null === $group['line'] ? '' : (string) $group['line'],
			$group['message_hash'],
			isset( $group['component']['slug'] ) ? (string) $group['component']['slug'] : '',
		);
		return substr( hash( 'sha256', implode( "\n", $parts ) ), 0, self::HASH_LENGTH );
	}

	/**
	 * Error code in the shared format: a string, or null when empty or 0.
	 *
	 * @param mixed $code Code.
	 * @return string|null
	 */
	public static function code( $code ) {
		if ( null === $code || '' === $code || 0 === $code || '0' === $code ) {
			return null;
		}
		return is_scalar( $code ) ? (string) $code : null;
	}

	/**
	 * Normalises a file-system path for comparisons (forward slashes, no
	 * duplicate or trailing slash).
	 *
	 * @param string $path Path.
	 * @return string
	 */
	public static function normalize_path( $path ) {
		$path = str_replace( '\\', '/', (string) $path );
		$path = preg_replace( '#/+#', '/', $path );
		return rtrim( $path, '/' );
	}

	/**
	 * Attributes a file to a component and makes its path relative.
	 *
	 * @param string $file  Absolute file path.
	 * @param array  $roots {
	 *     Normalised absolute directories.
	 *
	 *     @type string   $plugins    WP_PLUGIN_DIR.
	 *     @type string   $mu_plugins WPMU_PLUGIN_DIR.
	 *     @type string[] $themes     Theme roots.
	 *     @type string   $abspath    ABSPATH.
	 * }
	 * @return array{component: array|null, file: string|null}
	 */
	public static function attribute( $file, array $roots ) {
		$file = self::normalize_path( $file );
		if ( '' === $file ) {
			return array(
				'component' => null,
				'file'      => null,
			);
		}

		$relative = self::relative( $file, $roots['plugins'] ?? '' );
		if ( null !== $relative ) {
			$parts = explode( '/', $relative, 2 );
			if ( 2 === count( $parts ) ) {
				return self::found( 'plugin', $parts[0], $parts[1] );
			}
			// Single-file plugin (wp-content/plugins/hello.php).
			return self::found( 'plugin', preg_replace( '/\.php$/', '', $parts[0] ), $parts[0] );
		}

		$relative = self::relative( $file, $roots['mu_plugins'] ?? '' );
		if ( null !== $relative ) {
			$parts = explode( '/', $relative, 2 );
			return self::found( 'mu-plugin', preg_replace( '/\.php$/', '', $parts[0] ), $relative );
		}

		foreach ( (array) ( $roots['themes'] ?? array() ) as $theme_root ) {
			$relative = self::relative( $file, $theme_root );
			if ( null !== $relative ) {
				$parts = explode( '/', $relative, 2 );
				if ( 2 === count( $parts ) ) {
					return self::found( 'theme', $parts[0], $parts[1] );
				}
			}
		}

		$relative = self::relative( $file, $roots['abspath'] ?? '' );
		if ( null !== $relative && ( 0 === strpos( $relative, 'wp-includes/' ) || 0 === strpos( $relative, 'wp-admin/' ) || false === strpos( $relative, '/' ) ) ) {
			return self::found( 'core', 'wordpress', $relative ); // phpcs:ignore WordPress.WP.CapitalPDangit.MisspelledInText -- Component slug of the shared format.
		}

		return array(
			'component' => null,
			'file'      => null,
		);
	}

	/**
	 * Whether a file belongs to WordPress core (wp-includes or wp-admin).
	 *
	 * @param string $file    Absolute file path.
	 * @param string $abspath Normalised ABSPATH.
	 * @return bool
	 */
	public static function is_core_file( $file, $abspath ) {
		$relative = self::relative( self::normalize_path( $file ), $abspath );
		return null !== $relative && ( 0 === strpos( $relative, 'wp-includes/' ) || 0 === strpos( $relative, 'wp-admin/' ) );
	}

	/**
	 * Location to report for a WordPress deprecation: the first frame outside
	 * core and outside this plugin, or the first frame with a file.
	 *
	 * @param array  $frames      debug_backtrace() frames.
	 * @param string $abspath     Normalised ABSPATH.
	 * @param string $own_dir     Normalised directory of this plugin.
	 * @return array{file: string, line: int|null}|null
	 */
	public static function deprecation_caller( array $frames, $abspath, $own_dir ) {
		$fallback = null;
		foreach ( $frames as $frame ) {
			if ( empty( $frame['file'] ) ) {
				continue;
			}
			$location = array(
				'file' => (string) $frame['file'],
				'line' => isset( $frame['line'] ) ? (int) $frame['line'] : null,
			);
			$file     = self::normalize_path( $frame['file'] );
			if ( '' !== $own_dir && null !== self::relative( $file, $own_dir ) ) {
				continue;
			}
			if ( null === $fallback ) {
				$fallback = $location;
			}
			if ( ! self::is_core_file( $file, $abspath ) ) {
				return $location;
			}
		}
		return $fallback;
	}

	/**
	 * Whether an E_USER_DEPRECATED or E_USER_NOTICE was raised by one of the
	 * core deprecation functions (already counted through their action).
	 *
	 * @param array $frames debug_backtrace() frames.
	 * @return bool
	 */
	public static function raised_by_wp_deprecation( array $frames ) {
		foreach ( $frames as $frame ) {
			if ( isset( $frame['function'] ) && ! isset( $frame['class'] ) && in_array( $frame['function'], self::WP_DEPRECATION_FUNCTIONS, true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Path of a file relative to a directory, or null when outside.
	 *
	 * @param string $file Normalised file.
	 * @param string $dir  Normalised directory.
	 * @return string|null
	 */
	private static function relative( $file, $dir ) {
		$dir = self::normalize_path( $dir );
		if ( '' === $dir || 0 !== strpos( $file, $dir . '/' ) ) {
			return null;
		}
		$relative = substr( $file, strlen( $dir ) + 1 );
		return '' === $relative ? null : $relative;
	}

	/**
	 * Builds an attribution result.
	 *
	 * @param string $type Component type.
	 * @param string $slug Component slug.
	 * @param string $file Relative file.
	 * @return array
	 */
	private static function found( $type, $slug, $file ) {
		return array(
			'component' => array(
				'type' => $type,
				'slug' => $slug,
			),
			'file'      => $file,
		);
	}
}
