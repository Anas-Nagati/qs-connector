<?php
namespace QSConnector\Drive;

defined( 'ABSPATH' ) || exit;

use QSConnector\Auth\GoogleClient;

/**
 * Interacts with the Google Drive API to discover and download spreadsheets.
 *
 * Discovery strategy:
 *   Single query across allDrives — covers:
 *     - Files owned by this account
 *     - Files directly shared with this account (sharedWithMe)
 *     - Files inside shared folders (NOT caught by sharedWithMe = true)
 *     - Files inside shared drives
 *
 * Downloaded files are stored as CSV at:
 *   wp-content/uploads/synced_sheets/{normalized_name}.csv
 */
class DriveService {

    private \Google_Service_Drive $service;

    public static function upload_dir(): string {
        $dir = wp_upload_dir();
        return trailingslashit( $dir['basedir'] ) . 'synced_sheets';
    }

    public static function upload_url(): string {
        $dir = wp_upload_dir();
        return trailingslashit( $dir['baseurl'] ) . 'synced_sheets';
    }

    public function __construct() {
        $this->service = new \Google_Service_Drive( GoogleClient::get() );
    }

    /**
     * Returns all spreadsheets visible to the authenticated account.
     *
     * @return array<int, array<string, string>>
     */
    public function list_sheets(): array {
        return $this->list_all_visible();
    }

    /**
     * Normalize a sheet name into a safe, readable filename (no extension).
     *
     * Keeps letters, numbers, spaces (→ underscores), hyphens, and dots.
     * Falls back to the sheet_id if the name is empty after sanitizing.
     */
    public static function normalize_filename( string $name, string $sheet_id ): string {
        // Replace spaces and common separators with underscores
        $clean = preg_replace( '/[\s\-]+/', '_', $name );
        // Remove characters that are not alphanumeric, underscore, or dot
        $clean = preg_replace( '/[^A-Za-z0-9_.]/', '', $clean );
        // Collapse multiple underscores
        $clean = preg_replace( '/_+/', '_', $clean );
        $clean = trim( $clean, '_.' );

        // Truncate to 80 chars to avoid filesystem limits
        if ( mb_strlen( $clean ) > 80 ) {
            $clean = mb_substr( $clean, 0, 80 );
        }

        return $clean ?: sanitize_file_name( $sheet_id );
    }

    /**
     * Downloads a Google Spreadsheet (first tab) as a CSV and saves it locally.
     *
     * @param  string $sheet_id   Google Drive file ID.
     * @param  string $sheet_name Human-readable file name from Drive (used for the filename).
     * @return string             Absolute path to the saved CSV file.
     * @throws \RuntimeException on download or filesystem failure.
     */
    public function download_sheet( string $sheet_id, string $sheet_name = '' ): string {
        $this->ensure_upload_dir();

        $filename = self::normalize_filename( $sheet_name, $sheet_id );
        $dest     = self::upload_dir() . '/' . $filename . '.csv';

        $client       = GoogleClient::get();
        $access_token = $client->getAccessToken()['access_token'] ?? '';
        if ( ! $access_token ) {
            throw new \RuntimeException( 'No valid Google access token available.' );
        }

        $export_url = 'https://www.googleapis.com/drive/v3/files/'
            . urlencode( $sheet_id )
            . '/export?mimeType=' . urlencode( 'text/csv' );

        $response = wp_remote_get( $export_url, [
            'headers'  => [ 'Authorization' => 'Bearer ' . $access_token ],
            'timeout'  => 60,
            'stream'   => true,
            'filename' => $dest,
        ] );

        if ( is_wp_error( $response ) ) {
            throw new \RuntimeException( 'Download failed: ' . $response->get_error_message() );
        }

        $code = wp_remote_retrieve_response_code( $response );
        if ( $code !== 200 ) {
            $body = file_exists( $dest ) ? file_get_contents( $dest ) : '';
            @unlink( $dest );
            throw new \RuntimeException(
                "Drive export returned HTTP {$code}. Response: " . substr( $body, 0, 300 )
            );
        }

        if ( ! file_exists( $dest ) || filesize( $dest ) === 0 ) {
            throw new \RuntimeException( "Downloaded file is empty or missing: {$dest}" );
        }

        return $dest;
    }

    /**
     * Returns the expected local CSV path for a sheet.
     *
     * Pass $sheet_name to get the human-readable filename (e.g. "My_Sheet.csv").
     * Falls back to the sanitized sheet_id if name is empty.
     */
    public static function local_csv_path( string $sheet_id, string $sheet_name = '' ): string {
        $filename = $sheet_name
            ? self::normalize_filename( $sheet_name, $sheet_id )
            : sanitize_file_name( $sheet_id );
        return self::upload_dir() . '/' . $filename . '.csv';
    }

    public function get_file_meta( string $sheet_id ): array {
        $file = $this->service->files->get( $sheet_id, [
            'fields'              => 'id, name, modifiedTime',
            'supportsAllDrives'   => true,
        ] );
        return [
            'sheet_id'      => $file->getId(),
            'name'          => $file->getName(),
            'modified_time' => $file->getModifiedTime(),
        ];
    }

    // ── Private helpers ───────────────────────────────────────────────────────

    private function list_all_visible(): array {
        // Single query across allDrives — covers owned files, directly shared
        // files, files inside shared folders, and files inside shared drives.
        // NOTE: sharedWithMe = true does NOT catch files inside shared folders,
        // only items directly shared. Dropping that filter and using allDrives
        // corpora catches everything visible to the account.
        $all = $this->paginate(
            "mimeType = 'application/vnd.google-apps.spreadsheet'"
            . " and trashed = false"
        );

        usort( $all, fn( $a, $b ) => strcmp( $a['name'], $b['name'] ) );
        return $all;
    }

    private function paginate( string $query ): array {
        $results    = [];
        $page_token = null;

        do {
            $params = [
                'q'                         => $query,
                'fields'                    => 'nextPageToken, files(id, name, modifiedTime)',
                'pageSize'                  => 100,
                'orderBy'                   => 'name',
                'corpora'                   => 'allDrives',     // My Drive + shared folders + shared drives
                'includeItemsFromAllDrives' => true,            // required for allDrives corpora
                'supportsAllDrives'         => true,            // required when includeItemsFromAllDrives is true
            ];
            if ( $page_token ) {
                $params['pageToken'] = $page_token;
            }

            $response   = $this->service->files->listFiles( $params );
            $page_token = $response->getNextPageToken();

            foreach ( $response->getFiles() as $file ) {
                $results[] = [
                    'sheet_id'      => $file->getId(),
                    'name'          => $file->getName(),
                    'modified_time' => $file->getModifiedTime(),
                ];
            }
        } while ( $page_token );

        return $results;
    }

    private function ensure_upload_dir(): void {
        $dir = self::upload_dir();
        if ( ! is_dir( $dir ) ) {
            wp_mkdir_p( $dir );
        }
        $htaccess = $dir . '/.htaccess';
        if ( ! file_exists( $htaccess ) ) {
            file_put_contents( $htaccess, "Options -Indexes\nDeny from all\n" );
        }
        $index = $dir . '/index.php';
        if ( ! file_exists( $index ) ) {
            file_put_contents( $index, "<?php // silence\n" );
        }
    }
}
