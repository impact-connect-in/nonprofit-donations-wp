<?php
/**
 * Settings and secret handling.
 *
 * @package Nonprofit_Donations
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Plugin settings. Secrets are stored encrypted with a key derived from the site salts.
 */
class ICND_Settings {

	const OPTION = 'icnd_settings';

	/**
	 * Defaults.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'mode'                => 'upi',
			'org_name'            => '',
			'notify_email'        => '',
			'upi_vpa'             => '',
			'upi_name'            => '',
			'is_80g'              => 0,
			'org_address'         => '',
			'pre_arns'            => '',
			'f113_id_code'        => 'PAN',
			'f113_section'        => '',
			'f113_type'           => '',
			'f113_mode'           => '',
			'amounts'             => '500,1000,2500',
			'accent_color'        => '',
			'org_logo_id'         => 0,
			'privacy_page'         => 0,
			'delete_on_uninstall' => 0,
		);
	}

	/**
	 * Get all settings merged with defaults.
	 *
	 * @return array
	 */
	public static function brand_color() {
		$c = (string) self::get( 'accent_color' );
		return preg_match( '/^#[0-9a-fA-F]{6}$/', $c ) ? strtolower( $c ) : '#1d4ed8';
	}

	/**
	 * The organisation logo chosen once in Settings: url and file path, or null.
	 *
	 * @return array|null
	 */
	public static function logo() {
		// 1. Optional override picked in this plugin's Settings. 2. Site Identity logo. 3. Site icon.
		$ids = array( (int) self::get( 'org_logo_id' ), (int) get_theme_mod( 'custom_logo' ), (int) get_option( 'site_icon' ) );
		foreach ( $ids as $id ) {
			if ( $id < 1 || ! wp_attachment_is_image( $id ) ) {
				continue;
			}
			$url  = wp_get_attachment_url( $id );
			$path = get_attached_file( $id );
			if ( $url && $path && is_readable( $path ) ) {
				return array(
					'url'  => $url,
					'path' => $path,
				);
			}
		}
		return null;
	}

	/**
	 * Returns all plugin settings merged with defaults.
	 *
	 * @return array
	 */
	public static function all() {
		$saved = get_option( self::OPTION, array() );
		$all   = wp_parse_args( is_array( $saved ) ? $saved : array(), self::defaults() );
		if ( 'upi' !== $all['mode'] ) {
			$all['mode'] = 'upi';
		}
		return $all;
	}

	/**
	 * Get one setting.
	 *
	 * @param string $key Setting key.
	 * @return mixed
	 */
	public static function get( $key ) {
		$all = self::all();
		return isset( $all[ $key ] ) ? $all[ $key ] : null;
	}

	/**
	 * Plain starter text for a draft privacy page. DPDP-aware, makes no legal claims.
	 *
	 * @return string
	 */
	public static function starter_privacy_text() {
		return "<!-- wp:paragraph --><p><em>This is a starter draft, not legal advice. Please read it, change it to match how your organisation actually works, and only then publish it.</em></p><!-- /wp:paragraph -->
"
			. "<!-- wp:paragraph --><p>This page explains how our organisation handles the details you share with us through this website, for example when you fill a form or make a donation.</p><!-- /wp:paragraph -->
"
			. "<!-- wp:heading --><h2>What we collect</h2><!-- /wp:heading -->
"
			. "<!-- wp:paragraph --><p>Only what you type yourself: your name, email, phone number and state, your donation amount, and any message you send us. We do not see your bank password, card number or OTP; payments happen inside your own payment app.</p><!-- /wp:paragraph -->
"
			. "<!-- wp:heading --><h2>Why we collect it</h2><!-- /wp:heading -->
"
			. "<!-- wp:paragraph --><p>To process your donation or request, to send receipts and updates you ask for, and to keep the records Indian law requires of us.</p><!-- /wp:paragraph -->
"
			. "<!-- wp:heading --><h2>What we never do</h2><!-- /wp:heading -->
"
			. "<!-- wp:paragraph --><p>We do not sell your details, we do not share them with advertisers, and this website adds no advertising trackers.</p><!-- /wp:paragraph -->
"
			. "<!-- wp:heading --><h2>Your choices</h2><!-- /wp:heading -->
"
			. "<!-- wp:paragraph --><p>You can ask us to show, correct or delete your details at any time by writing to us at the contact address on this website. Under India&apos;s Digital Personal Data Protection Act, 2023, you have rights over your personal data, and we will honour a genuine request.</p><!-- /wp:paragraph -->
";
	}

	/**
	 * Privacy policy URL: plugin setting first, then the WordPress privacy page.
	 *
	 * @return string
	 */
	public static function privacy_url() {
		$pid = (int) self::get( 'privacy_page' );
		if ( $pid <= 0 ) {
			$pid = (int) get_option( 'wp_page_for_privacy_policy' );
		}
		if ( $pid <= 0 || 'publish' !== get_post_status( $pid ) ) {
			return '';
		}
		$u = get_permalink( $pid );
		return $u ? $u : '';
	}

	/**
	 * Save settings from a sanitized array.
	 *
	 * @param array $new New values.
	 */
	public static function save( $new ) {
		update_option( self::OPTION, wp_parse_args( $new, self::all() ), false );
	}

	/**
	 * Encryption key from the site's salts.
	 *
	 * @return string 32 raw bytes.
	 */
	private static function key() {
		return hash( 'sha256', wp_salt( 'auth' ) . 'icnd-secret', true );
	}

	/**
	 * Encrypt a secret for storage.
	 *
	 * @param string $plain Plain text.
	 * @return string Base64 payload, or empty string.
	 */
	public static function encrypt( $plain ) {
		if ( '' === $plain || ! function_exists( 'openssl_encrypt' ) ) {
			return '';
		}
		$iv  = random_bytes( 12 );
		$tag = '';
		$ct  = openssl_encrypt( $plain, 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, $iv, $tag );
		if ( false === $ct ) {
			return '';
		}
		return base64_encode( $iv . $tag . $ct ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	}

	/**
	 * Decrypt a stored secret.
	 *
	 * @param string $payload Base64 payload.
	 * @return string Plain text or empty string.
	 */
	public static function decrypt( $payload ) {
		if ( '' === $payload || ! function_exists( 'openssl_decrypt' ) ) {
			return '';
		}
		$raw = base64_decode( $payload, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		if ( false === $raw || strlen( $raw ) < 29 ) {
			return '';
		}
		$plain = openssl_decrypt( substr( $raw, 28 ), 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, substr( $raw, 0, 12 ), substr( $raw, 12, 16 ) );
		return false === $plain ? '' : $plain;
	}


	/**
	 * UPI-direct details when UPI mode is on and the VPA looks valid, else null.
	 *
	 * @return array|null
	 */
	public static function upi() {
		$s = self::all();
		if ( 'upi' !== $s['mode'] || ! self::valid_vpa( $s['upi_vpa'] ) ) {
			return null;
		}
		// Live sites take no UPI payment until the ID is verified (name matched) and unchanged.
		$rec = ICND_Reg::all();
		if ( 'verified' !== ICND_Reg::status( $rec['upi'] ) || $rec['upi']['number'] !== $s['upi_vpa'] ) {
			return null;
		}
		return array(
			'vpa'  => $s['upi_vpa'],
			'name' => '' !== $s['upi_name'] ? $s['upi_name'] : $s['org_name'],
		);
	}

	/**
	 * Check a UPI address (name@handle).
	 *
	 * @param string $vpa Address.
	 * @return bool
	 */
	public static function valid_vpa( $vpa ) {
		return (bool) preg_match( '/^[a-zA-Z0-9.\-_]{2,64}@[a-zA-Z]{2,32}$/', (string) $vpa );
	}

	/**
	 * Preset amounts as integers in rupees.
	 *
	 * @return int[]
	 */
	public static function amounts() {
		$list = array_filter( array_map( 'absint', explode( ',', (string) self::get( 'amounts' ) ) ) );
		return $list ? array_values( $list ) : array( 500, 1000, 2500 );
	}
}
