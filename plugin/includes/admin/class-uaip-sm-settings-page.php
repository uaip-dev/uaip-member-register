<?php
/**
 * Membership → Settings, on the Settings API. Saving needs uaip_sm_manage (not
 * manage_options), so a Membership Manager who is not a WordPress admin can use it.
 *
 * @package UaipMemberRegister
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Renders and registers the settings screen.
 */
final class Uaip_Sm_Settings_Page {

	const SLUG  = 'uaip-sm-settings';
	const GROUP = 'uaip_sm_settings_group';

	/**
	 * Registers hooks.
	 */
	public function register_hooks() {
		add_action( 'admin_menu', array( $this, 'add_page' ), 30 );
		add_action( 'admin_init', array( $this, 'register' ) );
		add_filter( 'option_page_capability_' . self::GROUP, array( $this, 'capability' ) );
		add_action( 'admin_post_uaip_sm_create_portal', array( $this, 'create_portal' ) );
		add_action( 'admin_post_uaip_sm_reset', array( $this, 'reset' ) );
	}

	/**
	 * Capability needed to save the settings group.
	 *
	 * @return string
	 */
	public function capability() {
		return Uaip_Sm_Install::CAP_MANAGE;
	}

	/**
	 * Adds the submenu page.
	 */
	public function add_page() {
		add_submenu_page(
			Uaip_Sm_Admin_Menu::SLUG,
			__( 'Membership Settings', 'uaip-member-register' ),
			__( 'Settings', 'uaip-member-register' ),
			Uaip_Sm_Install::CAP_MANAGE,
			self::SLUG,
			array( $this, 'render' )
		);
	}

	/**
	 * Registers the option, sections and fields.
	 */
	public function register() {
		register_setting(
			self::GROUP,
			Uaip_Sm_Settings::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( 'Uaip_Sm_Settings', 'sanitize' ),
				'default'           => Uaip_Sm_Settings::defaults(),
			)
		);

		add_settings_section( 'uaip_sm_login', __( 'Login and passwords', 'uaip-member-register' ), '__return_false', self::SLUG );
		add_settings_field( 'login_identifier', __( 'Members log in with', 'uaip-member-register' ), array( $this, 'field_login_identifier' ), self::SLUG, 'uaip_sm_login', array( 'label_for' => 'uaip-sm-login-identifier' ) );
		add_settings_field( 'password_mode', __( 'First password', 'uaip-member-register' ), array( $this, 'field_password_mode' ), self::SLUG, 'uaip_sm_login' );
		add_settings_field( 'lockout', __( 'Failed logins', 'uaip-member-register' ), array( $this, 'field_lockout' ), self::SLUG, 'uaip_sm_login' );

		add_settings_section( 'uaip_sm_portal', __( 'Member portal', 'uaip-member-register' ), array( $this, 'section_portal' ), self::SLUG );
		add_settings_field( 'portal_page', __( 'Portal page', 'uaip-member-register' ), array( $this, 'field_portal_page' ), self::SLUG, 'uaip_sm_portal', array( 'label_for' => 'uaip-sm-portal-page' ) );
		add_settings_field( 'portal_tabs', __( 'Portal tabs', 'uaip-member-register' ), array( $this, 'field_portal_tabs' ), self::SLUG, 'uaip_sm_portal' );
		add_settings_field( 'pay_instructions', __( 'How to pay', 'uaip-member-register' ), array( $this, 'field_pay_instructions' ), self::SLUG, 'uaip_sm_portal', array( 'label_for' => 'uaip-sm-pay-instructions' ) );

		add_settings_section( 'uaip_sm_roles', __( 'Roles and access', 'uaip-member-register' ), array( $this, 'section_roles' ), self::SLUG );
		add_settings_field( 'member_role', __( 'Member role', 'uaip-member-register' ), array( $this, 'field_role' ), self::SLUG, 'uaip_sm_roles', array( 'key' => 'member_role', 'label_for' => 'uaip-sm-member_role' ) );
		add_settings_field( 'expired_role', __( 'Role when expired', 'uaip-member-register' ), array( $this, 'field_role' ), self::SLUG, 'uaip_sm_roles', array( 'key' => 'expired_role', 'label_for' => 'uaip-sm-expired_role' ) );
		add_settings_field( 'front_only', __( 'Keep members on the site', 'uaip-member-register' ), array( $this, 'field_front_only' ), self::SLUG, 'uaip_sm_roles' );

		add_settings_section( 'uaip_sm_display', __( 'Display', 'uaip-member-register' ), '__return_false', self::SLUG );
		add_settings_field( 'currency', __( 'Currency', 'uaip-member-register' ), array( $this, 'field_currency' ), self::SLUG, 'uaip_sm_display', array( 'label_for' => 'uaip-sm-currency' ) );

		add_settings_section( 'uaip_sm_data', __( 'Data', 'uaip-member-register' ), '__return_false', self::SLUG );
		add_settings_field( 'encrypt_sensitive', __( 'Encryption', 'uaip-member-register' ), array( $this, 'field_encrypt' ), self::SLUG, 'uaip_sm_data' );
		if ( current_user_can( 'manage_options' ) ) {
			add_settings_field( 'delete_data', __( 'Uninstall', 'uaip-member-register' ), array( $this, 'field_delete_data' ), self::SLUG, 'uaip_sm_data' );
		}
	}

	/**
	 * Name attribute for a setting.
	 *
	 * @param string $key Setting key.
	 * @return string
	 */
	private function name( $key ) {
		return Uaip_Sm_Settings::OPTION . '[' . $key . ']';
	}

	/**
	 * A checkbox that always submits a value (hidden "0" first), so unticking sticks.
	 *
	 * @param string $key   Setting key.
	 * @param string $label Label text.
	 */
	private function checkbox( $key, $label ) {
		$value = (bool) Uaip_Sm_Settings::get( $key );
		printf( '<input type="hidden" name="%s" value="0">', esc_attr( $this->name( $key ) ) );
		printf(
			'<label><input type="checkbox" name="%1$s" value="1" %2$s> %3$s</label>',
			esc_attr( $this->name( $key ) ),
			checked( $value, true, false ),
			esc_html( $label )
		);
	}

	/**
	 * Login identifier select.
	 */
	public function field_login_identifier() {
		$value   = (string) Uaip_Sm_Settings::get( 'login_identifier' );
		$choices = array(
			'both'      => __( 'Membership ID or email address', 'uaip-member-register' ),
			'member_no' => __( 'Membership ID only', 'uaip-member-register' ),
			'email'     => __( 'Email address only', 'uaip-member-register' ),
		);
		printf( '<select id="uaip-sm-login-identifier" name="%s">', esc_attr( $this->name( 'login_identifier' ) ) );
		foreach ( $choices as $key => $label ) {
			printf( '<option value="%s" %s>%s</option>', esc_attr( $key ), selected( $value, $key, false ), esc_html( $label ) );
		}
		echo '</select>';
	}

	/**
	 * First-password mode and source field.
	 */
	public function field_password_mode() {
		$mode  = (string) Uaip_Sm_Settings::get( 'password_mode' );
		$field = (string) Uaip_Sm_Settings::get( 'password_field' );
		?>
		<fieldset>
			<legend class="screen-reader-text"><?php esc_html_e( 'First password', 'uaip-member-register' ); ?></legend>
			<label>
				<input type="radio" name="<?php echo esc_attr( $this->name( 'password_mode' ) ); ?>" value="link" <?php checked( $mode, 'link' ); ?>>
				<?php esc_html_e( 'Email each new member a link to set their own password (recommended)', 'uaip-member-register' ); ?>
			</label><br>
			<label>
				<input type="radio" name="<?php echo esc_attr( $this->name( 'password_mode' ) ); ?>" value="field" <?php checked( $mode, 'field' ); ?>>
				<?php esc_html_e( 'Set the first password from a member field, e.g. the IC number', 'uaip-member-register' ); ?>
			</label>
			<p>
				<label for="uaip-sm-password-field"><?php esc_html_e( 'Field', 'uaip-member-register' ); ?></label>
				<select id="uaip-sm-password-field" name="<?php echo esc_attr( $this->name( 'password_field' ) ); ?>">
					<option value="" <?php selected( $field, '' ); ?>><?php esc_html_e( '— Choose a field —', 'uaip-member-register' ); ?></option>
					<?php foreach ( Uaip_Sm_Fields::password_source_fields() as $key => $label ) : ?>
						<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $field, $key ); ?>><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</select>
			</p>
			<p class="description"><?php esc_html_e( 'With a field, the password is set once when the member is added, using only its letters and digits. Members must choose a new password the first time they log in.', 'uaip-member-register' ); ?></p>
		</fieldset>
		<?php
	}

	/**
	 * Lockout numbers.
	 */
	public function field_lockout() {
		$attempts = (int) Uaip_Sm_Settings::get( 'lockout_attempts' );
		$minutes  = (int) Uaip_Sm_Settings::get( 'lockout_minutes' );
		$attempts_input = sprintf(
			'<input type="number" class="small-text" min="3" max="20" name="%s" value="%d" aria-label="%s">',
			esc_attr( $this->name( 'lockout_attempts' ) ),
			$attempts,
			esc_attr__( 'Failed attempts', 'uaip-member-register' )
		);
		$minutes_input  = sprintf(
			'<input type="number" class="small-text" min="1" max="1440" name="%s" value="%d" aria-label="%s">',
			esc_attr( $this->name( 'lockout_minutes' ) ),
			$minutes,
			esc_attr__( 'Minutes', 'uaip-member-register' )
		);
		echo wp_kses(
			sprintf(
				/* translators: 1: number input for failed attempts, 2: number input for minutes. */
				__( 'After %1$s failed attempts, block that login for %2$s minutes.', 'uaip-member-register' ),
				$attempts_input,
				$minutes_input
			),
			array(
				'input' => array(
					'type'       => true,
					'class'      => true,
					'min'        => true,
					'max'        => true,
					'name'       => true,
					'value'      => true,
					'aria-label' => true,
				),
			)
		);
	}

	/**
	 * Roles section intro.
	 */
	public function section_roles() {
		echo '<p>' . esc_html__( 'Every member is a WordPress user. Only roles that can do nothing more than read the site can be given to members.', 'uaip-member-register' ) . '</p>';
	}

	/**
	 * Member role / expired role select.
	 *
	 * @param array{key:string} $args Field args.
	 */
	public function field_role( $args ) {
		$key   = $args['key'];
		$value = (string) Uaip_Sm_Settings::get( $key );
		$roles = Uaip_Sm_Settings::member_roles();
		printf( '<select id="%s" name="%s">', esc_attr( 'uaip-sm-' . $key ), esc_attr( $this->name( $key ) ) );
		if ( 'expired_role' === $key ) {
			printf( '<option value="" %s>%s</option>', selected( $value, '', false ), esc_html__( 'Keep the member role', 'uaip-member-register' ) );
		}
		foreach ( $roles as $slug => $label ) {
			printf( '<option value="%s" %s>%s</option>', esc_attr( $slug ), selected( $value, $slug, false ), esc_html( $label ) );
		}
		echo '</select>';
		if ( 'expired_role' === $key ) {
			echo '<p class="description">' . esc_html__( 'Optional. Expired or suspended members are moved to this role and moved back when they renew, so other plugins that check roles stay in step.', 'uaip-member-register' ) . '</p>';
		}
	}

	/**
	 * wp-admin and admin bar toggles.
	 */
	public function field_front_only() {
		echo '<fieldset><legend class="screen-reader-text">' . esc_html__( 'Keep members on the site', 'uaip-member-register' ) . '</legend>';
		$this->checkbox( 'block_admin', __( 'Send members who open the WordPress dashboard back to the site', 'uaip-member-register' ) );
		echo '<br>';
		$this->checkbox( 'hide_admin_bar', __( 'Hide the admin bar from members', 'uaip-member-register' ) );
		echo '</fieldset>';
	}

	/**
	 * Portal section intro.
	 */
	public function section_portal() {
		echo '<p>' . esc_html__( 'Members log in and see their membership on one page. Put the Member Portal block or the [uaip_member_portal] shortcode on a page and choose it here; logged-out visitors see the login form there.', 'uaip-member-register' ) . '</p>';
	}

	/**
	 * Portal page select, with a button to create one.
	 */
	public function field_portal_page() {
		$page = (int) Uaip_Sm_Settings::get( 'portal_page' );
		wp_dropdown_pages(
			array(
				'name'              => esc_attr( $this->name( 'portal_page' ) ),
				'id'                => 'uaip-sm-portal-page',
				'selected'          => $page, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- an integer.
				'show_option_none'  => esc_html__( '— Choose a page —', 'uaip-member-register' ),
				'option_none_value' => '0',
				'post_status'       => array( 'publish', 'draft', 'private' ),
			)
		);
		if ( $page && get_post( $page ) ) {
			printf( ' <a href="%1$s">%2$s</a>', esc_url( (string) get_permalink( $page ) ), esc_html__( 'View', 'uaip-member-register' ) );
		}
		if ( ! $page ) {
			printf(
				'<p><a class="button" href="%1$s">%2$s</a></p>',
				esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=uaip_sm_create_portal' ), 'uaip_sm_create_portal' ) ),
				esc_html__( 'Create a Member Portal page', 'uaip-member-register' )
			);
		}
	}

	/**
	 * Which portal tabs are shown.
	 */
	public function field_portal_tabs() {
		echo '<fieldset><legend class="screen-reader-text">' . esc_html__( 'Portal tabs', 'uaip-member-register' ) . '</legend>';
		echo '<label><input type="checkbox" checked disabled> ' . esc_html__( 'Overview (always shown)', 'uaip-member-register' ) . '</label><br>';
		$this->checkbox( 'portal_details', __( 'My details: the fields shown to members, and the ones they may change', 'uaip-member-register' ) );
		echo '<br>';
		$this->checkbox( 'portal_password', __( 'Password: members change their own password', 'uaip-member-register' ) );
		echo '<br>';
		$this->checkbox( 'portal_certificates', __( 'Certificates: members download their certificates', 'uaip-member-register' ) );
		echo '<br>';
		$this->checkbox( 'cert_hide_expired', __( 'Only while the membership is active (hide certificates when expired, suspended or pending)', 'uaip-member-register' ) );
		echo '</fieldset>';
	}

	/**
	 * How-to-pay text shown with outstanding amounts.
	 */
	public function field_pay_instructions() {
		printf(
			'<textarea class="large-text" rows="4" id="uaip-sm-pay-instructions" name="%1$s">%2$s</textarea>',
			esc_attr( $this->name( 'pay_instructions' ) ),
			esc_textarea( (string) Uaip_Sm_Settings::get( 'pay_instructions' ) )
		);
		echo '<p class="description">' . esc_html__( 'Shown in the portal when a member has an amount above 0 in a money field, e.g. bank account details and who to send the payment slip to.', 'uaip-member-register' ) . '</p>';
	}

	/**
	 * Currency shown before amounts of money.
	 */
	public function field_currency() {
		printf(
			'<input type="text" class="small-text" id="uaip-sm-currency" name="%s" value="%s" maxlength="8">',
			esc_attr( $this->name( 'currency' ) ),
			esc_attr( (string) Uaip_Sm_Settings::get( 'currency' ) )
		);
		echo '<p class="description">' . esc_html__( 'Shown before amounts such as outstanding fees, e.g. RM or USD.', 'uaip-member-register' ) . '</p>';
	}

	/**
	 * Encryption of sensitive fields.
	 */
	public function field_encrypt() {
		if ( ! Uaip_Sm_Crypto::available() ) {
			echo '<input type="hidden" name="' . esc_attr( $this->name( 'encrypt_sensitive' ) ) . '" value="0">';
			echo '<label><input type="checkbox" disabled> ' . esc_html__( 'Encrypt sensitive fields (such as IC numbers) in the database', 'uaip-member-register' ) . '</label>';
			echo '<p class="description">' . esc_html__( 'To use this, add a secret key of at least 32 characters to wp-config.php, above the line "That\'s all, stop editing!", for example:', 'uaip-member-register' ) . '</p>';
			printf( "<pre class=\"uaip-sm-code\">define( 'UAIP_SM_KEY', '%s' );</pre>", esc_html( wp_generate_password( 48, false ) ) );
			echo '<p class="description">' . esc_html__( 'This example key was made for you just now and is not saved anywhere.', 'uaip-member-register' ) . '</p>';
			return;
		}
		$this->checkbox( 'encrypt_sensitive', __( 'Encrypt sensitive fields (such as IC numbers) in the database', 'uaip-member-register' ) );
		echo '<p class="description"><strong>' . esc_html__( 'Keep a copy of UAIP_SM_KEY from wp-config.php somewhere safe. If the key is lost or changed, encrypted values cannot be read again.', 'uaip-member-register' ) . '</strong> ';
		echo esc_html__( 'Encrypted fields can still be checked for duplicates and found by searching for the whole value, not part of it.', 'uaip-member-register' ) . '</p>';
	}

	/**
	 * Delete-on-uninstall toggle.
	 */
	public function field_delete_data() {
		$this->checkbox( 'delete_data', __( 'Delete all members, fields, files and settings when the plugin is deleted', 'uaip-member-register' ) );
		echo '<p class="description">' . esc_html__( 'Off by default, so removing the plugin by mistake never loses your member register. Real members keep their WordPress user accounts either way; only the accounts made for sample members are deleted.', 'uaip-member-register' ) . '</p>';
	}

	/**
	 * Renders the screen.
	 */
	public function render() {
		if ( ! current_user_can( Uaip_Sm_Install::CAP_MANAGE ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to change membership settings.', 'uaip-member-register' ) );
		}
		?>
		<div class="wrap uaip-sm-wrap">
			<h1><?php esc_html_e( 'Membership Settings', 'uaip-member-register' ); ?></h1>
			<?php
			settings_errors();
			$this->reset_notice();
			?>
			<form action="options.php" method="post">
				<?php
				settings_fields( self::GROUP );
				do_settings_sections( self::SLUG );
				submit_button();
				?>
			</form>
			<?php $this->render_reset(); ?>
		</div>
		<?php
	}

	/**
	 * Result of a reset, after the redirect.
	 */
	private function reset_notice() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display only.
		if ( isset( $_GET['uaip_sm_reset'] ) && 'done' === $_GET['uaip_sm_reset'] ) {
			$members = isset( $_GET['members'] ) ? absint( $_GET['members'] ) : 0;
			$files   = isset( $_GET['files'] ) ? absint( $_GET['files'] ) : 0;
			$text    = sprintf(
				/* translators: 1: number of member records, 2: number of certificate files. */
				__( 'Membership was reset to a fresh install: %1$s member records and %2$s certificate files were deleted. Their WordPress accounts were kept as Subscribers (accounts made for sample members were deleted).', 'uaip-member-register' ),
				number_format_i18n( $members ),
				number_format_i18n( $files )
			);
			echo '<div class="notice notice-success"><p>' . esc_html( $text ) . '</p></div>';
		} elseif ( isset( $_GET['uaip_sm_reset'] ) && 'confirm' === $_GET['uaip_sm_reset'] ) {
			/* translators: %s: the word to type, RESET. */
			$text = sprintf( __( 'Nothing was reset: type %s in the box to confirm.', 'uaip-member-register' ), Uaip_Sm_Reset::CONFIRM_WORD );
			echo '<div class="notice notice-error"><p>' . esc_html( $text ) . '</p></div>';
		}
		// phpcs:enable
	}

	/**
	 * The "Start over" section (administrators only).
	 */
	private function render_reset() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$c = Uaip_Sm_Reset::counts();
		?>
		<hr>
		<h2 id="uaip-sm-reset-title"><?php esc_html_e( 'Start over', 'uaip-member-register' ); ?></h2>
		<p><?php esc_html_e( 'Puts the membership plugin back to a fresh install, for example after trying it out with test data.', 'uaip-member-register' ); ?></p>
		<ul class="ul-disc">
			<li>
				<?php
				echo esc_html(
					sprintf(
						/* translators: 1: number of members, 2: number of staff logins, 3: number of certificate files. */
						__( 'Deletes all member records (%1$s members, %2$s staff logins), their certificates (%3$s files) and the activity log.', 'uaip-member-register' ),
						number_format_i18n( $c['members'] ),
						number_format_i18n( $c['staff'] ),
						number_format_i18n( $c['files'] )
					)
				);
				?>
			</li>
			<li><?php esc_html_e( 'Puts fields, membership types, these settings and the email texts back to their defaults.', 'uaip-member-register' ); ?></li>
			<li><?php esc_html_e( 'Keeps the WordPress user accounts of members (they become Subscribers; accounts made for sample members are deleted), Membership Managers and your pages, including the portal page.', 'uaip-member-register' ); ?></li>
		</ul>
		<p><strong><?php esc_html_e( 'This cannot be undone. Export your members first if you may need them again.', 'uaip-member-register' ); ?></strong></p>
		<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post" aria-labelledby="uaip-sm-reset-title">
			<input type="hidden" name="action" value="uaip_sm_reset">
			<?php wp_nonce_field( 'uaip_sm_reset' ); ?>
			<p>
				<label for="uaip-sm-reset-confirm">
					<?php
					/* translators: %s: the word to type, RESET. */
					echo esc_html( sprintf( __( 'Type %s to confirm', 'uaip-member-register' ), Uaip_Sm_Reset::CONFIRM_WORD ) );
					?>
				</label><br>
				<input type="text" id="uaip-sm-reset-confirm" name="confirm" class="regular-text" autocomplete="off" spellcheck="false" required>
			</p>
			<?php submit_button( __( 'Reset to a fresh install', 'uaip-member-register' ), 'secondary uaip-sm-danger', 'uaip-sm-reset-submit', false ); ?>
		</form>
		<?php
	}

	/**
	 * Handles the reset form.
	 */
	public function reset() {
		if ( ! current_user_can( Uaip_Sm_Install::CAP_MANAGE ) || ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to reset the membership plugin.', 'uaip-member-register' ), 403 );
		}
		check_admin_referer( 'uaip_sm_reset' );
		$back    = admin_url( 'admin.php?page=' . self::SLUG );
		$confirm = isset( $_POST['confirm'] ) ? strtoupper( trim( sanitize_text_field( wp_unslash( $_POST['confirm'] ) ) ) ) : '';
		if ( Uaip_Sm_Reset::CONFIRM_WORD !== $confirm ) {
			wp_safe_redirect( add_query_arg( 'uaip_sm_reset', 'confirm', $back ) . '#uaip-sm-reset-title' );
			exit;
		}
		$counts = Uaip_Sm_Reset::run();
		wp_safe_redirect(
			add_query_arg(
				array(
					'uaip_sm_reset' => 'done',
					'members'       => $counts['members'] + $counts['staff'],
					'files'         => $counts['files'],
				),
				$back
			)
		);
		exit;
	}

	/**
	 * Creates a published page with the Member Portal block and selects it.
	 */
	public function create_portal() {
		if ( ! current_user_can( Uaip_Sm_Install::CAP_MANAGE ) || ! current_user_can( 'publish_pages' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to create pages.', 'uaip-member-register' ), 403 );
		}
		check_admin_referer( 'uaip_sm_create_portal' );
		$page = wp_insert_post(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_title'   => __( 'Member Portal', 'uaip-member-register' ),
				'post_content' => '<!-- wp:uaip-member-register/portal /-->',
			),
			true
		);
		if ( ! is_wp_error( $page ) ) {
			$settings                = (array) get_option( Uaip_Sm_Settings::OPTION, array() );
			$settings['portal_page'] = (int) $page;
			update_option( Uaip_Sm_Settings::OPTION, $settings );
		}
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::SLUG . '&settings-updated=true' ) );
		exit;
	}
}
