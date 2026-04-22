<?php
/**
 * SEOPress Meta Updater — Endpoint
 * =================================
 * Two ways to use this file:
 *
 *   A) BROWSER MODE (manual)
 *      - Log into WP admin, then visit this URL.
 *      - Uses meta_data.csv sitting next to this file.
 *      - Controlled by $DRY_RUN / $MAX_ROWS below.
 *
 *   B) API MODE (automated — called by wp_seopress_meta_updater.py)
 *      - Python POSTs your local CSV + a shared token.
 *      - No login needed. Uses the $SHARED_TOKEN below for auth.
 *      - Returns JSON results.
 *
 * SETUP
 * -----
 *   1. Pick a long random string for $SHARED_TOKEN below.
 *   2. Paste the SAME string into wp_seopress_meta_updater.py (SHARED_TOKEN).
 *   3. Upload this file to your WordPress root (next to wp-config.php).
 *   4. You now run everything from Python. Leave this file on the server.
 */

// ===== Config =====
$SHARED_TOKEN = 'CHANGE-ME-to-a-long-random-string-at-least-32-chars';

// Browser-mode defaults (ignored in API mode — Python sends its own)
$DRY_RUN   = true;
$MAX_ROWS  = 1;
$CSV_FILE  = __DIR__ . '/meta_data.csv';
// ==================

require_once __DIR__ . '/wp-load.php';

$TITLE_KEY = '_seopress_titles_title';
$DESC_KEY  = '_seopress_titles_desc';

// ---------- Auth ----------
$provided_token  = $_SERVER['HTTP_X_UPDATE_TOKEN'] ?? '';
$is_api_call     = ( $_SERVER['REQUEST_METHOD'] === 'POST' ) && $provided_token !== '';
$is_admin        = current_user_can( 'manage_options' );

if ( $is_api_call ) {
    if ( $SHARED_TOKEN === '' || $SHARED_TOKEN === 'CHANGE-ME-to-a-long-random-string-at-least-32-chars' ) {
        json_error( 500, 'SHARED_TOKEN is not configured on the server.' );
    }
    if ( ! hash_equals( $SHARED_TOKEN, $provided_token ) ) {
        json_error( 403, 'Invalid token.' );
    }
} elseif ( ! $is_admin ) {
    wp_die( 'This endpoint requires either a logged-in administrator, or a POST with a valid X-Update-Token header.' );
}

// ---------- Gather inputs ----------
if ( $is_api_call ) {
    if ( ! isset( $_FILES['csv'] ) || $_FILES['csv']['error'] !== UPLOAD_ERR_OK ) {
        json_error( 400, 'Missing CSV upload (form field "csv").' );
    }
    $csv_path  = $_FILES['csv']['tmp_name'];
    $dry_run   = isset( $_POST['dry_run'] )  ? ( $_POST['dry_run']  === '1' || strtolower( $_POST['dry_run'] ) === 'true' ) : true;
    $max_rows  = isset( $_POST['max_rows'] ) ? max( 0, (int) $_POST['max_rows'] ) : 0;
} else {
    $csv_path  = $CSV_FILE;
    $dry_run   = $DRY_RUN;
    $max_rows  = $MAX_ROWS;
}

// ---------- Read CSV ----------
if ( ! file_exists( $csv_path ) ) {
    $msg = 'CSV file not found: ' . $csv_path;
    $is_api_call ? json_error( 400, $msg ) : wp_die( esc_html( $msg ) );
}

$rows    = [];
$fh      = fopen( $csv_path, 'r' );
$header  = $fh ? fgetcsv( $fh ) : false;

if ( ! $header ) {
    $msg = 'CSV is empty or unreadable.';
    $is_api_call ? json_error( 400, $msg ) : wp_die( esc_html( $msg ) );
}
$header = array_map( fn( $h ) => strtolower( trim( $h ) ), $header );

foreach ( [ 'post_id', 'meta_title', 'meta_description' ] as $col ) {
    if ( ! in_array( $col, $header, true ) ) {
        $msg = "CSV missing required column: $col. Got: " . implode( ',', $header );
        $is_api_call ? json_error( 400, $msg ) : wp_die( esc_html( $msg ) );
    }
}

while ( ( $data = fgetcsv( $fh ) ) !== false ) {
    if ( count( $data ) < count( $header ) ) {
        $data = array_pad( $data, count( $header ), '' );
    }
    $rows[] = array_combine( $header, array_slice( $data, 0, count( $header ) ) );
}
fclose( $fh );

$total_rows = count( $rows );
$capped     = false;
if ( ! $dry_run && $max_rows > 0 && $total_rows > $max_rows ) {
    $rows   = array_slice( $rows, 0, $max_rows );
    $capped = true;
}

// ---------- Process rows ----------
$results = [];
$success = 0;
$failed  = 0;

foreach ( $rows as $row ) {
    $pid_raw = trim( (string) ( $row['post_id'] ?? '' ) );
    $title   = trim( (string) ( $row['meta_title'] ?? '' ) );
    $desc    = trim( (string) ( $row['meta_description'] ?? '' ) );

    $r = [
        'post_id'     => $pid_raw,
        'post_type'   => null,
        'title'       => $title,
        'description' => $desc,
        'status'      => '',
        'message'     => '',
    ];

    if ( ! ctype_digit( $pid_raw ) ) {
        $r['status']  = 'skipped';
        $r['message'] = 'post_id is not a number';
        $failed++;
        $results[] = $r;
        continue;
    }

    $pid  = (int) $pid_raw;
    $post = get_post( $pid );

    if ( ! $post ) {
        $r['status']  = 'error';
        $r['message'] = 'Post not found';
        $failed++;
        $results[] = $r;
        continue;
    }

    $r['post_type'] = $post->post_type;

    if ( $dry_run ) {
        $r['status']  = 'dry_run';
        $r['message'] = 'Preview only — not saved';
        $results[] = $r;
        continue;
    }

    update_post_meta( $pid, $TITLE_KEY, $title );
    update_post_meta( $pid, $DESC_KEY, $desc );

    $got_title = get_post_meta( $pid, $TITLE_KEY, true );
    $got_desc  = get_post_meta( $pid, $DESC_KEY, true );

    if ( $got_title === $title && $got_desc === $desc ) {
        $r['status']  = 'ok';
        $r['message'] = 'Saved & verified';
        $success++;
    } else {
        $r['status']  = 'error';
        $r['message'] = 'Saved but mismatch on read-back';
        $failed++;
    }
    $results[] = $r;
}

// ---------- Output ----------
if ( $is_api_call ) {
    header( 'Content-Type: application/json; charset=utf-8' );
    echo json_encode( [
        'dry_run'    => $dry_run,
        'total_rows' => $total_rows,
        'processed'  => count( $rows ),
        'capped'     => $capped,
        'success'    => $success,
        'failed'     => $failed,
        'results'    => $results,
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
    exit;
}

// Browser mode: render HTML
render_html( $results, $success, $failed, $dry_run, $capped, $total_rows, count( $rows ), $max_rows );


// ==================================================
//  Helpers
// ==================================================

function json_error( $code, $message ) {
    http_response_code( $code );
    header( 'Content-Type: application/json; charset=utf-8' );
    echo json_encode( [ 'error' => $message ] );
    exit;
}

function render_html( $results, $success, $failed, $dry_run, $capped, $total_rows, $processed, $max_rows ) {
    header( 'Content-Type: text/html; charset=utf-8' );
    echo '<!doctype html><meta charset="utf-8">';
    echo '<style>body{font-family:system-ui,sans-serif;max-width:1000px;margin:2em auto;padding:0 1em}';
    echo 'table{border-collapse:collapse;width:100%;margin-top:1em}';
    echo 'th,td{border:1px solid #ddd;padding:6px 10px;text-align:left;font-size:14px;vertical-align:top}';
    echo 'th{background:#f4f4f4}.ok{color:#0a7a28}.fail{color:#b00020}';
    echo '.banner{padding:12px;border-radius:6px;margin:1em 0}';
    echo '.dry{background:#fff8e1;border:1px solid #ffcf33}';
    echo '.live{background:#e8f5e9;border:1px solid #4caf50}</style>';
    echo '<h1>SEOPress Meta Updater</h1>';

    if ( $dry_run ) {
        echo '<div class="banner dry"><strong>DRY RUN</strong> — nothing written.</div>';
    } else {
        echo '<div class="banner live"><strong>LIVE MODE</strong> — changes saved.</div>';
    }
    if ( $capped ) {
        echo '<p><strong>Safety cap:</strong> processed first ' . (int) $max_rows . ' of ' . (int) $total_rows . ' rows.</p>';
    }
    echo '<p>Rows processed: ' . (int) $processed . '</p>';

    echo '<table><thead><tr><th>Post ID</th><th>Type</th><th>Title</th><th>Description</th><th>Status</th></tr></thead><tbody>';
    foreach ( $results as $r ) {
        $cls = ( $r['status'] === 'ok' ) ? 'ok' : ( ( $r['status'] === 'dry_run' ) ? '' : 'fail' );
        echo '<tr>';
        echo '<td>' . esc_html( $r['post_id'] ) . '</td>';
        echo '<td>' . esc_html( (string) $r['post_type'] ) . '</td>';
        echo '<td>' . esc_html( $r['title'] ) . '</td>';
        echo '<td>' . esc_html( $r['description'] ) . '</td>';
        echo '<td class="' . $cls . '">' . esc_html( $r['status'] . ' — ' . $r['message'] ) . '</td>';
        echo '</tr>';
    }
    echo '</tbody></table>';

    if ( ! $dry_run ) {
        echo '<h2>Summary</h2>';
        echo '<p><strong class="ok">' . (int) $success . '</strong> updated &nbsp; <strong class="fail">' . (int) $failed . '</strong> failed</p>';
    }
}
