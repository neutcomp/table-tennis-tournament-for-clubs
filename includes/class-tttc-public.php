<?php
/**
 * Public shortcodes.
 *
 * @package TableTennisTournamentForClubs
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class TTTC_Public {
	private static $instance;
	private $signup_error = '';
	private $signup_form = array();

	public function __construct() {
		self::$instance = $this;
		add_shortcode( 'tttc_tournaments', array( $this, 'tournaments_shortcode' ) );
		add_shortcode( 'tttc_players', array( $this, 'players_shortcode' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_filter( 'script_loader_tag', array( $this, 'exclude_public_scripts_from_delay' ), 10, 2 );
		add_action( 'init', array( $this, 'register_rewrite' ) );
		add_action( 'init', array( $this, 'flush_pending_tournament_rewrite_rules' ), 99 );
		add_filter( 'query_vars', array( $this, 'query_vars' ) );
		add_action( 'template_redirect', array( $this, 'render_tournament_page' ) );
		add_action( 'template_redirect', array( $this, 'render_player_page' ) );
		add_action( 'rest_api_init', array( $this, 'register_rest_routes' ) );
	}

	public function register_rest_routes() {
		register_rest_route(
			'tttc/v1',
			'/tournaments/(?P<id>\d+)/version',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'rest_score_version' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'id' => array( 'sanitize_callback' => 'absint' ),
				),
			)
		);
	}

	public function rest_score_version( $request ) {
		$tournament_id = absint( $request['id'] );
		if ( TTTC_Plugin::TOURNAMENT_POST_TYPE !== get_post_type( $tournament_id ) || 'publish' !== get_post_status( $tournament_id ) ) {
			return new WP_Error( 'tttc_not_found', __( 'Tournament not found.', 'table-tennis-tournament-for-clubs' ), array( 'status' => 404 ) );
		}

		$response = rest_ensure_response( array( 'version' => $this->score_version( $tournament_id ) ) );
		$response->header( 'Cache-Control', 'no-cache, no-store, must-revalidate, max-age=0' );

		return $response;
	}

	private function score_version( $tournament_id ) {
		global $wpdb;
		$score_state  = $wpdb->get_row( $wpdb->prepare( 'SELECT COUNT(*) AS total, MAX( updated_at ) AS updated FROM %i WHERE tournament_id = %d', TTTC_Plugin::scores_table_name(), $tournament_id ) );
		$player_state = $wpdb->get_var( $wpdb->prepare( "SELECT GROUP_CONCAT( CONCAT_WS( ':', player_id, COALESCE( seed, 0 ), COALESCE( rating, 0 ) ) ORDER BY player_id ) FROM %i WHERE tournament_id = %d", TTTC_Plugin::table_name(), $tournament_id ) );

		return md5(
			implode(
				'|',
				array(
					$score_state ? $score_state->total : 0,
					$score_state ? $score_state->updated : '',
					(string) $player_state,
					get_post_meta( $tournament_id, TTTC_Plugin::TOURNAMENT_META_STATUS, true ),
					wp_json_encode( TTTC_Plugin::get_tournament_game_formats( $tournament_id ) ),
					wp_json_encode( get_post_meta( $tournament_id, TTTC_Plugin::TOURNAMENT_META_PLACEMENT_POOLS, true ) ),
					TTTC_Plugin::get_tournament_competition_format( $tournament_id ),
					get_post_field( 'post_modified_gmt', $tournament_id ),
				)
			)
		);
	}

	private function is_tv_mode() {
		$show_tv = get_query_var( 'showtv' );

		return in_array( strtolower( sanitize_text_field( $show_tv ) ), array( 'true', '1' ), true );
	}

	private function is_user_initiated_navigation() {
		foreach ( array( 'HTTP_SEC_PURPOSE', 'HTTP_PURPOSE' ) as $header ) {
			if ( ! isset( $_SERVER[ $header ] ) ) {
				continue;
			}

			$purpose = strtolower( (string) wp_unslash( $_SERVER[ $header ] ) );
			if ( false !== strpos( $purpose, 'prefetch' ) || false !== strpos( $purpose, 'prerender' ) ) {
				return false;
			}
		}

		if ( isset( $_SERVER['HTTP_SEC_FETCH_USER'] ) ) {
			return '?1' === trim( (string) wp_unslash( $_SERVER['HTTP_SEC_FETCH_USER'] ) );
		}

		if (
			isset( $_SERVER['HTTP_SEC_FETCH_MODE'], $_SERVER['HTTP_SEC_FETCH_DEST'], $_SERVER['HTTP_SEC_FETCH_SITE'], $_SERVER['HTTP_REFERER'], $_SERVER['REQUEST_URI'] )
			&& 'navigate' === strtolower( (string) wp_unslash( $_SERVER['HTTP_SEC_FETCH_MODE'] ) )
			&& 'document' === strtolower( (string) wp_unslash( $_SERVER['HTTP_SEC_FETCH_DEST'] ) )
			&& 'same-origin' === strtolower( (string) wp_unslash( $_SERVER['HTTP_SEC_FETCH_SITE'] ) )
		) {
			$referer_path = wp_parse_url( wp_unslash( $_SERVER['HTTP_REFERER'] ), PHP_URL_PATH );
			$request_path = wp_parse_url( wp_unslash( $_SERVER['REQUEST_URI'] ), PHP_URL_PATH );
			if ( is_string( $referer_path ) && is_string( $request_path ) && $referer_path === $request_path ) {
				return false;
			}
		}

		return true;
	}

	public function enqueue_assets() {
		wp_enqueue_style( 'tttc-public', TTTC_URL . 'assets/public.css', array(), TTTC_VERSION . '.' . filemtime( TTTC_PATH . 'assets/public.css' ) );
	}

	public function exclude_public_scripts_from_delay( $tag, $handle ) {
		if ( ! in_array( $handle, array( 'tttc-qrcode', 'tttc-qrcode-utf8', 'tttc-public' ), true ) ) {
			return $tag;
		}

		return str_replace( '<script ', '<script data-no-defer="1" ', $tag );
	}

	public static function instance() {
		return self::$instance;
	}

	public static function register_rewrite() {
		$url_base = preg_quote( TTTC_Plugin::get_tournament_url_base(), '#' );
		add_rewrite_rule( '^' . $url_base . '/([^/]+)/([0-9]{2}-[0-9]{2}-[0-9]{4})/?$', 'index.php?tttc_tournament=$matches[1]&tttc_tournament_date=$matches[2]', 'top' );
		add_rewrite_rule( '^speler/([^/]+)/([0-9]+)/?$', 'index.php?tttc_player=$matches[1]&tttc_player_id=$matches[2]', 'top' );
	}

	public function flush_pending_tournament_rewrite_rules() {
		if ( ! get_transient( TTTC_Plugin::TRANSIENT_FLUSH_TOURNAMENT_REWRITES ) ) {
			return;
		}

		delete_transient( TTTC_Plugin::TRANSIENT_FLUSH_TOURNAMENT_REWRITES );
		flush_rewrite_rules( false );
	}

	public function query_vars( $vars ) {
		$vars[] = 'tttc_tournament';
		$vars[] = 'tttc_tournament_date';
		$vars[] = 'tttc_player';
		$vars[] = 'tttc_player_id';
		$vars[] = 'tttc_tournament_id';
		$vars[] = 'tournament_id';
		$vars[] = 'tttc_signup';
		$vars[] = 'tttc_unsubscribe';
		$vars[] = 'tttc_unsubscribe_player';
		$vars[] = 'tttc_unsubscribe_nonce';
		$vars[] = 'tttc_unsubscribe_token';
		$vars[] = 'showtv';

		return $vars;
	}

	public function tournament_url( $tournament_id ) {
		$date = get_post_meta( $tournament_id, TTTC_Plugin::TOURNAMENT_META_DATE, true );
		if ( ! $date ) {
			return '';
		}

		$date_object = DateTime::createFromFormat( 'Y-m-d', $date );
		if ( ! $date_object ) {
			return '';
		}

		return home_url( user_trailingslashit( TTTC_Plugin::get_tournament_url_base() . '/' . get_post_field( 'post_name', $tournament_id ) . '/' . $date_object->format( 'd-m-Y' ) ) );
	}

	public function player_url( $player_id, $tournament_id = 0 ) {
		if ( TTTC_Plugin::PLAYER_POST_TYPE !== get_post_type( $player_id ) ) {
			return '';
		}

		$url = home_url( user_trailingslashit( 'speler/' . get_post_field( 'post_name', $player_id ) . '/' . absint( $player_id ) ) );
		if ( $tournament_id && TTTC_Plugin::TOURNAMENT_POST_TYPE === get_post_type( $tournament_id ) ) {
			$url = add_query_arg( 'tttc_tournament_id', absint( $tournament_id ), $url );
		}

		return $url;
	}

	public function tournaments_page_url() {
		global $wpdb;
		$page_id = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts} WHERE post_type = 'page' AND post_status = 'publish' AND post_content LIKE %s ORDER BY ID ASC LIMIT 1",
				'%' . $wpdb->esc_like( '[tttc_tournaments' ) . '%'
			)
		);

		$url = $page_id ? get_permalink( $page_id ) : home_url( '/' );

		return apply_filters( 'tttc_tournaments_page_url', $url, $page_id );
	}

	public function players_page_url() {
		global $wpdb;
		$page_id = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts} WHERE post_type = 'page' AND post_status = 'publish' AND post_content LIKE %s ORDER BY ID ASC LIMIT 1",
				'%' . $wpdb->esc_like( '[tttc_players' ) . '%'
			)
		);

		$url = $page_id ? get_permalink( $page_id ) : home_url( '/' );

		return apply_filters( 'tttc_players_page_url', $url, $page_id );
	}

	private function render_breadcrumbs( $items ) {
		if ( empty( $items ) ) {
			return;
		}
		?>
<nav class="tttc-breadcrumbs" aria-label="<?php esc_attr_e( 'Breadcrumbs', 'table-tennis-tournament-for-clubs' ); ?>"
	style="margin-bottom: 20px;">
	<div class="tttc-breadcrumbs__list" itemscope itemtype="https://schema.org/BreadcrumbList"
		style="display: flex; flex-wrap: wrap; align-items: center; gap: 6px 8px; margin: 0; padding: 0; font-size: 14px; line-height: 1.4;">
		<?php foreach ( $items as $index => $item ) :
					$position = $index + 1;
					$is_last  = $position === count( $items );
					?>
		<span class="tttc-breadcrumbs__item" itemprop="itemListElement" itemscope itemtype="https://schema.org/ListItem"
			style="display: inline-flex; align-items: center; gap: 6px 8px;">
			<?php if ( ! empty( $item['url'] ) && ! $is_last ) : ?>
			<a class="tttc-breadcrumbs__link" href="<?php echo esc_url( $item['url'] ); ?>" itemprop="item"><span
					itemprop="name"><?php echo esc_html( $item['label'] ); ?></span></a>
			<span class="tttc-breadcrumbs__separator" aria-hidden="true"
				style="color: #8c8f94; font-size: 13px; user-select: none;">&gt;</span>
			<?php else : ?>
			<span class="tttc-breadcrumbs__current" aria-current="page" itemprop="name"
				style="color: #646970; font-weight: 500;"><?php echo esc_html( $item['label'] ); ?></span>
			<?php endif; ?>
			<meta itemprop="position" content="<?php echo esc_attr( $position ); ?>">
		</span>
		<?php endforeach; ?>
	</div>
</nav>
<?php
	}

	public function tournament_schedule( $tournament_id ) {
		$players      = $this->assigned_players( $tournament_id );
		$distribution = TTTC_Plugin::get_tournament_group_distribution( $tournament_id );
		if ( 'placement_pools' === TTTC_Plugin::get_tournament_competition_format( $tournament_id ) ) {
			$placement_schedule = $this->placement_schedule_from_players( $tournament_id, $players, $distribution );
			if ( ! empty( $placement_schedule ) ) {
				return $placement_schedule;
			}
		}
		$group_sizes = TTTC_Plugin::get_tournament_group_sizes( $tournament_id );
		if ( false === $group_sizes ) {
			return array();
		}
		if ( ! empty( $group_sizes ) ) {
			if ( array_sum( $group_sizes ) !== count( $players ) ) {
				return array();
			}
			$group_count = count( $group_sizes );
		} else {
			$group_count = $this->group_count( count( $players ), $tournament_id );
			$group_sizes = null;
		}
		$schedule    = array();

		foreach ( $this->build_groups( $players, $group_count, $distribution, $group_sizes ) as $group ) {
			$schedule[] = array(
				'players' => $group,
				'rounds'  => $this->group_matches( $group ),
			);
		}

		return $schedule;
	}

	public function placement_pool_competitions( $tournament_id, $schedule, $scores, $game_formats, $no_follow_up_rounds, $full_follow_up_rounds = false ) {
		$placement_formats = $game_formats;
		$placement_formats['preliminary'] = $game_formats['intermediate'];
		$competitions = array();

		foreach ( array( 'A', 'B', 'C' ) as $pool ) {
			$pool_groups = array_values(
				array_filter(
					$schedule,
					function( $group_schedule ) use ( $pool ) {
						return isset( $group_schedule['pool'] ) && $pool === $group_schedule['pool'];
					}
				)
			);
			if ( empty( $pool_groups ) ) {
				continue;
			}

			$group_scores = TTTC_Plugin::group_scores( $pool_groups, $scores, 'placement' );
			$competitions[ $pool ] = array(
				'schedule'    => $pool_groups,
				'competition' => TTTC_Competition::calculate(
					$pool_groups,
					array_merge( $scores, $group_scores ),
					$placement_formats,
					$no_follow_up_rounds,
					$pool,
					$full_follow_up_rounds
				),
			);
		}

		return $competitions;
	}

	public function placement_pool_schedule( $tournament_id, $pools = null ) {
		if ( null === $pools ) {
			$pools = get_post_meta( $tournament_id, TTTC_Plugin::TOURNAMENT_META_PLACEMENT_POOLS, true );
		}
		if ( ! is_array( $pools ) ) {
			return array();
		}
		$distribution = TTTC_Plugin::get_tournament_group_distribution( $tournament_id );

		$players_by_id = array();
		foreach ( $this->assigned_players( $tournament_id ) as $player ) {
			$players_by_id[ (int) $player->ID ] = $player;
		}

		$schedule = array();
		foreach ( array( 'A', 'B', 'C' ) as $pool ) {
			$players = array();
			foreach ( isset( $pools[ $pool ] ) && is_array( $pools[ $pool ] ) ? $pools[ $pool ] : array() as $player_id ) {
				$player_id = absint( $player_id );
				if ( isset( $players_by_id[ $player_id ] ) ) {
					$players[] = $players_by_id[ $player_id ];
				}
			}
			$group_count = $this->group_count( count( $players ), $tournament_id );
			$group_count = max( 1, min( count( $players ), $group_count ) );
			$groups      = 1 === $group_count ? array( $players ) : $this->build_groups( $players, $group_count, $distribution );
			foreach ( $groups as $group_index => $group_players ) {
				$group_key = 1 === count( $groups ) ? $pool : $pool . '-' . ( $group_index + 1 );
				$label     = sprintf( __( 'Pool %s', 'table-tennis-tournament-for-clubs' ), $pool );
				if ( 1 < count( $groups ) ) {
					$label .= ' - ' . sprintf( __( 'Group %d', 'table-tennis-tournament-for-clubs' ), $group_index + 1 );
				}
				$schedule[ $group_key ] = array(
					'label'         => $label,
					'pool'          => $pool,
					'position_pool' => 1 === count( $groups ) ? $pool : $pool . ' - ' . sprintf( __( 'Group %d', 'table-tennis-tournament-for-clubs' ), $group_index + 1 ),
					'score_group'   => $pool,
					'players'       => $group_players,
					'rounds'        => $this->group_matches( $group_players ),
				);
			}
		}

		return $schedule;
	}

	private function placement_schedule_from_players( $tournament_id, $players, $distribution = 'snake' ) {
		if ( count( $players ) < 9 ) {
			return array();
		}
		$sizes = TTTC_Plugin::get_tournament_group_sizes( $tournament_id );
		if ( ! is_array( $sizes ) || empty( $sizes ) ) {
			$sizes = TTTC_Plugin::placement_group_sizes( count( $players ) );
		} elseif ( array_sum( $sizes ) !== count( $players ) ) {
			return array();
		}
		if ( empty( $sizes ) ) {
			return array();
		}

		$groups = $this->build_groups( $players, count( $sizes ), $distribution, $sizes );

		$schedule = array();
		foreach ( $groups as $index => $group ) {
			$schedule[] = array(
				'label'   => sprintf( __( 'Group %d', 'table-tennis-tournament-for-clubs' ), $index + 1 ),
				'players' => $group,
				'rounds'  => $this->group_matches( $group ),
			);
		}

		return $schedule;
	}

	// Assign each match a counter who is not playing in that match, balancing assignments within the round.
	public function round_counters( $players, $round, $round_number = 0 ) {
		$assignment_counts = array();
		$player_count      = count( $players );
		foreach ( $players as $player ) {
			$assignment_counts[ $player->ID ] = 0;
		}
		$counters = array();
		foreach ( $round as $match_index => $match ) {
			$playing = array(
				$match[0]->ID => true,
				$match[1]->ID => true,
			);
			$eligible = array();
			if ( $player_count > 0 ) {
				$start = ( $round_number + count( $counters ) ) % $player_count;
				for ( $offset = 0; $offset < $player_count; $offset++ ) {
					$player = $players[ ( $start + $offset ) % $player_count ];
					if ( ! isset( $playing[ $player->ID ] ) ) {
						$eligible[] = $player;
					}
				}
			}

			$candidates = $eligible;
			if ( empty( $candidates ) ) {
				$candidates = array( $match[0], $match[1] );
			}
			$counter = $candidates[0];
			foreach ( $candidates as $candidate ) {
				if ( $assignment_counts[ $candidate->ID ] < $assignment_counts[ $counter->ID ] ) {
					$counter = $candidate;
				}
			}
			$counters[ $match_index ]        = $counter->post_title;
			$assignment_counts[ $counter->ID ]++;
		}

		return $counters;
	}

	public function render_tournament_page() {
		$slug = get_query_var( 'tttc_tournament' );
		$date = get_query_var( 'tttc_tournament_date' );
		if ( ! $slug || ! $date ) {
			return;
		}

		$query = new WP_Query( array( 'post_type' => TTTC_Plugin::TOURNAMENT_POST_TYPE, 'post_status' => 'publish', 'name' => sanitize_title( $slug ), 'posts_per_page' => 1 ) );
		if ( ! $query->have_posts() ) {
			return;
		}

		$query->the_post();
		$tournament_id = get_the_ID();
		$stored_date   = get_post_meta( $tournament_id, TTTC_Plugin::TOURNAMENT_META_DATE, true );
		$stored_date_object = DateTime::createFromFormat( 'Y-m-d', $stored_date );
		$expected_date      = $stored_date_object ? $stored_date_object->format( 'd-m-Y' ) : '';
		wp_reset_postdata();
		if ( $expected_date !== $date || get_post_field( 'post_name', $tournament_id ) !== sanitize_title( $slug ) ) {
			return;
		}

		if ( ! is_user_logged_in() && $this->is_user_initiated_navigation() ) {
			$view_count = absint( get_post_meta( $tournament_id, TTTC_Plugin::TOURNAMENT_META_VISITS, true ) );
			update_post_meta( $tournament_id, TTTC_Plugin::TOURNAMENT_META_VISITS, $view_count + 1 );
		}

		if ( $this->is_tv_mode() ) {
			$this->render_tv_page( $tournament_id );
			exit;
		}

		if ( is_user_logged_in() && ( '1' === get_post_meta( $tournament_id, TTTC_Plugin::TOURNAMENT_META_ASK_JOINING, true ) || ( current_user_can( 'edit_posts' ) && current_user_can( 'edit_post', $tournament_id ) ) ) ) {
			nocache_headers();
		}

		$this->handle_signup( $tournament_id );

		wp_enqueue_style( 'tttc-public', TTTC_URL . 'assets/public.css', array(), TTTC_VERSION . '.' . filemtime( TTTC_PATH . 'assets/public.css' ) );
		if ( current_user_can( 'edit_posts' ) && current_user_can( 'edit_post', $tournament_id ) ) {
			wp_enqueue_style( 'dashicons' );
		}
		wp_enqueue_script(
			'tttc-qrcode',
			TTTC_URL . 'assets/vendor/qrcode.js',
			array(),
			TTTC_VERSION . '.' . filemtime( TTTC_PATH . 'assets/vendor/qrcode.js' ),
			true
		);
		wp_enqueue_script(
			'tttc-qrcode-utf8',
			TTTC_URL . 'assets/vendor/qrcode_UTF8.js',
			array( 'tttc-qrcode' ),
			TTTC_VERSION . '.' . filemtime( TTTC_PATH . 'assets/vendor/qrcode_UTF8.js' ),
			true
		);
		wp_enqueue_script(
			'tttc-public',
			TTTC_URL . 'assets/public.js',
			array( 'tttc-qrcode-utf8' ),
			TTTC_VERSION . '.' . filemtime( TTTC_PATH . 'assets/public.js' ),
			true
		);
		$date_time = $this->display_date_time( $stored_date, get_post_meta( $tournament_id, TTTC_Plugin::TOURNAMENT_META_TIME, true ) );
		$this->add_page_meta(
			get_the_title( $tournament_id ),
			__( 'Table tennis tournament', 'table-tennis-tournament-for-clubs' ) . ' - ' . $date_time,
			$this->tournament_url( $tournament_id )
		);
		get_header();
		$this->render_tournament_detail( $tournament_id );
		get_footer();
		exit;
	}

	private function render_tv_page( $tournament_id ) {
		nocache_headers();
		show_admin_bar( false );
		// File mtime as version so TVs never keep a stale cached stylesheet or script.
		wp_register_style( 'tttc-tv', TTTC_URL . 'assets/tv.css', array(), TTTC_VERSION . '.' . filemtime( TTTC_PATH . 'assets/tv.css' ) );
		wp_register_script( 'tttc-tv', TTTC_URL . 'assets/public.js', array(), TTTC_VERSION . '.' . filemtime( TTTC_PATH . 'assets/public.js' ), true );
		?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>

<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<meta name="robots" content="noindex, nofollow">
	<title><?php echo esc_html( get_the_title( $tournament_id ) ); ?></title>
	<?php wp_print_styles( array( 'tttc-tv' ) ); ?>
</head>

<body class="tttc-tv">
	<?php $this->render_tv_view( $tournament_id ); ?>
	<?php wp_print_scripts( array( 'tttc-tv' ) ); ?>
</body>

</html>
<?php
	}

	private function render_tv_view( $tournament_id ) {
		$status      = get_post_meta( $tournament_id, TTTC_Plugin::TOURNAMENT_META_STATUS, true );
		$schedule    = $this->tournament_schedule( $tournament_id );
		$placement_format = 'placement_pools' === TTTC_Plugin::get_tournament_competition_format( $tournament_id ) && count( $this->assigned_players( $tournament_id ) ) >= 9;
		$game_formats = TTTC_Plugin::get_tournament_game_formats( $tournament_id );
		$games       = $game_formats['preliminary'];
		$scores      = $this->saved_scores( $tournament_id );
		$no_follow_up_rounds = '1' === get_post_meta( $tournament_id, TTTC_Plugin::TOURNAMENT_META_NO_FOLLOW_UP, true );
		$full_follow_up_rounds = '1' === get_post_meta( $tournament_id, TTTC_Plugin::TOURNAMENT_META_FULL_FOLLOW_UP, true );
		$competition = TTTC_Competition::calculate( $schedule, $scores, $game_formats, $no_follow_up_rounds, '', $full_follow_up_rounds );
		$crossover_panels = $this->crossover_panels( $competition['stages'] );
		$has_slides  = in_array( $status, array( 'active', 'completed' ), true ) && ! empty( $schedule );
		$tv_interval = absint( get_option( TTTC_Plugin::OPTION_TV_INTERVAL, 20 ) );
		?>
<main class="tttc-tv-screen" data-tttc-tv data-tournament="<?php echo esc_attr( $tournament_id ); ?>"
	data-version="<?php echo esc_attr( $this->score_version( $tournament_id ) ); ?>"
	data-version-url="<?php echo esc_url( rest_url( 'tttc/v1/tournaments/' . $tournament_id . '/version' ) ); ?>"
	data-interval="<?php echo esc_attr( $tv_interval * 1000 ); ?>" data-poll="10000">
	<header class="tttc-tv-header">
		<div class="tttc-tv-header__title">
			<h1><?php echo esc_html( get_the_title( $tournament_id ) ); ?></h1>
			<span
				class="tttc-tv-date"><?php echo esc_html( $this->display_date_time( get_post_meta( $tournament_id, TTTC_Plugin::TOURNAMENT_META_DATE, true ), get_post_meta( $tournament_id, TTTC_Plugin::TOURNAMENT_META_TIME, true ) ) ); ?></span>
		</div>
		<div class="tttc-tv-header__meta">
			<?php if ( 'active' === $status ) : ?><span
				class="tttc-tv-live"><?php esc_html_e( 'Live', 'table-tennis-tournament-for-clubs' ); ?></span><?php endif; ?>
			<span class="tttc-tv-indicator" aria-live="polite"></span>
			<span class="tttc-tv-clock"></span>
		</div>
		<div class="tttc-tv-progress" aria-hidden="true"><span></span></div>
	</header>
	<div class="tttc-tv-slides">
		<?php if ( ! $has_slides ) : ?>
		<section class="tttc-tv-slide tttc-tv-slide--notice" data-tttc-label="">
			<p class="tttc-tv-notice">
				<?php esc_html_e( 'The match schedule is not available yet.', 'table-tennis-tournament-for-clubs' ); ?></p>
		</section>
		<?php else : ?>
		<?php foreach ( $schedule as $index => $group_schedule ) : ?>
		<?php
						// translators: %d is the group number.
						$group_label = sprintf( __( 'Group %d', 'table-tennis-tournament-for-clubs' ), $index + 1 );
						?>
		<section class="tttc-tv-slide" data-tttc-label="<?php echo esc_attr( $group_label ); ?>"
			<?php echo 0 === $index ? '' : ' hidden'; ?>>
			<h2><?php echo esc_html( $group_label ); ?></h2>
			<div class="tttc-tv-grid">
				<?php foreach ( $group_schedule['rounds'] as $round_number => $round ) :
									// translators: %d is the round number.
									$round_label = sprintf( __( 'Round %d', 'table-tennis-tournament-for-clubs' ), $round_number + 1 );
									?>
				<div class="tttc-tv-card">
					<h3><?php echo esc_html( $round_label ); ?></h3>
					<?php
										$rows     = array();
										$counters = $this->round_counters( $group_schedule['players'], $round, $round_number );
										foreach ( $round as $match_index => $match ) {
											$match_key = $this->match_key( $match[0]->ID, $match[1]->ID );
											$rows[]    = array( TTTC_Plugin::get_player_name( $match[0] ), TTTC_Plugin::get_player_name( $match[1] ), isset( $scores[ $match_key ] ) ? $scores[ $match_key ] : array(), $counters[ $match_index ] );
										}
										$this->render_tv_match_table( $rows, $games );
										?>
				</div>
				<?php endforeach; ?>
				<?php if ( ! empty( $competition['groups'][ $index ]['complete'] ) ) : ?>
				<div class="tttc-tv-card tttc-tv-card--standings">
					<h3><?php esc_html_e( 'Standings', 'table-tennis-tournament-for-clubs' ); ?></h3>
					<table class="tttc-tv-standings">
						<thead>
							<tr>
								<th><?php esc_html_e( 'Pos', 'table-tennis-tournament-for-clubs' ); ?></th>
								<th><?php esc_html_e( 'Player', 'table-tennis-tournament-for-clubs' ); ?></th>
								<th><?php esc_html_e( 'Wins', 'table-tennis-tournament-for-clubs' ); ?></th>
								<th><?php esc_html_e( 'Losses', 'table-tennis-tournament-for-clubs' ); ?></th>
								<th><?php esc_html_e( 'Games', 'table-tennis-tournament-for-clubs' ); ?></th>
								<th><?php esc_html_e( 'Points', 'table-tennis-tournament-for-clubs' ); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( $competition['groups'][ $index ]['standings'] as $rank => $standing ) : ?>
							<tr>
								<td><?php echo esc_html( $rank + 1 ); ?></td>
								<td class="tttc-tv-name"><?php echo esc_html( TTTC_Plugin::get_player_name( $standing['player'] ) ); ?></td>
								<td><?php echo esc_html( $standing['wins'] ); ?></td>
								<td><?php echo esc_html( $standing['losses'] ); ?></td>
								<td><?php echo esc_html( $standing['games_for'] . '-' . $standing['games_against'] ); ?></td>
								<td><?php echo esc_html( $standing['points_for'] . '-' . $standing['points_against'] ); ?></td>
							</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				</div>
				<?php endif; ?>
			</div>
		</section>
		<?php endforeach; ?>
		<?php if ( $placement_format ) :
			$placement_pools = get_post_meta( $tournament_id, TTTC_Plugin::TOURNAMENT_META_PLACEMENT_POOLS, true );
			if ( is_array( $placement_pools ) ) :
				$placement_schedule = $this->placement_pool_schedule( $tournament_id, $placement_pools );
				$no_follow_up_rounds = '1' === get_post_meta( $tournament_id, TTTC_Plugin::TOURNAMENT_META_NO_FOLLOW_UP, true );
				$full_follow_up_rounds = '1' === get_post_meta( $tournament_id, TTTC_Plugin::TOURNAMENT_META_FULL_FOLLOW_UP, true );
				$pool_competitions = $this->placement_pool_competitions( $tournament_id, $placement_schedule, $scores, $game_formats, $no_follow_up_rounds, $full_follow_up_rounds );
				$pool_group_indexes = array();
				foreach ( $placement_schedule as $group_key => $pool_schedule ) :
					$pool = $pool_schedule['pool'];
					$group_index = isset( $pool_group_indexes[ $pool ] ) ? $pool_group_indexes[ $pool ] : 0;
					$pool_group_indexes[ $pool ] = $group_index + 1;
					$pool_competition = $pool_competitions[ $pool ]['competition'];
					$pool_label = $pool_schedule['label'];
					?>
					<section class="tttc-tv-slide" data-tttc-label="<?php echo esc_attr( $pool_label ); ?>" hidden>
						<h2><?php echo esc_html( $pool_label ); ?></h2>
						<div class="tttc-tv-grid">
							<?php foreach ( $pool_schedule['rounds'] as $round_number => $round ) :
								$round_label = sprintf( __( 'Round %d', 'table-tennis-tournament-for-clubs' ), $round_number + 1 );
								$rows = array();
								foreach ( $round as $match ) {
									$score_key = TTTC_Plugin::placement_score_key( 'placement', $pool_schedule['score_group'], $match[0]->ID, $match[1]->ID );
									$rows[] = array( TTTC_Plugin::get_player_name( $match[0] ), TTTC_Plugin::get_player_name( $match[1] ), isset( $scores[ $score_key ] ) ? $scores[ $score_key ] : array() );
								}
								?>
								<div class="tttc-tv-card"><h3><?php echo esc_html( $round_label ); ?></h3><?php $this->render_tv_match_table( $rows, $game_formats['intermediate'] ); ?></div>
							<?php endforeach; ?>
							<?php if ( ! empty( $pool_competition['groups'][ $group_index ]['complete'] ) ) : ?>
								<div class="tttc-tv-card tttc-tv-card--standings">
									<h3><?php esc_html_e( 'Standings', 'table-tennis-tournament-for-clubs' ); ?></h3>
									<table class="tttc-tv-standings"><thead><tr><th><?php esc_html_e( 'Pos', 'table-tennis-tournament-for-clubs' ); ?></th><th><?php esc_html_e( 'Player', 'table-tennis-tournament-for-clubs' ); ?></th><th><?php esc_html_e( 'Wins', 'table-tennis-tournament-for-clubs' ); ?></th></tr></thead><tbody>
									<?php foreach ( $pool_competition['groups'][ $group_index ]['standings'] as $rank => $standing ) : ?><tr><td><?php echo esc_html( $rank + 1 ); ?></td><td class="tttc-tv-name"><?php echo esc_html( TTTC_Plugin::get_player_name( $standing['player'] ) ); ?></td><td><?php echo esc_html( $standing['wins'] ); ?></td></tr><?php endforeach; ?>
									</tbody></table>
								</div>
							<?php endif; ?>
						</div>
					</section>
				<?php endforeach; ?>
				<?php foreach ( $pool_competitions as $pool => $pool_result ) :
					$pool_competition = $pool_result['competition'];
					foreach ( $pool_competition['stages'] as $stage ) :
						$stage_label = sprintf( __( 'Pool %1$s: %2$s', 'table-tennis-tournament-for-clubs' ), $pool, $stage['label'] );
						$stage_games = $game_formats[ $stage['phase'] ];
						?>
						<section class="tttc-tv-slide" data-tttc-label="<?php echo esc_attr( $stage_label ); ?>" hidden>
							<h2><?php echo esc_html( $stage_label ); ?></h2>
							<div class="tttc-tv-card tttc-tv-card--wide">
								<?php
								$rows = array();
								$waiting = __( 'Waiting for previous matches', 'table-tennis-tournament-for-clubs' );
								foreach ( $stage['matches'] as $match ) {
									$available = $match['players'][0] && $match['players'][1];
									$rows[] = array(
										$available ? TTTC_Plugin::get_player_name( $match['players'][0] ) : $waiting,
										$available ? TTTC_Plugin::get_player_name( $match['players'][1] ) : $waiting,
										isset( $scores[ $match['score_key'] ] ) ? $scores[ $match['score_key'] ] : array(),
									);
								}
								$this->render_tv_match_table( $rows, $stage_games );
								?>
							</div>
						</section>
					<?php endforeach; ?>
					<?php if ( ! empty( $pool_competition['places'] ) ) : ?>
						<?php $final_places_label = sprintf( __( 'Pool %s final places', 'table-tennis-tournament-for-clubs' ), $pool ); ?>
						<section class="tttc-tv-slide" data-tttc-label="<?php echo esc_attr( $final_places_label ); ?>" hidden>
							<h2><?php echo esc_html( $final_places_label ); ?></h2>
							<?php $this->render_places_list( $pool_competition['places'], $full_follow_up_rounds, true ); ?>
						</section>
					<?php endif; ?>
				<?php endforeach; ?>
			<?php endif; ?>
		<?php endif; ?>
		<?php if ( count( $schedule ) > 1 ) : ?>
		<?php foreach ( $crossover_panels as $panel ) :
			$stage_games = $game_formats[ $panel['stages'][0]['phase'] ];
			if ( in_array( $panel['id'], array( 'final', 'third-place' ), true ) && ( ! $panel['stages'][0]['matches'][0]['players'][0] || ! $panel['stages'][0]['matches'][0]['players'][1] ) ) {
				continue;
			}
			$stage_label = $panel['label'];
			?>
		<section class="tttc-tv-slide" data-tttc-label="<?php echo esc_attr( $stage_label ); ?>" hidden>
			<h2><?php echo esc_html( $stage_label ); ?></h2>
			<div class="tttc-tv-card tttc-tv-card--wide">
				<?php foreach ( $panel['stages'] as $stage ) : ?>
				<?php if ( ! empty( $panel['aggregate'] ) ) : ?><h3><?php echo esc_html( $stage['label'] ); ?></h3><?php endif; ?>
				<?php
									$rows    = array();
									$waiting = __( 'Waiting for previous matches', 'table-tennis-tournament-for-clubs' );
									foreach ( $stage['matches'] as $match ) {
										$available = $match['players'][0] && $match['players'][1];
										$rows[]    = array( $available ? TTTC_Plugin::get_player_name( $match['players'][0] ) : $waiting, $available ? TTTC_Plugin::get_player_name( $match['players'][1] ) : $waiting, isset( $scores[ $match['score_key'] ] ) ? $scores[ $match['score_key'] ] : array() );
									}
									$this->render_tv_match_table( $rows, $stage_games );
									?>
				<?php endforeach; ?>
			</div>
		</section>
		<?php endforeach; ?>
		<?php endif; ?>
		<?php if ( ! empty( $competition['places'] ) ) : ?>
		<section class="tttc-tv-slide"
			data-tttc-label="<?php esc_attr_e( 'Final places', 'table-tennis-tournament-for-clubs' ); ?>" hidden>
			<h2><?php esc_html_e( 'Final places', 'table-tennis-tournament-for-clubs' ); ?></h2>
			<?php $this->render_places_list( $competition['places'], $full_follow_up_rounds, true ); ?>
		</section>
		<?php endif; ?>
		<?php endif; ?>
	</div>
</main>
<?php
	}

	private function render_tv_match_table( $rows, $games ) {
		$required = (int) ceil( $games / 2 );
		?>
<div class="tttc-tv-matches">
	<?php foreach ( $rows as $row ) : list( $first_name, $second_name, $match_scores ) = $row; $counter = isset( $row[3] ) ? $row[3] : ''; $games_won = $this->games_won( $match_scores, $games ); $played = array_sum( $games_won ) > 0; ?>
	<div class="tttc-tv-match <?php echo $played ? 'is-played' : 'is-pending'; ?>">
		<div class="tttc-tv-match__players">
			<span class="tttc-tv-name tttc-tv-name--home<?php echo $games_won[0] >= $required ? ' is-winner' : ''; ?>">
				<?php echo esc_html( $first_name ); ?></span>
			<span class="tttc-tv-result"><span
					class="tttc-tv-result__pill"><?php echo $played ? esc_html( $games_won[0] . ' - ' . $games_won[1] ) : '&ndash;'; ?></span>
			</span>
			<span class="tttc-tv-name tttc-tv-name--away<?php echo $games_won[1] >= $required ? ' is-winner' : ''; ?>">
				<?php echo esc_html( $second_name ); ?></span>
		</div>
		<div class="tttc-tv-games">
			<?php for ( $game = 0; $game < $games; $game++ ) : $game_score = isset( $match_scores[ $game ] ) ? $match_scores[ $game ] : array( '', '' ); ?>
			<?php if ( '' !== (string) $game_score[0] || '' !== (string) $game_score[1] ) : ?>
			<span
				class="tttc-tv-game<?php echo absint( $game_score[0] ) > absint( $game_score[1] ) ? ' is-home' : ' is-away'; ?>"><?php echo esc_html( $game_score[0] . '-' . $game_score[1] ); ?></span>
			<?php endif; ?>
			<?php endfor; ?>
		</div>
		<?php if ( '' !== $counter ) : ?>
		<div class="tttc-tv-counter"><?php echo esc_html( sprintf( __( 'Counter: %s', 'table-tennis-tournament-for-clubs' ), $counter ) ); ?></div>
		<?php endif; ?>
	</div>
	<?php endforeach; ?>
</div>
<?php
	}

	public function render_player_page() {
		$slug      = get_query_var( 'tttc_player' );
		$player_id = absint( get_query_var( 'tttc_player_id' ) );
		if ( ! $slug || ! $player_id || TTTC_Plugin::PLAYER_POST_TYPE !== get_post_type( $player_id ) || 'publish' !== get_post_status( $player_id ) ) {
			return;
		}

		if ( get_post_field( 'post_name', $player_id ) !== sanitize_title( $slug ) ) {
			return;
		}

		wp_enqueue_style( 'tttc-public', TTTC_URL . 'assets/public.css', array(), TTTC_VERSION . '.' . filemtime( TTTC_PATH . 'assets/public.css' ) );
		$this->add_page_meta(
			TTTC_Plugin::get_player_name( $player_id ),
			get_bloginfo( 'description' ),
			home_url( 'speler/' . get_post_field( 'post_name', $player_id ) . '/' . $player_id . '/' )
		);
		get_header();
		$this->render_player_detail( $player_id );
		get_footer();
		exit;
	}

	// These pages are rewrite-only, so WordPress would otherwise give them the homepage title.
	private function add_page_meta( $title, $description, $url ) {
		add_filter(
			'document_title_parts',
			function () use ( $title ) {
				return array(
					'title' => $title,
					'site'  => get_bloginfo( 'name', 'display' ),
				);
			}
		);
		add_action(
			'wp_head',
			function () use ( $title, $description, $url ) {
				$tags = array(
					'og:type'        => 'website',
					'og:site_name'   => get_bloginfo( 'name' ),
					'og:title'       => $title,
					'og:description' => $description,
					'og:url'         => $url,
					'og:image'       => get_site_icon_url( 512 ),
				);
				foreach ( array_filter( $tags ) as $property => $content ) {
					printf( '<meta property="%s" content="%s">' . "\n", esc_attr( $property ), esc_attr( $content ) );
				}
			}
		);
	}

	private function render_player_detail( $player_id ) {
		$player_name = TTTC_Plugin::get_player_name( $player_id );
		$gender      = get_post_meta( $player_id, TTTC_Plugin::PLAYER_META_GENDER, true );
		$type        = get_post_meta( $player_id, TTTC_Plugin::PLAYER_META_TYPE, true );
		$gender_label = 'female' === $gender ? __( 'Female', 'table-tennis-tournament-for-clubs' ) : __( 'Male', 'table-tennis-tournament-for-clubs' );
		$gender_abbreviation = 'female' === $gender ? _x( 'F', 'female gender abbreviation', 'table-tennis-tournament-for-clubs' ) : _x( 'M', 'male gender abbreviation', 'table-tennis-tournament-for-clubs' );
		$type         = 'youth' === $type ? __( 'Youth', 'table-tennis-tournament-for-clubs' ) : __( 'Senior', 'table-tennis-tournament-for-clubs' );
		$tournaments  = $this->player_tournaments( $player_id );
		$tournament_param = absint( get_query_var( 'tttc_tournament_id', get_query_var( 'tournament_id' ) ) );
		$active_tournament = null;
		if ( $tournament_param && TTTC_Plugin::TOURNAMENT_POST_TYPE === get_post_type( $tournament_param ) && 'publish' === get_post_status( $tournament_param ) ) {
			$active_tournament = get_post( $tournament_param );
		} elseif ( ! empty( $tournaments ) ) {
			$active_tournament = $tournaments[0];
		}

		$breadcrumbs = array(
			array(
				'label' => __( 'Home', 'table-tennis-tournament-for-clubs' ),
				'url'   => home_url( '/' ),
			),
			array(
				'label' => __( 'Tournaments', 'table-tennis-tournament-for-clubs' ),
				'url'   => $this->tournaments_page_url(),
			),
		);

		if ( $active_tournament ) {
			$breadcrumbs[] = array(
				'label' => get_the_title( $active_tournament->ID ),
				'url'   => $this->tournament_url( $active_tournament->ID ),
			);
		}

		$breadcrumbs[] = array(
			'label' => $player_name,
			'url'   => '',
		);
		?>
<main class="tttc-public-player">
	<div class="tttc-public-player__inner">
		<?php $this->render_breadcrumbs( $breadcrumbs ); ?>
		<header class="tttc-public-player__header">
			<p class="tttc-public-player__eyebrow">
				<?php esc_html_e( 'Table tennis player', 'table-tennis-tournament-for-clubs' ); ?></p>
			<h1><?php echo esc_html( $player_name . ' (' . $gender_abbreviation . ')' ); ?></h1>
			<dl class="tttc-public-player__details">
				<div>
					<dt><?php esc_html_e( 'Gender', 'table-tennis-tournament-for-clubs' ); ?></dt>
					<dd><?php echo esc_html( $gender_label ); ?></dd>
				</div>
				<div>
					<dt><?php esc_html_e( 'Type', 'table-tennis-tournament-for-clubs' ); ?></dt>
					<dd><?php echo esc_html( $type ); ?></dd>
				</div>
				<div>
					<dt><?php esc_html_e( 'Rating', 'table-tennis-tournament-for-clubs' ); ?></dt>
					<dd><?php echo esc_html( get_post_meta( $player_id, TTTC_Plugin::PLAYER_META_RATING, true ) ); ?></dd>
				</div>
			</dl>
		</header>
		<section class="tttc-public-player__tournaments" aria-labelledby="tttc-player-tournaments-heading">
			<h2 id="tttc-player-tournaments-heading">
				<?php esc_html_e( 'Played tournaments', 'table-tennis-tournament-for-clubs' ); ?></h2>
			<?php if ( empty( $tournaments ) ) : ?>
			<p class="tttc-public-notice">
				<?php esc_html_e( 'No published tournaments found.', 'table-tennis-tournament-for-clubs' ); ?></p>
			<?php else : ?>
			<ul class="tttc-public-player__tournament-list">
				<?php foreach ( $tournaments as $tournament ) :
								$position       = $this->player_tournament_position( $player_id, $tournament->ID );
								$position_label = '';
								if ( is_array( $position ) ) {
									$position_label = sprintf( __( 'Position: %1$d in pool %2$s', 'table-tennis-tournament-for-clubs' ), $position['position'], $position['pool'] );
								} elseif ( $position ) {
									// translators: %d is the player's finishing position.
									$position_label = sprintf( __( 'Position: %d', 'table-tennis-tournament-for-clubs' ), $position );
								}
								?>
				<li>
					<div><a
							href="<?php echo esc_url( $this->tournament_url( $tournament->ID ) ); ?>"><?php echo esc_html( get_the_title( $tournament->ID ) ); ?></a>
						<span
							class="tttc-public-player__tournament-date"><?php echo esc_html( $this->display_date_time( get_post_meta( $tournament->ID, TTTC_Plugin::TOURNAMENT_META_DATE, true ), get_post_meta( $tournament->ID, TTTC_Plugin::TOURNAMENT_META_TIME, true ) ) ); ?></span>
					</div>
					<?php if ( $position_label ) : ?><span><?php echo esc_html( $position_label ); ?></span><?php endif; ?>
				</li>
				<?php endforeach; ?>
			</ul>
			<?php endif; ?>
		</section>
	</div>
</main>
<?php
	}

	public function tournaments_shortcode( $atts ) {
		wp_enqueue_style( 'tttc-public', TTTC_URL . 'assets/public.css', array(), TTTC_VERSION . '.' . filemtime( TTTC_PATH . 'assets/public.css' ) );
		$atts = shortcode_atts( array( 'id' => 0, 'limit' => 10 ), $atts, 'tttc_tournaments' );
		$can_view_internal = current_user_can( 'edit_posts' );
		$args = array(
			'post_type'      => TTTC_Plugin::TOURNAMENT_POST_TYPE,
			'post_status'    => 'publish',
			'posts_per_page' => max( 1, absint( $atts['limit'] ) ),
			'orderby'        => 'meta_value',
			'meta_key'       => TTTC_Plugin::TOURNAMENT_META_DATE,
			'order'          => 'DESC',
			'meta_query'     => array(
				array(
					'key'     => TTTC_Plugin::TOURNAMENT_META_STATUS,
					'value'   => array( 'draft', 'cancelled' ),
					'compare' => 'NOT IN',
				),
			),
		);
		if ( ! $can_view_internal ) {
			$args['meta_query'][] = array(
				'relation' => 'OR',
				array(
					'key'     => TTTC_Plugin::TOURNAMENT_META_HIDE_FROM_OVERVIEW,
					'value'   => '1',
					'compare' => '!=',
				),
				array(
					'key'     => TTTC_Plugin::TOURNAMENT_META_HIDE_FROM_OVERVIEW,
					'compare' => 'NOT EXISTS',
				),
			);
		}
		if ( absint( $atts['id'] ) ) {
			$args['p'] = absint( $atts['id'] );
		}
		$query = new WP_Query( $args );
		if ( ! $query->have_posts() ) {
			return '<p class="tttc-empty">' . esc_html__( 'No tournaments found.', 'table-tennis-tournament-for-clubs' ) . '</p>';
		}
		$output = '<div class="tttc-tournaments">';
		while ( $query->have_posts() ) {
			$query->the_post();
			$post_id     = get_the_ID();
			$status      = get_post_meta( $post_id, TTTC_Plugin::TOURNAMENT_META_STATUS, true );
			$is_internal = '1' === get_post_meta( $post_id, TTTC_Plugin::TOURNAMENT_META_HIDE_FROM_OVERVIEW, true );
			$signup_open = $this->is_signup_open( $post_id );
			$title       = '<a href="' . esc_url( $this->tournament_url( $post_id ) ) . '">' . esc_html( get_the_title() ) . '</a>';
			$card_class  = 'tttc-tournament tttc-tournament--' . esc_attr( $status );
			if ( $can_view_internal && $is_internal ) {
				$card_class .= ' tttc-tournament--internal';
			}
			$action_link = '';
			if ( 'upcoming' === $status ) {
				if ( $signup_open ) {
					$action_link = '<p class="tttc-tournament-action"><a href="' . esc_url( $this->tournament_url( $post_id ) ) . '" class="tttc-tournament-btn tttc-tournament-btn--upcoming">' . esc_html__( 'Signup now!', 'table-tennis-tournament-for-clubs' ) . ' &rarr;</a></p>';
				} else {
					$action_link = '<p class="tttc-tournament-action"><button type="button" class="tttc-tournament-btn tttc-tournament-btn--upcoming" disabled>' . esc_html__( 'Signup closed', 'table-tennis-tournament-for-clubs' ) . '</button></p>';
				}
			} elseif ( 'active' === $status ) {
				$action_link = '<p class="tttc-tournament-action"><a href="' . esc_url( $this->tournament_url( $post_id ) ) . '" class="tttc-tournament-btn tttc-tournament-btn--active">' . esc_html__( 'Show live score', 'table-tennis-tournament-for-clubs' ) . ' &rarr;</a></p>';
			} elseif ( 'completed' === $status ) {
				$action_link = '<p class="tttc-tournament-action"><a href="' . esc_url( $this->tournament_url( $post_id ) ) . '" class="tttc-tournament-btn tttc-tournament-btn--completed">' . esc_html__( 'Show results', 'table-tennis-tournament-for-clubs' ) . ' &rarr;</a></p>';
			}
			$output .= '<article class="' . esc_attr( $card_class ) . '"><header class="tttc-tournament__header"><h3>' . $title . '</h3></header><dl class="tttc-tournament__details"><div class="tttc-tournament__detail-item"><dt>' . esc_html__( 'Date', 'table-tennis-tournament-for-clubs' ) . '</dt><dd>' . esc_html( $this->display_date_time( get_post_meta( $post_id, TTTC_Plugin::TOURNAMENT_META_DATE, true ), get_post_meta( $post_id, TTTC_Plugin::TOURNAMENT_META_TIME, true ) ) ) . '</dd></div></dl>' . $action_link . '</article>';
		}
		wp_reset_postdata();
		return $output . '</div>';
	}

	private function render_tournament_detail( $tournament_id ) {
		$title       = get_the_title( $tournament_id );
		$stored_date = get_post_meta( $tournament_id, TTTC_Plugin::TOURNAMENT_META_DATE, true );
		$stored_time = get_post_meta( $tournament_id, TTTC_Plugin::TOURNAMENT_META_TIME, true );
		$status      = get_post_meta( $tournament_id, TTTC_Plugin::TOURNAMENT_META_STATUS, true );
		$description = get_post_meta( $tournament_id, TTTC_Plugin::TOURNAMENT_META_DESCRIPTION, true );
		$max_players = (int) get_post_meta( $tournament_id, TTTC_Plugin::TOURNAMENT_META_MAX_PLAYERS, true );
		$capacity = $this->signup_capacity( $tournament_id );
		$is_active         = 'active' === $status;
		$signup_state = sanitize_key( get_query_var( 'tttc_signup' ) );
		$is_signup_confirmation = in_array( $signup_state, array( 'success', 'not_joining', 'unsubscribed', 'unsubscribe_failed' ), true );
		$players     = $this->assigned_players( $tournament_id );
		$placement_format = 'placement_pools' === TTTC_Plugin::get_tournament_competition_format( $tournament_id ) && count( $players ) >= 9;
		$player_ratings = $this->assigned_player_ratings( $tournament_id );
		$show_player_ratings = $this->show_signup_ttapp_question( $tournament_id );
		$not_joining_responses = array();
		if ( '1' === get_post_meta( $tournament_id, TTTC_Plugin::TOURNAMENT_META_ASK_JOINING, true ) && is_user_logged_in() ) {
			$responses = get_post_meta( $tournament_id, TTTC_Plugin::TOURNAMENT_META_NOT_JOINING_RESPONSES, true );
			if ( is_array( $responses ) ) {
				foreach ( $responses as $response ) {
					if ( ! is_array( $response ) || ! isset( $response['name'] ) || ! is_string( $response['name'] ) || '' === trim( $response['name'] ) ) {
						continue;
					}

					$not_joining_responses[] = array(
						'name'   => $response['name'],
						'reason' => isset( $response['reason'] ) && is_string( $response['reason'] ) ? $response['reason'] : '',
					);
				}
			}
		}
		if ( ! $show_player_ratings ) {
			usort( $not_joining_responses, function ( $first, $second ) {
				return strnatcasecmp( remove_accents( $first['name'] ), remove_accents( $second['name'] ) );
			} );
		}
		$player_positions = array();
		foreach ( $players as $position => $player ) {
			$player_positions[ $player->ID ] = $position;
		}
		usort( $players, function ( $first, $second ) use ( $player_ratings, $player_positions, $show_player_ratings ) {
			if ( ! $show_player_ratings ) {
				return strnatcasecmp( remove_accents( TTTC_Plugin::get_player_name( $first ) ), remove_accents( TTTC_Plugin::get_player_name( $second ) ) );
			}
			$rating_order = ( isset( $player_ratings[ $second->ID ] ) ? $player_ratings[ $second->ID ] : 0 ) <=> ( isset( $player_ratings[ $first->ID ] ) ? $player_ratings[ $first->ID ] : 0 );
			return 0 !== $rating_order ? $rating_order : $player_positions[ $first->ID ] <=> $player_positions[ $second->ID ];
		} );
		$schedule    = $this->tournament_schedule( $tournament_id );
		$game_formats = TTTC_Plugin::get_tournament_game_formats( $tournament_id );
		$games       = $game_formats['preliminary'];
		$scores      = $this->saved_scores( $tournament_id );
		$no_follow_up_rounds = '1' === get_post_meta( $tournament_id, TTTC_Plugin::TOURNAMENT_META_NO_FOLLOW_UP, true );
		$full_follow_up_rounds = '1' === get_post_meta( $tournament_id, TTTC_Plugin::TOURNAMENT_META_FULL_FOLLOW_UP, true );
		$competition = TTTC_Competition::calculate( $schedule, $scores, $game_formats, $no_follow_up_rounds, '', $full_follow_up_rounds );
		$crossover_panels = $this->crossover_panels( $competition['stages'] );
		$page_url    = $this->tournament_url( $tournament_id );
		$breadcrumbs = array(
			array(
				'label' => __( 'Home', 'table-tennis-tournament-for-clubs' ),
				'url'   => home_url( '/' ),
			),
			array(
				'label' => __( 'Tournaments', 'table-tennis-tournament-for-clubs' ),
				'url'   => $this->tournaments_page_url(),
			),
			array(
				'label' => $title,
				'url'   => '',
			),
		);
		?>
<main class="tttc-public-tournament">
	<div class="tttc-public-tournament__inner">
		<?php $this->render_breadcrumbs( $breadcrumbs ); ?>
		<header class="tttc-public-tournament__header">
			<div class="tttc-public-tournament__header-text">
				<p class="tttc-public-tournament__eyebrow">
					<?php esc_html_e( 'Table tennis tournament', 'table-tennis-tournament-for-clubs' ); ?></p>
				<h1><?php echo esc_html( $title ); ?></h1>
				<p class="tttc-public-tournament__date"><?php echo esc_html( $this->display_date_time( $stored_date, $stored_time ) ); ?></p>
				<?php if ( $max_players > 0 ) : ?>
				<?php /* translators: %d is the maximum number of players. */ ?>
				<p class="tttc-public-tournament__max-players"><?php printf( esc_html__( 'Maximum players: %d', 'table-tennis-tournament-for-clubs' ), $max_players ); ?></p>
				<?php endif; ?>
				<?php if ( current_user_can( 'edit_posts' ) && current_user_can( 'edit_post', $tournament_id ) && ! in_array( $status, array( 'active', 'completed' ), true ) ) : ?>
				<div class="tttc-public-tournament__admin-links">
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=tttc-assignments&tournament_id=' . $tournament_id ) ); ?>"><span class="dashicons dashicons-groups" aria-hidden="true"></span> <?php esc_html_e( 'Tournament Players', 'table-tennis-tournament-for-clubs' ); ?></a>
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=tttc-order&tournament_id=' . $tournament_id ) ); ?>"><span class="dashicons dashicons-sort" aria-hidden="true"></span> <?php esc_html_e( 'Order Players', 'table-tennis-tournament-for-clubs' ); ?></a>
				</div>
				<?php endif; ?>
			</div>
			<?php if ( $page_url && ! $is_active && ! $is_signup_confirmation ) : ?>
			<img class="tttc-public-tournament__qr" data-tttc-qr="<?php echo esc_attr( $page_url ); ?>" width="200" height="200"
				alt="<?php esc_attr_e( 'QR code linking to this tournament page', 'table-tennis-tournament-for-clubs' ); ?>"
				loading="lazy">
			<?php endif; ?>
		</header>
		<?php if ( '' !== trim( $description ) ) : ?>
		<section class="tttc-public-tournament__description">
			<?php echo wpautop( esc_html( $description ) ); ?>
		</section>
		<?php endif; ?>
		<?php if ( 'not_joining' === $signup_state ) : ?>
			<section class="tttc-public-tournament__signup" aria-labelledby="tttc-not-joining-heading">
				<h2 id="tttc-not-joining-heading"><?php esc_html_e( 'Thank you for letting us know.', 'table-tennis-tournament-for-clubs' ); ?></h2>
				<p role="status"><?php esc_html_e( 'Your response has been sent.', 'table-tennis-tournament-for-clubs' ); ?></p>
			</section>
		<?php elseif ( 'success' === $signup_state ) : ?>
			<?php $this->render_signup_confirmation( $tournament_id ); ?>
		<?php elseif ( 'unsubscribed' === $signup_state ) : ?>
			<section class="tttc-public-tournament__signup" aria-labelledby="tttc-unsubscribe-heading">
				<h2 id="tttc-unsubscribe-heading"><?php esc_html_e( 'You have unsubscribed.', 'table-tennis-tournament-for-clubs' ); ?></h2>
				<p role="status"><?php esc_html_e( 'Your registration for this tournament has been removed.', 'table-tennis-tournament-for-clubs' ); ?></p>
			</section>
		<?php elseif ( 'unsubscribe_failed' === $signup_state ) : ?>
			<section class="tttc-public-tournament__signup" aria-labelledby="tttc-unsubscribe-failed-heading">
				<h2 id="tttc-unsubscribe-failed-heading"><?php esc_html_e( 'Could not unsubscribe.', 'table-tennis-tournament-for-clubs' ); ?></h2>
				<p role="status"><?php esc_html_e( 'This link is invalid or unsubscribing is no longer available.', 'table-tennis-tournament-for-clubs' ); ?></p>
			</section>
		<?php elseif ( $this->is_signup_open( $tournament_id ) && 'full' === $capacity ) : ?>
			<p class="tttc-public-notice" role="status"><?php esc_html_e( 'The maximum number of players has been reached.', 'table-tennis-tournament-for-clubs' ); ?></p>
		<?php elseif ( $this->is_signup_open( $tournament_id ) && 'error' === $capacity ) : ?>
			<p class="tttc-public-notice" role="alert"><?php esc_html_e( 'Signup availability could not be checked. Please try again later.', 'table-tennis-tournament-for-clubs' ); ?></p>
		<?php elseif ( $this->is_signup_open( $tournament_id ) ) : ?>
			<?php $this->render_signup_form( $tournament_id ); ?>
		<?php elseif ( 'upcoming' === $status ) : ?>
			<p class="tttc-public-notice"><?php esc_html_e( 'Signup is closed for this tournament.', 'table-tennis-tournament-for-clubs' ); ?></p>
		<?php endif; ?>
		<?php if ( ! $is_active ) : ?>
		<details class="tttc-public-tournament__players">
			<summary><span><?php esc_html_e( 'Players', 'table-tennis-tournament-for-clubs' ); ?> (<?php echo esc_html( count( $players ) ); ?>)<?php if ( ! empty( $not_joining_responses ) ) : ?> / <?php esc_html_e( 'Not joining', 'table-tennis-tournament-for-clubs' ); ?> (<?php echo esc_html( count( $not_joining_responses ) ); ?>)<?php endif; ?></span> <span
					class="tttc-players-expand-label"><?php esc_html_e( 'expand', 'table-tennis-tournament-for-clubs' ); ?></span><span
					class="tttc-players-collapse-label"><?php esc_html_e( 'collapse', 'table-tennis-tournament-for-clubs' ); ?></span>
			</summary>
			<?php if ( empty( $players ) && empty( $not_joining_responses ) ) : ?>
			<p><?php esc_html_e( 'Players will be announced soon.', 'table-tennis-tournament-for-clubs' ); ?></p>
			<?php else : ?>
			<?php if ( $show_player_ratings && ! empty( $players ) ) : ?>
			<div class="tttc-public-player-list-header" aria-hidden="true">
				<span><?php esc_html_e( 'Name', 'table-tennis-tournament-for-clubs' ); ?></span><span><?php esc_html_e( 'Rating', 'table-tennis-tournament-for-clubs' ); ?></span>
			</div>
			<?php endif; ?>
			<ol class="tttc-public-player-list<?php echo $show_player_ratings && ! empty( $players ) ? '' : ' tttc-public-player-list--no-rating'; ?>">
				<?php foreach ( $players as $player ) : ?>
				<li>
					<span><a href="<?php echo esc_url( $this->player_url( $player->ID, $tournament_id ) ); ?>"><?php echo esc_html( TTTC_Plugin::get_player_name( $player ) ); ?></a></span>
					<?php if ( $show_player_ratings ) : ?>
						<strong><?php echo esc_html( isset( $player_ratings[ $player->ID ] ) ? $player_ratings[ $player->ID ] : 0 ); ?></strong>
					<?php endif; ?>
				</li>
				<?php endforeach; ?>
				<?php foreach ( $not_joining_responses as $response ) : ?>
				<li class="tttc-public-player-list__not-joining"<?php if ( '' !== trim( $response['reason'] ) ) : ?>
					title="<?php echo esc_attr( $response['reason'] ); ?>"<?php endif; ?>>
					<span><?php echo esc_html( $response['name'] ); ?></span>
				</li>
				<?php endforeach; ?>
			</ol>
			<?php endif; ?>
		</details>
		<?php endif; ?>
		<?php if ( in_array( $status, array( 'active', 'completed' ), true ) && ! empty( $schedule ) ) : ?>
		<?php if ( $placement_format ) : ?>
			<?php $this->render_placement_results( $tournament_id, $schedule, $scores, $game_formats, $competition ); ?>
		<?php else : ?>
		<section class="tttc-public-groups" aria-labelledby="tttc-groups-heading">
			<h2 id="tttc-groups-heading"><?php esc_html_e( 'Groups and matches', 'table-tennis-tournament-for-clubs' ); ?>
			</h2>
			<div class="tttc-public-group-tabs" role="tablist"
				aria-label="<?php echo esc_attr( ! empty( $competition['stages'] ) ? __( 'Groups and crossover rounds', 'table-tennis-tournament-for-clubs' ) : __( 'Groups', 'table-tennis-tournament-for-clubs' ) ); ?>">
				<?php foreach ( $schedule as $index => $group_schedule ) :
								$tab_id   = 'tttc-group-tab-' . ( $index + 1 );
								$panel_id = 'tttc-group-panel-' . ( $index + 1 );
								// translators: %d is the group number.
								$group_label = sprintf( __( 'Group %d', 'table-tennis-tournament-for-clubs' ), $index + 1 );
								?>
				<button id="<?php echo esc_attr( $tab_id ); ?>"
					class="tttc-public-group-tab<?php echo 0 === $index ? ' is-active' : ''; ?>" type="button" role="tab"
					aria-controls="<?php echo esc_attr( $panel_id ); ?>"
					aria-selected="<?php echo 0 === $index ? 'true' : 'false'; ?>"
					tabindex="<?php echo 0 === $index ? '0' : '-1'; ?>"><?php echo esc_html( $group_label ); ?></button>
				<?php endforeach; ?>
				<?php if ( count( $schedule ) > 1 ) : ?>
				<?php foreach ( $crossover_panels as $panel ) :
					$tab_id = 'tttc-crossover-tab-' . $panel['id'];
					$panel_id = 'tttc-crossover-panel-' . $panel['id'];
					?>
				<button id="<?php echo esc_attr( $tab_id ); ?>" class="tttc-public-group-tab" type="button" role="tab"
					aria-controls="<?php echo esc_attr( $panel_id ); ?>" aria-selected="false"
					tabindex="-1"><?php echo esc_html( $panel['label'] ); ?></button>
				<?php endforeach; ?>
				<?php endif; ?>
				<?php if ( ! empty( $competition['places'] ) ) : ?>
				<button id="tttc-final-places-tab" class="tttc-public-group-tab" type="button" role="tab"
					aria-controls="tttc-final-places-panel" aria-selected="false"
					tabindex="-1"><?php esc_html_e( 'Final places', 'table-tennis-tournament-for-clubs' ); ?></button>
				<?php endif; ?>
			</div>
			<div class="tttc-public-group-grid">
				<?php foreach ( $schedule as $index => $group_schedule ) : ?>
				<?php
								$group_matrix   = $this->group_schedule_matrix( $group_schedule );
								$group_ranks    = array();
								$group_points   = array();
								$group_complete = ! empty( $competition['groups'][ $index ]['complete'] );
								// translators: %d is the group number.
								$group_label = sprintf( __( 'Group %d', 'table-tennis-tournament-for-clubs' ), $index + 1 );
								if ( isset( $competition['groups'][ $index ]['standings'] ) ) {
									foreach ( $competition['groups'][ $index ]['standings'] as $rank => $standing ) {
										$player_id = (int) $standing['player']->ID;
										$group_points[ $player_id ] = $standing['wins'];
										if ( $group_complete ) {
											$group_ranks[ $player_id ] = $rank + 1;
										}
									}
								}
								?>
				<section id="<?php echo esc_attr( 'tttc-group-panel-' . ( $index + 1 ) ); ?>"
					class="tttc-public-group<?php echo 0 === $index ? ' is-active' : ''; ?>" role="tabpanel"
					aria-labelledby="<?php echo esc_attr( 'tttc-group-tab-' . ( $index + 1 ) ); ?>"
					<?php echo 0 === $index ? '' : ' hidden'; ?>>
					<h3><?php echo esc_html( $group_label ); ?></h3>
					<table class="tttc-public-matches">
						<thead>
							<tr>
								<th><?php esc_html_e( 'No.', 'table-tennis-tournament-for-clubs' ); ?></th>
								<th><?php esc_html_e( 'Player', 'table-tennis-tournament-for-clubs' ); ?></th>
								<?php foreach ( $group_schedule['rounds'] as $round_number => $round ) :
													// translators: %d is the round number.
													$round_label = sprintf( __( 'Round %d', 'table-tennis-tournament-for-clubs' ), $round_number + 1 );
													?>
								<th><?php echo esc_html( $round_label ); ?></th>
								<?php endforeach; ?>
								<th><?php esc_html_e( 'Points', 'table-tennis-tournament-for-clubs' ); ?></th>
								<th><?php esc_html_e( 'Results', 'table-tennis-tournament-for-clubs' ); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( $group_schedule['players'] as $player_index => $player ) : ?>
							<tr>
								<td><?php echo esc_html( $player_index + 1 ); ?></td>
								<td><a
										href="<?php echo esc_url( $this->player_url( $player->ID, $tournament_id ) ); ?>"><?php echo esc_html( TTTC_Plugin::get_player_name( $player ) ); ?></a>
								</td>
								<?php foreach ( $group_schedule['rounds'] as $round_number => $round ) : ?>
								<?php $matrix_entry = $group_matrix[ (int) $player->ID ][ $round_number ]; ?>
								<?php if ( null === $matrix_entry ) : ?>
								<td class="is-bye"></td>
								<?php else : ?>
								<?php
															$match_result = '';
															$match_key    = $this->match_key( $player->ID, $matrix_entry['opponent']->ID );
															if ( isset( $scores[ $match_key ] ) ) {
																$match_games_won = $this->games_won( $scores[ $match_key ], $games );
																if ( array_sum( $match_games_won ) > 0 ) {
																	$player_side   = $matrix_entry['side'];
																	$opponent_side = 1 - $player_side;
																	$match_result = $match_games_won[ $player_side ] . '-' . $match_games_won[ $opponent_side ];
																}
															}
															?>
								<td><?php echo esc_html( $match_result ); ?></td>
								<?php endif; ?>
								<?php endforeach; ?>
								<td><?php echo isset( $group_points[ (int) $player->ID ] ) ? esc_html( $group_points[ (int) $player->ID ] ) : '0'; ?></td>
								<td>
									<?php echo isset( $group_ranks[ (int) $player->ID ] ) ? esc_html( $this->format_ordinal( $group_ranks[ (int) $player->ID ] ) ) : ''; ?>
								</td>
							</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
					<ul class="tttc-public-group__players">
						<?php foreach ( $group_schedule['players'] as $player ) : ?><li>
							<?php echo esc_html( TTTC_Plugin::get_player_name( $player ) ); ?></li><?php endforeach; ?>
					</ul>
					<div class="tttc-public-round-grid">
						<?php foreach ( $group_schedule['rounds'] as $round_number => $round ) :
										// translators: %d is the round number.
										$round_label = sprintf( __( 'Round %d', 'table-tennis-tournament-for-clubs' ), $round_number + 1 );
										?>
						<div class="tttc-public-round">
							<h4 class="tttc-public-round-title"><?php echo esc_html( $round_label ); ?></h4>
							<table class="tttc-public-matches">
								<thead>
									<tr>
										<th><?php esc_html_e( 'Match', 'table-tennis-tournament-for-clubs' ); ?></th>
										<th><?php esc_html_e( 'Player 1', 'table-tennis-tournament-for-clubs' ); ?></th>
										<th><?php esc_html_e( 'Player 2', 'table-tennis-tournament-for-clubs' ); ?></th><?php for ( $game = 1; $game <= $games; $game++ ) :
												// translators: %d is the game number.
												$game_label = sprintf( __( 'Game %d', 'table-tennis-tournament-for-clubs' ), $game );
												?><th><?php echo esc_html( $game_label ); ?></th><?php endfor; ?><th>
											<?php esc_html_e( 'Games won', 'table-tennis-tournament-for-clubs' ); ?></th>
									</tr>
								</thead>
								<tbody>
									<?php foreach ( $round as $match_number => $match ) : $match_key = $this->match_key( $match[0]->ID, $match[1]->ID ); $match_scores = isset( $scores[ $match_key ] ) ? $scores[ $match_key ] : array(); $games_won = $this->games_won( $match_scores, $games ); ?>
									<tr>
										<td><?php echo esc_html( $match_number + 1 ); ?></td>
										<td><?php echo esc_html( TTTC_Plugin::get_player_name( $match[0] ) ); ?></td>
										<td><?php echo esc_html( TTTC_Plugin::get_player_name( $match[1] ) ); ?></td>
										<?php for ( $game = 0; $game < $games; $game++ ) : $game_score = isset( $match_scores[ $game ] ) ? $match_scores[ $game ] : array( '', '' ); ?>
										<td><?php echo esc_html( (string) $game_score[0] . '-' . (string) $game_score[1] ); ?></td>
										<?php endfor; ?><td><?php echo esc_html( $games_won[0] . '-' . $games_won[1] ); ?></td>
									</tr><?php endforeach; ?>
								</tbody>
							</table>
						</div>
						<?php endforeach; ?>
					</div>
					<?php if ( ! empty( $competition['groups'][ $index ]['complete'] ) ) : ?>
					<div class="tttc-public-round-standings">
						<h4 class="tttc-public-round-standings-title">
							<?php esc_html_e( 'Standings', 'table-tennis-tournament-for-clubs' ); ?></h4>
						<table class="tttc-public-matches tttc-public-standings-table">
							<thead>
								<tr>
									<th><?php esc_html_e( 'Pos', 'table-tennis-tournament-for-clubs' ); ?></th>
									<th><?php esc_html_e( 'Player', 'table-tennis-tournament-for-clubs' ); ?></th>
									<th><?php esc_html_e( 'Wins', 'table-tennis-tournament-for-clubs' ); ?></th>
									<th><?php esc_html_e( 'Losses', 'table-tennis-tournament-for-clubs' ); ?></th>
									<th><?php esc_html_e( 'Games', 'table-tennis-tournament-for-clubs' ); ?></th>
									<th><?php esc_html_e( 'Points', 'table-tennis-tournament-for-clubs' ); ?></th>
								</tr>
							</thead>
							<tbody>
								<?php foreach ( $competition['groups'][ $index ]['standings'] as $rank => $standing ) : ?>
								<tr>
									<td><?php echo esc_html( $rank + 1 ); ?></td>
									<td><a
											href="<?php echo esc_url( $this->player_url( $standing['player']->ID, $tournament_id ) ); ?>"><?php echo esc_html( TTTC_Plugin::get_player_name( $standing['player'] ) ); ?></a>
									</td>
									<td><?php echo esc_html( $standing['wins'] ); ?></td>
									<td><?php echo esc_html( $standing['losses'] ); ?></td>
									<td><?php echo esc_html( $standing['games_for'] . '-' . $standing['games_against'] ); ?></td>
									<td><?php echo esc_html( $standing['points_for'] . '-' . $standing['points_against'] ); ?></td>
								</tr>
								<?php endforeach; ?>
							</tbody>
						</table>
					</div>
					<?php endif; ?>
				</section>
				<?php endforeach; ?>
			</div>
			<?php if ( count( $schedule ) > 1 ) : ?>
			<?php if ( ! empty( $competition['stages'] ) ) : ?>
			<div class="tttc-public-crossover"
				aria-label="<?php esc_attr_e( 'Crossover rounds', 'table-tennis-tournament-for-clubs' ); ?>">
				<?php foreach ( $crossover_panels as $panel ) : $panel_id = 'tttc-crossover-panel-' . $panel['id']; ?>
				<section id="<?php echo esc_attr( $panel_id ); ?>" class="tttc-public-group tttc-public-crossover-stage"
					role="tabpanel" aria-labelledby="<?php echo esc_attr( 'tttc-crossover-tab-' . $panel['id'] ); ?>" hidden>
					<h3><?php echo esc_html( $panel['label'] ); ?></h3>
					<?php foreach ( $panel['stages'] as $stage ) : $stage_games = $game_formats[ $stage['phase'] ]; ?>
					<?php if ( ! empty( $panel['aggregate'] ) ) : ?><h4><?php echo esc_html( $stage['label'] ); ?></h4><?php endif; ?>
					<table class="tttc-public-matches">
						<thead>
							<tr>
								<th><?php esc_html_e( 'Match', 'table-tennis-tournament-for-clubs' ); ?></th>
								<th><?php esc_html_e( 'Player 1', 'table-tennis-tournament-for-clubs' ); ?></th>
								<th><?php esc_html_e( 'Player 2', 'table-tennis-tournament-for-clubs' ); ?></th><?php for ( $game = 1; $game <= $stage_games; $game++ ) :
											// translators: %d is the game number.
											$game_label = sprintf( __( 'Game %d', 'table-tennis-tournament-for-clubs' ), $game );
											?><th><?php echo esc_html( $game_label ); ?></th><?php endfor; ?><th>
									<?php esc_html_e( 'Games won', 'table-tennis-tournament-for-clubs' ); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( $stage['matches'] as $match_number => $match ) : $available = $match['players'][0] && $match['players'][1]; $match_scores = isset( $scores[ $match['score_key'] ] ) ? $scores[ $match['score_key'] ] : array(); $games_won = $this->games_won( $match_scores, $stage_games ); ?>
							<tr>
								<td><?php echo esc_html( $match_number + 1 ); ?></td>
								<td>
									<?php echo esc_html( $available ? TTTC_Plugin::get_player_name( $match['players'][0] ) : __( 'Waiting for previous matches', 'table-tennis-tournament-for-clubs' ) ); ?>
								</td>
								<td>
									<?php echo esc_html( $available ? TTTC_Plugin::get_player_name( $match['players'][1] ) : __( 'Waiting for previous matches', 'table-tennis-tournament-for-clubs' ) ); ?>
								</td>
								<?php for ( $game = 0; $game < $stage_games; $game++ ) : $game_score = isset( $match_scores[ $game ] ) ? $match_scores[ $game ] : array( '', '' ); ?>
								<td><?php echo esc_html( (string) $game_score[0] . '-' . (string) $game_score[1] ); ?></td>
								<?php endfor; ?><td><?php echo esc_html( $games_won[0] . '-' . $games_won[1] ); ?></td>
							</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
					<?php endforeach; ?>
				</section>
				<?php endforeach; ?>
			</div>
			<?php endif; ?>
			<?php endif; ?>
			<?php if ( ! empty( $competition['places'] ) ) : ?>
			<section id="tttc-final-places-panel" class="tttc-public-group" role="tabpanel"
				aria-labelledby="tttc-final-places-tab" hidden>
				<h3><?php esc_html_e( 'Final places', 'table-tennis-tournament-for-clubs' ); ?></h3>
				<?php $this->render_places_list( $competition['places'], $full_follow_up_rounds ); ?>
			</section>
			<?php endif; ?>
		</section>
		<?php endif; ?>
		<?php elseif ( in_array( $status, array( 'active', 'completed' ), true ) && count( $players ) ) :
					$format_ranges = TTTC_Plugin::get_format_ranges( $tournament_id );
					$min_players   = isset( $format_ranges[1]['min'] ) ? $format_ranges[1]['min'] : 4;
					$max_players   = isset( $format_ranges[4]['max'] ) ? $format_ranges[4]['max'] : 28;
					// translators: 1: minimum number of players, 2: maximum number of players.
					$player_range_message = sprintf( __( 'A match schedule is available for tournaments with %1$d to %2$d active players.', 'table-tennis-tournament-for-clubs' ), $min_players, $max_players );
					?>
		<p class="tttc-public-notice"><?php echo esc_html( $player_range_message ); ?></p>
		<?php endif; ?>
	</div>
</main>
<?php
	}

	private function crossover_panels( $stages ) {
		$leading_stages   = array();
		$follow_up_stages = array();
		$third_place      = array();
		$final            = array();

		foreach ( $stages as $stage ) {
			if ( 0 === strpos( $stage['id'], 'place-' ) ) {
				$follow_up_stages[] = $stage;
			} elseif ( 'third-place' === $stage['id'] ) {
				$third_place[] = $stage;
			} elseif ( 'final' === $stage['id'] ) {
				$final[] = $stage;
			} else {
				$leading_stages[] = $stage;
			}
		}

		$panels = array();
		foreach ( $leading_stages as $stage ) {
			$panels[] = array(
				'id'        => $stage['id'],
				'label'     => $stage['label'],
				'stages'    => array( $stage ),
				'aggregate' => false,
			);
		}
		if ( ! empty( $follow_up_stages ) ) {
			$panels[] = array(
				'id'        => 'follow-up-positions',
				'label'     => __( 'Follow-up matches', 'table-tennis-tournament-for-clubs' ),
				'stages'    => $follow_up_stages,
				'aggregate' => true,
			);
		}
		foreach ( array_merge( $third_place, $final ) as $stage ) {
			$panels[] = array(
				'id'        => $stage['id'],
				'label'     => $stage['label'],
				'stages'    => array( $stage ),
				'aggregate' => false,
			);
		}

		return $panels;
	}

	private function render_places_list( $places, $full_follow_up_rounds, $tv = false ) {
		$visible_places = $full_follow_up_rounds ? $places : array_slice( $places, 0, 3 );
		$list_class     = $tv ? 'tttc-tv-places' : 'tttc-public-places';
		$sections       = array( array_slice( $visible_places, 0, 3 ) );
		if ( $full_follow_up_rounds && count( $visible_places ) > 3 ) {
			$sections[] = array_slice( $visible_places, 3 );
		}

		foreach ( $sections as $section_index => $section ) {
			if ( 0 < $section_index ) {
				echo '<hr>';
			}
			$start = 1 + ( 3 * $section_index );
			echo '<ol class="' . esc_attr( $list_class ) . '"' . ( 1 < $start ? ' start="' . esc_attr( $start ) . '"' : '' ) . '>';
			foreach ( $section as $index => $place ) {
				$rank = $start + $index;
				if ( $tv ) {
					echo '<li class="tttc-tv-place tttc-tv-place--' . esc_attr( $rank ) . '"><span class="tttc-tv-place__rank">' . esc_html( $rank ) . '</span><span class="tttc-tv-place__name">' . esc_html( TTTC_Plugin::get_player_name( $place['player'] ) ) . '</span></li>';
				} else {
					echo '<li>' . esc_html( TTTC_Plugin::get_player_name( $place['player'] ) ) . '</li>';
				}
			}
			echo '</ol>';
		}
	}

	private function render_placement_results( $tournament_id, $preliminary_schedule, $scores, $game_formats, $preliminary_competition ) {
		?>
		<section class="tttc-public-groups tttc-placement-results" aria-labelledby="tttc-groups-heading">
			<h2 id="tttc-groups-heading"><?php esc_html_e( 'Groups of 3 → A/B/C placement pools', 'table-tennis-tournament-for-clubs' ); ?></h2>
			<h3><?php esc_html_e( 'Preliminary groups', 'table-tennis-tournament-for-clubs' ); ?></h3>
			<div class="tttc-public-group-tabs" role="tablist" aria-label="<?php esc_attr_e( 'Preliminary groups', 'table-tennis-tournament-for-clubs' ); ?>">
				<?php foreach ( $preliminary_schedule as $index => $group_schedule ) : ?>
				<button id="<?php echo esc_attr( 'tttc-placement-preliminary-tab-' . ( $index + 1 ) ); ?>"
					class="tttc-public-group-tab<?php echo 0 === $index ? ' is-active' : ''; ?>" type="button" role="tab"
					aria-controls="<?php echo esc_attr( 'tttc-placement-preliminary-panel-' . ( $index + 1 ) ); ?>"
					aria-selected="<?php echo 0 === $index ? 'true' : 'false'; ?>"
					tabindex="<?php echo 0 === $index ? '0' : '-1'; ?>"><?php echo esc_html( $group_schedule['label'] ); ?></button>
				<?php endforeach; ?>
			</div>
			<div class="tttc-public-group-grid">
			<?php foreach ( $preliminary_schedule as $index => $group_schedule ) : ?>
				<?php
				$group_scores = TTTC_Plugin::group_scores( array( $group_schedule ), $scores, 'preliminary' );
				$group_competition = TTTC_Competition::calculate( array( $group_schedule ), $group_scores, $game_formats['preliminary'], true );
				?>
				<section id="<?php echo esc_attr( 'tttc-placement-preliminary-panel-' . ( $index + 1 ) ); ?>"
					class="tttc-public-group<?php echo 0 === $index ? ' is-active' : ''; ?>" role="tabpanel"
					aria-labelledby="<?php echo esc_attr( 'tttc-placement-preliminary-tab-' . ( $index + 1 ) ); ?>"
					<?php echo 0 === $index ? '' : ' hidden'; ?>>
				<?php
				$this->render_placement_group( $tournament_id, $group_schedule, $scores, 'preliminary', '', $group_competition['groups'][0] );
				?>
				</section>
			<?php endforeach; ?>
			</div>
			<?php
			$pools = get_post_meta( $tournament_id, TTTC_Plugin::TOURNAMENT_META_PLACEMENT_POOLS, true );
			if ( ! is_array( $pools ) ) :
				$preliminary_complete = ! empty( $preliminary_schedule );
				foreach ( $preliminary_competition['groups'] as $group ) {
					if ( empty( $group['complete'] ) ) {
						$preliminary_complete = false;
						break;
					}
				}
				?>
				<p class="tttc-public-notice"><?php echo esc_html( $preliminary_complete ? __( 'A/B/C placement pools will be shown after the organizer confirms the assignments.', 'table-tennis-tournament-for-clubs' ) : __( 'A/B/C placement pools will be shown after all preliminary matches are complete.', 'table-tennis-tournament-for-clubs' ) ); ?></p>
			<?php else : ?>
				<?php
				$pool_schedule = $this->placement_pool_schedule( $tournament_id, $pools );
				$no_follow_up_rounds = '1' === get_post_meta( $tournament_id, TTTC_Plugin::TOURNAMENT_META_NO_FOLLOW_UP, true );
				$full_follow_up_rounds = '1' === get_post_meta( $tournament_id, TTTC_Plugin::TOURNAMENT_META_FULL_FOLLOW_UP, true );
				$pool_competitions = $this->placement_pool_competitions( $tournament_id, $pool_schedule, $scores, $game_formats, $no_follow_up_rounds, $full_follow_up_rounds );
				?>
				<h3 class="tttc-placement-pools-heading"><?php esc_html_e( 'A/B/C placement pools', 'table-tennis-tournament-for-clubs' ); ?></h3>
				<p><?php esc_html_e( 'Each A/B/C follow-up group has its own standings; enabled follow-up rounds determine its final places.', 'table-tennis-tournament-for-clubs' ); ?></p>
				<?php
				$stage_tabs = array();
				$has_follow_up_positions = false;
				foreach ( $pool_competitions as $pool_result ) {
					foreach ( $pool_result['competition']['stages'] as $stage ) {
						if ( 0 === strpos( $stage['id'], 'place-' ) ) {
							$has_follow_up_positions = true;
						} else {
							$stage_tabs[ $stage['id'] ] = $stage['label'];
						}
					}
				}
				if ( $has_follow_up_positions ) {
					$stage_tabs['follow-up-positions'] = __( 'Follow-up matches', 'table-tennis-tournament-for-clubs' );
				}
				$stage_order = array( 'semifinals', 'winner-round', 'follow-up-positions', 'third-place', 'final' );
				$ordered_stage_tabs = array();
				foreach ( $stage_order as $stage_id ) {
					if ( isset( $stage_tabs[ $stage_id ] ) ) {
						$ordered_stage_tabs[ $stage_id ] = $stage_tabs[ $stage_id ];
						unset( $stage_tabs[ $stage_id ] );
					}
				}
				$ordered_stage_tabs += $stage_tabs;
				$active_pool = array_key_first( $pool_competitions );
				?>
				<div class="tttc-public-group-tabs" role="tablist" aria-label="<?php esc_attr_e( 'Placement results', 'table-tennis-tournament-for-clubs' ); ?>">
					<button id="tttc-placement-pools-tab" class="tttc-public-group-tab is-active" type="button" role="tab"
						aria-controls="tttc-placement-pools-panel" aria-selected="true" tabindex="0"><?php esc_html_e( 'Pools', 'table-tennis-tournament-for-clubs' ); ?></button>
					<?php foreach ( $ordered_stage_tabs as $stage_id => $stage_label ) :
						$tab_id = 'tttc-placement-stage-tab-' . sanitize_key( $stage_id );
						$panel_id = 'tttc-placement-stage-panel-' . sanitize_key( $stage_id );
						?>
						<button id="<?php echo esc_attr( $tab_id ); ?>" class="tttc-public-group-tab" type="button" role="tab"
							aria-controls="<?php echo esc_attr( $panel_id ); ?>" aria-selected="false"
							tabindex="-1"><?php echo esc_html( $stage_label ); ?></button>
					<?php endforeach; ?>
				</div>
				<div class="tttc-public-group-grid">
					<section id="tttc-placement-pools-panel" class="tttc-public-group is-active" role="tabpanel"
						aria-labelledby="tttc-placement-pools-tab">
						<div class="tttc-public-group-tabs" role="tablist" aria-label="<?php esc_attr_e( 'Placement pools', 'table-tennis-tournament-for-clubs' ); ?>">
							<?php foreach ( $pool_competitions as $pool => $pool_result ) :
								$pool_id = 'tttc-placement-pool-' . strtolower( $pool );
								$pool_tab_id = $pool_id . '-tab';
								$pool_panel_id = $pool_id . '-panel';
								$is_active = $active_pool === $pool;
								$pool_label = sprintf( __( 'Pool %s', 'table-tennis-tournament-for-clubs' ), $pool );
								?>
								<button id="<?php echo esc_attr( $pool_tab_id ); ?>"
									class="tttc-public-group-tab<?php echo $is_active ? ' is-active' : ''; ?>" type="button" role="tab"
									aria-controls="<?php echo esc_attr( $pool_panel_id ); ?>"
									aria-selected="<?php echo $is_active ? 'true' : 'false'; ?>"
									tabindex="<?php echo $is_active ? '0' : '-1'; ?>"><?php echo esc_html( $pool_label ); ?></button>
							<?php endforeach; ?>
						</div>
						<div class="tttc-public-group-grid">
							<?php foreach ( $pool_competitions as $pool => $pool_result ) :
								$pool_competition = $pool_result['competition'];
								$pool_id = 'tttc-placement-pool-' . strtolower( $pool );
								$pool_tab_id = $pool_id . '-tab';
								$pool_panel_id = $pool_id . '-panel';
								$is_active = $active_pool === $pool;
								?>
								<section id="<?php echo esc_attr( $pool_panel_id ); ?>"
									class="tttc-public-group<?php echo $is_active ? ' is-active' : ''; ?>" role="tabpanel"
									aria-labelledby="<?php echo esc_attr( $pool_tab_id ); ?>" <?php echo $is_active ? '' : 'hidden'; ?>>
									<?php foreach ( $pool_result['schedule'] as $group_index => $group_schedule ) :
										$standing_group = $pool_competition['groups'][ $group_index ];
										$this->render_placement_group( $tournament_id, $group_schedule, $scores, 'placement', $group_schedule['score_group'], $standing_group );
										if ( $no_follow_up_rounds && ! empty( $standing_group['complete'] ) ) :
											?>
											<h5><?php echo esc_html( sprintf( __( '%s final places', 'table-tennis-tournament-for-clubs' ), $group_schedule['label'] ) ); ?></h5>
											<ol class="tttc-public-places"><?php foreach ( array_slice( $standing_group['standings'], 0, 3 ) as $standing ) : ?><li><?php echo esc_html( TTTC_Plugin::get_player_name( $standing['player'] ) ); ?></li><?php endforeach; ?></ol>
										<?php endif; ?>
									<?php endforeach; ?>
									<?php if ( ! empty( $pool_competition['places'] ) ) : ?>
										<h5><?php echo esc_html( sprintf( __( 'Pool %s final places', 'table-tennis-tournament-for-clubs' ), $pool ) ); ?></h5>
										<?php $this->render_places_list( $pool_competition['places'], $full_follow_up_rounds ); ?>
									<?php endif; ?>
								</section>
							<?php endforeach; ?>
						</div>
					</section>
					<?php foreach ( $ordered_stage_tabs as $stage_id => $stage_label ) :
						$tab_id = 'tttc-placement-stage-tab-' . sanitize_key( $stage_id );
						$panel_id = 'tttc-placement-stage-panel-' . sanitize_key( $stage_id );
						?>
						<section id="<?php echo esc_attr( $panel_id ); ?>" class="tttc-public-group tttc-placement-stage-panel" role="tabpanel"
							aria-labelledby="<?php echo esc_attr( $tab_id ); ?>" hidden>
							<?php foreach ( $pool_competitions as $pool => $pool_result ) :
								foreach ( $pool_result['competition']['stages'] as $stage ) :
									$is_follow_up_panel = 'follow-up-positions' === $stage_id;
									$is_follow_up_stage = 0 === strpos( $stage['id'], 'place-' );
									if ( $is_follow_up_panel ? ! $is_follow_up_stage : $stage_id !== $stage['id'] ) {
										continue;
									}
									$pool_label = sprintf( __( 'Pool %s', 'table-tennis-tournament-for-clubs' ), $pool );
									?>
									<h4><?php echo esc_html( $pool_label ); ?></h4>
									<?php if ( $is_follow_up_panel ) : ?><h5><?php echo esc_html( $stage['label'] ); ?></h5><?php endif; ?>
									<table class="tttc-public-matches">
										<thead><tr><th><?php esc_html_e( 'Match', 'table-tennis-tournament-for-clubs' ); ?></th><th><?php esc_html_e( 'Player 1', 'table-tennis-tournament-for-clubs' ); ?></th><th><?php esc_html_e( 'Player 2', 'table-tennis-tournament-for-clubs' ); ?></th><th><?php esc_html_e( 'Games won', 'table-tennis-tournament-for-clubs' ); ?></th></tr></thead>
										<tbody>
											<?php foreach ( $stage['matches'] as $match_number => $match ) :
												$available = $match['players'][0] && $match['players'][1];
												$match_scores = isset( $scores[ $match['score_key'] ] ) ? $scores[ $match['score_key'] ] : array();
												$games_won = $this->games_won( $match_scores, $game_formats[ $stage['phase'] ] );
												?>
												<tr><td><?php echo esc_html( $match_number + 1 ); ?></td><td><?php echo esc_html( $available ? TTTC_Plugin::get_player_name( $match['players'][0] ) : __( 'Waiting for previous matches', 'table-tennis-tournament-for-clubs' ) ); ?></td><td><?php echo esc_html( $available ? TTTC_Plugin::get_player_name( $match['players'][1] ) : __( 'Waiting for previous matches', 'table-tennis-tournament-for-clubs' ) ); ?></td><td><?php echo esc_html( $games_won[0] . '-' . $games_won[1] ); ?></td></tr>
											<?php endforeach; ?>
										</tbody>
									</table>
								<?php endforeach; ?>
							<?php endforeach; ?>
						</section>
					<?php endforeach; ?>
				</div>
			<?php endif; ?>
		</section>
		<?php
	}

	private function render_placement_group( $tournament_id, $group_schedule, $scores, $phase, $pool, $standing_group ) {
		$complete = ! empty( $standing_group['complete'] );
		$game_formats = TTTC_Plugin::get_tournament_game_formats( $tournament_id );
		$games = 'preliminary' === $phase ? $game_formats['preliminary'] : $game_formats['intermediate'];
		$group_matrix = 'placement' === $phase ? $this->group_schedule_matrix( $group_schedule ) : array();
		$group_ranks = array();
		$group_points = array();
		if ( isset( $standing_group['standings'] ) ) {
			foreach ( $standing_group['standings'] as $rank => $standing ) {
				$player_id = (int) $standing['player']->ID;
				$group_points[ $player_id ] = $standing['wins'];
				if ( $complete ) {
					$group_ranks[ $player_id ] = $rank + 1;
				}
			}
		}
		?>
		<section class="tttc-placement-group">
			<?php if ( 'placement' === $phase ) : ?>
				<h5><?php echo esc_html( $group_schedule['label'] . ' (' . count( $group_schedule['players'] ) . ' ' . __( 'players', 'table-tennis-tournament-for-clubs' ) . ')' ); ?></h5>
			<?php else : ?>
				<h4><?php echo esc_html( $group_schedule['label'] . ' (' . count( $group_schedule['players'] ) . ' ' . __( 'players', 'table-tennis-tournament-for-clubs' ) . ')' ); ?></h4>
			<?php endif; ?>
			<?php if ( 'placement' === $phase ) : ?>
			<table class="tttc-public-matches">
				<thead>
					<tr>
						<th><?php esc_html_e( 'No.', 'table-tennis-tournament-for-clubs' ); ?></th>
						<th><?php esc_html_e( 'Player', 'table-tennis-tournament-for-clubs' ); ?></th>
						<?php foreach ( $group_schedule['rounds'] as $round_number => $round ) :
							// translators: %d is the round number.
							$round_label = sprintf( __( 'Round %d', 'table-tennis-tournament-for-clubs' ), $round_number + 1 );
							?>
						<th><?php echo esc_html( $round_label ); ?></th>
						<?php endforeach; ?>
						<th><?php esc_html_e( 'Points', 'table-tennis-tournament-for-clubs' ); ?></th>
						<th><?php esc_html_e( 'Results', 'table-tennis-tournament-for-clubs' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $group_schedule['players'] as $player_index => $player ) : ?>
					<tr>
						<td><?php echo esc_html( $player_index + 1 ); ?></td>
						<td><a href="<?php echo esc_url( $this->player_url( $player->ID, $tournament_id ) ); ?>"><?php echo esc_html( TTTC_Plugin::get_player_name( $player ) ); ?></a></td>
						<?php foreach ( $group_schedule['rounds'] as $round_number => $round ) : ?>
						<?php $matrix_entry = $group_matrix[ (int) $player->ID ][ $round_number ]; ?>
						<?php if ( null === $matrix_entry ) : ?>
						<td class="is-bye"></td>
						<?php else : ?>
						<?php
						$score_key = TTTC_Plugin::placement_score_key(
							'placement',
							isset( $group_schedule['score_group'] ) ? $group_schedule['score_group'] : $pool,
							$player->ID,
							$matrix_entry['opponent']->ID
						);
						$match_result = '';
						if ( isset( $scores[ $score_key ] ) ) {
							$match_games_won = $this->games_won( $scores[ $score_key ], $games );
							if ( array_sum( $match_games_won ) > 0 ) {
								$player_side = $matrix_entry['side'];
								$opponent_side = 1 - $player_side;
								$match_result = $match_games_won[ $player_side ] . '-' . $match_games_won[ $opponent_side ];
							}
						}
						?>
						<td><?php echo esc_html( $match_result ); ?></td>
						<?php endif; ?>
						<?php endforeach; ?>
						<td><?php echo isset( $group_points[ (int) $player->ID ] ) ? esc_html( $group_points[ (int) $player->ID ] ) : '0'; ?></td>
						<td><?php echo isset( $group_ranks[ (int) $player->ID ] ) ? esc_html( $this->format_ordinal( $group_ranks[ (int) $player->ID ] ) ) : ''; ?></td>
					</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
			<?php endif; ?>
			<table class="tttc-public-matches">
				<thead><tr><th><?php esc_html_e( 'Round', 'table-tennis-tournament-for-clubs' ); ?></th><th><?php esc_html_e( 'Player 1', 'table-tennis-tournament-for-clubs' ); ?></th><th><?php esc_html_e( 'Player 2', 'table-tennis-tournament-for-clubs' ); ?></th><th><?php esc_html_e( 'Games won', 'table-tennis-tournament-for-clubs' ); ?></th></tr></thead>
				<tbody>
				<?php foreach ( $group_schedule['rounds'] as $round_number => $round ) : foreach ( $round as $match ) :
					$score_key = TTTC_Plugin::placement_score_key( $phase, isset( $group_schedule['score_group'] ) ? $group_schedule['score_group'] : $pool, $match[0]->ID, $match[1]->ID );
					$match_scores = isset( $scores[ $score_key ] ) ? $scores[ $score_key ] : array();
					$games_won = $this->games_won( $match_scores, $games );
					?>
					<tr><td><?php echo esc_html( $round_number + 1 ); ?></td><td><a href="<?php echo esc_url( $this->player_url( $match[0]->ID, $tournament_id ) ); ?>"><?php echo esc_html( TTTC_Plugin::get_player_name( $match[0] ) ); ?></a></td><td><a href="<?php echo esc_url( $this->player_url( $match[1]->ID, $tournament_id ) ); ?>"><?php echo esc_html( TTTC_Plugin::get_player_name( $match[1] ) ); ?></a></td><td><?php echo esc_html( $games_won[0] . '-' . $games_won[1] ); ?></td></tr>
				<?php endforeach; endforeach; ?>
				</tbody>
			</table>
			<?php if ( $complete ) : ?>
				<h4><?php esc_html_e( 'Standings', 'table-tennis-tournament-for-clubs' ); ?></h4>
				<table class="tttc-public-matches tttc-public-standings-table">
					<thead><tr><th><?php esc_html_e( 'Pos', 'table-tennis-tournament-for-clubs' ); ?></th><th><?php esc_html_e( 'Player', 'table-tennis-tournament-for-clubs' ); ?></th><th><?php esc_html_e( 'Wins', 'table-tennis-tournament-for-clubs' ); ?></th><th><?php esc_html_e( 'Games', 'table-tennis-tournament-for-clubs' ); ?></th><th><?php esc_html_e( 'Points', 'table-tennis-tournament-for-clubs' ); ?></th></tr></thead>
					<tbody><?php foreach ( $standing_group['standings'] as $rank => $standing ) : ?><tr><td><?php echo esc_html( $rank + 1 ); ?></td><td><a href="<?php echo esc_url( $this->player_url( $standing['player']->ID, $tournament_id ) ); ?>"><?php echo esc_html( TTTC_Plugin::get_player_name( $standing['player'] ) ); ?></a></td><td><?php echo esc_html( $standing['wins'] ); ?></td><td><?php echo esc_html( $standing['games_for'] . '-' . $standing['games_against'] ); ?></td><td><?php echo esc_html( $standing['points_for'] . '-' . $standing['points_against'] ); ?></td></tr><?php endforeach; ?></tbody>
				</table>
			<?php endif; ?>
		</section>
		<?php
	}

	private function signup_default_player_type( $tournament_id ) {
		return 'youth' === get_post_meta( $tournament_id, TTTC_Plugin::TOURNAMENT_META_TYPE, true ) ? 'youth' : 'senior';
	}

	private function show_signup_phone( $tournament_id ) {
		$show_phone = get_post_meta( $tournament_id, TTTC_Plugin::TOURNAMENT_META_SHOW_PHONE, true );

		return '1' === $show_phone;
	}

	private function show_signup_ttapp_question( $tournament_id ) {
		$show_ttapp_question = get_post_meta( $tournament_id, TTTC_Plugin::TOURNAMENT_META_SHOW_TTAPP_QUESTION, true );
		if ( '' !== $show_ttapp_question ) {
			return '1' === $show_ttapp_question;
		}

		$legacy_hide_ttapp_question = get_post_meta( $tournament_id, TTTC_Plugin::LEGACY_TOURNAMENT_META_HIDE_TTAPP_QUESTION, true );

		return '0' === $legacy_hide_ttapp_question;
	}

	private function is_signup_open( $tournament_id ) {
		if ( 'upcoming' !== get_post_meta( $tournament_id, TTTC_Plugin::TOURNAMENT_META_STATUS, true ) ) {
			return false;
		}

		$date = get_post_meta( $tournament_id, TTTC_Plugin::TOURNAMENT_META_DATE, true );
		$date_object = DateTime::createFromFormat( '!Y-m-d', $date );

		return $date_object && $date_object->format( 'Y-m-d' ) === $date && $date > current_time( 'Y-m-d' );
	}

	private function signup_capacity( $tournament_id ) {
		$maximum = (int) get_post_meta( $tournament_id, TTTC_Plugin::TOURNAMENT_META_MAX_PLAYERS, true );
		if ( $maximum < 1 ) {
			return 'open';
		}

		global $wpdb;
		$count = $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(DISTINCT assignments.player_id)
			FROM %i AS assignments
			INNER JOIN %i AS players ON players.ID = assignments.player_id
			WHERE assignments.tournament_id = %d AND players.post_type = %s AND players.post_status = 'publish'
			AND EXISTS (SELECT 1 FROM %i AS meta WHERE meta.post_id = players.ID AND meta.meta_key = %s AND meta.meta_value = '1')",
			TTTC_Plugin::table_name(),
			$wpdb->posts,
			$tournament_id,
			TTTC_Plugin::PLAYER_POST_TYPE,
			$wpdb->postmeta,
			TTTC_Plugin::PLAYER_META_ACTIVE
		) );
		if ( null === $count ) {
			return 'error';
		}

		return (int) $count >= $maximum ? 'full' : 'open';
	}

	private function handle_signup( $tournament_id ) {
		$this->handle_unsubscribe( $tournament_id );
		$default_player_type = $this->signup_default_player_type( $tournament_id );
		$ask_joining = '1' === get_post_meta( $tournament_id, TTTC_Plugin::TOURNAMENT_META_ASK_JOINING, true );
		$show_phone = $this->show_signup_phone( $tournament_id );
		$show_ttapp_question = $this->show_signup_ttapp_question( $tournament_id );
		$this->signup_form = array(
			'name'   => '',
			'lastname' => '',
			'rating' => '',
			'email'  => '',
			'phone'  => '',
			'gender' => 'male',
			'type'   => $default_player_type,
			'joining' => '',
			'reason' => '',
		);

		if ( ! isset( $_POST['tttc_signup_action'] ) || 'tttc_signup' !== sanitize_key( wp_unslash( $_POST['tttc_signup_action'] ) ) ) {
			return;
		}

		if ( ! isset( $_POST['tttc_signup_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['tttc_signup_nonce'] ) ), 'tttc_signup_' . $tournament_id ) ) {
			$this->signup_error = __( 'The signup could not be verified. Please try again.', 'table-tennis-tournament-for-clubs' );
			return;
		}

		if ( ! $this->is_signup_open( $tournament_id ) || ! isset( $_POST['tttc_signup_tournament'] ) || $tournament_id !== absint( $_POST['tttc_signup_tournament'] ) ) {
			return;
		}

		$this->signup_form = array(
			'name'   => isset( $_POST['tttc_signup_name'] ) ? $this->normalize_name( sanitize_text_field( wp_unslash( $_POST['tttc_signup_name'] ) ) ) : '',
			'lastname' => isset( $_POST['tttc_signup_lastname'] ) ? $this->normalize_name( sanitize_text_field( wp_unslash( $_POST['tttc_signup_lastname'] ) ) ) : '',
			'rating' => $show_ttapp_question && isset( $_POST['tttc_signup_rating'] ) ? sanitize_text_field( wp_unslash( $_POST['tttc_signup_rating'] ) ) : '',
			'email'  => isset( $_POST['tttc_signup_email'] ) ? strtolower( sanitize_email( wp_unslash( $_POST['tttc_signup_email'] ) ) ) : '',
			'phone'  => $show_phone && isset( $_POST['tttc_signup_phone'] ) ? sanitize_text_field( wp_unslash( $_POST['tttc_signup_phone'] ) ) : '',
			'gender' => isset( $_POST['tttc_signup_gender'] ) ? sanitize_key( wp_unslash( $_POST['tttc_signup_gender'] ) ) : 'male',
			'type'   => isset( $_POST['tttc_signup_type'] ) ? sanitize_key( wp_unslash( $_POST['tttc_signup_type'] ) ) : $default_player_type,
			'joining' => isset( $_POST['tttc_signup_joining'] ) ? sanitize_key( wp_unslash( $_POST['tttc_signup_joining'] ) ) : '',
			'reason' => isset( $_POST['tttc_signup_reason'] ) ? sanitize_textarea_field( wp_unslash( $_POST['tttc_signup_reason'] ) ) : '',
		);

		if ( $ask_joining ) {
			if ( ! in_array( $this->signup_form['joining'], array( 'yes', 'no' ), true ) ) {
				$this->signup_error = __( 'Please select whether you are joining.', 'table-tennis-tournament-for-clubs' );
				return;
			}
			if ( 'no' === $this->signup_form['joining'] ) {
				if ( '' === $this->signup_form['name'] ) {
					$this->signup_error = __( 'Please enter your name.', 'table-tennis-tournament-for-clubs' );
					return;
				}
				if ( '' === $this->signup_form['lastname'] ) {
					$this->signup_error = __( 'Please enter your lastname.', 'table-tennis-tournament-for-clubs' );
					return;
				}
				if ( '' === $this->signup_form['email'] || ! is_email( $this->signup_form['email'] ) ) {
					$this->signup_error = __( 'Please enter a valid email address.', 'table-tennis-tournament-for-clubs' );
					return;
				}
				if ( '' === trim( $this->signup_form['reason'] ) ) {
					$this->signup_error = __( 'Please enter your reason for not joining.', 'table-tennis-tournament-for-clubs' );
					return;
				}
				$full_name = $this->normalize_name( $this->signup_form['name'] . ' ' . $this->signup_form['lastname'] );
				$recipient = sanitize_email( get_post_meta( $tournament_id, TTTC_Plugin::TOURNAMENT_META_NOT_JOINING_EMAIL, true ) );
				if ( ! $recipient || ! is_email( $recipient ) ) {
					$this->signup_error = __( 'The tournament notification email is not configured correctly. Please contact the organizer.', 'table-tennis-tournament-for-clubs' );
					return;
				}
				if ( ! $this->send_not_joining_email( $tournament_id, $recipient, $full_name, $this->signup_form['email'], $this->signup_form['reason'] ) ) {
					$this->signup_error = __( 'Your response could not be sent. Please try again.', 'table-tennis-tournament-for-clubs' );
					return;
				}
				if ( ! $this->record_not_joining_response( $tournament_id, $full_name, $this->signup_form['email'], $this->signup_form['reason'] ) ) {
					$this->signup_error = __( 'Your response was emailed, but could not be saved to the tournament player list. Please contact the organizer.', 'table-tennis-tournament-for-clubs' );
					return;
				}
				wp_safe_redirect( add_query_arg( 'tttc_signup', 'not_joining', $this->tournament_url( $tournament_id ) ) );
				exit;
			}
		}

		if ( '' === $this->signup_form['name'] ) {
			$this->signup_error = __( 'Please enter your name.', 'table-tennis-tournament-for-clubs' );
			return;
		}
		if ( $show_ttapp_question && '' !== $this->signup_form['rating'] && ( ! preg_match( '/^[0-9]+$/', $this->signup_form['rating'] ) || (int) $this->signup_form['rating'] > 3000 ) ) {
			$this->signup_error = __( 'Please enter a rating between 0 and 3000.', 'table-tennis-tournament-for-clubs' );
			return;
		}
		if ( '' === $this->signup_form['email'] || ! is_email( $this->signup_form['email'] ) ) {
			$this->signup_error = __( 'Please enter a valid email address so we can confirm your signup.', 'table-tennis-tournament-for-clubs' );
			return;
		}
		if ( $show_phone && '' === $this->signup_form['phone'] ) {
			$this->signup_error = __( 'Please enter your phone number.', 'table-tennis-tournament-for-clubs' );
			return;
		}
		if ( ! in_array( $this->signup_form['gender'], array( 'male', 'female' ), true ) ) {
			$this->signup_error = __( 'Please select a valid gender.', 'table-tennis-tournament-for-clubs' );
			return;
		}
		if ( ! in_array( $this->signup_form['type'], array( 'senior', 'youth' ), true ) ) {
			$this->signup_error = __( 'Please select a valid player type.', 'table-tennis-tournament-for-clubs' );
			return;
		}

		$tournament_type = get_post_meta( $tournament_id, TTTC_Plugin::TOURNAMENT_META_TYPE, true );
		if ( ! in_array( $tournament_type, array( 'senior', 'youth', 'both' ), true ) ) {
			$tournament_type = 'both';
		}
		if ( 'both' !== $tournament_type && $tournament_type !== $this->signup_form['type'] ) {
			// translators: %s is the allowed player type (Senior or Youth).
			$this->signup_error = sprintf( __( 'This tournament is only open to %s players.', 'table-tennis-tournament-for-clubs' ), 'senior' === $tournament_type ? __( 'Senior', 'table-tennis-tournament-for-clubs' ) : __( 'Youth', 'table-tennis-tournament-for-clubs' ) );
			return;
		}

		global $wpdb;
		$lock_name = 'tttc_signup_' . md5( TTTC_Plugin::table_name() . ':' . $tournament_id );
		$locked = false;
		// Serialize limited public signups so the last available place cannot be taken twice.
		if ( (int) get_post_meta( $tournament_id, TTTC_Plugin::TOURNAMENT_META_MAX_PLAYERS, true ) > 0 ) {
			$locked = '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $lock_name, 10 ) );
			if ( ! $locked ) {
				$this->signup_error = __( 'Signup availability could not be checked. Please try again later.', 'table-tennis-tournament-for-clubs' );
				return;
			}
		}
		try {
			$capacity = $this->signup_capacity( $tournament_id );
			if ( 'open' !== $capacity ) {
				$this->signup_error = 'full' === $capacity
					? __( 'The maximum number of players has been reached.', 'table-tennis-tournament-for-clubs' )
					: __( 'Signup availability could not be checked. Please try again later.', 'table-tennis-tournament-for-clubs' );
				return;
			}

			$players = get_posts( array(
				'post_type'      => TTTC_Plugin::PLAYER_POST_TYPE,
				'post_status'    => 'publish',
				'posts_per_page' => 1,
				'title'          => $this->signup_form['name'],
				'meta_query'     => array(
					array(
						'key'     => TTTC_Plugin::PLAYER_META_EMAIL,
						'value'   => $this->signup_form['email'],
						'compare' => '=',
					),
					array(
						'key'     => TTTC_Plugin::PLAYER_META_LASTNAME,
						'value'   => $this->signup_form['lastname'],
						'compare' => '=',
					),
				),
			) );
			$player = ! empty( $players ) ? $players[0] : null;

			if ( $player ) {
				$player_type = get_post_meta( $player->ID, TTTC_Plugin::PLAYER_META_TYPE, true );
				$player_type = in_array( $player_type, array( 'senior', 'youth' ), true ) ? $player_type : 'senior';
				if ( 'both' !== $tournament_type && $tournament_type !== $player_type ) {
					$this->signup_error = __( 'An existing player with this name and email has a type that is not allowed for this tournament.', 'table-tennis-tournament-for-clubs' );
					return;
				}
				if ( $show_ttapp_question ) {
					update_post_meta( $player->ID, TTTC_Plugin::PLAYER_META_RATING, '' === $this->signup_form['rating'] ? '' : absint( $this->signup_form['rating'] ) );
				}
				update_post_meta( $player->ID, TTTC_Plugin::PLAYER_META_ACTIVE, '1' );
				update_post_meta( $player->ID, TTTC_Plugin::PLAYER_META_LASTNAME, $this->signup_form['lastname'] );
				if ( '' !== $this->signup_form['phone'] ) {
					update_post_meta( $player->ID, TTTC_Plugin::PLAYER_META_PHONE, $this->signup_form['phone'] );
				}
			} else {
				$player_id = wp_insert_post( array(
					'post_type'   => TTTC_Plugin::PLAYER_POST_TYPE,
					'post_status' => 'publish',
					'post_title'  => $this->signup_form['name'],
				), true );
				if ( is_wp_error( $player_id ) ) {
					$this->signup_error = __( 'The player could not be saved. Please try again.', 'table-tennis-tournament-for-clubs' );
					return;
				}
				$player = get_post( $player_id );
				update_post_meta( $player_id, TTTC_Plugin::PLAYER_META_RATING, '' === $this->signup_form['rating'] ? '' : absint( $this->signup_form['rating'] ) );
				update_post_meta( $player_id, TTTC_Plugin::PLAYER_META_EMAIL, $this->signup_form['email'] );
				update_post_meta( $player_id, TTTC_Plugin::PLAYER_META_ACTIVE, '1' );
				update_post_meta( $player_id, TTTC_Plugin::PLAYER_META_GENDER, $this->signup_form['gender'] );
				update_post_meta( $player_id, TTTC_Plugin::PLAYER_META_TYPE, $this->signup_form['type'] );
				update_post_meta( $player_id, TTTC_Plugin::PLAYER_META_LASTNAME, $this->signup_form['lastname'] );
				update_post_meta( $player_id, TTTC_Plugin::PLAYER_META_PHONE, $this->signup_form['phone'] );
			}

			$table    = TTTC_Plugin::table_name();
			$assigned = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE tournament_id = %d AND player_id = %d LIMIT 1', $table, $tournament_id, $player->ID ) );
			$next_seed = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COALESCE( MAX( seed ), 0 ) FROM %i WHERE tournament_id = %d', $table, $tournament_id ) ) + 1;
			$rating    = '' === $this->signup_form['rating'] ? null : absint( $this->signup_form['rating'] );
			if ( ! $assigned && false === $wpdb->insert( $table, array( 'tournament_id' => $tournament_id, 'player_id' => $player->ID, 'rating' => $rating, 'seed' => $next_seed, 'created_at' => current_time( 'mysql', true ) ), array( '%d', '%d', '%d', '%d', '%s' ) ) ) {
				$this->signup_error = __( 'The player was saved, but could not be added to the tournament. Please try again.', 'table-tennis-tournament-for-clubs' );
				return;
			}
			if ( $assigned ) {
				$this->signup_error = __( 'You are already signed up for this tournament.', 'table-tennis-tournament-for-clubs' );
				return;
			}
		} finally {
			if ( $locked ) {
				$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
			}
		}

		$this->send_signup_email( $tournament_id, $this->signup_form['email'], $player->ID );

		wp_safe_redirect( add_query_arg( 'tttc_signup', 'success', $this->tournament_url( $tournament_id ) ) );
		exit;
	}

	private function handle_unsubscribe( $tournament_id ) {
		if ( '1' !== sanitize_key( get_query_var( 'tttc_unsubscribe' ) ) ) {
			return;
		}

		$status = get_post_meta( $tournament_id, TTTC_Plugin::TOURNAMENT_META_STATUS, true );
		$enabled = '1' === get_post_meta( $tournament_id, TTTC_Plugin::TOURNAMENT_META_UNSUBSCRIBE_POSSIBLE, true );
		$player_id = absint( get_query_var( 'tttc_unsubscribe_player' ) );
		$token = sanitize_text_field( get_query_var( 'tttc_unsubscribe_token' ) );
		$token_valid = $player_id && $this->is_unsubscribe_token_valid( $token, $tournament_id, $player_id );
		$legacy_nonce = sanitize_text_field( get_query_var( 'tttc_unsubscribe_nonce' ) );
		$legacy_nonce_valid = $player_id && wp_verify_nonce( $legacy_nonce, 'tttc_unsubscribe_' . $tournament_id . '_' . $player_id );

		if ( 'upcoming' !== $status || ! $enabled || ! $player_id || ( ! $token_valid && ! $legacy_nonce_valid ) ) {
			wp_safe_redirect( add_query_arg( 'tttc_signup', 'unsubscribe_failed', $this->tournament_url( $tournament_id ) ) );
			exit;
		}

		global $wpdb;
		$wpdb->delete(
			TTTC_Plugin::table_name(),
			array(
				'tournament_id' => absint( $tournament_id ),
				'player_id'     => $player_id,
			),
			array( '%d', '%d' )
		);

		wp_safe_redirect( add_query_arg( 'tttc_signup', 'unsubscribed', $this->tournament_url( $tournament_id ) ) );
		exit;
	}

	private function create_unsubscribe_token( $tournament_id, $player_id ) {
		$payload = absint( $tournament_id ) . '|' . absint( $player_id );

		return hash_hmac( 'sha256', 'tttc_unsubscribe|' . $payload, wp_salt( 'auth' ) );
	}

	private function is_unsubscribe_token_valid( $token, $tournament_id, $player_id ) {
		if ( ! is_string( $token ) || ! preg_match( '/\A[a-f0-9]{64}\z/', $token ) ) {
			return false;
		}

		return hash_equals( $this->create_unsubscribe_token( $tournament_id, $player_id ), $token );
	}

	private function render_signup_form( $tournament_id ) {
		$show_phone = $this->show_signup_phone( $tournament_id );
		$show_ttapp_question = $this->show_signup_ttapp_question( $tournament_id );
		$ask_joining = '1' === get_post_meta( $tournament_id, TTTC_Plugin::TOURNAMENT_META_ASK_JOINING, true );
		$form = wp_parse_args( $this->signup_form, array( 'name' => '', 'lastname' => '', 'rating' => '', 'email' => '', 'phone' => '', 'gender' => 'male', 'type' => $this->signup_default_player_type( $tournament_id ), 'joining' => '', 'reason' => '' ) );
		?>
<section class="tttc-public-tournament__signup" aria-labelledby="tttc-signup-heading">
	<h2 id="tttc-signup-heading">
		<?php esc_html_e( 'Sign up for this tournament', 'table-tennis-tournament-for-clubs' ); ?></h2>
	<?php if ( $this->signup_error ) : ?><p class="tttc-public-notice" role="alert">
		<?php echo esc_html( $this->signup_error ); ?></p><?php endif; ?>
	<form method="post" action="<?php echo esc_url( $this->tournament_url( $tournament_id ) ); ?>"
		class="tttc-public-signup-form" <?php echo $ask_joining ? 'data-tttc-ask-joining' : ''; ?>>
		<input type="hidden" name="tttc_signup_action" value="tttc_signup"><input type="hidden"
			name="tttc_signup_tournament"
			value="<?php echo esc_attr( $tournament_id ); ?>"><?php wp_nonce_field( 'tttc_signup_' . $tournament_id, 'tttc_signup_nonce' ); ?>
		<?php if ( $ask_joining ) : ?>
		<fieldset class="tttc-public-signup-form__joining">
			<legend><?php esc_html_e( 'Are you joining?', 'table-tennis-tournament-for-clubs' ); ?></legend>
			<label><input type="radio" name="tttc_signup_joining" value="yes" <?php checked( $form['joining'], 'yes' ); ?>> <?php esc_html_e( 'Yes', 'table-tennis-tournament-for-clubs' ); ?></label>
			<label><input type="radio" name="tttc_signup_joining" value="no" <?php checked( $form['joining'], 'no' ); ?>> <?php esc_html_e( 'No', 'table-tennis-tournament-for-clubs' ); ?></label>
		</fieldset>
		<?php endif; ?>
		<div class="tttc-public-signup-form__fields" data-tttc-joining-fields <?php echo $ask_joining && 'yes' !== $form['joining'] ? 'hidden' : ''; ?>>
		<div class="tttc-public-signup-form__grid">
			<p><label for="tttc-signup-name"><?php esc_html_e( 'Name', 'table-tennis-tournament-for-clubs' ); ?> <span
						aria-hidden="true">*</span></label><input type="text" id="tttc-signup-name" name="tttc_signup_name"
					value="<?php echo esc_attr( $form['name'] ); ?>" required></p>
			<p><label for="tttc-signup-lastname"><?php esc_html_e( 'Lastname', 'table-tennis-tournament-for-clubs' ); ?> <span
						aria-hidden="true">*</span></label><input type="text" id="tttc-signup-lastname" name="tttc_signup_lastname"
					value="<?php echo esc_attr( isset( $form['lastname'] ) ? $form['lastname'] : '' ); ?>" required></p>
			<?php if ( $show_ttapp_question ) : ?>
			<p><label for="tttc-signup-rating"><?php esc_html_e( 'Rating', 'table-tennis-tournament-for-clubs' ); ?> (<a
						href="https://ttapp.nl/">TTapp.nl</a>)</label><input type="number" min="0" max="3000" step="1" id="tttc-signup-rating"
					name="tttc_signup_rating" value="<?php echo esc_attr( $form['rating'] ); ?>"></p>
			<?php endif; ?>
			<p><label for="tttc-signup-email"><?php esc_html_e( 'Email', 'table-tennis-tournament-for-clubs' ); ?> <span
						aria-hidden="true">*</span></label><input type="email" id="tttc-signup-email" name="tttc_signup_email"
					value="<?php echo esc_attr( $form['email'] ); ?>" required></p>
			<?php if ( $show_phone ) : ?>
			<p><label for="tttc-signup-phone"><?php esc_html_e( 'Phone number', 'table-tennis-tournament-for-clubs' ); ?> <span aria-hidden="true">*</span></label><input type="tel" id="tttc-signup-phone" name="tttc_signup_phone" value="<?php echo esc_attr( $form['phone'] ); ?>" required></p>
			<?php endif; ?>
			<p><label
					for="tttc-signup-gender"><?php esc_html_e( 'Gender', 'table-tennis-tournament-for-clubs' ); ?></label><select
					id="tttc-signup-gender" name="tttc_signup_gender">
					<option value="male" <?php selected( $form['gender'], 'male' ); ?>>
						<?php esc_html_e( 'Male', 'table-tennis-tournament-for-clubs' ); ?></option>
					<option value="female" <?php selected( $form['gender'], 'female' ); ?>>
						<?php esc_html_e( 'Female', 'table-tennis-tournament-for-clubs' ); ?></option>
				</select></p>
			<p><label
					for="tttc-signup-type"><?php esc_html_e( 'Type', 'table-tennis-tournament-for-clubs' ); ?></label><select
					id="tttc-signup-type" name="tttc_signup_type">
					<option value="senior" <?php selected( $form['type'], 'senior' ); ?>>
						<?php esc_html_e( 'Senior', 'table-tennis-tournament-for-clubs' ); ?></option>
					<option value="youth" <?php selected( $form['type'], 'youth' ); ?>>
						<?php esc_html_e( 'Youth', 'table-tennis-tournament-for-clubs' ); ?></option>
				</select></p>
		</div>
		<p><button type="submit"><?php esc_html_e( 'Sign up', 'table-tennis-tournament-for-clubs' ); ?></button></p>
		</div>
		<?php if ( $ask_joining ) : ?>
		<div class="tttc-public-signup-form__fields" data-tttc-not-joining-fields <?php echo 'no' !== $form['joining'] ? 'hidden' : ''; ?>>
			<div class="tttc-public-signup-form__grid">
				<p><label for="tttc-not-joining-name"><?php esc_html_e( 'Name', 'table-tennis-tournament-for-clubs' ); ?> <span aria-hidden="true">*</span></label><input type="text" id="tttc-not-joining-name" name="tttc_signup_name" value="<?php echo esc_attr( $form['name'] ); ?>" required></p>
				<p><label for="tttc-not-joining-lastname"><?php esc_html_e( 'Lastname', 'table-tennis-tournament-for-clubs' ); ?> <span aria-hidden="true">*</span></label><input type="text" id="tttc-not-joining-lastname" name="tttc_signup_lastname" value="<?php echo esc_attr( isset( $form['lastname'] ) ? $form['lastname'] : '' ); ?>" required></p>
				<p><label for="tttc-not-joining-email"><?php esc_html_e( 'Email', 'table-tennis-tournament-for-clubs' ); ?> <span aria-hidden="true">*</span></label><input type="email" id="tttc-not-joining-email" name="tttc_signup_email" value="<?php echo esc_attr( $form['email'] ); ?>" required></p>
				<p><label for="tttc-not-joining-reason"><?php esc_html_e( 'Reason you are not joining?', 'table-tennis-tournament-for-clubs' ); ?> <span aria-hidden="true">*</span></label><textarea id="tttc-not-joining-reason" name="tttc_signup_reason" rows="3" required><?php echo esc_textarea( $form['reason'] ); ?></textarea></p>
			</div>
			<p><button type="submit"><?php esc_html_e( 'Send response', 'table-tennis-tournament-for-clubs' ); ?></button></p>
		</div>
		<?php endif; ?>
	</form>
</section>
<?php
	}

	private function render_signup_confirmation( $tournament_id ) {
		$tikkie_enabled = '1' === get_post_meta( $tournament_id, TTTC_Plugin::TOURNAMENT_META_TIKKIE_ENABLED, true );
		$qr_id = absint( get_post_meta( $tournament_id, TTTC_Plugin::TOURNAMENT_META_TIKKIE_QR, true ) );
		$qr_url = $tikkie_enabled && $qr_id && wp_attachment_is_image( $qr_id ) ? wp_get_attachment_image_url( $qr_id, 'large' ) : '';
		$amount = get_post_meta( $tournament_id, TTTC_Plugin::TOURNAMENT_META_TIKKIE_AMOUNT, true );
		$has_amount = $tikkie_enabled && '' !== $amount && is_numeric( $amount ) && (float) $amount >= 0;
		$formatted_amount = $has_amount ? number_format_i18n( (float) $amount, 2 ) : '';
		$payment_url = $tikkie_enabled ? get_post_meta( $tournament_id, TTTC_Plugin::TOURNAMENT_META_TIKKIE_URL, true ) : '';
		$bank_account = get_option( TTTC_Plugin::OPTION_BANK_ACCOUNT, '' );
		$site_title = get_bloginfo( 'name' );
		$has_payment_details = $qr_url || $payment_url || ( $bank_account && $has_amount );
		?>
<section class="tttc-public-tournament__signup tttc-public-payment-confirmation" aria-labelledby="tttc-payment-heading">
	<h2 id="tttc-payment-heading"><?php esc_html_e( 'Thanks for registering! 🏓', 'table-tennis-tournament-for-clubs' ); ?></h2>
	<p role="status"><?php esc_html_e( 'We have successfully received your details.', 'table-tennis-tournament-for-clubs' ); ?></p>
	<?php if ( $has_payment_details ) : ?>
		<?php if ( $has_amount ) : ?><p><?php printf( esc_html__( 'To finalize your registration, please pay the registration fee of €%s.', 'table-tennis-tournament-for-clubs' ), esc_html( $formatted_amount ) ); ?></p><?php endif; ?>
		<?php if ( $qr_url ) : ?>
		<h3><?php esc_html_e( 'Pay easily via the QR code', 'table-tennis-tournament-for-clubs' ); ?></h3>
		<p><?php esc_html_e( 'Scan the QR code below using your phone’s camera or your banking app to make an immediate payment.', 'table-tennis-tournament-for-clubs' ); ?></p>
		<img class="tttc-payment-qr" src="<?php echo esc_url( $qr_url ); ?>" alt="<?php esc_attr_e( 'Tikkie payment QR code', 'table-tennis-tournament-for-clubs' ); ?>" loading="lazy">
		<?php endif; ?>
		<?php if ( $payment_url ) : ?>
		<p><?php if ( $qr_url ) : ?><strong><?php esc_html_e( 'Having trouble scanning the QR code?', 'table-tennis-tournament-for-clubs' ); ?></strong><br><?php endif; ?>
			<?php esc_html_e( 'Payment link:', 'table-tennis-tournament-for-clubs' ); ?> <a href="<?php echo esc_url( $payment_url ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Click here to pay directly', 'table-tennis-tournament-for-clubs' ); ?></a></p>
		<?php endif; ?>
		<?php if ( $bank_account && $has_amount ) : ?>
		<p><?php printf( esc_html__( 'Manual bank transfer: Please transfer €%1$s to %2$s, payable to %3$s.', 'table-tennis-tournament-for-clubs' ), esc_html( $formatted_amount ), esc_html( $bank_account ), esc_html( $site_title ) ); ?></p>
		<?php endif; ?>
		<?php if ( $has_amount ) : ?>
		<p><?php esc_html_e( 'Important: Please include the participant’s first and last name with your payment so that we can correctly link it to your registration.', 'table-tennis-tournament-for-clubs' ); ?></p>
		<?php endif; ?>
	<?php endif; ?>
	<p><?php esc_html_e( 'See you soon at the tournament!', 'table-tennis-tournament-for-clubs' ); ?></p>
</section>
<?php
	}

	private function normalize_name( $name ) {
		return preg_replace( '/\s+/', ' ', trim( $name ) );
	}

	private function send_signup_email( $tournament_id, $recipient, $player_id ) {
		$from    = sanitize_email( get_option( TTTC_Plugin::OPTION_EMAIL_FROM, get_option( 'admin_email' ) ) );
		$subject = get_option( TTTC_Plugin::OPTION_EMAIL_SUBJECT, __( 'Signup confirmed for [tournament-name]', 'table-tennis-tournament-for-clubs' ) );
		$body    = get_option( TTTC_Plugin::OPTION_EMAIL_BODY, __( "Hello,\n\nYour signup for [tournament-name] on [tournament-date] at [tournament-time] has been received.\n\nView the tournament: [tournament-link]\n\nWe look forward to seeing you.", 'table-tennis-tournament-for-clubs' ) );
		$replacements = array(
			'[tournament-name]' => get_the_title( $tournament_id ),
			'[tournament-date]' => $this->display_date( get_post_meta( $tournament_id, TTTC_Plugin::TOURNAMENT_META_DATE, true ) ),
			'[tournament-time]' => get_post_meta( $tournament_id, TTTC_Plugin::TOURNAMENT_META_TIME, true ),
			'[tournament-link]' => $this->tournament_url( $tournament_id ),
		);
		$subject = strtr( $subject, $replacements );
		$body    = strtr( $body, $replacements );
		$html_body = '<div>' . nl2br( esc_html( $body ) ) . '</div>';
		$calendar_file = $this->create_calendar_invite( $tournament_id );
		$attachments = array();
		if ( $calendar_file ) {
			$attachments[] = $calendar_file;
			$html_body .= '<p>' . esc_html__( 'Add the tournament to your calendar using the attached calendar invite.', 'table-tennis-tournament-for-clubs' ) . '</p>';
		}
		$tikkie_enabled = '1' === get_post_meta( $tournament_id, TTTC_Plugin::TOURNAMENT_META_TIKKIE_ENABLED, true );
		$qr_id = absint( get_post_meta( $tournament_id, TTTC_Plugin::TOURNAMENT_META_TIKKIE_QR, true ) );
		$qr_url = $tikkie_enabled && $qr_id && wp_attachment_is_image( $qr_id ) ? wp_get_attachment_image_url( $qr_id, 'large' ) : '';
		$amount = get_post_meta( $tournament_id, TTTC_Plugin::TOURNAMENT_META_TIKKIE_AMOUNT, true );
		$has_amount = $tikkie_enabled && '' !== $amount && is_numeric( $amount ) && (float) $amount >= 0;
		$formatted_amount = $has_amount ? number_format_i18n( (float) $amount, 2 ) : '';
		$payment_url = $tikkie_enabled ? get_post_meta( $tournament_id, TTTC_Plugin::TOURNAMENT_META_TIKKIE_URL, true ) : '';

		if ( $qr_url || $payment_url ) {
			$html_body .= '<hr><div>';
			if ( $has_amount ) {
				$html_body .= '<p>' . sprintf( esc_html__( 'To finalize your registration, please pay the registration fee of €%s.', 'table-tennis-tournament-for-clubs' ), esc_html( $formatted_amount ) ) . '</p>';
			}
			if ( $qr_url ) {
				$html_body .= '<h2>' . esc_html__( 'Pay easily via the QR code', 'table-tennis-tournament-for-clubs' ) . '</h2>';
				$html_body .= '<p>' . esc_html__( 'Scan the QR code below using your phone’s camera or your banking app to make an immediate payment.', 'table-tennis-tournament-for-clubs' ) . '</p>';
				$html_body .= '<p><img src="' . esc_url( $qr_url ) . '" alt="' . esc_attr__( 'Tikkie payment QR code', 'table-tennis-tournament-for-clubs' ) . '" style="height:auto;max-width:320px"></p>';
			}
			if ( $payment_url ) {
				if ( $qr_url ) {
					$html_body .= '<p><strong>' . esc_html__( 'Having trouble scanning the QR code?', 'table-tennis-tournament-for-clubs' ) . '</strong><br>';
				} else {
					$html_body .= '<p>';
				}
				$html_body .= esc_html__( 'Payment link:', 'table-tennis-tournament-for-clubs' ) . ' <a href="' . esc_url( $payment_url ) . '">' . esc_html__( 'Click here to pay directly', 'table-tennis-tournament-for-clubs' ) . '</a></p>';
			}
			$html_body .= '</div>';
		}

		$status = get_post_meta( $tournament_id, TTTC_Plugin::TOURNAMENT_META_STATUS, true );
		$unsubscribe_possible = '1' === get_post_meta( $tournament_id, TTTC_Plugin::TOURNAMENT_META_UNSUBSCRIBE_POSSIBLE, true );
		if ( $unsubscribe_possible && 'upcoming' === $status ) {
			$unsubscribe_url = add_query_arg(
				array(
					'tttc_unsubscribe'          => '1',
					'tttc_unsubscribe_player'   => absint( $player_id ),
					'tttc_unsubscribe_token'    => $this->create_unsubscribe_token( $tournament_id, $player_id ),
				),
				$this->tournament_url( $tournament_id )
			);
			$html_body .= '<p><a href="' . esc_url( $unsubscribe_url ) . '">' . esc_html__( 'Unsubscribe from this tournament', 'table-tennis-tournament-for-clubs' ) . '</a></p>';
		}

		$headers = array( 'Content-Type: text/html; charset=UTF-8' );
		if ( $from ) {
			$headers[] = 'From: ' . $from;
		}

		try {
			wp_mail( $recipient, $subject, $html_body, $headers, $attachments );
		} finally {
			if ( $calendar_file && file_exists( $calendar_file ) ) {
				unlink( $calendar_file );
			}
		}
	}

	private function create_calendar_invite( $tournament_id ) {
		$date = (string) get_post_meta( $tournament_id, TTTC_Plugin::TOURNAMENT_META_DATE, true );
		$time = (string) get_post_meta( $tournament_id, TTTC_Plugin::TOURNAMENT_META_TIME, true );
		$start = DateTimeImmutable::createFromFormat( '!Y-m-d H:i', $date . ' ' . $time, wp_timezone() );

		if ( ! $start || $start->format( 'Y-m-d H:i' ) !== $date . ' ' . $time ) {
			return false;
		}

		$start_utc = $start->setTimezone( new DateTimeZone( 'UTC' ) );
		$end_utc = $start_utc->modify( '+1 hour' );
		$site_host = wp_parse_url( home_url(), PHP_URL_HOST );
		$event_lines = array(
			'BEGIN:VCALENDAR',
			'VERSION:2.0',
			'PRODID:-//TTTC//Tournament Signup//EN',
			'CALSCALE:GREGORIAN',
			'METHOD:PUBLISH',
			'BEGIN:VEVENT',
			'UID:tttc-' . absint( $tournament_id ) . '@' . sanitize_text_field( $site_host ? $site_host : 'localhost' ),
			'DTSTAMP:' . gmdate( 'Ymd\THis\Z' ),
			'DTSTART:' . $start_utc->format( 'Ymd\THis\Z' ),
			'DTEND:' . $end_utc->format( 'Ymd\THis\Z' ),
			'SUMMARY:' . $this->escape_calendar_text( get_the_title( $tournament_id ) ),
			'DESCRIPTION:' . $this->escape_calendar_text( $this->tournament_url( $tournament_id ) ),
			'END:VEVENT',
			'END:VCALENDAR',
		);
		$calendar_file = wp_tempnam( 'tttc-tournament-' . absint( $tournament_id ) . '.ics' );
		if ( ! $calendar_file ) {
			error_log( 'TTTC: Could not create a temporary tournament calendar invite.' );
			return false;
		}

		if ( '.ics' !== strtolower( substr( $calendar_file, -4 ) ) ) {
			$ics_file = $calendar_file . '.ics';
			if ( ! rename( $calendar_file, $ics_file ) ) {
				unlink( $calendar_file );
				error_log( 'TTTC: Could not prepare the tournament calendar invite attachment.' );
				return false;
			}
			$calendar_file = $ics_file;
		}

		$contents = implode( "\r\n", $event_lines ) . "\r\n";
		if ( false === file_put_contents( $calendar_file, $contents, LOCK_EX ) ) {
			unlink( $calendar_file );
			error_log( 'TTTC: Could not write the tournament calendar invite.' );
			return false;
		}

		return $calendar_file;
	}

	private function escape_calendar_text( $value ) {
		return str_replace(
			array( '\\', "\r\n", "\n", "\r", ',', ';' ),
			array( '\\\\', '\n', '\n', '\n', '\\,', '\\;' ),
			(string) $value
		);
	}

	private function send_not_joining_email( $tournament_id, $recipient, $name, $reply_to, $reason ) {
		$from = sanitize_email( get_option( TTTC_Plugin::OPTION_EMAIL_FROM, get_option( 'admin_email' ) ) );
		$tournament_name = get_the_title( $tournament_id );
		$subject = sprintf( __( 'Not joining %s', 'table-tennis-tournament-for-clubs' ), $tournament_name );
		$body = sprintf(
			__( '%1$s is not joining the %2$s. Reason %3$s', 'table-tennis-tournament-for-clubs' ),
			$name,
			$tournament_name,
			$reason
		);
		$headers = array(
			'Content-Type: text/html; charset=UTF-8',
			'Reply-To: ' . $reply_to,
		);
		if ( $from ) {
			$headers[] = 'From: ' . $from;
		}

		return wp_mail( $recipient, $subject, '<div>' . nl2br( esc_html( $body ) ) . '</div>', $headers );
	}

	private function record_not_joining_response( $tournament_id, $name, $email, $reason ) {
		$responses = get_post_meta( $tournament_id, TTTC_Plugin::TOURNAMENT_META_NOT_JOINING_RESPONSES, true );
		$responses = is_array( $responses ) ? $responses : array();
		$name      = $this->normalize_name( $name );
		$email     = strtolower( sanitize_email( $email ) );
		$reason    = sanitize_textarea_field( $reason );

		foreach ( $responses as $index => $response ) {
			if ( ! is_array( $response ) || ! isset( $response['name'], $response['email'] ) || ! is_string( $response['name'] ) || ! is_string( $response['email'] ) ) {
				continue;
			}
			if ( $name === $this->normalize_name( $response['name'] ) && $email === strtolower( sanitize_email( $response['email'] ) ) ) {
				$existing_reason = isset( $response['reason'] ) && is_string( $response['reason'] ) ? $response['reason'] : '';
				if ( $existing_reason === $reason ) {
					return true;
				}

				$responses[ $index ]['reason'] = $reason;
				return false !== update_post_meta( $tournament_id, TTTC_Plugin::TOURNAMENT_META_NOT_JOINING_RESPONSES, $responses );
			}
		}

		$responses[] = array(
			'name'  => $name,
			'email' => $email,
			'reason' => $reason,
		);

		return false !== update_post_meta( $tournament_id, TTTC_Plugin::TOURNAMENT_META_NOT_JOINING_RESPONSES, $responses );
	}

	private function assigned_players( $tournament_id ) {
		$player_ratings = $this->assigned_player_ratings( $tournament_id );
		$player_seeds   = $this->assigned_player_seeds( $tournament_id );
		$player_ids     = array_keys( $player_ratings );
		if ( empty( $player_ids ) ) {
			return array();
		}

		$players = get_posts( array( 'post_type' => TTTC_Plugin::PLAYER_POST_TYPE, 'post_status' => 'publish', 'post__in' => $player_ids, 'numberposts' => -1 ) );
		$players = array_filter( $players, function ( $player ) {
			return '1' === get_post_meta( $player->ID, TTTC_Plugin::PLAYER_META_ACTIVE, true );
		} );
		// The manual seed order (set on the Tournament Players screen) takes priority over rating.
		usort( $players, function ( $first, $second ) use ( $player_ratings, $player_seeds ) {
			$first_seed  = isset( $player_seeds[ $first->ID ] ) ? $player_seeds[ $first->ID ] : null;
			$second_seed = isset( $player_seeds[ $second->ID ] ) ? $player_seeds[ $second->ID ] : null;
			if ( null !== $first_seed && null !== $second_seed ) {
				return $first_seed <=> $second_seed;
			}
			if ( null !== $first_seed || null !== $second_seed ) {
				return null !== $first_seed ? -1 : 1;
			}

			$rating_difference = ( isset( $player_ratings[ $second->ID ] ) ? $player_ratings[ $second->ID ] : 0 ) - ( isset( $player_ratings[ $first->ID ] ) ? $player_ratings[ $first->ID ] : 0 );
			if ( 0 !== $rating_difference ) {
				return $rating_difference;
			}

			$title_difference = strcasecmp( TTTC_Plugin::get_player_name( $first ), TTTC_Plugin::get_player_name( $second ) );
			return 0 !== $title_difference ? $title_difference : $first->ID - $second->ID;
		} );

		return $players;
	}

	private function assigned_player_ratings( $tournament_id ) {
		global $wpdb;
		$assignments    = $wpdb->get_results( $wpdb->prepare( 'SELECT player_id, rating FROM %i WHERE tournament_id = %d', TTTC_Plugin::table_name(), $tournament_id ) );
		$player_ratings = array();
		foreach ( $assignments as $assignment ) {
			$player_id = (int) $assignment->player_id;
			$player_ratings[ $player_id ] = null === $assignment->rating ? absint( get_post_meta( $player_id, TTTC_Plugin::PLAYER_META_RATING, true ) ) : (int) $assignment->rating;
		}

		return $player_ratings;
	}

	private function assigned_player_seeds( $tournament_id ) {
		global $wpdb;
		$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT player_id, seed FROM %i WHERE tournament_id = %d', TTTC_Plugin::table_name(), $tournament_id ) );
		$seeds = array();
		foreach ( $rows as $row ) {
			if ( null !== $row->seed ) {
				$seeds[ (int) $row->player_id ] = (int) $row->seed;
			}
		}

		return $seeds;
	}

	private function player_tournaments( $player_id ) {
		global $wpdb;
		$tournament_ids = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT tournament_id FROM %i WHERE player_id = %d', TTTC_Plugin::table_name(), $player_id ) ) );
		if ( empty( $tournament_ids ) ) {
			return array();
		}

		return get_posts( array(
			'post_type'      => TTTC_Plugin::TOURNAMENT_POST_TYPE,
			'post_status'    => 'publish',
			'post__in'       => $tournament_ids,
			'numberposts'    => -1,
			'orderby'        => 'meta_value',
			'meta_key'       => TTTC_Plugin::TOURNAMENT_META_DATE,
			'meta_type'      => 'DATE',
			'order'          => 'DESC',
		) );
	}

	private function tournament_places( $tournament_id ) {
		if ( 'placement_pools' === TTTC_Plugin::get_tournament_competition_format( $tournament_id ) && count( $this->assigned_players( $tournament_id ) ) >= 9 ) {
			$preliminary_schedule = $this->tournament_schedule( $tournament_id );
			$scores = $this->saved_scores( $tournament_id );
			$game_formats = TTTC_Plugin::get_tournament_game_formats( $tournament_id );
			$preliminary = TTTC_Competition::calculate( $preliminary_schedule, $scores, $game_formats['preliminary'], true );
			foreach ( $preliminary['groups'] as $group ) {
				if ( empty( $group['complete'] ) ) {
					return array();
				}
			}
			$pools = get_post_meta( $tournament_id, TTTC_Plugin::TOURNAMENT_META_PLACEMENT_POOLS, true );
			if ( ! is_array( $pools ) ) {
				return array();
			}
			$pool_schedule = $this->placement_pool_schedule( $tournament_id, $pools );
			$no_follow_up_rounds = '1' === get_post_meta( $tournament_id, TTTC_Plugin::TOURNAMENT_META_NO_FOLLOW_UP, true );
			$full_follow_up_rounds = '1' === get_post_meta( $tournament_id, TTTC_Plugin::TOURNAMENT_META_FULL_FOLLOW_UP, true );
			$pool_competitions = $this->placement_pool_competitions( $tournament_id, $pool_schedule, $scores, $game_formats, $no_follow_up_rounds, $full_follow_up_rounds );
			$places = array();
			if ( $no_follow_up_rounds ) {
				foreach ( $pool_competitions as $pool => $pool_result ) {
					foreach ( $pool_result['schedule'] as $group_index => $group_schedule ) {
						$group = $pool_result['competition']['groups'][ $group_index ];
						if ( empty( $group['complete'] ) ) {
							return array();
						}
						foreach ( array_slice( $group['standings'], 0, 3 ) as $rank => $standing ) {
							$places[] = array( 'player' => $standing['player'], 'pool' => $group_schedule['position_pool'], 'position' => $rank + 1 );
						}
					}
				}
				return $places;
			}
			foreach ( $pool_competitions as $pool => $pool_result ) {
				if ( empty( $pool_result['competition']['places'] ) ) {
					return array();
				}
				foreach ( array_slice( $pool_result['competition']['places'], 0, 3 ) as $rank => $place ) {
					$places[] = array( 'player' => $place['player'], 'pool' => $pool, 'position' => $rank + 1 );
				}
			}
			return $places;
		}

		$game_formats = TTTC_Plugin::get_tournament_game_formats( $tournament_id );
		$schedule    = $this->tournament_schedule( $tournament_id );
		$scores      = $this->saved_scores( $tournament_id );
		$no_follow_up_rounds = '1' === get_post_meta( $tournament_id, TTTC_Plugin::TOURNAMENT_META_NO_FOLLOW_UP, true );
		$full_follow_up_rounds = '1' === get_post_meta( $tournament_id, TTTC_Plugin::TOURNAMENT_META_FULL_FOLLOW_UP, true );
		$competition = TTTC_Competition::calculate( $schedule, $scores, $game_formats, $no_follow_up_rounds, '', $full_follow_up_rounds );
		if ( ! $this->all_games_played( $schedule, $competition, $scores, $game_formats ) ) {
			return array();
		}

		return $competition['places'];
	}

	private function player_tournament_position( $player_id, $tournament_id ) {
		foreach ( $this->tournament_places( $tournament_id ) as $index => $place ) {
			if ( isset( $place['player']->ID ) && (int) $place['player']->ID === (int) $player_id ) {
				if ( isset( $place['pool'], $place['position'] ) ) {
					return array( 'pool' => $place['pool'], 'position' => $place['position'] );
				}
				$position = $index + 1;
				return $position <= 3 ? $position : 0;
			}
		}

		return 0;
	}

	/**
	 * Returns the winning player's ID for a completed tournament, or 0 if there is none yet.
	 */
	public function tournament_winner_id( $tournament_id ) {
		if ( 'completed' !== get_post_meta( $tournament_id, TTTC_Plugin::TOURNAMENT_META_STATUS, true ) ) {
			return 0;
		}
		if ( 'placement_pools' === TTTC_Plugin::get_tournament_competition_format( $tournament_id ) && count( $this->assigned_players( $tournament_id ) ) >= 9 ) {
			return 0;
		}

		$places = $this->tournament_places( $tournament_id );

		return isset( $places[0]['player']->ID ) ? (int) $places[0]['player']->ID : 0;
	}

	private function all_games_played( $schedule, $competition, $scores, $game_formats ) {
		$matches = array();
		foreach ( $schedule as $group_schedule ) {
			foreach ( $group_schedule['rounds'] as $round ) {
				foreach ( $round as $match ) {
					$matches[] = $this->match_key( $match[0]->ID, $match[1]->ID );
				}
			}
		}
		foreach ( $competition['stages'] as $stage ) {
			foreach ( $stage['matches'] as $match ) {
				if ( ! $match['players'][0] || ! $match['players'][1] ) {
					return false;
				}
				$matches[] = array( $match['score_key'], $game_formats[ $match['phase'] ] );
			}
		}

		foreach ( $matches as $match ) {
			if ( is_array( $match ) ) {
				list( $match_key, $match_games ) = $match;
			} else {
				$match_key = $match;
				$match_games = $game_formats['preliminary'];
			}
			if ( ! isset( $scores[ $match_key ] ) ) {
				return false;
			}
			$games_won = $this->games_won( $scores[ $match_key ], $match_games );
			if ( max( $games_won ) < (int) ceil( $match_games / 2 ) ) {
				return false;
			}
		}

		return ! empty( $matches );
	}

	private function saved_scores( $tournament_id ) {
		global $wpdb;
		$rows   = $wpdb->get_results( $wpdb->prepare( 'SELECT match_key, scores FROM %i WHERE tournament_id = %d', TTTC_Plugin::scores_table_name(), $tournament_id ) );
		$scores = array();
		foreach ( $rows as $row ) {
			$decoded = json_decode( $row->scores, true );
			if ( ! is_array( $decoded ) ) {
				continue;
			}
			$scores[ $row->match_key ] = array();
			foreach ( $decoded as $game_score ) {
				if ( is_array( $game_score ) ) {
					$scores[ $row->match_key ][] = array( isset( $game_score[0] ) ? $game_score[0] : '', isset( $game_score[1] ) ? $game_score[1] : '' );
					continue;
				}
				$parts = explode( '-', (string) $game_score, 2 );
				$scores[ $row->match_key ][] = array( $parts[0], isset( $parts[1] ) ? $parts[1] : '' );
			}
		}

		return $scores;
	}

	private function games_won( $match_scores, $games ) {
		$won = array( 0, 0 );
		for ( $game = 0; $game < $games; $game++ ) {
			if ( ! isset( $match_scores[ $game ] ) || ! is_array( $match_scores[ $game ] ) || '' === $match_scores[ $game ][0] || '' === $match_scores[ $game ][1] ) {
				continue;
			}
			$first_score  = absint( $match_scores[ $game ][0] );
			$second_score = absint( $match_scores[ $game ][1] );
			if ( $first_score > $second_score ) {
				$won[0]++;
			} elseif ( $second_score > $first_score ) {
				$won[1]++;
			}
		}

		return $won;
	}

	private function group_schedule_matrix( $group_schedule ) {
		$round_count = count( $group_schedule['rounds'] );
		$matrix      = array();
		foreach ( $group_schedule['players'] as $player ) {
			$matrix[ (int) $player->ID ] = array_fill( 0, $round_count, null );
		}

		foreach ( $group_schedule['rounds'] as $round_number => $round ) {
			foreach ( $round as $match ) {
				$first_id  = (int) $match[0]->ID;
				$second_id = (int) $match[1]->ID;
				$matrix[ $first_id ][ $round_number ] = array(
					'opponent' => $match[1],
					'side'     => 0,
				);
				$matrix[ $second_id ][ $round_number ] = array(
					'opponent' => $match[0],
					'side'     => 1,
				);
			}
		}

		return $matrix;
	}

	private function format_ordinal( $number ) {
		$number   = absint( $number );
		$ordinals = array(
			1 => __( '1st', 'table-tennis-tournament-for-clubs' ),
			2 => __( '2nd', 'table-tennis-tournament-for-clubs' ),
			3 => __( '3rd', 'table-tennis-tournament-for-clubs' ),
		);

		// translators: %d is an ordinal number (for example, 4th).
		return isset( $ordinals[ $number ] ) ? $ordinals[ $number ] : sprintf( __( '%dth', 'table-tennis-tournament-for-clubs' ), $number );
	}

	private function match_key( $player_one_id, $player_two_id ) {
		$player_ids = array( absint( $player_one_id ), absint( $player_two_id ) );
		sort( $player_ids, SORT_NUMERIC );

		return $player_ids[0] . '-' . $player_ids[1];
	}

	private function assigned_player_ids( $tournament_id ) {
		global $wpdb;

		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT player_id FROM %i WHERE tournament_id = %d ORDER BY created_at ASC', TTTC_Plugin::table_name(), $tournament_id ) ) );
	}

	private function group_count( $player_count, $tournament_id = 0 ) {
		$ranges = TTTC_Plugin::get_format_ranges( $tournament_id );
		for ( $groups = 4; $groups >= 1; $groups-- ) {
			if ( isset( $ranges[ $groups ] ) && $player_count >= $ranges[ $groups ]['min'] && $player_count <= $ranges[ $groups ]['max'] ) {
				return $groups;
			}
		}

		return 0;
	}

	private function build_groups( $players, $group_count, $distribution = 'snake', $group_sizes = null ) {
		if ( $group_count < 1 ) {
			return array();
		}

		$players = array_values( $players );
		$groups = array_fill( 0, $group_count, array() );
		if ( 'straight' === TTTC_Plugin::sanitize_group_distribution( $distribution ) ) {
			if ( ! is_array( $group_sizes ) || count( $group_sizes ) !== $group_count ) {
				$base_size = intdiv( count( $players ), $group_count );
				$remainder = count( $players ) % $group_count;
				$group_sizes = array_fill( 0, $group_count, $base_size );
				for ( $index = 0; $index < $remainder; $index++ ) {
					$group_sizes[ $index ]++;
				}
			}

			$player_index = 0;
			foreach ( $group_sizes as $group_index => $group_size ) {
				for ( $index = 0; $index < $group_size && isset( $players[ $player_index ] ); $index++ ) {
					$groups[ $group_index ][] = $players[ $player_index++ ];
				}
			}

			return $groups;
		}

		if ( is_array( $group_sizes ) && count( $group_sizes ) === $group_count ) {
			$direction = 1;
			while ( count( $players ) ) {
				$indexes = range( 0, $group_count - 1 );
				if ( -1 === $direction ) {
					$indexes = array_reverse( $indexes );
				}
				foreach ( $indexes as $group_index ) {
					if ( empty( $players ) ) {
						break;
					}
					if ( count( $groups[ $group_index ] ) < $group_sizes[ $group_index ] ) {
						$groups[ $group_index ][] = array_shift( $players );
					}
				}
				$direction *= -1;
			}

			return $groups;
		}

		$direction = 1;
		$group_index = 0;
		foreach ( $players as $player ) {
			$groups[ $group_index ][] = $player;
			$group_index += $direction;
			if ( $group_index >= $group_count ) {
				$group_index = $group_count - 1;
				$direction = -1;
			} elseif ( $group_index < 0 ) {
				$group_index = 0;
				$direction = 1;
			}
		}

		return $groups;
	}

	private function group_matches( $group ) {
		$players = array_values( $group );
		$preferred_schedules = array(
			4 => array(
				array( array( 1, 4 ), array( 2, 3 ) ),
				array( array( 1, 3 ), array( 2, 4 ) ),
				array( array( 1, 2 ), array( 3, 4 ) ),
			),
			5 => array(
				array( array( 2, 5 ), array( 3, 4 ) ),
				array( array( 1, 5 ), array( 2, 4 ) ),
				array( array( 1, 4 ), array( 2, 3 ) ),
				array( array( 1, 3 ), array( 4, 5 ) ),
				array( array( 1, 2 ), array( 3, 5 ) ),
			),
			6 => array(
				array( array( 1, 6 ), array( 2, 5 ), array( 3, 4 ) ),
				array( array( 1, 5 ), array( 2, 4 ), array( 3, 6 ) ),
				array( array( 1, 4 ), array( 2, 3 ), array( 5, 6 ) ),
				array( array( 1, 3 ), array( 2, 6 ), array( 4, 5 ) ),
				array( array( 1, 2 ), array( 3, 5 ), array( 4, 6 ) ),
			),
			7 => array(
				array( array( 2, 7 ), array( 3, 6 ), array( 4, 5 ) ),
				array( array( 1, 7 ), array( 3, 5 ), array( 4, 6 ) ),
				array( array( 2, 5 ), array( 1, 6 ), array( 4, 7 ) ),
				array( array( 1, 5 ), array( 2, 6 ), array( 3, 7 ) ),
				array( array( 1, 4 ), array( 6, 7 ), array( 2, 3 ) ),
				array( array( 5, 7 ), array( 2, 4 ), array( 1, 3 ) ),
				array( array( 5, 6 ), array( 3, 4 ), array( 1, 2 ) ),
			),
			8 => array(
				array( array( 1, 8 ), array( 2, 7 ), array( 3, 6 ), array( 4, 5 ) ),
				array( array( 1, 7 ), array( 2, 6 ), array( 3, 5 ), array( 4, 8 ) ),
				array( array( 1, 6 ), array( 2, 5 ), array( 3, 8 ), array( 4, 7 ) ),
				array( array( 1, 5 ), array( 2, 8 ), array( 3, 7 ), array( 4, 6 ) ),
				array( array( 5, 8 ), array( 6, 7 ), array( 2, 3 ), array( 1, 4 ) ),
				array( array( 6, 8 ), array( 5, 7 ), array( 2, 4 ), array( 1, 3 ) ),
				array( array( 7, 8 ), array( 5, 6 ), array( 3, 4 ), array( 1, 2 ) ),
			),
		);
		$player_count = count( $players );
		if ( isset( $preferred_schedules[ $player_count ] ) ) {
			$rounds = array();
			foreach ( $preferred_schedules[ $player_count ] as $preferred_round ) {
				$round = array();
				foreach ( $preferred_round as $pair ) {
					$round[] = array( $players[ $pair[0] - 1 ], $players[ $pair[1] - 1 ] );
				}
				$rounds[] = $round;
			}
			return $rounds;
		}

		if ( count( $players ) % 2 ) {
			$players[] = null;
		}

		$rounds      = array();
		$player_count = count( $players );
		for ( $round_number = 0; $round_number < $player_count - 1; $round_number++ ) {
			$round = array();
			for ( $match_number = 0; $match_number < $player_count / 2; $match_number++ ) {
				$first  = $players[ $match_number ];
				$second = $players[ $player_count - 1 - $match_number ];
				if ( $first && $second ) {
					$round[] = array( $first, $second );
				}
			}
			$rounds[] = $round;
			$rotating_player = array_pop( $players );
			array_splice( $players, 1, 0, array( $rotating_player ) );
		}

		return $rounds;
	}

	private function display_date( $date ) {
		$date_object = DateTime::createFromFormat( 'Y-m-d', $date );

		return $date_object ? $date_object->format( 'd-m-Y' ) : $date;
	}

	private function display_date_time( $date, $time ) {
		$formatted_date = $this->display_date( $date );
		$time_object    = DateTime::createFromFormat( 'H:i', trim( (string) $time ) );

		if ( ! $time_object ) {
			return $formatted_date;
		}

		// translators: 1: tournament date, 2: tournament start time.
		return sprintf( __( '%1$s at %2$s', 'table-tennis-tournament-for-clubs' ), $formatted_date, $time_object->format( 'H:i' ) );
	}

	public function players_shortcode( $atts ) {
		wp_enqueue_style( 'tttc-public', TTTC_URL . 'assets/public.css', array(), TTTC_VERSION . '.' . filemtime( TTTC_PATH . 'assets/public.css' ) );
		$atts  = shortcode_atts( array( 'limit' => 50 ), $atts, 'tttc_players' );
		$query = new WP_Query( array( 'post_type' => TTTC_Plugin::PLAYER_POST_TYPE, 'post_status' => 'publish', 'posts_per_page' => max( 1, absint( $atts['limit'] ) ), 'orderby' => 'title', 'order' => 'ASC', 'meta_query' => array( array( 'key' => TTTC_Plugin::PLAYER_META_ACTIVE, 'value' => '1' ) ) ) );
		if ( ! $query->have_posts() ) {
			return '<p class="tttc-empty">' . esc_html__( 'No active players found.', 'table-tennis-tournament-for-clubs' ) . '</p>';
		}
		$output = '<div class="tttc-players"><ul>';
		while ( $query->have_posts() ) {
			$query->the_post();
			$output .= '<li><strong>' . esc_html( get_the_title() ) . '</strong><span>' . esc_html__( 'Rating:', 'table-tennis-tournament-for-clubs' ) . ' ' . esc_html( get_post_meta( get_the_ID(), TTTC_Plugin::PLAYER_META_RATING, true ) ) . '</span></li>';
		}
		wp_reset_postdata();
		return $output . '</ul></div>';
	}

	private function assigned_players_markup( $tournament_id ) {
		global $wpdb;
		$assignments = $wpdb->get_results( $wpdb->prepare( 'SELECT player_id, rating FROM %i WHERE tournament_id = %d ORDER BY created_at ASC', TTTC_Plugin::table_name(), $tournament_id ) );
		if ( empty( $assignments ) ) {
			return '<p class="tttc-no-players">' . esc_html__( 'Players will be announced soon.', 'table-tennis-tournament-for-clubs' ) . '</p>';
		}
		$output = '<h4>' . esc_html__( 'Players', 'table-tennis-tournament-for-clubs' ) . '</h4><ul class="tttc-assigned-players">';
		foreach ( $assignments as $assignment ) {
			$player_id = (int) $assignment->player_id;
			$rating    = null === $assignment->rating ? get_post_meta( $player_id, TTTC_Plugin::PLAYER_META_RATING, true ) : (int) $assignment->rating;
			$output   .= '<li>' . esc_html( get_the_title( $player_id ) ) . '<span>' . esc_html__( 'Rating:', 'table-tennis-tournament-for-clubs' ) . ' ' . esc_html( $rating ) . '</span></li>';
		}
		return $output . '</ul>';
	}
}