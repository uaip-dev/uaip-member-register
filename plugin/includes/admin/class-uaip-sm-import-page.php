<?php
/**
 * Membership → Import / Export. Import: upload a CSV, match its columns to member fields,
 * check every row (dry run), then import. Export: download members as CSV, or an empty
 * template to fill in.
 *
 * @package UaipSimpleMembership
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
			__( 'Import and Export Members', 'uaip-simple-membership' ),
			__( 'Import / Export', 'uaip-simple-membership' ),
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
				$this->error = __( 'Choose a CSV file to upload.', 'uaip-simple-membership' );
				return;
			}
			$got = Uaip_Sm_Storage::receive(
				$_FILES['csv'], // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- the upload array goes to wp_handle_upload().
				array(
					'csv' => 'text/csv',
					'txt' => 'text/plain',
				),
				__( 'Choose a CSV file. In Excel: File → Save As → "CSV UTF-8 (Comma delimited)".', 'uaip-simple-membership' )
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
			wp_die( esc_html__( 'Sorry, you are not allowed to export members.', 'uaip-simple-membership' ), 403 );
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
			wp_die( esc_html__( 'Sorry, you are not allowed to import members.', 'uaip-simple-membership' ) );
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- these only choose the step to show; the import belongs to the current user.
		$step  = isset( $_GET['step'] ) ? sanitize_key( wp_unslash( $_GET['step'] ) ) : '';
		$token = isset( $_REQUEST['token'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['token'] ) ) : '';
		// phpcs:enable
		$state = '' !== $token ? Uaip_Sm_Importer::get( $token ) : null;

		echo '<div class="wrap uaip-sm-wrap">';
		echo '<h1>' . esc_html__( 'Import and Export Members', 'uaip-simple-membership' ) . '</h1>';
		if ( '' !== $this->error ) {
			echo '<div class="notice notice-error"><p>' . esc_html( $this->error ) . '</p></div>';
		}
		if ( '' !== $token && ! $state ) {
			echo '<div class="notice notice-warning"><p>' . esc_html__( 'This import has expired. Please upload the file again.', 'uaip-simple-membership' ) . '</p></div>';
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
			<h2><?php esc_html_e( 'Import members', 'uaip-simple-membership' ); ?></h2>
			<p><?php esc_html_e( 'Bring your member list in from Excel or Google Sheets: save it as CSV, upload it, choose which column holds which field, and check the result before anything is saved. Members already in the list are matched and updated.', 'uaip-simple-membership' ); ?></p>
			<form method="post" enctype="multipart/form-data" action="<?php echo esc_url( self::url() ); ?>">
				<?php wp_nonce_field( self::NONCE ); ?>
				<input type="hidden" name="uaip_sm_action" value="upload">
				<p>
					<label for="uaip-sm-csv"><?php esc_html_e( 'CSV file (up to 10 MB)', 'uaip-simple-membership' ); ?></label><br>
					<input type="file" id="uaip-sm-csv" name="csv" accept=".csv,text/csv,.txt" required>
				</p>
				<p class="description">
					<?php esc_html_e( 'Excel: File → Save As → "CSV UTF-8 (Comma delimited)". Format IC number columns as Text first, so Excel keeps leading zeros.', 'uaip-simple-membership' ); ?>
					<a href="<?php echo esc_url( $template ); ?>"><?php esc_html_e( 'Download an empty template', 'uaip-simple-membership' ); ?></a>
				</p>
				<?php submit_button( __( 'Upload and continue', 'uaip-simple-membership' ), 'primary', 'submit', false ); ?>
			</form>
		</div>

		<div class="uaip-sm-card">
			<h2><?php esc_html_e( 'Export members', 'uaip-simple-membership' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'uaip_sm_export' ); ?>
				<input type="hidden" name="action" value="uaip_sm_export">
				<fieldset class="uaip-sm-columns">
					<legend><?php esc_html_e( 'Columns', 'uaip-simple-membership' ); ?></legend>
					<?php foreach ( Uaip_Sm_Exporter::fields() as $field ) : ?>
						<label>
							<input type="checkbox" name="keys[]" value="<?php echo esc_attr( $field['key'] ); ?>" <?php checked( empty( $field['sensitive'] ) ); ?>>
							<?php echo esc_html( Uaip_Sm_Fields::label( $field ) ); ?>
							<?php if ( ! empty( $field['sensitive'] ) ) : ?>
								<span class="uaip-sm-badge"><?php esc_html_e( 'sensitive', 'uaip-simple-membership' ); ?></span>
							<?php endif; ?>
						</label>
					<?php endforeach; ?>
				</fieldset>
				<p class="description"><?php esc_html_e( 'Sensitive fields such as IC numbers are left out unless you tick them. Every export is recorded in the log; keep exported files somewhere safe.', 'uaip-simple-membership' ); ?></p>
				<p>
					<label for="uaip-sm-export-status"><?php esc_html_e( 'Members', 'uaip-simple-membership' ); ?></label>
					<select id="uaip-sm-export-status" name="status">
						<option value=""><?php esc_html_e( 'All', 'uaip-simple-membership' ); ?></option>
						<option value="active"><?php esc_html_e( 'Active', 'uaip-simple-membership' ); ?></option>
						<option value="expiring"><?php esc_html_e( 'Expiring in 30 days', 'uaip-simple-membership' ); ?></option>
						<option value="expired"><?php esc_html_e( 'Expired', 'uaip-simple-membership' ); ?></option>
						<option value="pending"><?php esc_html_e( 'Pending', 'uaip-simple-membership' ); ?></option>
						<option value="suspended"><?php esc_html_e( 'Suspended', 'uaip-simple-membership' ); ?></option>
					</select>
					<label for="uaip-sm-export-type" class="screen-reader-text"><?php esc_html_e( 'Membership type', 'uaip-simple-membership' ); ?></label>
					<select id="uaip-sm-export-type" name="type">
						<option value=""><?php esc_html_e( 'All types', 'uaip-simple-membership' ); ?></option>
						<?php foreach ( Uaip_Sm_Types::all() as $t ) : ?>
							<option value="<?php echo esc_attr( $t['key'] ); ?>"><?php echo esc_html( Uaip_Sm_Types::label( $t['key'] ) ); ?></option>
						<?php endforeach; ?>
					</select>
				</p>
				<?php submit_button( __( 'Download CSV', 'uaip-simple-membership' ), 'secondary', 'submit', false ); ?>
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
					_n( '%1$s: %2$s member row.', '%1$s: %2$s member rows.', (int) $state['total'], 'uaip-simple-membership' ),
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
			<h2><?php esc_html_e( '1. Which field is in each column?', 'uaip-simple-membership' ); ?></h2>
			<table class="widefat striped uaip-sm-map-table">
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'Column in the file', 'uaip-simple-membership' ); ?></th>
						<th scope="col"><?php esc_html_e( 'First rows', 'uaip-simple-membership' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Member field', 'uaip-simple-membership' ); ?></th>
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
							<th scope="row"><label for="uaip-sm-map-<?php echo (int) $i; ?>"><?php echo esc_html( '' !== $title ? $title : sprintf( /* translators: %d: column number. */ __( 'Column %d', 'uaip-simple-membership' ), $i + 1 ) ); ?></label></th>
							<td class="uaip-sm-examples"><?php echo esc_html( implode( ' · ', $examples ) ); ?></td>
							<td>
								<select id="uaip-sm-map-<?php echo (int) $i; ?>" name="mapping[<?php echo (int) $i; ?>]">
									<option value=""><?php esc_html_e( '— Do not import —', 'uaip-simple-membership' ); ?></option>
									<?php foreach ( $fields as $field ) : ?>
										<option value="<?php echo esc_attr( $field['key'] ); ?>" <?php selected( $current, $field['key'] ); ?>><?php echo esc_html( Uaip_Sm_Fields::label( $field ) ); ?></option>
									<?php endforeach; ?>
									<?php if ( Uaip_Sm_Types::has_company() ) : ?>
										<option value="<?php echo esc_attr( Uaip_Sm_Importer::COMPANY_COLUMN ); ?>" <?php selected( $current, Uaip_Sm_Importer::COMPANY_COLUMN ); ?>><?php esc_html_e( 'Company membership ID (for staff logins)', 'uaip-simple-membership' ); ?></option>
									<?php endif; ?>
								</select>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>

			<h2><?php esc_html_e( '2. How to import', 'uaip-simple-membership' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Find existing members by', 'uaip-simple-membership' ); ?></th>
					<td><fieldset><legend class="screen-reader-text"><?php esc_html_e( 'Find existing members by', 'uaip-simple-membership' ); ?></legend>
						<label><input type="radio" name="options[match]" value="member_no" <?php checked( $o['match'], 'member_no' ); ?>> <?php echo esc_html( Uaip_Sm_Fields::label( Uaip_Sm_Fields::get( 'member_no' ) ) ); ?></label><br>
						<label><input type="radio" name="options[match]" value="email" <?php checked( $o['match'], 'email' ); ?>> <?php echo esc_html( Uaip_Sm_Fields::label( Uaip_Sm_Fields::get( 'email' ) ) ); ?></label>
					</fieldset></td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Members already in the list', 'uaip-simple-membership' ); ?></th>
					<td><fieldset><legend class="screen-reader-text"><?php esc_html_e( 'Members already in the list', 'uaip-simple-membership' ); ?></legend>
						<label><input type="radio" name="options[existing]" value="update" <?php checked( $o['existing'], 'update' ); ?>> <?php esc_html_e( 'Update them with the values in the file', 'uaip-simple-membership' ); ?></label><br>
						<label><input type="radio" name="options[existing]" value="skip" <?php checked( $o['existing'], 'skip' ); ?>> <?php esc_html_e( 'Leave them as they are (only add new members)', 'uaip-simple-membership' ); ?></label>
					</fieldset></td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Empty cells', 'uaip-simple-membership' ); ?></th>
					<td><fieldset><legend class="screen-reader-text"><?php esc_html_e( 'Empty cells', 'uaip-simple-membership' ); ?></legend>
						<label><input type="radio" name="options[empty]" value="keep" <?php checked( $o['empty'], 'keep' ); ?>> <?php esc_html_e( 'Keep the current value', 'uaip-simple-membership' ); ?></label><br>
						<label><input type="radio" name="options[empty]" value="clear" <?php checked( $o['empty'], 'clear' ); ?>> <?php esc_html_e( 'Clear the current value', 'uaip-simple-membership' ); ?></label>
					</fieldset></td>
				</tr>
				<tr>
					<th scope="row"><label for="uaip-sm-default-type"><?php esc_html_e( 'Type of new members', 'uaip-simple-membership' ); ?></label></th>
					<td>
						<select id="uaip-sm-default-type" name="options[default_type]">
							<?php foreach ( Uaip_Sm_Types::all() as $t ) : ?>
								<option value="<?php echo esc_attr( $t['key'] ); ?>" <?php selected( $o['default_type'], $t['key'] ); ?>><?php echo esc_html( Uaip_Sm_Types::label( $t['key'] ) ); ?></option>
							<?php endforeach; ?>
						</select>
						<p class="description"><?php esc_html_e( 'Used when the file has no type column or the cell is empty. "Valid until" is filled from the type when it is empty.', 'uaip-simple-membership' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'First password of new members', 'uaip-simple-membership' ); ?></th>
					<td><fieldset><legend class="screen-reader-text"><?php esc_html_e( 'First password of new members', 'uaip-simple-membership' ); ?></legend>
						<?php if ( '' !== $pf ) : ?>
							<label><input type="radio" name="options[password]" value="field" <?php checked( $o['password'], 'field' ); ?>>
								<?php
								/* translators: %s: field label, e.g. IC number. */
								echo esc_html( sprintf( __( 'From the %s (must be changed at first login)', 'uaip-simple-membership' ), Uaip_Sm_Fields::label( Uaip_Sm_Fields::get( $pf ) ) ) );
								?>
							</label><br>
						<?php endif; ?>
						<label><input type="radio" name="options[password]" value="link" <?php checked( $o['password'], 'link' ); ?>> <?php esc_html_e( 'Email each new member a link to set a password', 'uaip-simple-membership' ); ?></label><br>
						<label><input type="radio" name="options[password]" value="none" <?php checked( $o['password'], 'none' ); ?>> <?php esc_html_e( 'Not now (send links later from the member list)', 'uaip-simple-membership' ); ?></label>
					</fieldset></td>
				</tr>
			</table>
			<p class="uaip-sm-buttons">
				<?php submit_button( __( 'Check the file', 'uaip-simple-membership' ), 'primary', 'submit', false ); ?>
				<a class="button" href="<?php echo esc_url( $cancel ); ?>"><?php esc_html_e( 'Cancel import', 'uaip-simple-membership' ); ?></a>
			</p>
			<p class="description"><?php esc_html_e( 'Checking saves nothing. You see what would be added, updated or refused, and then decide.', 'uaip-simple-membership' ); ?></p>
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
			'cancelUrl'  => wp_nonce_url(
				self::url(
					array(
						'uaip_sm_action' => 'cancel',
						'token'          => $token,
					)
				),
				self::NONCE
			),
			'i18n'       => array(
				'checking'     => __( 'Checking rows…', 'uaip-simple-membership' ),
				'importing'    => __( 'Importing rows…', 'uaip-simple-membership' ),
				/* translators: 1: rows done, 2: all rows. */
				'progress'     => __( '%1$d of %2$d rows', 'uaip-simple-membership' ),
				'checkDone'    => __( 'Check finished. Nothing has been saved yet.', 'uaip-simple-membership' ),
				'runDone'      => __( 'Import finished.', 'uaip-simple-membership' ),
				'failed'       => __( 'Something went wrong. Reload the page to continue where it stopped.', 'uaip-simple-membership' ),
				'willCreate'   => __( 'New members to add', 'uaip-simple-membership' ),
				'willUpdate'   => __( 'Members to update', 'uaip-simple-membership' ),
				'created'      => __( 'Members added', 'uaip-simple-membership' ),
				'updated'      => __( 'Members updated', 'uaip-simple-membership' ),
				'unchanged'    => __( 'Already up to date', 'uaip-simple-membership' ),
				'skipped'      => __( 'Skipped (already members)', 'uaip-simple-membership' ),
				'errors'       => __( 'Rows with problems (not imported)', 'uaip-simple-membership' ),
				'issues'       => __( 'Rows with problems', 'uaip-simple-membership' ),
				'row'          => __( 'Row', 'uaip-simple-membership' ),
				'member'       => __( 'Member', 'uaip-simple-membership' ),
				'problem'      => __( 'Problem', 'uaip-simple-membership' ),
				'moreIssues'   => __( 'Only the first 500 problems are listed.', 'uaip-simple-membership' ),
				/* translators: %d: number of rows. */
				'import'       => __( 'Import %d rows', 'uaip-simple-membership' ),
				'skipNote'     => __( 'Rows with problems will be left out. You can fix them in the file and import it again later.', 'uaip-simple-membership' ),
				'nothing'      => __( 'There is nothing to import.', 'uaip-simple-membership' ),
				'changeCols'   => __( 'Change the column choices', 'uaip-simple-membership' ),
				'cancel'       => __( 'Cancel import', 'uaip-simple-membership' ),
				'toMembers'    => __( 'Go to the member list', 'uaip-simple-membership' ),
				'importAgain'  => __( 'Import another file', 'uaip-simple-membership' ),
			),
		);
		?>
		<p>
			<?php
			echo esc_html(
				sprintf(
					/* translators: 1: file name, 2: number of rows. */
					_n( '%1$s: %2$s member row.', '%1$s: %2$s member rows.', (int) $state['total'], 'uaip-simple-membership' ),
					$state['name'],
					number_format_i18n( (int) $state['total'] )
				)
			);
			?>
		</p>
		<div id="uaip-sm-import-app" data-import-again="<?php echo esc_url( self::url() ); ?>">
			<noscript><p><?php esc_html_e( 'This step needs JavaScript.', 'uaip-simple-membership' ); ?></p></noscript>
		</div>
		<?php wp_add_inline_script( 'uaip-sm-import', 'window.uaipSmImportBoot = ' . wp_json_encode( $boot, JSON_HEX_TAG | JSON_HEX_AMP ) . ';', 'before' ); ?>
		<?php
	}
}
