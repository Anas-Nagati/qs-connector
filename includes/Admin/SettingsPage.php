<?php
namespace QSConnector\Admin;

defined( 'ABSPATH' ) || exit;

use QSConnector\Auth\GoogleClient;

class SettingsPage {

    const PAGE_SLUG    = 'qs-connector';
    const OPTION_GROUP = 'qs_connector_options';

    public static function init(): void {
        add_action( 'admin_menu',    [ self::class, 'register_menu'     ] );
        add_action( 'admin_init',    [ self::class, 'register_settings' ] );
        add_action( 'admin_init',    [ self::class, 'handle_oauth'      ] );
        add_action( 'admin_init',    [ self::class, 'handle_disconnect' ] );
        add_action( 'admin_notices', [ self::class, 'connection_notice' ] );
    }

    public static function register_menu(): void {
        add_menu_page(
            __( 'QS Connector', 'qs-connector' ),
            __( 'QS Connector', 'qs-connector' ),
            'manage_options',
            self::PAGE_SLUG,
            [ self::class, 'render' ],
            'dashicons-controls-repeat',
            81
        );

        add_submenu_page( self::PAGE_SLUG, __( 'Settings',      'qs-connector' ), __( 'Settings',      'qs-connector' ), 'manage_options', self::PAGE_SLUG,           [ self::class,                      'render' ] );
        add_submenu_page( self::PAGE_SLUG, __( 'Google Sheets', 'qs-connector' ), __( 'Google Sheets', 'qs-connector' ), 'manage_options', SheetsPage::PAGE_SLUG,     [ 'QSConnector\\Admin\\SheetsPage',  'render' ] );
    }

    public static function register_settings(): void {
        register_setting( self::OPTION_GROUP, 'qs_connector_google_client_id',     [ 'sanitize_callback' => 'sanitize_text_field' ] );
        register_setting( self::OPTION_GROUP, 'qs_connector_google_client_secret', [ 'sanitize_callback' => 'sanitize_text_field' ] );

        add_settings_section( 'qs_connector_google_api', __( 'Google API Credentials', 'qs-connector' ), [ self::class, 'section_description' ], self::PAGE_SLUG );
        add_settings_field( 'qs_connector_google_client_id',     __( 'Client ID',     'qs-connector' ), [ self::class, 'field_client_id'     ], self::PAGE_SLUG, 'qs_connector_google_api' );
        add_settings_field( 'qs_connector_google_client_secret', __( 'Client Secret', 'qs-connector' ), [ self::class, 'field_client_secret' ], self::PAGE_SLUG, 'qs_connector_google_api' );
    }

    public static function section_description(): void {
        echo '<p>' . sprintf(
            esc_html__( 'Create OAuth 2.0 credentials in the %s. Enable Drive API and Sheets API, then add the redirect URI shown below to your authorised redirect URIs.', 'qs-connector' ),
            '<a href="https://console.cloud.google.com/apis/credentials" target="_blank" rel="noopener">' . esc_html__( 'Google Cloud Console', 'qs-connector' ) . '</a>'
        ) . '</p>';
        echo '<p><strong>' . esc_html__( 'Authorised redirect URI:', 'qs-connector' ) . '</strong><br>';
        echo '<code style="user-select:all;">' . esc_url( GoogleClient::redirect_uri() ) . '</code></p>';
    }

    public static function field_client_id(): void {
        $val = esc_attr( get_option( 'qs_connector_google_client_id', '' ) );
        echo '<input type="text" name="qs_connector_google_client_id" value="' . $val . '" class="regular-text" autocomplete="off" />';
    }

    public static function field_client_secret(): void {
        $val = esc_attr( get_option( 'qs_connector_google_client_secret', '' ) );
        echo '<input type="password" name="qs_connector_google_client_secret" value="' . $val . '" class="regular-text" autocomplete="off" />';
    }

    public static function handle_oauth(): void {
        if ( ! isset( $_GET['qs_connector_oauth'] ) ) return;
        if ( ! current_user_can( 'manage_options' ) ) return;

        $action = sanitize_key( $_GET['qs_connector_oauth'] );

        if ( 'start' === $action ) {
            $url = GoogleClient::auth_url();
            if ( $url ) {
                wp_redirect( $url );
                exit;
            }
            add_settings_error( 'qs_connector', 'no_creds', __( 'Enter Client ID and Secret first.', 'qs-connector' ) );
            return;
        }

        if ( 'callback' === $action && isset( $_GET['code'] ) ) {
            try {
                GoogleClient::handle_oauth_callback( sanitize_text_field( wp_unslash( $_GET['code'] ) ) );
                $msg = __( 'Google account connected.', 'qs-connector' );
            } catch ( \Exception $e ) {
                $msg = __( 'OAuth failed: ', 'qs-connector' ) . $e->getMessage();
            }
            wp_redirect( admin_url( 'admin.php?page=' . self::PAGE_SLUG . '&qs_connector_msg=' . urlencode( $msg ) ) );
            exit;
        }
    }

    public static function handle_disconnect(): void {
        if ( ! isset( $_POST['qs_connector_disconnect'] ) ) return;
        if ( ! current_user_can( 'manage_options' ) ) return;
        check_admin_referer( 'qs_connector_disconnect' );
        GoogleClient::disconnect();
        wp_redirect( admin_url( 'admin.php?page=' . self::PAGE_SLUG ) );
        exit;
    }

    public static function connection_notice(): void {
        if ( ! isset( $_GET['qs_connector_msg'] ) ) return;
        $type = str_contains( $_GET['qs_connector_msg'], 'connected' ) ? 'success' : 'error';
        echo '<div class="notice notice-' . esc_attr( $type ) . ' is-dismissible"><p>' . esc_html( urldecode( $_GET['qs_connector_msg'] ) ) . '</p></div>';
    }

    public static function render(): void {
        if ( ! current_user_can( 'manage_options' ) ) return;
        $connected = GoogleClient::is_connected();
        ?>
        <div class="wrap">
            <h1><?php esc_html_e( 'QS Connector — Settings', 'qs-connector' ); ?></h1>
            <?php settings_errors( 'qs_connector' ); ?>

            <form method="post" action="options.php">
                <?php
                settings_fields( self::OPTION_GROUP );
                do_settings_sections( self::PAGE_SLUG );
                submit_button( __( 'Save Settings', 'qs-connector' ) );
                ?>
            </form>

            <hr>
            <h2><?php esc_html_e( 'Google Account', 'qs-connector' ); ?></h2>
            <?php if ( $connected ) : ?>
                <p class="description" style="color:#00a32a;">&#10003; <?php esc_html_e( 'Google account is connected.', 'qs-connector' ); ?></p>
                <form method="post">
                    <?php wp_nonce_field( 'qs_connector_disconnect' ); ?>
                    <input type="hidden" name="qs_connector_disconnect" value="1">
                    <button type="submit" class="button button-secondary"><?php esc_html_e( 'Disconnect Google Account', 'qs-connector' ); ?></button>
                </form>
            <?php else : ?>
                <p class="description"><?php esc_html_e( 'Not connected. Save your credentials above, then connect.', 'qs-connector' ); ?></p>
                <a class="button button-primary" href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::PAGE_SLUG . '&qs_connector_oauth=start' ) ); ?>">
                    <?php esc_html_e( 'Connect Google Account', 'qs-connector' ); ?>
                </a>
            <?php endif; ?>
        </div>
        <?php
    }
}
