<?php
/**
 * Daily error counters stored in a table of the plugin.
 *
 * @package Site_Portrait
 */

namespace Site_Portrait;

defined( 'ABSPATH' ) || exit;

/**
 * One row per day and group, plus one row per day and level for the totals
 * (is_total = 1, group_id = "total:<level>"). Database errors are silenced:
 * counting must never print or log anything.
 *
 * phpcs:disable WordPress.DB.DirectDatabaseQuery -- Custom table; counters are never cached.
 * phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The table name is built from the trusted base prefix.
 */
final class Error_Storage_Wpdb implements Error_Storage {

	/**
	 * Name of the table.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->base_prefix . 'site_portrait_errors';
	}

	/**
	 * CREATE TABLE statement for dbDelta.
	 *
	 * @param string $charset_collate Charset and collation.
	 * @return string
	 */
	public static function schema( $charset_collate ) {
		$table = self::table();
		return "CREATE TABLE {$table} (
			day char(10) NOT NULL,
			group_id varchar(32) NOT NULL,
			is_total tinyint(1) unsigned NOT NULL DEFAULT 0,
			level varchar(16) NOT NULL DEFAULT '',
			type varchar(191) NOT NULL DEFAULT '',
			code varchar(64) NULL,
			file varchar(255) NULL,
			line int(10) unsigned NULL,
			message_hash varchar(16) NOT NULL DEFAULT '',
			component_type varchar(16) NULL,
			component_slug varchar(191) NULL,
			hits bigint(20) unsigned NOT NULL DEFAULT 0,
			first_at bigint(20) unsigned NOT NULL DEFAULT 0,
			last_at bigint(20) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY  (day,group_id)
		) {$charset_collate};";
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string   $day Day.
	 * @param string[] $ids Group identifiers.
	 * @return string[]
	 */
	public function existing_ids( $day, array $ids ) {
		global $wpdb;
		if ( empty( $ids ) ) {
			return array();
		}
		$table = self::table();
		$in    = implode( ',', array_fill( 0, count( $ids ), '%s' ) );
		return $this->quietly(
			static function () use ( $wpdb, $table, $in, $day, $ids ) {
				// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $in holds one %s per identifier.
				return (array) $wpdb->get_col( $wpdb->prepare( "SELECT group_id FROM {$table} WHERE day = %s AND is_total = 0 AND group_id IN ({$in})", array_merge( array( $day ), array_values( $ids ) ) ) );
			},
			array()
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $day Day.
	 * @return array{errors: int, deprecations: int}
	 */
	public function group_counts( $day ) {
		global $wpdb;
		$table = self::table();
		return $this->quietly(
			static function () use ( $wpdb, $table, $day ) {
				return array(
					'errors'       => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE day = %s AND is_total = 0 AND level <> %s", $day, 'deprecated' ) ),
					'deprecations' => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE day = %s AND is_total = 0 AND level = %s", $day, 'deprecated' ) ),
				);
			},
			array(
				'errors'       => Error_Recorder::DAILY_GROUP_CAP,
				'deprecations' => Error_Recorder::DAILY_GROUP_CAP,
			)
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param array $groups Group rows.
	 * @param array $totals Total rows.
	 */
	public function upsert( array $groups, array $totals ) {
		global $wpdb;
		$tuples = array();
		$values = array();
		foreach ( $groups as $g ) {
			$this->tuple(
				$tuples,
				$values,
				array(
					array( '%s', $g['day'] ),
					array( '%s', $g['id'] ),
					array( '%d', 0 ),
					array( '%s', $g['level'] ),
					array( '%s', $g['type'] ),
					array( '%s', $g['code'] ),
					array( '%s', $g['file'] ),
					array( '%d', $g['line'] ),
					array( '%s', $g['message_hash'] ),
					array( '%s', $g['component']['type'] ?? null ),
					array( '%s', $g['component']['slug'] ?? null ),
					array( '%d', $g['count'] ),
					array( '%d', $g['first_at'] ),
					array( '%d', $g['last_at'] ),
				)
			);
		}
		foreach ( $totals as $t ) {
			$this->tuple(
				$tuples,
				$values,
				array(
					array( '%s', $t['day'] ),
					array( '%s', 'total:' . $t['level'] ),
					array( '%d', 1 ),
					array( '%s', $t['level'] ),
					array( '%s', '' ),
					array( '%s', null ),
					array( '%s', null ),
					array( '%d', null ),
					array( '%s', '' ),
					array( '%s', null ),
					array( '%s', null ),
					array( '%d', $t['count'] ),
					array( '%d', 0 ),
					array( '%d', 0 ),
				)
			);
		}
		if ( empty( $tuples ) ) {
			return;
		}
		$table = self::table();
		$sql   = "INSERT INTO {$table} (day, group_id, is_total, level, type, code, file, line, message_hash, component_type, component_slug, hits, first_at, last_at) VALUES "
			. implode( ', ', $tuples )
			. ' ON DUPLICATE KEY UPDATE hits = hits + VALUES(hits), first_at = LEAST(first_at, VALUES(first_at)), last_at = GREATEST(last_at, VALUES(last_at))';
		$this->quietly(
			static function () use ( $wpdb, $sql, $values ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Placeholders are built in tuple().
				return $wpdb->query( $wpdb->prepare( $sql, $values ) );
			},
			false
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $keep_from First day to keep.
	 */
	public function purge( $keep_from ) {
		global $wpdb;
		$table = self::table();
		$this->quietly(
			static function () use ( $wpdb, $table, $keep_from ) {
				return $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE day < %s", $keep_from ) );
			},
			false
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string[] $days Days.
	 * @return array{groups: array, totals: array}
	 */
	public function read( array $days ) {
		global $wpdb;
		$result = array(
			'groups' => array(),
			'totals' => array(),
		);
		if ( empty( $days ) ) {
			return $result;
		}
		$table = self::table();
		$in    = implode( ',', array_fill( 0, count( $days ), '%s' ) );
		$rows  = $this->quietly(
			static function () use ( $wpdb, $table, $in, $days ) {
				// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $in holds one %s per day.
				return (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE day IN ({$in})", array_values( $days ) ), ARRAY_A );
			},
			array()
		);
		foreach ( $rows as $row ) {
			if ( (int) $row['is_total'] ) {
				$result['totals'][] = array(
					'day'   => $row['day'],
					'level' => $row['level'],
					'count' => (int) $row['hits'],
				);
				continue;
			}
			$result['groups'][] = array(
				'day'          => $row['day'],
				'id'           => $row['group_id'],
				'level'        => $row['level'],
				'type'         => $row['type'],
				'code'         => $row['code'],
				'file'         => $row['file'],
				'line'         => null === $row['line'] ? null : (int) $row['line'],
				'message_hash' => $row['message_hash'],
				'component'    => null === $row['component_type'] ? null : array(
					'type' => $row['component_type'],
					'slug' => $row['component_slug'],
				),
				'count'        => (int) $row['hits'],
				'first_at'     => (int) $row['first_at'],
				'last_at'      => (int) $row['last_at'],
			);
		}
		return $result;
	}

	/**
	 * {@inheritDoc}
	 */
	public function clear() {
		global $wpdb;
		$table = self::table();
		$this->quietly(
			static function () use ( $wpdb, $table ) {
				return $wpdb->query( "DELETE FROM {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- No user input.
			},
			false
		);
	}

	/**
	 * Adds one row of placeholders. prepare() has no NULL placeholder, so
	 * null values are written as NULL directly.
	 *
	 * @param string[] $tuples Tuples so far.
	 * @param array    $values Values so far.
	 * @param array    $cells  (placeholder, value) pairs.
	 */
	private function tuple( array &$tuples, array &$values, array $cells ) {
		$placeholders = array();
		foreach ( $cells as $cell ) {
			if ( null === $cell[1] ) {
				$placeholders[] = 'NULL';
			} else {
				$placeholders[] = $cell[0];
				$values[]       = $cell[1];
			}
		}
		$tuples[] = '(' . implode( ', ', $placeholders ) . ')';
	}

	/**
	 * Runs a query with database errors silenced.
	 *
	 * @param callable $query    Query.
	 * @param mixed    $fallback Value on failure.
	 * @return mixed
	 */
	private function quietly( $query, $fallback ) {
		global $wpdb;
		if ( ! isset( $wpdb ) ) {
			return $fallback;
		}
		$suppressed = $wpdb->suppress_errors( true );
		try {
			$result = call_user_func( $query );
		} catch ( \Throwable $e ) {
			$result = $fallback;
		}
		$wpdb->suppress_errors( $suppressed );
		return null === $result || false === $result ? $fallback : $result;
	}
}
