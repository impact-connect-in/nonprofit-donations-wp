<?php
/**
 * Prints small inline scripts and styles through the WordPress script and style APIs.
 *
 * @package Nonprofit_Donations
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Inline asset helper. Every inline script or style goes through WordPress,
 * so nothing is echoed as a raw script or style tag.
 */
class ICND_Assets {

	/**
	 * Counter for unique handles.
	 *
	 * @var int
	 */
	private static $n = 0;

	/**
	 * Print an inline script through the WordPress scripts API and return the markup.
	 *
	 * @param string $code JavaScript, already built from safe parts (wp_json_encode for data).
	 * @return string Script markup printed by WordPress.
	 */
	public static function js( $code ) {
		++self::$n;
		$handle = 'icnd-inline-js-' . self::$n;
		wp_register_script( $handle, false, array(), ICND_VERSION, true );
		wp_add_inline_script( $handle, $code );
		ob_start();
		wp_print_scripts( $handle );
		return (string) ob_get_clean();
	}

	/**
	 * Print an inline style through the WordPress styles API and return the markup.
	 *
	 * @param string $css CSS text.
	 * @return string Style markup printed by WordPress.
	 */
	public static function css( $css ) {
		++self::$n;
		$handle = 'icnd-inline-css-' . self::$n;
		wp_register_style( $handle, false, array(), ICND_VERSION );
		wp_add_inline_style( $handle, $css );
		ob_start();
		wp_print_styles( $handle );
		return (string) ob_get_clean();
	}

	/**
	 * Hidden nonce field for the public donor forms.
	 *
	 * @return string
	 */
	public static function nonce() {
		return wp_nonce_field( 'icnd_public_form', 'icnd_pn', false, false );
	}

	/**
	 * Check the public form nonce on a POST.
	 *
	 * @return bool
	 */
	public static function nonce_ok() {
		$v = isset( $_POST['icnd_pn'] ) ? sanitize_text_field( wp_unslash( $_POST['icnd_pn'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- this is the nonce read.
		return '' !== $v && false !== wp_verify_nonce( $v, 'icnd_public_form' );
	}
}
