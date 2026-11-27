<?php
/**
 * CSV export of members, and the empty import template. UTF-8 with a BOM so Excel opens it
 * correctly; column titles are the field labels, which the import recognises again.
 * Sensitive fields are left out unless asked for, and every export is logged.
 *
 * @package UaipSimpleMembership
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Member export.
 */
final class Uaip_Sm_Exporter {

	/**
	 * Fields that can be exported, in field order.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function fields() {
		return array_values(
			array_filter(
				Uaip_Sm_Fields::all(),
				static function ( $f ) {
					return 'heading' !== $f['type'];
				}
			)
		);
	}

	/**
	 * Default export columns: everything that is not sensitive.
	 *
	 * @return string[]
	 */
	public static function default_keys() {
		$keys = array();
		foreach ( self::fields() as $field ) {
			if ( empty( $field['sensitive'] ) ) {
				$keys[] = $field['key'];
			}
		}
		return $keys;
	}

	/**
	 * Sends a CSV download and ends the request.
	 *
	 * @param array<string,mixed> $args keys (field keys), status, type, ids, template (headers
	 *                                  only, every field).
	 */
	public static function download( $args ) {
		$template = ! empty( $args['template'] );
		$wanted   = $template ? wp_list_pluck( self::fields(), 'key' ) : ( isset( $args['keys'] ) ? (array) $args['keys'] : self::default_keys() );
		$fields   = array();
		foreach ( self::fields() as $field ) {
			if ( in_array( $field['key'], $wanted, true ) ) {
				$fields[] = $field;
			}
		}
		if ( array() === $fields ) {
			wp_die( esc_html__( 'Choose at least one column to export.', 'uaip-simple-membership' ) );
		}

		$name = $template ? 'members-import-template.csv' : 'members-' . current_time( 'Y-m-d' ) . '.csv';
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $name . '"' );
		header( 'X-Content-Type-Options: nosniff' );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- streaming the download.
		$out = fopen( 'php://output', 'w' );
		fwrite( $out, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		$headers = array_map( array( 'Uaip_Sm_Fields', 'label' ), $fields );
		$company = Uaip_Sm_Types::has_company();
		if ( $company ) {
			// Staff logins name their company, so the file can be imported again.
			$headers[] = __( 'Company membership ID', 'uaip-simple-membership' );
		}
		fputcsv( $out, array_map( array( 'Uaip_Sm_Csv', 'safe_cell' ), $headers ), ',', '"', '' );

		$count = 0;
		if ( ! $template ) {
			$page = 1;
			do {
				$result = Uaip_Sm_Members::query(
					array(
						'status'   => isset( $args['status'] ) ? (string) $args['status'] : '',
						'type'     => isset( $args['type'] ) ? (string) $args['type'] : '',
						'ids'      => isset( $args['ids'] ) ? (array) $args['ids'] : array(),
						'orderby'  => 'member_no',
						'per_page' => 500,
						'page'     => $page,
					)
				);
				foreach ( $result['items'] as $member ) {
					$row = array();
					foreach ( $fields as $field ) {
						$value = Uaip_Sm_Members::value( $member, $field['key'] );
						if ( 'type' === $field['key'] ) {
							$value = Uaip_Sm_Types::label( $value );
						}
						$row[] = Uaip_Sm_Csv::safe_cell( $value );
					}
					if ( $company ) {
						$parent = $member['parent_id'] ? Uaip_Sm_Members::parent_of( $member ) : null;
						$row[]  = $parent ? Uaip_Sm_Csv::safe_cell( (string) $parent['member_no'] ) : '';
					}
					fputcsv( $out, $row, ',', '"', '' );
					++$count;
				}
				++$page;
			} while ( count( $result['items'] ) === 500 );

			$sensitive = array();
			foreach ( $fields as $field ) {
				if ( ! empty( $field['sensitive'] ) ) {
					$sensitive[] = $field['key'];
				}
			}
			Uaip_Sm_Log::add(
				'members_exported',
				0,
				array(
					'count'     => $count,
					'fields'    => wp_list_pluck( $fields, 'key' ),
					'sensitive' => $sensitive,
				)
			);
		}
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		exit;
	}
}
