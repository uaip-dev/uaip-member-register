<?php
/**
 * The daily check (WP-Cron, early morning site time): moves expired members to the
 * "expired" role when that setting is used, sends renewal reminders and "expired" emails.
 *
 * Each reminder is sent once per expiry date: renewing (a new valid-until date) starts the
 * reminders again. When the check misses days, only the nearest reminder is sent, never a
 * backlog; "expired" emails go out for memberships that ended in the last 7 days only, so
 * switching emails on does not write to everyone who lapsed years ago.
 *
 * @package UaipMemberRegister
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Daily expiry check.
 */
final class Uaip_Sm_Cron {

	const HOOK = 'uaip_sm_daily';

	const LAST_RUN_OPTION = 'uaip_sm_cron_last';

	/** How far back an expiry still gets the "expired" email. */
	const EXPIRED_WINDOW_DAYS = 7;

	/**
	 * Registers hooks.
	 */
	public static function register_hooks() {
		add_action( self::HOOK, array( __CLASS__, 'run' ) );
		add_action( 'init', array( __CLASS__, 'schedule' ) );
	}

	/**
	 * Schedules the daily check at 06:00 site time if it is not scheduled.
	 */
	public static function schedule() {
		if ( wp_next_scheduled( self::HOOK ) ) {
			return;
		}
		$next = new DateTime( 'tomorrow 06:00', wp_timezone() );
		wp_schedule_event( $next->getTimestamp(), 'daily', self::HOOK );
	}

	/**
	 * Removes the schedule (deactivation, uninstall); on every site after a network
	 * deactivation.
	 *
	 * @param bool $network_wide Deactivated for the whole network.
	 */
	public static function unschedule( $network_wide = false ) {
		if ( is_multisite() && $network_wide ) {
			foreach ( get_sites(
				array(
					'fields' => 'ids',
					'number' => 0,
				)
			) as $site_id ) {
				switch_to_blog( (int) $site_id );
				wp_clear_scheduled_hook( self::HOOK );
				restore_current_blog();
			}
			return;
		}
		wp_clear_scheduled_hook( self::HOOK );
	}

	/**
	 * Runs the check.
	 *
	 * @return array{roles:int,reminders:int,expired:int}
	 */
	public static function run() {
		$counts = array(
			'roles'     => self::sync_expired_roles(),
			'reminders' => self::send_reminders(),
			'expired'   => self::send_expired(),
		);
		update_option(
			self::LAST_RUN_OPTION,
			array(
				'time'   => time(),
				'counts' => $counts,
			),
			false
		);
		return $counts;
	}

	/**
	 * Today in the site's timezone.
	 *
	 * @return string Y-m-d
	 */
	private static function today() {
		return current_time( 'Y-m-d' );
	}

	/**
	 * Ids of membership records (not staff) by a SQL condition on valid_until.
	 *
	 * @param string $from First date (Y-m-d).
	 * @param string $to   Last date (Y-m-d).
	 * @return int[]
	 */
	private static function ending_between( $from, $to ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- live list from our own table.
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM %i WHERE parent_id IS NULL AND status = 'active' AND valid_until BETWEEN %s AND %s", Uaip_Sm_Install::table( 'members' ), $from, $to ) );
		return array_map( 'intval', (array) $ids );
	}

	/**
	 * Members whose membership ended move to the expired role (and their staff).
	 *
	 * @return int Records checked.
	 */
	private static function sync_expired_roles() {
		if ( '' === (string) Uaip_Sm_Settings::get( 'expired_role' ) ) {
			return 0;
		}
		$n = 0;
		foreach ( self::ending_between( '1000-01-01', gmdate( 'Y-m-d', strtotime( self::today() . ' -1 day' ) ) ) as $id ) {
			$member = Uaip_Sm_Members::get( $id );
			Uaip_Sm_Members::sync_role( $member );
			foreach ( Uaip_Sm_Members::staff_of( $id ) as $staff ) {
				Uaip_Sm_Members::sync_role( $staff );
			}
			++$n;
		}
		return $n;
	}

	/**
	 * Renewal reminders.
	 *
	 * @return int Emails sent.
	 */
	private static function send_reminders() {
		$days = Uaip_Sm_Emails::all()['reminder_days'];
		if ( array() === $days || ! Uaip_Sm_Emails::all()['reminder']['enabled'] ) {
			return 0;
		}
		$today = self::today();
		$sent  = 0;
		foreach ( self::ending_between( $today, gmdate( 'Y-m-d', strtotime( $today . ' +' . max( $days ) . ' days' ) ) ) as $id ) {
			$member = Uaip_Sm_Members::get( $id );
			$left   = (int) round( ( strtotime( $member['valid_until'] ) - strtotime( $today ) ) / DAY_IN_SECONDS );
			// The nearest reminder that is due: the smallest number of days not below $left.
			$due = null;
			foreach ( $days as $d ) {
				if ( $left <= $d ) {
					$due = $d;
				}
			}
			if ( null === $due ) {
				continue;
			}
			$sent += self::once( $member, 'r' . $due . ':' . $member['valid_until'], 'reminder' ) ? 1 : 0;
		}
		return $sent;
	}

	/**
	 * "Your membership has expired" emails for memberships that ended recently.
	 *
	 * @return int Emails sent.
	 */
	private static function send_expired() {
		if ( ! Uaip_Sm_Emails::all()['expired']['enabled'] ) {
			return 0;
		}
		$today = self::today();
		$sent  = 0;
		$from  = gmdate( 'Y-m-d', strtotime( $today . ' -' . self::EXPIRED_WINDOW_DAYS . ' days' ) );
		$to    = gmdate( 'Y-m-d', strtotime( $today . ' -1 day' ) );
		foreach ( self::ending_between( $from, $to ) as $id ) {
			$member = Uaip_Sm_Members::get( $id );
			$sent  += self::once( $member, 'x:' . $member['valid_until'], 'expired' ) ? 1 : 0;
		}
		return $sent;
	}

	/**
	 * Sends a template unless it was already sent with this marker.
	 *
	 * @param array<string,mixed> $member   Member.
	 * @param string              $marker   What was sent, e.g. r30:2027-12-31.
	 * @param string              $template Template.
	 * @return bool Whether an email went out.
	 */
	private static function once( $member, $marker, $template ) {
		$done = Uaip_Sm_Members::get_meta( (int) $member['id'], 'sent' );
		$done = is_array( $done ) ? $done : array();
		if ( in_array( $marker, $done, true ) ) {
			return false;
		}
		// Mark first, so a failing mail server never causes a flood of retries.
		$done[] = $marker;
		Uaip_Sm_Members::set_meta( (int) $member['id'], 'sent', array_slice( $done, -20 ) );
		return Uaip_Sm_Emails::send( $template, $member );
	}
}
