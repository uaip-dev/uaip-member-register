<?php
/**
 * Sample members for trying the plugin out: made-up Malaysian members (names, IC numbers,
 * companies) for a template, with certificates, in every status. Every sample record is
 * tagged, so "Remove sample data" deletes exactly those records and the WordPress accounts
 * they created, and never a real member. Samples only load into an empty register, and no
 * email is ever sent to a sample member.
 *
 * @package UaipMemberRegister
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Loads and removes sample data.
 */
final class Uaip_Sm_Samples {

	/** Option: template and time of the loaded sample data (no password is stored). */
	const OPTION = 'uaip_sm_samples';

	/** User meta on WordPress accounts created for sample members. */
	const USER_META = 'uaip_sm_sample';

	/** Domain of sample email addresses (reserved, never delivered). */
	const DOMAIN = 'contoh.example.com';

	/**
	 * Made-up people: name, MyKad number (valid date of birth), state.
	 *
	 * @return array<int,array{0:string,1:string,2:string}>
	 */
	private static function people() {
		return array(
			array( 'Aminah binti Yusof', '780312-10-5524', 'Selangor' ),
			array( 'Lim Wei Jian', '850607-08-6131', 'Perak' ),
			array( 'Rajesh a/l Subramaniam', '820921-14-5877', 'W.P. Kuala Lumpur' ),
			array( 'Nurul Huda binti Hassan', '900114-03-6602', 'Kelantan' ),
			array( 'Tan Mei Ling', '880530-07-5248', 'Pulau Pinang' ),
			array( 'Mohd Faizal bin Ahmad', '760802-01-6019', 'Johor' ),
			array( 'Siti Aishah binti Karim', '930417-12-5390', 'Sabah' ),
			array( 'Arjun a/l Krishnan', '870225-05-6713', 'Negeri Sembilan' ),
			array( 'Chong Kah Wai', '950908-13-5181', 'Sarawak' ),
			array( 'Farah Nadia binti Rahman', '910703-06-5462', 'Pahang' ),
			array( 'Ismail bin Omar', '650119-02-5005', 'Kedah' ),
			array( 'Wong Siew Lan', '680524-10-5822', 'Selangor' ),
			array( 'Muhammad Danial bin Azman', '030211-10-6237', 'Melaka' ),
			array( 'Priya a/p Ramasamy', '020816-08-6446', 'W.P. Putrajaya' ),
			array( 'Ahmad Zaki bin Rosli', '010304-11-5153', 'Terengganu' ),
			array( 'Nur Iman binti Faizal', '120509-01-6624', 'Johor' ),
			array( 'Lim Jun Hao', '140822-08-5591', 'Perak' ),
			array( 'Hafsah binti Mahmud', '840509-10-5642', 'Selangor' ),
			array( 'Kumar a/l Velu', '890713-14-5269', 'W.P. Kuala Lumpur' ),
			array( 'Ong Bee Lian', '920228-07-5584', 'Pulau Pinang' ),
			array( 'Yap Chee Keong', '800101-01-5371', 'Johor' ),
			array( 'Zulkifli bin Hamid', '720615-02-5133', 'Perlis' ),
		);
	}

	/**
	 * Whether any sample data is loaded.
	 *
	 * @return bool
	 */
	public static function loaded() {
		return array() !== self::ids();
	}

	/**
	 * Saved information about the loaded samples.
	 *
	 * @return array{template?:string,time?:int}
	 */
	public static function info() {
		$info = get_option( self::OPTION, array() );
		return is_array( $info ) ? $info : array();
	}

	/**
	 * The password of the sample accounts. It is derived from the site's secret salts and
	 * the time the samples were loaded, so it is never stored anywhere.
	 *
	 * @param int $time Load time; defaults to the loaded samples.
	 * @return string '' when no samples are loaded.
	 */
	public static function password( $time = 0 ) {
		if ( ! $time ) {
			$info = self::info();
			$time = isset( $info['time'] ) ? (int) $info['time'] : 0;
		}
		return $time ? 'Contoh-' . substr( wp_hash( 'uaip_sm_sample_password|' . $time, 'auth' ), 0, 12 ) : '';
	}

	/**
	 * Ids of sample records, staff logins first.
	 *
	 * @return int[]
	 */
	public static function ids() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- live list from our own tables.
		$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT m.id FROM %i m JOIN %i v ON v.member_id = m.id AND v.field_key = %s ORDER BY m.parent_id IS NULL, m.id', Uaip_Sm_Install::table( 'members' ), Uaip_Sm_Install::table( 'values' ), '_sample' ) );
		return array_map( 'intval', (array) $ids );
	}

	/**
	 * Whether a member record is sample data.
	 *
	 * @param array<string,mixed>|int $member Record or id.
	 * @return bool
	 */
	public static function is_sample( $member ) {
		$id = is_array( $member ) ? (int) $member['id'] : (int) $member;
		return $id > 0 && null !== Uaip_Sm_Members::get_meta( $id, 'sample' );
	}

	/**
	 * Whether the register is empty (samples only load into an empty register).
	 *
	 * @return bool
	 */
	public static function register_empty() {
		$c = Uaip_Sm_Reset::counts();
		return 0 === $c['members'] + $c['staff'];
	}

	/**
	 * A date relative to today.
	 *
	 * @param string $offset strtotime offset, e.g. "+3 months".
	 * @return string Y-m-d
	 */
	private static function day( $offset ) {
		return gmdate( 'Y-m-d', (int) strtotime( current_time( 'Y-m-d' ) . ' ' . $offset ) );
	}

	/**
	 * Date of birth from a MyKad number.
	 *
	 * @param string $ic MyKad number.
	 * @return string Y-m-d
	 */
	private static function birth_date( $ic ) {
		$yy   = (int) substr( $ic, 0, 2 );
		$year = $yy > (int) current_time( 'y' ) ? 1900 + $yy : 2000 + $yy;
		return sprintf( '%04d-%s-%s', $year, substr( $ic, 2, 2 ), substr( $ic, 4, 2 ) );
	}

	/**
	 * A made-up Malaysian phone number.
	 *
	 * @param int $n Seed.
	 * @return string
	 */
	private static function phone( $n ) {
		return sprintf( '01%d-%03d %04d', $n % 9 + 1, 200 + ( $n * 37 ) % 800, 1000 + ( $n * 413 ) % 9000 );
	}

	/**
	 * A made-up address.
	 *
	 * @param int    $n     Seed.
	 * @param string $state State.
	 * @return string
	 */
	private static function address( $n, $state ) {
		return sprintf( "No. %d, Jalan Contoh %d\nTaman Contoh\n%05d %s", $n * 7 + 3, $n % 12 + 1, 10000 + $n * 2311 % 80000, $state );
	}

	/**
	 * The sample records of a template: [type, person index, validity (offset, or pending /
	 * suspended), values, staff people (company records)].
	 *
	 * @param string $template Template key.
	 * @return array<int,array<string,mixed>>
	 */
	private static function plan( $template ) {
		$y = (int) current_time( 'Y' );
		$r = static function ( $type, $person, $until, $values = array(), $staff = array() ) {
			return compact( 'type', 'person', 'until', 'values', 'staff' );
		};
		switch ( $template ) {
			case 'professional':
				$cert = static function ( $no, $year, $ceu, $fees = '' ) {
					return array(
						'certification_no'    => sprintf( 'CPP-%d-%04d', $year, $no ),
						'certification_start' => $year . '-03-01',
						'ceu_points'          => (string) $ceu,
						'outstanding_fees'    => $fees,
					);
				};
				return array(
					$r( 'ordinary', 0, '+8 months', $cert( 101, $y - 2, 28 ) ),
					$r( 'ordinary', 1, '+12 days', $cert( 145, $y - 3, 12, '350.00' ) ),
					$r( 'ordinary', 2, '+25 days', $cert( 77, $y - 4, 31 ) ),
					$r( 'ordinary', 3, '+3 days', array( 'outstanding_fees' => '350.00', 'ceu_points' => '6' ) ),
					$r( 'ordinary', 4, '-20 days', $cert( 33, $y - 5, 9, '700.00' ) ),
					$r( 'ordinary', 5, '-4 months', array( 'outstanding_fees' => '350.00', 'ceu_points' => '0' ) ),
					$r( 'ordinary', 6, '+10 months', $cert( 210, $y - 1, 15 ) ),
					$r( 'ordinary', 7, 'suspended', array( 'outstanding_fees' => '1050.00' ) ),
					$r( 'ordinary', 8, 'pending', array( 'outstanding_fees' => '350.00' ) ),
					$r( 'fellow', 10, '+2 years', $cert( 4, $y - 16, 96 ) ),
					$r( 'fellow', 11, '+28 days', $cert( 11, $y - 14, 120 ) ),
					$r( 'student', 12, '+1 month', array( 'ceu_points' => '2' ) ),
					$r( 'student', 13, '+1 month', array( 'outstanding_fees' => '50.00' ) ),
					$r( 'corporate', -1, '+5 months', array( 'outstanding_fees' => '1200.00' ), array( 17, 18, 19 ) ),
					$r( 'corporate', -2, '-10 days', array( 'outstanding_fees' => '1200.00' ), array( 20 ) ),
				);
			case 'ngo':
				$jobs = array( 'Guru', 'Jururawat', 'Akauntan', 'Peniaga', 'Jurutera', 'Pesara', 'Pegawai kerajaan', 'Pelajar' );
				$plan = array();
				foreach ( array( 0, 1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 13, 21 ) as $i => $p ) {
					$type   = 10 === $p || 11 === $p || 21 === $p ? 'life' : ( 13 === $p || 9 === $p ? 'associate' : 'ordinary' );
					$until  = array( '+7 months', '+14 days', '+3 months', '-15 days', '+11 months', 'pending', '+26 days', '-3 months', 'suspended', '+6 months' );
					$plan[] = $r(
						$type,
						$p,
						'life' === $type ? 'none' : $until[ $i % count( $until ) ],
						array(
							'occupation'       => $jobs[ $i % count( $jobs ) ],
							'volunteer'        => $i % 3 ? '1' : '',
							'interests'        => self::option_at( 'ngo', 'interests', $i ),
							'outstanding_fees' => 0 === $i % 4 ? '60.00' : '',
							'newsletter'       => $i % 2 ? '1' : '',
						)
					);
				}
				return $plan;
			case 'club':
				$plan  = array();
				$adult = array( 0, 1, 2, 3, 4, 5, 6, 7, 8, 18, 19 );
				foreach ( $adult as $i => $p ) {
					$plan[] = $r( 2 === $i || 6 === $i ? 'family' : 'adult', $p, array( '+1 month', '+20 days', '-2 months', 'pending', '+1 month', '+1 month', '-25 days', 'suspended' )[ $i % 8 ], array( 'outstanding_fees' => 2 === $i % 5 ? '120.00' : '' ) );
				}
				$plan[] = $r( 'junior', 15, '+1 month' );
				$plan[] = $r( 'junior', 16, '+1 month', array( 'outstanding_fees' => '40.00' ) );
				return $plan;
			case 'alumni':
				$programmes = array( 'Ijazah Sarjana Muda Kejuruteraan', 'Bachelor of Accounting', 'Ijazah Sarjana Muda Sains Komputer', 'Bachelor of Medicine', 'Master of Business Administration', 'Diploma Pengurusan' );
				$employers  = array( 'Contoh Engineering Sdn. Bhd.', 'Hospital Contoh', 'Kementerian Contoh', 'Teratai Consulting', 'Bank Contoh Berhad', 'Universiti Contoh' );
				$plan       = array();
				foreach ( array( 0, 1, 2, 3, 4, 5, 6, 8, 9, 10, 11, 12, 13, 14 ) as $i => $p ) {
					$life   = 10 === $p || 11 === $p || 5 === $p;
					$plan[] = $r(
						$life ? 'life' : 'ordinary',
						$p,
						$life ? 'none' : array( '+9 months', '+18 days', '-1 month', '+4 months', 'pending', '+29 days', '-6 months' )[ $i % 7 ],
						array(
							'graduation_year' => (string) min( $y - 1, (int) substr( self::birth_date( self::people()[ $p ][1] ), 0, 4 ) + 23 ),
							'programme'       => $programmes[ $i % count( $programmes ) ],
							'employer'        => $employers[ $i % count( $employers ) ],
							'job_title'       => array( 'Pengurus', 'Engineer', 'Pensyarah', 'Doktor', 'Analyst', 'Pengarah' )[ $i % 6 ],
							'newsletter'      => $i % 3 ? '1' : '',
						)
					);
				}
				return $plan;
			case 'trade':
				return array(
					$r( 'corporate', -1, '+5 months', array( 'company_reg_no' => '201901023456 (1324567-K)', 'industry' => self::option_at( 'trade', 'industry', 4 ), 'website' => 'https://teknologi.' . self::DOMAIN, 'outstanding_fees' => '1500.00' ), array( 17, 18, 19 ) ),
					$r( 'corporate', -2, '-10 days', array( 'company_reg_no' => '200801034567 (812345-A)', 'industry' => self::option_at( 'trade', 'industry', 1 ), 'outstanding_fees' => '1500.00' ), array( 20 ) ),
					$r( 'corporate', -3, '+19 days', array( 'company_reg_no' => '201501045678 (1123456-P)', 'industry' => self::option_at( 'trade', 'industry', 0 ) ), array( 5, 21 ) ),
					$r( 'sme', -4, '+8 months', array( 'company_reg_no' => '202101056789 (1412345-T)', 'industry' => self::option_at( 'trade', 'industry', 3 ) ), array( 4 ) ),
					$r( 'sme', -5, 'pending', array( 'company_reg_no' => '202301067890 (1512345-D)', 'industry' => self::option_at( 'trade', 'industry', 6 ), 'outstanding_fees' => '600.00' ), array( 9 ) ),
					$r( 'sme', -6, '+2 months', array( 'company_reg_no' => '201201078901 (987654-W)', 'industry' => self::option_at( 'trade', 'industry', 5 ) ), array( 8, 1 ) ),
					$r( 'associate', 2, '+6 months', array( 'job_title' => 'Perunding' ) ),
					$r( 'associate', 11, '-1 month', array( 'job_title' => 'Penasihat' ) ),
				);
		}
		return array();
	}

	/**
	 * Made-up companies, by negative person index.
	 *
	 * @param int $n 1-based company number.
	 * @return array{0:string,1:string,2:string} Name, email user part, state.
	 */
	private static function company( $n ) {
		$all = array(
			1 => array( 'Syarikat Contoh Teknologi Sdn. Bhd.', 'admin@teknologi', 'Selangor' ),
			2 => array( 'Contoh Builders Bhd.', 'office@builders', 'Johor' ),
			3 => array( 'Kilang Contoh Perkasa Sdn. Bhd.', 'hr@perkasa', 'Pulau Pinang' ),
			4 => array( 'Kedai Kopi Contoh Enterprise', 'kopi@kedai', 'Perak' ),
			5 => array( 'Contoh Servis Bersih', 'info@servis', 'W.P. Kuala Lumpur' ),
			6 => array( 'Pengangkutan Contoh Sdn. Bhd.', 'ops@angkut', 'Kedah' ),
		);
		return $all[ $n ];
	}

	/**
	 * The n-th choice of a template's choice field (wraps around).
	 *
	 * @param string $template Template key.
	 * @param string $key      Field key.
	 * @param int    $n        Index.
	 * @return string
	 */
	private static function option_at( $template, $key, $n ) {
		$tpl = Uaip_Sm_Templates::get( $template );
		foreach ( $tpl ? $tpl['fields'] : array() as $f ) {
			if ( $key === $f['key'] && array() !== $f['options'] ) {
				return (string) $f['options'][ $n % count( $f['options'] ) ];
			}
		}
		return '';
	}

	/**
	 * An email address for a sample person that no account uses yet.
	 *
	 * @param string $name Person or company name, or "user@sub" for companies.
	 * @return string
	 */
	private static function email( $name ) {
		if ( false !== strpos( $name, '@' ) ) {
			$base = $name . '.' . self::DOMAIN;
		} else {
			$slug = trim( (string) preg_replace( '/[^a-z]+/', '.', strtolower( (string) preg_replace( '/\b(binti|bin|a\/l|a\/p)\b/i', '', $name ) ) ), '.' );
			$base = $slug . '@' . self::DOMAIN;
		}
		$email = $base;
		for ( $i = 2; email_exists( $email ); $i++ ) {
			$email = str_replace( '@', '.' . $i . '@', $base );
		}
		return $email;
	}

	/**
	 * Saves one sample record and tags it.
	 *
	 * @param array<string,mixed> $values   Values.
	 * @param string              $password Password for its account.
	 * @param int                 $parent   Company record (staff login), or 0.
	 * @return int|WP_Error
	 */
	private static function add( $values, $password, $parent = 0 ) {
		$opts = array( 'password' => 'none' );
		if ( $parent ) {
			$opts['parent_id'] = $parent;
		} else {
			$no = Uaip_Sm_Types::suggest_number( (string) $values['type'] );
			if ( '' === $no ) {
				$no = 'SAMPLE-' . wp_rand( 1000, 9999 );
			}
			$values['member_no'] = $no;
		}
		$id = Uaip_Sm_Members::save( $values, 0, $opts );
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		Uaip_Sm_Members::set_meta( $id, 'sample', 1 );
		$row = Uaip_Sm_Members::get( $id );
		if ( $row && $row['user_id'] ) {
			update_user_meta( (int) $row['user_id'], self::USER_META, 1 );
			wp_set_password( $password, (int) $row['user_id'] );
			Uaip_Sm_Members::set_must_change( $id, false );
		}
		return $id;
	}

	/**
	 * Applies a template and loads its sample members into an empty register.
	 *
	 * @param string $template Template key.
	 * @return array{members:int,staff:int,files:int,password:string}|WP_Error
	 */
	public static function load( $template ) {
		if ( ! Uaip_Sm_Templates::get( $template ) ) {
			return new WP_Error( 'uaip_sm_samples', __( 'Unknown template.', 'uaip-member-register' ) );
		}
		if ( ! self::register_empty() ) {
			return new WP_Error( 'uaip_sm_samples', __( 'Sample members can only be added while there are no members. Use Settings → Start over first if you want to replace the members you have.', 'uaip-member-register' ) );
		}
		$applied = Uaip_Sm_Templates::apply( $template );
		if ( is_wp_error( $applied ) ) {
			return $applied;
		}

		$time     = time();
		$password = self::password( $time );
		$people   = self::people();
		$count    = array(
			'members' => 0,
			'staff'   => 0,
			'files'   => 0,
		);
		// Nothing is emailed while loading (welcome emails, for instance).
		add_filter( 'pre_wp_mail', '__return_false', 1 );
		$n = 0;
		foreach ( self::plan( $template ) as $rec ) {
			++$n;
			if ( $rec['person'] < 0 ) {
				list( $name, $mail, $state ) = self::company( - $rec['person'] );
				$values                      = array(
					'name'  => $name,
					'email' => self::email( $mail ),
				);
			} else {
				list( $name, $ic, $state ) = $people[ $rec['person'] ];
				$values                    = array(
					'name'            => $name,
					'email'           => self::email( $name ),
					'ic_number'       => $ic,
					'date_of_birth'   => self::birth_date( $ic ),
					'emergency_name'  => $people[ ( $rec['person'] + 5 ) % count( $people ) ][0],
					'emergency_phone' => self::phone( $n + 50 ),
				);
			}
			$values += array(
				'type'      => $rec['type'],
				'phone'     => self::phone( $n ),
				'state'     => $state,
				'address'   => self::address( $n, $state ),
				'joined_on' => self::day( '-' . ( 1 + $n % 9 ) . ' years' ),
			);
			if ( in_array( $rec['until'], array( 'pending', 'suspended' ), true ) ) {
				$values['status'] = $rec['until'];
				if ( 'suspended' === $rec['until'] ) {
					$values['valid_until'] = self::day( '+6 months' );
				}
			} elseif ( 'none' !== $rec['until'] ) {
				$values['status']      = 'active';
				$values['valid_until'] = self::day( $rec['until'] );
			} else {
				$values['status'] = 'active';
			}
			if ( ! empty( $rec['values']['outstanding_fees'] ) ) {
				$values['invoice_no'] = sprintf( 'INV-%s-%04d', current_time( 'Y' ), 100 + $n );
			}
			$values = array_merge( $values, $rec['values'] );

			$id = self::add( $values, $password );
			if ( is_wp_error( $id ) ) {
				remove_filter( 'pre_wp_mail', '__return_false', 1 );
				return $id;
			}
			++$count['members'];

			$first = 0;
			foreach ( $rec['staff'] as $s ) {
				list( $sname, $sic ) = $people[ $s ];
				$sid                 = self::add(
					array(
						'name'      => $sname,
						'email'     => self::email( $sname ),
						'ic_number' => $sic,
						'phone'     => self::phone( $n * 10 + $s ),
						'job_title' => array( 'Pengurus Sumber Manusia', 'Jurutera Kanan', 'Eksekutif', 'Pengarah Urusan' )[ $s % 4 ],
					),
					$password,
					$id
				);
				if ( ! is_wp_error( $sid ) ) {
					++$count['staff'];
					$first = $first ? $first : $sid;
				}
			}
			if ( $first ) {
				Uaip_Sm_Members::set_primary( $first );
			}
			$count['files'] += self::certificates( $id, $values );
		}
		remove_filter( 'pre_wp_mail', '__return_false', 1 );

		update_option(
			self::OPTION,
			array(
				'template' => $template,
				'time'     => $time,
			),
			false
		);
		return $count + array( 'password' => $password );
	}

	/**
	 * Certificates for an active sample record.
	 *
	 * @param int                 $id     Member.
	 * @param array<string,mixed> $values Its values.
	 * @return int Files added.
	 */
	private static function certificates( $id, $values ) {
		if ( 'active' !== $values['status'] || empty( $values['valid_until'] ) || $values['valid_until'] < current_time( 'Y-m-d' ) ) {
			return 0;
		}
		$member = Uaip_Sm_Members::get( $id );
		$added  = 0;
		$year   = current_time( 'Y' );
		$certs  = array(
			array(
				/* translators: %s: year. */
				sprintf( __( 'Certificate of Membership %s', 'uaip-member-register' ), $year ),
				array(),
				array(
					'issued_on' => $year . '-01-15',
					'kind'      => 'certificate',
				),
			),
		);
		if ( ! empty( $values['certification_no'] ) ) {
			$certs[] = array(
				__( 'Certified Practising Professional', 'uaip-member-register' ),
				array( $values['certification_no'] ),
				array(
					'cert_no'    => $values['certification_no'],
					'issued_on'  => $values['certification_start'],
					'expires_on' => gmdate( 'Y-m-d', (int) strtotime( $values['certification_start'] . ' +3 years' ) ),
				),
			);
		}
		foreach ( $certs as $cert ) {
			list( $title, $extra, $meta ) = $cert;
			$lines                        = array_merge(
				array( $title, (string) $values['name'], $member['member_no'] ),
				$extra,
				array( isset( $meta['issued_on'] ) ? (string) $meta['issued_on'] : '' )
			);
			$tmp                          = wp_tempnam( 'uaip-sm-sample' );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a temporary file for Uaip_Sm_Files::add().
			file_put_contents( $tmp, self::pdf( $lines ) );
			$file = Uaip_Sm_Files::add( $id, $tmp, sanitize_file_name( $member['member_no'] . '-' . $title ) . '.pdf', $meta + array( 'title' => $title ) );
			wp_delete_file( $tmp );
			if ( ! is_wp_error( $file ) ) {
				++$added;
			}
		}
		return $added;
	}

	/**
	 * A one-page PDF certificate (Helvetica, Latin-1 text).
	 *
	 * @param string[] $lines Title first.
	 * @return string PDF bytes.
	 */
	private static function pdf( $lines ) {
		$esc  = static function ( $s ) {
			$s = (string) $s;
			if ( function_exists( 'mb_convert_encoding' ) ) {
				$s = (string) mb_convert_encoding( $s, 'ISO-8859-1', 'UTF-8' );
			}
			return str_replace( array( '\\', '(', ')' ), array( '\\\\', '\\(', '\\)' ), $s );
		};
		$text = 'BT /F1 20 Tf 72 740 Td (' . $esc( wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) ) . ") Tj ET\n";
		$y    = 640;
		foreach ( array_values( $lines ) as $i => $line ) {
			$size  = 0 === $i ? 24 : 14;
			$text .= "BT /F1 {$size} Tf 72 {$y} Td (" . $esc( $line ) . ") Tj ET\n";
			$y    -= 0 === $i ? 56 : 28;
		}
		$text .= 'BT /F1 10 Tf 72 80 Td (' . $esc( __( 'Sample certificate made up for trying out the plugin. Not a real document.', 'uaip-member-register' ) ) . ") Tj ET\n";
		$objs  = array(
			'<< /Type /Catalog /Pages 2 0 R >>',
			'<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
			'<< /Type /Page /Parent 2 0 R /MediaBox [0 0 842 842] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>',
			'<< /Length ' . strlen( $text ) . " >>\nstream\n{$text}endstream",
			'<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
		);
		$out   = "%PDF-1.4\n";
		$offs  = array();
		foreach ( $objs as $i => $obj ) {
			$offs[] = strlen( $out );
			$out   .= ( $i + 1 ) . " 0 obj\n{$obj}\nendobj\n";
		}
		$xref = strlen( $out );
		$out .= "xref\n0 " . ( count( $objs ) + 1 ) . "\n0000000000 65535 f \n";
		foreach ( $offs as $off ) {
			$out .= sprintf( "%010d 00000 n \n", $off );
		}
		return $out . 'trailer << /Size ' . ( count( $objs ) + 1 ) . " /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF\n";
	}

	/**
	 * Deletes every sample record, its certificates and log entries, and the WordPress
	 * accounts created for samples. Fields and membership types stay.
	 *
	 * @return int Records removed.
	 */
	public static function remove() {
		global $wpdb;
		$ids = self::ids();
		foreach ( $ids as $id ) {
			$member = Uaip_Sm_Members::get( $id );
			if ( ! $member ) {
				continue;
			}
			Uaip_Sm_Members::delete( $id, false );
			$user_id = (int) $member['user_id'];
			// Only the plain member accounts this plugin made for samples; runs from an admin-post
			// handler, where wp_delete_user() is loaded.
			if ( $user_id && function_exists( 'wp_delete_user' ) && get_user_meta( $user_id, self::USER_META, true ) && get_current_user_id() !== $user_id && Uaip_Sm_Access::can_manage_account( $user_id, 'delete' ) && ! Uaip_Sm_Access::is_privileged( get_userdata( $user_id ) ) ) {
				wp_delete_user( $user_id );
			}
		}
		if ( array() !== $ids ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- our own table; one %d per id.
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE member_id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( Uaip_Sm_Install::table( 'log' ) ), $ids ) ) );
		}
		delete_option( self::OPTION );
		return count( $ids );
	}
}
