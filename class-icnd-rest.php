<?php
/**
 * REST routes: donate, upi-submit, repeat and preference helpers.
 *
 * @package Nonprofit_Donations
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Public donation endpoints. A donation is confirmed only by the owner, or by the
 * bank-statement match rules, never by the donor's own request.
 */
class ICND_REST {

	const NS         = 'impact-connect-nonprofits-donation/v1';
	const MIN_RUPEES = 1;

	/**
	 * Indian states and union territories.
	 *
	 * @return string[]
	 */
	/** Suggestions only: any city typed by the donor is accepted. */
	public static function cities() {
		return array( 'Mumbai', 'Delhi', 'New Delhi', 'Bengaluru', 'Hyderabad', 'Ahmedabad', 'Chennai', 'Kolkata', 'Pune', 'Jaipur', 'Surat', 'Lucknow', 'Kanpur', 'Nagpur', 'Indore', 'Thane', 'Bhopal', 'Visakhapatnam', 'Patna', 'Vadodara', 'Ghaziabad', 'Ludhiana', 'Agra', 'Nashik', 'Faridabad', 'Meerut', 'Rajkot', 'Varanasi', 'Srinagar', 'Aurangabad', 'Dhanbad', 'Amritsar', 'Navi Mumbai', 'Prayagraj', 'Ranchi', 'Howrah', 'Coimbatore', 'Jabalpur', 'Gwalior', 'Vijayawada', 'Jodhpur', 'Madurai', 'Raipur', 'Kota', 'Guwahati', 'Chandigarh', 'Solapur', 'Hubli', 'Mysuru', 'Tiruchirappalli', 'Bareilly', 'Aligarh', 'Tiruppur', 'Gurugram', 'Moradabad', 'Jalandhar', 'Bhubaneswar', 'Salem', 'Warangal', 'Guntur', 'Bhiwandi', 'Saharanpur', 'Gorakhpur', 'Bikaner', 'Amravati', 'Noida', 'Jamshedpur', 'Bhilai', 'Cuttack', 'Firozabad', 'Kochi', 'Thiruvananthapuram', 'Kozhikode', 'Thrissur', 'Dehradun', 'Durgapur', 'Asansol', 'Nanded', 'Kolhapur', 'Ajmer', 'Gulbarga', 'Jamnagar', 'Ujjain', 'Loni', 'Siliguri', 'Jhansi', 'Ulhasnagar', 'Nellore', 'Jammu', 'Belagavi', 'Mangaluru', 'Tirunelveli', 'Gaya', 'Udaipur', 'Mathura', 'Bokaro', 'Rourkela', 'Shimla', 'Panaji', 'Puducherry', 'Imphal', 'Shillong', 'Gangtok', 'Itanagar', 'Aizawl', 'Kohima', 'Agartala', 'Port Blair', 'Tirupati', 'Rajahmundry', 'Kakinada', 'Karimnagar', 'Nizamabad', 'Vellore', 'Erode', 'Thanjavur', 'Panipat', 'Karnal', 'Rohtak', 'Hisar', 'Patiala', 'Bathinda', 'Haridwar', 'Roorkee', 'Muzaffarpur', 'Bhagalpur', 'Darbhanga', 'Sambalpur', 'Berhampur', 'Bilaspur', 'Anand', 'Bhavnagar', 'Gandhinagar', 'Sangli', 'Satara', 'Latur', 'Akola', 'Dhule', 'Jalgaon', 'Ratlam', 'Sagar', 'Satna', 'Rewa', 'Alwar', 'Bhilwara', 'Sikar' );
	}

	/** City suggestions per state (suggestions only). */
	public static function cities_by_state() {
		return array(
			'Maharashtra'                 => array( 'Mumbai', 'Pune', 'Nagpur', 'Thane', 'Nashik', 'Navi Mumbai', 'Aurangabad', 'Solapur', 'Bhiwandi', 'Amravati', 'Nanded', 'Kolhapur', 'Ulhasnagar', 'Sangli', 'Satara', 'Latur', 'Akola', 'Dhule', 'Jalgaon', 'Loni' ),
			'Delhi'                       => array( 'Delhi', 'New Delhi' ),
			'Karnataka'                   => array( 'Bengaluru', 'Hubli', 'Mysuru', 'Belagavi', 'Mangaluru', 'Gulbarga' ),
			'Telangana'                   => array( 'Hyderabad', 'Warangal', 'Karimnagar', 'Nizamabad' ),
			'Gujarat'                     => array( 'Ahmedabad', 'Surat', 'Vadodara', 'Rajkot', 'Jamnagar', 'Bhavnagar', 'Gandhinagar', 'Anand' ),
			'Tamil Nadu'                  => array( 'Chennai', 'Coimbatore', 'Madurai', 'Tiruchirappalli', 'Tiruppur', 'Salem', 'Tirunelveli', 'Vellore', 'Erode', 'Thanjavur' ),
			'West Bengal'                 => array( 'Kolkata', 'Howrah', 'Durgapur', 'Asansol', 'Siliguri' ),
			'Rajasthan'                   => array( 'Jaipur', 'Jodhpur', 'Kota', 'Bikaner', 'Ajmer', 'Udaipur', 'Alwar', 'Bhilwara', 'Sikar' ),
			'Uttar Pradesh'               => array( 'Lucknow', 'Kanpur', 'Ghaziabad', 'Agra', 'Meerut', 'Varanasi', 'Prayagraj', 'Bareilly', 'Aligarh', 'Moradabad', 'Saharanpur', 'Gorakhpur', 'Noida', 'Firozabad', 'Jhansi', 'Mathura' ),
			'Madhya Pradesh'              => array( 'Indore', 'Bhopal', 'Jabalpur', 'Gwalior', 'Ujjain', 'Ratlam', 'Sagar', 'Satna', 'Rewa' ),
			'Andhra Pradesh'              => array( 'Visakhapatnam', 'Vijayawada', 'Guntur', 'Nellore', 'Tirupati', 'Rajahmundry', 'Kakinada' ),
			'Bihar'                       => array( 'Patna', 'Gaya', 'Muzaffarpur', 'Bhagalpur', 'Darbhanga' ),
			'Punjab'                      => array( 'Ludhiana', 'Amritsar', 'Jalandhar', 'Patiala', 'Bathinda' ),
			'Haryana'                     => array( 'Faridabad', 'Gurugram', 'Panipat', 'Karnal', 'Rohtak', 'Hisar' ),
			'Jharkhand'                   => array( 'Ranchi', 'Dhanbad', 'Jamshedpur', 'Bokaro' ),
			'Odisha'                      => array( 'Bhubaneswar', 'Cuttack', 'Rourkela', 'Sambalpur', 'Berhampur' ),
			'Chhattisgarh'                => array( 'Raipur', 'Bhilai', 'Bilaspur' ),
			'Assam'                       => array( 'Guwahati' ),
			'Kerala'                      => array( 'Kochi', 'Thiruvananthapuram', 'Kozhikode', 'Thrissur' ),
			'Uttarakhand'                 => array( 'Dehradun', 'Haridwar', 'Roorkee' ),
			'Chandigarh'                  => array( 'Chandigarh' ),
			'Jammu and Kashmir'           => array( 'Srinagar', 'Jammu' ),
			'Himachal Pradesh'            => array( 'Shimla' ),
			'Goa'                         => array( 'Panaji' ),
			'Puducherry'                  => array( 'Puducherry' ),
			'Manipur'                     => array( 'Imphal' ),
			'Meghalaya'                   => array( 'Shillong' ),
			'Sikkim'                      => array( 'Gangtok' ),
			'Arunachal Pradesh'           => array( 'Itanagar' ),
			'Mizoram'                     => array( 'Aizawl' ),
			'Nagaland'                    => array( 'Kohima' ),
			'Tripura'                     => array( 'Agartala' ),
			'Andaman and Nicobar Islands' => array( 'Port Blair' ),
		);
	}

	/**
	 * Returns the list of Indian states and union territories for dropdowns.
	 *
	 * @return array
	 */
	public static function states() {
		return array( 'Andhra Pradesh', 'Arunachal Pradesh', 'Assam', 'Bihar', 'Chhattisgarh', 'Goa', 'Gujarat', 'Haryana', 'Himachal Pradesh', 'Jharkhand', 'Karnataka', 'Kerala', 'Madhya Pradesh', 'Maharashtra', 'Manipur', 'Meghalaya', 'Mizoram', 'Nagaland', 'Odisha', 'Punjab', 'Rajasthan', 'Sikkim', 'Tamil Nadu', 'Telangana', 'Tripura', 'Uttar Pradesh', 'Uttarakhand', 'West Bengal', 'Andaman and Nicobar Islands', 'Chandigarh', 'Dadra and Nagar Haveli and Daman and Diu', 'Delhi', 'Jammu and Kashmir', 'Ladakh', 'Lakshadweep', 'Puducherry', 'Outside India' );
	}

	const MAX_RUPEES = 1000000;

	/**
	 * Hook in.
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	/**
	 * Register routes. Donors are not logged in, so these are public by design;
	 * each handler validates its own input and signatures.
	 */
	public static function routes() {
		register_rest_route(
			self::NS,
			'/donate',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'donate' ),
				'permission_callback' => '__return_true',
			)
		);
		register_rest_route(
			self::NS,
			'/repeat-info',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'repeat_info' ),
				'permission_callback' => '__return_true',
			)
		);
		register_rest_route(
			self::NS,
			'/repeat',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'repeat_gift' ),
				'permission_callback' => '__return_true',
			)
		);
		register_rest_route(
			self::NS,
			'/use-pref',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'use_pref' ),
				'permission_callback' => '__return_true',
			)
		);
		register_rest_route(
			self::NS,
			'/upi-submit',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'upi_submit' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * Check and bump a per-IP rate limit.
	 *
	 * @return bool True when allowed.
	 */
	private static function rate_ok() {
		$ip  = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : 'x';
		$key = 'icnd_rl_' . md5( $ip );
		$n   = (int) get_transient( $key );
		if ( $n >= 10 ) {
			return false;
		}
		set_transient( $key, $n + 1, 10 * MINUTE_IN_SECONDS );
		return true;
	}

	/**
	 * Start a donation.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function donate( WP_REST_Request $req ) {
		// Honeypot and time trap: bots fill the hidden field or post instantly.
		if ( '' !== (string) $req->get_param( 'website' ) ) {
			return new WP_Error( 'icnd_spam', __( 'Could not process this form.', 'impact-connect-nonprofits-donation' ), array( 'status' => 400 ) );
		}
		$started = (int) $req->get_param( 'ts' );
		if ( $started > 0 && ( time() - $started ) < 3 ) {
			return new WP_Error( 'icnd_fast', __( 'Please take a moment and try again.', 'impact-connect-nonprofits-donation' ), array( 'status' => 429 ) );
		}
		if ( ! self::rate_ok() ) {
			return new WP_Error( 'icnd_rate', __( 'Too many attempts. Please try again in a few minutes.', 'impact-connect-nonprofits-donation' ), array( 'status' => 429 ) );
		}

		$rupees = absint( $req->get_param( 'amount' ) );
		if ( $rupees < self::MIN_RUPEES || $rupees > self::MAX_RUPEES ) {
			/* translators: 1: minimum rupees, 2: maximum rupees */
			return new WP_Error( 'icnd_amount', sprintf( __( 'Please enter an amount between Rs %1$d and Rs %2$d.', 'impact-connect-nonprofits-donation' ), self::MIN_RUPEES, self::MAX_RUPEES ), array( 'status' => 400 ) );
		}
		$name  = sanitize_text_field( (string) $req->get_param( 'name' ) );
		$email = sanitize_email( (string) $req->get_param( 'email' ) );
		$phone = preg_replace( '/[^0-9+]/', '', (string) $req->get_param( 'phone' ) );
		if ( '' === $name || ! is_email( $email ) ) {
			return new WP_Error( 'icnd_donor', __( 'Please enter your name and a valid email.', 'impact-connect-nonprofits-donation' ), array( 'status' => 400 ) );
		}
		$city  = sanitize_text_field( (string) $req->get_param( 'city' ) );
		$state = sanitize_text_field( (string) $req->get_param( 'state' ) );
		foreach ( self::states() as $known ) {
			if ( 0 === strcasecmp( $state, $known ) ) {
				$state = $known;
				break;
			}
		}
		if ( strlen( $city ) < 2 || ! in_array( $state, self::states(), true ) ) {
			return new WP_Error( 'icnd_location', __( 'Please enter your city and choose your state.', 'impact-connect-nonprofits-donation' ), array( 'status' => 400 ) );
		}
		$pincode = preg_replace( '/\s+/', '', sanitize_text_field( (string) $req->get_param( 'pincode' ) ) );
		if ( 'Outside India' === $state ) {
			$pincode = substr( $pincode, 0, 10 );
		} elseif ( null === $req->get_param( 'pincode' ) ) {
			$pincode = ''; // An older cached form that has no pincode field: do not block the donor.
		} elseif ( ! preg_match( '/^[1-9][0-9]{5}$/', $pincode ) ) {
			return new WP_Error( 'icnd_pincode', __( 'Please enter a valid 6-digit pincode.', 'impact-connect-nonprofits-donation' ), array( 'status' => 400 ) );
		}
		if ( ! rest_sanitize_boolean( $req->get_param( 'consent' ) ) ) {
			return new WP_Error( 'icnd_consent', __( 'Please tick the consent box to continue.', 'impact-connect-nonprofits-donation' ), array( 'status' => 400 ) );
		}
		$want_80g = rest_sanitize_boolean( $req->get_param( 'want_80g' ) );
		$pan_enc  = null;
		$address  = '';
		if ( $want_80g ) {
			$address = sanitize_textarea_field( (string) $req->get_param( 'address' ) );
			if ( strlen( $address ) < 10 ) {
				return new WP_Error( 'icnd_address', __( 'For an 80G receipt please enter your full address.', 'impact-connect-nonprofits-donation' ), array( 'status' => 400 ) );
			}
			$address = substr( $address, 0, 400 );
			$pan     = strtoupper( preg_replace( '/\s+/', '', (string) $req->get_param( 'pan' ) ) );
			if ( ! preg_match( '/^[A-Z]{3}[PCHFATBLJG][A-Z][0-9]{4}[A-Z]$/', $pan ) ) {
				return new WP_Error( 'icnd_pan', __( 'For an 80G receipt please enter a valid PAN (like ABCPE1234F).', 'impact-connect-nonprofits-donation' ), array( 'status' => 400 ) );
			}
			$pan_enc = ICND_Settings::encrypt( $pan );
		}

		$upi   = ICND_Settings::upi();
		$bank  = ICND_Flow::bank();
		if ( $upi && $bank && 'only' === $bank['mode'] ) {
			$upi = null; // UPI paused by the owner: bank transfer only.
		}
		if ( ! $upi && ! $bank ) {
			return new WP_Error( 'icnd_unverified', __( 'Donations are not open yet.', 'impact-connect-nonprofits-donation' ), array( 'status' => 503 ) );
		}
		$mode     = 'upi';
		$donor_id = ICND_DB::add_donor(
			array(
				'name'    => $name,
				'email'   => $email,
				'phone'   => substr( $phone, 0, 20 ),
				'city'    => substr( $city, 0, 120 ),
				'state'   => $state,
				'pincode' => $pincode,
				'pan_enc' => $pan_enc,
				'address' => $address,
			)
		);
		$don_id   = ICND_DB::add_donation(
			array(
				'donor_id'       => $donor_id,
				'amount_paise'   => $rupees * 100,
				'mode'           => $mode,
				'status'         => 'pending',
				'campaign'       => self::clean_campaign( (string) $req->get_param( 'campaign' ) ),
				'want_80g'       => $want_80g,
				'repeat_monthly' => rest_sanitize_boolean( $req->get_param( 'monthly' ) ) && '' !== $email,
				'page_url'       => self::clean_path( (string) $req->get_param( 'page' ) ),
			)
		);

		return rest_ensure_response( self::upi_payload( $don_id, $rupees, $upi, $bank ) );
	}

	/**
	 * Only a real published cause key, or nothing.
	 *
	 * @param string $c Campaign from the form.
	 * @return string
	 */
	private static function clean_campaign( $c ) {
		$c = sanitize_text_field( $c );
		if ( preg_match( '/^cause-(\d+)$/', $c, $m ) && ICND_Cause::CPT === get_post_type( (int) $m[1] ) && 'publish' === get_post_status( (int) $m[1] ) ) {
			return $c;
		}
		return '';
	}

	/**
	 * A site-relative path of the donate page, so reminder links come back to the same page.
	 *
	 * @param string $p Path.
	 * @return string
	 */
	private static function clean_path( $p ) {
		$p = (string) wp_parse_url( $p, PHP_URL_PATH );
		if ( '' === $p || '/' !== $p[0] || 0 === strpos( $p, '//' ) || preg_match( '/[^A-Za-z0-9\/_.~%-]/', $p ) ) {
			return '';
		}
		return substr( $p, 0, 255 );
	}

	/**
	 * The UPI / bank payload for a pending donation, with its short-lived token.
	 *
	 * @param int        $don_id Donation id.
	 * @param int        $rupees Amount.
	 * @param array|null $upi    UPI settings.
	 * @param array|null $bank   Bank settings.
	 * @return array
	 */
	private static function upi_payload( $don_id, $rupees, $upi, $bank ) {
		$token = wp_generate_password( 24, false );
		set_transient( 'icnd_upi_' . $don_id, $token, DAY_IN_SECONDS );
		$ref  = 'DON-' . $don_id;
		$link = ! $upi ? '' : 'upi://pay?' . http_build_query(
			array(
				'pa' => $upi['vpa'],
				'pn' => $upi['name'],
				'am' => number_format( $rupees, 2, '.', '' ),
				'cu' => 'INR',
				'tn' => $ref,
			),
			'',
			'&',
			PHP_QUERY_RFC3986
		);
		return array(
			'mode'        => 'upi',
			'donation_id' => $don_id,
			'token'       => $token,
			'upi_link'    => $link,
			'vpa'         => $upi ? $upi['vpa'] : '',
			'bank'        => $bank ? array(
				'name'   => $bank['name'],
				'no'     => $bank['no'],
				'ifsc'   => $bank['ifsc'],
				'bank'   => $bank['bank'],
				'branch' => $bank['branch'],
			) : null,
			'ref'         => $ref,
			'amount'      => $rupees,
		);
	}

	/**
	 * Find a paid monthly-reminder donation by its id-token key.
	 *
	 * @param string $key id-token.
	 * @return object|null
	 */
	private static function repeat_row( $key ) {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '0';
		$rk = 'icnd_rr_' . md5( $ip );
		$n  = (int) get_transient( $rk );
		set_transient( $rk, $n + 1, HOUR_IN_SECONDS );
		if ( $n > 40 || ! preg_match( '/^(\d+)-([A-Za-z0-9]{10,24})$/', $key, $m ) ) {
			return null;
		}
		$row = ICND_DB::get_donation( (int) $m[1] );
		if ( ! $row || ! hash_equals( (string) $row->status_token, $m[2] ) || 'paid' !== $row->status || empty( $row->repeat_monthly ) ) {
			return null;
		}
		return $row;
	}

	/**
	 * What the monthly link is for, so the page can show it before anything is created.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function repeat_info( WP_REST_Request $req ) {
		$row = self::repeat_row( (string) $req->get_param( 'key' ) );
		if ( ! $row ) {
			return new WP_Error( 'icnd_repeat', __( 'This reminder link is not valid any more.', 'impact-connect-nonprofits-donation' ), array( 'status' => 404 ) );
		}
		$cause = '';
		if ( preg_match( '/^cause-(\d+)$/', (string) $row->campaign, $m ) ) {
			$cause = get_the_title( (int) $m[1] );
		}
		return rest_ensure_response(
			array(
				'amount' => (int) ( $row->amount_paise / 100 ),
				'cause'  => $cause,
			)
		);
	}

	/**
	 * Start this month's donation from a reminder link: same donor, amount and cause, new pending donation.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function repeat_gift( WP_REST_Request $req ) {
		$row = self::repeat_row( (string) $req->get_param( 'key' ) );
		if ( ! $row ) {
			return new WP_Error( 'icnd_repeat', __( 'This reminder link is not valid any more.', 'impact-connect-nonprofits-donation' ), array( 'status' => 404 ) );
		}
		$upi  = ICND_Settings::upi();
		$bank = ICND_Flow::bank();
		if ( $upi && $bank && 'only' === $bank['mode'] ) {
			$upi = null;
		}
		if ( ! $upi && ! $bank ) {
			return new WP_Error( 'icnd_unverified', __( 'Donations are not open yet.', 'impact-connect-nonprofits-donation' ), array( 'status' => 503 ) );
		}
		// One new donation per reminder: the reminder is spent once its donation is created.
		global $wpdb;
		$t = ICND_DB::table( 'donations' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$won = $wpdb->query( $wpdb->prepare( "UPDATE {$t} SET repeat_monthly = 0 WHERE id = %d AND repeat_monthly = 1", $row->id ) );
		if ( ! $won ) {
			return new WP_Error( 'icnd_repeat', __( 'This reminder link was already used.', 'impact-connect-nonprofits-donation' ), array( 'status' => 409 ) );
		}
		$don_id = ICND_DB::add_donation(
			array(
				'donor_id'       => (int) $row->donor_id,
				'amount_paise'   => (int) $row->amount_paise,
				'mode'           => 'upi',
				'status'         => 'pending',
				'campaign'       => (string) $row->campaign,
				'want_80g'       => ! empty( $row->want_80g ),
				'repeat_monthly' => true,
				'page_url'       => (string) $row->page_url,
			)
		);
		return rest_ensure_response( self::upi_payload( $don_id, (int) ( $row->amount_paise / 100 ), $upi, $bank ) );
	}

	/**
	 * Donor says they paid and gives the UPI reference. Goes to pending verification.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function upi_submit( WP_REST_Request $req ) {
		if ( ! ICND_Settings::upi() ) {
			return new WP_Error( 'icnd_mode', __( 'UPI payments are off.', 'impact-connect-nonprofits-donation' ), array( 'status' => 400 ) );
		}
		$id    = absint( $req->get_param( 'donation_id' ) );
		$token = (string) $req->get_param( 'token' );
		$known = get_transient( 'icnd_upi_' . $id );
		if ( ! $known || ! hash_equals( (string) $known, $token ) ) {
			return new WP_Error( 'icnd_token', __( 'This payment session has expired. Please start again.', 'impact-connect-nonprofits-donation' ), array( 'status' => 400 ) );
		}
		$utr  = strtoupper( preg_replace( '/\s+/', '', (string) $req->get_param( 'utr' ) ) );
		$flag = '';
		if ( '' !== $utr ) {
			// A doubtful reference never errors at the donor. It goes to the review queue, and nothing is auto-confirmed.
			if ( ! preg_match( '/^[A-Z0-9]{8,30}$/', $utr ) ) {
				$utr  = '';
				$flag = 'unclear_ref';
			} elseif ( ICND_DB::utr_taken( $utr, $id ) ) {
				$flag = 'dup_ref';
			}
		}
		if ( ! ICND_DB::submit_utr( $id, $utr, $flag ) ) {
			return new WP_Error( 'icnd_state', __( 'This donation was already updated.', 'impact-connect-nonprofits-donation' ), array( 'status' => 409 ) );
		}
		delete_transient( 'icnd_upi_' . $id );
		do_action( 'icnd_donor_claimed', $id );
		$row = ICND_Flow::load( $id );
		return rest_ensure_response(
			array(
				'ok'         => true,
				'key'        => $row ? $id . '-' . $row->status_token : '',
				'status_url' => $row ? ICND_Flow::status_url( $row ) : '',
			)
		);
	}

	/**
	 * Save the donor's wish on how the money is used. Key is id-statustoken.
	 *
	 * @param WP_REST_Request $req Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function use_pref( WP_REST_Request $req ) {
		$bad = new WP_Error( 'icnd_pref', __( 'This link is not valid.', 'impact-connect-nonprofits-donation' ), array( 'status' => 404 ) );
		if ( ! preg_match( '/^(\d+)-([A-Za-z0-9]{10,24})$/', (string) $req->get_param( 'key' ), $m ) ) {
			return $bad;
		}
		$row = ICND_Flow::load( (int) $m[1] );
		if ( ! $row || ! hash_equals( (string) $row->status_token, $m[2] ) || ! in_array( $row->status, array( 'pending', 'paid' ), true ) ) {
			return $bad;
		}
		$choice = mb_substr( sanitize_text_field( (string) $req->get_param( 'choice' ) ), 0, 100 );
		$note   = mb_substr( sanitize_text_field( (string) $req->get_param( 'note' ) ), 0, 180 );
		$val    = trim( $choice . ( '' !== $note ? ' | ' . $note : '' ) );
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->update( ICND_DB::table( 'donations' ), array( 'use_pref' => $val ), array( 'id' => (int) $row->id ) );
		return rest_ensure_response( array( 'ok' => true ) );
	}


}
