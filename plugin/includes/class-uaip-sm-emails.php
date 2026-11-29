<?php
/**
 * Member emails: editable plain-text templates with merge tags, sent with wp_mail() (so SMTP
 * plugins apply). Templates: welcome (login details), renewal reminder, expired, certificate
 * ready. Every email sent is written to the member's log.
 *
 * @package UaipMemberRegister
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Email templates and sending.
 */
final class Uaip_Sm_Emails {

	const OPTION = 'uaip_sm_emails';

	const TEMPLATES = array( 'welcome', 'reminder', 'expired', 'certificate' );

	/**
	 * Translated names of the templates.
	 *
	 * @return array<string,string>
	 */
	public static function names() {
		return array(
			'welcome'     => __( 'Welcome: login details for a new member', 'uaip-member-register' ),
			'reminder'    => __( 'Renewal reminder', 'uaip-member-register' ),
			'expired'     => __( 'Membership expired', 'uaip-member-register' ),
			'certificate' => __( 'Certificate ready', 'uaip-member-register' ),
		);
	}

	/**
	 * Default subject and body of each template (in the site language).
	 *
	 * @return array<string,array{enabled:bool,subject:string,body:string}>
	 */
	public static function defaults() {
		return array(
			'welcome'     => array(
				'enabled' => false,
				/* translators: Email subject. {site_name} is a merge tag: keep it as it is. */
				'subject' => __( '[{site_name}] Your member login', 'uaip-member-register' ),
				/* translators: Email body. Words in {braces} are merge tags: keep them as they are. */
				'body'    => __( "Dear {name},\n\nYou can now log in to the member portal of {site_name}:\n{portal_url}\n\nMembership ID: {member_no}\n{password_hint}\n", 'uaip-member-register' ),
			),
			'reminder'    => array(
				'enabled' => true,
				/* translators: Email subject. Words in {braces} are merge tags: keep them as they are. */
				'subject' => __( '[{site_name}] Your membership expires on {valid_until}', 'uaip-member-register' ),
				/* translators: Email body. Words in {braces} are merge tags: keep them as they are. */
				'body'    => __( "Dear {name},\n\nYour membership ({member_no}) is valid until {valid_until}. Please renew it before then.\n\nYou can check your membership in the member portal:\n{portal_url}\n", 'uaip-member-register' ),
			),
			'expired'     => array(
				'enabled' => true,
				/* translators: Email subject. {site_name} is a merge tag: keep it as it is. */
				'subject' => __( '[{site_name}] Your membership has expired', 'uaip-member-register' ),
				/* translators: Email body. Words in {braces} are merge tags: keep them as they are. */
				'body'    => __( "Dear {name},\n\nYour membership ({member_no}) expired on {valid_until}. Please contact us to renew it.\n\n{portal_url}\n", 'uaip-member-register' ),
			),
			'certificate' => array(
				'enabled' => true,
				/* translators: Email subject. {site_name} is a merge tag: keep it as it is. */
				'subject' => __( '[{site_name}] Your certificate is ready', 'uaip-member-register' ),
				/* translators: Email body. Words in {braces} are merge tags: keep them as they are. */
				'body'    => __( "Dear {name},\n\nA new certificate has been added to your membership. You can download it from the member portal:\n{portal_url}\n", 'uaip-member-register' ),
			),
		);
	}

	/**
	 * All templates plus the reminder days.
	 *
	 * @return array<string,mixed>
	 */
	public static function all() {
		$saved = get_option( self::OPTION, array() );
		$saved = is_array( $saved ) ? $saved : array();
		$out   = array();
		foreach ( self::defaults() as $key => $def ) {
			$t           = isset( $saved[ $key ] ) && is_array( $saved[ $key ] ) ? $saved[ $key ] : array();
			$out[ $key ] = array(
				'enabled' => array_key_exists( 'enabled', $t ) ? (bool) $t['enabled'] : $def['enabled'],
				'subject' => isset( $t['subject'] ) && '' !== trim( (string) $t['subject'] ) ? (string) $t['subject'] : $def['subject'],
				'body'    => isset( $t['body'] ) && '' !== trim( (string) $t['body'] ) ? (string) $t['body'] : $def['body'],
			);
		}
		$out['reminder_days'] = self::clean_days( isset( $saved['reminder_days'] ) ? $saved['reminder_days'] : '30,7,0' );
		return $out;
	}

	/**
	 * Reminder days: whole days before expiry (0 = on the day), at most five, largest first.
	 *
	 * @param mixed $raw "30,7,0" or a list.
	 * @return int[]
	 */
	public static function clean_days( $raw ) {
		$list = is_array( $raw ) ? $raw : preg_split( '/[\s,;]+/', (string) $raw );
		$days = array();
		foreach ( (array) $list as $d ) {
			if ( is_numeric( $d ) && (int) $d >= 0 && (int) $d <= 365 ) {
				$days[] = (int) $d;
			}
		}
		$days = array_values( array_unique( $days ) );
		rsort( $days );
		return array_slice( $days, 0, 5 );
	}

	/**
	 * Saves templates from the Emails screen. A subject or body equal to the default is
	 * stored empty, so it follows the site language. Values not submitted are kept.
	 *
	 * @param array<string,mixed> $raw Submitted values.
	 */
	public static function save( $raw ) {
		$defaults = self::defaults();
		$current  = self::all();
		$stored   = get_option( self::OPTION, array() );
		$stored   = is_array( $stored ) ? $stored : array();
		$out      = array();
		foreach ( self::TEMPLATES as $key ) {
			// Anything not submitted keeps its current value.
			$t   = isset( $raw[ $key ] ) && is_array( $raw[ $key ] ) ? $raw[ $key ] : array();
			$old = isset( $stored[ $key ] ) && is_array( $stored[ $key ] ) ? $stored[ $key ] : array();
			if ( array_key_exists( 'subject', $t ) ) {
				$subject = trim( sanitize_text_field( (string) $t['subject'] ) );
				$subject = $subject === $defaults[ $key ]['subject'] ? '' : substr( $subject, 0, 200 );
			} else {
				$subject = isset( $old['subject'] ) ? (string) $old['subject'] : '';
			}
			if ( array_key_exists( 'body', $t ) ) {
				$body = trim( sanitize_textarea_field( (string) $t['body'] ) );
				$body = $body === trim( $defaults[ $key ]['body'] ) ? '' : substr( $body, 0, 5000 );
			} else {
				$body = isset( $old['body'] ) ? (string) $old['body'] : '';
			}
			$out[ $key ] = array(
				'enabled' => array_key_exists( 'enabled', $t ) ? ! empty( $t['enabled'] ) : $current[ $key ]['enabled'],
				'subject' => $subject,
				'body'    => $body,
			);
		}
		$out['reminder_days'] = implode( ',', array_key_exists( 'reminder_days', $raw ) ? self::clean_days( $raw['reminder_days'] ) : $current['reminder_days'] );
		update_option( self::OPTION, $out, false );
	}

	/**
	 * Merge tags offered on the Emails screen: tag => what it is.
	 *
	 * @return array<string,string>
	 */
	public static function tag_help() {
		$tags = array(
			'{name}'          => __( 'Name', 'uaip-member-register' ),
			'{member_no}'     => Uaip_Sm_Fields::label( Uaip_Sm_Fields::get( 'member_no' ) ),
			'{type}'          => Uaip_Sm_Fields::label( Uaip_Sm_Fields::get( 'type' ) ),
			'{status}'        => Uaip_Sm_Fields::label( Uaip_Sm_Fields::get( 'status' ) ),
			'{valid_until}'   => Uaip_Sm_Fields::label( Uaip_Sm_Fields::get( 'valid_until' ) ),
			'{days_left}'     => __( 'Days until expiry', 'uaip-member-register' ),
			'{portal_url}'    => __( 'Member portal address', 'uaip-member-register' ),
			'{site_name}'     => __( 'Site name', 'uaip-member-register' ),
			'{company_name}'  => __( 'Company name (staff logins)', 'uaip-member-register' ),
			'{password_hint}' => __( 'How to log in the first time (welcome email)', 'uaip-member-register' ),
		);
		foreach ( Uaip_Sm_Fields::value_fields() as $field ) {
			if ( empty( $field['sensitive'] ) && ! isset( $tags[ '{' . $field['key'] . '}' ] ) && ! in_array( $field['key'], array( 'name', 'email' ), true ) ) {
				$tags[ '{' . $field['key'] . '}' ] = Uaip_Sm_Fields::label( $field );
			}
		}
		return $tags;
	}

	/**
	 * Merge tag values for a member. Sensitive fields are never offered.
	 *
	 * @param array<string,mixed> $member Member.
	 * @return array<string,string>
	 */
	public static function tags( $member ) {
		$company = $member['parent_id'] ? Uaip_Sm_Members::parent_of( $member ) : null;
		$holder  = $company ? $company : $member;
		$until   = (string) $holder['valid_until'];
		$labels  = Uaip_Sm_Fields::status_labels();
		$status  = Uaip_Sm_Members::status( $member );
		$portal  = Uaip_Sm_Settings::portal_url();
		$tags    = array(
			'{name}'          => Uaip_Sm_Members::value( $member, 'name' ),
			'{member_no}'     => (string) $member['member_no'],
			'{type}'          => Uaip_Sm_Types::label( (string) $holder['type'] ),
			'{status}'        => isset( $labels[ $status ] ) ? $labels[ $status ] : $status,
			'{valid_until}'   => '' !== $until ? Uaip_Sm_Fields::display( Uaip_Sm_Fields::get( 'valid_until' ), $until ) : __( 'no expiry', 'uaip-member-register' ),
			'{days_left}'     => '' !== $until ? (string) max( 0, (int) round( ( strtotime( $until ) - strtotime( current_time( 'Y-m-d' ) ) ) / DAY_IN_SECONDS ) ) : '',
			'{portal_url}'    => '' !== $portal ? $portal : home_url( '/' ),
			'{site_name}'     => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
			'{company_name}'  => $company ? Uaip_Sm_Members::value( $company, 'name' ) : '',
			'{password_hint}' => self::password_hint( $member ),
		);
		foreach ( Uaip_Sm_Fields::value_fields() as $field ) {
			$tag = '{' . $field['key'] . '}';
			if ( ! empty( $field['sensitive'] ) || isset( $tags[ $tag ] ) ) {
				continue;
			}
			// Same rules as the portal: fields hidden from members stay empty, and a staff login
			// only gets the company's primary-contact fields (fees, invoice) if it is the contact.
			if ( 'admin' === $field['visibility'] || ( $company && 'company_primary' === $field['scope'] && empty( $member['is_primary'] ) ) ) {
				$tags[ $tag ] = '';
				continue;
			}
			$source       = ( $company && 'person' !== $field['scope'] ) ? $company : $member;
			$tags[ $tag ] = Uaip_Sm_Fields::display( $field, Uaip_Sm_Members::value( $source, $field['key'] ) );
		}
		return $tags;
	}

	/**
	 * How a new member logs in the first time.
	 *
	 * @param array<string,mixed> $member Member.
	 * @return string
	 */
	private static function password_hint( $member ) {
		if ( $member['must_change_password'] ) {
			$field = Uaip_Sm_Fields::get( Uaip_Sm_Members::initial_password_field() );
			return sprintf(
				/* translators: %s: field label, e.g. IC number. */
				__( 'First password: your %s, letters and digits only (no dashes or spaces). You will be asked to choose your own password when you first log in.', 'uaip-member-register' ),
				$field ? Uaip_Sm_Fields::label( $field ) : __( 'identity number', 'uaip-member-register' )
			);
		}
		return __( 'If you have not set a password yet, use "Forgot your password?" on the login page.', 'uaip-member-register' );
	}

	/**
	 * Fills in a template.
	 *
	 * @param string                $template Template key.
	 * @param array<string,string>  $tags     Merge tag values.
	 * @return array{subject:string,body:string}
	 */
	public static function render( $template, $tags ) {
		$t = self::all()[ $template ];
		return array(
			'subject' => wp_strip_all_tags( strtr( $t['subject'], $tags ) ),
			'body'    => wp_strip_all_tags( strtr( $t['body'], $tags ) ),
		);
	}

	/**
	 * Who gets emails about a record: the member; for a company, the company's email and the
	 * primary contact's.
	 *
	 * @param array<string,mixed> $member Member.
	 * @return string[]
	 */
	public static function recipients( $member ) {
		$to = array( Uaip_Sm_Members::value( $member, 'email' ) );
		if ( 'company' === Uaip_Sm_Members::role_of( $member ) ) {
			foreach ( Uaip_Sm_Members::staff_of( (int) $member['id'] ) as $staff ) {
				if ( $staff['is_primary'] ) {
					$to[] = Uaip_Sm_Members::value( $staff, 'email' );
				}
			}
		}
		return array_values( array_unique( array_filter( $to, 'is_email' ) ) );
	}

	/**
	 * Sends a template to a member (when the template is switched on).
	 *
	 * @param string              $template Template key.
	 * @param array<string,mixed> $member   Member.
	 * @param bool                $force    Send even when the template is switched off (an
	 *                                      admin asked for this email explicitly).
	 * @return bool Whether an email went out.
	 */
	public static function send( $template, $member, $force = false ) {
		$all = self::all();
		if ( ! isset( $all[ $template ] ) || ( ! $force && ! $all[ $template ]['enabled'] ) ) {
			return false;
		}
		// Sample members have made-up addresses; nothing is ever sent to them.
		if ( Uaip_Sm_Samples::is_sample( $member ) ) {
			return false;
		}
		$to = self::recipients( $member );
		if ( array() === $to ) {
			return false;
		}
		$mail = self::render( $template, self::tags( $member ) );
		$sent = wp_mail( $to, $mail['subject'], $mail['body'] );
		if ( $sent ) {
			Uaip_Sm_Log::add( 'email_sent', (int) $member['id'], array( 'template' => $template ) );
		}
		return $sent;
	}

	/**
	 * Sends a template filled with example values to an address (the "send me a test" button).
	 *
	 * @param string $template Template key.
	 * @param string $to       Address.
	 * @return bool
	 */
	public static function send_test( $template, $to ) {
		$tags = array(
			'{name}'          => __( 'Siti Contoh', 'uaip-member-register' ),
			'{member_no}'     => 'ABC-2026-0001',
			'{type}'          => Uaip_Sm_Types::label( (string) current( Uaip_Sm_Types::keys() ) ),
			'{status}'        => Uaip_Sm_Fields::status_labels()['active'],
			'{valid_until}'   => Uaip_Sm_Fields::display( Uaip_Sm_Fields::get( 'valid_until' ), gmdate( 'Y-m-d', strtotime( '+30 days' ) ) ),
			'{days_left}'     => '30',
			'{portal_url}'    => '' !== Uaip_Sm_Settings::portal_url() ? Uaip_Sm_Settings::portal_url() : home_url( '/' ),
			'{site_name}'     => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
			'{company_name}'  => '',
			'{password_hint}' => self::password_hint( array( 'must_change_password' => '' !== Uaip_Sm_Members::initial_password_field() ) ),
		);
		$mail = self::render( $template, $tags );
		/* translators: %s: email subject. */
		return wp_mail( $to, sprintf( __( '[Test] %s', 'uaip-member-register' ), $mail['subject'] ), $mail['body'] );
	}
}
