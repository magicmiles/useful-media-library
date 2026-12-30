<?php
/**
 * Turns the index into answers: the badge on a thumbnail, and everything about one file.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class UML_Report {

	const SEEN = array(
		'free'    => 'Free',
		'members' => 'Members only',
		'shop'    => 'Shop',
		'email'   => 'Email and offers',
		'site'    => 'Whole site',
		'none'    => 'Not public',
	);

	private static $sum = null;

	public static function reset() {
		self::$sum = null;
	}

	/** One line per file: places in use, old places, who sees it, a duplicate or not. */
	private static function load() {
		if ( null !== self::$sum ) {
			return;
		}
		global $wpdb;
		self::$sum = array();
		$gen       = UML_Index::gen();
		foreach ( $wpdb->get_results( $wpdb->prepare( 'SELECT att_id, kind, COUNT(DISTINCT source, source_id, IF(source = \'option\', field, \'\')) n, GROUP_CONCAT(DISTINCT seen) seen FROM ' . UML_Index::usage() . ' WHERE gen = %d GROUP BY att_id, kind', $gen ) ) as $r ) {
			$id = (int) $r->att_id;
			self::$sum[ $id ][ $r->kind ] = (int) $r->n;
			if ( 'live' === $r->kind ) {
				self::$sum[ $id ]['seen'] = explode( ',', $r->seen );
			}
		}
		foreach ( self::dup_ids() as $id ) {
			self::$sum[ $id ]['dup'] = true;
		}
	}

	/** Files with an identical copy. */
	public static function dup_ids() {
		global $wpdb;
		$t = UML_Index::prints();
		return array_map( 'intval', $wpdb->get_col( "SELECT f.att_id FROM $t f JOIN (SELECT hash FROM $t WHERE hash <> '' GROUP BY hash HAVING COUNT(*) > 1) d ON d.hash = f.hash" ) );
	}

	/** @return array{status:string, places:int, badge:string, seen:string, dup:bool} */
	public static function brief( $id ) {
		if ( ! UML_Index::gen() ) {
			return array( 'status' => 'unknown', 'places' => 0, 'badge' => '', 'seen' => '', 'dup' => false );
		}
		self::load();
		$s    = self::$sum[ (int) $id ] ?? array();
		$live = $s['live'] ?? 0;
		$st   = $live ? 'live' : ( empty( $s['old'] ) ? 'none' : 'old' );
		return array(
			'status' => $st,
			'places' => $live,
			'badge'  => $live ? sprintf( 1 === $live ? '%d place' : '%d places', $live ) : ( 'old' === $st ? 'Old leftovers' : 'No use found' ),
			'seen'   => $live ? self::seen_words( $s['seen'] ?? array() ) : 'Seen by nobody',
			'dup'    => ! empty( $s['dup'] ),
		);
	}

	public static function seen_words( array $seen ) {
		$seen = array_values( array_intersect( array_keys( self::SEEN ), $seen ) );
		if ( array( 'free', 'members' ) === array_slice( $seen, 0, 2 ) ) {
			$seen = array_merge( array( 'both' ), array_slice( $seen, 2 ) );
		}
		if ( count( $seen ) > 1 ) {
			$seen = array_values( array_diff( $seen, array( 'none' ) ) ); // Drafts add nothing to a public use.
		}
		$w = array_map( static fn( $k ) => 'both' === $k ? 'Free and members' : self::SEEN[ $k ], $seen );
		return implode( ', ', $w );
	}

	/** File IDs for the filters. Null means no filter. */
	public static function ids_for( $use, $seen ) {
		global $wpdb;
		$gen = UML_Index::gen();
		$t   = UML_Index::usage();
		$ids = null;
		$and = static function ( array $more ) use ( &$ids ) {
			$more = array_map( 'intval', $more );
			$ids  = null === $ids ? $more : array_values( array_intersect( $ids, $more ) );
		};
		if ( ! $gen ) {
			return null;
		}
		$live = static fn() => $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT att_id FROM $t WHERE gen = %d AND kind = 'live'", $gen ) );
		if ( 'live' === $use ) {
			$and( $live() );
		} elseif ( 'old' === $use ) {
			$and( array_diff( $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT att_id FROM $t WHERE gen = %d AND kind = 'old'", $gen ) ), $live() ) );
		} elseif ( 'none' === $use ) {
			$and( array_diff( array_keys( UML_Refs::files() ), $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT att_id FROM $t WHERE gen = %d", $gen ) ) ) );
		} elseif ( 'dup' === $use ) {
			$and( self::dup_ids() );
		}
		if ( isset( self::SEEN[ $seen ] ) ) {
			$and( $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT att_id FROM $t WHERE gen = %d AND kind = 'live' AND seen = %s", $gen, $seen ) ) );
		}
		return $ids;
	}

	/** Files used on pages whose title matches. */
	public static function ids_by_page( $s ) {
		global $wpdb;
		$like = '%' . $wpdb->esc_like( $s ) . '%';
		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT u.att_id FROM ' . UML_Index::usage() . " u LEFT JOIN {$wpdb->posts} p ON u.source = 'post' AND p.ID = CAST(u.source_id AS UNSIGNED) WHERE u.gen = %d AND u.kind = 'live' AND ( p.post_title LIKE %s OR ( u.source <> 'post' AND u.label LIKE %s ) )", UML_Index::gen(), $like, $like ) ) );
	}

	private static function type_name( $type ) {
		if ( 'membercontent' === $type ) {
			return 'Member article';
		}
		$o = get_post_type_object( $type );
		return $o ? $o->labels->singular_name : $type;
	}

	private static function mpx_url( $class, $extra = '' ) {
		$c = '\\Mpx\\Admin\\' . $class . '::SLUG';
		return defined( $c ) ? admin_url( 'admin.php?page=' . constant( $c ) . $extra ) : '';
	}

	private static function post_item( $id ) {
		$p = get_post( $id );
		if ( ! $p ) {
			return null;
		}
		$st = get_post_status_object( $p->post_status );
		return array(
			'title' => '' !== $p->post_title ? html_entity_decode( wp_strip_all_tags( $p->post_title ), ENT_QUOTES, 'UTF-8' ) : '(no title)',
			'type'  => self::type_name( $p->post_type ) . ( 'publish' === $p->post_status ? '' : ', ' . strtolower( $st ? $st->label : $p->post_status ) ),
			'edit'  => 'mpx_product' === $p->post_type ? self::mpx_url( 'ProductsScreen' ) : ( 'mpx_ad' === $p->post_type ? self::mpx_url( 'MarketingScreen' ) : (string) get_edit_post_link( $p, 'raw' ) ),
			'view'  => 'publish' === $p->post_status && is_post_type_viewable( $p->post_type ) ? (string) get_permalink( $p ) : '',
		);
	}

	/** The places a file is used, one entry per page, ad or setting. */
	public static function places( $id, $kind ) {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . UML_Index::usage() . " WHERE gen = %d AND att_id = %d AND kind = %s ORDER BY FIELD(source,'post','option','offer','term','user','theme'), id", UML_Index::gen(), $id, $kind ) );
		$out  = array();
		foreach ( $rows as $r ) {
			$k = $r->source . '|' . $r->source_id . ( 'option' === $r->source ? '|' . $r->field : '' );
			if ( ! isset( $out[ $k ] ) ) {
				if ( 'post' === $r->source ) {
					$it = self::post_item( (int) $r->source_id );
					if ( ! $it ) {
						continue;
					}
				} else {
					$it = array( 'title' => $r->label, 'type' => '', 'edit' => '', 'view' => '' );
					if ( 'offer' === $r->source ) {
						$it['type'] = 'MilesPress email or offer';
						$it['edit'] = self::mpx_url( 'MarketingScreen', '&offer=' . (int) $r->source_id );
					} elseif ( 'option' === $r->source ) {
						$it['type'] = 'Setting';
						if ( 'mpx_offers' === $r->source_id ) {
							$it['type'] = 'MilesPress ad';
							$it['edit'] = self::mpx_url( 'MarketingScreen' );
						} elseif ( 'site_icon' === $r->source_id ) {
							$it['edit'] = admin_url( 'options-general.php' );
						}
					} elseif ( 'term' === $r->source ) {
						$it['type'] = 'Category or tag';
					} elseif ( 'user' === $r->source ) {
						$it['type'] = 'Person';
						$it['edit'] = (string) get_edit_user_link( (int) $r->source_id );
					}
				}
				$out[ $k ] = $it + array( 'key' => $k, 'how' => array(), 'seen' => self::SEEN[ $r->seen ] ?? '', 'source' => $r->source );
			}
			if ( ! in_array( $r->how, $out[ $k ]['how'], true ) ) {
				$out[ $k ]['how'][] = $r->how;
			}
		}
		return array_values( $out );
	}

	/** Pages that link to the pages a file is on. */
	private static function linked( $id ) {
		global $wpdb;
		$g = UML_Index::gen();
		$t = UML_Index::usage();
		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT l.from_id FROM ' . UML_Index::links() . " l JOIN (SELECT DISTINCT CAST(source_id AS UNSIGNED) pid FROM $t WHERE gen = %d AND att_id = %d AND kind = 'live' AND source = 'post') u ON u.pid = l.to_id WHERE l.gen = %d AND l.from_id NOT IN (SELECT CAST(source_id AS UNSIGNED) FROM $t WHERE gen = %d AND att_id = %d AND kind = 'live' AND source = 'post')", $g, $id, $g, $g, $id ) ) );
	}

	public static function link_count( $id ) {
		return count( self::linked( $id ) );
	}

	/** Everything the panel shows. */
	public static function file( $id ) {
		global $wpdb;
		$links = array();
		foreach ( self::linked( $id ) as $from ) {
			$it = self::post_item( $from );
			if ( $it ) {
				$links[] = $it;
			}
		}
		$t      = UML_Index::prints();
		$others = $wpdb->get_col( $wpdb->prepare( "SELECT f.att_id FROM $t f JOIN $t me ON me.att_id = %d AND me.hash <> '' AND me.hash = f.hash WHERE f.att_id <> %d", $id, $id ) );
		$dups   = array();
		foreach ( $others as $o ) {
			$dups[] = array(
				'id'   => (int) $o,
				'file' => UML_Refs::files()[ (int) $o ] ?? '',
				'edit' => admin_url( 'upload.php?item=' . (int) $o ),
			) + self::brief( (int) $o );
		}
		$last = $wpdb->get_row( $wpdb->prepare( 'SELECT id, old_id, new_id, made_at FROM ' . UML_Index::log() . ' WHERE undone_at IS NULL AND (old_id = %d OR new_id = %d) ORDER BY id DESC LIMIT 1', $id, $id ) );
		return array(
			'id'       => (int) $id,
			'checked'  => (int) UML_Index::state()['at'],
			'brief'    => self::brief( $id ),
			'live'     => self::places( $id, 'live' ),
			'old'      => self::places( $id, 'old' ),
			'links'    => $links,
			'dups'     => $dups,
			'replaced' => $last && current_user_can( 'manage_options' ) ? array(
				'log'  => (int) $last->id,
				'is'   => (int) $last->old_id === (int) $id ? 'old' : 'new',
				'when' => get_date_from_gmt( $last->made_at, 'F j, Y, H:i' ),
			) : null,
			'replace'  => UML_Replace::why_not( $id ),
		);
	}
}
