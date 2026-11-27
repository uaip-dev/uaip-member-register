<?php
/**
 * The front end: login form and member portal (blocks and shortcodes), and the form
 * handling behind them. Everything is server-rendered HTML that works without JavaScript;
 * forms post back to the page they are on, with field names that carry no URLs.
 *
 * @package UaipSimpleMembership
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Login form, member portal and their forms.
 */
final class Uaip_Sm_Portal {

	const MIN_PASSWORD = 8;

	/**
	 * Errors of the form posted in this request: form name => key => message.
	 *
	 * @var array<string,array<string,string>>
	 */
	private static $errors = array();

	/**
	 * Values posted in this request, shown again after an error.
	 *
	 * @var array<string,string>
	 */
	private static $posted = array();

	/**
	 * Registers hooks.
	 */
	public function register_hooks() {
		add_action( 'init', array( $this, 'register' ) );
		add_action( 'template_redirect', array( $this, 'handle_post' ), 5 );
		add_action( 'template_redirect', array( $this, 'no_cache' ) );
		add_filter( 'login_redirect', array( $this, 'login_redirect' ), 20, 3 );
		add_filter( 'logout_redirect', array( $this, 'logout_redirect' ), 10, 3 );
	}

	/**
	 * Shortcodes, blocks, script and style.
	 */
	public function register() {
		add_shortcode( 'uaip_member_login', array( $this, 'shortcode_login' ) );
		add_shortcode( 'uaip_member_portal', array( $this, 'shortcode_portal' ) );

		$css = 'build/front/style.css';
		wp_register_style( 'uaip-sm-front', UAIP_SM_URL . $css, array(), is_readable( UAIP_SM_DIR . $css ) ? (string) filemtime( UAIP_SM_DIR . $css ) : UAIP_SM_VERSION );
		$js = 'build/blocks/editor.js';
		wp_register_script( 'uaip-sm-blocks', UAIP_SM_URL . $js, array( 'wp-blocks', 'wp-element', 'wp-block-editor', 'wp-i18n' ), is_readable( UAIP_SM_DIR . $js ) ? (string) filemtime( UAIP_SM_DIR . $js ) : UAIP_SM_VERSION, true );
		wp_set_script_translations( 'uaip-sm-blocks', 'uaip-simple-membership', UAIP_SM_DIR . 'languages' );

		register_block_type( UAIP_SM_DIR . 'blocks/portal', array( 'render_callback' => array( $this, 'block_portal' ) ) );
		register_block_type( UAIP_SM_DIR . 'blocks/login', array( 'render_callback' => array( $this, 'block_login' ) ) );
	}

	/**
	 * Whether the current page shows the login form or the portal.
	 *
	 * @return bool
	 */
	private static function is_member_page() {
		if ( ! is_singular() ) {
			return false;
		}
		$post = get_queried_object();
		if ( ! $post instanceof WP_Post ) {
			return false;
		}
		if ( (int) $post->ID === (int) Uaip_Sm_Settings::get( 'portal_page' ) ) {
			return true;
		}
		$content = (string) $post->post_content;
		return has_shortcode( $content, 'uaip_member_portal' ) || has_shortcode( $content, 'uaip_member_login' )
			|| has_block( 'uaip-simple-membership/portal', $post ) || has_block( 'uaip-simple-membership/login', $post );
	}

	/**
	 * Member pages are personal: never cached, never indexed.
	 */
	public function no_cache() {
		if ( ! self::is_member_page() ) {
			return;
		}
		nocache_headers();
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- the constant page-cache plugins read.
		}
		add_filter( 'wp_robots', 'wp_robots_no_robots' );
	}

	/**
	 * URL of the page being shown, with optional query arguments.
	 *
	 * @param array<string,string> $args Query arguments.
	 * @return string
	 */
	private static function here( $args = array() ) {
		$id  = get_queried_object_id();
		$url = $id ? (string) get_permalink( $id ) : home_url( '/' );
		return $args ? add_query_arg( $args, $url ) : $url;
	}

	/**
	 * Where members go after logging in.
	 *
	 * @return string
	 */
	private static function after_login_url() {
		$portal = Uaip_Sm_Settings::portal_url();
		return '' !== $portal ? $portal : self::here();
	}

	// ------------------------------------------------------------------------------------
	// Redirects.

	/**
	 * Members who log in through wp-login.php land on the portal.
	 *
	 * @param string           $redirect_to           Destination.
	 * @param string           $requested_redirect_to Requested destination.
	 * @param WP_User|WP_Error $user                  User.
	 * @return string
	 */
	public function login_redirect( $redirect_to, $requested_redirect_to, $user ) {
		$portal = Uaip_Sm_Settings::portal_url();
		if ( '' === $portal || ! $user instanceof WP_User || ! Uaip_Sm_Access::is_member_only( $user ) ) {
			return $redirect_to;
		}
		$requested = (string) $requested_redirect_to;
		if ( in_array( $requested, array( '', 'wp-admin/', admin_url() ), true ) || 0 === strpos( $requested, admin_url() ) ) {
			return $portal;
		}
		return $redirect_to;
	}

	/**
	 * Members who log out land on the portal's login form.
	 *
	 * @param string  $redirect_to           Destination.
	 * @param string  $requested_redirect_to Requested destination.
	 * @param WP_User $user                  User who logged out.
	 * @return string
	 */
	public function logout_redirect( $redirect_to, $requested_redirect_to, $user ) {
		$portal = Uaip_Sm_Settings::portal_url();
		if ( '' === $portal || '' !== (string) $requested_redirect_to || ! $user instanceof WP_User || ! Uaip_Sm_Access::is_member_only( $user ) ) {
			return $redirect_to;
		}
		return add_query_arg( 'uaip_sm_msg', 'loggedout', $portal );
	}

	// ------------------------------------------------------------------------------------
	// Form handling.

	/**
	 * Handles the login, password and details forms before the page is sent.
	 */
	public function handle_post() {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- this only picks the form; each handler checks its own nonce.
		if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== $_SERVER['REQUEST_METHOD'] || empty( $_POST['uaip_sm_form'] ) ) {
			return;
		}
		$form = sanitize_key( wp_unslash( $_POST['uaip_sm_form'] ) );
		// phpcs:enable
		if ( 'login' === $form ) {
			$this->handle_login();
		} elseif ( 'password' === $form ) {
			$this->handle_password();
		} elseif ( 'details' === $form ) {
			$this->handle_details();
		}
	}

	/**
	 * Login form.
	 */
	private function handle_login() {
		if ( ! isset( $_POST['_uaip_sm_nonce'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['_uaip_sm_nonce'] ) ), 'uaip_sm_login' ) ) {
			self::$errors['login']['_'] = __( 'The form has expired. Please try again.', 'uaip-simple-membership' );
			return;
		}
		$login = isset( $_POST['log'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['log'] ) ) ) : '';
		// Passwords are used exactly as typed.
		$password = isset( $_POST['pwd'] ) ? (string) wp_unslash( $_POST['pwd'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		self::$posted['log'] = $login;
		if ( '' === $login || '' === $password ) {
			self::$errors['login']['_'] = __( 'Enter your login and password.', 'uaip-simple-membership' );
			return;
		}
		$user = wp_signon(
			array(
				'user_login'    => $login,
				'user_password' => $password,
				'remember'      => ! empty( $_POST['rememberme'] ),
			),
			is_ssl()
		);
		if ( is_wp_error( $user ) ) {
			self::$errors['login']['_'] = $user->get_error_message();
			return;
		}
		$target = Uaip_Sm_Access::is_member_only( $user ) || Uaip_Sm_Members::find_by_user( $user->ID ) ? self::after_login_url() : self::here();
		wp_safe_redirect( $target );
		exit;
	}

	/**
	 * Change-password form (also the forced first change).
	 */
	private function handle_password() {
		$user   = wp_get_current_user();
		$member = $user->exists() ? Uaip_Sm_Members::find_by_user( $user->ID ) : null;
		if ( ! $member ) {
			return;
		}
		if ( ! isset( $_POST['_uaip_sm_nonce'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['_uaip_sm_nonce'] ) ), 'uaip_sm_password' ) ) {
			self::$errors['password']['_'] = __( 'The form has expired. Please try again.', 'uaip-simple-membership' );
			return;
		}
		// phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- passwords are used exactly as typed.
		$current = isset( $_POST['current_password'] ) ? (string) wp_unslash( $_POST['current_password'] ) : '';
		$new     = isset( $_POST['new_password'] ) ? (string) wp_unslash( $_POST['new_password'] ) : '';
		$confirm = isset( $_POST['confirm_password'] ) ? (string) wp_unslash( $_POST['confirm_password'] ) : '';
		// phpcs:enable

		if ( ! wp_check_password( $current, $user->user_pass, $user->ID ) ) {
			self::$errors['password']['current_password'] = __( 'Your current password is not correct.', 'uaip-simple-membership' );
			return;
		}
		$check = self::check_new_password( $user, $member, $new, $confirm );
		if ( is_wp_error( $check ) ) {
			self::$errors['password'][ (string) $check->get_error_code() ] = $check->get_error_message();
			return;
		}

		wp_set_password( $new, $user->ID );
		WP_Session_Tokens::get_instance( $user->ID )->destroy_all();
		wp_set_current_user( $user->ID );
		wp_set_auth_cookie( $user->ID, false, is_ssl() );
		Uaip_Sm_Members::set_must_change( (int) $member['id'], false );
		Uaip_Sm_Log::add( 'password_changed', (int) $member['id'] );
		wp_safe_redirect( self::here( array( 'uaip_sm_msg' => 'password' ) ) );
		exit;
	}

	/**
	 * Rules for a new password chosen by a member.
	 *
	 * @param WP_User             $user    Account.
	 * @param array<string,mixed> $member  Member record.
	 * @param string              $new     New password.
	 * @param string              $confirm Repeated.
	 * @return true|WP_Error Error code = the field the message belongs to.
	 */
	public static function check_new_password( $user, $member, $new, $confirm ) {
		if ( strlen( $new ) < self::MIN_PASSWORD ) {
			/* translators: %d: minimum number of characters. */
			return new WP_Error( 'new_password', sprintf( __( 'Use at least %d characters.', 'uaip-simple-membership' ), self::MIN_PASSWORD ) );
		}
		if ( $new !== $confirm ) {
			return new WP_Error( 'confirm_password', __( 'The two new passwords do not match.', 'uaip-simple-membership' ) );
		}
		$plain   = strtolower( preg_replace( '/[^A-Za-z0-9]/', '', $new ) );
		$initial = strtolower( Uaip_Sm_Members::initial_password( $member ) );
		$no      = strtolower( preg_replace( '/[^A-Za-z0-9]/', '', (string) $member['member_no'] ) );
		if ( ( '' !== $initial && $plain === $initial ) || $plain === $no ) {
			return new WP_Error( 'new_password', __( 'Do not use your membership ID or identity number as your password.', 'uaip-simple-membership' ) );
		}
		if ( wp_check_password( $new, $user->user_pass, $user->ID ) ) {
			return new WP_Error( 'new_password', __( 'Choose a password different from your current one.', 'uaip-simple-membership' ) );
		}
		return true;
	}

	/**
	 * "My details" form: only fields the admin marked "member can change" are accepted.
	 */
	private function handle_details() {
		$user   = wp_get_current_user();
		$member = $user->exists() ? Uaip_Sm_Members::find_by_user( $user->ID ) : null;
		if ( ! $member || $member['must_change_password'] || ! Uaip_Sm_Settings::get( 'portal_details' ) ) {
			return;
		}
		if ( ! isset( $_POST['_uaip_sm_nonce'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['_uaip_sm_nonce'] ) ), 'uaip_sm_details' ) ) {
			self::$errors['details']['_'] = __( 'The form has expired. Please try again.', 'uaip-simple-membership' );
			return;
		}
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each value is checked by Uaip_Sm_Fields::normalize().
		$raw   = isset( $_POST['uaip_sm'] ) && is_array( $_POST['uaip_sm'] ) ? wp_unslash( $_POST['uaip_sm'] ) : array();
		$input = array();
		foreach ( self::editable_fields( $member ) as $field ) {
			$key = $field['key'];
			if ( isset( $raw[ $key ] ) && is_scalar( $raw[ $key ] ) ) {
				$input[ $key ] = (string) $raw[ $key ];
			} elseif ( 'checkbox' === $field['type'] ) {
				$input[ $key ] = '0';
			}
		}
		$result = Uaip_Sm_Members::save( $input, (int) $member['id'], array( 'log_action' => 'member_self_updated' ) );
		if ( is_wp_error( $result ) ) {
			$data                    = (array) $result->get_error_data();
			self::$errors['details'] = isset( $data['errors'] ) ? (array) $data['errors'] : array( '_' => $result->get_error_message() );
			self::$posted            = $input;
			return;
		}
		wp_safe_redirect(
			self::here(
				array(
					'tab'         => 'details',
					'uaip_sm_msg' => 'details',
				)
			)
		);
		exit;
	}

	/**
	 * Fields a member may see in the portal, for their membership type. Each carries
	 * `_source`, the record its value is read from: a staff login sees its own personal
	 * fields and the company's fields (those marked "primary contact only" only when it is
	 * the primary contact), and the company's type and dates.
	 *
	 * @param array<string,mixed> $member Member.
	 * @return array<int,array<string,mixed>>
	 */
	private static function visible_fields( $member ) {
		$company = $member['parent_id'] ? Uaip_Sm_Members::parent_of( $member ) : null;
		$out     = array();
		foreach ( Uaip_Sm_Fields::all() as $f ) {
			if ( 'admin' === $f['visibility'] || ! Uaip_Sm_Fields::applies_to( $f, (string) $member['type'] ) ) {
				continue;
			}
			$from_company = false;
			if ( $company ) {
				if ( in_array( $f['key'], array( 'type', 'valid_until', 'joined_on' ), true ) ) {
					$from_company = true;
				} elseif ( empty( $f['core'] ) && 'person' !== $f['scope'] ) {
					if ( 'company_primary' === $f['scope'] && ! $member['is_primary'] ) {
						continue;
					}
					$from_company = true;
				}
			}
			$f['_source']  = $from_company ? $company : $member;
			$f['_company'] = $from_company;
			$out[]         = $f;
		}
		return $out;
	}

	/**
	 * The record that holds a member's type and dates: the company for a staff login.
	 *
	 * @param array<string,mixed> $member Member.
	 * @return array<string,mixed>
	 */
	private static function holder( $member ) {
		$company = $member['parent_id'] ? Uaip_Sm_Members::parent_of( $member ) : null;
		return $company ? $company : $member;
	}

	/**
	 * Fields a member may change.
	 *
	 * @param array<string,mixed> $member Member.
	 * @return array<int,array<string,mixed>>
	 */
	private static function editable_fields( $member ) {
		return array_values(
			array_filter(
				self::visible_fields( $member ),
				static function ( $f ) {
					return ! $f['_company'] && 'member_edit' === $f['visibility'] && 'heading' !== $f['type'] && empty( $f['sensitive'] ) && ( ! $f['core'] || 'email' === $f['key'] );
				}
			)
		);
	}

	// ------------------------------------------------------------------------------------
	// Blocks and shortcodes.

	/**
	 * [uaip_member_portal].
	 *
	 * @return string
	 */
	public function shortcode_portal() {
		wp_enqueue_style( 'uaip-sm-front' );
		return '<div class="uaip-sm-front">' . $this->render_portal() . '</div>';
	}

	/**
	 * [uaip_member_login].
	 *
	 * @return string
	 */
	public function shortcode_login() {
		wp_enqueue_style( 'uaip-sm-front' );
		return '<div class="uaip-sm-front">' . $this->render_login_box() . '</div>';
	}

	/**
	 * Member Portal block.
	 *
	 * @return string
	 */
	public function block_portal() {
		return '<div ' . get_block_wrapper_attributes( array( 'class' => 'uaip-sm-front' ) ) . '>' . $this->render_portal() . '</div>';
	}

	/**
	 * Member Login block.
	 *
	 * @return string
	 */
	public function block_login() {
		return '<div ' . get_block_wrapper_attributes( array( 'class' => 'uaip-sm-front' ) ) . '>' . $this->render_login_box() . '</div>';
	}

	// ------------------------------------------------------------------------------------
	// Rendering.

	/**
	 * A message from the query string after a redirect.
	 *
	 * @return string HTML.
	 */
	private static function flash() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
		$msg   = isset( $_GET['uaip_sm_msg'] ) ? sanitize_key( wp_unslash( $_GET['uaip_sm_msg'] ) ) : '';
		$texts = array(
			'password'  => __( 'Your password has been changed.', 'uaip-simple-membership' ),
			'details'   => __( 'Your details have been saved.', 'uaip-simple-membership' ),
			'loggedout' => __( 'You have logged out.', 'uaip-simple-membership' ),
		);
		if ( ! isset( $texts[ $msg ] ) ) {
			return '';
		}
		return '<div class="uaip-sm-notice is-success" role="status"><p>' . esc_html( $texts[ $msg ] ) . '</p></div>';
	}

	/**
	 * Error list of a form.
	 *
	 * @param string $form Form name.
	 * @return string HTML.
	 */
	private static function error_box( $form ) {
		if ( empty( self::$errors[ $form ] ) ) {
			return '';
		}
		$items = '';
		foreach ( self::$errors[ $form ] as $message ) {
			$items .= '<li>' . wp_kses( $message, array( 'a' => array( 'href' => true ) ) ) . '</li>';
		}
		return '<div class="uaip-sm-notice is-error" role="alert"><ul>' . $items . '</ul></div>';
	}

	/**
	 * Error message under one input, and the attributes that point at it.
	 *
	 * @param string $form Form name.
	 * @param string $key  Field key.
	 * @param string $id   Input id.
	 * @return array{0:string,1:string} Attributes, message HTML.
	 */
	private static function field_error( $form, $key, $id ) {
		if ( empty( self::$errors[ $form ][ $key ] ) ) {
			return array( '', '' );
		}
		return array(
			' aria-invalid="true" aria-describedby="' . esc_attr( $id . '-error' ) . '"',
			'<span class="uaip-sm-error" id="' . esc_attr( $id . '-error' ) . '">' . esc_html( self::$errors[ $form ][ $key ] ) . '</span>',
		);
	}

	/**
	 * Login block / shortcode: the form, or who is logged in.
	 *
	 * @return string HTML.
	 */
	private function render_login_box() {
		if ( ! is_user_logged_in() ) {
			return self::flash() . $this->render_login_form();
		}
		$user   = wp_get_current_user();
		$portal = Uaip_Sm_Settings::portal_url();
		$html   = '<p>' . esc_html(
			/* translators: %s: the member's name. */
			sprintf( __( 'You are logged in as %s.', 'uaip-simple-membership' ), $user->display_name )
		) . '</p><p class="uaip-sm-actions">';
		if ( '' !== $portal ) {
			$html .= '<a class="wp-element-button" href="' . esc_url( $portal ) . '">' . esc_html__( 'Go to the member portal', 'uaip-simple-membership' ) . '</a> ';
		}
		$html .= '<a href="' . esc_url( wp_logout_url() ) . '">' . esc_html__( 'Log out', 'uaip-simple-membership' ) . '</a></p>';
		return $html;
	}

	/**
	 * The login form.
	 *
	 * @return string HTML.
	 */
	private function render_login_form() {
		$mode  = (string) Uaip_Sm_Settings::get( 'login_identifier' );
		$label = array(
			'both'      => __( 'Membership ID or email address', 'uaip-simple-membership' ),
			'member_no' => __( 'Membership ID', 'uaip-simple-membership' ),
			'email'     => __( 'Email address', 'uaip-simple-membership' ),
		);
		$id    = 'uaip-sm-log-' . wp_unique_id();
		ob_start();
		?>
		<form class="uaip-sm-form uaip-sm-login" method="post" action="<?php echo esc_url( self::here() ); ?>">
			<?php echo self::error_box( 'login' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built with esc_html/wp_kses. ?>
			<p>
				<label for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( isset( $label[ $mode ] ) ? $label[ $mode ] : $label['both'] ); ?></label>
				<input type="text" id="<?php echo esc_attr( $id ); ?>" name="log" value="<?php echo esc_attr( isset( self::$posted['log'] ) ? self::$posted['log'] : '' ); ?>" autocomplete="username" autocapitalize="off" spellcheck="false" required>
			</p>
			<p>
				<label for="<?php echo esc_attr( $id ); ?>-pwd"><?php esc_html_e( 'Password', 'uaip-simple-membership' ); ?></label>
				<input type="password" id="<?php echo esc_attr( $id ); ?>-pwd" name="pwd" autocomplete="current-password" required>
			</p>
			<p class="uaip-sm-check">
				<label><input type="checkbox" name="rememberme" value="1"> <?php esc_html_e( 'Remember me', 'uaip-simple-membership' ); ?></label>
			</p>
			<input type="hidden" name="uaip_sm_form" value="login">
			<?php wp_nonce_field( 'uaip_sm_login', '_uaip_sm_nonce', false ); ?>
			<p class="uaip-sm-actions">
				<button type="submit" class="wp-element-button"><?php esc_html_e( 'Log in', 'uaip-simple-membership' ); ?></button>
				<a href="<?php echo esc_url( wp_lostpassword_url() ); ?>"><?php esc_html_e( 'Forgot your password?', 'uaip-simple-membership' ); ?></a>
			</p>
		</form>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * The portal.
	 *
	 * @return string HTML.
	 */
	private function render_portal() {
		if ( ! is_user_logged_in() ) {
			return self::flash() . $this->render_login_form();
		}
		$user   = wp_get_current_user();
		$member = Uaip_Sm_Members::find_by_user( $user->ID );
		if ( ! $member ) {
			return '<p>' . esc_html__( 'Your account has no membership record. If you think this is wrong, please contact us.', 'uaip-simple-membership' ) . '</p>'
				. '<p><a href="' . esc_url( wp_logout_url() ) . '">' . esc_html__( 'Log out', 'uaip-simple-membership' ) . '</a></p>';
		}

		$head = $this->render_head( $member );
		if ( $member['must_change_password'] ) {
			return $head . '<div class="uaip-sm-panel"><h3>' . esc_html__( 'Choose your own password', 'uaip-simple-membership' ) . '</h3>'
				. '<p>' . esc_html__( 'You logged in with your first password. Please choose a new password before you continue.', 'uaip-simple-membership' ) . '</p>'
				. $this->render_password_form( $member, true ) . '</div>';
		}

		$tabs = array( 'overview' => __( 'Overview', 'uaip-simple-membership' ) );
		if ( Uaip_Sm_Settings::get( 'portal_details' ) ) {
			$tabs['details'] = __( 'My details', 'uaip-simple-membership' );
		}
		if ( Uaip_Sm_Settings::get( 'portal_certificates' ) ) {
			$tabs['certificates'] = __( 'Certificates', 'uaip-simple-membership' );
		}
		if ( Uaip_Sm_Settings::get( 'portal_password' ) ) {
			$tabs['password'] = __( 'Password', 'uaip-simple-membership' );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only selects which tab to show.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'overview';
		if ( isset( self::$errors['password'] ) ) {
			$tab = 'password';
		} elseif ( isset( self::$errors['details'] ) ) {
			$tab = 'details';
		}
		$tab = isset( $tabs[ $tab ] ) ? $tab : 'overview';

		$nav = '<nav class="uaip-sm-tabs" aria-label="' . esc_attr__( 'Member portal', 'uaip-simple-membership' ) . '"><ul>';
		foreach ( $tabs as $key => $label ) {
			$url  = 'overview' === $key ? self::here() : self::here( array( 'tab' => $key ) );
			$nav .= '<li><a href="' . esc_url( $url ) . '"' . ( $key === $tab ? ' aria-current="page"' : '' ) . '>' . esc_html( $label ) . '</a></li>';
		}
		$nav .= '</ul></nav>';

		if ( 'details' === $tab ) {
			$panel = $this->render_details( $member );
		} elseif ( 'certificates' === $tab ) {
			$panel = $this->render_certificates( $member );
		} elseif ( 'password' === $tab ) {
			$panel = '<h3>' . esc_html__( 'Change your password', 'uaip-simple-membership' ) . '</h3>' . $this->render_password_form( $member, false );
		} else {
			$panel = $this->render_overview( $member );
		}
		return $head . $nav . '<div class="uaip-sm-panel">' . $panel . '</div>';
	}

	/**
	 * Name, membership ID, log out link and any message.
	 *
	 * @param array<string,mixed> $member Member.
	 * @return string HTML.
	 */
	private function render_head( $member ) {
		$name    = Uaip_Sm_Members::value( $member, 'name' );
		$company = $member['parent_id'] ? Uaip_Sm_Members::parent_of( $member ) : null;
		$id_text = $company ? __( 'Login ID', 'uaip-simple-membership' ) : Uaip_Sm_Fields::label( Uaip_Sm_Fields::get( 'member_no' ) );
		$sub     = '<p class="uaip-sm-sub">' . esc_html( $id_text . ': ' . $member['member_no'] ) . '</p>';
		if ( $company ) {
			$sub .= '<p class="uaip-sm-sub">' . esc_html(
				sprintf(
					/* translators: 1: company name, 2: company membership ID. */
					$member['is_primary'] ? __( 'Primary contact of %1$s (%2$s)', 'uaip-simple-membership' ) : __( 'Staff of %1$s (%2$s)', 'uaip-simple-membership' ),
					Uaip_Sm_Members::value( $company, 'name' ),
					$company['member_no']
				)
			) . '</p>';
		}
		return self::flash()
			. '<header class="uaip-sm-head"><div><h2 class="uaip-sm-name">' . esc_html( $name ) . '</h2>'
			. $sub . '</div>'
			. '<a class="uaip-sm-logout" href="' . esc_url( wp_logout_url() ) . '">' . esc_html__( 'Log out', 'uaip-simple-membership' ) . '</a></header>';
	}

	/**
	 * Status, validity, amounts and numbers.
	 *
	 * @param array<string,mixed> $member Member.
	 * @return string HTML.
	 */
	private function render_overview( $member ) {
		$status = Uaip_Sm_Members::status( $member );
		$labels = Uaip_Sm_Fields::status_labels();
		$badge  = $labels[ $status ];
		$today  = current_time( 'Y-m-d' );
		$holder = self::holder( $member );
		$days   = $holder['valid_until'] ? (int) floor( ( strtotime( $holder['valid_until'] ) - strtotime( $today ) ) / DAY_IN_SECONDS ) : null;
		if ( 'active' === $status && null !== $days && $days <= 30 ) {
			$status = 'expiring';
			/* translators: %d: number of days. */
			$badge = 0 === $days ? __( 'Expires today', 'uaip-simple-membership' ) : sprintf( _n( 'Expires in %d day', 'Expires in %d days', $days, 'uaip-simple-membership' ), $days );
		}

		$rows = array(
			array( Uaip_Sm_Fields::label( Uaip_Sm_Fields::get( 'status' ) ), '<span class="uaip-sm-status is-' . esc_attr( $status ) . '">' . esc_html( $badge ) . '</span>' ),
		);
		$core = array( 'type', 'valid_until', 'joined_on' );
		foreach ( $core as $key ) {
			$field = Uaip_Sm_Fields::get( $key );
			if ( ! $field || 'admin' === $field['visibility'] ) {
				continue;
			}
			$value = Uaip_Sm_Members::value( $holder, $key );
			if ( 'valid_until' === $key && '' === $value ) {
				$text = __( 'No expiry', 'uaip-simple-membership' );
			} else {
				$text = Uaip_Sm_Fields::display( $field, $value );
			}
			if ( '' !== $text ) {
				$rows[] = array( Uaip_Sm_Fields::label( $field ), esc_html( $text ) );
			}
		}

		$owing = array();
		foreach ( self::visible_fields( $member ) as $field ) {
			$value = Uaip_Sm_Members::value( $field['_source'], $field['key'] );
			if ( 'number' === $field['type'] && '' !== $value ) {
				$rows[] = array( Uaip_Sm_Fields::label( $field ), esc_html( Uaip_Sm_Fields::display( $field, $value ) ) );
			}
			if ( 'money' === $field['type'] && (float) $value > 0 ) {
				$owing[] = array( Uaip_Sm_Fields::label( $field ), Uaip_Sm_Fields::display( $field, $value ) );
			}
		}

		$html = '';
		$note = '';
		if ( 'expired' === $status ) {
			/* translators: %s: date. */
			$note = sprintf( __( 'Your membership expired on %s. Please contact us to renew it.', 'uaip-simple-membership' ), Uaip_Sm_Fields::display( Uaip_Sm_Fields::get( 'valid_until' ), (string) $holder['valid_until'] ) );
		} elseif ( 'expiring' === $status ) {
			$note = __( 'Your membership is due for renewal soon.', 'uaip-simple-membership' );
		} elseif ( 'pending' === $status ) {
			$note = __( 'Your membership is waiting for approval.', 'uaip-simple-membership' );
		} elseif ( 'suspended' === $status ) {
			$note = __( 'Your membership is suspended. Please contact us.', 'uaip-simple-membership' );
		}
		if ( '' !== $note ) {
			$html .= '<div class="uaip-sm-notice is-warning"><p>' . esc_html( $note ) . '</p></div>';
		}

		$html .= '<dl class="uaip-sm-summary">';
		foreach ( $rows as $row ) {
			$html .= '<div><dt>' . esc_html( $row[0] ) . '</dt><dd>' . $row[1] . '</dd></div>';
		}
		$html .= '</dl>';

		if ( array() !== $owing ) {
			$html .= '<section class="uaip-sm-owing" aria-labelledby="uaip-sm-owing-title"><h3 id="uaip-sm-owing-title">' . esc_html__( 'Amount due', 'uaip-simple-membership' ) . '</h3><dl class="uaip-sm-summary">';
			foreach ( $owing as $row ) {
				$html .= '<div><dt>' . esc_html( $row[0] ) . '</dt><dd><strong>' . esc_html( $row[1] ) . '</strong></dd></div>';
			}
			$html .= '</dl>';
			$pay   = (string) Uaip_Sm_Settings::get( 'pay_instructions' );
			if ( '' !== $pay ) {
				$html .= '<div class="uaip-sm-pay">' . wpautop( wp_kses_post( $pay ) ) . '</div>';
			}
			$html .= '</section>';
		}
		return $html;
	}

	/**
	 * The member's certificates with download links.
	 *
	 * @param array<string,mixed> $member Member.
	 * @return string HTML.
	 */
	private function render_certificates( $member ) {
		$html = '<h3>' . esc_html__( 'Certificates', 'uaip-simple-membership' ) . '</h3>';
		if ( ! Uaip_Sm_Files::member_may_download( $member ) ) {
			return $html . '<div class="uaip-sm-notice is-warning"><p>' . esc_html__( 'Your certificates are available again once your membership is active.', 'uaip-simple-membership' ) . '</p></div>';
		}
		$files = Uaip_Sm_Files::for_member( (int) $member['id'] );
		if ( $member['parent_id'] ) {
			// Staff also get the company's certificates.
			foreach ( Uaip_Sm_Files::for_member( (int) $member['parent_id'] ) as $file ) {
				$file['_company'] = true;
				$files[]          = $file;
			}
		}
		if ( array() === $files ) {
			return $html . '<p>' . esc_html__( 'There are no certificates for you yet.', 'uaip-simple-membership' ) . '</p>';
		}
		$date  = Uaip_Sm_Fields::get( 'valid_until' );
		$today = current_time( 'Y-m-d' );
		$html .= '<ul class="uaip-sm-files">';
		foreach ( $files as $file ) {
			$facts = array();
			if ( '' !== (string) $file['cert_no'] ) {
				/* translators: %s: certificate number. */
				$facts[] = esc_html( sprintf( __( 'No. %s', 'uaip-simple-membership' ), $file['cert_no'] ) );
			}
			if ( ! empty( $file['issued_on'] ) ) {
				/* translators: %s: date. */
				$facts[] = esc_html( sprintf( __( 'Issued %s', 'uaip-simple-membership' ), Uaip_Sm_Fields::display( $date, (string) $file['issued_on'] ) ) );
			}
			if ( ! empty( $file['expires_on'] ) ) {
				$expired = $file['expires_on'] < $today;
				$facts[] = esc_html(
					sprintf(
						/* translators: %s: date. */
						$expired ? __( 'Expired %s', 'uaip-simple-membership' ) : __( 'Valid until %s', 'uaip-simple-membership' ),
						Uaip_Sm_Fields::display( $date, (string) $file['expires_on'] )
					)
				) . ( $expired ? ' <span class="uaip-sm-status is-expired">' . esc_html__( 'Expired', 'uaip-simple-membership' ) . '</span>' : '' );
			}
			$kind  = 'application/pdf' === $file['mime'] ? 'PDF' : strtoupper( (string) pathinfo( (string) $file['path'], PATHINFO_EXTENSION ) );
			if ( ! empty( $file['_company'] ) ) {
				$facts[] = esc_html__( 'Company certificate', 'uaip-simple-membership' );
			}
			$html .= '<li><div><strong>' . esc_html( $file['title'] ) . '</strong>'
				. ( array() !== $facts ? '<span class="uaip-sm-file-facts">' . implode( ' · ', $facts ) . '</span>' : '' ) . '</div>'
				. '<a class="wp-element-button" href="' . esc_url( Uaip_Sm_Files::url( (int) $file['id'] ) ) . '" download>'
				. esc_html__( 'Download', 'uaip-simple-membership' )
				. '<span class="screen-reader-text"> ' . esc_html( $file['title'] ) . '</span>'
				. ' <span class="uaip-sm-file-size">(' . esc_html( $kind . ', ' . size_format( (int) $file['size'] ) ) . ')</span></a></li>';
		}
		return $html . '</ul>';
	}

	/**
	 * Fields shown to the member; those they may change are a form.
	 *
	 * @param array<string,mixed> $member Member.
	 * @return string HTML.
	 */
	private function render_details( $member ) {
		$editable = wp_list_pluck( self::editable_fields( $member ), 'key' );
		$html     = '<h3>' . esc_html__( 'My details', 'uaip-simple-membership' ) . '</h3>' . self::error_box( 'details' );
		$list     = '';
		$inputs   = '';
		$company  = '';
		foreach ( self::visible_fields( $member ) as $field ) {
			$key = $field['key'];
			if ( in_array( $key, array( 'type', 'status', 'valid_until', 'joined_on' ), true ) ) {
				continue; // On the Overview tab.
			}
			if ( $field['_company'] ) {
				if ( 'heading' !== $field['type'] ) {
					$text     = Uaip_Sm_Fields::display( $field, Uaip_Sm_Members::value( $field['_source'], $key ), true );
					$company .= '<div><dt>' . esc_html( Uaip_Sm_Fields::label( $field ) ) . '</dt><dd>' . ( '' === $text ? '–' : esc_html( $text ) ) . '</dd></div>';
				}
				continue;
			}
			if ( 'heading' === $field['type'] ) {
				$list .= '</dl><h4>' . esc_html( Uaip_Sm_Fields::label( $field ) ) . '</h4><dl class="uaip-sm-summary">';
				continue;
			}
			$value = array_key_exists( $key, self::$posted ) ? self::$posted[ $key ] : Uaip_Sm_Members::value( $member, $key );
			if ( in_array( $key, $editable, true ) ) {
				$inputs .= $this->render_input( $field, $value );
				continue;
			}
			$text  = Uaip_Sm_Fields::display( $field, Uaip_Sm_Members::value( $member, $key ), true );
			$list .= '<div><dt>' . esc_html( Uaip_Sm_Fields::label( $field ) ) . '</dt><dd>' . ( '' === $text ? '<span aria-hidden="true">–</span><span class="screen-reader-text">' . esc_html__( 'none', 'uaip-simple-membership' ) . '</span>' : esc_html( $text ) ) . '</dd></div>';
		}
		$html .= str_replace( '<dl class="uaip-sm-summary"></dl>', '', '<dl class="uaip-sm-summary">' . $list . '</dl>' );
		if ( '' !== $company ) {
			$html .= '<h4>' . esc_html__( 'Company', 'uaip-simple-membership' ) . '</h4><dl class="uaip-sm-summary">' . $company . '</dl>';
		}

		if ( '' !== $inputs ) {
			$html .= '<form class="uaip-sm-form" method="post" action="' . esc_url( self::here( array( 'tab' => 'details' ) ) ) . '">'
				. '<h4>' . esc_html__( 'Keep these up to date', 'uaip-simple-membership' ) . '</h4>'
				. $inputs
				. '<input type="hidden" name="uaip_sm_form" value="details">'
				. wp_nonce_field( 'uaip_sm_details', '_uaip_sm_nonce', false, false )
				. '<p class="uaip-sm-actions"><button type="submit" class="wp-element-button">' . esc_html__( 'Save my details', 'uaip-simple-membership' ) . '</button></p></form>';
		}
		$html .= '<p class="uaip-sm-small">' . esc_html__( 'To correct anything else, please contact us.', 'uaip-simple-membership' ) . '</p>';
		return $html;
	}

	/**
	 * One input of the details form.
	 *
	 * @param array<string,mixed> $field Definition.
	 * @param string              $value Value.
	 * @return string HTML.
	 */
	private function render_input( $field, $value ) {
		$key              = $field['key'];
		$id               = 'uaip-sm-d-' . $key;
		$name             = 'uaip_sm[' . $key . ']';
		list( $aria, $err ) = self::field_error( 'details', $key, $id );
		$req              = $field['required'] ? ' required' : '';
		$label            = '<label for="' . esc_attr( $id ) . '">' . esc_html( Uaip_Sm_Fields::label( $field ) ) . '</label>';
		$help             = '' !== $field['help'] ? '<span class="uaip-sm-help">' . esc_html( $field['help'] ) . '</span>' : '';

		switch ( $field['type'] ) {
			case 'textarea':
				$control = '<textarea id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" rows="3"' . $aria . $req . '>' . esc_textarea( $value ) . '</textarea>';
				break;
			case 'select':
				$control = '<select id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '"' . $aria . $req . '>' . ( $field['required'] ? '' : '<option value=""></option>' );
				foreach ( $field['options'] as $opt ) {
					$control .= '<option value="' . esc_attr( $opt ) . '"' . selected( $value, $opt, false ) . '>' . esc_html( $opt ) . '</option>';
				}
				$control .= '</select>';
				break;
			case 'checkbox':
				return '<p class="uaip-sm-check"><label><input type="checkbox" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="1"' . checked( $value, '1', false ) . $aria . '> ' . esc_html( Uaip_Sm_Fields::label( $field ) ) . '</label>' . $help . $err . '</p>';
			default:
				$types        = array(
					'email'  => 'email',
					'url'    => 'url',
					'phone'  => 'tel',
					'date'   => 'date',
					'number' => 'number',
				);
				$type         = isset( $types[ $field['type'] ] ) ? $types[ $field['type'] ] : 'text';
				$autocomplete = array(
					'email' => 'email',
					'phone' => 'tel',
				);
				$extra        = isset( $autocomplete[ $field['type'] ] ) ? ' autocomplete="' . $autocomplete[ $field['type'] ] . '"' : '';
				$extra       .= 'number' === $type ? ' step="any"' : '';
				$control      = '<input type="' . esc_attr( $type ) . '" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '"' . $extra . $aria . $req . '>';
		}
		return '<p>' . $label . $control . $help . $err . '</p>';
	}

	/**
	 * Change-password form.
	 *
	 * @param array<string,mixed> $member Member.
	 * @param bool                $forced First change after logging in with the first password.
	 * @return string HTML.
	 */
	private function render_password_form( $member, $forced ) {
		$fields = array(
			'current_password' => array( $forced ? __( 'First password (the one you just used)', 'uaip-simple-membership' ) : __( 'Current password', 'uaip-simple-membership' ), 'current-password' ),
			'new_password'     => array( __( 'New password', 'uaip-simple-membership' ), 'new-password' ),
			'confirm_password' => array( __( 'New password again', 'uaip-simple-membership' ), 'new-password' ),
		);
		$html   = self::error_box( 'password' ) . '<form class="uaip-sm-form" method="post" action="' . esc_url( self::here( array( 'tab' => 'password' ) ) ) . '">'
			// Lets password managers save the new password under the right login.
			. '<input type="text" name="username" value="' . esc_attr( (string) $member['member_no'] ) . '" autocomplete="username" hidden readonly>';
		foreach ( $fields as $key => $def ) {
			$id                 = 'uaip-sm-' . str_replace( '_', '-', $key );
			list( $aria, $err ) = self::field_error( 'password', $key, $id );
			$hint               = '';
			if ( 'new_password' === $key ) {
				$hint = '<span class="uaip-sm-help" id="' . esc_attr( $id ) . '-hint">' . esc_html(
					/* translators: %d: minimum number of characters. */
					sprintf( __( 'At least %d characters. Not your membership ID or identity number.', 'uaip-simple-membership' ), self::MIN_PASSWORD )
				) . '</span>';
				$aria = '' === $aria ? ' aria-describedby="' . esc_attr( $id ) . '-hint"' : str_replace( 'aria-describedby="', 'aria-describedby="' . esc_attr( $id ) . '-hint ', $aria );
			}
			$html .= '<p><label for="' . esc_attr( $id ) . '">' . esc_html( $def[0] ) . '</label>'
				. '<input type="password" id="' . esc_attr( $id ) . '" name="' . esc_attr( $key ) . '" autocomplete="' . esc_attr( $def[1] ) . '"' . ( 'current_password' !== $key ? ' minlength="' . (int) self::MIN_PASSWORD . '"' : '' ) . ' required' . $aria . '>'
				. $hint . $err . '</p>';
		}
		$html .= '<input type="hidden" name="uaip_sm_form" value="password">'
			. wp_nonce_field( 'uaip_sm_password', '_uaip_sm_nonce', false, false )
			. '<p class="uaip-sm-actions"><button type="submit" class="wp-element-button">' . esc_html__( 'Change password', 'uaip-simple-membership' ) . '</button></p></form>';
		return $html;
	}
}
