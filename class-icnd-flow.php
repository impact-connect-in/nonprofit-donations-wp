<?php
/**
 * Confirmation flow: reverse a confirmation, 80G hold, donor status page and emails,
 * signed confirm links, unknown credits, and bank-evidence auto-confirm (off by default).
 *
 * @package Nonprofit_Donations
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Flow helpers.
 */
class ICND_Flow {

	const OPT          = 'icnd_flow';
	const LEARN_NEEDED = 20;

	/**
	 * Who is confirming right now: manual, onetap or auto.
	 *
	 * @var string
	 */
	public static $src = 'manual';

	/**
	 * Hooks. Runs on public requests too: status pages and cron live outside wp-admin.
	 */
	public static function init() {
		add_action( 'icnd_donation_paid', array( __CLASS__, 'on_paid' ), 5 );
		add_action( 'icnd_issue_hold', array( __CLASS__, 'issue_hold' ) );
		add_action( 'icnd_donor_claimed', array( __CLASS__, 'claimed_mail' ), 15 );
		add_action( 'icnd_stale_daily', array( __CLASS__, 'nudges' ), 30 );
		add_action( 'template_redirect', array( __CLASS__, 'public_pages' ), 1 );
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 22 );
		add_action( 'admin_post_icnd_reverse', array( __CLASS__, 'do_reverse' ) );
		add_action( 'admin_post_icnd_flow_save', array( __CLASS__, 'save' ) );
		add_action( 'admin_post_icnd_credit', array( __CLASS__, 'credit_action' ) );
		add_action( 'admin_post_icnd_issue80g', array( __CLASS__, 'issue_now' ) );
		add_action( 'admin_notices', array( __CLASS__, 'mail_notice' ) );
	}

	/**
	 * Settings.
	 *
	 * @return array
	 */
	public static function opts() {
		return wp_parse_args(
			get_option( self::OPT, array() ),
			array(
				'auto'     => 0,
				'cap'      => 10000,
				'auto_80g' => 0,
				'onetap'   => 0,
				'email2'   => '',
				'learned'  => 0,
			)
		);
	}

	/**
	 * Save one setting group.
	 *
	 * @param array $new Values.
	 */
	private static function put( $new ) {
		update_option( self::OPT, array_merge( self::opts(), $new ), false );
	}

	/**
	 * Write an audit line.
	 *
	 * @param int    $id     Donation id.
	 * @param string $action Short action name.
	 * @param string $actor  Who.
	 * @param string $note   Detail.
	 */
	public static function audit( $id, $action, $actor, $note = '' ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->insert(
			ICND_DB::table( 'audit' ),
			array(
				'donation_id' => (int) $id,
				'action'      => substr( $action, 0, 24 ),
				'actor'       => substr( $actor, 0, 80 ),
				'note'        => $note,
				'created_at'  => current_time( 'mysql' ),
			)
		);
	}

	/**
	 * Has this audit action been written for the donation?
	 *
	 * @param int    $id     Donation id.
	 * @param string $action Action.
	 * @return bool
	 */
	public static function has_audit( $id, $action ) {
		global $wpdb;
		$t = ICND_DB::table( 'audit' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$t} WHERE donation_id = %d AND action = %s LIMIT 1", $id, $action ) );
	}

	/**
	 * Current actor label for the audit log.
	 *
	 * @return string
	 */
	private static function actor() {
		if ( 'auto' === self::$src ) {
			return 'auto';
		}
		$u = wp_get_current_user();
		return $u && $u->ID ? $u->user_login : 'link';
	}

	/**
	 * Donation with donor. PAN is not loaded here.
	 *
	 * @param int $id Donation id.
	 * @return object|null
	 */
	public static function load( $id ) {
		global $wpdb;
		$d = ICND_DB::table( 'donations' );
		$r = ICND_DB::table( 'donors' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT d.*, r.name AS donor_name, r.email AS donor_email, r.pan_enc AS donor_pan FROM {$d} d LEFT JOIN {$r} r ON r.id = d.donor_id WHERE d.id = %d", $id ) );
		if ( $row && '' === (string) $row->status_token ) {
			$row->status_token = wp_generate_password( 16, false ); // Older rows get a token the first time one is needed.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->update( $d, array( 'status_token' => $row->status_token ), array( 'id' => (int) $id ) );
		}
		return $row;
	}

	/**
	 * Will an 80G receipt follow after the hold (so the plain thank-you should wait)?
	 *
	 * @param object $row Donation row.
	 * @return bool
	 */
	public static function will_hold( $row ) {
		return $row->want_80g && ICND_Receipt::can_issue() && '' !== ICND_Settings::decrypt( (string) $row->donor_pan ) && (bool) wp_next_scheduled( 'icnd_issue_hold', array( (int) $row->id ) );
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
	 * Donor status link.
	 *
	 * @param object $row Donation with status_token.
	 * @return string
	 */
	public static function status_url( $row ) {
		return add_query_arg( 'icnd_status', (int) $row->id . '-' . $row->status_token, home_url( '/' ) );
	}

	/**
	 * Signed one-use action link for the owner.
	 *
	 * @param int    $id     Donation id.
	 * @param string $action c (confirm) or r (not received).
	 * @return string
	 */
	public static function act_url( $id, $action ) {
		$exp = time() + 3 * DAY_IN_SECONDS;
		$sig = substr( hash_hmac( 'sha256', $id . '|' . $action . '|' . $exp, wp_salt( 'auth' ) ), 0, 32 );
		return add_query_arg( 'icnd_act', $id . '.' . $action . '.' . $exp . '.' . $sig, home_url( '/' ) );
	}

	/**
	 * Is the signed token valid and unused?
	 *
	 * @param string $tok Token.
	 * @return array|null id, action
	 */
	private static function check_token( $tok ) {
		if ( ! preg_match( '/^(\d+)\.([cr])\.(\d+)\.([a-f0-9]{32})$/', (string) $tok, $m ) ) {
			return null;
		}
		if ( (int) $m[3] < time() ) {
			return null;
		}
		$want = substr( hash_hmac( 'sha256', $m[1] . '|' . $m[2] . '|' . $m[3], wp_salt( 'auth' ) ), 0, 32 );
		if ( ! hash_equals( $want, $m[4] ) || self::has_audit( (int) $m[1], 'tok:' . substr( $m[4], 0, 16 ) ) ) {
			return null;
		}
		return array(
			'id'     => (int) $m[1],
			'action' => $m[2],
			'sig'    => $m[4],
		);
	}

	/**
	 * Called the moment a donation becomes paid. Sets the hold for the 80G receipt.
	 *
	 * @param int $id Donation id.
	 */
	public static function on_paid( $id ) {
		global $wpdb;
		$o   = self::opts();
		$row = self::load( (int) $id );
		if ( ! $row ) {
			return;
		}
		$src  = self::$src;
		$hold = 'auto' === $src ? DAY_IN_SECONDS : 10 * MINUTE_IN_SECONDS;
		$t    = ICND_DB::table( 'donations' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( $wpdb->prepare( "UPDATE {$t} SET confirm_src = %s, hold_until = %s WHERE id = %d", $src, gmdate( 'Y-m-d H:i:s', time() + $hold + (int) ( get_option( 'gmt_offset' ) * HOUR_IN_SECONDS ) ), $id ) );
		self::audit( $id, 'confirmed', self::actor(), $src . ( '' !== (string) $row->bank_match ? ', bank match' : '' ) );
		if ( 'manual' === $src && '' !== (string) $row->bank_match && '' === (string) $row->review_flag ) {
			self::put( array( 'learned' => (int) $o['learned'] + 1 ) ); // The owner agreed with a bank match.
		}
		if ( 'auto' === $src && empty( $o['auto_80g'] ) ) {
			return; // Auto confirm never issues 80G unless that switch is on. The receipt waits in the list.
		}
		wp_schedule_single_event( time() + $hold, 'icnd_issue_hold', array( (int) $id ) );
	}

	/**
	 * Hold is over: issue the 80G receipt if still paid.
	 *
	 * @param int $id Donation id.
	 */
	public static function issue_hold( $id ) {
		$row = self::load( (int) $id );
		if ( $row && 'paid' === $row->status ) {
			ICND_Receipt::issue( (int) $id );
		}
	}

	/**
	 * Reverse a confirmation. Keeps the record, logs who, when and why.
	 *
	 * @param int    $id     Donation id.
	 * @param string $reason Reason.
	 * @return bool
	 */
	public static function reverse( $id, $reason ) {
		global $wpdb;
		$row = self::load( (int) $id );
		if ( ! $row || 'paid' !== $row->status || 'upi' !== $row->mode ) {
			return false;
		}
		$t = ICND_DB::table( 'donations' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$ok = (bool) $wpdb->query( $wpdb->prepare( "UPDATE {$t} SET status = 'cancelled', hold_until = NULL WHERE id = %d AND status = 'paid'", $id ) );
		if ( ! $ok ) {
			return false;
		}
		wp_clear_scheduled_hook( 'icnd_issue_hold', array( (int) $id ) );
		$sent = ! empty( $row->receipt_no ) ? ' A receipt number was already used (' . $row->receipt_no . ( $row->pre_arn ? ', Pre-ARN ' . $row->pre_arn : '' ) . '): tell your CA.' : '';
		self::audit( $id, 'reversed', self::actor(), $reason . $sent );
		if ( 'auto' === $row->confirm_src ) {
			self::put( array( 'auto' => 0 ) ); // A wrong automatic confirm switches automatic confirming off.
			update_option( 'icnd_proof_auto', 0, false );
			self::audit( $id, 'auto_disabled', self::actor(), 'Reversal disabled flow auto and proof auto.' );
			ICND_Tpl::send( 'owner_auto', self::owner(), array( 'reference' => 'DON-' . (int) $id ) );
		}
		if ( is_email( $row->donor_email ) ) {
			ICND_Tpl::send(
				'correction',
				$row->donor_email,
				array(
					'donor_name'  => $row->donor_name,
					'reference'   => 'DON-' . $row->id,
					'status_link' => self::status_url( $row ),
				)
			);
		}
		return true;
	}

	/**
	 * Owner address.
	 *
	 * @return string
	 */
	private static function owner() {
		$m = ICND_Settings::get( 'notify_email' );
		return is_email( $m ) ? $m : get_option( 'admin_email' );
	}

	/**
	 * Admin: reverse button.
	 */
	public static function do_reverse() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'impact-connect-nonprofits-donation' ), 403 );
		}
		check_admin_referer( 'icnd_reverse' );
		$id     = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification
		$reason = isset( $_POST['reason'] ) ? sanitize_text_field( wp_unslash( $_POST['reason'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$ok     = '' !== trim( $reason ) && self::reverse( $id, $reason );
		wp_safe_redirect( admin_url( 'admin.php?page=icnd-verify&rev=' . ( $ok ? 'ok' : 'need-reason' ) ) );
		exit;
	}

	/**
	 * Admin: issue a waiting 80G receipt now.
	 */
	public static function issue_now() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'impact-connect-nonprofits-donation' ), 403 );
		}
		check_admin_referer( 'icnd_issue80g' );
		$id = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification
		$ok = $id ? ICND_Receipt::issue( $id, true ) : false;
		self::audit( $id, 'issued80g', self::actor(), $ok ? 'sent' : 'not sent' );
		wp_safe_redirect( admin_url( 'admin.php?page=icnd-verify&rev=' . ( $ok ? 'issued' : 'not-issued' ) ) );
		exit;
	}

	/**
	 * Verify page sections below the table: recently confirmed with Reverse, and receipts waiting.
	 */
	public static function verify_extras() {
		global $wpdb;
		$d    = ICND_DB::table( 'donations' );
		$r    = ICND_DB::table( 'donors' );
		$from = gmdate( 'Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS + (int) ( get_option( 'gmt_offset' ) * HOUR_IN_SECONDS ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$recent = $wpdb->get_results( $wpdb->prepare( "SELECT d.id, d.amount_paise, d.paid_at, d.hold_until, d.confirm_src, d.want_80g, d.receipt_no, d.receipt_sent_at, r.name FROM {$d} d LEFT JOIN {$r} r ON r.id = d.donor_id WHERE d.status = 'paid' AND d.mode = 'upi' AND d.paid_at >= %s ORDER BY d.paid_at DESC LIMIT 30", $from ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wait = $wpdb->get_results( "SELECT d.id, d.amount_paise, d.paid_at, r.name, r.pan_enc FROM {$d} d LEFT JOIN {$r} r ON r.id = d.donor_id WHERE d.status = 'paid' AND d.want_80g = 1 AND d.receipt_no = '' ORDER BY d.paid_at DESC LIMIT 30" );
		$can  = ICND_Receipt::can_issue();
		$act  = admin_url( 'admin-post.php' );
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$rev = isset( $_GET['rev'] ) ? sanitize_key( wp_unslash( $_GET['rev'] ) ) : '';
		// phpcs:enable
		$msg = array(
			'ok'          => __( 'Confirmation reversed. The donor was told.', 'impact-connect-nonprofits-donation' ),
			'need-reason' => __( 'Please give a reason to reverse.', 'impact-connect-nonprofits-donation' ),
			'issued'      => __( '80G receipt sent.', 'impact-connect-nonprofits-donation' ),
			'not-issued'  => __( '80G receipt could not be sent (needs a verified 80G registration, PAN and email).', 'impact-connect-nonprofits-donation' ),
		);
		?>
		<?php
		if ( isset( $msg[ $rev ] ) ) :
			?>
			<div class="notice notice-info"><p><?php echo esc_html( $msg[ $rev ] ); ?></p></div><?php endif; ?>
		<h2 style="margin-top:2em"><?php echo esc_html__( 'Confirmed in the last 7 days', 'impact-connect-nonprofits-donation' ); ?></h2>
		<p class="description"><?php echo esc_html__( 'Tapped Confirm by mistake? Reverse it here. The donor gets a plain correction. An 80G receipt waits 10 minutes after a manual confirm and 24 hours after an automatic one, so a reversal in that time stops it.', 'impact-connect-nonprofits-donation' ); ?></p>
		<table class="widefat striped"><thead><tr><th>Ref</th><th><?php echo esc_html__( 'Donor', 'impact-connect-nonprofits-donation' ); ?></th><th><?php echo esc_html__( 'Amount', 'impact-connect-nonprofits-donation' ); ?></th><th><?php echo esc_html__( 'Confirmed', 'impact-connect-nonprofits-donation' ); ?></th><th></th></tr></thead><tbody>
		<?php
		if ( ! $recent ) :
			?>
			<tr><td colspan="5"><?php echo esc_html__( 'Nothing confirmed in the last 7 days.', 'impact-connect-nonprofits-donation' ); ?></td></tr><?php endif; ?>
		<?php foreach ( $recent as $x ) : ?>
			<tr>
				<td><strong>DON-<?php echo esc_html( $x->id ); ?></strong></td>
				<td><?php echo esc_html( $x->name ); ?></td>
				<td><?php echo esc_html( self::rs( (int) $x->amount_paise ) ); ?></td>
				<td><?php echo esc_html( $x->paid_at ); ?> <small>(<?php echo esc_html( $x->confirm_src ? $x->confirm_src : 'manual' ); ?>)</small>
					<?php
					if ( $x->want_80g && '' === (string) $x->receipt_no && $x->hold_until && strtotime( $x->hold_until ) > (int) current_time( 'timestamp' ) ) :
						// phpcs:ignore WordPress.DateTime 
						?>
						<br><small><?php echo esc_html( sprintf( /* translators: %s: time */ __( '80G receipt waits until %s', 'impact-connect-nonprofits-donation' ), $x->hold_until ) ); ?></small><?php endif; ?></td>
				<td>
					<form method="post" action="<?php echo esc_url( $act ); ?>" style="display:flex;gap:6px;flex-wrap:wrap">
						<input type="hidden" name="action" value="icnd_reverse"><input type="hidden" name="id" value="<?php echo esc_attr( $x->id ); ?>">
						<?php wp_nonce_field( 'icnd_reverse' ); ?>
						<input type="text" name="reason" placeholder="<?php echo esc_attr__( 'Reason (required)', 'impact-connect-nonprofits-donation' ); ?>" style="min-width:160px">
						<button class="button"><?php echo esc_html__( 'Reverse', 'impact-connect-nonprofits-donation' ); ?></button>
					</form>
				</td>
			</tr>
		<?php endforeach; ?>
		</tbody></table>
		<?php if ( $wait ) : ?>
			<h2 style="margin-top:2em"><?php echo esc_html__( '80G receipts waiting', 'impact-connect-nonprofits-donation' ); ?></h2>
			<p class="description"><?php echo esc_html__( 'Confirmed donors who asked for 80G and have no receipt yet. Automatic confirms never send 80G by themselves. A receipt needs a verified 80G registration and the donor\'s PAN.', 'impact-connect-nonprofits-donation' ); ?></p>
			<table class="widefat striped"><tbody>
			<?php foreach ( $wait as $x ) : ?>
				<tr><td><strong>DON-<?php echo esc_html( $x->id ); ?></strong></td><td><?php echo esc_html( $x->name ); ?></td><td><?php echo esc_html( self::rs( (int) $x->amount_paise ) ); ?></td>
				<td><?php echo $x->pan_enc ? esc_html__( 'PAN given', 'impact-connect-nonprofits-donation' ) : esc_html__( 'No PAN', 'impact-connect-nonprofits-donation' ); ?></td>
				<td>
				<?php
				if ( $can && $x->pan_enc ) :
					?>
					<form method="post" action="<?php echo esc_url( $act ); ?>"><input type="hidden" name="action" value="icnd_issue80g"><input type="hidden" name="id" value="<?php echo esc_attr( $x->id ); ?>"><?php wp_nonce_field( 'icnd_issue80g' ); ?><button class="button"><?php echo esc_html__( 'Send 80G receipt', 'impact-connect-nonprofits-donation' ); ?></button></form>
					<?php
else :
	?>
					<small><?php echo esc_html__( 'Not possible yet (registration or PAN missing)', 'impact-connect-nonprofits-donation' ); ?></small><?php endif; ?></td></tr>
			<?php endforeach; ?>
			</tbody></table>
		<?php endif; ?>
		<?php
	}

	/**
	 * The donor said they paid: send a "we got your note" mail with the status link.
	 *
	 * @param int $id Donation id.
	 */
	public static function claimed_mail( $id ) {
		$row = self::load( (int) $id );
		if ( ! $row || ! is_email( $row->donor_email ) || self::has_audit( $id, 'claimmail' ) ) {
			return;
		}
		ICND_Tpl::send(
			'claimed',
			$row->donor_email,
			array(
				'donor_name'  => $row->donor_name,
				'amount'      => self::rs( (int) $row->amount_paise ),
				'reference'   => 'DON-' . $row->id,
				'status_link' => self::status_url( $row ),
			)
		);
		self::audit( $id, 'claimmail', 'system' );
	}

	/**
	 * Daily: gentle donor nudges at 3 and 7 days for claimed donations still waiting.
	 */
	public static function nudges() {
		$rows = ICND_DB::list_donations(
			array(
				'status' => 'pending',
				'limit'  => 500,
			)
		);
		$now  = (int) current_time( 'timestamp' ); // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp
		foreach ( $rows as $r ) {
			if ( 'upi' !== $r->mode || ! $r->donor_claimed || ! is_email( $r->donor_email ) ) {
				continue;
			}
			$age = $now - (int) strtotime( $r->created_at ); // phpcs:ignore WordPress.DateTime.RestrictedFunctions
			$tag = $age > 7 * DAY_IN_SECONDS ? 'nudge7' : ( $age > 3 * DAY_IN_SECONDS ? 'nudge3' : '' );
			if ( '' === $tag || self::has_audit( (int) $r->id, $tag ) ) {
				continue;
			}
			$row = self::load( (int) $r->id );
			ICND_Tpl::send(
				'nudge',
				$r->donor_email,
				array(
					'donor_name'  => $r->donor_name,
					'reference'   => 'DON-' . $r->id,
					'status_link' => self::status_url( $row ),
				)
			);
			self::audit( (int) $r->id, $tag, 'system' );
		}
	}

	/**
	 * Mask a PAN as ABCDE****F.
	 *
	 * @param string $enc Encrypted PAN.
	 * @return string
	 */
	private static function masked_pan( $enc ) {
		$p = ICND_Settings::decrypt( (string) $enc );
		return strlen( $p ) === 10 ? substr( $p, 0, 5 ) . '****' . substr( $p, 9 ) : '';
	}

	/**
	 * Public pages without a WordPress page: status, find, signed action.
	 */
	public static function public_pages() {
		// phpcs:disable WordPress.Security.NonceVerification
		if ( isset( $_GET['icnd_status'] ) ) {
			self::page_status( sanitize_text_field( wp_unslash( $_GET['icnd_status'] ) ) );
		} elseif ( isset( $_GET['icnd_cert'] ) ) {
			self::page_cert( sanitize_text_field( wp_unslash( $_GET['icnd_cert'] ) ) );
		} elseif ( isset( $_GET['icnd_stop'] ) ) {
			self::page_stop( sanitize_text_field( wp_unslash( $_GET['icnd_stop'] ) ) );
		} elseif ( isset( $_GET['icnd_poll'] ) ) {
			self::page_poll( sanitize_text_field( wp_unslash( $_GET['icnd_poll'] ) ) );
		} elseif ( isset( $_GET['icnd_find'] ) ) {
			self::page_find();
		} elseif ( isset( $_GET['icnd_act'] ) ) {
			self::page_act( sanitize_text_field( wp_unslash( $_GET['icnd_act'] ) ) );
		}
		// phpcs:enable
	}

	/**
	 * Minimal page shell. Never indexed.
	 *
	 * @param string $title Title.
	 * @param string $html  Body HTML (already escaped).
	 */
	private static function shell( $title, $html ) {
		nocache_headers();
		header( 'X-Robots-Tag: noindex, nofollow' );
		header( 'Content-Type: text/html; charset=utf-8' );
		$org = ICND_Settings::get( 'org_name' );
		echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>' . esc_html( $title ) . '</title>' . ICND_Assets::css( 'body{font:16px/1.5 system-ui,sans-serif;background:#f6f7f7;margin:0;color:#1d2327}main{max-width:480px;margin:0 auto;padding:20px}.c{background:#fff;border-radius:10px;padding:20px;box-shadow:0 1px 3px #0002}h1{font-size:20px;margin:0 0 12px}.big{display:block;width:100%;box-sizing:border-box;padding:16px;font-size:18px;border:0;border-radius:8px;background:#2563eb;color:#fff;margin-top:12px}.alt{background:#fff;color:#1d2327;border:1px solid #888}input[type=text],input[type=email]{width:100%;box-sizing:border-box;padding:12px;font-size:16px;margin:4px 0 10px}.s{display:inline-block;padding:4px 10px;border-radius:20px;background:#eef;font-weight:600}.ok{background:#dcfce7}.bad{background:#fee2e2}small{color:#555}' ) . '</head><body><main><p><b>' . esc_html( $org ) . '</b></p><div class="c">' . $html . '</div></main></body></html>'; // phpcs:ignore WordPress.Security.EscapeOutput
		exit;
	}

	/**
	 * Cause name for a donation row.
	 *
	 * @param object $row Donation row.
	 * @return string
	 */
	private static function cause_name( $row ) {
		if ( preg_match( '/^cause-(\d+)$/', (string) $row->campaign, $m ) && ICND_Cause::CPT === get_post_type( (int) $m[1] ) ) {
			return get_the_title( (int) $m[1] );
		}
		return __( 'the general fund', 'impact-connect-nonprofits-donation' );
	}

	/**
	 * Donor certificate of appreciation. Paid donations only. Not a tax receipt.
	 * "preview" shows made-up data to a logged-in admin.
	 *
	 * @param string $key id-token, or preview.
	 */
	private static function page_cert( $key ) {
		$fake = false;
		if ( 'preview' === $key && current_user_can( 'manage_options' ) ) {
			$fake = true;
			$row  = (object) array(
				'id'           => 0,
				'donor_name'   => 'Test Donor (sample)',
				'amount_paise' => 150000,
				'created_at'   => current_time( 'mysql' ),
				'campaign'     => isset( $_GET['c'] ) ? sanitize_text_field( wp_unslash( $_GET['c'] ) ) : '',
				'status'       => 'paid',
			); // phpcs:ignore WordPress.Security.NonceVerification
		} else {
			if ( ! preg_match( '/^(\d+)-([A-Za-z0-9]{10,24})$/', $key, $m ) ) {
				self::shell( 'Certificate', '<h1>Not found</h1><p>This link does not look right.</p>' );
			}
			$row = self::load( (int) $m[1] );
			if ( ! $row || ! hash_equals( (string) $row->status_token, $m[2] ) ) {
				self::shell( 'Certificate', '<h1>Not found</h1><p>This link does not look right.</p>' );
			}
			if ( 'paid' !== $row->status ) {
				self::shell( 'Certificate', '<h1>Not ready yet</h1><p>Your certificate appears here as soon as we confirm your donation.</p>' );
			}
		}
		nocache_headers();
		header( 'X-Robots-Tag: noindex, nofollow' );
		header( 'Content-Type: text/html; charset=utf-8' );
		$org  = (string) ICND_Settings::get( 'org_name' );
		$col  = ICND_Settings::brand_color();
		$lg   = ICND_Settings::logo();
		$amt  = '&#8377;' . esc_html( number_format_i18n( (int) floor( (int) $row->amount_paise / 100 ) ) );
		$ref  = $fake ? 'DON-SAMPLE' : 'DON-' . (int) $row->id;
		$cn   = self::cause_name( $row );
		$date = mysql2date( 'j F Y', $row->created_at );
		echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>' . esc_html( 'Certificate of appreciation - ' . $org ) . '</title>' . ICND_Assets::css(
			':root{--a:' . esc_attr( $col ) . '}*{box-sizing:border-box}body{margin:0;background:#eef1f5;font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif;color:#1f2937}'
			. '.wrap{max-width:820px;margin:0 auto;padding:14px}.cert{position:relative;background:#fffdf8;border:2px solid var(--a);border-radius:14px;padding:6px;box-shadow:0 8px 30px #0002}'
			. '.in{border:1px solid color-mix(in srgb,var(--a) 45%,#fff);border-radius:10px;padding:34px 22px;text-align:center}'
			. '.logo{display:block;margin:0 auto 12px;max-height:64px;max-width:200px;width:auto;height:auto}.org{font-size:.85rem;letter-spacing:.18em;text-transform:uppercase;color:var(--a);font-weight:700;margin:0}'
			. 'h1{font-family:Georgia,"Times New Roman",serif;font-size:clamp(1.7rem,6vw,2.7rem);margin:.5rem 0 1.2rem;line-height:1.15}'
			. '.sm{margin:.2rem 0;color:#4b5563}.nm{font-family:Georgia,serif;font-size:clamp(1.6rem,6vw,2.4rem);margin:.4rem 0;color:var(--a);border-bottom:1px solid #d1d5db;display:inline-block;padding:0 .6rem .3rem}'
			. '.amt{font-size:clamp(2rem,9vw,3.2rem);font-weight:800;color:var(--a);margin:.8rem 0 .2rem}.cause{font-family:Georgia,serif;font-size:clamp(1.2rem,4.5vw,1.7rem);font-weight:700;margin:.2rem 0 1rem}'
			. '.meta{display:flex;flex-wrap:wrap;gap:.5rem 2rem;justify-content:center;margin-top:1.6rem;font-size:.9rem;color:#4b5563}.meta b{display:block;color:#111827}'
			. '.fine{margin-top:1.4rem;font-size:.78rem;color:#6b7280}.btn{display:block;width:100%;margin:14px 0 0;padding:15px;font-size:1.05rem;font-weight:700;border:0;border-radius:10px;background:var(--a);color:#fff;cursor:pointer}'
			. '@media print{body{background:#fff}.btn,.noprint{display:none}.cert{box-shadow:none}}'
		) . '</head><body><div class="wrap"><div class="cert"><div class="in">'
			. ( $lg ? '<img class="logo" src="' . esc_url( $lg['url'] ) . '" alt="">' : '' ) . '<p class="org">' . esc_html( $org ) . '</p><h1>Certificate of Appreciation</h1>'
			. '<p class="sm">This certifies that</p><div class="nm">' . esc_html( (string) $row->donor_name ) . '</div>'
			. '<p class="sm">stood by the cause</p><p class="cause">' . esc_html( $cn ) . '</p>'
			. '<p class="sm">with a donation of</p><div class="amt">' . esc_html( $amt ) . '</div>'
			. '<p class="sm">Thank you. Your kindness is already at work.</p>'
			. '<div class="meta"><div><b>' . esc_html( $date ) . '</b>Date</div><div><b>' . esc_html( $ref ) . '</b>Donation reference</div></div>'
			. '<p class="fine">This is a certificate of appreciation. It is not a tax receipt and does not claim any tax benefit.' . ( $fake ? ' SAMPLE with made-up data.' : '' ) . '</p>'
			. '</div></div><button class="btn" onclick="window.print()">Save or print this certificate</button></div></body></html>';
		exit;
	}

	/**
	 * Stop monthly reminders from the link in the reminder email.
	 *
	 * @param string $key id-token.
	 */
	private static function page_stop( $key ) {
		if ( ! preg_match( '/^(\d+)-([A-Za-z0-9]{10,24})$/', $key, $m ) ) {
			self::shell( 'Reminders', '<h1>Not found</h1><p>This link does not look right.</p>' );
		}
		$row = self::load( (int) $m[1] );
		if ( ! $row || ! hash_equals( (string) $row->status_token, $m[2] ) ) {
			self::shell( 'Reminders', '<h1>Not found</h1><p>This link does not look right.</p>' );
		}
		global $wpdb;
		$t = ICND_DB::table( 'donations' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( $wpdb->prepare( "UPDATE {$t} SET repeat_monthly = 0 WHERE id = %d", $row->id ) );
		self::shell( 'Reminders', '<h1>Reminders stopped</h1><p>You will not get any more monthly reminders for this donation. Thank you for what you gave.</p>' );
	}

	/**
	 * Donor status page, by token.
	 *
	 * @param string $key id-token.
	 */
	private static function page_status( $key ) {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '0';
		$rk = 'icnd_rl_' . md5( $ip );
		$n  = (int) get_transient( $rk );
		set_transient( $rk, $n + 1, HOUR_IN_SECONDS );
		if ( $n > 60 || ! preg_match( '/^(\d+)-([A-Za-z0-9]{10,24})$/', $key, $m ) ) {
			self::shell( 'Status', '<h1>Not found</h1><p>This link does not look right.</p>' );
		}
		$row = self::load( (int) $m[1] );
		if ( ! $row || '' === (string) $row->status_token || ! hash_equals( (string) $row->status_token, $m[2] ) ) {
			self::shell( 'Status', '<h1>Not found</h1><p>This link does not look right.</p>' );
		}
		$note = '';
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		if ( 'POST' === ( isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '' ) && ! ICND_Assets::nonce_ok() ) {
			$note = 'This page was open for too long. Please reload it and try again.';
		} elseif ( 'POST' === ( isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '' ) && $n < 30 ) {
			$what        = isset( $_POST['what'] ) ? sanitize_key( wp_unslash( $_POST['what'] ) ) : '';
			$was_claimed = (int) $row->donor_claimed;
			if ( 'paid' === $what && 'pending' === $row->status ) {
				ICND_DB::submit_utr( (int) $row->id, (string) $row->utr, (string) $row->review_flag );
				self::audit( (int) $row->id, 'donor_claimed', 'donor', 'status page' );
				$note = 'Thank you. We will check our bank and confirm.';
			} elseif ( 'ref' === $what && 'pending' === $row->status ) {
				ICND_Proof::log_ocr( 'donation status page' );
				$utr = strtoupper( preg_replace( '/\s+/', '', isset( $_POST['utr'] ) ? sanitize_text_field( wp_unslash( $_POST['utr'] ) ) : '' ) );
				if ( preg_match( '/^[A-Z0-9]{8,30}$/', $utr ) ) {
					ICND_DB::submit_utr( (int) $row->id, $utr, ICND_DB::utr_taken( $utr, (int) $row->id ) ? 'dup_ref' : '' );
					self::audit( (int) $row->id, 'donor_ref', 'donor', $utr );
					$note = 'Thank you. Your reference is saved. We will check again.';
				} else {
					$note = 'That reference does not look right. It is 8 to 30 letters and digits.';
				}
			} elseif ( 'proof' === $what && 'pending' === $row->status ) {
				if ( empty( $_POST['consent'] ) ) {
					$note = 'Tick the box to send your screenshot to the organisation.';
				} elseif ( empty( $_FILES['proof']['name'] ) ) {
					$note = 'Please pick your payment screenshot first.';
				} else {
					$_POST['pname']    = $row->donor_name;
					$_POST['pcontact'] = is_email( $row->donor_email ) ? $row->donor_email : $row->donor_phone;
					$_POST['pamount']  = round( $row->amount_paise / 100, 2 );
					$_POST['pnote']    = 'From the status page of DON-' . (int) $row->id;
					$_POST['papp']     = '';
					$_POST['website']  = '';
					$err               = ICND_Proof::save_public();
					$note              = '' === $err ? 'Thank you. We have your screenshot. We will check it against the bank.' : $err;
					if ( '' === $err ) {
						self::audit( (int) $row->id, 'donor_proof', 'donor', 'screenshot sent from status page' );
					}
				}
			} elseif ( 'pan' === $what && '' === (string) $row->receipt_no && in_array( $row->status, array( 'pending', 'paid' ), true ) && $row->want_80g ) {
				$pan = strtoupper( preg_replace( '/\s+/', '', isset( $_POST['pan'] ) ? sanitize_text_field( wp_unslash( $_POST['pan'] ) ) : '' ) );
				if ( preg_match( '/^[A-Z]{3}[PCHFATBLJG][A-Z][0-9]{4}[A-Z]$/', $pan ) ) {
					global $wpdb;
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery
					$wpdb->update( ICND_DB::table( 'donors' ), array( 'pan_enc' => ICND_Settings::encrypt( $pan ) ), array( 'id' => (int) $row->donor_id ) );
					self::audit( (int) $row->id, 'donor_pan', 'donor', 'PAN corrected' );
					$note = 'PAN updated.';
				} else {
					$note = 'That PAN does not look right (like ABCPE1234F).';
				}
			} elseif ( 'add80g' === $what && ! $row->want_80g && '' === (string) $row->receipt_no && in_array( $row->status, array( 'pending', 'paid' ), true ) && ICND_Receipt::can_issue() ) {
				$pan  = strtoupper( preg_replace( '/\s+/', '', isset( $_POST['pan'] ) ? sanitize_text_field( wp_unslash( $_POST['pan'] ) ) : '' ) );
				$addr = isset( $_POST['address'] ) ? substr( sanitize_textarea_field( wp_unslash( $_POST['address'] ) ), 0, 400 ) : '';
				if ( ! preg_match( '/^[A-Z]{3}[PCHFATBLJG][A-Z][0-9]{4}[A-Z]$/', $pan ) ) {
					$note = 'That PAN does not look right (like ABCPE1234F).';
				} elseif ( strlen( $addr ) < 10 ) {
					$note = 'Please enter your full address for the 80G receipt.';
				} else {
					global $wpdb;
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery
					$wpdb->update( ICND_DB::table( 'donors' ), array( 'pan_enc' => ICND_Settings::encrypt( $pan ), 'address' => $addr ), array( 'id' => (int) $row->donor_id ) );
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery
					$wpdb->update( ICND_DB::table( 'donations' ), array( 'want_80g' => 1 ), array( 'id' => (int) $row->id ) );
					self::audit( (int) $row->id, 'donor_80g_later', 'donor', 'asked for 80G from the status page' );
					if ( 'paid' === $row->status ) {
						wp_schedule_single_event( time() + 10 * MINUTE_IN_SECONDS, 'icnd_issue_hold', array( (int) $row->id ) );
					}
					$note = 'Thank you. We will send your 80G receipt to your email once the donation is confirmed.';
				}
			}
			if ( 'pending' === $row->status && ! $was_claimed && in_array( $what, array( 'paid', 'ref' ), true ) ) {
				$chk = self::load( (int) $m[1] );
				if ( $chk && $chk->donor_claimed ) {
					do_action( 'icnd_donor_claimed', (int) $row->id );
				}
			}
			$row = self::load( (int) $m[1] );
		}
		// phpcs:enable
		$words = array(
			'pending'   => $row->donor_claimed ? array( 'Waiting for our bank check', '' ) : array( 'We have not heard that you paid', '' ),
			'paid'      => array( 'Received. Thank you!', 'ok' ),
			'failed'    => array( 'We could not match this payment', 'bad' ),
			'cancelled' => array( 'This donation was taken back for now', 'bad' ),
		);
		$w     = isset( $words[ $row->status ] ) ? $words[ $row->status ] : array( ucfirst( $row->status ), '' );
		$h     = '<h1>DON-' . (int) $row->id . '</h1><p>' . esc_html( self::rs( (int) $row->amount_paise ) ) . ' &middot; ' . esc_html( mysql2date( 'j M Y', $row->created_at ) ) . '</p><p><span class="s ' . esc_attr( $w[1] ) . '">' . esc_html( $w[0] ) . '</span></p>';
		if ( '' !== $note ) {
			$h .= '<p><b>' . esc_html( $note ) . '</b></p>';
		}
		$h .= self::tracker( $row );
		if ( 'paid' === $row->status ) {
			$h .= '<p><a class="big" style="text-align:center;text-decoration:none" href="' . esc_url( add_query_arg( 'icnd_cert', (int) $row->id . '-' . $row->status_token, home_url( '/' ) ) ) . '">Your certificate of appreciation</a></p>';
		}
		if ( 'pending' === $row->status ) {
			$have = '' !== (string) $row->utr;
			if ( $have ) {
				$h .= '<p><span class="s ok" style="display:inline-block">&#10003; Reference saved: ' . esc_html( $row->utr ) . '</span></p>';
			}
			$h .= '<form method="post">' . ICND_Assets::nonce() . '<input type="hidden" name="what" value="ref"><label>' . ( $have ? 'Wrong reference? Type or scan the right one' : 'UPI reference number (optional)' ) . '<br><small>Shown in your UPI app under the payment.</small><input type="text" name="utr" maxlength="30" autocomplete="off"></label><button class="big' . ( $have ? ' alt' : '' ) . '">' . ( $have ? 'Replace reference' : 'Add reference' ) . '</button></form>';
			$h .= '<form method="post" enctype="multipart/form-data" style="margin-top:14px">' . ICND_Assets::nonce() . '<input type="hidden" name="what" value="proof"><p><b>Want faster confirmation?</b> Send your payment screenshot as proof. It is stored privately and only the organisation sees it. This is optional.</p><div id="icnd-shot-host"></div><label>Reference read from your screenshot (check it)<input type="text" name="putr" maxlength="30" autocomplete="off"></label><label style="display:block;margin:8px 0"><input type="checkbox" name="consent" value="1"> Yes, send this screenshot to the organisation</label><button class="big alt">Send screenshot as proof</button></form>';
			if ( ! $row->donor_claimed ) {
				$h .= '<form method="post" style="margin-top:10px">' . ICND_Assets::nonce() . '<input type="hidden" name="what" value="paid"><button class="big alt">I have paid</button></form>';
			}
		}
		if ( 'failed' === $row->status || 'cancelled' === $row->status ) {
			$h .= '<p>If you did pay, please add your UPI reference and contact us.</p>';
		}
		if ( ! $row->want_80g && '' === (string) $row->receipt_no && in_array( $row->status, array( 'pending', 'paid' ), true ) && ICND_Receipt::can_issue() ) {
			$h .= '<hr><p><b>Need an 80G receipt?</b> If you forgot to ask while donating, add your PAN and address here.</p><form method="post">' . ICND_Assets::nonce() . '<input type="hidden" name="what" value="add80g"><label>PAN<input type="text" name="pan" maxlength="10" placeholder="ABCPE1234F" autocomplete="off" autocapitalize="characters"></label><label>Full address<textarea name="address" rows="3" maxlength="400"></textarea></label><button class="big alt">Send me an 80G receipt</button></form>';
		}
		if ( $row->want_80g && in_array( $row->status, array( 'pending', 'paid' ), true ) ) {
			$mp = self::masked_pan( $row->donor_pan );
			$h .= '<hr><p>PAN for your 80G receipt: <b>' . esc_html( '' !== $mp ? $mp : 'not given' ) . '</b></p>';
			if ( '' === (string) $row->receipt_no ) {
				$h .= '<form method="post">' . ICND_Assets::nonce() . '<input type="hidden" name="what" value="pan"><label>Correct my PAN<input type="text" name="pan" maxlength="10" placeholder="ABCPE1234F" autocapitalize="characters" autocomplete="off"></label><button class="big alt">Save PAN</button></form>';
			}
		}
		self::shell( 'Donation status', $h . self::tracker_js( $row, $m[1] . '-' . $m[2] ) );
	}

	/**
	 * Bank transfer details, or null when off or incomplete.
	 *
	 * @return array|null
	 */
	public static function bank() {
		$b = wp_parse_args(
			get_option( 'icnd_bank_xfer', array() ),
			array(
				'mode'   => 'off',
				'name'   => '',
				'no'     => '',
				'ifsc'   => '',
				'bank'   => '',
				'branch' => '',
			)
		);
		if ( 'off' === $b['mode'] || '' === trim( $b['name'] ) || ! preg_match( '/^\d{9,18}$/', $b['no'] ) || ! preg_match( '/^[A-Z]{4}0[A-Z0-9]{6}$/', $b['ifsc'] ) ) {
			return null;
		}
		return $b;
	}

	/**
	 * Called after every mailbox run. Keeps a failure streak and tells the owner, never the donors.
	 *
	 * @param bool   $ok  Run worked.
	 * @param string $msg Message.
	 */
	public static function mail_health( $ok, $msg ) {
		$h = wp_parse_args(
			get_option( 'icnd_mail_health', array() ),
			array(
				'fails'  => 0,
				'since'  => '',
				'msg'    => '',
				'mailed' => 0,
			)
		);
		if ( $ok ) {
			if ( $h['fails'] ) {
				delete_option( 'icnd_mail_health' );
				delete_transient( 'icnd_mail_backoff' );
			}
			return;
		}
		++$h['fails'];
		$h['since'] = $h['since'] ? $h['since'] : current_time( 'mysql' );
		$h['msg']   = substr( (string) $msg, 0, 200 );
		set_transient( 'icnd_mail_backoff', 1, 5 * MINUTE_IN_SECONDS );
		$auth = (bool) preg_match( '/auth|login|password|credential|invalid|denied|disabled|not found|no such/i', $h['msg'] );
		if ( ( $auth || $h['fails'] >= 3 ) && time() - (int) $h['mailed'] > DAY_IN_SECONDS ) {
			$h['mailed'] = time();
			ICND_Tpl::send(
				'owner_mailbox',
				self::owner(),
				array(
					'details'      => $h['msg'],
					'status_link'  => admin_url( 'admin.php?page=icnd-mailbox' ),
					'confirm_link' => admin_url( 'admin.php?page=icnd-verify' ),
				)
			);
		}
		update_option( 'icnd_mail_health', $h, false );
	}

	/**
	 * Admin notice on the plugin pages and the dashboard while the mailbox is failing.
	 */
	public static function mail_notice() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$h = get_option( 'icnd_mail_health', array() );
		if ( empty( $h['fails'] ) ) {
			return;
		}
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$scr  = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( 0 !== strpos( $page, 'icnd' ) ) {
			return;
		}
		echo '<div class="notice notice-error"><p><strong>' . esc_html__( 'Alert mailbox is not working.', 'impact-connect-nonprofits-donation' ) . '</strong> ' . esc_html( $h['msg'] ) . ' ' . esc_html( sprintf( /* translators: 1: since 2: tries */ __( '(since %1$s, %2$d failed tries)', 'impact-connect-nonprofits-donation' ), $h['since'], (int) $h['fails'] ) ) . '<br>' . esc_html__( 'Donations still work. Confirm them on Verify UPI, or upload a bank statement.', 'impact-connect-nonprofits-donation' ) . ' <a href="' . esc_url( admin_url( 'admin.php?page=icnd-mailbox' ) ) . '">' . esc_html__( 'Fix the mailbox', 'impact-connect-nonprofits-donation' ) . '</a> | <a href="' . esc_url( admin_url( 'admin.php?page=icnd-verify' ) ) . '">' . esc_html__( 'Verify UPI', 'impact-connect-nonprofits-donation' ) . '</a> | <a href="' . esc_url( admin_url( 'admin.php?page=icnd-bank' ) ) . '">' . esc_html__( 'Bank statement', 'impact-connect-nonprofits-donation' ) . '</a></p></div>';
	}

	/**
	 * Pending manual-lane donations from the last 7 days (the ones a bank alert could settle).
	 *
	 * @return int
	 */
	public static function waiting_count() {
		global $wpdb;
		$t    = ICND_DB::table( 'donations' );
		$from = gmdate( 'Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS + (int) ( get_option( 'gmt_offset' ) * HOUR_IN_SECONDS ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t} WHERE status = 'pending' AND mode = 'upi' AND created_at >= %s", $from ) );
	}

	/**
	 * Texts for the screenshot reader.
	 *
	 * @return array
	 */
	public static function shot_texts() {
		return array(
			'pick'     => __( 'Have the payment success screen? Pick the screenshot and we read the reference number for you:', 'impact-connect-nonprofits-donation' ),
			'privacy'  => __( 'The picture is read on your phone and never leaves it. First time it loads about 8 MB, then your phone keeps it.', 'impact-connect-nonprofits-donation' ),
			'reading'  => __( 'Reading the screenshot...', 'impact-connect-nonprofits-donation' ),
			/* translators: %s: reference */
			'found'    => __( 'We read reference %s. Please check it matches your app, then tap the button below.', 'impact-connect-nonprofits-donation' ),
			/* translators: %s: reference */
			'guess'    => __( 'This looks like reference %s, but this app is new to us. Please check it carefully against your app before you tap the button below.', 'impact-connect-nonprofits-donation' ),
			/* translators: %s: list of numbers */
			'maybe'    => __( 'We could not tell which number is the reference. Numbers we saw: %s. Type the right one in the box, or skip it.', 'impact-connect-nonprofits-donation' ),
			'amountOk' => __( 'The amount matches.', 'impact-connect-nonprofits-donation' ),
			'amountNo' => __( 'We could not see the amount clearly, that is fine.', 'impact-connect-nonprofits-donation' ),
			'none'     => __( 'We could not read a reference from this picture. You can type it in instead, or skip it.', 'impact-connect-nonprofits-donation' ),
			'fail'     => __( 'Could not read the picture on this device. You can type the reference instead.', 'impact-connect-nonprofits-donation' ),
		);
	}

	/**
	 * Three-step tracker: donation noted, bank being watched, confirmed.
	 *
	 * @param object $row Donation.
	 * @return string HTML.
	 */
	private static function tracker( $row ) {
		if ( ! in_array( $row->status, array( 'pending', 'paid' ), true ) ) {
			return '';
		}
		$step  = 'paid' === $row->status ? 3 : ( $row->donor_claimed ? 2 : 1 );
		$names = array(
			1 => 'Donation noted',
			2 => 'Bank being watched',
			3 => 'Confirmed',
		);
		$h     = '<ol id="icnd-trk" style="list-style:none;padding:0;margin:12px 0">';
		foreach ( $names as $n => $label ) {
			$on = $n <= $step;
			$h .= '<li style="padding:6px 0;color:' . ( $on ? '#166534' : '#888' ) . '"><span style="display:inline-block;width:22px;height:22px;line-height:22px;text-align:center;border-radius:50%;background:' . ( $on ? '#16a34a' : '#ddd' ) . ';color:#fff;margin-right:8px">' . ( $on ? '&#10003;' : (int) $n ) . '</span>' . esc_html( $label ) . ( $n === $step && 2 === $n ? ' <small>(checking about every few seconds)</small>' : '' ) . '</li>';
		}
		return $h . '</ol>';
	}

	/**
	 * Small script: ask for the status every few seconds while waiting, reload when it changes.
	 *
	 * @param object $row Donation.
	 * @param string $key id-token.
	 * @return string
	 */
	private static function tracker_js( $row, $key ) {
		$shot = '';
		if ( 'pending' === $row->status ) {
			$base = ICND_URL . 'ocr/';
			$shot = ICND_Assets::js( '(function(){var b=' . wp_json_encode( $base ) . ',t=' . wp_json_encode( self::shot_texts() ) . ',s=document.createElement("script");s.src=b+"icnd-shot.js?v=' . ICND_VERSION . '";s.onload=function(){var i=document.querySelector("input[name=putr]"),h=document.getElementById("icnd-shot-host");if(i&&h){t.privacy="The picture is read on your phone. It is sent to the organisation only when you tap Send.";window.icndShot.attach({input:i,host:h,name:"proof",rupees:' . wp_json_encode( round( $row->amount_paise / 100, 2 ) ) . ',base:b,t:t})}};document.head.appendChild(s)})();' );
		}
		if ( 'pending' !== $row->status || ! $row->donor_claimed ) {
			return $shot;
		}
		$url = add_query_arg( 'icnd_poll', $key, home_url( '/' ) );
		return ICND_Assets::js( '(function(){var u=' . wp_json_encode( $url ) . ',t0=Date.now(),busy=false;function go(){if(document.hidden||busy){return}busy=true;fetch(u,{cache:"no-store"}).then(function(r){return r.json()}).then(function(j){busy=false;if(j&&j.s!=="pending"){location.reload()}}).catch(function(){busy=false})}function loop(){var age=Date.now()-t0;if(age>900000){return}go();setTimeout(loop,age<180000?5000:30000)}setTimeout(loop,4000)})();' ) . $shot;
	}

	/**
	 * JSON status for the tracker. While a claimed donation waits, it also gives the mailbox a turn.
	 *
	 * @param string $key id-token.
	 */
	private static function page_poll( $key ) {
		nocache_headers();
		header( 'Content-Type: application/json' );
		header( 'X-Robots-Tag: noindex' );
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '0';
		$rk = 'icnd_pl_' . md5( $ip );
		$n  = (int) get_transient( $rk );
		set_transient( $rk, $n + 1, 10 * MINUTE_IN_SECONDS );
		if ( $n > 200 || ! preg_match( '/^(\d+)-([A-Za-z0-9]{10,24})$/', $key, $m ) ) {
			echo wp_json_encode( array( 's' => 'x' ) );
			exit;
		}
		$row = self::load( (int) $m[1] );
		if ( ! $row || ! hash_equals( (string) $row->status_token, $m[2] ) ) {
			echo wp_json_encode( array( 's' => 'x' ) );
			exit;
		}
		if ( 'pending' === $row->status && $row->donor_claimed ) {
			self::fast_poll();
			$row = self::load( (int) $m[1] );
		}
		echo wp_json_encode( array( 's' => $row->status ) );
		exit;
	}

	/**
	 * Give the alert mailbox a turn right now, at most once every 10 seconds site-wide.
	 * Runs only when the mailbox is on and a claimed donation is waiting, so an idle site never connects.
	 */
	public static function fast_poll() {
		$o = ICND_Mailbox::opts();
		if ( empty( $o['enabled'] ) || get_transient( 'icnd_fastpoll' ) || get_transient( 'icnd_mail_backoff' ) ) {
			return;
		}
		set_transient( 'icnd_fastpoll', 1, 10 );
		if ( function_exists( 'ignore_user_abort' ) ) {
			ignore_user_abort( true );
		}
		// phpcs:ignore Squiz.PHP.DiscouragedFunctions
		@set_time_limit( 30 );
		ICND_Mailbox::poll();
	}

	/**
	 * Find my donation: DON number and email.
	 */
	public static function pay_apps() {
		return array(
			''         => array( 'Choose your payment app', 'Look for UTR, UPI Ref No, RRN or Transaction ID. It is usually 12 digits.' ),
			'gpay'     => array( 'Google Pay', 'In Google Pay it is shown as "UPI transaction ID".' ),
			'phonepe'  => array( 'PhonePe', 'In PhonePe use the "UTR" number, not the long Transaction ID that starts with T.' ),
			'paytm'    => array( 'Paytm', 'In Paytm it is shown as "Ref No", often in groups of four digits.' ),
			'bhim'     => array( 'BHIM', 'In BHIM it is shown as "Reference number" or "Transaction ID".' ),
			'amazon'   => array( 'Amazon Pay', 'In Amazon Pay it is shown as "UPI Ref ID".' ),
			'whatsapp' => array( 'WhatsApp Pay', 'In WhatsApp it is shown as "Transaction ID".' ),
			'cred'     => array( 'CRED', 'In CRED it is shown as "UTR".' ),
			'navi'     => array( 'Navi', 'In Navi look for "UPI reference" or "UTR".' ),
			'bank'     => array( 'My bank app (SBI, ICICI, HDFC, Federal and others)', 'In bank apps it is shown as "UPI Ref No", "UTR" or "RRN".' ),
			'other'    => array( 'Other or not sure', 'Look for UTR, UPI Ref No, RRN or Transaction ID. It is usually 12 digits.' ),
		);
	}

	/**
	 * Find my donation: email, payment app, reference or screenshot.
	 */
	private static function page_find() {
		global $wpdb;
		$ip    = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '0';
		$rk    = 'icnd_fd_' . md5( $ip );
		$n     = (int) get_transient( $rk );
		$msg   = '';
		$list  = '';
		$em_v  = '';
		$ref_v = '';
		$app_v = '';
		$proof = false;
		$apps  = self::pay_apps();
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		if ( 'POST' === ( isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '' ) && ! ICND_Assets::nonce_ok() ) {
			$msg = 'This page was open for too long. Please reload it and try again.';
		} elseif ( 'POST' === ( isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '' ) ) {
			$num   = isset( $_POST['don'] ) ? absint( preg_replace( '/\D/', '', sanitize_text_field( wp_unslash( $_POST['don'] ) ) ) ) : 0;
			$em    = isset( $_POST['email'] ) ? strtolower( trim( sanitize_email( wp_unslash( $_POST['email'] ) ) ) ) : '';
			$ref_v = strtoupper( preg_replace( '/[^A-Za-z0-9]/', '', isset( $_POST['ref'] ) ? sanitize_text_field( wp_unslash( $_POST['ref'] ) ) : '' ) );
			$app_v = isset( $_POST['app'] ) ? sanitize_key( wp_unslash( $_POST['app'] ) ) : '';
			$app_v = isset( $apps[ $app_v ] ) ? $app_v : '';
			$em_v  = $em;
			$what  = isset( $_POST['what'] ) ? sanitize_key( wp_unslash( $_POST['what'] ) ) : '';
			if ( $n < 10 ) {
				set_transient( $rk, $n + 1, HOUR_IN_SECONDS ); // Only allowed tries count.
			}
			if ( $n >= 10 ) {
				$msg = 'Too many tries. Please try again later.'; // Blocked tries do not renew the lock.
			} elseif ( 'proof' === $what ) {
				$err = ICND_Proof::save_public();
				if ( '' === $err ) {
					self::shell( 'Thank you', '<h1>Thank you</h1><p>We have your payment proof. The organisation will check it against their bank and confirm within 24 hours. If you gave an email address you will also get a short reply there. You do not need to send it again.</p>' );
				}
				$msg   = $err;
				$proof = true;
				$ref_v = strtoupper( preg_replace( '/[^A-Za-z0-9]/', '', isset( $_POST['putr'] ) ? sanitize_text_field( wp_unslash( $_POST['putr'] ) ) : '' ) );
				$em_v  = isset( $_POST['pcontact'] ) ? sanitize_text_field( wp_unslash( $_POST['pcontact'] ) ) : '';
				$app_v = isset( $_POST['papp'] ) && isset( $apps[ sanitize_key( wp_unslash( $_POST['papp'] ) ) ] ) ? sanitize_key( wp_unslash( $_POST['papp'] ) ) : '';
			} elseif ( ! is_email( $em ) && ! preg_match( '/^[A-Z0-9]{8,30}$/', $ref_v ) ) {
				$msg = 'Please type the email you used when you donated, or your UPI reference number.';
			} else {
				$t    = ICND_DB::table( 'donations' );
				$dn   = ICND_DB::table( 'donors' );
				$rows = array();
				// 1. A UPI reference is private to the payer, so a match on it alone is enough.
				if ( preg_match( '/^[A-Z0-9]{8,30}$/', $ref_v ) ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$byref = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$t} WHERE utr = %s AND status IN ('pending','paid') ORDER BY id DESC LIMIT 2", $ref_v ) );
					if ( 1 === count( $byref ) ) {
						$r = self::load( (int) $byref[0] );
						if ( $r ) {
							wp_safe_redirect( self::status_url( $r ) );
							exit;
						}
					}
				}
				// 2. Their email.
				if ( ! is_email( $em ) ) {
					$msg   = 'No donation has that reference yet. Type the email you used to search by email, or send your payment proof below.';
					$proof = true;
				} elseif ( $num ) {
					$r = self::load( $num );
					if ( $r && strtolower( (string) $r->donor_email ) === $em && '' !== (string) $r->status_token ) {
						$rows[] = $r;
					}
				} else {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					$ids = $wpdb->get_col( $wpdb->prepare( "SELECT d.id FROM {$t} d JOIN {$dn} n ON n.id = d.donor_id WHERE LOWER(n.email) = %s AND d.status IN ('pending','paid') ORDER BY d.id DESC LIMIT 10", $em ) );
					foreach ( $ids as $i ) {
						$r = self::load( (int) $i );
						if ( $r ) {
							$rows[] = $r;
						}
					}
				}
				if ( 1 === count( $rows ) ) {
					wp_safe_redirect( self::status_url( $rows[0] ) );
					exit;
				}
				if ( $rows ) {
					$list = '<p>We found these donations for that email. Tap the one you paid:</p>';
					foreach ( $rows as $r ) {
						$st    = 'paid' === $r->status ? 'Received' : ( $r->donor_claimed ? 'Waiting for our bank check' : 'Waiting for your payment' );
						$list .= '<p><a class="big" style="display:block;text-decoration:none;text-align:left" href="' . esc_url( self::status_url( $r ) ) . '"><b>DON-' . (int) $r->id . '</b> &middot; ' . esc_html( self::rs( (int) $r->amount_paise ) ) . '<br><small style="color:#fff;opacity:.9">' . esc_html( mysql2date( 'j M Y, g:i a', $r->created_at ) ) . ' &middot; ' . esc_html( self::cause_name( $r ) ) . ' &middot; ' . esc_html( $st ) . '</small></a></p>';
					}
				} elseif ( ! $proof ) {
					$proof = true;
					$msg   = 'We could not find a donation with those details. If you paid our UPI ID directly without using the form, we may have no record yet. You can send your payment proof below and the organisation will add it.';
				}
			}
		}
		// phpcs:enable
		$opts = '';
		foreach ( $apps as $k => $v ) {
			$opts .= '<option value="' . esc_attr( $k ) . '"' . selected( $app_v, $k, false ) . ' data-hint="' . esc_attr( $v[1] ) . '">' . esc_html( $v[0] ) . '</option>';
		}
		$h     = '<h1>Already paid? Check your donation</h1>' . ( '' !== $msg ? '<p><b>' . esc_html( $msg ) . '</b></p>' : '' ) . $list;
		$h    .= '<form method="post">' . ICND_Assets::nonce() . '<label>Email you used (not needed if you type your UPI reference below)<input type="email" name="email" id="icnd-em" autocomplete="email" value="' . esc_attr( $em_v ) . '"></label>';
		$h    .= '<label>Which app did you pay with?<select name="app" id="icnd-app" style="width:100%;box-sizing:border-box;padding:12px;font-size:16px;margin:4px 0 10px">' . $opts . '</select></label>';
		$h    .= '<div id="icnd-find-host"></div>';
		$h    .= '<label>Your UPI reference number (optional)<input type="text" name="ref" id="icnd-ref" maxlength="30" autocomplete="off" value="' . esc_attr( $ref_v ) . '"></label><p><small id="icnd-hint">' . esc_html( $apps[ $app_v ? $app_v : '' ][1] ) . '</small></p>';
		$h    .= '<button class="big">Find my donation</button></form><p><small>You do not need a DON number. If we find your donation you can add the reference or a screenshot there and tell us you have paid.</small></p>';
		$texts = self::shot_texts();
		$h    .= ICND_Assets::js( '(function(){var f=document.getElementById("icnd-em").form;f.addEventListener("submit",function(ev){var r=document.getElementById("icnd-ref").value.replace(/[^A-Za-z0-9]/g,"");if(!document.getElementById("icnd-em").value&&r.length<8){ev.preventDefault();document.getElementById("icnd-em").focus();alert("Please type your email or your UPI reference number.")}});var s=document.getElementById("icnd-app"),h=document.getElementById("icnd-hint");if(s&&h){s.addEventListener("change",function(){var o=s.options[s.selectedIndex];h.textContent=o.getAttribute("data-hint")||""})}var b=' . wp_json_encode( ICND_URL . 'ocr/' ) . ',t=' . wp_json_encode( $texts ) . ',e=document.createElement("script");e.src=b+"icnd-shot.js?v=' . ICND_VERSION . '";e.onload=function(){var i=document.getElementById("icnd-ref"),w=document.getElementById("icnd-find-host");if(i&&w){window.icndShot.attach({input:i,host:w,rupees:0,base:b,t:t})}};document.head.appendChild(e)})();' );
		if ( $proof ) {
			$h .= ICND_Proof::form_html( $em_v, $ref_v, $app_v );
		}
		self::shell( 'Find my donation', $h );
	}

	/**
	 * Owner signed link page. A GET never changes anything.
	 *
	 * @param string $tok Token.
	 */
	private static function page_act( $tok ) {
		$t = self::check_token( $tok );
		if ( ! $t ) {
			self::shell( 'Link', '<h1>This link has expired or was already used</h1><p>Open the Verify UPI page in wp-admin instead.</p>' );
		}
		$row = self::load( $t['id'] );
		if ( ! $row || 'pending' !== $row->status || 'upi' !== $row->mode ) {
			self::shell( 'Link', '<h1>Nothing to do</h1><p>This donation is no longer waiting.</p>' );
		}
		$o     = self::opts();
		$login = is_user_logged_in() && current_user_can( 'manage_options' );
		$tap   = ! empty( $o['onetap'] ) && (int) $row->amount_paise <= (int) $o['cap'] * 100;
		if ( ! $login && ! $tap ) {
			wp_safe_redirect( wp_login_url( add_query_arg( 'icnd_act', $tok, home_url( '/' ) ) ) );
			exit;
		}
		$word = 'c' === $t['action'] ? 'Confirm' : 'Not received';
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		if ( 'POST' === ( isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '' ) ) {
			if ( ! ICND_Assets::nonce_ok() ) {
				self::shell( 'Link', '<h1>Please try again</h1><p>This page was open for too long. Open the link again from your email.</p>' );
			}
			self::audit( (int) $row->id, 'tok:' . substr( $t['sig'], 0, 16 ), $login ? wp_get_current_user()->user_login : 'link' );
			self::$src = $login ? 'manual' : 'onetap';
			$ok        = 'c' === $t['action'] ? ICND_DB::verify_upi( (int) $row->id ) : ICND_DB::reject_upi( (int) $row->id );
			self::shell( 'Done', '<h1>' . ( $ok ? 'Done' : 'Could not update' ) . '</h1><p>DON-' . (int) $row->id . ': ' . esc_html( $ok ? $word . ' recorded.' : 'it may have changed already.' ) . '</p>' );
		}
		// phpcs:enable
		$bm = '' !== (string) $row->bank_match ? 'A matching credit is recorded (' . ( ! empty( $row->bank_src ) ? $row->bank_src : 'unknown channel' ) . '). Check your bank.' : 'No matching bank credit found yet. Check your bank first.';
		$h  = '<h1>' . esc_html( $word ) . '?</h1><p><b>DON-' . (int) $row->id . '</b><br>' . esc_html( self::rs( (int) $row->amount_paise ) ) . '<br>' . esc_html( $row->donor_name ) . '<br>UPI ref: ' . esc_html( '' !== (string) $row->utr ? $row->utr : '-' ) . '</p><p>' . esc_html( $bm ) . '</p><form method="post">' . ICND_Assets::nonce() . '<button class="big' . ( 'c' === $t['action'] ? '' : ' alt' ) . '">' . esc_html( $word ) . '</button></form>';
		self::shell( 'Confirm donation', $h );
	}

	/**
	 * Evidence tier for a match: A = DON number in the row, B = ref + date within 7 days + name, else C.
	 *
	 * @param object $don Donation (id, created_at, donor_name).
	 * @param array  $row Parsed bank row.
	 * @return string
	 */
	public static function tier( $don, $row ) {
		$up = strtoupper( $row['text'] );
		if ( preg_match( '/\bDON-' . (int) $don->id . '\b/', $up ) ) {
			return 'A';
		}
		$ts = '' !== trim( (string) $row['date'] ) ? strtotime( str_replace( '/', '-', $row['date'] ) ) : false;
		if ( $ts && $ts >= strtotime( $don->created_at ) - DAY_IN_SECONDS && $ts <= strtotime( $don->created_at ) + 7 * DAY_IN_SECONDS ) {
			foreach ( preg_split( '/\s+/', strtoupper( (string) $don->donor_name ) ) as $tok ) {
				if ( strlen( $tok ) >= 3 && false !== strpos( $up, $tok ) ) {
					return 'B';
				}
			}
		}
		return 'C';
	}

	/**
	 * May this match confirm by itself? Needs the switch, finished learning, strong evidence,
	 * an owner-uploaded statement channel, no review flag, and an amount under the cap.
	 *
	 * @param object $don    Donation.
	 * @param string $tier   A, B or C.
	 * @param string $source statement, mail or paste.
	 * @param bool   $auth   Legacy argument; raw mail authentication is not trusted.
	 * @return bool
	 */
	public static function can_auto( $don, $tier, $source, $auth ) {
		return in_array( $tier, array( 'A', 'B' ), true ) && self::may_auto_confirm( $don, $source );
	}

	/**
	 * Shared safety gates for every automatic confirmation route.
	 *
	 * @param object $don Donation.
	 * @param string $source Recorded bank-match channel.
	 * @return bool
	 */
	public static function may_auto_confirm( $don, $source ) {
		$o = self::opts();
		return $don && ! empty( $o['auto'] ) && (int) $o['learned'] >= self::LEARN_NEEDED
			&& '' === (string) $don->review_flag && (int) $don->amount_paise <= (int) $o['cap'] * 100
			&& 'statement' === $source;
	}

	/**
	 * Save matches from a statement or mail. Suggests every match, confirms only what can_auto allows.
	 *
	 * @param array[]  $matches id => row (from ICND_Bank::match).
	 * @param object[] $dons    Waiting donations.
	 * @param string   $source  statement, mail or paste.
	 * @param bool     $auth    Mail authenticated.
	 * @return array{matched:int,auto:int}
	 */
	public static function apply_matches( $matches, $dons, $source, $auth = false ) {
		$by = array();
		foreach ( $dons as $d ) {
			$by[ (int) $d->id ] = $d;
		}
		$auto = 0;
		foreach ( $matches as $id => $r ) {
			if ( ! ICND_DB::set_bank_match( $id, $r['hash'], trim( $r['date'] ), $source ) ) {
				continue;
			}
			$d    = self::load( (int) $id );
			$tier = self::tier( $d, $r );
			if ( self::can_auto( $d, $tier, (string) $d->bank_src, $auth ) ) {
				self::$src = 'auto';
				if ( ICND_DB::verify_upi( $id ) ) {
					self::audit( $id, 'auto', 'auto', 'tier ' . $tier . ', ' . $source . ', row ' . $r['hash'] );
					++$auto;
				}
				self::$src = 'manual';
			}
		}
		return array(
			'matched' => count( $matches ),
			'auto'    => $auto,
		);
	}

	/**
	 * Remember credits that matched no donation, so a person can attach them.
	 *
	 * @param array[] $rows    All parsed rows.
	 * @param array   $matches id => row.
	 * @param array   $used    Used hashes.
	 */
	public static function remember_unknown( $rows, $matches, $used ) {
		global $wpdb;
		$hit = array();
		foreach ( $matches as $r ) {
			$hit[ $r['hash'] ] = 1;
		}
		$n = 0;
		foreach ( $rows as $r ) {
			if ( isset( $hit[ $r['hash'] ] ) || in_array( $r['hash'], $used, true ) || $n >= 300 ) {
				continue;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO ' . ICND_DB::table( 'credits' ) . ' (hash, credit_date, amount_paise, info, status, created_at) VALUES (%s, %s, %d, %s, %s, %s)', $r['hash'], substr( $r['date'], 0, 30 ), (int) $r['amounts'][0], substr( $r['text'], 0, 250 ), 'open', current_time( 'mysql' ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL
			++$n;
		}
	}

	/**
	 * Unknown credits list on the Bank statement page.
	 */
	public static function credits_box() {
		global $wpdb;
		$t = ICND_DB::table( 'credits' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( "SELECT * FROM {$t} WHERE status = 'open' ORDER BY id DESC LIMIT 50" );
		?>
		<h2 style="margin-top:2em"><?php echo esc_html__( 'Unknown credits', 'impact-connect-nonprofits-donation' ); ?></h2>
		<p class="description"><?php echo esc_html__( 'Credits in your statements that matched no donation. A donor may have paid without tapping "I have paid". Attach one to a waiting donation (it then shows as a bank match, you still confirm), or dismiss it.', 'impact-connect-nonprofits-donation' ); ?></p>
		<table class="widefat striped"><tbody>
		<?php
		if ( ! $rows ) :
			?>
			<tr><td><?php echo esc_html__( 'None.', 'impact-connect-nonprofits-donation' ); ?></td></tr><?php endif; ?>
		<?php foreach ( $rows as $c ) : ?>
			<tr><td><strong><?php echo esc_html( self::rs( (int) $c->amount_paise ) ); ?></strong><br><small><?php echo esc_html( $c->credit_date ); ?></small></td>
			<td><small><?php echo esc_html( $c->info ); ?></small></td>
			<td><form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:flex;gap:6px;flex-wrap:wrap"><input type="hidden" name="action" value="icnd_credit"><input type="hidden" name="cid" value="<?php echo esc_attr( $c->id ); ?>"><?php wp_nonce_field( 'icnd_credit' ); ?>
				<input type="text" name="don" placeholder="DON-12" style="width:90px"><button class="button" name="do" value="attach"><?php echo esc_html__( 'Attach', 'impact-connect-nonprofits-donation' ); ?></button><button class="button" name="do" value="dismiss"><?php echo esc_html__( 'Dismiss', 'impact-connect-nonprofits-donation' ); ?></button></form>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:flex;gap:6px;flex-wrap:wrap;margin-top:8px"><input type="hidden" name="action" value="icnd_credit"><input type="hidden" name="cid" value="<?php echo esc_attr( $c->id ); ?>"><?php wp_nonce_field( 'icnd_credit' ); ?>
				<input type="text" name="dname" placeholder="<?php echo esc_attr__( 'Donor name', 'impact-connect-nonprofits-donation' ); ?>" required style="width:140px"><input type="email" name="demail" placeholder="<?php echo esc_attr__( 'Donor email', 'impact-connect-nonprofits-donation' ); ?>" required style="width:170px"><button class="button button-primary" name="do" value="create"><?php echo esc_html__( 'Create donation from this', 'impact-connect-nonprofits-donation' ); ?></button></form></td></tr>
		<?php endforeach; ?>
		</tbody></table>
		<?php
	}

	/**
	 * Attach or dismiss an unknown credit.
	 */
	public static function credit_action() {
		global $wpdb;
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'impact-connect-nonprofits-donation' ), 403 );
		}
		check_admin_referer( 'icnd_credit' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		$cid = isset( $_POST['cid'] ) ? absint( $_POST['cid'] ) : 0;
		$do  = isset( $_POST['do'] ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : '';
		$don = isset( $_POST['don'] ) ? absint( preg_replace( '/\D/', '', sanitize_text_field( wp_unslash( $_POST['don'] ) ) ) ) : 0;
		// phpcs:enable
		$t = ICND_DB::table( 'credits' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$c = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE id = %d AND status = 'open'", $cid ) );
		if ( $c && 'dismiss' === $do ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->update( $t, array( 'status' => 'dismissed' ), array( 'id' => $cid ) );
		} elseif ( $c && 'attach' === $do && $don ) {
			$d = ICND_DB::get_donation( $don );
			if ( $d && 'pending' === $d->status && (int) $d->amount_paise === (int) $c->amount_paise && ! in_array( $c->hash, ICND_DB::used_bank_hashes(), true ) ) {
				if ( ! ICND_DB::set_bank_match( $don, $c->hash, $c->credit_date, 'attached' ) ) {
					wp_safe_redirect( admin_url( 'admin.php?page=icnd-bank' ) );
					exit;
				}
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->update(
					$t,
					array(
						'status'      => 'attached',
						'donation_id' => $don,
					),
					array( 'id' => $cid )
				);
				self::audit( $don, 'attached', self::actor(), 'credit ' . $c->hash );
			}
		}
		if ( $c && 'create' === $do && ! in_array( $c->hash, ICND_DB::used_bank_hashes(), true ) ) {
			// phpcs:disable WordPress.Security.NonceVerification.Missing
			$r = ICND_Record::create(
				array(
					'name'         => isset( $_POST['dname'] ) ? sanitize_text_field( wp_unslash( $_POST['dname'] ) ) : '',
					'email'        => isset( $_POST['demail'] ) ? sanitize_email( wp_unslash( $_POST['demail'] ) ) : '',
					'phone'        => '',
					'amount_paise' => (int) $c->amount_paise,
					'utr'          => '',
					'campaign'     => '',
					'note'         => 'from unknown bank credit ' . $c->hash,
					'bank_match'   => $c->hash,
					'bank_date'    => $c->credit_date,
				)
			);
			// phpcs:enable
			if ( is_int( $r ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->update(
					$t,
					array(
						'status'      => 'attached',
						'donation_id' => $r,
					),
					array( 'id' => $cid )
				);
				wp_safe_redirect( admin_url( 'admin.php?page=icnd-record&res=ok&id=' . $r ) );
				exit;
			}
		}
		wp_safe_redirect( admin_url( 'admin.php?page=icnd-bank' ) );
		exit;
	}

	/**
	 * Menu.
	 */
	public static function menu() {
		add_submenu_page( 'icnd', __( 'Confirmation', 'impact-connect-nonprofits-donation' ), __( 'Confirmation', 'impact-connect-nonprofits-donation' ), 'manage_options', 'icnd-flow', array( __CLASS__, 'page' ) );
	}

	/**
	 * Confirmation settings.
	 */
	public static function page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$o = self::opts();
		?>
		<div class="wrap">
			<h1><?php echo esc_html__( 'Confirmation', 'impact-connect-nonprofits-donation' ); ?></h1>
			<p class="description"><?php echo esc_html__( 'You can review and tap Confirm, including through the owner action link in an alert email. Bank-email matches are suggestions for your manual review, not automatic confirmation. Only owner-uploaded bank statements can use automatic confirming, when it is enabled and the existing checks pass. Anything unclear stays for you.', 'impact-connect-nonprofits-donation' ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="icnd_flow_save"><?php wp_nonce_field( 'icnd_flow_save' ); ?>
				<table class="form-table" role="presentation">
					<tr><th><?php echo esc_html__( 'Links in the alert mail', 'impact-connect-nonprofits-donation' ); ?></th><td>
						<label><input type="checkbox" name="onetap" value="1" <?php checked( ! empty( $o['onetap'] ) ); ?>> <?php echo esc_html__( 'One-tap: the link works without logging in (up to the amount below). Anyone who gets that mail can use it, so keep this off unless your mailbox is private.', 'impact-connect-nonprofits-donation' ); ?></label><br>
						<span class="description"><?php echo esc_html__( 'Off (default): the link asks you to log in first if your phone is not already logged in. Links work once and expire after 3 days. Opening a link never confirms by itself.', 'impact-connect-nonprofits-donation' ); ?></span></td></tr>
					<tr><th><?php echo esc_html__( 'Automatic confirming', 'impact-connect-nonprofits-donation' ); ?></th><td>
						<label><input type="checkbox" name="auto" value="1" <?php checked( ! empty( $o['auto'] ) ); ?>> <?php echo esc_html__( 'Confirm by itself when an owner-uploaded bank statement row matches exactly: the DON number, or UPI reference with matching date and donor name, plus the same amount.', 'impact-connect-nonprofits-donation' ); ?></label><br>
						<span class="description"><?php echo esc_html( sprintf( /* translators: 1: learned 2: needed */ __( 'It starts after you have confirmed %2$d bank-matched donations yourself, so you see it being right first. Progress: %1$d of %2$d.', 'impact-connect-nonprofits-donation' ), (int) $o['learned'], self::LEARN_NEEDED ) ); ?></span><br>
						<?php echo esc_html__( 'Only for amounts up to Rs', 'impact-connect-nonprofits-donation' ); ?> <input type="number" name="cap" min="1" style="width:100px" value="<?php echo esc_attr( $o['cap'] ); ?>"><br>
						<label><input type="checkbox" name="auto_80g" value="1" <?php checked( ! empty( $o['auto_80g'] ) ); ?>> <?php echo esc_html__( 'Also send the 80G receipt automatically after an automatic confirm (24 hours later). Leave off until your CA confirms the instant-receipt rule. Otherwise these wait in "80G receipts waiting".', 'impact-connect-nonprofits-donation' ); ?></label>
						<br><span class="description"><?php echo esc_html__( 'A donation you reverse after an automatic confirm switches automatic confirming off. Text pasted into the Bank statement page never confirms by itself.', 'impact-connect-nonprofits-donation' ); ?></span></td></tr>
					<tr><th><?php echo esc_html__( 'Second person for reminders', 'impact-connect-nonprofits-donation' ); ?></th><td><input type="email" name="email2" class="regular-text" value="<?php echo esc_attr( $o['email2'] ); ?>"><br><span class="description"><?php echo esc_html__( 'Optional. Also gets the daily mail about donations still waiting.', 'impact-connect-nonprofits-donation' ); ?></span></td></tr>
				</table>
				<?php
				$b = wp_parse_args(
					get_option( 'icnd_bank_xfer', array() ),
					array(
						'mode'   => 'off',
						'name'   => '',
						'no'     => '',
						'ifsc'   => '',
						'bank'   => '',
						'branch' => '',
					)
				);
				?>
				<h2><?php echo esc_html__( 'Bank transfer (NEFT / IMPS)', 'impact-connect-nonprofits-donation' ); ?></h2>
				<p class="description"><?php echo esc_html__( 'For when UPI is down, or as an extra choice. Donors see these details with their DON number to put in the transfer remarks. As with UPI donations, you review bank-email matches and confirm manually. Automatic confirmation applies only to owner-uploaded statements when enabled and all checks pass.', 'impact-connect-nonprofits-donation' ); ?></p>
				<table class="form-table" role="presentation">
					<tr><th><?php echo esc_html__( 'Show bank transfer', 'impact-connect-nonprofits-donation' ); ?></th><td><select name="bx_mode">
						<option value="off" <?php selected( $b['mode'], 'off' ); ?>><?php echo esc_html__( 'Off', 'impact-connect-nonprofits-donation' ); ?></option>
						<option value="extra" <?php selected( $b['mode'], 'extra' ); ?>><?php echo esc_html__( 'Next to UPI (extra choice)', 'impact-connect-nonprofits-donation' ); ?></option>
						<option value="only" <?php selected( $b['mode'], 'only' ); ?>><?php echo esc_html__( 'Only bank transfer (UPI paused)', 'impact-connect-nonprofits-donation' ); ?></option>
					</select></td></tr>
					<tr><th><?php echo esc_html__( 'Account name', 'impact-connect-nonprofits-donation' ); ?></th><td><input name="bx_name" class="regular-text" value="<?php echo esc_attr( $b['name'] ); ?>"></td></tr>
					<tr><th><?php echo esc_html__( 'Account number', 'impact-connect-nonprofits-donation' ); ?></th><td><input name="bx_no" class="regular-text" inputmode="numeric" value="<?php echo esc_attr( $b['no'] ); ?>"></td></tr>
					<tr><th>IFSC</th><td><input name="bx_ifsc" class="regular-text" value="<?php echo esc_attr( $b['ifsc'] ); ?>" placeholder="HDFC0001234"></td></tr>
					<tr><th><?php echo esc_html__( 'Bank and branch', 'impact-connect-nonprofits-donation' ); ?></th><td><input name="bx_bank" class="regular-text" value="<?php echo esc_attr( $b['bank'] ); ?>" placeholder="HDFC Bank">  <input name="bx_branch" class="regular-text" value="<?php echo esc_attr( $b['branch'] ); ?>"></td></tr>
				</table>
				<p><button class="button button-primary"><?php echo esc_html__( 'Save', 'impact-connect-nonprofits-donation' ); ?></button></p>
			</form>
			<p class="description"><?php echo esc_html( sprintf( /* translators: %s: url */ __( 'Donor page to check a donation: %s', 'impact-connect-nonprofits-donation' ), add_query_arg( 'icnd_find', '1', home_url( '/' ) ) ) ); ?></p>
		</div>
		<?php
	}

	/**
	 * Save settings.
	 */
	public static function save() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'impact-connect-nonprofits-donation' ), 403 );
		}
		check_admin_referer( 'icnd_flow_save' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		self::put(
			array(
				'onetap'   => empty( $_POST['onetap'] ) ? 0 : 1,
				'auto'     => empty( $_POST['auto'] ) ? 0 : 1,
				'auto_80g' => empty( $_POST['auto_80g'] ) ? 0 : 1,
				'cap'      => isset( $_POST['cap'] ) ? max( 1, absint( $_POST['cap'] ) ) : 10000,
				'email2'   => isset( $_POST['email2'] ) && is_email( wp_unslash( $_POST['email2'] ) ) ? sanitize_email( wp_unslash( $_POST['email2'] ) ) : '',
			)
		);
		$ifsc = isset( $_POST['bx_ifsc'] ) ? strtoupper( preg_replace( '/\s+/', '', sanitize_text_field( wp_unslash( $_POST['bx_ifsc'] ) ) ) ) : '';
		$no   = isset( $_POST['bx_no'] ) ? preg_replace( '/\D/', '', sanitize_text_field( wp_unslash( $_POST['bx_no'] ) ) ) : '';
		$mode = isset( $_POST['bx_mode'] ) ? sanitize_key( wp_unslash( $_POST['bx_mode'] ) ) : 'off';
		update_option(
			'icnd_bank_xfer',
			array(
				'mode'   => in_array( $mode, array( 'off', 'extra', 'only' ), true ) ? $mode : 'off',
				'name'   => isset( $_POST['bx_name'] ) ? sanitize_text_field( wp_unslash( $_POST['bx_name'] ) ) : '',
				'no'     => $no,
				'ifsc'   => $ifsc,
				'bank'   => isset( $_POST['bx_bank'] ) ? sanitize_text_field( wp_unslash( $_POST['bx_bank'] ) ) : '',
				'branch' => isset( $_POST['bx_branch'] ) ? sanitize_text_field( wp_unslash( $_POST['bx_branch'] ) ) : '',
			),
			false
		);
		// phpcs:enable
		wp_safe_redirect( admin_url( 'admin.php?page=icnd-flow&saved=1' ) );
		exit;
	}
}
