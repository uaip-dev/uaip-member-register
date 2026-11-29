<?php
/**
 * Site-wide settings (one option array). This class owns the defaults and the sanitising so
 * every component reads settings the same way.
 *
 * @package UaipMemberRegister
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads and sanitises the `uaip_sm_settings` option.
 */
final class Uaip_Sm_Settings {

	const OPTION = 'uaip_sm_settings';

	/** What members type in the "Membership ID" box on the login form. */
	const LOGIN_IDENTIFIERS = array( 'both', 'member_no', 'email' );

	/**
	 * How a new member gets a first password:
	 * - link:  an emailed set-password link (default);
	 * - field: taken once from a member field such as the IC number, and must be changed at
	 *          first login.
	 */
	const PASSWORD_MODES = array( 'link', 'field' );

	/**
	 * Capabilities a role may hold and still be given to members. Anything more (edit_posts,
	 * upload_files, manage_options…) would let the member role do things in WordPress that a
	 * membership admin cannot see from this plugin, so such roles are refused.
	 */
	const MEMBER_ROLE_CAPS = array( 'read', 'level_0' );

	/**
	 * Sanitised settings for the stored option whose hash is in $cache_hash.
	 *
	 * @var array<string,mixed>|null
	 */
	private static $cache = null;

	/**
	 * Hash of the stored option the cache was built from.
	 *
	 * @var string
	 */
	private static $cache_hash = '';

	/**
	 * Default values.
	 *
	 * @return array<string,mixed>
	 */
	public static function defaults() {
		return array(
			'login_identifier'    => 'both',
			'password_mode'       => 'link',
			'password_field'      => '',
			'lockout_attempts'    => 5,
			'lockout_minutes'     => 15,
			'member_role'         => Uaip_Sm_Install::ROLE_MEMBER,
			'expired_role'        => '',
			'block_admin'         => true,
			'hide_admin_bar'      => true,
			'delete_data'         => false,
			'currency'            => '',
			'portal_page'         => 0,
			'portal_details'      => true,
			'portal_password'     => true,
			'portal_certificates' => true,
			'cert_hide_expired'   => false,
			'pay_instructions'    => '',
			'encrypt_sensitive'   => false,
		);
	}

	/**
	 * All settings merged over the defaults.
	 *
	 * @return array<string,mixed>
	 */
	public static function all() {
		$saved = get_option( self::OPTION, array() );
		$saved = is_array( $saved ) ? $saved : array();
		// The encryption setting also depends on whether the key is defined.
		$hash = md5( (string) wp_json_encode( $saved ) . ( defined( 'UAIP_SM_KEY' ) ? '1' : '0' ) );
		if ( null === self::$cache || self::$cache_hash !== $hash ) {
			self::$cache      = self::sanitize( $saved );
			self::$cache_hash = $hash;
		}
		return self::$cache;
	}

	/**
	 * One setting.
	 *
	 * @param string $key Setting key.
	 * @return mixed
	 */
	public static function get( $key ) {
		$all = self::all();
		return isset( $all[ $key ] ) ? $all[ $key ] : null;
	}

	/**
	 * Roles that may be given to members (see MEMBER_ROLE_CAPS), as slug => translated name.
	 *
	 * @return array<string,string>
	 */
	public static function member_roles() {
		$out = array();
		foreach ( wp_roles()->roles as $slug => $role ) {
			$caps = array_keys( array_filter( (array) $role['capabilities'] ) );
			if ( array() === array_diff( $caps, self::MEMBER_ROLE_CAPS ) ) {
				$out[ $slug ] = translate_user_role( $role['name'] );
			}
		}
		return $out;
	}

	/**
	 * Sanitises a settings array (also used as the Settings API callback).
	 *
	 * @param array<string,mixed> $input Raw values.
	 * @return array<string,mixed>
	 */
	public static function sanitize( $input ) {
		$d   = self::defaults();
		$in  = is_array( $input ) ? $input : array();
		$out = $d;

		$login                   = isset( $in['login_identifier'] ) ? (string) $in['login_identifier'] : '';
		$out['login_identifier'] = in_array( $login, self::LOGIN_IDENTIFIERS, true ) ? $login : $d['login_identifier'];

		$mode                 = isset( $in['password_mode'] ) ? (string) $in['password_mode'] : '';
		$out['password_mode'] = in_array( $mode, self::PASSWORD_MODES, true ) ? $mode : $d['password_mode'];

		$field                 = isset( $in['password_field'] ) ? sanitize_key( (string) $in['password_field'] ) : '';
		$sources               = Uaip_Sm_Fields::password_source_fields();
		$out['password_field'] = isset( $sources[ $field ] ) ? $field : '';
		if ( '' === $out['password_field'] ) {
			// Without a field to take the password from, fall back to emailed links.
			$out['password_mode'] = 'link';
		}

		$out['lockout_attempts'] = self::int_in( $in, 'lockout_attempts', 3, 20, $d['lockout_attempts'] );
		$out['lockout_minutes']  = self::int_in( $in, 'lockout_minutes', 1, 1440, $d['lockout_minutes'] );

		$allowed             = self::member_roles();
		$role                = isset( $in['member_role'] ) ? (string) $in['member_role'] : '';
		$out['member_role']  = isset( $allowed[ $role ] ) ? $role : $d['member_role'];
		$expired             = isset( $in['expired_role'] ) ? (string) $in['expired_role'] : '';
		$out['expired_role'] = ( isset( $allowed[ $expired ] ) && $expired !== $out['member_role'] ) ? $expired : '';

		$page               = isset( $in['portal_page'] ) ? absint( $in['portal_page'] ) : 0;
		$out['portal_page'] = ( $page && 'page' === get_post_type( $page ) ) ? $page : 0;

		$pay                     = isset( $in['pay_instructions'] ) ? wp_kses_post( (string) $in['pay_instructions'] ) : '';
		$out['pay_instructions'] = substr( trim( $pay ), 0, 3000 );

		$currency        = isset( $in['currency'] ) ? trim( sanitize_text_field( (string) $in['currency'] ) ) : '';
		$out['currency'] = substr( $currency, 0, 8 );

		// The settings form sends a hidden "0" before each checkbox, so a missing key means
		// "not part of this input" (keep the default), never "unticked".
		foreach ( array( 'block_admin', 'hide_admin_bar', 'delete_data', 'portal_details', 'portal_password', 'portal_certificates', 'cert_hide_expired', 'encrypt_sensitive' ) as $flag ) {
			$out[ $flag ] = array_key_exists( $flag, $in ) ? (bool) $in[ $flag ] : $d[ $flag ];
		}
		// Deleting all data on uninstall is as destructive as Start over: only administrators
		// may switch it, a Membership Manager's save keeps the stored value.
		if ( is_user_logged_in() && ! current_user_can( 'manage_options' ) ) {
			$stored             = get_option( self::OPTION, array() );
			$out['delete_data'] = is_array( $stored ) && ! empty( $stored['delete_data'] );
		}
		// Encryption needs the key; without it the setting stays off.
		$out['encrypt_sensitive'] = $out['encrypt_sensitive'] && Uaip_Sm_Crypto::available();

		return $out;
	}

	/**
	 * Reads an integer and clamps it, falling back to the default when missing or not numeric.
	 *
	 * @param array<string,mixed> $in       Input.
	 * @param string              $key      Key.
	 * @param int                 $min      Lowest allowed.
	 * @param int                 $max      Highest allowed.
	 * @param int                 $fallback Default.
	 * @return int
	 */
	private static function int_in( $in, $key, $min, $max, $fallback ) {
		if ( ! isset( $in[ $key ] ) || ! is_numeric( $in[ $key ] ) ) {
			return $fallback;
		}
		return min( $max, max( $min, (int) $in[ $key ] ) );
	}

	/**
	 * URL of the member portal page, or '' when none is set.
	 *
	 * @return string
	 */
	public static function portal_url() {
		$page = (int) self::get( 'portal_page' );
		if ( ! $page || 'publish' !== get_post_status( $page ) ) {
			return '';
		}
		return (string) get_permalink( $page );
	}
}
