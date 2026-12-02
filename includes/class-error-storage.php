<?php
/**
 * Storage of the daily error counters.
 *
 * @package Site_Portrait
 */

namespace Site_Portrait;

defined( 'ABSPATH' ) || exit;

/**
 * Where the counters live. The WordPress implementation is a table
 * (Error_Storage_Wpdb); tests use an in-memory one.
 *
 * Group rows: day (Y-m-d, UTC), id, level, type, code, file, line,
 * message_hash, component_type, component_slug, count, first_at, last_at
 * (Unix timestamps). Totals: day, level, count.
 */
interface Error_Storage {

	/**
	 * Identifiers among $ids that already exist for the day.
	 *
	 * @param string   $day Day.
	 * @param string[] $ids Group identifiers.
	 * @return string[]
	 */
	public function existing_ids( $day, array $ids );

	/**
	 * Number of distinct groups stored for the day.
	 *
	 * @param string $day Day.
	 * @return array{errors: int, deprecations: int}
	 */
	public function group_counts( $day );

	/**
	 * Adds counts: count is summed, first_at keeps the lowest value and
	 * last_at the highest.
	 *
	 * @param array $groups Group rows.
	 * @param array $totals Total rows.
	 */
	public function upsert( array $groups, array $totals );

	/**
	 * Deletes every day before $keep_from.
	 *
	 * @param string $keep_from First day to keep.
	 */
	public function purge( $keep_from );

	/**
	 * Reads the rows of the given days.
	 *
	 * @param string[] $days Days.
	 * @return array{groups: array, totals: array}
	 */
	public function read( array $days );

	/**
	 * Deletes every counter.
	 */
	public function clear();
}
