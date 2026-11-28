<?php
/**
 * Membership → Emails: switch emails on or off, edit their subject and text, choose the
 * reminder days, send yourself a test, and see (or start) the daily check.
 *
 * @package UaipSimpleMembership
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The Emails screen.
 */
final class Uaip_Sm_Emails_Page {

	const SLUG  = 'uaip-sm-emails';
	const NONCE = 'uaip_sm_emails';

	/**
	 * Registers hooks.
	 */
	public function register_hooks() {
		add_action( 'admin_menu', array( $this, 'add_page' ), 28 );
	}

	/**
	 * Adds the submenu page.
	 */
	public function add_page() {
		$hook = add_submenu_page(
			Uaip_Sm_Admin_Menu::SLUG,
			__( 'Member Emails', 'uaip-simple-membership' ),
			__( 'Emails', 'uaip-simple-membership' ),
			Uaip_Sm_Install::CAP_MANAGE,
			self::SLUG,
			array( $this, 'render' )
		);
		if ( $hook ) {
			add_action( 'load-' . $hook, array( $this, 'handle' ) );
		}
	}

	/**
	 * Saves, sends a test or runs the daily check, before output.
	 */
	public function handle() {
		if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== $_SERVER['REQUEST_METHOD'] || ! current_user_can( Uaip_Sm_Install::CAP_MANAGE ) ) {
			return;
		}
		check_admin_referer( self::NONCE );
		$args = array();
		if ( ! empty( $_POST['run_check'] ) ) {
			$counts = Uaip_Sm_Cron::run();
			$args   = array(
				'ran'       => '1',
				'reminders' => (string) $counts['reminders'],
				'expired'   => (string) $counts['expired'],
			);
		} else {
			// Bodies keep their line breaks; Uaip_Sm_Emails::save() checks each value again.
			$raw = isset( $_POST['emails'] ) && is_array( $_POST['emails'] ) ? map_deep( wp_unslash( $_POST['emails'] ), 'sanitize_textarea_field' ) : array();
			Uaip_Sm_Emails::save( $raw );
			$args['updated'] = '1';
			$test            = isset( $_POST['test'] ) ? sanitize_key( wp_unslash( $_POST['test'] ) ) : '';
			if ( in_array( $test, Uaip_Sm_Emails::TEMPLATES, true ) ) {
				$to           = wp_get_current_user()->user_email;
				$args['test'] = Uaip_Sm_Emails::send_test( $test, $to ) ? 'sent' : 'failed';
			}
		}
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php?page=' . self::SLUG ) ) );
		exit;
	}

	/**
	 * Renders the screen.
	 */
	public function render() {
		if ( ! current_user_can( Uaip_Sm_Install::CAP_MANAGE ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to change member emails.', 'uaip-simple-membership' ) );
		}
		$all   = Uaip_Sm_Emails::all();
		$names = Uaip_Sm_Emails::names();
		$when  = array(
			'welcome'     => __( 'Sent when a member gets a new login (added by hand or imported) and has an email address.', 'uaip-simple-membership' ),
			'reminder'    => __( 'Sent by the daily check before a membership expires, on the days below.', 'uaip-simple-membership' ),
			'expired'     => __( 'Sent by the daily check the day after a membership expired (once).', 'uaip-simple-membership' ),
			'certificate' => __( 'Sent when you tick "Email the member" while adding a certificate.', 'uaip-simple-membership' ),
		);
		$last  = get_option( Uaip_Sm_Cron::LAST_RUN_OPTION );
		$next  = wp_next_scheduled( Uaip_Sm_Cron::HOOK );
		$fmt   = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display only.
		$test = isset( $_GET['test'] ) ? sanitize_key( wp_unslash( $_GET['test'] ) ) : '';
		$ran  = isset( $_GET['ran'] );
		// phpcs:enable
		?>
		<div class="wrap uaip-sm-wrap">
			<h1><?php esc_html_e( 'Member Emails', 'uaip-simple-membership' ); ?></h1>
			<?php if ( 'sent' === $test ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Saved. A test email with example values was sent to your address.', 'uaip-simple-membership' ); ?></p></div>
			<?php elseif ( 'failed' === $test ) : ?>
				<div class="notice notice-error"><p><?php esc_html_e( 'Saved, but the test email could not be sent. Check that this site can send email (an SMTP plugin often helps).', 'uaip-simple-membership' ); ?></p></div>
			<?php elseif ( $ran ) : ?>
				<div class="notice notice-success is-dismissible"><p>
					<?php
					// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display only.
					echo esc_html(
						sprintf(
							/* translators: 1: number of reminders, 2: number of expired emails. */
							__( 'Daily check done: %1$d reminders and %2$d "expired" emails sent.', 'uaip-simple-membership' ),
							isset( $_GET['reminders'] ) ? absint( $_GET['reminders'] ) : 0,
							isset( $_GET['expired'] ) ? absint( $_GET['expired'] ) : 0
						)
					);
					// phpcs:enable
					?>
				</p></div>
			<?php elseif ( isset( $_GET['updated'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only. ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Emails saved.', 'uaip-simple-membership' ); ?></p></div>
			<?php endif; ?>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin.php?page=' . self::SLUG ) ); ?>">
				<?php wp_nonce_field( self::NONCE ); ?>
				<div class="uaip-sm-card">
					<h2><?php esc_html_e( 'Daily check', 'uaip-simple-membership' ); ?></h2>
					<p><?php esc_html_e( 'Once a day the plugin sends renewal reminders and "expired" emails, and moves expired members to the "role when expired" (Settings), if you chose one.', 'uaip-simple-membership' ); ?></p>
					<p>
						<?php
						if ( $next ) {
							/* translators: %s: date and time. */
							echo esc_html( sprintf( __( 'Next check: %s.', 'uaip-simple-membership' ), wp_date( $fmt, $next ) ) ) . ' ';
						}
						if ( is_array( $last ) && ! empty( $last['time'] ) ) {
							/* translators: %s: date and time. */
							echo esc_html( sprintf( __( 'Last check: %s.', 'uaip-simple-membership' ), wp_date( $fmt, (int) $last['time'] ) ) );
						}
						?>
					</p>
					<p class="description"><?php esc_html_e( 'WordPress runs scheduled tasks when someone visits the site. On a quiet site, set up a real cron job for wp-cron.php so the check runs every day.', 'uaip-simple-membership' ); ?></p>
					<p>
						<label for="uaip-sm-reminder-days"><strong><?php esc_html_e( 'Send reminders this many days before expiry', 'uaip-simple-membership' ); ?></strong></label><br>
						<input type="text" id="uaip-sm-reminder-days" name="emails[reminder_days]" value="<?php echo esc_attr( implode( ', ', $all['reminder_days'] ) ); ?>" class="regular-text" aria-describedby="uaip-sm-reminder-days-help">
						<span class="description" id="uaip-sm-reminder-days-help"><?php esc_html_e( 'Comma-separated, up to five, 0 = on the day. Each member gets each reminder once per expiry date.', 'uaip-simple-membership' ); ?></span>
					</p>
					<p><button type="submit" class="button" name="run_check" value="1"><?php esc_html_e( 'Run the daily check now', 'uaip-simple-membership' ); ?></button></p>
				</div>

				<?php foreach ( Uaip_Sm_Emails::TEMPLATES as $key ) : ?>
					<?php $t = $all[ $key ]; ?>
					<div class="uaip-sm-card uaip-sm-email" id="uaip-sm-email-<?php echo esc_attr( $key ); ?>">
						<h2><?php echo esc_html( $names[ $key ] ); ?></h2>
						<p class="description"><?php echo esc_html( $when[ $key ] ); ?></p>
						<?php if ( 'certificate' !== $key ) : ?>
							<p>
								<input type="hidden" name="emails[<?php echo esc_attr( $key ); ?>][enabled]" value="0">
								<label><input type="checkbox" name="emails[<?php echo esc_attr( $key ); ?>][enabled]" value="1" <?php checked( $t['enabled'] ); ?>> <?php esc_html_e( 'Send this email', 'uaip-simple-membership' ); ?></label>
							</p>
						<?php else : ?>
							<input type="hidden" name="emails[certificate][enabled]" value="1">
						<?php endif; ?>
						<p>
							<label for="uaip-sm-<?php echo esc_attr( $key ); ?>-subject"><?php esc_html_e( 'Subject', 'uaip-simple-membership' ); ?></label>
							<input type="text" class="large-text" id="uaip-sm-<?php echo esc_attr( $key ); ?>-subject" name="emails[<?php echo esc_attr( $key ); ?>][subject]" value="<?php echo esc_attr( $t['subject'] ); ?>">
						</p>
						<p>
							<label for="uaip-sm-<?php echo esc_attr( $key ); ?>-body"><?php esc_html_e( 'Text', 'uaip-simple-membership' ); ?></label>
							<textarea class="large-text code" rows="8" id="uaip-sm-<?php echo esc_attr( $key ); ?>-body" name="emails[<?php echo esc_attr( $key ); ?>][body]"><?php echo esc_textarea( $t['body'] ); ?></textarea>
						</p>
						<p class="uaip-sm-buttons">
							<button type="submit" class="button" name="test" value="<?php echo esc_attr( $key ); ?>"><?php esc_html_e( 'Save and send me a test', 'uaip-simple-membership' ); ?></button>
						</p>
					</div>
				<?php endforeach; ?>

				<div class="uaip-sm-card">
					<h2><?php esc_html_e( 'Merge tags', 'uaip-simple-membership' ); ?></h2>
					<p class="description"><?php esc_html_e( 'Put these in a subject or text; each is replaced with the member’s own value. Sensitive fields such as IC numbers are never offered. Leave a subject or text empty to go back to the default.', 'uaip-simple-membership' ); ?></p>
					<dl class="uaip-sm-tags">
						<?php foreach ( Uaip_Sm_Emails::tag_help() as $tag => $label ) : ?>
							<dt><code><?php echo esc_html( $tag ); ?></code></dt>
							<dd><?php echo esc_html( $label ); ?></dd>
						<?php endforeach; ?>
					</dl>
				</div>
				<?php submit_button( __( 'Save emails', 'uaip-simple-membership' ) ); ?>
			</form>
		</div>
		<?php
	}
}
