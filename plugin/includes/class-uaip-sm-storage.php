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
