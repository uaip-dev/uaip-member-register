<?php
/**
 * "Start over" tests: the reset deletes member records, staff logins, certificates and the
 * log, puts fields, types, settings and emails back to defaults, and keeps WordPress accounts.
 *   cd dev && docker compose run --rm -T cli wp eval-file /uaip-tests/reset-test.php
 * Deletes every member on the dev site (like install-test.php); fields, types, settings and
 * email texts are put back afterwards.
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

require_once ABSPATH . 'wp-admin/includes/user.php';
global $wpdb;
wp_set_current_user( 1 );

$options = array( Uaip_Sm_Settings::OPTION, Uaip_Sm_Fields::OPTION, Uaip_Sm_Types::OPTION, Uaip_Sm_Emails::OPTION );
$backup  = array();
foreach ( $options as $opt ) {
	$backup[ $opt ] = get_option( $opt );
}
// The reset makes every member account a Subscriber; remember the dev site's test members.
$member_users = get_users(
	array(
		'role'   => Uaip_Sm_Install::ROLE_MEMBER,
		'fields' => 'ID',
	)
);
// Put the options and roles back even if a check below stops the run.
register_shutdown_function(
	static function () use ( $backup, $member_users ) {
		foreach ( $member_users as $uid ) {
			$u = get_userdata( (int) $uid );
			if ( $u && ! in_array( Uaip_Sm_Install::ROLE_MEMBER, (array) $u->roles, true ) ) {
				$u->set_role( Uaip_Sm_Install::ROLE_MEMBER );
			}
		}
		foreach ( $backup as $opt => $value ) {
			if ( false === $value ) {
				delete_option( $opt );
			} else {
				update_option( $opt, $value );
			}
		}
	}
);
// Leftovers of an earlier run.
foreach ( array( 'AND parent_id IS NOT NULL', '' ) as $w ) {
	foreach ( $wpdb->get_col( 'SELECT id FROM ' . Uaip_Sm_Install::table( 'members' ) . " WHERE member_no LIKE 'RST-%' {$w}" ) as $id ) {
		Uaip_Sm_Members::delete( (int) $id, true );
	}
}
foreach ( get_users(
	array(
		'search'         => '*@rst.example.com',
		'search_columns' => array( 'user_email' ),
	)
) as $u ) {
	wp_delete_user( $u->ID );
}

// --- Set up: custom fields, types, settings, emails, members, a certificate ---------------
$have = wp_list_pluck( Uaip_Sm_Fields::all(), 'key' );
$add  = array_filter(
	Uaip_Sm_Fields::preset_professional(),
	static function ( $f ) use ( $have ) {
		return ! in_array( $f['key'], $have, true );
	}
);
Uaip_Sm_Fields::save( array_merge( Uaip_Sm_Fields::all(), array_values( $add ) ) );
$types = Uaip_Sm_Types::all();
foreach ( array_keys( Uaip_Sm_Types::counts() ) as $used ) {
	if ( '' !== $used && ! in_array( $used, wp_list_pluck( $types, 'key' ), true ) ) {
		$types[] = array(
			'key'   => $used,
			'label' => ucfirst( $used ),
		);
	}
}
foreach ( array( 'member', 'rst_company' ) as $k ) {
	if ( ! in_array( $k, wp_list_pluck( $types, 'key' ), true ) ) {
		$types[] = array(
			'key'     => $k,
			'label'   => ucfirst( $k ),
			'company' => 'rst_company' === $k,
		);
	}
}
t_check( 'types saved', true, Uaip_Sm_Types::save( $types ) );
$s                     = (array) get_option( Uaip_Sm_Settings::OPTION, array() );
$s['currency']         = 'USD';
$s['pay_instructions'] = 'Reset test';
update_option( Uaip_Sm_Settings::OPTION, $s );
update_option( Uaip_Sm_Emails::OPTION, array( 'welcome' => array( 'subject' => 'Reset test subject' ) ) );

$person = Uaip_Sm_Members::save(
	array(
		'member_no'  => 'RST-1',
		'name'       => 'Reset Contoh',
		'email'      => 'person@rst.example.com',
		'type'       => 'member',
		'ic_number'  => '700707-07-7070',
		'ceu_points' => '5',
	),
	0,
	array( 'password' => 'none' )
);
t_check( 'member created', true, is_int( $person ) );
$person_user = (int) Uaip_Sm_Members::get( $person )['user_id'];
$co          = Uaip_Sm_Members::save(
	array(
		'member_no' => 'RST-CO',
		'name'      => 'Reset Sdn. Bhd.',
		'type'      => 'rst_company',
	)
);
$staff      = Uaip_Sm_Members::save(
	array(
		'name'  => 'Staff Contoh',
		'email' => 'staff@rst.example.com',
	),
	0,
	array(
		'password'  => 'none',
		'parent_id' => $co,
	)
);
$staff_user = (int) Uaip_Sm_Members::get( $staff )['user_id'];
$tmp        = wp_tempnam( 'rst' );
file_put_contents( $tmp, "%PDF-1.4\n%%EOF\n" );
$file = Uaip_Sm_Files::add( $person, $tmp, 'c.pdf', array( 'title' => 'Reset certificate' ), false );
t_check( 'certificate added', true, is_int( $file ) );
$file_path = Uaip_Sm_Files::path( Uaip_Sm_Files::get( $file ) );
t_check( 'certificate file exists', true, is_file( $file_path ) );
set_transient( 'uaip_sm_lf_' . md5( 'rst' ), array( 'n' => 3 ), 600 );

// A Membership Manager who is also a member keeps the manager role.
$mgr_id = wp_insert_user(
	array(
		'user_login' => 'rst-manager',
		'user_email' => 'manager@rst.example.com',
		'user_pass'  => wp_generate_password(),
		'role'       => Uaip_Sm_Install::ROLE_MANAGER,
	)
);
$mgr    = Uaip_Sm_Members::save(
	array(
		'member_no' => 'RST-2',
		'name'      => 'Manager Contoh',
		'email'     => 'manager@rst.example.com',
		'type'      => 'member',
	),
	0,
	array( 'password' => 'none' )
);
t_check( 'manager linked as member', $mgr_id, (int) Uaip_Sm_Members::get( $mgr )['user_id'] );

$before = Uaip_Sm_Reset::counts();
t_check( 'counts before', true, $before['members'] >= 3 && $before['staff'] >= 1 && $before['files'] >= 1 );
t_check( 'has data', true, Uaip_Sm_Reset::has_data() );

// --- Reset ------------------------------------------------------------------------------------
$result = Uaip_Sm_Reset::run();
t_check( 'reports what it removed', $before, $result );
t_check( 'no member records', 0, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', Uaip_Sm_Install::table( 'members' ) ) ) );
t_check( 'no values', 0, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', Uaip_Sm_Install::table( 'values' ) ) ) );
t_check( 'no file records', 0, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', Uaip_Sm_Install::table( 'files' ) ) ) );
t_check( 'certificate file deleted', false, is_file( $file_path ) );
t_check( 'log holds only the reset', array( 'plugin_reset' ), $wpdb->get_col( $wpdb->prepare( 'SELECT action FROM %i', Uaip_Sm_Install::table( 'log' ) ) ) );
t_check( 'tables still exist', Uaip_Sm_Install::table( 'members' ), $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', Uaip_Sm_Install::table( 'members' ) ) ) );

foreach ( $options as $opt ) {
	t_check( "option $opt removed", false, get_option( $opt ) );
}
t_check( 'fields back to the core fields', array( 'member_no', 'name', 'email', 'type', 'status', 'valid_until', 'joined_on' ), wp_list_pluck( Uaip_Sm_Fields::all(), 'key' ) );
t_check( 'one default type', array( 'member' ), Uaip_Sm_Types::keys() );
t_check( 'settings back to defaults', Uaip_Sm_Settings::defaults()['currency'], Uaip_Sm_Settings::get( 'currency' ) );
t_check( 'portal page unset', 0, (int) Uaip_Sm_Settings::get( 'portal_page' ) );
t_check( 'emails back to defaults', Uaip_Sm_Emails::defaults()['welcome']['subject'], Uaip_Sm_Emails::all()['welcome']['subject'] );
t_check( 'lockout counters cleared', false, get_transient( 'uaip_sm_lf_' . md5( 'rst' ) ) );
t_check( 'has no data', false, Uaip_Sm_Reset::has_data() );

clean_user_cache( $person_user );
clean_user_cache( $staff_user );
clean_user_cache( $mgr_id );
t_check( 'member account kept as Subscriber', array( 'subscriber' ), array_values( get_userdata( $person_user )->roles ) );
t_check( 'staff account kept as Subscriber', array( 'subscriber' ), array_values( get_userdata( $staff_user )->roles ) );
t_check( 'manager keeps the manager role', array( Uaip_Sm_Install::ROLE_MANAGER ), array_values( get_userdata( $mgr_id )->roles ) );
t_check( 'nobody left with the member role', array(), get_users( array( 'role' => Uaip_Sm_Install::ROLE_MEMBER, 'fields' => 'ID' ) ) );

// A second reset on a fresh install does nothing harmful.
t_check(
	'reset of an empty install',
	array(
		'members' => 0,
		'staff'   => 0,
		'files'   => 0,
	),
	Uaip_Sm_Reset::run()
);

foreach ( array( $person_user, $staff_user, $mgr_id ) as $uid ) {
	wp_delete_user( $uid );
}

echo "\n{$GLOBALS['t_count']} checks, {$GLOBALS['t_fail']} failed\n";
if ( $GLOBALS['t_fail'] > 0 ) {
	exit( 1 );
}
