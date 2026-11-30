<?php
/**
 * Owner alerts for UPI donations, a reminder for old pending ones, and the plain thank-you email.
 *
 * @package impact-connect-nonprofits-donation
 */

defined( 'ABSPATH' ) || exit;

/**
 * Alerts and acknowledgements.
 */
class ICND_Alerts {

	const STALE_DAYS = 3;

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'icnd_donor_claimed', array( __CLASS__, 'alert_owner' ) );
		add_action( 'icnd_donation_paid', array( __CLASS__, 'thanks' ), 20 );
		add_action( 'icnd_stale_daily', array( __CLASS__, 'digest' ) );
		add_action( 'icnd_stale_daily', array( __CLASS__, 'monthly_reminders' ) );
		if ( ! wp_next_scheduled( 'icnd_stale_daily' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'icnd_stale_daily' );
		}
	}

	/**
	 * Where owner notices go.
	 *
	 * @return string
	 */
	private static function owner_mail() {
		$m = ICND_Settings::get( 'notify_email' );
		return is_email( $m ) ? $m : get_option( 'admin_email' );
	}

	/**
	 * One donation with donor details.
	 *
	 * @param int $id Donation id.
	 * @return object|null
	 */
	private static function load( $id ) {
		global $wpdb;
		$d = ICND_DB::table( 'donations' );
		$r = ICND_DB::table( 'donors' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $wpdb->get_row( $wpdb->prepare( "SELECT d.*, r.name AS donor_name, r.email AS donor_email, r.city AS donor_city, r.state AS donor_state FROM {$d} d LEFT JOIN {$r} r ON r.id = d.donor_id WHERE d.id = %d", $id ) );
	}

	/**
	 * Amount text.
	 *
	 * @param int $paise Paise.
	 * @return string
	 */
	private static function rs( $paise ) {
		return 'Rs ' . number_format_i18n( $paise / 100, 2 );
	}

	/**
	 * Link that opens Verify UPI on this one donation.
	 *
	 * @param int $id Donation id.
	 * @return string
	 */
	public static function confirm_url( $id ) {
		return add_query_arg(
			array(
				'page' => 'icnd-verify',
				'q'    => 'DON-' . (int) $id,
			),
			admin_url( 'admin.php' )
		);
	}

	/**
	 * The donor tapped "I have paid": tell the owner right away.
	 *
	 * @param int $id Donation id.
	 */
	public static function alert_owner( $id ) {
		$row = self::load( (int) $id );
		if ( ! $row || 'pending' !== $row->status ) {
			return;
		}
		$org = ICND_Settings::get( 'org_name' );
		ICND_Tpl::send(
			'owner_new',
			self::owner_mail(),
			array(
				'reference'    => 'DON-' . $row->id,
				'amount'       => self::rs( (int) $row->amount_paise ),
				'donor_line'   => $row->donor_name . ( $row->donor_city ? ', ' . $row->donor_city : '' ),
				'details'      => '' !== (string) $row->utr ? $row->utr : '-',
				'confirm_link' => ICND_Flow::act_url( (int) $row->id, 'c' ),
				'reject_link'  => ICND_Flow::act_url( (int) $row->id, 'r' ),
			)
		);
	}

	/**
	 * Daily: remind about donors who said they paid more than STALE_DAYS ago and are still waiting.
	 */
	public static function digest() {
		$rows  = ICND_DB::list_donations(
			array(
				'status' => 'pending',
				'limit'  => 500,
			)
		);
		$limit = (int) current_time( 'timestamp' ) - self::STALE_DAYS * DAY_IN_SECONDS; // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp
		$lines = array();
		$sum   = 0;
		foreach ( $rows as $r ) {
			if ( 'upi' === $r->mode && $r->donor_claimed && strtotime( $r->created_at ) < $limit ) { // phpcs:ignore WordPress.DateTime.RestrictedFunctions
				$lines[] = 'DON-' . $r->id . '  ' . self::rs( (int) $r->amount_paise ) . '  ' . $r->donor_name . '  (' . substr( $r->created_at, 0, 10 ) . ')';
				$sum    += (int) $r->amount_paise;
			}
		}
		if ( ! $lines ) {
			return;
		}
		$o2 = ICND_Flow::opts();
		$to = is_email( $o2['email2'] ) ? array( self::owner_mail(), $o2['email2'] ) : self::owner_mail();
		ICND_Tpl::send(
			'owner_stale',
			$to,
			array(
				'count'        => count( $lines ),
				'days'         => self::STALE_DAYS,
				'details'      => implode( "\n", $lines ),
				'confirm_link' => admin_url( 'admin.php?page=icnd-verify&claimed=1' ),
			)
		);
	}

	/**
	 * How many pending donations are waiting after "I have paid" (menu badge).
	 *
	 * @return int
	 */
	public static function claimed_count() {
		global $wpdb;
		$t = ICND_DB::table( 'donations' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t} WHERE status = 'pending' AND mode = 'upi' AND donor_claimed = 1" );
	}

	/**
	 * After the owner confirms: a plain thank-you with no tax claims. The 80G receipt (when the
	 * registration is verified and the donor asked for it) is sent by ICND_Receipt first and sets receipt_sent_at.
	 *
	 * @param int $id Donation id.
	 */
	public static function thanks( $id ) {
		global $wpdb;
		$row = self::load( (int) $id );
		if ( ! $row || 'paid' !== $row->status || ! empty( $row->receipt_sent_at ) || ! is_email( $row->donor_email ) ) {
			return;
		}
		if ( ICND_Flow::will_hold( $row ) ) {
			return; // The 80G receipt (sent after the hold) is the thank-you.
		}
		$org = ICND_Settings::get( 'org_name' );
		$ok  = ICND_Tpl::send(
			'thanks',
			$row->donor_email,
			array(
				'donor_name'       => $row->donor_name,
				'amount'           => self::rs( (int) $row->amount_paise ),
				'date'             => mysql2date( 'j M Y', $row->paid_at ),
				'reference'        => 'DON-' . $row->id,
				'upi_ref'          => '' !== (string) $row->utr ? "\nUPI reference: " . $row->utr : '',
				'certificate_link' => add_query_arg( 'icnd_cert', (int) $row->id . '-' . $row->status_token, home_url( '/' ) ),
			)
		);
		if ( $ok ) {
			$t = ICND_DB::table( 'donations' );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( $wpdb->prepare( "UPDATE {$t} SET receipt_sent_at = %s WHERE id = %d", current_time( 'mysql' ), $row->id ) );
		}
	}
	/**
	 * Monthly donation reminders. UPI cannot be debited automatically, so a donor who ticked
	 * "remind me every month" gets one email a month with a link to give again in one tap.
	 * One email per paid donation; the next donation starts the next month's reminder.
	 */
	public static function monthly_reminders() {
		global $wpdb;
		$days = (int) apply_filters( 'icnd_repeat_days', 30 );
		$t    = ICND_DB::table( 'donations' );
		$d    = ICND_DB::table( 'donors' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT x.id, x.amount_paise, x.campaign, x.status_token, x.page_url, o.name, o.email FROM {$t} x JOIN {$d} o ON o.id = x.donor_id WHERE x.status = 'paid' AND x.repeat_monthly = 1 AND x.repeat_sent IS NULL AND x.paid_at <= %s LIMIT 40", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table-name vars only; values use %s
				gmdate( 'Y-m-d H:i:s', current_time( 'timestamp' ) - $days * DAY_IN_SECONDS )
			)
		); // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp
		foreach ( (array) $rows as $r ) {
			if ( ! is_email( $r->email ) || '' === (string) $r->page_url ) {
				continue;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$claim = $wpdb->query( $wpdb->prepare( "UPDATE {$t} SET repeat_sent = %s WHERE id = %d AND repeat_sent IS NULL", current_time( 'mysql' ), $r->id ) );
			if ( ! $claim ) {
				continue;
			}
			$key   = (int) $r->id . '-' . $r->status_token;
			$org   = ICND_Settings::get( 'org_name' );
			$cause = '';
			if ( preg_match( '/^cause-(\d+)$/', (string) $r->campaign, $m ) ) {
				$cause = get_the_title( (int) $m[1] );
			}
			ICND_Tpl::send(
				'monthly',
				$r->email,
				array(
					'donor_name'  => $r->name,
					'amount'      => self::rs( (int) $r->amount_paise ),
					'repeat_link' => add_query_arg( 'icnd_repeat', $key, home_url( $r->page_url ) ),
					'stop_link'   => add_query_arg( 'icnd_stop', $key, home_url( '/' ) ),
					'cause'       => '' !== $cause ? ' for ' . $cause : '',
				)
			);
		}
	}
}
