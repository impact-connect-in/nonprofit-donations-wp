<?php
/**
 * Donor-submitted payment proof, for people who paid without a donation on the site.
 *
 * @package Nonprofit_Donations
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Proof form (public, from the "Already paid?" page) and the owner's list.
 */
class ICND_Proof {

	const MAX_BYTES = 6291456;

	/**
	 * Hook in (admin side).
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_icnd_proof_do', array( __CLASS__, 'act' ) );
		add_action( 'admin_post_icnd_proof_img', array( __CLASS__, 'image' ) );
		add_action( 'admin_post_icnd_ocr_clear', array( __CLASS__, 'ocr_clear' ) );
		add_action( 'admin_post_icnd_proof_auto', array( __CLASS__, 'save_auto' ) );
	}

	/**
	 * Hook that runs on both sides (the public form saves a proof from the front end).
	 */
	public static function boot() {
		add_action( 'icnd_proof_added', array( __CLASS__, 'process' ), 10, 1 );
	}

	/**
	 * Set the log line on a proof.
	 *
	 * @param int    $id     Proof id.
	 * @param string $status New status.
	 * @param string $log    Log line.
	 * @param int    $don    Donation id.
	 */
	private static function mark( $id, $status, $log, $don = 0 ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->update(
			ICND_DB::table( 'proofs' ),
			array(
				'status'      => $status,
				'log'         => mb_substr( $log, 0, 250 ),
				'donation_id' => (int) $don,
			),
			array( 'id' => (int) $id )
		);
	}

	/**
	 * After a proof arrives: thank the donor, then try the one safe automatic step.
	 *
	 * Confirms only when the owner turned the switch on AND the proof's reference, amount and email equal exactly one
	 * waiting donation whose reference the donor already typed at "I have paid". Anything else stays in the owner list.
	 *
	 * @param int $id Proof id.
	 */
	public static function process( $id ) {
		global $wpdb;
		$p = self::get( (int) $id );
		if ( ! $p ) {
			return;
		}
		$org = ICND_Settings::get( 'org_name' );
		if ( is_email( $p->contact ) ) {
			ICND_Tpl::send( 'proof', $p->contact, array( 'donor_name' => $p->name ) );
		}
		if ( ! preg_match( '/^[A-Z0-9]{8,30}$/', (string) $p->utr ) || (int) $p->amount_paise < 100 || ! is_email( $p->contact ) ) {
			return;
		}
		if ( ! get_option( 'icnd_proof_auto' ) ) {
			return;
		}
		self::try_auto( $p );
	}

	/**
	 * Confirm one proof automatically, only from an owner-uploaded statement channel.
	 * The reference, amount and email must equal exactly one waiting donation whose reference the donor typed,
	 * and that donation must already be matched through an owner-uploaded statement file.
	 *
	 * @param object $p Proof row.
	 */
	public static function try_auto( $p ) {
		global $wpdb;
		if ( '' !== (string) $p->flag ) {
			return; // Flagged pictures always wait for the owner.
		}
		if ( ! get_option( 'icnd_proof_auto' ) || ! preg_match( '/^[A-Z0-9]{8,30}$/', (string) $p->utr ) || (int) $p->amount_paise < 100 || ! is_email( $p->contact ) ) {
			return;
		}
		$ref = strtoupper( (string) $p->utr );
		$t   = ICND_DB::table( 'donations' );
		$dn  = ICND_DB::table( 'donors' );
		// The donation must already hold the same reference the donor typed at "I have paid", with the same amount and email.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT d.id FROM {$t} d JOIN {$dn} n ON n.id = d.donor_id WHERE d.status = 'pending' AND d.mode = 'upi' AND d.amount_paise = %d AND UPPER(d.utr) = %s AND LOWER(n.email) = %s LIMIT 3", (int) $p->amount_paise, $ref, strtolower( $p->contact ) ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$same = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t} WHERE UPPER(utr) = %s AND status <> 'failed'", $ref ) );
		if ( 1 !== count( $ids ) || 1 !== $same ) {
			return;
		}
		$don = ICND_Flow::load( (int) $ids[0] );
		if ( ! $don || '' !== (string) $don->review_flag ) {
			return;
		}
		// A donor's picture and typed reference are not proof of payment. A match must have recorded owner-uploaded statement provenance.
		if ( '' === (string) $don->bank_match || ! isset( $don->bank_src ) || ! ICND_Flow::may_auto_confirm( $don, (string) $don->bank_src ) ) {
			return;
		}
		$previous_src = ICND_Flow::$src;
		ICND_Flow::$src = 'auto';
		if ( ICND_DB::verify_upi( (int) $don->id ) ) {
			ICND_Flow::audit( (int) $don->id, 'auto_proof', 'proof-auto', 'proof ' . (int) $p->id . ': same reference, amount and email as typed at I have paid, and a match from an owner-uploaded statement file' );
			self::mark( $p->id, 'auto', 'Auto-confirmed DON-' . (int) $don->id . ': the proof reference, amount and email match what the donor typed at "I have paid", and a matching credit from an owner-uploaded statement file is recorded. Check your bank when convenient; use Reverse if it is wrong.', (int) $don->id );
		}
		ICND_Flow::$src = $previous_src;
	}

	/**
	 * A bank credit was just matched to a donation: re-check any open proof that was waiting for it.
	 *
	 * @param int $don_id Donation id.
	 */
	public static function recheck( $don_id ) {
		global $wpdb;
		$d = ICND_DB::get_donation( (int) $don_id );
		if ( ! $d || 'pending' !== $d->status || '' === (string) $d->utr || '' === (string) $d->bank_match ) {
			return;
		}
		$pt = ICND_DB::table( 'proofs' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$pt} WHERE status = 'open' AND amount_paise = %d AND UPPER(utr) = %s LIMIT 5", (int) $d->amount_paise, strtoupper( (string) $d->utr ) ) );
		foreach ( (array) $rows as $p ) {
			self::try_auto( $p );
		}
	}

	/**
	 * Save the automatic-confirm switch for matching proofs.
	 */
	public static function save_auto() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'No.' );
		}
		check_admin_referer( 'icnd_proof_auto' );
		update_option( 'icnd_proof_auto', empty( $_POST['on'] ) ? 0 : 1, false );
		wp_safe_redirect( admin_url( 'admin.php?page=icnd-proofs' ) );
		exit;
	}

	/**
	 * Open proofs.
	 *
	 * @return int
	 */
	public static function open_count() {
		global $wpdb;
		$t = ICND_DB::table( 'proofs' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$ocr = get_option( 'icnd_ocr_fail', array() );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table-name var only
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t} WHERE status = 'open'" ) + ( is_array( $ocr ) ? count( $ocr ) : 0 );
	}

	/**
	 * Menu.
	 */
	public static function menu() {
		$n = self::open_count();
		add_submenu_page( 'icnd', __( 'Payment proofs', 'impact-connect-nonprofits-donation' ), __( 'Payment proofs', 'impact-connect-nonprofits-donation' ) . ( $n ? ' <span class="awaiting-mod">' . (int) $n . '</span>' : '' ), 'manage_options', 'icnd-proofs', array( __CLASS__, 'page' ) );
	}

	/**
	 * Private folder for proof pictures. Not served by the web server.
	 *
	 * @return string Path with trailing slash, or empty on failure.
	 */
	private static function dir() {
		$u   = wp_upload_dir();
		$dir = trailingslashit( $u['basedir'] ) . 'icnd-private/';
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
			@file_put_contents( $dir . '.htaccess', "Require all denied\nDeny from all\n" ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
			@file_put_contents( $dir . 'index.php', "<?php // Silence.\n" ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions
		}
		return is_dir( $dir ) && is_writable( $dir ) ? $dir : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions
	}

	/**
	 * Save a proof from the public form. The caller has already applied the rate cap.
	 *
	 * @return string Empty on success, otherwise a message for the donor.
	 */
	/**
	 * Keep the text of a screenshot read that found no reference, privately, for the owner.
	 *
	 * @param string $source Where it came from.
	 */
	public static function log_ocr( $source ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$txt = isset( $_POST['ocrfail'] ) ? sanitize_textarea_field( wp_unslash( $_POST['ocrfail'] ) ) : '';
		$txt = trim( mb_substr( $txt, 0, 3000 ) );
		if ( '' === $txt ) {
			return;
		}
		$l = get_option( 'icnd_ocr_fail', array() );
		$l = is_array( $l ) ? $l : array();
		array_unshift(
			$l,
			array(
				't' => current_time( 'mysql' ),
				's' => $source,
				'x' => $txt,
			)
		);
		update_option( 'icnd_ocr_fail', array_slice( $l, 0, 50 ), false );
	}

	/**
	 * Owner marks the failed reads as reviewed.
	 */
	public static function ocr_clear() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'impact-connect-nonprofits-donation' ) );
		}
		check_admin_referer( 'icnd_ocr_clear' );
		delete_option( 'icnd_ocr_fail' );
		wp_safe_redirect( admin_url( 'admin.php?page=icnd-proofs' ) );
		exit;
	}

	/**
	 * Picture fingerprints for the owner's review. They only raise a flag; they never confirm or reject anything.
	 *
	 * @param string $path Stored picture.
	 * @return array{sha:string,dh:string,edit:string}
	 */
	private static function fingerprint( $path ) {
		$out = array(
			'sha'  => '',
			'dh'   => '',
			'edit' => '',
		);
		if ( ! is_readable( $path ) ) {
			return $out;
		}
		$out['sha'] = (string) sha1_file( $path );
		$head       = (string) file_get_contents( $path, false, null, 0, 65536 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		if ( preg_match( '/Photoshop|Canva|GIMP|Photopea|Picsart|Pixlr|Snapseed|Lightroom|Paint\.NET|Fotor|PhotoRoom/i', $head, $m ) ) {
			$out['edit'] = $m[0];
		}
		if ( function_exists( 'imagecreatefromstring' ) && function_exists( 'imagecopyresampled' ) ) {
			$data = (string) file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			$im   = $data ? @imagecreatefromstring( $data ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors
			if ( $im ) {
				$sm = imagecreatetruecolor( 9, 8 );
				imagecopyresampled( $sm, $im, 0, 0, 0, 0, 9, 8, imagesx( $im ), imagesy( $im ) );
				$bits = '';
				for ( $y = 0; $y < 8; $y++ ) {
					for ( $x = 0; $x < 8; $x++ ) {
						$a     = imagecolorsforindex( $sm, imagecolorat( $sm, $x, $y ) );
						$b     = imagecolorsforindex( $sm, imagecolorat( $sm, $x + 1, $y ) );
						$bits .= ( $a['red'] + $a['green'] + $a['blue'] ) > ( $b['red'] + $b['green'] + $b['blue'] ) ? '1' : '0';
					}
				}
				$hex = '';
				foreach ( str_split( $bits, 4 ) as $nib ) {
					$hex .= dechex( bindec( $nib ) );
				}
				$out['dh'] = $hex;
			}
		}
		return $out;
	}

	/**
	 * Hamming distance of two 16-hex-digit fingerprints.
	 *
	 * @param string $a First.
	 * @param string $b Second.
	 * @return int
	 */
	private static function dh_distance( $a, $b ) {
		$n = 0;
		for ( $i = 0; $i < 16; $i++ ) {
			$n += substr_count( decbin( hexdec( $a[ $i ] ) ^ hexdec( $b[ $i ] ) ), '1' );
		}
		return $n;
	}

	/**
	 * Saves a public UTR proof submission.
	 */
	public static function save_public() {
		global $wpdb;
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		if ( ! empty( $_POST['website'] ) ) {
			return ''; // Honeypot: pretend it worked.
		}
		if ( ! ICND_Assets::nonce_ok() ) {
			return 'This page was open for too long. Please reload it and try again.';
		}
		$name    = isset( $_POST['pname'] ) ? sanitize_text_field( wp_unslash( $_POST['pname'] ) ) : '';
		$contact = isset( $_POST['pcontact'] ) ? sanitize_text_field( wp_unslash( $_POST['pcontact'] ) ) : '';
		$amount  = isset( $_POST['pamount'] ) ? (int) round( (float) preg_replace( '/[^0-9.]/', '', wp_unslash( $_POST['pamount'] ) ) * 100 ) : 0; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- preg whitelist + float cast
		$utr     = strtoupper( preg_replace( '/\s+/', '', isset( $_POST['putr'] ) ? sanitize_text_field( wp_unslash( $_POST['putr'] ) ) : '' ) );
		$note    = isset( $_POST['pnote'] ) ? mb_substr( sanitize_text_field( wp_unslash( $_POST['pnote'] ) ), 0, 400 ) : '';
		$apps    = ICND_Flow::pay_apps();
		$papp    = isset( $_POST['papp'] ) ? sanitize_key( wp_unslash( $_POST['papp'] ) ) : '';
		if ( '' !== $papp && isset( $apps[ $papp ] ) ) {
			$note = mb_substr( 'Paid with ' . $apps[ $papp ][0] . '. ' . $note, 0, 400 );
		}
		// phpcs:enable
		if ( '' === $name ) {
			return 'Please type your name.';
		}
		$digits = preg_replace( '/\D/', '', $contact );
		if ( ! is_email( $contact ) && strlen( $digits ) < 10 ) {
			return 'Please give one way to reach you: an email or a phone number.';
		}
		if ( '' !== $utr && ! preg_match( '/^[A-Z0-9]{8,30}$/', $utr ) ) {
			return 'That reference does not look right. It is 8 to 30 letters and digits. You can leave it empty.';
		}
		$file = '';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( ! empty( $_FILES['proof'] ) && isset( $_FILES['proof']['error'] ) && UPLOAD_ERR_NO_FILE !== (int) $_FILES['proof']['error'] ) {
			$f = $_FILES['proof']; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput
			if ( UPLOAD_ERR_OK !== (int) $f['error'] || (int) $f['size'] > self::MAX_BYTES || ! is_uploaded_file( $f['tmp_name'] ) ) {
				return 'We could not take that picture. It must be an image under 6 MB.';
			}
			$info = @getimagesize( $f['tmp_name'] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
			$ext  = array(
				IMAGETYPE_JPEG => 'jpg',
				IMAGETYPE_PNG  => 'png',
				IMAGETYPE_WEBP => 'webp',
			);
			if ( ! $info || ! isset( $ext[ $info[2] ] ) ) {
				return 'Please send a JPG, PNG or WebP picture.';
			}
			$dir = self::dir();
			if ( '' === $dir ) {
				return 'We could not store the picture right now. Please try again later, or send the form without it.';
			}
			$file = wp_generate_password( 24, false ) . '.' . $ext[ $info[2] ];
			if ( ! function_exists( 'wp_handle_upload' ) ) {
				require_once ABSPATH . 'wp-admin/includes/file.php';
			}
			$to_private = function ( $p ) use ( $dir ) {
				$p['path']    = untrailingslashit( $dir );
				$p['basedir'] = untrailingslashit( $dir );
				$p['subdir']  = '';
				$p['error']   = false;
				return $p;
			};
			$f['name'] = $file;
			add_filter( 'upload_dir', $to_private );
			$moved = wp_handle_upload(
				$f,
				array(
					'test_form'                => false,
					'mimes'                    => array(
						'jpg|jpeg' => 'image/jpeg',
						'png'      => 'image/png',
						'webp'     => 'image/webp',
					),
					'unique_filename_callback' => function () use ( $file ) {
						return $file;
					},
				)
			);
			remove_filter( 'upload_dir', $to_private );
			if ( ! is_array( $moved ) || ! empty( $moved['error'] ) || ! file_exists( $dir . $file ) ) {
				return 'We could not store the picture right now. Please try again later, or send the form without it.';
			}
		}
		if ( '' === $utr && '' === $file && $amount < 100 ) {
			return 'Please add your payment screenshot, or the amount you paid, so the organisation can find your payment. The UPI reference is optional.';
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( '' === $utr ) {
			self::log_ocr( 'proof form' );
		}
		$fp   = array(
			'sha'  => '',
			'dh'   => '',
			'edit' => '',
		);
		$flag = '';
		if ( '' !== $file ) {
			$fp = self::fingerprint( $dir . $file );
			$pt = ICND_DB::table( 'proofs' );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$dup = '' !== $fp['sha'] ? (int) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$pt} WHERE img_sha = %s ORDER BY id DESC LIMIT 1", $fp['sha'] ) ) : 0;
			if ( ! $dup && '' !== $fp['dh'] ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$old = $wpdb->get_results( "SELECT id, img_dh FROM {$pt} WHERE img_dh <> '' ORDER BY id DESC LIMIT 500" );
				foreach ( (array) $old as $o ) {
					if ( 16 === strlen( $o->img_dh ) && self::dh_distance( $fp['dh'], $o->img_dh ) <= 4 ) {
						$dup = (int) $o->id;
						break;
					}
				}
			}
			if ( $dup ) {
				$flag = 'Same or very similar picture as proof #' . $dup . '. Check carefully.';
			}
			if ( '' !== $fp['edit'] ) {
				$flag = trim( $flag . ' The file carries an editing-app tag (' . $fp['edit'] . ').' );
			}
		}
		$wpdb->insert(
			ICND_DB::table( 'proofs' ),
			array(
				'name'         => mb_substr( $name, 0, 120 ),
				'contact'      => mb_substr( $contact, 0, 160 ),
				'amount_paise' => max( 0, $amount ),
				'utr'          => $utr,
				'note'         => $note,
				'file'         => $file,
				'img_sha'      => $fp['sha'],
				'img_dh'       => $fp['dh'],
				'flag'         => $flag,
				'status'       => 'open',
				'created_at'   => current_time( 'mysql' ),
			)
		);
		do_action( 'icnd_proof_added', (int) $wpdb->insert_id );
		return '';
	}

	/**
	 * The proof form shown on the not-found state.
	 *
	 * @param string $email Email typed in the lookup.
	 * @param string $ref   Optional donation reference.
	 * @param string $app   Optional payment app code.
	 * @return string HTML.
	 */
	public static function form_html( $email, $ref = '', $app = '' ) {
		$texts            = ICND_Flow::shot_texts();
		$texts['privacy'] = 'The reference is read on your phone. When you send this form, the picture goes to the organisation, privately.';
		$js               = ICND_Assets::js( '(function(){var b=' . wp_json_encode( ICND_URL . 'ocr/' ) . ',t=' . wp_json_encode( $texts ) . ',s=document.createElement("script");s.src=b+"icnd-shot.js?v=' . ICND_VERSION . '";s.onload=function(){var i=document.querySelector("input[name=putr]"),h=document.getElementById("icnd-proof-host");if(i&&h){var a=document.querySelector("input[name=pamount]");window.icndShot.attach({input:i,host:h,rupees:0,base:b,t:t,name:"proof"});}};document.head.appendChild(s)})();' );
		$h                = '<hr><h2 style="font-size:1.1rem">Paid, but we cannot find it?</h2><p>Send us your payment proof here. A screenshot is best; the UPI reference is optional. The organisation will match it to their bank and add your donation.</p>';
		$h               .= '<form method="post" enctype="multipart/form-data">' . ICND_Assets::nonce() . '<input type="hidden" name="what" value="proof"><div style="position:absolute;left:-9999px" aria-hidden="true"><input type="text" name="website" tabindex="-1" autocomplete="off"></div>';
		$h               .= '<label>Your name<input type="text" name="pname" required autocomplete="name"></label>';
		$h               .= '<label>Phone or email (one is enough)<input type="text" name="pcontact" required autocomplete="email" value="' . esc_attr( $email ) . '"></label>';
		$h               .= '<label>Amount you paid, Rs (optional)<input type="text" name="pamount" inputmode="decimal" autocomplete="off"></label>';
		$h               .= '<div id="icnd-proof-host"></div>';
		$h               .= '<input type="hidden" name="papp" value="' . esc_attr( $app ) . '"><label>UPI reference (optional, filled from the screenshot if we can read it)<input type="text" name="putr" maxlength="30" autocomplete="off" value="' . esc_attr( $ref ) . '"></label>';
		$h               .= '<label>Anything we should know (optional)<input type="text" name="pnote" maxlength="400"></label>';
		$h               .= '<button class="big">Send my payment proof</button></form>' . $js;
		return $h;
	}

	/**
	 * Owner list.
	 */
	public static function page() {
		global $wpdb;
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$t = ICND_DB::table( 'proofs' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( "SELECT * FROM {$t} WHERE status = 'open' ORDER BY id DESC LIMIT 100" );
		?>
		<div class="wrap" style="max-width:760px">
			<h1><?php echo esc_html__( 'Payment proofs', 'impact-connect-nonprofits-donation' ); ?></h1>
			<p class="description"><?php echo esc_html__( 'Sent by donors who paid but have no donation on the site. Check each one against your bank. If the money is there, tap "Create donation from this". Pictures are private: only you can open them here.', 'impact-connect-nonprofits-donation' ); ?></p>
			<?php $ocr = get_option( 'icnd_ocr_fail', array() ); if ( is_array( $ocr ) && $ocr ) : ?>
				<div style="background:#fff8e5;border:1px solid #dba617;border-radius:8px;padding:12px;margin:12px 0">
					<strong><?php echo esc_html( sprintf( /* translators: %d: count */ _n( '%d screenshot read found no reference and awaits review', '%d screenshot reads found no reference and await review', count( $ocr ), 'impact-connect-nonprofits-donation' ), count( $ocr ) ) ); ?></strong>
					<p class="description"><?php echo esc_html__( 'This is the text the phone read from the donor picture. Only you can see it. Use it to improve the reader.', 'impact-connect-nonprofits-donation' ); ?></p>
					<?php
					foreach ( array_slice( $ocr, 0, 10 ) as $o ) :
						?>
						<details style="margin:6px 0"><summary><?php echo esc_html( $o['t'] . ' - ' . $o['s'] ); ?></summary><pre style="white-space:pre-wrap;background:#f6f7f7;padding:8px"><?php echo esc_html( $o['x'] ); ?></pre></details><?php endforeach; ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><input type="hidden" name="action" value="icnd_ocr_clear"><?php wp_nonce_field( 'icnd_ocr_clear' ); ?><button class="button"><?php echo esc_html__( 'Mark all as reviewed', 'impact-connect-nonprofits-donation' ); ?></button></form>
				</div>
			<?php endif; ?>
			<?php
			if ( ! $rows ) :
				?>
				<p><?php echo esc_html__( 'None waiting.', 'impact-connect-nonprofits-donation' ); ?></p><?php endif; ?>
			<?php foreach ( $rows as $r ) : ?>
				<div style="background:#fff;border:1px solid #dcdcde;border-radius:8px;padding:12px;margin:12px 0">
					<strong><?php echo esc_html( $r->name ); ?></strong> &middot; <?php echo esc_html( $r->contact ); ?><br>
					<small><?php echo esc_html( $r->created_at ); ?></small><br>
					<?php echo $r->amount_paise ? esc_html( 'Rs ' . number_format_i18n( $r->amount_paise / 100, 2 ) ) : esc_html__( 'Amount not given', 'impact-connect-nonprofits-donation' ); ?>
					&middot; <?php echo esc_html__( 'Reference:', 'impact-connect-nonprofits-donation' ); ?> <code><?php echo '' !== $r->utr ? esc_html( $r->utr ) : '-'; ?></code>
					<?php
					if ( '' !== $r->utr && ICND_DB::utr_taken( $r->utr, 0 ) ) :
						?>
						<br><span style="color:#b32d2e;font-weight:600"><?php echo esc_html__( 'This reference is already on a donation.', 'impact-connect-nonprofits-donation' ); ?></span><?php endif; ?>
					<?php
					if ( '' !== $r->note ) :
						?>
						<br><em><?php echo esc_html( $r->note ); ?></em><?php endif; ?>
					<?php
					if ( ! empty( $r->flag ) ) :
						?>
						<br><strong style="color:#b32d2e"><?php echo esc_html( 'Check: ' . $r->flag ); ?></strong><?php endif; ?>
					<?php
					if ( '' !== $r->file ) :
						?>
						<br><a href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=icnd_proof_img&id=' . (int) $r->id ), 'icnd_proof_img' ) ); ?>" target="_blank" rel="noopener"><img src="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=icnd_proof_img&id=' . (int) $r->id ), 'icnd_proof_img' ) ); ?>" alt="" style="max-width:220px;max-height:220px;margin-top:8px;border:1px solid #ccc;border-radius:6px"></a><?php endif; ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top:10px;display:flex;gap:8px;flex-wrap:wrap">
						<input type="hidden" name="action" value="icnd_proof_do"><input type="hidden" name="pid" value="<?php echo (int) $r->id; ?>"><?php wp_nonce_field( 'icnd_proof_do' ); ?>
						<button class="button button-primary" name="do" value="create"><?php echo esc_html__( 'Create donation from this', 'impact-connect-nonprofits-donation' ); ?></button>
						<button class="button" name="do" value="dismiss"><?php echo esc_html__( 'Dismiss', 'impact-connect-nonprofits-donation' ); ?></button>
					</form>
				</div>
			<?php endforeach; ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="background:#fff;border:1px solid #c3c4c7;border-radius:8px;padding:10px 14px;margin:10px 0">
				<input type="hidden" name="action" value="icnd_proof_auto"><?php wp_nonce_field( 'icnd_proof_auto' ); ?>
				<label><input type="checkbox" name="on" value="1" <?php checked( get_option( 'icnd_proof_auto' ) ); ?>> <b>Confirm matching proofs automatically.</b></label>
				<span class="description">Also requires Automatic confirming to be on, learning complete and the amount within its limit. Only when a proof's reference, amount and email equal exactly one waiting donation whose reference the donor typed at "I have paid", and a statement file you uploaded has a matching credit recorded for that donation. Bank-email, pasted-text and unknown older matches require manual review. It uses exact reference, amount, email and uniqueness checks, not bank-row donor-name/date tiers. A picture alone never confirms. Everything else waits for you. Every automatic confirmation is listed below.</span>
				<button class="button">Save</button>
			</form>
			<?php
			$tp = ICND_DB::table( 'proofs' );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$auto = $wpdb->get_results( "SELECT * FROM {$tp} WHERE status IN ('auto','matched') ORDER BY id DESC LIMIT 20" );
			if ( $auto ) :
				?>
				<h2><?php echo esc_html__( 'Handled automatically', 'impact-connect-nonprofits-donation' ); ?></h2>
				<p class="description"><?php echo esc_html__( 'Nothing here happens silently. Each line says what was done.', 'impact-connect-nonprofits-donation' ); ?></p>
				<?php foreach ( $auto as $r ) : ?>
					<div style="background:#f6fff6;border:1px solid #b6e0b6;border-radius:8px;padding:10px;margin:8px 0">
						<strong><?php echo esc_html( $r->name ); ?></strong> &middot; <code><?php echo esc_html( $r->utr ); ?></code> &middot; <small><?php echo esc_html( $r->created_at ); ?></small><br>
						<?php echo esc_html( $r->log ); ?>
					</div>
				<?php endforeach; ?>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Create (goes to the pre-filled Record form) or dismiss.
	 */
	public static function act() {
		global $wpdb;
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'impact-connect-nonprofits-donation' ), 403 );
		}
		check_admin_referer( 'icnd_proof_do' );
		$id = isset( $_POST['pid'] ) ? absint( $_POST['pid'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification
		$do = isset( $_POST['do'] ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		if ( 'create' === $do && $id ) {
			wp_safe_redirect( admin_url( 'admin.php?page=icnd-record&proof=' . $id ) );
			exit;
		}
		if ( 'dismiss' === $do && $id ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->update( ICND_DB::table( 'proofs' ), array( 'status' => 'dismissed' ), array( 'id' => $id ) );
		}
		wp_safe_redirect( admin_url( 'admin.php?page=icnd-proofs' ) );
		exit;
	}

	/**
	 * Fetch one open proof.
	 *
	 * @param int $id Proof id.
	 * @return object|null
	 */
	public static function get( $id ) {
		global $wpdb;
		$t = ICND_DB::table( 'proofs' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$t} WHERE id = %d AND status = 'open'", $id ) );
	}

	/**
	 * Mark a proof done.
	 *
	 * @param int $id  Proof id.
	 * @param int $don Donation id.
	 */
	public static function done( $id, $don ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->update(
			ICND_DB::table( 'proofs' ),
			array(
				'status'      => 'done',
				'donation_id' => (int) $don,
			),
			array( 'id' => (int) $id )
		);
	}

	/**
	 * Owner-only picture.
	 */
	public static function image() {
		global $wpdb;
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'impact-connect-nonprofits-donation' ), 403 );
		}
		check_admin_referer( 'icnd_proof_img' );
		$id = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0;
		$t  = ICND_DB::table( 'proofs' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$f = (string) $wpdb->get_var( $wpdb->prepare( "SELECT file FROM {$t} WHERE id = %d", $id ) );
		$p = self::dir() . $f;
		if ( '' === $f || ! preg_match( '/^[A-Za-z0-9]{24}\.(jpg|png|webp)$/', $f ) || ! is_readable( $p ) ) {
			wp_die( esc_html__( 'Not found.', 'impact-connect-nonprofits-donation' ), 404 );
		}
		$mime = array(
			'jpg'  => 'image/jpeg',
			'png'  => 'image/png',
			'webp' => 'image/webp',
		);
		nocache_headers();
		header( 'X-Robots-Tag: noindex' );
		header( 'Content-Type: ' . $mime[ pathinfo( $f, PATHINFO_EXTENSION ) ] );
		header( 'Content-Length: ' . filesize( $p ) );
		readfile( $p ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		exit;
	}
}
