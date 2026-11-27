<?php
/**
 * Phase 8 tests: encryption of sensitive fields (on, off, per field), lookups and search on
 * encrypted values, unreadable values, and the WordPress privacy exporter and eraser.
 *   cd dev && docker compose run --rm -T cli wp eval-file /uaip-tests/privacy-test.php
 * The key is defined here for this run only. Options are backed up and restored.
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
 * The raw stored row of a value.
 *
 * @param int    $id  Member.
 * @param string $key Field key.
 * @return array<string,string>|null
 */
function t_raw( $id, $key ) {
	global $wpdb;
	return $wpdb->get_row( $wpdb->prepare( 'SELECT value, lookup FROM %i WHERE member_id = %d AND field_key = %s', Uaip_Sm_Install::table( 'values' ), $id, $key ), ARRAY_A );
}

/**
 * Sets one setting.
 *
 * @param string $key   Setting.
 * @param mixed  $value Value.
 */
function t_setting( $key, $value ) {
	$s         = (array) get_option( Uaip_Sm_Settings::OPTION, array() );
	$s[ $key ] = $value;
	update_option( Uaip_Sm_Settings::OPTION, $s );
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
update_option(
	Uaip_Sm_Settings::OPTION,
	array(
		'password_mode'  => 'field',
		'password_field' => 'ic_number',
	)
);

// --- Without a key ------------------------------------------------------------------------
t_check( 'no key: encryption not available', false, Uaip_Sm_Crypto::available() );
t_setting( 'encrypt_sensitive', true );
t_check( 'no key: the setting stays off', false, Uaip_Sm_Settings::get( 'encrypt_sensitive' ) );

$a = Uaip_Sm_Members::save(
	array(
		'member_no' => 'TST-K-1',
		'name'      => 'Kunci Contoh',
		'email'     => 'kunci@tst.example.com',
		'ic_number' => '720101-01-1111',
		'phone'     => '012-555 1111',
	),
	0,
	array( 'password' => 'field' )
);
t_check( 'stored plain while off', '720101-10-1111' !== t_raw( $a, 'ic_number' )['value'] && '720101-01-1111' === t_raw( $a, 'ic_number' )['value'], true );

// --- With a key ---------------------------------------------------------------------------
define( 'UAIP_SM_KEY', 'test-only-key-for-the-dev-site-0123456789abcdefghijkl' );
t_check( 'key present: available', true, Uaip_Sm_Crypto::available() );
t_setting( 'encrypt_sensitive', false ); // What the settings screen would have stored without a key.
t_setting( 'encrypt_sensitive', true );
t_check( 'switched on', true, Uaip_Sm_Crypto::enabled() );
$raw = t_raw( $a, 'ic_number' );
t_check( 'existing IC encrypted when switched on', true, Uaip_Sm_Crypto::is_encrypted( $raw['value'] ) && false === strpos( $raw['value'], '720101' ) );
t_check( 'lookup is a keyed hash', 0, strpos( $raw['lookup'], Uaip_Sm_Crypto::HASH_PREFIX ) );
t_check( 'non-sensitive field stays plain', '012-555 1111', t_raw( $a, 'phone' )['value'] );
t_check( 'read back decrypted', '720101-01-1111', Uaip_Sm_Members::get( $a )['values']['ic_number'] );
t_check( 'two encryptions of one value differ', true, Uaip_Sm_Crypto::encrypt( 'x' ) !== Uaip_Sm_Crypto::encrypt( 'x' ) );

$b = Uaip_Sm_Members::save(
	array(
		'member_no' => 'TST-K-2',
		'name'      => 'Kedua Contoh',
		'email'     => 'kedua@tst.example.com',
		'ic_number' => '730202-02-2222',
	),
	0,
	array( 'password' => 'field' )
);
t_check( 'new member stored encrypted', true, Uaip_Sm_Crypto::is_encrypted( t_raw( $b, 'ic_number' )['value'] ) );
t_check( 'first password still from the IC', true, wp_check_password( '730202022222', get_userdata( (int) Uaip_Sm_Members::get( $b )['user_id'] )->user_pass ) );
$dup = Uaip_Sm_Members::save(
	array(
		'member_no' => 'TST-K-3',
		'name'      => 'Dup',
		'ic_number' => '730202022222',
	)
);
t_check( 'duplicate IC still refused (written differently)', array( 'ic_number' ), array_keys( (array) $dup->get_error_data()['errors'] ) );
$find = static function ( $term ) {
	return wp_list_pluck( Uaip_Sm_Members::query( array( 'search' => $term ) )['items'], 'member_no' );
};
t_check( 'exact search finds an encrypted IC', array( 'TST-K-2' ), $find( '730202-02-2222' ) );
t_check( 'exact search without dashes too', array( 'TST-K-2' ), $find( '730202022222' ) );
t_check( 'partial search does not reveal it', array(), $find( '730202' ) );
Uaip_Sm_Members::save( array( 'ic_number' => '720101-01-1112' ), $a );
t_check( 'update re-encrypts', array( true, '720101-01-1112' ), array( Uaip_Sm_Crypto::is_encrypted( t_raw( $a, 'ic_number' )['value'] ), Uaip_Sm_Members::get( $a )['values']['ic_number'] ) );

// A field that stops being sensitive is decrypted; marking it again encrypts it.
$fields = Uaip_Sm_Fields::all();
foreach ( $fields as $i => $f ) {
	$fields[ $i ]['original_key'] = $f['key'];
	if ( 'ic_number' === $f['key'] ) {
		$fields[ $i ]['sensitive'] = false;
	}
}
Uaip_Sm_Fields::save( $fields );
t_check( 'not sensitive any more: decrypted', '720101-01-1112', t_raw( $a, 'ic_number' )['value'] );
foreach ( $fields as $i => $f ) {
	if ( 'ic_number' === $f['key'] ) {
		$fields[ $i ]['sensitive'] = true;
	}
}
Uaip_Sm_Fields::save( $fields );
t_check( 'sensitive again: encrypted', true, Uaip_Sm_Crypto::is_encrypted( t_raw( $a, 'ic_number' )['value'] ) );

// Unreadable values.
t_check( 'no key problem', false, Uaip_Sm_Crypto::key_problem() );
$wpdb->update( Uaip_Sm_Install::table( 'values' ), array( 'value' => Uaip_Sm_Crypto::PREFIX . 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA' ), array( 'member_id' => $b, 'field_key' => 'ic_number' ) );
t_check( 'damaged value reads as empty', '', Uaip_Sm_Members::get( $b )['values']['ic_number'] );
t_check( 'and is reported', true, Uaip_Sm_Crypto::key_problem() );
Uaip_Sm_Members::save( array( 'ic_number' => '730202-02-2222' ), $b );

// Switching off decrypts everything.
t_setting( 'encrypt_sensitive', false );
t_check( 'switched off: plain again', array( '720101-01-1112', '730202-02-2222' ), array( t_raw( $a, 'ic_number' )['value'], t_raw( $b, 'ic_number' )['value'] ) );
t_check( 'lookups plain again', '730202022222', t_raw( $b, 'ic_number' )['lookup'] );
t_check( 'switching is logged', 'encryption_off', $wpdb->get_var( $wpdb->prepare( 'SELECT action FROM %i WHERE member_id = 0 ORDER BY id DESC LIMIT 1', Uaip_Sm_Install::table( 'log' ) ) ) );
t_setting( 'encrypt_sensitive', true );

// --- Privacy tools --------------------------------------------------------------------------
$pdf = wp_tempnam( 'uaip-sm' );
file_put_contents( $pdf, "%PDF-1.4\n%%EOF\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
Uaip_Sm_Files::add( $a, $pdf, 'c.pdf', array( 'title' => 'CPI Certificate' ), false );
$exporters = apply_filters( 'wp_privacy_personal_data_exporters', array() );
t_check( 'exporter registered', true, isset( $exporters['uaip-simple-membership'] ) );
$export = Uaip_Sm_Privacy::export( 'kunci@tst.example.com' );
$groups = array_unique( wp_list_pluck( $export['data'], 'group_id' ) );
t_check( 'export has record, certificates and activity', array( 'uaip-sm-member', 'uaip-sm-certificates', 'uaip-sm-activity' ), array_values( $groups ) );
$record = wp_list_pluck( $export['data'][0]['data'], 'value', 'name' );
t_check( 'export gives the person their own IC (decrypted)', '720101-01-1112', $record['IC number'] );
t_check( 'unknown email: nothing', array(), Uaip_Sm_Privacy::export( 'nobody@tst.example.com' )['data'] );

$file_path = Uaip_Sm_Files::path( Uaip_Sm_Files::for_member( $a )[0] );
$erase     = Uaip_Sm_Privacy::erase( 'kunci@tst.example.com' );
t_check( 'erased', array( true, false ), array( $erase['items_removed'], $erase['items_retained'] ) );
t_check( 'record gone', null, Uaip_Sm_Members::get( $a ) );
t_check( 'certificate file gone', false, is_file( $file_path ) );
t_check( 'log kept without details', '{}', $wpdb->get_var( $wpdb->prepare( 'SELECT details FROM %i WHERE member_id = %d ORDER BY id DESC LIMIT 1', Uaip_Sm_Install::table( 'log' ), $a ) ) );

$types = Uaip_Sm_Types::all();
foreach ( array_keys( Uaip_Sm_Types::counts() ) as $used ) {
	if ( '' !== $used && ! in_array( $used, wp_list_pluck( $types, 'key' ), true ) ) {
		$types[] = array(
			'key'   => $used,
			'label' => ucfirst( $used ),
		);
	}
}
if ( ! in_array( 'corporate', wp_list_pluck( $types, 'key' ), true ) ) {
	$types[] = array(
		'key'     => 'corporate',
		'label'   => 'Corporate',
		'company' => true,
	);
}
Uaip_Sm_Types::save( $types );
$co = Uaip_Sm_Members::save(
	array(
		'member_no' => 'TST-K-CO',
		'name'      => 'Syarikat Kunci',
		'email'     => 'kunci-co@tst.example.com',
		'type'      => 'corporate',
	)
);
Uaip_Sm_Members::save(
	array(
		'name'  => 'Staff Kunci',
		'email' => 'staff-k@tst.example.com',
	),
	0,
	array(
		'password'  => 'none',
		'parent_id' => $co,
	)
);
$erase = Uaip_Sm_Privacy::erase( 'kunci-co@tst.example.com' );
t_check( 'company with staff is kept and explained', array( false, true ), array( $erase['items_removed'], $erase['items_retained'] ) );

// --- Restore --------------------------------------------------------------------------------
t_setting( 'encrypt_sensitive', false );
t_cleanup();
foreach ( $backup as $opt => $value ) {
	if ( null === $value ) {
		delete_option( $opt );
	} else {
		update_option( $opt, $value );
	}
}
t_check( 'nothing left encrypted on the dev site', false, (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE value LIKE %s', Uaip_Sm_Install::table( 'values' ), $wpdb->esc_like( Uaip_Sm_Crypto::PREFIX ) . '%' ) ) );

echo "\n{$GLOBALS['t_count']} checks, {$GLOBALS['t_fail']} failed\n";
if ( $GLOBALS['t_fail'] > 0 ) {
	exit( 1 );
}
