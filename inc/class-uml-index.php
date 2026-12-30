<?php
/**
 * The index: one row for every place a file is used, one row for every link
 * between pages, and a fingerprint of files that share a size (duplicates).
 *
 * A full check fills a new generation next to the current one and then swaps,
 * so the Media Library always shows a complete answer. Between checks, every
 * saved post, field and setting updates its own rows.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class UML_Index {

	const STATE = 'uml_state';  // { gen, at, db }
	const SCAN  = 'uml_scan';   // { gen, step, after, done, total, started, lock }
	const CRON  = 'uml_nightly';
	const TICK  = 'uml_tick';
	const BATCH = 150;

	/** Posts changed in this request. */
	private static $dirty = array();
	private static $extras_dirty = false;
	private static $files_dirty  = false;

	public static function usage() {
		return $GLOBALS['wpdb']->prefix . 'uml_usage';
	}
	public static function links() {
		return $GLOBALS['wpdb']->prefix . 'uml_links';
	}
	public static function prints() {
		return $GLOBALS['wpdb']->prefix . 'uml_files';
	}
	public static function log() {
		return $GLOBALS['wpdb']->prefix . 'uml_log';
	}

	/* ---------- Setup ---------- */

	public static function register() {
		add_action( 'init', array( __CLASS__, 'maybe_install' ) );
		add_action( self::CRON, array( __CLASS__, 'nightly' ) );
		add_action( self::TICK, array( __CLASS__, 'tick' ) );

		add_action( 'wp_after_insert_post', array( __CLASS__, 'touch_post' ), 99 );
		add_action( 'trashed_post', array( __CLASS__, 'touch_post' ) );
		add_action( 'untrashed_post', array( __CLASS__, 'touch_post' ) );
		add_action( 'deleted_post', array( __CLASS__, 'gone' ) );
		foreach ( array( 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ) as $h ) {
			add_action( $h, array( __CLASS__, 'touch_meta' ), 10, 3 );
		}
		foreach ( array( 'added_option', 'updated_option' ) as $h ) {
			add_action( $h, array( __CLASS__, 'touch_option' ) );
		}
		add_action( 'add_attachment', array( __CLASS__, 'touch_files' ) );
		add_action( 'delete_attachment', array( __CLASS__, 'touch_files' ) );
		add_action( 'shutdown', array( __CLASS__, 'flush' ) );
	}

	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$c = $wpdb->get_charset_collate();
		dbDelta(
			'CREATE TABLE ' . self::usage() . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			gen int(10) unsigned NOT NULL DEFAULT 0,
			att_id bigint(20) unsigned NOT NULL DEFAULT 0,
			source varchar(20) NOT NULL DEFAULT '',
			source_id varchar(120) NOT NULL DEFAULT '',
			field varchar(120) NOT NULL DEFAULT '',
			kind varchar(4) NOT NULL DEFAULT 'live',
			seen varchar(10) NOT NULL DEFAULT '',
			how varchar(120) NOT NULL DEFAULT '',
			label varchar(190) NOT NULL DEFAULT '',
			PRIMARY KEY  (id),
			KEY att (gen,att_id),
			KEY src (gen,source,source_id(60))
			) $c;"
		);
		dbDelta(
			'CREATE TABLE ' . self::links() . " (
			gen int(10) unsigned NOT NULL DEFAULT 0,
			from_id bigint(20) unsigned NOT NULL DEFAULT 0,
			to_id bigint(20) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY  (gen,to_id,from_id),
			KEY src (gen,from_id)
			) $c;"
		);
		dbDelta(
			'CREATE TABLE ' . self::prints() . " (
			att_id bigint(20) unsigned NOT NULL DEFAULT 0,
			size bigint(20) unsigned NOT NULL DEFAULT 0,
			mtime int(10) unsigned NOT NULL DEFAULT 0,
			hash char(32) NOT NULL DEFAULT '',
			PRIMARY KEY  (att_id),
			KEY hash (hash)
			) $c;"
		);
		dbDelta(
			'CREATE TABLE ' . self::log() . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			old_id bigint(20) unsigned NOT NULL DEFAULT 0,
			new_id bigint(20) unsigned NOT NULL DEFAULT 0,
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			made_at datetime NOT NULL DEFAULT '1970-01-01 00:00:00',
			undone_at datetime NULL,
			changes longtext NOT NULL,
			PRIMARY KEY  (id),
			KEY old_id (old_id),
			KEY new_id (new_id)
			) $c;"
		);
		$st       = self::state();
		$st['db'] = UML_DB;
		update_option( self::STATE, $st, false );
		if ( ! wp_next_scheduled( self::CRON ) ) {
			$at = new DateTime( 'tomorrow 04:10', wp_timezone() );
			wp_schedule_event( $at->getTimestamp(), 'daily', self::CRON );
		}
	}

	public static function maybe_install() {
		if ( UML_DB !== (string) ( self::state()['db'] ?? '' ) ) {
			self::install();
		}
	}

	public static function unschedule() {
		wp_clear_scheduled_hook( self::CRON );
		wp_clear_scheduled_hook( self::TICK );
	}

	/** @return array{gen:int, at:int, db:string} */
	public static function state() {
		return wp_parse_args( (array) get_option( self::STATE, array() ), array( 'gen' => 0, 'at' => 0, 'db' => '' ) );
	}

	public static function gen() {
		return (int) self::state()['gen'];
	}

	/* ---------- The full check ---------- */

	public static function nightly() {
		if ( UML_Settings::get( 'nightly' ) ) {
			self::start();
			self::tick();
		}
	}

	/** Keeps a night check going in small pieces. */
	public static function tick() {
		$end = microtime( true ) + 15;
		do {
			$s = self::step();
		} while ( ! $s['finished'] && microtime( true ) < $end );
		if ( ! $s['finished'] ) {
			wp_schedule_single_event( time() + 60, self::TICK );
		}
	}

	private static function skip_types() {
		return "'revision','attachment','oembed_cache','customize_changeset','user_request','acf-field','acf-field-group','acf-post-type','acf-taxonomy','shop_order','shop_order_refund','rp4wp_link','mpx_rule','mpx_level','mpx_access_group'";
	}

	public static function start() {
		global $wpdb;
		$gen   = max( self::gen(), (int) ( get_option( self::SCAN )['gen'] ?? 0 ) ) + 1;
		$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status <> 'auto-draft' AND post_type NOT IN (" . self::skip_types() . ')' );
		$scan  = array( 'gen' => $gen, 'step' => 'posts', 'after' => 0, 'done' => 0, 'total' => $total, 'started' => time() );
		// Anything but the current answer is left over from a check that never finished.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::usage() . ' WHERE gen <> %d', self::gen() ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::links() . ' WHERE gen <> %d', self::gen() ) );
		update_option( self::SCAN, $scan, false );
		return $scan;
	}

	/** One piece of the check. @return array{finished:bool, done:int, total:int} */
	public static function step() {
		global $wpdb;
		$scan = get_option( self::SCAN );
		if ( ! is_array( $scan ) || empty( $scan['step'] ) ) {
			return array( 'finished' => true, 'done' => 0, 'total' => 0 );
		}
		if ( 'posts' === $scan['step'] ) {
			$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE ID > %d AND post_status <> 'auto-draft' AND post_type NOT IN (" . self::skip_types() . ') ORDER BY ID LIMIT %d', $scan['after'], self::BATCH ) );
			if ( $ids ) {
				self::index_posts( $ids, array( $scan['gen'] ) );
				$scan['after'] = (int) end( $ids );
				$scan['done'] += count( $ids );
			} else {
				$scan['step'] = 'extras';
			}
		} elseif ( 'extras' === $scan['step'] ) {
			self::index_extras( array( $scan['gen'] ), true );
			$scan['step'] = 'files';
		} elseif ( 'files' === $scan['step'] ) {
			if ( self::fingerprints( 12 ) ) {
				$old = self::gen();
				update_option( self::STATE, array( 'gen' => $scan['gen'], 'at' => time(), 'db' => UML_DB ), false );
				$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::usage() . ' WHERE gen <= %d', $old ) );
				$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::links() . ' WHERE gen <= %d', $old ) );
				$scan['step'] = '';
			}
		}
		update_option( self::SCAN, $scan, false );
		return array( 'finished' => '' === $scan['step'], 'done' => $scan['done'], 'total' => $scan['total'] );
	}

	/** The generations a change must reach: the current one and one being built. */
	private static function gens() {
		$g    = self::gen() ? array( self::gen() ) : array();
		$scan = get_option( self::SCAN );
		if ( is_array( $scan ) && ! empty( $scan['step'] ) ) {
			$g[] = (int) $scan['gen'];
		}
		return $g;
	}

	/* ---------- Changes between checks ---------- */

	public static function touch_post( $id ) {
		self::$dirty[ (int) $id ] = true;
	}

	public static function touch_meta( $mid, $post_id, $key ) {
		if ( '_edit_lock' !== $key && '_edit_last' !== $key ) {
			self::$dirty[ (int) $post_id ] = true;
		}
	}

	public static function touch_option( $name ) {
		if ( self::option_kind( (string) $name ) ) {
			self::$extras_dirty = true;
		}
	}

	public static function touch_extras() {
		self::$extras_dirty = true;
	}

	public static function touch_files() {
		self::$files_dirty = true;
		UML_Refs::reset();
	}

	public static function gone( $id ) {
		global $wpdb;
		$wpdb->delete( self::usage(), array( 'source' => 'post', 'source_id' => (string) (int) $id ) );
		$wpdb->delete( self::links(), array( 'from_id' => (int) $id ) );
		$wpdb->delete( self::prints(), array( 'att_id' => (int) $id ) );
		unset( self::$dirty[ (int) $id ] );
	}

	/** Writes this request's changes, once, at the end of it. */
	public static function flush() {
		if ( ! self::$dirty && ! self::$extras_dirty && ! self::$files_dirty ) {
			return;
		}
		$gens = self::gens();
		if ( $gens ) {
			global $wpdb;
			if ( self::$dirty ) {
				$in  = implode( ',', array_map( 'intval', array_keys( self::$dirty ) ) );
				$ids = $wpdb->get_col( "SELECT ID FROM {$wpdb->posts} WHERE ID IN ($in) AND post_status <> 'auto-draft' AND post_type NOT IN (" . self::skip_types() . ')' );
				foreach ( array_chunk( $ids, self::BATCH ) as $some ) {
					self::index_posts( $some, $gens );
				}
			}
			if ( self::$extras_dirty ) {
				self::index_extras( $gens );
			}
			if ( self::$files_dirty ) {
				self::fingerprints( 5 );
			}
		}
		self::$dirty        = array();
		self::$extras_dirty = false;
		self::$files_dirty  = false;
	}

	/** MilesPress ads live in their own table, which tells nobody when it changes. */
	public static function freshen() {
		if ( self::gen() && ! get_transient( 'uml_fresh' ) ) {
			set_transient( 'uml_fresh', 1, MINUTE_IN_SECONDS );
			self::index_extras( self::gens() );
		}
	}

	/* ---------- Posts ---------- */

	/** Names of ACF fields that hold a file by its ID. */
	private static function acf_names() {
		static $names = null;
		if ( null === $names ) {
			global $wpdb;
			$names = array();
			foreach ( $wpdb->get_results( "SELECT post_excerpt, post_content FROM {$wpdb->posts} WHERE post_type = 'acf-field' AND post_status = 'publish'" ) as $f ) {
				if ( preg_match( '/"type";s:\d+:"(image|file|gallery)"/', $f->post_content ) && '' !== $f->post_excerpt ) {
					$names[] = $f->post_excerpt;
				}
			}
		}
		return $names;
	}

	/** The name to judge a custom field by: file fields made in ACF count as pictures. */
	public static function key_for( $key ) {
		foreach ( self::acf_names() as $n ) {
			if ( $key === $n || str_ends_with( $key, '_' . $n ) ) {
				return 'image';
			}
		}
		return $key;
	}

	/** Custom fields worth reading, as SQL. */
	private static function meta_where() {
		global $wpdb;
		$w = array(
			"m.meta_value LIKE '%wp-content%uploads%'",
			"m.meta_value LIKE '%mpx-file%'",
			"m.meta_value LIKE '%wp-image-%'",
			"m.meta_value LIKE '%[fvplayer%'",
			"m.meta_key IN ('_thumbnail_id','_tt_release_clip','_mpx_seo_og_image','_mpx_config','_mpx_ad','_mpx_weekly','_mpx_weekly_pic','_mpx_gl_pic','tt_path_notes')",
		);
		foreach ( self::acf_names() as $n ) {
			$w[] = $wpdb->prepare( '(m.meta_key = %s OR m.meta_key LIKE %s)', $n, '%' . $wpdb->esc_like( '_' . $n ) );
		}
		return '(' . implode( ' OR ', $w ) . ')';
	}

	public static function index_posts( array $ids, array $gens ) {
		global $wpdb;
		$ids = array_filter( array_map( 'intval', $ids ) );
		if ( ! $ids || ! $gens ) {
			return;
		}
		_prime_post_caches( $ids, false, true );
		$in    = implode( ',', $ids );
		$posts = $wpdb->get_results( "SELECT ID, post_type, post_status, post_title, post_content, post_excerpt FROM {$wpdb->posts} WHERE ID IN ($in)" );
		$metas = array();
		foreach ( $wpdb->get_results( "SELECT m.post_id, m.meta_key, m.meta_value FROM {$wpdb->postmeta} m WHERE m.post_id IN ($in) AND " . self::meta_where() ) as $m ) {
			$metas[ (int) $m->post_id ][] = $m;
		}
		$rows  = array();
		$links = array();
		foreach ( $posts as $p ) {
			$id   = (int) $p->ID;
			$here = self::post_rows( $p, $metas[ $id ] ?? array() );
			foreach ( $here as $r ) {
				$rows[] = $r + array( 'source' => 'post', 'source_id' => (string) $id, 'label' => '' );
			}
			if ( post_type_exists( $p->post_type ) && 'publish' === $p->post_status ) {
				foreach ( self::links_in( $p->post_content, $id ) as $to ) {
					$links[] = array( $id, $to );
				}
			}
		}
		foreach ( $gens as $g ) {
			$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::usage() . " WHERE gen = %d AND source = 'post' AND source_id IN ('" . implode( "','", $ids ) . "')", $g ) );
			$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::links() . " WHERE gen = %d AND from_id IN ($in)", $g ) );
			self::insert( $rows, $g );
			foreach ( array_chunk( $links, 200 ) as $some ) {
				$v = array();
				foreach ( $some as $l ) {
					$v[] = sprintf( '(%d,%d,%d)', $g, $l[0], $l[1] );
				}
				$wpdb->query( 'INSERT IGNORE INTO ' . self::links() . ' (gen,from_id,to_id) VALUES ' . implode( ',', $v ) );
			}
		}
	}

	private static function insert( array $rows, $gen ) {
		global $wpdb;
		foreach ( array_chunk( $rows, 100 ) as $some ) {
			$v = array();
			foreach ( $some as $r ) {
				$v[] = $wpdb->prepare( '(%d,%d,%s,%s,%s,%s,%s,%s,%s)', $gen, $r['att_id'], $r['source'], $r['source_id'], mb_substr( $r['field'], 0, 120 ), $r['kind'], $r['seen'], mb_substr( $r['how'], 0, 120 ), mb_substr( $r['label'], 0, 190 ) );
			}
			$wpdb->query( 'INSERT INTO ' . self::usage() . ' (gen,att_id,source,source_id,field,kind,seen,how,label) VALUES ' . implode( ',', $v ) );
		}
	}

	/** Does the page draw its saved Elementor layout (Elementor itself, or the theme's stand-in)? */
	public static function draws_elementor( $id ) {
		if ( 'builder' !== get_post_meta( $id, '_elementor_edit_mode', true ) ) {
			return false;
		}
		if ( defined( 'ELEMENTOR_VERSION' ) ) {
			return true;
		}
		return function_exists( 'tt_el_should_render' ) && tt_el_should_render( $id );
	}

	/** Every use of a file in one post. */
	private static function post_rows( $p, array $metas ) {
		$id   = (int) $p->ID;
		$off  = ! post_type_exists( $p->post_type );
		$dead = $off ? 'Content of a plugin that is off' : ( 'trash' === $p->post_status ? 'In the trash' : '' );
		$seen = $dead ? 'none' : self::post_seen( $p );
		$el   = ! $dead && self::draws_elementor( $id );
		$out  = array();
		$add  = function ( array $ids, $field, $how, $old = '' ) use ( &$out, $dead, $seen ) {
			$why = $dead ? $dead : $old;
			foreach ( array_keys( $ids ) as $att ) {
				$out[ $att . '|' . $field ] = array(
					'att_id' => $att,
					'field'  => $field,
					'kind'   => $why ? 'old' : 'live',
					'seen'   => $why ? 'none' : $seen,
					'how'    => $why ? $why : $how,
				);
			}
		};

		// The text. A page drawn from its Elementor layout does not show it.
		$ids = UML_Refs::in_text( $p->post_content ) + self::players( $p->post_content );
		foreach ( array_keys( $ids ) as $att ) {
			$add( array( $att => true ), 'post_content', self::content_how( $p->post_content, $att ), $el ? 'Old text behind the Elementor layout' : '' );
		}
		$add( UML_Refs::in_text( $p->post_excerpt ), 'post_excerpt', 'In the excerpt' );

		foreach ( $metas as $m ) {
			$key = (string) $m->meta_key;
			$ids = UML_Refs::in_stored( $m->meta_value, self::key_for( $key ) ) + self::players( $m->meta_value );
			if ( ! $ids ) {
				continue;
			}
			if ( '_elementor_data' === $key ) {
				$add( $ids, $key, 'In the Elementor layout', $el ? '' : 'Old Elementor data' );
			} elseif ( UML_Settings::is_old_field( $key ) ) {
				$add( $ids, $key, '', 'Old field: ' . $key );
			} else {
				$add( $ids, $key, self::meta_how( $key, (string) $m->meta_value, $p->post_type ) );
			}
		}
		return array_values( $out );
	}

	private static function content_how( $content, $att ) {
		if ( preg_match_all( '/<!-- wp:(?:core\/)?file\s+(\{.*?\})\s*-->/s', $content, $m ) ) {
			foreach ( $m[1] as $j ) {
				$b = json_decode( $j, true );
				if ( (int) ( $b['id'] ?? 0 ) === (int) $att ) {
					$pdf = 'application/pdf' === get_post_mime_type( $att ) && ( $b['displayPreview'] ?? true );
					$btn = $b['showDownloadButton'] ?? true;
					return $pdf ? ( $btn ? 'PDF viewer and Download button' : 'PDF viewer' ) : ( $btn ? 'Download button' : 'File link' );
				}
			}
		}
		return 'In the text';
	}

	private static function meta_how( $key, $value, $type ) {
		$known = array(
			'_thumbnail_id'     => 'Featured image',
			'_mpx_seo_og_image' => 'Share picture',
			'_mpx_weekly_pic'   => 'Newsletter picture',
			'_mpx_weekly'       => 'Newsletter content',
			'_mpx_ad'           => 'Ad photo',
			'_mpx_config'       => 'Product picture or file',
			'_tt_release_clip'  => 'New release clip',
			'tt_path_notes'     => 'Path note',
			'video_link'        => 'Video cover',
			'1080p_video'       => 'Video cover (HD)',
			'tango_song'        => 'Song',
		);
		if ( str_starts_with( $value, '[fvplayer' ) || str_contains( $value, '[fvplayer ' ) ) {
			return $known[ $key ] ?? 'Video cover, field: ' . $key;
		}
		return $known[ $key ] ?? 'Field: ' . $key;
	}

	/** Covers of videos placed as [fvplayer id="3"]. */
	private static function players( $text ) {
		static $map = null;
		if ( ! str_contains( (string) $text, '[fvplayer id=' ) || ! preg_match_all( '/\[fvplayer id="?(\d+)/', $text, $m ) ) {
			return array();
		}
		global $wpdb;
		if ( null === $map ) {
			$map = array();
			$t   = $wpdb->prefix . 'fv_player_players';
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $t ) ) ) ) {
				$vids = $wpdb->get_results( "SELECT id, splash, src, splash_attachment_id FROM {$wpdb->prefix}fv_player_videos", OBJECT_K );
				foreach ( $wpdb->get_results( "SELECT id, videos FROM $t" ) as $pl ) {
					$ids = array();
					foreach ( wp_parse_id_list( $pl->videos ) as $v ) {
						if ( isset( $vids[ $v ] ) ) {
							$ids += UML_Refs::in_text( $vids[ $v ]->splash . ' ' . $vids[ $v ]->src );
							$sid  = (int) $vids[ $v ]->splash_attachment_id;
							if ( $sid && UML_Refs::is_file_id( $sid ) ) {
								$ids[ $sid ] = true;
							}
						}
					}
					$map[ (int) $pl->id ] = $ids;
				}
			}
		}
		$out = array();
		foreach ( $m[1] as $pl ) {
			$out += $map[ (int) $pl ] ?? array();
		}
		return $out;
	}

	/** Who sees a post: free, members, shop, email, site or none. MilesPress decides access. */
	private static function post_seen( $p ) {
		if ( 'mpx_product' === $p->post_type ) {
			return 'shop';
		}
		if ( 'mpx_ad' === $p->post_type ) {
			return 'email';
		}
		if ( 'publish' !== $p->post_status ) {
			return 'none';
		}
		if ( 'tt_path' !== $p->post_type && ! is_post_type_viewable( $p->post_type ) ) {
			return 'site';
		}
		if ( function_exists( 'mpx_protection' ) ) {
			$post = get_post( $p->ID );
			return $post && mpx_protection( $post )->protected ? 'members' : 'free';
		}
		return 'free';
	}

	/** The posts a text links to. */
	private static function links_in( $html, $self ) {
		static $known = array();
		if ( false === strpos( (string) $html, 'href' ) || ! preg_match_all( '/href=["\']([^"\'#?]+)/i', $html, $m ) ) {
			return array();
		}
		$out = array();
		foreach ( array_unique( $m[1] ) as $url ) {
			$p    = wp_parse_url( html_entity_decode( $url ) );
			$path = $p['path'] ?? '';
			$host = isset( $p['host'] ) ? $p['host'] . ( isset( $p['port'] ) ? ':' . $p['port'] : '' ) : '';
			if ( ! $path || '/' === $path || '/' !== $path[0] || ! in_array( $p['scheme'] ?? 'https', array( 'http', 'https' ), true ) || ! UML_Refs::our_host( $host ) || str_contains( $path, '/wp-' ) || str_contains( $path, '/mpx-file/' ) ) {
				continue;
			}
			if ( ! array_key_exists( $path, $known ) ) {
				$known[ $path ] = (int) url_to_postid( home_url( $path ) );
			}
			if ( $known[ $path ] && $known[ $path ] !== (int) $self ) {
				$out[ $known[ $path ] ] = true;
			}
		}
		return array_keys( $out );
	}

	/* ---------- Everything that is not a post ---------- */

	/** live: a setting in use. old: a setting of something that is off. '': not about media, or a cache. */
	public static function option_kind( $name ) {
		if ( preg_match( '/transient|^uml_|_log$|^edd_|^wpcw_sl_|_cache|cloud_template|template_styles|remote_info|^metform__|^w3tc_|^mwai_|google_fonts|^[a-f0-9]{32}$|^mpx_(import|history|seo_gsc|jobs_health|lists_health|ses_)|^tt_shadow|^cron$/', $name ) ) {
			return '';
		}
		if ( in_array( $name, array( 'site_icon', 'site_logo', 'fvwpflowplayer', 'theme_mods_' . get_option( 'stylesheet' ) ), true ) || preg_match( '/^(mpx_|tt_|widget_)/', $name ) ) {
			return 'live';
		}
		return 'old';
	}

	private static function option_look( $name ) {
		$known = array(
			'site_icon'            => array( 'Site icon', 'site' ),
			'site_logo'            => array( 'Site logo', 'site' ),
			'fvwpflowplayer'       => array( 'Video player settings', 'site' ),
			'mpx_offers'           => array( 'MilesPress site ads', 'email' ),
			'mpx_seo'              => array( 'MilesPress SEO, default share picture', 'site' ),
			'mpx_emails'           => array( 'MilesPress emails', 'email' ),
			'mpx_lists'            => array( 'MilesPress mailing list', 'email' ),
			'mpx_weekly'           => array( 'MilesPress weekly email', 'email' ),
			'tt_app_settings'      => array( 'Phone app settings', 'site' ),
			'tt_talk_settings'     => array( 'TT Talk settings', 'site' ),
		);
		if ( isset( $known[ $name ] ) ) {
			return $known[ $name ];
		}
		if ( str_starts_with( $name, 'theme_mods_' ) ) {
			return array( 'Theme settings', 'site' );
		}
		if ( str_starts_with( $name, 'widget_' ) ) {
			return array( 'Widget', 'site' );
		}
		return array( 'Setting: ' . $name, 'site' );
	}

	public static function index_extras( array $gens, $with_theme = false ) {
		global $wpdb;
		$rows = array();
		$add  = function ( array $ids, $source, $sid, $field, $kind, $seen, $how, $label ) use ( &$rows ) {
			foreach ( array_keys( $ids ) as $att ) {
				$rows[] = array( 'att_id' => $att, 'source' => $source, 'source_id' => (string) $sid, 'field' => $field, 'kind' => $kind, 'seen' => $seen, 'how' => $how, 'label' => $label );
			}
		};

		// Settings.
		foreach ( $wpdb->get_results( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name NOT LIKE '%transient%' AND LENGTH(option_value) < 1000000 AND ( option_value LIKE '%wp-content%uploads%' OR option_name IN ('site_icon','site_logo') OR option_name LIKE 'mpx\\_%' OR option_name LIKE 'tt\\_%' OR option_name LIKE 'widget\\_media%' OR option_name LIKE 'theme\\_mods\\_%' )" ) as $o ) {
			$kind = self::option_kind( $o->option_name );
			if ( ! $kind ) {
				continue;
			}
			$key = $o->option_name;
			$ids = UML_Refs::in_stored( $o->option_value, $key );
			if ( str_starts_with( $key, 'widget_media' ) ) {
				list( $v ) = UML_Refs::open( $o->option_value );
				foreach ( (array) $v as $w ) {
					foreach ( array_merge( array( $w['attachment_id'] ?? 0 ), (array) ( $w['ids'] ?? array() ) ) as $a ) {
						if ( $a && UML_Refs::is_file_id( $a ) ) {
							$ids[ (int) $a ] = true;
						}
					}
				}
			}
			if ( 'mpx_offers' === $key ) {
				list( $v ) = UML_Refs::open( $o->option_value );
				foreach ( (array) ( $v['list'] ?? array() ) as $k => $offer ) {
					$add( UML_Refs::in_data( $offer ), 'option', $key, 'list:' . $k, 'live', 'email', 'Site ad photo', 'Site ad: ' . ( $offer['name'] ?? $k ) );
				}
				continue;
			}
			list( $label, $seen ) = self::option_look( $key );
			if ( 'old' === $kind ) {
				$add( $ids, 'option', $key, '', 'old', 'none', 'Setting of something that is off', 'Setting: ' . $key );
			} else {
				$add( $ids, 'option', $key, '', 'live', $seen, 'Setting', $label );
			}
		}

		// MilesPress email ads, group ads and newsletters.
		$t = $wpdb->prefix . 'mpx_offers';
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $t ) ) ) ) {
			foreach ( $wpdb->get_results( "SELECT id, name, status, settings FROM $t" ) as $o ) {
				list( $v ) = UML_Refs::open( $o->settings );
				$add( UML_Refs::in_data( $v ), 'offer', $o->id, $o->status, 'live', 'email', 'Email or offer picture (' . $o->status . ')', (string) $o->name );
			}
		}

		// Categories, terms and people.
		foreach ( $wpdb->get_results( "SELECT m.term_id, m.meta_key, m.meta_value, t.name FROM {$wpdb->termmeta} m JOIN {$wpdb->terms} t ON t.term_id = m.term_id WHERE m.meta_value LIKE '%wp-content%uploads%' OR m.meta_key LIKE '%thumbnail\\_id' OR m.meta_key LIKE '%image%'" ) as $m ) {
			$add( UML_Refs::in_stored( $m->meta_value, $m->meta_key ), 'term', $m->term_id, $m->meta_key, 'live', 'site', 'Category picture', $m->name );
		}
		foreach ( $wpdb->get_results( "SELECT x.term_id, x.description, t.name FROM {$wpdb->term_taxonomy} x JOIN {$wpdb->terms} t ON t.term_id = x.term_id WHERE x.description LIKE '%wp-content%uploads%'" ) as $m ) {
			$add( UML_Refs::in_text( $m->description ), 'term', $m->term_id, 'description', 'live', 'site', 'Category text', $m->name );
		}
		foreach ( $wpdb->get_results( "SELECT m.user_id, m.meta_key, m.meta_value, u.display_name FROM {$wpdb->usermeta} m JOIN {$wpdb->users} u ON u.ID = m.user_id WHERE m.meta_value LIKE '%wp-content%uploads%'" ) as $m ) {
			$add( UML_Refs::in_stored( $m->meta_value, $m->meta_key ), 'user', $m->user_id, $m->meta_key, 'live', 'site', 'Profile', $m->display_name );
		}

		// The theme's own files name few files and rarely change, so only a full check reads them.
		$theme = $with_theme ? self::theme_rows( $add ) : false;

		foreach ( $gens as $g ) {
			$keep = $with_theme ? "'option','offer','term','user','theme'" : "'option','offer','term','user'";
			$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::usage() . " WHERE gen = %d AND source IN ($keep)", $g ) );
			self::insert( $rows, $g );
		}
	}

	private static function theme_rows( callable $add ) {
		foreach ( array_unique( array( get_stylesheet_directory(), get_template_directory() ) ) as $dir ) {
			if ( ! is_dir( $dir ) ) {
				continue;
			}
			$it = new RecursiveIteratorIterator(
				new RecursiveCallbackFilterIterator(
					new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ),
					static fn( $f ) => ! ( $f->isDir() && preg_match( '/^(\.|_|node_modules$)/', $f->getFilename() ) )
				)
			);
			foreach ( $it as $f ) {
				if ( ! $f->isFile() || $f->getSize() > 1048576 || ! preg_match( '/\.(php|html|css|js|json)$/', $f->getFilename() ) ) {
					continue;
				}
				$text = (string) file_get_contents( $f->getPathname() ); // phpcs:ignore
				if ( str_contains( $text, 'uploads' ) ) {
					$rel = ltrim( str_replace( $dir, '', $f->getPathname() ), '/' );
					$add( UML_Refs::in_text( $text ), 'theme', $rel, '', 'live', 'site', 'In the theme', 'Theme file ' . $rel );
				}
			}
		}
		return true;
	}

	/* ---------- Duplicates ---------- */

	/** Fingerprints files that share a size. @return bool Finished within the time given. */
	public static function fingerprints( $seconds ) {
		global $wpdb;
		$end   = microtime( true ) + $seconds;
		$have  = $wpdb->get_results( 'SELECT att_id, size, mtime, hash FROM ' . self::prints(), OBJECT_K );
		$sizes = array();
		$stat  = array();
		foreach ( array_keys( UML_Refs::files() ) as $id ) {
			$path = get_attached_file( $id );
			if ( ! $path || ! is_file( $path ) ) {
				continue;
			}
			$stat[ $id ]                = array( $path, (int) filesize( $path ), (int) filemtime( $path ) );
			$sizes[ $stat[ $id ][1] ][] = $id;
		}
		$gone = array_diff( array_keys( $have ), array_keys( $stat ) );
		if ( $gone ) {
			$wpdb->query( 'DELETE FROM ' . self::prints() . ' WHERE att_id IN (' . implode( ',', array_map( 'intval', $gone ) ) . ')' );
		}
		foreach ( $sizes as $size => $ids ) {
			foreach ( $ids as $id ) {
				$h      = $have[ $id ] ?? null;
				$need   = count( $ids ) > 1;
				$same   = $h && (int) $h->size === (int) $size && (int) $h->mtime === $stat[ $id ][2];
				$hashed = $same && '' !== $h->hash;
				if ( $same && ( $hashed || ! $need ) ) {
					continue;
				}
				if ( microtime( true ) > $end ) {
					return false;
				}
				$wpdb->replace( self::prints(), array( 'att_id' => $id, 'size' => $size, 'mtime' => $stat[ $id ][2], 'hash' => $need ? (string) md5_file( $stat[ $id ][0] ) : '' ) );
			}
		}
		return true;
	}
}
