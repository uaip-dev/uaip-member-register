<?php
/**
 * Account safety tests: a Membership Manager can never link, re-password, change the email
 * of or delete a WordPress account with more rights than a member; administrators can.
 * Also: a failed login creation leaves no record behind, and private files live in
 * uploads/<plugin slug>/. Run on the dev site:
 *   cd dev && docker compose run --rm -T cli wp eval-file /uaip-tests/accounts-test.php
 * Fields, types and settings are backed up and restored; test members use TST-A numbers and
 * test users @tst.example.com addresses.
 *
 * @package UaipMemberRegister
 */

// phpcs:disable WordPress.Security.EscapeOutput, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, WordPress.WP.AlternativeFunctions

if ( ! defined( 'ABSPATH' ) || 'local' !== wp_get_environment_type() ) {
	echo "Run this with wp eval-file on the local dev site.\n";
	exit( 1 );
}

$GLOBALS['t_fail']  = 0;
$GLOBALS['t_count'] = 0;

/**
 * Asserts equality.
 *
 * @param string $name     Name.
 * @param mixed  $expected Expected.
 * @param mixed  $actual   Actual.
 */
function t_check( $name, $expected, $actual ) {
	++$GLOBALS['t_count'];
	if ( $expected === $actual ) {
		echo "ok   $name\n";
		return;
	}
	++$GLOBALS['t_fail'];
	echo "FAIL $name\n  expected: " . wp_json_encode( $expected ) . "\n  actual:   " . wp_json_encode( $actual ) . "\n";
}

/**
 * Error code (and the field it belongs to) of a result, or "ok".
 *
 * @param mixed $r Result.
 * @return string
 */
function t_code( $r ) {
	if ( ! is_wp_error( $r ) ) {
		return 'ok';
	}
	$data = $r->get_error_data();
	return $r->get_error_code() . ( is_array( $data ) && isset( $data['errors'] ) ? ':' . implode( ',', array_keys( $data['errors'] ) ) : '' );
}

require_once ABSPATH . 'wp-admin/includes/user.php';
global $wpdb;

$backup = array();
foreach ( array( Uaip_Sm_Fields::OPTION, Uaip_Sm_Types::OPTION, Uaip_Sm_Settings::OPTION ) as $opt ) {
	$backup[ $opt ] = get_option( $opt, null );
}

/**
 * Removes test members and users.
 */
function t_cleanup() {
	global $wpdb;
	wp_set_current_user( 1 );
	foreach ( $wpdb->get_col( 'SELECT id FROM ' . Uaip_Sm_Install::table( 'members' ) . " WHERE member_no LIKE 'TST-A%'" ) as $id ) {
		Uaip_Sm_Members::delete( (int) $id, false );
	}
	foreach ( get_users( array( 'search' => '*@tst-acc.example.com', 'search_columns' => array( 'user_email' ), 'fields' => 'ID' ) ) as $uid ) {
		wp_delete_user( (int) $uid );
	}
}
t_cleanup();
register_shutdown_function(
	static function () use ( $backup ) {
		t_cleanup();
		foreach ( $backup as $opt => $value ) {
			if ( null === $value ) {
				delete_option( $opt );
			} else {
				update_option( $opt, $value );
			}
		}
		echo "\n{$GLOBALS['t_count']} checks, {$GLOBALS['t_fail']} failed\n";
	}
);

if ( ! Uaip_Sm_Fields::get( 'tst_code' ) ) {
	Uaip_Sm_Fields::save( array_merge( Uaip_Sm_Fields::all(), array( array( 'key' => 'tst_code', 'label' => 'Test code', 'type' => 'text' ) ) ) );
}
$types = Uaip_Sm_Types::all();
if ( ! in_array( 'member', wp_list_pluck( $types, 'key' ), true ) ) {
	$types[] = array( 'key' => 'member', 'label' => '', 'validity' => '12', 'pattern' => '' );
	Uaip_Sm_Types::save( $types );
}

/**
 * Makes a test user.
 *
 * @param string $name Login and email local part.
 * @param string $role Role.
 * @return int
 */
function t_user( $name, $role ) {
	return (int) wp_insert_user(
		array(
			'user_login' => 'tstacc_' . $name,
			'user_email' => $name . '@tst-acc.example.com',
			'user_pass'  => wp_generate_password( 20 ),
			'role'       => $role,
		)
	);
}

$manager = t_user( 'manager', Uaip_Sm_Install::ROLE_MANAGER );
$editor  = t_user( 'editor', 'editor' );
$admin   = t_user( 'admin', 'administrator' );
$plain   = t_user( 'plain', 'subscriber' );
$plain2  = t_user( 'plain2', 'subscriber' );
$sneaky  = t_user( 'sneaky', 'subscriber' );
get_userdata( $sneaky )->add_cap( 'edit_users' );
$member_staff = t_user( 'memberstaff', Uaip_Sm_Install::ROLE_MEMBER );
get_userdata( $member_staff )->add_cap( 'list_users' );

// --- Which accounts count as privileged -------------------------------------------------
t_check( 'subscriber is not privileged', false, Uaip_Sm_Access::is_privileged( get_userdata( $plain ) ) );
t_check( 'editor is privileged', true, Uaip_Sm_Access::is_privileged( get_userdata( $editor ) ) );
t_check( 'subscriber with edit_users is privileged', true, Uaip_Sm_Access::is_privileged( get_userdata( $sneaky ) ) );
t_check( 'Membership Manager is privileged', true, Uaip_Sm_Access::is_privileged( get_userdata( $manager ) ) );
t_check( 'member role with list_users is not member-only', false, Uaip_Sm_Access::is_member_only( get_userdata( $member_staff ) ) );

wp_set_current_user( $manager );
t_check( 'manager may not manage an existing subscriber', false, Uaip_Sm_Access::can_manage_account( $plain ) );
t_check( 'manager may not manage an editor', false, Uaip_Sm_Access::can_manage_account( $editor ) );
t_check( 'manager may not manage an administrator', false, Uaip_Sm_Access::can_manage_account( $admin ) );
t_check( 'manager may not manage a subscriber with edit_users', false, Uaip_Sm_Access::can_manage_account( $sneaky ) );
t_check( 'manager may not manage a member with list_users', false, Uaip_Sm_Access::can_manage_account( $member_staff ) );
wp_set_current_user( 1 );
t_check( 'administrator may manage an editor', true, Uaip_Sm_Access::can_manage_account( $editor ) );
t_check( 'administrator may delete an editor', true, Uaip_Sm_Access::can_manage_account( $editor, 'delete' ) );

update_option( Uaip_Sm_Settings::OPTION, array_merge( (array) get_option( Uaip_Sm_Settings::OPTION, array() ), array( 'password_mode' => 'field', 'password_field' => 'tst_code' ) ) );

// --- Linking by email ----------------------------------------------------------------
wp_set_current_user( $manager );
$r = Uaip_Sm_Members::save(
	array(
		'member_no'   => 'TST-A-1',
		'name'        => 'Editor Contoh',
		'email'       => 'editor@tst-acc.example.com',
		'tst_code'    => 'EDITOR-123456',
		'valid_until' => '2099-12-31',
	)
);
t_check( 'manager cannot link an editor by email', 'uaip_sm_invalid:email', t_code( $r ) );
t_check( 'no record left behind', null, Uaip_Sm_Members::find_by_member_no( 'TST-A-1' ) );
$r = Uaip_Sm_Members::save(
	array(
		'member_no'   => 'TST-A-2',
		'name'        => 'Plain Contoh',
		'email'       => 'plain@tst-acc.example.com',
		'tst_code'    => 'PLAIN-123456',
		'valid_until' => '2099-12-31',
	)
);
t_check( 'manager cannot link an existing subscriber (e.g. a shop customer)', 'uaip_sm_invalid:email', t_code( $r ) );

$new_id = Uaip_Sm_Members::save(
	array(
		'member_no'   => 'TST-A-3',
		'name'        => 'New Contoh',
		'email'       => 'new@tst-acc.example.com',
		'tst_code'    => 'NEW-1234567',
		'valid_until' => '2099-12-31',
	)
);
t_check( 'manager can add a member with a new login', true, is_int( $new_id ) );
$new_user = is_int( $new_id ) ? (int) Uaip_Sm_Members::get( $new_id )['user_id'] : 0;
t_check( 'the new login is marked as made by the plugin', true, (bool) get_user_option( Uaip_Sm_Access::CREATED_OPTION, $new_user ) );
t_check( 'manager may manage that login', true, Uaip_Sm_Access::can_manage_account( $new_user ) );

wp_set_current_user( 1 );
$editor_id = Uaip_Sm_Members::save(
	array(
		'member_no'   => 'TST-A-4',
		'name'        => 'Editor Contoh',
		'email'       => 'editor@tst-acc.example.com',
		'tst_code'    => 'EDITOR-123456',
		'valid_until' => '2099-12-31',
	)
);
t_check( 'administrator can link an editor', true, is_int( $editor_id ) );
$plain_id = Uaip_Sm_Members::save(
	array(
		'member_no'   => 'TST-A-5',
		'name'        => 'Plain Contoh',
		'email'       => 'plain@tst-acc.example.com',
		'tst_code'    => 'PLAIN-123456',
		'valid_until' => '2099-12-31',
	)
);
t_check( 'administrator can link an existing subscriber', $plain, is_int( $plain_id ) ? (int) Uaip_Sm_Members::get( $plain_id )['user_id'] : 0 );
t_check( 'a linked account is not marked as made by the plugin', false, (bool) get_user_option( Uaip_Sm_Access::CREATED_OPTION, $plain ) );

// --- Changing linked accounts -----------------------------------------------------------
wp_set_current_user( $manager );
$member = Uaip_Sm_Members::get( $editor_id );
$r      = Uaip_Sm_Members::save( array_merge( $member['values'], array( 'member_no' => 'TST-A-4', 'email' => 'taken-over@tst-acc.example.com', 'valid_until' => '2099-12-31' ) ), $editor_id );
t_check( 'manager cannot change the editor\'s email', 'uaip_sm_invalid:email', t_code( $r ) );
t_check( 'editor email unchanged', 'editor@tst-acc.example.com', get_userdata( $editor )->user_email );
t_check( 'record email unchanged', 'editor@tst-acc.example.com', Uaip_Sm_Members::value( Uaip_Sm_Members::get( $editor_id ), 'email' ) );
$member = Uaip_Sm_Members::get( $plain_id );
$r      = Uaip_Sm_Members::save( array_merge( $member['values'], array( 'member_no' => 'TST-A-5', 'email' => 'taken-over@tst-acc.example.com', 'valid_until' => '2099-12-31' ) ), $plain_id );
t_check( 'manager cannot change a linked subscriber\'s email', 'uaip_sm_invalid:email', t_code( $r ) );

$member = Uaip_Sm_Members::get( $editor_id );
$r      = Uaip_Sm_Members::save( array_merge( $member['values'], array( 'member_no' => 'TST-A-4', 'name' => 'Renamed Contoh', 'valid_until' => '2099-12-31' ) ), $editor_id );
t_check( 'manager can still edit the member record', 'ok', t_code( $r ) );
t_check( 'but the editor\'s display name is not touched', true, 'Renamed Contoh' !== get_userdata( $editor )->display_name );

$before = get_userdata( $editor )->user_pass;
t_check( 'manager cannot reset the editor\'s password', 'uaip_sm_not_manageable', t_code( Uaip_Sm_Members::reset_to_initial( $editor_id ) ) );
wp_cache_delete( $editor, 'users' );
t_check( 'editor password unchanged', $before, get_userdata( $editor )->user_pass );
t_check( 'manager cannot send the editor a password link', 'uaip_sm_not_manageable', t_code( Uaip_Sm_Members::send_password_link( $editor_id ) ) );
t_check( 'manager cannot reset a linked subscriber\'s password', 'uaip_sm_not_manageable', t_code( Uaip_Sm_Members::reset_to_initial( $plain_id ) ) );

$before = get_userdata( $new_user )->user_pass;
t_check( 'manager can reset the password of a login the plugin made', 'ok', t_code( Uaip_Sm_Members::reset_to_initial( $new_id ) ) );
wp_cache_delete( $new_user, 'users' );
t_check( 'that password changed', true, $before !== get_userdata( $new_user )->user_pass );
$member = Uaip_Sm_Members::get( $new_id );
$r      = Uaip_Sm_Members::save( array_merge( $member['values'], array( 'member_no' => 'TST-A-3', 'email' => 'new2@tst-acc.example.com', 'valid_until' => '2099-12-31' ) ), $new_id );
t_check( 'manager can change the email of a login the plugin made', 'new2@tst-acc.example.com', 'ok' === t_code( $r ) ? get_userdata( $new_user )->user_email : t_code( $r ) );

// --- Deleting ----------------------------------------------------------------------------
t_check( 'manager deleting the editor\'s record keeps the account', 'kept', Uaip_Sm_Members::delete( $editor_id, true ) );
t_check( 'editor still exists', true, (bool) get_userdata( $editor ) );
t_check( 'editor keeps the editor role', true, in_array( 'editor', (array) get_userdata( $editor )->roles, true ) );
t_check( 'manager deleting a linked subscriber keeps the account', 'kept', Uaip_Sm_Members::delete( $plain_id, true ) );
t_check( 'subscriber still exists', true, (bool) get_userdata( $plain ) );
t_check( 'manager deleting a plugin-made member deletes the login', 'deleted', Uaip_Sm_Members::delete( $new_id, true ) );
t_check( 'plugin-made login gone', false, get_userdata( $new_user ) );

// --- A member's own profile edits -------------------------------------------------------
wp_set_current_user( 1 );
$self_id   = Uaip_Sm_Members::save(
	array(
		'member_no'   => 'TST-A-7',
		'name'        => 'Self Contoh',
		'email'       => 'self@tst-acc.example.com',
		'tst_code'    => 'SELF-1234567',
		'valid_until' => '2099-12-31',
	)
);
$self_user = (int) Uaip_Sm_Members::get( $self_id )['user_id'];
$fields    = Uaip_Sm_Fields::all();
foreach ( $fields as $i => $f ) {
	if ( 'email' === $f['key'] ) {
		$fields[ $i ]['visibility'] = 'member_view';
	}
}
Uaip_Sm_Fields::save( $fields );
wp_set_current_user( $self_user );
wp_update_user(
	array(
		'ID'           => $self_user,
		'display_name' => 'Hacked Name',
		'user_email'   => 'self-new@tst-acc.example.com',
	)
);
$rec = Uaip_Sm_Members::get( $self_id );
t_check( 'a member renaming their profile does not rename the record', 'Self Contoh', Uaip_Sm_Members::value( $rec, 'name' ) );
t_check( 'nor change a view-only email', 'self@tst-acc.example.com', Uaip_Sm_Members::value( $rec, 'email' ) );
wp_set_current_user( 1 );
wp_update_user(
	array(
		'ID'           => $self_user,
		'display_name' => 'Admin Renamed',
	)
);
t_check( 'an administrator editing the profile still syncs', 'Admin Renamed', Uaip_Sm_Members::value( Uaip_Sm_Members::get( $self_id ), 'name' ) );

// --- Login rules only for member logins --------------------------------------------------
$lf_like = $wpdb->esc_like( '_transient_uaip_sm_lf_' ) . '%';
$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $lf_like ) );
wp_cache_flush();
wp_set_password( 'Editor-Pass-123', $editor );
for ( $i = 0; $i < 10; $i++ ) {
	wp_authenticate( 'tstacc_editor', 'wrong-' . $i );
}
$r = wp_authenticate( 'tstacc_editor', 'Editor-Pass-123' );
t_check( 'an editor is never locked out by the plugin', $editor, $r instanceof WP_User ? $r->ID : ( is_wp_error( $r ) ? $r->get_error_code() : 'null' ) );
$r = wp_authenticate( 'tstacc_editor', 'wrong' );
t_check( 'an editor gets WordPress\'s own error', 'incorrect_password', is_wp_error( $r ) ? $r->get_error_code() : 'none' );
$nobody = 'nobody-' . wp_generate_password( 6, false );
$r      = wp_authenticate( $nobody, 'wrong' );
t_check( 'an unknown name gets the generic error', 'uaip_sm_invalid_login', is_wp_error( $r ) ? $r->get_error_code() : 'none' );
t_check( 'no counter for the editor account', false, get_transient( 'uaip_sm_lf_' . md5( 'u:' . $editor ) ) );
t_check( 'no counter per unknown name (only per IP)', false, get_transient( 'uaip_sm_lf_' . md5( 'n:' . strtolower( $nobody ) ) ) );

// --- A failed login creation leaves nothing behind --------------------------------------
wp_set_current_user( 1 );
$fail = static function () {
	return '';
};
add_filter( 'pre_user_login', $fail );
$r = Uaip_Sm_Members::save(
	array(
		'member_no'   => 'TST-A-8',
		'name'        => 'Broken Contoh',
		'email'       => 'broken@tst-acc.example.com',
		'valid_until' => '2099-12-31',
	),
	0,
	array( 'password' => 'none' )
);
remove_filter( 'pre_user_login', $fail );
t_check( 'login creation error is returned', true, is_wp_error( $r ) );
t_check( 'no member record left', null, Uaip_Sm_Members::find_by_member_no( 'TST-A-8' ) );
t_check( 'no user left', false, (bool) email_exists( 'broken@tst-acc.example.com' ) );

$ok_id = Uaip_Sm_Members::save(
	array(
		'member_no'   => 'TST-A-9',
		'name'        => 'Fresh Contoh',
		'email'       => 'fresh@tst-acc.example.com',
		'valid_until' => '2099-12-31',
	),
	0,
	array( 'password' => 'none' )
);
t_check( 'new member gets a new login', true, is_int( $ok_id ) && (int) Uaip_Sm_Members::get( $ok_id )['user_id'] === (int) email_exists( 'fresh@tst-acc.example.com' ) );

// --- Private folder -------------------------------------------------------------------
$dir     = Uaip_Sm_Storage::dir( 'files' );
$uploads = wp_upload_dir( null, false );
t_check( 'private folder is uploads/<plugin slug>/', trailingslashit( $uploads['basedir'] ) . 'uaip-member-register/files/', $dir );
t_check( 'folder is closed with .htaccess', true, file_exists( trailingslashit( $uploads['basedir'] ) . 'uaip-member-register/.htaccess' ) );

// --- Only administrators switch "delete all data on uninstall" --------------------------
// Settings::sanitize() is what the Settings form runs on save.
$stored = (array) get_option( Uaip_Sm_Settings::OPTION, array() );
wp_set_current_user( $manager );
update_option( Uaip_Sm_Settings::OPTION, array_merge( $stored, array( 'delete_data' => false ) ) );
t_check( 'manager cannot switch on delete-on-uninstall', false, Uaip_Sm_Settings::sanitize( array_merge( $stored, array( 'delete_data' => '1' ) ) )['delete_data'] );
wp_set_current_user( 1 );
t_check( 'administrator can', true, Uaip_Sm_Settings::sanitize( array_merge( $stored, array( 'delete_data' => '1' ) ) )['delete_data'] );
update_option( Uaip_Sm_Settings::OPTION, array_merge( $stored, array( 'delete_data' => true ) ) );
wp_set_current_user( $manager );
t_check( 'manager saving other settings cannot switch it off', true, Uaip_Sm_Settings::sanitize( array_merge( $stored, array( 'delete_data' => '0' ) ) )['delete_data'] );
wp_set_current_user( 1 );

// --- Links used in redirects and by scripts are raw URLs -------------------------------
wp_set_current_user( 1 );
$url = Uaip_Sm_Members_Page::delete_url( array( 3, 4 ) );
t_check( 'bulk delete redirect URL has no &amp;', false, strpos( $url, '&amp;' ) );
parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $q );
t_check( 'bulk delete URL keeps the view, ids and a valid nonce', array( 'delete', array( '3', '4' ), true ), array( $q['view'], $q['member'], false !== wp_verify_nonce( $q['_wpnonce'], Uaip_Sm_Members_Page::DELETE_NONCE ) ) );
