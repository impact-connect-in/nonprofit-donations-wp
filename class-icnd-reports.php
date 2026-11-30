<?php
/**
 * Site-owner reports. Data stays on this site; nothing is sent anywhere.
 *
 * @package Nonprofit_Donations
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reports page under Donations.
 */
class ICND_Reports {

	/**
	 * Hook in.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 30 );
		add_action( 'admin_head', array( __CLASS__, 'css' ) );
	}

	/**
	 * Menu entry.
	 */
	public static function menu() {
		if ( current_user_can( 'manage_options' ) ) {
			add_submenu_page( 'icnd', __( 'Reports', 'impact-connect-nonprofits-donation' ), __( 'Reports', 'impact-connect-nonprofits-donation' ), 'manage_options', 'icnd-reports', array( __CLASS__, 'page' ) );
		} elseif ( current_user_can( 'icnd_view_reports' ) ) {
			add_menu_page( __( 'Donation Reports', 'impact-connect-nonprofits-donation' ), __( 'Donation Reports', 'impact-connect-nonprofits-donation' ), 'icnd_view_reports', 'icnd-reports', array( __CLASS__, 'page' ), 'dashicons-chart-bar', 58 );
		}
	}

	/**
	 * Small mobile-friendly styles, only on our page.
	 */
	public static function css() {
		if ( ! isset( $_GET['page'] ) || 'icnd-reports' !== $_GET['page'] ) { // phpcs:ignore WordPress.Security.NonceVerification
			return;
		}
		echo ICND_Assets::css( '.icnd-tiles{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:12px;margin:16px 0}.icnd-tile{background:#fff;border:1px solid #dcdcde;border-radius:10px;padding:14px}.icnd-tile b{display:block;font-size:22px}.icnd-tile span{color:#50575e}.icnd-scroll{overflow-x:auto;background:#fff;border:1px solid #dcdcde;border-radius:10px;margin:0 0 20px}.icnd-scroll table{border:0;min-width:480px}.icnd-rep h2{margin-top:24px}.icnd-st td::before{content:none}@media(max-width:600px){.icnd-scroll{overflow:visible;background:transparent;border:0}.icnd-scroll table{min-width:0!important}.icnd-st thead{display:none}.icnd-st,.icnd-st tbody,.icnd-st tr,.icnd-st td{display:block;width:auto}.icnd-st tr{background:#fff;border:1px solid #dcdcde;border-radius:10px;margin:0 0 10px;padding:6px 12px}.icnd-st td{display:flex;justify-content:space-between;gap:12px;padding:6px 0!important;border:0!important;text-align:right;word-break:break-word}.icnd-st td::before{content:attr(data-label);font-weight:600;text-align:left;color:#50575e}}' ); // phpcs:ignore WordPress.Security.EscapeOutput
	}

	/**
	 * Rupees from paise.
	 *
	 * @param int $paise Paise.
	 * @return string
	 */
	private static function rs( $paise ) {
		return 'Rs ' . number_format_i18n( (int) floor( ( (int) $paise ) / 100 ) );
	}

	/**
	 * Grouped totals.
	 *
	 * @param string $fmt  MySQL DATE_FORMAT string.
	 * @param string $from Earliest date (Y-m-d).
	 * @return array
	 */
	private static function grouped( $fmt, $from ) {
		global $wpdb;
		$t = ICND_DB::table( 'donations' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $wpdb->get_results( $wpdb->prepare( "SELECT DATE_FORMAT(paid_at, %s) AS k, COUNT(*) AS cnt, SUM(amount_paise) AS total FROM {$t} WHERE status = 'paid' AND paid_at >= %s GROUP BY k ORDER BY k DESC", $fmt, $from ) );
	}

	/**
	 * Cause label from a campaign key.
	 *
	 * @param string $key Campaign key.
	 * @return string
	 */
	private static function label( $key ) {
		if ( preg_match( '/^cause-(\d+)$/', $key, $m ) ) {
			$p = get_post( (int) $m[1] );
			return $p ? $p->post_title : $key;
		}
		return '' === $key ? __( 'General (no cause)', 'impact-connect-nonprofits-donation' ) : $key;
	}

	/**
	 * Render a small table.
	 *
	 * @param array $heads Column headings.
	 * @param array $rows  Rows of strings (already escaped).
	 */
	private static function table( $heads, $rows ) {
		echo '<div class="icnd-scroll"><table class="widefat striped icnd-st"><thead><tr>';
		foreach ( $heads as $h ) {
			echo '<th>' . esc_html( $h ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		if ( ! $rows ) {
			echo '<tr><td colspan="' . (int) count( $heads ) . '">' . esc_html__( 'Nothing yet.', 'impact-connect-nonprofits-donation' ) . '</td></tr>';
		}
		foreach ( $rows as $r ) {
			echo '<tr>';
			foreach ( array_values( $r ) as $i => $cell ) {
				echo '<td data-label="' . esc_attr( isset( $heads[ $i ] ) ? $heads[ $i ] : '' ) . '">' . $cell . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput
			}
			echo '</tr>';
		}
		echo '</tbody></table></div>';
	}

	/**
	 * The page.
	 */
	public static function page() {
		if ( ! current_user_can( 'icnd_view_reports' ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'impact-connect-nonprofits-donation' ) );
		}
		global $wpdb;
		$t     = ICND_DB::table( 'donations' );
		$n     = ICND_DB::table( 'donors' );
		$now   = current_time( 'timestamp' ); // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp.Requested
		$today = gmdate( 'Y-m-d', $now );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$all    = $wpdb->get_row( "SELECT COUNT(*) AS cnt, COALESCE(SUM(amount_paise),0) AS total FROM {$t} WHERE status = 'paid'" );
		$pend   = $wpdb->get_row( "SELECT COUNT(*) AS cnt, COALESCE(SUM(amount_paise),0) AS total FROM {$t} WHERE status = 'pending'" );
		$donors = (int) $wpdb->get_var( "SELECT COUNT(DISTINCT donor_id) FROM {$t} WHERE status = 'paid'" );
		$tod    = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) AS cnt, COALESCE(SUM(amount_paise),0) AS total FROM {$t} WHERE status = 'paid' AND DATE(paid_at) = %s", $today ) );
		$causes = $wpdb->get_results( "SELECT campaign, SUM(status='paid') AS paid_cnt, COALESCE(SUM(CASE WHEN status='paid' THEN amount_paise END),0) AS paid_total, SUM(status='pending') AS pend_cnt FROM {$t} GROUP BY campaign ORDER BY paid_total DESC" );
		$recent = $wpdb->get_results( "SELECT d.id, d.created_at, d.paid_at, d.amount_paise, d.status, d.mode, d.utr, d.campaign, n.name, n.email, n.phone, n.city, n.state FROM {$t} d LEFT JOIN {$n} n ON n.id = d.donor_id ORDER BY d.id DESC LIMIT 50" );
		// phpcs:enable
		echo '<div class="wrap icnd-rep"><h1>' . esc_html__( 'Reports', 'impact-connect-nonprofits-donation' ) . '</h1>';
		echo '<p class="description">' . esc_html__( 'Only donations marked Paid are counted as received. Everything here stays on your site.', 'impact-connect-nonprofits-donation' ) . '</p>';
		echo '<div class="icnd-tiles">';
		$tiles = array(
			array( self::rs( $all->total ), sprintf( /* translators: %d: count */ __( 'Received (%d donations)', 'impact-connect-nonprofits-donation' ), (int) $all->cnt ) ),
			array( self::rs( $tod->total ), sprintf( /* translators: %d: count */ __( 'Today (%d)', 'impact-connect-nonprofits-donation' ), (int) $tod->cnt ) ),
			array( self::rs( $pend->total ), sprintf( /* translators: %d: count */ __( 'Waiting to be marked Paid (%d)', 'impact-connect-nonprofits-donation' ), (int) $pend->cnt ) ),
			array( (string) $donors, __( 'Donors who gave', 'impact-connect-nonprofits-donation' ) ),
		);
		foreach ( $tiles as $x ) {
			echo '<div class="icnd-tile"><b>' . esc_html( $x[0] ) . '</b><span>' . esc_html( $x[1] ) . '</span></div>';
		}
		echo '</div>';

		$sets = array(
			array( __( 'Daily (last 30 days)', 'impact-connect-nonprofits-donation' ), '%Y-%m-%d', gmdate( 'Y-m-d', $now - 29 * DAY_IN_SECONDS ) ),
			array( __( 'Monthly (last 12 months)', 'impact-connect-nonprofits-donation' ), '%Y-%m', gmdate( 'Y-m-01', strtotime( '-11 months', $now ) ) ),
			array( __( 'Yearly', 'impact-connect-nonprofits-donation' ), '%Y', '2000-01-01' ),
		);
		foreach ( $sets as $set ) {
			echo '<h2>' . esc_html( $set[0] ) . '</h2>';
			$rows = array();
			foreach ( self::grouped( $set[1], $set[2] ) as $r ) {
				$rows[] = array( esc_html( $r->k ), esc_html( (string) $r->cnt ), esc_html( self::rs( $r->total ) ) );
			}
			self::table( array( __( 'Period', 'impact-connect-nonprofits-donation' ), __( 'Donations', 'impact-connect-nonprofits-donation' ), __( 'Amount', 'impact-connect-nonprofits-donation' ) ), $rows );
		}

		echo '<h2>' . esc_html__( 'By cause', 'impact-connect-nonprofits-donation' ) . '</h2>';
		$rows = array();
		foreach ( $causes as $r ) {
			$rows[] = array( esc_html( self::label( (string) $r->campaign ) ), esc_html( (string) (int) $r->paid_cnt ), esc_html( self::rs( $r->paid_total ) ), esc_html( (string) (int) $r->pend_cnt ) );
		}
		self::table( array( __( 'Cause', 'impact-connect-nonprofits-donation' ), __( 'Paid', 'impact-connect-nonprofits-donation' ), __( 'Received', 'impact-connect-nonprofits-donation' ), __( 'Waiting', 'impact-connect-nonprofits-donation' ) ), $rows );

		echo '<h2>' . esc_html__( 'Latest donations (50)', 'impact-connect-nonprofits-donation' ) . '</h2>';
		$rows = array();
		foreach ( $recent as $r ) {
			$rows[] = array(
				esc_html( 'DON-' . $r->id ),
				esc_html( substr( (string) $r->created_at, 0, 16 ) ),
				esc_html( (string) $r->name ),
				esc_html( (string) $r->email ),
				esc_html( (string) $r->phone ),
				esc_html( trim( $r->city . ', ' . $r->state, ', ' ) ),
				esc_html( self::rs( $r->amount_paise ) ),
				esc_html( $r->status . ( $r->utr ? ' (UTR ' . $r->utr . ')' : '' ) ),
				esc_html( self::label( (string) $r->campaign ) ),
			);
		}
		self::table( array( __( 'Ref', 'impact-connect-nonprofits-donation' ), __( 'Date', 'impact-connect-nonprofits-donation' ), __( 'Name', 'impact-connect-nonprofits-donation' ), __( 'Email', 'impact-connect-nonprofits-donation' ), __( 'Phone', 'impact-connect-nonprofits-donation' ), __( 'Location', 'impact-connect-nonprofits-donation' ), __( 'Amount', 'impact-connect-nonprofits-donation' ), __( 'Status', 'impact-connect-nonprofits-donation' ), __( 'Cause', 'impact-connect-nonprofits-donation' ) ), $rows );
		$csv   = wp_nonce_url( admin_url( 'admin-post.php?action=icnd_export' ), 'icnd_export' );
		$lines = array(
			get_bloginfo( 'name' ) . ' - ' . __( 'donation summary', 'impact-connect-nonprofits-donation' ) . ' (' . wp_date( 'j M Y' ) . ')',
			sprintf( /* translators: 1: amount 2: count */ __( 'Received: %1$s (%2$d donations)', 'impact-connect-nonprofits-donation' ), self::rs( $all->total ), (int) $all->cnt ),
			sprintf( /* translators: 1: amount 2: count */ __( 'Today: %1$s (%2$d)', 'impact-connect-nonprofits-donation' ), self::rs( $tod->total ), (int) $tod->cnt ),
			sprintf( /* translators: 1: amount 2: count */ __( 'Waiting to be marked Paid: %1$s (%2$d)', 'impact-connect-nonprofits-donation' ), self::rs( $pend->total ), (int) $pend->cnt ),
			sprintf( /* translators: %d: count */ __( 'Donors who gave: %d', 'impact-connect-nonprofits-donation' ), $donors ),
		);
		$sum   = implode( "\n", $lines );
		echo '<h2>' . esc_html__( 'Share this report', 'impact-connect-nonprofits-donation' ) . '</h2><p class="icnd-share">';
		echo '<a class="button button-primary" target="_blank" rel="noopener" href="' . esc_attr( 'https://wa.me/?text=' . rawurlencode( $sum ) ) . '">' . esc_html__( 'Share on WhatsApp', 'impact-connect-nonprofits-donation' ) . '</a> ';
		echo '<a class="button" href="' . esc_attr( 'mailto:?subject=' . rawurlencode( $lines[0] ) . '&body=' . rawurlencode( $sum ) ) . '">' . esc_html__( 'Email summary', 'impact-connect-nonprofits-donation' ) . '</a> ';
		echo '<button type="button" class="button" id="icnd-share-csv" data-csv="' . esc_url( $csv ) . '" data-text="' . esc_attr( $sum ) . '" style="display:none">' . esc_html__( 'Share CSV file', 'impact-connect-nonprofits-donation' ) . '</button></p>';
		echo '<p class="description">' . esc_html__( 'The summary has totals only, no donor details. The CSV file has donor names, emails and phones, so share it only with people you trust.', 'impact-connect-nonprofits-donation' ) . '</p>';
		echo ICND_Assets::js( '(function(){var b=document.getElementById("icnd-share-csv");if(!b||!navigator.share||!window.File){return;}b.style.display="";b.addEventListener("click",function(){fetch(b.dataset.csv,{credentials:"same-origin"}).then(function(r){return r.blob();}).then(function(bl){var f=new File([bl],"donations-"+new Date().toISOString().slice(0,10)+".csv",{type:"text/csv"});var d={files:[f],title:"Donations",text:b.dataset.text};if(navigator.canShare&&!navigator.canShare(d)){d={title:"Donations",text:b.dataset.text};}return navigator.share(d);}).catch(function(){});});})();' ); // phpcs:ignore WordPress.Security.EscapeOutput
		echo '<p><a class="button" href="' . esc_url( $csv ) . '">' . esc_html__( 'Download CSV', 'impact-connect-nonprofits-donation' ) . '</a></p>';
		echo '<p class="description">' . esc_html__( 'City and state are asked on every donation. Full address is asked only when someone requests an 80G receipt.', 'impact-connect-nonprofits-donation' ) . '</p>';
		if ( isset( $_GET['access'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			$ac = sanitize_text_field( wp_unslash( $_GET['access'] ) ); // phpcs:ignore WordPress.Security.NonceVerification
			echo '<div class="notice notice-' . ( 'saved' === $ac ? 'success' : 'warning' ) . '"><p>' . esc_html( 'saved' === $ac ? __( 'Access saved.', 'impact-connect-nonprofits-donation' ) : sprintf( /* translators: %s: names */ __( 'Saved, but no user found for: %s', 'impact-connect-nonprofits-donation' ), rawurldecode( substr( $ac, 8 ) ) ) ) . '</p></div>';
		}
		ICND_Access::form();
		echo '</div>';
	}
}
