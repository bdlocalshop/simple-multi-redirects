<?php
/**
 * Database installer and schema manager for Simple Multi Redirects.
 *
 * @package Simple_Multi_Redirects
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handles plugin activation and database table creation/upgrades.
 */
class SMR_Installer {

	/**
	 * Option name storing the installed database schema version.
	 */
	public const DB_VERSION_OPTION = 'smr_db_version';

	/**
	 * Returns the full prefixed database table name.
	 *
	 * @return string
	 */
	public static function get_table_name(): string {
		global $wpdb;

		return $wpdb->prefix . 'smr_redirects';
	}

	/**
	 * Runs on plugin activation.
	 *
	 * @return void
	 */
	public static function activate(): void {
		self::create_table();
		update_option( self::DB_VERSION_OPTION, SMR_DB_VERSION );

		if ( class_exists( 'SMR_Repository' ) ) {
			SMR_Repository::invalidate_cache();
		}
	}

	/**
	 * Ensures the database table is up to date after plugin upgrades.
	 *
	 * @return void
	 */
	public static function maybe_upgrade(): void {
		$installed_version = (string) get_option( self::DB_VERSION_OPTION, '' );

		if ( $installed_version !== SMR_DB_VERSION ) {
			self::activate();
		}
	}

	/**
	 * Creates or updates the redirects table using dbDelta().
	 *
	 * @return void
	 */
	public static function create_table(): void {
		global $wpdb;

		$table_name      = self::get_table_name();
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table_name} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			source_url varchar(255) NOT NULL,
			target_url text NOT NULL,
			target_protocol varchar(10) NOT NULL DEFAULT 'https',
			status_code smallint(5) unsigned NOT NULL DEFAULT 301,
			preserve_query tinyint(1) NOT NULL DEFAULT 1,
			is_active tinyint(1) NOT NULL DEFAULT 1,
			hit_count bigint(20) unsigned NOT NULL DEFAULT 0,
			last_hit_at datetime NULL DEFAULT NULL,
			notes varchar(255) NULL DEFAULT NULL,
			created_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
			updated_at datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			UNIQUE KEY source_url (source_url),
			KEY is_active (is_active)
		) {$charset_collate};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
	}
}
