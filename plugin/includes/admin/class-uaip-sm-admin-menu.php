<?php
/**
 * Shared parts of the "Membership" admin menu: its slug, the stylesheet of its screens and
 * the Settings link on the Plugins screen. Each screen adds its own menu item.
 *
 * @package UaipSimpleMembership
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Shared admin assets and links.
 */
final class Uaip_Sm_Admin_Menu {

	const SLUG = 'uaip-sm-members';

	/**
	 * Registers hooks.
	 */
	public function register_hooks() {
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_filter( 'plugin_action_links_' . UAIP_SM_BASENAME, array( $this, 'action_links' ) );
		add_action( 'admin_notices', array( $this, 'key_notice' ) );
	}

	/**
	 * Warns on our screens when encrypted values cannot be read (key missing or changed).
	 */
	public function key_notice() {
		$screen = get_current_screen();
		if ( ! $screen || ! self::is_our_screen( $screen->id ) || ! current_user_can( Uaip_Sm_Install::CAP_VIEW ) || ! Uaip_Sm_Crypto::key_problem() ) {
			return;
		}
		echo '<div class="notice notice-error"><p>' . esc_html__( 'Some member values are encrypted, but UAIP_SM_KEY in wp-config.php is missing or different from the key they were encrypted with. Those values show as empty until the original key is put back.', 'uaip-simple-membership' ) . '</p></div>';
	}

	/**
	 * Whether the current admin screen is one of ours.
	 *
	 * @param string $hook_suffix Hook suffix of the current screen.
	 * @return bool
	 */
	public static function is_our_screen( $hook_suffix ) {
		return false !== strpos( (string) $hook_suffix, 'uaip-sm-' );
	}

	/**
	 * Loads the admin stylesheet on our screens only.
	 *
	 * @param string $hook_suffix Hook suffix of the current screen.
	 */
	public function enqueue( $hook_suffix ) {
		if ( ! self::is_our_screen( $hook_suffix ) ) {
			return;
		}
		$css = 'build/admin/style.css';
		if ( is_readable( UAIP_SM_DIR . $css ) ) {
			wp_enqueue_style( 'uaip-sm-admin', UAIP_SM_URL . $css, array(), (string) filemtime( UAIP_SM_DIR . $css ) );
		}
	}

	/**
	 * Adds a Settings link on the Plugins screen.
	 *
	 * @param string[] $links Existing links.
	 * @return string[]
	 */
	public function action_links( $links ) {
		if ( current_user_can( Uaip_Sm_Install::CAP_MANAGE ) ) {
			array_unshift(
				$links,
				sprintf(
					'<a href="%s">%s</a>',
					esc_url( admin_url( 'admin.php?page=' . Uaip_Sm_Settings_Page::SLUG ) ),
					esc_html__( 'Settings', 'uaip-simple-membership' )
				)
			);
		}
		return $links;
	}
}
