<?php
/**
 * Admin screens: settings, donations, donors, CSV export.
 *
 * @package Nonprofit_Donations
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Admin UI.
 */
class ICND_Admin {

	/**
	 * Hook in.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_icnd_save', array( __CLASS__, 'save' ) );
		add_action( 'admin_notices', array( __CLASS__, 'privacy_notice' ) );
		add_action( 'admin_post_icnd_create_privacy', array( __CLASS__, 'create_privacy' ) );
		add_action( 'admin_post_icnd_verify', array( __CLASS__, 'do_verify' ) );
		add_action( 'admin_post_icnd_export', array( __CLASS__, 'export' ) );
		add_action( 'admin_post_icnd_export_donor_year', array( __CLASS__, 'export_donor_year' ) );
		add_action( 'admin_post_icnd_clearref', array( __CLASS__, 'clear_ref' ) );
	}

	/**
	 * Menu.
	 */
	public static function menu() {
		add_menu_page( __( 'Donations', 'impact-connect-nonprofits-donation' ), __( 'Donations', 'impact-connect-nonprofits-donation' ), 'manage_options', 'icnd', array( __CLASS__, 'page_donations' ), 'dashicons-heart', 58 );
		add_submenu_page( 'icnd', __( 'Donations', 'impact-connect-nonprofits-donation' ), __( 'Donations', 'impact-connect-nonprofits-donation' ), 'manage_options', 'icnd', array( __CLASS__, 'page_donations' ) );
		$bubble = ICND_Alerts::claimed_count();
		add_submenu_page( 'icnd', __( 'Verify UPI', 'impact-connect-nonprofits-donation' ), __( 'Verify UPI', 'impact-connect-nonprofits-donation' ) . ( $bubble ? ' <span class="awaiting-mod">' . (int) $bubble . '</span>' : '' ), 'manage_options', 'icnd-verify', array( __CLASS__, 'page_verify' ) );
		add_submenu_page( 'icnd', __( 'Donors', 'impact-connect-nonprofits-donation' ), __( 'Donors', 'impact-connect-nonprofits-donation' ), 'manage_options', 'icnd-donors', array( __CLASS__, 'page_donors' ) );
		add_submenu_page( 'icnd', __( 'Settings', 'impact-connect-nonprofits-donation' ), __( 'Settings', 'impact-connect-nonprofits-donation' ), 'manage_options', 'icnd-settings', array( __CLASS__, 'page_settings' ) );
	}

	/**
	 * Format paise as rupees.
	 *
	 * @param int $paise Amount.
	 * @return string
	 */
	private static function rs( $paise ) {
		return 'Rs ' . number_format_i18n( $paise / 100, 2 );
	}

	/**
	 * Prefix cells that spreadsheets would run as formulas.
	 *
	 * @param string $v Cell.
	 * @return string
	 */
	public static function csv_safe( $v ) {
		$v = (string) $v;
		if ( '' !== $v && in_array( $v[0], array( '=', '+', '-', '@', "\t", "\r" ), true ) ) {
			return "'" . $v;
		}
		return $v;
	}

	/**
	 * Current filters from the query string.
	 *
	 * @return array
	 */
	private static function filters() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$status = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : '';
		$fy     = isset( $_GET['fy'] ) ? sanitize_text_field( wp_unslash( $_GET['fy'] ) ) : '';
		// phpcs:enable
		return array(
			'status' => in_array( $status, array( 'created', 'pending', 'paid', 'failed', 'cancelled' ), true ) ? $status : '',
			'fy'     => preg_match( '/^\d{4}-\d{2}$/', $fy ) ? $fy : '',
		);
	}

	/**
	 * Donations list.
	 */
	public static function page_donations() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$f    = self::filters();
		$rows = ICND_DB::list_donations( array_merge( $f, array( 'limit' => 200 ) ) );
		$fys  = ICND_DB::totals_by_fy();
		$exp  = wp_nonce_url( add_query_arg( array_merge( array( 'action' => 'icnd_export' ), $f ), admin_url( 'admin-post.php' ) ), 'icnd_export' );
		?>
		<div class="wrap">
			<h1><?php echo esc_html__( 'Donations', 'impact-connect-nonprofits-donation' ); ?></h1>
			<?php if ( $fys ) : ?>
				<p>
					<?php foreach ( $fys as $r ) : ?>
						<strong><?php echo esc_html( $r->fy ); ?>:</strong> <?php echo esc_html( self::rs( (int) $r->total ) ); ?> (<?php echo esc_html( (int) $r->cnt ); ?>) &nbsp;
					<?php endforeach; ?>
				</p>
			<?php endif; ?>
			<form method="get">
				<input type="hidden" name="page" value="icnd">
				<select name="status">
					<option value=""><?php echo esc_html__( 'All statuses', 'impact-connect-nonprofits-donation' ); ?></option>
					<?php foreach ( array( 'paid', 'pending', 'created', 'failed', 'cancelled' ) as $s ) : ?>
						<option value="<?php echo esc_attr( $s ); ?>" <?php selected( $f['status'], $s ); ?>><?php echo esc_html( $s ); ?></option>
					<?php endforeach; ?>
				</select>
				<input type="text" name="fy" value="<?php echo esc_attr( $f['fy'] ); ?>" placeholder="2026-27" size="8">
				<button class="button"><?php echo esc_html__( 'Filter', 'impact-connect-nonprofits-donation' ); ?></button>
				<a class="button" href="<?php echo esc_url( $exp ); ?>"><?php echo esc_html__( 'Export CSV', 'impact-connect-nonprofits-donation' ); ?></a>
				<?php
				$fy_now = ICND_DB::fy_for( current_time( 'mysql' ) );
				$fy_url = wp_nonce_url( add_query_arg( array( 'action' => 'icnd_export_donor_year', 'fy' => $fy_now ), admin_url( 'admin-post.php' ) ), 'icnd_export_donor_year' );
				?>
				<a class="button" href="<?php echo esc_url( $fy_url ); ?>"><?php echo esc_html__( 'Yearly statement per donor (this FY)', 'impact-connect-nonprofits-donation' ); ?></a>
			</form>
			<table class="widefat striped" style="margin-top:1em">
				<thead><tr>
					<th>#</th><th><?php echo esc_html__( 'Date', 'impact-connect-nonprofits-donation' ); ?></th><th><?php echo esc_html__( 'Donor', 'impact-connect-nonprofits-donation' ); ?></th><th><?php echo esc_html__( 'Amount', 'impact-connect-nonprofits-donation' ); ?></th><th><?php echo esc_html__( 'Status', 'impact-connect-nonprofits-donation' ); ?></th><th><?php echo esc_html__( 'Mode', 'impact-connect-nonprofits-donation' ); ?></th><th>80G</th><th><?php echo esc_html__( 'Use wish', 'impact-connect-nonprofits-donation' ); ?></th><th><?php echo esc_html__( 'Payment ID', 'impact-connect-nonprofits-donation' ); ?></th>
				</tr></thead>
				<tbody>
				<?php if ( ! $rows ) : ?>
					<tr><td colspan="9"><?php echo esc_html__( 'No donations yet.', 'impact-connect-nonprofits-donation' ); ?></td></tr>
				<?php endif; ?>
				<?php foreach ( $rows as $r ) : ?>
					<tr>
						<td><?php echo esc_html( $r->id ); ?></td>
						<td><?php echo esc_html( $r->created_at ); ?></td>
						<td><?php echo esc_html( $r->donor_name ); ?><br><small><?php echo esc_html( $r->donor_email ); ?></small></td>
						<td><?php echo esc_html( self::rs( (int) $r->amount_paise ) ); ?></td>
						<td><?php echo esc_html( $r->status ); ?></td>
						<td><?php echo esc_html( $r->mode ); ?></td>
						<td><?php echo $r->want_80g ? esc_html__( 'Yes', 'impact-connect-nonprofits-donation' ) : '-'; ?></td>
						<td><?php echo '' !== (string) $r->use_pref ? esc_html( $r->use_pref ) : '-'; ?></td>
						<td><?php echo esc_html( $r->rz_payment_id ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	/**
	 * Pending UPI donations: the heart of UPI mode. Match against the bank statement, confirm in one tap.
	 */
	public static function page_verify() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$q     = isset( $_GET['q'] ) ? trim( sanitize_text_field( wp_unslash( $_GET['q'] ) ) ) : '';
		$only  = isset( $_GET['claimed'] );
		$bankf = isset( $_GET['bank'] );
		$done  = isset( $_GET['done'] ) ? absint( $_GET['done'] ) : 0;
		// phpcs:enable
		$rows = ICND_DB::list_donations(
			array(
				'status' => 'pending',
				'limit'  => 500,
			)
		);
		$now  = (int) current_time( 'timestamp' ); // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp
		$sum  = 0;
		$show = array();
		foreach ( $rows as $r ) {
			if ( 'upi' !== $r->mode ) {
				continue;
			}
			$sum += (int) $r->amount_paise;
			if ( $only && ! $r->donor_claimed ) {
				continue;
			}
			if ( $bankf && '' === (string) $r->bank_match ) {
				continue;
			}
			if ( '' !== $q ) {
				$hay = strtolower( 'DON-' . $r->id . ' ' . $r->donor_name . ' ' . $r->donor_email . ' ' . $r->utr . ' ' . ( $r->amount_paise / 100 ) );
				if ( false === strpos( $hay, strtolower( $q ) ) ) {
					continue;
				}
			}
			$show[] = $r;
		}
		$act = admin_url( 'admin-post.php' );
		?>
		<div class="wrap">
			<h1><?php echo esc_html__( 'Verify UPI donations', 'impact-connect-nonprofits-donation' ); ?></h1>
			<?php if ( $done ) : ?>
				<div class="notice notice-success is-dismissible"><p>
					<?php
					/* translators: %d: number of donations */
					echo esc_html( sprintf( _n( '%d donation updated.', '%d donations updated.', $done, 'impact-connect-nonprofits-donation' ), $done ) );
					?>
				</p></div>
			<?php endif; ?>
			<p>
				<?php
				/* translators: 1: count, 2: total amount */
				echo esc_html( sprintf( __( '%1$d waiting, %2$s in total.', 'impact-connect-nonprofits-donation' ), count( $rows ), self::rs( $sum ) ) );
				?>
			</p>
			<p class="description"><?php echo esc_html__( 'Open your bank statement. Each donation carries a reference like DON-12 in the payment note. If a credit with the same amount is there, tap Confirm. Receipts follow confirmation and the receipt checks. Automatic confirmation is off by default. Donors do not need to do anything after paying, so some entries may be people who never paid. Leave those or mark them Not received.', 'impact-connect-nonprofits-donation' ); ?></p>
			<form method="get" style="margin:1em 0">
				<input type="hidden" name="page" value="icnd-verify">
				<input type="search" name="q" value="<?php echo esc_attr( $q ); ?>" placeholder="<?php echo esc_attr__( 'Search DON-12, name, amount, UTR', 'impact-connect-nonprofits-donation' ); ?>">
				<label><input type="checkbox" name="claimed" value="1" <?php checked( $only ); ?>> <?php echo esc_html__( 'Only donors who tapped "I have paid"', 'impact-connect-nonprofits-donation' ); ?></label>
				<button class="button"><?php echo esc_html__( 'Filter', 'impact-connect-nonprofits-donation' ); ?></button>
			</form>
			<form method="post" action="<?php echo esc_url( $act ); ?>">
				<input type="hidden" name="action" value="icnd_verify">
				<?php wp_nonce_field( 'icnd_verify' ); ?>
				<p>
					<button class="button button-primary" name="do" value="confirm"><?php echo esc_html__( 'Confirm selected', 'impact-connect-nonprofits-donation' ); ?></button>
					<button class="button" name="do" value="reject"><?php echo esc_html__( 'Mark selected not received', 'impact-connect-nonprofits-donation' ); ?></button>
					<button class="button" name="do" value="confirm_bank"><?php echo esc_html__( 'Confirm all bank-matched', 'impact-connect-nonprofits-donation' ); ?></button>
					<a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=icnd-bank' ) ); ?>"><?php echo esc_html__( 'Upload bank statement', 'impact-connect-nonprofits-donation' ); ?></a>
				</p>
				<table class="widefat striped">
					<thead><tr>
						<td class="check-column"><input type="checkbox" onclick="document.querySelectorAll('.icnd-sel').forEach(function(c){c.checked=this.checked}.bind(this))"></td>
						<th><?php echo esc_html__( 'Ref', 'impact-connect-nonprofits-donation' ); ?></th><th><?php echo esc_html__( 'Amount', 'impact-connect-nonprofits-donation' ); ?></th><th><?php echo esc_html__( 'Donor', 'impact-connect-nonprofits-donation' ); ?></th><th><?php echo esc_html__( 'When', 'impact-connect-nonprofits-donation' ); ?></th><th><?php echo esc_html__( 'Donor says', 'impact-connect-nonprofits-donation' ); ?></th><th>UTR</th>
					</tr></thead>
					<tbody>
					<?php if ( ! $show ) : ?>
						<tr><td colspan="7"><?php echo esc_html__( 'Nothing waiting for verification.', 'impact-connect-nonprofits-donation' ); ?></td></tr>
					<?php endif; ?>
					<?php
					foreach ( $show as $r ) :
						$age = $now - (int) strtotime( $r->created_at ); // phpcs:ignore WordPress.DateTime.RestrictedFunctions
						?>
						<tr>
							<th scope="row" class="check-column"><input class="icnd-sel" type="checkbox" name="ids[]" value="<?php echo esc_attr( $r->id ); ?>"></th>
							<td><strong>DON-<?php echo esc_html( $r->id ); ?></strong><br><button class="button button-primary" style="margin-top:6px" name="one" value="<?php echo esc_attr( $r->id ); ?>:confirm"><?php echo esc_html__( 'Confirm', 'impact-connect-nonprofits-donation' ); ?></button><br><button style="margin-top:4px" class="button" name="one" value="<?php echo esc_attr( $r->id ); ?>:reject"><?php echo esc_html__( 'Not received', 'impact-connect-nonprofits-donation' ); ?></button></td>
							<td><strong><?php echo esc_html( self::rs( (int) $r->amount_paise ) ); ?></strong></td>
							<td><?php echo esc_html( $r->donor_name ); ?><br><small><?php echo esc_html( $r->donor_email ); ?><?php echo $r->donor_phone ? ' / ' . esc_html( $r->donor_phone ) : ''; ?><?php echo ( $r->donor_city || $r->donor_state ) ? '<br>' . esc_html( trim( $r->donor_city . ', ' . $r->donor_state . ( $r->donor_pincode ? ' ' . $r->donor_pincode : '' ), ', ' ) ) : ''; ?></small></td>
							<td><?php echo esc_html( $r->created_at ); ?><br><small>
								<?php
								/* translators: %s: time span like "2 hours" */
								echo esc_html( sprintf( __( '%s ago', 'impact-connect-nonprofits-donation' ), human_time_diff( $now - max( 0, $age ), $now ) ) );
								?>
								<?php echo $age > ICND_Alerts::STALE_DAYS * DAY_IN_SECONDS ? ' <strong style="color:#b32d2e">' . esc_html__( 'Over 3 days', 'impact-connect-nonprofits-donation' ) . '</strong>' : ''; ?>
							</small></td>
							<td><?php echo $r->donor_claimed ? '<span style="color:#15803d">' . esc_html__( 'I have paid', 'impact-connect-nonprofits-donation' ) . '</span>' : '<span style="color:#6b7280">' . esc_html__( 'no action', 'impact-connect-nonprofits-donation' ) . '</span>'; ?>
								<?php
								if ( ! empty( $r->status_token ) ) :
									?>
									<br><input type="text" readonly onclick="this.select()" style="width:100%;max-width:180px;font-size:11px" aria-label="<?php echo esc_attr__( 'Donor status link', 'impact-connect-nonprofits-donation' ); ?>" value="<?php echo esc_attr( ICND_Flow::status_url( $r ) ); ?>"><?php endif; ?></td>
							<td><code><?php echo esc_html( $r->utr ); ?></code>
								<?php
								if ( '' !== (string) $r->utr ) :
									?>
									<br><a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=icnd_clearref&id=' . (int) $r->id ), 'icnd_clearref' ) ); ?>" onclick="return confirm('Remove this reference from the donation? The donation stays.')" style="font-size:12px"><?php echo esc_html__( 'Clear reference', 'impact-connect-nonprofits-donation' ); ?></a><?php endif; ?>
								<?php if ( '' !== (string) $r->bank_match ) : ?>
									<br><span style="color:#15803d;font-weight:600"><?php echo esc_html__( 'Bank credit match', 'impact-connect-nonprofits-donation' ); ?></span>
								<?php endif; ?>
								<br><small><?php echo esc_html( 'Match channel: ' . ( ! empty( $r->bank_src ) ? $r->bank_src : 'unknown' ) ); ?></small>
								<?php if ( 'credit_conflict' === $r->review_flag ) : ?>
								<strong><?php echo esc_html__( 'Conflicting bank credit. Check your bank before confirming.', 'impact-connect-nonprofits-donation' ); ?></strong>
								<?php elseif ( 'dup_ref' === $r->review_flag ) : ?>
									<br><span style="color:#b32d2e;font-weight:600"><?php echo esc_html__( 'Review: this reference was used on another donation', 'impact-connect-nonprofits-donation' ); ?></span>
								<?php elseif ( 'unclear_ref' === $r->review_flag ) : ?>
									<br><span style="color:#b32d2e;font-weight:600"><?php echo esc_html__( 'Review: reference unclear', 'impact-connect-nonprofits-donation' ); ?></span>
								<?php endif; ?>
							</td>

						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			</form>
			<?php ICND_Flow::verify_extras(); ?>
		</div>
		<?php
	}

	/**
	 * Handle bulk confirm or reject.
	 */
	public static function do_verify() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'impact-connect-nonprofits-donation' ), 403 );
		}
		check_admin_referer( 'icnd_verify' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		$do  = isset( $_POST['do'] ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : '';
		$ids = isset( $_POST['ids'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['ids'] ) ) : array();
		// phpcs:enable
		$one = isset( $_POST['one'] ) ? sanitize_text_field( wp_unslash( $_POST['one'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( preg_match( '/^(\d+):(confirm|reject)$/', $one, $m ) ) {
			$ids = array( (int) $m[1] );
			$do  = $m[2];
		}
		if ( 'confirm_bank' === $do ) {
			// Only donations a statement matched, and never ones flagged for review.
			$ids = array();
			foreach ( ICND_DB::list_donations(
				array(
					'status' => 'pending',
					'limit'  => 500,
				)
			) as $r ) {
				if ( 'upi' === $r->mode && '' !== (string) $r->bank_match && '' === (string) $r->review_flag ) {
					$ids[] = (int) $r->id;
				}
			}
			$do = 'confirm';
		}
		$n = 0;
		foreach ( array_unique( $ids ) as $id ) {
			if ( 'confirm' === $do && ICND_DB::verify_upi( $id ) ) {
				++$n;
			} elseif ( 'reject' === $do && ICND_DB::reject_upi( $id ) ) {
				++$n;
			}
		}
		wp_safe_redirect( admin_url( 'admin.php?page=icnd-verify&done=' . $n ) );
		exit;
	}

	/**
	 * Donors summary.
	 */
	public static function page_donors() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$rows = ICND_DB::donor_summary();
		?>
		<div class="wrap">
			<h1><?php echo esc_html__( 'Donors', 'impact-connect-nonprofits-donation' ); ?></h1>
			<?php echo ICND_Assets::css( '.icnd-st td::before{content:none}@media(max-width:600px){.icnd-scroll{overflow:visible;background:transparent;border:0}.icnd-scroll table{min-width:0!important}.icnd-st thead{display:none}.icnd-st,.icnd-st tbody,.icnd-st tr,.icnd-st td{display:block;width:auto}.icnd-st tr{background:#fff;border:1px solid #dcdcde;border-radius:10px;margin:0 0 10px;padding:6px 12px}.icnd-st td{display:flex;justify-content:space-between;gap:12px;padding:6px 0!important;border:0!important;text-align:right;word-break:break-word}.icnd-st td::before{content:attr(data-label);font-weight:600;text-align:left;color:#50575e}}' ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
			<table class="widefat striped icnd-st">
				<thead><tr><th><?php echo esc_html__( 'Name', 'impact-connect-nonprofits-donation' ); ?></th><th><?php echo esc_html__( 'Email', 'impact-connect-nonprofits-donation' ); ?></th><th><?php echo esc_html__( 'Phone', 'impact-connect-nonprofits-donation' ); ?></th><th><?php echo esc_html__( 'Donations', 'impact-connect-nonprofits-donation' ); ?></th><th><?php echo esc_html__( 'Total', 'impact-connect-nonprofits-donation' ); ?></th></tr></thead>
				<tbody>
				<?php if ( ! $rows ) : ?>
					<tr><td colspan="5"><?php echo esc_html__( 'No donors yet.', 'impact-connect-nonprofits-donation' ); ?></td></tr>
				<?php endif; ?>
				<?php foreach ( $rows as $r ) : ?>
					<tr>
						<td data-label="Name"><?php echo esc_html( $r->name ); ?></td>
						<td data-label="Email"><?php echo esc_html( $r->email ); ?></td>
						<td data-label="Phone"><?php echo esc_html( $r->phone ); ?></td>
						<td data-label="Donations"><?php echo esc_html( (int) $r->gifts ); ?></td>
						<td data-label="Total"><?php echo esc_html( self::rs( (int) $r->total ) ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	/**
	 * Settings page.
	 */
	public static function page_settings() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$s = ICND_Settings::all();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$saved = isset( $_GET['saved'] );
		?>
		<div class="wrap">
			<h1><?php echo esc_html__( 'Donation settings', 'impact-connect-nonprofits-donation' ); ?></h1>
			<?php if ( $saved ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php echo esc_html__( 'Settings saved.', 'impact-connect-nonprofits-donation' ); ?></p></div>
			<?php endif; ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="icnd_save">
				<?php wp_nonce_field( 'icnd_save' ); ?>
				<table class="form-table" role="presentation">
					<tr><th><label for="icnd_mail"><?php echo esc_html__( 'Contact email for notices', 'impact-connect-nonprofits-donation' ); ?></label></th><td><input id="icnd_mail" type="email" class="regular-text" name="notify_email" value="<?php echo esc_attr( $s['notify_email'] ); ?>" placeholder="<?php echo esc_attr( get_option( 'admin_email' ) ); ?>"><p class="description"><?php echo esc_html__( 'We send registration check results and expiry notices here.', 'impact-connect-nonprofits-donation' ); ?></p></td></tr>
					<tr><th><label for="icnd_org"><?php echo esc_html__( 'Organisation name', 'impact-connect-nonprofits-donation' ); ?></label></th><td><input id="icnd_org" class="regular-text" name="org_name" value="<?php echo esc_attr( $s['org_name'] ); ?>"></td></tr>
					<tr><th><?php echo esc_html__( 'Organisation logo (optional)', 'impact-connect-nonprofits-donation' ); ?></th><td>
						<?php
						wp_enqueue_media();
						$lg = ICND_Settings::logo();
						?>
						<input type="hidden" id="icnd_logo_id" name="org_logo_id" value="<?php echo (int) $s['org_logo_id']; ?>">
						<img id="icnd_logo_img" src="<?php echo $lg ? esc_url( $lg['url'] ) : ''; ?>" alt="" style="max-height:64px;max-width:200px;display:<?php echo $lg ? 'block' : 'none'; ?>;margin-bottom:8px;border:1px solid #dcdcde;border-radius:6px;padding:6px;background:#fff">
						<button type="button" class="button" id="icnd_logo_pick"><?php echo esc_html__( 'Choose logo', 'impact-connect-nonprofits-donation' ); ?></button>
						<button type="button" class="button-link" id="icnd_logo_clear" style="margin-left:10px"><?php echo esc_html__( 'Remove', 'impact-connect-nonprofits-donation' ); ?></button>
						<p class="description"><?php echo esc_html__( 'Set your name, logo and colour here once. The certificate of appreciation and the 80G receipt follow them automatically. Use a square or wide PNG or JPG.', 'impact-connect-nonprofits-donation' ); ?></p>
						<?php echo ICND_Assets::js( '(function(){var p=document.getElementById("icnd_logo_pick"),c=document.getElementById("icnd_logo_clear"),i=document.getElementById("icnd_logo_id"),m=document.getElementById("icnd_logo_img");if(!p)return;p.addEventListener("click",function(){if(!window.wp||!wp.media){return}var f=wp.media({title:"Organisation logo",button:{text:"Use this logo"},library:{type:"image"},multiple:false});f.on("select",function(){var a=f.state().get("selection").first().toJSON();i.value=a.id;m.src=a.url;m.style.display="block"});f.open()});c.addEventListener("click",function(){i.value=0;m.style.display="none"})})();' ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
					</td></tr>
					<tr><th><label for="icnd_vpa"><?php echo esc_html__( 'UPI ID (VPA)', 'impact-connect-nonprofits-donation' ); ?></label></th><td><input id="icnd_vpa" class="regular-text" name="upi_vpa" value="<?php echo esc_attr( $s['upi_vpa'] ); ?>" placeholder="yourngo@bank" autocomplete="off">
						<p class="description"><?php echo esc_html__( 'Your NGO bank account UPI ID. Donors pay it directly, no fees. You confirm each donation against your bank statement.', 'impact-connect-nonprofits-donation' ); ?></p></td></tr>
					<tr><th><label for="icnd_upn"><?php echo esc_html__( 'Name shown in UPI app', 'impact-connect-nonprofits-donation' ); ?></label></th><td><input id="icnd_upn" class="regular-text" name="upi_name" value="<?php echo esc_attr( $s['upi_name'] ); ?>"></td></tr>
					<tr><th><?php echo esc_html__( '80G receipts', 'impact-connect-nonprofits-donation' ); ?></th><td><label><input type="checkbox" name="is_80g" value="1" <?php checked( $s['is_80g'], 1 ); ?>> <?php echo esc_html__( 'We hold 80G registration; offer donors an 80G receipt option (asks for PAN).', 'impact-connect-nonprofits-donation' ); ?></label></td></tr>
					<tr><th><label for="icnd_amt"><?php echo esc_html__( 'Preset amounts (Rs)', 'impact-connect-nonprofits-donation' ); ?></label></th><td><input id="icnd_amt" class="regular-text" name="amounts" value="<?php echo esc_attr( $s['amounts'] ); ?>"><p class="description"><?php echo esc_html__( 'Comma separated, like 500,1000,2500.', 'impact-connect-nonprofits-donation' ); ?></p></td></tr>
					<tr><th><?php echo esc_html__( 'Form colour', 'impact-connect-nonprofits-donation' ); ?></th><td>
						<label><input type="checkbox" name="use_custom_color" value="1" <?php checked( '' !== $s['accent_color'] ); ?>> <?php echo esc_html__( 'Use my own colour', 'impact-connect-nonprofits-donation' ); ?></label>
						<input type="color" name="accent_color" value="<?php echo esc_attr( '' !== $s['accent_color'] ? $s['accent_color'] : '#1d4ed8' ); ?>">
						<p class="description"><?php echo esc_html__( 'Leave the box unticked and the form uses your theme\'s main colour automatically.', 'impact-connect-nonprofits-donation' ); ?></p>
					</td></tr>
					<tr><th><label for="icnd_pp"><?php echo esc_html__( 'Privacy policy page', 'impact-connect-nonprofits-donation' ); ?></label></th><td>
						<?php
						wp_dropdown_pages(
							array(
								'name'              => 'privacy_page',
								'id'                => 'icnd_pp',
								'show_option_none'  => __( 'Use the WordPress privacy page', 'impact-connect-nonprofits-donation' ),
								'option_none_value' => '0',
								'selected'          => (int) $s['privacy_page'],
							)
						);
						?>
						<p class="description"><?php echo esc_html__( 'Linked from the donation form so donors can read how their details are handled. Uses Settings > Privacy when left as default.', 'impact-connect-nonprofits-donation' ); ?></p>
					</td></tr>
					<tr><th><?php echo esc_html__( 'On uninstall', 'impact-connect-nonprofits-donation' ); ?></th><td><label><input type="checkbox" name="delete_on_uninstall" value="1" <?php checked( $s['delete_on_uninstall'], 1 ); ?>> <?php echo esc_html__( 'Delete all donation data when the plugin is deleted', 'impact-connect-nonprofits-donation' ); ?></label></td></tr>
				</table>
				<h2><?php echo esc_html__( '80G receipts and filing', 'impact-connect-nonprofits-donation' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr><th><label for="icnd_oa"><?php echo esc_html__( 'Organisation address (on receipts)', 'impact-connect-nonprofits-donation' ); ?></label></th><td><textarea id="icnd_oa" class="large-text" rows="3" name="org_address"><?php echo esc_textarea( $s['org_address'] ); ?></textarea></td></tr>
					<tr><th><label for="icnd_pa"><?php echo esc_html__( 'Pre-ARN numbers (unused)', 'impact-connect-nonprofits-donation' ); ?></label></th><td><textarea id="icnd_pa" class="large-text code" rows="4" name="pre_arns"><?php echo esc_textarea( $s['pre_arns'] ); ?></textarea>
						<p class="description"><?php echo esc_html__( 'Paste the Pre-ARNs you generated on the income tax portal, one per line. Each receipt uses the next one. Empty is fine: receipts then go without one.', 'impact-connect-nonprofits-donation' ); ?></p></td></tr>
					<tr><th><?php echo esc_html__( 'Filing sheet defaults', 'impact-connect-nonprofits-donation' ); ?></th><td>
						<input name="f113_id_code" placeholder="ID Code" value="<?php echo esc_attr( $s['f113_id_code'] ); ?>"> <input name="f113_section" placeholder="Section Code" value="<?php echo esc_attr( $s['f113_section'] ); ?>"> <input name="f113_type" placeholder="Donation Type" value="<?php echo esc_attr( $s['f113_type'] ); ?>"> <input name="f113_mode" placeholder="Mode of receipt" value="<?php echo esc_attr( $s['f113_mode'] ); ?>">
						<p class="description"><?php echo esc_html__( 'Type the exact dropdown values from the portal template. We do not guess them. Check the sheet against the portal template before you upload.', 'impact-connect-nonprofits-donation' ); ?></p>
						<p><a class="button" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=icnd_export113&fy=' . rawurlencode( ICND_DB::fy_for( current_time( 'mysql' ) ) ) ), 'icnd_export113' ) ); ?>"><?php echo esc_html__( 'Download filing sheet (this financial year)', 'impact-connect-nonprofits-donation' ); ?></a></p></td></tr>
					<tr><th><?php echo esc_html__( 'Email check', 'impact-connect-nonprofits-donation' ); ?></th><td>
						<a class="button" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=icnd_testmail' ), 'icnd_testmail' ) ); ?>"><?php echo esc_html__( 'Send a test receipt to the notice email', 'impact-connect-nonprofits-donation' ); ?></a>
						<?php
						// phpcs:ignore WordPress.Security.NonceVerification
						$tm = isset( $_GET['testmail'] ) ? sanitize_key( wp_unslash( $_GET['testmail'] ) ) : '';
						if ( 'sent' === $tm ) {
							echo ' <strong>' . esc_html__( 'Test email handed to the mail system. Check the inbox.', 'impact-connect-nonprofits-donation' ) . '</strong>';
						} elseif ( 'failed' === $tm ) {
							echo ' <strong style="color:#b32d2e">' . esc_html__( 'The test email could not be sent. Set a valid notice email and check your mail setup.', 'impact-connect-nonprofits-donation' ) . '</strong>';
						}
						?>
						<p class="description"><?php echo esc_html__( 'Save settings first. Receipts need working email on your site.', 'impact-connect-nonprofits-donation' ); ?></p></td></tr>
				</table>
				<?php submit_button(); ?>
			</form>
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
		check_admin_referer( 'icnd_save' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		$new  = array(
			'mode'                => 'upi',
			'notify_email'        => isset( $_POST['notify_email'] ) ? sanitize_email( wp_unslash( $_POST['notify_email'] ) ) : '',
			'org_name'            => isset( $_POST['org_name'] ) ? sanitize_text_field( wp_unslash( $_POST['org_name'] ) ) : '',
			'upi_vpa'             => isset( $_POST['upi_vpa'] ) && ICND_Settings::valid_vpa( trim( sanitize_text_field( wp_unslash( $_POST['upi_vpa'] ) ) ) ) ? trim( sanitize_text_field( wp_unslash( $_POST['upi_vpa'] ) ) ) : '',
			'upi_name'            => isset( $_POST['upi_name'] ) ? sanitize_text_field( wp_unslash( $_POST['upi_name'] ) ) : '',
			'is_80g'              => empty( $_POST['is_80g'] ) ? 0 : 1,
			'org_address'         => isset( $_POST['org_address'] ) ? sanitize_textarea_field( wp_unslash( $_POST['org_address'] ) ) : '',
			'pre_arns'            => isset( $_POST['pre_arns'] ) ? preg_replace( '/[^A-Za-z0-9\-_\/\n]/', '', str_replace( array( ' ', ',', "\r" ), "\n", sanitize_textarea_field( wp_unslash( $_POST['pre_arns'] ) ) ) ) : '',
			'f113_id_code'        => isset( $_POST['f113_id_code'] ) ? sanitize_text_field( wp_unslash( $_POST['f113_id_code'] ) ) : '',
			'f113_section'        => isset( $_POST['f113_section'] ) ? sanitize_text_field( wp_unslash( $_POST['f113_section'] ) ) : '',
			'f113_type'           => isset( $_POST['f113_type'] ) ? sanitize_text_field( wp_unslash( $_POST['f113_type'] ) ) : '',
			'f113_mode'           => isset( $_POST['f113_mode'] ) ? sanitize_text_field( wp_unslash( $_POST['f113_mode'] ) ) : '',
			'amounts'             => isset( $_POST['amounts'] ) ? preg_replace( '/[^0-9,]/', '', sanitize_text_field( wp_unslash( $_POST['amounts'] ) ) ) : '500,1000,2500',
			'accent_color'        => ( ! empty( $_POST['use_custom_color'] ) && isset( $_POST['accent_color'] ) && preg_match( '/^#[0-9a-fA-F]{6}$/', (string) wp_unslash( $_POST['accent_color'] ) ) ) ? strtolower( (string) wp_unslash( $_POST['accent_color'] ) ) : '', // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- whitelisted by preg_match ^#[0-9a-fA-F]{6}$
			'org_logo_id'         => ( isset( $_POST['org_logo_id'] ) && wp_attachment_is_image( absint( $_POST['org_logo_id'] ) ) ) ? absint( $_POST['org_logo_id'] ) : 0,
			'privacy_page'         => isset( $_POST['privacy_page'] ) ? absint( $_POST['privacy_page'] ) : 0,
			'delete_on_uninstall' => empty( $_POST['delete_on_uninstall'] ) ? 0 : 1,
		);

		// phpcs:enable
		ICND_Settings::save( $new );
		wp_safe_redirect( admin_url( 'admin.php?page=icnd-settings&saved=1' ) );
		exit;
	}

	/**
	 * Yearly statement per donor (one row per donor for one financial year, no PAN, formula-safe).
	 */
	public static function export_donor_year() {
		if ( ! current_user_can( 'icnd_view_reports' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'impact-connect-nonprofits-donation' ), 403 );
		}
		check_admin_referer( 'icnd_export_donor_year' );
		$fy = isset( $_GET['fy'] ) ? sanitize_text_field( wp_unslash( $_GET['fy'] ) ) : ICND_DB::fy_for( current_time( 'mysql' ) );
		global $wpdb;
		$t = ICND_DB::table( 'donations' );
		$n = ICND_DB::table( 'donors' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT n.name, n.email, n.phone, n.city, n.state, n.pincode, COUNT(d.id) AS cnt, COALESCE(SUM(d.amount_paise),0) AS total FROM {$t} d JOIN {$n} n ON n.id = d.donor_id WHERE d.status = 'paid' AND d.fy = %s GROUP BY d.donor_id ORDER BY total DESC", $fy ) );
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="donor-yearly-statement-' . sanitize_file_name( $fy ) . '.csv"' );
		$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		fputcsv( $out, array( 'fy', 'name', 'email', 'phone', 'city', 'state', 'pincode', 'donations', 'total_inr' ) );
		foreach ( $rows as $r ) {
			fputcsv(
				$out,
				array(
					$fy,
					self::csv_safe( $r->name ),
					self::csv_safe( $r->email ),
					self::csv_safe( $r->phone ),
					self::csv_safe( $r->city ),
					self::csv_safe( $r->state ),
					self::csv_safe( $r->pincode ),
					(int) $r->cnt,
					number_format( $r->total / 100, 2, '.', '' ),
				)
			);
		}
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		exit;
	}

	/**
	 * CSV export (no PAN, formula-safe).
	 */
	public static function export() {
		if ( ! current_user_can( 'icnd_view_reports' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'impact-connect-nonprofits-donation' ), 403 );
		}
		check_admin_referer( 'icnd_export' );
		$rows = ICND_DB::list_donations( array_merge( self::filters(), array( 'limit' => 100000 ) ) );
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="donations-' . gmdate( 'Y-m-d' ) . '.csv"' );
		$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		fputcsv( $out, array( 'id', 'date', 'name', 'email', 'phone', 'city', 'state', 'pincode', 'amount_inr', 'status', 'mode', 'utr', 'fy', 'campaign', 'want_80g', 'payment_id' ) );
		foreach ( $rows as $r ) {
			fputcsv(
				$out,
				array(
					$r->id,
					$r->created_at,
					self::csv_safe( $r->donor_name ),
					self::csv_safe( $r->donor_email ),
					self::csv_safe( $r->donor_phone ),
					self::csv_safe( $r->donor_city ),
					self::csv_safe( $r->donor_state ),
					self::csv_safe( $r->donor_pincode ),
					number_format( $r->amount_paise / 100, 2, '.', '' ),
					$r->status,
					$r->mode,
					self::csv_safe( $r->utr ),
					$r->fy,
					self::csv_safe( $r->campaign ),
					$r->want_80g ? 'yes' : 'no',
					self::csv_safe( $r->rz_payment_id ),
				)
			);
		}
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		exit;
	}
	/**
	 * Admin: remove a wrong or duplicate reference from a waiting donation. The donation stays.
	 */
	public static function clear_ref() {
		check_admin_referer( 'icnd_clearref' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'No.' );
		}
		global $wpdb;
		$id  = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0;
		$row = ICND_Flow::load( $id );
		if ( $row && 'pending' === $row->status ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->update(
				ICND_DB::table( 'donations' ),
				array(
					'utr'         => '',
					'review_flag' => '',
				),
				array( 'id' => $id )
			);
			ICND_Flow::audit( $id, 'clearref', 'owner', 'Reference removed: ' . $row->utr );
		}
		wp_safe_redirect( admin_url( 'admin.php?page=icnd-verify' ) );
		exit;
	}
	/**
	 * Admin notice: no published privacy policy page linked from the donation form.
	 *
	 * @return void
	 */
	public static function privacy_notice() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		// Only on this plugin's own screens, never across the whole dashboard.
		$pg = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		if ( 0 !== strpos( $pg, 'icnd' ) ) {
			return;
		}
		if ( '' !== ICND_Settings::privacy_url() ) {
			return;
		}
		$pid = (int) ICND_Settings::get( 'privacy_page' );
		if ( $pid <= 0 ) {
			$pid = (int) get_option( 'wp_page_for_privacy_policy' );
		}
		echo '<div class="notice notice-warning"><p><strong>Impact Connect Nonprofits Donation:</strong> ';
		if ( $pid > 0 && 'draft' === get_post_status( $pid ) ) {
			echo esc_html__( 'Your privacy policy page is still a draft. The donation form will link to it once it is published.', 'impact-connect-nonprofits-donation' );
			echo ' <a href="' . esc_url( get_edit_post_link( $pid ) ) . '">' . esc_html__( 'Review and publish it', 'impact-connect-nonprofits-donation' ) . '</a>';
		} else {
			echo esc_html__( 'No published privacy policy page yet. The donation form shows the privacy line only when one exists, so donors never see a dead link.', 'impact-connect-nonprofits-donation' );
			echo ' <a class="button button-small" style="margin-left:6px" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=icnd_create_privacy' ), 'icnd_create_privacy' ) ) . '">' . esc_html__( 'Create a starter draft page', 'impact-connect-nonprofits-donation' ) . '</a>';
		}
		echo '</p></div>';
	}

	/**
	 * One-click starter privacy page, saved as DRAFT (never auto-published).
	 *
	 * @return void
	 */
	public static function create_privacy() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'impact-connect-nonprofits-donation' ), 403 );
		}
		check_admin_referer( 'icnd_create_privacy' );
		$pid = (int) get_option( 'wp_page_for_privacy_policy' );
		if ( $pid <= 0 || ! get_post( $pid ) ) {
			$pid = wp_insert_post(
				array(
					'post_title'   => __( 'Privacy Policy', 'impact-connect-nonprofits-donation' ),
					'post_status'  => 'draft',
					'post_type'    => 'page',
					'post_content' => ICND_Settings::starter_privacy_text(),
				)
			);
			if ( $pid && ! is_wp_error( $pid ) ) {
				update_option( 'wp_page_for_privacy_policy', $pid );
			}
		}
		wp_safe_redirect( $pid && ! is_wp_error( $pid ) ? get_edit_post_link( $pid, 'raw' ) : admin_url( 'admin.php?page=icnd-settings' ) );
		exit;
	}
}

