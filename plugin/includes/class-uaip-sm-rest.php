<?php
/**
 * REST routes for the admin screens (namespace uaip-simple-membership/v1). JSON bodies only,
 * so firewalls that inspect form parameters leave them alone.
 *
 * @package UaipSimpleMembership
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers the REST routes.
 */
final class Uaip_Sm_Rest {

	const NS = 'uaip-simple-membership/v1';

	/**
	 * Registers hooks.
	 */
	public function register_hooks() {
		add_action( 'rest_api_init', array( $this, 'routes' ) );
	}

	/**
	 * Route definitions.
	 */
	public function routes() {
		$this->import_route();
		register_rest_route(
			self::NS,
			'/fields',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_fields' ),
					'permission_callback' => array( $this, 'can_manage' ),
				),
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'save_fields' ),
					'permission_callback' => array( $this, 'can_manage' ),
					'args'                => array(
						'fields' => array(
							'type'     => 'array',
							'required' => true,
						),
					),
				),
			)
		);
	}

	/**
	 * Registers the import route (called from routes()).
	 */
	private function import_route() {
		register_rest_route(
			self::NS,
			'/import/(?P<token>[A-Za-z0-9]{24})/batch',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'import_batch' ),
				'permission_callback' => array( $this, 'can_manage' ),
				'args'                => array(
					'mode' => array(
						'type'     => 'string',
						'enum'     => array( 'check', 'run' ),
						'required' => true,
					),
				),
			)
		);
	}

	/**
	 * POST /import/{token}/batch with {"mode": "check"|"run"}: processes the next rows.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function import_batch( $request ) {
		$result = Uaip_Sm_Importer::batch( (string) $request['token'], (string) $request->get_param( 'mode' ) );
		if ( is_wp_error( $result ) ) {
			$result->add_data( array( 'status' => 400 ) );
			return $result;
		}
		return rest_ensure_response( $result );
	}

	/**
	 * Only membership admins.
	 *
	 * @return bool
	 */
	public function can_manage() {
		return current_user_can( Uaip_Sm_Install::CAP_MANAGE );
	}

	/**
	 * Field list plus how many members hold a value for each.
	 *
	 * @return array<string,mixed>
	 */
	public static function fields_payload() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- live counts from our own table.
		$rows   = $wpdb->get_results( $wpdb->prepare( 'SELECT field_key, COUNT(*) AS n FROM %i GROUP BY field_key', Uaip_Sm_Install::table( 'values' ) ), ARRAY_A );
		$counts = array();
		foreach ( (array) $rows as $row ) {
			$counts[ (string) $row['field_key'] ] = (int) $row['n'];
		}
		// Core fields kept in columns have a value for every member.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- live count from our own table.
		$total = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', Uaip_Sm_Install::table( 'members' ) ) );
		foreach ( Uaip_Sm_Fields::COLUMN_KEYS as $key ) {
			$counts[ $key ] = $total;
		}
		$fields = array();
		foreach ( Uaip_Sm_Fields::all() as $field ) {
			$field['display_label'] = Uaip_Sm_Fields::label( $field );
			$fields[]               = $field;
		}
		return array(
			'fields' => $fields,
			'counts' => (object) $counts,
		);
	}

	/**
	 * GET /fields.
	 *
	 * @return WP_REST_Response
	 */
	public function get_fields() {
		return rest_ensure_response( self::fields_payload() );
	}

	/**
	 * POST /fields with {"fields": [...]}.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function save_fields( $request ) {
		$result = Uaip_Sm_Fields::save( (array) $request->get_param( 'fields' ) );
		if ( is_wp_error( $result ) ) {
			$result->add_data( array_merge( (array) $result->get_error_data(), array( 'status' => 400 ) ) );
			return $result;
		}
		return rest_ensure_response( self::fields_payload() );
	}
}
