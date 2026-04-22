<?php
/**
 * SEOPress Meta Updater — Code Snippet version
 * =============================================
 * Paste this whole file into the Code Snippets plugin (or WPCode).
 *
 * STEPS:
 *   1. In WP Admin: Plugins → Add New → search "Code Snippets" → Install & Activate.
 *   2. Snippets → Add New
 *   3. Title: "SEOPress Meta Updater Endpoint"
 *   4. Paste ALL of this code into the PHP box, EXCEPT the opening <?php tag —
 *      Code Snippets already opens the tag for you.
 *   5. Replace the SHARED_TOKEN value below (line marked CHANGE ME) with a long
 *      random string, and paste the SAME string into wp_seopress_meta_updater.py.
 *   6. Choose "Run snippet everywhere" (the default).
 *   7. Click "Save Changes and Activate".
 *   8. Go to Settings → Permalinks → click "Save Changes" once (flushes REST rewrites).
 *
 * That's it. The endpoint is live at:
 *     https://YOUR-WORDPRESS-SITE.com/wp-json/seopress-updater/v1/update
 *
 * To disable later: deactivate or delete the snippet.
 */

add_action( 'rest_api_init', function () {
    register_rest_route( 'seopress-updater/v1', '/update', [
        'methods'             => 'POST',
        'callback'            => [ 'Seopress_Meta_Updater_Snippet', 'handle' ],
        'permission_callback' => [ 'Seopress_Meta_Updater_Snippet', 'check_token' ],
    ] );

    // Debug: GET ?token=... — dumps SEO-related meta for a post
    register_rest_route( 'seopress-updater/v1', '/debug/(?P<id>\d+)', [
        'methods'             => 'GET',
        'callback'            => [ 'Seopress_Meta_Updater_Snippet', 'debug' ],
        'permission_callback' => [ 'Seopress_Meta_Updater_Snippet', 'check_token_any' ],
    ] );
} );

if ( ! class_exists( 'Seopress_Meta_Updater_Snippet' ) ) {

class Seopress_Meta_Updater_Snippet {

    // ─────── CHANGE ME ───────
    const SHARED_TOKEN = 'CHANGE-ME-to-a-long-random-string-at-least-32-chars';
    // ─────────────────────────

    const TITLE_KEY = '_seopress_titles_title';
    const DESC_KEY  = '_seopress_titles_desc';

    public static function check_token( $request ) {
        if ( self::SHARED_TOKEN === '' || strpos( self::SHARED_TOKEN, 'CHANGE-ME' ) === 0 ) {
            return new WP_Error( 'not_configured', 'SHARED_TOKEN is not configured.', [ 'status' => 500 ] );
        }
        $got = $request->get_header( 'x_update_token' );
        if ( empty( $got ) || ! hash_equals( self::SHARED_TOKEN, $got ) ) {
            return new WP_Error( 'forbidden', 'Invalid token.', [ 'status' => 403 ] );
        }
        return true;
    }

    public static function check_token_any( $request ) {
        $got = $request->get_header( 'x_update_token' );
        if ( empty( $got ) ) {
            $got = (string) $request->get_param( 'token' );
        }
        if ( empty( $got ) || ! hash_equals( self::SHARED_TOKEN, $got ) ) {
            return new WP_Error( 'forbidden', 'Invalid token.', [ 'status' => 403 ] );
        }
        return true;
    }

    public static function debug( $request ) {
        $id   = (int) $request['id'];
        $post = get_post( $id );
        if ( ! $post ) {
            return new WP_Error( 'not_found', "Post $id not found.", [ 'status' => 404 ] );
        }
        $all_meta = get_post_meta( $id );
        $seo_meta = [];
        foreach ( $all_meta as $key => $values ) {
            $lk = strtolower( $key );
            if ( strpos( $lk, 'seopress' ) !== false || strpos( $lk, 'seo' ) !== false || strpos( $lk, 'title' ) !== false || strpos( $lk, 'desc' ) !== false || strpos( $lk, 'yoast' ) !== false || strpos( $lk, 'rank' ) !== false ) {
                $seo_meta[ $key ] = $values;
            }
        }
        return rest_ensure_response( [
            'post_id'   => $id,
            'post_type' => $post->post_type,
            'post_title' => get_the_title( $id ),
            'our_keys'  => [
                self::TITLE_KEY => get_post_meta( $id, self::TITLE_KEY, true ),
                self::DESC_KEY  => get_post_meta( $id, self::DESC_KEY,  true ),
            ],
            'seo_related_meta' => $seo_meta,
        ] );
    }

    public static function handle( $request ) {
        $files = $request->get_file_params();
        if ( empty( $files['csv']['tmp_name'] ) ) {
            return new WP_Error( 'no_file', 'Missing CSV upload (form field "csv").', [ 'status' => 400 ] );
        }

        $csv_path = $files['csv']['tmp_name'];
        $dry_run  = in_array( strtolower( (string) $request->get_param( 'dry_run' ) ), [ '1', 'true' ], true );
        $max_rows = max( 0, (int) $request->get_param( 'max_rows' ) );

        $fh     = fopen( $csv_path, 'r' );
        $header = $fh ? fgetcsv( $fh ) : false;
        if ( ! $header ) {
            return new WP_Error( 'bad_csv', 'CSV is empty or unreadable.', [ 'status' => 400 ] );
        }
        $header = array_map( function ( $h ) { return strtolower( trim( $h ) ); }, $header );

        foreach ( [ 'post_id', 'meta_title', 'meta_description' ] as $col ) {
            if ( ! in_array( $col, $header, true ) ) {
                fclose( $fh );
                return new WP_Error( 'bad_csv', "Missing column: $col. Got: " . implode( ',', $header ), [ 'status' => 400 ] );
            }
        }

        $rows = [];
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

            update_post_meta( $pid, self::TITLE_KEY, $title );
            update_post_meta( $pid, self::DESC_KEY, $desc );

            $got_title = get_post_meta( $pid, self::TITLE_KEY, true );
            $got_desc  = get_post_meta( $pid, self::DESC_KEY, true );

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

        return rest_ensure_response( [
            'dry_run'    => $dry_run,
            'total_rows' => $total_rows,
            'processed'  => count( $rows ),
            'capped'     => $capped,
            'success'    => $success,
            'failed'     => $failed,
            'results'    => $results,
        ] );
    }
}

}
