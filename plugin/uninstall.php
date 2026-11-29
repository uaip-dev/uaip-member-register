<?php
/**
 * Uninstall. Administrators always lose the plugin's capabilities. The member register
 * (tables, files, settings and the plugin's roles) is removed only when the site owner
 * turned on "Delete all members… when the plugin is deleted". Members' WordPress user
 * accounts are never deleted here.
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
			wp_delete_user( (int) $user_id );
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
	delete_metadata( 'user', 0, 'uaip_sm_members_per_page', '', true );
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
