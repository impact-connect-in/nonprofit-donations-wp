<?php
/**
 * Mail setup: guided connection (Gmail app password or any SMTP), a real test, and a saved status.
 *
 * @package NonprofitDonations
 */

defined( 'ABSPATH' ) || exit;

/**
 * Outgoing mail link and test.
 */
class ICND_Mail {

	const OPT = 'icnd_mail';

	/**
	 * Provider presets: label, host, port, encryption.
	 *
	 * @return array
	 */
	public static function providers() {
		return array(
			'gmail'   => array( 'Gmail / Google Workspace', 'smtp.gmail.com', 587, 'tls' ),
			'outlook' => array( 'Outlook / Hotmail / Microsoft 365', 'smtp-mail.outlook.com', 587, 'tls' ),
			'zoho'    => array( 'Zoho Mail', 'smtp.zoho.in', 587, 'tls' ),
			'brevo'   => array( 'Brevo (free, sends over the web, works where SMTP is blocked)', '', 0, 'none' ),
			'smtp'    => array( 'Other / my website email (cPanel, webmail)', '', 587, 'tls' ),
			'site'    => array( 'Use my web host\'s own mail (not recommended)', '', 0, 'none' ),
		);
	}

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'phpmailer_init', array( __CLASS__, 'configure' ) );
		add_filter( 'pre_wp_mail', array( __CLASS__, 'api_send' ), 10, 2 );
		add_action( 'wp_mail_failed', array( __CLASS__, 'failed' ) );
		if ( is_admin() ) {
			add_action( 'admin_menu', array( __CLASS__, 'menu' ), 20 );
			add_action( 'admin_post_icnd_mail_save', array( __CLASS__, 'save' ) );
			add_action( 'admin_post_icnd_mail_test', array( __CLASS__, 'test' ) );
			add_action( 'admin_notices', array( __CLASS__, 'notice' ) );
		}
	}

	/**
	 * Saved settings.
	 *
	 * @return array
	 */
	public static function cfg() {
		return wp_parse_args(
			get_option( self::OPT, array() ),
			array(
				'mode'   => 'site',
				'host'   => '',
				'port'   => 587,
				'enc'    => 'tls',
				'user'   => '',
				'pass'   => '',
				'from'   => '',
				'status' => 'untested',
				'reason' => '',
				'at'     => '',
				'sig'    => '',
			)
		);
	}

	/**
	 * Fingerprint of the connection settings, so any change drops the old test result.
	 *
	 * @param array $c Settings.
	 * @return string
	 */
	private static function sig( $c ) {
		return md5( $c['mode'] . '|' . $c['host'] . '|' . $c['port'] . '|' . $c['enc'] . '|' . $c['user'] . '|' . $c['pass'] . '|' . $c['from'] );
	}

	/**
	 * Has the current setup passed the test?
	 *
	 * @return bool
	 */
	public static function linked() {
		$c = self::cfg();
		return 'ok' === $c['status'] && self::sig( $c ) === $c['sig'];
	}

	/**
	 * Send through Brevo's web API (HTTPS, port 443) when that provider is chosen.
	 *
	 * @param null|bool $short Short-circuit value.
	 * @param array     $a     wp_mail arguments.
	 * @return null|bool
	 */
	public static function api_send( $short, $a ) {
		$c = self::cfg();
		if ( 'brevo' !== $c['mode'] || '' === $c['pass'] || ! is_email( $c['user'] ) ) {
			return $short;
		}
		$to = is_array( $a['to'] ) ? $a['to'] : explode( ',', (string) $a['to'] );
		$rc = array();
		foreach ( $to as $e ) {
			$e = trim( $e );
			if ( is_email( $e ) ) {
				$rc[] = array( 'email' => $e );
			}
		}
		if ( ! $rc ) {
			return false;
		}
		$body = array(
			'sender'      => array(
				'name'  => wp_specialchars_decode( ICND_Settings::get( 'org_name' ), ENT_QUOTES ),
				'email' => $c['user'],
			),
			'to'          => $rc,
			'subject'     => (string) $a['subject'],
			'textContent' => (string) $a['message'],
		);
		$hd   = is_array( $a['headers'] ) ? implode( "\n", $a['headers'] ) : (string) $a['headers'];
		if ( preg_match( '/content-type:\s*text\/html/i', $hd ) ) {
			$body['htmlContent'] = (string) $a['message'];
			$txt                 = preg_replace( '~<a [^>]*href="([^"]+)"[^>]*>[^<]*</a>~i', '$1', (string) $a['message'] );
			$txt                 = preg_replace( '~<(br|/p|/tr)[^>]*>~i', "\n", (string) $txt );
			$body['textContent'] = trim( html_entity_decode( wp_strip_all_tags( (string) $txt ), ENT_QUOTES, 'UTF-8' ) );
		}
		$att = array();
		foreach ( (array) $a['attachments'] as $f ) {
			if ( is_readable( $f ) && filesize( $f ) < 4000000 ) {
				$att[] = array(
					'name'    => basename( $f ),
					'content' => base64_encode( (string) file_get_contents( $f ) ),
				); // phpcs:ignore WordPress.WP.AlternativeFunctions, WordPress.PHP.DiscouragedPHPFunctions
			}
		}
		if ( $att ) {
			$body['attachment'] = $att;
		}
		$r = wp_remote_post(
			'https://api.brevo.com/v3/smtp/email',
			array(
				'timeout' => 15,
				'headers' => array(
					'api-key'      => ICND_Settings::decrypt( $c['pass'] ),
					'content-type' => 'application/json',
					'accept'       => 'application/json',
				),
				'body'    => wp_json_encode( $body ),
			)
		);
		if ( is_wp_error( $r ) ) {
			$err = 'HTTPS request failed: ' . $r->get_error_message();
		} else {
			$code = (int) wp_remote_retrieve_response_code( $r );
			if ( $code >= 200 && $code < 300 ) {
				return true;
			}
			$j   = json_decode( wp_remote_retrieve_body( $r ), true );
			$err = 'Brevo ' . $code . ': ' . ( is_array( $j ) && ! empty( $j['message'] ) ? $j['message'] : 'rejected' );
		}
		do_action( 'wp_mail_failed', new WP_Error( 'wp_mail_failed', $err ) );
		return false;
	}

	/**
	 * Point PHPMailer at the saved server.
	 *
	 * @param PHPMailer\PHPMailer\PHPMailer $m Mailer.
	 */
	public static function configure( $m ) {
		$c = self::cfg();
		if ( ! in_array( $c['mode'], array( 'gmail', 'outlook', 'zoho', 'smtp' ), true ) || '' === $c['user'] ) {
			return;
		}
		$m->isSMTP();
		$pv = self::providers();
		$u  = isset( $pv[ $c['mode'] ] ) && 'smtp' !== $c['mode'] ? $pv[ $c['mode'] ] : array( '', $c['host'], (int) $c['port'], $c['enc'] );
		if ( 'zoho' === $c['mode'] && '' !== $c['host'] ) {
			$u[1] = $c['host'];
		}
		$m->Host        = $u[1];
		$m->Port        = (int) $u[2];
		$m->SMTPSecure  = 'none' === $u[3] ? '' : $u[3];
		$m->SMTPAutoTLS = 'none' !== $u[3];
		$m->SMTPAuth    = true;
		$m->Username    = $c['user'];
		$m->Password    = ICND_Settings::decrypt( $c['pass'] );
		$m->Timeout     = 12;
		$from           = is_email( $c['from'] ) ? $c['from'] : $c['user'];
		if ( is_email( $from ) ) {
			$m->setFrom( $from, ICND_Settings::get( 'org_name' ), false );
		}
	}

	/**
	 * Remember the last failure text.
	 *
	 * @param WP_Error $e Error.
	 */
	public static function failed( $e ) {
		$GLOBALS['icnd_mail_err'] = $e->get_error_message();
		$c                       = self::cfg();
		if ( 'ok' === $c['status'] && self::sig( $c ) === $c['sig'] && empty( $GLOBALS['icnd_mail_testing'] ) ) {
			$c['status'] = 'relink';
			$c['reason'] = self::explain( $e->get_error_message() );
			$c['at']     = current_time( 'mysql' );
			update_option( self::OPT, $c, false );
		}
	}

	/**
	 * Plain-words reason for a failure.
	 *
	 * @param string $raw Raw error.
	 * @return string
	 */
	public static function explain( $raw ) {
		$r = strtolower( $raw );
		if ( false !== strpos( $r, 'unrecognised ip' ) ) {
			return 'Brevo is blocking this website because its address is not on your Brevo allow-list. ' . $raw . ' (In Brevo: Security, Authorised IPs. Many shared hosts change address, so on those hosts either allow the address or turn the IP restriction off, if you accept the lower security.)';
		}
		if ( 0 === strpos( $r, 'brevo 401' ) || 0 === strpos( $r, 'brevo 403' ) ) {
			return 'Brevo refused the key or the sender. Check the API key, and that the sender email is verified in Brevo (Senders, domains and dedicated IPs).';
		}
		if ( 0 === strpos( $r, 'https request failed' ) ) {
			return 'Could not reach Brevo over the web. Your host blocks outgoing web requests too (' . $raw . ').';
		}
		if ( 0 === strpos( $r, 'brevo' ) ) {
			return $raw;
		}
		if ( false !== strpos( $r, 'could not authenticate' ) || false !== strpos( $r, '535' ) || false !== strpos( $r, 'username and password' ) ) {
			return 'Login failed. The email or the app password is wrong. For Gmail, use the 16-letter app password, not your normal password, and 2-step verification must be on.';
		}
		if ( false !== strpos( $r, 'could not connect' ) || false !== strpos( $r, 'connect()' ) || false !== strpos( $r, 'timed out' ) || false !== strpos( $r, 'smtp connect' ) ) {
			return 'Could not reach the mail server. Either the server name or port is wrong, or your web host blocks outgoing mail. Some free hosts block it completely. Ask your host, or use a host that allows SMTP.';
		}
		if ( false !== strpos( $r, 'could not instantiate mail' ) || false !== strpos( $r, 'mail()' ) ) {
			return 'Your web host does not let this site send mail at all. Connect Gmail or SMTP above, or move to a host that allows it.';
		}
		return '' !== $raw ? 'The mail server said: ' . $raw : 'The mail could not be sent. Your host may block outgoing mail.';
	}

	/**
	 * Admin menu.
	 */
	public static function menu() {
		add_submenu_page( 'icnd', __( 'Email setup', 'impact-connect-nonprofits-donation' ), __( 'Email setup', 'impact-connect-nonprofits-donation' ) . ( self::linked() ? '' : ' <span class="awaiting-mod">!</span>' ), 'manage_options', 'icnd-mail', array( __CLASS__, 'page' ) );
	}

	/**
	 * Warn on our own screens while mail is not proven.
	 */
	public static function notice() {
		$pg = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		if ( 0 !== strpos( $pg, 'icnd' ) || 'icnd-mail' === $pg || self::linked() ) {
			return;
		}
		if ( 'relink' === self::cfg()['status'] ) {
			echo '<div class="notice notice-error"><p><b>&#8252;&#65039; Mail needs re-linking.</b> A donor email just failed to send, so your mail login probably changed or was removed. ' . esc_html( self::cfg()['reason'] ) . ' <a href="' . esc_url( admin_url( 'admin.php?page=icnd-mail' ) ) . '">Fix it now</a></p></div>';
			return;
		}
		echo '<div class="notice notice-warning"><p><b>Mail not linked.</b> Receipts, certificates and donor replies will not reach donors until you connect and test your email. <a href="' . esc_url( admin_url( 'admin.php?page=icnd-mail' ) ) . '">Set it up (2 minutes)</a></p></div>';
	}

	/**
	 * Save connection settings.
	 */
	public static function save() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'No.' );
		}
		check_admin_referer( 'icnd_mail_save' );
		$old         = self::cfg();
		$mode        = isset( $_POST['mode'] ) ? sanitize_key( wp_unslash( $_POST['mode'] ) ) : 'site';
		$new         = $old;
		$new['mode'] = isset( self::providers()[ $mode ] ) ? $mode : 'site';
		$new['user'] = isset( $_POST['user'] ) ? sanitize_email( wp_unslash( $_POST['user'] ) ) : '';
		$new['from'] = isset( $_POST['from'] ) ? sanitize_email( wp_unslash( $_POST['from'] ) ) : '';
		$new['host'] = isset( $_POST['host'] ) ? preg_replace( '/[^A-Za-z0-9.\-]/', '', wp_unslash( $_POST['host'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- preg whitelist to hostname chars
		$new['port'] = isset( $_POST['port'] ) ? max( 1, min( 65535, (int) $_POST['port'] ) ) : 587;
		$enc         = isset( $_POST['enc'] ) ? sanitize_key( wp_unslash( $_POST['enc'] ) ) : 'tls';
		$new['enc']  = in_array( $enc, array( 'tls', 'ssl', 'none' ), true ) ? $enc : 'tls';
		$pw          = isset( $_POST['pass'] ) ? preg_replace( '/\s+/', '', (string) wp_unslash( $_POST['pass'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		if ( '' !== $pw ) {
			$new['pass'] = ICND_Settings::encrypt( $pw );
		}
		$new['status'] = 'untested';
		$new['reason'] = '';
		update_option( self::OPT, $new, false );
		wp_safe_redirect( admin_url( 'admin.php?page=icnd-mail&saved=1' ) );
		exit;
	}

	/**
	 * Send a real test mail to the owner.
	 */
	public static function test() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'No.' );
		}
		check_admin_referer( 'icnd_mail_test' );
		$to = wp_get_current_user()->user_email;
		$c  = self::cfg();
		unset( $GLOBALS['icnd_mail_err'] );
		$GLOBALS['icnd_mail_testing'] = 1;
		$org                         = ICND_Settings::get( 'org_name' );
		$ok                          = is_email( $to ) ? wp_mail( $to, 'Test mail from your donation plugin', "This is a test.\n\nIf you can read this, your website can send email to donors.\n\n" . $org ) : false;
		$err                         = isset( $GLOBALS['icnd_mail_err'] ) ? (string) $GLOBALS['icnd_mail_err'] : '';
		$c['at']                     = current_time( 'mysql' );
		if ( $ok ) {
			$c['status'] = 'ok';
			$c['reason'] = 'Sent to ' . $to . '. Check that inbox (and spam) to see it arrive.';
		} else {
			$c['status'] = 'fail';
			$c['reason'] = self::explain( $err );
		}
		$c['sig'] = $ok ? self::sig( $c ) : '';
		update_option( self::OPT, $c, false );
		wp_safe_redirect( admin_url( 'admin.php?page=icnd-mail&tested=1' ) );
		exit;
	}

	/**
	 * Setup page.
	 */
	public static function page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$c   = self::cfg();
		$me  = wp_get_current_user()->user_email;
		$act = admin_url( 'admin-post.php' );
		?>
		<div class="wrap" style="max-width:760px">
			<h1>Email setup</h1>
			<?php if ( self::linked() ) : ?>
				<div class="notice notice-success inline"><p><b>&#9989; Linked.</b> <?php echo esc_html( $c['reason'] . ' (' . $c['at'] . ')' ); ?></p></div>
			<?php elseif ( 'relink' === $c['status'] ) : ?>
				<div class="notice notice-error inline"><p><b>&#8252;&#65039; Mail needs re-linking.</b> It worked before but a send just failed. <?php echo esc_html( $c['reason'] ); ?> Update the password below and test again.</p></div>
			<?php elseif ( 'fail' === $c['status'] ) : ?>
				<div class="notice notice-error inline"><p><b>&#8252;&#65039; Not working.</b> <?php echo esc_html( $c['reason'] ); ?></p></div>
			<?php else : ?>
				<div class="notice notice-warning inline"><p><b>Mail not linked yet.</b> Donors will not get receipts, certificates or replies until the test below passes.</p></div>
			<?php endif; ?>
			<p>Donor emails need a real mailbox to send from. Use your Gmail (free) or any other email provider.</p>
			<form method="post" action="<?php echo esc_url( $act ); ?>">
				<input type="hidden" name="action" value="icnd_mail_save">
				<?php wp_nonce_field( 'icnd_mail_save' ); ?>
				<h2>Step 1. Pick your email provider</h2>
				<p><select name="mode" id="icnd-prov" style="min-width:320px">
				<?php
				foreach ( self::providers() as $k => $v ) :
					?>
					<option value="<?php echo esc_attr( $k ); ?>" <?php selected( $c['mode'], $k ); ?>><?php echo esc_html( $v[0] ); ?></option><?php endforeach; ?></select></p>
				<div class="icnd-g" data-p="gmail" style="background:#f6f7f7;padding:12px 16px;border-radius:8px"><ol>
					<li>Turn on 2-step verification: <a href="https://myaccount.google.com/security" target="_blank" rel="noopener noreferrer">myaccount.google.com/security</a></li>
					<li>Create an app password: <a href="https://myaccount.google.com/apppasswords" target="_blank" rel="noopener noreferrer">myaccount.google.com/apppasswords</a>. Name it anything. Google shows 16 letters.</li>
					<li>Type your Gmail address and paste the 16 letters below.</li></ol></div>
				<div class="icnd-g" data-p="outlook" style="background:#f6f7f7;padding:12px 16px;border-radius:8px"><ol>
					<li>Sign in at <a href="https://account.microsoft.com/security" target="_blank" rel="noopener noreferrer">account.microsoft.com/security</a> and turn on two-step verification.</li>
					<li>Open Advanced security options, then App passwords, and create one.</li>
					<li>Type your full Outlook/Hotmail address and paste the app password below. Microsoft 365 work accounts: your admin must allow SMTP sending for your mailbox.</li></ol></div>
				<div class="icnd-g" data-p="zoho" style="background:#f6f7f7;padding:12px 16px;border-radius:8px"><ol>
					<li>Sign in to Zoho Mail and turn on two-factor authentication in My Account, Security.</li>
					<li>Under Security, App passwords, generate one named for this site.</li>
					<li>Type your Zoho address and paste the app password below. If your Zoho account is not India-hosted, type smtp.zoho.com as the server in the box below.</li></ol></div>
				<div class="icnd-g" data-p="brevo" style="background:#f6f7f7;padding:12px 16px;border-radius:8px"><ol>
					<li>Make a free account at <a href="https://www.brevo.com" target="_blank" rel="noopener noreferrer">brevo.com</a> (free plan: 300 emails a day, no card).</li>
					<li>Under Senders, domains and dedicated IPs, add the email you want donors to see and click the verification link Brevo mails you.</li>
					<li>Under SMTP and API, API keys, create a key and paste it below. Type the verified sender email as the email address.</li></ol><p class="description">Mail goes out over the normal web (port 443), so it works on hosts that block SMTP.</p></div>
				<div class="icnd-g" data-p="smtp" style="background:#f6f7f7;padding:12px 16px;border-radius:8px"><ol>
					<li>In your hosting panel (cPanel, Hostinger, GoDaddy and similar) create an email account such as donations@yourdomain.</li>
					<li>Open that account's "Connect devices" or "Mail client settings" to see the outgoing server, port and security.</li>
					<li>Type the full email address, its password, and those server details below.</li></ol></div>
				<div class="icnd-g" data-p="site" style="background:#fff8e5;padding:12px 16px;border-radius:8px"><p>Many web hosts block this or send to spam. Run the test to see whether yours works.</p></div>
				<?php echo ICND_Assets::js( '(function(){var s=document.getElementById("icnd-prov");function u(){document.querySelectorAll(".icnd-g").forEach(function(d){d.style.display=d.getAttribute("data-p")===s.value?"":"none"});document.getElementById("icnd-smtp").style.display=(s.value==="smtp"||s.value==="zoho")?"":"none"}s.addEventListener("change",u);u()})();' ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
				<table class="form-table">
					<tr><th>Email address</th><td><input type="email" name="user" class="regular-text" value="<?php echo esc_attr( $c['user'] ); ?>" autocomplete="off"></td></tr>
					<tr><th>App password / SMTP password</th><td><input type="password" name="pass" class="regular-text" value="" autocomplete="new-password" placeholder="<?php echo '' !== $c['pass'] ? esc_attr( 'Saved. Leave blank to keep it.' ) : ''; ?>"><p class="description">Stored encrypted on your site only.</p></td></tr>
				</table>
				<div id="icnd-smtp"><h3>Server details (only for Other, or a non-India Zoho)</h3>
				<table class="form-table">
					<tr><th>Server</th><td><input type="text" name="host" class="regular-text" value="<?php echo esc_attr( $c['host'] ); ?>" placeholder="smtp.example.com"></td></tr>
					<tr><th>Port</th><td><input type="number" name="port" value="<?php echo (int) $c['port']; ?>" style="width:90px"> &nbsp; <select name="enc">
					<?php
					foreach ( array(
						'tls'  => 'TLS (587)',
						'ssl'  => 'SSL (465)',
						'none' => 'None',
					) as $k => $v ) :
						?>
																											<option value="<?php echo esc_attr( $k ); ?>" <?php selected( $c['enc'], $k ); ?>><?php echo esc_html( $v ); ?></option><?php endforeach; ?></select></td></tr>
					<tr><th>Send as (optional)</th><td><input type="email" name="from" class="regular-text" value="<?php echo esc_attr( $c['from'] ); ?>"><p class="description">Leave blank to use the email address above.</p></td></tr>
				</table>
				</div>
				<p><button class="button button-primary">Save</button></p>
			</form>
			<h2>Step 2. Test it</h2>
			<form method="post" action="<?php echo esc_url( $act ); ?>">
				<input type="hidden" name="action" value="icnd_mail_test">
				<?php wp_nonce_field( 'icnd_mail_test' ); ?>
				<p>Sends a real email to <b><?php echo esc_html( $me ); ?></b> (your own admin address). Save first if you changed anything.</p>
				<p><button class="button button-primary">Send test mail</button></p>
			</form>
		</div>
		<?php
	}
}
