<?php
/**
 * Keeps members on the front end: no wp-admin and no admin bar for them (both settings,
 * on by default). Staff with any editing or membership capability are never affected.
 *
 * @package UaipMemberRegister
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Front-end-only access for members.
 */
final class Uaip_Sm_Access {

	/**
	 * Capabilities that make an account more than a member's: any of them and the plugin
	 * treats the account as staff.
	 */
	const PRIVILEGED_CAPS = array(
		'edit_posts',
		'upload_files',
		'list_users',
		'edit_users',
		'create_users',
		'delete_users',
		'promote_users',
		'manage_options',
		'activate_plugins',
		Uaip_Sm_Install::CAP_VIEW,
		Uaip_Sm_Install::CAP_MANAGE,
	);

	/**
	 * Registers hooks.
	 */
	public function register_hooks() {
		add_action( 'admin_init', array( $this, 'block_admin' ), 1 );
		add_filter( 'show_admin_bar', array( $this, 'show_admin_bar' ) );
		add_filter( 'login_redirect', array( $this, 'login_redirect' ), 10, 3 );
	}

	/**
	 * Membership Managers who cannot write posts would land on their profile after login;
	 * send them to the Members screen instead. Only the default destination is changed.
	 *
	 * @param string           $redirect_to           Destination.
	 * @param string           $requested_redirect_to Destination requested in the login URL.
	 * @param WP_User|WP_Error $user                  Logged-in user, or an error.
	 * @return string
	 */
	public function login_redirect( $redirect_to, $requested_redirect_to, $user ) {
		// The same values wp-login.php treats as "no particular destination".
		$requested = (string) $requested_redirect_to;
		$default   = in_array( $requested, array( '', 'wp-admin/', admin_url() ), true );
		if ( ! $user instanceof WP_User || ! $default ) {
			return $redirect_to;
		}
		if ( user_can( $user, Uaip_Sm_Install::CAP_VIEW ) && ! user_can( $user, 'edit_posts' ) ) {
			return admin_url( 'admin.php?page=uaip-sm-members' );
		}
		return $redirect_to;
	}

	/**
	 * Whether a user is "only a member": holds the member (or expired) role and nothing that
	 * marks them as site staff.
	 *
	 * @param WP_User|null $user User; defaults to the current user.
	 * @return bool
	 */
	public static function is_member_only( $user = null ) {
		$user = $user instanceof WP_User ? $user : wp_get_current_user();
		if ( ! $user->exists() ) {
			return false;
		}
		$roles = array_filter(
			array(
				(string) Uaip_Sm_Settings::get( 'member_role' ),
				(string) Uaip_Sm_Settings::get( 'expired_role' ),
			)
		);
		if ( array() === array_intersect( $roles, (array) $user->roles ) ) {
			return false;
		}
		return ! self::is_privileged( $user );
	}

	/**
	 * Whether an account holds any staff capability (or is a network super admin).
	 *
	 * @param WP_User $user User.
	 * @return bool
	 */
	public static function is_privileged( $user ) {
		if ( is_multisite() && is_super_admin( $user->ID ) ) {
			return true;
		}
		foreach ( self::PRIVILEGED_CAPS as $cap ) {
			if ( user_can( $user, $cap ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * User option (per site) set on the accounts this plugin creates for members.
	 */
	const CREATED_OPTION = 'uaip_sm_created';

	/**
	 * Marks an account as made by this plugin on this site.
	 *
	 * @param int $user_id User.
	 */
	public static function mark_created( $user_id ) {
		update_user_option( (int) $user_id, self::CREATED_OPTION, 1 );
	}

	/**
	 * Whether the current user may let the plugin change this WordPress account: link it to a
	 * member record, set its password, change its email or delete it.
	 *
	 * Anyone WordPress itself allows to edit (or delete) the user may. Membership Managers
	 * otherwise only reach the member logins this plugin created on this site, while they
	 * hold nothing but member rights and (on multisite) belong to no other site. Every other
	 * existing account (a shop customer, a subscriber, staff, a user of another site in the
	 * network) needs an administrator.
	 *
	 * @param WP_User|int|null $user   Account.
	 * @param string           $action 'edit' or 'delete'.
	 * @return bool
	 */
	public static function can_manage_account( $user, $action = 'edit' ) {
		$user = $user instanceof WP_User ? $user : get_userdata( (int) $user );
		if ( ! $user || ! $user->exists() ) {
			return false;
		}
		if ( current_user_can( 'delete' === $action ? 'delete_user' : 'edit_user', $user->ID ) ) {
			return true;
		}
		if ( ! get_user_option( self::CREATED_OPTION, $user->ID ) || self::is_privileged( $user ) ) {
			return false;
		}
		if ( is_multisite() && count( get_blogs_of_user( $user->ID ) ) > 1 ) {
			return false;
		}
		$plain = array_keys( Uaip_Sm_Settings::member_roles() );
		return array() === array_diff( (array) $user->roles, $plain );
	}

	/**
	 * Sends members who open wp-admin back to the site. AJAX and admin-post requests still
	 * work, because front-end forms use them.
	 */
	public function block_admin() {
		if ( wp_doing_ajax() || ! Uaip_Sm_Settings::get( 'block_admin' ) || ! self::is_member_only() ) {
			return;
		}
		$script = isset( $_SERVER['SCRIPT_NAME'] ) ? basename( sanitize_text_field( wp_unslash( $_SERVER['SCRIPT_NAME'] ) ) ) : '';
		if ( 'admin-post.php' === $script ) {
			return;
		}
		/**
		 * Where members are sent when they open wp-admin.
		 *
		 * @param string $url Default: the site's home page.
		 */
		$target = (string) apply_filters( 'uaip_sm_admin_redirect', home_url( '/' ) );
		wp_safe_redirect( $target );
		exit;
	}

	/**
	 * Hides the admin bar from members.
	 *
	 * @param bool $show Whether WordPress would show it.
	 * @return bool
	 */
	public function show_admin_bar( $show ) {
		if ( $show && Uaip_Sm_Settings::get( 'hide_admin_bar' ) && self::is_member_only() ) {
			return false;
		}
		return $show;
	}
}
