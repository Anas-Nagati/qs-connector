<?php
namespace QSConnector\DB;

defined( 'ABSPATH' ) || exit;

/**
 * DB tables owned by QS Connector:
 *
 *   qs_connector_sheets  — all sheets discovered and cached from Google Drive
 */
class Schema {

    const DB_VERSION_OPTION = 'qs_connector_db_version';
    const DB_VERSION        = '1.1';

    public static function init(): void {
        if ( get_option( self::DB_VERSION_OPTION ) !== self::DB_VERSION ) {
            self::install();
        }
    }

    public static function install(): void {
        global $wpdb;
        $charset = $wpdb->get_charset_collate();

        $sheets = "CREATE TABLE {$wpdb->prefix}qs_connector_sheets (
            id            BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
            sheet_id      VARCHAR(100) NOT NULL,
            sheet_name    VARCHAR(255) NOT NULL DEFAULT '',
            csv_filename  VARCHAR(255) NOT NULL DEFAULT '',
            modified_time VARCHAR(50)  NOT NULL DEFAULT '',
            fetched_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY  (id),
            UNIQUE KEY sheet_id (sheet_id)
        ) {$charset};";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta( $sheets );

        update_option( self::DB_VERSION_OPTION, self::DB_VERSION );
    }
}
