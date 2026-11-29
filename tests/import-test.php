<?php
/**
 * Phase 4 tests: CSV reading, column guessing, spreadsheet quirks, dry run and import,
 * re-import, options, and safe export cells. Run on the dev site:
 *   cd dev && docker compose run --rm -T cli wp eval-file /uaip-tests/import-test.php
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
 * Writes a temporary CSV file.
 *
 * @param string $content Bytes.
 * @return string Path.
 */
function t_csv( $content ) {
	$path = wp_tempnam( 'uaip-sm-test.csv' );
	file_put_contents( $path, $content );
	return $path;
}

/**
 * Runs a mode to the end.
 *
 * @param string $token Token.
 * @param string $mode  Mode.
 * @return array<string,mixed>
 */
function t_run( $token, $mode ) {
	for ( $i = 0; $i < 100; $i++ ) {
		$p = Uaip_Sm_Importer::batch( $token, $mode );
		if ( is_wp_error( $p ) || $p['done'] ) {
			return $p;
		}
	}
	return $p;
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
// The test's own types, plus every type that dev-site members (e.g. sample data) still use.
$types = array(
	array( 'key' => 'member', 'label' => '', 'validity' => '12', 'pattern' => '' ),
	array( 'key' => 'individual', 'label' => 'Individual', 'validity' => '12', 'pattern' => '' ),
	array( 'key' => 'tst_annual', 'label' => 'Annual', 'validity' => 'calendar', 'pattern' => '' ),
);
foreach ( Uaip_Sm_Types::all() as $t ) {
	if ( ! in_array( $t['key'], wp_list_pluck( $types, 'key' ), true ) && ! empty( Uaip_Sm_Types::counts()[ $t['key'] ] ) ) {
		$types[] = $t;
	}
}
t_check( 'types saved', true, Uaip_Sm_Types::save( $types ) );
update_option(
	Uaip_Sm_Settings::OPTION,
	array(
		'password_mode'  => 'field',
		'password_field' => 'ic_number',
	)
);

// --- CSV reading ----------------------------------------------------------------------
$m = Uaip_Sm_Csv::inspect( t_csv( "\xEF\xBB\xBFName;Email\nA;a@x.com\n" ) );
t_check( 'semicolon separated with BOM', array( ';', array( 'Name', 'Email' ) ), array( $m['delimiter'], $m['headers'] ) );
$m = Uaip_Sm_Csv::inspect( t_csv( "Name\tEmail\n" ) );
t_check( 'tab separated', "\t", $m['delimiter'] );
$p = t_csv( "Name,City\n\"Caf\xE9, Lim\",Ipoh\n\n,\nB,KL\n" );
$m = Uaip_Sm_Csv::inspect( $p );
t_check( 'Windows-1252 detected', 'Windows-1252', $m['encoding'] );
$r = Uaip_Sm_Csv::read_rows( $p, $m, $m['data_offset'], 10 );
t_check( 'converted to UTF-8, quoted comma kept, blank rows skipped', array( array( 'Café, Lim', 'Ipoh' ), array( 'B', 'KL' ) ), $r['rows'] );
t_check( 'row count', 2, Uaip_Sm_Csv::count_rows( $p, $m ) );

t_check(
	'column guess (Malay titles)',
	array( 'member_no', 'name', 'email', 'ic_number', 'phone', 'type', 'valid_until', 'outstanding_fees', '' ),
	Uaip_Sm_Importer::guess( array( 'No Ahli', 'Nama', 'Emel', 'No. K/P', 'No HP', 'Jenis', 'Tarikh Tamat', 'Outstanding fees', 'Catatan' ) )
);
t_check( 'column guess (more Malay headings)', array( 'member_no', 'phone', 'ceu_points', 'outstanding_fees', 'invoice_no' ), Uaip_Sm_Importer::guess( array( 'No. Keahlian', 'No. Telefon', 'Mata CEU', 'Tunggakan', 'No. Invois' ) ) );
t_check( 'column guess (labels, no duplicates)', array( 'member_no', 'name', '' ), Uaip_Sm_Importer::guess( array( 'Membership ID', 'Name', 'Full name' ) ) );

t_check( 'formula made harmless', "'=SUM(A1)", Uaip_Sm_Csv::safe_cell( '=SUM(A1)' ) );
t_check( 'at sign made harmless', "'@cmd", Uaip_Sm_Csv::safe_cell( '@cmd' ) );
t_check( 'plus formula made harmless', "'+cmd|'/c calc'!A0", Uaip_Sm_Csv::safe_cell( "+cmd|'/c calc'!A0" ) );
t_check( 'phone number kept', '+60 12-345 6789', Uaip_Sm_Csv::safe_cell( '+60 12-345 6789' ) );
t_check( 'negative amount kept', '-15.50', Uaip_Sm_Csv::safe_cell( '-15.50' ) );

t_check( 'date 31-12-2026', '2026-12-31', Uaip_Sm_Fields::parse_date( '31-12-2026' ) );
t_check( 'date 31 Dec 2026', '2026-12-31', Uaip_Sm_Fields::parse_date( '31 Dec 2026' ) );
t_check( 'Malay month 5 Mac 2026', '2026-03-05', Uaip_Sm_Fields::parse_date( '5 Mac 2026' ) );
t_check( 'unknown month refused', null, Uaip_Sm_Fields::parse_date( '5 Foo 2026' ) );

// --- Import ---------------------------------------------------------------------------
$existing = Uaip_Sm_Members::save(
	array(
		'member_no' => 'TST-E-1',
		'name'      => 'Existing Contoh',
		'email'     => 'existing@tst.example.com',
		'phone'     => '012-000 0000',
		'ic_number' => '800808-08-8888',
	),
	0,
	array( 'password' => 'none' )
);
$same     = Uaip_Sm_Members::save(
	array(
		'member_no' => 'TST-E-2',
		'name'      => 'Same Contoh',
		'email'     => 'same@tst.example.com',
		'type'      => 'individual',
	),
	0,
	array( 'password' => 'none' )
);

$serial = (string) ( 25569 + (int) ( strtotime( '2027-06-30 UTC' ) / DAY_IN_SECONDS ) );
$csv    = implode(
	"\r\n",
	array(
		'No Ahli,Nama,Emel,No KP,No HP,Jenis,Tarikh Tamat,Outstanding fees,Status',
		'TST-N-1,Ahmad Contoh,ahmad@tst.example.com,900101-10-5678,012-111 1111,Individual,31/12/2027,"RM 1,250.00",Aktif',
		'TST-N-2,Budi Contoh,budi@tst.example.com,50101101234,,tst_annual,' . $serial . ',,',
		'TST-N-1,Dup Contoh,dup@tst.example.com,910101-10-1111,,,,,',
		'TST-N-3,Bad Email,not-an-email,920202-10-2222,,,,,',
		'TST-E-1,Existing Contoh,existing@tst.example.com,,019-999 9999,,,,',
		'TST-E-2,Same Contoh,same@tst.example.com,,,Individual,,,',
		'TST-N-4,Sci Contoh,sci@tst.example.com,9.00101E+11,,,,,',
		'TST-N-5,No IC,noic@tst.example.com,,,,,,',
		'TST-N-6,Bad Type,type@tst.example.com,930303-10-3333,,Platinum,,,',
		',Nobody,nobody@tst.example.com,940404-10-4444,,,,,',
	)
) . "\r\n";

$token = Uaip_Sm_Importer::start( t_csv( $csv ), 'members.csv', false );
t_check( 'import started', true, is_string( $token ) );
$state = Uaip_Sm_Importer::get( $token );
t_check( 'rows counted', 10, $state['total'] );
t_check( 'file kept in the private folder', true, false !== strpos( $state['file'], '/uaip-member-register/imports/' ) );
t_check( 'private folder is closed', true, file_exists( dirname( $state['file'] ) . '/.htaccess' ) && file_exists( dirname( dirname( $state['file'] ) ) . '/.htaccess' ) );
t_check( 'not .csv refused', true, is_wp_error( Uaip_Sm_Importer::start( t_csv( 'a' ), 'members.xlsx', false ) ) );
t_check( 'header-only file refused', true, is_wp_error( Uaip_Sm_Importer::start( t_csv( "Name,Email\n" ), 'x.csv', false ) ) );
t_check( 'run before check refused', true, is_wp_error( Uaip_Sm_Importer::batch( $token, 'run' ) ) );

$mapping = $state['mapping'];
$bad     = $mapping;
$bad[1]  = 'member_no';
t_check( 'two columns for one field refused', true, is_wp_error( Uaip_Sm_Importer::configure( $token, $bad, array() ) ) );
$bad    = $mapping;
$bad[0] = '';
t_check( 'match column required', true, is_wp_error( Uaip_Sm_Importer::configure( $token, $bad, array() ) ) );
t_check(
	'configured',
	true,
	Uaip_Sm_Importer::configure(
		$token,
		$mapping,
		array(
			'match'        => 'member_no',
			'existing'     => 'update',
			'empty'        => 'keep',
			'password'     => 'field',
			'default_type' => 'member',
		)
	)
);

$before = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Uaip_Sm_Install::table( 'members' ) );
$check  = t_run( $token, 'check' );
t_check(
	'dry run counts',
	array(
		'created'   => 2,
		'updated'   => 1,
		'unchanged' => 1,
		'skipped'   => 0,
		'errors'    => 6,
	),
	$check['counts']
);
t_check( 'dry run saves nothing', $before, (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Uaip_Sm_Install::table( 'members' ) ) );
$issues = array();
foreach ( $check['issues'] as $i ) {
	$issues[ $i['row'] ] = $i['message'];
}
t_check( 'duplicate in the file', 'Same Membership ID as row 2.', isset( $issues[4] ) ? $issues[4] : '' );
t_check( 'bad email reported', true, isset( $issues[5] ) && false !== strpos( $issues[5], 'not a valid email' ) );
t_check( 'Excel E+ number reported', true, isset( $issues[8] ) && false !== strpos( $issues[8], '9.0E+11' ) );
t_check( 'missing first password reported', 'No IC number for the first password.', isset( $issues[9] ) ? $issues[9] : '' );
t_check( 'unknown type reported', true, isset( $issues[10] ) && false !== strpos( $issues[10], 'Membership type' ) );
t_check( 'missing ID reported', 'No Membership ID in this row.', isset( $issues[11] ) ? $issues[11] : '' );

$run = t_run( $token, 'run' );
t_check( 'import counts match the dry run', $check['counts'], $run['counts'] );
t_check( 'file deleted after import', false, file_exists( $state['file'] ) );

$n1 = Uaip_Sm_Members::find_by_member_no( 'TST-N-1' );
t_check( 'type by label', 'individual', $n1['type'] );
t_check( 'date d/m/Y', '2027-12-31', $n1['valid_until'] );
t_check( 'money with RM and comma', '1250.00', $n1['values']['outstanding_fees'] );
t_check( 'first password from IC', true, wp_check_password( '900101105678', get_userdata( (int) $n1['user_id'] )->user_pass ) );
t_check( 'must change password', 1, $n1['must_change_password'] );
t_check( 'logged as import', true, false !== strpos( Uaip_Sm_Log::describe( Uaip_Sm_Log::for_member( (int) $n1['id'] )[ count( Uaip_Sm_Log::for_member( (int) $n1['id'] ) ) - 1 ] ), '(CSV import)' ) );
$n2 = Uaip_Sm_Members::find_by_member_no( 'TST-N-2' );
t_check( 'leading zero of MyKad restored', '050101-10-1234', $n2['values']['ic_number'] );
t_check( 'Excel date number', '2027-06-30', $n2['valid_until'] );
t_check( 'type by key', 'tst_annual', $n2['type'] );
$e1 = Uaip_Sm_Members::get( $existing );
t_check( 'existing member updated', '019-999 9999', $e1['values']['phone'] );
t_check( 'empty cell kept the old value', '800808-08-8888', $e1['values']['ic_number'] );
t_check( 'existing member password untouched', 0, $e1['must_change_password'] );

// The same file again: nothing new.
$token2 = Uaip_Sm_Importer::start( t_csv( $csv ), 'members.csv', false );
Uaip_Sm_Importer::configure( $token2, Uaip_Sm_Importer::get( $token2 )['mapping'], array( 'password' => 'field', 'existing' => 'skip' ) );
$again = t_run( $token2, 'check' );
t_check( 'second import with "leave existing": all skipped or errors', array( 0, 0, 5 ), array( $again['counts']['created'], $again['counts']['updated'], $again['counts']['skipped'] ) );
Uaip_Sm_Importer::discard( $token2 );

// Clearing empty cells, matching by email.
$token3 = Uaip_Sm_Importer::start( t_csv( "Email,Phone\nexisting@tst.example.com,\n" ), 'x.csv', false );
Uaip_Sm_Importer::configure( $token3, Uaip_Sm_Importer::get( $token3 )['mapping'], array( 'match' => 'email', 'empty' => 'clear' ) );
t_run( $token3, 'check' );
$r3 = t_run( $token3, 'run' );
t_check( 'match by email, clear empty', array( 1, false ), array( $r3['counts']['updated'], isset( Uaip_Sm_Members::get( $existing )['values']['phone'] ) ) );

// Another user cannot use the import.
$token4 = Uaip_Sm_Importer::start( t_csv( "Membership ID,Name\nTST-Z,Z\n" ), 'x.csv', false );
wp_set_current_user( 0 );
t_check( 'import belongs to its user', null, Uaip_Sm_Importer::get( $token4 ) );
wp_set_current_user( 1 );
Uaip_Sm_Importer::discard( $token4 );

// --- Export rows --------------------------------------------------------------------------
$q = Uaip_Sm_Members::query( array( 'ids' => array( $existing, $same ) ) );
t_check( 'query by ids', array( 'TST-E-1', 'TST-E-2' ), wp_list_pluck( $q['items'], 'member_no' ) );
t_check( 'export leaves sensitive fields out by default', false, in_array( 'ic_number', Uaip_Sm_Exporter::default_keys(), true ) );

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
