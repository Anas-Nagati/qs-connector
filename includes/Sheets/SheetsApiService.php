<?php
namespace QSConnector\Sheets;

defined( 'ABSPATH' ) || exit;

use QSConnector\Auth\GoogleClient;
use QSConnector\Drive\DriveService;

/**
 * Writes data back to a Google Sheet via the Sheets API v4,
 * and maintains the local CSV copy in sync.
 *
 * Responsibilities:
 *   - Write new question IDs back to the Google Sheet (batchUpdate).
 *   - Add the "Question ID" header column to sheets that don't have one yet.
 *   - Detect which column letter holds "Question ID" in the sheet header.
 *   - Rewrite the local CSV file to stamp question IDs into the correct rows.
 *
 * OAuth scope required: Google_Service_Sheets::SPREADSHEETS
 */
class SheetsApiService {

    private \Google_Service_Sheets $service;

    public function __construct() {
        $client        = GoogleClient::get();
        $this->service = new \Google_Service_Sheets( $client );
    }

    /**
     * Write new question IDs back to the Google Sheet.
     *
     * @param string         $spreadsheet_id
     * @param array<int,int> $row_to_id        [ csv_row_number => question_id ]
     * @param string         $id_column_letter  Column letter of "Question ID" (e.g. "A").
     * @throws \RuntimeException on API error.
     */
    public function write_question_ids( string $spreadsheet_id, array $row_to_id, string $col_letter = 'A' ): void {
        $this->write_column_values( $spreadsheet_id, $row_to_id, $col_letter );
    }

    /**
     * Append a "Question ID" header to the first empty column in row 1 of the
     * Google Sheet, then return that column letter.
     *
     * @throws \RuntimeException on API error.
     */
    public function add_question_id_header( string $spreadsheet_id ): string {
            return $this->add_column_header( $spreadsheet_id, 'Question ID' );
    }

    /**
     * Detect which column letter corresponds to the "Question ID" header.
     * Returns null if the column is not present.
     *
     * @throws \RuntimeException on API error.
     */
    public function find_question_id_column( string $spreadsheet_id ): ?string {
        return $this->find_column_header( $spreadsheet_id, 'Question ID' );
    }

    /**
     * Rewrite the local CSV file to add a "Question ID" column as the first
     * column, stamping the supplied IDs into the correct rows.
     *
     * This keeps the local CSV in sync after writing IDs back to Google Sheets.
     *
     * @param  string         $sheet_id   Google Drive file ID.
     * @param  array<int,int> $row_to_id  [ csv_row_number => question_id ]
     * @return string  MD5 of the rewritten file (new stable hash).
     * @throws \RuntimeException if the CSV cannot be read or written.
     */
    public function inject_question_id_column( string $sheet_id, array $row_to_id, string $sheet_name = '' ): string {
        $path = DriveService::local_csv_path( $sheet_id, $sheet_name );

        if ( ! file_exists( $path ) ) {
            throw new \RuntimeException( "Local CSV not found for sheet {$sheet_id}." );
        }

        $handle = fopen( $path, 'r' );
        if ( ! $handle ) {
            throw new \RuntimeException( "Cannot open CSV for reading: {$path}" );
        }

        $rows       = [];
        $row_number = 0;

        while ( ( $row = fgetcsv( $handle ) ) !== false ) {
            $row_number++;
            if ( $row_number === 1 ) {
                array_unshift( $row, 'Question ID' );
            } else {
                $qid = isset( $row_to_id[ $row_number ] ) ? (string) $row_to_id[ $row_number ] : '';
                array_unshift( $row, $qid );
            }
            $rows[] = $row;
        }
        fclose( $handle );

        $tmp = $path . '.tmp';
        $out = fopen( $tmp, 'w' );
        if ( ! $out ) {
            throw new \RuntimeException( "Cannot open temp CSV for writing: {$tmp}" );
        }
        foreach ( $rows as $row ) {
            fputcsv( $out, $row );
        }
        fclose( $out );

        if ( ! rename( $tmp, $path ) ) {
            @unlink( $tmp );
            throw new \RuntimeException( "Failed to replace CSV file: {$path}" );
        }

        return md5_file( $path );
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    /**
     * Ensure the first sheet's grid has at least $required_columns columns,
     * appending columns via spreadsheets->batchUpdate if it's too narrow.
     *
     * A values batchUpdate (writing cell values) cannot create columns past the
     * current grid width, so this must run first when appending headers near
     * the right edge of the sheet.
     *
     * @throws \RuntimeException on API error.
     */
    private function ensure_grid_width( string $spreadsheet_id, int $required_columns ): void {
        try {
            $spreadsheet = $this->service->spreadsheets->get( $spreadsheet_id );
        } catch ( \Google_Service_Exception $e ) {
            throw new \RuntimeException(
                'Sheets API spreadsheet read failed: ' . $e->getMessage(),
                (int) $e->getCode(), $e
            );
        }

        $sheets = $spreadsheet->getSheets();
        if ( empty( $sheets ) ) {
            return;
        }

        // Operate on the first sheet (these synced CSVs are single-sheet).
        $sheet      = $sheets[0];
        $props      = $sheet->getProperties();
        $grid       = $props->getGridProperties();
        $sheet_gid  = $props->getSheetId();
        $current    = $grid ? (int) $grid->getColumnCount() : 0;

        if ( $current >= $required_columns ) {
            return; // Already wide enough.
        }

        $to_add = $required_columns - $current;

        $request = new \Google_Service_Sheets_Request( [
            'appendDimension' => new \Google_Service_Sheets_AppendDimensionRequest( [
                'sheetId'   => $sheet_gid,
                'dimension' => 'COLUMNS',
                'length'    => $to_add,
            ] ),
        ] );

        $batch = new \Google_Service_Sheets_BatchUpdateSpreadsheetRequest( [
            'requests' => [ $request ],
        ] );

        try {
            $this->service->spreadsheets->batchUpdate( $spreadsheet_id, $batch );
        } catch ( \Google_Service_Exception $e ) {
            throw new \RuntimeException(
                'Sheets API grid expand failed: ' . $e->getMessage(),
                (int) $e->getCode(), $e
            );
        }
    }

    private function col_index_to_letter( int $index ): string {
        $letter = '';
        $index  = $index + 1;
        while ( $index > 0 ) {
            $mod    = ( $index - 1 ) % 26;
            $letter = chr( 65 + $mod ) . $letter;
            $index  = (int) ( ( $index - $mod ) / 26 );
        }
        return $letter;
    }
    /**
 * Generalized: append a header to the first empty column in row 1.
 * Returns the column letter.
 */
public function add_column_header( string $spreadsheet_id, string $header_name ): string {
    try {
        $response = $this->service->spreadsheets_values->get( $spreadsheet_id, '1:1' );
    } catch ( \Google_Service_Exception $e ) {
        throw new \RuntimeException(
            'Sheets API header read failed: ' . $e->getMessage(),
            (int) $e->getCode(), $e
        );
    }

    $values     = $response->getValues();
    $header_row = $values[0] ?? [];

    // If the column already exists, return its letter without writing anything.
    foreach ( $header_row as $index => $cell ) {
        if ( strtolower( trim( (string) $cell ) ) === strtolower( $header_name ) ) {
            return $this->col_index_to_letter( $index );
        }
    }

    // Column doesn't exist — append it AFTER the last non-empty header cell.
    // Using count() here would break when Google returns trailing empty cells
    // in row 1 (the grid being wider than the visible headers), producing a
    // range past the grid edge that the API rejects.
    $last_filled = -1;
    foreach ( $header_row as $index => $cell ) {
        if ( trim( (string) $cell ) !== '' ) {
            $last_filled = $index;
        }
    }
    $col_index  = $last_filled + 1;
    $col_letter = $this->col_index_to_letter( $col_index );

    $body = new \Google_Service_Sheets_BatchUpdateValuesRequest( [
        'valueInputOption' => 'RAW',
        'data'             => [
            new \Google_Service_Sheets_ValueRange( [
                'range'  => $col_letter . '1',
                'values' => [ [ $header_name ] ],
            ] ),
        ],
    ] );

    try {
        $this->service->spreadsheets_values->batchUpdate( $spreadsheet_id, $body );
    } catch ( \Google_Service_Exception $e ) {
        throw new \RuntimeException(
            'Sheets API header write failed: ' . $e->getMessage(),
            (int) $e->getCode(), $e
        );
    }

    return $col_letter;
}

/**
 * Atomically ensure both ID header columns exist in row 1.
 *
 * Reads the header row ONCE and appends whichever of the two headers are
 * missing in a SINGLE batchUpdate. This avoids the race/trimming issues that
 * arise from calling add_column_header() twice back-to-back (the second read
 * may not yet reflect the first write, or trailing-blank trimming can shift
 * the computed index).
 *
 * @param string $spreadsheet_id
 * @return array{post_id: string, pro_id: string}  Column letters, e.g. [ 'post_id' => 'F', 'pro_id' => 'G' ].
 * @throws \RuntimeException on API error.
 */
public function ensure_id_columns( string $spreadsheet_id ): array {
    $post_header = 'Post ID';
    $pro_header  = 'Question Pro ID';

    try {
        $response = $this->service->spreadsheets_values->get( $spreadsheet_id, '1:1' );
    } catch ( \Google_Service_Exception $e ) {
        throw new \RuntimeException(
            'Sheets API header read failed: ' . $e->getMessage(),
            (int) $e->getCode(), $e
        );
    }

    $values     = $response->getValues();
    $header_row = $values[0] ?? [];

    // Locate any existing headers (case-insensitive).
    $post_index = null;
    $pro_index  = null;
    foreach ( $header_row as $index => $cell ) {
        $norm = strtolower( trim( (string) $cell ) );
        if ( $norm === strtolower( $post_header ) ) {
            $post_index = $index;
        } elseif ( $norm === strtolower( $pro_header ) ) {
            $pro_index = $index;
        }
    }

    // Compute the next free column. IMPORTANT: do not use count($header_row),
    // because Google may return trailing empty cells in row 1 when lower rows
    // extend the grid wider than the visible headers. Appending at count()
    // would target a column past the grid edge (e.g. AH when max is 33),
    // which the API rejects. Instead, append AFTER the last NON-EMPTY header
    // cell, reusing any trailing blank header cells that already exist.
    $last_filled = -1;
    foreach ( $header_row as $index => $cell ) {
        if ( trim( (string) $cell ) !== '' ) {
            $last_filled = $index;
        }
    }
    $next   = $last_filled + 1;
    $writes = [];

    if ( $post_index === null ) {
        $post_index = $next++;
        $writes[]   = [ 'index' => $post_index, 'name' => $post_header ];
    }
    if ( $pro_index === null ) {
        $pro_index = $next++;
        $writes[]  = [ 'index' => $pro_index, 'name' => $pro_header ];
    }

    // Single batchUpdate for whatever headers are missing.
    if ( ! empty( $writes ) ) {
        // Make sure the grid is wide enough for the new columns. A values
        // batchUpdate cannot create columns beyond the current grid width, so
        // expand the grid first if the rightmost target column exceeds it.
        $max_index = 0;
        foreach ( $writes as $w ) {
            $max_index = max( $max_index, $w['index'] );
        }
        $this->ensure_grid_width( $spreadsheet_id, $max_index + 1 );

        $data = [];
        foreach ( $writes as $w ) {
            $data[] = new \Google_Service_Sheets_ValueRange( [
                'range'  => $this->col_index_to_letter( $w['index'] ) . '1',
                'values' => [ [ $w['name'] ] ],
            ] );
        }

        $body = new \Google_Service_Sheets_BatchUpdateValuesRequest( [
            'valueInputOption' => 'RAW',
            'data'             => $data,
        ] );

        try {
            $this->service->spreadsheets_values->batchUpdate( $spreadsheet_id, $body );
        } catch ( \Google_Service_Exception $e ) {
            throw new \RuntimeException(
                'Sheets API header write failed: ' . $e->getMessage(),
                (int) $e->getCode(), $e
            );
        }
    }

    return [
        'post_id' => $this->col_index_to_letter( $post_index ),
        'pro_id'  => $this->col_index_to_letter( $pro_index ),
    ];
}

/**
 * Generalized: find the column letter for a given header name in row 1.
 * Returns null if not found.
 */
public function find_column_header( string $spreadsheet_id, string $header_name ): ?string {
    try {
        $response = $this->service->spreadsheets_values->get( $spreadsheet_id, '1:1' );
    } catch ( \Google_Service_Exception $e ) {
        throw new \RuntimeException(
            'Sheets API header read failed: ' . $e->getMessage(),
            (int) $e->getCode(), $e
        );
    }

    $values = $response->getValues();
    if ( empty( $values[0] ) ) return null;

    foreach ( $values[0] as $index => $cell ) {
        if ( strtolower( trim( (string) $cell ) ) === strtolower( $header_name ) ) {
            return $this->col_index_to_letter( $index );
        }
    }

    return null;
}

/**
 * Generalized: write a flat [ row_number => value ] map into a single column.
 */
public function write_column_values(
    string $spreadsheet_id,
    array  $row_to_value,
    string $col_letter
): void {
    if ( empty( $row_to_value ) ) return;

    $data = [];
    foreach ( $row_to_value as $row_number => $value ) {
        $data[] = new \Google_Service_Sheets_ValueRange( [
            'range'  => $col_letter . $row_number,
            'values' => [ [ (string) $value ] ],
        ] );
    }

    // Send in chunks so large sheets (one range per row) can't trip API
    // payload limits — a failure would otherwise drop ALL rows silently.
    foreach ( array_chunk( $data, 100 ) as $chunk ) {
        $body = new \Google_Service_Sheets_BatchUpdateValuesRequest( [
            'valueInputOption' => 'RAW',
            'data'             => $chunk,
        ] );

        try {
            $this->service->spreadsheets_values->batchUpdate( $spreadsheet_id, $body );
        } catch ( \Google_Service_Exception $e ) {
            throw new \RuntimeException(
                'Sheets API write failed: ' . $e->getMessage(),
                (int) $e->getCode(), $e
            );
        }
    }
}

/**
 * Rewrite the local CSV to prepend two columns: "Post ID" and "Question Pro ID".
 *
 * @param string $sheet_id
 * @param array<int, array{pro_id: int, post_id: int}> $row_to_ids
 * @return string MD5 of the rewritten file.
 */
public function inject_id_columns( string $sheet_id, array $row_to_ids, string $sheet_name = '' ): string {
    $path = DriveService::local_csv_path( $sheet_id, $sheet_name );

    if ( ! file_exists( $path ) ) {
        throw new \RuntimeException( "Local CSV not found for sheet {$sheet_id}." );
    }

    $handle = fopen( $path, 'r' );
    if ( ! $handle ) {
        throw new \RuntimeException( "Cannot open CSV for reading: {$path}" );
    }

    $rows       = [];
    $row_number = 0;

    while ( ( $row = fgetcsv( $handle ) ) !== false ) {
        $row_number++;
        if ( $row_number === 1 ) {
            // Prepend both headers. Post ID first, then Question Pro ID.
            array_unshift( $row, 'Post ID', 'Question Pro ID' );
        } else {
            $entry  = $row_to_ids[ $row_number ] ?? null;
            $post_id = $entry ? (string) $entry['post_id'] : '';
            $pro_id  = $entry ? (string) $entry['pro_id']  : '';
            array_unshift( $row, $post_id, $pro_id );
        }
        $rows[] = $row;
    }
    fclose( $handle );

    $tmp = $path . '.tmp';
    $out = fopen( $tmp, 'w' );
    if ( ! $out ) {
        throw new \RuntimeException( "Cannot open temp CSV for writing: {$tmp}" );
    }
    foreach ( $rows as $row ) {
        fputcsv( $out, $row );
    }
    fclose( $out );

    if ( ! rename( $tmp, $path ) ) {
        @unlink( $tmp );
        throw new \RuntimeException( "Failed to replace CSV file: {$path}" );
    }

    return md5_file( $path );
}
}
