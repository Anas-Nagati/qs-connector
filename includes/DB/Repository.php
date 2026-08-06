<?php
namespace QSConnector\DB;

defined( 'ABSPATH' ) || exit;

class Repository {

    /**
     * Upserts the given sheets and returns the set of sheet_ids whose
     * modified_time changed (or that are brand new). Use this to decide
     * which sheets actually need to be re-downloaded.
     *
     * @return array<int, string> sheet_ids that changed or are new.
     */
    public static function replace_sheets( array $sheets ): array {
        global $wpdb;
        $table = $wpdb->prefix . 'qs_connector_sheets';

        $changed = [];

        foreach ( $sheets as $s ) {
            $csv_filename = \QSConnector\Drive\DriveService::normalize_filename( $s['name'], $s['sheet_id'] );

            $existing = $wpdb->get_row( $wpdb->prepare(
                "SELECT id, modified_time FROM {$table} WHERE sheet_id = %s LIMIT 1", $s['sheet_id']
            ), ARRAY_A );

            // New sheet, or Drive's modified_time differs from what we stored.
            if ( ! $existing || ( $existing['modified_time'] ?? '' ) !== ( $s['modified_time'] ?? '' ) ) {
                $changed[] = $s['sheet_id'];
            }

            if ( $existing ) {
                $wpdb->update(
                    $table,
                    [
                        'sheet_name'   => $s['name'],
                        'csv_filename' => $csv_filename,
                        'modified_time' => $s['modified_time'],
                        'fetched_at'   => current_time( 'mysql' ),
                    ],
                    [ 'sheet_id' => $s['sheet_id'] ],
                    [ '%s', '%s', '%s', '%s' ], [ '%s' ]
                );
            } else {
                $wpdb->insert( $table, [
                    'sheet_id'      => $s['sheet_id'],
                    'sheet_name'    => $s['name'],
                    'csv_filename'  => $csv_filename,
                    'modified_time' => $s['modified_time'],
                    'fetched_at'    => current_time( 'mysql' ),
                ], [ '%s', '%s', '%s', '%s', '%s' ] );
            }
        }

        $live_ids = array_column( $sheets, 'sheet_id' );
        if ( ! empty( $live_ids ) ) {
            $placeholders = implode( ',', array_fill( 0, count( $live_ids ), '%s' ) );
            $wpdb->query( $wpdb->prepare(
                "DELETE FROM {$table} WHERE sheet_id NOT IN ({$placeholders})",
                ...$live_ids
            ) );
        }

        return $changed;
    }

    public static function get_all_sheets(): array {
        global $wpdb;
        return $wpdb->get_results(
            "SELECT * FROM {$wpdb->prefix}qs_connector_sheets ORDER BY sheet_name ASC",
            ARRAY_A
        ) ?: [];
    }

    public static function get_sheet( string $sheet_id ): ?array {
        global $wpdb;
        $row = $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}qs_connector_sheets WHERE sheet_id = %s LIMIT 1",
            $sheet_id
        ), ARRAY_A );
        return $row ?: null;
    }
}
