<?php
/**
 * Membership → Certificates: add many certificates at once from a ZIP whose file names are
 * membership IDs (or another member value), with a preview of the matches first. Also shows
 * whether the private folder is really closed to the web.
 *
 * @package UaipSimpleMembership
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The Certificates screen.
 */
final class Uaip_Sm_Certificates_Page {

	const SLUG  = 'uaip-sm-certificates';
	const NONCE = 'uaip_sm_certzip';

	/**
	 * Error of the last form.
	 *
	 * @var string
	 */
	private $error = '';

	/**
	 * Registers hooks.
	 */
	public function register_hooks() {
		add_action( 'admin_menu', array( $this, 'add_page' ), 26 );
	}

	/**
	 * Adds the submenu page.
	 */
	public function add_page() {
		$hook = add_submenu_page(
			Uaip_Sm_Admin_Menu::SLUG,
			__( 'Certificates', 'uaip-simple-membership' ),
			__( 'Certificates', 'uaip-simple-membership' ),
			Uaip_Sm_Install::CAP_MANAGE,
			self::SLUG,
			array( $this, 'render' )
		);
		if ( $hook ) {
			add_action( 'load-' . $hook, array( $this, 'handle' ) );
		}
	}

	/**
	 * URL of the screen.
	 *
	 * @param array<string,string> $args Query arguments.
	 * @return string
	 */
	private static function url( $args = array() ) {
		return add_query_arg( $args, admin_url( 'admin.php?page=' . self::SLUG ) );
	}

	/**
	 * Upload, add, cancel and re-check, before output.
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
		// phpcs:disable WordPress.Security.NonceVerification -- checked just above.
		$token = isset( $_REQUEST['token'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['token'] ) ) : '';
		$match = isset( $_REQUEST['match'] ) ? sanitize_key( wp_unslash( $_REQUEST['match'] ) ) : 'member_no';

		if ( 'upload' === $action ) {
			if ( empty( $_FILES['zip']['tmp_name'] ) || ! empty( $_FILES['zip']['error'] ) ) {
				$this->error = __( 'Choose a ZIP file to upload. It may also be larger than this server accepts.', 'uaip-simple-membership' );
				return;
			}
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- the upload array goes to wp_handle_upload().
			$got = Uaip_Sm_Storage::receive( $_FILES['zip'], array( 'zip' => 'application/zip' ), __( 'Choose a ZIP file of up to 200 MB.', 'uaip-simple-membership' ) );
			if ( is_wp_error( $got ) ) {
				$this->error = $got->get_error_message();
				return;
			}
			$result = Uaip_Sm_Cert_Zip::start( $got['file'], $got['name'] );
			wp_delete_file( $got['file'] );
			if ( is_wp_error( $result ) ) {
				$this->error = $result->get_error_message();
				return;
			}
			wp_safe_redirect(
				self::url(
					array(
						'token' => $result,
						'match' => $match,
					)
				)
			);
			exit;
		}
		if ( 'add' === $action ) {
			$opts                  = isset( $_POST['cert'] ) && is_array( $_POST['cert'] ) ? map_deep( wp_unslash( $_POST['cert'] ), 'sanitize_text_field' ) : array();
			$opts['match']         = $match;
			$opts['replace']       = ! empty( $_POST['replace'] );
			$opts['notify']        = ! empty( $_POST['notify'] );
			$opts['cert_no_field'] = isset( $_POST['cert_no_field'] ) ? sanitize_key( wp_unslash( $_POST['cert_no_field'] ) ) : '';
			$result                = Uaip_Sm_Cert_Zip::commit( $token, $opts );
			if ( is_wp_error( $result ) ) {
				$this->error = $result->get_error_message();
				return;
			}
			wp_safe_redirect( self::url( array_map( 'strval', $result ) + array( 'done' => '1' ) ) );
			exit;
		}
		if ( 'cancel' === $action ) {
			Uaip_Sm_Cert_Zip::discard( $token );
			wp_safe_redirect( self::url() );
			exit;
		}
		if ( 'recheck' === $action ) {
			Uaip_Sm_Files::direct_access( true );
			wp_safe_redirect( self::url() );
			exit;
		}
		// phpcs:enable
	}

	/**
	 * Renders the screen.
	 */
	public function render() {
		if ( ! current_user_can( Uaip_Sm_Install::CAP_MANAGE ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to manage certificates.', 'uaip-simple-membership' ) );
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display only; the batch belongs to the current user.
		$token = isset( $_GET['token'] ) ? sanitize_text_field( wp_unslash( $_GET['token'] ) ) : '';
		$match = isset( $_REQUEST['match'] ) ? sanitize_key( wp_unslash( $_REQUEST['match'] ) ) : 'member_no';
		$done  = isset( $_GET['done'] );
		$c     = array();
		foreach ( array( 'added', 'unmatched', 'failed', 'notified' ) as $k ) {
			$c[ $k ] = isset( $_GET[ $k ] ) ? absint( $_GET[ $k ] ) : 0;
		}
		// phpcs:enable
		$fields = Uaip_Sm_Cert_Zip::match_fields();
		$match  = isset( $fields[ $match ] ) ? $match : 'member_no';
		$state  = '' !== $token ? Uaip_Sm_Cert_Zip::get( $token ) : null;

		echo '<div class="wrap uaip-sm-wrap"><h1>' . esc_html__( 'Certificates', 'uaip-simple-membership' ) . '</h1>';
		if ( '' !== $this->error ) {
			echo '<div class="notice notice-error"><p>' . esc_html( $this->error ) . '</p></div>';
		}
		if ( $done ) {
			$parts = array(
				/* translators: %d: number of certificates. */
				sprintf( _n( '%d certificate added.', '%d certificates added.', $c['added'], 'uaip-simple-membership' ), $c['added'] ),
			);
			if ( $c['notified'] ) {
				/* translators: %d: number of members. */
				$parts[] = sprintf( _n( '%d member emailed.', '%d members emailed.', $c['notified'], 'uaip-simple-membership' ), $c['notified'] );
			}
			if ( $c['unmatched'] ) {
				/* translators: %d: number of files. */
				$parts[] = sprintf( _n( '%d file had no matching member and was left out.', '%d files had no matching member and were left out.', $c['unmatched'], 'uaip-simple-membership' ), $c['unmatched'] );
			}
			if ( $c['failed'] ) {
				/* translators: %d: number of files. */
				$parts[] = sprintf( _n( '%d file could not be added (not a real PDF, JPG or PNG).', '%d files could not be added (not real PDF, JPG or PNG files).', $c['failed'], 'uaip-simple-membership' ), $c['failed'] );
			}
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( implode( ' ', $parts ) ) . '</p></div>';
		}
		if ( '' !== $token && ! $state ) {
			echo '<div class="notice notice-warning"><p>' . esc_html__( 'This upload has expired. Please upload the ZIP again.', 'uaip-simple-membership' ) . '</p></div>';
		}

		if ( $state ) {
			$this->render_preview( $token, $state, $match, $fields );
		} else {
			$this->render_upload( $match, $fields );
			$this->render_privacy_check();
		}
		echo '</div>';
	}

	/**
	 * The ZIP upload form.
	 *
	 * @param string               $match  Selected match field.
	 * @param array<string,string> $fields Match fields.
	 */
	private function render_upload( $match, $fields ) {
		?>
		<div class="uaip-sm-card">
			<h2><?php esc_html_e( 'Add many certificates at once', 'uaip-simple-membership' ); ?></h2>
			<p><?php esc_html_e( 'Put the certificate files (PDF, JPG or PNG) in a ZIP file. Name each file after the member, for example ABC-2026-0012.pdf. You see which file goes to which member before anything is added.', 'uaip-simple-membership' ); ?></p>
			<p><?php esc_html_e( 'To add one certificate, open the member and use "Add a certificate".', 'uaip-simple-membership' ); ?></p>
			<form method="post" enctype="multipart/form-data" action="<?php echo esc_url( self::url() ); ?>">
				<?php wp_nonce_field( self::NONCE ); ?>
				<input type="hidden" name="uaip_sm_action" value="upload">
				<p>
					<label for="uaip-sm-zip"><?php esc_html_e( 'ZIP file', 'uaip-simple-membership' ); ?></label><br>
					<input type="file" id="uaip-sm-zip" name="zip" accept=".zip,application/zip" required>
				</p>
				<p>
					<label for="uaip-sm-zip-match"><?php esc_html_e( 'File names are the member’s', 'uaip-simple-membership' ); ?></label><br>
					<select id="uaip-sm-zip-match" name="match">
						<?php foreach ( $fields as $key => $label ) : ?>
							<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $match, $key ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
				</p>
				<?php submit_button( __( 'Upload and preview', 'uaip-simple-membership' ), 'primary', 'submit', false ); ?>
			</form>
		</div>
		<?php
	}

	/**
	 * Result of the direct-access test.
	 */
	private function render_privacy_check() {
		$state   = Uaip_Sm_Files::direct_access();
		$recheck = wp_nonce_url( self::url( array( 'uaip_sm_action' => 'recheck' ) ), self::NONCE );
		$texts   = array(
			'closed'  => array( 'success', __( 'Certificate files cannot be opened directly from the web. Good.', 'uaip-simple-membership' ) ),
			'open'    => array( 'error', __( 'Certificate files CAN be opened directly from the web: the server ignores .htaccess (normal on nginx). See Tools → Site Health for the fix.', 'uaip-simple-membership' ) ),
			'unknown' => array( 'warning', __( 'The site could not test whether certificate files are closed to the web. See Tools → Site Health.', 'uaip-simple-membership' ) ),
		);
		list( $kind, $text ) = $texts[ $state ];
		printf(
			'<div class="notice notice-%1$s inline uaip-sm-privacy"><p>%2$s <a href="%3$s">%4$s</a></p></div>',
			esc_attr( $kind ),
			esc_html( $text ),
			esc_url( $recheck ),
			esc_html__( 'Check again', 'uaip-simple-membership' )
		);
	}

	/**
	 * Matches and the options for adding them.
	 *
	 * @param string               $token  Token.
	 * @param array<string,mixed>  $state  Batch.
	 * @param string               $match  Match field.
	 * @param array<string,string> $fields Match fields.
	 */
	private function render_preview( $token, $state, $match, $fields ) {
		$rows    = Uaip_Sm_Cert_Zip::preview( $state, $match );
		$matched = count(
			array_filter(
				$rows,
				static function ( $r ) {
					return null !== $r['member'];
				}
			)
		);
		$cancel  = wp_nonce_url(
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
					/* translators: 1: ZIP name, 2: files matched, 3: all files. */
					__( '%1$s: %2$d of %3$d files match a member.', 'uaip-simple-membership' ),
					$state['name'],
					$matched,
					count( $rows )
				)
			);
			?>
		</p>
		<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>" class="uaip-sm-rematch">
			<input type="hidden" name="page" value="<?php echo esc_attr( self::SLUG ); ?>">
			<input type="hidden" name="token" value="<?php echo esc_attr( $token ); ?>">
			<label for="uaip-sm-rematch"><?php esc_html_e( 'File names are the member’s', 'uaip-simple-membership' ); ?></label>
			<select id="uaip-sm-rematch" name="match">
				<?php foreach ( $fields as $key => $label ) : ?>
					<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $match, $key ); ?>><?php echo esc_html( $label ); ?></option>
				<?php endforeach; ?>
			</select>
			<?php submit_button( __( 'Match again', 'uaip-simple-membership' ), 'secondary', '', false ); ?>
		</form>

		<table class="widefat striped uaip-sm-zip-table">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'File', 'uaip-simple-membership' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Member', 'uaip-simple-membership' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $rows as $row ) : ?>
					<tr>
						<td><?php echo esc_html( $row['name'] ); ?></td>
						<?php if ( $row['member'] ) : ?>
							<td>
								<a href="<?php echo esc_url( Uaip_Sm_Members_Page::edit_url( (int) $row['member']['id'] ) ); ?>"><?php echo esc_html( $row['member']['member_no'] ); ?></a>
								<?php echo esc_html( Uaip_Sm_Members::value( $row['member'], 'name' ) ); ?>
								<?php if ( '' !== $row['note'] ) : ?>
									<br><span class="description"><?php echo esc_html( $row['note'] ); ?></span>
								<?php endif; ?>
							</td>
						<?php else : ?>
							<td class="is-unmatched"><?php esc_html_e( 'No matching member: left out', 'uaip-simple-membership' ); ?></td>
						<?php endif; ?>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>

		<form method="post" action="<?php echo esc_url( self::url() ); ?>" class="uaip-sm-card uaip-sm-upload">
			<?php wp_nonce_field( self::NONCE ); ?>
			<input type="hidden" name="uaip_sm_action" value="add">
			<input type="hidden" name="token" value="<?php echo esc_attr( $token ); ?>">
			<input type="hidden" name="match" value="<?php echo esc_attr( $match ); ?>">
			<h2><?php esc_html_e( 'Details for every certificate in the ZIP', 'uaip-simple-membership' ); ?></h2>
			<div class="uaip-sm-upload-grid">
				<p><label for="uaip-sm-zip-title"><?php esc_html_e( 'Title', 'uaip-simple-membership' ); ?></label>
					<input type="text" id="uaip-sm-zip-title" name="cert[title]" class="regular-text" placeholder="<?php esc_attr_e( 'Certificate', 'uaip-simple-membership' ); ?>"></p>
				<p><label for="uaip-sm-zip-issued"><?php esc_html_e( 'Issued on', 'uaip-simple-membership' ); ?></label>
					<input type="date" id="uaip-sm-zip-issued" name="cert[issued_on]"></p>
				<p><label for="uaip-sm-zip-expires"><?php esc_html_e( 'Valid until', 'uaip-simple-membership' ); ?></label>
					<input type="date" id="uaip-sm-zip-expires" name="cert[expires_on]"></p>
				<p><label for="uaip-sm-zip-certno"><?php esc_html_e( 'Certificate no. from', 'uaip-simple-membership' ); ?></label>
					<select id="uaip-sm-zip-certno" name="cert_no_field">
						<option value=""><?php esc_html_e( '— None —', 'uaip-simple-membership' ); ?></option>
						<?php foreach ( $fields as $key => $label ) : ?>
							<option value="<?php echo esc_attr( $key ); ?>" <?php selected( 'member_no' !== $match ? $match : '', $key ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select></p>
			</div>
			<p><label><input type="checkbox" name="replace" value="1"> <?php esc_html_e( 'Replace a member’s certificate that has the same title', 'uaip-simple-membership' ); ?></label></p>
			<p><label><input type="checkbox" name="notify" value="1"> <?php esc_html_e( 'Email each member that a certificate is ready', 'uaip-simple-membership' ); ?></label></p>
			<p class="uaip-sm-buttons">
				<?php
				submit_button(
					/* translators: %d: number of certificates. */
					sprintf( _n( 'Add %d certificate', 'Add %d certificates', $matched, 'uaip-simple-membership' ), $matched ),
					'primary',
					'submit',
					false,
					0 === $matched ? array( 'disabled' => 'disabled' ) : array()
				);
				?>
				<a class="button" href="<?php echo esc_url( $cancel ); ?>"><?php esc_html_e( 'Cancel', 'uaip-simple-membership' ); ?></a>
			</p>
		</form>
		<?php
	}
}
