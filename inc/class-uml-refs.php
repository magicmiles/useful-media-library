<?php
/**
 * Finds files in text and in saved settings, and swaps one file for another there.
 * Finding and swapping use the same patterns, so whatever is found can be swapped.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class UML_Refs {

	/** path under uploads (decoded) => array( attachment ID, size name or 'full' ) */
	private static $paths = null;

	/** attachment ID => path under uploads */
	private static $files = null;

	/** Setting names that hold a picture or file by its ID. */
	const ID_KEY = '/(^|_)(image|images|img|pic|pics|photo|photos|picture|pictures|icon|logo|banner|poster|thumb|thumbnail|cover|clip|splash|audio|mp3|pdf|pdfs|custom_logo)(_id)?$/';

	/** A file address: host (optional), then /wp-content/uploads/, then the path. Also with escaped slashes. */
	const URL = '~((?:https?:)?(?:\\\\*/){2}[^/\s"\'<>\\\\]+|(?<![\w.\\\\-]))(\\\\*/wp-content\\\\*/uploads\\\\*/)([^\s"\'<>?&#|\[\]{},;]+)~i';

	/** A MilesPress protected file address. */
	const PROTECTED = '~/mpx-file\\\\*/(\d+)\\\\*/~';

	public static function reset() {
		self::$paths = null;
		self::$files = null;
	}

	private static function load() {
		if ( null !== self::$paths ) {
			return;
		}
		global $wpdb;
		self::$paths = array();
		self::$files = array();
		$rows = $wpdb->get_results( "SELECT m.post_id, m.meta_key, m.meta_value FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id AND p.post_type = 'attachment' WHERE m.meta_key IN ('_wp_attached_file','_wp_attachment_metadata','_mpx_file') ORDER BY m.post_id" );
		$meta = array();
		foreach ( $rows as $r ) {
			$id = (int) $r->post_id;
			if ( '_wp_attachment_metadata' === $r->meta_key ) {
				$meta[ $id ] = $r->meta_value;
			} elseif ( '_wp_attached_file' === $r->meta_key || ! isset( self::$files[ $id ] ) ) {
				self::$files[ $id ] = ltrim( (string) $r->meta_value, '/' );
			}
		}
		// Main files first, so a size of one file never hides another file.
		foreach ( self::$files as $id => $path ) {
			if ( ! isset( self::$paths[ $path ] ) ) {
				self::$paths[ $path ] = array( $id, 'full' );
			}
		}
		foreach ( $meta as $id => $raw ) {
			$m = @unserialize( $raw, array( 'allowed_classes' => false ) ); // phpcs:ignore
			if ( ! is_array( $m ) || empty( self::$files[ $id ] ) ) {
				continue;
			}
			$dir = trailingslashit( dirname( self::$files[ $id ] ) );
			$dir = './' === $dir ? '' : $dir;
			$add = array();
			foreach ( (array) ( $m['sizes'] ?? array() ) as $name => $s ) {
				if ( ! empty( $s['file'] ) ) {
					$add[ $dir . $s['file'] ] = (string) $name;
				}
			}
			if ( ! empty( $m['original_image'] ) ) {
				$add[ $dir . $m['original_image'] ] = 'full';
			}
			foreach ( $add as $p => $name ) {
				if ( ! isset( self::$paths[ $p ] ) ) {
					self::$paths[ $p ] = array( $id, $name );
				}
			}
		}
	}

	/** Every attachment's path under uploads. */
	public static function files() {
		self::load();
		return self::$files;
	}

	public static function is_file_id( $id ) {
		self::load();
		return isset( self::$files[ (int) $id ] );
	}

	/** array( attachment ID, size ) for a path under uploads, or null. */
	public static function by_path( $path ) {
		self::load();
		$path = rawurldecode( preg_replace( '~\\\\+/~', '/', (string) $path ) );
		if ( isset( self::$paths[ $path ] ) ) {
			return self::$paths[ $path ];
		}
		// A size that is no longer registered: name-300x200.jpg.
		$base = preg_replace( '/-\d+x\d+(\.[a-z0-9]+)$/i', '$1', $path );
		if ( $base !== $path ) {
			foreach ( array( $base, preg_replace( '/(\.[a-z0-9]+)$/i', '-scaled$1', $base ) ) as $try ) {
				if ( isset( self::$paths[ $try ] ) ) {
					return array( self::$paths[ $try ][0], 'gone' );
				}
			}
		}
		return null;
	}

	/** Is this the address of this site? An empty host is a relative address. */
	public static function our_host( $host ) {
		static $ours = null;
		if ( null === $ours ) {
			$ours = array_map( 'strtolower', UML_Settings::lines( 'hosts' ) );
			foreach ( array( home_url(), site_url() ) as $u ) {
				$p      = wp_parse_url( $u );
				$ours[] = strtolower( ( $p['host'] ?? '' ) . ( isset( $p['port'] ) ? ':' . $p['port'] : '' ) );
			}
		}
		$host = strtolower( preg_replace( '~^(https?:)?[\\\\/]+~i', '', (string) $host ) );
		return '' === $host || in_array( $host, $ours, true );
	}

	/** Splits off closing characters that are not part of the file name. */
	private static function split_path( $path ) {
		$tail = '';
		while ( '' !== $path && null === self::by_path( $path ) && preg_match( '/[\\\\).:!*]$/', $path ) ) {
			$tail = substr( $path, -1 ) . $tail;
			$path = substr( $path, 0, -1 );
		}
		if ( null === self::by_path( $path ) && false !== strpos( $path, ')' ) ) {
			// url(...) followed by more text.
			$cut  = strpos( $path, ')' );
			$tail = substr( $path, $cut ) . $tail;
			$path = substr( $path, 0, $cut );
		}
		return array( $path, $tail );
	}

	/* ---------- Finding ---------- */

	/**
	 * The files a text points to.
	 *
	 * @param bool $json The text is JSON (Elementor and the like), so "id": numbers count too.
	 * @return array<int, true>
	 */
	public static function in_text( $s, $json = false ) {
		$s   = (string) $s;
		$ids = array();
		if ( '' === $s ) {
			return $ids;
		}
		if ( false !== stripos( $s, 'wp-content%2Fuploads' ) ) {
			$s .= ' ' . rawurldecode( $s );
		}
		if ( false !== stripos( $s, 'uploads' ) && preg_match_all( self::URL, $s, $m, PREG_SET_ORDER ) ) {
			foreach ( $m as $x ) {
				if ( ! self::our_host( $x[1] ) ) {
					continue;
				}
				list( $path ) = self::split_path( $x[3] );
				$hit = self::by_path( $path );
				if ( $hit ) {
					$ids[ $hit[0] ] = true;
				}
			}
		}
		if ( false !== strpos( $s, 'mpx-file' ) && preg_match_all( self::PROTECTED, $s, $m ) ) {
			foreach ( $m[1] as $id ) {
				$ids[ (int) $id ] = true;
			}
		}
		if ( preg_match_all( '/\bwp-image-(\d+)\b/', $s, $m ) ) {
			foreach ( $m[1] as $id ) {
				$ids[ (int) $id ] = true;
			}
		}
		if ( false !== strpos( $s, '<!-- wp:' ) && preg_match_all( self::BLOCK, $s, $m ) ) {
			foreach ( $m[0] as $block ) {
				if ( preg_match_all( '/"(?:id|mediaId)":"?(\d+)"?(?=[,}])/', $block, $n ) ) {
					foreach ( $n[1] as $id ) {
						$ids[ (int) $id ] = true;
					}
				}
				if ( preg_match_all( '/"ids":\[([\d,\s"]+)\]/', $block, $n ) ) {
					foreach ( $n[1] as $list ) {
						foreach ( wp_parse_id_list( str_replace( '"', '', $list ) ) as $id ) {
							$ids[ $id ] = true;
						}
					}
				}
			}
		}
		if ( preg_match_all( '/\[(?:gallery|playlist)\b[^\]]*?\b(?:ids|include)=["\']?([\d,\s]+)/', $s, $m ) ) {
			foreach ( $m[1] as $list ) {
				foreach ( wp_parse_id_list( $list ) as $id ) {
					$ids[ $id ] = true;
				}
			}
		}
		if ( $json && preg_match_all( '/"id":"?(\d+)"?(?=[,}])/', $s, $m ) ) {
			foreach ( $m[1] as $id ) {
				$ids[ (int) $id ] = true;
			}
		}
		foreach ( array_keys( $ids ) as $id ) {
			if ( ! self::is_file_id( $id ) ) {
				unset( $ids[ $id ] );
			}
		}
		return $ids;
	}

	/** Media blocks, which name their file by ID. */
	const BLOCK = '/<!-- wp:(?:core\/)?(?:image|file|audio|video|cover|media-text|gallery|pdf[a-z\/-]*)\s+\{.*?\}\s*\/?-->/s';

	/**
	 * The files a saved setting points to: text anywhere in it, plus IDs under picture-like names.
	 *
	 * @param mixed  $v    The setting, already unserialized or decoded.
	 * @param bool   $pic  Inside a picture-like setting.
	 * @return array<int, true>
	 */
	public static function in_data( $v, $key = '', $pic = false ) {
		if ( is_string( $v ) && ! ctype_digit( $v ) ) {
			return self::in_text( $v, false );
		}
		if ( is_int( $v ) || is_string( $v ) ) {
			return $pic && (int) $v > 0 && self::is_file_id( $v ) && ( is_int( $key ) || 'id' === $key || preg_match( self::ID_KEY, (string) $key ) ) ? array( (int) $v => true ) : array();
		}
		$ids = array();
		if ( is_array( $v ) ) {
			// MilesPress product files: { source: server, ref: 123 }.
			if ( isset( $v['ref'], $v['source'] ) && 'server' === $v['source'] && self::is_file_id( $v['ref'] ) ) {
				$ids[ (int) $v['ref'] ] = true;
			}
			foreach ( $v as $k => $x ) {
				$ids += self::in_data( $x, $k, self::pic_key( $k, $pic, $v ) );
			}
		}
		return $ids;
	}

	/** Do numbers under this name mean files? Lists inside a picture-like setting carry on. */
	private static function pic_key( $k, $pic, array $row ) {
		if ( is_int( $k ) ) {
			return $pic;
		}
		if ( preg_match( self::ID_KEY, $k ) ) {
			return true;
		}
		if ( in_array( $k, array( 'rows', 'page_rows' ), true ) ) {
			return true; // Email and offer page rows: { kind: banner, id: 123 }.
		}
		return $pic && ( 'id' === $k || 'items' === $k || is_array( $row[ $k ] ) );
	}

	/** Unserializes or decodes a stored value. Returns array( value, form ) with form raw, php or json. */
	public static function open( $raw ) {
		$raw = (string) $raw;
		if ( is_serialized( $raw ) ) {
			if ( preg_match( '/(^|[;{])[OC]:\d+:"/', $raw ) ) {
				return array( $raw, 'object' );
			}
			$v = @unserialize( $raw, array( 'allowed_classes' => false ) ); // phpcs:ignore
			if ( false !== $v || 'b:0;' === $raw ) {
				return array( $v, 'php' );
			}
		}
		$c = ltrim( $raw );
		if ( '' !== $c && ( '{' === $c[0] || '[' === $c[0] ) ) {
			$v = json_decode( $raw, true );
			if ( is_array( $v ) ) {
				return array( $v, 'json' );
			}
		}
		return array( $raw, 'raw' );
	}

	/** The files in a stored value, whatever its form. */
	public static function in_stored( $raw, $key = '' ) {
		list( $v, $form ) = self::open( $raw );
		if ( 'raw' === $form || 'object' === $form ) {
			if ( ctype_digit( (string) $v ) ) {
				return preg_match( self::ID_KEY, $key ) && self::is_file_id( $v ) ? array( (int) $v => true ) : array();
			}
			return self::in_text( $v );
		}
		if ( 'json' === $form && '_elementor_data' === $key ) {
			return self::in_text( $raw, true );
		}
		return self::in_data( $v, $key, (bool) preg_match( self::ID_KEY, $key ) );
	}

	/* ---------- Swapping ---------- */

	/** The new file's path for a size of the old one. */
	public static function path_for( $id, $size ) {
		self::load();
		$full = self::$files[ $id ] ?? '';
		if ( 'full' === $size || '' === $full ) {
			return $full;
		}
		$m = wp_get_attachment_metadata( $id, true );
		if ( ! empty( $m['sizes'][ $size ]['file'] ) ) {
			$dir = dirname( $full );
			return ( '.' === $dir ? '' : $dir . '/' ) . $m['sizes'][ $size ]['file'];
		}
		return $full;
	}

	public static function swap_text( $s, $old, $new, $json = false ) {
		$s   = (string) $s;
		$old = (int) $old;
		$new = (int) $new;
		$s   = preg_replace_callback(
			self::URL,
			function ( $x ) use ( $old, $new ) {
				if ( ! self::our_host( $x[1] ) ) {
					return $x[0];
				}
				list( $path, $tail ) = self::split_path( $x[3] );
				$hit = self::by_path( $path );
				if ( ! $hit || $hit[0] !== $old ) {
					return $x[0];
				}
				$to = self::path_for( $new, $hit[1] );
				// Keep the way slashes are written, and encode names the way the old one was.
				preg_match( '~uploads(\\\\*/)$~i', $x[2], $sep );
				$to = implode( '/', array_map( 'rawurlencode', explode( '/', $to ) ) );
				return $x[1] . $x[2] . str_replace( '/', $sep[1], $to ) . $tail;
			},
			$s
		);
		$s = preg_replace( '/\bwp-image-' . $old . '\b/', 'wp-image-' . $new, $s );
		$s = preg_replace_callback(
			self::BLOCK,
			function ( $m ) use ( $old, $new ) {
				$b = preg_replace( '/("(?:id|mediaId)":"?)' . $old . '("?)(?=[,}])/', '${1}' . $new . '${2}', $m[0] );
				return preg_replace_callback(
					'/("ids":\[)([^\]]*)(\])/',
					static fn( $n ) => $n[1] . preg_replace( '/\b' . $old . '\b/', (string) $new, $n[2] ) . $n[3],
					$b
				);
			},
			$s
		);
		$s = preg_replace_callback(
			'/(\[(?:gallery|playlist)\b[^\]]*?\b(?:ids|include)=["\']?)([\d,\s]+)/',
			static fn( $m ) => $m[1] . preg_replace( '/\b' . $old . '\b/', (string) $new, $m[2] ),
			$s
		);
		if ( $json ) {
			$s = preg_replace( '/("id":"?)' . $old . '("?)(?=[,}])/', '${1}' . $new . '${2}', $s );
		}
		return $s;
	}

	public static function swap_data( $v, $old, $new, $key = '', $pic = false ) {
		if ( is_string( $v ) && ! ctype_digit( $v ) ) {
			return self::swap_text( $v, $old, $new );
		}
		if ( is_int( $v ) || is_string( $v ) ) {
			if ( (int) $v === (int) $old && self::in_data( $v, $key, $pic ) ) {
				return is_int( $v ) ? (int) $new : (string) $new;
			}
			return $v;
		}
		if ( is_array( $v ) ) {
			$server = isset( $v['ref'], $v['source'] ) && 'server' === $v['source'] && (int) $v['ref'] === (int) $old;
			foreach ( $v as $k => $x ) {
				$v[ $k ] = self::swap_data( $x, $old, $new, $k, self::pic_key( $k, $pic, $v ) );
			}
			if ( $server ) {
				$v['ref'] = is_int( $v['ref'] ) ? (int) $new : (string) $new;
			}
		}
		return $v;
	}

	/** Swaps in a stored value and gives it back in the same form. */
	public static function swap_stored( $raw, $old, $new, $key = '' ) {
		list( $v, $form ) = self::open( $raw );
		if ( 'object' === $form ) {
			return $raw; // Never rewrite stored objects.
		}
		if ( 'raw' === $form ) {
			if ( ctype_digit( (string) $v ) ) {
				return (int) $v === (int) $old && self::in_stored( $raw, $key ) ? (string) $new : $raw;
			}
			return self::swap_text( $raw, $old, $new );
		}
		if ( 'json' === $form && '_elementor_data' === $key ) {
			return self::swap_text( $raw, $old, $new, true );
		}
		$w = self::swap_data( $v, $old, $new, $key, (bool) preg_match( self::ID_KEY, $key ) );
		if ( $w === $v ) {
			return $raw;
		}
		return 'php' === $form ? serialize( $w ) : (string) wp_json_encode( $w ); // phpcs:ignore
	}
}
