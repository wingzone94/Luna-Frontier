<?php
declare(strict_types=1);

namespace LuminousCore\Engine;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( __NAMESPACE__ . '\\SpotlightRest', false ) ) {
/** Editorial term IDs, including unpublished collections, are editor-only. */
final class SpotlightRest extends \WP_REST_Terms_Controller {
	public function get_items_permissions_check( $request ) {
		if ( ! current_user_can( 'manage_categories' ) ) {
			return new \WP_Error(
				'rest_forbidden',
				__( 'この特集情報へアクセスする権限がありません。', 'luminous-core-engine' ),
				array( 'status' => rest_authorization_required_code() )
			);
		}
		return parent::get_items_permissions_check( $request );
	}

	public function get_item_permissions_check( $request ) {
		if ( ! current_user_can( 'manage_categories' ) ) {
			return new \WP_Error(
				'rest_forbidden',
				__( 'この特集情報へアクセスする権限がありません。', 'luminous-core-engine' ),
				array( 'status' => rest_authorization_required_code() )
			);
		}
		return parent::get_item_permissions_check( $request );
	}
}
}
