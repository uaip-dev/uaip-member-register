<?php
/**
 * The member list (WP_List_Table): search, type/status/fees filters, sortable columns,
 * columns chosen in Screen Options, bulk actions.
 *
 * @package UaipSimpleMembership
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * Member list table.
 */
final class Uaip_Sm_Members_Table extends WP_List_Table {

	const PER_PAGE_OPTION = 'uaip_sm_members_per_page';

	/**
	 * Sets up the table.
	 */
	public function __construct() {
		parent::__construct(
			array(
				'singular' => 'member',
				'plural'   => 'members',
				'ajax'     => false,
			)
		);
	}

	/**
	 * All columns. Custom fields marked "Column in member list" are added after the core ones.
	 *
	 * @return array<string,string>
	 */
	public static function all_columns() {
		$cols = array( 'cb' => '<input type="checkbox">' );
		foreach ( Uaip_Sm_Fields::all() as $field ) {
			if ( 'heading' === $field['type'] || ! $field['list'] ) {
				continue;
			}
			$cols[ 'f_' . $field['key'] ] = esc_html( Uaip_Sm_Fields::label( $field ) );
		}
		if ( ! isset( $cols['f_member_no'] ) ) {
			// The membership ID column carries the row actions, so it is always there.
			$cols = array_merge( array( 'cb' => $cols['cb'] ), array( 'f_member_no' => esc_html( Uaip_Sm_Fields::core_label( 'member_no' ) ) ), $cols );
		}
		return $cols;
	}

	/**
	 * Columns (WordPress applies the user's Screen Options choice).
	 *
	 * @return array<string,string>
	 */
	public function get_columns() {
		return self::all_columns();
	}

	/**
	 * Sortable columns.
	 *
	 * @return array<string,array{0:string,1:bool}>
	 */
	protected function get_sortable_columns() {
		$out = array();
		foreach ( array( 'member_no', 'name', 'email', 'type', 'status', 'valid_until', 'joined_on' ) as $key ) {
			$out[ 'f_' . $key ] = array( $key, false );
		}
		return $out;
	}

	/**
	 * Primary column (holds the row actions).
	 *
	 * @return string
	 */
	protected function get_default_primary_column_name() {
		return 'f_member_no';
	}

	/**
	 * Bulk actions.
	 *
	 * @return array<string,string>
	 */
	protected function get_bulk_actions() {
		if ( ! current_user_can( Uaip_Sm_Install::CAP_MANAGE ) ) {
			return array();
		}
		return array(
			'activate' => __( 'Set status: Active', 'uaip-simple-membership' ),
			'pending'  => __( 'Set status: Pending', 'uaip-simple-membership' ),
			'suspend'  => __( 'Set status: Suspended', 'uaip-simple-membership' ),
			'renew'    => __( 'Renew (extend by the type’s validity)', 'uaip-simple-membership' ),
			'send_link' => __( 'Email a set-password link', 'uaip-simple-membership' ),
			'export'    => __( 'Export to CSV', 'uaip-simple-membership' ),
			'delete'   => __( 'Delete', 'uaip-simple-membership' ),
		);
	}

	/**
	 * Reads the request and loads the current page of members.
	 */
	public function prepare_items() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- list filters only.
		$per_page = $this->get_items_per_page( self::PER_PAGE_OPTION, 20 );
		$args     = array(
			'search'   => isset( $_REQUEST['s'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['s'] ) ) : '',
			'type'     => isset( $_REQUEST['member_type'] ) ? sanitize_key( wp_unslash( $_REQUEST['member_type'] ) ) : '',
			'status'   => isset( $_REQUEST['member_status'] ) ? sanitize_key( wp_unslash( $_REQUEST['member_status'] ) ) : '',
			'owing'    => isset( $_REQUEST['owing'] ) ? sanitize_key( wp_unslash( $_REQUEST['owing'] ) ) : '',
			'orderby'  => isset( $_REQUEST['orderby'] ) ? sanitize_key( wp_unslash( $_REQUEST['orderby'] ) ) : 'member_no',
			'order'    => isset( $_REQUEST['order'] ) ? sanitize_key( wp_unslash( $_REQUEST['order'] ) ) : 'asc',
			'per_page' => $per_page,
			'page'     => $this->get_pagenum(),
		);
		// phpcs:enable
		$result      = Uaip_Sm_Members::query( $args );
		$this->items = $result['items'];
		$this->set_pagination_args(
			array(
				'total_items' => $result['total'],
				'per_page'    => $per_page,
			)
		);
	}

	/**
	 * Status links above the table.
	 *
	 * @return array<string,string>
	 */
	protected function get_views() {
		$counts  = Uaip_Sm_Members::status_counts();
		$labels  = array(
			/* translators: %s: number of members. */
			'all'       => __( 'All <span class="count">(%s)</span>', 'uaip-simple-membership' ),
			/* translators: %s: number of members. */
			'active'    => __( 'Active <span class="count">(%s)</span>', 'uaip-simple-membership' ),
			/* translators: %s: number of members. */
			'expiring'  => __( 'Expiring in 30 days <span class="count">(%s)</span>', 'uaip-simple-membership' ),
			/* translators: %s: number of members. */
			'expired'   => __( 'Expired <span class="count">(%s)</span>', 'uaip-simple-membership' ),
			/* translators: %s: number of members. */
			'pending'   => __( 'Pending <span class="count">(%s)</span>', 'uaip-simple-membership' ),
			/* translators: %s: number of members. */
			'suspended' => __( 'Suspended <span class="count">(%s)</span>', 'uaip-simple-membership' ),
		);
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- list filter only.
		$current = isset( $_REQUEST['member_status'] ) ? sanitize_key( wp_unslash( $_REQUEST['member_status'] ) ) : '';
		$base    = admin_url( 'admin.php?page=' . Uaip_Sm_Admin_Menu::SLUG );
		$views   = array();
		foreach ( $labels as $key => $label ) {
			if ( 'all' !== $key && 0 === $counts[ $key ] ) {
				continue;
			}
			$url           = 'all' === $key ? $base : add_query_arg( 'member_status', $key, $base );
			$is_current    = ( 'all' === $key && '' === $current ) || $key === $current;
			$views[ $key ] = sprintf(
				'<a href="%1$s"%2$s>%3$s</a>',
				esc_url( $url ),
				$is_current ? ' class="current" aria-current="page"' : '',
				wp_kses( sprintf( $label, number_format_i18n( $counts[ $key ] ) ), array( 'span' => array( 'class' => true ) ) )
			);
		}
		return $views;
	}

	/**
	 * Type and fees filters.
	 *
	 * @param string $which top or bottom.
	 */
	protected function extra_tablenav( $which ) {
		if ( 'top' !== $which ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- list filters only.
		$type  = isset( $_REQUEST['member_type'] ) ? sanitize_key( wp_unslash( $_REQUEST['member_type'] ) ) : '';
		$owing = isset( $_REQUEST['owing'] ) ? sanitize_key( wp_unslash( $_REQUEST['owing'] ) ) : '';
		// phpcs:enable
		$money = array();
		foreach ( Uaip_Sm_Fields::value_fields() as $field ) {
			if ( 'money' === $field['type'] ) {
				$money[ $field['key'] ] = Uaip_Sm_Fields::label( $field );
			}
		}
		echo '<div class="alignleft actions">';
		echo '<label class="screen-reader-text" for="uaip-sm-filter-type">' . esc_html__( 'Filter by membership type', 'uaip-simple-membership' ) . '</label>';
		echo '<select name="member_type" id="uaip-sm-filter-type"><option value="">' . esc_html__( 'All types', 'uaip-simple-membership' ) . '</option>';
		foreach ( Uaip_Sm_Types::all() as $t ) {
			printf( '<option value="%s" %s>%s</option>', esc_attr( $t['key'] ), selected( $type, $t['key'], false ), esc_html( Uaip_Sm_Types::label( $t['key'] ) ) );
		}
		echo '</select>';
		if ( array() !== $money ) {
			echo '<label class="screen-reader-text" for="uaip-sm-filter-owing">' . esc_html__( 'Filter by amount', 'uaip-simple-membership' ) . '</label>';
			echo '<select name="owing" id="uaip-sm-filter-owing"><option value="">' . esc_html__( 'Any amount', 'uaip-simple-membership' ) . '</option>';
			foreach ( $money as $key => $label ) {
				/* translators: %s: field label, e.g. Outstanding fees. */
				printf( '<option value="%s" %s>%s</option>', esc_attr( $key ), selected( $owing, $key, false ), esc_html( sprintf( __( '%s above 0', 'uaip-simple-membership' ), $label ) ) );
			}
			echo '</select>';
		}
		submit_button( __( 'Filter', 'uaip-simple-membership' ), '', 'filter_action', false );
		echo '</div>';

		// Add points (or any number) to the ticked members, e.g. CEU points after a course.
		$numbers = array();
		foreach ( Uaip_Sm_Fields::value_fields() as $field ) {
			if ( 'number' === $field['type'] ) {
				$numbers[ $field['key'] ] = Uaip_Sm_Fields::label( $field );
			}
		}
		if ( array() !== $numbers && current_user_can( Uaip_Sm_Install::CAP_MANAGE ) ) {
			echo '<div class="alignleft actions uaip-sm-add-number">';
			echo '<label for="uaip-sm-add-amount">' . esc_html__( 'Add', 'uaip-simple-membership' ) . '</label> ';
			echo '<input type="number" step="any" id="uaip-sm-add-amount" name="add_amount" class="small-text"> ';
			echo '<label for="uaip-sm-add-field">' . esc_html__( 'to', 'uaip-simple-membership' ) . '</label> ';
			echo '<select id="uaip-sm-add-field" name="add_field">';
			foreach ( $numbers as $key => $label ) {
				printf( '<option value="%s">%s</option>', esc_attr( $key ), esc_html( $label ) );
			}
			echo '</select>';
			submit_button( __( 'for ticked members', 'uaip-simple-membership' ), '', 'uaip_sm_add_number', false );
			echo '</div>';
		}
	}

	/**
	 * Message when the list is empty.
	 */
	public function no_items() {
		esc_html_e( 'No members found.', 'uaip-simple-membership' );
	}

	/**
	 * Checkbox column.
	 *
	 * @param array<string,mixed> $item Member.
	 * @return string
	 */
	protected function column_cb( $item ) {
		return sprintf(
			'<label class="screen-reader-text" for="uaip-sm-cb-%1$d">%2$s</label><input type="checkbox" id="uaip-sm-cb-%1$d" name="member[]" value="%1$d">',
			(int) $item['id'],
			/* translators: %s: membership ID. */
			esc_html( sprintf( __( 'Select %s', 'uaip-simple-membership' ), $item['member_no'] ) )
		);
	}

	/**
	 * Field columns.
	 *
	 * @param array<string,mixed> $item        Member.
	 * @param string              $column_name Column.
	 * @return string
	 */
	protected function column_default( $item, $column_name ) {
		$key   = substr( $column_name, 2 );
		$field = Uaip_Sm_Fields::get( $key );
		if ( ! $field ) {
			return '';
		}
		if ( 'status' === $key ) {
			$status = Uaip_Sm_Members::status( $item );
			$labels = Uaip_Sm_Fields::status_labels();
			return sprintf( '<span class="uaip-sm-status is-%1$s">%2$s</span>', esc_attr( $status ), esc_html( $labels[ $status ] ) );
		}
		$masked = ! current_user_can( Uaip_Sm_Install::CAP_MANAGE ) || ! empty( $field['sensitive'] );
		$value  = Uaip_Sm_Fields::display( $field, Uaip_Sm_Members::value( $item, $key ), $masked );
		return esc_html( $value );
	}

	/**
	 * Membership ID column with row actions.
	 *
	 * @param array<string,mixed> $item Member.
	 * @return string
	 */
	protected function column_f_member_no( $item ) {
		$edit    = Uaip_Sm_Members_Page::edit_url( (int) $item['id'] );
		$actions = array(
			'edit' => sprintf(
				'<a href="%1$s">%2$s</a>',
				esc_url( $edit ),
				current_user_can( Uaip_Sm_Install::CAP_MANAGE ) ? esc_html__( 'Edit', 'uaip-simple-membership' ) : esc_html__( 'View', 'uaip-simple-membership' )
			),
		);
		if ( current_user_can( Uaip_Sm_Install::CAP_MANAGE ) ) {
			$actions['delete'] = sprintf(
				'<a href="%1$s" class="submitdelete">%2$s</a>',
				esc_url( Uaip_Sm_Members_Page::delete_url( array( (int) $item['id'] ) ) ),
				esc_html__( 'Delete', 'uaip-simple-membership' )
			);
		}
		$note = '';
		if ( $item['parent_id'] ) {
			$company = Uaip_Sm_Members::parent_of( $item );
			/* translators: %s: company membership ID. */
			$note = $company ? sprintf( __( 'Staff of %s', 'uaip-simple-membership' ), $company['member_no'] ) . ( $item['is_primary'] ? ' · ' . __( 'primary contact', 'uaip-simple-membership' ) : '' ) : '';
		} elseif ( Uaip_Sm_Types::is_company( (string) $item['type'] ) ) {
			$n = count( Uaip_Sm_Members::staff_of( (int) $item['id'] ) );
			/* translators: %d: number of staff logins. */
			$note = sprintf( _n( 'Company · %d staff login', 'Company · %d staff logins', $n, 'uaip-simple-membership' ), $n );
		}
		return sprintf( '<strong><a class="row-title" href="%1$s">%2$s</a></strong>', esc_url( $edit ), esc_html( $item['member_no'] ) )
			. ( '' !== $note ? '<br><span class="uaip-sm-row-note">' . esc_html( $note ) . '</span>' : '' )
			. $this->row_actions( $actions );
	}
}
