<?php
/**
 * The private folder for member files (uploads/uaip-sm-private): import files now,
 * certificates later. It is closed to the web with .htaccess / web.config and an index.php;
 * files in it are only ever read by PHP.
 *
 * @package UaipSimpleMembership
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Private file storage.
 */
final class Uaip_Sm_Storage {

	const DIR = 'uaip-sm-private';

	/**
	 * Absolute path of the private folder (or a sub-folder), created and closed off on first
	 * use. The folder can be moved outside the web root with the UAIP_SM_PRIVATE_DIR constant.
	 *
	 * @param string $sub Sub-folder, e.g. "imports".
	 * @return string|WP_Error Path with a trailing slash.
	 */
	public static function dir( $sub = '' ) {
		if ( defined( 'UAIP_SM_PRIVATE_DIR' ) && '' !== (string) UAIP_SM_PRIVATE_DIR ) {
			$base = trailingslashit( (string) UAIP_SM_PRIVATE_DIR );
		} else {
			$uploads = wp_upload_dir( null, false );
			if ( ! empty( $uploads['error'] ) ) {
				return new WP_Error( 'uaip_sm_storage', (string) $uploads['error'] );
			}
			$base = trailingslashit( $uploads['basedir'] ) . self::DIR . '/';
		}
		$path = $base . ( '' !== $sub ? trailingslashit( sanitize_file_name( $sub ) ) : '' );
		if ( ! wp_mkdir_p( $path ) ) {
			return new WP_Error( 'uaip_sm_storage', __( 'The private upload folder could not be created. Check that wp-content/uploads is writable.', 'uaip-simple-membership' ) );
		}
		self::protect( $base );
		if ( $path !== $base ) {
			self::protect( $path );
		}
		return $path;
	}

	/**
	 * Writes the files that keep a folder closed to the web (once).
	 *
	 * @param string $dir Folder with a trailing slash.
	 */
	private static function protect( $dir ) {
		$files = array(
			'index.php'  => "<?php\n// Silence is golden.\n",
			'.htaccess'  => "# Member files are served by the plugin only.\n<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tDeny from all\n</IfModule>\n",
			'web.config' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration><system.webServer><authorization><deny users=\"*\" /></authorization></system.webServer></configuration>\n",
		);
		foreach ( $files as $name => $content ) {
			if ( ! file_exists( $dir . $name ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- small static files in our own folder.
				file_put_contents( $dir . $name, $content );
			}
		}
	}

	/**
	 * Receives an uploaded file with wp_handle_upload() into the private "imports" folder
	 * (never the public uploads), under a random name. The caller copies what it needs and
	 * deletes the file; anything left is cleaned up after a day.
	 *
	 * @param array<string,mixed>  $file       One entry of $_FILES.
	 * @param array<string,string> $mimes      Allowed extension => MIME type.
	 * @param string               $type_error Message when the file name has another extension.
	 * @return array{file:string,name:string}|WP_Error Path and sanitised original name.
	 */
	public static function receive( $file, $mimes, $type_error = '' ) {
		if ( ! is_array( $file ) || empty( $file['tmp_name'] ) || ! empty( $file['error'] ) ) {
			return new WP_Error( 'uaip_sm_upload', __( 'Choose a file to upload. It may also be larger than this server accepts.', 'uaip-simple-membership' ) );
		}
		$ext = strtolower( pathinfo( (string) $file['name'], PATHINFO_EXTENSION ) );
		if ( '' !== $type_error && ! in_array( $ext, explode( '|', implode( '|', array_keys( $mimes ) ) ), true ) ) {
			return new WP_Error( 'uaip_sm_upload', $type_error );
		}
		$dir = self::dir( 'imports' );
		if ( is_wp_error( $dir ) ) {
			return $dir;
		}
		require_once ABSPATH . 'wp-admin/includes/file.php';
		$name   = sanitize_file_name( (string) $file['name'] );
		$target = static function ( $uploads ) use ( $dir ) {
			$uploads['path']   = untrailingslashit( $dir );
			$uploads['url']    = '';
			$uploads['subdir'] = '';
			$uploads['error']  = false;
			return $uploads;
		};
		add_filter( 'upload_dir', $target );
		$result = wp_handle_upload(
			$file,
			array(
				'test_form'                => false,
				'mimes'                    => $mimes,
				'unique_filename_callback' => static function ( $folder, $filename, $ext ) {
					return bin2hex( random_bytes( 16 ) ) . strtolower( (string) $ext );
				},
			)
		);
		remove_filter( 'upload_dir', $target );
		if ( ! is_array( $result ) || isset( $result['error'] ) || empty( $result['file'] ) ) {
			return new WP_Error( 'uaip_sm_upload', isset( $result['error'] ) ? (string) $result['error'] : __( 'The file could not be saved.', 'uaip-simple-membership' ) );
		}
		return array(
			'file' => (string) $result['file'],
			'name' => $name,
		);
	}

	/**
	 * Deletes files in a sub-folder older than $max_age seconds (the protection files stay).
	 *
	 * @param string $sub     Sub-folder.
	 * @param int    $max_age Seconds.
	 */
	public static function clean( $sub, $max_age ) {
		$dir = self::dir( $sub );
		if ( is_wp_error( $dir ) ) {
			return;
		}
		foreach ( (array) glob( $dir . '*' ) as $file ) {
			if ( in_array( basename( $file ), array( 'index.php', '.htaccess', 'web.config' ), true ) || filemtime( $file ) >= time() - $max_age ) {
				continue;
			}
			if ( is_file( $file ) ) {
				wp_delete_file( $file );
			} elseif ( is_dir( $file ) ) {
				// Unpacked certificate ZIPs: one level of files.
				foreach ( (array) glob( trailingslashit( $file ) . '*' ) as $inner ) {
					if ( is_file( $inner ) ) {
						wp_delete_file( $inner );
					}
				}
				rmdir( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- our own folder.
			}
		}
	}
}
