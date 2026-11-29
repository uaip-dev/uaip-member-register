<?php
/**
 * Member records: reading, validating, saving and deleting them, and keeping each one in
 * step with its WordPress user (email, display name and role, in both directions).
 *
 * @package UaipMemberRegister
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The member repository.
 */
final class Uaip_Sm_Members {

	/**
	 * SQL for the effective status of `m` (with its company joined as `p`), the same rules as
	 * status(). Two %s placeholders: today, today.
	 */
	const EFFECTIVE_STATUS = "(CASE WHEN m.parent_id IS NULL THEN (CASE WHEN m.status = 'active' AND m.valid_until < %s THEN 'expired' ELSE m.status END) ELSE (CASE WHEN p.id IS NULL THEN 'suspended' WHEN p.status <> 'active' THEN p.status WHEN p.valid_until < %s THEN 'expired' ELSE m.status END) END)";

	/** SQL for the effective valid-until date (staff take the company's). */
	const EFFECTIVE_UNTIL = '(CASE WHEN m.parent_id IS NULL THEN m.valid_until ELSE p.valid_until END)';

	/** First-password choices when a member is added. */
	const PASSWORD_CHOICES = array( 'field', 'link', 'none' );

	/**
	 * True while this class updates a WordPress user, so the profile_update hook does not
	 * copy the same change back.
	 *
	 * @var bool
	 */
	private static $syncing = false;

	/**
	 * Company records already read in this request (for staff status).
	 *
	 * @var array<int,array<string,mixed>|null>
	 */
	private static $parents = array();

	/**
	 * Registers the user-sync hooks (front end and admin).
	 */
	public static function register_hooks() {
		add_action( 'profile_update', array( __CLASS__, 'on_profile_update' ), 10, 1 );
		add_action( 'deleted_user', array( __CLASS__, 'on_deleted_user' ), 10, 1 );
	}

	/**
	 * A member record with its field values, or null.
	 *
	 * @param int $id Member id.
	 * @return array<string,mixed>|null
	 */
	public static function get( $id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- our own table.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', Uaip_Sm_Install::table( 'members' ), (int) $id ), ARRAY_A );
		return $row ? self::hydrate( $row ) : null;
	}

	/**
	 * The member record linked to a WordPress user, or null.
	 *
	 * @param int $user_id User id.
	 * @return array<string,mixed>|null
	 */
	public static function find_by_user( $user_id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- our own table.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE user_id = %d', Uaip_Sm_Install::table( 'members' ), (int) $user_id ), ARRAY_A );
		return $row ? self::hydrate( $row ) : null;
	}

	/**
	 * The member record with a member number (case-insensitive), or null.
	 *
	 * @param string $member_no Member number.
	 * @return array<string,mixed>|null
	 */
	public static function find_by_member_no( $member_no ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- our own table.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE member_no = %s', Uaip_Sm_Install::table( 'members' ), trim( (string) $member_no ) ), ARRAY_A );
		return $row ? self::hydrate( $row ) : null;
	}

	/**
	 * Casts columns and adds the `values` array.
	 *
	 * @param array<string,mixed> $row Database row.
	 * @return array<string,mixed>
	 */
	private static function hydrate( $row ) {
		foreach ( array( 'id', 'user_id', 'parent_id', 'is_primary', 'must_change_password' ) as $col ) {
			$row[ $col ] = null === $row[ $col ] ? null : (int) $row[ $col ];
		}
		$row['values'] = self::values_for( array( (int) $row['id'] ) )[ (int) $row['id'] ];
		return $row;
	}

	/**
	 * Field values of several members.
	 *
	 * @param int[] $ids Member ids.
	 * @return array<int,array<string,string>> member id => key => value
	 */
	public static function values_for( $ids ) {
		$ids = array_values( array_unique( array_map( 'intval', $ids ) ) );
		$out = array_fill_keys( $ids, array() );
		if ( array() === $ids ) {
			return $out;
		}
		global $wpdb;
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- the IN list is placeholders only.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT member_id, field_key, value FROM %i WHERE member_id IN ($placeholders)", array_merge( array( Uaip_Sm_Install::table( 'values' ) ), $ids ) ), ARRAY_A );
		foreach ( (array) $rows as $r ) {
			$out[ (int) $r['member_id'] ][ (string) $r['field_key'] ] = Uaip_Sm_Crypto::decrypt( (string) $r['value'] );
		}
		return $out;
	}

	/**
	 * A field's value of a member record: a column or a stored value.
	 *
	 * @param array<string,mixed> $member Member record.
	 * @param string              $key    Field key.
	 * @return string
	 */
	public static function value( $member, $key ) {
		if ( Uaip_Sm_Fields::is_column( $key ) ) {
			return isset( $member[ $key ] ) ? (string) $member[ $key ] : '';
		}
		return isset( $member['values'][ $key ] ) ? (string) $member['values'][ $key ] : '';
	}

	/**
	 * Effective status: active members past their valid-until date are "expired".
	 *
	 * @param array<string,mixed> $member Member record.
	 * @return string active, expired, pending or suspended.
	 */
	public static function status( $member ) {
		$status = (string) $member['status'];
		if ( ! empty( $member['parent_id'] ) ) {
			// Staff logins share the company's validity; a staff login can also be suspended
			// or pending on its own.
			$company = self::parent_of( $member );
			$outer   = $company ? self::status( $company ) : 'suspended';
			return 'active' !== $outer ? $outer : $status;
		}
		if ( 'active' === $status && ! empty( $member['valid_until'] ) && $member['valid_until'] < current_time( 'Y-m-d' ) ) {
			return 'expired';
		}
		return $status;
	}

	/**
	 * The company record of a staff login (cached for the request).
	 *
	 * @param array<string,mixed> $member Staff record.
	 * @return array<string,mixed>|null
	 */
	public static function parent_of( $member ) {
		$pid = (int) $member['parent_id'];
		if ( ! $pid ) {
			return null;
		}
		if ( ! array_key_exists( $pid, self::$parents ) ) {
			self::$parents[ $pid ] = self::get( $pid );
		}
		return self::$parents[ $pid ];
	}

	/**
	 * What kind of record: "staff" (a login under a company), "company" (a company record
	 * without a login) or "normal" (a personal membership).
	 *
	 * @param string $type      Membership type.
	 * @param int    $parent_id Company record, 0 for none.
	 * @return string
	 */
	public static function role( $type, $parent_id ) {
		if ( $parent_id ) {
			return 'staff';
		}
		return Uaip_Sm_Types::is_company( (string) $type ) ? 'company' : 'normal';
	}

	/**
	 * The kind of an existing record.
	 *
	 * @param array<string,mixed> $member Member.
	 * @return string
	 */
	public static function role_of( $member ) {
		return self::role( (string) $member['type'], (int) $member['parent_id'] );
	}

	/**
	 * Staff logins of a company, primary contact first.
	 *
	 * @param int $company_id Company record.
	 * @return array<int,array<string,mixed>>
	 */
	public static function staff_of( $company_id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- our own table.
		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE parent_id = %d ORDER BY is_primary DESC, member_no ASC', Uaip_Sm_Install::table( 'members' ), (int) $company_id ) );
		return array_values( array_filter( array_map( array( __CLASS__, 'get' ), array_map( 'intval', (array) $ids ) ) ) );
	}

	/**
	 * The next staff login ID of a company: its membership ID plus -01, -02…
	 *
	 * @param array<string,mixed> $company Company record.
	 * @param int                 $after   Also skip numbers up to this one (for batches).
	 * @return string
	 */
	public static function next_staff_number( $company, $after = 0 ) {
		global $wpdb;
		$prefix = (string) $company['member_no'] . '-';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- live numbers from our own table.
		$numbers = $wpdb->get_col( $wpdb->prepare( 'SELECT member_no FROM %i WHERE member_no LIKE %s', Uaip_Sm_Install::table( 'members' ), $wpdb->esc_like( $prefix ) . '%' ) );
		$max     = (int) $after;
		foreach ( (array) $numbers as $no ) {
			if ( preg_match( '/^' . preg_quote( $prefix, '/' ) . '(\d+)$/i', (string) $no, $m ) ) {
				$max = max( $max, (int) $m[1] );
			}
		}
		return $prefix . str_pad( (string) ( $max + 1 ), 2, '0', STR_PAD_LEFT );
	}

	/**
	 * Makes a staff login the primary contact of its company (the one who sees fees).
	 *
	 * @param int $staff_id Staff record.
	 * @return bool
	 */
	public static function set_primary( $staff_id ) {
		$staff = self::get( $staff_id );
		if ( ! $staff || ! $staff['parent_id'] ) {
			return false;
		}
		global $wpdb;
		$table = Uaip_Sm_Install::table( 'members' );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- our own table.
		$wpdb->update( $table, array( 'is_primary' => 0 ), array( 'parent_id' => (int) $staff['parent_id'] ) );
		$wpdb->update( $table, array( 'is_primary' => 1 ), array( 'id' => (int) $staff['id'] ) );
		// phpcs:enable
		Uaip_Sm_Log::add( 'primary_contact_set', (int) $staff['parent_id'], array( 'member_no' => $staff['member_no'] ) );
		return true;
	}

	/**
	 * Validates and saves a member. On create a WordPress user is created, or an existing
	 * user with the same email address is linked.
	 *
	 * @param array<string,mixed> $input Field key => submitted value. Fields left out keep
	 *                                   their current value (or stay empty on create).
	 * @param int                 $id    Member id, 0 to create.
	 * @param array<string,mixed> $opts  On create: `password` (field|link|none), `parent_id`
	 *                                   (company record, for a staff login). On update:
	 *                                   `log_action` (default member_updated). Both:
	 *                                   `log_details` added to the log entry.
	 * @return int|WP_Error Member id, or an error whose data holds `errors` (key => message).
	 */
	public static function save( $input, $id = 0, $opts = array() ) {
		$existing = $id ? self::get( $id ) : null;
		if ( $id && ! $existing ) {
			return new WP_Error( 'uaip_sm_not_found', __( 'That member record no longer exists.', 'uaip-member-register' ) );
		}
		$input     = (array) $input;
		$parent_id = $existing ? (int) $existing['parent_id'] : ( isset( $opts['parent_id'] ) ? (int) $opts['parent_id'] : 0 );
		if ( ! $existing && $parent_id && ( ! isset( $input['member_no'] ) || '' === trim( (string) $input['member_no'] ) ) ) {
			$company = self::get( $parent_id );
			if ( $company ) {
				$input['member_no'] = self::next_staff_number( $company );
			}
		}
		$clean = self::validate( $input, $existing, $parent_id );
		if ( is_wp_error( $clean ) ) {
			return $clean;
		}
		self::$parents = array();
		return $existing ? self::update( $existing, $clean, $opts ) : self::create( $clean, $opts + array( 'parent_id' => $parent_id ) );
	}

	/**
	 * Checks values without saving anything (used by the import dry run).
	 *
	 * @param array<string,mixed>      $input    Field key => value.
	 * @param array<string,mixed>|null $existing  Current record, null for a new member.
	 * @param int                      $parent_id Company record of a new staff login.
	 * @return array<string,string>|WP_Error Normalised values, or errors keyed by field.
	 */
	public static function check( $input, $existing = null, $parent_id = 0 ) {
		return self::validate( (array) $input, $existing, $existing ? (int) $existing['parent_id'] : (int) $parent_id );
	}

	/**
	 * Checks submitted values against the field definitions.
	 *
	 * @param array<string,mixed>      $input     Submitted values.
	 * @param array<string,mixed>|null $existing  Current record, null on create.
	 * @param int                      $parent_id Company record of a staff login.
	 * @return array<string,string>|WP_Error Normalised values of the submitted fields.
	 */
	private static function validate( $input, $existing, $parent_id = 0 ) {
		$types  = Uaip_Sm_Types::keys();
		$errors = array();
		if ( $parent_id ) {
			// A staff login takes its type from the company.
			$company = self::get( $parent_id );
			if ( ! $company || $company['parent_id'] || ! Uaip_Sm_Types::is_company( (string) $company['type'] ) ) {
				return new WP_Error( 'uaip_sm_invalid', __( 'Staff logins can only be added to a company membership.', 'uaip-member-register' ), array( 'errors' => array( '_company' => __( 'Staff logins can only be added to a company membership.', 'uaip-member-register' ) ) ) );
			}
			$type = (string) $company['type'];
			unset( $input['type'], $input['valid_until'], $input['joined_on'] );
		} else {
			$type = isset( $input['type'] ) ? (string) $input['type'] : ( $existing ? (string) $existing['type'] : '' );
			if ( '' === $type && array() !== $types ) {
				$type          = $types[0];
				$input['type'] = $type;
			}
			if ( $existing && $type !== (string) $existing['type'] && Uaip_Sm_Types::is_company( $type ) !== Uaip_Sm_Types::is_company( (string) $existing['type'] ) ) {
				$errors['type'] = __( 'A member cannot be moved between a company membership and a personal one. Add a new record instead.', 'uaip-member-register' );
			}
		}
		$role = self::role( $type, $parent_id );

		$clean = array();
		foreach ( Uaip_Sm_Fields::all() as $field ) {
			$key = $field['key'];
			if ( 'heading' === $field['type'] || ( ! array_key_exists( $key, $input ) && $existing ) ) {
				continue;
			}
			if ( ! Uaip_Sm_Fields::applies_to( $field, $type ) || ! Uaip_Sm_Fields::for_record( $field, $role ) || isset( $errors[ $key ] ) ) {
				continue;
			}
			$value = Uaip_Sm_Fields::normalize( $field, array_key_exists( $key, $input ) ? $input[ $key ] : '' );
			if ( is_wp_error( $value ) ) {
				$errors[ $key ] = $value->get_error_message();
				continue;
			}
			if ( 'status' === $key && '' === $value ) {
				$value = 'active';
			}
			if ( $field['required'] && '' === $value ) {
				/* translators: %s: field label. */
				$errors[ $key ] = sprintf( __( '%s is required.', 'uaip-member-register' ), Uaip_Sm_Fields::label( $field ) );
				continue;
			}
			if ( $field['unique'] && '' !== $value && self::is_taken( $field, $value, $existing ? (int) $existing['id'] : 0 ) ) {
				/* translators: %s: field label. */
				$errors[ $key ] = sprintf( __( 'Another member already has this %s.', 'uaip-member-register' ), Uaip_Sm_Fields::label( $field ) );
				continue;
			}
			$clean[ $key ] = $value;
		}

		// The email address must not belong to some other WordPress account. On create an
		// account that is not yet a member is linked instead.
		if ( 'company' !== $role && ! isset( $errors['email'] ) && isset( $clean['email'] ) && '' !== $clean['email'] ) {
			$owner = (int) email_exists( $clean['email'] );
			$mine  = $existing ? (int) $existing['user_id'] : 0;
			if ( $owner && $owner !== $mine && ( $existing || self::find_by_user( $owner ) ) ) {
				$errors['email'] = __( 'This email address belongs to another WordPress account.', 'uaip-member-register' );
			}
		}

		if ( array() !== $errors ) {
			return new WP_Error( 'uaip_sm_invalid', implode( ' ', $errors ), array( 'errors' => $errors ) );
		}
		return $clean;
	}

	/**
	 * Whether another member already holds a value of a unique field.
	 *
	 * @param array<string,mixed> $field Definition.
	 * @param string              $value Normalised value.
	 * @param int                 $id    Member to ignore.
	 * @return bool
	 */
	private static function is_taken( $field, $value, $id ) {
		global $wpdb;
		if ( 'member_no' === $field['key'] ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- live check on our own table.
			return (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE member_no = %s AND id <> %d LIMIT 1', Uaip_Sm_Install::table( 'members' ), $value, $id ) );
		}
		if ( Uaip_Sm_Fields::is_column( $field ) ) {
			return false;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- live check on our own table.
		return (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT member_id FROM %i WHERE field_key = %s AND lookup = %s AND member_id <> %d LIMIT 1', Uaip_Sm_Install::table( 'values' ), $field['key'], Uaip_Sm_Crypto::lookup( $field, $value ), $id ) );
	}

	/**
	 * Creates a member and its WordPress user.
	 *
	 * @param array<string,string> $clean Validated values.
	 * @param array<string,mixed>  $opts  Options (see save()).
	 * @return int|WP_Error
	 */
	private static function create( $clean, $opts ) {
		global $wpdb;
		$email    = isset( $clean['email'] ) ? $clean['email'] : '';
		$name     = isset( $clean['name'] ) ? $clean['name'] : '';
		$password = isset( $opts['password'] ) && in_array( $opts['password'], self::PASSWORD_CHOICES, true ) ? $opts['password'] : 'none';

		$parent_id = isset( $opts['parent_id'] ) ? (int) $opts['parent_id'] : 0;
		$company   = $parent_id ? self::get( $parent_id ) : null;
		$role      = self::role( $company ? (string) $company['type'] : ( isset( $clean['type'] ) ? $clean['type'] : '' ), $parent_id );

		// First password from a field (e.g. the IC number): its letters and digits only. A
		// company record has no login of its own.
		$secret = '';
		if ( 'field' === $password && 'company' !== $role ) {
			$source = (string) Uaip_Sm_Settings::get( 'password_field' );
			$secret = isset( $clean[ $source ] ) ? preg_replace( '/[^A-Za-z0-9]/', '', $clean[ $source ] ) : '';
			if ( strlen( $secret ) < 6 ) {
				return new WP_Error(
					'uaip_sm_invalid',
					__( 'The first password is taken from a member field, but that field is empty or too short for this member.', 'uaip-member-register' ),
					array( 'errors' => array( '_password' => __( 'The first password is taken from a member field, but that field is empty or too short for this member.', 'uaip-member-register' ) ) )
				);
			}
		}

		$linked  = false;
		$user_id = ( 'company' !== $role && $email ) ? (int) email_exists( $email ) : 0;
		if ( $user_id ) {
			// An existing account with this email becomes the member's login, but only when the
			// current user may edit that account (see Uaip_Sm_Access::can_manage_account()).
			if ( ! Uaip_Sm_Access::can_manage_account( $user_id ) ) {
				$message = __( 'This email address already belongs to a WordPress account. Only an administrator can link an existing account to a member: use another email address, or ask an administrator to add this member.', 'uaip-member-register' );
				return new WP_Error( 'uaip_sm_invalid', $message, array( 'errors' => array( 'email' => $message ) ) );
			}
			$linked = true;
		}

		$now = current_time( 'mysql', true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- our own table.
		$ok = $wpdb->insert(
			Uaip_Sm_Install::table( 'members' ),
			array(
				'user_id'              => $linked ? $user_id : null,
				'member_no'            => $clean['member_no'],
				'parent_id'            => $company ? (int) $company['id'] : null,
				'is_primary'           => ( $company && array() === self::staff_of( (int) $company['id'] ) ) ? 1 : 0,
				'type'                 => $company ? (string) $company['type'] : ( isset( $clean['type'] ) ? $clean['type'] : '' ),
				'status'               => isset( $clean['status'] ) ? $clean['status'] : 'active',
				'valid_until'          => ( ! $company && ! empty( $clean['valid_until'] ) ) ? $clean['valid_until'] : null,
				'joined_on'            => ( ! $company && ! empty( $clean['joined_on'] ) ) ? $clean['joined_on'] : null,
				'must_change_password' => ( ! $linked && '' !== $secret ) ? 1 : 0,
				'created_at'           => $now,
				'updated_at'           => $now,
			)
		);
		if ( ! $ok ) {
			return new WP_Error( 'uaip_sm_db', __( 'The member could not be saved. Please try again.', 'uaip-member-register' ) );
		}
		$id = (int) $wpdb->insert_id;

		// The login is created after the record, so a failure leaves nothing behind but our own row.
		if ( 'company' !== $role && ! $linked ) {
			self::$syncing = true;
			$user_id       = wp_insert_user(
				array(
					'user_login'   => self::unique_login( $clean['member_no'] ),
					'user_pass'    => '' !== $secret ? $secret : wp_generate_password( 24, true, true ),
					'user_email'   => $email,
					'display_name' => $name,
					'nickname'     => $name,
					'role'         => (string) Uaip_Sm_Settings::get( 'member_role' ),
				)
			);
			self::$syncing = false;
			if ( is_wp_error( $user_id ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- our own table.
				$wpdb->delete( Uaip_Sm_Install::table( 'members' ), array( 'id' => $id ) );
				return $user_id;
			}
			Uaip_Sm_Access::mark_created( $user_id );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- our own table.
			$wpdb->update( Uaip_Sm_Install::table( 'members' ), array( 'user_id' => $user_id ), array( 'id' => $id ) );
		}

		foreach ( $clean as $key => $value ) {
			if ( ! Uaip_Sm_Fields::is_column( $key ) ) {
				self::put_value( $id, $key, $value );
			}
		}
		$member = self::get( $id );
		self::sync_role( $member );

		Uaip_Sm_Log::add( 'member_created', $id, array_merge( array( 'member_no' => $clean['member_no'] ), isset( $opts['log_details'] ) ? (array) $opts['log_details'] : array() ) );
		if ( $linked ) {
			Uaip_Sm_Log::add( 'user_linked', $id, array( 'user_id' => $user_id ) );
		} elseif ( '' !== $secret ) {
			Uaip_Sm_Log::add( 'password_from_field', $id );
		} elseif ( 'link' === $password && '' !== $email && $user_id ) {
			// Logged as sent only when the email really went out.
			$mail_failed = false;
			$on_fail     = static function () use ( &$mail_failed ) {
				$mail_failed = true;
			};
			add_action( 'wp_mail_failed', $on_fail );
			wp_new_user_notification( $user_id, null, 'user' );
			remove_action( 'wp_mail_failed', $on_fail );
			if ( ! $mail_failed ) {
				Uaip_Sm_Log::add( 'password_link_sent', $id );
			}
		}
		if ( $user_id && ! $linked && '' !== $email ) {
			// Login details, when the welcome email is switched on.
			Uaip_Sm_Emails::send( 'welcome', self::get( $id ) );
		}
		return $id;
	}

	/**
	 * Updates a member and its WordPress user.
	 *
	 * @param array<string,mixed>  $member Current record.
	 * @param array<string,string> $clean  Validated values.
	 * @param array<string,mixed>  $opts   `log_action` overrides the log entry name.
	 * @return int|WP_Error
	 */
	private static function update( $member, $clean, $opts = array() ) {
		global $wpdb;
		$id      = (int) $member['id'];
		$changes = array();
		$columns = array();
		$manage  = $member['user_id'] ? Uaip_Sm_Access::can_manage_account( (int) $member['user_id'] ) : true;
		if ( ! $manage && isset( $clean['email'] ) && self::value( $member, 'email' ) !== $clean['email'] ) {
			$message = __( 'This member logs in with a WordPress account that was not created for them by this plugin, so only an administrator can change its email address.', 'uaip-member-register' );
			return new WP_Error( 'uaip_sm_invalid', $message, array( 'errors' => array( 'email' => $message ) ) );
		}
		foreach ( $clean as $key => $value ) {
			$old = self::value( $member, $key );
			if ( $old === $value ) {
				continue;
			}
			$field           = Uaip_Sm_Fields::get( $key );
			$sensitive       = $field && ! empty( $field['sensitive'] );
			$changes[ $key ] = $sensitive ? array( Uaip_Sm_Fields::mask( $old ), Uaip_Sm_Fields::mask( $value ) ) : array( $old, $value );
			if ( Uaip_Sm_Fields::is_column( $key ) ) {
				$columns[ $key ] = ( '' === $value && in_array( $key, array( 'valid_until', 'joined_on' ), true ) ) ? null : $value;
			} else {
				self::put_value( $id, $key, $value );
			}
		}
		if ( array() === $changes ) {
			return $id;
		}
		$columns['updated_at'] = current_time( 'mysql', true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- our own table.
		$wpdb->update( Uaip_Sm_Install::table( 'members' ), $columns, array( 'id' => $id ) );

		if ( $member['user_id'] && $manage && ( isset( $changes['email'] ) || isset( $changes['name'] ) ) ) {
			$user = array( 'ID' => (int) $member['user_id'] );
			if ( isset( $changes['email'] ) ) {
				$user['user_email'] = $clean['email'];
			}
			if ( isset( $changes['name'] ) ) {
				$user['display_name'] = $clean['name'];
			}
			self::$syncing = true;
			$result        = wp_update_user( $user );
			self::$syncing = false;
			if ( is_wp_error( $result ) ) {
				return $result;
			}
		}

		self::$parents = array();
		self::sync_role( self::get( $id ) );
		if ( isset( $changes['status'] ) || isset( $changes['valid_until'] ) ) {
			foreach ( self::staff_of( $id ) as $staff ) {
				self::sync_role( $staff );
			}
		}
		Uaip_Sm_Log::add( isset( $opts['log_action'] ) ? (string) $opts['log_action'] : 'member_updated', $id, array_merge( array( 'changes' => $changes ), isset( $opts['log_details'] ) ? (array) $opts['log_details'] : array() ) );
		return $id;
	}

	/**
	 * Stores (or, when empty, removes) one field value.
	 *
	 * @param int    $id    Member id.
	 * @param string $key   Field key.
	 * @param string $value Normalised value.
	 */
	private static function put_value( $id, $key, $value ) {
		global $wpdb;
		$table = Uaip_Sm_Install::table( 'values' );
		if ( '' === $value ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- our own table.
			$wpdb->delete(
				$table,
				array(
					'member_id' => $id,
					'field_key' => $key,
				)
			);
			return;
		}
		$field = Uaip_Sm_Fields::get( $key );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- our own table.
		$wpdb->replace(
			$table,
			array(
				'member_id' => $id,
				'field_key' => $key,
				'value'     => Uaip_Sm_Crypto::store( $field, $value ),
				'lookup'    => Uaip_Sm_Crypto::lookup( $field, $value ),
			)
		);
	}

	/**
	 * Internal data kept with a member (e.g. which reminders were sent), stored as JSON in
	 * the values table under a key that no field can have.
	 *
	 * @param int    $id  Member id.
	 * @param string $key Name.
	 * @return mixed Null when not set.
	 */
	public static function get_meta( $id, $key ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- our own table.
		$raw = $wpdb->get_var( $wpdb->prepare( 'SELECT value FROM %i WHERE member_id = %d AND field_key = %s', Uaip_Sm_Install::table( 'values' ), (int) $id, '_' . sanitize_key( $key ) ) );
		return null === $raw ? null : json_decode( (string) $raw, true );
	}

	/**
	 * Stores internal data with a member (null removes it).
	 *
	 * @param int    $id    Member id.
	 * @param string $key   Name.
	 * @param mixed  $value JSON-encodable value.
	 */
	public static function set_meta( $id, $key, $value ) {
		self::put_value( (int) $id, '_' . sanitize_key( $key ), null === $value ? '' : (string) wp_json_encode( $value ) );
	}

	/**
	 * Sets or clears "must choose a new password at the next login".
	 *
	 * @param int  $id   Member id.
	 * @param bool $must Flag.
	 */
	public static function set_must_change( $id, $must ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- our own table.
		$wpdb->update( Uaip_Sm_Install::table( 'members' ), array( 'must_change_password' => $must ? 1 : 0 ), array( 'id' => (int) $id ) );
	}

	/**
	 * Key of the field first passwords come from, or '' when none is set (or it no longer
	 * exists).
	 *
	 * @return string
	 */
	public static function initial_password_field() {
		$key = (string) Uaip_Sm_Settings::get( 'password_field' );
		return '' !== $key && Uaip_Sm_Fields::get( $key ) ? $key : '';
	}

	/**
	 * The first password a member gets from the configured field (letters and digits of its
	 * value), or '' when there is no such field or value.
	 *
	 * @param array<string,mixed> $member Member record.
	 * @return string
	 */
	public static function initial_password( $member ) {
		$source = (string) Uaip_Sm_Settings::get( 'password_field' );
		if ( '' === $source ) {
			return '';
		}
		$secret = preg_replace( '/[^A-Za-z0-9]/', '', self::value( $member, $source ) );
		return strlen( $secret ) >= 6 ? $secret : '';
	}

	/**
	 * Sets the member's password back to the first password from the field, logs them out
	 * everywhere and makes them choose a new one at the next login.
	 *
	 * @param int $id Member id.
	 * @return true|WP_Error
	 */
	public static function reset_to_initial( $id ) {
		$member = self::get( $id );
		if ( ! $member || ! $member['user_id'] || ! get_userdata( (int) $member['user_id'] ) ) {
			return new WP_Error( 'uaip_sm_no_account', __( 'This member has no WordPress account.', 'uaip-member-register' ) );
		}
		if ( ! Uaip_Sm_Access::can_manage_account( (int) $member['user_id'] ) ) {
			return self::not_manageable();
		}
		$secret = self::initial_password( $member );
		if ( '' === $secret ) {
			return new WP_Error( 'uaip_sm_no_initial', __( 'There is no first-password field set in Settings, or this member has no value in it.', 'uaip-member-register' ) );
		}
		Uaip_Sm_Login::$setting_initial = true;
		wp_set_password( $secret, (int) $member['user_id'] );
		Uaip_Sm_Login::$setting_initial = false;
		WP_Session_Tokens::get_instance( (int) $member['user_id'] )->destroy_all();
		Uaip_Sm_Login::clear_account( (int) $member['user_id'] );
		self::set_must_change( (int) $member['id'], true );
		Uaip_Sm_Log::add( 'password_reset_initial', (int) $member['id'] );
		return true;
	}

	/**
	 * The error for password actions on an account the current user may not manage.
	 *
	 * @return WP_Error
	 */
	private static function not_manageable() {
		return new WP_Error( 'uaip_sm_not_manageable', __( 'This member logs in with a WordPress account that was not created for them by this plugin, so only an administrator can change its password.', 'uaip-member-register' ) );
	}

	/**
	 * Emails the member WordPress's "set your password" link.
	 *
	 * @param int $id Member id.
	 * @return true|WP_Error
	 */
	public static function send_password_link( $id ) {
		$member = self::get( $id );
		$user   = $member && $member['user_id'] ? get_userdata( (int) $member['user_id'] ) : false;
		if ( ! $user ) {
			return new WP_Error( 'uaip_sm_no_account', __( 'This member has no WordPress account.', 'uaip-member-register' ) );
		}
		if ( ! Uaip_Sm_Access::can_manage_account( $user ) ) {
			return self::not_manageable();
		}
		if ( '' === (string) $user->user_email ) {
			return new WP_Error( 'uaip_sm_no_email', __( 'This member has no email address.', 'uaip-member-register' ) );
		}
		$result = retrieve_password( $user->user_login );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		Uaip_Sm_Log::add( 'password_link_sent', (int) $member['id'] );
		return true;
	}

	/**
	 * Gives the member's WordPress user the member role, or the "expired" role while the
	 * membership is expired or suspended (when that setting is used).
	 *
	 * @param array<string,mixed>|null $member Member record.
	 */
	public static function sync_role( $member ) {
		if ( ! $member || ! $member['user_id'] ) {
			return;
		}
		$user = get_userdata( (int) $member['user_id'] );
		if ( ! $user ) {
			return;
		}
		$member_role  = (string) Uaip_Sm_Settings::get( 'member_role' );
		$expired_role = (string) Uaip_Sm_Settings::get( 'expired_role' );
		$want         = ( '' !== $expired_role && in_array( self::status( $member ), array( 'expired', 'suspended' ), true ) ) ? $expired_role : $member_role;
		foreach ( array_filter( array( $member_role, $expired_role ) ) as $role ) {
			if ( $role !== $want && in_array( $role, (array) $user->roles, true ) ) {
				$user->remove_role( $role );
			}
		}
		if ( ! in_array( $want, (array) $user->roles, true ) ) {
			$user->add_role( $want );
		}
	}

	/**
	 * A free user_login made from the member number.
	 *
	 * @param string $member_no Member number.
	 * @return string
	 */
	private static function unique_login( $member_no ) {
		$base = substr( strtolower( sanitize_user( (string) $member_no, true ) ), 0, 50 );
		$base = '' === $base ? 'member' : $base;
		$try  = $base;
		for ( $i = 2; username_exists( $try ); $i++ ) {
			$try = $base . '-' . $i;
		}
		return $try;
	}

	/**
	 * Deletes a WordPress account. Runs from wp-admin screens and admin-post handlers, where
	 * the user functions are loaded. On multisite the account is deleted from the network
	 * when it belongs to no other site, otherwise only removed from this one.
	 *
	 * @param int $user_id User.
	 * @return bool Whether the account was deleted (or removed from this site).
	 */
	public static function delete_account( $user_id ) {
		$user_id = (int) $user_id;
		if ( is_multisite() ) {
			if ( function_exists( 'wpmu_delete_user' ) && count( get_blogs_of_user( $user_id ) ) <= 1 && ! is_super_admin( $user_id ) ) {
				return (bool) wpmu_delete_user( $user_id );
			}
			return function_exists( 'remove_user_from_blog' ) && true === remove_user_from_blog( $user_id, get_current_blog_id() );
		}
		return function_exists( 'wp_delete_user' ) && wp_delete_user( $user_id );
	}

	/**
	 * Deletes a member record. The WordPress user is deleted too when asked (from the Members
	 * screen in wp-admin), but only a member-only account that is not the current user and
	 * that the current user may delete (see Uaip_Sm_Access::can_manage_account()); any other
	 * account is kept, without the member roles.
	 *
	 * @param int  $id          Member id.
	 * @param bool $delete_user Also delete the WordPress user.
	 * @return string|WP_Error What happened to the user: deleted, kept or none.
	 */
	public static function delete( $id, $delete_user = false ) {
		$member = self::get( $id );
		if ( ! $member ) {
			return new WP_Error( 'uaip_sm_not_found', __( 'That member record no longer exists.', 'uaip-member-register' ) );
		}
		// A company goes with its staff logins.
		foreach ( self::staff_of( (int) $member['id'] ) as $staff ) {
			self::delete( (int) $staff['id'], $delete_user );
		}
		self::delete_record( $member );
		self::$parents = array();

		if ( ! $member['user_id'] ) {
			return 'none';
		}
		$user = get_userdata( (int) $member['user_id'] );
		if ( ! $user ) {
			return 'none';
		}
		if ( $delete_user && get_current_user_id() !== $user->ID && Uaip_Sm_Access::is_member_only( $user ) && Uaip_Sm_Access::can_manage_account( $user, 'delete' ) && self::delete_account( $user->ID ) ) {
			return 'deleted';
		}
		foreach ( array_filter( array( (string) Uaip_Sm_Settings::get( 'member_role' ), (string) Uaip_Sm_Settings::get( 'expired_role' ) ) ) as $role ) {
			$user->remove_role( $role );
		}
		if ( array() === (array) $user->roles ) {
			$user->add_role( 'subscriber' );
		}
		return 'kept';
	}

	/**
	 * Removes a member's rows (record, values, file entries) and logs it.
	 *
	 * @param array<string,mixed> $member Member record.
	 */
	private static function delete_record( $member ) {
		global $wpdb;
		$id = (int) $member['id'];
		Uaip_Sm_Files::delete_for_member( $id );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- our own tables.
		$wpdb->delete( Uaip_Sm_Install::table( 'values' ), array( 'member_id' => $id ) );
		$wpdb->delete( Uaip_Sm_Install::table( 'files' ), array( 'member_id' => $id ) );
		$wpdb->delete( Uaip_Sm_Install::table( 'members' ), array( 'id' => $id ) );
		// phpcs:enable
		Uaip_Sm_Log::add( 'member_deleted', $id, array( 'member_no' => $member['member_no'] ) );
	}

	/**
	 * A WordPress user was deleted elsewhere: remove their member record too.
	 *
	 * @param int $user_id Deleted user.
	 */
	public static function on_deleted_user( $user_id ) {
		$member = self::find_by_user( (int) $user_id );
		if ( $member ) {
			self::delete_record( $member );
		}
	}

	/**
	 * A WordPress user was edited elsewhere (their profile, Users screen): copy the email and
	 * display name to the member record.
	 *
	 * @param int $user_id User id.
	 */
	public static function on_profile_update( $user_id ) {
		if ( self::$syncing ) {
			return;
		}
		$member = self::find_by_user( (int) $user_id );
		$user   = get_userdata( (int) $user_id );
		if ( ! $member || ! $user ) {
			return;
		}
		// A member editing their own profile (wp-admin or the REST API) changes the register
		// only as far as the portal would let them: the email when members may edit it and no
		// other record uses it, never the name.
		$self    = get_current_user_id() === (int) $user_id && ! current_user_can( Uaip_Sm_Install::CAP_MANAGE );
		$changes = array();
		$email   = strtolower( (string) $user->user_email );
		if ( $email !== self::value( $member, 'email' ) ) {
			$field = Uaip_Sm_Fields::get( 'email' );
			if ( ! $self || ( $field && 'member_edit' === $field['visibility'] && ! self::is_taken( $field, $email, (int) $member['id'] ) ) ) {
				$changes['email'] = array( self::value( $member, 'email' ), $email );
				self::put_value( (int) $member['id'], 'email', $email );
			}
		}
		$name = (string) $user->display_name;
		if ( ! $self && '' !== $name && $name !== self::value( $member, 'name' ) ) {
			$changes['name'] = array( self::value( $member, 'name' ), $name );
			self::put_value( (int) $member['id'], 'name', $name );
		}
		if ( array() !== $changes ) {
			Uaip_Sm_Log::add( 'user_synced', (int) $member['id'], array( 'changes' => $changes ) );
		}
	}

	/**
	 * Lists members.
	 *
	 * @param array<string,mixed> $args search, type, status (active|expired|expiring|pending|
	 *                                  suspended), owing (money field key), orderby, order,
	 *                                  per_page, page.
	 * @return array{items:array<int,array<string,mixed>>,total:int}
	 */
	public static function query( $args = array() ) {
		global $wpdb;
		$a = wp_parse_args(
			$args,
			array(
				'search'   => '',
				'type'     => '',
				'status'   => '',
				'owing'    => '',
				'orderby'  => 'member_no',
				'order'    => 'ASC',
				'ids'      => array(),
				'per_page' => 20,
				'page'     => 1,
			)
		);

		$members = Uaip_Sm_Install::table( 'members' );
		$values  = Uaip_Sm_Install::table( 'values' );
		$where   = array( '1=1' );
		$params  = array();

		$search = trim( (string) $a['search'] );
		if ( '' !== $search ) {
			$keys   = array();
			$hashed = array();
			foreach ( Uaip_Sm_Fields::value_fields() as $field ) {
				if ( ! $field['searchable'] ) {
					continue;
				}
				if ( Uaip_Sm_Crypto::applies( $field ) ) {
					// Encrypted: only an exact match on the keyed hash.
					$hashed[ $field['key'] ] = Uaip_Sm_Crypto::lookup( $field, $search );
				} else {
					$keys[] = $field['key'];
				}
			}
			$like     = '%' . $wpdb->esc_like( strtolower( $search ) ) . '%';
			$clause   = 'm.member_no LIKE %s';
			$params[] = $like;
			foreach ( $hashed as $hkey => $hash ) {
				$clause  .= ' OR EXISTS (SELECT 1 FROM %i h WHERE h.member_id = m.id AND h.field_key = %s AND h.lookup = %s)';
				$params[] = $values;
				$params[] = $hkey;
				$params[] = $hash;
			}
			if ( array() !== $keys ) {
				$stripped = preg_replace( '/[^a-z0-9]/', '', strtolower( $search ) );
				$in       = implode( ',', array_fill( 0, count( $keys ), '%s' ) );
				$clause  .= " OR EXISTS (SELECT 1 FROM %i s WHERE s.member_id = m.id AND s.field_key IN ($in) AND (s.lookup LIKE %s OR s.lookup LIKE %s))";
				$params   = array_merge( $params, array( $values ), $keys, array( $like, '' === $stripped ? $like : '%' . $wpdb->esc_like( $stripped ) . '%' ) );
			}
			$where[] = '(' . $clause . ')';
		}

		$ids = array_filter( array_map( 'intval', (array) $a['ids'] ) );
		if ( array() !== $ids ) {
			$where[] = 'm.id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')';
			$params  = array_merge( $params, $ids );
		}

		if ( '' !== (string) $a['type'] ) {
			$where[]  = 'm.type = %s';
			$params[] = (string) $a['type'];
		}

		$today = current_time( 'Y-m-d' );
		$status = (string) $a['status'];
		if ( in_array( $status, array( 'active', 'expired', 'pending', 'suspended' ), true ) ) {
			$where[] = self::EFFECTIVE_STATUS . ' = %s';
			$params  = array_merge( $params, array( $today, $today, $status ) );
		} elseif ( 'expiring' === $status ) {
			$where[] = self::EFFECTIVE_STATUS . " = 'active' AND " . self::EFFECTIVE_UNTIL . ' BETWEEN %s AND %s';
			$params  = array_merge( $params, array( $today, $today, $today, gmdate( 'Y-m-d', strtotime( $today . ' +30 days' ) ) ) );
		}

		if ( '' !== (string) $a['owing'] ) {
			$where[]  = 'EXISTS (SELECT 1 FROM %i o WHERE o.member_id = m.id AND o.field_key = %s AND CAST(o.value AS DECIMAL(14,2)) > 0)';
			$params[] = $values;
			$params[] = (string) $a['owing'];
		}

		$orderable = array(
			'member_no'   => 'm.member_no',
			'name'        => 'vn.value',
			'email'       => 've.value',
			'type'        => 'm.type',
			'status'      => 'm.status',
			'valid_until' => 'm.valid_until',
			'joined_on'   => 'm.joined_on',
		);
		$orderby   = isset( $orderable[ $a['orderby'] ] ) ? $orderable[ $a['orderby'] ] : 'm.member_no';
		$order     = 'DESC' === strtoupper( (string) $a['order'] ) ? 'DESC' : 'ASC';
		$per_page  = max( 1, min( 500, (int) $a['per_page'] ) );
		$offset    = ( max( 1, (int) $a['page'] ) - 1 ) * $per_page;
		$where_sql = implode( ' AND ', $where );
		$from      = "FROM %i m LEFT JOIN %i p ON p.id = m.parent_id LEFT JOIN %i vn ON vn.member_id = m.id AND vn.field_key = 'name' LEFT JOIN %i ve ON ve.member_id = m.id AND ve.field_key = 'email' WHERE {$where_sql}";
		$from_args = array_merge( array( $members, $members, $values, $values ), $params );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $from, $orderby and $order are built from fixed strings above; values go through placeholders.
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) {$from}", $from_args ) );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT m.* {$from} ORDER BY {$orderby} {$order}, m.id {$order} LIMIT %d OFFSET %d", array_merge( $from_args, array( $per_page, $offset ) ) ), ARRAY_A );
		// phpcs:enable

		$rows   = (array) $rows;
		$values = self::values_for( wp_list_pluck( $rows, 'id' ) );
		$items  = array();
		foreach ( $rows as $row ) {
			foreach ( array( 'id', 'user_id', 'parent_id', 'is_primary', 'must_change_password' ) as $col ) {
				$row[ $col ] = null === $row[ $col ] ? null : (int) $row[ $col ];
			}
			$row['values'] = $values[ $row['id'] ];
			$items[]       = $row;
		}
		return array(
			'items' => $items,
			'total' => $total,
		);
	}

	/**
	 * Member counts per effective status, for the list's status links.
	 *
	 * @return array<string,int> all, active, expired, expiring, pending, suspended.
	 */
	public static function status_counts() {
		global $wpdb;
		$today = current_time( 'Y-m-d' );
		$soon  = gmdate( 'Y-m-d', strtotime( $today . ' +30 days' ) );
		$table = Uaip_Sm_Install::table( 'members' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the status expression is a class constant with placeholders.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT ' . self::EFFECTIVE_STATUS . ' AS st, ' . self::EFFECTIVE_UNTIL . ' AS vu, COUNT(*) AS n FROM %i m LEFT JOIN %i p ON p.id = m.parent_id GROUP BY st, vu', $today, $today, $table, $table ), ARRAY_A );
		$out  = array_fill_keys( array( 'all', 'active', 'expired', 'expiring', 'pending', 'suspended' ), 0 );
		foreach ( (array) $rows as $r ) {
			$n           = (int) $r['n'];
			$out['all'] += $n;
			if ( isset( $out[ $r['st'] ] ) ) {
				$out[ $r['st'] ] += $n;
			}
			if ( 'active' === $r['st'] && ! empty( $r['vu'] ) && $r['vu'] >= $today && $r['vu'] <= $soon ) {
				$out['expiring'] += $n;
			}
		}
		return $out;
	}
}
