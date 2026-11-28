<?php
/**
 * "Start over": puts the plugin back to a fresh install. Member records, staff logins,
 * certificates and the activity log are deleted; fields, membership types, settings and
 * email texts go back to their defaults. Members' WordPress accounts are kept, moved to
 * Subscriber, and pages (such as the portal page) are left alone.
 *
 * @package UaipSimpleMembership
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Resets the plugin's data.
 */
final class Uaip_Sm_Reset {

	/** The word the admin types to confirm. Not translated, so it is the same everywhere. */
	const CONFIRM_WORD = 'RESET';

	/**
	 * Options that a reset removes, so their defaults apply again.
	 *
	 * @return string[]
	 */
	private static function options() {
		return array( Uaip_Sm_Settings::OPTION, Uaip_Sm_Fields::OPTION, Uaip_Sm_Types::OPTION, Uaip_Sm_Emails::OPTION );
	}

	/**
	 * What a reset would remove.
	 *
	 * @return array{members:int,staff:int,files:int}
	 */
	public static function counts() {
		global $wpdb;
		$members = Uaip_Sm_Install::table( 'members' );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- live counts from our own tables.
		$out = array(
			'members' => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE parent_id IS NULL', $members ) ),
			'staff'   => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE parent_id IS NOT NULL', $members ) ),
			'files'   => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', Uaip_Sm_Install::table( 'files' ) ) ),
		);
		// phpcs:enable
		return $out;
	}

	/**
	 * Whether the plugin holds anything beyond a fresh install.
	 *
	 * @return bool
	 */
	public static function has_data() {
		$c = self::counts();
		if ( $c['members'] + $c['staff'] + $c['files'] > 0 ) {
			return true;
		}
		foreach ( self::options() as $option ) {
			if ( false !== get_option( $option ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Resets everything.
	 *
	 * @return array{members:int,staff:int,files:int} What was removed.
	 */
	public static function run() {
		global $wpdb;
		$counts = self::counts();

		// Sample members go with the accounts made for them.
		Uaip_Sm_Samples::remove();

		// Delete records one by one, so files go and accounts lose the member roles. Staff
		// logins first, then companies and personal members.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- live list from our own table.
		foreach ( (array) $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i ORDER BY parent_id IS NULL, id', Uaip_Sm_Install::table( 'members' ) ) ) as $id ) {
			if ( Uaip_Sm_Members::get( (int) $id ) ) {
				Uaip_Sm_Members::delete( (int) $id, false );
			}
		}

		// Anything left over (rows without a record, the log).
		foreach ( array( 'values', 'files', 'members', 'log' ) as $table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- emptying our own table.
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', Uaip_Sm_Install::table( $table ) ) );
		}

		// Accounts that still carry the member role without a record become Subscribers.
		foreach ( get_users(
			array(
				'role'   => Uaip_Sm_Install::ROLE_MEMBER,
				'fields' => 'ID',
			)
		) as $user_id ) {
			$user = new WP_User( (int) $user_id );
			$user->remove_role( Uaip_Sm_Install::ROLE_MEMBER );
			if ( array() === (array) $user->roles ) {
				$user->add_role( 'subscriber' );
			}
		}

		// Unfinished imports and ZIP uploads, and lockout counters. With a persistent object
		// cache these transients are not in the options table, but they expire on their own.
		Uaip_Sm_Storage::clean( 'imports', -1 );
		foreach ( array( 'uaip_sm_import_', 'uaip_sm_certzip_', 'uaip_sm_lf_' ) as $prefix ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- finding our own transients by prefix.
			$names = (array) $wpdb->get_col( $wpdb->prepare( 'SELECT option_name FROM %i WHERE option_name LIKE %s', $wpdb->options, $wpdb->esc_like( '_transient_' . $prefix ) . '%' ) );
			foreach ( $names as $name ) {
				delete_transient( substr( (string) $name, strlen( '_transient_' ) ) );
			}
		}

		foreach ( self::options() as $option ) {
			delete_option( $option );
		}
		delete_option( Uaip_Sm_Cron::LAST_RUN_OPTION );
		delete_option( Uaip_Sm_Samples::OPTION );
		delete_transient( 'uaip_sm_direct_access' );
		delete_metadata( 'user', 0, 'uaip_sm_members_per_page', '', true );

		Uaip_Sm_Log::add( 'plugin_reset', 0, $counts );
		return $counts;
	}
}
