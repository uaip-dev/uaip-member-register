<?php
/**
 * Templates and sample data: each template sets up its fields and types (only adding what is
 * missing), sample members load into an empty register only, nothing is emailed to them,
 * and "Remove sample data" deletes exactly the samples and their accounts.
 *   cd dev && docker compose run --rm -T cli wp eval-file /uaip-tests/templates-test.php
 * Deletes every member on the dev site (like reset-test.php); fields, types, settings and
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
$member_users = get_users(
	array(
		'role'   => Uaip_Sm_Install::ROLE_MEMBER,
		'fields' => 'ID',
	)
);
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

// Every attempt to send mail is counted (the loader short-circuits it after this filter).
$GLOBALS['t_mails'] = 0;
add_filter(
	'pre_wp_mail',
	static function ( $r ) {
		++$GLOBALS['t_mails'];
		return $r;
	},
	0
);

// --- Templates ------------------------------------------------------------------------------
$core = array( 'member_no', 'name', 'email', 'type', 'status', 'valid_until', 'joined_on' );
t_check( 'five templates', array( 'professional', 'ngo', 'club', 'alumni', 'trade' ), array_keys( Uaip_Sm_Templates::all() ) );
foreach ( Uaip_Sm_Templates::KEYS as $key ) {
	Uaip_Sm_Reset::run();
	$tpl = Uaip_Sm_Templates::get( $key );
	$r   = Uaip_Sm_Templates::apply( $key );
	t_check( "$key: applied", false, is_wp_error( $r ) );
	t_check( "$key: fields", array_merge( $core, wp_list_pluck( $tpl['fields'], 'key' ) ), wp_list_pluck( Uaip_Sm_Fields::all(), 'key' ) );
	t_check( "$key: default type replaced by the template's", wp_list_pluck( $tpl['types'], 'key' ), Uaip_Sm_Types::keys() );
	t_check( "$key: currency RM", 'RM', Uaip_Sm_Settings::get( 'currency' ) );
	t_check(
		"$key: applying again adds nothing",
		array(
			'fields' => 0,
			'types'  => 0,
		),
		Uaip_Sm_Templates::apply( $key )
	);
}

// A template on top of another keeps what is there and adds the rest.
Uaip_Sm_Reset::run();
Uaip_Sm_Templates::apply( 'alumni' );
$s             = (array) get_option( Uaip_Sm_Settings::OPTION, array() );
$s['currency'] = 'USD';
update_option( Uaip_Sm_Settings::OPTION, $s );
$r = Uaip_Sm_Templates::apply( 'ngo' );
t_check( 'second template adds only missing types', array( 'ordinary', 'life', 'associate' ), Uaip_Sm_Types::keys() );
t_check( 'second template adds only missing fields', 6, $r['fields'] );
t_check( 'a chosen currency is kept', 'USD', Uaip_Sm_Settings::get( 'currency' ) );
t_check( 'unknown template refused', true, is_wp_error( Uaip_Sm_Templates::apply( 'nope' ) ) );

// --- Sample members ------------------------------------------------------------------------
foreach ( Uaip_Sm_Templates::KEYS as $key ) {
	Uaip_Sm_Reset::run();
	$GLOBALS['t_mails'] = 0;
	$r                  = Uaip_Sm_Samples::load( $key );
	t_check( "$key: samples loaded", false, is_wp_error( $r ) );
	if ( is_wp_error( $r ) ) {
		echo '  ' . $r->get_error_message() . ' ' . wp_json_encode( $r->get_error_data() ) . "\n";
		continue;
	}
	t_check( "$key: at least 8 records", true, $r['members'] >= 8 );
	t_check( "$key: certificates", true, $r['files'] >= 4 );
	t_check( "$key: no email sent while loading", 0, $GLOBALS['t_mails'] );
	t_check( "$key: all records tagged", $r['members'] + $r['staff'], count( Uaip_Sm_Samples::ids() ) );
	$counts = Uaip_Sm_Members::status_counts();
	t_check( "$key: active and expired members", true, $counts['active'] > 0 && $counts['expired'] > 0 && $counts['pending'] > 0 );
	if ( in_array( $key, array( 'professional', 'trade' ), true ) ) {
		t_check( "$key: companies with staff logins", true, $r['staff'] >= 3 );
	}
	$info = Uaip_Sm_Samples::info();
	t_check( "$key: password not stored", false, isset( $info['password'] ) );
	t_check( "$key: password derived again", $r['password'], Uaip_Sm_Samples::password() );
	$user = false;
	foreach ( Uaip_Sm_Samples::ids() as $sid ) {
		$row = Uaip_Sm_Members::get( $sid );
		if ( $row['user_id'] ) {
			$user = get_userdata( (int) $row['user_id'] );
		}
	}
	t_check( "$key: sample login works", true, $user && wp_check_password( $r['password'], $user->user_pass, $user->ID ) );
	t_check( "$key: sample address is made up", true, $user && str_ends_with( $user->user_email, '@' . Uaip_Sm_Samples::DOMAIN ) );
	t_check( "$key: second load refused while there are members", true, is_wp_error( Uaip_Sm_Samples::load( $key ) ) );
}

// Emails to samples are skipped; a real member added next to them stays when they are removed.
$GLOBALS['t_mails'] = 0;
$sample             = Uaip_Sm_Members::get( Uaip_Sm_Samples::ids()[ count( Uaip_Sm_Samples::ids() ) - 1 ] );
t_check( 'no email to a sample member', false, Uaip_Sm_Emails::send( 'welcome', $sample, true ) );
t_check( 'not even attempted', 0, $GLOBALS['t_mails'] );
$real = Uaip_Sm_Members::save(
	array(
		'member_no' => 'TPL-1',
		'name'      => 'Real Contoh',
		'email'     => 'real@tpl.example.com',
		'type'      => 'associate',
	),
	0,
	array( 'password' => 'none' )
);
t_check( 'real member added', true, is_int( $real ) );
$real_user    = (int) Uaip_Sm_Members::get( $real )['user_id'];
$sample_users = get_users(
	array(
		'meta_key' => Uaip_Sm_Samples::USER_META,
		'fields'   => 'ID',
	)
);
t_check( 'sample accounts marked', true, count( $sample_users ) > 0 );
$types_before = Uaip_Sm_Types::keys();

$removed = Uaip_Sm_Samples::remove();
t_check( 'every sample removed', count( $sample_users ) > 0 && $removed >= count( $sample_users ), true );
t_check( 'no samples left', array(), Uaip_Sm_Samples::ids() );
t_check( 'real member kept', true, null !== Uaip_Sm_Members::get( $real ) );
t_check( 'real account kept', true, false !== get_userdata( $real_user ) );
t_check( 'sample accounts deleted', array(), get_users( array( 'meta_key' => Uaip_Sm_Samples::USER_META, 'fields' => 'ID' ) ) );
t_check( 'sample log entries removed', 0, (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE member_id <> %d AND member_id NOT IN (SELECT id FROM %i)', Uaip_Sm_Install::table( 'log' ), 0, Uaip_Sm_Install::table( 'members' ) ) ) - (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE action = 'member_deleted'", Uaip_Sm_Install::table( 'log' ) ) ) );
t_check( 'fields and types kept', $types_before, Uaip_Sm_Types::keys() );
t_check( 'info cleared', array(), Uaip_Sm_Samples::info() );
Uaip_Sm_Members::delete( $real, true );

// Start over also deletes sample accounts (instead of keeping them as Subscribers).
Uaip_Sm_Reset::run();
Uaip_Sm_Samples::load( 'club' );
Uaip_Sm_Reset::run();
t_check( 'start over deletes sample accounts', array(), get_users( array( 'meta_key' => Uaip_Sm_Samples::USER_META, 'fields' => 'ID' ) ) );
t_check( 'start over clears sample info', false, get_option( Uaip_Sm_Samples::OPTION ) );

echo "\n{$GLOBALS['t_count']} checks, {$GLOBALS['t_fail']} failed\n";
if ( $GLOBALS['t_fail'] > 0 ) {
	exit( 1 );
}
