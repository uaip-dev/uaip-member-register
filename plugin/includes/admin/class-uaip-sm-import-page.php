<?php
/**
 * Membership → Import / Export. Import: upload a CSV, match its columns to member fields,
 * check every row (dry run), then import. Export: download members as CSV, or an empty
 * template to fill in.
 *
 * @package UaipMemberRegister
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The Import / Export screen.
 */
final class Uaip_Sm_Import_Page {

	const SLUG  = 'uaip-sm-import';
	const NONCE = 'uaip_sm_import';

	/**
	 * Hook suffix of the screen.
	 *
	 * @var string
	 */
	private $hook = '';

	/**
	 * Error to show after a failed form.
	 *
	 * @var string
	 */
	private $error = '';

	/**
	 * Registers hooks.
	 */
	public function register_hooks() {
		add_action( 'admin_menu', array( $this, 'add_page' ), 27 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_action( 'admin_post_uaip_sm_export', array( $this, 'export' ) );
	}

	/**
	 * Adds the submenu page.
	 */
	public function add_page() {
		$this->hook = (string) add_submenu_page(
			Uaip_Sm_Admin_Menu::SLUG,
			__( 'Import and Export Members', 'uaip-member-register' ),
			__( 'Import / Export', 'uaip-member-register' ),
			Uaip_Sm_Install::CAP_MANAGE,
			self::SLUG,
			array( $this, 'render' )
		);
		if ( $this->hook ) {
			add_action( 'load-' . $this->hook, array( $this, 'handle' ) );
		}
	}

	/**
	 * URL of a step.
	 *
	 * @param array<string,string> $args Query arguments.
	 * @return string
	 */
	private static function url( $args = array() ) {
		return add_query_arg( $args, admin_url( 'admin.php?page=' . self::SLUG ) );
	}

	/**
	 * The script that runs the check and the import.
	 *
	 * @param string $hook_suffix Current screen.
	 */
	public function enqueue( $hook_suffix ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only decides whether to load a script.
		if ( $hook_suffix !== $this->hook || ! isset( $_GET['step'] ) || 'check' !== $_GET['step'] ) {
			return;
		}
		$js = 'build/admin/import.js';
		if ( is_readable( UAIP_SM_DIR . $js ) ) {
			wp_enqueue_script( 'uaip-sm-import', UAIP_SM_URL . $js, array(), (string) filemtime( UAIP_SM_DIR . $js ), array( 'in_footer' => true ) );
		}
	}

	/**
	 * Handles the upload, mapping and cancel forms before output.
	 */
	public function handle() {
		if ( ! current_user_can( Uaip_Sm_Install::CAP_MANAGE ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification -- checked below for every action.
		$action = isset( $_REQUEST['uaip_sm_action'] ) ? sanitize_key( wp_unslash( $_REQUEST['uaip_sm_action'] ) ) : '';
		if ( '' === $action ) {
			return;
		}
		check_admin_referer( self::NONCE );
		// phpcs:ignore WordPress.Security.NonceVerification -- checked just above.
		$token = isset( $_REQUEST['token'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['token'] ) ) : '';

		if ( 'upload' === $action ) {
			if ( empty( $_FILES['csv']['tmp_name'] ) || ! empty( $_FILES['csv']['error'] ) ) {
				$this->error = __( 'Choose a CSV file to upload.', 'uaip-member-register' );
				return;
			}
			$got = Uaip_Sm_Storage::receive(
				$_FILES['csv'], // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- the upload array goes to wp_handle_upload().
				array(
					'csv' => 'text/csv',
					'txt' => 'text/plain',
				),
				__( 'Choose a CSV file. In Excel: File → Save As → "CSV UTF-8 (Comma delimited)".', 'uaip-member-register' )
			);
			if ( is_wp_error( $got ) ) {
				$this->error = $got->get_error_message();
				return;
			}
			$result = Uaip_Sm_Importer::start( $got['file'], $got['name'] );
			wp_delete_file( $got['file'] );
			if ( is_wp_error( $result ) ) {
				$this->error = $result->get_error_message();
				return;
			}
			wp_safe_redirect(
				self::url(
					array(
						'step'  => 'map',
						'token' => $result,
					)
				)
			);
			exit;
		}

		if ( 'map' === $action ) {
			$mapping = isset( $_POST['mapping'] ) && is_array( $_POST['mapping'] ) ? map_deep( wp_unslash( $_POST['mapping'] ), 'sanitize_text_field' ) : array();
			$options = isset( $_POST['options'] ) && is_array( $_POST['options'] ) ? map_deep( wp_unslash( $_POST['options'] ), 'sanitize_text_field' ) : array();
			$result = Uaip_Sm_Importer::configure( $token, $mapping, $options );
			if ( is_wp_error( $result ) ) {
				$this->error = $result->get_error_message();
				return;
			}
			wp_safe_redirect(
				self::url(
					array(
						'step'  => 'check',
						'token' => $token,
					)
				)
			);
			exit;
		}

		if ( 'cancel' === $action ) {
			Uaip_Sm_Importer::discard( $token );
			wp_safe_redirect( self::url() );
			exit;
		}
	}

	/**
	 * Export download (admin-post.php).
	 */
	public function export() {
		if ( ! current_user_can( Uaip_Sm_Install::CAP_MANAGE ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to export members.', 'uaip-member-register' ), 403 );
		}
		check_admin_referer( 'uaip_sm_export' );
		// phpcs:disable WordPress.Security.NonceVerification -- checked just above.
		if ( ! empty( $_REQUEST['template'] ) ) {
			Uaip_Sm_Exporter::download( array( 'template' => true ) );
		}
		$keys = isset( $_POST['keys'] ) ? array_map( 'sanitize_key', (array) wp_unslash( $_POST['keys'] ) ) : array();
		Uaip_Sm_Exporter::download(
			array(
				'keys'   => $keys,
				'status' => isset( $_POST['status'] ) ? sanitize_key( wp_unslash( $_POST['status'] ) ) : '',
				'type'   => isset( $_POST['type'] ) ? sanitize_key( wp_unslash( $_POST['type'] ) ) : '',
			)
		);
		// phpcs:enable
	}

	/**
	 * Renders the current step.
	 */
	public function render() {
		if ( ! current_user_can( Uaip_Sm_Install::CAP_MANAGE ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to import members.', 'uaip-member-register' ) );
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- these only choose the step to show; the import belongs to the current user.
		$step  = isset( $_GET['step'] ) ? sanitize_key( wp_unslash( $_GET['step'] ) ) : '';
		$token = isset( $_REQUEST['token'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['token'] ) ) : '';
		// phpcs:enable
		$state = '' !== $token ? Uaip_Sm_Importer::get( $token ) : null;

		echo '<div class="wrap uaip-sm-wrap">';
		echo '<h1>' . esc_html__( 'Import and Export Members', 'uaip-member-register' ) . '</h1>';
		if ( '' !== $this->error ) {
			echo '<div class="notice notice-error"><p>' . esc_html( $this->error ) . '</p></div>';
		}
		if ( '' !== $token && ! $state ) {
			echo '<div class="notice notice-warning"><p>' . esc_html__( 'This import has expired. Please upload the file again.', 'uaip-member-register' ) . '</p></div>';
			$step = '';
		}
		if ( 'map' === $step && $state ) {
			$this->render_map( $token, $state );
		} elseif ( 'check' === $step && $state ) {
			$this->render_check( $token, $state );
		} else {
			$this->render_start();
		}
		echo '</div>';
	}

	/**
	 * Upload and export forms.
	 */
	private function render_start() {
		$template = wp_nonce_url( admin_url( 'admin-post.php?action=uaip_sm_export&template=1' ), 'uaip_sm_export' );
		?>
		<div class="uaip-sm-card">
			<h2><?php esc_html_e( 'Import members', 'uaip-member-register' ); ?></h2>
			<p><?php esc_html_e( 'Bring your member list in from Excel or Google Sheets: save it as CSV, upload it, choose which column holds which field, and check the result before anything is saved. Members already in the list are matched and updated.', 'uaip-member-register' ); ?></p>
			<form method="post" enctype="multipart/form-data" action="<?php echo esc_url( self::url() ); ?>">
				<?php wp_nonce_field( self::NONCE ); ?>
				<input type="hidden" name="uaip_sm_action" value="upload">
				<p>
					<label for="uaip-sm-csv"><?php esc_html_e( 'CSV file (up to 10 MB)', 'uaip-member-register' ); ?></label><br>
					<input type="file" id="uaip-sm-csv" name="csv" accept=".csv,text/csv,.txt" required>
				</p>
				<p class="description">
					<?php esc_html_e( 'Excel: File → Save As → "CSV UTF-8 (Comma delimited)". Format IC number columns as Text first, so Excel keeps leading zeros.', 'uaip-member-register' ); ?>
					<a href="<?php echo esc_url( $template ); ?>"><?php esc_html_e( 'Download an empty template', 'uaip-member-register' ); ?></a>
				</p>
				<?php submit_button( __( 'Upload and continue', 'uaip-member-register' ), 'primary', 'submit', false ); ?>
			</form>
		</div>

		<div class="uaip-sm-card">
			<h2><?php esc_html_e( 'Export members', 'uaip-member-register' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'uaip_sm_export' ); ?>
				<input type="hidden" name="action" value="uaip_sm_export">
				<fieldset class="uaip-sm-columns">
					<legend><?php esc_html_e( 'Columns', 'uaip-member-register' ); ?></legend>
					<?php foreach ( Uaip_Sm_Exporter::fields() as $field ) : ?>
						<label>
							<input type="checkbox" name="keys[]" value="<?php echo esc_attr( $field['key'] ); ?>" <?php checked( empty( $field['sensitive'] ) ); ?>>
							<?php echo esc_html( Uaip_Sm_Fields::label( $field ) ); ?>
							<?php if ( ! empty( $field['sensitive'] ) ) : ?>
								<span class="uaip-sm-badge"><?php esc_html_e( 'sensitive', 'uaip-member-register' ); ?></span>
							<?php endif; ?>
						</label>
					<?php endforeach; ?>
				</fieldset>
				<p class="description"><?php esc_html_e( 'Sensitive fields such as IC numbers are left out unless you tick them. Every export is recorded in the log; keep exported files somewhere safe.', 'uaip-member-register' ); ?></p>
				<p>
					<label for="uaip-sm-export-status"><?php esc_html_e( 'Members', 'uaip-member-register' ); ?></label>
					<select id="uaip-sm-export-status" name="status">
						<option value=""><?php esc_html_e( 'All', 'uaip-member-register' ); ?></option>
						<option value="active"><?php esc_html_e( 'Active', 'uaip-member-register' ); ?></option>
						<option value="expiring"><?php esc_html_e( 'Expiring in 30 days', 'uaip-member-register' ); ?></option>
						<option value="expired"><?php esc_html_e( 'Expired', 'uaip-member-register' ); ?></option>
						<option value="pending"><?php esc_html_e( 'Pending', 'uaip-member-register' ); ?></option>
						<option value="suspended"><?php esc_html_e( 'Suspended', 'uaip-member-register' ); ?></option>
					</select>
					<label for="uaip-sm-export-type" class="screen-reader-text"><?php esc_html_e( 'Membership type', 'uaip-member-register' ); ?></label>
					<select id="uaip-sm-export-type" name="type">
						<option value=""><?php esc_html_e( 'All types', 'uaip-member-register' ); ?></option>
						<?php foreach ( Uaip_Sm_Types::all() as $t ) : ?>
							<option value="<?php echo esc_attr( $t['key'] ); ?>"><?php echo esc_html( Uaip_Sm_Types::label( $t['key'] ) ); ?></option>
						<?php endforeach; ?>
					</select>
				</p>
				<?php submit_button( __( 'Download CSV', 'uaip-member-register' ), 'secondary', 'submit', false ); ?>
			</form>
		</div>
		<?php
	}

	/**
	 * Column mapping and options.
	 *
	 * @param string              $token Token.
	 * @param array<string,mixed> $state Import state.
	 */
	private function render_map( $token, $state ) {
		$sample = Uaip_Sm_Csv::read_rows( $state['file'], $state['meta'], (int) $state['meta']['data_offset'], 3 );
		$fields = Uaip_Sm_Exporter::fields();
		$o      = $state['options'];
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- redisplay after a failed, nonce-checked save.
		$posted = isset( $_POST['mapping'] ) && is_array( $_POST['mapping'] ) ? array_map( 'sanitize_key', wp_unslash( $_POST['mapping'] ) ) : null;
		$map    = null !== $posted ? $posted : $state['mapping'];
		$pf     = Uaip_Sm_Members::initial_password_field();
		$cancel = wp_nonce_url(
			self::url(
				array(
					'uaip_sm_action' => 'cancel',
					'token'          => $token,
				)
			),
			self::NONCE
		);
		?>
		<p>
			<?php
			echo esc_html(
				sprintf(
					/* translators: 1: file name, 2: number of rows. */
					_n( '%1$s: %2$s member row.', '%1$s: %2$s member rows.', (int) $state['total'], 'uaip-member-register' ),
					$state['name'],
					number_format_i18n( (int) $state['total'] )
				)
			);
			?>
		</p>
		<form method="post" action="<?php echo esc_url( self::url( array( 'step' => 'map' ) ) ); ?>">
			<?php wp_nonce_field( self::NONCE ); ?>
			<input type="hidden" name="uaip_sm_action" value="map">
			<input type="hidden" name="token" value="<?php echo esc_attr( $token ); ?>">
			<h2><?php esc_html_e( '1. Which field is in each column?', 'uaip-member-register' ); ?></h2>
			<table class="widefat striped uaip-sm-map-table">
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'Column in the file', 'uaip-member-register' ); ?></th>
						<th scope="col"><?php esc_html_e( 'First rows', 'uaip-member-register' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Member field', 'uaip-member-register' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $state['meta']['headers'] as $i => $title ) : ?>
						<?php
						$examples = array();
						foreach ( $sample['rows'] as $r ) {
							if ( isset( $r[ $i ] ) && '' !== trim( $r[ $i ] ) ) {
								$examples[] = wp_html_excerpt( trim( $r[ $i ] ), 40, '…' );
							}
						}
						$current = isset( $map[ $i ] ) ? $map[ $i ] : '';
						?>
						<tr>
							<th scope="row"><label for="uaip-sm-map-<?php echo (int) $i; ?>"><?php echo esc_html( '' !== $title ? $title : sprintf( /* translators: %d: column number. */ __( 'Column %d', 'uaip-member-register' ), $i + 1 ) ); ?></label></th>
							<td class="uaip-sm-examples"><?php echo esc_html( implode( ' · ', $examples ) ); ?></td>
							<td>
								<select id="uaip-sm-map-<?php echo (int) $i; ?>" name="mapping[<?php echo (int) $i; ?>]">
									<option value=""><?php esc_html_e( '— Do not import —', 'uaip-member-register' ); ?></option>
									<?php foreach ( $fields as $field ) : ?>
										<option value="<?php echo esc_attr( $field['key'] ); ?>" <?php selected( $current, $field['key'] ); ?>><?php echo esc_html( Uaip_Sm_Fields::label( $field ) ); ?></option>
									<?php endforeach; ?>
									<?php if ( Uaip_Sm_Types::has_company() ) : ?>
										<option value="<?php echo esc_attr( Uaip_Sm_Importer::COMPANY_COLUMN ); ?>" <?php selected( $current, Uaip_Sm_Importer::COMPANY_COLUMN ); ?>><?php esc_html_e( 'Company membership ID (for staff logins)', 'uaip-member-register' ); ?></option>
									<?php endif; ?>
								</select>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>

			<h2><?php esc_html_e( '2. How to import', 'uaip-member-register' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Find existing members by', 'uaip-member-register' ); ?></th>
					<td><fieldset><legend class="screen-reader-text"><?php esc_html_e( 'Find existing members by', 'uaip-member-register' ); ?></legend>
						<label><input type="radio" name="options[match]" value="member_no" <?php checked( $o['match'], 'member_no' ); ?>> <?php echo esc_html( Uaip_Sm_Fields::label( Uaip_Sm_Fields::get( 'member_no' ) ) ); ?></label><br>
						<label><input type="radio" name="options[match]" value="email" <?php checked( $o['match'], 'email' ); ?>> <?php echo esc_html( Uaip_Sm_Fields::label( Uaip_Sm_Fields::get( 'email' ) ) ); ?></label>
					</fieldset></td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Members already in the list', 'uaip-member-register' ); ?></th>
					<td><fieldset><legend class="screen-reader-text"><?php esc_html_e( 'Members already in the list', 'uaip-member-register' ); ?></legend>
						<label><input type="radio" name="options[existing]" value="update" <?php checked( $o['existing'], 'update' ); ?>> <?php esc_html_e( 'Update them with the values in the file', 'uaip-member-register' ); ?></label><br>
						<label><input type="radio" name="options[existing]" value="skip" <?php checked( $o['existing'], 'skip' ); ?>> <?php esc_html_e( 'Leave them as they are (only add new members)', 'uaip-member-register' ); ?></label>
					</fieldset></td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Empty cells', 'uaip-member-register' ); ?></th>
					<td><fieldset><legend class="screen-reader-text"><?php esc_html_e( 'Empty cells', 'uaip-member-register' ); ?></legend>
						<label><input type="radio" name="options[empty]" value="keep" <?php checked( $o['empty'], 'keep' ); ?>> <?php esc_html_e( 'Keep the current value', 'uaip-member-register' ); ?></label><br>
						<label><input type="radio" name="options[empty]" value="clear" <?php checked( $o['empty'], 'clear' ); ?>> <?php esc_html_e( 'Clear the current value', 'uaip-member-register' ); ?></label>
					</fieldset></td>
				</tr>
				<tr>
					<th scope="row"><label for="uaip-sm-default-type"><?php esc_html_e( 'Type of new members', 'uaip-member-register' ); ?></label></th>
					<td>
						<select id="uaip-sm-default-type" name="options[default_type]">
							<?php foreach ( Uaip_Sm_Types::all() as $t ) : ?>
								<option value="<?php echo esc_attr( $t['key'] ); ?>" <?php selected( $o['default_type'], $t['key'] ); ?>><?php echo esc_html( Uaip_Sm_Types::label( $t['key'] ) ); ?></option>
							<?php endforeach; ?>
						</select>
						<p class="description"><?php esc_html_e( 'Used when the file has no type column or the cell is empty. "Valid until" is filled from the type when it is empty.', 'uaip-member-register' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'First password of new members', 'uaip-member-register' ); ?></th>
					<td><fieldset><legend class="screen-reader-text"><?php esc_html_e( 'First password of new members', 'uaip-member-register' ); ?></legend>
						<?php if ( '' !== $pf ) : ?>
							<label><input type="radio" name="options[password]" value="field" <?php checked( $o['password'], 'field' ); ?>>
								<?php
								/* translators: %s: field label, e.g. IC number. */
								echo esc_html( sprintf( __( 'From the %s (must be changed at first login)', 'uaip-member-register' ), Uaip_Sm_Fields::label( Uaip_Sm_Fields::get( $pf ) ) ) );
								?>
							</label><br>
						<?php endif; ?>
						<label><input type="radio" name="options[password]" value="link" <?php checked( $o['password'], 'link' ); ?>> <?php esc_html_e( 'Email each new member a link to set a password', 'uaip-member-register' ); ?></label><br>
						<label><input type="radio" name="options[password]" value="none" <?php checked( $o['password'], 'none' ); ?>> <?php esc_html_e( 'Not now (send links later from the member list)', 'uaip-member-register' ); ?></label>
					</fieldset></td>
				</tr>
			</table>
			<p class="uaip-sm-buttons">
				<?php submit_button( __( 'Check the file', 'uaip-member-register' ), 'primary', 'submit', false ); ?>
				<a class="button" href="<?php echo esc_url( $cancel ); ?>"><?php esc_html_e( 'Cancel import', 'uaip-member-register' ); ?></a>
			</p>
			<p class="description"><?php esc_html_e( 'Checking saves nothing. You see what would be added, updated or refused, and then decide.', 'uaip-member-register' ); ?></p>
		</form>
		<?php
	}

	/**
	 * Dry run, then import (driven by build/admin/import.js).
	 *
	 * @param string              $token Token.
	 * @param array<string,mixed> $state Import state.
	 */
	private function render_check( $token, $state ) {
		$boot = array(
			'restUrl'    => rest_url( Uaip_Sm_Rest::NS . '/import/' . $token . '/batch' ),
			'nonce'      => wp_create_nonce( 'wp_rest' ),
			'total'      => (int) $state['total'],
			'membersUrl' => admin_url( 'admin.php?page=' . Uaip_Sm_Admin_Menu::SLUG ),
			'mapUrl'     => self::url(
				array(
					'step'  => 'map',
					'token' => $token,
				)
			),
			// Raw URL (no &amp;): the script uses it as a link address.
			'cancelUrl'  => self::url(
				array(
					'uaip_sm_action' => 'cancel',
					'token'          => $token,
					'_wpnonce'       => wp_create_nonce( self::NONCE ),
				)
			),
			'i18n'       => array(
				'checking'     => __( 'Checking rows…', 'uaip-member-register' ),
				'importing'    => __( 'Importing rows…', 'uaip-member-register' ),
				/* translators: 1: rows done, 2: all rows. */
				'progress'     => __( '%1$d of %2$d rows', 'uaip-member-register' ),
				'checkDone'    => __( 'Check finished. Nothing has been saved yet.', 'uaip-member-register' ),
				'runDone'      => __( 'Import finished.', 'uaip-member-register' ),
				'failed'       => __( 'Something went wrong. Reload the page to continue where it stopped.', 'uaip-member-register' ),
				'willCreate'   => __( 'New members to add', 'uaip-member-register' ),
				'willUpdate'   => __( 'Members to update', 'uaip-member-register' ),
				'created'      => __( 'Members added', 'uaip-member-register' ),
				'updated'      => __( 'Members updated', 'uaip-member-register' ),
				'unchanged'    => __( 'Already up to date', 'uaip-member-register' ),
				'skipped'      => __( 'Skipped (already members)', 'uaip-member-register' ),
				'errors'       => __( 'Rows with problems (not imported)', 'uaip-member-register' ),
				'issues'       => __( 'Rows with problems', 'uaip-member-register' ),
				'row'          => __( 'Row', 'uaip-member-register' ),
				'member'       => __( 'Member', 'uaip-member-register' ),
				'problem'      => __( 'Problem', 'uaip-member-register' ),
				'moreIssues'   => __( 'Only the first 500 problems are listed.', 'uaip-member-register' ),
				/* translators: %d: number of rows. */
				'import'       => __( 'Import %d rows', 'uaip-member-register' ),
				'skipNote'     => __( 'Rows with problems will be left out. You can fix them in the file and import it again later.', 'uaip-member-register' ),
				'nothing'      => __( 'There is nothing to import.', 'uaip-member-register' ),
				'changeCols'   => __( 'Change the column choices', 'uaip-member-register' ),
				'cancel'       => __( 'Cancel import', 'uaip-member-register' ),
				'toMembers'    => __( 'Go to the member list', 'uaip-member-register' ),
				'importAgain'  => __( 'Import another file', 'uaip-member-register' ),
			),
		);
		?>
		<p>
			<?php
			echo esc_html(
				sprintf(
					/* translators: 1: file name, 2: number of rows. */
					_n( '%1$s: %2$s member row.', '%1$s: %2$s member rows.', (int) $state['total'], 'uaip-member-register' ),
					$state['name'],
					number_format_i18n( (int) $state['total'] )
				)
			);
			?>
		</p>
		<div id="uaip-sm-import-app" data-import-again="<?php echo esc_url( self::url() ); ?>">
			<noscript><p><?php esc_html_e( 'This step needs JavaScript.', 'uaip-member-register' ); ?></p></noscript>
		</div>
		<?php wp_add_inline_script( 'uaip-sm-import', 'window.uaipSmImportBoot = ' . wp_json_encode( $boot, JSON_HEX_TAG | JSON_HEX_AMP ) . ';', 'before' ); ?>
		<?php
	}
}
