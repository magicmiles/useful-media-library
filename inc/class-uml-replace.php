<?php
/**
 * Puts one file in place of another wherever it is in use, and can put it back.
 * The old file is never touched. Every value is kept as it was, for the undo.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class UML_Replace {

	/** Sources this can write to. The rest is listed as "by hand". */
	const WRITES = array( 'post', 'option', 'offer' );

	/** Emails already sent: their pictures stay as they were. */
	const SENT = array( 'finished', 'stopped' );

	/** '' when this file can be replaced, else the reason it cannot. */
	public static function why_not( $id ) {
		if ( ! current_user_can( 'manage_options' ) || ! current_user_can( 'unfiltered_html' ) ) {
			return 'Only an administrator can replace files.';
		}
		if ( get_post_meta( $id, '_mpx_file', true ) ) {
			return 'MilesPress protects this file, so it cannot be replaced from here.';
		}
		return UML_Index::gen() ? '' : 'Check the library first.';
	}

	private static function family( $id ) {
		$m = (string) get_post_mime_type( $id );
		return str_starts_with( $m, 'image/' ) || str_starts_with( $m, 'audio/' ) || str_starts_with( $m, 'video/' ) ? strtok( $m, '/' ) : $m;
	}

	/** @return true|WP_Error */
	public static function check( $old, $new ) {
		$why = self::why_not( $old );
		if ( $why ) {
			return new WP_Error( 'uml_no', $why, array( 'status' => 400 ) );
		}
		if ( 'attachment' !== get_post_type( $new ) || (int) $old === (int) $new ) {
			return new WP_Error( 'uml_same', 'Pick a different file.', array( 'status' => 400 ) );
		}
		if ( get_post_meta( $new, '_mpx_file', true ) ) {
			return new WP_Error( 'uml_protected', 'The new file is protected by MilesPress. Pick one that is not.', array( 'status' => 400 ) );
		}
		if ( self::family( $old ) !== self::family( $new ) ) {
			return new WP_Error( 'uml_type', 'The new file must be the same kind of file as the old one.', array( 'status' => 400 ) );
		}
		return true;
	}

	/** What a replacement would change, and what it would leave. */
	public static function preview( $old, $new ) {
		$ok = self::check( $old, $new );
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		$change = array();
		$hand   = array();
		$sent   = array();
		foreach ( UML_Report::places( $old, 'live' ) as $p ) {
			if ( ! in_array( $p['source'], self::WRITES, true ) ) {
				$hand[] = $p;
			} elseif ( 'offer' === $p['source'] && self::is_sent( $p['key'] ) ) {
				$sent[] = $p;
			} elseif ( self::diff( $p['key'], $old, $new ) ) {
				$change[] = $p;
			} else {
				$hand[] = $p; // Found, but not in a form that can be swapped safely.
			}
		}
		return array(
			'change' => $change,
			'hand'   => $hand,
			'sent'   => $sent,
			'links'  => UML_Report::link_count( $old ),
			'old'    => count( UML_Report::places( $old, 'old' ) ),
			'new'    => array( 'id' => (int) $new, 'name' => wp_basename( (string) get_attached_file( $new, true ) ) ),
		);
	}

	private static function is_sent( $key ) {
		global $wpdb;
		$id = (int) explode( '|', $key )[1];
		return in_array( (string) $wpdb->get_var( $wpdb->prepare( "SELECT status FROM {$wpdb->prefix}mpx_offers WHERE id = %d", $id ) ), self::SENT, true );
	}

	/** Swaps in post text, including the file's name where the block prints it. */
	private static function swap_content( $s, $old, $new ) {
		$to = UML_Refs::swap_text( $s, $old, $new );
		$a  = get_the_title( $old );
		$b  = get_the_title( $new );
		if ( $to !== $s && '' !== $a && $a !== $b ) {
			$to = preg_replace_callback(
				'/<!-- wp:(?:core\/)?file\s+\{[^>]*"id":' . (int) $new . '\b.*?<!-- \/wp:(?:core\/)?file -->/s',
				static fn( $m ) => str_replace( array( '>' . $a . '</a>', 'Embed of ' . $a . '.' ), array( '>' . esc_html( $b ) . '</a>', 'Embed of ' . esc_attr( $b ) . '.' ), $m[0] ),
				$to
			);
		}
		return $to;
	}

	/**
	 * The raw values one place would get.
	 *
	 * @return array<int, array{t:string, id:int|string, f:string, a:string, b:string}> t: post, meta, option or offer; a: before; b: after.
	 */
	private static function diff( $key, $old, $new ) {
		global $wpdb;
		$part = explode( '|', $key, 3 );
		$out  = array();
		if ( 'post' === $part[0] ) {
			$id    = (int) $part[1];
			$p     = $wpdb->get_row( $wpdb->prepare( "SELECT post_content, post_excerpt FROM {$wpdb->posts} WHERE ID = %d", $id ) );
			$live  = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT field FROM ' . UML_Index::usage() . " WHERE gen = %d AND att_id = %d AND source = 'post' AND source_id = %s AND kind = 'live'", UML_Index::gen(), $old, (string) $id ) );
			foreach ( array( 'post_content', 'post_excerpt' ) as $f ) {
				if ( $p && in_array( $f, $live, true ) ) {
					$b = self::swap_content( $p->$f, $old, $new );
					if ( $b !== $p->$f ) {
						$out[] = array( 't' => 'post', 'id' => $id, 'f' => $f, 'a' => $p->$f, 'b' => $b );
					}
				}
			}
			foreach ( array_diff( $live, array( 'post_content', 'post_excerpt' ) ) as $f ) {
				foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT meta_id, meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s", $id, $f ) ) as $m ) {
					$b = UML_Refs::swap_stored( $m->meta_value, $old, $new, UML_Index::key_for( $f ) );
					if ( $b !== $m->meta_value ) {
						$out[] = array( 't' => 'meta', 'id' => (int) $m->meta_id, 'f' => $f, 'a' => $m->meta_value, 'b' => $b );
					}
				}
			}
		} elseif ( 'option' === $part[0] ) {
			$a = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $part[1] ) );
			if ( null === $a ) {
				return $out;
			}
			$sub = $part[2] ?? '';
			if ( 'mpx_offers' === $part[1] && str_starts_with( $sub, 'list:' ) ) {
				list( $v ) = UML_Refs::open( $a );
				$k         = substr( $sub, 5 );
				if ( isset( $v['list'][ $k ] ) ) {
					$v['list'][ $k ] = UML_Refs::swap_data( $v['list'][ $k ], $old, $new );
				}
				$b = serialize( $v ); // phpcs:ignore
			} else {
				$b = UML_Refs::swap_stored( $a, $old, $new, 'site_icon' === $part[1] || 'site_logo' === $part[1] ? 'icon' : $part[1] );
			}
			if ( $b !== $a ) {
				$out[] = array( 't' => 'option', 'id' => $part[1], 'f' => $sub, 'a' => $a, 'b' => $b );
			}
		} elseif ( 'offer' === $part[0] ) {
			$id = (int) $part[1];
			$a  = (string) $wpdb->get_var( $wpdb->prepare( "SELECT settings FROM {$wpdb->prefix}mpx_offers WHERE id = %d", $id ) );
			$b  = UML_Refs::swap_stored( $a, $old, $new );
			if ( $b !== $a ) {
				$out[] = array( 't' => 'offer', 'id' => $id, 'f' => 'settings', 'a' => $a, 'b' => $b );
			}
		}
		return $out;
	}

	private static function read( array $c ) {
		global $wpdb;
		switch ( $c['t'] ) {
			case 'post':
				$f = 'post_excerpt' === $c['f'] ? 'post_excerpt' : 'post_content';
				return $wpdb->get_var( $wpdb->prepare( "SELECT $f FROM {$wpdb->posts} WHERE ID = %d", $c['id'] ) );
			case 'meta':
				return $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE meta_id = %d", $c['id'] ) );
			case 'option':
				return $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $c['id'] ) );
			case 'offer':
				return $wpdb->get_var( $wpdb->prepare( "SELECT settings FROM {$wpdb->prefix}mpx_offers WHERE id = %d", $c['id'] ) );
		}
		return null;
	}

	/** Writes a raw value the way WordPress would, and says whether it arrived unchanged. */
	private static function write( array $c, $value ) {
		global $wpdb;
		switch ( $c['t'] ) {
			case 'post':
				wp_update_post( array( 'ID' => $c['id'], $c['f'] => wp_slash( $value ) ) );
				break;
			case 'meta':
				update_metadata_by_mid( 'post', $c['id'], maybe_unserialize( $value ) );
				break;
			case 'option':
				update_option( $c['id'], maybe_unserialize( $value ) );
				break;
			case 'offer':
				$wpdb->update( $wpdb->prefix . 'mpx_offers', array( 'settings' => $value ), array( 'id' => $c['id'] ) );
				break;
		}
		return self::read( $c ) === $value;
	}

	/**
	 * @param string[] $keys The places to change, as preview() names them.
	 */
	public static function run( $old, $new, array $keys ) {
		global $wpdb;
		$ok = self::check( $old, $new );
		if ( is_wp_error( $ok ) ) {
			return $ok;
		}
		$offered = array_column( self::preview( $old, $new )['change'], 'title', 'key' );
		$keys    = array_values( array_intersect( array_unique( $keys ), array_keys( $offered ) ) );
		if ( ! $keys ) {
			return new WP_Error( 'uml_none', 'Nothing was picked.', array( 'status' => 400 ) );
		}
		$wpdb->insert(
			UML_Index::log(),
			array( 'old_id' => $old, 'new_id' => $new, 'user_id' => get_current_user_id(), 'made_at' => current_time( 'mysql', true ), 'changes' => '[]' )
		);
		$log = (int) $wpdb->insert_id;
		if ( ! $log ) {
			return new WP_Error( 'uml_log', 'The undo record could not be saved, so nothing was changed.', array( 'status' => 500 ) );
		}
		$done  = array();
		$bad   = array();
		$count = 0;
		foreach ( $keys as $key ) {
			$fine = true;
			foreach ( self::diff( $key, $old, $new ) as $c ) {
				// The way back is saved before the change is made.
				$done[] = $c;
				$json   = wp_json_encode( $done );
				if ( ! $json || false === $wpdb->update( UML_Index::log(), array( 'changes' => $json ), array( 'id' => $log ) ) ) {
					array_pop( $done );
					$fine = false;
					break;
				}
				if ( ! self::write( $c, $c['b'] ) ) {
					$fine = false;
					// Keep what is really there now, so the undo still recognizes it.
					$done[ count( $done ) - 1 ]['b'] = (string) self::read( $c );
					$wpdb->update( UML_Index::log(), array( 'changes' => wp_json_encode( $done ) ), array( 'id' => $log ) );
				}
			}
			if ( $fine ) {
				++$count;
			} else {
				$bad[] = $offered[ $key ];
			}
		}
		self::after( $done, $old );
		return array( 'log' => $log, 'changed' => $count, 'trouble' => $bad );
	}

	public static function undo( $log ) {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . UML_Index::log() . ' WHERE id = %d AND undone_at IS NULL', $log ) );
		if ( ! $row ) {
			return new WP_Error( 'uml_gone', 'This was already undone.', array( 'status' => 404 ) );
		}
		$changes = (array) json_decode( $row->changes, true );
		$back    = 0;
		$left    = array();
		foreach ( array_reverse( $changes ) as $c ) {
			$now = self::read( $c );
			if ( $now === $c['a'] ) {
				++$back;
			} elseif ( $now === $c['b'] && self::write( $c, $c['a'] ) ) {
				++$back;
			} else {
				// Edited since: swap just the file back, and leave the edits alone.
				$key = 'meta' === $c['t'] ? UML_Index::key_for( $c['f'] ) : ( 'option' === $c['t'] ? $c['id'] : '' );
				$fix = null === $now ? null : ( 'post' === $c['t'] ? self::swap_content( $now, (int) $row->new_id, (int) $row->old_id ) : UML_Refs::swap_stored( $now, (int) $row->new_id, (int) $row->old_id, $key ) );
				if ( null !== $fix && $fix !== $now && self::write( $c, $fix ) ) {
					++$back;
				} else {
					$left[] = 'post' === $c['t'] ? get_the_title( $c['id'] ) : ( 'meta' === $c['t'] ? $c['f'] : (string) $c['id'] );
				}
			}
		}
		if ( ! $left ) {
			$wpdb->update( UML_Index::log(), array( 'undone_at' => current_time( 'mysql', true ) ), array( 'id' => $log ) );
		}
		self::after( $changes, (int) $row->new_id );
		return array( 'back' => $back, 'left' => array_values( array_unique( $left ) ) );
	}

	/** Refreshes the index and drops cached pages that still show the other file. */
	private static function after( array $changes, $file ) {
		global $wpdb;
		$posts = array();
		$wide  = false;
		foreach ( $changes as $c ) {
			if ( 'post' === $c['t'] ) {
				$posts[ (int) $c['id'] ] = true;
			} elseif ( 'meta' === $c['t'] ) {
				$m = get_metadata_by_mid( 'post', $c['id'] );
				if ( $m ) {
					$posts[ (int) $m->post_id ] = true;
				}
			} else {
				$wide = true;
			}
		}
		foreach ( array_keys( $posts ) as $id ) {
			clean_post_cache( $id );
			UML_Index::touch_post( $id );
			if ( ! $wide && function_exists( 'wpfc_clear_post_cache_by_id' ) ) {
				wpfc_clear_post_cache_by_id( $id );
			}
		}
		if ( $wide ) {
			UML_Index::touch_extras();
			if ( function_exists( 'wpfc_clear_all_cache' ) ) {
				wpfc_clear_all_cache();
			}
		}
		// Short-lived caches that name the file, such as the home page's featured posts.
		$name = pathinfo( (string) get_attached_file( $file, true ), PATHINFO_FILENAME );
		if ( strlen( $name ) > 3 ) {
			foreach ( $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_%' AND option_name NOT LIKE '\\_transient\\_timeout\\_%' AND option_value LIKE %s", '%' . $wpdb->esc_like( $name ) . '%' ) ) as $t ) {
				delete_transient( substr( $t, 11 ) );
			}
		}
		UML_Index::flush();
		UML_Report::reset();
	}
}
