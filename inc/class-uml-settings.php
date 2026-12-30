<?php
/**
 * The plugin's settings. They live on WordPress's own Settings > Media page.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class UML_Settings {

	const OPTION = 'uml_settings';

	public static function register() {
		add_action( 'admin_init', array( __CLASS__, 'fields' ) );
	}

	public static function defaults() {
		return array(
			'badges'  => 1,
			'nightly' => 1,
			// Fields that old plugins and conversions left behind. * stands for anything.
			'old'     => "panels_data\n_panels_data_preview\n_tt_video_backup\n_mpx_tt_*_backup\n_mepr_*\n_rpt_*\n_fv_player_*\n_webdados_*\ncp_modal_data\nhtml_data\ndesign\npanel_bg_image*\nenclosure\nfile_path\nfile_link",
			// Other addresses this site has had. A file address on any of them counts as this site's file.
			'hosts'   => "tangotopics.com\nwww.tangotopics.com",
		);
	}

	public static function all() {
		return wp_parse_args( (array) get_option( self::OPTION, array() ), self::defaults() );
	}

	public static function get( $key ) {
		$all = self::all();
		return $all[ $key ] ?? null;
	}

	/** One value per line, trimmed. */
	public static function lines( $key ) {
		return array_values( array_filter( array_map( 'trim', preg_split( '/\R/', (string) self::get( $key ) ) ), 'strlen' ) );
	}

	public static function clean( $in ) {
		$in    = (array) $in;
		$hosts = array();
		foreach ( preg_split( '/\R/', (string) ( $in['hosts'] ?? '' ) ) as $h ) {
			$h = strtolower( trim( preg_replace( '#^(https?:)?//#i', '', trim( $h ) ), " /\t" ) );
			if ( preg_match( '/^[a-z0-9.-]+(:\d+)?$/', $h ) ) {
				$hosts[] = $h;
			}
		}
		$old = array();
		foreach ( preg_split( '/\R/', (string) ( $in['old'] ?? '' ) ) as $k ) {
			$k = trim( $k );
			if ( '' !== $k && '*' !== $k ) {
				$old[] = sanitize_text_field( $k );
			}
		}
		return array(
			'badges'  => empty( $in['badges'] ) ? 0 : 1,
			'nightly' => empty( $in['nightly'] ) ? 0 : 1,
			'old'     => implode( "\n", array_unique( $old ) ),
			'hosts'   => implode( "\n", array_unique( $hosts ) ),
		);
	}

	/** Is this custom field one of the old leftovers? */
	public static function is_old_field( $key ) {
		static $re = null;
		if ( null === $re ) {
			$parts = array();
			foreach ( self::lines( 'old' ) as $l ) {
				$parts[] = str_replace( '\*', '.*', preg_quote( $l, '/' ) );
			}
			$re = $parts ? '/^(' . implode( '|', $parts ) . ')$/' : '/^$/';
		}
		if ( defined( 'SITEORIGIN_PANELS_VERSION' ) && str_contains( $key, 'panels_data' ) ) {
			return false;
		}
		return 1 === preg_match( $re, $key );
	}

	public static function fields() {
		register_setting( 'media', self::OPTION, array( 'sanitize_callback' => array( __CLASS__, 'clean' ) ) );
		add_settings_section( 'uml', 'Useful Media Library', '__return_false', 'media' );
		$box = function ( $key, $label ) {
			return function () use ( $key, $label ) {
				printf(
					'<label><input type="checkbox" name="%1$s[%2$s]" value="1" %3$s> %4$s</label>',
					esc_attr( self::OPTION ),
					esc_attr( $key ),
					checked( (int) self::get( $key ), 1, false ),
					esc_html( $label )
				);
			};
		};
		$area = function ( $key, $help ) {
			return function () use ( $key, $help ) {
				printf(
					'<textarea id="uml_%2$s" name="%1$s[%2$s]" rows="6" class="regular-text code">%3$s</textarea><p class="description">%4$s</p>',
					esc_attr( self::OPTION ),
					esc_attr( $key ),
					esc_textarea( (string) self::get( $key ) ),
					esc_html( $help )
				);
			};
		};
		add_settings_field( 'uml_badges', 'Thumbnail grid', $box( 'badges', 'Show the badge, file name and who sees it on each thumbnail' ), 'media', 'uml' );
		add_settings_field( 'uml_nightly', 'Nightly check', $box( 'nightly', 'Check the whole site again every night' ), 'media', 'uml' );
		add_settings_field( 'uml_old', 'Old leftovers', $area( 'old', 'Custom fields that no page shows any more, one per line. Use * for anything. A file named only in these counts as an old leftover. Press Check again in the Media Library after a change.' ), 'media', 'uml', array( 'label_for' => 'uml_old' ) );
		add_settings_field( 'uml_hosts', 'Addresses of this site', $area( 'hosts', 'Other web addresses this site has, one per line. The current address always counts.' ), 'media', 'uml', array( 'label_for' => 'uml_hosts' ) );
	}
}
