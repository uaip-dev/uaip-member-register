<?php
/**
 * Phase 7 tests: email templates, merge tags, welcome email, the daily check (reminders,
 * expired emails, expired role) and sending each email once. Emails are caught, not sent.
 *   cd dev && docker compose run --rm -T cli wp eval-file /uaip-tests/email-test.php
 * Fields, types, settings and emails are backed up and restored; test members use TST-.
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
$GLOBALS['t_mails'] = array();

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
 * Takes the caught emails.
 *
 * @return array<int,array<string,mixed>>
 */
function t_mails() {
	$m                  = $GLOBALS['t_mails'];
	$GLOBALS['t_mails'] = array();
	return $m;
}

/**
 * Recipients of caught emails.
 *
 * @param array<int,array<string,mixed>> $mails Emails.
 * @return array<int,string>
 */
function t_to( $mails ) {
	$out = array();
	foreach ( $mails as $m ) {
		$out[] = implode( ',', (array) $m['to'] );
	}
	return $out;
}

/**
 * A date relative to today (site time).
 *
 * @param int $days Days from today.
 * @return string
 */
function t_day( $days ) {
	return gmdate( 'Y-m-d', strtotime( current_time( 'Y-m-d' ) . ' ' . sprintf( '%+d', $days ) . ' days' ) );
}

add_filter(
	'pre_wp_mail',
	static function ( $r, $atts ) {
		$GLOBALS['t_mails'][] = $atts;
		return true;
	},
	10,
	2
);

require_once ABSPATH . 'wp-admin/includes/user.php';
global $wpdb;

$backup = array();
foreach ( array( Uaip_Sm_Fields::OPTION, Uaip_Sm_Types::OPTION, Uaip_Sm_Settings::OPTION, Uaip_Sm_Emails::OPTION ) as $opt ) {
	$backup[ $opt ] = get_option( $opt, null );
}

/**
 * Removes test members and their accounts.
 */
function t_cleanup() {
	global $wpdb;
	foreach ( array( 'AND parent_id IS NULL', '' ) as $where ) {
		foreach ( $wpdb->get_col( 'SELECT id FROM ' . Uaip_Sm_Install::table( 'members' ) . " WHERE member_no LIKE 'TST-%' {$where}" ) as $id ) {
			Uaip_Sm_Members::delete( (int) $id, true );
		}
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
Uaip_Sm_Fields::save( array_merge( Uaip_Sm_Fields::all(), array_values( $add ) ) );
$types = Uaip_Sm_Types::all();
// The tests use a personal type 'member'; add it if the site (e.g. demo data) has none.
if ( ! in_array( 'member', wp_list_pluck( $types, 'key' ), true ) ) {
	$types[] = array(
		'key'   => 'member',
		'label' => 'Member',
	);
}
foreach ( array_keys( Uaip_Sm_Types::counts() ) as $used ) {
	if ( '' !== $used && ! in_array( $used, wp_list_pluck( $types, 'key' ), true ) ) {
		$types[] = array(
			'key'   => $used,
			'label' => ucfirst( $used ),
		);
	}
}
if ( ! Uaip_Sm_Types::is_company( 'corporate' ) && ! in_array( 'corporate', wp_list_pluck( $types, 'key' ), true ) ) {
	$types[] = array(
		'key'      => 'corporate',
		'label'    => 'Corporate',
		'validity' => 'calendar',
		'company'  => true,
	);
}
Uaip_Sm_Types::save( $types );
update_option(
	Uaip_Sm_Settings::OPTION,
	array(
		'password_mode'  => 'field',
		'password_field' => 'ic_number',
		'expired_role'   => 'subscriber',
		'currency'       => 'RM',
	)
);
delete_option( Uaip_Sm_Emails::OPTION );

// --- Templates --------------------------------------------------------------------------------
$all = Uaip_Sm_Emails::all();
t_check( 'reminder days default', array( 30, 7, 0 ), $all['reminder_days'] );
t_check( 'welcome off by default, others on', array( false, true, true ), array( $all['welcome']['enabled'], $all['reminder']['enabled'], $all['expired']['enabled'] ) );
t_check( 'days cleaned and sorted', array( 60, 14, 1 ), Uaip_Sm_Emails::clean_days( '1, 14,abc, 60, 14, 400' ) );
Uaip_Sm_Emails::save(
	array(
		'reminder'      => array(
			'enabled' => '1',
			'subject' => 'Renew {member_no} by {valid_until}',
			'body'    => $all['reminder']['body'],
		),
		'welcome'       => array(
			'enabled' => '0',
			'subject' => $all['welcome']['subject'],
			'body'    => '',
		),
		'reminder_days' => '30, 7, 0',
	)
);
$stored = get_option( Uaip_Sm_Emails::OPTION );
t_check( 'custom subject stored, default text stored empty', array( 'Renew {member_no} by {valid_until}', '' ), array( $stored['reminder']['subject'], $stored['reminder']['body'] ) );
t_check( 'templates not submitted keep their setting', true, Uaip_Sm_Emails::all()['expired']['enabled'] );
Uaip_Sm_Emails::save( array( 'expired' => array( 'enabled' => '0' ) ) );
t_check( 'unticked (hidden 0) switches off', false, Uaip_Sm_Emails::all()['expired']['enabled'] );
t_check( 'a partial save keeps the custom subject', 'Renew {member_no} by {valid_until}', Uaip_Sm_Emails::all()['reminder']['subject'] );
Uaip_Sm_Emails::save(
	array(
		'reminder'      => array( 'enabled' => '1' ),
		'expired'       => array( 'enabled' => '1' ),
		'certificate'   => array( 'enabled' => '1' ),
		'reminder_days' => '30,7,0',
	)
);

// --- Welcome ----------------------------------------------------------------------------------
t_mails();
$mk = static function ( $no, $extra = array(), $opts = array( 'password' => 'field' ) ) {
	return Uaip_Sm_Members::save(
		array_merge(
			array(
				'member_no' => $no,
				'name'      => $no . ' Contoh',
				'email'     => strtolower( $no ) . '@tst.example.com',
				'type'      => 'member',
			),
			$extra
		),
		0,
		$opts
	);
};
$a = $mk( 'TST-E-1', array( 'ic_number' => '710101-01-0001', 'valid_until' => t_day( 7 ), 'outstanding_fees' => '80' ) );
t_check( 'no welcome email while it is off', array(), t_mails() );
Uaip_Sm_Emails::save(
	array(
		'welcome'       => array( 'enabled' => '1' ),
		'reminder'      => array( 'enabled' => '1' ),
		'expired'       => array( 'enabled' => '1' ),
		'reminder_days' => '30,7,0',
	)
);
$b    = $mk( 'TST-E-2', array( 'ic_number' => '710202-02-0002', 'valid_until' => t_day( 20 ) ) );
$mail = t_mails();
t_check( 'welcome email sent to the new member', array( 'tst-e-2@tst.example.com' ), t_to( $mail ) );
t_check( 'welcome names the login and explains the IC password', true, false !== strpos( $mail[0]['message'], 'Membership ID: TST-E-2' ) && false !== strpos( $mail[0]['message'], 'your IC number, letters and digits only' ) );
t_check( 'welcome never contains the IC number', false, strpos( $mail[0]['message'], '710202' ) );
t_check( 'welcome logged', 'email_sent', Uaip_Sm_Log::for_member( $b )[0]['action'] );

// --- Merge tags -------------------------------------------------------------------------------
$tags = Uaip_Sm_Emails::tags( Uaip_Sm_Members::get( $a ) );
t_check( 'tags: member values', array( 'TST-E-1 Contoh', 'TST-E-1', '7', 'RM 80.00' ), array( $tags['{name}'], $tags['{member_no}'], $tags['{days_left}'], $tags['{outstanding_fees}'] ) );
t_check( 'tags: no sensitive fields', false, isset( $tags['{ic_number}'] ) );
t_check( 'tag help lists fields but not the IC', array( true, false ), array( isset( Uaip_Sm_Emails::tag_help()['{outstanding_fees}'] ), isset( Uaip_Sm_Emails::tag_help()['{ic_number}'] ) ) );

// --- Daily check ------------------------------------------------------------------------------
$c = $mk( 'TST-E-3', array( 'valid_until' => t_day( 40 ) ), array( 'password' => 'none' ) );
$d = $mk( 'TST-E-4', array( 'valid_until' => t_day( 0 ) ), array( 'password' => 'none' ) );
$e = $mk( 'TST-E-5', array( 'valid_until' => t_day( 30 ) ), array( 'password' => 'none' ) );
// Expired yesterday and long ago (set directly, as if time had passed).
$x  = $mk( 'TST-E-6', array( 'valid_until' => t_day( 5 ) ), array( 'password' => 'none' ) );
$y  = $mk( 'TST-E-7', array( 'valid_until' => t_day( 5 ) ), array( 'password' => 'none' ) );
$tm = Uaip_Sm_Install::table( 'members' );
$wpdb->update( $tm, array( 'valid_until' => t_day( -1 ) ), array( 'id' => $x ) );
$wpdb->update( $tm, array( 'valid_until' => t_day( -60 ) ), array( 'id' => $y ) );
$ux = (int) Uaip_Sm_Members::get( $x )['user_id'];
t_check( 'role not yet switched (no save happened)', array( Uaip_Sm_Install::ROLE_MEMBER ), array_values( get_userdata( $ux )->roles ) );

// Company with a primary contact.
$co = $mk(
	'TST-ECO',
	array(
		'type'        => 'corporate',
		'email'       => 'office-e@tst.example.com',
		'valid_until' => t_day( 7 ),
	),
	array( 'password' => 'none' )
);
Uaip_Sm_Members::save(
	array(
		'name'  => 'Primary Contoh',
		'email' => 'primary-e@tst.example.com',
	),
	0,
	array(
		'password'  => 'none',
		'parent_id' => $co,
	)
);
t_mails();

$counts = Uaip_Sm_Cron::run();
$mails  = t_mails();
$to     = t_to( $mails );
sort( $to );
t_check(
	'reminders and expired emails go to the right people',
	array( 'office-e@tst.example.com,primary-e@tst.example.com', 'tst-e-1@tst.example.com', 'tst-e-2@tst.example.com', 'tst-e-4@tst.example.com', 'tst-e-5@tst.example.com', 'tst-e-6@tst.example.com' ),
	$to
);
t_check( 'counts', array( 'roles' => true, 'reminders' => 5, 'expired' => 1 ), array( 'roles' => $counts['roles'] >= 2, 'reminders' => $counts['reminders'], 'expired' => $counts['expired'] ) );
$subjects = array();
foreach ( $mails as $m ) {
	$subjects[ implode( ',', (array) $m['to'] ) ] = $m['subject'];
}
t_check( 'custom subject with merge tags', 'Renew TST-E-1 by ' . Uaip_Sm_Fields::display( Uaip_Sm_Fields::get( 'valid_until' ), t_day( 7 ) ), $subjects['tst-e-1@tst.example.com'] );
t_check( 'expired email', true, false !== strpos( $subjects['tst-e-6@tst.example.com'], 'has expired' ) );
t_check( 'expired member moved to the expired role', array( 'subscriber' ), array_values( get_userdata( $ux )->roles ) );
t_check( 'reminder logged for the member', 'email_sent', Uaip_Sm_Log::for_member( $a )[0]['action'] );

Uaip_Sm_Cron::run();
t_check( 'second run sends nothing', array(), t_mails() );

// Renewal starts reminders again; a later threshold is sent once.
Uaip_Sm_Members::save( array( 'valid_until' => t_day( 6 ) ), $a );
t_mails();
Uaip_Sm_Cron::run();
t_check( 'new expiry date: reminder again', array( 'tst-e-1@tst.example.com' ), t_to( t_mails() ) );
$wpdb->update( $tm, array( 'valid_until' => t_day( 25 ) ), array( 'id' => $c ) );
Uaip_Sm_Cron::run();
t_check( 'within 30 days now: the 30-day reminder', array( 'tst-e-3@tst.example.com' ), t_to( t_mails() ) );

// Switched off: nothing.
Uaip_Sm_Emails::save(
	array(
		'reminder'      => array( 'enabled' => '0' ),
		'expired'       => array( 'enabled' => '0' ),
		'reminder_days' => '30,7,0',
	)
);
$wpdb->update( $tm, array( 'valid_until' => t_day( 3 ) ), array( 'id' => $c ) );
Uaip_Sm_Cron::run();
t_check( 'reminders off: none sent', array(), t_mails() );

// Certificate email is sent when asked, even with the template switched off.
Uaip_Sm_Emails::save( array( 'certificate' => array( 'enabled' => '0' ) ) );
t_check( 'certificate email on request', true, Uaip_Sm_Files::notify( $a ) );
t_check( 'certificate email text', true, false !== strpos( t_mails()[0]['message'], 'A new certificate has been added' ) );

t_check( 'daily check scheduled', true, (bool) wp_next_scheduled( Uaip_Sm_Cron::HOOK ) );
t_check( 'last run recorded', true, is_array( get_option( Uaip_Sm_Cron::LAST_RUN_OPTION ) ) );
t_check( 'sent markers kept in hidden member data', true, is_array( Uaip_Sm_Members::get_meta( $a, 'sent' ) ) );
t_check( 'hidden data not a field value in exports', false, in_array( '_sent', Uaip_Sm_Exporter::default_keys(), true ) );

// --- Restore ----------------------------------------------------------------------------------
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
