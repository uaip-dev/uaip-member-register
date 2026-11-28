<?php
/**
 * CSV import of members: upload, column mapping, a dry run that checks every row, then the
 * import itself. Rows are processed in small batches (each a REST request), so large files
 * and slow password hashing never hit a PHP time limit. The dry run and the import run the
 * same code; the dry run just does not save.
 *
 * State lives in a transient per import (owner, file, mapping, options, progress); the
 * uploaded file sits in the private folder and is deleted after the import or a day later.
 *
 * @package UaipSimpleMembership
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Member import.
 */
final class Uaip_Sm_Importer {

	const MAX_BYTES  = 10485760;
	const MAX_ROWS   = 20000;
	const MAX_ISSUES = 500;
	const TTL        = DAY_IN_SECONDS;

	/** Mapping key of the "company membership ID" column (staff logins). */
	const COMPANY_COLUMN = '_company';

	/** Column titles that mean the company membership ID. */
	const COMPANY_ALIASES = array( 'companymembershipid', 'companymemberno', 'companymembernumber', 'companyid', 'company', 'syarikat', 'noahlisyarikat', 'idsyarikat' );

	/** Rows per request: checking is quick, creating accounts hashes passwords. */
	const BATCH = array(
		'check' => 250,
		'run'   => 25,
	);

	/**
	 * Column titles that mean a field, besides its key and label (lower case, letters and
	 * digits only). English and Malay.
	 */
	const ALIASES = array(
		'member_no'           => array( 'membershipid', 'membershipno', 'membershipnumber', 'memberid', 'memberno', 'membernumber', 'noahli', 'nomborahli', 'idahli', 'nokeahlian', 'nomborkeahlian', 'idkeahlian' ),
		'name'                => array( 'name', 'fullname', 'nama', 'namapenuh', 'membername', 'namaahli' ),
		'email'               => array( 'email', 'emailaddress', 'emel', 'alamatemel', 'eml' ),
		'type'                => array( 'type', 'membershiptype', 'membertype', 'jenis', 'jenisahli', 'jeniskeahlian', 'kategori', 'category' ),
		'status'              => array( 'status', 'statuskeahlian' ),
		'valid_until'         => array( 'validuntil', 'validity', 'validitydate', 'expiry', 'expirydate', 'expires', 'tarikhtamat', 'sahsehingga', 'tamat', 'tarikhluput' ),
		'joined_on'           => array( 'joinedon', 'membersince', 'joined', 'datejoined', 'joindate', 'tarikhmasuk', 'tarikhsertai', 'ahlisejak' ),
		'ic_number'           => array( 'ic', 'icno', 'icnumber', 'nric', 'nokp', 'nokadpengenalan', 'mykad', 'kadpengenalan', 'nomborkp' ),
		'phone'               => array( 'phone', 'phoneno', 'phonenumber', 'mobile', 'mobileno', 'hp', 'nohp', 'notel', 'telefon', 'tel', 'notelefon', 'nombortelefon', 'telefonbimbit', 'nombortelefonbimbit' ),
		'address'             => array( 'address', 'mailingaddress', 'alamat', 'alamatsuratmenyurat', 'alamatsurat' ),
		'state'               => array( 'state', 'negeri' ),
		'certification_no'    => array( 'certificationno', 'certificationnumber', 'certno', 'certificateno', 'certificatenumber', 'nosijil', 'nomborsijil' ),
		'certification_start' => array( 'certificationdate', 'certificationstart', 'tarikhsijil', 'tarikhpensijilan' ),
		'invoice_no'          => array( 'invoice', 'invoiceno', 'invoicenumber', 'noinvois', 'nomborinvois', 'invois' ),
		'outstanding_fees'    => array( 'outstanding', 'outstandingfees', 'fees', 'feesdue', 'amountdue', 'tunggakan', 'yurantertunggak', 'tunggakanyuran', 'yuran' ),
		'ceu_points'          => array( 'ceu', 'ceupoints', 'points', 'mataceu', 'mata' ),
		'date_of_birth'       => array( 'dateofbirth', 'dob', 'birthdate', 'tarikhlahir' ),
		'occupation'          => array( 'occupation', 'job', 'pekerjaan' ),
		'employer'            => array( 'employer', 'majikan', 'tempatbekerja' ),
		'job_title'           => array( 'jobtitle', 'position', 'designation', 'jawatan' ),
		'graduation_year'     => array( 'graduationyear', 'yearofgraduation', 'tahungraduasi', 'tahunbergraduat', 'batch' ),
		'programme'           => array( 'programme', 'program', 'course', 'kursus' ),
		'company_reg_no'      => array( 'companyregno', 'registrationno', 'ssm', 'ssmno', 'nossm', 'nombordaftar', 'nopendaftaran', 'nombordaftarsyarikat' ),
		'industry'            => array( 'industry', 'sector', 'industri', 'sektor' ),
		'website'             => array( 'website', 'url', 'lamanweb' ),
		'emergency_name'      => array( 'emergencycontact', 'emergencyname', 'waris', 'namawaris', 'orangdihubungi' ),
		'emergency_phone'     => array( 'emergencyphone', 'emergencycontactphone', 'telefonwaris', 'notelwaris' ),
	);

	/**
	 * Default options.
	 *
	 * @return array<string,string>
	 */
	public static function default_options() {
		$types = Uaip_Sm_Types::keys();
		return array(
			'match'        => 'member_no',
			'existing'     => 'update',
			'empty'        => 'keep',
			'password'     => '' !== Uaip_Sm_Members::initial_password_field() && 'field' === Uaip_Sm_Settings::get( 'password_mode' ) ? 'field' : 'none',
			'default_type' => isset( $types[0] ) ? $types[0] : '',
		);
	}

	/**
	 * Takes an uploaded file and starts an import.
	 *
	 * @param string $tmp       Uploaded file path.
	 * @param string $name      Original file name.
	 * @return string|WP_Error Import token.
	 */
	public static function start( $tmp, $name ) {
		$ext = strtolower( pathinfo( (string) $name, PATHINFO_EXTENSION ) );
		if ( ! in_array( $ext, array( 'csv', 'txt' ), true ) ) {
			return new WP_Error( 'uaip_sm_import', __( 'Choose a CSV file. In Excel: File → Save As → "CSV UTF-8 (Comma delimited)".', 'uaip-simple-membership' ) );
		}
		if ( ! is_file( $tmp ) || filesize( $tmp ) > self::MAX_BYTES ) {
			return new WP_Error( 'uaip_sm_import', __( 'The file is missing or larger than 10 MB.', 'uaip-simple-membership' ) );
		}
		Uaip_Sm_Storage::clean( 'imports', self::TTL );
		$dir = Uaip_Sm_Storage::dir( 'imports' );
		if ( is_wp_error( $dir ) ) {
			return $dir;
		}
		$token = wp_generate_password( 24, false );
		$path  = $dir . $token . '.csv';
		$ok = copy( $tmp, $path );
		if ( ! $ok ) {
			return new WP_Error( 'uaip_sm_import', __( 'The file could not be saved.', 'uaip-simple-membership' ) );
		}

		$meta = Uaip_Sm_Csv::inspect( $path );
		if ( is_wp_error( $meta ) ) {
			wp_delete_file( $path );
			return $meta;
		}
		$total = Uaip_Sm_Csv::count_rows( $path, $meta );
		if ( 0 === $total || $total > self::MAX_ROWS ) {
			wp_delete_file( $path );
			return new WP_Error(
				'uaip_sm_import',
				0 === $total
					? __( 'The file has column titles but no member rows.', 'uaip-simple-membership' )
					/* translators: %s: maximum number of rows. */
					: sprintf( __( 'The file has more than %s rows. Split it into smaller files.', 'uaip-simple-membership' ), number_format_i18n( self::MAX_ROWS ) )
			);
		}

		$state = array(
			'user'    => get_current_user_id(),
			'file'    => $path,
			'name'    => sanitize_file_name( (string) $name ),
			'meta'    => $meta,
			'total'   => $total,
			'mapping' => self::guess( $meta['headers'] ),
			'options' => self::default_options(),
			'check'   => null,
			'run'     => null,
		);
		set_transient( 'uaip_sm_import_' . $token, $state, self::TTL );
		return $token;
	}

	/**
	 * The state of an import owned by the current user, or null.
	 *
	 * @param string $token Token.
	 * @return array<string,mixed>|null
	 */
	public static function get( $token ) {
		if ( ! preg_match( '/^[A-Za-z0-9]{24}$/', (string) $token ) ) {
			return null;
		}
		$state = get_transient( 'uaip_sm_import_' . $token );
		if ( ! is_array( $state ) || (int) $state['user'] !== get_current_user_id() ) {
			return null;
		}
		return $state;
	}

	/**
	 * Stores the state.
	 *
	 * @param string              $token Token.
	 * @param array<string,mixed> $state State.
	 */
	private static function put( $token, $state ) {
		set_transient( 'uaip_sm_import_' . $token, $state, self::TTL );
	}

	/**
	 * Throws an import away (file and state).
	 *
	 * @param string $token Token.
	 */
	public static function discard( $token ) {
		$state = self::get( $token );
		if ( $state ) {
			wp_delete_file( $state['file'] );
			delete_transient( 'uaip_sm_import_' . $token );
		}
	}

	/**
	 * Letters and digits of a title, lower case.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function norm( $text ) {
		$text = strtolower( remove_accents( (string) $text ) );
		return (string) preg_replace( '/[^a-z0-9]/', '', $text );
	}

	/**
	 * Guesses the field of each column from its title.
	 *
	 * @param string[] $headers Column titles.
	 * @return string[] Column index => field key ('' = skip).
	 */
	public static function guess( $headers ) {
		$names = array();
		foreach ( Uaip_Sm_Fields::all() as $field ) {
			if ( 'heading' === $field['type'] ) {
				continue;
			}
			$names[ self::norm( $field['key'] ) ]                    = $field['key'];
			$names[ self::norm( Uaip_Sm_Fields::label( $field ) ) ] = $field['key'];
			foreach ( isset( self::ALIASES[ $field['key'] ] ) ? self::ALIASES[ $field['key'] ] : array() as $alias ) {
				if ( ! isset( $names[ $alias ] ) ) {
					$names[ $alias ] = $field['key'];
				}
			}
		}
		if ( Uaip_Sm_Types::has_company() ) {
			foreach ( self::COMPANY_ALIASES as $alias ) {
				if ( ! isset( $names[ $alias ] ) ) {
					$names[ $alias ] = self::COMPANY_COLUMN;
				}
			}
			$names[ self::norm( __( 'Company membership ID', 'uaip-simple-membership' ) ) ] = self::COMPANY_COLUMN;
		}
		$used = array();
		$out  = array();
		foreach ( $headers as $i => $title ) {
			$key = isset( $names[ self::norm( $title ) ] ) ? $names[ self::norm( $title ) ] : '';
			if ( '' !== $key && isset( $used[ $key ] ) ) {
				$key = '';
			}
			if ( '' !== $key ) {
				$used[ $key ] = true;
			}
			$out[ $i ] = $key;
		}
		return $out;
	}

	/**
	 * Saves the column mapping and options chosen on the mapping screen.
	 *
	 * @param string               $token   Token.
	 * @param array<int,string>    $mapping Column index => field key.
	 * @param array<string,string> $options Options.
	 * @return true|WP_Error
	 */
	public static function configure( $token, $mapping, $options ) {
		$state = self::get( $token );
		if ( ! $state ) {
			return new WP_Error( 'uaip_sm_import', __( 'This import has expired. Please upload the file again.', 'uaip-simple-membership' ) );
		}
		$keys  = array();
		$clean = array();
		foreach ( array_keys( $state['meta']['headers'] ) as $i ) {
			$key = isset( $mapping[ $i ] ) ? sanitize_key( (string) $mapping[ $i ] ) : '';
			if ( self::COMPANY_COLUMN === $key ) {
				if ( isset( $keys[ $key ] ) || ! Uaip_Sm_Types::has_company() ) {
					$key = '';
				}
			} elseif ( '' !== $key ) {
				$field = Uaip_Sm_Fields::get( $key );
				if ( ! $field || 'heading' === $field['type'] ) {
					$key = '';
				} elseif ( isset( $keys[ $key ] ) ) {
					/* translators: %s: field label. */
					return new WP_Error( 'uaip_sm_import', sprintf( __( 'Two columns are set to "%s". Choose it for one column only.', 'uaip-simple-membership' ), Uaip_Sm_Fields::label( $field ) ) );
				}
			}
			if ( '' !== $key ) {
				$keys[ $key ] = true;
			}
			$clean[ $i ] = $key;
		}

		$d    = self::default_options();
		$opts = array();
		foreach ( array(
			'match'    => array( 'member_no', 'email' ),
			'existing' => array( 'update', 'skip' ),
			'empty'    => array( 'keep', 'clear' ),
			'password' => array( 'field', 'link', 'none' ),
		) as $name => $allowed ) {
			$value         = isset( $options[ $name ] ) ? (string) $options[ $name ] : '';
			$opts[ $name ] = in_array( $value, $allowed, true ) ? $value : $d[ $name ];
		}
		$type                 = isset( $options['default_type'] ) ? (string) $options['default_type'] : '';
		$opts['default_type'] = in_array( $type, Uaip_Sm_Types::keys(), true ) ? $type : $d['default_type'];
		if ( 'field' === $opts['password'] && '' === Uaip_Sm_Members::initial_password_field() ) {
			$opts['password'] = 'none';
		}

		$match = 'email' === $opts['match'] ? 'email' : 'member_no';
		if ( ! isset( $keys[ $match ] ) ) {
			return new WP_Error(
				'uaip_sm_import',
				sprintf(
					/* translators: %s: field label. */
					__( 'Choose the column that holds the %s: members are matched on it.', 'uaip-simple-membership' ),
					Uaip_Sm_Fields::label( Uaip_Sm_Fields::get( $match ) )
				)
			);
		}

		$state['mapping'] = $clean;
		$state['options'] = $opts;
		$state['check']   = null;
		$state['run']     = null;
		self::put( $token, $state );
		return true;
	}

	/**
	 * Processes the next batch of rows.
	 *
	 * @param string $token Token.
	 * @param string $mode  check (dry run) or run (import).
	 * @return array<string,mixed>|WP_Error Progress.
	 */
	public static function batch( $token, $mode ) {
		$state = self::get( $token );
		if ( ! $state ) {
			return new WP_Error( 'uaip_sm_import', __( 'This import has expired. Please upload the file again.', 'uaip-simple-membership' ) );
		}
		$mode = 'run' === $mode ? 'run' : 'check';
		if ( 'run' === $mode && ( ! is_array( $state['check'] ) || empty( $state['check']['done'] ) ) ) {
			return new WP_Error( 'uaip_sm_import', __( 'Check the file before importing it.', 'uaip-simple-membership' ) );
		}
		$p = is_array( $state[ $mode ] ) ? $state[ $mode ] : array(
			'offset' => (int) $state['meta']['data_offset'],
			'row'    => 1,
			'done'   => false,
			'counts' => array(
				'created'   => 0,
				'updated'   => 0,
				'unchanged' => 0,
				'skipped'   => 0,
				'errors'    => 0,
			),
			'issues' => array(),
			'seen'   => array(),
		);
		if ( $p['done'] ) {
			return self::progress( $state, $mode );
		}
		$chunk = Uaip_Sm_Csv::read_rows( $state['file'], $state['meta'], (int) $p['offset'], self::BATCH[ $mode ] );
		foreach ( $chunk['rows'] as $cells ) {
			++$p['row'];
			$result = self::row( $state, $cells, (int) $p['row'], $mode, $p['seen'] );
			++$p['counts'][ $result['outcome'] ];
			if ( '' !== $result['message'] && count( $p['issues'] ) < self::MAX_ISSUES ) {
				$p['issues'][] = array(
					'row'     => (int) $p['row'],
					'id'      => $result['id'],
					'message' => $result['message'],
				);
			}
		}
		$p['offset'] = $chunk['next'];
		$p['done']   = $chunk['eof'] || array() === $chunk['rows'];

		$state[ $mode ] = $p;
		if ( $p['done'] && 'run' === $mode ) {
			wp_delete_file( $state['file'] );
			Uaip_Sm_Log::add(
				'members_imported',
				0,
				array(
					'file'   => $state['name'],
					'counts' => $p['counts'],
				)
			);
		}
		self::put( $token, $state );
		return self::progress( $state, $mode );
	}

	/**
	 * Progress for the screen (without the internal duplicate lists).
	 *
	 * @param array<string,mixed> $state State.
	 * @param string              $mode  Mode.
	 * @return array<string,mixed>
	 */
	private static function progress( $state, $mode ) {
		$p = $state[ $mode ];
		return array(
			'mode'   => $mode,
			'done'   => (bool) $p['done'],
			'rows'   => (int) $p['row'] - 1,
			'total'  => (int) $state['total'],
			'counts' => $p['counts'],
			'issues' => $p['issues'],
		);
	}

	/**
	 * Turns a row into field values, checks it and (in run mode) saves it.
	 *
	 * @param array<string,mixed>                 $state State.
	 * @param string[]                            $cells Cells.
	 * @param int                                 $row   Row number in the file (header = 1).
	 * @param string                              $mode  check or run.
	 * @param array<string,array<string,int>>     $seen  Values already used by earlier rows.
	 * @return array{outcome:string,id:string,message:string}
	 */
	private static function row( $state, $cells, $row, $mode, &$seen ) {
		$o     = $state['options'];
		$input = array();
		$notes = array();
		foreach ( $state['mapping'] as $i => $key ) {
			if ( '' === $key ) {
				continue;
			}
			$field = Uaip_Sm_Fields::get( $key );
			if ( ! $field ) {
				continue;
			}
			$cell = isset( $cells[ $i ] ) ? trim( (string) $cells[ $i ] ) : '';
			$cell = self::convert( $field, $cell, $notes );
			if ( '' !== $cell || 'clear' === $o['empty'] ) {
				$input[ $key ] = $cell;
			}
		}

		// Staff logins: the company named in the "company membership ID" column.
		$company = null;
		$col     = array_search( self::COMPANY_COLUMN, $state['mapping'], true );
		$co_no   = false !== $col && isset( $cells[ $col ] ) ? trim( (string) $cells[ $col ] ) : '';
		if ( '' !== $co_no ) {
			$company = Uaip_Sm_Members::find_by_member_no( $co_no );
			if ( ! $company || $company['parent_id'] || ! Uaip_Sm_Types::is_company( (string) $company['type'] ) ) {
				return array(
					'outcome' => 'errors',
					'id'      => isset( $input['member_no'] ) ? (string) $input['member_no'] : $co_no,
					/* translators: %s: membership ID. */
					'message' => sprintf( __( 'There is no company membership with the ID %s.', 'uaip-simple-membership' ), $co_no ),
				);
			}
			unset( $input['type'], $input['valid_until'], $input['joined_on'] );
		}

		$match = 'email' === $o['match'] ? 'email' : 'member_no';
		$id    = isset( $input[ $match ] ) ? (string) $input[ $match ] : '';
		if ( '' === $id && $company && 'member_no' === $match ) {
			// A new staff login without a login ID of its own: number it from the company.
			$last               = isset( $seen['_staffno'][ $company['id'] ] ) ? (int) $seen['_staffno'][ $company['id'] ] : 0;
			$number             = Uaip_Sm_Members::next_staff_number( $company, $last );
			$seen['_staffno'][ $company['id'] ] = (int) substr( $number, strrpos( $number, '-' ) + 1 );
			$input['member_no'] = $number;
			$id                 = $number;
		}
		$fail  = static function ( $message ) use ( $id ) {
			return array(
				'outcome' => 'errors',
				'id'      => $id,
				'message' => $message,
			);
		};
		if ( '' === $id ) {
			/* translators: %s: field label. */
			return $fail( sprintf( __( 'No %s in this row.', 'uaip-simple-membership' ), Uaip_Sm_Fields::label( Uaip_Sm_Fields::get( $match ) ) ) );
		}
		if ( array() !== $notes ) {
			return $fail( implode( ' ', $notes ) );
		}

		$existing = 'email' === $match ? self::find_by_email( $id ) : Uaip_Sm_Members::find_by_member_no( $id );
		if ( $existing && $company && (int) $existing['parent_id'] !== (int) $company['id'] ) {
			/* translators: %s: company membership ID. */
			return $fail( sprintf( __( 'This member already exists and is not a staff login of %s.', 'uaip-simple-membership' ), $company['member_no'] ) );
		}
		if ( $existing && 'skip' === $o['existing'] ) {
			return array(
				'outcome' => 'skipped',
				'id'      => $id,
				'message' => '',
			);
		}
		if ( ! $existing && ! $company ) {
			if ( empty( $input['type'] ) ) {
				$input['type'] = $o['default_type'];
			}
			if ( empty( $input['valid_until'] ) ) {
				$from                 = Uaip_Sm_Fields::parse_date( isset( $input['joined_on'] ) ? (string) $input['joined_on'] : '' );
				$until                = Uaip_Sm_Types::valid_until( (string) $input['type'], $from ? $from : current_time( 'Y-m-d' ) );
				$input['valid_until'] = null === $until ? '' : $until;
			}
		}

		$clean = Uaip_Sm_Members::check( $input, $existing, $company ? (int) $company['id'] : 0 );
		if ( is_wp_error( $clean ) ) {
			$data = (array) $clean->get_error_data();
			return $fail( implode( ' ', isset( $data['errors'] ) ? array_values( (array) $data['errors'] ) : array( $clean->get_error_message() ) ) );
		}

		// The same membership ID, email or unique value twice in the file.
		foreach ( $clean as $key => $value ) {
			$field = Uaip_Sm_Fields::get( $key );
			if ( '' === $value || ! $field || ! $field['unique'] ) {
				continue;
			}
			$lookup = Uaip_Sm_Fields::lookup( $field, $value );
			if ( isset( $seen[ $key ][ $lookup ] ) ) {
				/* translators: 1: field label, 2: row number. */
				return $fail( sprintf( __( 'Same %1$s as row %2$d.', 'uaip-simple-membership' ), Uaip_Sm_Fields::label( $field ), $seen[ $key ][ $lookup ] ) );
			}
		}

		$is_company_record = ! $company && ! $existing && Uaip_Sm_Types::is_company( isset( $input['type'] ) ? (string) $input['type'] : '' );
		if ( ! $existing && 'field' === $o['password'] && ! $is_company_record ) {
			$source = Uaip_Sm_Members::initial_password_field();
			$secret = isset( $clean[ $source ] ) ? preg_replace( '/[^A-Za-z0-9]/', '', $clean[ $source ] ) : '';
			if ( strlen( (string) $secret ) < 6 ) {
				/* translators: %s: field label, e.g. IC number. */
				return $fail( sprintf( __( 'No %s for the first password.', 'uaip-simple-membership' ), Uaip_Sm_Fields::label( Uaip_Sm_Fields::get( $source ) ) ) );
			}
		}

		$outcome = 'created';
		if ( $existing ) {
			$outcome = 'unchanged';
			foreach ( $clean as $key => $value ) {
				if ( Uaip_Sm_Members::value( $existing, $key ) !== $value ) {
					$outcome = 'updated';
					break;
				}
			}
		}

		if ( 'run' === $mode && 'unchanged' !== $outcome ) {
			$saved = Uaip_Sm_Members::save(
				$input,
				$existing ? (int) $existing['id'] : 0,
				array(
					'password'    => $o['password'],
					'parent_id'   => $company ? (int) $company['id'] : 0,
					'log_details' => array( 'via' => 'import' ),
				)
			);
			if ( is_wp_error( $saved ) ) {
				$data = (array) $saved->get_error_data();
				return $fail( implode( ' ', isset( $data['errors'] ) ? array_values( (array) $data['errors'] ) : array( $saved->get_error_message() ) ) );
			}
		}

		foreach ( $clean as $key => $value ) {
			$field = Uaip_Sm_Fields::get( $key );
			if ( '' !== $value && $field && $field['unique'] ) {
				$seen[ $key ][ Uaip_Sm_Fields::lookup( $field, $value ) ] = $row;
			}
		}
		return array(
			'outcome' => $outcome,
			'id'      => $id,
			'message' => '',
		);
	}

	/**
	 * Spreadsheet quirks: type and status by name, yes/no words, Excel date numbers, MyKad
	 * numbers that lost their leading zero, numbers Excel turned into 9.0E+11.
	 *
	 * @param array<string,mixed> $field Definition.
	 * @param string              $cell  Cell.
	 * @param string[]            $notes Receives problems.
	 * @return string
	 */
	private static function convert( $field, $cell, &$notes ) {
		if ( '' === $cell ) {
			return '';
		}
		$label = Uaip_Sm_Fields::label( $field );
		if ( 'type' === $field['key'] ) {
			foreach ( Uaip_Sm_Types::all() as $t ) {
				if ( 0 === strcasecmp( $cell, $t['key'] ) || 0 === strcasecmp( $cell, Uaip_Sm_Types::label( $t['key'] ) ) ) {
					return $t['key'];
				}
			}
			return $cell;
		}
		if ( 'status' === $field['key'] ) {
			$map = array(
				'active'    => 'active',
				'aktif'     => 'active',
				'expired'   => 'active',
				'tamat'     => 'active',
				'pending'   => 'pending',
				'suspended' => 'suspended',
				'digantung' => 'suspended',
			);
			foreach ( Uaip_Sm_Fields::status_labels() as $key => $text ) {
				$map[ strtolower( $text ) ] = 'expired' === $key ? 'active' : $key;
			}
			$lower = strtolower( $cell );
			return isset( $map[ $lower ] ) ? $map[ $lower ] : $cell;
		}
		if ( 'checkbox' === $field['type'] ) {
			return in_array( strtolower( $cell ), array( '0', 'no', 'n', 'false', 'tidak', 't', 'x', '-' ), true ) ? '0' : '1';
		}
		if ( 'date' === $field['type'] && preg_match( '/^\d{5}$/', $cell ) && (int) $cell > 20000 && (int) $cell < 80000 ) {
			// An Excel date serial number (days since 1899-12-30).
			return gmdate( 'Y-m-d', (int) ( ( (int) $cell - 25569 ) * DAY_IN_SECONDS ) );
		}
		if ( preg_match( '/^\d(\.\d+)?E\+\d+$/i', $cell ) ) {
			/* translators: %s: field label. */
			$notes[] = sprintf( __( 'The %s was turned into a number like 9.0E+11 by the spreadsheet. Format that column as Text and save the file again.', 'uaip-simple-membership' ), $label );
			return $cell;
		}
		if ( 'id_number' === $field['type'] && 'mykad' === $field['format'] && preg_match( '/^\d{11}$/', $cell ) ) {
			return '0' . $cell; // The spreadsheet dropped the leading zero (born 2000–2009).
		}
		return $cell;
	}

	/**
	 * A member by email address.
	 *
	 * @param string $email Email.
	 * @return array<string,mixed>|null
	 */
	private static function find_by_email( $email ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- live lookup in our own table.
		$id = $wpdb->get_var( $wpdb->prepare( 'SELECT member_id FROM %i WHERE field_key = %s AND lookup = %s LIMIT 1', Uaip_Sm_Install::table( 'values' ), 'email', strtolower( trim( $email ) ) ) );
		return $id ? Uaip_Sm_Members::get( (int) $id ) : null;
	}
}
