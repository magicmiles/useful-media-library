<?php
/**
 * The Media Library itself: badges and filters in the grid, columns in the list,
 * and the "where it's used" panel in both.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class UML_Admin {

	const USES = array(
		''     => 'Any usage',
		'live' => 'In use',
		'old'  => 'Old leftovers only',
		'none' => 'No use found',
		'dup'  => 'Has a duplicate',
	);

	public static function register() {
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_filter( 'wp_prepare_attachment_for_js', array( __CLASS__, 'for_js' ), 10, 2 );
		add_filter( 'ajax_query_attachments_args', array( __CLASS__, 'grid_query' ) );
		add_filter( 'manage_media_columns', array( __CLASS__, 'columns' ) );
		add_action( 'manage_media_custom_column', array( __CLASS__, 'column' ), 10, 2 );
		add_action( 'restrict_manage_posts', array( __CLASS__, 'list_filters' ), 10, 2 );
		add_action( 'pre_get_posts', array( __CLASS__, 'list_query' ) );
		add_action( 'add_meta_boxes_attachment', array( __CLASS__, 'box' ) );
		add_action( 'load-upload.php', array( 'UML_Index', 'freshen' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( UML_FILE ), static fn( $l ) => array_merge( array( '<a href="' . esc_url( admin_url( 'options-media.php' ) ) . '">Settings</a>' ), $l ) );
	}

	private static function seen_choices() {
		return array( '' => 'Seen by anyone', 'free' => 'Free pages', 'members' => 'Members only', 'email' => 'Email and offers', 'shop' => 'Shop', 'site' => 'Whole site', 'none' => 'Not public' );
	}

	public static function assets( $hook ) {
		$screen = get_current_screen();
		$list   = 'upload.php' === $hook;
		if ( ! $list && ! ( 'post.php' === $hook && $screen && 'attachment' === $screen->post_type ) ) {
			return;
		}
		wp_enqueue_media();
		$grid = $list && wp_script_is( 'media-grid', 'enqueued' );
		$ver  = UML_VERSION . '.' . filemtime( UML_DIR . '/assets/uml.js' ) . '.' . filemtime( UML_DIR . '/assets/uml.css' );
		wp_enqueue_style( 'uml', plugins_url( 'assets/uml.css', UML_FILE ), array(), $ver );
		wp_enqueue_script( 'uml', plugins_url( 'assets/uml.js', UML_FILE ), array_merge( array( 'jquery', 'media-views', 'wp-api-fetch' ), $grid ? array( 'media-grid' ) : array() ), $ver, true );
		$pairs = static fn( $a ) => array_map( static fn( $k, $v ) => array( $k, $v ), array_keys( $a ), $a );
		wp_add_inline_script(
			'uml',
			'window.umlData = ' . wp_json_encode(
				array(
					'uses'    => $pairs( self::USES ),
					'seen'    => $pairs( self::seen_choices() ),
					'badges'  => (bool) UML_Settings::get( 'badges' ),
					'checked' => UML_Index::state()['at'] ? wp_date( 'F j, H:i', (int) UML_Index::state()['at'] ) : '',
					'grid'    => $grid,
				)
			) . ';',
			'before'
		);
	}

	public static function for_js( $r, $att ) {
		if ( is_admin() && current_user_can( 'upload_files' ) ) {
			$r['uml'] = UML_Report::brief( $att->ID );
		}
		return $r;
	}

	/* ---------- Filters and search ---------- */

	public static function grid_query( $q ) {
		$raw = isset( $_REQUEST['query'] ) ? (array) wp_unslash( $_REQUEST['query'] ) : array(); // phpcs:ignore WordPress.Security.NonceVerification
		$ids = UML_Report::ids_for( (string) ( $raw['uml_use'] ?? '' ), (string) ( $raw['uml_seen'] ?? '' ) );
		if ( null !== $ids ) {
			if ( ! empty( $q['post__in'] ) ) {
				$ids = array_intersect( $ids, array_map( 'intval', (array) $q['post__in'] ) );
			}
			$q['post__in'] = $ids ? array_values( $ids ) : array( 0 );
		}
		if ( ! empty( $raw['uml'] ) ) {
			self::search_pages();
		}
		return $q;
	}

	/** Also finds files by the title of a page they are on. */
	private static function search_pages() {
		add_filter(
			'posts_search',
			static function ( $sql, $q ) {
				global $wpdb;
				$s = trim( (string) $q->get( 's' ) );
				if ( '' === $sql || '' === $s || 'attachment' !== $q->get( 'post_type' ) ) {
					return $sql;
				}
				$ids = UML_Report::ids_by_page( $s );
				return $ids ? ' AND ( (1=1 ' . $sql . ") OR {$wpdb->posts}.ID IN (" . implode( ',', $ids ) . ') ) ' : $sql;
			},
			20,
			2
		);
	}

	public static function list_filters( $type, $which = 'top' ) {
		if ( 'attachment' !== $type || 'bottom' === $which ) {
			return;
		}
		foreach ( array( 'uml_use' => array( 'Usage', self::USES ), 'uml_seen' => array( 'Seen by', self::seen_choices() ) ) as $name => $f ) {
			$now = isset( $_GET[ $name ] ) ? sanitize_key( $_GET[ $name ] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
			printf( '<label class="screen-reader-text" for="%1$s">%2$s</label><select name="%1$s" id="%1$s">', esc_attr( $name ), esc_html( $f[0] ) );
			foreach ( $f[1] as $k => $v ) {
				printf( '<option value="%s"%s>%s</option>', esc_attr( $k ), selected( $now, $k, false ), esc_html( $v ) );
			}
			echo '</select>';
		}
	}

	public static function list_query( $q ) {
		if ( ! is_admin() || ! $q->is_main_query() || 'upload.php' !== ( $GLOBALS['pagenow'] ?? '' ) ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification
		$ids = UML_Report::ids_for( sanitize_key( $_GET['uml_use'] ?? '' ), sanitize_key( $_GET['uml_seen'] ?? '' ) );
		// phpcs:enable
		if ( null !== $ids ) {
			$q->set( 'post__in', $ids ? $ids : array( 0 ) );
		}
		if ( $q->get( 's' ) ) {
			self::search_pages();
		}
	}

	/* ---------- List view ---------- */

	public static function columns( $c ) {
		$out = array();
		foreach ( $c as $k => $v ) {
			$out[ $k ] = $v;
			if ( 'title' === $k ) {
				$out['uml_where']  = 'Where it&#8217;s used';
				$out['uml_seen']   = 'Seen by';
				$out['uml_status'] = 'Status';
			}
		}
		return $out;
	}

	public static function column( $col, $id ) {
		if ( ! str_starts_with( $col, 'uml_' ) ) {
			return;
		}
		$b = UML_Report::brief( $id );
		if ( 'unknown' === $b['status'] ) {
			echo 'uml_status' === $col ? 'Not checked yet' : '';
			return;
		}
		if ( 'uml_seen' === $col ) {
			echo esc_html( 'live' === $b['status'] ? $b['seen'] : 'Nobody' );
		} elseif ( 'uml_status' === $col ) {
			printf( '<span class="uml-badge is-%s" data-places="%d">%s</span>', esc_attr( $b['status'] ), (int) $b['places'], esc_html( 'live' === $b['status'] ? 'In use, ' . $b['badge'] : ( 'old' === $b['status'] ? 'Old leftovers only' : $b['badge'] ) ) );
			echo $b['dup'] ? '<div class="uml-sub">Has a duplicate</div>' : '';
		} else {
			$places = UML_Report::places( $id, 'live' === $b['status'] ? 'live' : 'old' );
			if ( 'live' !== $b['status'] ) {
				echo esc_html( 'old' === $b['status'] ? 'Not on any page now' : 'Nothing points to it' );
				if ( $places ) {
					printf( '<div class="uml-sub">%s</div>', esc_html( implode( ', ', array_unique( array_merge( ...array_column( $places, 'how' ) ) ) ) ) );
				}
				return;
			}
			$say = array();
			foreach ( array_slice( $places, 0, 3 ) as $p ) {
				$name  = $p['edit'] ? '<a href="' . esc_url( $p['edit'] ) . '">' . esc_html( $p['title'] ) . '</a>' : esc_html( $p['title'] );
				$say[] = $name . ( $p['type'] ? ' <span class="uml-type">(' . esc_html( $p['type'] ) . ')</span>' : '' );
			}
			echo implode( '<br>', $say ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped above.
			$more = array();
			if ( count( $places ) > 3 ) {
				$more[] = sprintf( 'and %d more', count( $places ) - 3 );
			}
			$n = UML_Report::link_count( $id );
			if ( $n ) {
				$more[] = sprintf( 1 === $n ? '%d page links to it' : '%d pages link to it', $n );
			}
			if ( $more ) {
				printf( '<div class="uml-sub">%s. <a href="%s">See all</a></div>', esc_html( implode( ', ', $more ) ), esc_url( (string) get_edit_post_link( $id ) ) );
			}
		}
	}

	public static function box() {
		add_meta_box( 'uml', 'Where it&#8217;s used', static fn( $p ) => printf( '<div class="uml-panel" data-uml="%d"></div>', (int) $p->ID ), 'attachment', 'normal', 'high' );
	}
}
