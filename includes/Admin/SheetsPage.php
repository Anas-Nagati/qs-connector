<?php
namespace QSConnector\Admin;

defined( 'ABSPATH' ) || exit;

use QSConnector\Auth\GoogleClient;
use QSConnector\Drive\DriveService;
use QSConnector\DB\Repository;

class SheetsPage {

    const PAGE_SLUG = 'qs-connector-sheets';

    public static function init(): void {
        add_action( 'admin_enqueue_scripts', [ self::class, 'enqueue' ] );
        add_action( 'wp_ajax_qs_connector_refresh_sheets', [ self::class, 'ajax_refresh' ] );
    }

    public static function enqueue( string $hook ): void {
        if ( strpos( $hook, self::PAGE_SLUG ) === false ) return;
        wp_enqueue_script( 'qs-connector-admin', QS_CONNECTOR_URL . 'assets/admin.js', [ 'jquery' ], QS_CONNECTOR_VERSION, true );
        wp_localize_script( 'qs-connector-admin', 'QSConnector', [
            'ajax_url' => admin_url( 'admin-ajax.php' ),
            'nonce'    => wp_create_nonce( 'qs_connector_nonce' ),
        ] );
    }

    public static function ajax_refresh(): void {
        check_ajax_referer( 'qs_connector_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error( 'Unauthorized', 403 );

        try {
            $drive  = new DriveService();
            $sheets = $drive->list_sheets();

            // Returns sheet_ids whose modified_time changed or that are new.
            $changed = Repository::replace_sheets( $sheets );
            $changed = array_flip( $changed ); // for O(1) lookups

            $downloaded = 0;
            $skipped    = 0;
            $dl_errors  = [];
            foreach ( $sheets as $s ) {
                $csv_path  = DriveService::local_csv_path( $s['sheet_id'], $s['name'] );
                $needs_dl  = isset( $changed[ $s['sheet_id'] ] ) || ! file_exists( $csv_path );

                if ( ! $needs_dl ) {
                    $skipped++;
                    continue;
                }

                try {
                    $drive->download_sheet( $s['sheet_id'], $s['name'] );
                    $downloaded++;
                } catch ( \Exception $e ) {
                    $dl_errors[] = $s['name'] . ': ' . $e->getMessage();
                }
            }

            $msg = sprintf(
                '%d sheet(s) found. %d downloaded, %d unchanged (skipped).',
                count( $sheets ),
                $downloaded,
                $skipped
            );
            if ( $dl_errors ) {
                $msg .= ' Download errors: ' . implode( ' | ', $dl_errors );
            }

            wp_send_json_success( [ 'message' => $msg ] );
        } catch ( \Exception $e ) {
            wp_send_json_error( $e->getMessage() );
        }
    }

    /**
     * Convert an RFC 3339 / ISO 8601 timestamp from Drive (e.g.
     * "2026-05-28T21:59:24.870Z") into a human-readable string in the
     * site's configured timezone. The trailing "Z" means UTC.
     */
    public static function format_drive_time( string $iso ): string {
        if ( ! $iso ) {
            return '—';
        }
        $ts = strtotime( $iso ); // parses the Z (UTC) correctly
        if ( ! $ts ) {
            return esc_html( $iso );
        }
        // Render in the site's timezone using WP date/time format settings.
        return wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $ts );
    }

    public static function render(): void {
        if ( ! current_user_can( 'manage_options' ) ) return;

        if ( ! GoogleClient::is_connected() ) {
            echo '<div class="wrap"><h1>' . esc_html__( 'Google Sheets', 'qs-connector' ) . '</h1>';
            echo '<div class="notice notice-warning"><p>';
            printf( esc_html__( 'Google account not connected. Go to %s first.', 'qs-connector' ),
                '<a href="' . esc_url( admin_url( 'admin.php?page=' . SettingsPage::PAGE_SLUG ) ) . '">' . esc_html__( 'Settings', 'qs-connector' ) . '</a>' );
            echo '</p></div></div>';
            return;
        }

        $sheets = Repository::get_all_sheets();
        ?>
        <div class="wrap">
            <h1 style="display:flex;align-items:center;gap:12px;">
                <?php esc_html_e( 'QS Connector — Google Sheets', 'qs-connector' ); ?>
                <button id="qs-refresh-sheets" class="button button-primary">
                    &#8635; <?php esc_html_e( 'Refresh from Drive', 'qs-connector' ); ?>
                </button>
            </h1>

            <div id="qs-notice" class="notice" style="display:none;margin-top:12px;"><p></p></div>

            <?php if ( empty( $sheets ) ) : ?>
                <div class="notice notice-info" style="margin-top:16px;">
                    <p><?php esc_html_e( 'No sheets cached yet. Click "Refresh from Drive" to fetch them.', 'qs-connector' ); ?></p>
                </div>
            <?php else : ?>
                <table class="wp-list-table widefat fixed" style="margin-top:16px;">
                    <thead>
                        <tr>
                            <th><?php esc_html_e( 'Sheet Name', 'qs-connector' ); ?></th>
                            <th><?php esc_html_e( 'Sheet ID', 'qs-connector' ); ?></th>
                            <th><?php esc_html_e( 'Last Modified (Drive)', 'qs-connector' ); ?></th>
                            <th><?php esc_html_e( 'Cached At', 'qs-connector' ); ?></th>
                            <th><?php esc_html_e( 'CSV on disk', 'qs-connector' ); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ( $sheets as $s ) :
                        $csv_path = DriveService::local_csv_path( $s['sheet_id'], $s['sheet_name'] );
                        $csv_name = ( $s['csv_filename'] ?? '' ) ?: DriveService::normalize_filename( $s['sheet_name'], $s['sheet_id'] );
                        $csv_ok   = file_exists( $csv_path );
                    ?>
                        <tr>
                            <td><strong><?php echo esc_html( $s['sheet_name'] ); ?></strong></td>
                            <td><code style="font-size:11px;"><?php echo esc_html( $s['sheet_id'] ); ?></code></td>
                            <td><?php echo esc_html( self::format_drive_time( $s['modified_time'] ) ); ?></td>
                            <td><?php echo esc_html( $s['fetched_at'] ?: '—' ); ?></td>
                            <td><?php echo $csv_ok
                                ? '<span style="color:#00a32a;">&#10003; ' . esc_html( $csv_name . '.csv' ) . '</span>'
                                : '<span style="color:#b32d2e;">&#10007; Missing (' . esc_html( $csv_name . '.csv' ) . ')</span>'; ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>
        <?php
    }
}
