<?php
/**
 * Starting templates: the fields and membership types that a kind of organisation usually
 * needs. Applying a template only adds what is missing; nothing is removed or changed.
 *
 * @package UaipMemberRegister
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Organisation templates.
 */
final class Uaip_Sm_Templates {

	/**
	 * Template keys, in display order.
	 */
	const KEYS = array( 'professional', 'ngo', 'club', 'alumni', 'trade' );

	/**
	 * Malaysian states and federal territories, for "State" choice fields.
	 *
	 * @return string[]
	 */
	public static function states() {
		return array( 'Johor', 'Kedah', 'Kelantan', 'Melaka', 'Negeri Sembilan', 'Pahang', 'Perak', 'Perlis', 'Pulau Pinang', 'Sabah', 'Sarawak', 'Selangor', 'Terengganu', 'W.P. Kuala Lumpur', 'W.P. Labuan', 'W.P. Putrajaya' );
	}

	/**
	 * A field definition with the usual defaults.
	 *
	 * @param string              $key   Key.
	 * @param string              $label Label.
	 * @param string              $type  Field type.
	 * @param array<string,mixed> $extra Overrides.
	 * @return array<string,mixed>
	 */
	private static function field( $key, $label, $type, $extra = array() ) {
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
	}

	/**
	 * A membership type.
	 *
	 * @param string $key      Key.
	 * @param string $label    Label.
	 * @param string $validity Validity (see Uaip_Sm_Types::VALIDITY).
	 * @param string $pattern  Membership ID pattern.
	 * @param bool   $company  Company with staff logins.
	 * @return array<string,mixed>
	 */
	private static function type( $key, $label, $validity, $pattern, $company = false ) {
		return array(
			'key'      => $key,
			'label'    => $label,
			'validity' => $validity,
			'pattern'  => $pattern,
			'company'  => $company,
		);
	}

	/**
	 * Fields several templates share.
	 *
	 * @param string $key Shared field key.
	 * @return array<string,mixed>
	 */
	private static function common( $key ) {
		switch ( $key ) {
			case 'ic_number':
				return self::field(
					'ic_number',
					__( 'IC number', 'uaip-member-register' ),
					'id_number',
					array(
						'unique'     => true,
						'sensitive'  => true,
						'searchable' => true,
						'format'     => 'mykad',
					)
				);
			case 'phone':
				return self::field( 'phone', __( 'Phone number', 'uaip-member-register' ), 'phone', array( 'visibility' => 'member_edit' ) );
			case 'address':
				return self::field( 'address', __( 'Mailing address', 'uaip-member-register' ), 'textarea', array( 'visibility' => 'member_edit' ) );
			case 'state':
				return self::field(
					'state',
					__( 'State', 'uaip-member-register' ),
					'select',
					array(
						'visibility' => 'member_edit',
						'list'       => true,
						'options'    => self::states(),
					)
				);
			case 'outstanding_fees':
				return self::field(
					'outstanding_fees',
					__( 'Outstanding fees', 'uaip-member-register' ),
					'money',
					array(
						'list'  => true,
						'scope' => 'company_primary',
					)
				);
			case 'invoice_no':
				return self::field(
					'invoice_no',
					__( 'Invoice number', 'uaip-member-register' ),
					'text',
					array(
						'searchable' => true,
						'scope'      => 'company_primary',
					)
				);
			case 'newsletter':
				return self::field( 'newsletter', __( 'Receives the newsletter', 'uaip-member-register' ), 'checkbox', array( 'visibility' => 'member_edit' ) );
			case 'employer':
				return self::field(
					'employer',
					__( 'Employer', 'uaip-member-register' ),
					'text',
					array(
						'visibility' => 'member_edit',
						'searchable' => true,
					)
				);
		}
		return array();
	}

	/**
	 * All templates.
	 *
	 * @return array<string,array{label:string,description:string,fields:array<int,array<string,mixed>>,types:array<int,array<string,mixed>>}>
	 */
	public static function all() {
		$c = array( __CLASS__, 'common' );
		return array(
			'professional' => array(
				'label'       => __( 'Professional body', 'uaip-member-register' ),
				'description' => __( 'Members with certifications and CEU points, fees and invoices; Ordinary, Fellow, Student and Corporate members with staff logins.', 'uaip-member-register' ),
				'fields'      => Uaip_Sm_Fields::preset_professional(),
				'types'       => array(
					self::type( 'ordinary', __( 'Ordinary Member', 'uaip-member-register' ), '12', 'M-{####}' ),
					self::type( 'fellow', __( 'Fellow', 'uaip-member-register' ), '36', 'F-{###}' ),
					self::type( 'student', __( 'Student', 'uaip-member-register' ), 'calendar', 'S-{###}' ),
					self::type( 'corporate', __( 'Corporate', 'uaip-member-register' ), '12', 'C-{###}', true ),
				),
			),
			'ngo'          => array(
				'label'       => __( 'Association / NGO', 'uaip-member-register' ),
				'description' => __( 'Members with IC number, address, state and occupation, volunteers and their interests, fees; Ordinary, Life and Associate members.', 'uaip-member-register' ),
				'fields'      => array(
					call_user_func( $c, 'ic_number' ),
					call_user_func( $c, 'phone' ),
					call_user_func( $c, 'address' ),
					call_user_func( $c, 'state' ),
					self::field( 'occupation', __( 'Occupation', 'uaip-member-register' ), 'text', array( 'visibility' => 'member_edit' ) ),
					self::field( 'volunteer', __( 'Willing to volunteer', 'uaip-member-register' ), 'checkbox', array( 'visibility' => 'member_edit' ) ),
					self::field(
						'interests',
						__( 'Areas of interest', 'uaip-member-register' ),
						'select',
						array(
							'visibility' => 'member_edit',
							'options'    => array(
								__( 'Education', 'uaip-member-register' ),
								__( 'Health', 'uaip-member-register' ),
								__( 'Environment', 'uaip-member-register' ),
								__( 'Community welfare', 'uaip-member-register' ),
								__( 'Youth', 'uaip-member-register' ),
								__( 'Fundraising', 'uaip-member-register' ),
							),
						)
					),
					call_user_func( $c, 'outstanding_fees' ),
					call_user_func( $c, 'newsletter' ),
				),
				'types'       => array(
					self::type( 'ordinary', __( 'Ordinary Member', 'uaip-member-register' ), '12', 'A-{####}' ),
					self::type( 'life', __( 'Life Member', 'uaip-member-register' ), '0', 'L-{###}' ),
					self::type( 'associate', __( 'Associate Member', 'uaip-member-register' ), '12', 'B-{###}' ),
				),
			),
			'club'         => array(
				'label'       => __( 'Club / society', 'uaip-member-register' ),
				'description' => __( 'Members with date of birth, phone and an emergency contact, fees; Adult, Junior and Family members, renewed until 31 December.', 'uaip-member-register' ),
				'fields'      => array(
					call_user_func( $c, 'ic_number' ),
					call_user_func( $c, 'phone' ),
					self::field( 'date_of_birth', __( 'Date of birth', 'uaip-member-register' ), 'date' ),
					call_user_func( $c, 'address' ),
					self::field( 'emergency_name', __( 'Emergency contact', 'uaip-member-register' ), 'text', array( 'visibility' => 'member_edit' ) ),
					self::field( 'emergency_phone', __( 'Emergency contact phone', 'uaip-member-register' ), 'phone', array( 'visibility' => 'member_edit' ) ),
					call_user_func( $c, 'outstanding_fees' ),
				),
				'types'       => array(
					self::type( 'adult', __( 'Adult', 'uaip-member-register' ), 'calendar', 'K-{####}' ),
					self::type( 'junior', __( 'Junior', 'uaip-member-register' ), 'calendar', 'J-{###}' ),
					self::type( 'family', __( 'Family', 'uaip-member-register' ), 'calendar', 'KF-{###}' ),
				),
			),
			'alumni'       => array(
				'label'       => __( 'Alumni association', 'uaip-member-register' ),
				'description' => __( 'Members with graduation year, programme, employer and job title; Ordinary and Life members.', 'uaip-member-register' ),
				'fields'      => array(
					call_user_func( $c, 'phone' ),
					self::field(
						'graduation_year',
						__( 'Graduation year', 'uaip-member-register' ),
						'number',
						array(
							'list'       => true,
							'searchable' => true,
						)
					),
					self::field( 'programme', __( 'Programme', 'uaip-member-register' ), 'text', array( 'searchable' => true ) ),
					call_user_func( $c, 'employer' ),
					self::field( 'job_title', __( 'Job title', 'uaip-member-register' ), 'text', array( 'visibility' => 'member_edit' ) ),
					call_user_func( $c, 'state' ),
					call_user_func( $c, 'newsletter' ),
				),
				'types'       => array(
					self::type( 'ordinary', __( 'Ordinary Member', 'uaip-member-register' ), '12', 'AL-{####}' ),
					self::type( 'life', __( 'Life Member', 'uaip-member-register' ), '0', 'ALS-{###}' ),
				),
			),
			'trade'        => array(
				'label'       => __( 'Trade / business association', 'uaip-member-register' ),
				'description' => __( 'Member companies with registration number, industry and website, staff logins for each company, fees and invoices; Corporate, SME and Associate members.', 'uaip-member-register' ),
				'fields'      => array(
					self::field(
						'company_reg_no',
						__( 'Company registration number', 'uaip-member-register' ),
						'text',
						array(
							'unique'     => true,
							'searchable' => true,
							'scope'      => 'company',
							'help'       => __( 'SSM number, e.g. 202001012345 (1234567-A).', 'uaip-member-register' ),
						)
					),
					self::field(
						'industry',
						__( 'Industry', 'uaip-member-register' ),
						'select',
						array(
							'list'    => true,
							'scope'   => 'company',
							'options' => array(
								__( 'Manufacturing', 'uaip-member-register' ),
								__( 'Construction', 'uaip-member-register' ),
								__( 'Retail and trade', 'uaip-member-register' ),
								__( 'Food and beverage', 'uaip-member-register' ),
								__( 'Information technology', 'uaip-member-register' ),
								__( 'Logistics', 'uaip-member-register' ),
								__( 'Services', 'uaip-member-register' ),
							),
						)
					),
					self::field( 'website', __( 'Company website', 'uaip-member-register' ), 'url', array( 'scope' => 'company' ) ),
					array_merge( call_user_func( $c, 'address' ), array( 'scope' => 'company' ) ),
					call_user_func( $c, 'state' ),
					call_user_func( $c, 'phone' ),
					self::field( 'job_title', __( 'Job title', 'uaip-member-register' ), 'text', array( 'visibility' => 'member_edit' ) ),
					call_user_func( $c, 'invoice_no' ),
					call_user_func( $c, 'outstanding_fees' ),
				),
				'types'       => array(
					self::type( 'corporate', __( 'Corporate', 'uaip-member-register' ), '12', 'C-{###}', true ),
					self::type( 'sme', __( 'SME', 'uaip-member-register' ), '12', 'SME-{###}', true ),
					self::type( 'associate', __( 'Associate Member', 'uaip-member-register' ), '12', 'B-{###}' ),
				),
			),
		);
	}

	/**
	 * One template, or null.
	 *
	 * @param string $key Template key.
	 * @return array<string,mixed>|null
	 */
	public static function get( $key ) {
		$all = self::all();
		return isset( $all[ $key ] ) ? $all[ $key ] : null;
	}

	/**
	 * Fields of a template that the site does not have yet.
	 *
	 * @param string $key Template key.
	 * @return array<int,array<string,mixed>>
	 */
	public static function missing_fields( $key ) {
		$template = self::get( $key );
		if ( ! $template ) {
			return array();
		}
		$have = wp_list_pluck( Uaip_Sm_Fields::all(), 'key' );
		return array_values(
			array_filter(
				$template['fields'],
				static function ( $f ) use ( $have ) {
					return ! in_array( $f['key'], $have, true );
				}
			)
		);
	}

	/**
	 * Whether the membership types are still the untouched default of a fresh install.
	 *
	 * @return bool
	 */
	private static function types_untouched() {
		return ! is_array( get_option( Uaip_Sm_Types::OPTION, null ) ) && array() === array_filter( Uaip_Sm_Types::counts() );
	}

	/**
	 * Adds a template's missing fields and membership types. On a fresh install the default
	 * "Member" type is replaced by the template's types.
	 *
	 * @param string $key Template key.
	 * @return array{fields:int,types:int}|WP_Error What was added.
	 */
	public static function apply( $key ) {
		$template = self::get( $key );
		if ( ! $template ) {
			return new WP_Error( 'uaip_sm_template', __( 'Unknown template.', 'uaip-member-register' ) );
		}

		// Types first: fields may be limited to some types.
		if ( self::types_untouched() ) {
			$types = array();
		} else {
			$types = Uaip_Sm_Types::all();
		}
		$have  = wp_list_pluck( $types, 'key' );
		$added = 0;
		foreach ( $template['types'] as $type ) {
			if ( ! in_array( $type['key'], $have, true ) ) {
				$types[] = $type;
				++$added;
			}
		}
		if ( $added || self::types_untouched() ) {
			$saved = Uaip_Sm_Types::save( $types );
			if ( is_wp_error( $saved ) ) {
				return $saved;
			}
		}

		// The templates are for Malaysian organisations: amounts in ringgit unless a currency
		// was already chosen.
		if ( '' === (string) Uaip_Sm_Settings::get( 'currency' ) ) {
			$settings             = (array) get_option( Uaip_Sm_Settings::OPTION, array() );
			$settings['currency'] = 'RM';
			update_option( Uaip_Sm_Settings::OPTION, $settings );
		}

		$fields = self::missing_fields( $key );
		if ( array() !== $fields ) {
			$saved = Uaip_Sm_Fields::save( array_merge( Uaip_Sm_Fields::all(), $fields ) );
			if ( is_wp_error( $saved ) ) {
				return $saved;
			}
		}
		return array(
			'fields' => count( $fields ),
			'types'  => $added,
		);
	}
}
