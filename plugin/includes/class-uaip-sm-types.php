<?php
/**
 * Membership types (e.g. Individual, Corporate): a label, a default validity and an optional
 * pattern that suggests the next member number. Stored in the `uaip_sm_types` option.
 *
 * @package UaipSimpleMembership
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Membership type definitions.
 */
final class Uaip_Sm_Types {

	const OPTION = 'uaip_sm_types';

	/** Validity choices: months (0 = no expiry); "calendar" = until 31 December. */
	const VALIDITY = array( '0', '12', '24', '36', '60', 'calendar' );

	/**
	 * All types in order. A site that never saved types has one, "Member".
	 *
	 * @return array<int,array<string,string>>
	 */
	public static function all() {
		$stored = get_option( self::OPTION, null );
		if ( ! is_array( $stored ) ) {
			$stored = array(
				array(
					'key'      => 'member',
					'label'    => '',
					'validity' => '12',
					'pattern'  => '',
					'company'  => false,
				),
			);
		}
		$out = array();
		foreach ( $stored as $type ) {
			if ( is_array( $type ) && ! empty( $type['key'] ) ) {
				$out[] = self::clean( $type );
			}
		}
		return $out;
	}

	/**
	 * Type keys.
	 *
	 * @return string[]
	 */
	public static function keys() {
		return wp_list_pluck( self::all(), 'key' );
	}

	/**
	 * One type, or null.
	 *
	 * @param string $key Type key.
	 * @return array<string,string>|null
	 */
	public static function get( $key ) {
		foreach ( self::all() as $type ) {
			if ( $type['key'] === $key ) {
				return $type;
			}
		}
		return null;
	}

	/**
	 * Label of a type ('' for an unknown key gives the key itself).
	 *
	 * @param string $key Type key.
	 * @return string
	 */
	public static function label( $key ) {
		$type = self::get( (string) $key );
		if ( ! $type ) {
			return (string) $key;
		}
		if ( '' === $type['label'] ) {
			return 'member' === $type['key'] ? __( 'Member', 'uaip-simple-membership' ) : $type['key'];
		}
		return $type['label'];
	}

	/**
	 * Translated validity choices.
	 *
	 * @return array<string,string>
	 */
	public static function validity_labels() {
		return array(
			'0'        => __( 'No expiry', 'uaip-simple-membership' ),
			'12'       => __( '1 year', 'uaip-simple-membership' ),
			'24'       => __( '2 years', 'uaip-simple-membership' ),
			'36'       => __( '3 years', 'uaip-simple-membership' ),
			'60'       => __( '5 years', 'uaip-simple-membership' ),
			'calendar' => __( 'Until 31 December', 'uaip-simple-membership' ),
		);
	}

	/**
	 * Sanitises one type.
	 *
	 * @param array<string,mixed> $type Raw type.
	 * @return array<string,mixed>
	 */
	public static function clean( $type ) {
		$validity = isset( $type['validity'] ) ? (string) $type['validity'] : '12';
		return array(
			'key'      => substr( sanitize_key( (string) $type['key'] ), 0, 64 ),
			'label'    => isset( $type['label'] ) ? substr( trim( sanitize_text_field( (string) $type['label'] ) ), 0, 100 ) : '',
			'validity' => in_array( $validity, self::VALIDITY, true ) ? $validity : '12',
			'pattern'  => isset( $type['pattern'] ) ? substr( trim( sanitize_text_field( (string) $type['pattern'] ) ), 0, 60 ) : '',
			// A company membership: the record has no login; its staff have their own.
			'company'  => ! empty( $type['company'] ),
		);
	}

	/**
	 * Whether a type is a company membership (staff logins under one company record).
	 *
	 * @param string $key Type key.
	 * @return bool
	 */
	public static function is_company( $key ) {
		$type = self::get( (string) $key );
		return $type && ! empty( $type['company'] );
	}

	/**
	 * Whether any type is a company membership.
	 *
	 * @return bool
	 */
	public static function has_company() {
		foreach ( self::all() as $type ) {
			if ( ! empty( $type['company'] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Number of member records per type.
	 *
	 * @return array<string,int>
	 */
	public static function counts() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- live counts from our own table.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT type, COUNT(*) AS n FROM %i GROUP BY type', Uaip_Sm_Install::table( 'members' ) ), ARRAY_A );
		$out  = array();
		foreach ( (array) $rows as $row ) {
			$out[ (string) $row['type'] ] = (int) $row['n'];
		}
		return $out;
	}

	/**
	 * Saves the list of types. Types still used by members cannot be removed.
	 *
	 * @param array<int,mixed> $raw Types.
	 * @return true|WP_Error
	 */
	public static function save( $raw ) {
		$out  = array();
		$seen = array();
		foreach ( (array) $raw as $type ) {
			if ( ! is_array( $type ) || empty( $type['key'] ) ) {
				continue;
			}
			$clean = self::clean( $type );
			if ( ! preg_match( '/^[a-z][a-z0-9_\-]*$/', $clean['key'] ) ) {
				/* translators: %s: type key. */
				return new WP_Error( 'uaip_sm_invalid_type', sprintf( __( 'The type key "%s" must start with a letter and use only a-z, 0-9, - and _.', 'uaip-simple-membership' ), $clean['key'] ) );
			}
			if ( isset( $seen[ $clean['key'] ] ) ) {
				/* translators: %s: type key. */
				return new WP_Error( 'uaip_sm_invalid_type', sprintf( __( 'Two types use the key "%s".', 'uaip-simple-membership' ), $clean['key'] ) );
			}
			if ( '' === $clean['label'] && 'member' !== $clean['key'] ) {
				/* translators: %s: type key. */
				return new WP_Error( 'uaip_sm_invalid_type', sprintf( __( 'The type "%s" needs a name.', 'uaip-simple-membership' ), $clean['key'] ) );
			}
			$seen[ $clean['key'] ] = true;
			$out[]                 = $clean;
		}
		if ( array() === $out ) {
			return new WP_Error( 'uaip_sm_invalid_type', __( 'Keep at least one membership type.', 'uaip-simple-membership' ) );
		}
		$before = array();
		foreach ( self::all() as $type ) {
			$before[ $type['key'] ] = ! empty( $type['company'] );
		}
		foreach ( $out as $type ) {
			$n = isset( self::counts()[ $type['key'] ] ) ? self::counts()[ $type['key'] ] : 0;
			if ( $n > 0 && isset( $before[ $type['key'] ] ) && $before[ $type['key'] ] !== $type['company'] ) {
				/* translators: %s: type name. */
				return new WP_Error( 'uaip_sm_type_in_use', sprintf( __( 'The type "%s" already has members, so it cannot be switched between a company and a personal membership.', 'uaip-simple-membership' ), self::label( $type['key'] ) ) );
			}
		}
		foreach ( self::counts() as $key => $n ) {
			if ( $n > 0 && '' !== $key && ! isset( $seen[ $key ] ) ) {
				/* translators: 1: type name, 2: number of members. */
				return new WP_Error( 'uaip_sm_type_in_use', sprintf( _n( 'The type "%1$s" still has %2$d member. Move them to another type first.', 'The type "%1$s" still has %2$d members. Move them to another type first.', $n, 'uaip-simple-membership' ), self::label( $key ), $n ) );
			}
		}
		update_option( self::OPTION, $out, false );
		Uaip_Sm_Log::add( 'types_saved', 0, array( 'types' => wp_list_pluck( $out, 'key' ) ) );
		return true;
	}

	/**
	 * Validity end date for a membership of this type starting on $from (Y-m-d).
	 *
	 * @param string $type_key Type key.
	 * @param string $from     First day (Y-m-d).
	 * @return string|null Y-m-d, or null when the type has no expiry.
	 */
	public static function valid_until( $type_key, $from ) {
		$type = self::get( (string) $type_key );
		if ( ! $type || '0' === $type['validity'] ) {
			return null;
		}
		$start = date_create_immutable( $from, new DateTimeZone( 'UTC' ) );
		if ( ! $start ) {
			return null;
		}
		if ( 'calendar' === $type['validity'] ) {
			return $start->format( 'Y' ) . '-12-31';
		}
		return $start->modify( '+' . (int) $type['validity'] . ' months' )->modify( '-1 day' )->format( 'Y-m-d' );
	}

	/**
	 * Validity end date after renewing a membership: from the day after the current end date,
	 * or from today when it already lapsed (or had none).
	 *
	 * @param string      $type_key    Type key.
	 * @param string|null $valid_until Current end date.
	 * @return string|null
	 */
	public static function renewed_until( $type_key, $valid_until ) {
		$today = current_time( 'Y-m-d' );
		$from  = $today;
		if ( $valid_until && $valid_until >= $today ) {
			$from = gmdate( 'Y-m-d', strtotime( $valid_until . ' +1 day' ) );
		}
		return self::valid_until( $type_key, $from );
	}

	/**
	 * Suggests the next member number for a type with a pattern such as "ABC-{YYYY}-{####}".
	 * Tokens: {YYYY}, {YY}, {MM} and a run of # (the sequence, zero padded).
	 *
	 * @param string $type_key Type key.
	 * @return string '' when the type has no pattern.
	 */
	public static function suggest_number( $type_key ) {
		$type = self::get( (string) $type_key );
		if ( ! $type || '' === $type['pattern'] ) {
			return '';
		}
		$pattern = strtr(
			$type['pattern'],
			array(
				'{YYYY}' => current_time( 'Y' ),
				'{YY}'   => current_time( 'y' ),
				'{MM}'   => current_time( 'm' ),
			)
		);
		if ( ! preg_match( '/^(.*?)\{(#+)\}(.*)$/', $pattern, $m ) ) {
			return $pattern;
		}
		list( , $prefix, $hashes, $suffix ) = $m;

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- live numbers from our own table.
		$numbers = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT member_no FROM %i WHERE member_no LIKE %s',
				Uaip_Sm_Install::table( 'members' ),
				$wpdb->esc_like( $prefix ) . '%' . $wpdb->esc_like( $suffix )
			)
		);
		$max = 0;
		$re  = '/^' . preg_quote( $prefix, '/' ) . '(\d+)' . preg_quote( $suffix, '/' ) . '$/i';
		foreach ( (array) $numbers as $no ) {
			if ( preg_match( $re, (string) $no, $n ) ) {
				$max = max( $max, (int) $n[1] );
			}
		}
		return $prefix . str_pad( (string) ( $max + 1 ), strlen( $hashes ), '0', STR_PAD_LEFT ) . $suffix;
	}
}
