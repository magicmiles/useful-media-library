<?php
/**
 * wp uml check | file <id> | list <live|old|none|dup> | replace <old> <new> [--yes] | undo <log>
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class UML_Cli {

	/** Check the whole site. */
	public function check() {
		$t = microtime( true );
		UML_Index::start();
		do {
			$s = UML_Index::step();
		} while ( ! $s['finished'] );
		UML_Report::reset();
		$n = array();
		foreach ( array_keys( UML_Refs::files() ) as $id ) {
			$b                 = UML_Report::brief( $id );
			$n[ $b['status'] ] = ( $n[ $b['status'] ] ?? 0 ) + 1;
		}
		WP_CLI::log( wp_json_encode( $n + array( 'duplicates' => count( UML_Report::dup_ids() ) ) ) );
		WP_CLI::success( sprintf( '%d posts in %.1f seconds, %d MB.', $s['done'], microtime( true ) - $t, memory_get_peak_usage() / 1048576 ) );
	}

	/** Everything about one file. */
	public function file( $args ) {
		WP_CLI::log( wp_json_encode( UML_Report::file( (int) $args[0] ), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
	}

	/** Files by status. */
	public function list( $args ) {
		foreach ( (array) UML_Report::ids_for( $args[0] ?? '', $args[1] ?? '' ) as $id ) {
			WP_CLI::log( $id . "\t" . ( UML_Refs::files()[ $id ] ?? '' ) );
		}
	}

	/** Replace a file. Shows the plan; add --yes to do it. Needs --user. */
	public function replace( $args, $opts ) {
		$p = UML_Replace::preview( (int) $args[0], (int) $args[1] );
		if ( is_wp_error( $p ) ) {
			WP_CLI::error( $p );
		}
		WP_CLI::log( wp_json_encode( $p, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
		if ( ! empty( $opts['yes'] ) ) {
			WP_CLI::log( wp_json_encode( UML_Replace::run( (int) $args[0], (int) $args[1], array_column( $p['change'], 'key' ) ) ) );
		}
	}

	/** Undo a replacement. */
	public function undo( $args ) {
		WP_CLI::log( wp_json_encode( UML_Replace::undo( (int) $args[0] ) ) );
	}

	/**
	 * Double-checks "No use found" the slow way: looks for each file's name in
	 * every text column of every table. Prints whatever it finds, for a person to judge.
	 */
	public function verify() {
		global $wpdb;
		$names = array();
		foreach ( (array) UML_Report::ids_for( 'none', '' ) as $id ) {
			$n = pathinfo( UML_Refs::files()[ $id ] ?? '', PATHINFO_FILENAME );
			if ( strlen( $n ) > 4 ) {
				$names[ $id ] = $n;
			}
		}
		$found = array();
		$cols  = $wpdb->get_results( "SELECT table_name t, column_name c FROM information_schema.columns WHERE table_schema = DATABASE() AND data_type IN ('text','mediumtext','longtext','varchar') AND table_name LIKE '" . $wpdb->esc_like( $wpdb->prefix ) . "%' AND table_name NOT LIKE '%uml\\_%' AND table_name NOT LIKE '%shadow%' AND table_name NOT LIKE '%statistics%' AND table_name NOT LIKE '%404%' AND table_name NOT LIKE '%not\\_found'" );
		foreach ( $cols as $c ) {
			$sql = "SELECT `{$c->c}` v";
			if ( $wpdb->postmeta === $c->t ) {
				$sql .= ", CONCAT(p.post_type,' ',x.post_id,' ',x.meta_key) w FROM {$c->t} x JOIN {$wpdb->posts} p ON p.ID = x.post_id AND p.post_type NOT IN ('revision','attachment')";
			} elseif ( $wpdb->posts === $c->t ) {
				$sql .= ", CONCAT(post_type,' ',ID) w FROM {$c->t} WHERE post_type NOT IN ('revision','attachment')";
			} elseif ( $wpdb->options === $c->t ) {
				$sql .= ", option_name w FROM {$c->t} WHERE option_name NOT LIKE '%transient%'";
			} else {
				$sql .= ", '' w FROM `{$c->t}`";
			}
			foreach ( (array) $wpdb->get_results( $sql ) as $r ) {
				if ( strlen( (string) $r->v ) < 5 ) {
					continue;
				}
				foreach ( $names as $id => $n ) {
					if ( str_contains( $r->v, $n ) && preg_match( '~(?<![\w.-])' . preg_quote( $n, '~' ) . '(-\d+x\d+|-scaled)?\.[a-z0-9]{3,4}\b~i', $r->v, $m, PREG_OFFSET_CAPTURE ) ) {
						$at             = $m[0][1];
						$found[ $id ][] = "{$c->t}.{$c->c} {$r->w}: " . preg_replace( '/\s+/', ' ', substr( $r->v, max( 0, $at - 50 ), 90 + strlen( $n ) ) );
					}
				}
			}
			$wpdb->flush();
		}
		foreach ( $found as $id => $hits ) {
			WP_CLI::log( "#$id {$names[$id]} (" . count( $hits ) . ')' );
			foreach ( array_slice( $hits, 0, 3 ) as $h ) {
				WP_CLI::log( '   ' . $h );
			}
		}
		WP_CLI::success( count( $names ) . ' files looked for, ' . count( $found ) . ' names turned up somewhere.' );
	}
}
