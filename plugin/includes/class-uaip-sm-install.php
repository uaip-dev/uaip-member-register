<?php
/**
 * Database tables, roles and capabilities: created on activation and kept up to date on
 * upgrade (compared against the stored DB version on every load, which is one option read).
 *
 * @package UaipSimpleMembership
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Installs and upgrades the plugin's data structures.
 */
final class Uaip_Sm_Install {

	/** Bump whenever the table definitions or roles change. */
	const DB_VERSION = 1;

	const DB_VERSION_OPTION = 'uaip_sm_db_version';

	/** Capability for everything: fields, members, settings. */
	const CAP_MANAGE = 'uaip_sm_manage';

	/** Read-only access to the member register (e.g. secretariat staff who only look things up). */
	const CAP_VIEW = 'uaip_sm_view';

	const ROLE_MEMBER  = 'uaip_sm_member';
	const ROLE_MANAGER = 'uaip_sm_manager';

	/**
	 * Table names without the WordPress prefix.
	 *
	 * @return string[]
	 */
	public static function table_names() {
		return array( 'uaip_sm_members', 'uaip_sm_values', 'uaip_sm_files', 'uaip_sm_log' );
	}

	/**
	 * Full name of one of the plugin's tables.
	 *
	 * @param string $name Short name: members, values, files or log.
	 * @return string
	 */
	public static function table( $name ) {
		global $wpdb;
		return $wpdb->prefix . 'uaip_sm_' . $name;
	}

	/**
	 * Hooks that keep new multisite sites installed.
	 */
	public static function register_hooks() {
		add_action( 'wp_initialize_site', array( __CLASS__, 'on_new_site' ), 20 );
	}

	/**
	 * Activation hook. On a network-wide activation every existing site is installed.
	 *
	 * @param bool $network_wide Whether the plugin is being network-activated.
	 */
	public static function activate( $network_wide = false ) {
		if ( is_multisite() && $network_wide ) {
			foreach ( get_sites(
				array(
					'fields' => 'ids',
					'number' => 0,
				)
			) as $site_id ) {
				switch_to_blog( (int) $site_id );
				self::install();
				restore_current_blog();
			}
			return;
		}
		self::install();
	}

	/**
	 * Installs a site that was created after a network-wide activation.
	 *
	 * @param WP_Site $site The new site.
	 */
	public static function on_new_site( $site ) {
		if ( ! function_exists( 'is_plugin_active_for_network' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		if ( ! is_plugin_active_for_network( UAIP_SM_BASENAME ) ) {
			return;
		}
		switch_to_blog( (int) $site->blog_id );
		self::install();
		restore_current_blog();
	}

	/**
	 * Runs the installer when the stored DB version is older than this code.
	 */
	public static function maybe_upgrade() {
		if ( (int) get_option( self::DB_VERSION_OPTION, 0 ) < self::DB_VERSION ) {
			self::install();
		}
	}

	/**
	 * Creates or updates tables, roles and capabilities for the current site. Safe to re-run.
	 */
	public static function install() {
		self::create_tables();
		self::add_roles();
		update_option( self::DB_VERSION_OPTION, self::DB_VERSION, false );
	}

	/**
	 * The CREATE TABLE statements, in the strict format dbDelta() expects.
	 *
	 * Notes on the design:
	 * - members: one row per member record. user_id is empty for a corporate company record
	 *   (it has no login of its own); its staff rows point at it through parent_id.
	 *   "Expired" is never stored: it is worked out from valid_until.
	 * - values: the admin-defined fields, one row per member and field. `lookup` holds a
	 *   searchable form of the value (lower-cased, or a keyed hash for encrypted fields).
	 * - files: certificates and other member files kept in the private upload folder.
	 * - log: audit trail of who changed or viewed what.
	 *
	 * @return string[]
	 */
	public static function schema() {
		global $wpdb;
		$charset = $wpdb->get_charset_collate();
		$members = self::table( 'members' );
		$values  = self::table( 'values' );
		$files   = self::table( 'files' );
		$log     = self::table( 'log' );

		return array(
			"CREATE TABLE {$members} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  user_id bigint(20) unsigned DEFAULT NULL,
  member_no varchar(64) NOT NULL,
  parent_id bigint(20) unsigned DEFAULT NULL,
  type varchar(64) NOT NULL DEFAULT '',
  status varchar(20) NOT NULL DEFAULT 'active',
  valid_until date DEFAULT NULL,
  joined_on date DEFAULT NULL,
  is_primary tinyint(1) NOT NULL DEFAULT 0,
  must_change_password tinyint(1) NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY member_no (member_no),
  UNIQUE KEY user_id (user_id),
  KEY parent_id (parent_id),
  KEY type_status (type,status),
  KEY valid_until (valid_until)
) {$charset};",
			"CREATE TABLE {$values} (
  member_id bigint(20) unsigned NOT NULL,
  field_key varchar(64) NOT NULL,
  value longtext NOT NULL,
  lookup varchar(191) NOT NULL DEFAULT '',
  PRIMARY KEY  (member_id,field_key),
  KEY field_lookup (field_key,lookup)
) {$charset};",
			"CREATE TABLE {$files} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  member_id bigint(20) unsigned NOT NULL,
  kind varchar(20) NOT NULL DEFAULT 'certificate',
  title varchar(255) NOT NULL DEFAULT '',
  cert_no varchar(100) NOT NULL DEFAULT '',
  issued_on date DEFAULT NULL,
  expires_on date DEFAULT NULL,
  path varchar(255) NOT NULL,
  mime varchar(100) NOT NULL DEFAULT '',
  size bigint(20) unsigned NOT NULL DEFAULT 0,
  created_by bigint(20) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY member_kind (member_id,kind),
  KEY cert_no (cert_no)
) {$charset};",
			"CREATE TABLE {$log} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  actor_id bigint(20) unsigned NOT NULL DEFAULT 0,
  member_id bigint(20) unsigned NOT NULL DEFAULT 0,
  action varchar(64) NOT NULL,
  details longtext NOT NULL,
  ip varchar(45) NOT NULL DEFAULT '',
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY member_id (member_id,created_at),
  KEY action (action),
  KEY created_at (created_at)
) {$charset};",
		);
	}

	/**
	 * Creates or alters the tables with dbDelta().
	 */
	private static function create_tables() {
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		foreach ( self::schema() as $sql ) {
			dbDelta( $sql );
		}
	}

	/**
	 * Adds the Member and Membership Manager roles and gives administrators both capabilities.
	 * Existing roles are updated in place, so re-running never duplicates anything.
	 */
	public static function add_roles() {
		$member = get_role( self::ROLE_MEMBER );
		if ( ! $member ) {
			// Role names are stored untranslated; WordPress translates them for display.
			add_role( self::ROLE_MEMBER, 'Member', array( 'read' => true ) );
		}

		$manager_caps = array(
			'read'           => true,
			self::CAP_VIEW   => true,
			self::CAP_MANAGE => true,
		);
		$manager      = get_role( self::ROLE_MANAGER );
		if ( ! $manager ) {
			add_role( self::ROLE_MANAGER, 'Membership Manager', $manager_caps );
		} else {
			foreach ( $manager_caps as $cap => $grant ) {
				$manager->add_cap( $cap, $grant );
			}
		}

		$admin = get_role( 'administrator' );
		if ( $admin ) {
			$admin->add_cap( self::CAP_VIEW );
			$admin->add_cap( self::CAP_MANAGE );
		}
	}
}
