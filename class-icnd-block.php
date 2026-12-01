<?php
/**
 * The donate block (server-rendered, no build step).
 *
 * @package Nonprofit_Donations
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers impact-connect-nonprofits-donation/donate and renders the form.
 */
class ICND_Block {

	/**
	 * Hook in.
	 */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'register' ) );
		add_action( 'template_redirect', array( __CLASS__, 'no_cache' ), 0 );
	}

	/**
	 * Register the block.
	 */
	/**
	 * Never let a cache serve an old donate form: the form and its checks must always match.
	 */
	public static function no_cache() {
		if ( ! is_singular() ) {
			return;
		}
		$post = get_queried_object();
		if ( ! $post || empty( $post->post_content ) || false === strpos( $post->post_content, 'impact-connect-nonprofits-donation/donate' ) ) {
			return;
		}
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		nocache_headers();
		header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0', true );
		header( 'X-LiteSpeed-Cache-Control: no-cache' );
	}

	/**
	 * Registers the Gutenberg block.
	 */
	public static function register() {
		register_block_type(
			'impact-connect-nonprofits-donation/donate',
			array(
				'api_version'     => 3,
				'title'           => __( 'Donate form', 'impact-connect-nonprofits-donation' ),
				'description'     => __( 'A donation form for UPI and bank transfer donations to your own account.', 'impact-connect-nonprofits-donation' ),
				'category'        => 'widgets',
				'icon'            => 'heart',
				'attributes'      => array(
					'heading'  => array(
						'type'    => 'string',
						'default' => '',
					),
					'campaign' => array(
						'type'    => 'string',
						'default' => '',
					),
				),
				'supports'        => array(
					'autoRegister' => true,
					'html'         => false,
				),
				'render_callback' => array( __CLASS__, 'render' ),
			)
		);
	}

	/**
	 * Render the form.
	 *
	 * @param array $atts Block attributes.
	 * @return string
	 */
	public static function render( $atts ) {
		$s = ICND_Settings::all();
		if ( ! ICND_Settings::upi() && ! ICND_Flow::bank() ) {
			if ( current_user_can( 'manage_options' ) ) {
				return '<p class="icnd-demo-note">' . esc_html__( 'Donate form: add your UPI ID in Donations > Settings, then submit it in Donations > Registrations. The form opens to visitors after the UPI ID is verified.', 'impact-connect-nonprofits-donation' ) . ' <a href="' . esc_url( admin_url( 'admin.php?page=icnd-settings' ) ) . '">' . esc_html__( 'Open settings', 'impact-connect-nonprofits-donation' ) . '</a></p>';
			}
			return '';
		}
		$bank    = ICND_Flow::bank();
		$has_upi = (bool) ICND_Settings::upi() && ! ( $bank && 'only' === $bank['mode'] );
		$is_upi  = $has_upi || (bool) $bank;
		if ( ! $is_upi ) {
			return '';
		}
		$heading = ! empty( $atts['heading'] ) ? $atts['heading'] : __( 'Make a donation', 'impact-connect-nonprofits-donation' );
		$camp    = ! empty( $atts['campaign'] ) ? $atts['campaign'] : '';

		// For a block pinned to one campaign, show its goal progress above the form.
		$progress = '';
		if ( '' !== $camp && preg_match( '/^cause-(\d+)$/', $camp, $mm ) ) {
			$cid = (int) $mm[1];
			if ( (int) get_post_meta( $cid, '_icnd_goal', true ) > 0 ) {
				$progress = ICND_Cause::progress_html( $cid );
			}
		}

		wp_enqueue_style( 'icnd-donate', ICND_URL . 'donate.css', array(), ICND_VERSION );
		if ( $has_upi ) {
			wp_enqueue_script( 'icnd-qr', ICND_URL . 'qrcode.js', array(), '2.0.4', true );
		}
		wp_enqueue_script( 'icnd-donate', ICND_URL . 'donate.js', $is_upi ? array( 'icnd-qr' ) : array(), ICND_VERSION, true );
		wp_localize_script(
			'icnd-donate',
			'ICND',
			array(
				'api'  => esc_url_raw( rest_url( ICND_REST::NS . '/' ) ),
				'org'  => (string) ICND_Settings::get( 'org_name' ),
				'uses' => ICND_Cause::uses_data( 0 ),
				'upi'  => $is_upi ? 1 : 0,
				'shot' => $is_upi ? array(
					'base' => ICND_URL . 'ocr/',
					't'    => ICND_Flow::shot_texts(),
				) : null,
				'i18n' => array(
					'working'     => __( 'Please wait...', 'impact-connect-nonprofits-donation' ),
					'donate'      => __( 'Continue to payment', 'impact-connect-nonprofits-donation' ),
					'minErr'      => sprintf( /* translators: %d: minimum donation in rupees */ __( 'Please enter an amount of at least Rs %d.', 'impact-connect-nonprofits-donation' ), ICND_REST::MIN_RUPEES ),
					'min'         => ICND_REST::MIN_RUPEES,
					'repHead'     => __( 'Your monthly donation', 'impact-connect-nonprofits-donation' ),
					'repGo'       => __( 'Give this month\'s donation by UPI', 'impact-connect-nonprofits-donation' ),
					'repBad'      => __( 'This reminder link is not valid any more.', 'impact-connect-nonprofits-donation' ),
					'monthlyOn'   => __( 'We will email you a reminder next month.', 'impact-connect-nonprofits-donation' ),
					'thanks'      => __( 'Thank you. Your donation was received.', 'impact-connect-nonprofits-donation' ),
					'error'       => __( 'Something went wrong. Please try again.', 'impact-connect-nonprofits-donation' ),
					'upiPay'      => __( 'Pay with your UPI app', 'impact-connect-nonprofits-donation' ),
					'upiAny'      => __( 'Any UPI app', 'impact-connect-nonprofits-donation' ),
					'upiScan'     => __( 'On a computer? Scan this QR code with any UPI app.', 'impact-connect-nonprofits-donation' ),
					'upiUtr'      => __( 'Optional: your UPI reference number (UTR), if you want to add it:', 'impact-connect-nonprofits-donation' ),
					'upiSend'     => __( 'I have paid', 'impact-connect-nonprofits-donation' ),
					'upiDone'     => __( 'Thank you. We will match your payment on our bank statement and confirm it.', 'impact-connect-nonprofits-donation' ),
					'upiVpa'      => __( 'Paying to:', 'impact-connect-nonprofits-donation' ),
					'bankHead'    => __( 'Pay by bank transfer (NEFT / IMPS / net banking)', 'impact-connect-nonprofits-donation' ),
					'bankName'    => __( 'Account name', 'impact-connect-nonprofits-donation' ),
					'bankNo'      => __( 'Account number', 'impact-connect-nonprofits-donation' ),
					'bankBank'    => __( 'Bank', 'impact-connect-nonprofits-donation' ),
					'bankRemark'  => __( 'Remarks / note (please type this)', 'impact-connect-nonprofits-donation' ),
					'bankCopy'    => __( 'Copy', 'impact-connect-nonprofits-donation' ),
					'bankCopied'  => __( 'Copied', 'impact-connect-nonprofits-donation' ),
					'bankHelp'    => __( 'IMPS arrives in minutes, NEFT within a few hours. Put the remarks above so we can find your donation, then tap I have paid below.', 'impact-connect-nonprofits-donation' ),
					'impHelp'     => __( 'Your donation of', 'impact-connect-nonprofits-donation' ),
					'impGen'      => __( 'goes to the work of this organisation.', 'impact-connect-nonprofits-donation' ),
					'impNeed'     => __( 'of the amount still needed for this cause', 'impact-connect-nonprofits-donation' ),
					'thxHead'     => __( 'Thank you for your donation', 'impact-connect-nonprofits-donation' ),
					'certNote'    => __( 'Your certificate of appreciation is ready as soon as we confirm your payment. Keep this link:', 'impact-connect-nonprofits-donation' ),
					'certBtn'     => __( 'Open my certificate page', 'impact-connect-nonprofits-donation' ),
					'useHead'     => __( 'How would you like your donation to be used?', 'impact-connect-nonprofits-donation' ),
					'useNote'     => __( 'Optional. Anything you add here is passed to the team. We will try to follow it, but it is a wish, not a binding condition.', 'impact-connect-nonprofits-donation' ),
					'usePh'       => __( 'Anything else you would like us to know (optional)', 'impact-connect-nonprofits-donation' ),
					'useSave'     => __( 'Save my wish', 'impact-connect-nonprofits-donation' ),
					'useSaved'    => __( 'Saved. Thank you.', 'impact-connect-nonprofits-donation' ),
					'shareHead'   => __( 'Invite others to give', 'impact-connect-nonprofits-donation' ),
					'shareWa'     => __( 'Share on WhatsApp', 'impact-connect-nonprofits-donation' ),
					'shareCopy'   => __( 'Copy link', 'impact-connect-nonprofits-donation' ),
					'shareCopied' => __( 'Link copied', 'impact-connect-nonprofits-donation' ),
					'shareMore'   => __( 'More ways to share', 'impact-connect-nonprofits-donation' ),
					'shareText'   => __( 'I just donated to', 'impact-connect-nonprofits-donation' ),
					'shareJoin'   => __( 'You can join me here:', 'impact-connect-nonprofits-donation' ),
					'bigHead'     => __( 'Pay to our UPI ID inside your UPI app. Three steps, works for any amount.', 'impact-connect-nonprofits-donation' ),
					'bigId'       => __( 'UPI ID:', 'impact-connect-nonprofits-donation' ),
					'bigAmt'      => __( 'Amount (Rs):', 'impact-connect-nonprofits-donation' ),
					'bigRem'      => __( 'Message / remark:', 'impact-connect-nonprofits-donation' ),
					'bigS1'       => __( 'Open your UPI app and choose Pay to UPI ID (sometimes called Send to UPI ID or To contact).', 'impact-connect-nonprofits-donation' ),
					'bigS2'       => __( 'Paste the UPI ID, check the name shown, and enter the amount.', 'impact-connect-nonprofits-donation' ),
					'bigS3'       => __( 'Paste the message above so we can match your donation, then pay and come back and tap I have paid.', 'impact-connect-nonprofits-donation' ),
					'bigTry'      => __( 'Or try the one-tap button (some apps block it)', 'impact-connect-nonprofits-donation' ),
					'payMain'     => __( 'Pay in your UPI app', 'impact-connect-nonprofits-donation' ),
					'payOr'       => __( 'Or pay to this UPI ID:', 'impact-connect-nonprofits-donation' ),
					'payRef'      => __( 'In the message or remark box, type:', 'impact-connect-nonprofits-donation' ),
					'payApps'     => __( 'Or open a specific app:', 'impact-connect-nonprofits-donation' ),
					'payQr'       => __( 'Show QR code (to scan from another device; a screenshot of it works only up to Rs 2,000)', 'impact-connect-nonprofits-donation' ),
					'payCheck'    => __( 'Before you enter your PIN, check the name and the amount on the screen.', 'impact-connect-nonprofits-donation' ),
					'payTrouble'  => __( 'Payment did not go through?', 'impact-connect-nonprofits-donation' ),
					'payT1'       => __( 'Use the button above, not a screenshot of the QR code. UPI apps limit screenshot QR payments to Rs 2,000.', 'impact-connect-nonprofits-donation' ),
					'payT2'       => __( 'New to UPI, or changed phone or bank account lately? Some apps allow only Rs 5,000 in the first 24 hours. Try again later or give a smaller amount first.', 'impact-connect-nonprofits-donation' ),
					'payT3'       => __( 'Your bank has its own daily UPI limit. If you hit it, try again tomorrow or pay to the UPI ID from another app.', 'impact-connect-nonprofits-donation' ),
					'impFrom'     => __( 'From', 'impact-connect-nonprofits-donation' ),
					'impMore'     => __( 'Slide to', 'impact-connect-nonprofits-donation' ),
					'impUnlock'   => __( 'to add', 'impact-connect-nonprofits-donation' ),
					'impAll'      => __( 'Every line above is covered by your donation.', 'impact-connect-nonprofits-donation' ),
					'panErr'      => __( 'This PAN does not look right. It has 10 characters like ABCPE1234F: 5 letters, 4 digits, 1 letter. The 4th letter must be P, C, H, F, A, T, B, L, J or G.', 'impact-connect-nonprofits-donation' ),
					'declareErr'  => __( 'Please tick the declaration to continue.', 'impact-connect-nonprofits-donation' ),
					'verify'      => __( 'Payment could not be verified. If money was deducted, it will be matched automatically.', 'impact-connect-nonprofits-donation' ),
				),
			)
		);

		$privacy = get_privacy_policy_url();
		$causes  = array();
		if ( '' === $camp ) {
			foreach ( get_posts(
				array(
					'post_type'   => ICND_Cause::CPT,
					'post_status' => 'publish',
					'numberposts' => 30,
					'orderby'     => 'title',
					'order'       => 'ASC',
				)
			) as $cp ) {
				$causes[] = array(
					'key'    => 'cause-' . $cp->ID,
					'goal'   => (int) get_post_meta( $cp->ID, '_icnd_goal', true ),
					'got'    => ICND_Cause::collected( $cp->ID ),
					'impact' => ICND_Cause::impact_data( $cp->ID ),
					'uses'   => ICND_Cause::uses_data( $cp->ID ),
					'title'  => get_the_title( $cp ),
					'html'   => ICND_Cause::detail_html( $cp->ID, apply_filters( 'the_content', $cp->post_content ), true ),
				);
			}
		}
		ob_start();
		?>
		<?php $icnd_col = (string) ICND_Settings::get( 'accent_color' ); ?>
		<div class="icnd-wrap" data-campaign="<?php echo esc_attr( $camp ); ?>"<?php echo preg_match( '/^#[0-9a-f]{6}$/', $icnd_col ) ? ' style="--icnd-accent:' . esc_attr( $icnd_col ) . '"' : ''; ?>>
			<form class="icnd-form" novalidate>
				<?php
				$reg = ICND_Reg::public_list();
				if ( $reg ) :
					$bits = array();
					if ( isset( $reg['12a'] ) ) {
						$bits[] = '12A: ' . $reg['12a'];
					}
					if ( isset( $reg['80g'] ) ) {
						$bits[] = '80G: ' . $reg['80g'];
					}
					?>
					<p class="icnd-reg"><?php echo esc_html( implode( ' | ', $bits ) ); ?> - <?php echo esc_html__( 'Checked against the official record', 'impact-connect-nonprofits-donation' ); ?> <a href="https://incometaxindia.gov.in/Pages/utilities/exempted-institutions.aspx" rel="noopener"><?php echo esc_html__( 'Verify yourself', 'impact-connect-nonprofits-donation' ); ?></a></p>
				<?php endif; ?>
				<h3 class="icnd-title"><?php echo esc_html( $heading ); ?></h3>
				<?php echo $progress; // phpcs:ignore WordPress.Security.EscapeOutput -- built by ICND_Cause::progress_html. ?>
				<?php if ( $has_upi ) : ?>
					<p class="icnd-upi-note">
						<?php
						$who = ICND_Settings::get( 'org_name' );
						/* translators: %s: organisation name */
						echo esc_html( sprintf( __( 'Your UPI app should show %s when you pay. If it shows a person\'s name, do not pay.', 'impact-connect-nonprofits-donation' ), '' !== $who ? $who : __( 'the organisation name', 'impact-connect-nonprofits-donation' ) ) );
						?>
					</p>
				<?php endif; ?>
				<ol class="icnd-steps" aria-label="<?php echo esc_attr__( 'Steps', 'impact-connect-nonprofits-donation' ); ?>">
					<li class="is-on" data-s="1"><?php echo esc_html__( 'Cause and amount', 'impact-connect-nonprofits-donation' ); ?></li>
					<li data-s="2"><?php echo esc_html__( 'Your details', 'impact-connect-nonprofits-donation' ); ?></li>
					<li data-s="3"><?php echo esc_html__( 'Payment', 'impact-connect-nonprofits-donation' ); ?></li>
				</ol>
				<div class="icnd-step" data-step="1">
				<?php if ( $causes ) : ?>
					<div class="icnd-causes">
						<label for="icnd-cause-sel"><?php echo esc_html__( 'Choose a cause', 'impact-connect-nonprofits-donation' ); ?></label>
						<select id="icnd-cause-sel" name="cause">
							<option value=""><?php echo esc_html__( 'Wherever needed most', 'impact-connect-nonprofits-donation' ); ?></option>
							<?php foreach ( $causes as $c ) : ?>
								<option value="<?php echo esc_attr( $c['key'] ); ?>"><?php echo esc_html( $c['title'] ); ?></option>
							<?php endforeach; ?>
						</select>
						<?php foreach ( $causes as $c ) : ?>
							<div class="icnd-cdetail" data-for="<?php echo esc_attr( $c['key'] ); ?>" data-goal="<?php echo esc_attr( $c['goal'] ); ?>" data-got="<?php echo esc_attr( $c['got'] ); ?>" data-impact="<?php echo esc_attr( wp_json_encode( $c['impact'] ) ); ?>" data-uses="<?php echo esc_attr( wp_json_encode( $c['uses'] ) ); ?>" hidden><?php echo $c['html']; // phpcs:ignore WordPress.Security.EscapeOutput ?></div>
						<?php endforeach; ?>
					</div>
				<?php endif; ?>
				<fieldset class="icnd-amounts">
					<legend><?php echo esc_html__( 'Choose an amount', 'impact-connect-nonprofits-donation' ); ?></legend>
					<?php foreach ( ICND_Settings::amounts() as $i => $amt ) : ?>
						<label class="icnd-chip">
							<input type="radio" name="amount_choice" value="<?php echo esc_attr( $amt ); ?>" <?php checked( 0, $i ); ?>>
							<span>&#8377;<?php echo esc_html( number_format_i18n( $amt ) ); ?></span>
						</label>
					<?php endforeach; ?>
					<label class="icnd-chip">
						<input type="radio" name="amount_choice" value="other">
						<span><?php echo esc_html__( 'Other', 'impact-connect-nonprofits-donation' ); ?></span>
					</label>
					<div class="icnd-other-wrap" hidden>
						<label for="icnd-other-amt"><?php echo esc_html( sprintf( /* translators: %d: minimum rupees */ __( 'Your amount in rupees (minimum %d)', 'impact-connect-nonprofits-donation' ), ICND_REST::MIN_RUPEES ) ); ?></label>
						<span class="icnd-rs"><span aria-hidden="true">&#8377;</span><input class="icnd-other" id="icnd-other-amt" type="number" inputmode="numeric" pattern="[0-9]*" step="1" min="<?php echo esc_attr( ICND_REST::MIN_RUPEES ); ?>" name="amount_other" placeholder="<?php echo esc_attr( ICND_REST::MIN_RUPEES ); ?>"></span>
					</div>
				</fieldset>
				<p class="icnd-check icnd-monthly"><label><input type="checkbox" name="monthly" value="1"><span><?php echo esc_html__( 'Remind me to give again every month. Nothing is taken from my account: I get one email a month with a link, and I choose each time.', 'impact-connect-nonprofits-donation' ); ?></span></label></p>
				<p class="icnd-msg1 is-error" role="alert" hidden></p>
				<button type="button" class="icnd-next wp-element-button"><?php echo esc_html__( 'Next: your details', 'impact-connect-nonprofits-donation' ); ?></button>
				<p class="icnd-already"><a href="<?php echo esc_url( add_query_arg( 'icnd_find', '1', home_url( '/' ) ) ); ?>"><?php echo esc_html__( 'Already paid? Check your donation', 'impact-connect-nonprofits-donation' ); ?></a></p>
				</div>
				<div class="icnd-step" data-step="2" hidden>
				<div class="icnd-impact" hidden>
					<p class="icnd-imp-kicker"><?php echo esc_html__( 'How your donation helps', 'impact-connect-nonprofits-donation' ); ?></p>
					<p class="icnd-imp-amt"></p>
					<div class="icnd-slide"><input type="range" class="icnd-range" min="0" max="100" step="1" value="0" aria-label="<?php echo esc_attr__( 'Slide to change your donation amount', 'impact-connect-nonprofits-donation' ); ?>"><div class="icnd-slide-ends"><span class="icnd-s-min"></span><span class="icnd-s-max"></span></div></div>
					<p class="icnd-imp-hint"></p>
					<ul class="icnd-imp-list"></ul>
					<div class="icnd-imp-share" hidden><div class="icnd-bar"><span></span></div><p></p></div>
				</div>
				<p class="icnd-decl"><label><input type="checkbox" name="declare" value="1"><span><?php echo esc_html__( 'I declare that this donation is made willingly from my own funds, and that the details I give here are true.', 'impact-connect-nonprofits-donation' ); ?></span></label><span class="icnd-decl-err" role="alert" hidden></span></p>
				<?php $icnd_privacy_url = ICND_Settings::privacy_url(); ?>
				<?php if ( '' !== $icnd_privacy_url ) : ?>
				<p class="icnd-privacy"><?php
					/* translators: %s: privacy policy page URL */
					echo wp_kses_post( sprintf( __( 'Your details are handled as described in our <a href="%s" target="_blank" rel="noopener">Privacy Policy</a>.', 'impact-connect-nonprofits-donation' ), esc_url( $icnd_privacy_url ) ) );
				?></p>
				<?php endif; ?>
								<p><label><?php echo esc_html__( 'Full name', 'impact-connect-nonprofits-donation' ); ?><input type="text" name="name" autocomplete="name" required></label></p>
				<p><label><?php echo esc_html__( 'Email', 'impact-connect-nonprofits-donation' ); ?><input type="email" name="email" autocomplete="email" required></label></p>
				<p><label><?php echo esc_html__( 'Phone (optional)', 'impact-connect-nonprofits-donation' ); ?><input type="tel" name="phone" autocomplete="tel" inputmode="tel"></label></p>
				<p><label><?php echo esc_html__( 'State', 'impact-connect-nonprofits-donation' ); ?>
					<input type="text" name="state" list="icnd-states" autocomplete="address-level1" placeholder="<?php echo esc_attr__( 'Start typing your state', 'impact-connect-nonprofits-donation' ); ?>" required></label></p>
				<datalist id="icnd-states">
					<?php foreach ( ICND_REST::states() as $st ) : ?>
						<option value="<?php echo esc_attr( $st ); ?>"></option>
					<?php endforeach; ?>
				</datalist>
				<p><label><?php echo esc_html__( 'City', 'impact-connect-nonprofits-donation' ); ?><input type="text" name="city" list="icnd-cities" autocomplete="address-level2" autocapitalize="words" placeholder="<?php echo esc_attr__( 'Start typing your city', 'impact-connect-nonprofits-donation' ); ?>" data-cities="<?php echo esc_attr( wp_json_encode( ICND_REST::cities_by_state() ) ); ?>" required></label></p>
				<p><label><?php echo esc_html__( 'Pincode', 'impact-connect-nonprofits-donation' ); ?><input type="text" name="pincode" inputmode="numeric" pattern="[1-9][0-9]{5}" maxlength="6" autocomplete="postal-code" placeholder="<?php echo esc_attr__( '6-digit pincode', 'impact-connect-nonprofits-donation' ); ?>" required></label></p>
				<datalist id="icnd-cities">
					<?php foreach ( ICND_REST::cities() as $ct ) : ?>
						<option value="<?php echo esc_attr( $ct ); ?>"></option>
					<?php endforeach; ?>
				</datalist>
				<?php if ( ! empty( $s['is_80g'] ) ) : ?>
					<p class="icnd-check"><label><input type="checkbox" name="want_80g" value="1"> <?php echo esc_html__( 'I want an 80G tax receipt', 'impact-connect-nonprofits-donation' ); ?></label></p>
					<p class="icnd-pan" hidden><label><?php echo esc_html__( 'PAN (needed for 80G receipt)', 'impact-connect-nonprofits-donation' ); ?><input type="text" name="pan" maxlength="10" autocomplete="off" autocapitalize="characters" placeholder="ABCPE1234F" inputmode="text" spellcheck="false"></label><span class="icnd-pan-err" role="alert" hidden></span></p>
					<p class="icnd-addr" hidden><label><?php echo esc_html__( 'Address (needed for 80G receipt)', 'impact-connect-nonprofits-donation' ); ?><textarea name="address" rows="2" maxlength="400" autocomplete="street-address"></textarea></label></p>
				<?php endif; ?>
				<p class="icnd-hp" aria-hidden="true"><label>Website<input type="text" name="website" tabindex="-1" autocomplete="off"></label></p>
				<p class="icnd-check"><label><input type="checkbox" name="consent" value="1" required><span>
					<?php
					echo esc_html__( 'I agree that my details are used to process this donation and send my receipt.', 'impact-connect-nonprofits-donation' );
					if ( $privacy ) {
						echo ' <a href="' . esc_url( $privacy ) . '">' . esc_html__( 'Privacy Policy', 'impact-connect-nonprofits-donation' ) . '</a>';
					}
					?>
					</span>
				</label></p>
				<input type="hidden" name="ts" value="<?php echo esc_attr( time() ); ?>">
				<p class="icnd-msg" role="status" aria-live="polite"></p>
				<div class="icnd-nav"><button type="button" class="icnd-back"><?php echo esc_html__( 'Back', 'impact-connect-nonprofits-donation' ); ?></button> <button type="submit" class="icnd-submit wp-element-button"><?php echo esc_html__( 'Continue to payment', 'impact-connect-nonprofits-donation' ); ?></button></div>
				</div>
			</form>
		</div>
		<?php
		return (string) ob_get_clean();
	}
}
