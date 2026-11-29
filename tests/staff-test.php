<?php
/**
 * Phase 6 tests: company memberships with staff logins. Company records without a login,
 * staff numbering, inherited status and roles, primary contact, portal views, certificate
 * sharing, list filters, CSV import of staff and deleting a company. Run on the dev site:
 *   cd dev && docker compose run --rm -T cli wp eval-file /uaip-tests/staff-test.php
 * Fields, types and settings are backed up and restored; test members use TST- numbers.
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
 * Login result: user id or error code.
 *
 * @param string $login    Login.
 * @param string $password Password.
 * @return int|string
 */
function t_login( $login, $password ) {
	$r = wp_authenticate( $login, $password );
	return $r instanceof WP_User ? $r->ID : ( is_wp_error( $r ) ? $r->get_error_code() : 'null' );
}

/**
 * Renders the portal for a user.
 *
 * @param int    $user_id User.
 * @param string $tab     Tab.
 * @return string
 */
function t_portal( $user_id, $tab = '' ) {
	wp_set_current_user( $user_id );
	if ( '' !== $tab ) {
		$_GET['tab'] = $tab;
	}
	$html = do_shortcode( '[uaip_member_portal]' );
	unset( $_GET['tab'] );
	wp_set_current_user( 1 );
	return $html;
}

require_once ABSPATH . 'wp-admin/includes/user.php';
require_once ABSPATH . 'wp-admin/includes/file.php';
global $wpdb;

$backup = array();
foreach ( array( Uaip_Sm_Fields::OPTION, Uaip_Sm_Types::OPTION, Uaip_Sm_Settings::OPTION ) as $opt ) {
	$backup[ $opt ] = get_option( $opt, null );
}

/**
 * Removes test members and their accounts.
 */
function t_cleanup() {
	global $wpdb;
	foreach ( $wpdb->get_col( 'SELECT id FROM ' . Uaip_Sm_Install::table( 'members' ) . " WHERE member_no LIKE 'TST-%' AND parent_id IS NULL" ) as $id ) {
		Uaip_Sm_Members::delete( (int) $id, true );
	}
	foreach ( $wpdb->get_col( 'SELECT id FROM ' . Uaip_Sm_Install::table( 'members' ) . " WHERE member_no LIKE 'TST-%'" ) as $id ) {
		Uaip_Sm_Members::delete( (int) $id, true );
	}
	foreach ( get_users(
		array(
			'search'         => '*@tst.example.com',
			'search_columns' => array( 'user_email' ),
		)
	) as $u ) {
		if ( ! user_can( $u, 'edit_posts' ) ) {
			wp_delete_user( $u->ID );
		}
	}
	$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '%uaip_sm_lf_%'" );
}
t_cleanup();
wp_set_current_user( 1 );

$have = wp_list_pluck( Uaip_Sm_Fields::all(), 'key' );
$add  = array_filter(
	Uaip_Sm_Fields::preset_professional(),
	static function ( $f ) use ( $have ) {
		return ! in_array( $f['key'], $have, true );
	}
);
$all  = array_merge( Uaip_Sm_Fields::all(), array_values( $add ) );
foreach ( $all as $i => $f ) {
	if ( in_array( $f['key'], array( 'invoice_no', 'outstanding_fees' ), true ) ) {
		$all[ $i ]['scope'] = 'company_primary';
	}
	if ( 'ceu_points' === $f['key'] ) {
		$all[ $i ]['scope'] = 'person';
	}
}
Uaip_Sm_Fields::save( $all );
$types = array();
foreach ( Uaip_Sm_Types::all() as $t ) {
	if ( 'corporate' !== $t['key'] ) {
		$types[] = $t;
	}
}
// The tests use a personal type 'member'; add it if the site (e.g. demo data) has none.
if ( ! in_array( 'member', wp_list_pluck( $types, 'key' ), true ) ) {
	$types[] = array(
		'key'   => 'member',
		'label' => 'Member',
	);
}
// Keep every type that dev-site members still use.
foreach ( array_keys( Uaip_Sm_Types::counts() ) as $used ) {
	if ( '' !== $used && 'corporate' !== $used && ! in_array( $used, wp_list_pluck( $types, 'key' ), true ) ) {
		$types[] = array(
			'key'   => $used,
			'label' => ucfirst( $used ),
		);
	}
}
$types[] = array(
	'key'      => 'corporate',
	'label'    => 'Corporate',
	'validity' => 'calendar',
	'pattern'  => '',
	'company'  => true,
);
t_check( 'company type saved', true, Uaip_Sm_Types::save( $types ) );
update_option(
	Uaip_Sm_Settings::OPTION,
	array(
		'password_mode'    => 'field',
		'password_field'   => 'ic_number',
		'expired_role'     => 'subscriber',
		'currency'         => 'RM',
		'lockout_attempts' => 20,
	)
);
t_check( 'is_company', array( true, false ), array( Uaip_Sm_Types::is_company( 'corporate' ), Uaip_Sm_Types::is_company( 'member' ) ) );
t_check( 'preset puts fees on the company', 'company_primary', Uaip_Sm_Fields::get( 'outstanding_fees' )['scope'] );

// --- Company record ------------------------------------------------------------------------
$co = Uaip_Sm_Members::save(
	array(
		'member_no'        => 'TST-CO-1',
		'name'             => 'Syarikat Contoh Sdn Bhd',
		'email'            => 'office@tst.example.com',
		'type'             => 'corporate',
		'valid_until'      => '2099-12-31',
		'invoice_no'       => 'INV-2026-001',
		'outstanding_fees' => '500',
		'ic_number'        => '900101-10-5678',
	),
	0,
	array( 'password' => 'field' )
);
t_check( 'company created without a first password', true, is_int( $co ) );
$company = Uaip_Sm_Members::get( $co );
t_check( 'company has no login', null, $company['user_id'] );
t_check( 'no account made for the company email', false, (bool) email_exists( 'office@tst.example.com' ) );
t_check( 'personal field not stored on the company', false, isset( $company['values']['ic_number'] ) );
t_check( 'company field stored', 'INV-2026-001', $company['values']['invoice_no'] );
t_check( 'company login ID does not log in', 'uaip_sm_invalid_login', t_login( 'TST-CO-1', '900101105678' ) );
t_check( 'company role', 'company', Uaip_Sm_Members::role_of( $company ) );

// --- Staff logins --------------------------------------------------------------------------
$s1 = Uaip_Sm_Members::save(
	array(
		'name'       => 'Ali Contoh',
		'email'      => 'ali@tst.example.com',
		'ic_number'  => '810101-01-1111',
		'invoice_no' => 'IGNORED',
		'ceu_points' => '12',
	),
	0,
	array(
		'password'  => 'field',
		'parent_id' => $co,
	)
);
t_check( 'staff created', true, is_int( $s1 ) );
$staff1 = Uaip_Sm_Members::get( $s1 );
t_check( 'staff login ID from the company', 'TST-CO-1-01', $staff1['member_no'] );
t_check( 'staff takes the company type', 'corporate', $staff1['type'] );
t_check( 'staff has no own validity', null, $staff1['valid_until'] );
t_check( 'first staff is the primary contact', 1, $staff1['is_primary'] );
t_check( 'company field not stored on staff', false, isset( $staff1['values']['invoice_no'] ) );
t_check( 'personal points stored on staff', '12', $staff1['values']['ceu_points'] );
t_check( 'staff logs in with the login ID and IC', (int) $staff1['user_id'], t_login( 'TST-CO-1-01', '810101011111' ) );
t_check( 'staff role', 'staff', Uaip_Sm_Members::role_of( $staff1 ) );

$s2 = Uaip_Sm_Members::save(
	array(
		'name'      => 'Bala Contoh',
		'email'     => 'bala@tst.example.com',
		'ic_number' => '810202-02-2222',
	),
	0,
	array(
		'password'  => 'field',
		'parent_id' => $co,
	)
);
$staff2 = Uaip_Sm_Members::get( $s2 );
t_check( 'second staff numbered -02, not primary', array( 'TST-CO-1-02', 0 ), array( $staff2['member_no'], $staff2['is_primary'] ) );
t_check( 'next number', 'TST-CO-1-03', Uaip_Sm_Members::next_staff_number( $company ) );
t_check( 'staff list, primary first', array( 'TST-CO-1-01', 'TST-CO-1-02' ), wp_list_pluck( Uaip_Sm_Members::staff_of( $co ), 'member_no' ) );

$person = Uaip_Sm_Members::save(
	array(
		'member_no' => 'TST-P-9',
		'name'      => 'Personal Contoh',
		'email'     => 'personal@tst.example.com',
		'type'      => 'member',
	),
	0,
	array( 'password' => 'none' )
);
t_check( 'staff only under a company', true, is_wp_error( Uaip_Sm_Members::save( array( 'name' => 'X' ), 0, array( 'parent_id' => $person ) ) ) );
t_check( 'personal member cannot become a company', array( 'type' ), array_keys( (array) Uaip_Sm_Members::save( array( 'type' => 'corporate' ), $person )->get_error_data()['errors'] ) );
t_check( 'company cannot become personal', true, is_wp_error( Uaip_Sm_Members::save( array( 'type' => 'member' ), $co ) ) );
$types_flip                            = Uaip_Sm_Types::all();
$types_flip[ count( $types_flip ) - 1 ]['company'] = false;
t_check( 'company flag locked once the type has members', true, is_wp_error( Uaip_Sm_Types::save( $types_flip ) ) );

// --- Status follows the company ------------------------------------------------------------
$u1 = (int) $staff1['user_id'];
t_check( 'staff active with the company', 'active', Uaip_Sm_Members::status( Uaip_Sm_Members::get( $s1 ) ) );
Uaip_Sm_Members::save( array( 'status' => 'suspended' ), $co );
t_check( 'company suspended: staff suspended', 'suspended', Uaip_Sm_Members::status( Uaip_Sm_Members::get( $s1 ) ) );
t_check( 'staff moved to the expired role', array( 'subscriber' ), array_values( get_userdata( $u1 )->roles ) );
Uaip_Sm_Members::save( array( 'status' => 'active' ), $co );
t_check( 'staff back with the company', array( Uaip_Sm_Install::ROLE_MEMBER ), array_values( get_userdata( $u1 )->roles ) );
Uaip_Sm_Members::save( array( 'valid_until' => '2020-12-31' ), $co );
t_check( 'company expired: staff expired', 'expired', Uaip_Sm_Members::status( Uaip_Sm_Members::get( $s2 ) ) );
$q = Uaip_Sm_Members::query(
	array(
		'search' => 'TST-CO',
		'status' => 'expired',
	)
);
t_check( 'list filter: expired includes the staff', array( 'TST-CO-1', 'TST-CO-1-01', 'TST-CO-1-02' ), wp_list_pluck( $q['items'], 'member_no' ) );
Uaip_Sm_Members::save( array( 'valid_until' => '2099-12-31' ), $co );
Uaip_Sm_Members::save( array( 'status' => 'suspended' ), $s2 );
t_check( 'one staff login suspended on its own', array( 'active', 'suspended' ), array( Uaip_Sm_Members::status( Uaip_Sm_Members::get( $s1 ) ), Uaip_Sm_Members::status( Uaip_Sm_Members::get( $s2 ) ) ) );
$q = Uaip_Sm_Members::query(
	array(
		'search' => 'TST-CO',
		'status' => 'active',
	)
);
t_check( 'list filter: active', array( 'TST-CO-1', 'TST-CO-1-01' ), wp_list_pluck( $q['items'], 'member_no' ) );
$counts = Uaip_Sm_Members::status_counts();
$sum    = 0;
foreach ( Uaip_Sm_Members::query( array( 'per_page' => 500 ) )['items'] as $m ) {
	$sum += 'suspended' === Uaip_Sm_Members::status( $m ) ? 1 : 0;
}
t_check( 'status counts match the status rules', $sum, $counts['suspended'] );
Uaip_Sm_Members::save( array( 'status' => 'active' ), $s2 );

// --- Primary contact and portal -------------------------------------------------------------
Uaip_Sm_Members::set_must_change( $s1, false );
Uaip_Sm_Members::set_must_change( $s2, false );
$html1 = t_portal( $u1 );
t_check( 'primary sees the amount due', true, false !== strpos( $html1, 'RM 500.00' ) );
t_check( 'header names the company', true, false !== strpos( $html1, 'Primary contact of Syarikat Contoh Sdn Bhd (TST-CO-1)' ) );
t_check( 'validity from the company', true, false !== strpos( $html1, 'December 31, 2099' ) );
$u2    = (int) $staff2['user_id'];
$html2 = t_portal( $u2 );
t_check( 'other staff do not see the fees', false, strpos( $html2, 'RM 500.00' ) );
t_check( 'other staff header', true, false !== strpos( $html2, 'Staff of Syarikat Contoh Sdn Bhd' ) );
t_check( 'primary sees the invoice in details', true, false !== strpos( t_portal( $u1, 'details' ), 'INV-2026-001' ) );
t_check( 'other staff do not', false, strpos( t_portal( $u2, 'details' ), 'INV-2026-001' ) );
$t1 = Uaip_Sm_Emails::tags( Uaip_Sm_Members::get( $s1 ) );
$t2 = Uaip_Sm_Emails::tags( Uaip_Sm_Members::get( $s2 ) );
t_check( 'emails: the primary contact gets the invoice tag', true, false !== strpos( $t1['{invoice_no}'], 'INV-2026-001' ) );
t_check( 'emails: other staff get it empty', '', $t2['{invoice_no}'] );
t_check( 'staff edit their own phone, not company fields', array( true, false ), array( false !== strpos( t_portal( $u2, 'details' ), 'name="uaip_sm[phone]"' ), false !== strpos( t_portal( $u1, 'details' ), 'name="uaip_sm[invoice_no]"' ) ) );

t_check( 'make the second staff primary', true, Uaip_Sm_Members::set_primary( $s2 ) );
t_check( 'only one primary', array( 0, 1 ), array( Uaip_Sm_Members::get( $s1 )['is_primary'], Uaip_Sm_Members::get( $s2 )['is_primary'] ) );
t_check( 'fees follow the primary contact', array( false, true ), array( false !== strpos( t_portal( $u1 ), 'RM 500.00' ), false !== strpos( t_portal( $u2 ), 'RM 500.00' ) ) );

// --- Company certificates -------------------------------------------------------------------
$pdf  = "%PDF-1.4\n%%EOF\n";
$tmp  = wp_tempnam( 'uaip-sm' );
file_put_contents( $tmp, $pdf );
$file = Uaip_Sm_Files::add( $co, $tmp, 'co.pdf', array( 'title' => 'Company Certificate' ), false );
t_check( 'staff may download the company certificate', true, Uaip_Sm_Files::can_download( Uaip_Sm_Files::get( $file ), get_userdata( $u1 ) ) );
t_check( 'portal lists it as a company certificate', true, false !== strpos( t_portal( $u1, 'certificates' ), 'Company certificate' ) );
t_check( 'a personal member may not', false, Uaip_Sm_Files::can_download( Uaip_Sm_Files::get( $file ), get_userdata( (int) Uaip_Sm_Members::get( $person )['user_id'] ) ) );

// --- Import staff ---------------------------------------------------------------------------
$csv  = "Name,Email,No KP,Company membership ID\r\n";
$csv .= "Chong Contoh,chong@tst.example.com,770707-07-7070,TST-CO-1\r\n";
$csv .= "Devi Contoh,devi@tst.example.com,780808-08-8080,TST-CO-1\r\n";
$csv .= "Eve Contoh,eve@tst.example.com,790909-09-9090,TST-NOPE\r\n";
$path = wp_tempnam( 'uaip-sm-staff.csv' );
file_put_contents( $path, $csv );
$token = Uaip_Sm_Importer::start( $path, 'staff.csv', false );
$state = Uaip_Sm_Importer::get( $token );
t_check( 'company column guessed', array( 'name', 'email', 'ic_number', '_company' ), $state['mapping'] );
Uaip_Sm_Importer::configure( $token, $state['mapping'], array( 'password' => 'field' ) );
$check = Uaip_Sm_Importer::batch( $token, 'check' );
t_check( 'dry run: two staff, one unknown company', array( 2, 1 ), array( $check['counts']['created'], $check['counts']['errors'] ) );
t_check( 'unknown company reported', 'There is no company membership with the ID TST-NOPE.', $check['issues'][0]['message'] );
$run = Uaip_Sm_Importer::batch( $token, 'run' );
t_check( 'import: two staff', 2, $run['counts']['created'] );
t_check( 'imported staff numbered after the others', array( 'TST-CO-1-02', 'TST-CO-1-01', 'TST-CO-1-03', 'TST-CO-1-04' ), wp_list_pluck( Uaip_Sm_Members::staff_of( $co ), 'member_no' ) );
$chong = Uaip_Sm_Members::find_by_member_no( 'TST-CO-1-03' );
t_check( 'imported staff can log in', (int) $chong['user_id'], t_login( 'TST-CO-1-03', '770707077070' ) );

// --- Delete the company --------------------------------------------------------------------
$accounts = array_map(
	static function ( $m ) {
		return (int) $m['user_id'];
	},
	Uaip_Sm_Members::staff_of( $co )
);
$cpath    = Uaip_Sm_Files::path( Uaip_Sm_Files::get( $file ) );
Uaip_Sm_Members::delete( $co, true );
t_check( 'staff deleted with the company', array(), Uaip_Sm_Members::staff_of( $co ) );
t_check(
	'staff accounts deleted',
	array( false, false, false, false ),
	array_map(
		static function ( $id ) {
			return (bool) get_userdata( $id );
		},
		$accounts
	)
);
t_check( 'company files deleted', false, is_file( $cpath ) );

// --- Restore --------------------------------------------------------------------------------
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
