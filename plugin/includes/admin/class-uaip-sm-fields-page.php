<?php
/**
 * Membership → Fields. The screen itself is a small script (build/admin/fields.js) that
 * edits the list and saves it through REST; this class prints its data and strings.
 *
 * @package UaipMemberRegister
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
			__( 'Member Fields', 'uaip-member-register' ),
			__( 'Fields', 'uaip-member-register' ),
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
			wp_add_inline_script( 'uaip-sm-fields', 'window.uaipSmFieldsBoot = ' . wp_json_encode( $this->boot(), JSON_HEX_TAG | JSON_HEX_AMP ) . ';', 'before' );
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
					'add'                 => __( 'Add field', 'uaip-member-register' ),
					'preset'              => __( 'Usual fields of', 'uaip-member-register' ),
					'presetAdd'           => __( 'Add these fields', 'uaip-member-register' ),
					/* translators: %s: list of field labels. */
					'presetAdded'         => __( 'Fields added: %s. Change what you need, then save. Membership types are set up under Membership Types.', 'uaip-member-register' ),
					'presetNothing'       => __( 'Those fields are already in the list.', 'uaip-member-register' ),
					'save'                => __( 'Save fields', 'uaip-member-register' ),
					'saving'              => __( 'Saving…', 'uaip-member-register' ),
					'saved'               => __( 'Fields saved.', 'uaip-member-register' ),
					'saveFailed'          => __( 'The fields could not be saved. Please try again.', 'uaip-member-register' ),
					'needLabel'           => __( 'Every field needs a label and a key.', 'uaip-member-register' ),
					'label'               => __( 'Label', 'uaip-member-register' ),
					'key'                 => __( 'Key', 'uaip-member-register' ),
					'keyHelp'             => __( 'Used in imports, exports and email tags such as {phone}. Letters a-z, digits and _.', 'uaip-member-register' ),
					'keyChangeWarn'       => __( 'Members already have values for this field. They are moved to the new key when you save.', 'uaip-member-register' ),
					'type'                => __( 'Type', 'uaip-member-register' ),
					'typeChangeWarn'      => __( 'Members already have values for this field. Changing the type keeps them as they are; check them afterwards.', 'uaip-member-register' ),
					'options'             => __( 'Choices', 'uaip-member-register' ),
					'optionsHelp'         => __( 'One per line.', 'uaip-member-register' ),
					'format'              => __( 'Format', 'uaip-member-register' ),
					'formatMykad'         => __( 'Malaysian MyKad number (900101-10-5678)', 'uaip-member-register' ),
					'help'                => __( 'Help text', 'uaip-member-register' ),
					'visibility'          => __( 'Members', 'uaip-member-register' ),
					'vis_admin'           => __( 'Hidden from the member', 'uaip-member-register' ),
					'vis_member_view'     => __( 'Shown in the member portal', 'uaip-member-register' ),
					'vis_member_edit'     => __( 'Member can change it', 'uaip-member-register' ),
					'flags'               => __( 'Options', 'uaip-member-register' ),
					'required'            => __( 'Required', 'uaip-member-register' ),
					'unique'              => __( 'Unique', 'uaip-member-register' ),
					'sensitive'           => __( 'Sensitive (masked)', 'uaip-member-register' ),
					'searchable'          => __( 'Searchable', 'uaip-member-register' ),
					'inList'              => __( 'Column in member list', 'uaip-member-register' ),
					'scope'               => __( 'In company memberships', 'uaip-member-register' ),
					'scope_person'        => __( 'Each staff person has their own', 'uaip-member-register' ),
					'scope_company'       => __( 'Belongs to the company (all staff see it)', 'uaip-member-register' ),
					'scope_company_primary' => __( 'Belongs to the company (only the primary contact sees it)', 'uaip-member-register' ),
					'scopeShort_company'  => __( 'Company', 'uaip-member-register' ),
					'scopeShort_company_primary' => __( 'Company, primary contact', 'uaip-member-register' ),
					'appliesTo'           => __( 'Membership types', 'uaip-member-register' ),
					'appliesToHelp'       => __( 'Leave all unticked to use the field for every type.', 'uaip-member-register' ),
					'values'              => __( 'Values', 'uaip-member-register' ),
					'order'               => __( 'Order', 'uaip-member-register' ),
					'actions'             => __( 'Actions', 'uaip-member-register' ),
					'core'                => __( 'Core', 'uaip-member-register' ),
					'coreLabelHelp'       => __( 'Core fields cannot be deleted. Leave the label empty to use the default in each site language.', 'uaip-member-register' ),
					'edit'                => __( 'Edit', 'uaip-member-register' ),
					'close'               => __( 'Close', 'uaip-member-register' ),
					'done'                => __( 'Done', 'uaip-member-register' ),
					'delete'              => __( 'Delete', 'uaip-member-register' ),
					'newField'            => __( '(new field)', 'uaip-member-register' ),
					/* translators: %s: field label. */
					'moveUp'              => __( 'Move %s up', 'uaip-member-register' ),
					/* translators: %s: field label. */
					'moveDown'            => __( 'Move %s down', 'uaip-member-register' ),
					/* translators: %s: field label. */
					'confirmDelete'       => __( 'Delete the field "%s"?', 'uaip-member-register' ),
					/* translators: 1: field label, 2: number of members. */
					'confirmDeleteValues' => __( 'Delete the field "%1$s"? %2$d members have a value for it, which will be deleted when you save.', 'uaip-member-register' ),
				),
			)
		);
	}

	/**
	 * Renders the screen.
	 */
	public function render() {
		if ( ! current_user_can( Uaip_Sm_Install::CAP_MANAGE ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to change member fields.', 'uaip-member-register' ) );
		}
		?>
		<div class="wrap uaip-sm-wrap">
			<h1><?php esc_html_e( 'Member Fields', 'uaip-member-register' ); ?></h1>
			<p><?php esc_html_e( 'The details you keep for each member. Drag rows or use the arrows to change the order of the member form and portal.', 'uaip-member-register' ); ?></p>
			<div id="uaip-sm-fields-app">
				<noscript><p><?php esc_html_e( 'This screen needs JavaScript.', 'uaip-member-register' ); ?></p></noscript>
			</div>
		</div>
		<?php
	}
}
