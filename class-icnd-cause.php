<?php
/**
 * Causes (campaigns): story, goal, progress, timeline, links, video.
 *
 * @package Nonprofit_Donations
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A cause is a post with a few extra fields. Donations to it carry the campaign key cause-ID.
 */
class ICND_Cause {

	const CPT = 'icnd_cause';

	/**
	 * Hook in.
	 */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'register' ) );
		add_action( 'add_meta_boxes', array( __CLASS__, 'boxes' ) );
		add_action( 'save_post_' . self::CPT, array( __CLASS__, 'save' ), 10, 2 );
		add_filter( 'the_content', array( __CLASS__, 'content' ), 20 );
		add_filter( 'wp_robots', array( __CLASS__, 'robots' ), 99 );
		add_filter( 'wp_sitemaps_post_types', array( __CLASS__, 'no_sitemap' ) );
		add_shortcode( 'icnd_cause_progress', array( __CLASS__, 'shortcode_progress' ) );
	}

	/**
	 * Register the post type. Not in search or sitemaps; reachable by its own link.
	 */
	public static function register() {
		register_post_type(
			self::CPT,
			array(
				'labels'              => array(
					'name'          => __( 'Causes', 'impact-connect-nonprofits-donation' ),
					'singular_name' => __( 'Cause', 'impact-connect-nonprofits-donation' ),
					'add_new_item'  => __( 'Add cause', 'impact-connect-nonprofits-donation' ),
					'edit_item'     => __( 'Edit cause', 'impact-connect-nonprofits-donation' ),
				),
				'public'              => false,
				'publicly_queryable'  => true,
				'show_ui'             => true,
				'show_in_menu'        => 'icnd',
				'show_in_rest'        => true,
				'exclude_from_search' => true,
				'has_archive'         => false,
				'rewrite'             => array(
					'slug'       => 'cause',
					'with_front' => false,
				),
				'supports'            => array( 'title', 'editor', 'thumbnail' ),
				'capability_type'     => 'post',
			)
		);
		$rules = get_option( 'rewrite_rules' );
		if ( get_option( 'icnd_cause_flush' ) !== ICND_VERSION || ( is_array( $rules ) && ! preg_grep( '#^cause/#', array_keys( $rules ) ) ) ) {
			flush_rewrite_rules( false );
			update_option( 'icnd_cause_flush', ICND_VERSION, false );
		}
	}

	/**
	 * Keep causes out of core sitemaps.
	 *
	 * @param array $types Post types.
	 * @return array
	 */
	public static function no_sitemap( $types ) {
		unset( $types[ self::CPT ] );
		return $types;
	}

	/**
	 * Causes are not for search engines until the owner decides otherwise.
	 *
	 * @param array $robots Robots directives.
	 * @return array
	 */
	public static function robots( $robots ) {
		if ( is_singular( self::CPT ) ) {
			$robots['noindex']  = true;
			$robots['nofollow'] = true;
			unset( $robots['index'] );
		}
		return $robots;
	}

	/**
	 * Meta box.
	 */
	public static function boxes() {
		add_meta_box( 'icnd_cause_fields', __( 'Cause details', 'impact-connect-nonprofits-donation' ), array( __CLASS__, 'box' ), self::CPT, 'normal', 'high' );
	}

	/**
	 * Render the meta box.
	 *
	 * @param WP_Post $post Post.
	 */
	public static function box( $post ) {
		wp_nonce_field( 'icnd_cause_save', 'icnd_cause_nonce' );
		$g = function ( $k ) use ( $post ) {
			return (string) get_post_meta( $post->ID, '_icnd_' . $k, true );
		};
		?>
		<p><label><strong><?php echo esc_html__( 'Goal amount (Rs)', 'impact-connect-nonprofits-donation' ); ?></strong><br><input type="number" min="0" name="icnd_goal" value="<?php echo esc_attr( $g( 'goal' ) ); ?>"></label></p>
		<p><label><strong><?php echo esc_html__( 'Collected offline (Rs)', 'impact-connect-nonprofits-donation' ); ?></strong><br><input type="number" min="0" name="icnd_offline" value="<?php echo esc_attr( $g( 'offline' ) ); ?>"></label><br><span class="description"><?php echo esc_html__( 'Cash or bank transfers outside this form. Paid donations through the form are added automatically.', 'impact-connect-nonprofits-donation' ); ?></span></p>
		<p><label><strong><?php echo esc_html__( 'Deadline', 'impact-connect-nonprofits-donation' ); ?></strong><br><input type="date" name="icnd_deadline" value="<?php echo esc_attr( $g( 'deadline' ) ); ?>"></label></p>
		<p><label><strong><?php echo esc_html__( 'Video link (YouTube or Vimeo)', 'impact-connect-nonprofits-donation' ); ?></strong><br><input class="large-text" type="url" name="icnd_video" value="<?php echo esc_attr( $g( 'video' ) ); ?>"></label></p>
		<p><label><strong><?php echo esc_html__( 'Audio link (mp3 or other audio file URL, optional)', 'impact-connect-nonprofits-donation' ); ?></strong><br><input class="large-text" type="url" name="icnd_audio" value="<?php echo esc_attr( $g( 'audio' ) ); ?>"></label></p>
		<p><label><strong><?php echo esc_html__( 'Timeline (one per line: date | text)', 'impact-connect-nonprofits-donation' ); ?></strong><br><textarea class="large-text" rows="5" name="icnd_timeline" placeholder="2026-10-09 | Surgery scheduled"><?php echo esc_textarea( $g( 'timeline' ) ); ?></textarea></label></p>
		<p><label><strong><?php echo esc_html__( 'What a donation does (one per line: rupees | what it provides)', 'impact-connect-nonprofits-donation' ); ?></strong><br><textarea class="large-text" rows="4" name="icnd_impact" placeholder="500 | School books for one child for a month"><?php echo esc_textarea( $g( 'impact' ) ); ?></textarea></label><br><span class="description"><?php echo esc_html__( 'Shown to donors on the details screen. Only put real, checkable numbers here. Leave empty to show no breakdown.', 'impact-connect-nonprofits-donation' ); ?></span></p>
		<p><label><strong><?php echo esc_html__( 'How donors can choose the money be used (one option per line, optional)', 'impact-connect-nonprofits-donation' ); ?></strong><br><textarea class="large-text" rows="3" name="icnd_uses" placeholder="Books and school supplies"><?php echo esc_textarea( $g( 'uses' ) ); ?></textarea></label><br><span class="description"><?php echo esc_html__( 'Shown after payment as a "how should we use your donation" choice. Empty shows three general options.', 'impact-connect-nonprofits-donation' ); ?></span></p>
		<p><label><strong><?php echo esc_html__( 'Links (one per line: label | https://...)', 'impact-connect-nonprofits-donation' ); ?></strong><br><textarea class="large-text" rows="3" name="icnd_links" placeholder="Hospital estimate | https://example.org/estimate"><?php echo esc_textarea( $g( 'links' ) ); ?></textarea></label></p>
		<p class="description"><?php echo esc_html__( 'Photos: set the cover as the featured image and add more photos in the story text.', 'impact-connect-nonprofits-donation' ); ?></p>
		<?php
	}

	/**
	 * Save fields.
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $post    Post.
	 */
	public static function save( $post_id, $post ) {
		if ( ! isset( $_POST['icnd_cause_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['icnd_cause_nonce'] ) ), 'icnd_cause_save' ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		update_post_meta( $post_id, '_icnd_goal', isset( $_POST['icnd_goal'] ) ? absint( $_POST['icnd_goal'] ) : 0 );
		update_post_meta( $post_id, '_icnd_offline', isset( $_POST['icnd_offline'] ) ? absint( $_POST['icnd_offline'] ) : 0 );
		$dl = isset( $_POST['icnd_deadline'] ) ? sanitize_text_field( wp_unslash( $_POST['icnd_deadline'] ) ) : '';
		update_post_meta( $post_id, '_icnd_deadline', preg_match( '/^\d{4}-\d{2}-\d{2}$/', $dl ) ? $dl : '' );
		update_post_meta( $post_id, '_icnd_video', isset( $_POST['icnd_video'] ) ? esc_url_raw( wp_unslash( $_POST['icnd_video'] ) ) : '' );
		update_post_meta( $post_id, '_icnd_audio', isset( $_POST['icnd_audio'] ) ? esc_url_raw( wp_unslash( $_POST['icnd_audio'] ) ) : '' );
		update_post_meta( $post_id, '_icnd_timeline', isset( $_POST['icnd_timeline'] ) ? sanitize_textarea_field( wp_unslash( $_POST['icnd_timeline'] ) ) : '' );
		update_post_meta( $post_id, '_icnd_impact', isset( $_POST['icnd_impact'] ) ? sanitize_textarea_field( wp_unslash( $_POST['icnd_impact'] ) ) : '' );
		update_post_meta( $post_id, '_icnd_uses', isset( $_POST['icnd_uses'] ) ? sanitize_textarea_field( wp_unslash( $_POST['icnd_uses'] ) ) : '' );
		update_post_meta( $post_id, '_icnd_links', isset( $_POST['icnd_links'] ) ? sanitize_textarea_field( wp_unslash( $_POST['icnd_links'] ) ) : '' );
	}

	/**
	 * Use-of-funds choices for a cause, with general defaults.
	 *
	 * @param int $id Cause ID (0 for none).
	 * @return array
	 */
	public static function uses_data( $id ) {
		$out = array();
		if ( $id ) {
			foreach ( explode( "\n", (string) get_post_meta( $id, '_icnd_uses', true ) ) as $ln ) {
				$ln = trim( $ln );
				if ( '' !== $ln ) {
					$out[] = mb_substr( $ln, 0, 100 );
				}
			}
		}
		if ( ! $out ) {
			$out = array( __( 'Wherever it is needed most', 'impact-connect-nonprofits-donation' ), __( 'Directly for the people this cause helps', 'impact-connect-nonprofits-donation' ), __( 'Running costs that keep the work going', 'impact-connect-nonprofits-donation' ) );
		}
		return array_slice( $out, 0, 6 );
	}

	/**
	 * Impact lines for a cause: list of [rupees, text].
	 *
	 * @param int $id Cause ID.
	 * @return array
	 */
	public static function impact_data( $id ) {
		$out = array();
		foreach ( explode( "\n", (string) get_post_meta( $id, '_icnd_impact', true ) ) as $ln ) {
			$p = array_map( 'trim', explode( '|', $ln, 2 ) );
			if ( 2 === count( $p ) && (int) $p[0] > 0 && '' !== $p[1] ) {
				$out[] = array( (int) $p[0], $p[1] );
			}
		}
		return array_slice( $out, 0, 8 );
	}

	/**
	 * Rupees collected: paid donations for this cause plus the offline figure.
	 *
	 * @param int $id Cause ID.
	 * @return int
	 */
	public static function collected( $id ) {
		global $wpdb;
		$t     = ICND_DB::table( 'donations' );
		$paise = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(amount_paise),0) FROM {$t} WHERE status = 'paid' AND campaign = %s", 'cause-' . (int) $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (int) floor( $paise / 100 ) + (int) get_post_meta( $id, '_icnd_offline', true );
	}

	/**
	 * Progress markup.
	 *
	 * @param int $id Cause ID.
	 * @return string
	 */
	public static function progress_html( $id ) {
		$goal = (int) get_post_meta( $id, '_icnd_goal', true );
		$got  = self::collected( $id );
		$pct  = $goal > 0 ? min( 100, (int) floor( $got * 100 / $goal ) ) : 0;
		$dl   = (string) get_post_meta( $id, '_icnd_deadline', true );
		$left = '';
		if ( $dl ) {
			$days = (int) floor( ( strtotime( $dl . ' 23:59:59' ) - current_time( 'timestamp' ) ) / DAY_IN_SECONDS ); // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp.Requested
			$left = $days >= 0 ? sprintf( /* translators: %d: days */ _n( '%d day left', '%d days left', $days, 'impact-connect-nonprofits-donation' ), $days ) : __( 'Ended', 'impact-connect-nonprofits-donation' );
		}
		ob_start();
		?>
		<div class="icnd-progress">
			<div class="icnd-bar" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?php echo esc_attr( $pct ); ?>"><span style="width:<?php echo esc_attr( $pct ); ?>%"></span></div>
			<p class="icnd-prog-line"><strong>&#8377;<?php echo esc_html( number_format_i18n( $got ) ); ?></strong>
			<?php if ( $goal > 0 ) : ?>
				<?php /* translators: %s: goal amount */ echo esc_html( sprintf( __( 'raised of Rs %s goal', 'impact-connect-nonprofits-donation' ), number_format_i18n( $goal ) ) ); ?> <span class="icnd-pct">(<?php echo esc_html( $pct ); ?>%)</span>
			<?php endif; ?>
			<?php if ( $left ) : ?>
				<span class="icnd-left"><?php echo esc_html( $left ); ?></span>
			<?php endif; ?></p>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Shortcode for a progress bar on any page.
	 *
	 * @param array $a Attributes.
	 * @return string
	 */
	public static function shortcode_progress( $a ) {
		$a = shortcode_atts( array( 'id' => 0 ), $a );
		wp_enqueue_style( 'icnd-donate', ICND_URL . 'donate.css', array(), ICND_VERSION );
		return self::progress_html( (int) $a['id'] );
	}

	/**
	 * Donor count: distinct paid donors for a cause.
	 *
	 * @param int $id Cause ID.
	 * @return int
	 */
	public static function donor_count( $id ) {
		global $wpdb;
		$t = ICND_DB::table( 'donations' );
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT donor_id) FROM {$t} WHERE status = 'paid' AND campaign = %s", 'cause-' . (int) $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Everything a donor should know about a cause, without the donate form: cover, numbers,
	 * story, audio, video, timeline, links. Used on the cause page and inside the donate form.
	 *
	 * @param int    $id      Cause ID.
	 * @param string $content Story HTML.
	 * @param bool   $title   Show the title above (inside the donate form the dropdown already names it).
	 * @return string
	 */
	public static function detail_html( $id, $content, $title = true ) {
		$out = '';
		if ( has_post_thumbnail( $id ) ) {
			$out .= '<div class="icnd-cover">' . get_the_post_thumbnail( $id, 'large' ) . '</div>';
		}
		if ( $title ) {
			$out .= '<h3 class="icnd-ct">' . esc_html( get_the_title( $id ) ) . '</h3>';
		}
		$goal   = (int) get_post_meta( $id, '_icnd_goal', true );
		$got    = self::collected( $id );
		$donors = self::donor_count( $id );
		$out   .= self::progress_html( $id );
		$out   .= '<ul class="icnd-stats">';
		$out   .= '<li><strong>&#8377;' . esc_html( number_format_i18n( $got ) ) . '</strong><span>' . esc_html__( 'raised so far', 'impact-connect-nonprofits-donation' ) . '</span></li>';
		if ( $goal > 0 ) {
			$out .= '<li><strong>&#8377;' . esc_html( number_format_i18n( $goal ) ) . '</strong><span>' . esc_html__( 'total needed', 'impact-connect-nonprofits-donation' ) . '</span></li>';
			$out .= '<li><strong>&#8377;' . esc_html( number_format_i18n( max( 0, $goal - $got ) ) ) . '</strong><span>' . esc_html__( 'still to raise', 'impact-connect-nonprofits-donation' ) . '</span></li>';
		}
		if ( $donors > 0 ) {
			$out .= '<li><strong>' . esc_html( number_format_i18n( $donors ) ) . '</strong><span>' . esc_html( _n( 'donor', 'donors', $donors, 'impact-connect-nonprofits-donation' ) ) . '</span></li>';
		}
		$out  .= '</ul>';
		$out  .= '<div class="icnd-story">' . $content . '</div>';
		$audio = (string) get_post_meta( $id, '_icnd_audio', true );
		if ( $audio ) {
			$out .= '<div class="icnd-audio"><p class="icnd-h">' . esc_html__( 'Listen', 'impact-connect-nonprofits-donation' ) . '</p>' . wp_audio_shortcode(
				array(
					'src'     => $audio,
					'preload' => 'none',
				)
			) . '</div>';
		}
		$video = (string) get_post_meta( $id, '_icnd_video', true );
		if ( $video ) {
			$embed = preg_match( '/\.(mp4|webm|m4v)(\?.*)?$/i', $video ) ? wp_video_shortcode(
				array(
					'src'     => $video,
					'preload' => 'none',
					'width'   => 640,
				)
			) : wp_oembed_get( $video, array( 'width' => 640 ) );
			if ( $embed ) {
				$out .= '<div class="icnd-video">' . $embed . '</div><p class="icnd-video-link"><a href="' . esc_url( $video ) . '" rel="noopener nofollow">' . esc_html__( 'Watch the video in a new tab', 'impact-connect-nonprofits-donation' ) . '</a></p>';
			}
		}
		$tl = array_filter( array_map( 'trim', explode( "\n", (string) get_post_meta( $id, '_icnd_timeline', true ) ) ) );
		if ( $tl ) {
			$out .= '<h3 class="icnd-h">' . esc_html__( 'Timeline', 'impact-connect-nonprofits-donation' ) . '</h3><ol class="icnd-timeline">';
			foreach ( $tl as $line ) {
				$p = array_map( 'trim', explode( '|', $line, 2 ) );
				if ( 2 === count( $p ) ) {
					$ts   = strtotime( $p[0] );
					$out .= '<li><time>' . esc_html( $ts ? wp_date( get_option( 'date_format' ), $ts ) : $p[0] ) . '</time><span>' . esc_html( $p[1] ) . '</span></li>';
				}
			}
			$out .= '</ol>';
		}
		$lk = array_filter( array_map( 'trim', explode( "\n", (string) get_post_meta( $id, '_icnd_links', true ) ) ) );
		if ( $lk ) {
			$out .= '<h3 class="icnd-h">' . esc_html__( 'Links', 'impact-connect-nonprofits-donation' ) . '</h3><ul class="icnd-links">';
			foreach ( $lk as $line ) {
				$p = array_map( 'trim', explode( '|', $line, 2 ) );
				if ( 2 === count( $p ) && preg_match( '#^https?://#i', $p[1] ) ) {
					$out .= '<li><a href="' . esc_url( $p[1] ) . '" rel="noopener nofollow">' . esc_html( $p[0] ) . '</a></li>';
				}
			}
			$out .= '</ul>';
		}
		return $out;
	}

	/**
	 * Build the cause page body.
	 *
	 * @param string $content Original story.
	 * @return string
	 */
	public static function content( $content ) {
		if ( ! is_singular( self::CPT ) || ! in_the_loop() || ! is_main_query() ) {
			return $content;
		}
		$id = get_the_ID();
		wp_enqueue_style( 'icnd-donate', ICND_URL . 'donate.css', array(), ICND_VERSION );
		$out   = '<div class="icnd-cause">' . self::detail_html( $id, $content, false );
		$dl    = (string) get_post_meta( $id, '_icnd_deadline', true );
		$ended = $dl && strtotime( $dl . ' 23:59:59' ) < current_time( 'timestamp' ); // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp.Requested
		if ( $ended ) {
			$out .= '<p class="icnd-upi-note">' . esc_html__( 'This cause has ended. Thank you to everyone who gave.', 'impact-connect-nonprofits-donation' ) . '</p>';
		} else {
			$out .= ICND_Block::render(
				array(
					'heading'  => __( 'Support this cause', 'impact-connect-nonprofits-donation' ),
					'campaign' => 'cause-' . $id,
				)
			);
		}
		return $out . '</div>';
	}
}
