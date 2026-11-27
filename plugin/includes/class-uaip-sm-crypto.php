<?php
/**
 * Optional encryption at rest for sensitive fields (e.g. IC numbers), with libsodium and a
 * key from the UAIP_SM_KEY constant in wp-config.php. The key never touches the database.
 *
 * Encrypted values are stored as "enc1:" + base64(nonce + ciphertext). Their `lookup`
 * column holds a keyed hash of the normalised value instead of the value, so uniqueness
 * checks and exact searches still work; partial searches do not.
 *
 * Losing the key loses the encrypted values: the Settings screen says so before it is used.
 *
 * @package UaipSimpleMembership
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Field value encryption.
 */
final class Uaip_Sm_Crypto {

	const PREFIX      = 'enc1:';
	const HASH_PREFIX = 'h1:';

	/**
	 * Whether a usable key and libsodium are present.
	 *
	 * @return bool
	 */
	public static function available() {
		return defined( 'UAIP_SM_KEY' ) && strlen( (string) UAIP_SM_KEY ) >= 32 && function_exists( 'sodium_crypto_secretbox' );
	}

	/**
	 * Whether sensitive fields are encrypted now.
	 *
	 * @return bool
	 */
	public static function enabled() {
		return self::available() && (bool) Uaip_Sm_Settings::get( 'encrypt_sensitive' );
	}

	/**
	 * Whether a field's values are encrypted.
	 *
	 * @param array<string,mixed>|null $field Definition.
	 * @return bool
	 */
	public static function applies( $field ) {
		return $field && ! empty( $field['sensitive'] ) && self::enabled();
	}

	/**
	 * A 32-byte key for one purpose, derived from the constant.
	 *
	 * @param string $purpose secretbox or lookup.
	 * @return string
	 */
	private static function key( $purpose ) {
		return sodium_crypto_generichash( 'uaip-sm:' . $purpose . ':' . (string) UAIP_SM_KEY, '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES );
	}

	/**
	 * Whether a stored value is encrypted.
	 *
	 * @param string $value Stored value.
	 * @return bool
	 */
	public static function is_encrypted( $value ) {
		return 0 === strpos( (string) $value, self::PREFIX );
	}

	/**
	 * Encrypts a value.
	 *
	 * @param string $plain Value.
	 * @return string
	 */
	public static function encrypt( $plain ) {
		$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- storing binary ciphertext as text.
		return self::PREFIX . base64_encode( $nonce . sodium_crypto_secretbox( (string) $plain, $nonce, self::key( 'secretbox' ) ) );
	}

	/**
	 * Decrypts a stored value; plain values are returned as they are. Without the key (or
	 * with a wrong one) an encrypted value reads as ''.
	 *
	 * @param string $stored Stored value.
	 * @return string
	 */
	public static function decrypt( $stored ) {
		$stored = (string) $stored;
		if ( ! self::is_encrypted( $stored ) ) {
			return $stored;
		}
		if ( ! self::available() ) {
			return '';
		}
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- stored ciphertext.
		$raw = base64_decode( substr( $stored, strlen( self::PREFIX ) ), true );
		if ( false === $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
			return '';
		}
		$plain = sodium_crypto_secretbox_open( substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), self::key( 'secretbox' ) );
		return false === $plain ? '' : $plain;
	}

	/**
	 * The `lookup` column for a value: the searchable form, or its keyed hash when the field
	 * is encrypted.
	 *
	 * @param array<string,mixed>|null $field Definition.
	 * @param string                   $value Plain value.
	 * @return string
	 */
	public static function lookup( $field, $value ) {
		if ( ! $field ) {
			return '';
		}
		$lookup = Uaip_Sm_Fields::lookup( $field, $value );
		if ( ! self::applies( $field ) || '' === $lookup ) {
			return $lookup;
		}
		return self::HASH_PREFIX . bin2hex( sodium_crypto_generichash( $lookup, self::key( 'lookup' ), 16 ) );
	}

	/**
	 * The value to store for a field.
	 *
	 * @param array<string,mixed>|null $field Definition.
	 * @param string                   $plain Value.
	 * @return string
	 */
	public static function store( $field, $plain ) {
		return self::applies( $field ) ? self::encrypt( $plain ) : (string) $plain;
	}

	/**
	 * Brings every stored value in line with the current settings and field flags: encrypts
	 * sensitive values, decrypts the rest, and recomputes lookups. Encrypted values that
	 * cannot be read (key missing) are left untouched.
	 *
	 * @return int Rows changed.
	 */
	public static function restore_all() {
		global $wpdb;
		$table   = Uaip_Sm_Install::table( 'values' );
		$changed = 0;
		foreach ( Uaip_Sm_Fields::value_fields() as $field ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- our own table.
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT member_id, value, lookup FROM %i WHERE field_key = %s', $table, $field['key'] ), ARRAY_A );
			foreach ( (array) $rows as $row ) {
				$stored = (string) $row['value'];
				if ( self::is_encrypted( $stored ) && ! self::available() ) {
					continue;
				}
				$plain = self::decrypt( $stored );
				if ( self::applies( $field ) ) {
					$value = self::is_encrypted( $stored ) ? $stored : self::encrypt( $plain );
				} else {
					$value = $plain;
				}
				$lookup = self::lookup( $field, $plain );
				if ( $value !== $stored || $lookup !== $row['lookup'] ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- our own table.
					$wpdb->update(
						$table,
						array(
							'value'  => $value,
							'lookup' => $lookup,
						),
						array(
							'member_id' => (int) $row['member_id'],
							'field_key' => $field['key'],
						)
					);
					++$changed;
				}
			}
		}
		return $changed;
	}

	/**
	 * Whether encrypted values exist that cannot be read (the key is missing or changed).
	 *
	 * @return bool
	 */
	public static function key_problem() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- our own table.
		$sample = $wpdb->get_col( $wpdb->prepare( 'SELECT value FROM %i WHERE value LIKE %s LIMIT 50', Uaip_Sm_Install::table( 'values' ), $wpdb->esc_like( self::PREFIX ) . '%' ) );
		if ( array() === (array) $sample ) {
			return false;
		}
		if ( ! self::available() ) {
			return true;
		}
		foreach ( (array) $sample as $value ) {
			if ( '' === self::decrypt( (string) $value ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Re-stores values when the encryption setting changes.
	 *
	 * @param mixed $old Old settings.
	 * @param mixed $new New settings.
	 */
	public static function on_settings_change( $old, $new ) {
		$was = is_array( $old ) && ! empty( $old['encrypt_sensitive'] );
		$now = is_array( $new ) && ! empty( $new['encrypt_sensitive'] );
		if ( $was !== $now ) {
			self::restore_all();
			Uaip_Sm_Log::add( $now ? 'encryption_on' : 'encryption_off', 0 );
		}
	}
}
