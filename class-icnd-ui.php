<?php
/**
 * Admin screen layout: icon tiles, phone-first cards, collapsible sections. Display only.
 *
 * @package Nonprofit_Donations
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Admin look and feel. It changes how the screens look, not what they do.
 */
class ICND_UI {

	/**
	 * Hook in.
	 */
	public static function init() {
		add_action( 'in_admin_header', array( __CLASS__, 'nav' ) );
		add_action( 'admin_head', array( __CLASS__, 'css' ) );
		add_action( 'admin_footer', array( __CLASS__, 'js' ) );
	}

	/**
	 * Is this one of our screens.
	 *
	 * @return string Page slug or empty.
	 */
	private static function page() {
		$p = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		return ( 0 === strpos( $p, 'icnd' ) ) ? $p : '';
	}

	/**
	 * Icon tile bar with the next step for the page.
	 */
	public static function nav() {
		$p = self::page();
		if ( '' === $p || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$n     = (int) ICND_Alerts::claimed_count();
		$tiles = array(
			'icnd-record'  => array( 'dashicons-plus-alt', __( 'Record', 'impact-connect-nonprofits-donation' ), 0 ),
			'icnd-verify'  => array( 'dashicons-yes-alt', __( 'Verify', 'impact-connect-nonprofits-donation' ), $n ),
			'icnd'         => array( 'dashicons-heart', __( 'Donations', 'impact-connect-nonprofits-donation' ), 0 ),
			'icnd-donors'  => array( 'dashicons-groups', __( 'Donors', 'impact-connect-nonprofits-donation' ), 0 ),
			'icnd-reports' => array( 'dashicons-chart-bar', __( 'Reports', 'impact-connect-nonprofits-donation' ), 0 ),
			'icnd-reg'     => array( 'dashicons-awards', __( 'Papers', 'impact-connect-nonprofits-donation' ), 0 ),
			'icnd-settings' => array( 'dashicons-admin-generic', __( 'Settings', 'impact-connect-nonprofits-donation' ), 0 ),
		);
		$next  = array(
			'icnd'         => array( 'icnd-record', __( 'Record a payment', 'impact-connect-nonprofits-donation' ) ),
			'icnd-donors'  => array( 'icnd-record', __( 'Record a payment', 'impact-connect-nonprofits-donation' ) ),
			'icnd-verify'  => array( 'icnd-bank', __( 'Match with bank statement', 'impact-connect-nonprofits-donation' ) ),
			'icnd-bank'    => array( 'icnd-verify', __( 'Go to Verify', 'impact-connect-nonprofits-donation' ) ),
			'icnd-reports' => array( 'icnd', __( 'See all donations', 'impact-connect-nonprofits-donation' ) ),
		);
		echo '<nav class="icnd-nav" aria-label="' . esc_attr__( 'Donations menu', 'impact-connect-nonprofits-donation' ) . '">';
		foreach ( $tiles as $slug => $t ) {
			$cls = ( $slug === $p ) ? ' icnd-on' : '';
			echo '<a class="icnd-tl' . esc_attr( $cls ) . '" href="' . esc_url( admin_url( 'admin.php?page=' . $slug ) ) . '"><span class="dashicons ' . esc_attr( $t[0] ) . '"></span><span class="icnd-lb">' . esc_html( $t[1] ) . '</span>';
			if ( $t[2] ) {
				echo '<b class="icnd-bd">' . (int) $t[2] . '</b>';
			}
			echo '</a>';
		}
		echo '</nav>';
		if ( isset( $next[ $p ] ) ) {
			echo '<p class="icnd-next"><a class="button button-primary button-hero" href="' . esc_url( admin_url( 'admin.php?page=' . $next[ $p ][0] ) ) . '">' . esc_html( $next[ $p ][1] ) . '</a></p>';
		}
	}

	/**
	 * Styles, only on our screens.
	 */
	public static function css() {
		if ( '' === self::page() ) {
			return;
		}
		$css = '.icnd-nav{display:grid;grid-template-columns:repeat(7,1fr);gap:8px;margin:14px 20px 4px 0;max-width:900px}'
			. '.icnd-tl{position:relative;display:flex;flex-direction:column;align-items:center;justify-content:center;gap:2px;min-height:64px;padding:8px 2px;background:#fff;border:1px solid #dcdcde;border-radius:12px;color:#1d2327;text-decoration:none;font-size:12px}'
			. '.icnd-tl .dashicons{font-size:26px;width:26px;height:26px;color:#3858e9}'
			. '.icnd-tl.icnd-on{border-color:#3858e9;box-shadow:0 0 0 2px #3858e9 inset}'
			. '.icnd-bd{position:absolute;top:2px;right:6px;min-width:18px;height:18px;line-height:18px;border-radius:9px;background:#d63638;color:#fff;font-size:11px;text-align:center}'
			. '.icnd-next{margin:10px 20px 0 0}.icnd-next .button-hero{min-height:48px;line-height:46px;padding:0 24px;font-size:15px}'
			. '.icnd-chip{display:inline-block;padding:2px 10px;border-radius:12px;font-size:12px;font-weight:600;background:#f0f0f1;color:#1d2327}'
			. '.icnd-chip.ok{background:#e6f4ea;color:#0a6b2d}.icnd-chip.wait{background:#fff4e0;color:#8a5a00}.icnd-chip.bad{background:#fde8e8;color:#a1121a}'
			. '.icnd-chip:before{margin-right:4px}.icnd-chip.ok:before{content:"\2713"}.icnd-chip.wait:before{content:"\25CF"}.icnd-chip.bad:before{content:"\2715"}'
			. 'details.icnd-sec{background:#fff;border:1px solid #dcdcde;border-radius:10px;margin:10px 0;padding:0 14px;max-width:900px}'
			. 'details.icnd-sec>summary{cursor:pointer;min-height:48px;display:flex;align-items:center;font-size:15px;font-weight:600;list-style:none}'
			. 'details.icnd-sec>summary::-webkit-details-marker{display:none}details.icnd-sec>summary:after{content:"\25BE";margin-left:auto;color:#646970}details.icnd-sec[open]>summary:after{content:"\25B4"}'
			. 'details.icnd-sec>summary h2,details.icnd-sec>summary h3{margin:0;padding:0;font-size:15px}'
			. 'details.icnd-more{margin:14px 0}details.icnd-more>summary{cursor:pointer;min-height:44px;display:flex;align-items:center;font-weight:600;color:#3858e9}'
			. '.icnd-wrap .notice,.toplevel_page_icnd .notice,[class*=donations_page_icnd] .notice{padding:6px 12px;font-size:13px}'
			. '@media(max-width:782px){'
			. '.icnd-nav{position:fixed;left:0;right:0;bottom:0;z-index:9999;margin:0;max-width:none;gap:0;background:#fff;border-top:1px solid #c3c4c7;grid-template-columns:repeat(7,1fr);padding-bottom:env(safe-area-inset-bottom)}'
			. '.icnd-tl{border:0;border-radius:0;min-height:56px;font-size:10px;padding:6px 0}.icnd-tl .dashicons{font-size:22px;width:22px;height:22px}.icnd-tl.icnd-on{box-shadow:none;background:#eef1ff}'
			. '#wpbody-content{padding-bottom:84px}.icnd-next{margin:10px 10px 0 0}.icnd-next .button-hero{width:100%;text-align:center}'
			. '.wrap input[type=text],.wrap input[type=email],.wrap input[type=tel],.wrap input[type=number],.wrap input[type=url],.wrap input[type=password],.wrap select,.wrap textarea{min-height:44px;font-size:16px;max-width:100%}'
			. '.wrap .button,.wrap .button-primary{min-height:44px;line-height:42px;padding:0 16px}'
			. '.wrap table.widefat.icnd-cards,.wrap table.widefat.icnd-cards tbody,.wrap table.widefat.icnd-cards tr,.wrap table.widefat.icnd-cards td{display:block;width:100%;box-sizing:border-box}'
			. '.wrap table.widefat.icnd-cards thead{display:none}.wrap table.widefat.icnd-cards tr{border:1px solid #dcdcde;border-radius:10px;margin:0 0 10px;background:#fff;padding:6px 10px}'
			. '.wrap table.widefat.icnd-cards td{border:0;padding:6px 0;text-align:left;word-break:break-word}'
			. '.wrap table.widefat.icnd-cards td:before{content:attr(data-l);display:block;font-weight:600;font-size:12px;color:#646970;margin-bottom:2px}.wrap table.widefat.icnd-cards td .button{margin:2px 4px 2px 0}.wrap table.widefat.icnd-cards td:first-child:before{display:none}'
			. '.wrap table.widefat.icnd-cards td:empty{display:none}'
			. '.wrap .form-table th,.wrap .form-table td{display:block;width:100%;padding:6px 0}'
			. '}'
			. '@media(max-width:600px){.icnd-next{margin-top:0;padding-top:50px}}'
			. '@media(min-width:783px){.icnd-nav{margin-right:20px}}';
		echo ICND_Assets::css( $css ); // phpcs:ignore WordPress.Security.EscapeOutput
	}

	/**
	 * Small script that restyles what the screens already print. No data is read or sent.
	 */
	public static function js() {
		if ( '' === self::page() ) {
			return;
		}
		$wrap = array(
			'paid'      => array( __( 'Paid', 'impact-connect-nonprofits-donation' ), 'ok' ),
			'pending'   => array( __( 'Waiting for your tick', 'impact-connect-nonprofits-donation' ), 'wait' ),
			'created'   => array( __( 'Started', 'impact-connect-nonprofits-donation' ), 'wait' ),
			'failed'    => array( __( 'Failed', 'impact-connect-nonprofits-donation' ), 'bad' ),
			'cancelled' => array( __( 'Cancelled', 'impact-connect-nonprofits-donation' ), 'bad' ),
		);
		$more = __( 'More details', 'impact-connect-nonprofits-donation' );
		$js   = '(function(){var S=' . wp_json_encode( $wrap ) . ',MORE=' . wp_json_encode( $more ) . ';'
			. 'var w=document.querySelector("#wpbody-content .wrap");if(!w)return;'
			. 'document.querySelectorAll("table.widefat").forEach(function(t){var h=[].map.call(t.querySelectorAll("thead th"),function(x){return x.textContent.trim()});if(!h.length)return;var okAll=true;t.querySelectorAll("tbody tr").forEach(function(r){if(r.children.length<h.length&&r.children.length!==1)okAll=false});if(!okAll)return;t.classList.add("icnd-cards");t.querySelectorAll("tbody tr").forEach(function(r){var c=r.children;if(c.length<h.length)return;var off=c.length-h.length;[].forEach.call(c,function(d,i){d.setAttribute("data-l",i>=off?h[i-off]:"");var k=d.textContent.trim();if(S[k]&&!d.querySelector("*")){d.textContent="";var s=document.createElement("span");s.className="icnd-chip "+S[k][1];s.textContent=S[k][0];d.appendChild(s)}})})});'
			. 'if(w.querySelector(".icnd-rec")){var r=w.querySelector(".icnd-rec");var d=document.createElement("details");d.className="icnd-more";var s0=document.createElement("summary");s0.textContent=MORE;d.appendChild(s0);var seen=0,mv=[];[].forEach.call(r.children,function(e){if(e.tagName==="LABEL")seen++;if(seen===3||seen>=5)mv.push(e)});mv.forEach(function(e){d.appendChild(e)});r.appendChild(d)}'
			. 'if(/icnd-(settings|reg)/.test(location.search)){var isReg=/icnd-reg/.test(location.search);var C=isReg?w:w.querySelector("form");if(C){var ST={not_provided:"Not added yet",verified:"Verified",pending:"Being checked",rejected:"Not accepted",expired:"Expired"};C.querySelectorAll("h2 small").forEach(function(m){var k=m.textContent.replace(/[()]/g,"").trim();if(ST[k])m.textContent="("+ST[k]+")"});var kids=[].slice.call(C.children),cur=null,n=0,tail=[];if(!isReg){cur=document.createElement("details");cur.className="icnd-sec";cur.open=true;var sm=document.createElement("summary");sm.textContent="Basics";cur.appendChild(sm);}kids.forEach(function(e){var sub=e.tagName==="P"&&e.querySelector("[type=submit]");if(e.tagName==="H1"||(isReg&&e.tagName==="P"&&!cur)||e.tagName==="INPUT"||sub||e.classList.contains("notice")){if(sub&&!isReg)tail.push(e);return}if(e.tagName==="H2"){cur=document.createElement("details");cur.className="icnd-sec";if(n===0&&isReg)cur.open=true;n++;var s=document.createElement("summary");C.insertBefore(cur,e);s.appendChild(e);cur.appendChild(s);return}if(cur){if(!cur.parentNode)C.insertBefore(cur,e);cur.appendChild(e)}});if(cur&&!cur.parentNode)C.appendChild(cur);tail.forEach(function(e){C.appendChild(e)})}}'
			. '})();';
		echo ICND_Assets::js( $js ); // phpcs:ignore WordPress.Security.EscapeOutput
	}
}
