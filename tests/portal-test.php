<?php
/**
 * Phase 3 tests: membership ID login, identifier modes, generic errors, lockout, the
 * "must change password" flag, password rules and portal rendering. Run on the dev site:
 *   cd dev && docker compose run --rm -T cli wp eval-file /uaip-tests/portal-test.php
 * Fields, types and settings are backed up and restored; test members use TST- numbers.
 *
 * @package UaipMemberRegister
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
 * Result of a login attempt: the user id, or the first error code.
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
 * Removes all lockout counters.
 */
function t_clear_locks() {
	global $wpdb;
	$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_uaip\\_sm\\_lf\\_%' OR option_name LIKE '\\_transient\\_timeout\\_uaip\\_sm\\_lf\\_%'" );
	wp_cache_flush();
}

require_once ABSPATH . 'wp-admin/includes/user.php';
global $wpdb;

$backup = array();
foreach ( array( Uaip_Sm_Fields::OPTION, Uaip_Sm_Types::OPTION, Uaip_Sm_Settings::OPTION ) as $opt ) {
	$backup[ $opt ] = get_option( $opt, null );
}

/**
 * Removes test members.
 */
function t_cleanup() {
	global $wpdb;
	foreach ( $wpdb->get_col( 'SELECT id FROM ' . Uaip_Sm_Install::table( 'members' ) . " WHERE member_no LIKE 'TST-%'" ) as $id ) {
		Uaip_Sm_Members::delete( (int) $id, true );
	}
}
t_cleanup();
t_clear_locks();
wp_set_current_user( 1 );

// Fields from the preset, settings for IC passwords.
$have = wp_list_pluck( Uaip_Sm_Fields::all(), 'key' );
$add  = array_filter(
	Uaip_Sm_Fields::preset_professional(),
	static function ( $f ) use ( $have ) {
		return ! in_array( $f['key'], $have, true );
	}
);
Uaip_Sm_Fields::save( array_merge( Uaip_Sm_Fields::all(), array_values( $add ) ) );
update_option(
	Uaip_Sm_Settings::OPTION,
	array(
		'password_mode'    => 'field',
		'password_field'   => 'ic_number',
		'lockout_attempts' => 3,
		'lockout_minutes'  => 5,
		'currency'         => 'RM',
		'pay_instructions' => 'Pay to <strong>Contoh Bank 1234</strong>.',
	)
);

$id = Uaip_Sm_Members::save(
	array(
		'member_no'        => 'TST-P-1',
		'name'             => 'Portal Contoh',
		'email'            => 'portal@tst.example.com',
		'ic_number'        => '850505-08-1234',
		'phone'            => '012-111 2222',
		'outstanding_fees' => '120',
		'ceu_points'       => '14',
		'valid_until'      => '2099-12-31',
	),
	0,
	array( 'password' => 'field' )
);
t_check( 'test member created', true, is_int( $id ) );
$member = Uaip_Sm_Members::get( $id );
$uid    = (int) $member['user_id'];

// --- Login ----------------------------------------------------------------------------
t_check( 'login with membership ID', $uid, t_login( 'TST-P-1', '850505081234' ) );
t_check( 'membership ID is case-insensitive', $uid, t_login( 'tst-p-1', '850505081234' ) );
t_check( 'login with email', $uid, t_login( 'portal@tst.example.com', '850505081234' ) );
t_clear_locks();
t_check( 'wrong password gives the generic error', 'uaip_sm_invalid_login', t_login( 'TST-P-1', 'nope-nope' ) );
t_check( 'unknown ID gives the same error', 'uaip_sm_invalid_login', t_login( 'TST-NOBODY', 'nope-nope' ) );
t_check( 'unknown email gives the same error', 'uaip_sm_invalid_login', t_login( 'nobody@tst.example.com', 'nope-nope' ) );
t_clear_locks();

// Membership ID changed after the account was made: the old login name still maps.
Uaip_Sm_Members::save( array( 'member_no' => 'TST-P-1A' ), $id );
t_check( 'login with a changed membership ID', $uid, t_login( 'TST-P-1A', '850505081234' ) );
Uaip_Sm_Members::save( array( 'member_no' => 'TST-P-1' ), $id );

$s                     = get_option( Uaip_Sm_Settings::OPTION );
$s['login_identifier'] = 'member_no';
update_option( Uaip_Sm_Settings::OPTION, $s );
t_check( 'ID-only mode refuses email', 'uaip_sm_invalid_login', t_login( 'portal@tst.example.com', '850505081234' ) );
t_check( 'ID-only mode takes the ID', $uid, t_login( 'TST-P-1', '850505081234' ) );
$s['login_identifier'] = 'email';
update_option( Uaip_Sm_Settings::OPTION, $s );
t_check( 'email-only mode refuses the ID', 'uaip_sm_invalid_login', t_login( 'TST-P-1', '850505081234' ) );
t_check( 'email-only mode takes the email', $uid, t_login( 'portal@tst.example.com', '850505081234' ) );
$s['login_identifier'] = 'both';
update_option( Uaip_Sm_Settings::OPTION, $s );
t_clear_locks();

// --- Lockout --------------------------------------------------------------------------
for ( $i = 0; $i < 3; $i++ ) {
	t_login( 'TST-P-1', 'wrong-' . $i );
}
t_check( 'locked after 3 failures', 'uaip_sm_locked', t_login( 'TST-P-1', '850505081234' ) );
t_check( 'same account by email is locked too', 'uaip_sm_locked', t_login( 'portal@tst.example.com', '850505081234' ) );
t_check( 'minutes left reported', true, Uaip_Sm_Login::locked_minutes( 'TST-P-1' ) >= 4 );
Uaip_Sm_Login::clear_account( $uid );
t_check( 'unblocked by an admin', $uid, t_login( 'TST-P-1', '850505081234' ) );
t_login( 'TST-P-1', 'wrong-a' );
t_login( 'TST-P-1', 'wrong-b' );
t_login( 'TST-P-1', '850505081234' );
t_login( 'TST-P-1', 'wrong-c' );
t_check( 'a successful login resets the count', $uid, t_login( 'TST-P-1', '850505081234' ) );

$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
for ( $i = 0; $i < 3 * Uaip_Sm_Login::IP_FACTOR; $i++ ) {
	t_login( 'guess-' . $i, 'x' );
}
t_check( 'one IP guessing many names is locked', 'uaip_sm_locked', t_login( 'TST-P-1', '850505081234' ) );
$_SERVER['REMOTE_ADDR'] = '203.0.113.10';
t_check( 'other IPs are not', $uid, t_login( 'TST-P-1', '850505081234' ) );
t_clear_locks();
$_SERVER['REMOTE_ADDR'] = '203.0.113.20';
for ( $i = 0; $i < 3; $i++ ) {
	t_login( 'TST-P-1', 'attacker-' . $i );
}
t_check( 'the account is locked for the guessing IP', 'uaip_sm_locked', t_login( 'TST-P-1', '850505081234' ) );
$_SERVER['REMOTE_ADDR'] = '203.0.113.21';
t_check( 'but the member can still log in from elsewhere', $uid, t_login( 'TST-P-1', '850505081234' ) );
unset( $_SERVER['REMOTE_ADDR'] );
t_clear_locks();

// --- Password flag and reset ------------------------------------------------------------
t_check( 'must change after create', 1, Uaip_Sm_Members::get( $id )['must_change_password'] );
wp_set_password( 'Another-Pass-1', $uid );
t_check( 'any password change clears the flag', 0, Uaip_Sm_Members::get( $id )['must_change_password'] );
t_check( 'reset to first password', true, Uaip_Sm_Members::reset_to_initial( $id ) );
t_check( 'flag is back', 1, Uaip_Sm_Members::get( $id )['must_change_password'] );
t_check( 'first password works again', $uid, t_login( 'TST-P-1', '850505081234' ) );
wp_update_user(
	array(
		'ID'        => $uid,
		'user_pass' => 'Profile-Pass-2',
	)
);
t_check( 'a profile password change clears the flag', 0, Uaip_Sm_Members::get( $id )['must_change_password'] );

$user   = get_userdata( $uid );
$member = Uaip_Sm_Members::get( $id );
$rule   = static function ( $new, $confirm = null ) use ( $user, $member ) {
	$r = Uaip_Sm_Portal::check_new_password( $user, $member, $new, null === $confirm ? $new : $confirm );
	return is_wp_error( $r ) ? $r->get_error_code() . ':' . substr( $r->get_error_message(), 0, 12 ) : $r;
};
t_check( 'too short', 'new_password:Use at least', $rule( 'short1' ) );
t_check( 'mismatch', 'confirm_password:The two new ', $rule( 'Long-enough-1', 'Long-enough-2' ) );
t_check( 'IC number refused', 'new_password:Do not use y', $rule( '850505-08-1234' ) );
$long_member              = $member;
$long_member['member_no'] = 'TST-LONG-NUMBER';
$long                     = Uaip_Sm_Portal::check_new_password( $user, $long_member, 'tst long number', 'tst long number' );
t_check( 'membership ID refused', 'new_password', is_wp_error( $long ) ? $long->get_error_code() : $long );
t_check( 'current password refused', 'new_password:Choose a pas', $rule( 'Profile-Pass-2' ) );
t_check( 'good password', true, $rule( 'Kata-Laluan-2026' ) );

// --- Portal rendering -------------------------------------------------------------------
wp_set_current_user( 0 );
$html = do_shortcode( '[uaip_member_portal]' );
t_check( 'logged out: login form', true, false !== strpos( $html, 'name="log"' ) );
t_check( 'login form has a nonce', true, false !== strpos( $html, '_uaip_sm_nonce' ) );

Uaip_Sm_Members::reset_to_initial( $id );
wp_set_current_user( $uid );
$html = do_shortcode( '[uaip_member_portal]' );
t_check( 'first login: only the password form', true, false !== strpos( $html, 'name="new_password"' ) && false === strpos( $html, 'uaip-sm-tabs' ) );
Uaip_Sm_Members::set_must_change( $id, false );

$html = do_shortcode( '[uaip_member_portal]' );
t_check( 'overview: name', true, false !== strpos( $html, 'Portal Contoh' ) );
t_check( 'overview: amount due with currency', true, false !== strpos( $html, 'RM 120.00' ) );
t_check( 'overview: how to pay (HTML kept)', true, false !== strpos( $html, '<strong>Contoh Bank 1234</strong>' ) );
t_check( 'overview: CEU points', true, false !== strpos( $html, '14' ) );
t_check( 'overview: active', true, false !== strpos( $html, 'is-active' ) );

$_GET['tab'] = 'details';
$html        = do_shortcode( '[uaip_member_portal]' );
t_check( 'details: IC masked', true, false !== strpos( $html, '••••••-••-1234' ) && false === strpos( $html, '850505' ) );
t_check( 'details: phone editable', true, false !== strpos( $html, 'name="uaip_sm[phone]"' ) );
t_check( 'details: IC not editable', false, strpos( $html, 'name="uaip_sm[ic_number]"' ) );
t_check( 'details: status not editable', false, strpos( $html, 'name="uaip_sm[status]"' ) );
unset( $_GET['tab'] );

Uaip_Sm_Members::save( array( 'valid_until' => gmdate( 'Y-m-d', strtotime( '+10 days' ) ) ), $id );
t_check( 'expiring soon shown', true, false !== strpos( do_shortcode( '[uaip_member_portal]' ), 'is-expiring' ) );
Uaip_Sm_Members::save( array( 'valid_until' => '2020-01-01' ), $id );
t_check( 'expired shown', true, false !== strpos( do_shortcode( '[uaip_member_portal]' ), 'is-expired' ) );

$s                    = get_option( Uaip_Sm_Settings::OPTION );
$s['portal_password'] = false;
update_option( Uaip_Sm_Settings::OPTION, $s );
t_check( 'password tab can be turned off', false, strpos( do_shortcode( '[uaip_member_portal]' ), 'tab=password' ) );

wp_set_current_user( 1 );
t_check( 'staff without a member record', true, false !== strpos( do_shortcode( '[uaip_member_portal]' ), 'no membership record' ) );
t_check( 'login shortcode when logged in', true, false !== strpos( do_shortcode( '[uaip_member_login]' ), 'You are logged in as' ) );

// --- Restore --------------------------------------------------------------------------
t_cleanup();
t_clear_locks();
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
