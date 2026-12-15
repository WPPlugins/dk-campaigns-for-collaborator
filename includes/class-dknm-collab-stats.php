<?php
/**
 * Period math, revenue totals, and chart buckets.
 *
 * @package DK_Campaigns_For_Collaborator
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Period buckets, paid and request rules, and demo data.
 */
class DKNM_COLLAB_Stats {

	/**
	 * Statuses that count as paid revenue. "Posted" is Collaborator's
	 * completed state (article published, funds released to the owner).
	 *
	 * @return string[]
	 */
	public static function paid_statuses() {
		return (array) dknm_collab_apply_filters( 'dknm_collab_paid_statuses', array( 'Posted' ) );
	}

	/**
	 * API v2 status codes that count as paid revenue: `complete` (Posted, money went to the owner).
	 * Never `reject`, `reject_client`, or `reject_arbitration`.
	 *
	 * @return string[]
	 */
	public static function paid_codes() {
		$codes = array_diff( (array) dknm_collab_apply_filters( 'dknm_collab_paid_status_codes', array( 'complete' ) ), array( 'reject', 'reject_client', 'reject_arbitration' ) );
		return $codes ? array_values( $codes ) : array( 'complete' );
	}

	/**
	 * Statuses that will not change again.
	 *
	 * @return string[]
	 */
	public static function final_statuses() {
		return (array) dknm_collab_apply_filters( 'dknm_collab_final_statuses', array( 'Posted', 'Rejected', 'Rejected by the owner', 'Revoked', 'Disrupted by arbitrage' ) );
	}

	/**
	 * Statuses shown as new requests that need a look.
	 *
	 * @return string[]
	 */
	public static function request_statuses() {
		return (array) dknm_collab_apply_filters( 'dknm_collab_request_statuses', array( 'Pending approval', 'New', 'New request' ) );
	}

	/**
	 * Whether a deal counts as paid revenue.
	 *
	 * @param array $deal Deal in the shape DKNM_COLLAB_API::normalize() returns.
	 * @return bool
	 */
	public static function is_paid( array $deal ) {
		if ( ! empty( $deal['status_code'] ) ) {
			return in_array( $deal['status_code'], self::paid_codes(), true );
		}
		return in_array( $deal['status'], self::paid_statuses(), true );
	}

	/**
	 * Whether a deal is a pending request.
	 *
	 * @param array $deal Deal in the shape DKNM_COLLAB_API::normalize() returns.
	 * @return bool
	 */
	public static function is_request( array $deal ) {
		return in_array( $deal['status'], self::request_statuses(), true );
	}

	/**
	 * Date used for period filtering and revenue. The API has no posted date,
	 * and Collaborator rewrites updatedAt on old deals (all 367 Posted deals
	 * showed updatedAt in Oct 2026), so createdAt is the only stable date.
	 * Filter `dknm_collab_date_field` can return 'updated'.
	 *
	 * @param array $deal Deal in the shape DKNM_COLLAB_API::normalize() returns.
	 * @return int
	 */
	public static function deal_time( array $deal ) {
		$field = 'updated' === dknm_collab_apply_filters( 'dknm_collab_date_field', 'created' ) ? 'updated' : 'created';
		$t     = (int) $deal[ $field ];
		return $t ? $t : (int) ( $deal['created'] ? $deal['created'] : $deal['updated'] );
	}

	/**
	 * Timestamp a deal's revenue is counted on.
	 *
	 * @param array $deal Deal in the shape DKNM_COLLAB_API::normalize() returns.
	 * @return int
	 */
	public static function revenue_time( array $deal ) {
		return self::deal_time( $deal );
	}

	/**
	 * Period keys and their labels.
	 *
	 * @return array<string,string>
	 */
	public static function periods() {
		return array(
			'today' => __( 'Today', 'dk-campaigns-for-collaborator' ),
			'week'  => __( 'Week', 'dk-campaigns-for-collaborator' ),
			'month' => __( 'Month', 'dk-campaigns-for-collaborator' ),
			'year'  => __( 'Year', 'dk-campaigns-for-collaborator' ),
			'all'   => __( 'All Time', 'dk-campaigns-for-collaborator' ),
		);
	}

	/**
	 * Normalize a period key, defaulting to the current month.
	 *
	 * @param mixed $key Period key from the request.
	 * @return string
	 */
	public static function period( $key ) {
		$key = sanitize_key( (string) $key );
		return array_key_exists( $key, self::periods() ) ? $key : 'month';
	}

	/**
	 * Start and end timestamps of a period.
	 *
	 * @param string $period Period key: today, week, month, year or all.
	 * @param array  $deals Deals, used to find the earliest date for all time.
	 * @return array{0:int,1:int} Start and end timestamps (start 0 for all time).
	 */
	public static function range( $period, array $deals = array() ) {
		$buckets = self::buckets( $period, $deals );
		if ( ! $buckets ) {
			return array( 0, time() );
		}
		return array( 'all' === $period ? 0 : $buckets[0]['start'], time() );
	}

	/**
	 * Totals per currency, the posted count, and chart points for demo deals.
	 *
	 * @param string                         $period Period key: today, week, month, year or all.
	 * @param array<int,array<string,mixed>> $deals Deals in the shape DKNM_COLLAB_API::normalize() returns.
	 * @return array{totals:array<string,float>,count:int,points:array<int,array{label:string,value:float,count:int}>}
	 */
	public static function series( $period, array $deals ) {
		$buckets = self::buckets( $period, $deals );
		$points  = array();
		foreach ( $buckets as $b ) {
			$points[] = array(
				'label' => $b['label'],
				'value' => 0.0,
				'count' => 0,
				'start' => $b['start'],
				'end'   => $b['end'],
				'unit'  => $b['unit'] ?? '',
			);
		}
		$totals = array();
		$count  = 0;
		$start  = $buckets ? $buckets[0]['start'] : 0;
		if ( 'all' === $period ) {
			$start = 0;
		}
		foreach ( $deals as $deal ) {
			if ( ! self::is_paid( $deal ) ) {
				continue;
			}
			$t = self::revenue_time( $deal );
			if ( $t < $start || $t > time() ) {
				continue;
			}
			$cur            = $deal['currency'] ? $deal['currency'] : 'USD';
			$totals[ $cur ] = ( $totals[ $cur ] ?? 0 ) + (float) $deal['amount'];
			++$count;
			foreach ( $points as $i => $p ) {
				if ( $t >= $p['start'] && $t <= $p['end'] ) {
					// Chart uses the primary currency only.
					if ( self::primary_currency( $deals ) === $cur ) {
						$points[ $i ]['value'] += (float) $deal['amount'];
					}
					++$points[ $i ]['count'];
					break;
				}
			}
		}
		ksort( $totals );
		return array(
			'totals' => $totals,
			'count'  => $count,
			'points' => $points,
		);
	}

	/**
	 * The currency most of the given deals use.
	 *
	 * @param array $deals Deals to count.
	 * @return string
	 */
	public static function primary_currency( array $deals ) {
		static $memo = array();
		$key         = md5( (string) count( $deals ) . ( $deals ? $deals[0]['id'] : '' ) );
		if ( isset( $memo[ $key ] ) ) {
			return $memo[ $key ];
		}
		$c = array();
		foreach ( $deals as $d ) {
			if ( $d['currency'] ) {
				$c[ $d['currency'] ] = ( $c[ $d['currency'] ] ?? 0 ) + 1;
			}
		}
		arsort( $c );
		$memo[ $key ] = $c ? (string) key( $c ) : 'USD';
		return $memo[ $key ];
	}

	/**
	 * Chart buckets for a period.
	 *
	 * @param string $period Period key: today, week, month, year or all.
	 * @param array  $deals Deals, used to find the earliest date for all time.
	 * @param int    $earliest Timestamp of the oldest deal, or 0.
	 * @return array<int,array{label:string,start:int,end:int}>
	 */
	public static function buckets( $period, array $deals = array(), $earliest = 0 ) {
		$tz  = wp_timezone();
		$now = new DateTimeImmutable( 'now', $tz );
		if ( 'today' === $period ) {
			$out  = array();
			$last = (int) $now->format( 'G' );
			for ( $h = 0; $h <= $last; $h++ ) {
				$from  = $now->setTime( $h, 0, 0 );
				$out[] = array(
					'unit'  => 'hour',
					'label' => wp_date( 'g A', $from->getTimestamp(), $tz ),
					'start' => $from->getTimestamp(),
					'end'   => $from->setTime( $h, 59, 59 )->getTimestamp(),
				);
			}
			return $out;
		}
		if ( 'week' === $period ) {
			$delta = ( (int) $now->format( 'w' ) - (int) get_option( 'start_of_week' ) + 7 ) % 7;
			return self::days( $now->setTime( 0, 0, 0 )->modify( '-' . $delta . ' days' ), $now, 'D' );
		}
		if ( 'month' === $period ) {
			return self::days( $now->modify( 'first day of this month' )->setTime( 0, 0, 0 ), $now, 'j' );
		}
		if ( 'year' === $period ) {
			// All 12 months, future months included as zero bars.
			$jan = $now->setDate( (int) $now->format( 'Y' ), 1, 1 )->setTime( 0, 0, 0 );
			return self::months( $jan, $jan->setDate( (int) $now->format( 'Y' ), 12, 31 )->setTime( 23, 59, 59 ), 'M' );
		}
		$earliest = (int) $earliest;
		foreach ( $deals as $d ) {
			$t = self::deal_time( $d );
			if ( $t ) {
				$earliest = ( 0 === $earliest || $t < $earliest ) ? $t : $earliest;
			}
		}
		$from   = $earliest ? ( new DateTimeImmutable( '@' . $earliest ) )->setTimezone( $tz ) : $now;
		$months = ( (int) $now->format( 'Y' ) - (int) $from->format( 'Y' ) ) * 12 + (int) $now->format( 'n' ) - (int) $from->format( 'n' ) + 1;
		if ( $months > (int) dknm_collab_apply_filters( 'dknm_collab_all_time_monthly_max', 36 ) ) {
			return self::years( $from->setDate( (int) $from->format( 'Y' ), 1, 1 )->setTime( 0, 0, 0 ), $now );
		}
		return self::months( $from->modify( 'first day of this month' )->setTime( 0, 0, 0 ), $now, 'M Y' );
	}

	/**
	 * One bucket per day.
	 *
	 * @param DateTimeImmutable $from First day.
	 * @param DateTimeImmutable $now Last moment to include.
	 * @param string            $format wp_date() format for the labels.
	 * @return array
	 */
	private static function days( DateTimeImmutable $from, DateTimeImmutable $now, $format ) {
		$out    = array();
		$cursor = $from;
		while ( $cursor <= $now ) {
			$end    = $cursor->setTime( 23, 59, 59 );
			$out[]  = array(
				'unit'  => 'day',
				'label' => wp_date( $format, $cursor->getTimestamp(), wp_timezone() ),
				'start' => $cursor->getTimestamp(),
				'end'   => min( $end->getTimestamp(), $now->getTimestamp() ),
			);
			$cursor = $cursor->modify( '+1 day' );
		}
		return $out;
	}

	/**
	 * One bucket per month.
	 *
	 * @param DateTimeImmutable $from First month.
	 * @param DateTimeImmutable $now Last moment to include.
	 * @param string            $format wp_date() format for the labels.
	 * @return array
	 */
	private static function months( DateTimeImmutable $from, DateTimeImmutable $now, $format ) {
		$out    = array();
		$cursor = $from;
		while ( $cursor <= $now ) {
			$end    = $cursor->modify( 'last day of this month' )->setTime( 23, 59, 59 );
			$out[]  = array(
				'unit'  => 'month',
				'label' => wp_date( $format, $cursor->getTimestamp(), wp_timezone() ),
				'start' => $cursor->getTimestamp(),
				'end'   => min( $end->getTimestamp(), $now->getTimestamp() ),
			);
			$cursor = $cursor->modify( 'first day of next month' );
		}
		return $out;
	}

	/**
	 * One bucket per year.
	 *
	 * @param DateTimeImmutable $from First year.
	 * @param DateTimeImmutable $now Last moment to include.
	 * @return array
	 */
	private static function years( DateTimeImmutable $from, DateTimeImmutable $now ) {
		$out    = array();
		$cursor = $from;
		while ( $cursor <= $now ) {
			$end    = $cursor->setDate( (int) $cursor->format( 'Y' ), 12, 31 )->setTime( 23, 59, 59 );
			$out[]  = array(
				'unit'  => 'year',
				'label' => wp_date( 'Y', $cursor->getTimestamp(), wp_timezone() ),
				'start' => $cursor->getTimestamp(),
				'end'   => min( $end->getTimestamp(), $now->getTimestamp() ),
			);
			$cursor = $cursor->modify( '+1 year' );
		}
		return $out;
	}

	/**
	 * Deals dated (see deal_time()) inside the period, newest first. Feeds the
	 * list and the status counts; series() uses the same date and range.
	 *
	 * @param string $period Period key: today, week, month, year or all.
	 * @param array  $deals Demo deals.
	 * @return array
	 */
	public static function deals_in_period( $period, array $deals ) {
		if ( 'all' === $period ) {
			return $deals;
		}
		$buckets = self::buckets( $period, $deals );
		$start   = $buckets ? $buckets[0]['start'] : 0;
		$end     = time();
		return array_values(
			array_filter(
				$deals,
				static function ( $d ) use ( $start, $end ) {
					$t = self::deal_time( $d );
					return $t >= $start && $t <= $end;
				}
			)
		);
	}

	/**
	 * Clearly fake sample data for previews and screenshots.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function demo_deals() {
		$now      = time();
		$deals    = array();
		$statuses = array( 'Posted', 'Posted', 'Posted', 'Rejected by the owner', 'Posted', 'Rejected', 'Posted', 'Rejected by the owner' );
		for ( $i = 0; $i < 140; $i++ ) {
			$created = $now - ( $i * 2 * DAY_IN_SECONDS ) - ( 3600 + ( ( $i * 7919 ) % 36400 ) );
			$status  = 0 === $i ? 'Pending approval' : ( 1 === $i ? 'Pending approval' : ( 2 === $i ? 'In arbitration' : $statuses[ $i % count( $statuses ) ] ) );
			$price   = ( 0 === $i % 5 ) ? 149.0 : 99.0;
			$deals[] = array(
				'id'          => 9000000 - $i,
				'status'      => $status,
				'created'     => $created,
				'updated'     => min( $now, $created + ( 3600 + ( ( $i * 4999 ) % ( 3 * DAY_IN_SECONDS - 3600 ) ) ) ),
				'site'        => 'example.com',
				'customer'    => sprintf( 'Sample Customer %d', ( $i % 23 ) + 1 ),
				'format'      => 'Article',
				'price'       => number_format( $price, 2, '.', '' ) . ' USD',
				'amount'      => $price,
				'currency'    => 'USD',
				'prices'      => array( 'pricePublication' => number_format( $price, 2, '.', '' ) . ' USD' ),
				'publication' => '',
				'title'       => sprintf( 'Sample article request #%d: how marketers choose a CRM', $i + 1 ),
				'task'        => array(
					'url'             => 'sample-how-marketers-choose-a-crm',
					'metaTitle'       => 'How Marketers Choose a CRM (Sample)',
					'metaDescription' => 'Sample meta description for the preview dataset. Not a real request.',
					'keywords'        => 'crm; marketing automation; sample',
					'language'        => 'English',
					'contentHtml'     => '<h2>Sample article body</h2><p>This is <strong>demo content</strong> used to preview the widget. It contains a <a href="https://example.com/">sample link</a>.</p><ul><li>Point one</li><li>Point two</li></ul>',
					'anchors'         => '',
				),
			);
		}
		return $deals;
	}
}
