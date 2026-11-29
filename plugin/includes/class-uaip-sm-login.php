<?php
/**
 * Logging in: members may use their membership ID (or email, per settings), failed logins
 * are counted per account from each IP address and per IP address, and lock further
 * attempts for a while; error messages never tell whether an account exists, and the
 * "must change password" flag is cleared whenever the password really changes.
 *
 * Only member logins are affected: accounts linked to a member record that hold nothing but
 * member rights, and names that match no account at all. Administrators, editors, shop
 * customers and every other account log in exactly as WordPress (and any security plugin)
 * decides.
 *
 * Failures are counted per account *and* IP address, so nobody can keep someone else's
 * account locked from their own machine; the separate per-IP limit stops one address from
 * guessing across many member accounts.
 *
 * These rules apply to every login path that goes through the authenticate filter: the
 * plugin's own form, wp-login.php and XML-RPC (application passwords are checked by core
 * outside it).
 *
 * @package UaipMemberRegister
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Login rules and lockout.
 */
final class Uaip_Sm_Login {

	/** The per-IP limit is this many times the per-account limit (offices share one IP). */
	const IP_FACTOR = 4;

	/**
	 * True while the plugin itself sets a first password, so the flag is not cleared.
	 *
	 * @var bool
	 */
	public static $setting_initial = false;

	/**
	 * Registers hooks.
	 */
	public function register_hooks() {
		add_filter( 'authenticate', array( $this, 'map_member_no' ), 15, 3 );
		add_filter( 'authenticate', array( $this, 'enforce' ), 100, 3 );
		add_action( 'wp_login_failed', array( $this, 'failed' ), 10, 2 );
		add_action( 'wp_login', array( $this, 'succeeded' ), 10, 2 );
		add_action( 'wp_set_password', array( $this, 'password_changed' ), 10, 2 );
		add_filter( 'shake_error_codes', array( $this, 'shake_codes' ) );
	}

	/**
	 * Turns a membership ID into its WordPress account and checks the password.
	 *
	 * @param WP_User|WP_Error|null $user     Result so far.
	 * @param string                $username What was typed in the login box.
	 * @param string                $password Password.
	 * @return WP_User|WP_Error|null
	 */
	public function map_member_no( $user, $username, $password ) {
		if ( $user instanceof WP_User || '' === trim( (string) $username ) || '' === (string) $password ) {
			return $user;
		}
		if ( 'email' === Uaip_Sm_Settings::get( 'login_identifier' ) || false !== strpos( (string) $username, '@' ) ) {
			return $user;
		}
		$member = Uaip_Sm_Members::find_by_member_no( (string) $username );
		if ( ! $member || ! $member['user_id'] ) {
			return $user;
		}
		$account = get_userdata( (int) $member['user_id'] );
		if ( ! $account ) {
			return $user;
		}
		return wp_authenticate_username_password( null, $account->user_login, $password );
	}

	/**
	 * Final say on every login: lockouts, the member identifier setting and generic errors.
	 *
	 * @param WP_User|WP_Error|null $user     Result so far.
	 * @param string                $username What was typed in the login box.
	 * @return WP_User|WP_Error|null
	 */
	public function enforce( $user, $username ) {
		$username = (string) $username;
		if ( '' === trim( $username ) && ! $user instanceof WP_User ) {
			return $user;
		}
		$scope = $user instanceof WP_User ? self::scope_of_user( $user ) : self::scope( $username );
		if ( 'other' === $scope ) {
			return $user; // Not a member login: WordPress decides.
		}
		$wait = self::locked_minutes( $username );
		if ( $wait > 0 ) {
			return new WP_Error(
				'uaip_sm_locked',
				sprintf(
					/* translators: %d: minutes. */
					_n( 'Too many failed login attempts. Please try again in %d minute.', 'Too many failed login attempts. Please try again in %d minutes.', $wait, 'uaip-member-register' ),
					$wait
				)
			);
		}

		if ( $user instanceof WP_User ) {
			$mode = (string) Uaip_Sm_Settings::get( 'login_identifier' );
			if ( 'both' !== $mode ) {
				$typed_email = false !== strpos( $username, '@' );
				if ( ( 'member_no' === $mode && $typed_email ) || ( 'email' === $mode && ! $typed_email ) ) {
					return self::generic_error();
				}
			}
			// Any successful check of the password (not only wp_signon) resets the count.
			self::clear_account( $user->ID );
			return $user;
		}

		if ( is_wp_error( $user ) && array_intersect( $user->get_error_codes(), array( 'invalid_username', 'invalid_email', 'incorrect_password' ) ) ) {
			return self::generic_error();
		}
		return $user;
	}

	/**
	 * The one message for "no such account" and "wrong password".
	 *
	 * @return WP_Error
	 */
	public static function generic_error() {
		return new WP_Error(
			'uaip_sm_invalid_login',
			sprintf(
				'%1$s <a href="%2$s">%3$s</a>',
				esc_html__( 'The login details are not correct.', 'uaip-member-register' ),
				esc_url( wp_lostpassword_url() ),
				esc_html__( 'Forgot your password?', 'uaip-member-register' )
			)
		);
	}

	/**
	 * Lets wp-login.php shake the form for our errors too.
	 *
	 * @param string[] $codes Error codes.
	 * @return string[]
	 */
	public function shake_codes( $codes ) {
		$codes[] = 'uaip_sm_invalid_login';
		$codes[] = 'uaip_sm_locked';
		return $codes;
	}

	/**
	 * Counts a failed login for the account and the IP address.
	 *
	 * @param string   $username What was typed.
	 * @param WP_Error $error    Why it failed.
	 */
	public function failed( $username, $error = null ) {
		if ( $error instanceof WP_Error && in_array( 'uaip_sm_locked', $error->get_error_codes(), true ) ) {
			return; // Attempts during a lockout do not make it longer.
		}
		if ( $error instanceof WP_Error && array_intersect( $error->get_error_codes(), array( 'empty_username', 'empty_password' ) ) ) {
			return;
		}
		$scope = self::scope( (string) $username );
		if ( 'other' === $scope ) {
			return;
		}
		$attempts = (int) Uaip_Sm_Settings::get( 'lockout_attempts' );
		$ip       = self::ip();
		if ( 'member' === $scope ) {
			self::bump( self::account_key( (string) $username ), $attempts, $ip );
		}
		if ( '' !== $ip ) {
			self::bump( 'ip:' . $ip, $attempts * self::IP_FACTOR );
		}
	}

	/**
	 * A successful login clears the account's failure count (not the IP's).
	 *
	 * @param string  $user_login Login name.
	 * @param WP_User $user       User.
	 */
	public function succeeded( $user_login, $user ) {
		delete_transient( self::transient( 'u:' . $user->ID ) );
	}

	/**
	 * The password changed: the member no longer has to change it.
	 *
	 * @param string $password Plain password (unused).
	 * @param int    $user_id  User.
	 */
	public function password_changed( $password, $user_id ) {
		if ( self::$setting_initial ) {
			return;
		}
		$member = Uaip_Sm_Members::find_by_user( (int) $user_id );
		if ( $member && $member['must_change_password'] ) {
			Uaip_Sm_Members::set_must_change( (int) $member['id'], false );
		}
	}

	/**
	 * Minutes left of a lockout for this login name or the current IP address (0 = none).
	 *
	 * @param string $username Login name, email or membership ID.
	 * @return int
	 */
	public static function locked_minutes( $username ) {
		$scope = self::scope( $username );
		if ( 'other' === $scope ) {
			return 0;
		}
		$ip   = self::ip();
		$keys = 'member' === $scope ? array( array( self::account_key( $username ), $ip ) ) : array();
		if ( '' !== $ip ) {
			$keys[] = array( 'ip:' . $ip, '' );
		}
		$until = 0;
		foreach ( $keys as $key ) {
			$data = get_transient( self::transient( $key[0] ) );
			if ( is_array( $data ) && isset( $data[ $key[1] ] ) && is_array( $data[ $key[1] ] ) && ! empty( $data[ $key[1] ]['until'] ) ) {
				$until = max( $until, (int) $data[ $key[1] ]['until'] );
			}
		}
		return $until > time() ? (int) ceil( ( $until - time() ) / 60 ) : 0;
	}

	/**
	 * Removes the lockout and counts of an account from every IP address (used by admins and
	 * tests).
	 *
	 * @param int $user_id User.
	 */
	public static function clear_account( $user_id ) {
		delete_transient( self::transient( 'u:' . (int) $user_id ) );
	}

	/**
	 * One counter key per account however it was typed (login, email or membership ID);
	 * names that match no account are counted as typed.
	 *
	 * @param string $username What was typed.
	 * @return string
	 */
	private static function account_key( $username ) {
		$user = self::resolve( $username );
		return $user ? 'u:' . $user->ID : 'n:' . strtolower( trim( $username ) );
	}

	/**
	 * The account a login name, email or membership ID belongs to.
	 *
	 * @param string $username What was typed.
	 * @return WP_User|false
	 */
	private static function resolve( $username ) {
		$username = trim( (string) $username );
		if ( '' === $username ) {
			return false;
		}
		$user = get_user_by( 'login', $username );
		if ( ! $user && false !== strpos( $username, '@' ) ) {
			$user = get_user_by( 'email', $username );
		}
		if ( ! $user ) {
			$member = Uaip_Sm_Members::find_by_member_no( $username );
			$user   = $member && $member['user_id'] ? get_userdata( (int) $member['user_id'] ) : false;
		}
		return $user ? $user : false;
	}

	/**
	 * Whose login this is: "member" (a member-only account with a member record), "unknown"
	 * (no account at all) or "other" (any other account, left to WordPress).
	 *
	 * @param string $username What was typed.
	 * @return string
	 */
	private static function scope( $username ) {
		$user = self::resolve( $username );
		return $user ? self::scope_of_user( $user ) : 'unknown';
	}

	/**
	 * Scope of an existing account.
	 *
	 * @param WP_User $user Account.
	 * @return string
	 */
	private static function scope_of_user( $user ) {
		return ( Uaip_Sm_Access::is_member_only( $user ) && Uaip_Sm_Members::find_by_user( $user->ID ) ) ? 'member' : 'other';
	}

	/**
	 * Adds a failure and starts a lockout at the limit. One transient per key holds a counter
	 * per IP address (account keys) or a single one under '' (IP keys).
	 *
	 * @param string $key   Counter key.
	 * @param int    $limit Failures allowed.
	 * @param string $sub   IP address for account keys.
	 */
	private static function bump( $key, $limit, $sub = '' ) {
		$minutes = (int) Uaip_Sm_Settings::get( 'lockout_minutes' );
		$name    = self::transient( $key );
		$data    = get_transient( $name );
		$data    = is_array( $data ) ? $data : array();
		$entry   = isset( $data[ $sub ] ) && is_array( $data[ $sub ] ) ? $data[ $sub ] : array(
			'n'     => 0,
			'until' => 0,
		);
		++$entry['n'];
		if ( $entry['n'] >= $limit ) {
			$entry['until'] = time() + $minutes * MINUTE_IN_SECONDS;
			$entry['n']     = 0;
		}
		unset( $data[ $sub ] );
		$data[ $sub ] = $entry;
		// Keep the most recent addresses only.
		$data = array_slice( $data, -50, null, true );
		set_transient( $name, $data, $minutes * MINUTE_IN_SECONDS );
	}

	/**
	 * Transient name of a counter.
	 *
	 * @param string $key Counter key.
	 * @return string
	 */
	private static function transient( $key ) {
		return 'uaip_sm_lf_' . md5( $key );
	}

	/**
	 * The visitor's IP address (REMOTE_ADDR only: forwarded headers can be forged).
	 *
	 * @return string
	 */
	private static function ip() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		/**
		 * The IP address used for login lockouts. Sites behind a trusted proxy can return the
		 * forwarded address here.
		 *
		 * @param string $ip REMOTE_ADDR.
		 */
		$ip = (string) apply_filters( 'uaip_sm_client_ip', $ip );
		return filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '';
	}
}
