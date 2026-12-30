<?php
/**
 * The addresses the Media Library's screens talk to. Admin only.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class UML_Rest {

	public static function register() {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
	}

	public static function routes() {
		$look   = static fn() => current_user_can( 'upload_files' );
		$change = static fn() => current_user_can( 'manage_options' );
		register_rest_route(
			'uml/v1',
			'/file/(?P<id>\d+)',
			array(
				'methods'             => 'GET',
				'permission_callback' => static fn( $r ) => current_user_can( 'upload_files' ) && current_user_can( 'edit_post', (int) $r['id'] ),
				'callback'            => static function ( $r ) {
					if ( 'attachment' !== get_post_type( (int) $r['id'] ) ) {
						return new WP_Error( 'uml_none', 'No such file.', array( 'status' => 404 ) );
					}
					return UML_Report::file( (int) $r['id'] );
				},
			)
		);
		register_rest_route(
			'uml/v1',
			'/check',
			array(
				'methods'             => 'POST',
				'permission_callback' => $look,
				'callback'            => static function ( $r ) {
					if ( $r['start'] ) {
						UML_Index::start();
					}
					return UML_Index::step();
				},
			)
		);
		register_rest_route(
			'uml/v1',
			'/replace',
			array(
				array(
					'methods'             => 'GET',
					'permission_callback' => $change,
					'callback'            => static fn( $r ) => UML_Replace::preview( (int) $r['old'], (int) $r['new'] ),
				),
				array(
					'methods'             => 'POST',
					'permission_callback' => $change,
					'callback'            => static fn( $r ) => UML_Replace::run( (int) $r['old'], (int) $r['new'], array_map( 'strval', (array) $r['places'] ) ),
				),
			)
		);
		register_rest_route(
			'uml/v1',
			'/undo/(?P<log>\d+)',
			array(
				'methods'             => 'POST',
				'permission_callback' => $change,
				'callback'            => static fn( $r ) => UML_Replace::undo( (int) $r['log'] ),
			)
		);
	}
}
