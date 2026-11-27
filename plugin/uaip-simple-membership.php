<?php
/**
 * Plugin Name:       UAIP Simple Membership
 * Plugin URI:        https://github.com/uaip-dev/uaip-simple-membership
 * Description:       Member register and member portal for associations, NGOs and professional bodies: your own member fields, member number login, certificates and validity tracking. Free, with no locked features.
 * Version:           0.1.0
 * Requires at least: 6.5
 * Requires PHP:      7.4
 * Author:            UAIP
 * Author URI:        https://uaip.dev/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       uaip-simple-membership
 * Domain Path:       /languages
 *
 * @package UaipSimpleMembership
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'UAIP_SM_VERSION', '0.1.0' );
define( 'UAIP_SM_FILE', __FILE__ );
define( 'UAIP_SM_DIR', plugin_dir_path( __FILE__ ) );
define( 'UAIP_SM_URL', plugin_dir_url( __FILE__ ) );
define( 'UAIP_SM_BASENAME', plugin_basename( __FILE__ ) );

spl_autoload_register(
	static function ( $class_name ) {
		if ( 0 !== strpos( $class_name, 'Uaip_Sm_' ) ) {
			return;
		}
		$file = 'class-' . str_replace( '_', '-', strtolower( $class_name ) ) . '.php';
		foreach ( array( 'includes/', 'includes/admin/' ) as $dir ) {
			$path = UAIP_SM_DIR . $dir . $file;
			if ( is_readable( $path ) ) {
				require_once $path;
				return;
			}
		}
	}
);

register_activation_hook( __FILE__, array( 'Uaip_Sm_Install', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'Uaip_Sm_Cron', 'unschedule' ) );

add_action(
	'plugins_loaded',
	static function () {
		Uaip_Sm_Plugin::instance()->boot();
	}
);
