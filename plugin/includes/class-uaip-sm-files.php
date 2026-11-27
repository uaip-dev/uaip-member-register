<?php
/**
 * Member files (certificates): stored under random names in the private folder and only
 * ever sent through a PHP gate that checks who is asking. Neither the folder nor the file
 * names are ever shown in a page.
 *
 * @package UaipSimpleMembership
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Certificate files.
 */
final class Uaip_Sm_Files {

	const MAX_BYTES = 20971520;

	/** Accepted file types: extension => MIME type. */
	const TYPES = array(
		'pdf'  => 'application/pdf',
		'jpg'  => 'image/jpeg',
		'jpeg' => 'image/jpeg',
		'png'  => 'image/png',
	);

	/**
	 * Registers the download gate.
	 */
	public static function register_hooks() {
		add_action( 'init', array( __CLASS__, 'gate' ), 20 );
		add_filter( 'site_status_tests', array( __CLASS__, 'site_health_test' ) );
	}

	/**
	 * Adds a file to a member.
	 *
	 * @param int                 $member_id Member.
	 * @param string              $source    File to store.
	 * @param string              $name      Original file name (for the type check).
	 * @param array<string,mixed> $meta      title, cert_no, issued_on, expires_on, kind.
	 * @param bool                $is_upload Move an uploaded file (true) or copy (false).
	 * @return int|WP_Error File id.
	 */
	public static function add( $member_id, $source, $name, $meta = array(), $is_upload = true ) {
		$member = Uaip_Sm_Members::get( (int) $member_id );
		if ( ! $member ) {
			return new WP_Error( 'uaip_sm_file', __( 'That member record no longer exists.', 'uaip-simple-membership' ) );
		}
		$ext  = strtolower( pathinfo( (string) $name, PATHINFO_EXTENSION ) );
		$mime = self::sniff( $source );
		if ( ! isset( self::TYPES[ $ext ] ) || self::TYPES[ $ext ] !== $mime ) {
			return new WP_Error( 'uaip_sm_file', __( 'Only PDF, JPG and PNG files can be added.', 'uaip-simple-membership' ) );
		}
		$size = (int) filesize( $source );
		if ( $size < 1 || $size > self::MAX_BYTES ) {
			return new WP_Error( 'uaip_sm_file', __( 'The file is empty or larger than 20 MB.', 'uaip-simple-membership' ) );
		}
		$dir = Uaip_Sm_Storage::dir( 'files' );
		if ( is_wp_error( $dir ) ) {
			return $dir;
		}
		$stored = bin2hex( random_bytes( 16 ) ) . '.' . ( 'jpeg' === $ext ? 'jpg' : $ext );
		// phpcs:ignore Generic.PHP.ForbiddenFunctions.Found -- the file goes to the private folder, not the public uploads.
		$ok = $is_upload ? move_uploaded_file( $source, $dir . $stored ) : copy( $source, $dir . $stored );
		if ( ! $ok ) {
			return new WP_Error( 'uaip_sm_file', __( 'The file could not be saved.', 'uaip-simple-membership' ) );
		}

		$clean = self::clean_meta( $meta );
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- our own table.
		$wpdb->insert(
			Uaip_Sm_Install::table( 'files' ),
			array(
				'member_id'  => (int) $member_id,
				'kind'       => $clean['kind'],
				'title'      => $clean['title'],
				'cert_no'    => $clean['cert_no'],
				'issued_on'  => $clean['issued_on'],
				'expires_on' => $clean['expires_on'],
				'path'       => 'files/' . $stored,
				'mime'       => $mime,
				'size'       => $size,
				'created_by' => get_current_user_id(),
				'created_at' => current_time( 'mysql', true ),
			)
		);
		$id = (int) $wpdb->insert_id;
		if ( ! $id ) {
			wp_delete_file( $dir . $stored );
			return new WP_Error( 'uaip_sm_file', __( 'The file could not be saved.', 'uaip-simple-membership' ) );
		}
		Uaip_Sm_Log::add(
			'file_added',
			(int) $member_id,
			array(
				'title'   => $clean['title'],
				'cert_no' => $clean['cert_no'],
			)
		);
		return $id;
	}

	/**
	 * The real type of a file from its first bytes (not its name).
	 *
	 * @param string $path File.
	 * @return string MIME type, '' when unknown.
	 */
	private static function sniff( $path ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading 8 bytes of a local file.
		$head = (string) file_get_contents( $path, false, null, 0, 8 );
		if ( 0 === strpos( $head, '%PDF-' ) ) {
			return 'application/pdf';
		}
		if ( 0 === strpos( $head, "\xFF\xD8\xFF" ) ) {
			return 'image/jpeg';
		}
		if ( 0 === strpos( $head, "\x89PNG\r\n\x1A\n" ) ) {
			return 'image/png';
		}
		return '';
	}

	/**
	 * Sanitises file details.
	 *
	 * @param array<string,mixed> $meta Raw details.
	 * @return array<string,string|null>
	 */
	public static function clean_meta( $meta ) {
		$title = isset( $meta['title'] ) ? trim( sanitize_text_field( (string) $meta['title'] ) ) : '';
		$dates = array();
		foreach ( array( 'issued_on', 'expires_on' ) as $key ) {
			$dates[ $key ] = isset( $meta[ $key ] ) ? Uaip_Sm_Fields::parse_date( (string) $meta[ $key ] ) : null;
		}
		return array(
			'kind'       => isset( $meta['kind'] ) && in_array( $meta['kind'], array( 'certificate', 'other' ), true ) ? (string) $meta['kind'] : 'certificate',
			'title'      => substr( '' !== $title ? $title : __( 'Certificate', 'uaip-simple-membership' ), 0, 255 ),
			'cert_no'    => isset( $meta['cert_no'] ) ? substr( trim( sanitize_text_field( (string) $meta['cert_no'] ) ), 0, 100 ) : '',
			'issued_on'  => $dates['issued_on'],
			'expires_on' => $dates['expires_on'],
		);
	}

	/**
	 * One file record, or null.
	 *
	 * @param int $id File id.
	 * @return array<string,mixed>|null
	 */
	public static function get( $id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- our own table.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', Uaip_Sm_Install::table( 'files' ), (int) $id ), ARRAY_A );
		return $row ? $row : null;
	}

	/**
	 * A member's files, newest issue first.
	 *
	 * @param int $member_id Member.
	 * @return array<int,array<string,mixed>>
	 */
	public static function for_member( $member_id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- our own table.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE member_id = %d ORDER BY issued_on DESC, id DESC', Uaip_Sm_Install::table( 'files' ), (int) $member_id ), ARRAY_A );
		return (array) $rows;
	}

	/**
	 * Absolute path of a stored file.
	 *
	 * @param array<string,mixed> $file File record.
	 * @return string
	 */
	public static function path( $file ) {
		$base = Uaip_Sm_Storage::dir();
		return is_wp_error( $base ) ? '' : $base . ltrim( str_replace( '..', '', (string) $file['path'] ), '/' );
	}

	/**
	 * Deletes a file and its record.
	 *
	 * @param int $id File id.
	 * @return bool
	 */
	public static function delete( $id ) {
		$file = self::get( $id );
		if ( ! $file ) {
			return false;
		}
		self::remove( $file );
		Uaip_Sm_Log::add(
			'file_deleted',
			(int) $file['member_id'],
			array(
				'title'   => $file['title'],
				'cert_no' => $file['cert_no'],
			)
		);
		return true;
	}

	/**
	 * Deletes all files of a member (when the member is deleted).
	 *
	 * @param int $member_id Member.
	 */
	public static function delete_for_member( $member_id ) {
		foreach ( self::for_member( $member_id ) as $file ) {
			self::remove( $file );
		}
	}

	/**
	 * Removes the stored file and the row.
	 *
	 * @param array<string,mixed> $file File record.
	 */
	private static function remove( $file ) {
		$path = self::path( $file );
		if ( '' !== $path && is_file( $path ) ) {
			wp_delete_file( $path );
		}
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- our own table.
		$wpdb->delete( Uaip_Sm_Install::table( 'files' ), array( 'id' => (int) $file['id'] ) );
	}

	/**
	 * Whether members may download certificates now (the "hide while expired" setting).
	 *
	 * @param array<string,mixed> $member Member.
	 * @return bool
	 */
	public static function member_may_download( $member ) {
		if ( ! Uaip_Sm_Settings::get( 'cert_hide_expired' ) ) {
			return true;
		}
		return ! in_array( Uaip_Sm_Members::status( $member ), array( 'expired', 'suspended', 'pending' ), true );
	}

	/**
	 * Whether a user may download a file.
	 *
	 * @param array<string,mixed> $file File record.
	 * @param WP_User             $user User.
	 * @return bool
	 */
	public static function can_download( $file, $user ) {
		if ( ! $user->exists() ) {
			return false;
		}
		if ( user_can( $user, Uaip_Sm_Install::CAP_VIEW ) ) {
			return true;
		}
		$member = Uaip_Sm_Members::find_by_user( $user->ID );
		if ( ! $member || $member['must_change_password'] || ! self::member_may_download( $member ) ) {
			return false;
		}
		// Their own files, and a staff login also its company's.
		return (int) $member['id'] === (int) $file['member_id'] || ( $member['parent_id'] && (int) $member['parent_id'] === (int) $file['member_id'] );
	}

	/**
	 * Download link of a file for the current user.
	 *
	 * @param int $id File id.
	 * @return string
	 */
	public static function url( $id ) {
		return add_query_arg(
			array(
				'uaip_sm_file' => (int) $id,
				'_wpnonce'     => wp_create_nonce( 'uaip_sm_file_' . (int) $id ),
			),
			home_url( '/' )
		);
	}

	/**
	 * The download gate: ?uaip_sm_file=ID&_wpnonce=…
	 */
	public static function gate() {
		if ( ! isset( $_GET['uaip_sm_file'] ) ) {
			return;
		}
		$id = absint( $_GET['uaip_sm_file'] );
		if ( ! isset( $_GET['_wpnonce'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_GET['_wpnonce'] ) ), 'uaip_sm_file_' . $id ) ) {
			wp_die( esc_html__( 'This download link has expired. Open the member portal and try again.', 'uaip-simple-membership' ), '', array( 'response' => 403 ) );
		}
		$file = self::get( $id );
		$user = wp_get_current_user();
		if ( ! $file || ! self::can_download( $file, $user ) ) {
			wp_die( esc_html__( 'Sorry, you cannot download this file.', 'uaip-simple-membership' ), '', array( 'response' => 403 ) );
		}
		$path = self::path( $file );
		if ( '' === $path || ! is_readable( $path ) ) {
			wp_die( esc_html__( 'The file is missing. Please contact us.', 'uaip-simple-membership' ), '', array( 'response' => 404 ) );
		}
		Uaip_Sm_Log::add(
			'file_downloaded',
			(int) $file['member_id'],
			array(
				'file'  => (int) $file['id'],
				'title' => $file['title'],
			)
		);
		self::send( $file, $path );
	}

	/**
	 * Sends a file and ends the request.
	 *
	 * @param array<string,mixed> $file File record.
	 * @param string              $path Absolute path.
	 */
	private static function send( $file, $path ) {
		$member = Uaip_Sm_Members::get( (int) $file['member_id'] );
		$ext    = strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );
		$base   = sanitize_file_name( trim( ( $member ? $member['member_no'] . '-' : '' ) . ( '' !== $file['cert_no'] ? $file['cert_no'] : $file['title'] ) ) );
		$name   = ( '' !== $base ? $base : 'certificate' ) . '.' . $ext;

		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}
		nocache_headers();
		header( 'Content-Type: ' . ( isset( self::TYPES[ $ext ] ) ? self::TYPES[ $ext ] : 'application/octet-stream' ) );
		header( 'Content-Disposition: attachment; filename="' . $name . '"' );
		header( 'Content-Length: ' . (string) filesize( $path ) );
		header( 'X-Content-Type-Options: nosniff' );
		header( "Content-Security-Policy: default-src 'none'; sandbox" );
		header( 'X-Robots-Tag: noindex, nofollow' );
		readfile( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- streaming a private file.
		exit;
	}

	/**
	 * Emails a member that a certificate is ready (with a link to the portal, never the file).
	 *
	 * @param int $member_id Member.
	 * @return bool Whether an email was sent.
	 */
	public static function notify( $member_id ) {
		$member = Uaip_Sm_Members::get( (int) $member_id );
		$email  = $member ? Uaip_Sm_Members::value( $member, 'email' ) : '';
		if ( ! $member || '' === $email ) {
			return false;
		}
		$portal = Uaip_Sm_Settings::portal_url();
		$site   = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		/* translators: %s: site name. */
		$subject = sprintf( __( '[%s] Your certificate is ready', 'uaip-simple-membership' ), $site );
		$body    = sprintf(
			/* translators: 1: member name, 2: where to download. */
			__( "Dear %1\$s,\n\nA new certificate has been added to your membership. You can download it from the member portal:\n%2\$s\n", 'uaip-simple-membership' ),
			Uaip_Sm_Members::value( $member, 'name' ),
			'' !== $portal ? add_query_arg( 'tab', 'certificates', $portal ) : home_url( '/' )
		);
		$sent = wp_mail( $email, $subject, $body );
		if ( $sent ) {
			Uaip_Sm_Log::add( 'certificate_notified', (int) $member_id );
		}
		return $sent;
	}

	/**
	 * Adds the "member files are not reachable from the web" check to Site Health.
	 *
	 * @param array<string,mixed> $tests Tests.
	 * @return array<string,mixed>
	 */
	public static function site_health_test( $tests ) {
		$tests['direct']['uaip_sm_private_files'] = array(
			'label' => __( 'Member files are private', 'uaip-simple-membership' ),
			'test'  => array( __CLASS__, 'site_health_result' ),
		);
		return $tests;
	}

	/**
	 * Tries to open a probe file in the private folder over HTTP.
	 *
	 * @param bool $fresh Ignore the cached result.
	 * @return string open, closed or unknown.
	 */
	public static function direct_access( $fresh = false ) {
		if ( defined( 'UAIP_SM_PRIVATE_DIR' ) && '' !== (string) UAIP_SM_PRIVATE_DIR ) {
			return 'closed'; // Outside the web root.
		}
		$cached = get_transient( 'uaip_sm_direct_access' );
		if ( ! $fresh && is_string( $cached ) ) {
			return $cached;
		}
		$dir = Uaip_Sm_Storage::dir( 'files' );
		if ( is_wp_error( $dir ) ) {
			return 'unknown';
		}
		$secret = wp_generate_password( 20, false );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a tiny probe file.
		file_put_contents( $dir . 'probe.txt', $secret );
		$uploads  = wp_upload_dir( null, false );
		$response = wp_remote_get(
			trailingslashit( $uploads['baseurl'] ) . Uaip_Sm_Storage::DIR . '/files/probe.txt',
			array(
				'timeout'   => 5,
				'sslverify' => false,
			)
		);
		wp_delete_file( $dir . 'probe.txt' );
		if ( is_wp_error( $response ) ) {
			$result = 'unknown';
		} else {
			$result = ( 200 === (int) wp_remote_retrieve_response_code( $response ) && false !== strpos( (string) wp_remote_retrieve_body( $response ), $secret ) ) ? 'open' : 'closed';
		}
		set_transient( 'uaip_sm_direct_access', $result, DAY_IN_SECONDS );
		return $result;
	}

	/**
	 * Site Health result.
	 *
	 * @return array<string,mixed>
	 */
	public static function site_health_result() {
		$state  = self::direct_access( true );
		$result = array(
			'label'       => __( 'Member files are private', 'uaip-simple-membership' ),
			'status'      => 'good',
			'badge'       => array(
				'label' => __( 'Security', 'uaip-simple-membership' ),
				'color' => 'blue',
			),
			'description' => '<p>' . esc_html__( 'Certificates uploaded for members cannot be opened by typing their address; they are only sent to the member and to membership staff.', 'uaip-simple-membership' ) . '</p>',
			'test'        => 'uaip_sm_private_files',
		);
		if ( 'open' === $state ) {
			$result['status']      = 'critical';
			$result['label']       = __( 'Member files can be opened from the web', 'uaip-simple-membership' );
			$result['description'] = '<p>' . esc_html__( 'The web server ignores the .htaccess file that protects member certificates (this is normal on nginx). Add this to the server configuration, or move the folder outside the web root with the UAIP_SM_PRIVATE_DIR constant in wp-config.php:', 'uaip-simple-membership' ) . '</p><pre>location ^~ /wp-content/uploads/' . esc_html( Uaip_Sm_Storage::DIR ) . '/ { deny all; }</pre>';
		} elseif ( 'unknown' === $state ) {
			$result['status']      = 'recommended';
			$result['label']       = __( 'Could not check whether member files are private', 'uaip-simple-membership' );
			$result['description'] = '<p>' . esc_html__( 'The site could not reach itself to test the folder of member certificates. Make sure wp-content/uploads/uaip-sm-private cannot be opened from a browser.', 'uaip-simple-membership' ) . '</p>';
		}
		return $result;
	}
}
