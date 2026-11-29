<?php
/**
 * Uninstall. Administrators always lose the plugin's capabilities. The member register
 * (tables, files, settings and the plugin's roles) is removed only when the site owner
 * turned on "Delete all members… when the plugin is deleted"; then only the accounts that
 * were made for sample members are deleted, real members keep their WordPress accounts.
 * Leftover lockout counters, unfinished imports and plugin user meta go too.
 *
 * @package UaipMemberRegister
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * Removes this plugin's data for the current site.
 */
function uaip_sm_uninstall_site() {
	global $wpdb;

	$admin = get_role( 'administrator' );
	if ( $admin ) {
		$admin->remove_cap( 'uaip_sm_manage' );
		$admin->remove_cap( 'uaip_sm_view' );
	}

	wp_clear_scheduled_hook( 'uaip_sm_daily' );

	$settings = get_option( 'uaip_sm_settings', array() );
	if ( ! is_array( $settings ) || empty( $settings['delete_data'] ) ) {
		return;
	}

	// Accounts that were made for sample members are deleted, not kept.
	require_once ABSPATH . 'wp-admin/includes/user.php';
	foreach ( get_users(
		array(
			'meta_key' => 'uaip_sm_sample', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- runs once, on uninstall.
			'fields'   => 'ID',
		)
	) as $user_id ) {
		$staff = false;
		foreach ( array( 'edit_posts', 'upload_files', 'list_users', 'edit_users', 'manage_options', 'uaip_sm_view', 'uaip_sm_manage' ) as $cap ) {
			$staff = $staff || user_can( (int) $user_id, $cap );
		}
		if ( ! $staff && ! is_super_admin( (int) $user_id ) ) {
			// On multisite the account leaves the network when it belongs to no other site.
			if ( is_multisite() && function_exists( 'wpmu_delete_user' ) && count( get_blogs_of_user( (int) $user_id ) ) <= 1 ) {
				wpmu_delete_user( (int) $user_id );
			} else {
				wp_delete_user( (int) $user_id );
			}
		}
	}

	foreach ( array( 'uaip_sm_members', 'uaip_sm_values', 'uaip_sm_files', 'uaip_sm_log' ) as $table ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange -- dropping our own tables on uninstall.
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . $table ) );
	}

	// Members keep their accounts; move them to Subscriber so they are not left without a role.
	foreach ( array( 'uaip_sm_member', 'uaip_sm_manager' ) as $role ) {
		$users = get_users(
			array(
				'role'   => $role,
				'fields' => 'ID',
			)
		);
		foreach ( $users as $user_id ) {
			$user = new WP_User( (int) $user_id );
			$user->remove_role( $role );
			if ( array() === $user->roles ) {
				$user->add_role( 'subscriber' );
			}
		}
		remove_role( $role );
	}

	$uploads = wp_upload_dir( null, false );
	$private = trailingslashit( $uploads['basedir'] ) . 'uaip-member-register';
	if ( is_dir( $private ) ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		if ( WP_Filesystem() ) {
			global $wp_filesystem;
			$wp_filesystem->delete( $private, true );
		}
	}

	delete_option( 'uaip_sm_settings' );
	delete_option( 'uaip_sm_fields' );
	delete_option( 'uaip_sm_types' );
	delete_option( 'uaip_sm_db_version' );
	delete_option( 'uaip_sm_emails' );
	delete_option( 'uaip_sm_cron_last' );
	delete_option( 'uaip_sm_samples' );
	delete_transient( 'uaip_sm_direct_access' );
	foreach ( array( 'uaip_sm_import_', 'uaip_sm_certzip_', 'uaip_sm_lf_', 'uaip_sm_viewed_', 'uaip_sm_start_error_' ) as $uaip_sm_prefix ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- finding our own transients by prefix, once.
		$uaip_sm_names = (array) $wpdb->get_col( $wpdb->prepare( 'SELECT option_name FROM %i WHERE option_name LIKE %s', $wpdb->options, $wpdb->esc_like( '_transient_' . $uaip_sm_prefix ) . '%' ) );
		foreach ( $uaip_sm_names as $uaip_sm_name ) {
			delete_transient( substr( (string) $uaip_sm_name, strlen( '_transient_' ) ) );
		}
	}
	delete_metadata( 'user', 0, 'uaip_sm_members_per_page', '', true );
	delete_metadata( 'user', 0, 'uaip_sm_sample', '', true );
	delete_metadata( 'user', 0, $wpdb->get_blog_prefix() . 'uaip_sm_created', '', true );
}

if ( is_multisite() ) {
	foreach ( get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	) as $uaip_sm_site_id ) {
		switch_to_blog( (int) $uaip_sm_site_id );
		uaip_sm_uninstall_site();
		restore_current_blog();
	}
} else {
	uaip_sm_uninstall_site();
}
