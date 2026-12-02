<?php
/**
 * Observes PHP errors and WordPress deprecations during a request and adds
 * them to the daily counters once, at shutdown.
 *
 * @package Site_Portrait
 */

namespace Site_Portrait;

defined( 'ABSPATH' ) || exit;

/**
 * Only observes: it never changes error_reporting, display_errors or
 * WP_DEBUG, never hides an error, never throws and never writes to the log.
 * Messages are hashed as soon as they are seen and never stored.
 */
final class Error_Recorder {

	/**
	 * Maximum number of distinct groups per day and per kind (errors,
	 * deprecations). Beyond, totals still grow but no group is created.
	 */
	const DAILY_GROUP_CAP = 200;

	/**
	 * Maximum number of distinct groups kept in memory during one request.
	 */
	const REQUEST_GROUP_CAP = 300;

	/**
	 * Levels of the totals (shared format).
	 */
	const LEVELS = array( 'warning', 'error', 'critical', 'alert', 'emergency' );

	/**
	 * Key of the message hashes.
	 *
	 * @var string
	 */
	private $key;

	/**
	 * Returns the current time (float seconds).
	 *
	 * @var callable
	 */
	private $clock;

	/**
	 * Groups seen during the request, keyed by a local fingerprint.
	 *
	 * @var array
	 */
	private $groups = array();

	/**
	 * Totals per day and level.
	 *
	 * @var array
	 */
	private $totals = array();

	/**
	 * Message hashes already computed, keyed by a local fingerprint.
	 *
	 * @var array
	 */
	private $hashes = array();

	/**
	 * Previous error handler.
	 *
	 * @var callable|null
	 */
	private $previous_handler = null;

	/**
	 * Reentrancy guard.
	 *
	 * @var bool
	 */
	private $busy = false;

	/**
	 * Constructor.
	 *
	 * @param string        $key   Key of the message hashes.
	 * @param callable|null $clock Returns the current time; defaults to microtime(true).
	 */
	public function __construct( $key, $clock = null ) {
		$this->key   = (string) $key;
		$this->clock = null !== $clock ? $clock : static function () {
			return microtime( true );
		};
	}

	/**
	 * Installs the error handler, chained on the previous one, and the
	 * WordPress deprecation hooks.
	 */
	public function start() {
		$this->install_handler();
		foreach ( Error_Fingerprint::WP_DEPRECATION_HOOKS as $hook ) {
			add_action( $hook, array( $this, 'record_wp_deprecation_' . $hook ), 10, 4 );
		}
	}

	/**
	 * Installs the error handler once, chained on the previous one. A handler
	 * installed later by other code keeps its place.
	 */
	public function install_handler() {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Observes errors to count them (opt-in, see readme); the previous handler is always called.
		$previous               = set_error_handler( array( $this, 'handle_error' ) );
		$this->previous_handler = is_callable( $previous ) ? $previous : null;
	}

	/**
	 * Error handler. Counts the error, then gives it to the previous handler,
	 * or lets PHP handle it as usual.
	 *
	 * @param int    $errno   Level.
	 * @param string $errstr  Message.
	 * @param string $errfile File.
	 * @param int    $errline Line.
	 * @return bool
	 */
	public function handle_error( $errno, $errstr, $errfile = '', $errline = 0 ) {
		// Errors silenced with @ or excluded by error_reporting are not counted.
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.prevent_path_disclosure_error_reporting, WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_error_reporting -- Read only (no argument), never changed.
		if ( ! $this->busy && ( error_reporting() & $errno ) ) {
			$this->busy = true;
			try {
				$this->record_php_error( (int) $errno, (string) $errstr, (string) $errfile, (int) $errline );
			} catch ( \Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- Counting must never disturb the request.
			}
			$this->busy = false;
		}

		if ( null !== $this->previous_handler ) {
			return (bool) call_user_func( $this->previous_handler, $errno, $errstr, $errfile, $errline );
		}
		return false;
	}

	/**
	 * Counts a PHP error given to the handler.
	 *
	 * @param int    $errno   Level.
	 * @param string $errstr  Message.
	 * @param string $errfile File.
	 * @param int    $errline Line.
	 */
	public function record_php_error( $errno, $errstr, $errfile, $errline ) {
		$level = Error_Fingerprint::level( $errno );
		if ( null === $level ) {
			return;
		}
		if ( E_USER_DEPRECATED === $errno ) {
			// With WP_DEBUG on, core deprecations raise this after their action.
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- Local frames only, never stored or sent.
			$frames = debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 8 );
			if ( Error_Fingerprint::raised_by_wp_deprecation( $frames ) ) {
				return;
			}
		}
		$this->record( $level, Error_Fingerprint::type_name( $errno ), null, $errfile, $errline, $errstr );
	}

	/**
	 * Reads a fatal error at shutdown. Uncaught exceptions are fatal errors
	 * whose message starts with "Uncaught <class>".
	 *
	 * @param array|null $error error_get_last().
	 */
	public function record_fatal( $error ) {
		if ( ! is_array( $error ) || ! isset( $error['type'] ) || ! Error_Fingerprint::is_shutdown_only( (int) $error['type'] ) ) {
			return;
		}
		$message = isset( $error['message'] ) ? (string) $error['message'] : '';
		$class   = E_ERROR === (int) $error['type'] ? Error_Fingerprint::uncaught_class( $message ) : null;
		$this->record(
			Error_Fingerprint::level( (int) $error['type'] ),
			null !== $class ? $class : Error_Fingerprint::type_name( (int) $error['type'] ),
			null,
			isset( $error['file'] ) ? (string) $error['file'] : '',
			isset( $error['line'] ) ? (int) $error['line'] : 0,
			$message
		);
	}

	/**
	 * Counts a WordPress deprecation action.
	 *
	 * @param string $hook  Action name.
	 * @param array  $args  Action arguments (names and versions, used for the hash only).
	 * @param array  $frames debug_backtrace() frames, to find the caller.
	 * @param string $abspath Normalised ABSPATH.
	 * @param string $own_dir Normalised directory of this plugin.
	 */
	public function record_wp_deprecation( $hook, array $args, array $frames, $abspath, $own_dir ) {
		$caller  = Error_Fingerprint::deprecation_caller( $frames, $abspath, $own_dir );
		$message = implode( ' ', array_map( array( self::class, 'scalar' ), $args ) );
		$this->record( 'deprecated', $hook, null, null !== $caller ? $caller['file'] : '', null !== $caller ? $caller['line'] : 0, $message );
	}

	/**
	 * Dispatches deprecated_*_run and doing_it_wrong_run actions.
	 *
	 * @param string $name      Method name.
	 * @param array  $arguments Action arguments.
	 */
	public function __call( $name, $arguments ) {
		$prefix = 'record_wp_deprecation_';
		if ( 0 !== strpos( $name, $prefix ) || $this->busy ) {
			return;
		}
		$hook = substr( $name, strlen( $prefix ) );
		if ( ! in_array( $hook, Error_Fingerprint::WP_DEPRECATION_HOOKS, true ) ) {
			return;
		}
		$this->busy = true;
		try {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- Finds the plugin or theme that called the deprecated code; frames stay local.
			$frames = debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 12 );
			$this->record_wp_deprecation(
				$hook,
				$arguments,
				$frames,
				Error_Fingerprint::normalize_path( ABSPATH ),
				Error_Fingerprint::normalize_path( dirname( __DIR__ ) )
			);
		} catch ( \Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- Counting must never disturb the request.
		}
		$this->busy = false;
	}

	/**
	 * Adds one occurrence to the in-memory counters.
	 *
	 * @param string      $level   Level.
	 * @param string      $type    Type.
	 * @param string|null $code    Code.
	 * @param string      $file    Absolute file.
	 * @param int|null    $line    Line.
	 * @param string      $message Message (hashed here, never kept).
	 */
	public function record( $level, $type, $code, $file, $line, $message ) {
		$now  = (float) call_user_func( $this->clock );
		$day  = gmdate( 'Y-m-d', (int) $now );
		$line = $line > 0 ? (int) $line : null;

		$total_level = 'deprecated' === $level ? 'deprecated' : $level;
		if ( ! isset( $this->totals[ $day ][ $total_level ] ) ) {
			$this->totals[ $day ][ $total_level ] = 0;
		}
		++$this->totals[ $day ][ $total_level ];

		$local = md5( $level . "\n" . $type . "\n" . $file . "\n" . $line . "\n" . $message );
		if ( ! isset( $this->hashes[ $local ] ) ) {
			$this->hashes[ $local ] = Error_Fingerprint::message_hash( $message, $this->key );
		}
		$key = $day . "\n" . $local;

		if ( isset( $this->groups[ $key ] ) ) {
			++$this->groups[ $key ]['count'];
			$this->groups[ $key ]['last_at'] = (int) $now;
			return;
		}
		if ( count( $this->groups ) >= self::REQUEST_GROUP_CAP ) {
			return;
		}
		$this->groups[ $key ] = array(
			'day'          => $day,
			'level'        => $level,
			'type'         => substr( (string) $type, 0, 191 ),
			'code'         => Error_Fingerprint::code( $code ),
			'abs_file'     => $file,
			'line'         => $line,
			'message_hash' => $this->hashes[ $local ],
			'count'        => 1,
			'first_at'     => (int) $now,
			'last_at'      => (int) $now,
		);
	}

	/**
	 * Whether anything was counted.
	 *
	 * @return bool
	 */
	public function has_counts() {
		return ! empty( $this->totals );
	}

	/**
	 * Writes the counters (one upsert) and purges old days. Groups are
	 * attributed to a plugin, theme or core here, with relative paths.
	 *
	 * @param Error_Storage $storage Storage.
	 * @param array         $roots   Roots for Error_Fingerprint::attribute().
	 */
	public function flush( Error_Storage $storage, array $roots ) {
		if ( ! $this->has_counts() ) {
			return;
		}

		$by_day = array();
		foreach ( $this->groups as $group ) {
			$where              = Error_Fingerprint::attribute( $group['abs_file'], $roots );
			$group['file']      = $where['file'];
			$group['line']      = null === $where['file'] ? null : $group['line'];
			$group['component'] = $where['component'];
			$group['id']        = Error_Fingerprint::group_id( $group );
			unset( $group['abs_file'] );

			$id = $group['id'];
			if ( isset( $by_day[ $group['day'] ][ $id ] ) ) {
				// Two absolute paths can end up in the same group.
				$existing                       = $by_day[ $group['day'] ][ $id ];
				$existing['count']             += $group['count'];
				$existing['first_at']           = min( $existing['first_at'], $group['first_at'] );
				$existing['last_at']            = max( $existing['last_at'], $group['last_at'] );
				$by_day[ $group['day'] ][ $id ] = $existing;
			} else {
				$by_day[ $group['day'] ][ $id ] = $group;
			}
		}

		$rows = array();
		foreach ( $by_day as $day => $groups ) {
			$existing = array_flip( $storage->existing_ids( $day, array_keys( $groups ) ) );
			$counts   = $storage->group_counts( $day );
			$room     = array(
				'errors'       => max( 0, self::DAILY_GROUP_CAP - $counts['errors'] ),
				'deprecations' => max( 0, self::DAILY_GROUP_CAP - $counts['deprecations'] ),
			);
			uasort(
				$groups,
				static function ( $a, $b ) {
					return $b['count'] <=> $a['count'];
				}
			);
			foreach ( $groups as $id => $group ) {
				if ( ! isset( $existing[ $id ] ) ) {
					$kind = 'deprecated' === $group['level'] ? 'deprecations' : 'errors';
					if ( $room[ $kind ] <= 0 ) {
						continue;
					}
					--$room[ $kind ];
				}
				$rows[] = $group;
			}
		}

		$totals = array();
		foreach ( $this->totals as $day => $levels ) {
			foreach ( $levels as $level => $count ) {
				$totals[] = array(
					'day'   => $day,
					'level' => $level,
					'count' => $count,
				);
			}
		}

		$storage->upsert( $rows, $totals );
		$storage->purge( self::days( (float) call_user_func( $this->clock ) )[1] );

		$this->groups = array();
		$this->totals = array();
	}

	/**
	 * Today and yesterday (UTC).
	 *
	 * @param float $now Current time.
	 * @return string[]
	 */
	public static function days( $now ) {
		return array( gmdate( 'Y-m-d', (int) $now ), gmdate( 'Y-m-d', (int) $now - 86400 ) );
	}

	/**
	 * Builds the days of the shared format from stored rows: today, then
	 * yesterday, even when empty.
	 *
	 * @param array    $stored   Error_Storage::read() result.
	 * @param string[] $days     Days, most recent first.
	 * @param callable $versions Returns the version of a component (type, slug), or null.
	 * @return array
	 */
	public static function format_days( array $stored, array $days, $versions ) {
		$result = array();
		foreach ( $days as $day ) {
			$totals = array_fill_keys( self::LEVELS, 0 );
			$dep    = 0;
			foreach ( $stored['totals'] as $row ) {
				if ( $row['day'] !== $day ) {
					continue;
				}
				if ( 'deprecated' === $row['level'] ) {
					$dep += (int) $row['count'];
				} elseif ( isset( $totals[ $row['level'] ] ) ) {
					$totals[ $row['level'] ] += (int) $row['count'];
				}
			}

			$errors       = array();
			$deprecations = array();
			foreach ( $stored['groups'] as $row ) {
				if ( $row['day'] !== $day ) {
					continue;
				}
				if ( 'deprecated' === $row['level'] ) {
					$deprecations[] = $row;
				} else {
					$errors[] = $row;
				}
			}

			$result[] = array(
				'date'           => $day,
				'totals'         => $totals,
				'groups'         => self::top( $errors, 20, $versions ),
				'groups_omitted' => max( 0, count( $errors ) - 20 ),
				'deprecations'   => array(
					'total'          => $dep,
					'groups'         => self::top( $deprecations, 10, $versions ),
					'groups_omitted' => max( 0, count( $deprecations ) - 10 ),
				),
			);
		}
		return $result;
	}

	/**
	 * Most frequent groups, formatted.
	 *
	 * @param array    $rows     Rows.
	 * @param int      $limit    Number of groups.
	 * @param callable $versions Version resolver.
	 * @return array
	 */
	private static function top( array $rows, $limit, $versions ) {
		usort(
			$rows,
			static function ( $a, $b ) {
				$order = (int) $b['count'] <=> (int) $a['count'];
				return 0 !== $order ? $order : strcmp( (string) $a['id'], (string) $b['id'] );
			}
		);
		$groups = array();
		foreach ( array_slice( $rows, 0, $limit ) as $row ) {
			$component = null;
			if ( ! empty( $row['component']['type'] ) ) {
				$component = array(
					'type'    => (string) $row['component']['type'],
					'slug'    => (string) $row['component']['slug'],
					'version' => call_user_func( $versions, $row['component']['type'], $row['component']['slug'] ),
				);
			}
			$groups[] = array(
				'id'           => (string) $row['id'],
				'level'        => (string) $row['level'],
				'type'         => (string) $row['type'],
				'code'         => Error_Fingerprint::code( $row['code'] ),
				'file'         => null === $row['file'] ? null : (string) $row['file'],
				'line'         => null === $row['line'] ? null : (int) $row['line'],
				'message_hash' => (string) $row['message_hash'],
				'component'    => $component,
				'count'        => (int) $row['count'],
				'first_at'     => gmdate( 'Y-m-d\TH:i:s\Z', (int) $row['first_at'] ),
				'last_at'      => gmdate( 'Y-m-d\TH:i:s\Z', (int) $row['last_at'] ),
			);
		}
		return $groups;
	}

	/**
	 * Scalar text of an action argument (objects and arrays are ignored).
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	private static function scalar( $value ) {
		return is_scalar( $value ) ? (string) $value : '';
	}
}
