<?php
/**
 * Membership → Fields. The screen itself is a small script (build/admin/fields.js) that
 * edits the list and saves it through REST; this class prints its data and strings.
 *
 * @package UaipSimpleMembership
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The Fields screen.
 */
final class Uaip_Sm_Fields_Page {

	const SLUG = 'uaip-sm-fields';

	/**
	 * Hook suffix of the screen.
	 *
	 * @var string
	 */
	private $hook = '';

	/**
	 * Registers hooks.
	 */
	public function register_hooks() {
		add_action( 'admin_menu', array( $this, 'add_page' ), 20 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	/**
	 * Adds the submenu page.
	 */
	public function add_page() {
		$this->hook = (string) add_submenu_page(
			Uaip_Sm_Admin_Menu::SLUG,
			__( 'Member Fields', 'uaip-simple-membership' ),
			__( 'Fields', 'uaip-simple-membership' ),
			Uaip_Sm_Install::CAP_MANAGE,
			self::SLUG,
			array( $this, 'render' )
		);
	}

	/**
	 * Loads the screen script.
	 *
	 * @param string $hook_suffix Current screen.
	 */
	public function enqueue( $hook_suffix ) {
		if ( $hook_suffix !== $this->hook ) {
			return;
		}
		$js = 'build/admin/fields.js';
		if ( is_readable( UAIP_SM_DIR . $js ) ) {
			wp_enqueue_script( 'uaip-sm-fields', UAIP_SM_URL . $js, array(), (string) filemtime( UAIP_SM_DIR . $js ), array( 'in_footer' => true ) );
		}
	}

	/**
	 * Data and translated strings for the script.
	 *
	 * @return array<string,mixed>
	 */
	private function boot() {
		$types = array();
		foreach ( Uaip_Sm_Types::all() as $type ) {
			$types[] = array(
				'key'     => $type['key'],
				'label'   => Uaip_Sm_Types::label( $type['key'] ),
				'company' => ! empty( $type['company'] ),
			);
		}
		return array_merge(
			Uaip_Sm_Rest::fields_payload(),
			array(
				'restUrl'         => rest_url( Uaip_Sm_Rest::NS . '/fields' ),
				'nonce'           => wp_create_nonce( 'wp_rest' ),
				'fieldTypes'      => Uaip_Sm_Fields::type_labels(),
				'membershipTypes' => $types,
				'templates'       => array_values(
					array_map(
						static function ( $key, $tpl ) {
							return array(
								'key'    => $key,
								'label'  => $tpl['label'],
								'fields' => $tpl['fields'],
							);
						},
						array_keys( Uaip_Sm_Templates::all() ),
						Uaip_Sm_Templates::all()
					)
				),
				'i18n'            => array(
					'add'                 => __( 'Add field', 'uaip-simple-membership' ),
					'preset'              => __( 'Usual fields of', 'uaip-simple-membership' ),
					'presetAdd'           => __( 'Add these fields', 'uaip-simple-membership' ),
					/* translators: %s: list of field labels. */
					'presetAdded'         => __( 'Fields added: %s. Change what you need, then save. Membership types are set up under Membership Types.', 'uaip-simple-membership' ),
					'presetNothing'       => __( 'Those fields are already in the list.', 'uaip-simple-membership' ),
					'save'                => __( 'Save fields', 'uaip-simple-membership' ),
					'saving'              => __( 'Saving…', 'uaip-simple-membership' ),
					'saved'               => __( 'Fields saved.', 'uaip-simple-membership' ),
					'saveFailed'          => __( 'The fields could not be saved. Please try again.', 'uaip-simple-membership' ),
					'needLabel'           => __( 'Every field needs a label and a key.', 'uaip-simple-membership' ),
					'label'               => __( 'Label', 'uaip-simple-membership' ),
					'key'                 => __( 'Key', 'uaip-simple-membership' ),
					'keyHelp'             => __( 'Used in imports, exports and email tags such as {phone}. Letters a-z, digits and _.', 'uaip-simple-membership' ),
					'keyChangeWarn'       => __( 'Members already have values for this field. They are moved to the new key when you save.', 'uaip-simple-membership' ),
					'type'                => __( 'Type', 'uaip-simple-membership' ),
					'typeChangeWarn'      => __( 'Members already have values for this field. Changing the type keeps them as they are; check them afterwards.', 'uaip-simple-membership' ),
					'options'             => __( 'Choices', 'uaip-simple-membership' ),
					'optionsHelp'         => __( 'One per line.', 'uaip-simple-membership' ),
					'format'              => __( 'Format', 'uaip-simple-membership' ),
					'formatMykad'         => __( 'Malaysian MyKad number (900101-10-5678)', 'uaip-simple-membership' ),
					'help'                => __( 'Help text', 'uaip-simple-membership' ),
					'visibility'          => __( 'Members', 'uaip-simple-membership' ),
					'vis_admin'           => __( 'Hidden from the member', 'uaip-simple-membership' ),
					'vis_member_view'     => __( 'Shown in the member portal', 'uaip-simple-membership' ),
					'vis_member_edit'     => __( 'Member can change it', 'uaip-simple-membership' ),
					'flags'               => __( 'Options', 'uaip-simple-membership' ),
					'required'            => __( 'Required', 'uaip-simple-membership' ),
					'unique'              => __( 'Unique', 'uaip-simple-membership' ),
					'sensitive'           => __( 'Sensitive (masked)', 'uaip-simple-membership' ),
					'searchable'          => __( 'Searchable', 'uaip-simple-membership' ),
					'inList'              => __( 'Column in member list', 'uaip-simple-membership' ),
					'scope'               => __( 'In company memberships', 'uaip-simple-membership' ),
					'scope_person'        => __( 'Each staff person has their own', 'uaip-simple-membership' ),
					'scope_company'       => __( 'Belongs to the company (all staff see it)', 'uaip-simple-membership' ),
					'scope_company_primary' => __( 'Belongs to the company (only the primary contact sees it)', 'uaip-simple-membership' ),
					'scopeShort_company'  => __( 'Company', 'uaip-simple-membership' ),
					'scopeShort_company_primary' => __( 'Company, primary contact', 'uaip-simple-membership' ),
					'appliesTo'           => __( 'Membership types', 'uaip-simple-membership' ),
					'appliesToHelp'       => __( 'Leave all unticked to use the field for every type.', 'uaip-simple-membership' ),
					'values'              => __( 'Values', 'uaip-simple-membership' ),
					'order'               => __( 'Order', 'uaip-simple-membership' ),
					'actions'             => __( 'Actions', 'uaip-simple-membership' ),
					'core'                => __( 'Core', 'uaip-simple-membership' ),
					'coreLabelHelp'       => __( 'Core fields cannot be deleted. Leave the label empty to use the default in each site language.', 'uaip-simple-membership' ),
					'edit'                => __( 'Edit', 'uaip-simple-membership' ),
					'close'               => __( 'Close', 'uaip-simple-membership' ),
					'done'                => __( 'Done', 'uaip-simple-membership' ),
					'delete'              => __( 'Delete', 'uaip-simple-membership' ),
					'newField'            => __( '(new field)', 'uaip-simple-membership' ),
					/* translators: %s: field label. */
					'moveUp'              => __( 'Move %s up', 'uaip-simple-membership' ),
					/* translators: %s: field label. */
					'moveDown'            => __( 'Move %s down', 'uaip-simple-membership' ),
					/* translators: %s: field label. */
					'confirmDelete'       => __( 'Delete the field "%s"?', 'uaip-simple-membership' ),
					/* translators: 1: field label, 2: number of members. */
					'confirmDeleteValues' => __( 'Delete the field "%1$s"? %2$d members have a value for it, which will be deleted when you save.', 'uaip-simple-membership' ),
				),
			)
		);
	}

	/**
	 * Renders the screen.
	 */
	public function render() {
		if ( ! current_user_can( Uaip_Sm_Install::CAP_MANAGE ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to change member fields.', 'uaip-simple-membership' ) );
		}
		?>
		<div class="wrap uaip-sm-wrap">
			<h1><?php esc_html_e( 'Member Fields', 'uaip-simple-membership' ); ?></h1>
			<p><?php esc_html_e( 'The details you keep for each member. Drag rows or use the arrows to change the order of the member form and portal.', 'uaip-simple-membership' ); ?></p>
			<div id="uaip-sm-fields-app">
				<noscript><p><?php esc_html_e( 'This screen needs JavaScript.', 'uaip-simple-membership' ); ?></p></noscript>
			</div>
			<script type="application/json" id="uaip-sm-fields-data"><?php echo wp_json_encode( $this->boot(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON data with <, > and & escaped. ?></script>
		</div>
		<?php
	}
}
