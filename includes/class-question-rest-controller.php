<?php
/**
 * REST controller for the saw_question post type.
 *
 * @package NeraStrikeAWin
 */

defined( 'ABSPATH' ) || exit;

/**
 * Reads of the question bank are limited to users who can edit posts.
 *
 * The type is registered with show_in_rest for the block editor and
 * Polylang, but WP_REST_Posts_Controller lets anyone read published posts,
 * which would expose every question to anonymous visitors. Writes are
 * already guarded by the parent's capability checks.
 */
class Nera_SAW_Question_REST_Controller extends WP_REST_Posts_Controller {

	/**
	 * @param WP_REST_Request $request Full details about the request.
	 * @return true|WP_Error
	 */
	public function get_items_permissions_check( $request ) {
		if ( ! current_user_can( 'edit_posts' ) ) {
			return self::forbidden();
		}
		return parent::get_items_permissions_check( $request );
	}

	/**
	 * @param WP_REST_Request $request Full details about the request.
	 * @return bool|WP_Error
	 */
	public function get_item_permissions_check( $request ) {
		if ( ! current_user_can( 'edit_posts' ) ) {
			return self::forbidden();
		}
		return parent::get_item_permissions_check( $request );
	}

	/**
	 * @return WP_Error
	 */
	private static function forbidden() {
		return new WP_Error(
			'rest_forbidden',
			__( 'Sorry, you are not allowed to view questions.', 'nera-strikeawin' ),
			array( 'status' => rest_authorization_required_code() )
		);
	}
}
