<?php
/**
 * Getting started: the template choice on an empty member list, loading and removing sample
 * members, and the banner shown while sample data is in the register.
 *
 * @package UaipSimpleMembership
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Templates and sample data in the admin.
 */
final class Uaip_Sm_Start {

	/**
	 * Registers hooks.
	 */
	public function register_hooks() {
		add_action( 'admin_post_uaip_sm_start', array( $this, 'start' ) );
		add_action( 'admin_post_uaip_sm_samples_remove', array( $this, 'remove' ) );
		add_action( 'admin_notices', array( $this, 'samples_notice' ) );
	}

	/**
	 * The "Get started" panel (shown on the member list while there are no members).
	 */
	public static function render_panel() {
		if ( ! current_user_can( Uaip_Sm_Install::CAP_MANAGE ) ) {
			return;
		}
		?>
		<div class="uaip-sm-start">
			<h2 id="uaip-sm-start-title"><?php esc_html_e( 'Get started', 'uaip-simple-membership' ); ?></h2>
			<p><?php esc_html_e( 'Choose the kind of organisation closest to yours. It sets up the usual fields and membership types; you can change all of them afterwards.', 'uaip-simple-membership' ); ?></p>
			<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post">
				<input type="hidden" name="action" value="uaip_sm_start">
				<?php wp_nonce_field( 'uaip_sm_start' ); ?>
				<fieldset aria-labelledby="uaip-sm-start-title">
					<?php
					$first = true;
					foreach ( Uaip_Sm_Templates::all() as $key => $template ) :
						?>
						<label class="uaip-sm-start-choice">
							<input type="radio" name="template" value="<?php echo esc_attr( $key ); ?>" <?php checked( $first ); ?>>
							<span>
								<strong><?php echo esc_html( $template['label'] ); ?></strong>
								<span class="description"><?php echo esc_html( $template['description'] ); ?></span>
							</span>
						</label>
						<?php
						$first = false;
					endforeach;
					?>
				</fieldset>
				<p class="uaip-sm-start-buttons">
					<button type="submit" name="samples" value="0" class="button button-primary"><?php esc_html_e( 'Set up fields and types', 'uaip-simple-membership' ); ?></button>
					<button type="submit" name="samples" value="1" class="button"><?php esc_html_e( 'Set up and add sample members', 'uaip-simple-membership' ); ?></button>
				</p>
				<p class="description"><?php esc_html_e( 'Sample members are made-up Malaysian members, companies and certificates, in every status, so you can try every screen and the member portal. No email is sent to them, and one click removes them again.', 'uaip-simple-membership' ); ?></p>
			</form>
			<p>
				<?php
				printf(
					/* translators: 1: link to the Fields screen, 2: link to the Import screen. */
					esc_html__( 'Or %1$s, or %2$s.', 'uaip-simple-membership' ),
					'<a href="' . esc_url( admin_url( 'admin.php?page=' . Uaip_Sm_Fields_Page::SLUG ) ) . '">' . esc_html__( 'set up your own fields', 'uaip-simple-membership' ) . '</a>',
					'<a href="' . esc_url( admin_url( 'admin.php?page=' . Uaip_Sm_Import_Page::SLUG ) ) . '">' . esc_html__( 'import your members from a CSV file', 'uaip-simple-membership' ) . '</a>'
				);
				?>
			</p>
		</div>
		<?php
	}

	/**
	 * Handles the "Get started" form.
	 */
	public function start() {
		if ( ! current_user_can( Uaip_Sm_Install::CAP_MANAGE ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to change membership settings.', 'uaip-simple-membership' ), 403 );
		}
		check_admin_referer( 'uaip_sm_start' );
		$template = isset( $_POST['template'] ) ? sanitize_key( wp_unslash( $_POST['template'] ) ) : '';
		$samples  = ! empty( $_POST['samples'] );
		$result   = $samples ? Uaip_Sm_Samples::load( $template ) : Uaip_Sm_Templates::apply( $template );
		$args     = is_wp_error( $result )
			? array( 'uaip_sm_start' => 'error' )
			: array(
				'uaip_sm_start' => $samples ? 'samples' : 'template',
				'tpl'           => $template,
			);
		if ( is_wp_error( $result ) ) {
			set_transient( 'uaip_sm_start_error_' . get_current_user_id(), $result->get_error_message(), MINUTE_IN_SECONDS * 5 );
		}
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php?page=' . Uaip_Sm_Admin_Menu::SLUG ) ) );
		exit;
	}

	/**
	 * Handles "Remove sample data".
	 */
	public function remove() {
		if ( ! current_user_can( Uaip_Sm_Install::CAP_MANAGE ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to change membership settings.', 'uaip-simple-membership' ), 403 );
		}
		check_admin_referer( 'uaip_sm_samples_remove' );
		$n = Uaip_Sm_Samples::remove();
		wp_safe_redirect(
			add_query_arg(
				array(
					'uaip_sm_start' => 'removed',
					'n'             => $n,
				),
				admin_url( 'admin.php?page=' . Uaip_Sm_Admin_Menu::SLUG )
			)
		);
		exit;
	}

	/**
	 * Result messages, and the banner while sample data is loaded.
	 */
	public function samples_notice() {
		$screen = get_current_screen();
		if ( ! $screen || ! Uaip_Sm_Admin_Menu::is_our_screen( $screen->id ) || ! current_user_can( Uaip_Sm_Install::CAP_VIEW ) ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display only.
		$msg = isset( $_GET['uaip_sm_start'] ) ? sanitize_key( wp_unslash( $_GET['uaip_sm_start'] ) ) : '';
		$tpl = Uaip_Sm_Templates::get( isset( $_GET['tpl'] ) ? sanitize_key( wp_unslash( $_GET['tpl'] ) ) : '' );
		$n   = isset( $_GET['n'] ) ? absint( $_GET['n'] ) : 0;
		// phpcs:enable
		if ( 'template' === $msg && $tpl ) {
			/* translators: %s: template name, e.g. Association / NGO. */
			$text = sprintf( __( 'Fields and membership types for "%s" are set up. Check them under Fields and Membership Types, then add or import your members.', 'uaip-simple-membership' ), $tpl['label'] );
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( $text ) . '</p></div>';
		} elseif ( 'removed' === $msg ) {
			/* translators: %s: number of records. */
			$text = sprintf( _n( 'Sample data removed: %s record and its login deleted. Your fields and membership types are kept.', 'Sample data removed: %s records and their logins deleted. Your fields and membership types are kept.', $n, 'uaip-simple-membership' ), number_format_i18n( $n ) );
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( $text ) . '</p></div>';
		} elseif ( 'error' === $msg ) {
			$key   = 'uaip_sm_start_error_' . get_current_user_id();
			$error = (string) get_transient( $key );
			delete_transient( $key );
			if ( '' !== $error ) {
				echo '<div class="notice notice-error"><p>' . esc_html( $error ) . '</p></div>';
			}
		}

		if ( ! Uaip_Sm_Samples::loaded() ) {
			return;
		}
		$info = Uaip_Sm_Samples::info();
		echo '<div class="notice notice-warning uaip-sm-samples-notice"><p><strong>' . esc_html__( 'Sample data', 'uaip-simple-membership' ) . '</strong> ';
		esc_html_e( 'The register holds made-up sample members for trying the plugin out. Remove them before you add your real members.', 'uaip-simple-membership' );
		echo '</p>';
		if ( current_user_can( Uaip_Sm_Install::CAP_MANAGE ) ) {
			$example = self::example_login();
			if ( ! empty( $info['password'] ) && '' !== $example ) {
				echo '<p>';
				printf(
					/* translators: 1: a sample membership ID, 2: the sample password, 3: link to the member portal. */
					esc_html__( 'To see the member portal as a sample member, log out (or use a private window) and log in as %1$s with the password %2$s. %3$s', 'uaip-simple-membership' ),
					'<code>' . esc_html( $example ) . '</code>',
					'<code>' . esc_html( (string) $info['password'] ) . '</code>',
					'' !== Uaip_Sm_Settings::portal_url()
						? '<a href="' . esc_url( Uaip_Sm_Settings::portal_url() ) . '">' . esc_html__( 'Open the portal', 'uaip-simple-membership' ) . '</a>'
						: '<a href="' . esc_url( admin_url( 'admin.php?page=' . Uaip_Sm_Settings_Page::SLUG ) ) . '">' . esc_html__( 'Create a portal page under Settings first.', 'uaip-simple-membership' ) . '</a>'
				);
				echo '</p>';
			}
			?>
			<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post">
				<input type="hidden" name="action" value="uaip_sm_samples_remove">
				<?php wp_nonce_field( 'uaip_sm_samples_remove' ); ?>
				<p><button type="submit" class="button"><?php esc_html_e( 'Remove sample data', 'uaip-simple-membership' ); ?></button></p>
			</form>
			<?php
		}
		echo '</div>';
	}

	/**
	 * Membership ID of an active sample member with a login, for the banner.
	 *
	 * @return string
	 */
	private static function example_login() {
		$staff = '';
		foreach ( Uaip_Sm_Samples::ids() as $id ) {
			$member = Uaip_Sm_Members::get( $id );
			if ( ! $member || ! $member['user_id'] || 'active' !== Uaip_Sm_Members::status( $member ) ) {
				continue;
			}
			if ( ! $member['parent_id'] ) {
				return (string) $member['member_no'];
			}
			$staff = '' !== $staff ? $staff : (string) $member['member_no'];
		}
		return $staff;
	}
}
