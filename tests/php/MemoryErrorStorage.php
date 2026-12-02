<?php
/**
 * In-memory Error_Storage with the same semantics as the table.
 *
 * @package Site_Portrait
 */

use Site_Portrait\Error_Storage;

final class MemoryErrorStorage implements Error_Storage {

	/** @var array Group rows keyed by "day|id". */
	public $groups = array();

	/** @var array Totals keyed by "day|level". */
	public $totals = array();

	public function existing_ids( $day, array $ids ) {
		return array_values(
			array_filter(
				$ids,
				function ( $id ) use ( $day ) {
					return isset( $this->groups[ $day . '|' . $id ] );
				}
			)
		);
	}

	public function group_counts( $day ) {
		$counts = array(
			'errors'       => 0,
			'deprecations' => 0,
		);
		foreach ( $this->groups as $row ) {
			if ( $row['day'] === $day ) {
				++$counts[ 'deprecated' === $row['level'] ? 'deprecations' : 'errors' ];
			}
		}
		return $counts;
	}

	public function upsert( array $groups, array $totals ) {
		foreach ( $groups as $g ) {
			$key = $g['day'] . '|' . $g['id'];
			if ( isset( $this->groups[ $key ] ) ) {
				$this->groups[ $key ]['count']   += $g['count'];
				$this->groups[ $key ]['first_at'] = min( $this->groups[ $key ]['first_at'], $g['first_at'] );
				$this->groups[ $key ]['last_at']  = max( $this->groups[ $key ]['last_at'], $g['last_at'] );
			} else {
				$this->groups[ $key ] = $g;
			}
		}
		foreach ( $totals as $t ) {
			$key                  = $t['day'] . '|' . $t['level'];
			$this->totals[ $key ] = array(
				'day'   => $t['day'],
				'level' => $t['level'],
				'count' => ( $this->totals[ $key ]['count'] ?? 0 ) + $t['count'],
			);
		}
	}

	public function purge( $keep_from ) {
		foreach ( array( 'groups', 'totals' ) as $set ) {
			foreach ( $this->$set as $key => $row ) {
				if ( $row['day'] < $keep_from ) {
					unset( $this->$set[ $key ] );
				}
			}
		}
	}

	public function read( array $days ) {
		$in = static function ( $row ) use ( $days ) {
			return in_array( $row['day'], $days, true );
		};
		return array(
			'groups' => array_values( array_filter( $this->groups, $in ) ),
			'totals' => array_values( array_filter( $this->totals, $in ) ),
		);
	}

	public function clear() {
		$this->groups = array();
		$this->totals = array();
	}
}
