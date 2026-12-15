<?php
/**
 * Custom table {prefix}dknm_collab_deals: one row per Collaborator deal ID, upserted.
 *
 * Rows for every site on the account are stored (so the row count can be
 * compared with the API's pagination.totalCount); every read is limited to
 * this site's domains via self::sites().
 *
 * @package DK_Campaigns_For_Collaborator
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Custom deals table: writes, and every read the dashboard widget and Campaigns screen use.
 */
class DKNM_COLLAB_Store {

	const SCHEMA        = 2;
	const SCHEMA_OPTION = 'dknm_collab_schema';

	/**
	 * Name of the deals table.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'dknm_collab_deals';
	}

	/**
	 * Prepare and run one query. This is the only place the plugin sends SQL to the database.
	 *
	 * Callers pass a template made only of SQL literals and placeholders (%i for table and column
	 * names, %s, %d, %f for values, and IN() lists whose placeholders they generate with array_fill()).
	 * No value is ever concatenated into the template; every value travels in $args and is escaped
	 * by $wpdb->prepare(). The table is this plugin's own custom table, so core has no API for it, and
	 * results that matter are cached by callers (facets) or are cheap single-table reads.
	 *
	 * @param string $method One of query, get_var, get_col, get_row, get_results.
	 * @param string $sql Template with placeholders.
	 * @param array  $args Values for the placeholders, in order.
	 * @return mixed Whatever the $wpdb method returns (rows as associative arrays).
	 */
	private static function run( $method, $sql, array $args ) {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Custom table owned by this plugin.
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- The template holds only SQL literals and generated placeholders (see above); every value is in $args.
		$query = $wpdb->prepare( $sql, $args );
		switch ( $method ) {
			case 'get_var':
				return $wpdb->get_var( $query );
			case 'get_col':
				return $wpdb->get_col( $query );
			case 'get_row':
				return $wpdb->get_row( $query, ARRAY_A );
			case 'get_results':
				return $wpdb->get_results( $query, ARRAY_A );
			default:
				return $wpdb->query( $query );
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter
	}

	/**
	 * Create or upgrade the table when the stored schema version is behind.
	 */
	public static function maybe_install() {
		if ( (int) get_option( self::SCHEMA_OPTION, 0 ) >= self::SCHEMA ) {
			return;
		}
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$t       = self::table();
		$charset = $wpdb->get_charset_collate();
		dbDelta(
			"CREATE TABLE {$t} (
  id bigint(20) unsigned NOT NULL,
  site varchar(191) NOT NULL DEFAULT '',
  status varchar(64) NOT NULL DEFAULT '',
  status_code varchar(32) NOT NULL DEFAULT '',
  created_at datetime NOT NULL DEFAULT '1970-01-01 00:00:00',
  updated_at datetime NOT NULL DEFAULT '1970-01-01 00:00:00',
  amount decimal(14,2) NOT NULL DEFAULT 0.00,
  currency char(3) NOT NULL DEFAULT '',
  price varchar(64) NOT NULL DEFAULT '',
  customer varchar(255) NOT NULL DEFAULT '',
  format varchar(64) NOT NULL DEFAULT '',
  title text NULL,
  publication text NULL,
  prices longtext NULL,
  task longtext NULL,
  extra longtext NULL,
  found tinyint(1) NOT NULL DEFAULT 0,
  index_google int(10) unsigned NOT NULL DEFAULT 0,
  sync_run varchar(32) NOT NULL DEFAULT '',
  synced_at datetime NULL DEFAULT NULL,
  PRIMARY KEY  (id),
  KEY site_created (site,created_at),
  KEY site_status_created (site,status,created_at),
  KEY status_code (status_code),
  KEY updated_at (updated_at)
) {$charset};"
		);
		$from = (int) get_option( self::SCHEMA_OPTION, 0 );
		update_option( self::SCHEMA_OPTION, self::SCHEMA, false );
		DKNM_COLLAB_API::flush_cache(); // Pre-1.1.0 transients are no longer used.
		if ( $from > 0 && $from < 2 ) {
			// 2.0.0 (API v2): refill status codes, index and link checks without emptying the table.
			DKNM_COLLAB_Sync::start_full();
		}
	}

	/**
	 * Update one row by ID. $wpdb->update() escapes every value; the table is this plugin's own.
	 *
	 * @param int                 $id Deal ID.
	 * @param array<string,mixed> $data Column => value.
	 * @param string[]            $formats Format for each value (%s, %d, %f).
	 */
	private static function update_row( $id, array $data, array $formats ) {
		global $wpdb;
		$wpdb->update( self::table(), $data, array( 'id' => (int) $id ), $formats, array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table owned by this plugin; the write must hit the database.
	}

	/**
	 * Drop the table (used by tests and tooling; uninstall.php drops it too).
	 */
	public static function drop() {
		self::run( 'query', 'DROP TABLE IF EXISTS %i', array( self::table() ) );
	}

	/**
	 * Domains whose deals this site shows: home_url host (with and without www.) plus filter `dknm_collab_sites`.
	 *
	 * @return string[]
	 */
	public static function sites() {
		$host  = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$bare  = preg_replace( '/^www\./', '', $host );
		$sites = array_filter( array_unique( array_map( 'strtolower', (array) dknm_collab_apply_filters( 'dknm_collab_sites', array( $bare, 'www.' . $bare ) ) ) ) );
		return array_values( $sites );
	}

	/**
	 * Values for a SQL IN() list. Never empty, so the placeholder list is always valid and an
	 * empty list matches nothing.
	 *
	 * @param string[] $values Values.
	 * @return string[]
	 */
	private static function list_values( array $values ) {
		$values = array_values( array_map( 'strval', $values ) );
		return $values ? $values : array( "\0none" );
	}

	/**
	 * MySQL datetime (UTC) for a timestamp.
	 *
	 * @param int $ts Unix timestamp.
	 * @return string
	 */
	private static function dt( $ts ) {
		return gmdate( 'Y-m-d H:i:s', (int) $ts );
	}

	/**
	 * Insert or update normalized deals by ID (never duplicates).
	 *
	 * @param array<int,array<string,mixed>> $deals Output of DKNM_COLLAB_API::normalize().
	 * @param string                         $run Sync run ID stamped on the rows ('' keeps the existing one).
	 * @return int Rows affected.
	 */
	public static function upsert( array $deals, $run = '' ) {
		if ( ! $deals ) {
			return 0;
		}
		$args = array( self::table() );
		$now  = self::dt( time() );
		foreach ( $deals as $d ) {
			array_push(
				$args,
				$d['id'],
				strtolower( (string) $d['site'] ),
				$d['status'],
				(string) ( $d['status_code'] ?? '' ),
				self::dt( $d['created'] ),
				self::dt( $d['updated'] ),
				(float) $d['amount'],
				substr( (string) $d['currency'], 0, 3 ),
				$d['price'],
				$d['customer'],
				$d['format'],
				$d['title'],
				$d['publication'],
				$d['prices'] ? wp_json_encode( $d['prices'] ) : '',
				isset( $d['task'] ) ? wp_json_encode( $d['task'] ) : '',
				! empty( $d['extra'] ) ? wp_json_encode( $d['extra'] ) : '',
				(int) ( $d['found'] ?? 0 ),
				(int) ( $d['index'] ?? 0 ),
				$run,
				$now
			);
		}
		$rows = implode( ',', array_fill( 0, count( $deals ), '(%d,%s,%s,%s,%s,%s,%f,%s,%s,%s,%s,%s,%s,%s,%s,%s,%d,%d,%s,%s)' ) );
		$sql  = 'INSERT INTO %i (id,site,status,status_code,created_at,updated_at,amount,currency,price,customer,format,title,publication,prices,task,extra,found,index_google,sync_run,synced_at) VALUES ' . $rows .
			' ON DUPLICATE KEY UPDATE site=VALUES(site),status=VALUES(status),status_code=VALUES(status_code),extra=VALUES(extra),found=VALUES(found),index_google=VALUES(index_google),created_at=VALUES(created_at),updated_at=VALUES(updated_at),amount=VALUES(amount),currency=VALUES(currency),price=VALUES(price),customer=VALUES(customer),format=VALUES(format),title=VALUES(title),publication=VALUES(publication),prices=VALUES(prices),task=VALUES(task),sync_run=IF(VALUES(sync_run)=\'\',sync_run,VALUES(sync_run)),synced_at=VALUES(synced_at)';
		return (int) self::run( 'query', $sql, $args );
	}

	/**
	 * Rows not touched by a finished full sync no longer exist on Collaborator.
	 *
	 * @param string $run Sync run ID of the finished full sync.
	 * @return int Rows deleted.
	 */
	public static function prune( $run ) {
		return (int) self::run( 'query', 'DELETE FROM %i WHERE sync_run <> %s', array( self::table(), $run ) );
	}

	/**
	 * After a confirmed owner action: store Collaborator's new status right away.
	 *
	 * @param int    $id Deal ID.
	 * @param string $code New status code.
	 * @param string $label New status label.
	 */
	public static function set_status( $id, $code, $label ) {
		self::update_row(
			$id,
			array(
				'status_code' => (string) $code,
				'status'      => (string) $label,
				'updated_at'  => self::dt( time() ),
			),
			array( '%s', '%s', '%s' )
		);
		self::bump();
	}

	/**
	 * The URL just submitted (the next sync replaces it with Collaborator's publication_url).
	 *
	 * @param int    $id Deal ID.
	 * @param string $url Published URL.
	 */
	public static function set_publication( $id, $url ) {
		if ( '' === $url ) {
			return;
		}
		self::update_row( $id, array( 'publication' => esc_url_raw( $url ) ), array( '%s' ) );
		self::bump();
	}

	/**
	 * Merge keys into a row's extra JSON.
	 *
	 * @param int                 $id Deal ID.
	 * @param array<string,mixed> $add Keys to add or replace.
	 */
	public static function set_extra( $id, array $add ) {
		if ( ! $add ) {
			return;
		}
		$cur = (string) self::run( 'get_var', 'SELECT extra FROM %i WHERE id = %d', array( self::table(), $id ) );
		$ext = '' !== $cur ? (array) json_decode( $cur, true ) : array();
		self::update_row( $id, array( 'extra' => wp_json_encode( array_merge( $ext, $add ) ) ), array( '%s' ) );
		self::bump();
	}

	/**
	 * Invalidate cached facets after a local change.
	 */
	public static function bump() {
		update_option( 'dknm_collab_store_rev', (int) get_option( 'dknm_collab_store_rev', 0 ) + 1, false );
	}

	/**
	 * Empty the table (the start of a full re-sync).
	 */
	public static function truncate() {
		self::run( 'query', 'TRUNCATE TABLE %i', array( self::table() ) );
	}

	/**
	 * All rows for the account (every site), compared with pagination.totalCount.
	 *
	 * @return int
	 */
	public static function count_all() {
		return (int) self::run( 'get_var', 'SELECT COUNT(*) FROM %i', array( self::table() ) );
	}

	/**
	 * Rows for this site's domains.
	 *
	 * @return int
	 */
	public static function count_site() {
		$sites = self::list_values( self::sites() );
		$in    = implode( ',', array_fill( 0, count( $sites ), '%s' ) );
		return (int) self::run( 'get_var', 'SELECT COUNT(*) FROM %i WHERE site IN (' . $in . ')', array_merge( array( self::table() ), $sites ) );
	}

	/**
	 * Timestamp of this site's oldest deal, or 0.
	 *
	 * @return int
	 */
	public static function earliest() {
		$sites = self::list_values( self::sites() );
		$in    = implode( ',', array_fill( 0, count( $sites ), '%s' ) );
		$min   = self::run( 'get_var', 'SELECT MIN(created_at) FROM %i WHERE site IN (' . $in . ')', array_merge( array( self::table() ), $sites ) );
		return $min ? (int) strtotime( $min . ' UTC' ) : 0;
	}

	/**
	 * Earliest created_at (UTC datetime) a period includes.
	 *
	 * @param string $period Period key ('all', 'today', 'week', 'month', 'year').
	 * @return string
	 */
	private static function period_start( $period ) {
		if ( 'all' === $period ) {
			return '1000-01-01 00:00:00';
		}
		$buckets = DKNM_COLLAB_Stats::buckets( $period, array(), self::earliest() );
		return self::dt( $buckets ? $buckets[0]['start'] : 0 );
	}

	/**
	 * The currency used on most of this site's deals.
	 *
	 * @return string
	 */
	public static function primary_currency() {
		$sites = self::list_values( self::sites() );
		$in    = implode( ',', array_fill( 0, count( $sites ), '%s' ) );
		$cur   = self::run( 'get_var', "SELECT currency FROM %i WHERE site IN ({$in}) AND currency <> '' GROUP BY currency ORDER BY COUNT(*) DESC LIMIT 1", array_merge( array( self::table() ), $sites ) );
		return $cur ? (string) $cur : 'USD';
	}

	/**
	 * Same shape as DKNM_COLLAB_Stats::series(): totals per currency (SQL SUM), posted count, chart points.
	 *
	 * @param string $period Period key.
	 * @return array{totals:array<string,float>,count:int,points:array<int,array<string,mixed>>}
	 */
	public static function series( $period ) {
		$sites    = self::list_values( self::sites() );
		$codes    = self::list_values( DKNM_COLLAB_Stats::paid_codes() );
		$statuses = self::list_values( DKNM_COLLAB_Stats::paid_statuses() );
		$in_sites = implode( ',', array_fill( 0, count( $sites ), '%s' ) );
		$in_codes = implode( ',', array_fill( 0, count( $codes ), '%s' ) );
		$in_stats = implode( ',', array_fill( 0, count( $statuses ), '%s' ) );
		$args     = array_merge( array( self::table() ), $sites, array( self::period_start( $period ), self::dt( time() ) ), $codes, $statuses );

		$totals = array();
		$count  = 0;
		$sums   = self::run( 'get_results', "SELECT IF(currency='','USD',currency) cur, SUM(amount) total, COUNT(*) n FROM %i WHERE site IN ({$in_sites}) AND created_at >= %s AND created_at <= %s AND (status_code IN ({$in_codes}) OR (status_code = '' AND status IN ({$in_stats}))) GROUP BY cur", $args );
		foreach ( (array) $sums as $r ) {
			$totals[ $r['cur'] ] = (float) $r['total'];
			$count              += (int) $r['n'];
		}
		ksort( $totals );
		$primary = self::primary_currency();
		$points  = array();
		foreach ( DKNM_COLLAB_Stats::buckets( $period, array(), self::earliest() ) as $b ) {
			$points[] = array(
				'label' => $b['label'],
				'value' => 0.0,
				'count' => 0,
				'start' => $b['start'],
				'end'   => $b['end'],
				'unit'  => $b['unit'] ?? '',
			);
		}
		$rows = self::run( 'get_results', "SELECT created_at, amount, currency FROM %i WHERE site IN ({$in_sites}) AND created_at >= %s AND created_at <= %s AND (status_code IN ({$in_codes}) OR (status_code = '' AND status IN ({$in_stats})))", $args );
		foreach ( (array) $rows as $r ) {
			$ts  = (int) strtotime( $r['created_at'] . ' UTC' );
			$cur = $r['currency'] ? $r['currency'] : 'USD';
			foreach ( $points as $i => $p ) {
				if ( $ts >= $p['start'] && $ts <= $p['end'] ) {
					if ( $primary === $cur ) {
						$points[ $i ]['value'] += (float) $r['amount'];
					}
					++$points[ $i ]['count'];
					break;
				}
			}
		}
		return array(
			'totals' => $totals,
			'count'  => $count,
			'points' => $points,
		);
	}

	/**
	 * Deals per status label in a period, largest first.
	 *
	 * @param string $period Period key.
	 * @return array<string,int>
	 */
	public static function status_counts( $period ) {
		$sites = self::list_values( self::sites() );
		$in    = implode( ',', array_fill( 0, count( $sites ), '%s' ) );
		$args  = array_merge( array( self::table() ), $sites, array( self::period_start( $period ), self::dt( time() ) ) );
		$out   = array();
		$rows  = self::run( 'get_results', "SELECT status, COUNT(*) n FROM %i WHERE site IN ({$in}) AND created_at >= %s AND created_at <= %s GROUP BY status ORDER BY n DESC", $args );
		foreach ( (array) $rows as $r ) {
			$out[ $r['status'] ] = (int) $r['n'];
		}
		return $out;
	}

	/**
	 * Number of this site's deals created in a period.
	 *
	 * @param string $period Period key.
	 * @return int
	 */
	public static function count_in_period( $period ) {
		$sites = self::list_values( self::sites() );
		$in    = implode( ',', array_fill( 0, count( $sites ), '%s' ) );
		$args  = array_merge( array( self::table() ), $sites, array( self::period_start( $period ), self::dt( time() ) ) );
		return (int) self::run( 'get_var', "SELECT COUNT(*) FROM %i WHERE site IN ({$in}) AND created_at >= %s AND created_at <= %s", $args );
	}

	/**
	 * A page of this site's deals created in a period, newest first.
	 *
	 * @param string $period Period key.
	 * @param int    $offset Rows to skip.
	 * @param int    $limit Rows to return.
	 * @return array<int,array<string,mixed>>
	 */
	public static function deals_in_period( $period, $offset, $limit ) {
		$sites = self::list_values( self::sites() );
		$in    = implode( ',', array_fill( 0, count( $sites ), '%s' ) );
		$args  = array_merge( array( self::table() ), $sites, array( self::period_start( $period ), self::dt( time() ), (int) $limit, (int) $offset ) );
		$rows  = self::run( 'get_results', "SELECT * FROM %i WHERE site IN ({$in}) AND created_at >= %s AND created_at <= %s ORDER BY created_at DESC, id DESC LIMIT %d OFFSET %d", $args );
		return array_map( array( __CLASS__, 'to_deal' ), (array) $rows );
	}

	/**
	 * This site's pending requests, newest first.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function requests() {
		$sites    = self::list_values( self::sites() );
		$statuses = self::list_values( DKNM_COLLAB_Stats::request_statuses() );
		$in_sites = implode( ',', array_fill( 0, count( $sites ), '%s' ) );
		$in_stats = implode( ',', array_fill( 0, count( $statuses ), '%s' ) );
		$args     = array_merge( array( self::table() ), $sites, $statuses );
		$rows     = self::run( 'get_results', "SELECT * FROM %i WHERE site IN ({$in_sites}) AND status IN ({$in_stats}) ORDER BY created_at DESC, id DESC", $args );
		return array_map( array( __CLASS__, 'to_deal' ), (array) $rows );
	}

	/**
	 * One deal by ID.
	 *
	 * @param int  $id Deal ID.
	 * @param bool $any_site True on the Campaigns screen (every site on the account).
	 * @return array<string,mixed>|null
	 */
	public static function deal( $id, $any_site = false ) {
		if ( $any_site ) {
			$row = self::run( 'get_row', 'SELECT * FROM %i WHERE id = %d', array( self::table(), $id ) );
		} else {
			$sites = self::list_values( self::sites() );
			$in    = implode( ',', array_fill( 0, count( $sites ), '%s' ) );
			$row   = self::run( 'get_row', "SELECT * FROM %i WHERE id = %d AND site IN ({$in})", array_merge( array( self::table(), $id ), $sites ) );
		}
		return $row ? self::to_deal( $row ) : null;
	}

	/* ---------- Campaigns screen (every site on the account) ---------- */

	/**
	 * Status groups used as list-table views.
	 *
	 * @return array<string,string[]> view => status codes.
	 */
	public static function view_codes() {
		return (array) dknm_collab_apply_filters(
			'dknm_collab_view_codes',
			array(
				'posted'      => array( 'complete' ),
				'in_progress' => array( 'new', 'in_work', 'ready', 'rework_ready' ),
				'arbitration' => array( 'arbitration' ),
				'rejected'    => array( 'reject', 'reject_client', 'reject_arbitration' ),
			)
		);
	}

	/**
	 * Run one Campaigns query with the sanitized filters. Every part of the SQL is a literal with
	 * placeholders; all values travel as arguments to $wpdb->prepare().
	 *
	 * @param string              $mode 'rows', 'count' or 'revenue'.
	 * @param array<string,mixed> $a view, site, status, month (YYYYMM), format, indexed, s.
	 * @param string              $orderby Column key for 'rows'.
	 * @param string              $order asc or desc for 'rows'.
	 * @param int                 $limit Page size for 'rows' (0 = all).
	 * @param int                 $offset Rows to skip for 'rows'.
	 * @return array|int Rows, a count, or the revenue rows.
	 */
	private static function campaign_query( $mode, array $a, $orderby = '', $order = '', $limit = 0, $offset = 0 ) {
		global $wpdb;
		$where = ' WHERE 1=1';
		$args  = array( self::table() );

		$views = self::view_codes();
		if ( ! empty( $a['view'] ) && isset( $views[ $a['view'] ] ) ) {
			$codes  = self::list_values( $views[ $a['view'] ] );
			$where .= ' AND status_code IN (' . implode( ',', array_fill( 0, count( $codes ), '%s' ) ) . ')';
			$args   = array_merge( $args, $codes );
		}
		if ( ! empty( $a['site'] ) ) {
			$where .= ' AND site = %s';
			$args[] = (string) $a['site'];
		}
		if ( ! empty( $a['status'] ) ) {
			$where .= ' AND status = %s';
			$args[] = (string) $a['status'];
		}
		if ( ! empty( $a['format'] ) ) {
			$where .= ' AND format = %s';
			$args[] = (string) $a['format'];
		}
		if ( ! empty( $a['month'] ) && preg_match( '/^(\d{4})(\d{2})$/', (string) $a['month'], $m ) ) {
			$start  = new DateTimeImmutable( $m[1] . '-' . $m[2] . '-01 00:00:00', wp_timezone() );
			$end    = $start->modify( 'first day of next month' );
			$where .= ' AND created_at >= %s AND created_at < %s';
			$args[] = self::dt( $start->getTimestamp() );
			$args[] = self::dt( $end->getTimestamp() );
		}
		if ( isset( $a['indexed'] ) && 'yes' === $a['indexed'] ) {
			$where .= ' AND index_google > 0';
		} elseif ( isset( $a['indexed'] ) && 'no' === $a['indexed'] ) {
			$where .= " AND index_google = 0 AND status_code = 'complete'";
		}
		if ( isset( $a['s'] ) && '' !== $a['s'] ) {
			$like   = '%' . $wpdb->esc_like( (string) $a['s'] ) . '%';
			$where .= ' AND (title LIKE %s OR customer LIKE %s OR site LIKE %s OR publication LIKE %s OR format LIKE %s';
			$args   = array_merge( $args, array( $like, $like, $like, $like, $like ) );
			if ( ctype_digit( (string) $a['s'] ) ) {
				$where .= ' OR id = %d';
				$args[] = (int) $a['s'];
			}
			$where .= ')';
		}

		if ( 'count' === $mode ) {
			return (int) self::run( 'get_var', 'SELECT COUNT(*) FROM %i' . $where, $args );
		}

		if ( 'revenue' === $mode ) {
			$codes    = self::list_values( DKNM_COLLAB_Stats::paid_codes() );
			$statuses = self::list_values( DKNM_COLLAB_Stats::paid_statuses() );
			$args     = array_merge( $args, $codes, $statuses );
			$in_codes = implode( ',', array_fill( 0, count( $codes ), '%s' ) );
			$in_stats = implode( ',', array_fill( 0, count( $statuses ), '%s' ) );
			return (array) self::run( 'get_results', "SELECT IF(currency='','USD',currency) cur, SUM(amount) total, COUNT(*) n FROM %i" . $where . " AND (status_code IN ({$in_codes}) OR (status_code = '' AND status IN ({$in_stats}))) GROUP BY cur", $args );
		}

		$cols   = array(
			'id'       => 'id',
			'title'    => 'title',
			'site'     => 'site',
			'customer' => 'customer',
			'status'   => 'status',
			'price'    => 'amount',
			'created'  => 'created_at',
			'updated'  => 'updated_at',
			'index'    => 'index_google',
		);
		$args[] = isset( $cols[ $orderby ] ) ? $cols[ $orderby ] : 'created_at';
		if ( 'asc' === strtolower( (string) $order ) ) {
			$sql = 'SELECT * FROM %i' . $where . ' ORDER BY %i ASC, id ASC';
		} else {
			$sql = 'SELECT * FROM %i' . $where . ' ORDER BY %i DESC, id DESC';
		}
		if ( $limit > 0 ) {
			$sql   .= ' LIMIT %d OFFSET %d';
			$args[] = (int) $limit;
			$args[] = (int) $offset;
		}
		return (array) self::run( 'get_results', $sql, $args );
	}

	/**
	 * Deals for the Campaigns list.
	 *
	 * @param array<string,mixed> $a Sanitized filters (see campaign_query()).
	 * @param string              $orderby Column key.
	 * @param string              $order asc or desc.
	 * @param int                 $limit Page size (0 = all).
	 * @param int                 $offset Rows to skip.
	 * @return array<int,array<string,mixed>>
	 */
	public static function campaigns( array $a, $orderby, $order, $limit, $offset ) {
		return array_map( array( __CLASS__, 'to_deal' ), (array) self::campaign_query( 'rows', $a, $orderby, $order, $limit, $offset ) );
	}

	/**
	 * Number of deals matching the Campaigns filters.
	 *
	 * @param array<string,mixed> $a Sanitized filters.
	 * @return int
	 */
	public static function campaign_count( array $a ) {
		return (int) self::campaign_query( 'count', $a );
	}

	/**
	 * Posted revenue (per currency) and posted count for the current filters.
	 *
	 * @param array<string,mixed> $a Sanitized filters.
	 * @return array{totals:array<string,float>,count:int}
	 */
	public static function campaign_revenue( array $a ) {
		$totals = array();
		$count  = 0;
		foreach ( (array) self::campaign_query( 'revenue', $a ) as $r ) {
			$totals[ $r['cur'] ] = (float) $r['total'];
			$count              += (int) $r['n'];
		}
		ksort( $totals );
		return array(
			'totals' => $totals,
			'count'  => $count,
		);
	}

	/**
	 * Distinct values for the filter dropdowns and view counts. Cached until the next sync.
	 *
	 * @return array{sites:array<string,int>,statuses:array<string,int>,formats:array<string,int>,months:string[],views:array<string,int>,all:int}
	 */
	public static function facets() {
		$key    = 'dknm_collab_facets_' . md5( (string) wp_json_encode( array( DKNM_COLLAB_Sync::state()['last_success'], self::count_all(), self::SCHEMA, (int) get_option( 'dknm_collab_store_rev', 0 ) ) ) );
		$cached = get_transient( $key );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$t   = self::table();
		$out = array(
			'sites'    => array(),
			'statuses' => array(),
			'formats'  => array(),
			'months'   => array(),
			'views'    => array(),
			'all'      => self::count_all(),
		);
		foreach ( array(
			'sites'    => 'site',
			'statuses' => 'status',
			'formats'  => 'format',
		) as $k => $c ) {
			$rows = self::run( 'get_results', "SELECT %i v, COUNT(*) n FROM %i WHERE %i <> '' GROUP BY %i ORDER BY %i ASC", array( $c, $t, $c, $c, $c ) );
			foreach ( (array) $rows as $r ) {
				$out[ $k ][ (string) $r['v'] ] = (int) $r['n'];
			}
		}
		$offset = (int) wp_timezone()->getOffset( new DateTimeImmutable( 'now' ) ); // Months in the site timezone.
		$months = self::run( 'get_col', "SELECT DISTINCT DATE_FORMAT(DATE_ADD(created_at, INTERVAL %d SECOND),'%%Y%%m') FROM %i WHERE created_at > '1970-01-02' ORDER BY 1 DESC", array( $offset, $t ) );
		foreach ( (array) $months as $ym ) {
			$out['months'][] = (string) $ym;
		}
		foreach ( self::view_codes() as $view => $codes ) {
			$codes                 = self::list_values( $codes );
			$in                    = implode( ',', array_fill( 0, count( $codes ), '%s' ) );
			$out['views'][ $view ] = (int) self::run( 'get_var', "SELECT COUNT(*) FROM %i WHERE status_code IN ({$in})", array_merge( array( $t ), $codes ) );
		}
		set_transient( $key, $out, 15 * MINUTE_IN_SECONDS );
		return $out;
	}

	/**
	 * Row → the array shape DKNM_COLLAB_API::normalize() returns.
	 *
	 * @param array $r Table row.
	 * @return array<string,mixed>
	 */
	public static function to_deal( array $r ) {
		$deal = array(
			'id'          => (int) $r['id'],
			'status'      => (string) $r['status'],
			'status_code' => (string) ( $r['status_code'] ?? '' ),
			'found'       => (int) ( $r['found'] ?? 0 ),
			'index'       => (int) ( $r['index_google'] ?? 0 ),
			'extra'       => ! empty( $r['extra'] ) ? (array) json_decode( $r['extra'], true ) : array(),
			'created'     => (int) strtotime( $r['created_at'] . ' UTC' ),
			'updated'     => max( 0, (int) strtotime( $r['updated_at'] . ' UTC' ) ),
			'site'        => (string) $r['site'],
			'customer'    => (string) $r['customer'],
			'format'      => (string) $r['format'],
			'price'       => (string) $r['price'],
			'amount'      => (float) $r['amount'],
			'currency'    => (string) $r['currency'],
			'prices'      => $r['prices'] ? (array) json_decode( $r['prices'], true ) : array(),
			'publication' => (string) $r['publication'],
			'title'       => (string) $r['title'],
		);
		if ( '' !== (string) $r['task'] ) {
			$deal['task'] = (array) json_decode( $r['task'], true );
		}
		return $deal;
	}
}
