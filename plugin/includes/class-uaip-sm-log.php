<?php
/**
 * Audit log: who created, changed or deleted what, and when. Details are stored as JSON;
 * callers mask sensitive values before they get here.
 *
 * @package UaipSimpleMembership
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Writes and reads the audit log.
 */
final class Uaip_Sm_Log {

	/**
	 * Adds an entry.
	 *
	 * @param string              $action    Short action name, e.g. member_updated.
	 * @param int                 $member_id Member record, 0 for site-wide actions.
	 * @param array<string,mixed> $details   Extra data (JSON-encoded).
	 */
	public static function add( $action, $member_id = 0, $details = array() ) {
		global $wpdb;
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- our own table.
		$wpdb->insert(
			Uaip_Sm_Install::table( 'log' ),
			array(
				'actor_id'   => get_current_user_id(),
				'member_id'  => (int) $member_id,
				'action'     => substr( sanitize_key( $action ), 0, 64 ),
				'details'    => (string) wp_json_encode( $details ),
				'ip'         => filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '',
				'created_at' => current_time( 'mysql', true ),
			)
		);
	}

	/**
	 * Latest entries for a member, newest first.
	 *
	 * @param int $member_id Member record.
	 * @param int $limit     Maximum entries.
	 * @return array<int,array<string,mixed>>
	 */
	public static function for_member( $member_id, $limit = 20 ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- live log from our own table.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE member_id = %d ORDER BY id DESC LIMIT %d',
				Uaip_Sm_Install::table( 'log' ),
				(int) $member_id,
				(int) $limit
			),
			ARRAY_A
		);
		foreach ( (array) $rows as $i => $row ) {
			$decoded               = json_decode( (string) $row['details'], true );
			$rows[ $i ]['details'] = is_array( $decoded ) ? $decoded : array();
		}
		return (array) $rows;
	}

	/**
	 * A one-line description of an entry for the admin screens.
	 *
	 * @param array<string,mixed> $entry Log entry from for_member().
	 * @return string Plain text.
	 */
	public static function describe( $entry ) {
		$d    = (array) $entry['details'];
		$text = self::describe_action( $entry['action'], $d );
		if ( isset( $d['via'] ) && 'import' === $d['via'] ) {
			/* translators: %s: description of a change. */
			$text = sprintf( __( '%s (CSV import)', 'uaip-simple-membership' ), $text );
		}
		return $text;
	}

	/**
	 * Description of one action.
	 *
	 * @param string              $action Action name.
	 * @param array<string,mixed> $d      Details.
	 * @return string
	 */
	private static function describe_action( $action, $d ) {
		$entry = array( 'action' => $action );
		switch ( $action ) {
			case 'member_created':
				return __( 'Member added', 'uaip-simple-membership' );
			case 'member_updated':
				$parts = array();
				foreach ( isset( $d['changes'] ) ? (array) $d['changes'] : array() as $key => $change ) {
					$field   = Uaip_Sm_Fields::get( (string) $key );
					$label   = $field ? Uaip_Sm_Fields::label( $field ) : (string) $key;
					$parts[] = sprintf( '%1$s: %2$s → %3$s', $label, '' === (string) $change[0] ? '–' : $change[0], '' === (string) $change[1] ? '–' : $change[1] );
				}
				/* translators: %s: list of changes. */
				return sprintf( __( 'Changed %s', 'uaip-simple-membership' ), implode( '; ', $parts ) );
			case 'user_synced':
				return __( 'Name or email changed on the WordPress account', 'uaip-simple-membership' );
			case 'user_linked':
				return __( 'Linked to an existing WordPress account', 'uaip-simple-membership' );
			case 'password_from_field':
				return __( 'First password set from a member field', 'uaip-simple-membership' );
			case 'password_reset_initial':
				return __( 'Password set back to the first password', 'uaip-simple-membership' );
			case 'password_changed':
				return __( 'Member changed their password', 'uaip-simple-membership' );
			case 'member_self_updated':
				$keys = array();
				foreach ( isset( $d['changes'] ) ? array_keys( (array) $d['changes'] ) : array() as $key ) {
					$field  = Uaip_Sm_Fields::get( (string) $key );
					$keys[] = $field ? Uaip_Sm_Fields::label( $field ) : (string) $key;
				}
				/* translators: %s: list of field names. */
				return sprintf( __( 'Member updated %s in the portal', 'uaip-simple-membership' ), implode( ', ', $keys ) );
			case 'file_added':
				/* translators: %s: certificate title. */
				return sprintf( __( 'Certificate added: %s', 'uaip-simple-membership' ), isset( $d['title'] ) ? $d['title'] : '' );
			case 'file_deleted':
				/* translators: %s: certificate title. */
				return sprintf( __( 'Certificate deleted: %s', 'uaip-simple-membership' ), isset( $d['title'] ) ? $d['title'] : '' );
			case 'file_downloaded':
				/* translators: %s: certificate title. */
				return sprintf( __( 'Certificate downloaded: %s', 'uaip-simple-membership' ), isset( $d['title'] ) ? $d['title'] : '' );
			case 'certificate_notified':
				return __( 'Emailed that a certificate is ready', 'uaip-simple-membership' );
			case 'sensitive_viewed':
				return __( 'Sensitive details viewed', 'uaip-simple-membership' );
			case 'email_sent':
				$names = Uaip_Sm_Emails::names();
				$tpl   = isset( $d['template'] ) ? (string) $d['template'] : '';
				/* translators: %s: email name. */
				return sprintf( __( 'Email sent: %s', 'uaip-simple-membership' ), isset( $names[ $tpl ] ) ? $names[ $tpl ] : $tpl );
			case 'points_added':
				/* translators: 1: amount, 2: field label. */
				return sprintf( __( 'Added %1$s to %2$s', 'uaip-simple-membership' ), isset( $d['amount'] ) ? $d['amount'] : '', isset( $d['label'] ) ? $d['label'] : '' );
			case 'primary_contact_set':
				/* translators: %s: staff login ID. */
				return sprintf( __( 'Primary contact set to %s', 'uaip-simple-membership' ), isset( $d['member_no'] ) ? $d['member_no'] : '' );
			case 'password_link_sent':
				return __( 'Set-password link emailed', 'uaip-simple-membership' );
		}
		return (string) $entry['action'];
	}
}
