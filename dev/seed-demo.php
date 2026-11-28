<?php
/**
 * Fills the dev site with a fictional association so every feature can be looked at.
 * All names, numbers and companies are made up. Removes every existing member first.
 *
 * Usage (from dev/): docker compose run --rm -T cli wp eval-file /uaip-dev/seed-demo.php <password>
 * Every demo login gets <password>, except the "first login" member, whose password is
 * their IC number (digits only) and who must choose a new one.
 *
 * @package UaipSimpleMembership
 */

// phpcs:disable

$demo_pass = isset( $args[0] ) ? (string) $args[0] : '';
if ( strlen( $demo_pass ) < 8 ) {
	WP_CLI::error( 'Pass a demo password of at least 8 characters.' );
}
wp_set_current_user( 1 );
require_once ABSPATH . 'wp-admin/includes/user.php';
global $wpdb;

// --- Clean slate ----------------------------------------------------------------------------
foreach ( array( 'AND parent_id IS NOT NULL', '' ) as $w ) {
	foreach ( $wpdb->get_col( "SELECT id FROM {$wpdb->prefix}uaip_sm_members WHERE 1=1 {$w}" ) as $id ) {
		Uaip_Sm_Members::delete( (int) $id, true );
	}
}
foreach ( get_users( array( 'role__in' => array( 'uaip_sm_member', 'subscriber' ) ) ) as $u ) {
	if ( ! in_array( $u->user_login, array( 'smmem', 'smmgr' ), true ) ) {
		wp_delete_user( $u->ID );
	}
}
$wpdb->query( "TRUNCATE {$wpdb->prefix}uaip_sm_log" );

// --- Settings, fields, types ----------------------------------------------------------------
update_option( 'blogname', 'Persatuan Profesional Contoh Malaysia' );
update_option( 'blogdescription', 'A fictional association for trying out UAIP Simple Membership' );

$settings = get_option( 'uaip_sm_settings', array() );
update_option(
	'uaip_sm_settings',
	array_merge(
		(array) $settings,
		array(
			'portal_page'       => (int) ( get_page_by_path( 'member-portal' ) ? get_page_by_path( 'member-portal' )->ID : 0 ),
			'login_identifier'  => 'both',
			'password_mode'     => 'field',
			'password_field'    => 'ic_number',
			'expired_role'      => 'subscriber',
			'currency'          => 'RM',
			'portal_details'    => true,
			'portal_password'   => true,
			'portal_certificates' => true,
			'cert_hide_expired' => false,
			'pay_instructions'  => "Pay by bank transfer to Persatuan Profesional Contoh Malaysia, Contoh Bank 1234-5678-9012, quoting your membership ID.\nSend the receipt to secretariat@contoh.example.org.",
		)
	)
);

$fields = array_values(
	array_filter(
		Uaip_Sm_Fields::all(),
		function ( $f ) {
			return in_array( $f['key'], array( 'member_no', 'name', 'email', 'type', 'status', 'valid_until', 'joined_on' ), true );
		}
	)
);
$extra = static function ( $key, $label, $type, $more = array() ) {
	return array_merge(
		array(
			'key' => $key, 'label' => $label, 'type' => $type, 'required' => false, 'unique' => false,
			'options' => array(), 'help' => '', 'types' => array(), 'visibility' => 'member_view',
			'sensitive' => false, 'searchable' => false, 'list' => false, 'format' => '', 'scope' => 'person',
		),
		$more
	);
};
$fields   = array_merge( $fields, Uaip_Sm_Fields::preset_professional() );
$fields[] = $extra( 'contact_heading', 'Contact', 'heading' );
$fields[] = $extra( 'state', 'State', 'select', array( 'visibility' => 'member_edit', 'list' => true, 'options' => array( 'Johor', 'Kedah', 'Kelantan', 'Melaka', 'Negeri Sembilan', 'Pahang', 'Perak', 'Perlis', 'Pulau Pinang', 'Sabah', 'Sarawak', 'Selangor', 'Terengganu', 'W.P. Kuala Lumpur', 'W.P. Putrajaya', 'W.P. Labuan' ) ) );
$fields[] = $extra( 'address', 'Mailing address', 'textarea', array( 'visibility' => 'member_edit' ) );
$fields[] = $extra( 'employer', 'Employer', 'text', array( 'visibility' => 'member_edit', 'searchable' => true ) );
$fields[] = $extra( 'website', 'Company website', 'url', array( 'scope' => 'company', 'types' => array( 'corporate' ) ) );
$fields[] = $extra( 'newsletter', 'Receives the newsletter', 'checkbox', array( 'visibility' => 'member_edit' ) );
$fields[] = $extra( 'notes', 'Secretariat notes', 'textarea', array( 'visibility' => 'admin', 'help' => 'Only membership staff see this.' ) );
$r = Uaip_Sm_Fields::save( $fields );
if ( is_wp_error( $r ) ) {
	WP_CLI::error( 'Fields: ' . wp_json_encode( $r->get_error_data() ?: $r->get_error_message() ) );
}

$r = Uaip_Sm_Types::save(
	array(
		array( 'key' => 'ordinary', 'label' => 'Ordinary Member', 'validity' => '12', 'pattern' => 'PPC-{####}' ),
		array( 'key' => 'fellow', 'label' => 'Fellow', 'validity' => '36', 'pattern' => 'PPC-F{###}' ),
		array( 'key' => 'student', 'label' => 'Student', 'validity' => 'calendar', 'pattern' => 'PPC-S{###}' ),
		array( 'key' => 'corporate', 'label' => 'Corporate', 'validity' => '12', 'pattern' => 'PPC-C{###}', 'company' => true ),
	)
);
if ( is_wp_error( $r ) ) {
	WP_CLI::error( 'Types: ' . $r->get_error_message() );
}

// --- Members ---------------------------------------------------------------------------------
$d = static function ( $offset ) {
	return gmdate( 'Y-m-d', strtotime( current_time( 'Y-m-d' ) . ' ' . $offset ) );
};
$made = array();
$add  = static function ( $values, $opts = array() ) use ( &$made, $demo_pass ) {
	$id = Uaip_Sm_Members::save( $values, 0, $opts + array( 'password' => 'none' ) );
	if ( is_wp_error( $id ) ) {
		WP_CLI::error( ( $values['member_no'] ?? $values['name'] ) . ': ' . wp_json_encode( $id->get_error_data() ?: $id->get_error_message() ) );
	}
	$row = Uaip_Sm_Members::get( $id );
	if ( empty( $opts['first_login'] ) && $row['user_id'] ) {
		wp_set_password( $demo_pass, (int) $row['user_id'] );
		Uaip_Sm_Members::set_must_change( $id, false );
	}
	$made[ $row['member_no'] ] = $id;
	return $id;
};

// [member_no, name, type, valid_until offset, status, ic, state, employer, fees, ceu, cert no, joined offset]
$people = array(
	array( 'PPC-0001', 'Aminah binti Yusof', 'ordinary', '+8 months', 'active', '780312-10-5524', 'Selangor', 'Contoh Engineering Sdn. Bhd.', '', '24', 'CPP-2024-0101', '-6 years' ),
	array( 'PPC-0002', 'Lim Wei Jian', 'ordinary', '+12 days', 'active', '850607-08-6131', 'Pulau Pinang', 'Teratai Consulting', '350.00', '12', 'CPP-2023-0145', '-4 years' ),
	array( 'PPC-0003', 'Rajesh a/l Subramaniam', 'ordinary', '+25 days', 'active', '820921-14-5877', 'W.P. Kuala Lumpur', 'Bina Contoh Holdings', '', '31', 'CPP-2022-0077', '-9 years' ),
	array( 'PPC-0004', 'Nurul Huda binti Hassan', 'ordinary', '+3 days', 'active', '900114-03-6602', 'Kelantan', 'Hospital Contoh', '350.00', '6', '', '-2 years' ),
	array( 'PPC-0005', 'Tan Mei Ling', 'ordinary', '-20 days', 'active', '880530-07-5248', 'Perak', 'Sinar Contoh Sdn. Bhd.', '700.00', '9', 'CPP-2021-0033', '-5 years' ),
	array( 'PPC-0006', 'Mohd Faizal bin Ahmad', 'ordinary', '-4 months', 'active', '760802-01-6019', 'Johor', 'Pelabuhan Contoh Bhd.', '350.00', '0', '', '-11 years' ),
	array( 'PPC-0007', 'Siti Aishah binti Karim', 'ordinary', '+10 months', 'active', '930417-12-5390', 'Sabah', 'Kinabalu Contoh Resources', '', '15', 'CPP-2025-0210', '-1 year' ),
	array( 'PPC-0008', 'Arjun a/l Krishnan', 'ordinary', '+6 months', 'suspended', '870225-05-6713', 'Negeri Sembilan', '', '1050.00', '0', '', '-7 years' ),
	array( 'PPC-0009', 'Chong Kah Wai', 'ordinary', '', 'pending', '950908-13-5181', 'Sarawak', 'Kuching Contoh Labs', '350.00', '', '', '-3 days' ),
	array( 'PPC-0010', 'Farah Nadia binti Rahman', 'ordinary', '+11 months', 'active', '910703-06-5462', 'Pahang', 'Contoh Energy', '', '20', 'CPP-2025-0233', '-1 month' ),
	array( 'PPC-F001', 'Dato\' Dr. Ismail bin Omar', 'fellow', '+2 years', 'active', '650119-02-5005', 'Kedah', 'Universiti Contoh', '', '96', 'CPP-2010-0004', '-22 years' ),
	array( 'PPC-F002', 'Prof. Dr. Wong Siew Lan', 'fellow', '+28 days', 'active', '680524-10-5822', 'Selangor', 'Institut Contoh', '', '120', 'CPP-2012-0011', '-18 years' ),
	array( 'PPC-S001', 'Muhammad Danial bin Azman', 'student', '+1 month', 'active', '030211-10-6237', 'Melaka', 'Universiti Contoh (student)', '', '2', '', '-8 months' ),
	array( 'PPC-S002', 'Priya a/p Ramasamy', 'student', '+1 month', 'active', '020816-08-6446', 'W.P. Putrajaya', 'Kolej Contoh (student)', '50.00', '0', '', '-2 months' ),
	array( 'PPC-S003', 'Ahmad Zaki bin Rosli', 'student', '-1 year', 'active', '010304-11-5153', 'Terengganu', '', '50.00', '0', '', '-2 years' ),
);
$n = 0;
foreach ( $people as $p ) {
	++$n;
	list( $no, $name, $type, $until, $status, $ic, $state, $employer, $fees, $ceu, $cert, $joined ) = $p;
	$slug   = strtolower( preg_replace( '/[^a-z]+/i', '.', trim( preg_replace( '/\b(binti|bin|a\/l|a\/p|dato\'|dr\.|prof\.)\s*/i', '', $name ) ) ) );
	$values = array(
		'member_no'  => $no,
		'name'       => $name,
		'email'      => trim( $slug, '.' ) . '@contoh.example.com',
		'type'       => $type,
		'status'     => $status,
		'joined_on'  => $d( $joined ),
		'ic_number'  => $ic,
		'phone'      => sprintf( '01%d-%03d %04d', $n % 9 + 1, 200 + $n * 37, 1000 + $n * 413 ),
		'state'      => $state,
		'employer'   => $employer,
		'outstanding_fees' => $fees,
		'ceu_points' => $ceu,
		'newsletter' => $n % 3 ? '1' : '',
		'address'    => sprintf( "No. %d, Jalan Contoh %d\nTaman Contoh\n%05d %s", $n * 7, $n, 40000 + $n * 311, $state ),
	);
	if ( $until ) {
		$values['valid_until'] = $d( $until );
	}
	if ( $cert ) {
		$values['certification_no']    = $cert;
		$values['certification_start'] = '20' . substr( $cert, 6, 2 ) . '-03-01';
	}
	if ( $fees ) {
		$values['invoice_no'] = sprintf( 'INV-%s-%04d', gmdate( 'Y' ), 100 + $n );
	}
	if ( 'PPC-0008' === $no ) {
		$values['notes'] = 'Suspended by the council pending payment of three years of fees.';
	}
	$add( $values, array( 'first_login' => 'PPC-0004' === $no ) );
}

// Corporate member with staff logins.
$co = $add(
	array(
		'member_no' => 'PPC-C001', 'name' => 'Syarikat Contoh Teknologi Sdn. Bhd.', 'email' => 'admin@contoh-teknologi.example.com',
		'type' => 'corporate', 'status' => 'active', 'valid_until' => $d( '+5 months' ), 'joined_on' => $d( '-3 years' ),
		'outstanding_fees' => '1200.00', 'invoice_no' => 'INV-' . gmdate( 'Y' ) . '-0201', 'state' => 'Selangor',
		'website' => 'https://contoh-teknologi.example.com', 'ceu_points' => '40',
	)
);
$staff = array(
	array( 'Hafsah binti Mahmud', 'hafsah.mahmud@contoh-teknologi.example.com', '840509-10-5642', 'Head of HR' ),
	array( 'Kumar a/l Velu', 'kumar.velu@contoh-teknologi.example.com', '890713-14-5269', 'Senior Engineer' ),
	array( 'Ong Bee Lian', 'ong.beelian@contoh-teknologi.example.com', '920228-07-5584', 'Engineer' ),
);
$first = 0;
foreach ( $staff as $s ) {
	$sid = $add( array( 'name' => $s[0], 'email' => $s[1], 'ic_number' => $s[2], 'employer' => 'Syarikat Contoh Teknologi Sdn. Bhd. (' . $s[3] . ')', 'ceu_points' => (string) ( 8 + strlen( $s[0] ) ) ), array( 'parent_id' => $co ) );
	$first = $first ?: $sid;
}
Uaip_Sm_Members::set_primary( $first );

$co2 = $add(
	array(
		'member_no' => 'PPC-C002', 'name' => 'Contoh Builders Bhd.', 'email' => 'office@contoh-builders.example.com',
		'type' => 'corporate', 'status' => 'active', 'valid_until' => $d( '-10 days' ), 'joined_on' => $d( '-6 years' ),
		'outstanding_fees' => '1200.00', 'invoice_no' => 'INV-' . gmdate( 'Y' ) . '-0202', 'state' => 'Johor',
	)
);
$sid = $add( array( 'name' => 'Yap Chee Keong', 'email' => 'yap.ck@contoh-builders.example.com', 'ic_number' => '800101-01-5371' ), array( 'parent_id' => $co2 ) );
Uaip_Sm_Members::set_primary( $sid );

// Some history in the activity log.
Uaip_Sm_Members::save( array( 'ceu_points' => '28' ), $made['PPC-0001'], array( 'log_details' => array( 'note' => 'CEU workshop' ) ) );
Uaip_Sm_Members::save( array( 'phone' => '012-345 6789' ), $made['PPC-0003'] );
Uaip_Sm_Members::save( array( 'valid_until' => Uaip_Sm_Types::renewed_until( 'ordinary', $d( '-1 month' ) ) ), $made['PPC-0010'], array( 'log_action' => 'member_renewed' ) );

// --- Certificates (small generated PDFs) -----------------------------------------------------
$pdf = static function ( $lines ) {
	$text = "BT /F1 26 Tf 72 720 Td (Persatuan Profesional Contoh Malaysia) Tj ET\n";
	$y    = 640;
	foreach ( $lines as $i => $l ) {
		$size  = 0 === $i ? 22 : 14;
		$l     = str_replace( array( '\\', '(', ')' ), array( '\\\\', '\\(', '\\)' ), $l );
		$text .= "BT /F1 {$size} Tf 72 {$y} Td ({$l}) Tj ET\n";
		$y    -= 0 === $i ? 50 : 28;
	}
	$text .= "BT /F1 10 Tf 72 80 Td (Sample certificate for a fictional association. Not a real document.) Tj ET\n";
	$objs  = array(
		'<< /Type /Catalog /Pages 2 0 R >>',
		'<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
		'<< /Type /Page /Parent 2 0 R /MediaBox [0 0 842 842] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>',
		'<< /Length ' . strlen( $text ) . " >>\nstream\n{$text}endstream",
		'<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
	);
	$out  = "%PDF-1.4\n";
	$offs = array();
	foreach ( $objs as $i => $o ) {
		$offs[] = strlen( $out );
		$out   .= ( $i + 1 ) . " 0 obj\n{$o}\nendobj\n";
	}
	$xref = strlen( $out );
	$out .= "xref\n0 " . ( count( $objs ) + 1 ) . "\n0000000000 65535 f \n";
	foreach ( $offs as $o ) {
		$out .= sprintf( "%010d 00000 n \n", $o );
	}
	return $out . "trailer\n<< /Size " . ( count( $objs ) + 1 ) . " /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF\n";
};
$cert = static function ( $member_no, $title, $lines, $meta, $file ) use ( &$made, $pdf ) {
	$tmp = wp_tempnam( 'demo' );
	file_put_contents( $tmp, $pdf( array_merge( array( $title ), $lines ) ) );
	$r = Uaip_Sm_Files::add( $made[ $member_no ], $tmp, $file, $meta + array( 'title' => $title ), false );
	@unlink( $tmp );
	if ( is_wp_error( $r ) ) {
		WP_CLI::error( $member_no . ': ' . $r->get_error_message() );
	}
};
foreach ( $people as $p ) {
	if ( ! $p[10] ) {
		continue;
	}
	$issued = '20' . substr( $p[10], 6, 2 ) . '-03-01';
	$cert( $p[0], 'Certified Practising Professional', array( 'This certifies that', $p[1], 'Membership ID ' . $p[0], 'Certificate No. ' . $p[10], 'Issued ' . $issued ), array( 'cert_no' => $p[10], 'issued_on' => $issued, 'expires_on' => gmdate( 'Y-m-d', strtotime( $issued . ' +3 years' ) ) ), $p[10] . '.pdf' );
}
$year = gmdate( 'Y' );
foreach ( array( 'PPC-0001', 'PPC-0003', 'PPC-0007', 'PPC-0010', 'PPC-F001', 'PPC-F002', 'PPC-S001', 'PPC-C001' ) as $no ) {
	$cert( $no, 'Certificate of Membership ' . $year, array( 'Membership ID ' . $no, 'Valid until ' . Uaip_Sm_Members::get( $made[ $no ] )['valid_until'] ), array( 'issued_on' => $year . '-01-15', 'kind' => 'other' ), $no . '-' . $year . '.pdf' );
}
$cert( 'PPC-0001', 'CEU Workshop: Ethics in Practice', array( 'Aminah binti Yusof', '4 CEU points' ), array( 'issued_on' => $d( '-2 months' ) ), 'ceu-ethics.pdf' );

// --- Daily check: reminders, expiry emails, expired roles (mail is caught, not sent) --------
add_filter( 'pre_wp_mail', '__return_true' );
$counts = Uaip_Sm_Cron::run();

$out = array( 'members' => count( $made ), 'cron' => $counts );
$out['portal'] = Uaip_Sm_Settings::portal_url();
echo wp_json_encode( $out ) . "\n";
