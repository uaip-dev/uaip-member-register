<?php
/**
 * Phase 5 tests: certificate storage, type checks, permissions, deletion, bulk ZIP matching
 * and the portal tab. Run on the dev site:
 *   cd dev && docker compose run --rm -T cli wp eval-file /uaip-tests/cert-test.php
 * Fields and settings are backed up and restored; test members use TST- numbers.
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
 * Writes a temporary file.
 *
 * @param string $bytes Content.
 * @return string Path.
 */
function t_file( $bytes ) {
	$path = wp_tempnam( 'uaip-sm-cert' );
	file_put_contents( $path, $bytes );
	return $path;
}

require_once ABSPATH . 'wp-admin/includes/user.php';
require_once ABSPATH . 'wp-admin/includes/file.php';
global $wpdb;

$backup = array();
foreach ( array( Uaip_Sm_Fields::OPTION, Uaip_Sm_Settings::OPTION ) as $opt ) {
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
update_option( Uaip_Sm_Settings::OPTION, array() );

$pdf = "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n";
$png = "\x89PNG\r\n\x1A\n" . str_repeat( "\0", 32 );

$mk = static function ( $no, $email, $extra = array() ) {
	return Uaip_Sm_Members::save(
		array_merge(
			array(
				'member_no'   => $no,
				'name'        => $no . ' Contoh',
				'email'       => $email,
				'valid_until' => '2099-12-31',
			),
			$extra
		),
		0,
		array( 'password' => 'none' )
	);
};
$a = $mk( 'TST-C-1', 'c1@tst.example.com', array( 'certification_no' => 'CPI-0099' ) );
$b = $mk( 'TST-C-2', 'c2@tst.example.com' );
$c = $mk( 'TST-C-3', 'c3@tst.example.com' );

// --- Adding files -------------------------------------------------------------------------
$f1 = Uaip_Sm_Files::add(
	$a,
	t_file( $pdf ),
	'cert.pdf',
	array(
		'title'      => 'CPI Certificate',
		'cert_no'    => 'CPI-0099',
		'issued_on'  => '01/03/2026',
		'expires_on' => '2027-02-28',
	),
	false
);
t_check( 'PDF added', true, is_int( $f1 ) && $f1 > 0 );
$file = Uaip_Sm_Files::get( $f1 );
t_check( 'stored under a random name in the private folder', 1, preg_match( '#^files/[0-9a-f]{32}\.pdf$#', $file['path'] ) );
t_check( 'file is on disk', true, is_file( Uaip_Sm_Files::path( $file ) ) );
t_check( 'type from the content', 'application/pdf', $file['mime'] );
t_check( 'dates parsed', array( '2026-03-01', '2027-02-28' ), array( $file['issued_on'], $file['expires_on'] ) );
t_check( 'files folder is closed', true, file_exists( dirname( Uaip_Sm_Files::path( $file ) ) . '/.htaccess' ) );
t_check( 'PNG added', true, is_int( Uaip_Sm_Files::add( $a, t_file( $png ), 'card.png', array(), false ) ) );
t_check( 'text renamed to .pdf refused', true, is_wp_error( Uaip_Sm_Files::add( $a, t_file( 'hello' ), 'fake.pdf', array(), false ) ) );
t_check( 'PNG renamed to .pdf refused', true, is_wp_error( Uaip_Sm_Files::add( $a, t_file( $png ), 'card.pdf', array(), false ) ) );
t_check( 'PHP file refused', true, is_wp_error( Uaip_Sm_Files::add( $a, t_file( '<?php echo 1;' ), 'x.php', array(), false ) ) );
t_check( 'unknown member refused', true, is_wp_error( Uaip_Sm_Files::add( 999999, t_file( $pdf ), 'x.pdf', array(), false ) ) );
t_check( 'default title', 'Certificate', Uaip_Sm_Files::clean_meta( array() )['title'] );
t_check( 'two files for the member', 2, count( Uaip_Sm_Files::for_member( $a ) ) );

// --- Who may download -----------------------------------------------------------------------
$ma    = Uaip_Sm_Members::get( $a );
$mb    = Uaip_Sm_Members::get( $b );
$owner = get_userdata( (int) $ma['user_id'] );
$other = get_userdata( (int) $mb['user_id'] );
t_check( 'owner may download', true, Uaip_Sm_Files::can_download( $file, $owner ) );
t_check( 'another member may not', false, Uaip_Sm_Files::can_download( $file, $other ) );
t_check( 'logged-out visitor may not', false, Uaip_Sm_Files::can_download( $file, new WP_User( 0 ) ) );
t_check( 'administrator may', true, Uaip_Sm_Files::can_download( $file, get_userdata( 1 ) ) );
$mgr = get_user_by( 'login', 'smmgr' );
if ( $mgr ) {
	t_check( 'membership manager may', true, Uaip_Sm_Files::can_download( $file, $mgr ) );
}
Uaip_Sm_Members::set_must_change( $a, true );
t_check( 'not before choosing a password', false, Uaip_Sm_Files::can_download( $file, $owner ) );
Uaip_Sm_Members::set_must_change( $a, false );
Uaip_Sm_Members::save( array( 'valid_until' => '2020-01-01' ), $a );
t_check( 'expired member may still download by default', true, Uaip_Sm_Files::can_download( $file, $owner ) );
update_option( Uaip_Sm_Settings::OPTION, array( 'cert_hide_expired' => true ) );
t_check( 'not while expired when the setting is on', false, Uaip_Sm_Files::can_download( $file, $owner ) );
wp_set_current_user( $owner->ID );
$_GET['tab'] = 'certificates';
t_check( 'portal tab explains it is hidden', true, false !== strpos( do_shortcode( '[uaip_member_portal]' ), 'available again once your membership is active' ) );
wp_set_current_user( 1 );
Uaip_Sm_Members::save( array( 'valid_until' => '2099-12-31' ), $a );
t_check( 'renewed member may again', true, Uaip_Sm_Files::can_download( $file, $owner ) );

wp_set_current_user( $owner->ID );
$html = do_shortcode( '[uaip_member_portal]' );
t_check( 'portal lists the certificate', true, false !== strpos( $html, 'CPI Certificate' ) && false !== strpos( $html, 'No. CPI-0099' ) );
t_check( 'portal links through the gate', true, false !== strpos( $html, 'uaip_sm_file=' . $f1 ) && false !== strpos( $html, '_wpnonce=' ) );
t_check( 'portal never shows the stored path', false, strpos( $html, $file['path'] ) );
unset( $_GET['tab'] );
t_check( 'download link nonce is per file', true, wp_verify_nonce( wp_parse_args( wp_parse_url( Uaip_Sm_Files::url( $f1 ), PHP_URL_QUERY ) )['_wpnonce'], 'uaip_sm_file_' . $f1 ) > 0 );
wp_set_current_user( 1 );
update_option( Uaip_Sm_Settings::OPTION, array( 'portal_certificates' => false ) );
wp_set_current_user( $owner->ID );
t_check( 'certificates tab can be turned off', false, strpos( do_shortcode( '[uaip_member_portal]' ), 'tab=certificates' ) );
wp_set_current_user( 1 );
update_option( Uaip_Sm_Settings::OPTION, array() );

// --- Deleting -------------------------------------------------------------------------------
$path = Uaip_Sm_Files::path( $file );
t_check( 'delete one file', true, Uaip_Sm_Files::delete( $f1 ) );
t_check( 'gone from disk', false, is_file( $path ) );
$keep = Uaip_Sm_Files::for_member( $a );
$p2   = Uaip_Sm_Files::path( $keep[0] );
Uaip_Sm_Members::delete( $a, true );
t_check( 'deleting the member deletes its files', array( false, 0 ), array( is_file( $p2 ), count( Uaip_Sm_Files::for_member( $a ) ) ) );

// --- Bulk ZIP -------------------------------------------------------------------------------
$a = $mk( 'TST-C-1', 'c1@tst.example.com', array( 'certification_no' => 'CPI-0099' ) );
$zip_path = wp_tempnam( 'uaip-sm-zip' ) . '.zip';
$zip      = new ZipArchive();
$zip->open( $zip_path, ZipArchive::CREATE | ZipArchive::OVERWRITE );
$zip->addFromString( 'TST-C-1.pdf', $pdf );
$zip->addFromString( 'sub/folder/tst-c-2.PDF', $pdf );
$zip->addFromString( 'TST C 3.pdf', $pdf );
$zip->addFromString( '../../evil.pdf', $pdf );
$zip->addFromString( 'UNKNOWN-9.pdf', $pdf );
$zip->addFromString( '__MACOSX/._TST-C-1.pdf', 'junk' );
$zip->addFromString( '.hidden.pdf', $pdf );
$zip->addFromString( 'notes.txt', 'hello' );
$zip->addFromString( 'TST-C-2.png', 'not really a png' );
$zip->close();

t_check( 'not a .zip refused', true, is_wp_error( Uaip_Sm_Cert_Zip::start( t_file( 'x' ), 'x.rar', false ) ) );
$token = Uaip_Sm_Cert_Zip::start( $zip_path, 'certs.zip', false );
t_check( 'ZIP unpacked', true, is_string( $token ) );
$state = Uaip_Sm_Cert_Zip::get( $token );
t_check( 'only certificate files kept, paths dropped', array( 'TST-C-1.pdf', 'tst-c-2.PDF', 'TST-C-3.pdf', 'evil.pdf', 'UNKNOWN-9.pdf', 'TST-C-2.png' ), wp_list_pluck( $state['files'], 'name' ) );
t_check( 'unpacked inside the private folder', true, false !== strpos( $state['dir'], '/uaip-member-register/imports/zip-' ) );
$rows = Uaip_Sm_Cert_Zip::preview( $state, 'member_no' );
$got  = array();
foreach ( $rows as $r ) {
	$got[ $r['name'] ] = $r['member'] ? $r['member']['member_no'] : null;
}
t_check(
	'matched by membership ID (case and spaces forgiven)',
	array(
		'TST-C-1.pdf'   => 'TST-C-1',
		'tst-c-2.PDF'   => 'TST-C-2',
		'TST-C-3.pdf'   => 'TST-C-3',
		'evil.pdf'      => null,
		'UNKNOWN-9.pdf' => null,
		'TST-C-2.png'   => 'TST-C-2',
	),
	$got
);
$counts = Uaip_Sm_Cert_Zip::commit(
	$token,
	array(
		'match'         => 'member_no',
		'title'         => 'CPI Certificate',
		'expires_on'    => '2027-12-31',
		'cert_no_field' => 'certification_no',
	)
);
t_check(
	'ZIP added (fake PNG refused)',
	array(
		'added'     => 3,
		'unmatched' => 2,
		'failed'    => 1,
		'notified'  => 0,
	),
	$counts
);
$fa = Uaip_Sm_Files::for_member( $a );
t_check( 'title, expiry and certificate no. from a field', array( 'CPI Certificate', '2027-12-31', 'CPI-0099' ), array( $fa[0]['title'], $fa[0]['expires_on'], $fa[0]['cert_no'] ) );
t_check( 'batch folder removed', false, is_dir( $state['dir'] ) );
t_check( 'batch forgotten', null, Uaip_Sm_Cert_Zip::get( $token ) );

// Match by a field, replacing the certificate with the same title.
$zip_path2 = wp_tempnam( 'uaip-sm-zip' ) . '.zip';
$zip       = new ZipArchive();
$zip->open( $zip_path2, ZipArchive::CREATE | ZipArchive::OVERWRITE );
$zip->addFromString( 'cpi-0099.pdf', $pdf );
$zip->close();
$token2 = Uaip_Sm_Cert_Zip::start( $zip_path2, 'certs2.zip', false );
t_check( 'match fields offer the certification number', true, isset( Uaip_Sm_Cert_Zip::match_fields()['certification_no'] ) );
$rows2 = Uaip_Sm_Cert_Zip::preview( Uaip_Sm_Cert_Zip::get( $token2 ), 'certification_no' );
t_check( 'matched by certification number', 'TST-C-1', $rows2[0]['member'] ? $rows2[0]['member']['member_no'] : null );
$old_path = Uaip_Sm_Files::path( $fa[0] );
Uaip_Sm_Cert_Zip::commit(
	$token2,
	array(
		'match'   => 'certification_no',
		'title'   => 'CPI Certificate',
		'replace' => true,
	)
);
$fa2 = Uaip_Sm_Files::for_member( $a );
t_check( 'replaced, not added', array( 1, false ), array( count( $fa2 ), is_file( $old_path ) ) );

// Old unpacked batches are cleaned up.
$old = Uaip_Sm_Storage::dir( 'imports' ) . 'zip-old/';
wp_mkdir_p( $old );
file_put_contents( $old . '0000.pdf', $pdf );
touch( $old, time() - 2 * DAY_IN_SECONDS );
Uaip_Sm_Storage::clean( 'imports', DAY_IN_SECONDS );
t_check( 'old batch folders removed', false, is_dir( $old ) );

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
