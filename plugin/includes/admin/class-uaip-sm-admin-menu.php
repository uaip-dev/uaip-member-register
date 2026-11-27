<?php
/**
 * The "Membership" admin menu. Screens are added here as they are built; the Members screen
 * is a summary until the member list arrives.
 *
 * @package UaipSimpleMembership
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers the admin menu and shared admin assets.
 */
final class Uaip_Sm_Admin_Menu {

	const SLUG = 'uaip-sm-members';

	/**
	 * Registers hooks.
	 */
	public function register_hooks() {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_filter( 'plugin_action_links_' . UAIP_SM_BASENAME, array( $this, 'action_links' ) );
	}

	/**
	 * Adds the top-level menu and its first screen.
	 */
	public function add_menu() {
		add_menu_page(
			__( 'Members', 'uaip-simple-membership' ),
			__( 'Membership', 'uaip-simple-membership' ),
			Uaip_Sm_Install::CAP_VIEW,
			self::SLUG,
			array( $this, 'render_members' ),
			'dashicons-id-alt',
			71
		);
		add_submenu_page(
			self::SLUG,
			__( 'Members', 'uaip-simple-membership' ),
			__( 'Members', 'uaip-simple-membership' ),
			Uaip_Sm_Install::CAP_VIEW,
			self::SLUG,
			array( $this, 'render_members' )
		);
	}

	/**
	 * Whether the current admin screen is one of ours.
	 *
	 * @param string $hook_suffix Hook suffix of the current screen.
	 * @return bool
	 */
	public static function is_our_screen( $hook_suffix ) {
		return false !== strpos( (string) $hook_suffix, 'uaip-sm-' );
	}

	/**
	 * Loads the admin stylesheet on our screens only.
	 *
	 * @param string $hook_suffix Hook suffix of the current screen.
	 */
	public function enqueue( $hook_suffix ) {
		if ( ! self::is_our_screen( $hook_suffix ) ) {
			return;
		}
		$css = 'build/admin/style.css';
		if ( is_readable( UAIP_SM_DIR . $css ) ) {
			wp_enqueue_style( 'uaip-sm-admin', UAIP_SM_URL . $css, array(), (string) filemtime( UAIP_SM_DIR . $css ) );
		}
	}

	/**
	 * Adds a Settings link on the Plugins screen.
	 *
	 * @param string[] $links Existing links.
	 * @return string[]
	 */
	public function action_links( $links ) {
		if ( current_user_can( Uaip_Sm_Install::CAP_MANAGE ) ) {
			array_unshift(
				$links,
				sprintf(
					'<a href="%s">%s</a>',
					esc_url( admin_url( 'admin.php?page=' . Uaip_Sm_Settings_Page::SLUG ) ),
					esc_html__( 'Settings', 'uaip-simple-membership' )
				)
			);
		}
		return $links;
	}

	/**
	 * Members screen (summary for now).
	 */
	public function render_members() {
		if ( ! current_user_can( Uaip_Sm_Install::CAP_VIEW ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to view members.', 'uaip-simple-membership' ) );
		}
		global $wpdb;
		$table = Uaip_Sm_Install::table( 'members' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- live count from our own table.
		$total = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table ) );
		?>
		<div class="wrap uaip-sm-wrap">
			<h1><?php esc_html_e( 'Members', 'uaip-simple-membership' ); ?></h1>
			<div class="uaip-sm-card">
				<p class="uaip-sm-stat">
					<?php
					echo esc_html(
						sprintf(
							/* translators: %s: number of member records. */
							_n( '%s member record', '%s member records', $total, 'uaip-simple-membership' ),
							number_format_i18n( $total )
						)
					);
					?>
				</p>
				<?php if ( 0 === $total ) : ?>
					<p><?php esc_html_e( 'No members yet. Adding and importing members comes in the next version of this screen.', 'uaip-simple-membership' ); ?></p>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}
}
