<?php
/**
 * Phase 1 tests: tables, roles, capabilities, settings sanitising, member-only detection and
 * uninstall. Needs WordPress loaded; run on the dev site:
 *   cd dev && docker compose run --rm -T cli wp eval-file /uaip-tests/install-test.php
 * The uninstall test drops and re-creates the plugin's tables (member records are lost; fields,
 * types, settings and the roles of test users are put back), so only run it on the dev site.
 *
 * @package UaipSimpleMembership
 */

// phpcs:disable WordPress.Security.EscapeOutput, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL

if ( ! defined( 'ABSPATH' ) || 'local' !== wp_get_environment_type() ) {
	echo "Run this with wp eval-file on the local dev site.\n";
	exit( 1 );
}

$GLOBALS['uaip_sm_failures'] = 0;
$GLOBALS['uaip_sm_count']    = 0;

/**
 * Asserts equality and prints the result.
 *
 * @param string $name     Test name.
 * @param mixed  $expected Expected.
 * @param mixed  $actual   Actual.
 */
function uaip_sm_check( $name, $expected, $actual ) {
	++$GLOBALS['uaip_sm_count'];
	if ( $expected === $actual ) {
		echo "ok   $name\n";
		return;
	}
	++$GLOBALS['uaip_sm_failures'];
	echo "FAIL $name\n  expected: " . wp_json_encode( $expected ) . "\n  actual:   " . wp_json_encode( $actual ) . "\n";
}

global $wpdb;

/**
 * Column names of a table.
 *
 * @param string $table Full table name.
 * @return string[]
 */
function uaip_sm_columns( $table ) {
	global $wpdb;
	return $wpdb->get_col( "SHOW COLUMNS FROM {$table}" );
}

/**
 * Whether a table exists.
 *
 * @param string $table Full table name.
 * @return bool
 */
function uaip_sm_table_exists( $table ) {
	global $wpdb;
	return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
}

// --- Tables ---------------------------------------------------------------------------
Uaip_Sm_Install::install();
foreach ( Uaip_Sm_Install::table_names() as $short ) {
	uaip_sm_check( "table $short exists", true, uaip_sm_table_exists( $wpdb->prefix . $short ) );
}
uaip_sm_check(
	'members columns',
	array( 'id', 'user_id', 'member_no', 'parent_id', 'type', 'status', 'valid_until', 'joined_on', 'is_primary', 'must_change_password', 'created_at', 'updated_at' ),
	uaip_sm_columns( Uaip_Sm_Install::table( 'members' ) )
);
uaip_sm_check( 'values columns', array( 'member_id', 'field_key', 'value', 'lookup' ), uaip_sm_columns( Uaip_Sm_Install::table( 'values' ) ) );
uaip_sm_check( 'db version stored', Uaip_Sm_Install::DB_VERSION, (int) get_option( Uaip_Sm_Install::DB_VERSION_OPTION ) );

require_once ABSPATH . 'wp-admin/includes/upgrade.php';
$uaip_sm_changes = array();
foreach ( Uaip_Sm_Install::schema() as $uaip_sm_sql ) {
	$uaip_sm_changes = array_merge( $uaip_sm_changes, dbDelta( $uaip_sm_sql, false ) );
}
uaip_sm_check( 'schema is stable (dbDelta finds nothing to change)', array(), array_values( $uaip_sm_changes ) );

// Unique member numbers and logins; several company records may have no login (NULL user_id).
$uaip_sm_members = Uaip_Sm_Install::table( 'members' );
$wpdb->query( "DELETE FROM {$uaip_sm_members} WHERE member_no LIKE 'TEST-%'" );
$uaip_sm_now = current_time( 'mysql', true );
$uaip_sm_row = array(
	'member_no'  => 'TEST-1',
	'created_at' => $uaip_sm_now,
	'updated_at' => $uaip_sm_now,
);
uaip_sm_check( 'insert company record without login', 1, $wpdb->insert( $uaip_sm_members, $uaip_sm_row ) );
$uaip_sm_row['member_no'] = 'TEST-2';
uaip_sm_check( 'second record without login is allowed', 1, $wpdb->insert( $uaip_sm_members, $uaip_sm_row ) );
$wpdb->suppress_errors( true );
uaip_sm_check( 'duplicate member number is refused', false, $wpdb->insert( $uaip_sm_members, $uaip_sm_row ) );
$wpdb->suppress_errors( false );
$wpdb->query( "DELETE FROM {$uaip_sm_members} WHERE member_no LIKE 'TEST-%'" );

// --- Roles and capabilities -----------------------------------------------------------
$uaip_sm_member_role = get_role( Uaip_Sm_Install::ROLE_MEMBER );
uaip_sm_check( 'member role exists', true, (bool) $uaip_sm_member_role );
uaip_sm_check( 'member role can only read', array( 'read' ), array_keys( array_filter( $uaip_sm_member_role->capabilities ) ) );
$uaip_sm_manager_role = get_role( Uaip_Sm_Install::ROLE_MANAGER );
uaip_sm_check( 'manager can manage', true, $uaip_sm_manager_role->has_cap( Uaip_Sm_Install::CAP_MANAGE ) );
uaip_sm_check( 'manager is not a WP admin', false, $uaip_sm_manager_role->has_cap( 'manage_options' ) );
uaip_sm_check( 'manager cannot edit users', false, $uaip_sm_manager_role->has_cap( 'edit_users' ) );
uaip_sm_check( 'administrator can manage', true, get_role( 'administrator' )->has_cap( Uaip_Sm_Install::CAP_MANAGE ) );
Uaip_Sm_Install::add_roles();
uaip_sm_check( 'add_roles is repeatable', array( 'read' ), array_keys( array_filter( get_role( Uaip_Sm_Install::ROLE_MEMBER )->capabilities ) ) );

// --- Settings -------------------------------------------------------------------------
$uaip_sm_d = Uaip_Sm_Settings::defaults();
uaip_sm_check( 'defaults survive sanitize', $uaip_sm_d, Uaip_Sm_Settings::sanitize( array() ) );
$uaip_sm_s = Uaip_Sm_Settings::sanitize(
	array(
		'login_identifier' => 'username',
		'password_mode'    => 'field',
		'password_field'   => '',
		'lockout_attempts' => '999',
		'lockout_minutes'  => 'abc',
		'member_role'      => 'editor',
		'expired_role'     => 'administrator',
	)
);
uaip_sm_check( 'unknown login identifier falls back', 'both', $uaip_sm_s['login_identifier'] );
uaip_sm_check( 'field mode without a field falls back to link', 'link', $uaip_sm_s['password_mode'] );
uaip_sm_check( 'attempts are clamped', 20, $uaip_sm_s['lockout_attempts'] );
uaip_sm_check( 'non-numeric minutes use the default', 15, $uaip_sm_s['lockout_minutes'] );
uaip_sm_check( 'editor role is refused for members', Uaip_Sm_Install::ROLE_MEMBER, $uaip_sm_s['member_role'] );
uaip_sm_check( 'administrator role is refused when expired', '', $uaip_sm_s['expired_role'] );
$uaip_sm_s = Uaip_Sm_Settings::sanitize(
	array(
		'password_mode'  => 'field',
		'password_field' => 'IC Number!',
		'member_role'    => 'subscriber',
		'expired_role'   => 'subscriber',
		'block_admin'    => '0',
		'delete_data'    => '1',
	)
);
uaip_sm_check( 'unknown password field is refused', '', $uaip_sm_s['password_field'] );
uaip_sm_check( 'unknown password field falls back to link', 'link', $uaip_sm_s['password_mode'] );
uaip_sm_check( 'subscriber allowed as member role', 'subscriber', $uaip_sm_s['member_role'] );
uaip_sm_check( 'expired role must differ from member role', '', $uaip_sm_s['expired_role'] );
uaip_sm_check( 'unticked checkbox sticks', false, $uaip_sm_s['block_admin'] );
uaip_sm_check( 'ticked checkbox', true, $uaip_sm_s['delete_data'] );
uaip_sm_check( 'missing checkbox keeps default', true, $uaip_sm_s['hide_admin_bar'] );
uaip_sm_check( 'member roles list has no editor', false, isset( Uaip_Sm_Settings::member_roles()['editor'] ) );

// --- Member-only detection ------------------------------------------------------------
$uaip_sm_users = array();
foreach ( array( 'member' => Uaip_Sm_Install::ROLE_MEMBER, 'manager' => Uaip_Sm_Install::ROLE_MANAGER, 'author' => 'author' ) as $uaip_sm_label => $uaip_sm_role ) {
	$uaip_sm_login = 'uaip_sm_test_' . $uaip_sm_label;
	$uaip_sm_old   = get_user_by( 'login', $uaip_sm_login );
	if ( $uaip_sm_old ) {
		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_delete_user( $uaip_sm_old->ID );
	}
	$uaip_sm_users[ $uaip_sm_label ] = new WP_User(
		wp_insert_user(
			array(
				'user_login' => $uaip_sm_login,
				'user_pass'  => wp_generate_password(),
				'user_email' => $uaip_sm_login . '@example.com',
				'role'       => $uaip_sm_role,
			)
		)
	);
}
uaip_sm_check( 'member is member-only', true, Uaip_Sm_Access::is_member_only( $uaip_sm_users['member'] ) );
uaip_sm_check( 'manager is staff', false, Uaip_Sm_Access::is_member_only( $uaip_sm_users['manager'] ) );
uaip_sm_check( 'author is not a member', false, Uaip_Sm_Access::is_member_only( $uaip_sm_users['author'] ) );
$uaip_sm_users['author']->add_role( Uaip_Sm_Install::ROLE_MEMBER );
uaip_sm_check( 'author who is also a member keeps wp-admin', false, Uaip_Sm_Access::is_member_only( $uaip_sm_users['author'] ) );
require_once ABSPATH . 'wp-admin/includes/user.php';
foreach ( $uaip_sm_users as $uaip_sm_user ) {
	wp_delete_user( $uaip_sm_user->ID );
}

// --- Uninstall ------------------------------------------------------------------------
$uaip_sm_saved_settings = get_option( Uaip_Sm_Settings::OPTION );
$uaip_sm_saved_fields   = get_option( 'uaip_sm_fields' );
$uaip_sm_saved_types    = get_option( 'uaip_sm_types' );
// Uninstall moves users of the plugin's roles to Subscriber; remember them to put back.
$uaip_sm_role_users = array();
foreach ( array( Uaip_Sm_Install::ROLE_MEMBER, Uaip_Sm_Install::ROLE_MANAGER ) as $uaip_sm_role ) {
	$uaip_sm_role_users[ $uaip_sm_role ] = get_users(
		array(
			'role'   => $uaip_sm_role,
			'fields' => 'ID',
		)
	);
}
update_option( Uaip_Sm_Settings::OPTION, array( 'delete_data' => false ) );
define( 'WP_UNINSTALL_PLUGIN', UAIP_SM_BASENAME );
require UAIP_SM_DIR . 'uninstall.php';
uaip_sm_check( 'uninstall without delete keeps tables', true, uaip_sm_table_exists( Uaip_Sm_Install::table( 'members' ) ) );
uaip_sm_check( 'uninstall removes admin caps', false, get_role( 'administrator' )->has_cap( Uaip_Sm_Install::CAP_MANAGE ) );

update_option( Uaip_Sm_Settings::OPTION, array( 'delete_data' => true ) );
uaip_sm_uninstall_site();
uaip_sm_check( 'uninstall with delete drops tables', false, uaip_sm_table_exists( Uaip_Sm_Install::table( 'members' ) ) );
uaip_sm_check( 'uninstall with delete removes roles', null, get_role( Uaip_Sm_Install::ROLE_MEMBER ) );
uaip_sm_check( 'uninstall with delete removes settings', false, get_option( Uaip_Sm_Settings::OPTION ) );

Uaip_Sm_Install::install();
foreach ( array(
	Uaip_Sm_Settings::OPTION => $uaip_sm_saved_settings,
	'uaip_sm_fields'         => $uaip_sm_saved_fields,
	'uaip_sm_types'          => $uaip_sm_saved_types,
) as $uaip_sm_opt => $uaip_sm_val ) {
	if ( false !== $uaip_sm_val ) {
		update_option( $uaip_sm_opt, $uaip_sm_val );
	}
}
foreach ( $uaip_sm_role_users as $uaip_sm_role => $uaip_sm_ids ) {
	foreach ( $uaip_sm_ids as $uaip_sm_id ) {
		$uaip_sm_user = new WP_User( (int) $uaip_sm_id );
		$uaip_sm_user->remove_role( 'subscriber' );
		$uaip_sm_user->add_role( $uaip_sm_role );
	}
}
uaip_sm_check( 'reinstall restores tables', true, uaip_sm_table_exists( Uaip_Sm_Install::table( 'members' ) ) );
uaip_sm_check( 'reinstall restores admin caps', true, get_role( 'administrator' )->has_cap( Uaip_Sm_Install::CAP_MANAGE ) );

echo "\n{$GLOBALS['uaip_sm_count']} checks, {$GLOBALS['uaip_sm_failures']} failed\n";
if ( $GLOBALS['uaip_sm_failures'] > 0 ) {
	exit( 1 );
}
