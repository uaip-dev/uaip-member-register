<?php
/**
 * Membership → Members (the list, bulk actions, delete confirmation) and the Add / Edit
 * member screen. Forms post back to their own screen and are handled on its load hook, so
 * a failed save shows the form again with what was typed.
 *
 * @package UaipSimpleMembership
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The Members screens.
 */
final class Uaip_Sm_Members_Page {

	const EDIT_SLUG    = 'uaip-sm-member';
	const SAVE_NONCE   = 'uaip_sm_save_member';
	const DELETE_NONCE = 'uaip_sm_delete_members';

	/**
	 * Field errors from the last save (key => message).
	 *
	 * @var array<string,string>
	 */
	private $errors = array();

	/**
	 * Submitted values when a save failed.
	 *
	 * @var array<string,string>|null
	 */
	private $posted = null;

	/**
	 * The list table, created on the list screen's load hook.
	 *
	 * @var Uaip_Sm_Members_Table|null
	 */
	private $table = null;

	/**
	 * Registers hooks.
	 */
	public function register_hooks() {
		add_action( 'admin_menu', array( $this, 'add_pages' ), 10 );
		add_filter( 'set_screen_option_' . Uaip_Sm_Members_Table::PER_PAGE_OPTION, array( $this, 'save_per_page' ), 10, 3 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	/**
	 * URL of the edit screen (0 = add new).
	 *
	 * @param int $id Member id.
	 * @return string
	 */
	public static function edit_url( $id = 0 ) {
		$url = admin_url( 'admin.php?page=' . self::EDIT_SLUG );
		return $id ? add_query_arg( 'id', (int) $id, $url ) : $url;
	}

	/**
	 * URL of the delete confirmation for some members.
	 *
	 * @param int[] $ids Member ids.
	 * @return string
	 */
	public static function delete_url( $ids ) {
		return wp_nonce_url(
			add_query_arg(
				array(
					'view'   => 'delete',
					'member' => array_map( 'intval', $ids ),
				),
				admin_url( 'admin.php?page=' . Uaip_Sm_Admin_Menu::SLUG )
			),
			self::DELETE_NONCE
		);
	}

	/**
	 * Adds the Members and Add Member screens.
	 */
	public function add_pages() {
		$list = add_menu_page(
			__( 'Members', 'uaip-simple-membership' ),
			__( 'Membership', 'uaip-simple-membership' ),
			Uaip_Sm_Install::CAP_VIEW,
			Uaip_Sm_Admin_Menu::SLUG,
			array( $this, 'render_list' ),
			'dashicons-id-alt',
			71
		);
		add_submenu_page( Uaip_Sm_Admin_Menu::SLUG, __( 'Members', 'uaip-simple-membership' ), __( 'Members', 'uaip-simple-membership' ), Uaip_Sm_Install::CAP_VIEW, Uaip_Sm_Admin_Menu::SLUG, array( $this, 'render_list' ) );

		// Viewers open member records read-only through the same screen, without an
		// "Add Member" menu item.
		$can_manage = current_user_can( Uaip_Sm_Install::CAP_MANAGE );
		$edit       = add_submenu_page(
			$can_manage ? Uaip_Sm_Admin_Menu::SLUG : '',
			__( 'Add Member', 'uaip-simple-membership' ),
			__( 'Add Member', 'uaip-simple-membership' ),
			Uaip_Sm_Install::CAP_VIEW,
			self::EDIT_SLUG,
			array( $this, 'render_edit' )
		);
		if ( $list ) {
			add_action( 'load-' . $list, array( $this, 'load_list' ) );
		}
		if ( $edit ) {
			add_action( 'load-' . $edit, array( $this, 'load_edit' ) );
		}
	}

	/**
	 * Loads the small script of the edit screen.
	 *
	 * @param string $hook_suffix Current screen.
	 */
	public function enqueue( $hook_suffix ) {
		$hook_suffix = (string) $hook_suffix;
		if ( substr( $hook_suffix, -strlen( self::EDIT_SLUG ) ) !== self::EDIT_SLUG ) {
			return;
		}
		$js = 'build/admin/index.js';
		if ( is_readable( UAIP_SM_DIR . $js ) ) {
			wp_enqueue_script( 'uaip-sm-admin', UAIP_SM_URL . $js, array(), (string) filemtime( UAIP_SM_DIR . $js ), array( 'in_footer' => true ) );
		}
	}

	/**
	 * Keeps the Screen Options "per page" value.
	 *
	 * @param mixed  $status Default (false).
	 * @param string $option Option name.
	 * @param mixed  $value  Submitted value.
	 * @return mixed
	 */
	public function save_per_page( $status, $option, $value ) {
		return Uaip_Sm_Members_Table::PER_PAGE_OPTION === $option ? max( 1, min( 500, (int) $value ) ) : $status;
	}

	// ----------------------------------------------------------------------------------
	// List.

	/**
	 * List screen: screen options, bulk actions and deletions, before any output.
	 */
	public function load_list() {
		$screen = get_current_screen();
		add_filter(
			'manage_' . $screen->id . '_columns',
			static function () {
				return Uaip_Sm_Members_Table::all_columns();
			}
		);
		add_screen_option(
			'per_page',
			array(
				'default' => 20,
				'option'  => Uaip_Sm_Members_Table::PER_PAGE_OPTION,
			)
		);
		$this->table = new Uaip_Sm_Members_Table();

		if ( isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' === $_SERVER['REQUEST_METHOD'] && isset( $_POST['uaip_sm_confirm_delete'] ) ) {
			$this->handle_delete();
			return;
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- checked below once an action is present.
		$action = isset( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : '-1';
		if ( '-1' === $action && isset( $_REQUEST['action2'] ) ) {
			$action = sanitize_key( wp_unslash( $_REQUEST['action2'] ) );
		}
		if ( ! empty( $_REQUEST['uaip_sm_add_number'] ) ) {
			$action = 'add_number';
		}
		$ids = isset( $_REQUEST['member'] ) ? array_filter( array_map( 'intval', (array) wp_unslash( $_REQUEST['member'] ) ) ) : array();
		// phpcs:enable
		if ( '-1' === $action || '' === $action || array() === $ids ) {
			if ( ! empty( $_GET['_wp_http_referer'] ) && isset( $_SERVER['REQUEST_URI'] ) ) {
				// Filter submits carry the referer; drop it like core list screens do.
				wp_safe_redirect( remove_query_arg( array( '_wp_http_referer', '_wpnonce', 'action', 'action2' ), esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) ) );
				exit;
			}
			return;
		}
		if ( ! current_user_can( Uaip_Sm_Install::CAP_MANAGE ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to change members.', 'uaip-simple-membership' ), 403 );
		}
		check_admin_referer( 'bulk-members' );

		if ( 'delete' === $action ) {
			wp_safe_redirect( self::delete_url( $ids ) );
			exit;
		}
		if ( 'add_number' === $action ) {
			$this->add_number( $ids );
		}
		if ( 'export' === $action ) {
			Uaip_Sm_Exporter::download( array( 'ids' => $ids ) );
		}
		$statuses = array(
			'activate' => 'active',
			'pending'  => 'pending',
			'suspend'  => 'suspended',
		);
		$done     = 0;
		foreach ( $ids as $id ) {
			$member = Uaip_Sm_Members::get( $id );
			if ( ! $member ) {
				continue;
			}
			if ( isset( $statuses[ $action ] ) ) {
				$result = Uaip_Sm_Members::save( array( 'status' => $statuses[ $action ] ), $id );
			} elseif ( 'send_link' === $action ) {
				$result = Uaip_Sm_Members::send_password_link( $id );
			} elseif ( 'renew' === $action ) {
				$until = Uaip_Sm_Types::renewed_until( (string) $member['type'], $member['valid_until'] );
				if ( null === $until ) {
					continue;
				}
				$result = Uaip_Sm_Members::save( array( 'valid_until' => $until ), $id );
			} else {
				continue;
			}
			$done += is_wp_error( $result ) ? 0 : 1;
		}
		$codes = array(
			'renew'     => 'renewed',
			'send_link' => 'links',
		);
		$this->redirect_list( isset( $codes[ $action ] ) ? $codes[ $action ] : 'status', $done );
	}

	/**
	 * Adds an amount to a number field of the ticked members (e.g. CEU points).
	 *
	 * @param int[] $ids Members.
	 */
	private function add_number( $ids ) {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- the bulk nonce was checked by the caller.
		$key    = isset( $_REQUEST['add_field'] ) ? sanitize_key( wp_unslash( $_REQUEST['add_field'] ) ) : '';
		$amount = isset( $_REQUEST['add_amount'] ) ? str_replace( ',', '.', sanitize_text_field( wp_unslash( $_REQUEST['add_amount'] ) ) ) : '';
		// phpcs:enable
		$field = Uaip_Sm_Fields::get( $key );
		if ( ! $field || 'number' !== $field['type'] || ! is_numeric( $amount ) || 0.0 === (float) $amount ) {
			$this->redirect_list( 'add_invalid', 0 );
		}
		$done = 0;
		foreach ( $ids as $id ) {
			$member = Uaip_Sm_Members::get( $id );
			if ( ! $member ) {
				continue;
			}
			$new    = (float) Uaip_Sm_Members::value( $member, $key ) + (float) $amount;
			$result = Uaip_Sm_Members::save(
				array( $key => (string) round( $new, 4 ) ),
				$id,
				array(
					'log_details' => array(
						'amount' => $amount,
						'label'  => Uaip_Sm_Fields::label( $field ),
					),
				)
			);
			$done  += is_wp_error( $result ) ? 0 : 1;
		}
		$this->redirect_list( 'added', $done );
	}

	/**
	 * Back to the list with a message.
	 *
	 * @param string $msg   Message code.
	 * @param int    $count Number of members affected.
	 */
	private function redirect_list( $msg, $count ) {
		wp_safe_redirect(
			add_query_arg(
				array(
					'uaip_sm_msg' => $msg,
					'n'           => (int) $count,
				),
				admin_url( 'admin.php?page=' . Uaip_Sm_Admin_Menu::SLUG )
			)
		);
		exit;
	}

	/**
	 * Deletes the confirmed members.
	 */
	private function handle_delete() {
		if ( ! current_user_can( Uaip_Sm_Install::CAP_MANAGE ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to delete members.', 'uaip-simple-membership' ), 403 );
		}
		check_admin_referer( self::DELETE_NONCE . '_confirm' );
		$ids         = isset( $_POST['member'] ) ? array_filter( array_map( 'intval', (array) wp_unslash( $_POST['member'] ) ) ) : array();
		$delete_user = ! empty( $_POST['delete_user'] );
		$done        = 0;
		foreach ( $ids as $id ) {
			$done += is_wp_error( Uaip_Sm_Members::delete( $id, $delete_user ) ) ? 0 : 1;
		}
		$this->redirect_list( 'deleted', $done );
	}

	/**
	 * Members list (or the delete confirmation).
	 */
	public function render_list() {
		if ( ! current_user_can( Uaip_Sm_Install::CAP_VIEW ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to view members.', 'uaip-simple-membership' ) );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the confirmation is checked below.
		if ( isset( $_GET['view'] ) && 'delete' === $_GET['view'] ) {
			$this->render_delete_confirm();
			return;
		}
		$this->table->prepare_items();
		?>
		<div class="wrap uaip-sm-wrap">
			<h1 class="wp-heading-inline"><?php esc_html_e( 'Members', 'uaip-simple-membership' ); ?></h1>
			<?php if ( current_user_can( Uaip_Sm_Install::CAP_MANAGE ) ) : ?>
				<a href="<?php echo esc_url( self::edit_url() ); ?>" class="page-title-action"><?php esc_html_e( 'Add Member', 'uaip-simple-membership' ); ?></a>
			<?php endif; ?>
			<hr class="wp-header-end">
			<?php $this->list_notice(); ?>
			<?php
			if ( Uaip_Sm_Samples::register_empty() ) {
				Uaip_Sm_Start::render_panel();
			}
			?>
			<?php $this->table->views(); ?>
			<form method="get">
				<input type="hidden" name="page" value="<?php echo esc_attr( Uaip_Sm_Admin_Menu::SLUG ); ?>">
				<?php
				// phpcs:disable WordPress.Security.NonceVerification.Recommended -- keeps the current filter.
				if ( ! empty( $_GET['member_status'] ) ) {
					printf( '<input type="hidden" name="member_status" value="%s">', esc_attr( sanitize_key( wp_unslash( $_GET['member_status'] ) ) ) );
				}
				// phpcs:enable
				$this->table->search_box( __( 'Search members', 'uaip-simple-membership' ), 'uaip-sm-search' );
				$this->table->display();
				?>
			</form>
		</div>
		<?php
	}

	/**
	 * Message after a bulk action or delete.
	 */
	private function list_notice() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display only.
		$msg = isset( $_GET['uaip_sm_msg'] ) ? sanitize_key( wp_unslash( $_GET['uaip_sm_msg'] ) ) : '';
		$n   = isset( $_GET['n'] ) ? (int) $_GET['n'] : 0;
		// phpcs:enable
		$texts = array(
			/* translators: %s: number of members. */
			'deleted' => _n( '%s member deleted.', '%s members deleted.', $n, 'uaip-simple-membership' ),
			/* translators: %s: number of members. */
			'status'  => _n( 'Status changed for %s member.', 'Status changed for %s members.', $n, 'uaip-simple-membership' ),
			/* translators: %s: number of members. */
			'renewed' => _n( '%s member renewed.', '%s members renewed.', $n, 'uaip-simple-membership' ),
			/* translators: %s: number of members. */
			'links'   => _n( 'Set-password link emailed to %s member.', 'Set-password link emailed to %s members.', $n, 'uaip-simple-membership' ),
			/* translators: %s: number of members. */
			'added'   => _n( 'Added for %s member.', 'Added for %s members.', $n, 'uaip-simple-membership' ),
		);
		if ( 'add_invalid' === $msg ) {
			echo '<div class="notice notice-error is-dismissible"><p>' . esc_html__( 'Enter an amount (not 0) and choose a number field.', 'uaip-simple-membership' ) . '</p></div>';
		}
		if ( isset( $texts[ $msg ] ) ) {
			printf( '<div class="notice notice-success is-dismissible"><p>%s</p></div>', esc_html( sprintf( $texts[ $msg ], number_format_i18n( $n ) ) ) );
		}
	}

	/**
	 * "Delete these members?" with the choice to delete their WordPress accounts too.
	 */
	private function render_delete_confirm() {
		if ( ! current_user_can( Uaip_Sm_Install::CAP_MANAGE ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to delete members.', 'uaip-simple-membership' ) );
		}
		check_admin_referer( self::DELETE_NONCE );
		$ids     = isset( $_GET['member'] ) ? array_filter( array_map( 'intval', (array) wp_unslash( $_GET['member'] ) ) ) : array();
		$members = array_filter( array_map( array( 'Uaip_Sm_Members', 'get' ), $ids ) );
		?>
		<div class="wrap uaip-sm-wrap">
			<h1><?php esc_html_e( 'Delete members', 'uaip-simple-membership' ); ?></h1>
			<?php if ( array() === $members ) : ?>
				<p><?php esc_html_e( 'No members selected.', 'uaip-simple-membership' ); ?></p>
			<?php else : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin.php?page=' . Uaip_Sm_Admin_Menu::SLUG ) ); ?>">
					<?php wp_nonce_field( self::DELETE_NONCE . '_confirm' ); ?>
					<p><?php echo esc_html( _n( 'This member record will be deleted, with its field values and file entries:', 'These member records will be deleted, with their field values and file entries:', count( $members ), 'uaip-simple-membership' ) ); ?></p>
					<ul class="ul-disc">
						<?php foreach ( $members as $m ) : ?>
							<li>
								<input type="hidden" name="member[]" value="<?php echo (int) $m['id']; ?>">
								<strong><?php echo esc_html( $m['member_no'] ); ?></strong> <?php echo esc_html( Uaip_Sm_Members::value( $m, 'name' ) ); ?>
								<?php
								$n_staff = count( Uaip_Sm_Members::staff_of( (int) $m['id'] ) );
								if ( $n_staff ) {
									/* translators: %d: number of staff logins. */
									echo ' ' . esc_html( sprintf( _n( '(and its %d staff login)', '(and its %d staff logins)', $n_staff, 'uaip-simple-membership' ), $n_staff ) );
								}
								?>
							</li>
						<?php endforeach; ?>
					</ul>
					<p>
						<label><input type="checkbox" name="delete_user" value="1" checked> <?php esc_html_e( 'Also delete their WordPress user accounts', 'uaip-simple-membership' ); ?></label>
					</p>
					<p class="description"><?php esc_html_e( 'Accounts that can do more than log in to the member portal (editors, administrators, membership staff) are never deleted here; they only lose the member role.', 'uaip-simple-membership' ); ?></p>
					<p>
						<input type="hidden" name="uaip_sm_confirm_delete" value="1">
						<?php submit_button( __( 'Delete', 'uaip-simple-membership' ), 'primary', 'submit', false ); ?>
						<a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=' . Uaip_Sm_Admin_Menu::SLUG ) ); ?>"><?php esc_html_e( 'Cancel', 'uaip-simple-membership' ); ?></a>
					</p>
				</form>
			<?php endif; ?>
		</div>
		<?php
	}

	// ----------------------------------------------------------------------------------
	// Add / edit.

	/**
	 * Saves the member form before output.
	 */
	public function load_edit() {
		if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== $_SERVER['REQUEST_METHOD'] ) {
			return;
		}
		if ( ! current_user_can( Uaip_Sm_Install::CAP_MANAGE ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to change members.', 'uaip-simple-membership' ), 403 );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked inside.
		if ( ! empty( $_POST['uaip_sm_staff_primary'] ) && ! empty( $_POST['member_id'] ) ) {
			check_admin_referer( 'uaip_sm_staff' );
			$company = absint( $_POST['member_id'] );
			$staff   = Uaip_Sm_Members::get( absint( $_POST['uaip_sm_staff_primary'] ) );
			if ( $staff && (int) $staff['parent_id'] === $company ) {
				Uaip_Sm_Members::set_primary( (int) $staff['id'] );
			}
			wp_safe_redirect( add_query_arg( 'uaip_sm_msg', 'primary', self::edit_url( $company ) ) . '#uaip-sm-staff' );
			exit;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- files_action() checks its own nonce.
		if ( ! empty( $_POST['uaip_sm_files_action'] ) && ! empty( $_POST['member_id'] ) ) {
			$this->files_action( absint( $_POST['member_id'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
			return;
		}
		check_admin_referer( self::SAVE_NONCE );
		$id = isset( $_POST['member_id'] ) ? (int) $_POST['member_id'] : 0;

		if ( $id && ! empty( $_POST['uaip_sm_account'] ) ) {
			$this->account_action( $id, sanitize_key( wp_unslash( $_POST['uaip_sm_account'] ) ) );
			return;
		}

		$input = array();
		// Sanitised here (keeping line breaks for multi-line fields), then checked per field type.
		$raw = isset( $_POST['uaip_sm'] ) && is_array( $_POST['uaip_sm'] ) ? map_deep( wp_unslash( $_POST['uaip_sm'] ), 'sanitize_textarea_field' ) : array();
		foreach ( Uaip_Sm_Fields::all() as $field ) {
			if ( 'heading' !== $field['type'] && isset( $raw[ $field['key'] ] ) && is_scalar( $raw[ $field['key'] ] ) ) {
				$input[ $field['key'] ] = (string) $raw[ $field['key'] ];
			}
		}

		$opts = array();
		if ( ! $id ) {
			$password          = isset( $_POST['first_password'] ) ? sanitize_key( wp_unslash( $_POST['first_password'] ) ) : 'none';
			$opts['password']  = in_array( $password, Uaip_Sm_Members::PASSWORD_CHOICES, true ) ? $password : 'none';
			$opts['parent_id'] = isset( $_POST['parent_id'] ) ? absint( $_POST['parent_id'] ) : 0;
			// A new member without an end date gets the type's default validity.
			if ( empty( $input['valid_until'] ) && isset( $input['type'] ) ) {
				$from                 = Uaip_Sm_Fields::parse_date( isset( $input['joined_on'] ) ? $input['joined_on'] : '' );
				$until                = Uaip_Sm_Types::valid_until( $input['type'], $from ? $from : current_time( 'Y-m-d' ) );
				$input['valid_until'] = null === $until ? '' : $until;
			}
		}

		$result = Uaip_Sm_Members::save( $input, $id, $opts );
		if ( is_wp_error( $result ) ) {
			$data         = (array) $result->get_error_data();
			$this->errors = isset( $data['errors'] ) ? (array) $data['errors'] : array( '_' => $result->get_error_message() );
			$this->posted = $input;
			return;
		}
		$saved = Uaip_Sm_Members::get( (int) $result );
		if ( $saved && $saved['parent_id'] && ! empty( $_POST['uaip_sm_primary'] ) && ! $saved['is_primary'] ) {
			Uaip_Sm_Members::set_primary( (int) $saved['id'] );
		}
		wp_safe_redirect( add_query_arg( 'uaip_sm_msg', $id ? 'updated' : 'created', self::edit_url( (int) $result ) ) );
		exit;
	}

	/**
	 * Login buttons of the edit screen: back to the first password, email a link, unlock.
	 *
	 * @param int    $id     Member id.
	 * @param string $action Button value.
	 */
	private function account_action( $id, $action ) {
		$member = Uaip_Sm_Members::get( $id );
		if ( ! $member ) {
			return;
		}
		if ( 'reset_initial' === $action ) {
			$result = Uaip_Sm_Members::reset_to_initial( $id );
		} elseif ( 'send_link' === $action ) {
			$result = Uaip_Sm_Members::send_password_link( $id );
		} elseif ( 'unlock' === $action && $member['user_id'] ) {
			Uaip_Sm_Login::clear_account( (int) $member['user_id'] );
			$result = true;
		} else {
			return;
		}
		if ( is_wp_error( $result ) ) {
			$this->errors = array( '_account' => $result->get_error_message() );
			return;
		}
		$codes = array(
			'reset_initial' => 'reset',
			'send_link'     => 'link',
			'unlock'        => 'unlocked',
		);
		wp_safe_redirect( add_query_arg( 'uaip_sm_msg', $codes[ $action ], self::edit_url( $id ) ) );
		exit;
	}

	/**
	 * The member form.
	 */
	public function render_edit() {
		if ( ! current_user_can( Uaip_Sm_Install::CAP_VIEW ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to view members.', 'uaip-simple-membership' ) );
		}
		// phpcs:ignore WordPress.Security.NonceVerification -- the id only selects which record to show.
		$id     = isset( $_REQUEST['id'] ) ? (int) $_REQUEST['id'] : ( isset( $_POST['member_id'] ) ? (int) $_POST['member_id'] : 0 );
		$member = $id ? Uaip_Sm_Members::get( $id ) : null;
		if ( $id && ! $member ) {
			wp_die( esc_html__( 'That member record no longer exists.', 'uaip-simple-membership' ) );
		}
		$can_edit = current_user_can( Uaip_Sm_Install::CAP_MANAGE );
		if ( ! $member && ! $can_edit ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to add members.', 'uaip-simple-membership' ) );
		}
		// The company of a staff login (existing, or the one a new staff login is added to).
		// phpcs:ignore WordPress.Security.NonceVerification -- only selects the company to show.
		$company_id = $member ? (int) $member['parent_id'] : ( isset( $_REQUEST['company'] ) ? absint( $_REQUEST['company'] ) : ( isset( $_POST['parent_id'] ) ? absint( $_POST['parent_id'] ) : 0 ) );
		$company    = $company_id ? Uaip_Sm_Members::get( $company_id ) : null;
		if ( $company && ( $company['parent_id'] || ! Uaip_Sm_Types::is_company( (string) $company['type'] ) ) ) {
			$company = null;
		}
		$role = $member ? Uaip_Sm_Members::role_of( $member ) : ( $company ? 'staff' : '' );
		if ( $member && $can_edit ) {
			$this->log_sensitive_view( $member );
		}

		$value = function ( $key ) use ( $member, $company ) {
			if ( null !== $this->posted ) {
				return isset( $this->posted[ $key ] ) ? (string) $this->posted[ $key ] : '';
			}
			if ( $member ) {
				return Uaip_Sm_Members::value( $member, $key );
			}
			if ( $company && 'member_no' === $key ) {
				return Uaip_Sm_Members::next_staff_number( $company );
			}
			if ( 'joined_on' === $key ) {
				return current_time( 'Y-m-d' );
			}
			if ( 'status' === $key ) {
				return 'active';
			}
			return '';
		};
		$type_now = $company ? (string) $company['type'] : $value( 'type' );
		$types    = Uaip_Sm_Types::all();
		if ( '' === $type_now && array() !== $types ) {
			$type_now = $types[0]['key'];
		}
		$title = $member
			/* translators: %s: membership ID. */
			? sprintf( $can_edit ? __( 'Edit Member %s', 'uaip-simple-membership' ) : __( 'Member %s', 'uaip-simple-membership' ), $member['member_no'] )
			: ( $company
				/* translators: %s: company name. */
				? sprintf( __( 'Add Staff Login to %s', 'uaip-simple-membership' ), Uaip_Sm_Members::value( $company, 'name' ) )
				: __( 'Add Member', 'uaip-simple-membership' ) );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
		$msg = isset( $_GET['uaip_sm_msg'] ) ? sanitize_key( wp_unslash( $_GET['uaip_sm_msg'] ) ) : '';
		?>
		<div class="wrap uaip-sm-wrap">
			<h1 class="wp-heading-inline"><?php echo esc_html( $title ); ?></h1>
			<?php if ( $member && $can_edit ) : ?>
				<a href="<?php echo esc_url( self::edit_url() ); ?>" class="page-title-action"><?php esc_html_e( 'Add Member', 'uaip-simple-membership' ); ?></a>
			<?php endif; ?>
			<hr class="wp-header-end">
			<?php if ( 'created' === $msg ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Member added.', 'uaip-simple-membership' ); ?></p></div>
			<?php elseif ( 'updated' === $msg ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Member saved.', 'uaip-simple-membership' ); ?></p></div>
			<?php elseif ( 'reset' === $msg ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'The password is back to the first password. The member was logged out and must choose a new password at the next login.', 'uaip-simple-membership' ); ?></p></div>
			<?php elseif ( 'link' === $msg ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'A set-password link was emailed to the member.', 'uaip-simple-membership' ); ?></p></div>
			<?php elseif ( 'unlocked' === $msg ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'The member can try to log in again.', 'uaip-simple-membership' ); ?></p></div>
			<?php elseif ( 'cert_added' === $msg ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Certificate added. The member can download it in the portal.', 'uaip-simple-membership' ); ?></p></div>
			<?php elseif ( 'cert_added_notified' === $msg ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Certificate added, and the member was emailed.', 'uaip-simple-membership' ); ?></p></div>
			<?php elseif ( 'primary' === $msg ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Primary contact changed.', 'uaip-simple-membership' ); ?></p></div>
			<?php elseif ( 'cert_deleted' === $msg ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Certificate deleted.', 'uaip-simple-membership' ); ?></p></div>
			<?php endif; ?>
			<?php if ( array() !== $this->errors ) : ?>
				<div class="notice notice-error" id="uaip-sm-errors" tabindex="-1">
					<p><?php esc_html_e( 'The member was not saved:', 'uaip-simple-membership' ); ?></p>
					<ul class="ul-disc">
						<?php foreach ( $this->errors as $key => $error ) : ?>
							<li>
								<?php if ( '_' !== $key[0] ) : ?>
									<a href="#uaip-sm-<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $error ); ?></a>
								<?php else : ?>
									<?php echo esc_html( $error ); ?>
								<?php endif; ?>
							</li>
						<?php endforeach; ?>
					</ul>
				</div>
			<?php endif; ?>

			<form method="post" action="<?php echo esc_url( $member ? self::edit_url( (int) $member['id'] ) : self::edit_url() ); ?>" novalidate>
				<?php wp_nonce_field( self::SAVE_NONCE ); ?>
				<input type="hidden" name="member_id" value="<?php echo $member ? (int) $member['id'] : 0; ?>">
				<?php if ( ! $member && $company ) : ?>
					<input type="hidden" name="parent_id" value="<?php echo (int) $company['id']; ?>">
				<?php endif; ?>
				<fieldset <?php disabled( ! $can_edit ); ?> class="uaip-sm-member-form">
				<div id="poststuff">
					<div id="post-body" class="metabox-holder columns-2">
						<div id="post-body-content">
							<?php $this->render_main_fields( $value, $type_now, ! $can_edit, $role ); ?>
						</div>
						<div id="postbox-container-1" class="postbox-container">
							<?php
							if ( 'staff' === $role ) {
								$this->render_staff_box( $member, $company, $value, $can_edit );
							} else {
								$this->render_membership_box( $member, $value, $type_now, $types, $can_edit );
							}
							$this->render_account_box( $member, $can_edit, $role );
							if ( $member ) {
								$this->render_activity_box( $member );
							}
							?>
						</div>
					</div>
				</div>
				</fieldset>
			</form>
			<?php
			if ( $member && 'company' === $role ) {
				$this->render_staff_panel( $member, $can_edit );
			}
			if ( $member ) {
				$this->render_certificates( $member, $can_edit );
			}
			?>
		</div>
		<?php
	}

	/**
	 * Records that someone opened a member whose sensitive values are shown unmasked
	 * (at most once an hour per viewer and member).
	 *
	 * @param array<string,mixed> $member Member.
	 */
	private function log_sensitive_view( $member ) {
		$has = false;
		foreach ( Uaip_Sm_Fields::value_fields() as $field ) {
			if ( ! empty( $field['sensitive'] ) && '' !== Uaip_Sm_Members::value( $member, $field['key'] ) ) {
				$has = true;
				break;
			}
		}
		$key = 'uaip_sm_viewed_' . get_current_user_id() . '_' . (int) $member['id'];
		if ( $has && ! get_transient( $key ) ) {
			set_transient( $key, 1, HOUR_IN_SECONDS );
			Uaip_Sm_Log::add( 'sensitive_viewed', (int) $member['id'] );
		}
	}

	/**
	 * Side box of a staff login: its company, its own status and the primary contact flag.
	 *
	 * @param array<string,mixed>|null $member   Staff record, null when adding.
	 * @param array<string,mixed>      $company  Company record.
	 * @param callable                 $value    Value getter.
	 * @param bool                     $can_edit Whether the user may save.
	 */
	private function render_staff_box( $member, $company, $value, $can_edit ) {
		$labels = Uaip_Sm_Fields::status_labels();
		?>
		<div class="postbox">
			<div class="postbox-header"><h2><?php esc_html_e( 'Staff login', 'uaip-simple-membership' ); ?></h2></div>
			<div class="inside uaip-sm-side">
				<p>
					<?php esc_html_e( 'Company', 'uaip-simple-membership' ); ?>:
					<a href="<?php echo esc_url( self::edit_url( (int) $company['id'] ) ); ?>"><?php echo esc_html( Uaip_Sm_Members::value( $company, 'name' ) . ' (' . $company['member_no'] . ')' ); ?></a>
				</p>
				<?php if ( $member ) : ?>
					<?php $status = Uaip_Sm_Members::status( $member ); ?>
					<p><span class="uaip-sm-status is-<?php echo esc_attr( $status ); ?>"><?php echo esc_html( $labels[ $status ] ); ?></span></p>
				<?php endif; ?>
				<p class="description"><?php esc_html_e( 'Type and validity come from the company.', 'uaip-simple-membership' ); ?></p>
				<p>
					<label for="uaip-sm-status"><?php esc_html_e( 'This login', 'uaip-simple-membership' ); ?></label>
					<select id="uaip-sm-status" name="uaip_sm[status]" class="widefat">
						<?php foreach ( Uaip_Sm_Fields::STATUSES as $s ) : ?>
							<option value="<?php echo esc_attr( $s ); ?>" <?php selected( $value( 'status' ), $s ); ?>><?php echo esc_html( $labels[ $s ] ); ?></option>
						<?php endforeach; ?>
					</select>
				</p>
				<p>
					<label class="uaip-sm-inline"><input type="checkbox" name="uaip_sm_primary" value="1" <?php checked( $member && $member['is_primary'] ); ?> <?php disabled( $member && $member['is_primary'] ); ?>> <?php esc_html_e( 'Primary contact (sees fees and invoices)', 'uaip-simple-membership' ); ?></label>
				</p>
			</div>
			<?php if ( $can_edit ) : ?>
				<div class="uaip-sm-side-actions">
					<?php if ( $member ) : ?>
						<a class="submitdelete" href="<?php echo esc_url( self::delete_url( array( (int) $member['id'] ) ) ); ?>"><?php esc_html_e( 'Delete', 'uaip-simple-membership' ); ?></a>
					<?php endif; ?>
					<?php submit_button( $member ? __( 'Save staff login', 'uaip-simple-membership' ) : __( 'Add staff login', 'uaip-simple-membership' ), 'primary', 'submit', false ); ?>
				</div>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Staff logins of a company record.
	 *
	 * @param array<string,mixed> $company  Company record.
	 * @param bool                $can_edit Whether the user may change them.
	 */
	private function render_staff_panel( $company, $can_edit ) {
		$staff  = Uaip_Sm_Members::staff_of( (int) $company['id'] );
		$labels = Uaip_Sm_Fields::status_labels();
		?>
		<div class="postbox uaip-sm-certificates" id="uaip-sm-staff">
			<div class="postbox-header"><h2><?php esc_html_e( 'Staff logins', 'uaip-simple-membership' ); ?></h2></div>
			<div class="inside">
				<p class="description"><?php esc_html_e( 'Each staff person logs in with their own login ID and password and sees this company’s membership. Only the primary contact sees fields marked "primary contact only", such as fees.', 'uaip-simple-membership' ); ?></p>
				<?php if ( array() === $staff ) : ?>
					<p><?php esc_html_e( 'No staff logins yet.', 'uaip-simple-membership' ); ?></p>
				<?php else : ?>
					<form method="post" action="<?php echo esc_url( self::edit_url( (int) $company['id'] ) ); ?>">
						<?php wp_nonce_field( 'uaip_sm_staff' ); ?>
						<input type="hidden" name="member_id" value="<?php echo (int) $company['id']; ?>">
						<table class="widefat striped">
							<thead>
								<tr>
									<th scope="col"><?php esc_html_e( 'Login ID', 'uaip-simple-membership' ); ?></th>
									<th scope="col"><?php esc_html_e( 'Name', 'uaip-simple-membership' ); ?></th>
									<th scope="col"><?php esc_html_e( 'Email', 'uaip-simple-membership' ); ?></th>
									<th scope="col"><?php esc_html_e( 'Status', 'uaip-simple-membership' ); ?></th>
									<th scope="col"><?php esc_html_e( 'Primary contact', 'uaip-simple-membership' ); ?></th>
								</tr>
							</thead>
							<tbody>
								<?php foreach ( $staff as $person ) : ?>
									<?php $st = Uaip_Sm_Members::status( $person ); ?>
									<tr>
										<td><a href="<?php echo esc_url( self::edit_url( (int) $person['id'] ) ); ?>"><?php echo esc_html( $person['member_no'] ); ?></a></td>
										<td><?php echo esc_html( Uaip_Sm_Members::value( $person, 'name' ) ); ?></td>
										<td><?php echo esc_html( Uaip_Sm_Members::value( $person, 'email' ) ); ?></td>
										<td><span class="uaip-sm-status is-<?php echo esc_attr( $st ); ?>"><?php echo esc_html( $labels[ $st ] ); ?></span></td>
										<td>
											<?php if ( $person['is_primary'] ) : ?>
												<strong><?php esc_html_e( 'Yes', 'uaip-simple-membership' ); ?></strong>
											<?php elseif ( $can_edit ) : ?>
												<button type="submit" class="button-link" name="uaip_sm_staff_primary" value="<?php echo (int) $person['id']; ?>"><?php esc_html_e( 'Make primary contact', 'uaip-simple-membership' ); ?><span class="screen-reader-text"> <?php echo esc_html( $person['member_no'] ); ?></span></button>
											<?php endif; ?>
										</td>
									</tr>
								<?php endforeach; ?>
							</tbody>
						</table>
					</form>
				<?php endif; ?>
				<?php if ( $can_edit ) : ?>
					<p><a class="button" href="<?php echo esc_url( add_query_arg( 'company', (int) $company['id'], self::edit_url() ) ); ?>"><?php esc_html_e( 'Add staff login', 'uaip-simple-membership' ); ?></a></p>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Certificates of a member: list, delete and upload (a form of its own, below the
	 * member form, so uploading never submits unsaved member changes).
	 *
	 * @param array<string,mixed> $member   Member.
	 * @param bool                $can_edit Whether the user may change files.
	 */
	private function render_certificates( $member, $can_edit ) {
		$files = Uaip_Sm_Files::for_member( (int) $member['id'] );
		$date  = Uaip_Sm_Fields::get( 'valid_until' );
		?>
		<div class="postbox uaip-sm-certificates" id="uaip-sm-certificates">
			<div class="postbox-header"><h2><?php esc_html_e( 'Certificates', 'uaip-simple-membership' ); ?></h2></div>
			<div class="inside">
				<?php if ( isset( $this->errors['_files'] ) ) : ?>
					<div class="notice notice-error inline"><p><?php echo esc_html( $this->errors['_files'] ); ?></p></div>
				<?php endif; ?>
				<?php if ( array() === $files ) : ?>
					<p><?php esc_html_e( 'No certificates yet.', 'uaip-simple-membership' ); ?></p>
				<?php else : ?>
					<form method="post" action="<?php echo esc_url( self::edit_url( (int) $member['id'] ) ); ?>">
						<?php wp_nonce_field( 'uaip_sm_files' ); ?>
						<input type="hidden" name="member_id" value="<?php echo (int) $member['id']; ?>">
						<input type="hidden" name="uaip_sm_files_action" value="delete">
						<table class="widefat striped">
							<thead>
								<tr>
									<th scope="col"><?php esc_html_e( 'Title', 'uaip-simple-membership' ); ?></th>
									<th scope="col"><?php esc_html_e( 'Certificate no.', 'uaip-simple-membership' ); ?></th>
									<th scope="col"><?php esc_html_e( 'Issued', 'uaip-simple-membership' ); ?></th>
									<th scope="col"><?php esc_html_e( 'Valid until', 'uaip-simple-membership' ); ?></th>
									<th scope="col"><?php esc_html_e( 'File', 'uaip-simple-membership' ); ?></th>
									<th scope="col"><span class="screen-reader-text"><?php esc_html_e( 'Actions', 'uaip-simple-membership' ); ?></span></th>
								</tr>
							</thead>
							<tbody>
								<?php foreach ( $files as $file ) : ?>
									<tr>
										<td><?php echo esc_html( $file['title'] ); ?></td>
										<td><?php echo esc_html( $file['cert_no'] ); ?></td>
										<td><?php echo esc_html( Uaip_Sm_Fields::display( $date, (string) $file['issued_on'] ) ); ?></td>
										<td><?php echo esc_html( Uaip_Sm_Fields::display( $date, (string) $file['expires_on'] ) ); ?></td>
										<td><?php echo esc_html( size_format( (int) $file['size'] ) ); ?></td>
										<td class="uaip-sm-actions">
											<a href="<?php echo esc_url( Uaip_Sm_Files::url( (int) $file['id'] ) ); ?>"><?php esc_html_e( 'Download', 'uaip-simple-membership' ); ?><span class="screen-reader-text"> <?php echo esc_html( $file['title'] ); ?></span></a>
											<?php if ( $can_edit ) : ?>
												| <button type="submit" class="button-link button-link-delete" name="file_id" value="<?php echo (int) $file['id']; ?>" onclick="return confirm(this.dataset.confirm)" data-confirm="<?php esc_attr_e( 'Delete this certificate? The member can no longer download it.', 'uaip-simple-membership' ); ?>"><?php esc_html_e( 'Delete', 'uaip-simple-membership' ); ?><span class="screen-reader-text"> <?php echo esc_html( $file['title'] ); ?></span></button>
											<?php endif; ?>
										</td>
									</tr>
								<?php endforeach; ?>
							</tbody>
						</table>
					</form>
				<?php endif; ?>

				<?php if ( $can_edit ) : ?>
					<form method="post" enctype="multipart/form-data" action="<?php echo esc_url( self::edit_url( (int) $member['id'] ) ); ?>" class="uaip-sm-upload">
						<?php wp_nonce_field( 'uaip_sm_files' ); ?>
						<input type="hidden" name="member_id" value="<?php echo (int) $member['id']; ?>">
						<input type="hidden" name="uaip_sm_files_action" value="upload">
						<h3><?php esc_html_e( 'Add a certificate', 'uaip-simple-membership' ); ?></h3>
						<p>
							<label for="uaip-sm-cert-file"><?php esc_html_e( 'File (PDF, JPG or PNG, up to 20 MB)', 'uaip-simple-membership' ); ?></label>
							<input type="file" id="uaip-sm-cert-file" name="certificate" accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png" required>
						</p>
						<div class="uaip-sm-upload-grid">
							<p><label for="uaip-sm-cert-title"><?php esc_html_e( 'Title', 'uaip-simple-membership' ); ?></label>
								<input type="text" id="uaip-sm-cert-title" name="cert[title]" class="regular-text" placeholder="<?php esc_attr_e( 'Certificate', 'uaip-simple-membership' ); ?>"></p>
							<p><label for="uaip-sm-cert-no"><?php esc_html_e( 'Certificate no.', 'uaip-simple-membership' ); ?></label>
								<input type="text" id="uaip-sm-cert-no" name="cert[cert_no]" class="regular-text"></p>
							<p><label for="uaip-sm-cert-issued"><?php esc_html_e( 'Issued on', 'uaip-simple-membership' ); ?></label>
								<input type="date" id="uaip-sm-cert-issued" name="cert[issued_on]"></p>
							<p><label for="uaip-sm-cert-expires"><?php esc_html_e( 'Valid until', 'uaip-simple-membership' ); ?></label>
								<input type="date" id="uaip-sm-cert-expires" name="cert[expires_on]"></p>
						</div>
						<p><label><input type="checkbox" name="notify" value="1"> <?php esc_html_e( 'Email the member that a certificate is ready (with a link to the portal, not the file)', 'uaip-simple-membership' ); ?></label></p>
						<?php submit_button( __( 'Upload certificate', 'uaip-simple-membership' ), 'secondary', 'submit', false ); ?>
					</form>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Upload or delete a certificate from the member screen.
	 *
	 * @param int $id Member id.
	 */
	private function files_action( $id ) {
		check_admin_referer( 'uaip_sm_files' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- checked just above.
		$action = isset( $_POST['uaip_sm_files_action'] ) ? sanitize_key( wp_unslash( $_POST['uaip_sm_files_action'] ) ) : '';
		$msg    = '';
		if ( 'delete' === $action && ! empty( $_POST['file_id'] ) ) {
			$file = Uaip_Sm_Files::get( absint( $_POST['file_id'] ) );
			if ( $file && (int) $file['member_id'] === $id ) {
				Uaip_Sm_Files::delete( (int) $file['id'] );
				$msg = 'cert_deleted';
			}
		} elseif ( 'upload' === $action ) {
			if ( empty( $_FILES['certificate']['tmp_name'] ) || ! empty( $_FILES['certificate']['error'] ) ) {
				$this->errors = array( '_files' => __( 'Choose a file to upload. It may also be larger than this server accepts.', 'uaip-simple-membership' ) );
				return;
			}
			$meta = isset( $_POST['cert'] ) && is_array( $_POST['cert'] ) ? map_deep( wp_unslash( $_POST['cert'] ), 'sanitize_text_field' ) : array();
			$got = Uaip_Sm_Storage::receive(
				$_FILES['certificate'], // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- the upload array goes to wp_handle_upload().
				array(
					'pdf'          => 'application/pdf',
					'jpg|jpeg|jpe' => 'image/jpeg',
					'png'          => 'image/png',
				),
				__( 'Only PDF, JPG and PNG files can be added.', 'uaip-simple-membership' )
			);
			if ( is_wp_error( $got ) ) {
				$this->errors = array( '_files' => $got->get_error_message() );
				return;
			}
			$result = Uaip_Sm_Files::add( $id, $got['file'], $got['name'], $meta );
			wp_delete_file( $got['file'] );
			if ( is_wp_error( $result ) ) {
				$this->errors = array( '_files' => $result->get_error_message() );
				return;
			}
			$msg = 'cert_added';
			if ( ! empty( $_POST['notify'] ) && Uaip_Sm_Files::notify( $id ) ) {
				$msg = 'cert_added_notified';
			}
		}
		// phpcs:enable
		wp_safe_redirect( add_query_arg( 'uaip_sm_msg', $msg, self::edit_url( $id ) ) . '#uaip-sm-certificates' );
		exit;
	}

	/**
	 * Fields in the main column, in the order of the Fields screen.
	 *
	 * @param callable $value    Value getter.
	 * @param string   $type_now Selected membership type.
	 * @param bool     $masked   Mask sensitive values (read-only viewers).
	 * @param string   $role     staff, company or normal; '' for a new member (the script
	 *                           hides personal fields when a company type is chosen).
	 */
	private function render_main_fields( $value, $type_now, $masked, $role = '' ) {
		$open = false;
		foreach ( Uaip_Sm_Fields::all() as $field ) {
			if ( Uaip_Sm_Fields::is_column( $field ) && 'member_no' !== $field['key'] ) {
				continue;
			}
			if ( '' !== $role && ! Uaip_Sm_Fields::for_record( $field, $role ) ) {
				continue;
			}
			$types = implode( ' ', 'staff' === $role ? array() : $field['types'] );
			$shown = Uaip_Sm_Fields::applies_to( $field, $type_now );
			if ( 'heading' === $field['type'] ) {
				if ( $open ) {
					echo '</tbody></table>';
					$open = false;
				}
				printf(
					'<h2 class="uaip-sm-section" data-types="%1$s"%2$s>%3$s</h2>',
					esc_attr( $types ),
					$shown ? '' : ' hidden',
					esc_html( Uaip_Sm_Fields::label( $field ) )
				);
				continue;
			}
			if ( ! $open ) {
				echo '<table class="form-table" role="presentation"><tbody>';
				$open = true;
			}
			printf(
				'<tr data-types="%1$s"%2$s%3$s>',
				esc_attr( $types ),
				empty( $field['core'] ) ? ' data-scope="' . esc_attr( $field['scope'] ) . '"' : '',
				$shown ? '' : ' hidden'
			);
			echo '<th scope="row">';
			if ( 'checkbox' !== $field['type'] ) {
				printf( '<label for="uaip-sm-%1$s">%2$s</label>', esc_attr( $field['key'] ), esc_html( Uaip_Sm_Fields::label( $field ) ) );
			} else {
				echo esc_html( Uaip_Sm_Fields::label( $field ) );
			}
			if ( $field['required'] ) {
				echo ' <span class="uaip-sm-required" aria-hidden="true">*</span>';
			}
			echo '</th><td>';
			$this->render_input( $field, (string) $value( $field['key'] ), $masked );
			echo '</td></tr>';
		}
		if ( $open ) {
			echo '</tbody></table>';
		}
	}

	/**
	 * One input.
	 *
	 * @param array<string,mixed> $field  Definition.
	 * @param string              $value  Current value.
	 * @param bool                $masked Show sensitive values masked (read-only view).
	 */
	private function render_input( $field, $value, $masked ) {
		$key      = $field['key'];
		$id       = 'uaip-sm-' . $key;
		$name     = 'uaip_sm[' . $key . ']';
		$error    = isset( $this->errors[ $key ] ) ? $this->errors[ $key ] : '';
		$describe = array();
		if ( '' !== $field['help'] ) {
			$describe[] = $id . '-help';
		}
		if ( '' !== $error ) {
			$describe[] = $id . '-error';
		}
		$aria = ( array() !== $describe ? ' aria-describedby="' . esc_attr( implode( ' ', $describe ) ) . '"' : '' )
			. ( '' !== $error ? ' aria-invalid="true"' : '' )
			. ( $field['required'] ? ' aria-required="true"' : '' );
		if ( $masked && ! empty( $field['sensitive'] ) ) {
			$value = Uaip_Sm_Fields::mask( $value );
		}

		switch ( $field['type'] ) {
			case 'textarea':
				printf( '<textarea class="large-text" rows="3" id="%1$s" name="%2$s"%3$s>%4$s</textarea>', esc_attr( $id ), esc_attr( $name ), $aria, esc_textarea( $value ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $aria is built from escaped parts.
				break;
			case 'select':
				printf( '<select id="%1$s" name="%2$s"%3$s>', esc_attr( $id ), esc_attr( $name ), $aria ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $aria is built from escaped parts.
				if ( ! $field['required'] ) {
					echo '<option value=""></option>';
				}
				foreach ( $field['options'] as $opt ) {
					printf( '<option value="%1$s" %2$s>%3$s</option>', esc_attr( $opt ), selected( $value, $opt, false ), esc_html( $opt ) );
				}
				echo '</select>';
				break;
			case 'checkbox':
				printf( '<input type="hidden" name="%s" value="0">', esc_attr( $name ) );
				printf(
					'<label><input type="checkbox" id="%1$s" name="%2$s" value="1" %3$s%4$s> %5$s</label>',
					esc_attr( $id ),
					esc_attr( $name ),
					checked( $value, '1', false ),
					$aria, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts.
					esc_html__( 'Yes', 'uaip-simple-membership' )
				);
				break;
			default:
				$types = array(
					'email'  => 'email',
					'url'    => 'url',
					'phone'  => 'tel',
					'date'   => 'date',
					'number' => 'number',
				);
				$type  = isset( $types[ $field['type'] ] ) ? $types[ $field['type'] ] : 'text';
				$extra = 'number' === $type ? ' step="any"' : '';
				if ( 'money' === $field['type'] ) {
					$extra = ' inputmode="decimal"';
				}
				if ( 'id_number' === $field['type'] || 'member_no' === $key ) {
					$extra = ' autocomplete="off" spellcheck="false"';
				}
				$class = in_array( $field['type'], array( 'date', 'number', 'money' ), true ) ? 'regular-text uaip-sm-short' : 'regular-text';
				printf(
					'<input type="%1$s" class="%2$s" id="%3$s" name="%4$s" value="%5$s"%6$s%7$s>',
					esc_attr( $type ),
					esc_attr( $class ),
					esc_attr( $id ),
					esc_attr( $name ),
					esc_attr( $value ),
					$extra, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed strings.
					$aria // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts.
				);
				if ( 'member_no' === $key ) {
					printf( ' <button type="button" class="button" id="uaip-sm-suggest" hidden>%s</button>', esc_html__( 'Use next number', 'uaip-simple-membership' ) );
				}
		}
		if ( '' !== $error ) {
			printf( '<p class="uaip-sm-field-error" id="%1$s-error">%2$s</p>', esc_attr( $id ), esc_html( $error ) );
		}
		if ( '' !== $field['help'] ) {
			printf( '<p class="description" id="%1$s-help">%2$s</p>', esc_attr( $id ), esc_html( $field['help'] ) );
		}
	}

	/**
	 * Side box: type, status, dates, save and delete.
	 *
	 * @param array<string,mixed>|null        $member   Member, null when adding.
	 * @param callable                        $value    Value getter.
	 * @param string                          $type_now Selected type.
	 * @param array<int,array<string,string>> $types    Membership types.
	 * @param bool                            $can_edit Whether the user may save.
	 */
	private function render_membership_box( $member, $value, $type_now, $types, $can_edit ) {
		$suggest = array();
		foreach ( $types as $t ) {
			$next = Uaip_Sm_Types::suggest_number( $t['key'] );
			if ( '' !== $next ) {
				$suggest[ $t['key'] ] = $next;
			}
		}
		$err = function ( $key ) {
			if ( isset( $this->errors[ $key ] ) ) {
				printf( '<p class="uaip-sm-field-error" id="uaip-sm-%1$s-error">%2$s</p>', esc_attr( $key ), esc_html( $this->errors[ $key ] ) );
			}
		};
		?>
		<div class="postbox">
			<div class="postbox-header"><h2><?php esc_html_e( 'Membership', 'uaip-simple-membership' ); ?></h2></div>
			<div class="inside uaip-sm-side">
				<?php if ( $member ) : ?>
					<p>
						<?php
						$status = Uaip_Sm_Members::status( $member );
						$labels = Uaip_Sm_Fields::status_labels();
						printf( '<span class="uaip-sm-status is-%1$s">%2$s</span>', esc_attr( $status ), esc_html( $labels[ $status ] ) );
						?>
					</p>
				<?php endif; ?>
				<p>
					<label for="uaip-sm-type"><?php echo esc_html( Uaip_Sm_Fields::label( Uaip_Sm_Fields::get( 'type' ) ) ); ?></label>
					<?php
					$company_types = array();
					foreach ( $types as $t ) {
						if ( ! empty( $t['company'] ) ) {
							$company_types[] = $t['key'];
						}
					}
					?>
					<select id="uaip-sm-type" name="uaip_sm[type]" class="widefat" data-suggest="<?php echo esc_attr( (string) wp_json_encode( (object) $suggest ) ); ?>" data-company-types="<?php echo esc_attr( (string) wp_json_encode( $company_types ) ); ?>">
						<?php foreach ( $types as $t ) : ?>
							<option value="<?php echo esc_attr( $t['key'] ); ?>" <?php selected( $type_now, $t['key'] ); ?>><?php echo esc_html( Uaip_Sm_Types::label( $t['key'] ) ); ?></option>
						<?php endforeach; ?>
					</select>
					<?php $err( 'type' ); ?>
				</p>
				<p>
					<label for="uaip-sm-status"><?php echo esc_html( Uaip_Sm_Fields::label( Uaip_Sm_Fields::get( 'status' ) ) ); ?></label>
					<select id="uaip-sm-status" name="uaip_sm[status]" class="widefat">
						<?php foreach ( Uaip_Sm_Fields::STATUSES as $s ) : ?>
							<option value="<?php echo esc_attr( $s ); ?>" <?php selected( $value( 'status' ), $s ); ?>><?php echo esc_html( Uaip_Sm_Fields::status_labels()[ $s ] ); ?></option>
						<?php endforeach; ?>
					</select>
					<?php $err( 'status' ); ?>
				</p>
				<p>
					<label for="uaip-sm-valid_until"><?php echo esc_html( Uaip_Sm_Fields::label( Uaip_Sm_Fields::get( 'valid_until' ) ) ); ?></label>
					<input type="date" id="uaip-sm-valid_until" name="uaip_sm[valid_until]" class="widefat" value="<?php echo esc_attr( $value( 'valid_until' ) ); ?>" aria-describedby="uaip-sm-valid_until-help">
					<?php $err( 'valid_until' ); ?>
					<span class="description" id="uaip-sm-valid_until-help">
						<?php
						echo esc_html(
							$member
								? __( 'Empty means the membership does not expire.', 'uaip-simple-membership' )
								: __( 'Leave empty to use the validity of the membership type.', 'uaip-simple-membership' )
						);
						?>
					</span>
				</p>
				<p>
					<label for="uaip-sm-joined_on"><?php echo esc_html( Uaip_Sm_Fields::label( Uaip_Sm_Fields::get( 'joined_on' ) ) ); ?></label>
					<input type="date" id="uaip-sm-joined_on" name="uaip_sm[joined_on]" class="widefat" value="<?php echo esc_attr( $value( 'joined_on' ) ); ?>">
					<?php $err( 'joined_on' ); ?>
				</p>
			</div>
			<?php if ( $can_edit ) : ?>
				<div class="uaip-sm-side-actions">
					<?php if ( $member ) : ?>
						<a class="submitdelete" href="<?php echo esc_url( self::delete_url( array( (int) $member['id'] ) ) ); ?>"><?php esc_html_e( 'Delete', 'uaip-simple-membership' ); ?></a>
					<?php endif; ?>
					<?php submit_button( $member ? __( 'Save member', 'uaip-simple-membership' ) : __( 'Add member', 'uaip-simple-membership' ), 'primary', 'submit', false ); ?>
				</div>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Side box: the WordPress account, or how the new member gets a password.
	 *
	 * @param array<string,mixed>|null $member   Member, null when adding.
	 * @param bool                     $can_edit Whether the user may save.
	 * @param string                   $role     staff, company, normal or '' (new member).
	 */
	private function render_account_box( $member, $can_edit, $role = '' ) {
		if ( 'company' === $role ) {
			echo '<div class="postbox"><div class="postbox-header"><h2>' . esc_html__( 'Login', 'uaip-simple-membership' ) . '</h2></div><div class="inside uaip-sm-side"><p>'
				. esc_html__( 'A company has no login of its own. Its staff log in with their own staff logins (below).', 'uaip-simple-membership' )
				. '</p></div></div>';
			return;
		}
		?>
		<div class="postbox" <?php echo ! $member && '' === $role ? 'data-hide-company' : ''; ?>>
			<div class="postbox-header"><h2><?php esc_html_e( 'Login', 'uaip-simple-membership' ); ?></h2></div>
			<div class="inside uaip-sm-side">
				<?php
				if ( $member ) {
					$user = $member['user_id'] ? get_userdata( (int) $member['user_id'] ) : false;
					if ( ! $user ) {
						echo '<p>' . esc_html__( 'No WordPress account.', 'uaip-simple-membership' ) . '</p>';
					} else {
						/* translators: %s: WordPress username. */
						echo '<p>' . esc_html( sprintf( __( 'WordPress username: %s', 'uaip-simple-membership' ), $user->user_login ) ) . '</p>';
						if ( $member['must_change_password'] ) {
							echo '<p>' . esc_html__( 'Still has the first password; asked to choose a new one at the next login.', 'uaip-simple-membership' ) . '</p>';
						}
						if ( $can_edit ) {
							$this->render_account_buttons( $member, $user );
						}
						if ( current_user_can( 'edit_user', $user->ID ) ) {
							printf( '<p><a href="%1$s">%2$s</a></p>', esc_url( get_edit_user_link( $user->ID ) ), esc_html__( 'Open the WordPress account', 'uaip-simple-membership' ) );
						}
					}
				} elseif ( $can_edit ) {
					$field   = (string) Uaip_Sm_Settings::get( 'password_field' );
					$def     = $field ? Uaip_Sm_Fields::get( $field ) : null;
					$default = ( 'field' === Uaip_Sm_Settings::get( 'password_mode' ) && $def ) ? 'field' : 'link';
					// phpcs:ignore WordPress.Security.NonceVerification.Missing -- redisplay after a failed, nonce-checked save.
					$current = isset( $_POST['first_password'] ) ? sanitize_key( wp_unslash( $_POST['first_password'] ) ) : $default;
					?>
					<fieldset>
						<legend><?php esc_html_e( 'First password', 'uaip-simple-membership' ); ?></legend>
						<?php if ( $def ) : ?>
							<label><input type="radio" name="first_password" value="field" <?php checked( $current, 'field' ); ?>>
								<?php
								/* translators: %s: field label, e.g. IC number. */
								echo esc_html( sprintf( __( 'From the %s (must be changed at first login)', 'uaip-simple-membership' ), Uaip_Sm_Fields::label( $def ) ) );
								?>
							</label><br>
						<?php endif; ?>
						<label><input type="radio" name="first_password" value="link" <?php checked( $current, 'link' ); ?>> <?php esc_html_e( 'Email a link to set a password', 'uaip-simple-membership' ); ?></label><br>
						<label><input type="radio" name="first_password" value="none" <?php checked( $current, 'none' ); ?>> <?php esc_html_e( 'Not now', 'uaip-simple-membership' ); ?></label>
					</fieldset>
					<p class="description"><?php esc_html_e( 'A WordPress account is created for the member, or an existing account with the same email address is linked.', 'uaip-simple-membership' ); ?></p>
					<?php
				}
				?>
			</div>
		</div>
		<?php
	}

	/**
	 * Buttons of the Login box.
	 *
	 * @param array<string,mixed> $member Member.
	 * @param WP_User             $user   The member's account.
	 */
	private function render_account_buttons( $member, $user ) {
		if ( isset( $this->errors['_account'] ) ) {
			echo '<p class="uaip-sm-field-error" role="alert">' . esc_html( $this->errors['_account'] ) . '</p>';
		}
		$locked = Uaip_Sm_Login::locked_minutes( $user->user_login );
		if ( $locked > 0 ) {
			echo '<p>' . esc_html(
				sprintf(
					/* translators: %d: minutes. */
					_n( 'Login blocked for %d more minute after failed attempts.', 'Login blocked for %d more minutes after failed attempts.', $locked, 'uaip-simple-membership' ),
					$locked
				)
			) . '</p>';
			echo '<p><button type="submit" class="button" name="uaip_sm_account" value="unlock" formnovalidate>' . esc_html__( 'Unblock login', 'uaip-simple-membership' ) . '</button></p>';
		}
		echo '<p class="uaip-sm-account-buttons">';
		if ( '' !== Uaip_Sm_Members::initial_password( $member ) ) {
			echo '<button type="submit" class="button" name="uaip_sm_account" value="reset_initial" formnovalidate>' . esc_html__( 'Reset to first password', 'uaip-simple-membership' ) . '</button> ';
		}
		if ( '' !== (string) $user->user_email ) {
			echo '<button type="submit" class="button" name="uaip_sm_account" value="send_link" formnovalidate>' . esc_html__( 'Email a set-password link', 'uaip-simple-membership' ) . '</button>';
		}
		echo '</p>';
	}

	/**
	 * Side box: the latest audit log entries of this member.
	 *
	 * @param array<string,mixed> $member Member.
	 */
	private function render_activity_box( $member ) {
		$entries = Uaip_Sm_Log::for_member( (int) $member['id'], 20 );
		?>
		<div class="postbox">
			<div class="postbox-header"><h2><?php esc_html_e( 'Activity', 'uaip-simple-membership' ); ?></h2></div>
			<div class="inside uaip-sm-side">
				<?php if ( array() === $entries ) : ?>
					<p><?php esc_html_e( 'Nothing yet.', 'uaip-simple-membership' ); ?></p>
				<?php else : ?>
					<ul class="uaip-sm-activity">
						<?php foreach ( $entries as $e ) : ?>
							<?php
							$actor = $e['actor_id'] ? get_userdata( (int) $e['actor_id'] ) : false;
							$when  = get_date_from_gmt( $e['created_at'], get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) );
							?>
							<li>
								<span class="uaip-sm-activity-what"><?php echo esc_html( Uaip_Sm_Log::describe( $e ) ); ?></span>
								<span class="uaip-sm-activity-meta"><?php echo esc_html( $when . ( $actor ? ' · ' . $actor->display_name : '' ) ); ?></span>
							</li>
						<?php endforeach; ?>
					</ul>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}
}
