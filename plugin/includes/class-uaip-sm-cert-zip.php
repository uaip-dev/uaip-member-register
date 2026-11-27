<?php
/**
 * Bulk certificate upload: a ZIP of PDF/JPG/PNG files whose names are membership IDs (or
 * another member value, e.g. a certificate number field). The ZIP is unpacked into the
 * private folder, each file is matched to a member for a preview, and nothing is added to
 * members until the admin confirms.
 *
 * @package UaipSimpleMembership
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Certificate ZIP batches.
 */
final class Uaip_Sm_Cert_Zip {

	const MAX_ZIP   = 209715200;
	const MAX_FILES = 1000;
	const MAX_TOTAL = 524288000;

	/**
	 * Fields file names can be matched against: the membership ID and text-like fields that
	 * are unique or searchable.
	 *
	 * @return array<string,string> key => label
	 */
	public static function match_fields() {
		$out = array( 'member_no' => Uaip_Sm_Fields::label( Uaip_Sm_Fields::get( 'member_no' ) ) );
		foreach ( Uaip_Sm_Fields::value_fields() as $field ) {
			if ( in_array( $field['type'], array( 'text', 'id_number', 'number' ), true ) && ( $field['unique'] || $field['searchable'] ) && 'name' !== $field['key'] ) {
				$out[ $field['key'] ] = Uaip_Sm_Fields::label( $field );
			}
		}
		return $out;
	}

	/**
	 * Unpacks an uploaded ZIP.
	 *
	 * @param string $tmp       ZIP file.
	 * @param string $name      Original name.
	 * @param bool   $is_upload Real upload (true) or a local file (tests).
	 * @return string|WP_Error Token.
	 */
	public static function start( $tmp, $name, $is_upload = true ) {
		if ( ! class_exists( 'ZipArchive' ) ) {
			return new WP_Error( 'uaip_sm_zip', __( 'This server cannot open ZIP files (the PHP zip extension is missing). Add certificates one at a time on each member instead.', 'uaip-simple-membership' ) );
		}
		if ( 'zip' !== strtolower( pathinfo( (string) $name, PATHINFO_EXTENSION ) ) || ! is_file( $tmp ) || filesize( $tmp ) > self::MAX_ZIP ) {
			return new WP_Error( 'uaip_sm_zip', __( 'Choose a ZIP file of up to 200 MB.', 'uaip-simple-membership' ) );
		}
		if ( $is_upload && ! is_uploaded_file( $tmp ) ) {
			return new WP_Error( 'uaip_sm_zip', __( 'The upload failed. Please try again.', 'uaip-simple-membership' ) );
		}
		Uaip_Sm_Storage::clean( 'imports', DAY_IN_SECONDS );
		$token = wp_generate_password( 24, false );
		$dir   = Uaip_Sm_Storage::dir( 'imports' );
		if ( is_wp_error( $dir ) ) {
			return $dir;
		}
		$dir .= 'zip-' . $token . '/';
		wp_mkdir_p( $dir );

		$zip = new ZipArchive();
		if ( true !== $zip->open( $tmp ) ) {
			return new WP_Error( 'uaip_sm_zip', __( 'The ZIP file could not be opened.', 'uaip-simple-membership' ) );
		}
		$files = array();
		$total = 0;
		for ( $i = 0; $i < $zip->numFiles; $i++ ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ZipArchive property.
			$stat = $zip->statIndex( $i );
			if ( ! $stat || '/' === substr( $stat['name'], -1 ) || 0 === strpos( $stat['name'], '__MACOSX/' ) ) {
				continue;
			}
			// Only the base name is used, so paths inside the ZIP can never escape the folder.
			$base = wp_basename( str_replace( '\\', '/', $stat['name'] ) );
			$ext  = strtolower( pathinfo( $base, PATHINFO_EXTENSION ) );
			if ( '' === $base || '.' === $base[0] || ! isset( Uaip_Sm_Files::TYPES[ $ext ] ) ) {
				continue;
			}
			$total += (int) $stat['size'];
			if ( count( $files ) >= self::MAX_FILES || $total > self::MAX_TOTAL || (int) $stat['size'] > Uaip_Sm_Files::MAX_BYTES ) {
				$zip->close();
				self::remove_dir( $dir );
				return new WP_Error( 'uaip_sm_zip', __( 'The ZIP holds too many or too large files (at most 1000 files of 20 MB each). Split it into smaller ZIP files.', 'uaip-simple-membership' ) );
			}
			$target = $dir . sprintf( '%04d', count( $files ) ) . '.' . $ext;
			$in     = $zip->getStream( $stat['name'] );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- writing into our private folder.
			$out = $in ? fopen( $target, 'wb' ) : false;
			if ( ! $in || ! $out ) {
				continue;
			}
			stream_copy_to_stream( $in, $out, Uaip_Sm_Files::MAX_BYTES + 1 );
			fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			$files[] = array(
				'name'   => sanitize_file_name( $base ),
				'stored' => $target,
			);
		}
		$zip->close();
		if ( array() === $files ) {
			self::remove_dir( $dir );
			return new WP_Error( 'uaip_sm_zip', __( 'The ZIP has no PDF, JPG or PNG files.', 'uaip-simple-membership' ) );
		}
		set_transient(
			'uaip_sm_certzip_' . $token,
			array(
				'user'  => get_current_user_id(),
				'dir'   => $dir,
				'name'  => sanitize_file_name( (string) $name ),
				'files' => $files,
			),
			DAY_IN_SECONDS
		);
		return $token;
	}

	/**
	 * State of a batch owned by the current user.
	 *
	 * @param string $token Token.
	 * @return array<string,mixed>|null
	 */
	public static function get( $token ) {
		if ( ! preg_match( '/^[A-Za-z0-9]{24}$/', (string) $token ) ) {
			return null;
		}
		$state = get_transient( 'uaip_sm_certzip_' . $token );
		return is_array( $state ) && (int) $state['user'] === get_current_user_id() ? $state : null;
	}

	/**
	 * Matches each file to a member by its name without the extension.
	 *
	 * @param array<string,mixed> $state State.
	 * @param string              $match Field key from match_fields().
	 * @return array<int,array{name:string,stored:string,member:array<string,mixed>|null,note:string}>
	 */
	public static function preview( $state, $match ) {
		$out  = array();
		$used = array();
		foreach ( $state['files'] as $file ) {
			$stem   = trim( pathinfo( $file['name'], PATHINFO_FILENAME ) );
			$member = self::find( $match, $stem );
			$note   = '';
			if ( $member && isset( $used[ $member['id'] ] ) ) {
				$note = __( 'Same member as another file; both are added.', 'uaip-simple-membership' );
			}
			if ( $member ) {
				$used[ $member['id'] ] = true;
			}
			$out[] = array(
				'name'   => $file['name'],
				'stored' => $file['stored'],
				'member' => $member,
				'note'   => $note,
			);
		}
		return $out;
	}

	/**
	 * The one member whose value matches a file name.
	 *
	 * @param string $match Field key.
	 * @param string $stem  File name without extension.
	 * @return array<string,mixed>|null
	 */
	private static function find( $match, $stem ) {
		if ( '' === $stem ) {
			return null;
		}
		if ( 'member_no' === $match ) {
			$member = Uaip_Sm_Members::find_by_member_no( $stem );
			if ( ! $member && false !== strpos( $stem, ' ' ) ) {
				// "ABC 2026 0012" saved by a tool that dislikes dashes.
				$member = Uaip_Sm_Members::find_by_member_no( str_replace( ' ', '-', $stem ) );
			}
			return $member;
		}
		$field = Uaip_Sm_Fields::get( $match );
		if ( ! $field ) {
			return null;
		}
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- live lookup in our own table.
		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT member_id FROM %i WHERE field_key = %s AND lookup = %s LIMIT 2', Uaip_Sm_Install::table( 'values' ), $match, Uaip_Sm_Crypto::lookup( $field, $stem ) ) );
		return 1 === count( $ids ) ? Uaip_Sm_Members::get( (int) $ids[0] ) : null;
	}

	/**
	 * Adds the matched files to their members and removes the batch.
	 *
	 * @param string              $token   Token.
	 * @param array<string,mixed> $options match, title, issued_on, expires_on, cert_no_field,
	 *                                     replace (bool), notify (bool).
	 * @return array{added:int,unmatched:int,failed:int,notified:int}|WP_Error
	 */
	public static function commit( $token, $options ) {
		$state = self::get( $token );
		if ( ! $state ) {
			return new WP_Error( 'uaip_sm_zip', __( 'This upload has expired. Please upload the ZIP again.', 'uaip-simple-membership' ) );
		}
		$match  = isset( $options['match'] ) && isset( self::match_fields()[ $options['match'] ] ) ? (string) $options['match'] : 'member_no';
		$cert   = isset( $options['cert_no_field'] ) ? (string) $options['cert_no_field'] : '';
		$counts = array(
			'added'     => 0,
			'unmatched' => 0,
			'failed'    => 0,
			'notified'  => 0,
		);
		$done   = array();
		$meta   = Uaip_Sm_Files::clean_meta( $options );
		foreach ( self::preview( $state, $match ) as $row ) {
			if ( ! $row['member'] ) {
				++$counts['unmatched'];
				continue;
			}
			$member_id = (int) $row['member']['id'];
			if ( ! empty( $options['replace'] ) && ! isset( $done[ $member_id ] ) ) {
				foreach ( Uaip_Sm_Files::for_member( $member_id ) as $old ) {
					if ( $old['title'] === $meta['title'] ) {
						Uaip_Sm_Files::delete( (int) $old['id'] );
					}
				}
			}
			$file_meta            = $meta;
			$file_meta['cert_no'] = '' !== $cert ? Uaip_Sm_Members::value( $row['member'], $cert ) : '';
			$result               = Uaip_Sm_Files::add( $member_id, $row['stored'], $row['name'], $file_meta, false );
			if ( is_wp_error( $result ) ) {
				++$counts['failed'];
				continue;
			}
			++$counts['added'];
			$done[ $member_id ] = true;
		}
		if ( ! empty( $options['notify'] ) ) {
			foreach ( array_keys( $done ) as $member_id ) {
				$counts['notified'] += Uaip_Sm_Files::notify( (int) $member_id ) ? 1 : 0;
			}
		}
		Uaip_Sm_Log::add(
			'certificates_uploaded',
			0,
			array(
				'file'   => $state['name'],
				'counts' => $counts,
			)
		);
		self::discard( $token );
		return $counts;
	}

	/**
	 * Throws a batch away.
	 *
	 * @param string $token Token.
	 */
	public static function discard( $token ) {
		$state = self::get( $token );
		if ( $state ) {
			self::remove_dir( $state['dir'] );
			delete_transient( 'uaip_sm_certzip_' . $token );
		}
	}

	/**
	 * Deletes an unpacked batch folder.
	 *
	 * @param string $dir Folder.
	 */
	private static function remove_dir( $dir ) {
		foreach ( (array) glob( trailingslashit( $dir ) . '*' ) as $file ) {
			if ( is_file( $file ) ) {
				wp_delete_file( $file );
			}
		}
		if ( is_dir( $dir ) ) {
			rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- our own empty folder.
		}
	}
}
