<?php
/**
 * Plugin orchestrator.
 *
 * @package UaipMemberRegister
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Boots the plugin's components once.
 */
final class Uaip_Sm_Plugin {

	/**
	 * Singleton instance.
	 *
	 * @var Uaip_Sm_Plugin|null
	 */
	private static $instance = null;

	/**
	 * Whether boot() already ran.
	 *
	 * @var bool
	 */
	private $booted = false;

	/**
	 * Returns the shared instance.
	 *
	 * @return Uaip_Sm_Plugin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Registers all hooks.
	 */
	public function boot() {
		if ( $this->booted ) {
			return;
		}
		$this->booted = true;

		Uaip_Sm_Install::maybe_upgrade();
		Uaip_Sm_Install::register_hooks();
		( new Uaip_Sm_Access() )->register_hooks();
		Uaip_Sm_Members::register_hooks();
		Uaip_Sm_Files::register_hooks();
		Uaip_Sm_Cron::register_hooks();
		Uaip_Sm_Privacy::register_hooks();
		add_action( 'update_option_' . Uaip_Sm_Settings::OPTION, array( 'Uaip_Sm_Crypto', 'on_settings_change' ), 10, 2 );
		( new Uaip_Sm_Login() )->register_hooks();
		( new Uaip_Sm_Portal() )->register_hooks();
		( new Uaip_Sm_Rest() )->register_hooks();

		if ( is_admin() ) {
			( new Uaip_Sm_Admin_Menu() )->register_hooks();
			( new Uaip_Sm_Members_Page() )->register_hooks();
			( new Uaip_Sm_Fields_Page() )->register_hooks();
			( new Uaip_Sm_Types_Page() )->register_hooks();
			( new Uaip_Sm_Import_Page() )->register_hooks();
			( new Uaip_Sm_Certificates_Page() )->register_hooks();
			( new Uaip_Sm_Emails_Page() )->register_hooks();
			( new Uaip_Sm_Settings_Page() )->register_hooks();
			( new Uaip_Sm_Start() )->register_hooks();
		}
	}
}
