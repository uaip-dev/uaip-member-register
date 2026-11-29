<?php
/**
 * WordPress privacy tools (Tools → Export / Erase Personal Data) for member records, and
 * suggested text for the privacy policy.
 *
 * @package UaipMemberRegister
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Personal data exporter, eraser and policy text.
 */
final class Uaip_Sm_Privacy {

	/**
	 * Registers hooks.
	 */
	public static function register_hooks() {
		add_filter( 'wp_privacy_personal_data_exporters', array( __CLASS__, 'exporters' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'erasers' ) );
		add_action( 'admin_init', array( __CLASS__, 'policy_text' ) );
	}

	/**
	 * The member record of an email address: through its WordPress account, or the email
	 * field of a record without one.
	 *
	 * @param string $email Email address.
	 * @return array<string,mixed>|null
	 */
	private static function find( $email ) {
		$user = get_user_by( 'email', $email );
		if ( $user ) {
			$member = Uaip_Sm_Members::find_by_user( $user->ID );
			if ( $member ) {
				return $member;
			}
		}
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- live lookup in our own table.
		$id = $wpdb->get_var( $wpdb->prepare( 'SELECT member_id FROM %i WHERE field_key = %s AND lookup = %s LIMIT 1', Uaip_Sm_Install::table( 'values' ), 'email', strtolower( trim( $email ) ) ) );
		return $id ? Uaip_Sm_Members::get( (int) $id ) : null;
	}

	/**
	 * Registers the exporter.
	 *
	 * @param array<string,mixed> $exporters Exporters.
	 * @return array<string,mixed>
	 */
	public static function exporters( $exporters ) {
		$exporters['uaip-member-register'] = array(
			'exporter_friendly_name' => __( 'Membership record', 'uaip-member-register' ),
			'callback'               => array( __CLASS__, 'export' ),
		);
		return $exporters;
	}

	/**
	 * Registers the eraser.
	 *
	 * @param array<string,mixed> $erasers Erasers.
	 * @return array<string,mixed>
	 */
	public static function erasers( $erasers ) {
		$erasers['uaip-member-register'] = array(
			'eraser_friendly_name' => __( 'Membership record', 'uaip-member-register' ),
			'callback'             => array( __CLASS__, 'erase' ),
		);
		return $erasers;
	}

	/**
	 * Exports the member's fields (the person's own data, sensitive ones included), their
	 * certificates (titles and dates, not the files) and the activity log.
	 *
	 * @param string $email Email address.
	 * @return array{data:array<int,array<string,mixed>>,done:bool}
	 */
	public static function export( $email ) {
		$member = self::find( (string) $email );
		if ( ! $member ) {
			return array(
				'data' => array(),
				'done' => true,
			);
		}
		$data = array();
		foreach ( Uaip_Sm_Fields::all() as $field ) {
			if ( 'heading' === $field['type'] ) {
				continue;
			}
			$value = Uaip_Sm_Members::value( $member, $field['key'] );
			if ( '' !== $value ) {
				$data[] = array(
					'name'  => Uaip_Sm_Fields::label( $field ),
					'value' => Uaip_Sm_Fields::display( $field, $value, false ),
				);
			}
		}
		$items = array(
			array(
				'group_id'    => 'uaip-sm-member',
				'group_label' => __( 'Membership record', 'uaip-member-register' ),
				'item_id'     => 'uaip-sm-member-' . (int) $member['id'],
				'data'        => $data,
			),
		);
		foreach ( Uaip_Sm_Files::for_member( (int) $member['id'] ) as $file ) {
			$items[] = array(
				'group_id'    => 'uaip-sm-certificates',
				'group_label' => __( 'Certificates', 'uaip-member-register' ),
				'item_id'     => 'uaip-sm-file-' . (int) $file['id'],
				'data'        => array(
					array(
						'name'  => __( 'Title', 'uaip-member-register' ),
						'value' => $file['title'],
					),
					array(
						'name'  => __( 'Certificate no.', 'uaip-member-register' ),
						'value' => $file['cert_no'],
					),
					array(
						'name'  => __( 'Issued', 'uaip-member-register' ),
						'value' => (string) $file['issued_on'],
					),
					array(
						'name'  => __( 'Valid until', 'uaip-member-register' ),
						'value' => (string) $file['expires_on'],
					),
				),
			);
		}
		foreach ( Uaip_Sm_Log::for_member( (int) $member['id'], 200 ) as $entry ) {
			$items[] = array(
				'group_id'    => 'uaip-sm-activity',
				'group_label' => __( 'Membership activity', 'uaip-member-register' ),
				'item_id'     => 'uaip-sm-log-' . (int) $entry['id'],
				'data'        => array(
					array(
						'name'  => __( 'Date', 'uaip-member-register' ),
						'value' => get_date_from_gmt( $entry['created_at'] ),
					),
					array(
						'name'  => __( 'Activity', 'uaip-member-register' ),
						'value' => Uaip_Sm_Log::describe( $entry ),
					),
				),
			);
		}
		return array(
			'data' => $items,
			'done' => true,
		);
	}

	/**
	 * Erases the member record: field values, certificate files and the record itself. The
	 * activity log keeps only "member deleted" entries without personal details. The
	 * WordPress account is handled by WordPress itself.
	 *
	 * @param string $email Email address.
	 * @return array{items_removed:bool,items_retained:bool,messages:string[],done:bool}
	 */
	public static function erase( $email ) {
		$member = self::find( (string) $email );
		if ( ! $member ) {
			return array(
				'items_removed'  => false,
				'items_retained' => false,
				'messages'       => array(),
				'done'           => true,
			);
		}
		$messages = array();
		$retained = false;
		if ( 'company' === Uaip_Sm_Members::role_of( $member ) && array() !== Uaip_Sm_Members::staff_of( (int) $member['id'] ) ) {
			$retained   = true;
			$messages[] = __( 'This email belongs to a company membership with staff logins. Delete the company from Membership → Members if it should go.', 'uaip-member-register' );
		} else {
			Uaip_Sm_Members::delete( (int) $member['id'], false );
			global $wpdb;
			// Keep the audit trail of what happened, without names or values.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- our own table.
			$wpdb->query( $wpdb->prepare( "UPDATE %i SET details = '{}' WHERE member_id = %d", Uaip_Sm_Install::table( 'log' ), (int) $member['id'] ) );
			$messages[] = __( 'The membership record, its field values and certificate files were deleted.', 'uaip-member-register' );
		}
		return array(
			'items_removed'  => ! $retained,
			'items_retained' => $retained,
			'messages'       => $messages,
			'done'           => true,
		);
	}

	/**
	 * Suggested privacy policy text (Settings → Privacy).
	 */
	public static function policy_text() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		$text  = '<p>' . esc_html__( 'Suggested text:', 'uaip-member-register' ) . ' ';
		$text .= esc_html__( 'We keep a register of our members with the details listed in our membership form, such as your name, membership number, contact details, identity number, membership status and validity, fees and certificates. We use them to run the membership: to confirm your status, issue certificates and remind you to renew.', 'uaip-member-register' ) . '</p>';
		$text .= '<p>' . esc_html__( 'You can log in to the member portal to see your details and download your certificates. Membership staff can see and change the register; every change, export and certificate download is recorded in an activity log together with the IP address it came from. Identity numbers are shown masked except to membership staff.', 'uaip-member-register' ) . '</p>';
		$text .= '<p>' . esc_html__( 'We send emails about your membership (login details, renewal reminders, certificates). The plugin that runs the register does not send your data to any other service.', 'uaip-member-register' ) . '</p>';
		wp_add_privacy_policy_content( __( 'UAIP Member Register', 'uaip-member-register' ), wp_kses_post( $text ) );
	}
}
