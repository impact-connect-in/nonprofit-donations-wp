<?php
/**
 * Owner-side: record a payment that arrived with no donation on the site.
 *
 * @package Nonprofit_Donations
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * "Record a payment received": the owner saw the credit in the bank, so the donation is created and confirmed at once.
 */
class ICND_Record {

	/**
	 * Hook in.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_icnd_record', array( __CLASS__, 'save' ) );
	}

	/**
	 * Menu.
	 */
	public static function menu() {
		add_submenu_page( 'icnd', __( 'Record a payment', 'impact-connect-nonprofits-donation' ), __( 'Record a payment', 'impact-connect-nonprofits-donation' ), 'manage_options', 'icnd-record', array( __CLASS__, 'page' ) );
	}

	/**
	 * Create a confirmed UPI donation for money already in the bank.
	 *
	 * @param array $f name, email, phone, amount_paise, utr, campaign, bank_match, note.
	 * @return int|string Donation id, or an error message.
	 */
	public static function create( $f ) {
		if ( '' === $f['name'] || ! is_email( $f['email'] ) ) {
			return __( 'Please give the name and a valid email, so the donor can get the certificate.', 'impact-connect-nonprofits-donation' );
		}
		if ( $f['amount_paise'] < 100 ) {
			return __( 'Please give the amount in rupees (at least 1).', 'impact-connect-nonprofits-donation' );
		}
		if ( '' !== $f['utr'] && ICND_DB::utr_taken( $f['utr'], 0 ) ) {
			return __( 'This reference is already on another donation. Nothing was recorded.', 'impact-connect-nonprofits-donation' );
		}
		$donor = ICND_DB::add_donor(
			array(
				'name'  => $f['name'],
				'email' => $f['email'],
				'phone' => $f['phone'],
			)
		);
		$id    = ICND_DB::add_donation(
			array(
				'donor_id'     => $donor,
				'amount_paise' => $f['amount_paise'],
				'mode'         => 'upi',
				'status'       => 'pending',
				'campaign'     => $f['campaign'],
				'want_80g'     => false,
				'page_url'     => '',
			)
		);
		if ( ! $id ) {
			return __( 'Could not save. Please try again.', 'impact-connect-nonprofits-donation' );
		}
		if ( '' !== $f['utr'] ) {
			ICND_DB::submit_utr( $id, $f['utr'], '' );
		}
		if ( '' !== $f['bank_match'] ) {
			ICND_DB::set_bank_match( $id, $f['bank_match'], $f['bank_date'] );
		}
		ICND_Flow::audit( $id, 'recorded', wp_get_current_user()->user_login, 'owner recorded a payment received outside the form. ' . $f['note'] );
		ICND_Flow::$src = 'manual';
		ICND_DB::verify_upi( $id );
		return (int) $id;
	}

	/**
	 * Causes for the picker.
	 *
	 * @return WP_Post[]
	 */
	private static function causes() {
		return get_posts(
			array(
				'post_type'   => 'icnd_cause',
				'post_status' => 'publish',
				'numberposts' => 100,
			)
		);
	}

	/**
	 * Cause picker.
	 *
	 * @return string
	 */
	public static function cause_select() {
		$h = '<select name="campaign"><option value="">' . esc_html__( 'Wherever needed most', 'impact-connect-nonprofits-donation' ) . '</option>';
		foreach ( self::causes() as $p ) {
			$h .= '<option value="cause-' . (int) $p->ID . '">' . esc_html( get_the_title( $p ) ) . '</option>';
		}
		return $h . '</select>';
	}

	/**
	 * Page.
	 */
	public static function page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$res = isset( $_GET['res'] ) ? sanitize_text_field( wp_unslash( $_GET['res'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$id  = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification
		$pf  = array(
			'name'   => '',
			'email'  => '',
			'phone'  => '',
			'amount' => '',
			'utr'    => '',
			'note'   => '',
		);
		$pid = isset( $_GET['proof'] ) ? absint( $_GET['proof'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification
		$pr  = $pid ? ICND_Proof::get( $pid ) : null;
		if ( $pr ) {
			$pf['name']   = $pr->name;
			$pf['email']  = is_email( $pr->contact ) ? $pr->contact : '';
			$pf['phone']  = is_email( $pr->contact ) ? '' : $pr->contact;
			$pf['amount'] = $pr->amount_paise ? number_format( $pr->amount_paise / 100, 2, '.', '' ) : '';
			$pf['utr']    = $pr->utr;
			$pf['note']   = 'From donor proof #' . $pr->id . ( '' !== $pr->note ? ': ' . $pr->note : '' );
		}
		?>
		<div class="wrap" style="max-width:640px">
			<h1><?php echo esc_html__( 'Record a payment received', 'impact-connect-nonprofits-donation' ); ?></h1>
			<p class="description"><?php echo esc_html__( 'Use this when you can see the money in your bank but the donor never used the form (for example, they paid your UPI ID directly). The donation is saved as paid, with you as the person who confirmed it, and the donor gets their certificate link by email.', 'impact-connect-nonprofits-donation' ); ?></p>
			<?php
			if ( 'ok' === $res && $id ) :
				$row = ICND_Flow::load( $id );
				?>
				<div class="notice notice-success"><p><?php echo esc_html( sprintf( /* translators: %d: donation number */ __( 'Recorded as DON-%d and confirmed.', 'impact-connect-nonprofits-donation' ), $id ) ); ?>
				<?php
				if ( $row ) :
					?>
					<br><?php echo esc_html__( 'Donor status page (you can share this link):', 'impact-connect-nonprofits-donation' ); ?> <input type="text" readonly style="width:100%" onclick="this.select()" value="<?php echo esc_attr( ICND_Flow::status_url( $row ) ); ?>"><?php endif; ?></p></div>
			<?php elseif ( 'err' === $res ) : ?>
				<div class="notice notice-error"><p><?php echo esc_html( get_transient( 'icnd_rec_err_' . get_current_user_id() ) ); ?></p></div>
			<?php endif; ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="icnd_record"><input type="hidden" name="proof" value="<?php echo $pr ? (int) $pr->id : 0; ?>">
				<?php wp_nonce_field( 'icnd_record' ); ?>
				<?php echo ICND_Assets::css( '.icnd-rec label{display:block;font-weight:600;margin:14px 0 4px}.icnd-rec input[type=text],.icnd-rec input[type=email],.icnd-rec input[type=tel],.icnd-rec input[type=number],.icnd-rec select{width:100%;max-width:100%;min-height:40px}' ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
				<div class="icnd-rec">
					<label><?php echo esc_html__( 'Donor name', 'impact-connect-nonprofits-donation' ); ?></label><input type="text" name="name" required autocomplete="off" value="<?php echo esc_attr( $pf['name'] ); ?>">
					<label><?php echo esc_html__( 'Donor email', 'impact-connect-nonprofits-donation' ); ?></label><input type="email" name="email" required autocomplete="off" value="<?php echo esc_attr( $pf['email'] ); ?>">
					<label><?php echo esc_html__( 'Phone (optional)', 'impact-connect-nonprofits-donation' ); ?></label><input type="tel" name="phone" autocomplete="off" value="<?php echo esc_attr( $pf['phone'] ); ?>">
					<label><?php echo esc_html__( 'Amount received (Rs)', 'impact-connect-nonprofits-donation' ); ?></label><input type="number" name="amount" min="1" step="0.01" required inputmode="decimal" value="<?php echo esc_attr( $pf['amount'] ); ?>">
					<label><?php echo esc_html__( 'UPI reference / UTR (optional, 8 to 30 letters and digits)', 'impact-connect-nonprofits-donation' ); ?></label><input type="text" name="utr" autocomplete="off" maxlength="40" value="<?php echo esc_attr( $pf['utr'] ); ?>">
					<label><?php echo esc_html__( 'Cause', 'impact-connect-nonprofits-donation' ); ?></label><?php echo self::cause_select(); // phpcs:ignore WordPress.Security.EscapeOutput ?>
					<label><?php echo esc_html__( 'Note for your records (optional)', 'impact-connect-nonprofits-donation' ); ?></label><input type="text" name="note" maxlength="200" value="<?php echo esc_attr( $pf['note'] ); ?>">
				</div>
				<p><button class="button button-primary button-large" type="submit"><?php echo esc_html__( 'Record and confirm', 'impact-connect-nonprofits-donation' ); ?></button></p>
			</form>
		</div>
		<?php
	}

	/**
	 * Form handler.
	 */
	public static function save() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'impact-connect-nonprofits-donation' ), 403 );
		}
		check_admin_referer( 'icnd_record' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		$utr = strtoupper( preg_replace( '/\s+/', '', isset( $_POST['utr'] ) ? sanitize_text_field( wp_unslash( $_POST['utr'] ) ) : '' ) );
		$f   = array(
			'name'         => isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '',
			'email'        => isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '',
			'phone'        => isset( $_POST['phone'] ) ? sanitize_text_field( wp_unslash( $_POST['phone'] ) ) : '',
			'amount_paise' => isset( $_POST['amount'] ) ? (int) round( (float) wp_unslash( $_POST['amount'] ) * 100 ) : 0, // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- float cast + int round
			'utr'          => $utr,
			'campaign'     => isset( $_POST['campaign'] ) && preg_match( '/^cause-\d+$/', wp_unslash( $_POST['campaign'] ) ) ? wp_unslash( $_POST['campaign'] ) : '', // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- whitelisted by preg_match cause-\d+
			'note'         => isset( $_POST['note'] ) ? sanitize_text_field( wp_unslash( $_POST['note'] ) ) : '',
			'bank_match'   => '',
			'bank_date'    => '',
		);
		// phpcs:enable
		if ( '' !== $utr && ! preg_match( '/^[A-Z0-9]{8,30}$/', $utr ) ) {
			$r = 'That reference does not look right. It is 8 to 30 letters and digits.';
		} else {
			$r = self::create( $f );
		}
		if ( is_int( $r ) ) {
			$pid = isset( $_POST['proof'] ) ? absint( $_POST['proof'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification
			if ( $pid && ICND_Proof::get( $pid ) ) {
				ICND_Proof::done( $pid, $r );
			}
			wp_safe_redirect( admin_url( 'admin.php?page=icnd-record&res=ok&id=' . $r ) );
		} else {
			set_transient( 'icnd_rec_err_' . get_current_user_id(), $r, 60 );
			$pid = isset( $_POST['proof'] ) ? absint( $_POST['proof'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification
			wp_safe_redirect( admin_url( 'admin.php?page=icnd-record&res=err' . ( $pid ? '&proof=' . $pid : '' ) ) );
		}
		exit;
	}
}
