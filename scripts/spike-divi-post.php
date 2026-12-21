<?php
/**
 * ONE-OFF evidence spike for Pro `create_post` (dev site only): does Divi 5 treat a blog POST like a page when the post's content
 * is a Divi 5 layout and the builder flags are set? Inserts a throwaway draft `post` per fixture, then reports as JSON on stdout:
 *   A  what was stored and read back (content bytes, both builder flags, post type and status)
 *   B  in-process render of the post (query_posts + the_content) against the same content saved as a PAGE: the words, the modules,
 *      the dynamic post-title module showing the Post's own title
 *   C  a real front-end request for the draft with an admin login cookie (the whole themed page, so a Theme Builder post template
 *      would show)
 *   D  what Divi says about posts: the builder post types, the builder URL, the Theme Builder templates and the ones that cover posts
 * Everything it creates is deleted. Not a test of the tool: the tool does not exist yet.
 *
 * Run: docker cp scripts/spike-divi-post.php divi5val_wpcli:/tmp/ ; docker cp scripts/dev-guard.php divi5val_wpcli:/tmp/ ;
 *      docker cp pro-addon/tests/fixtures divi5val_wpcli:/tmp/aied-fixtures ;
 *      docker compose exec -T wpcli php -d memory_limit=1G /usr/local/bin/wp eval-file /tmp/spike-divi-post.php --user=1
 */

use AiEditorDivi5\WP\LayoutGate;
use AiEditorDivi5\WP\LockedBlocks;

if ( ! class_exists( LayoutGate::class ) ) {
    WP_CLI::error( 'Activate jhmg-ai-editor-for-divi-5 first.' );
}
require_once __DIR__ . '/dev-guard.php';
aied_require_dev_site();

$dir = is_dir( '/tmp/aied-fixtures' ) ? '/tmp/aied-fixtures' : dirname( __DIR__ ) . '/pro-addon/tests/fixtures';
$out = [ 'divi' => defined( 'ET_BUILDER_PRODUCT_VERSION' ) ? ET_BUILDER_PRODUCT_VERSION : null, 'wordpress' => get_bloginfo( 'version' ), 'theme' => get_template() ];
$ids = [];

$words = static function ( string $html ): string {
    $t = html_entity_decode( wp_strip_all_tags( preg_replace( '#<(script|style)\b.*?</\1>#is', '', $html ) ?? '' ), ENT_QUOTES, 'UTF-8' );

    return trim( preg_replace( '/\s+/u', ' ', $t ) ?? '' );
};
/** Render a post's own content in-process, as the front end does for that post. */
$render = static function ( int $id ) use ( $words ): array {
    $post = get_post( $id );
    $notices = [];
    $prev    = set_error_handler( static function ( int $no, string $str ) use ( &$notices ): bool {
        $notices[] = substr( $str, 0, 160 );

        return true;
    } );
    $html  = '';
    $error = null;
    try {
        query_posts( [ 'p' => $id, 'post_type' => $post->post_type, 'post_status' => 'any' ] );
        if ( have_posts() ) {
            the_post();
        }
        $html = (string) apply_filters( 'the_content', $post->post_content );
    } catch ( Throwable $e ) {
        $error = get_class( $e ) . ': ' . substr( $e->getMessage(), 0, 160 );
    } finally {
        wp_reset_query();
        restore_error_handler();
    }

    return [ 'html' => $html, 'words' => $words( $html ), 'modules' => preg_match_all( '/class="[^"]*\bet_pb_module\b/', $html ), 'sections' => preg_match_all( '/class="[^"]*\bet_pb_section\b/', $html ), 'error' => $error, 'notices' => array_values( array_unique( $notices ) ) ];
};
$count = static fn ( string $hay, string $needle ): int => substr_count( $hay, $needle );

try {
    // ---- D: what Divi says about posts ----------------------------------------------------------------------------------
    $types = function_exists( 'et_builder_get_enabled_builder_post_types' ) ? array_values( (array) et_builder_get_enabled_builder_post_types() ) : null;
    $out['D_builder_post_types'] = $types;
    $out['D_builder_post_types_filter'] = array_values( (array) apply_filters( 'et_builder_post_types', [ 'page', 'post', 'project' ] ) );
    $tb = get_posts( [ 'post_type' => 'et_template', 'post_status' => 'any', 'numberposts' => 50 ] );
    $out['D_theme_builder_templates'] = array_map( static fn ( $t ): array => [ 'id' => $t->ID, 'title' => $t->post_title, 'status' => $t->post_status, 'use_on' => (array) get_post_meta( $t->ID, '_et_use_on', false ), 'enabled' => get_post_meta( $t->ID, '_et_enabled', true ) ], $tb );

    foreach ( [ 'text' => 'create-post-layout.txt', 'container' => 'create-post-layout-container.txt' ] as $kind => $file ) {
        $content = (string) file_get_contents( $dir . '/' . $file );
        $gate    = LayoutGate::check( $content );
        $r       = [ 'fixture_gate_valid' => $gate->isValid(), 'locks' => LockedBlocks::labels( $content ) ];

        // ---- A: insert as a post, read back ------------------------------------------------------------------------------
        $title = 'aied spike post ' . $kind . ' ' . wp_generate_password( 6, false );
        $pid   = wp_insert_post( [ 'post_type' => 'post', 'post_status' => 'draft', 'post_title' => $title, 'post_content' => wp_slash( $content ), 'meta_input' => [ '_et_pb_use_builder' => 'on', '_et_pb_use_divi_5' => 'on' ] ], true );
        if ( is_wp_error( $pid ) ) {
            throw new RuntimeException( $pid->get_error_message() );
        }
        $ids[] = (int) $pid;
        $back  = get_post( $pid );
        $r['A'] = [ 'type' => $back->post_type, 'status' => $back->post_status, 'stored_equals_input' => $back->post_content === $content, 'bytes' => strlen( $back->post_content ), 'use_builder' => get_post_meta( $pid, '_et_pb_use_builder', true ), 'use_divi_5' => get_post_meta( $pid, '_et_pb_use_divi_5', true ), 'is_divi_5_helper' => function_exists( 'et_builder_d5_enabled' ) ? et_builder_d5_enabled() : null ];

        // ---- B: in-process render, post against page -------------------------------------------------------------------------
        $pageId = wp_insert_post( [ 'post_type' => 'page', 'post_status' => 'draft', 'post_title' => $title, 'post_content' => wp_slash( $content ), 'meta_input' => [ '_et_pb_use_builder' => 'on', '_et_pb_use_divi_5' => 'on' ] ], true );
        $ids[]  = (int) $pageId;
        $post   = $render( (int) $pid );
        $page   = $render( (int) $pageId );
        $r['B'] = [
            'post_error' => $post['error'], 'post_notices' => $post['notices'], 'page_error' => $page['error'],
            'post_modules' => $post['modules'], 'page_modules' => $page['modules'], 'post_sections' => $post['sections'], 'page_sections' => $page['sections'],
            'same_words_as_page' => $post['words'] === $page['words'],
            'post_words' => $post['words'],
            'body_once' => $count( $post['html'], 'Body placeholder' ), 'author_once' => $count( $post['html'], 'Author box fixed text' ),
            'disclaimers_once' => [ $count( $post['html'], 'Disclaimer one.' ), $count( $post['html'], 'Disclaimer four.' ) ],
            'post_title_module_shows_the_posts_title' => $count( $post['html'], $title ) >= 1, 'title_in_post_render' => $count( $post['html'], $title ), 'title_in_page_render' => $count( $page['html'], $title ),
            'block_comment_leaks' => $count( $post['html'], '<!-- wp:' ),
        ];

        // ---- C: a real front-end request with an admin login cookie ---------------------------------------------------------------
        $base   = rtrim( (string) ( getenv( 'AIED_LOOPBACK_BASE' ) ?: 'http://wordpress' ), '/' );
        $host   = (string) wp_parse_url( home_url(), PHP_URL_HOST ) . ( wp_parse_url( home_url(), PHP_URL_PORT ) ? ':' . wp_parse_url( home_url(), PHP_URL_PORT ) : '' );
        $cookie = LOGGED_IN_COOKIE . '=' . rawurlencode( wp_generate_auth_cookie( 1, time() + 600, 'logged_in' ) );
        foreach ( [ 'post' => $pid, 'page' => $pageId ] as $label => $id ) {
            $resp = wp_remote_get( $base . ( 'page' === $label ? '/?page_id=' : '/?p=' ) . $id . '&preview=true', [ 'headers' => [ 'Host' => $host, 'Cookie' => $cookie ], 'timeout' => 40, 'redirection' => 0 ] );
            if ( is_wp_error( $resp ) ) {
                $r['C'][ $label ] = [ 'ok' => false, 'error' => substr( $resp->get_error_message(), 0, 200 ) ];
                continue;
            }
            $body = (string) wp_remote_retrieve_body( $resp );
            $main = $body;
            $r['C'][ $label ] = [
                'status' => wp_remote_retrieve_response_code( $resp ), 'location' => (string) wp_remote_retrieve_header( $resp, 'location' ), 'bytes' => strlen( $body ),
                'body_once' => $count( $main, 'Body placeholder' ), 'author_once' => $count( $main, 'Author box fixed text' ), 'disclaimer_one' => $count( $main, 'Disclaimer one.' ),
                'title_occurrences' => $count( $main, $title ), 'post_title_modules' => preg_match_all( '/class="[^"]*\bet_pb_post_title\b/', $main ), 'h1_tags' => preg_match_all( '/<h1\b/', $main ), 'post_content_modules' => preg_match_all( '/class="[^"]*\bet_pb_post_content\b/', $main ), 'et_pb_section_classes' => preg_match_all( '/class="[^"]*\bet_pb_section\b/', $main ),
                'body_class' => preg_match( '/<body[^>]*class="([^"]*)"/', $main, $m ) ? $m[1] : null,
                'php_notice_text' => preg_match( '/(Fatal error|Warning:|Notice:|Deprecated:)[^<]{0,120}/', $main, $n ) ? $n[0] : null,
            ];
        }
        $r['D_builder_url'] = function_exists( 'et_fb_get_builder_url' ) ? et_fb_get_builder_url( get_permalink( $pid ) ) : null;
        $out[ $kind ] = $r;
    }
} finally {
    foreach ( $ids as $id ) {
        wp_delete_post( $id, true );
    }
    $out['leftovers'] = count( get_posts( [ 'post_type' => [ 'post', 'page' ], 'post_status' => 'any', 's' => 'aied spike post', 'numberposts' => -1 ] ) );
}

echo wp_json_encode( $out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) . "\n";
