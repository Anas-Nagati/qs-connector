<?php
/**
 * Plugin Name: QS Connector — Google Drive & Sheets
 * Plugin URI:  https://powerengineering101.com
 * Description: Connects to Google Drive, discovers spreadsheets, downloads them as local CSVs, and writes question IDs back to the sheet. Companion to QS Sync.
 * Version:     1.0.0
 * Author:      Anas Nagati
 * License:     GPL-2.0+
 * Text Domain: qs-connector
 */

defined( 'ABSPATH' ) || exit;

define( 'QS_CONNECTOR_VERSION', '1.0.0' );
define( 'QS_CONNECTOR_FILE',    __FILE__ );
define( 'QS_CONNECTOR_DIR',     plugin_dir_path( __FILE__ ) );
define( 'QS_CONNECTOR_URL',     plugin_dir_url( __FILE__ ) );

ini_set( 'display_errors', 0 );
ini_set( 'log_errors', 1 );
ini_set( 'error_log', WP_CONTENT_DIR . '/qs-connector-debug.log' );

// Autoloader
spl_autoload_register( function ( $class ) {
    $prefix = 'QSConnector\\';
    if ( strpos( $class, $prefix ) !== 0 ) return;
    $relative = str_replace( [ $prefix, '\\' ], [ '', '/' ], $class );
    $file      = QS_CONNECTOR_DIR . 'includes/' . $relative . '.php';
    if ( file_exists( $file ) ) require_once $file;
} );

if ( file_exists( QS_CONNECTOR_DIR . 'vendor/autoload.php' ) ) {
    require_once QS_CONNECTOR_DIR . 'vendor/autoload.php';
}

add_action( 'plugins_loaded', function () {
    \QSConnector\DB\Schema::init();

    if ( is_admin() ) {
        \QSConnector\Admin\SettingsPage::init();
        \QSConnector\Admin\SheetsPage::init();
    }
} );

register_activation_hook( QS_CONNECTOR_FILE, [ '\QSConnector\DB\Schema', 'install' ] );
