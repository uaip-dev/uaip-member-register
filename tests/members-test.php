<?php
/**
 * Phase 2 tests: field registry, value checks, membership types, member CRUD, WordPress user
 * sync, list queries and the audit log. Run on the dev site:
 *   cd dev && docker compose run --rm -T cli wp eval-file /uaip-tests/members-test.php
 * Fields, types and settings are backed up and restored; test members use TST- numbers.
 *
 * @package UaipSimpleMembership
 */

// phpcs:disable WordPress.Security.EscapeOutput, WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL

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
 * Error keys of a save result.
 *
 * @param mixed $result Save result.
 * @return string[]
 */
function t_error_keys( $result ) {
	if ( ! is_wp_error( $result ) ) {
		return array();
	}
	$data = (array) $result->get_error_data();
	return array_keys( isset( $data['errors'] ) ? (array) $data['errors'] : array() );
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
	$ids = $wpdb->get_col( 'SELECT id FROM ' . Uaip_Sm_Install::table( 'members' ) . " WHERE member_no LIKE 'TST-%'" );
	foreach ( $ids as $id ) {
		Uaip_Sm_Members::delete( (int) $id, true );
	}
	foreach ( get_users( array( 'search' => '*@tst.example.com', 'search_columns' => array( 'user_email' ) ) ) as $u ) {
		wp_delete_user( $u->ID );
	}
	foreach ( array( 'tst-1', 'tst-2', 'tst-3', 'tst-4', 'tst-5', 'tst-staff' ) as $login ) {
		$u = get_user_by( 'login', $login );
		if ( $u ) {
			wp_delete_user( $u->ID );
		}
	}
}
t_cleanup();
wp_set_current_user( 1 );

// --- Field registry -------------------------------------------------------------------
delete_option( Uaip_Sm_Fields::OPTION );
delete_option( Uaip_Sm_Types::OPTION );
update_option( Uaip_Sm_Settings::OPTION, array() );
t_check( 'core fields exist on a new site', Uaip_Sm_Fields::CORE_KEYS, wp_list_pluck( Uaip_Sm_Fields::all(), 'key' ) );
t_check( 'one default type', array( 'member' ), Uaip_Sm_Types::keys() );

$errors = array();
$list   = Uaip_Sm_Fields::sanitize_list(
	array(
		array( 'key' => '9lives', 'label' => 'x' ),
		array( 'key' => 'user_id', 'label' => 'x' ),
		array( 'key' => 'colour', 'label' => 'Colour', 'type' => 'select', 'options' => array() ),
		array( 'key' => 'member_no', 'label' => 'Member number', 'type' => 'number', 'required' => false ),
	),
	$errors,
	true
);
t_check( 'bad, reserved and empty-choice fields are reported', 3, count( $errors ) );
$mno = null;
foreach ( $list as $f ) {
	if ( 'member_no' === $f['key'] ) {
		$mno = $f;
	}
}
t_check( 'core field keeps its type', 'text', $mno['type'] );
t_check( 'core field stays required', true, $mno['required'] );
t_check( 'core field label can change', 'Member number', $mno['label'] );
t_check( 'core default label stored empty', '', Uaip_Sm_Fields::sanitize_list( array( array( 'key' => 'name', 'label' => Uaip_Sm_Fields::core_label( 'name' ) ) ), $errors )[ count( Uaip_Sm_Fields::CORE_KEYS ) - 1 ]['label'] );

$preset = Uaip_Sm_Fields::preset_professional();
$saved  = Uaip_Sm_Fields::save( array_merge( Uaip_Sm_Fields::all(), $preset ) );
t_check( 'preset saves', false, is_wp_error( $saved ) );
t_check( 'preset adds 7 fields', count( Uaip_Sm_Fields::CORE_KEYS ) + 7, count( Uaip_Sm_Fields::all() ) );
t_check( 'sensitive field cannot be member-editable', 'member_view', Uaip_Sm_Fields::sanitize_list( array( array( 'key' => 'x1', 'label' => 'X', 'sensitive' => true, 'visibility' => 'member_edit' ) ), $errors )[ count( Uaip_Sm_Fields::CORE_KEYS ) ]['visibility'] );
t_check( 'password source list has the IC number', true, isset( Uaip_Sm_Fields::password_source_fields()['ic_number'] ) );
t_check( 'password source list has no email', false, isset( Uaip_Sm_Fields::password_source_fields()['email'] ) );

// --- Values ---------------------------------------------------------------------------
$ic = Uaip_Sm_Fields::get( 'ic_number' );
t_check( 'MyKad without dashes is formatted', '900101-10-5678', Uaip_Sm_Fields::normalize( $ic, '900101105678' ) );
t_check( 'MyKad with a bad date is refused', true, is_wp_error( Uaip_Sm_Fields::normalize( $ic, '901301-10-5678' ) ) );
t_check( 'MyKad with 11 digits is refused', true, is_wp_error( Uaip_Sm_Fields::normalize( $ic, '90010110567' ) ) );
t_check( 'MyKad lookup has digits only', '900101105678', Uaip_Sm_Fields::lookup( $ic, '900101-10-5678' ) );
t_check( 'mask keeps last four', '••••••-••-5678', Uaip_Sm_Fields::mask( '900101-10-5678' ) );
t_check( 'short values are fully masked', '••••', Uaip_Sm_Fields::mask( 'AB12' ) );
$fees = Uaip_Sm_Fields::get( 'outstanding_fees' );
t_check( 'money with currency and commas', '1250.50', Uaip_Sm_Fields::normalize( $fees, 'RM 1,250.5' ) );
t_check( 'money rejects text', true, is_wp_error( Uaip_Sm_Fields::normalize( $fees, 'unpaid' ) ) );
$date = Uaip_Sm_Fields::get( 'certification_start' );
t_check( 'date d/m/Y is accepted', '2026-03-31', Uaip_Sm_Fields::normalize( $date, '31/03/2026' ) );
t_check( 'impossible date is refused', true, is_wp_error( Uaip_Sm_Fields::normalize( $date, '2026-02-30' ) ) );
t_check( 'email is lower-cased', 'ali@tst.example.com', Uaip_Sm_Fields::normalize( Uaip_Sm_Fields::get( 'email' ), 'Ali@TST.example.com' ) );
t_check( 'unknown status is refused', true, is_wp_error( Uaip_Sm_Fields::normalize( Uaip_Sm_Fields::get( 'status' ), 'expired' ) ) );
// Web addresses are checked by format only (no DNS lookup), so made-up or intranet hosts pass.
$url = array( 'key' => 'site', 'label' => 'Website', 'type' => 'url', 'format' => '', 'options' => array() );
t_check( 'url with an unresolvable host is accepted', 'https://nothing-here.invalid/a?b=1', Uaip_Sm_Fields::normalize( $url, 'https://nothing-here.invalid/a?b=1' ) );
t_check( 'url without a scheme gets http://', 'http://tst.example.com', Uaip_Sm_Fields::normalize( $url, 'tst.example.com' ) );
t_check( 'url with another scheme is refused', true, is_wp_error( Uaip_Sm_Fields::normalize( $url, 'ftp://tst.example.com' ) ) );
t_check( 'url without a dotted host is refused', true, is_wp_error( Uaip_Sm_Fields::normalize( $url, 'https://localhost' ) ) );
t_check( 'points keep decimals only when needed', '12', Uaip_Sm_Fields::normalize( Uaip_Sm_Fields::get( 'ceu_points' ), '12.00' ) );

// --- Types ----------------------------------------------------------------------------
$r = Uaip_Sm_Types::save(
	array(
		array( 'key' => 'individual', 'label' => 'Individual', 'validity' => '12', 'pattern' => 'TST-I-{####}' ),
		array( 'key' => 'corporate', 'label' => 'Corporate', 'validity' => 'calendar', 'pattern' => '' ),
		array( 'key' => 'honorary', 'label' => 'Honorary', 'validity' => '0', 'pattern' => '' ),
		// Other members on the dev site may use the default type.
		array( 'key' => 'member', 'label' => '', 'validity' => '12', 'pattern' => '' ),
	)
);
t_check( 'types save', true, $r );
t_check( 'duplicate type keys are refused', true, is_wp_error( Uaip_Sm_Types::save( array( array( 'key' => 'a', 'label' => 'A' ), array( 'key' => 'a', 'label' => 'B' ) ) ) ) );
t_check( '12 months from 1 March', '2027-02-28', Uaip_Sm_Types::valid_until( 'individual', '2026-03-01' ) );
t_check( 'calendar year', '2026-12-31', Uaip_Sm_Types::valid_until( 'corporate', '2026-03-01' ) );
t_check( 'no expiry', null, Uaip_Sm_Types::valid_until( 'honorary', '2026-03-01' ) );
t_check( 'first suggested number', 'TST-I-0001', Uaip_Sm_Types::suggest_number( 'individual' ) );
t_check( 'no pattern, no suggestion', '', Uaip_Sm_Types::suggest_number( 'corporate' ) );

// --- Create ---------------------------------------------------------------------------
update_option(
	Uaip_Sm_Settings::OPTION,
	array(
		'password_mode'  => 'field',
		'password_field' => 'ic_number',
		'expired_role'   => 'subscriber',
	)
);
$id1 = Uaip_Sm_Members::save(
	array(
		'member_no'        => 'TST-I-0001',
		'name'             => 'Aminah Contoh',
		'email'            => 'aminah@tst.example.com',
		'type'             => 'individual',
		'valid_until'      => '2099-12-31',
		'ic_number'        => '900101105678',
		'outstanding_fees' => '150',
	),
	0,
	array( 'password' => 'field' )
);
t_check( 'member created', true, is_int( $id1 ) && $id1 > 0 );
$m1 = Uaip_Sm_Members::get( $id1 );
$u1 = get_userdata( (int) $m1['user_id'] );
t_check( 'WP user created', true, $u1 instanceof WP_User );
t_check( 'username from member number', 'tst-i-0001', $u1->user_login );
t_check( 'display name synced', 'Aminah Contoh', $u1->display_name );
t_check( 'member role given', array( Uaip_Sm_Install::ROLE_MEMBER ), array_values( $u1->roles ) );
t_check( 'first password is the IC digits', true, wp_check_password( '900101105678', $u1->user_pass, $u1->ID ) );
t_check( 'must change password', 1, $m1['must_change_password'] );
t_check( 'IC stored formatted', '900101-10-5678', $m1['values']['ic_number'] );
t_check( 'next number suggested', 'TST-I-0002', Uaip_Sm_Types::suggest_number( 'individual' ) );

$dup = Uaip_Sm_Members::save(
	array(
		'member_no' => 'tst-i-0001',
		'name'      => 'Someone',
		'email'     => 'aminah@tst.example.com',
		'ic_number' => '900101-10-5678',
	)
);
t_check( 'duplicate number, email and IC are refused', array( 'member_no', 'email', 'ic_number' ), t_error_keys( $dup ) );
t_check( 'missing name is refused', array( 'name' ), t_error_keys( Uaip_Sm_Members::save( array( 'member_no' => 'TST-X' ) ) ) );
t_check( 'field password without the field is refused', array( '_password' ), t_error_keys( Uaip_Sm_Members::save( array( 'member_no' => 'TST-2', 'name' => 'B' ), 0, array( 'password' => 'field' ) ) ) );
t_check( 'nothing half-created after errors', null, get_user_by( 'login', 'tst-2' ) ?: null );

// Linking an existing WordPress account with the same email.
$staff_id = wp_insert_user(
	array(
		'user_login' => 'tst-staff',
		'user_pass'  => wp_generate_password(),
		'user_email' => 'editor@tst.example.com',
		'role'       => 'editor',
	)
);
$id2      = Uaip_Sm_Members::save(
	array(
		'member_no' => 'TST-2',
		'name'      => 'Editor Contoh',
		'email'     => 'editor@tst.example.com',
		'type'      => 'honorary',
	),
	0,
	array( 'password' => 'none' )
);
$m2       = Uaip_Sm_Members::get( $id2 );
t_check( 'existing account linked', $staff_id, $m2['user_id'] );
t_check( 'linked account keeps its role and gains member', array( 'editor', Uaip_Sm_Install::ROLE_MEMBER ), array_values( get_userdata( $staff_id )->roles ) );
t_check( 'second member with that account is refused', array( 'email' ), t_error_keys( Uaip_Sm_Members::save( array( 'member_no' => 'TST-3', 'name' => 'C', 'email' => 'Editor@tst.example.com' ) ) ) );

// --- Update and sync ------------------------------------------------------------------
$r = Uaip_Sm_Members::save(
	array(
		'name'             => 'Aminah Binti Contoh',
		'email'            => 'aminah2@tst.example.com',
		'outstanding_fees' => '',
		'ic_number'        => '900101105679',
	),
	$id1
);
t_check( 'member updated', $id1, $r );
$u1 = get_userdata( (int) $m1['user_id'] );
t_check( 'WP email follows', 'aminah2@tst.example.com', $u1->user_email );
t_check( 'WP display name follows', 'Aminah Binti Contoh', $u1->display_name );
$m1 = Uaip_Sm_Members::get( $id1 );
t_check( 'emptied value is removed', false, isset( $m1['values']['outstanding_fees'] ) );
t_check( 'other values untouched by a partial save', 'individual', $m1['type'] );
t_check( 'email of another account is refused', array( 'email' ), t_error_keys( Uaip_Sm_Members::save( array( 'email' => 'editor@tst.example.com' ), $id1 ) ) );

$log     = Uaip_Sm_Log::for_member( $id1 );
$changes = $log[0]['details']['changes'];
t_check( 'log records the change', 'member_updated', $log[0]['action'] );
t_check( 'log masks the IC number', array( '••••••-••-5678', '••••••-••-5679' ), $changes['ic_number'] );
t_check( 'log shows plain fields', array( 'Aminah Contoh', 'Aminah Binti Contoh' ), $changes['name'] );

wp_update_user(
	array(
		'ID'           => $u1->ID,
		'display_name' => 'Aminah From Profile',
	)
);
t_check( 'profile change flows back to the member', 'Aminah From Profile', Uaip_Sm_Members::get( $id1 )['values']['name'] );

// Status and role switch.
Uaip_Sm_Members::save( array( 'status' => 'suspended' ), $id1 );
t_check( 'suspended member gets the expired role', array( 'subscriber' ), array_values( get_userdata( $u1->ID )->roles ) );
Uaip_Sm_Members::save( array( 'status' => 'active', 'valid_until' => '2020-01-01' ), $id1 );
$m1 = Uaip_Sm_Members::get( $id1 );
t_check( 'past date is expired', 'expired', Uaip_Sm_Members::status( $m1 ) );
t_check( 'expired member keeps the expired role', array( 'subscriber' ), array_values( get_userdata( $u1->ID )->roles ) );
$renewed = Uaip_Sm_Types::renewed_until( 'individual', '2020-01-01' );
t_check( 'renewal of a lapsed member counts from today', Uaip_Sm_Types::valid_until( 'individual', current_time( 'Y-m-d' ) ), $renewed );
Uaip_Sm_Members::save( array( 'valid_until' => $renewed ), $id1 );
t_check( 'renewed member is back to the member role', array( Uaip_Sm_Install::ROLE_MEMBER ), array_values( get_userdata( $u1->ID )->roles ) );
t_check( 'renewal of a current member extends from its end date', '2028-12-31', Uaip_Sm_Types::renewed_until( 'corporate', '2027-12-31' ) );

// --- Queries --------------------------------------------------------------------------
$id3 = Uaip_Sm_Members::save(
	array(
		'member_no'        => 'TST-C-1',
		'name'             => 'Syarikat Contoh Sdn Bhd',
		'email'            => 'office@tst.example.com',
		'type'             => 'corporate',
		'status'           => 'pending',
		'outstanding_fees' => '300',
	)
);
$q   = static function ( $args ) {
	$r = Uaip_Sm_Members::query( array_merge( array( 'search' => 'tst' ), $args ) );
	return wp_list_pluck( $r['items'], 'member_no' );
};
t_check( 'search by member number', array( 'TST-2', 'TST-C-1', 'TST-I-0001' ), $q( array() ) );
t_check( 'search by name', array( 'TST-C-1' ), wp_list_pluck( Uaip_Sm_Members::query( array( 'search' => 'syarikat' ) )['items'], 'member_no' ) );
t_check( 'search IC with dashes', array( 'TST-I-0001' ), wp_list_pluck( Uaip_Sm_Members::query( array( 'search' => '900101-10-5679' ) )['items'], 'member_no' ) );
t_check( 'filter by type', array( 'TST-C-1' ), $q( array( 'type' => 'corporate' ) ) );
t_check( 'filter pending', array( 'TST-C-1' ), $q( array( 'status' => 'pending' ) ) );
t_check( 'filter fees above 0', array( 'TST-C-1' ), $q( array( 'owing' => 'outstanding_fees' ) ) );
t_check( 'sort by name descending', array( 'TST-C-1', 'TST-2', 'TST-I-0001' ), $q( array( 'orderby' => 'name', 'order' => 'desc' ) ) );
$page = Uaip_Sm_Members::query( array( 'search' => 'tst', 'per_page' => 2, 'page' => 2 ) );
t_check( 'paging total', 3, $page['total'] );
t_check( 'paging items', 1, count( $page['items'] ) );

// --- Field rename and delete move values ----------------------------------------------
$fields = Uaip_Sm_Fields::all();
foreach ( $fields as $i => $f ) {
	$fields[ $i ]['original_key'] = $f['key'];
	if ( 'ic_number' === $f['key'] ) {
		$fields[ $i ]['key'] = 'nric';
	}
	if ( 'outstanding_fees' === $f['key'] ) {
		unset( $fields[ $i ] );
	}
}
$r = Uaip_Sm_Fields::save( array_values( $fields ) );
t_check( 'rename and delete save', false, is_wp_error( $r ) );
$m1 = Uaip_Sm_Members::get( $id1 );
t_check( 'renamed field keeps its value', '900101-10-5679', isset( $m1['values']['nric'] ) ? $m1['values']['nric'] : null );
t_check( 'old key is gone', false, isset( $m1['values']['ic_number'] ) );
t_check( 'deleted field values removed', null, $wpdb->get_var( $wpdb->prepare( 'SELECT value FROM %i WHERE field_key = %s LIMIT 1', Uaip_Sm_Install::table( 'values' ), 'outstanding_fees' ) ) );
t_check( 'password field setting follows the rename', 'nric', Uaip_Sm_Settings::get( 'password_field' ) );
t_check( 'core fields cannot be deleted', true, null !== Uaip_Sm_Fields::get( 'email' ) );
t_check( 'type in use cannot be removed', true, is_wp_error( Uaip_Sm_Types::save( array( array( 'key' => 'individual', 'label' => 'Individual' ) ) ) ) );

// --- Delete ---------------------------------------------------------------------------
$user1 = (int) $m1['user_id'];
t_check( 'delete member and member-only account', 'deleted', Uaip_Sm_Members::delete( $id1, true ) );
t_check( 'account is gone', false, get_userdata( $user1 ) );
t_check( 'values are gone', '0', $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE member_id = %d', Uaip_Sm_Install::table( 'values' ), $id1 ) ) );
t_check( 'staff account is never deleted', 'kept', Uaip_Sm_Members::delete( $id2, true ) );
t_check( 'staff account loses only the member role', array( 'editor' ), array_values( get_userdata( $staff_id )->roles ) );

$m3 = Uaip_Sm_Members::get( $id3 );
wp_delete_user( (int) $m3['user_id'] );
t_check( 'deleting the WP user deletes the member', null, Uaip_Sm_Members::get( $id3 ) );
t_check( 'deletion is logged', 'member_deleted', Uaip_Sm_Log::for_member( $id3 )[0]['action'] );

// --- Restore --------------------------------------------------------------------------
t_cleanup();
foreach ( $backup as $opt => $value ) {
	if ( null === $value ) {
		delete_option( $opt );
	} else {
		update_option( $opt, $value );
	}
}

echo "\n{$GLOBALS['t_count']} checks, {$GLOBALS['t_fail']} failed\n";
if ( $GLOBALS['t_fail'] > 0 ) {
	exit( 1 );
}
