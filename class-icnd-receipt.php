<?php
/**
 * 80G receipt PDF, Pre-ARN use, and the Form 113 helper CSV.
 *
 * @package NonprofitDonations
 */

defined( 'ABSPATH' ) || exit;

/**
 * Receipts and filing helper.
 */
class ICND_Receipt {

	/**
	 * Hooks.
	 */
	public static function init() {
		// The 80G receipt is issued by ICND_Flow after its short hold, so a mistaken confirm can be reversed first.
		add_action( 'admin_post_icnd_export113', array( __CLASS__, 'export113' ) );
		add_action( 'admin_post_icnd_resend', array( __CLASS__, 'resend' ) );
		add_action( 'admin_post_icnd_testmail', array( __CLASS__, 'test_mail' ) );
	}

	/**
	 * Load donation with donor.
	 *
	 * @param int $id Donation id.
	 * @return object|null
	 */
	private static function load( $id ) {
		global $wpdb;
		$d = ICND_DB::table( 'donations' );
		$r = ICND_DB::table( 'donors' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $wpdb->get_row( $wpdb->prepare( "SELECT d.*, r.name AS donor_name, r.email AS donor_email, r.address AS donor_address, r.pan_enc FROM {$d} d LEFT JOIN {$r} r ON r.id = d.donor_id WHERE d.id = %d", $id ) );
	}

	/**
	 * Is the NGO allowed to issue 80G receipts right now?
	 *
	 * @return array|null The verified 80G record, or null.
	 */
	public static function can_issue() {
		return (bool) self::reg80g();
	}

	/**
	 * Verified 80G record or null.
	 *
	 * @return array|null
	 */
	private static function reg80g() {
		$all = ICND_Reg::all();
		if ( empty( $all['80g'] ) || 'verified' !== ICND_Reg::status( $all['80g'] ) ) {
			return null;
		}
		return $all['80g'];
	}

	/**
	 * Issue and email the receipt for a confirmed donation.
	 *
	 * @param int  $id    Donation id.
	 * @param bool $force Send again even if already sent.
	 * @return bool
	 */
	public static function issue( $id, $force = false ) {
		global $wpdb;
		$row = self::load( (int) $id );
		if ( ! $row || 'paid' !== $row->status || ! $row->want_80g || ! is_email( $row->donor_email ) ) {
			return false;
		}
		if ( ! $force && ! empty( $row->receipt_sent_at ) ) {
			return false;
		}
		$reg = self::reg80g();
		if ( ! $reg ) {
			return false; // No verified 80G registration, no 80G receipt.
		}
		if ( '' === ICND_Settings::decrypt( (string) $row->pan_enc ) ) {
			return false; // No donor PAN: plain thank-you only, and no Pre-ARN is used up.
		}
		$t = ICND_DB::table( 'donations' );
		if ( '' === $row->receipt_no ) {
			$row->receipt_no = 'R-' . $row->fy . '-' . $row->id;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( $wpdb->prepare( "UPDATE {$t} SET receipt_no = %s WHERE id = %d", $row->receipt_no, $row->id ) );
		}
		if ( '' === $row->pre_arn ) {
			$row->pre_arn = self::take_pre_arn();
			if ( '' !== $row->pre_arn ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$wpdb->query( $wpdb->prepare( "UPDATE {$t} SET pre_arn = %s WHERE id = %d", $row->pre_arn, $row->id ) );
			}
		}
		$pdf  = self::build_pdf( $row, $reg );
		$dir  = get_temp_dir();
		$file = trailingslashit( $dir ) . 'receipt-' . $row->id . '-' . wp_generate_password( 6, false ) . '.pdf';
		// phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( false === file_put_contents( $file, $pdf ) ) {
			return false;
		}
		$org  = ICND_Settings::get( 'org_name' );
		$sent = ICND_Tpl::send( 'receipt', $row->donor_email, array( 'donor_name' => $row->donor_name ), array( $file ) );
		wp_delete_file( $file );
		if ( $sent ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( $wpdb->prepare( "UPDATE {$t} SET receipt_sent_at = %s WHERE id = %d", current_time( 'mysql' ), $row->id ) );
		}
		return (bool) $sent;
	}

	/**
	 * Admin: send a clearly marked TEST receipt to the notice address, to prove mail delivery.
	 */
	public static function test_mail() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'impact-connect-nonprofits-donation' ), 403 );
		}
		check_admin_referer( 'icnd_testmail' );
		$to = (string) ICND_Settings::get( 'notify_email' );
		$ok = false;
		if ( is_email( $to ) ) {
			$row  = (object) array(
				'id'            => 0,
				'receipt_no'    => 'TEST-0000',
				'paid_at'       => current_time( 'mysql' ),
				'pre_arn'       => '',
				'donor_name'    => 'TEST ONLY - not a real donor',
				'donor_address' => 'Sample address for a test receipt',
				'pan_enc'       => '',
				'amount_paise'  => 100000,
				'mode'          => 'upi',
				'utr'           => '',
			);
			$reg  = array(
				'number'   => 'TEST-NOT-A-REAL-NUMBER',
				'valid_to' => '',
				'pan'      => '',
			);
			$file = trailingslashit( get_temp_dir() ) . 'receipt-test-' . wp_generate_password( 6, false ) . '.pdf';
			// phpcs:ignore WordPress.WP.AlternativeFunctions
			if ( false !== file_put_contents( $file, self::build_pdf( $row, $reg ) ) ) {
				$ok = wp_mail(
					$to,
					__( 'TEST: sample donation receipt', 'impact-connect-nonprofits-donation' ),
					__( 'This is a test email from the Impact Connect Nonprofits Donation plugin. It proves that this website can send email. The attached receipt is a sample with made-up details. It is not a real receipt.', 'impact-connect-nonprofits-donation' ),
					'',
					array( $file )
				);
				wp_delete_file( $file );
			}
		}
		wp_safe_redirect( admin_url( 'admin.php?page=icnd-settings&testmail=' . ( $ok ? 'sent' : 'failed' ) ) );
		exit;
	}

	/**
	 * Admin: send a receipt again.
	 */
	public static function resend() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'impact-connect-nonprofits-donation' ), 403 );
		}
		check_admin_referer( 'icnd_resend' );
		$id = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification
		$ok = $id ? self::issue( $id, true ) : false;
		wp_safe_redirect( admin_url( 'admin.php?page=impact-connect-nonprofits-donation&receipt=' . ( $ok ? 'sent' : 'failed' ) ) );
		exit;
	}

	/**
	 * Take the next unused Pre-ARN from the pasted list.
	 *
	 * @return string
	 */
	private static function take_pre_arn() {
		$s    = ICND_Settings::all();
		$list = preg_split( '/[\s,]+/', (string) $s['pre_arns'], -1, PREG_SPLIT_NO_EMPTY );
		if ( ! $list ) {
			return '';
		}
		$first         = array_shift( $list );
		$s['pre_arns'] = implode( "\n", $list );
		ICND_Settings::save( $s );
		return sanitize_text_field( $first );
	}

	/**
	 * Amount in words, Indian grouping.
	 *
	 * @param int $n Whole rupees.
	 * @return string
	 */
	public static function words( $n ) {
		$n = (int) $n;
		if ( $n <= 0 ) {
			return 'Zero';
		}
		$out = '';
		foreach ( array(
			10000000 => 'Crore',
			100000   => 'Lakh',
			1000     => 'Thousand',
			100      => 'Hundred',
		) as $v => $name ) {
			if ( $n >= $v ) {
				$q    = intdiv( $n, $v );
				$out .= self::words( $q ) . ' ' . $name . ' ';
				$n   -= $q * $v;
			}
		}
		if ( $n > 0 ) {
			$ones = array( '', 'One', 'Two', 'Three', 'Four', 'Five', 'Six', 'Seven', 'Eight', 'Nine', 'Ten', 'Eleven', 'Twelve', 'Thirteen', 'Fourteen', 'Fifteen', 'Sixteen', 'Seventeen', 'Eighteen', 'Nineteen' );
			$tens = array( '', '', 'Twenty', 'Thirty', 'Forty', 'Fifty', 'Sixty', 'Seventy', 'Eighty', 'Ninety' );
			if ( $n < 20 ) {
				$out .= $ones[ $n ];
			} else {
				$out .= $tens[ intdiv( $n, 10 ) ] . ( $n % 10 ? ' ' . $ones[ $n % 10 ] : '' );
			}
		}
		return trim( $out );
	}

	/**
	 * Make text safe for a standard PDF font.
	 *
	 * @param string $t Text.
	 * @return string
	 */
	private static function clean( $t ) {
		$t = remove_accents( (string) $t );
		$t = preg_replace( '/[^\x20-\x7E]/', '?', $t );
		return str_replace( array( '\\', '(', ')' ), array( '\\\\', '\\(', '\\)' ), $t );
	}

	/**
	 * Returns the receipt logo image data, if set.
	 *
	 * @return string
	 */
	private static function logo_image() {
		$lg = ICND_Settings::logo();
		if ( ! $lg || ! function_exists( 'imagecreatefromstring' ) || ! function_exists( 'gzcompress' ) ) {
			return null;
		}
		$raw = @file_get_contents( $lg['path'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors
		$im  = $raw ? @imagecreatefromstring( $raw ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( ! $im ) {
			return null;
		}
		$w = imagesx( $im );
		$h = imagesy( $im );
		if ( $w < 1 || $h < 1 ) {
			return null;
		}
		$k  = min( 1, 300 / max( $w, $h ) );
		$nw = max( 1, (int) round( $w * $k ) );
		$nh = max( 1, (int) round( $h * $k ) );
		$cv = imagecreatetruecolor( $nw, $nh );
		imagefill( $cv, 0, 0, imagecolorallocate( $cv, 255, 255, 255 ) );
		imagecopyresampled( $cv, $im, 0, 0, 0, 0, $nw, $nh, $w, $h );
		$data = '';
		for ( $y = 0; $y < $nh; $y++ ) {
			for ( $x = 0; $x < $nw; $x++ ) {
				$p     = imagecolorat( $cv, $x, $y );
				$data .= chr( ( $p >> 16 ) & 255 ) . chr( ( $p >> 8 ) & 255 ) . chr( $p & 255 );
			}
		}
		return array(
			'w'    => $nw,
			'h'    => $nh,
			'data' => gzcompress( $data, 6 ),
		);
	}

	/**
	 * Builds the 80G receipt PDF.
	 *
	 * @param object $row Donation row.
	 * @param array  $reg 80G registry data.
	 * @return string
	 */
	private static function build_pdf( $row, $reg ) {
		$s      = ICND_Settings::all();
		$pan    = ICND_Settings::decrypt( (string) $row->pan_enc );
		$rs     = (int) floor( $row->amount_paise / 100 );
		$ac     = ltrim( ICND_Settings::brand_color(), '#' );
		$img    = self::logo_image();
		$rgb    = sprintf( '%.3f %.3f %.3f', hexdec( substr( $ac, 0, 2 ) ) / 255, hexdec( substr( $ac, 2, 2 ) ) / 255, hexdec( substr( $ac, 4, 2 ) ) / 255 );
		$tint   = sprintf( '%.3f %.3f %.3f', 0.93 + 0.07 * hexdec( substr( $ac, 0, 2 ) ) / 255, 0.93 + 0.07 * hexdec( substr( $ac, 2, 2 ) ) / 255, 0.93 + 0.07 * hexdec( substr( $ac, 4, 2 ) ) / 255 );
		$sample = ( 0 === strpos( (string) $row->receipt_no, 'SAMPLE' ) || 0 === strpos( (string) $row->receipt_no, 'TEST' ) );
		$c      = '';
		$rect   = function ( $x, $y, $w, $h, $fill, $stroke = '' ) use ( &$c ) {
			$c .= "q\n" . $fill . " rg\n" . ( '' !== $stroke ? $stroke . " RG 0.8 w\n" : '' ) . sprintf( "%.1f %.1f %.1f %.1f re %s\nQ\n", $x, $y, $w, $h, '' !== $stroke ? 'B' : 'f' );
		};
		$text   = function ( $x, $y, $size, $bold, $str, $col = '0.12 0.14 0.18' ) use ( &$c ) {
			$c .= sprintf( "BT /F%d %d Tf %s rg %.1f %.1f Td (%s) Tj ET\n", $bold ? 2 : 1, $size, $col, $x, $y, self::clean( $str ) );
		};
		$wrap   = function ( $x, $y, $size, $bold, $str, $width, $col = '0.12 0.14 0.18', $lead = 0 ) use ( &$text ) {
			$lead = $lead ? $lead : $size + 4;
			foreach ( explode( "\n", wordwrap( (string) $str, max( 10, (int) ( $width / ( $size * 0.52 ) ) ), "\n", true ) ) as $ln ) {
				$text( $x, $y, $size, $bold, $ln, $col );
				$y -= $lead;
			}
			return $y;
		};
		$grey   = '0.42 0.45 0.50';
		// Header band.
		$rect( 0, 752, 595, 90, $rgb );
		$hx = 40;
		if ( $img ) {
			$rect( 40, 764, 64, 64, '1 1 1' );
			$k  = min( 56 / $img['w'], 56 / $img['h'] );
			$iw = $img['w'] * $k;
			$ih = $img['h'] * $k;
			$c .= sprintf( "q %.1f 0 0 %.1f %.1f %.1f cm /Im1 Do Q\n", $iw, $ih, 40 + ( 64 - $iw ) / 2, 764 + ( 64 - $ih ) / 2 );
			$hx = 120;
		}
		$text( $hx, 810, 22, 1, $s['org_name'], '1 1 1' );
		$yy = 794;
		if ( '' !== $s['org_address'] ) {
			$yy = $wrap( $hx, $yy, 10, 0, $s['org_address'], 555 - $hx, '1 1 1' );
		}
		if ( ! empty( $reg['pan'] ) ) {
			$text( $hx, $yy, 10, 0, 'Organisation PAN: ' . $reg['pan'], '1 1 1' );
		}
		// Title and meta.
		$text( 40, 706, 24, 1, 'Donation receipt' );
		$text( 40, 686, 11, 0, 'Thank you for standing with us.', $grey );
		$rect( 330, 668, 225, 56, $tint );
		$text( 342, 708, 8, 1, 'RECEIPT NO', $grey );
		$text( 342, 692, 13, 1, (string) $row->receipt_no );
		$text( 342, 677, 9, 0, 'Date: ' . gmdate( 'd M Y', strtotime( $row->paid_at ) ), $grey );
		if ( $sample ) {
			$rect( 40, 640, 515, 20, '1 0.95 0.80', '0.85 0.60 0.10' );
			$text( 50, 646, 10, 1, 'SAMPLE ONLY - made-up details, not a real receipt, no tax value.', '0.55 0.30 0.02' );
		}
		// Amount card.
		$rect( 40, 540, 515, 84, $tint );
		$rect( 40, 540, 6, 84, $rgb );
		$text( 62, 604, 9, 1, 'AMOUNT RECEIVED', $grey );
		$text( 62, 570, 32, 1, 'Rs. ' . number_format( $rs ) . '/-', $rgb );
		$wrap( 62, 551, 10, 0, 'Rupees ' . self::words( $rs ) . ' only', 480, $grey );
		// Two cards: donor and donation.
		$card   = function ( $x, $title, $rows ) use ( &$rect, &$text, &$wrap, $grey ) {
			$rect( $x, 370, 250, 150, '1 1 1', '0.85 0.87 0.90' );
			$text( $x + 14, 500, 9, 1, $title, $grey );
			$y = 482;
			foreach ( $rows as $r ) {
				$text( $x + 14, $y, 8, 0, strtoupper( $r[0] ), $grey );
				$y  = $wrap( $x + 14, $y - 13, 11, 0, $r[1], 222, '0.12 0.14 0.18', 14 );
				$y -= 6;
			}
		};
		$d_rows = array( array( 'Name', (string) $row->donor_name ) );
		if ( '' !== (string) $row->donor_address ) {
			$d_rows[] = array( 'Address', (string) $row->donor_address );
		}
		$d_rows[] = array( 'PAN', '' !== $pan ? $pan : 'Not given' );
		$card( 40, 'RECEIVED WITH THANKS FROM', $d_rows );
		$mode   = 'upi' === $row->mode ? 'UPI (direct to the organisation)' : 'Online';
		$p_rows = array( array( 'Mode', $mode ) );
		if ( '' !== (string) $row->utr ) {
			$p_rows[] = array( 'Payment reference', (string) $row->utr );
		}
		$p_rows[] = array( 'Donation no', 'DON-' . (int) $row->id );
		if ( '' !== (string) $row->pre_arn ) {
			$p_rows[] = array( 'Pre-ARN', (string) $row->pre_arn );
		}
		$card( 305, 'DONATION DETAILS', $p_rows );
		// Registration.
		$rect( 40, 272, 515, 80, '1 1 1', '0.85 0.87 0.90' );
		$text( 54, 332, 9, 1, '80G APPROVAL', $grey );
		$text( 54, 312, 8, 0, 'APPROVAL NUMBER', $grey );
		$text( 54, 297, 12, 1, (string) $reg['number'] );
		if ( '' !== (string) $reg['valid_to'] ) {
			$text( 305, 312, 8, 0, 'VALID UP TO', $grey );
			$text( 305, 297, 12, 1, (string) $reg['valid_to'] );
		}
		$text( 54, 281, 9, 0, 'Approval number as given by the organisation.', $grey );
		// Tax wording.
		$wrap( 40, 248, 9, 0, 'The deduction, if any, is as per the approval above and the Income-tax law in force. Please keep this receipt for your records.', 515, $grey, 13 );
		$c .= "0.5 0.5 0.5 RG 0.5 w 40 200 m 555 200 l S\n";
		$text( 40, 182, 10, 1, 'With thanks, ' . $s['org_name'] );
		$text( 40, 167, 8, 0, 'This receipt is generated by the organisation\'s donation page and needs no signature.', $grey );

		$objs   = array();
		$objs[] = '<< /Type /Catalog /Pages 2 0 R >>';
		$objs[] = '<< /Type /Pages /Kids [3 0 R] /Count 1 >>';
		$objs[] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Contents 4 0 R /Resources << /Font << /F1 5 0 R /F2 6 0 R >>' . ( $img ? ' /XObject << /Im1 7 0 R >>' : '' ) . ' >> >>';
		$objs[] = '<< /Length ' . strlen( $c ) . " >>\nstream\n" . $c . 'endstream';
		$objs[] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
		$objs[] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';
		if ( $img ) {
			$objs[] = '<< /Type /XObject /Subtype /Image /Width ' . $img['w'] . ' /Height ' . $img['h'] . ' /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /FlateDecode /Length ' . strlen( $img['data'] ) . " >>\nstream\n" . $img['data'] . "\nendstream";
		}
		$pdf = "%PDF-1.4\n";
		$off = array();
		foreach ( $objs as $i => $o ) {
			$off[] = strlen( $pdf );
			$pdf  .= ( $i + 1 ) . " 0 obj\n" . $o . "\nendobj\n";
		}
		$x    = strlen( $pdf );
		$pdf .= "xref\n0 " . ( count( $objs ) + 1 ) . "\n0000000000 65535 f \n";
		foreach ( $off as $o ) {
			$pdf .= sprintf( "%010d 00000 n \n", $o );
		}
		$pdf .= 'trailer << /Size ' . ( count( $objs ) + 1 ) . ' /Root 1 0 R >>' . "\nstartxref\n" . $x . "\n%%EOF";
		return $pdf;
	}

	/**
	 * Form 113 helper CSV: 12 columns in the portal template order. Check against the portal's current template before upload.
	 */
	public static function export113() {
		global $wpdb;
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'impact-connect-nonprofits-donation' ), 403 );
		}
		check_admin_referer( 'icnd_export113' );
		$fy = isset( $_GET['fy'] ) ? sanitize_text_field( wp_unslash( $_GET['fy'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		if ( ! preg_match( '/^\d{4}-\d{2}$/', $fy ) ) {
			$fy = ICND_DB::fy_for( current_time( 'mysql' ) );
		}
		$s   = ICND_Settings::all();
		$reg = ICND_Reg::all();
		$urn = ! empty( $reg['80g']['number'] ) ? $reg['80g']['number'] : '';
		$d   = ICND_DB::table( 'donations' );
		$r   = ICND_DB::table( 'donors' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows     = $wpdb->get_results( $wpdb->prepare( "SELECT d.id, d.donor_id, d.amount_paise, d.paid_at, d.pre_arn, r.name, r.address, r.pan_enc FROM {$d} d JOIN {$r} r ON r.id = d.donor_id WHERE d.status = 'paid' AND d.want_80g = 1 AND d.fy = %s ORDER BY d.paid_at ASC LIMIT 25000", $fy ) );
		$out_rows = array();
		$agg      = array();
		foreach ( $rows as $x ) {
			$pan = ICND_Settings::decrypt( (string) $x->pan_enc );
			if ( '' !== $x->pre_arn ) {
				$out_rows[] = array( $x->pre_arn, $pan, $x->paid_at, $x->name, $x->address, (int) $x->amount_paise );
				continue;
			}
			$k = $x->donor_id;
			if ( ! isset( $agg[ $k ] ) ) {
				$agg[ $k ] = array( '', $pan, $x->paid_at, $x->name, $x->address, 0 );
			}
			$agg[ $k ][5] += (int) $x->amount_paise;
		}
		$out_rows = array_merge( $out_rows, array_values( $agg ) );
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="form113-helper-' . $fy . '.csv"' );
		$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		fputcsv( $out, array( 'Sl. No.', 'Pre Acknowledgement Number', 'ID Code', 'Unique Identification Number', 'Section Code', 'Unique Registration Number', 'Date of Issuance', 'Name of donor', 'Address of donor', 'Donation Type', 'Mode of receipt', 'Amount of donation (INR)' ) );
		$i = 0;
		foreach ( $out_rows as $o ) {
			++$i;
			fputcsv(
				$out,
				array(
					$i,
					ICND_Admin::csv_safe( $o[0] ),
					ICND_Admin::csv_safe( $s['f113_id_code'] ),
					ICND_Admin::csv_safe( $o[1] ),
					ICND_Admin::csv_safe( $s['f113_section'] ),
					ICND_Admin::csv_safe( $urn ),
					gmdate( 'd/m/Y', strtotime( $o[2] ) ),
					ICND_Admin::csv_safe( $o[3] ),
					ICND_Admin::csv_safe( $o[4] ),
					ICND_Admin::csv_safe( $s['f113_type'] ),
					ICND_Admin::csv_safe( $s['f113_mode'] ),
					number_format( $o[5] / 100, 2, '.', '' ),
				)
			);
		}
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		exit;
	}
}
