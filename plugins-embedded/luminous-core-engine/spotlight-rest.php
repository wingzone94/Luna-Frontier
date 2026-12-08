<?php
declare(strict_types=1);

namespace LuminousCore\Engine;

defined( 'ABSPATH' ) || exit;

/** Editorial term IDs, including unpublished collections, are editor-only. */
final class SpotlightRest extends \WP_REST_Terms_Controller {
	public function get_items_permissions_check( $request ) {
		return current_user_can( 'manage_categories' ) && parent::get_items_permissions_check( $request );
	}

	public function get_item_permissions_check( $request ) {
		return current_user_can( 'manage_categories' ) && parent::get_item_permissions_check( $request );
	}
}
