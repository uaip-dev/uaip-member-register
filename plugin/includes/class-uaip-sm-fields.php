<?php
/**
 * The field registry: which member fields exist, their types, flags and visibility, and how
 * a value of each type is checked, stored, searched, shown and masked.
 *
 * Definitions live in one option (`uaip_sm_fields`) as an ordered list. Core fields always
 * exist; five of them map to columns of the members table, `name` and `email` are stored as
 * values like custom fields and are kept in step with the WordPress user.
 *
 * @package UaipSimpleMembership
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Member field definitions and value handling.
 */
final class Uaip_Sm_Fields {

	const OPTION = 'uaip_sm_fields';

	/** Field types the admin can choose. `heading` holds no value: it starts a section. */
	const TYPES = array( 'text', 'textarea', 'email', 'phone', 'number', 'money', 'date', 'select', 'checkbox', 'url', 'id_number', 'heading' );

	/** Core fields stored as columns of the members table. */
	const COLUMN_KEYS = array( 'member_no', 'type', 'status', 'valid_until', 'joined_on' );

	/** All core fields, in their default order. */
	const CORE_KEYS = array( 'member_no', 'name', 'email', 'type', 'status', 'valid_until', 'joined_on' );

	/** Keys a custom field may not use: core keys plus names used elsewhere in the plugin. */
	const RESERVED_KEYS = array( 'id', 'user_id', 'parent_id', 'is_primary', 'must_change_password', 'created_at', 'updated_at', 'password', 'user_login', 'user_pass', 'login', 'action', 'page', 'member', 'members', 'fields', 'company_member_no' );

	const VISIBILITY = array( 'admin', 'member_view', 'member_edit' );

	/**
	 * Where a custom field lives in company memberships: on each staff person, on the company
	 * record (all staff see it), or on the company record seen only by the primary contact.
	 */
	const SCOPES = array( 'person', 'company', 'company_primary' );

	/** Member statuses that are stored. "expired" is never stored: it comes from valid_until. */
	const STATUSES = array( 'active', 'pending', 'suspended' );

	/**
	 * Cached sanitised list for the stored option whose hash is in $cache_hash.
	 *
	 * @var array<int,array<string,mixed>>|null
	 */
	private static $cache = null;

	/**
	 * Hash of the option the cache was built from.
	 *
	 * @var string
	 */
	private static $cache_hash = '';

	/**
	 * Translated names of the field types.
	 *
	 * @return array<string,string>
	 */
	public static function type_labels() {
		return array(
			'text'      => __( 'Text', 'uaip-simple-membership' ),
			'textarea'  => __( 'Long text', 'uaip-simple-membership' ),
			'email'     => __( 'Email address', 'uaip-simple-membership' ),
			'phone'     => __( 'Phone number', 'uaip-simple-membership' ),
			'number'    => __( 'Number', 'uaip-simple-membership' ),
			'money'     => __( 'Amount of money', 'uaip-simple-membership' ),
			'date'      => __( 'Date', 'uaip-simple-membership' ),
			'select'    => __( 'Choice from a list', 'uaip-simple-membership' ),
			'checkbox'  => __( 'Yes / no', 'uaip-simple-membership' ),
			'url'       => __( 'Web address', 'uaip-simple-membership' ),
			'id_number' => __( 'Identity number', 'uaip-simple-membership' ),
			'heading'   => __( 'Section heading', 'uaip-simple-membership' ),
		);
	}

	/**
	 * Translated names of the stored statuses plus "expired".
	 *
	 * @return array<string,string>
	 */
	public static function status_labels() {
		return array(
			'active'    => __( 'Active', 'uaip-simple-membership' ),
			'pending'   => __( 'Pending', 'uaip-simple-membership' ),
			'suspended' => __( 'Suspended', 'uaip-simple-membership' ),
			'expired'   => __( 'Expired', 'uaip-simple-membership' ),
		);
	}

	/**
	 * Default definitions of the core fields. Their labels are translated at display time
	 * unless the admin typed their own.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function core_defaults() {
		$base = array(
			'label'      => '',
			'required'   => false,
			'unique'     => false,
			'options'    => array(),
			'help'       => '',
			'types'      => array(),
			'visibility' => 'member_view',
			'sensitive'  => false,
			'searchable' => false,
			'list'       => true,
			'format'     => '',
			'scope'      => 'person',
		);
		return array(
			'member_no'   => array_merge(
				$base,
				array(
					'key'        => 'member_no',
					'type'       => 'text',
					'required'   => true,
					'unique'     => true,
					'searchable' => true,
				)
			),
			'name'        => array_merge(
				$base,
				array(
					'key'        => 'name',
					'type'       => 'text',
					'required'   => true,
					'searchable' => true,
				)
			),
			'email'       => array_merge(
				$base,
				array(
					'key'        => 'email',
					'type'       => 'email',
					'unique'     => true,
					'searchable' => true,
				)
			),
			'type'        => array_merge(
				$base,
				array(
					'key'  => 'type',
					'type' => 'select',
				)
			),
			'status'      => array_merge(
				$base,
				array(
					'key'  => 'status',
					'type' => 'select',
				)
			),
			'valid_until' => array_merge(
				$base,
				array(
					'key'  => 'valid_until',
					'type' => 'date',
				)
			),
			'joined_on'   => array_merge(
				$base,
				array(
					'key'  => 'joined_on',
					'type' => 'date',
					'list' => false,
				)
			),
		);
	}

	/**
	 * Default (translated) label of a core field.
	 *
	 * @param string $key Core field key.
	 * @return string
	 */
	public static function core_label( $key ) {
		$labels = array(
			'member_no'   => __( 'Membership ID', 'uaip-simple-membership' ),
			'name'        => __( 'Name', 'uaip-simple-membership' ),
			'email'       => __( 'Email', 'uaip-simple-membership' ),
			'type'        => __( 'Membership type', 'uaip-simple-membership' ),
			'status'      => __( 'Status', 'uaip-simple-membership' ),
			'valid_until' => __( 'Valid until', 'uaip-simple-membership' ),
			'joined_on'   => __( 'Member since', 'uaip-simple-membership' ),
		);
		return isset( $labels[ $key ] ) ? $labels[ $key ] : $key;
	}

	/**
	 * All field definitions in display order, each with `core` set.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function all() {
		$stored = get_option( self::OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();
		$hash   = md5( (string) wp_json_encode( $stored ) );
		if ( null === self::$cache || self::$cache_hash !== $hash ) {
			$errors           = array();
			self::$cache      = self::sanitize_list( $stored, $errors );
			self::$cache_hash = $hash;
		}
		return self::$cache;
	}

	/**
	 * One field by key, or null.
	 *
	 * @param string $key Field key.
	 * @return array<string,mixed>|null
	 */
	public static function get( $key ) {
		foreach ( self::all() as $field ) {
			if ( $field['key'] === $key ) {
				return $field;
			}
		}
		return null;
	}

	/**
	 * The label to show for a field.
	 *
	 * @param array<string,mixed> $field Definition.
	 * @return string
	 */
	public static function label( $field ) {
		if ( '' !== (string) $field['label'] ) {
			return (string) $field['label'];
		}
		return ! empty( $field['core'] ) ? self::core_label( $field['key'] ) : (string) $field['key'];
	}

	/**
	 * Whether the field's value is stored as a column of the members table.
	 *
	 * @param array<string,mixed>|string $field Definition or key.
	 * @return bool
	 */
	public static function is_column( $field ) {
		$key = is_array( $field ) ? $field['key'] : $field;
		return in_array( $key, self::COLUMN_KEYS, true );
	}

	/**
	 * Fields stored in the values table (custom fields plus name and email), headings left out.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function value_fields() {
		return array_values(
			array_filter(
				self::all(),
				static function ( $f ) {
					return 'heading' !== $f['type'] && ! self::is_column( $f );
				}
			)
		);
	}

	/**
	 * Whether a field applies to a membership type (empty `types` = every type).
	 *
	 * @param array<string,mixed> $field Definition.
	 * @param string              $type  Membership type key.
	 * @return bool
	 */
	public static function applies_to( $field, $type ) {
		return array() === $field['types'] || in_array( (string) $type, $field['types'], true );
	}

	/**
	 * Whether a field belongs on a kind of record: "normal" (personal memberships: every
	 * field), "company" (the company record: core fields and company fields) or "staff" (a
	 * staff login: personal fields, without the type and dates it takes from the company).
	 *
	 * @param array<string,mixed> $field Definition.
	 * @param string              $role  normal, company or staff.
	 * @return bool
	 */
	public static function for_record( $field, $role ) {
		if ( 'company' === $role ) {
			return ! empty( $field['core'] ) || 'person' !== $field['scope'];
		}
		if ( 'staff' === $role ) {
			if ( in_array( $field['key'], array( 'type', 'valid_until', 'joined_on' ), true ) ) {
				return false;
			}
			return ! empty( $field['core'] ) || 'person' === $field['scope'];
		}
		return true;
	}

	/**
	 * Fields the first password may be taken from.
	 *
	 * @return array<string,string> key => label
	 */
	public static function password_source_fields() {
		$out = array();
		foreach ( self::value_fields() as $field ) {
			if ( in_array( $field['type'], array( 'text', 'id_number', 'phone', 'number' ), true ) && 'name' !== $field['key'] ) {
				$out[ $field['key'] ] = self::label( $field );
			}
		}
		return $out;
	}

	/**
	 * Saves a new list of definitions. Values of renamed fields are moved to the new key and
	 * values of removed fields are deleted. Each definition may carry `original_key`.
	 *
	 * @param array<int,mixed> $raw Definitions as sent by the Fields screen.
	 * @return array<int,array<string,mixed>>|WP_Error The saved list.
	 */
	public static function save( $raw ) {
		$errors = array();
		$list   = self::sanitize_list( is_array( $raw ) ? $raw : array(), $errors, true );
		if ( array() !== $errors ) {
			return new WP_Error( 'uaip_sm_invalid_fields', implode( ' ', $errors ), array( 'errors' => $errors ) );
		}

		$old_keys = wp_list_pluck( self::all(), 'key' );
		$renames  = array();
		$kept     = array();
		foreach ( is_array( $raw ) ? $raw : array() as $item ) {
			if ( ! is_array( $item ) || ! isset( $item['key'] ) ) {
				continue;
			}
			$new  = sanitize_key( (string) $item['key'] );
			$orig = isset( $item['original_key'] ) ? sanitize_key( (string) $item['original_key'] ) : '';
			if ( '' !== $orig && in_array( $orig, $old_keys, true ) ) {
				$kept[] = $orig;
				if ( $orig !== $new ) {
					if ( in_array( $new, $old_keys, true ) ) {
						/* translators: %s: field key. */
						return new WP_Error( 'uaip_sm_invalid_fields', sprintf( __( 'The key "%s" is still in use by another field. Save the list without it first.', 'uaip-simple-membership' ), $new ) );
					}
					$renames[ $orig ] = $new;
				}
			} elseif ( in_array( $new, $old_keys, true ) ) {
				$kept[] = $new;
			}
		}
		$removed = array_diff( $old_keys, $kept, self::CORE_KEYS );

		global $wpdb;
		$values = Uaip_Sm_Install::table( 'values' );
		foreach ( $renames as $from => $to ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- moving our own rows.
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET field_key = %s WHERE field_key = %s', $values, $to, $from ) );
		}
		foreach ( $removed as $key ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- deleting our own rows.
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE field_key = %s', $values, $key ) );
		}

		// Recompute search lookups of fields whose type or flags may have changed.
		update_option( self::OPTION, self::to_storage( $list ), false );
		self::$cache = null;
		self::refresh_lookups();

		// Keep the first-password setting pointing at the right field.
		$settings = get_option( Uaip_Sm_Settings::OPTION, array() );
		if ( is_array( $settings ) && ! empty( $settings['password_field'] ) ) {
			$pf = (string) $settings['password_field'];
			if ( isset( $renames[ $pf ] ) ) {
				$settings['password_field'] = $renames[ $pf ];
				update_option( Uaip_Sm_Settings::OPTION, $settings );
			} elseif ( in_array( $pf, $removed, true ) ) {
				$settings['password_field'] = '';
				update_option( Uaip_Sm_Settings::OPTION, $settings );
			}
		}

		Uaip_Sm_Log::add(
			'fields_saved',
			0,
			array(
				'renamed' => $renames,
				'removed' => array_values( $removed ),
				'count'   => count( $list ),
			)
		);
		return self::all();
	}

	/**
	 * Recomputes the `lookup` column of every stored value (after a field type changed).
	 */
	public static function refresh_lookups() {
		global $wpdb;
		$table = Uaip_Sm_Install::table( 'values' );
		foreach ( self::value_fields() as $field ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- our own table.
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT member_id, value, lookup FROM %i WHERE field_key = %s', $table, $field['key'] ), ARRAY_A );
			foreach ( (array) $rows as $row ) {
				$lookup = self::lookup( $field, (string) $row['value'] );
				if ( $lookup !== $row['lookup'] ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- our own table.
					$wpdb->update(
						$table,
						array( 'lookup' => $lookup ),
						array(
							'member_id' => (int) $row['member_id'],
							'field_key' => $field['key'],
						)
					);
				}
			}
		}
	}

	/**
	 * Strips computed and default-valued keys before storing.
	 *
	 * @param array<int,array<string,mixed>> $list Sanitised list.
	 * @return array<int,array<string,mixed>>
	 */
	private static function to_storage( $list ) {
		$out = array();
		foreach ( $list as $field ) {
			unset( $field['core'] );
			$out[] = $field;
		}
		return $out;
	}

	/**
	 * Sanitises a list of definitions. Core fields that are missing are added; core fields
	 * keep their fixed type, required and unique flags.
	 *
	 * @param array<int,mixed> $raw    Definitions.
	 * @param string[]         $errors Receives problems found (only when $strict).
	 * @param bool             $strict Report problems instead of silently dropping entries.
	 * @return array<int,array<string,mixed>>
	 */
	public static function sanitize_list( $raw, &$errors, $strict = false ) {
		$core  = self::core_defaults();
		$types = Uaip_Sm_Types::keys();
		$seen  = array();
		$out   = array();

		foreach ( $raw as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$key   = isset( $item['key'] ) ? sanitize_key( (string) $item['key'] ) : '';
			$label = isset( $item['label'] ) ? trim( sanitize_text_field( (string) $item['label'] ) ) : '';
			$shown = '' !== $label ? $label : $key;

			if ( ! preg_match( '/^[a-z][a-z0-9_]{0,62}$/', $key ) ) {
				if ( $strict ) {
					/* translators: %s: field label or key. */
					$errors[] = sprintf( __( 'Field "%s": the key must start with a letter and use only a-z, 0-9 and _.', 'uaip-simple-membership' ), $shown );
				}
				continue;
			}
			if ( isset( $seen[ $key ] ) ) {
				if ( $strict ) {
					/* translators: %s: field key. */
					$errors[] = sprintf( __( 'Two fields use the key "%s".', 'uaip-simple-membership' ), $key );
				}
				continue;
			}
			$is_core = isset( $core[ $key ] );
			if ( ! $is_core && in_array( $key, self::RESERVED_KEYS, true ) ) {
				if ( $strict ) {
					/* translators: %s: field key. */
					$errors[] = sprintf( __( 'The key "%s" is reserved. Choose another one.', 'uaip-simple-membership' ), $key );
				}
				continue;
			}

			$field = $is_core ? $core[ $key ] : array(
				'key'        => $key,
				'type'       => 'text',
				'required'   => false,
				'unique'     => false,
				'options'    => array(),
				'help'       => '',
				'types'      => array(),
				'visibility' => 'admin',
				'sensitive'  => false,
				'searchable' => false,
				'list'       => false,
				'format'     => '',
				'scope'      => 'person',
			);

			// Core labels equal to the translated default are stored empty, so they follow the
			// site language.
			$field['label'] = ( $is_core && self::core_label( $key ) === $label ) ? '' : substr( $label, 0, 100 );
			if ( ! $is_core && '' === $field['label'] ) {
				if ( $strict ) {
					/* translators: %s: field key. */
					$errors[] = sprintf( __( 'Field "%s" needs a label.', 'uaip-simple-membership' ), $key );
				}
				$field['label'] = $key;
			}
			$field['help'] = isset( $item['help'] ) ? substr( sanitize_text_field( (string) $item['help'] ), 0, 300 ) : '';

			$vis                 = isset( $item['visibility'] ) ? (string) $item['visibility'] : $field['visibility'];
			$field['visibility'] = in_array( $vis, self::VISIBILITY, true ) ? $vis : $field['visibility'];
			$field['list']       = isset( $item['list'] ) ? (bool) $item['list'] : $field['list'];

			if ( ! $is_core ) {
				$type          = isset( $item['type'] ) ? (string) $item['type'] : 'text';
				$field['type'] = in_array( $type, self::TYPES, true ) ? $type : 'text';
				foreach ( array( 'required', 'unique', 'sensitive', 'searchable' ) as $flag ) {
					$field[ $flag ] = ! empty( $item[ $flag ] );
				}
				$field['types'] = array_values( array_intersect( array_map( 'strval', isset( $item['types'] ) ? (array) $item['types'] : array() ), $types ) );

				$options = array();
				foreach ( isset( $item['options'] ) ? (array) $item['options'] : array() as $opt ) {
					$opt = trim( sanitize_text_field( (string) $opt ) );
					if ( '' !== $opt && ! in_array( $opt, $options, true ) ) {
						$options[] = substr( $opt, 0, 190 );
					}
				}
				$field['options'] = 'select' === $field['type'] ? $options : array();
				if ( 'select' === $field['type'] && array() === $options && $strict ) {
					/* translators: %s: field label. */
					$errors[] = sprintf( __( 'Field "%s" needs at least one choice.', 'uaip-simple-membership' ), $field['label'] );
				}

				$scope          = isset( $item['scope'] ) ? (string) $item['scope'] : 'person';
				$field['scope'] = in_array( $scope, self::SCOPES, true ) ? $scope : 'person';

				$format          = isset( $item['format'] ) ? (string) $item['format'] : '';
				$field['format'] = ( 'id_number' === $field['type'] && 'mykad' === $format ) ? 'mykad' : '';

				if ( 'heading' === $field['type'] ) {
					// Headings hold no value.
					$field['required']   = false;
					$field['unique']     = false;
					$field['sensitive']  = false;
					$field['searchable'] = false;
					$field['list']       = false;
				}
				if ( in_array( $field['type'], array( 'checkbox', 'textarea' ), true ) ) {
					$field['unique'] = false;
				}
				if ( 'member_edit' === $field['visibility'] && $field['sensitive'] ) {
					// Members never edit sensitive values (e.g. their IC number) themselves.
					$field['visibility'] = 'member_view';
				}
			} elseif ( in_array( $key, array( 'member_no', 'name', 'type', 'status', 'valid_until', 'joined_on' ), true ) && 'member_edit' === $field['visibility'] ) {
				// Only email (synced to the WordPress account) may be edited by members.
				$field['visibility'] = 'member_view';
			}

			$field['core'] = $is_core;
			$seen[ $key ]  = true;
			$out[]         = $field;
		}

		// Missing core fields go back in at the top, in their default order.
		$missing = array();
		foreach ( $core as $key => $def ) {
			if ( ! isset( $seen[ $key ] ) ) {
				$def['core'] = true;
				$missing[]   = $def;
			}
		}
		return array_merge( $missing, $out );
	}

	/**
	 * Checks and normalises a submitted value.
	 *
	 * @param array<string,mixed> $field Definition.
	 * @param mixed               $raw   Submitted value.
	 * @return string|WP_Error Normalised value ('' = empty).
	 */
	public static function normalize( $field, $raw ) {
		$label = self::label( $field );
		$value = is_scalar( $raw ) ? (string) $raw : '';
		$value = 'textarea' === $field['type'] ? sanitize_textarea_field( $value ) : trim( sanitize_text_field( $value ) );

		if ( 'checkbox' === $field['type'] ) {
			return '' !== $value && '0' !== $value ? '1' : '0';
		}
		if ( '' === $value ) {
			return '';
		}

		switch ( $field['type'] ) {
			case 'email':
				$email = sanitize_email( $value );
				if ( ! is_email( $email ) ) {
					/* translators: %s: field label. */
					return new WP_Error( 'invalid', sprintf( __( '%s is not a valid email address.', 'uaip-simple-membership' ), $label ) );
				}
				return strtolower( $email );
			case 'phone':
				if ( ! preg_match( '/^\+?[0-9 ()\-]{6,20}$/', $value ) ) {
					/* translators: %s: field label. */
					return new WP_Error( 'invalid', sprintf( __( '%s is not a valid phone number.', 'uaip-simple-membership' ), $label ) );
				}
				return $value;
			case 'number':
				$num = str_replace( ',', '', $value );
				if ( ! is_numeric( $num ) ) {
					/* translators: %s: field label. */
					return new WP_Error( 'invalid', sprintf( __( '%s must be a number.', 'uaip-simple-membership' ), $label ) );
				}
				return self::trim_number( (string) ( 0 + $num ) );
			case 'money':
				$num = str_replace( array( ',', ' ' ), '', preg_replace( '/^[^0-9\-.]+/', '', $value ) );
				if ( ! is_numeric( $num ) ) {
					/* translators: %s: field label. */
					return new WP_Error( 'invalid', sprintf( __( '%s must be an amount, e.g. 150.00.', 'uaip-simple-membership' ), $label ) );
				}
				return number_format( (float) $num, 2, '.', '' );
			case 'date':
				$date = self::parse_date( $value );
				if ( null === $date ) {
					/* translators: %s: field label. */
					return new WP_Error( 'invalid', sprintf( __( '%s must be a date (YYYY-MM-DD).', 'uaip-simple-membership' ), $label ) );
				}
				return $date;
			case 'select':
				$options = 'type' === $field['key'] ? Uaip_Sm_Types::keys() : ( 'status' === $field['key'] ? self::STATUSES : $field['options'] );
				if ( ! in_array( $value, $options, true ) ) {
					/* translators: %s: field label. */
					return new WP_Error( 'invalid', sprintf( __( 'Choose one of the listed values for %s.', 'uaip-simple-membership' ), $label ) );
				}
				return $value;
			case 'url':
				$url = esc_url_raw( $value, array( 'http', 'https' ) );
				if ( '' === $url || ! wp_http_validate_url( $url ) ) {
					/* translators: %s: field label. */
					return new WP_Error( 'invalid', sprintf( __( '%s must be a web address starting with https://.', 'uaip-simple-membership' ), $label ) );
				}
				return $url;
			case 'id_number':
				if ( 'mykad' === $field['format'] ) {
					$digits = preg_replace( '/\D/', '', $value );
					if ( 12 !== strlen( $digits ) || null === self::parse_date( self::mykad_birth_date( $digits ) ) ) {
						/* translators: %s: field label. */
						return new WP_Error( 'invalid', sprintf( __( '%s must be a MyKad number: 12 digits, e.g. 900101-10-5678.', 'uaip-simple-membership' ), $label ) );
					}
					return substr( $digits, 0, 6 ) . '-' . substr( $digits, 6, 2 ) . '-' . substr( $digits, 8 );
				}
				return strtoupper( preg_replace( '/\s+/', '', $value ) );
		}
		return substr( $value, 0, 'textarea' === $field['type'] ? 10000 : 500 );
	}

	/**
	 * The date part of a MyKad number as Y-m-d (the century is a guess, which is enough to
	 * check that month and day are real).
	 *
	 * @param string $digits 12 digits.
	 * @return string
	 */
	private static function mykad_birth_date( $digits ) {
		return '20' . substr( $digits, 0, 2 ) . '-' . substr( $digits, 2, 2 ) . '-' . substr( $digits, 4, 2 );
	}

	/**
	 * Removes trailing zeros from a decimal string.
	 *
	 * @param string $num Number.
	 * @return string
	 */
	private static function trim_number( $num ) {
		return false !== strpos( $num, '.' ) ? rtrim( rtrim( $num, '0' ), '.' ) : $num;
	}

	/**
	 * Parses Y-m-d, or day-first dates as typed in Malaysia and the UK (31/12/2026,
	 * 31-12-2026, 31.12.2026, 31 Dec 2026), into Y-m-d.
	 *
	 * @param string $value Date text.
	 * @return string|null
	 */
	public static function parse_date( $value ) {
		$value = trim( (string) $value );
		if ( preg_match( '/^(\d{4})-(\d{1,2})-(\d{1,2})$/', $value, $m ) ) {
			list( , $y, $mo, $d ) = $m;
		} elseif ( preg_match( '#^(\d{1,2})[/.\-](\d{1,2})[/.\-](\d{4})$#', $value, $m ) ) {
			list( , $d, $mo, $y ) = $m;
		} elseif ( preg_match( '/^(\d{1,2})[\s\-]+([A-Za-z]{3,9})[\s\-,]+(\d{4})$/', $value, $m ) ) {
			$months = array( 'jan', 'feb', 'mar', 'apr', 'may', 'jun', 'jul', 'aug', 'sep', 'oct', 'nov', 'dec' );
			// Malay short names that differ from English: Mac, Mei, Ogo(s), Okt, Dis.
			$malay = array(
				'mac' => 3,
				'mei' => 5,
				'ogo' => 8,
				'okt' => 10,
				'dis' => 12,
			);
			$short = strtolower( substr( $m[2], 0, 3 ) );
			$index = array_search( $short, $months, true );
			$mo    = false !== $index ? $index + 1 : ( isset( $malay[ $short ] ) ? $malay[ $short ] : 0 );
			$d     = $m[1];
			$y     = $m[3];
		} else {
			return null;
		}
		if ( ! checkdate( (int) $mo, (int) $d, (int) $y ) ) {
			return null;
		}
		return sprintf( '%04d-%02d-%02d', $y, $mo, $d );
	}

	/**
	 * The searchable form of a value: lower case; identity and phone numbers without spaces
	 * or dashes, so "900101-10-5678" and "900101105678" match.
	 *
	 * @param array<string,mixed> $field Definition.
	 * @param string              $value Stored value.
	 * @return string
	 */
	public static function lookup( $field, $value ) {
		$value = strtolower( trim( (string) $value ) );
		if ( in_array( $field['type'], array( 'id_number', 'phone' ), true ) ) {
			$value = preg_replace( '/[^a-z0-9]/', '', $value );
		}
		return function_exists( 'mb_substr' ) ? mb_substr( $value, 0, 191 ) : substr( $value, 0, 191 );
	}

	/**
	 * Masks a sensitive value, keeping the last four letters or digits and the separators:
	 * "900101-10-5678" becomes "••••••-••-5678".
	 *
	 * @param string $value Value.
	 * @return string
	 */
	public static function mask( $value ) {
		$value = (string) $value;
		if ( '' === $value ) {
			return '';
		}
		$chars = preg_split( '//u', $value, -1, PREG_SPLIT_NO_EMPTY );
		$alnum = 0;
		foreach ( $chars as $c ) {
			$alnum += preg_match( '/[\p{L}\p{N}]/u', $c ) ? 1 : 0;
		}
		$keep = $alnum > 6 ? 4 : 0;
		$seen = 0;
		$out  = '';
		foreach ( $chars as $c ) {
			if ( preg_match( '/[\p{L}\p{N}]/u', $c ) ) {
				++$seen;
				$out .= ( $seen > $alnum - $keep ) ? $c : '•';
			} else {
				$out .= $c;
			}
		}
		return $out;
	}

	/**
	 * A value formatted for display (lists, the portal).
	 *
	 * @param array<string,mixed> $field  Definition.
	 * @param string              $value  Stored value.
	 * @param bool                $masked Mask sensitive values.
	 * @return string Plain text (escape when printing).
	 */
	public static function display( $field, $value, $masked = true ) {
		$value = (string) $value;
		if ( $masked && ! empty( $field['sensitive'] ) ) {
			return self::mask( $value );
		}
		switch ( $field['type'] ) {
			case 'checkbox':
				return '1' === $value ? __( 'Yes', 'uaip-simple-membership' ) : __( 'No', 'uaip-simple-membership' );
			case 'date':
				return '' === $value ? '' : (string) mysql2date( get_option( 'date_format' ), $value . ' 00:00:00' );
			case 'money':
				if ( '' === $value ) {
					return '';
				}
				$currency = (string) Uaip_Sm_Settings::get( 'currency' );
				return trim( $currency . ' ' . number_format_i18n( (float) $value, 2 ) );
			case 'number':
				return '' === $value ? '' : number_format_i18n( (float) $value, false !== strpos( $value, '.' ) ? strlen( substr( strrchr( $value, '.' ), 1 ) ) : 0 );
		}
		if ( 'type' === $field['key'] ) {
			return Uaip_Sm_Types::label( $value );
		}
		if ( 'status' === $field['key'] ) {
			$labels = self::status_labels();
			return isset( $labels[ $value ] ) ? $labels[ $value ] : $value;
		}
		return $value;
	}

	/**
	 * Field definitions for the "Professional body" preset: the fields a typical association
	 * keeps besides the core ones. Labels are in the site language; the admin can change all.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function preset_professional() {
		$f = static function ( $key, $label, $type, $extra = array() ) {
			return array_merge(
				array(
					'key'        => $key,
					'label'      => $label,
					'type'       => $type,
					'required'   => false,
					'unique'     => false,
					'options'    => array(),
					'help'       => '',
					'types'      => array(),
					'visibility' => 'member_view',
					'sensitive'  => false,
					'searchable' => false,
					'list'       => false,
					'format'     => '',
					'scope'      => 'person',
				),
				$extra
			);
		};
		return array(
			$f(
				'ic_number',
				__( 'IC number', 'uaip-simple-membership' ),
				'id_number',
				array(
					'unique'     => true,
					'sensitive'  => true,
					'searchable' => true,
					'format'     => 'mykad',
				)
			),
			$f( 'phone', __( 'Phone number', 'uaip-simple-membership' ), 'phone', array( 'visibility' => 'member_edit' ) ),
			$f( 'certification_no', __( 'Certification number', 'uaip-simple-membership' ), 'text', array( 'searchable' => true ) ),
			$f( 'certification_start', __( 'Certification start date', 'uaip-simple-membership' ), 'date' ),
			$f(
				'invoice_no',
				__( 'Invoice number', 'uaip-simple-membership' ),
				'text',
				array(
					'searchable' => true,
					'scope'      => 'company_primary',
				)
			),
			$f(
				'outstanding_fees',
				__( 'Outstanding fees', 'uaip-simple-membership' ),
				'money',
				array(
					'list'  => true,
					'scope' => 'company_primary',
				)
			),
			$f( 'ceu_points', __( 'CEU points', 'uaip-simple-membership' ), 'number', array( 'list' => true ) ),
		);
	}
}
