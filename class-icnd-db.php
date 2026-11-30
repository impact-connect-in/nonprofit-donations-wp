<?php
/**
 * Database tables and queries.
 *
 * @package Nonprofit_Donations
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Own tables, no custom post types.
 */
class ICND_DB {

	const DB_VERSION = '14';

	/**
	 * Table name helper.
	 *
	 * @param string $name donors|donations|events.
	 * @return string
	 */
	public static function table( $name ) {
		global $wpdb;
		return $wpdb->prefix . 'icnd_' . $name;
	}

	/**
	 * Create tables.
	 */
	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset = $wpdb->get_charset_collate();
		$donors  = self::table( 'donors' );
		$dons    = self::table( 'donations' );
		$events  = self::table( 'events' );

		dbDelta(
			"CREATE TABLE {$donors} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			name varchar(190) NOT NULL DEFAULT '',
			email varchar(190) NOT NULL DEFAULT '',
			phone varchar(40) NOT NULL DEFAULT '',
			city varchar(120) NOT NULL DEFAULT '',
			state varchar(60) NOT NULL DEFAULT '',
			pincode varchar(10) NOT NULL DEFAULT '',
			pan_enc text NULL,
			address text NULL,
			consent tinyint(1) NOT NULL DEFAULT 0,
			consent_at datetime NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY email (email)
			) {$charset};"
		);
		dbDelta(
			"CREATE TABLE {$dons} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			donor_id bigint(20) unsigned NOT NULL DEFAULT 0,
			amount_paise bigint(20) unsigned NOT NULL DEFAULT 0,
			currency varchar(8) NOT NULL DEFAULT 'INR',
			status varchar(20) NOT NULL DEFAULT 'created',
			mode varchar(20) NOT NULL DEFAULT 'upi',
			utr varchar(40) NOT NULL DEFAULT '',
			donor_claimed tinyint(1) NOT NULL DEFAULT 0,
			review_flag varchar(20) NOT NULL DEFAULT '',
			bank_match varchar(60) NOT NULL DEFAULT '',
			bank_src varchar(12) NOT NULL DEFAULT '',
			status_token varchar(24) NOT NULL DEFAULT '',
			hold_until datetime NULL,
			confirm_src varchar(12) NOT NULL DEFAULT '',
			rz_order_id varchar(64) NOT NULL DEFAULT '',
			rz_payment_id varchar(64) NOT NULL DEFAULT '',
			campaign varchar(120) NOT NULL DEFAULT '',
			want_80g tinyint(1) NOT NULL DEFAULT 0,
			repeat_monthly tinyint(1) NOT NULL DEFAULT 0,
			repeat_sent datetime NULL,
			page_url varchar(255) NOT NULL DEFAULT '',
			use_pref varchar(300) NOT NULL DEFAULT '',
			receipt_no varchar(40) NOT NULL DEFAULT '',
			pre_arn varchar(40) NOT NULL DEFAULT '',
			receipt_sent_at datetime NULL,
			fy varchar(9) NOT NULL DEFAULT '',
			created_at datetime NOT NULL,
			paid_at datetime NULL,
			PRIMARY KEY  (id),
			KEY donor_id (donor_id),
			KEY rz_order_id (rz_order_id),
			KEY status (status),
			KEY utr (utr),
			KEY fy (fy)
			) {$charset};"
		);
		$audit   = self::table( 'audit' );
		$credits = self::table( 'credits' );
		dbDelta(
			"CREATE TABLE {$audit} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			donation_id bigint(20) unsigned NOT NULL DEFAULT 0,
			action varchar(24) NOT NULL DEFAULT '',
			actor varchar(80) NOT NULL DEFAULT '',
			note text NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY donation_id (donation_id),
			KEY action (action)
			) {$charset};"
		);
		dbDelta(
			"CREATE TABLE {$credits} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			hash varchar(20) NOT NULL DEFAULT '',
			credit_date varchar(30) NOT NULL DEFAULT '',
			amount_paise bigint(20) unsigned NOT NULL DEFAULT 0,
			info varchar(255) NOT NULL DEFAULT '',
			status varchar(12) NOT NULL DEFAULT 'open',
			donation_id bigint(20) unsigned NOT NULL DEFAULT 0,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY hash (hash)
			) {$charset};"
		);
		$proofs = self::table( 'proofs' );
		dbDelta(
			"CREATE TABLE {$proofs} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			name varchar(120) NOT NULL DEFAULT '',
			contact varchar(160) NOT NULL DEFAULT '',
			amount_paise bigint(20) unsigned NOT NULL DEFAULT 0,
			utr varchar(40) NOT NULL DEFAULT '',
			note varchar(400) NOT NULL DEFAULT '',
			file varchar(80) NOT NULL DEFAULT '',
			log varchar(255) NOT NULL DEFAULT '',
			img_sha varchar(40) NOT NULL DEFAULT '',
			img_dh varchar(16) NOT NULL DEFAULT '',
			flag varchar(255) NOT NULL DEFAULT '',
			status varchar(12) NOT NULL DEFAULT 'open',
			donation_id bigint(20) unsigned NOT NULL DEFAULT 0,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY status (status),
			KEY img_sha (img_sha)
			) {$charset};"
		);
		dbDelta(
			"CREATE TABLE {$events} (
			event_id varchar(80) NOT NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (event_id)
			) {$charset};"
		);
		update_option( 'icnd_db_version', self::DB_VERSION );
	}

	/**
	 * Install tables when missing (e.g. plugin loaded without an activation hook).
	 */
	public static function maybe_upgrade() {
		if ( get_option( 'icnd_db_version' ) !== self::DB_VERSION ) {
			self::install();
		}
	}

	/**
	 * Indian financial year label (April to March) for a MySQL datetime.
	 *
	 * @param string $mysql_time Datetime in site time.
	 * @return string e.g. 2026-27.
	 */
	public static function fy_for( $mysql_time ) {
		$ts    = strtotime( $mysql_time );
		$year  = (int) gmdate( 'Y', $ts );
		$month = (int) gmdate( 'n', $ts );
		$start = ( $month >= 4 ) ? $year : $year - 1;
		return sprintf( '%d-%02d', $start, ( $start + 1 ) % 100 );
	}

	/**
	 * Insert a donor.
	 *
	 * @param array $d Donor fields.
	 * @return int Donor id.
	 */
	public static function add_donor( $d ) {
		global $wpdb;
		$now = current_time( 'mysql' );
		if ( '' !== (string) $d['email'] ) {
			// One donor per email: reuse the newest row for this email and refresh its details. Nothing is deleted.
			$t = self::table( 'donors' );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$old = $wpdb->get_row( $wpdb->prepare( "SELECT id, pan_enc, address FROM {$t} WHERE email = %s ORDER BY id DESC LIMIT 1", $d['email'] ) );
			if ( $old ) {
				$upd = array(
					'name'  => $d['name'],
					'phone' => $d['phone'],
					'city'  => isset( $d['city'] ) ? $d['city'] : '',
					'state' => isset( $d['state'] ) ? $d['state'] : '',
					'pincode' => isset( $d['pincode'] ) ? $d['pincode'] : '',
				);
				if ( ! empty( $d['pan_enc'] ) ) {
					$upd['pan_enc'] = $d['pan_enc'];
				}
				if ( ! empty( $d['address'] ) ) {
					$upd['address'] = $d['address'];
				}
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->update( $t, $upd, array( 'id' => (int) $old->id ) );
				return (int) $old->id;
			}
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->insert(
			self::table( 'donors' ),
			array(
				'name'       => $d['name'],
				'email'      => $d['email'],
				'phone'      => $d['phone'],
				'city'       => isset( $d['city'] ) ? $d['city'] : '',
				'state'      => isset( $d['state'] ) ? $d['state'] : '',
				'pincode'    => isset( $d['pincode'] ) ? $d['pincode'] : '',
				'pan_enc'    => isset( $d['pan_enc'] ) ? $d['pan_enc'] : null,
				'address'    => isset( $d['address'] ) ? $d['address'] : '',
				'consent'    => 1,
				'consent_at' => $now,
				'created_at' => $now,
			)
		);
		return (int) $wpdb->insert_id;
	}

	/**
	 * Insert a donation in "created" state.
	 *
	 * @param array $d Donation fields.
	 * @return int Donation id.
	 */
	public static function add_donation( $d ) {
		global $wpdb;
		$now = current_time( 'mysql' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->insert(
			self::table( 'donations' ),
			array(
				'donor_id'       => $d['donor_id'],
				'amount_paise'   => $d['amount_paise'],
				'mode'           => $d['mode'],
				'status'         => isset( $d['status'] ) ? $d['status'] : 'created',
				'campaign'       => $d['campaign'],
				'want_80g'       => $d['want_80g'] ? 1 : 0,
				'repeat_monthly' => ! empty( $d['repeat_monthly'] ) ? 1 : 0,
				'page_url'       => isset( $d['page_url'] ) ? $d['page_url'] : '',
				'fy'             => self::fy_for( $now ),
				'status_token'   => wp_generate_password( 16, false ),
				'created_at'     => $now,
			)
		);
		return (int) $wpdb->insert_id;
	}

	/**
	 * Fetch one donation row.
	 *
	 * @param int $id Donation id.
	 * @return object|null
	 */
	public static function get_donation( $id ) {
		global $wpdb;
		$t = self::table( 'donations' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE id = %d", $id ) );
	}




	/**
	 * Donor says they paid, optionally with the UPI reference. Stays pending until the NGO confirms.
	 *
	 * @param int    $id  Donation id.
	 * @param string $utr Reference number, may be empty.
	 * @param string $flag Review flag: dup_ref, unclear_ref, or empty.
	 * @return bool
	 */
	public static function submit_utr( $id, $utr = '', $flag = '' ) {
		global $wpdb;
		$t = self::table( 'donations' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (bool) $wpdb->query( $wpdb->prepare( "UPDATE {$t} SET donor_claimed = 1, utr = %s, review_flag = %s WHERE id = %d AND status = 'pending' AND mode = 'upi'", $utr, $flag, $id ) );
	}

	/**
	 * Save a match and its channel before rechecking a waiting proof. Unknown legacy provenance never authorizes proof auto-confirm.
	 *
	 * @param int    $id   Donation id.
	 * @param string $hash Statement row hash.
	 * @param string $date Date text from the statement.
	 */
	public static function set_bank_match( $id, $hash, $date, $source = '' ) {
		global $wpdb;
		$t = self::table( 'donations' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$source = in_array( $source, array( 'statement', 'mail', 'paste', 'attached' ), true ) ? $source : '';
		$match = substr( $hash . '|' . $date, 0, 60 );
		// Compare-and-set: never replace another credit, and only upgrade the same credit's channel.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( $wpdb->prepare( "UPDATE {$t} SET bank_match = CASE WHEN bank_match = '' THEN %s ELSE bank_match END, bank_src = CASE WHEN bank_src = 'statement' THEN 'statement' ELSE %s END WHERE id = %d AND status = 'pending' AND mode = 'upi' AND (bank_match = '' OR bank_match = %s OR bank_match LIKE %s)", $match, $source, $id, $hash, $wpdb->esc_like( $hash . '|' ) . '%' ) );
		$don = self::get_donation( $id );
		if ( ! $don || 'pending' !== $don->status || 'upi' !== $don->mode ) {
			return false;
		}
		if ( $hash !== strtok( (string) $don->bank_match, '|' ) ) {
			// Preserve the first reservation and require review of the conflicting credit.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( $wpdb->prepare( "UPDATE {$t} SET review_flag = 'credit_conflict' WHERE id = %d AND status = 'pending'", $id ) );
			return false;
		}
		if ( class_exists( 'ICND_Proof' ) ) {
			ICND_Proof::recheck( (int) $id );
		}
		return true;
	}

	/**
	 * Statement rows already tied to a donation, so one bank credit can only back one donation.
	 *
	 * @return string[]
	 */
	public static function used_bank_hashes() {
		global $wpdb;
		$t = self::table( 'donations' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$vals = $wpdb->get_col( "SELECT bank_match FROM {$t} WHERE bank_match <> '' AND status <> 'failed'" );
		return array_map(
			function ( $v ) {
				return strtok( (string) $v, '|' );
			},
			(array) $vals
		);
	}

	/**
	 * Is this reference already used on another donation?
	 *
	 * @param string $utr Reference number.
	 * @param int    $id  Donation to ignore.
	 * @return bool
	 */
	public static function utr_taken( $utr, $id ) {
		global $wpdb;
		$t = self::table( 'donations' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$t} WHERE utr = %s AND id <> %d AND status <> 'failed' AND utr <> '' LIMIT 1", $utr, $id ) );
	}

	/**
	 * Admin verifies a pending UPI donation as received.
	 *
	 * @param int $id Donation id.
	 * @return bool
	 */
	public static function verify_upi( $id ) {
		global $wpdb;
		$t = self::table( 'donations' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$ok = (bool) $wpdb->query( $wpdb->prepare( "UPDATE {$t} SET status = 'paid', paid_at = %s WHERE id = %d AND status = 'pending' AND mode = 'upi'", current_time( 'mysql' ), $id ) );
		if ( $ok ) {
			do_action( 'icnd_donation_paid', $id );
		}
		return $ok;
	}

	/**
	 * Admin rejects a pending UPI donation (not found on the bank statement).
	 *
	 * @param int $id Donation id.
	 * @return bool
	 */
	public static function reject_upi( $id ) {
		global $wpdb;
		$t = self::table( 'donations' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (bool) $wpdb->query( $wpdb->prepare( "UPDATE {$t} SET status = 'failed' WHERE id = %d AND status = 'pending' AND mode = 'upi'", $id ) );
	}



	/**
	 * List donations joined with donors.
	 *
	 * @param array $args status, fy, campaign, limit, offset.
	 * @return array
	 */
	public static function list_donations( $args = array() ) {
		global $wpdb;
		$d     = self::table( 'donations' );
		$n     = self::table( 'donors' );
		$where = array( '1=1' );
		$vals  = array();
		if ( ! empty( $args['status'] ) ) {
			$where[] = 'd.status = %s';
			$vals[]  = $args['status'];
		}
		if ( ! empty( $args['fy'] ) ) {
			$where[] = 'd.fy = %s';
			$vals[]  = $args['fy'];
		}
		if ( ! empty( $args['campaign'] ) ) {
			$where[] = 'd.campaign = %s';
			$vals[]  = $args['campaign'];
		}
		$limit  = isset( $args['limit'] ) ? max( 1, (int) $args['limit'] ) : 50;
		$offset = isset( $args['offset'] ) ? max( 0, (int) $args['offset'] ) : 0;
		$sql    = "SELECT d.*, n.name AS donor_name, n.email AS donor_email, n.phone AS donor_phone, n.city AS donor_city, n.state AS donor_state, n.pincode AS donor_pincode FROM {$d} d LEFT JOIN {$n} n ON n.id = d.donor_id WHERE " . implode( ' AND ', $where ) . ' ORDER BY d.id DESC LIMIT %d OFFSET %d';
		$vals[] = $limit;
		$vals[] = $offset;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		return $wpdb->get_results( $wpdb->prepare( $sql, $vals ) );
	}

	/**
	 * Totals of paid donations by financial year.
	 *
	 * @return array
	 */
	public static function totals_by_fy() {
		global $wpdb;
		$d = self::table( 'donations' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $wpdb->get_results( "SELECT fy, COUNT(*) AS cnt, SUM(amount_paise) AS total FROM {$d} WHERE status = 'paid' GROUP BY fy ORDER BY fy DESC" );
	}

	/**
	 * Donor summary: paid total and count per donor.
	 *
	 * @param int $limit Row cap.
	 * @return array
	 */
	public static function donor_summary( $limit = 200 ) {
		global $wpdb;
		$d = self::table( 'donations' );
		$n = self::table( 'donors' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT MIN(n.id) AS id, MAX(n.name) AS name, MAX(n.email) AS email, MAX(n.phone) AS phone, MIN(n.created_at) AS created_at, COUNT(d.id) AS gifts, COALESCE(SUM(d.amount_paise),0) AS total FROM {$n} n LEFT JOIN {$d} d ON d.donor_id = n.id AND d.status = 'paid' GROUP BY IF(n.email = '', CONCAT('id', n.id), n.email) ORDER BY total DESC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table-name vars only; LIMIT uses %d
				$limit
			)
		);
	}
}
