<?php
/**
 * Mail templates: one editable template per mail the plugin sends, with the
 * organisation's logo, name and colour in a branded header.
 *
 * @package NonprofitDonations
 */

defined( 'ABSPATH' ) || exit;

/**
 * Templates, rendering and the editing screen.
 */
class ICND_Tpl {

	const OPTION = 'icnd_tpl';

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 20 );
		add_action( 'admin_post_icnd_tpl_save', array( __CLASS__, 'save' ) );
		add_action( 'admin_post_icnd_tpl_test', array( __CLASS__, 'test' ) );
	}

	/**
	 * Placeholder help text.
	 *
	 * @return array
	 */
	public static function tokens() {
		return array(
			'donor_name'       => 'Donor name',
			'amount'           => 'Amount, like Rs 500',
			'reference'        => 'Our reference, like DON-12',
			'org_name'         => 'Your organisation name',
			'date'             => 'Date of the donation',
			'upi_ref'          => 'UPI reference line (empty if none)',
			'cause'            => 'Cause line (empty if none)',
			'status_link'      => 'Donor status page link',
			'certificate_link' => 'Certificate link',
			'repeat_link'      => 'Link to give again',
			'stop_link'        => 'Link to stop reminders',
			'confirm_link'     => 'Owner: confirm link',
			'reject_link'      => 'Owner: not received link',
			'donor_line'       => 'Donor name and city',
			'details'          => 'Details (list, error or message)',
			'count'            => 'Number of donations',
			'days'             => 'Number of days',
		);
	}

	/**
	 * All categories: audience, label, default subject and body.
	 *
	 * @return array
	 */
	public static function cats() {
		return array(
			'thanks'        => array( 'Donor', 'Thank-you mail (payment received)', 'Thank you from {org_name}', "Dear {donor_name},\n\nThank you. {org_name} has received your donation of {amount} on {date}.\n\nRef: {reference}{upi_ref}\n\nYour certificate of appreciation: {certificate_link}\n\nThis email only confirms that your donation reached us. It is not a tax certificate.\n\nWith thanks,\n{org_name}", array( 'donor_name', 'amount', 'date', 'reference', 'upi_ref', 'certificate_link', 'org_name' ) ),
			'receipt'       => array( 'Donor', 'Receipt mail (80G receipt attached)', 'Your donation receipt from {org_name}', "Dear {donor_name},\n\nThank you for your donation to {org_name}. Your receipt is attached.\n\nWith thanks,\n{org_name}", array( 'donor_name', 'org_name' ) ),
			'claimed'       => array( 'Donor', 'We got your note ("I have paid")', 'We got your note - {org_name}', "Dear {donor_name},\n\nThank you. We noted your donation of {amount} ({reference}). We confirm it after we check our bank statement. You will get a thank-you mail when that is done.\n\nYou can check the status any time here, no login needed:\n{status_link}\n\n{org_name}", array( 'donor_name', 'amount', 'reference', 'status_link', 'org_name' ) ),
			'proof'         => array( 'Donor', 'We got your payment proof', 'We got your payment proof - {org_name}', "Dear {donor_name},\n\nThank you. We have received your payment proof. {org_name} will check it against the bank and confirm within 24 hours. You do not need to send it again.\n\nWith thanks,\n{org_name}", array( 'donor_name', 'org_name' ) ),
			'nudge'         => array( 'Donor', 'Still checking your donation', 'Still checking your donation - {org_name}', "Dear {donor_name},\n\nWe have not been able to match your donation {reference} with our bank yet. If you have your UPI reference number, you can add it here and we will check again:\n{status_link}\n\n{org_name}", array( 'donor_name', 'reference', 'status_link', 'org_name' ) ),
			'monthly'       => array( 'Donor', 'Monthly donation reminder', 'Your monthly donation to {org_name}', "Dear {donor_name},\n\nYou asked us to remind you about your monthly donation to {org_name}. Last month you gave {amount}{cause}.\n\nTo give again, open this link and pay by UPI. It takes a minute:\n{repeat_link}\n\nNothing is taken from your account. You choose each time.\n\nTo stop these reminders: {stop_link}\n\nWith thanks,\n{org_name}", array( 'donor_name', 'amount', 'cause', 'repeat_link', 'stop_link', 'org_name' ) ),
			'correction'    => array( 'Donor', 'Correction (a confirmation was taken back)', 'A correction from {org_name}', "Dear {donor_name},\n\nWe sent you a thank-you for donation {reference}, but we could not match it with our bank after all, so we have taken it back for now. If you did pay, please reply with your UPI reference and we will check again. You can see the status here:\n{status_link}\n\n{org_name}", array( 'donor_name', 'reference', 'status_link', 'org_name' ) ),
			'owner_new'     => array( 'Owner', 'Alert: a donor says they have paid', 'To confirm: {reference}, {amount} ({org_name})', "A donor says they have paid.\n\nRef: {reference}\nAmount: {amount}\nDonor: {donor_line}\nUPI reference given: {details}\n\nCheck your bank or Vyapar app for a credit of this amount. The payment note carries {reference}.\n\nIf you see it, tap here, then press Confirm:\n{confirm_link}\n\nIf you do NOT see it, tap here, then press Not received:\n{reject_link}\n\nOpening a link never confirms by itself. Nothing is marked as received until you confirm. A donor message alone never counts.", array( 'reference', 'amount', 'donor_line', 'details', 'confirm_link', 'reject_link', 'org_name' ) ),
			'owner_stale'   => array( 'Owner', 'Daily list of donations still waiting', 'Still waiting: {count} donation(s) not confirmed', "{count} donor(s) said they paid more than {days} days ago and are still not confirmed:\n\n{details}\n\nCheck the bank for each. Confirm the ones you find, and press Not received on the ones you do not:\n{confirm_link}", array( 'count', 'days', 'details', 'confirm_link' ) ),
			'owner_auto'    => array( 'Owner', 'Alert: automatic confirming switched off', 'Automatic confirming switched off', '{reference} was confirmed automatically and then reversed, so automatic confirming is now OFF. Switch it on again on the Confirmation page when you are ready.', array( 'reference' ) ),
			'owner_mailbox' => array( 'Owner', 'Alert: bank-alert mailbox stopped working', 'Your alert mailbox stopped working', "The mailbox that reads your bank alerts could not be reached.\n\nWhat it said: {details}\n\nNothing is lost. Donations are saved on your site, donors can still pay and tell us, and every donation still shows on the Verify UPI page where you confirm it with one tap. You can also upload your bank statement to match them in bulk.\n\nFix the mailbox (for example the password changed, or the mailbox was removed):\n{status_link}\n\nConfirm donations:\n{confirm_link}\n\nThis mail comes at most once a day while the problem lasts.", array( 'details', 'status_link', 'confirm_link' ) ),
			'owner_reg'     => array( 'Owner', 'Registration notices (12A, 80G and similar)', '{reference}', '{details}', array( 'reference', 'details' ) ),
		);
	}

	/**
	 * The saved or default subject and body.
	 *
	 * @param string $key Category.
	 * @return array array( subject, body ).
	 */
	public static function get( $key ) {
		$c = self::cats();
		if ( ! isset( $c[ $key ] ) ) {
			return array( '', '' );
		}
		$o = get_option( self::OPTION, array() );
		$s = isset( $o[ $key ]['s'] ) && '' !== trim( $o[ $key ]['s'] ) ? $o[ $key ]['s'] : $c[ $key ][2];
		$b = isset( $o[ $key ]['b'] ) && '' !== trim( $o[ $key ]['b'] ) ? $o[ $key ]['b'] : $c[ $key ][3];
		return array( $s, $b );
	}

	/**
	 * Fill the placeholders.
	 *
	 * @param string $text Text.
	 * @param array  $vars Values.
	 * @return string
	 */
	public static function fill( $text, $vars ) {
		$vars['org_name'] = isset( $vars['org_name'] ) ? $vars['org_name'] : wp_specialchars_decode( ICND_Settings::get( 'org_name' ), ENT_QUOTES );
		foreach ( array_keys( self::tokens() ) as $k ) {
			$v    = isset( $vars[ $k ] ) ? (string) $vars[ $k ] : '';
			$text = str_replace( '{' . $k . '}', $v, $text );
		}
		return $text;
	}

	/**
	 * Branded HTML around a plain body.
	 *
	 * @param string $body Plain text body.
	 * @return string
	 */
	public static function html( $body ) {
		$org  = esc_html( wp_specialchars_decode( ICND_Settings::get( 'org_name' ), ENT_QUOTES ) );
		$col  = ICND_Settings::brand_color();
		$logo = ICND_Settings::logo();
		$img  = $logo ? '<img src="' . esc_url( $logo['url'] ) . '" alt="" height="40" style="height:40px;max-width:120px;vertical-align:middle;margin-right:12px;background:#fff;border-radius:6px;padding:3px">' : '';
		$txt  = esc_html( $body );
		$txt  = preg_replace( '~(https?://[^\s<]+)~', '<a href="$1" style="color:' . $col . ';word-break:break-all">$1</a>', $txt );
		$txt  = nl2br( $txt );
		return '<!doctype html><html><body style="margin:0;background:#f3f4f6;font-family:Arial,Helvetica,sans-serif">'
			. '<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr><td align="center" style="padding:12px">'
			. '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:560px;background:#fff;border-radius:10px;overflow:hidden">'
			. '<tr><td style="background:' . esc_attr( $col ) . ';padding:16px 20px;color:#fff;font-size:18px;font-weight:bold">' . $img . '<span style="vertical-align:middle">' . $org . '</span></td></tr>'
			. '<tr><td style="padding:22px 20px;color:#111827;font-size:15px;line-height:1.55">' . $txt . '</td></tr>'
			. '<tr><td style="padding:12px 20px;background:#f9fafb;color:#6b7280;font-size:12px">' . $org . '</td></tr>'
			. '</table></td></tr></table></body></html>';
	}

	/**
	 * Send one template.
	 *
	 * @param string       $key  Category.
	 * @param string|array $to   Recipient(s).
	 * @param array        $vars Placeholder values.
	 * @param array        $att  Attachment paths.
	 * @return bool
	 */
	public static function send( $key, $to, $vars, $att = array() ) {
		list( $s, $b ) = self::get( $key );
		$subject       = trim( preg_replace( '/\s+/', ' ', self::fill( $s, $vars ) ) );
		$body          = self::fill( $b, $vars );
		$ok            = wp_mail( $to, $subject, self::html( $body ), array( 'Content-Type: text/html; charset=UTF-8' ), $att );
		return $ok;
	}

	/**
	 * Sample values for previews and test mails.
	 *
	 * @return array
	 */
	public static function sample() {
		$h = home_url( '/' );
		return array(
			'donor_name'       => 'Asha Sample',
			'amount'           => 'Rs 500',
			'reference'        => 'DON-SAMPLE',
			'date'             => wp_date( 'j M Y' ),
			'upi_ref'          => "\nUPI reference: 000000000000",
			'cause'            => ' for the Sample cause',
			'status_link'      => $h . '?sample=status',
			'certificate_link' => $h . '?sample=certificate',
			'repeat_link'      => $h . '?sample=repeat',
			'stop_link'        => $h . '?sample=stop',
			'confirm_link'     => $h . '?sample=confirm',
			'reject_link'      => $h . '?sample=reject',
			'donor_line'       => 'Asha Sample, Pune',
			'details'          => 'Sample details',
			'count'            => '2',
			'days'             => '3',
		);
	}

	/**
	 * Menu.
	 */
	public static function menu() {
		add_submenu_page( 'icnd', __( 'Mail templates', 'impact-connect-nonprofits-donation' ), __( 'Mail templates', 'impact-connect-nonprofits-donation' ), 'manage_options', 'icnd-tpl', array( __CLASS__, 'page' ) );
	}

	/**
	 * Save.
	 */
	public static function save() {
		check_admin_referer( 'icnd_tpl_save' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'No.' );
		}
		$o = get_option( self::OPTION, array() );
		$c = self::cats();
		$p = isset( $_POST['tpl'] ) && is_array( $_POST['tpl'] ) ? wp_unslash( $_POST['tpl'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		foreach ( $c as $k => $d ) {
			if ( ! isset( $p[ $k ] ) ) {
				continue;
			}
			if ( ! empty( $p[ $k ]['reset'] ) ) {
				unset( $o[ $k ] );
				continue;
			}
			$o[ $k ] = array(
				's' => sanitize_text_field( isset( $p[ $k ]['s'] ) ? $p[ $k ]['s'] : '' ),
				'b' => sanitize_textarea_field( isset( $p[ $k ]['b'] ) ? $p[ $k ]['b'] : '' ),
			);
		}
		update_option( self::OPTION, $o, false );
		wp_safe_redirect( admin_url( 'admin.php?page=icnd-tpl&saved=1' ) );
		exit;
	}

	/**
	 * Send a sample of one template to the owner.
	 */
	public static function test() {
		check_admin_referer( 'icnd_tpl_test' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'No.' );
		}
		$k  = isset( $_GET['k'] ) ? sanitize_key( wp_unslash( $_GET['k'] ) ) : '';
		$to = ICND_Settings::get( 'notify_email' );
		$ok = false;
		if ( isset( self::cats()[ $k ] ) && is_email( $to ) ) {
			$ok = self::send( $k, $to, self::sample() );
		}
		wp_safe_redirect( admin_url( 'admin.php?page=icnd-tpl&sent=' . ( $ok ? '1' : '0' ) ) );
		exit;
	}

	/**
	 * The screen.
	 */
	public static function page() {
		$c  = self::cats();
		$to = ICND_Settings::get( 'notify_email' );
		?>
		<div class="wrap" style="max-width:760px">
			<h1><?php echo esc_html__( 'Mail templates', 'impact-connect-nonprofits-donation' ); ?></h1>
			<p class="description"><?php echo esc_html__( 'Every mail the plugin sends is here. Change the words if you like. Your logo, name and colour are added on top automatically. Words in curly brackets, like {donor_name}, are filled in for each mail.', 'impact-connect-nonprofits-donation' ); ?></p>
			<?php
			if ( isset( $_GET['saved'] ) ) :
				// phpcs:ignore WordPress.Security.NonceVerification 
				?>
				<div class="notice notice-success"><p><?php echo esc_html__( 'Saved.', 'impact-connect-nonprofits-donation' ); ?></p></div><?php endif; ?>
			<?php
			if ( isset( $_GET['sent'] ) ) :
				// phpcs:ignore WordPress.Security.NonceVerification 
				?>
				<div class="notice notice-<?php echo '1' === $_GET['sent'] ? 'success' : 'error'; ?>"><p><?php echo '1' === $_GET['sent'] ? esc_html__( 'A sample was sent to your notice email.', 'impact-connect-nonprofits-donation' ) : esc_html__( 'The sample could not be sent. Check Email setup.', 'impact-connect-nonprofits-donation' ); ?></p></div><?php endif; ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="icnd_tpl_save">
				<?php wp_nonce_field( 'icnd_tpl_save' ); ?>
				<?php foreach ( array( 'Donor', 'Owner' ) as $aud ) : ?>
					<h2><?php echo 'Donor' === $aud ? esc_html__( 'Mails to donors', 'impact-connect-nonprofits-donation' ) : esc_html__( 'Alerts to you', 'impact-connect-nonprofits-donation' ); ?></h2>
					<?php
					foreach ( $c as $k => $d ) :
						if ( $d[0] !== $aud ) {
							continue;
						} list( $s, $b ) = self::get( $k );
						?>
						<details style="background:#fff;border:1px solid #dcdcde;border-radius:6px;padding:10px 14px;margin-bottom:10px">
							<summary style="font-weight:600;cursor:pointer;min-height:32px"><?php echo esc_html( $d[1] ); ?></summary>
							<p><label><?php echo esc_html__( 'Subject', 'impact-connect-nonprofits-donation' ); ?><br><input type="text" style="width:100%" name="tpl[<?php echo esc_attr( $k ); ?>][s]" value="<?php echo esc_attr( $s ); ?>"></label></p>
							<p><label><?php echo esc_html__( 'Message', 'impact-connect-nonprofits-donation' ); ?><br><textarea style="width:100%" rows="9" name="tpl[<?php echo esc_attr( $k ); ?>][b]"><?php echo esc_textarea( $b ); ?></textarea></label></p>
							<p class="description"><?php echo esc_html__( 'You can use:', 'impact-connect-nonprofits-donation' ); ?> <code>{<?php echo esc_html( implode( '}</code> <code>{', $d[4] ) ); ?>}</code></p>
							<p><label><input type="checkbox" name="tpl[<?php echo esc_attr( $k ); ?>][reset]" value="1"> <?php echo esc_html__( 'Put back the original words (on Save)', 'impact-connect-nonprofits-donation' ); ?></label>
							<?php
							if ( is_email( $to ) ) :
								?>
								&nbsp; <a class="button" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=icnd_tpl_test&k=' . $k ), 'icnd_tpl_test' ) ); ?>"><?php echo esc_html__( 'Send me a sample', 'impact-connect-nonprofits-donation' ); ?></a><?php endif; ?></p>
						</details>
					<?php endforeach; ?>
				<?php endforeach; ?>
				<p><button class="button button-primary" type="submit"><?php echo esc_html__( 'Save templates', 'impact-connect-nonprofits-donation' ); ?></button></p>
			</form>
		</div>
		<?php
	}
}
