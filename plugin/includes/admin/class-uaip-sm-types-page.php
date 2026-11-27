<?php
/**
 * Membership → Membership Types: name, default validity and member number pattern of each
 * type. A plain form that posts back to the same screen.
 *
 * @package UaipSimpleMembership
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The Membership Types screen.
 */
final class Uaip_Sm_Types_Page {

	const SLUG  = 'uaip-sm-types';
	const NONCE = 'uaip_sm_save_types';

	/**
	 * Error from the last save, shown above the form.
	 *
	 * @var string
	 */
	private $error = '';

	/**
	 * Rows as submitted, when a save failed.
	 *
	 * @var array<int,array<string,string>>|null
	 */
	private $posted = null;

	/**
	 * Registers hooks.
	 */
	public function register_hooks() {
		add_action( 'admin_menu', array( $this, 'add_page' ), 25 );
	}

	/**
	 * Adds the submenu page.
	 */
	public function add_page() {
		$hook = add_submenu_page(
			Uaip_Sm_Admin_Menu::SLUG,
			__( 'Membership Types', 'uaip-simple-membership' ),
			__( 'Membership Types', 'uaip-simple-membership' ),
			Uaip_Sm_Install::CAP_MANAGE,
			self::SLUG,
			array( $this, 'render' )
		);
		if ( $hook ) {
			add_action( 'load-' . $hook, array( $this, 'handle_post' ) );
		}
	}

	/**
	 * Saves the form before the screen is printed.
	 */
	public function handle_post() {
		if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== $_SERVER['REQUEST_METHOD'] ) {
			return;
		}
		if ( ! current_user_can( Uaip_Sm_Install::CAP_MANAGE ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to change membership types.', 'uaip-simple-membership' ), 403 );
		}
		check_admin_referer( self::NONCE );

		$rows = array();
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each value is sanitised in Uaip_Sm_Types::clean().
		$raw = isset( $_POST['types'] ) && is_array( $_POST['types'] ) ? wp_unslash( $_POST['types'] ) : array();
		foreach ( $raw as $row ) {
			if ( ! is_array( $row ) || ! empty( $row['remove'] ) ) {
				continue;
			}
			$key = isset( $row['key'] ) ? sanitize_key( (string) $row['key'] ) : '';
			if ( '' === $key && isset( $row['label'] ) && '' !== trim( (string) $row['label'] ) ) {
				$key = sanitize_key( str_replace( ' ', '-', remove_accents( (string) $row['label'] ) ) );
			}
			if ( '' === $key ) {
				continue;
			}
			$rows[] = array(
				'key'      => $key,
				'label'    => isset( $row['label'] ) ? (string) $row['label'] : '',
				'validity' => isset( $row['validity'] ) ? (string) $row['validity'] : '12',
				'pattern'  => isset( $row['pattern'] ) ? (string) $row['pattern'] : '',
				'company'  => ! empty( $row['company'] ),
			);
		}

		$result = Uaip_Sm_Types::save( $rows );
		if ( is_wp_error( $result ) ) {
			$this->error  = $result->get_error_message();
			$this->posted = array_map( array( 'Uaip_Sm_Types', 'clean' ), $rows );
			return;
		}
		wp_safe_redirect( add_query_arg( 'updated', '1', admin_url( 'admin.php?page=' . self::SLUG ) ) );
		exit;
	}

	/**
	 * Renders the screen.
	 */
	public function render() {
		if ( ! current_user_can( Uaip_Sm_Install::CAP_MANAGE ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to change membership types.', 'uaip-simple-membership' ) );
		}
		$saved    = Uaip_Sm_Types::all();
		$rows     = null !== $this->posted ? $this->posted : $saved;
		$existing = wp_list_pluck( $saved, 'key' );
		$counts   = Uaip_Sm_Types::counts();
		$validity = Uaip_Sm_Types::validity_labels();
		$rows[]   = array(
			'key'      => '',
			'label'    => '',
			'validity' => '12',
			'pattern'  => '',
			'company'  => false,
		);
		?>
		<div class="wrap uaip-sm-wrap">
			<h1><?php esc_html_e( 'Membership Types', 'uaip-simple-membership' ); ?></h1>
			<?php if ( '' !== $this->error ) : ?>
				<div class="notice notice-error"><p><?php echo esc_html( $this->error ); ?></p></div>
			<?php elseif ( isset( $_GET['updated'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only. ?>
				<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Membership types saved.', 'uaip-simple-membership' ); ?></p></div>
			<?php endif; ?>
			<p><?php esc_html_e( 'For example Individual, Corporate or Student. The validity fills in "Valid until" for new members and renewals. A number pattern suggests the next membership ID; you can always type your own.', 'uaip-simple-membership' ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin.php?page=' . self::SLUG ) ); ?>">
				<?php wp_nonce_field( self::NONCE ); ?>
				<table class="widefat striped uaip-sm-types-table">
					<thead>
						<tr>
							<th scope="col"><?php esc_html_e( 'Name', 'uaip-simple-membership' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Key', 'uaip-simple-membership' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Validity', 'uaip-simple-membership' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Number pattern', 'uaip-simple-membership' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Company with staff logins', 'uaip-simple-membership' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Members', 'uaip-simple-membership' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Remove', 'uaip-simple-membership' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php
						foreach ( $rows as $i => $row ) :
							$is_new = '' === $row['key'] || ! in_array( $row['key'], $existing, true );
							$count  = isset( $counts[ $row['key'] ] ) ? $counts[ $row['key'] ] : 0;
							$name   = 'types[' . $i . ']';
							$label  = '' !== $row['label'] ? $row['label'] : ( '' !== $row['key'] ? Uaip_Sm_Types::label( $row['key'] ) : '' );
							?>
							<tr>
								<td>
									<label class="screen-reader-text" for="uaip-sm-type-label-<?php echo (int) $i; ?>"><?php esc_html_e( 'Name', 'uaip-simple-membership' ); ?></label>
									<input type="text" class="regular-text" id="uaip-sm-type-label-<?php echo (int) $i; ?>" name="<?php echo esc_attr( $name ); ?>[label]" value="<?php echo esc_attr( $label ); ?>" maxlength="100" <?php echo '' === $row['key'] ? 'placeholder="' . esc_attr__( 'New type', 'uaip-simple-membership' ) . '"' : ''; ?>>
								</td>
								<td>
									<?php if ( $is_new ) : ?>
										<label class="screen-reader-text" for="uaip-sm-type-key-<?php echo (int) $i; ?>"><?php esc_html_e( 'Key', 'uaip-simple-membership' ); ?></label>
										<input type="text" class="code" id="uaip-sm-type-key-<?php echo (int) $i; ?>" name="<?php echo esc_attr( $name ); ?>[key]" value="<?php echo esc_attr( $row['key'] ); ?>" maxlength="64" pattern="[a-z][a-z0-9_\-]*" placeholder="<?php esc_attr_e( 'from the name', 'uaip-simple-membership' ); ?>">
									<?php else : ?>
										<code><?php echo esc_html( $row['key'] ); ?></code>
										<input type="hidden" name="<?php echo esc_attr( $name ); ?>[key]" value="<?php echo esc_attr( $row['key'] ); ?>">
									<?php endif; ?>
								</td>
								<td>
									<label class="screen-reader-text" for="uaip-sm-type-validity-<?php echo (int) $i; ?>"><?php esc_html_e( 'Validity', 'uaip-simple-membership' ); ?></label>
									<select id="uaip-sm-type-validity-<?php echo (int) $i; ?>" name="<?php echo esc_attr( $name ); ?>[validity]">
										<?php foreach ( $validity as $value => $text ) : ?>
											<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $row['validity'], (string) $value ); ?>><?php echo esc_html( $text ); ?></option>
										<?php endforeach; ?>
									</select>
								</td>
								<td>
									<label class="screen-reader-text" for="uaip-sm-type-pattern-<?php echo (int) $i; ?>"><?php esc_html_e( 'Number pattern', 'uaip-simple-membership' ); ?></label>
									<input type="text" class="code" id="uaip-sm-type-pattern-<?php echo (int) $i; ?>" name="<?php echo esc_attr( $name ); ?>[pattern]" value="<?php echo esc_attr( $row['pattern'] ); ?>" maxlength="60" placeholder="ABC-{YYYY}-{####}">
								</td>
								<td>
									<label>
										<input type="checkbox" name="<?php echo esc_attr( $name ); ?>[company]" value="1" <?php checked( ! empty( $row['company'] ) ); ?>>
										<span class="screen-reader-text"><?php esc_html_e( 'Company membership with staff logins', 'uaip-simple-membership' ); ?></span>
									</label>
								</td>
								<td><?php echo '' === $row['key'] ? '' : esc_html( number_format_i18n( $count ) ); ?></td>
								<td>
									<?php if ( '' !== $row['key'] ) : ?>
										<label>
											<input type="checkbox" name="<?php echo esc_attr( $name ); ?>[remove]" value="1" <?php disabled( $count > 0 ); ?>>
											<span class="screen-reader-text"><?php esc_html_e( 'Remove this type', 'uaip-simple-membership' ); ?></span>
										</label>
									<?php endif; ?>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
				<p class="description"><?php esc_html_e( 'Pattern tokens: {YYYY} year, {YY} short year, {MM} month, {####} running number with that many digits. Fill in the empty last row to add a type.', 'uaip-simple-membership' ); ?></p>
				<p class="description"><?php esc_html_e( 'Company with staff logins: the company record holds the membership (validity, invoice, fees, certificates) and has no login of its own. Each staff person gets a login of their own, numbered from the company\'s membership ID (e.g. ABC-0003-01), and sees the company\'s membership in the portal. Choose this before adding members of the type.', 'uaip-simple-membership' ); ?></p>
				<?php submit_button( __( 'Save types', 'uaip-simple-membership' ) ); ?>
			</form>
		</div>
		<?php
	}
}
