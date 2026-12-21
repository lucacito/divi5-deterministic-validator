<?php
/**
 * Real-site check of the Pro tool create_post (a draft blog Post from a Divi Library layout, the client's HTML in the BODY layer):
 * the real tool through the real REST route and the real MCP endpoint, the real validator, the real batch table, WordPress's own
 * post table and Divi's own renderer (a loopback request as a logged-in administrator). Throwaway objects are named
 * `aied createpost <runToken> <role>`; the run's users are `aied_cp_<runToken>_<x>`. Self-cleaning and run twice by the owner of the
 * gate to prove it.
 *
 * Stages (`wp eval-file verify-pro-create-post.php <stage> <runToken|all>`):
 *   run      everything the PHP side can prove; leaves the posts `main`, `hostile` and `container` for the browser render
 *   cleanup  deletes this run's posts, Library layouts, users and batch rows (token `all` = every run's leftovers)
 *
 * It needs the Pro add-on's code under test (the worktree's, not the main checkout's): see scripts/verify-pro-create-post.cjs, which
 * starts a WP-CLI container that mounts it. Needs the free plugin and the Pro add-on active; no licence is needed (the registry is
 * built with the unlock forced, as the other verify-pro-* gates do). Dev site only. It records a few batches; the store keeps the
 * newest 20, so older ones may be evicted on a site that has many; it deletes the batch rows it made.
 */

use AiEditorDivi5\Pro\Batch\Batches;
use AiEditorDivi5\Pro\Posts\LayoutSource;
use AiEditorDivi5\Pro\Rest\ProRest;
use AiEditorDivi5\Pro\ToolRegistry;
use AiEditorDivi5\Pro\Tools;
use AiEditorDivi5\Pro\Tools\CreatePost;
use AiEditorDivi5\WP\LayoutGate;
use AiEditorDivi5\WP\SuggestionMode;

if ( ! class_exists( \AiEditorDivi5\Pro\Plugin::class ) || ! class_exists( CreatePost::class ) ) {
    WP_CLI::error( 'Activate jhmg-ai-editor-for-divi-5 and jhmg-ai-editor-for-divi-5-pro (the build with create_post) on this site first.' );
}

require_once __DIR__ . '/dev-guard.php';
aied_require_dev_site();

$argv  = (array) ( $args ?? [] );
$stage = (string) ( $argv[0] ?? '' );
$run   = (string) ( $argv[1] ?? '' );
if ( ! in_array( $stage, [ 'run', 'cleanup' ], true ) ) {
    WP_CLI::error( 'usage: wp eval-file verify-pro-create-post.php <run|cleanup> <runToken|all>' );
}
if ( 1 !== preg_match( '/^\d+-[0-9a-f]{6}$/', $run ) && ! ( 'cleanup' === $stage && 'all' === $run ) ) {
    WP_CLI::error( 'the run token must look like 1234-abcdef' );
}

const AIED_CP_TITLE = 'aied createpost ';
const AIED_CP_USER  = 'aied_cp_';

global $wpdb;

$failures = [];
$emit     = static function ( array $o ): void {
    echo wp_json_encode( $o ) . "\n";
};
$check = static function ( bool $ok, string $label, mixed $detail = null ) use ( &$failures, $emit ): void {
    if ( ! $ok ) {
        $failures[] = $label;
    }
    $emit( [ 'type' => 'check', 'ok' => $ok, 'label' => $label, 'detail' => is_string( $detail ) ? substr( $detail, 0, 600 ) : ( null === $detail ? null : substr( (string) wp_json_encode( $detail ), 0, 600 ) ) ] );
};
$info = static function ( string $key, mixed $value ) use ( $emit ): void {
    $emit( [ 'type' => 'info', 'key' => $key, 'value' => $value ] );
};

$title = static fn ( string $role ): string => AIED_CP_TITLE . $run . ' ' . $role;
$stored = static function ( int $id ): string {
    clean_post_cache( $id );
    $p = get_post( $id );

    return $p ? (string) $p->post_content : '';
};
$status = static function ( int $id ): string {
    clean_post_cache( $id );
    $p = get_post( $id );

    return $p ? (string) $p->post_status : '';
};
$count = static fn ( string $hay, string $needle ): int => substr_count( $hay, $needle );

// ---- cleanup ----------------------------------------------------------------------------------------------------------------
if ( 'cleanup' === $stage ) {
    $like = 'all' === $run ? AIED_CP_TITLE : AIED_CP_TITLE . $run . ' ';
    $ids  = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type IN ('post','et_pb_layout') AND post_title LIKE %s", $wpdb->esc_like( $like ) . '%' ) ) ); // phpcs:ignore
    $batches = [];
    foreach ( $ids as $id ) {
        foreach ( (array) get_post_meta( $id, '_aied_cp_batch', false ) as $b ) {
            $batches[] = (int) $b;
        }
    }
    foreach ( $ids as $id ) {
        wp_delete_post( $id, true );
    }
    $users = (array) $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->users} WHERE user_login LIKE %s", $wpdb->esc_like( 'all' === $run ? AIED_CP_USER : AIED_CP_USER . $run . '_' ) . '%' ) ); // phpcs:ignore
    require_once ABSPATH . 'wp-admin/includes/user.php';
    foreach ( $users as $u ) {
        wp_delete_user( (int) $u );
    }
    $table = \AiEditorDivi5\Pro\Batch\BatchTable::name();
    foreach ( array_unique( $batches ) as $b ) {
        $wpdb->delete( $table, [ 'id' => $b ], [ '%d' ] ); // phpcs:ignore
    }
    $left = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type IN ('post','et_pb_layout') AND post_title LIKE %s", $wpdb->esc_like( $like ) . '%' ) ); // phpcs:ignore
    $check( 0 === $left, 'cleanup: no post or Library layout of this run is left', (string) $left );
    $check( [] === (array) $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->users} WHERE user_login LIKE %s", $wpdb->esc_like( 'all' === $run ? AIED_CP_USER : AIED_CP_USER . $run . '_' ) . '%' ) ), 'cleanup: no user of this run is left' ); // phpcs:ignore
    exit( [] === $failures ? 0 : 1 );
}

// ---- helpers for the run ----------------------------------------------------------------------------------------------------
$ns   = '/ai-editor-divi5/v1';
$rest = static function ( string $tool, array $body ) use ( $ns ): array {
    $req = new WP_REST_Request( 'POST', $ns . '/pro/' . $tool );
    $req->set_header( 'content-type', 'application/json' );
    $req->set_body( wp_json_encode( $body ) );
    $res  = rest_do_request( $req );
    $data = $res->get_data();
    if ( $data instanceof WP_Error ) {
        $data = [ 'code' => $data->get_error_code(), 'message' => $data->get_error_message() ];
    }

    return [ 'status' => $res->get_status(), 'data' => (array) $data ];
};
$mcpTool = static function ( string $tool, array $arguments, int $as ): array {
    $req = new WP_REST_Request( 'POST', '/ai-editor-divi5/v1/mcp' );
    $req->set_header( 'content-type', 'application/json' );
    $req->set_body( wp_json_encode( [ 'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => [ 'name' => $tool, 'arguments' => $arguments ] ] ) );
    $before = get_option( 'ai_editor_divi5_api_user_id', null );
    update_option( 'ai_editor_divi5_api_user_id', $as, false );
    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . (string) get_option( 'ai_editor_divi5_api_key', '' );
    try {
        $res = rest_do_request( $req );
    } finally {
        unset( $_SERVER['HTTP_AUTHORIZATION'] );
        if ( null === $before ) {
            delete_option( 'ai_editor_divi5_api_user_id' );
        } else {
            update_option( 'ai_editor_divi5_api_user_id', $before, false );
        }
        wp_set_current_user( $as );
    }
    $data = (array) $res->get_data();
    if ( isset( $data['error'] ) ) {
        return [ 'error' => (array) $data['error'], 'isError' => true, 'result' => null ];
    }
    $text = (string) ( $data['result']['content'][0]['text'] ?? '' );

    return [ 'error' => null, 'isError' => (bool) ( $data['result']['isError'] ?? false ), 'result' => json_decode( $text, true ), 'text' => $text ];
};
$addBatch = static function ( int $postId, mixed $batch ): int {
    $b = is_array( $batch ) ? (int) ( $batch['id'] ?? 0 ) : 0;
    if ( $postId > 0 && $b > 0 ) {
        add_post_meta( $postId, '_aied_cp_batch', $b );
    }

    return $b;
};
/** A rendered front-end page (logged-in loopback) of a draft post: [status, html]. */
$render = static function ( int $id ): array {
    $base   = rtrim( (string) ( getenv( 'AIED_LOOPBACK_BASE' ) ?: 'http://wordpress' ), '/' );
    $host   = (string) wp_parse_url( home_url(), PHP_URL_HOST ) . ( wp_parse_url( home_url(), PHP_URL_PORT ) ? ':' . wp_parse_url( home_url(), PHP_URL_PORT ) : '' );
    $cookie = LOGGED_IN_COOKIE . '=' . rawurlencode( wp_generate_auth_cookie( 1, time() + 600, 'logged_in' ) );
    $resp   = wp_remote_get( $base . '/?p=' . $id . '&preview=true', [ 'headers' => [ 'Host' => $host, 'Cookie' => $cookie ], 'timeout' => 60, 'redirection' => 0 ] );
    if ( is_wp_error( $resp ) ) {
        return [ 0, '' ];
    }

    return [ (int) wp_remote_retrieve_response_code( $resp ), (string) wp_remote_retrieve_body( $resp ) ];
};
$refusal = static function ( callable $fn ): string {
    try {
        $fn();
    } catch ( \InvalidArgumentException $e ) {
        return $e->getMessage();
    }

    return '';
};
$own = static function () use ( $wpdb, $run ): array {
    return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'post' AND post_title LIKE %s ORDER BY ID", $wpdb->esc_like( AIED_CP_TITLE . $run . ' ' ) . '%' ) ) ); // phpcs:ignore
};

$fixture = static fn ( bool $container ): string => (string) file_get_contents( '/fixtures/create-post/' . ( $container ? 'create-post-layout-container.txt' : 'create-post-layout.txt' ) );
$mkLayout = static function ( string $role, string $content ) use ( $title ): int {
    $id = wp_insert_post( wp_slash( [ 'post_type' => 'et_pb_layout', 'post_status' => 'publish', 'post_title' => $title( $role ), 'post_content' => $content ] ), true );

    return is_wp_error( $id ) ? 0 : (int) $id;
};

$registry = new ToolRegistry( Tools::all(), static fn (): bool => true );
$registry->register();
( new ProRest( $registry ) )->register();
$GLOBALS['wp_rest_server'] = null; // WP-CLI built the server before these hooks existed

wp_set_current_user( 1 );
$batchLog = Batches::log();
$tool     = new CreatePost( $batchLog );

$BODY = '<h2>Roth or traditional: which is better?</h2><p>Paying tax now or later is the whole question. A <strong>Roth</strong> account is taxed today; a <em>traditional</em> one is taxed when you take the money out, see <a href="https://example.com/rules">the rules</a>.</p><ul><li>Roth: tax-free growth</li><li>Traditional: a deduction today</li></ul><p>Zebra-unique-word closes the article.</p>';
$WORDS = [ 'Paying tax now or later is the whole question', 'Roth: tax-free growth', 'Traditional: a deduction today', 'Zebra-unique-word closes the article' ];

// ---- setup ------------------------------------------------------------------------------------------------------------------
$password = wp_generate_password( 20 );
$mkUser = static function ( string $k, string $role ) use ( $run, $password ): int {
    $id = wp_insert_user( [ 'user_login' => AIED_CP_USER . $run . '_' . $k, 'user_pass' => $password, 'user_email' => AIED_CP_USER . $run . '_' . $k . '@example.invalid', 'role' => $role ] );

    return is_wp_error( $id ) ? 0 : (int) $id;
};
$E = $mkUser( 'e', 'editor' );      // may write posts and use the Library
$S = $mkUser( 's', 'subscriber' );  // may not write posts
$W = $mkUser( 'w', 'editor' );      // an editor without unfiltered_html (kses runs on what it saves)
if ( $W > 0 ) {
    ( new WP_User( $W ) )->add_cap( 'unfiltered_html', false );
}
$check( $E > 0 && $S > 0 && $W > 0, 'setup: three throwaway users exist' );

$L1 = $mkLayout( 'layout-text', $fixture( false ) );
$L2 = $mkLayout( 'layout-container', $fixture( true ) );
$check( $L1 > 0 && $L2 > 0, 'setup: two Library layouts (a BODY text module, a BODY group) were saved as published Library items', [ $L1, $L2 ] );
$check( LayoutGate::check( $fixture( false ) )->isValid() && LayoutGate::check( $fixture( true ) )->isValid(), 'both fixture layouts pass the layout gate' );

$suggestionBefore = get_option( 'ai_editor_divi5_suggestion_mode', null );
$mainDone = false;

try {
    // 0. the tool is registered and the free plugin supports it
    $registered = $registry->get( CreatePost::NAME );
    $check( $registered instanceof CreatePost, 'create_post is registered with the add-on' );
    $check( null === \AiEditorDivi5\Pro\Posts\PostSupport::unsupported( 'create_post' ), 'the installed free plugin supports create_post (no "update the free plugin" refusal)' );

    // 1. layouts
    $l = $tool->run( [ 'action' => 'layouts', 'limit' => 50 ] );
    $mine = array_values( array_filter( $l['layouts'], static fn ( $x ) => in_array( $x['id'], [ $L1, $L2 ], true ) ) );
    usort( $mine, static fn ( $a, $b ) => $a['id'] <=> $b['id'] );
    $check( 2 === count( $mine ) && 'text' === $mine[0]['marker'] && 'container' === $mine[1]['marker'] && true === $mine[0]['divi5'] && false === $mine[0]['component'], '1. layouts lists both Library layouts with their BODY marker kind (text, container)', $mine );
    $check( false === strpos( (string) wp_json_encode( $l ), 'Disclaimer' ), '1. layouts never returns layout content' );

    // 2. a dry run creates nothing
    $before = $own();
    $dry = $tool->run( [ 'layout_id' => $L1, 'title' => $title( 'main' ), 'body' => $BODY, 'slug' => 'aied-createpost-main-' . $run, 'dry_run' => true ] );
    $check( true === $dry['dry_run'] && is_string( $dry['token'] ) && $before === $own(), '2. a dry run returns a token and creates nothing' );
    $rep = $dry['report'];
    $check( 1 === $rep['placed']['headings'] && 2 === $rep['placed']['paragraphs'] && 2 === $rep['placed']['list_items'] && 0 === $rep['placed']['images'], '2. the report counts what was placed (1 heading, 2 paragraphs, 2 list items)', $rep['placed'] );
    $check( true === $rep['words_kept'] && true === $rep['outside_unchanged'] && [ 'valid' => true ] === $rep['gate'], '2. the report proves words_kept, outside_unchanged and a valid layout' );
    $check( 2 === $rep['layout_static_text']['count'] && 0 === count( $rep['unplaced'] ), '2. the report lists the layout\'s leftover static text (author box, disclaimers) and no unplaced image', $rep['layout_static_text'] );

    // 3. a real run with the token
    $r = $tool->run( [ 'layout_id' => $L1, 'title' => $title( 'main' ), 'body' => $BODY, 'slug' => 'aied-createpost-main-' . $run, 'token' => $dry['token'] ] );
    $mainId = (int) ( $r['post']['id'] ?? 0 );
    $addBatch( $mainId, $r['batch'] ?? null );
    $post = $mainId > 0 ? get_post( $mainId ) : null;
    $check( true === ( $r['created'] ?? false ) && $post && 'post' === $post->post_type && 'draft' === $post->post_status, '3. one draft POST was created (type post, status draft)', [ $post ? $post->post_type : null, $post ? $post->post_status : null ] );
    $check( 'on' === get_post_meta( $mainId, '_et_pb_use_divi_5', true ) && 'on' === get_post_meta( $mainId, '_et_pb_use_builder', true ), '3. both Divi builder flags read back "on"' );
    $content = $stored( $mainId );
    $fx      = $fixture( false );
    $bs      = chr( 92 ); // the file stores a `<` as backslash + u003c (never typed in this script: the editor turns that escape into a `<`)
    $marker  = $bs . 'u003cp' . $bs . 'u003eBody placeholder' . $bs . 'u003c/p' . $bs . 'u003e';
    $at      = strpos( $fx, $marker );
    $pre     = false === $at ? '' : substr( $fx, 0, $at );
    $post2   = false === $at ? '' : substr( $fx, $at + strlen( $marker ) );
    $check( false !== $at && str_starts_with( $content, $pre ) && str_ends_with( $content, $post2 ) && strlen( $content ) > strlen( $pre ) + strlen( $post2 ), '3. the stored content is the layout\'s own bytes before and after the BODY value, with the article between them (independent splice)', strlen( $content ) );
    $check( LayoutGate::check( $content )->isValid(), '3. the stored post passes the layout gate' );
    $check( true === ( $r['batch']['undoable'] ?? false ) && 1 === ( $r['batch']['items'] ?? 0 ), '3. one undoable batch with one item was recorded', $r['batch'] ?? null );
    $check( false !== strpos( (string) ( $r['post']['edit_link'] ?? '' ), 'post=' . $mainId ), '3. the result carries the post\'s edit link' );

    // 4. REST and MCP give the same content
    $dr = $rest( 'create_post', [ 'layout_id' => $L1, 'title' => $title( 'rest' ), 'body' => $BODY, 'slug' => 'aied-createpost-rest-' . $run, 'dry_run' => true ] );
    $rr = $rest( 'create_post', [ 'layout_id' => $L1, 'title' => $title( 'rest' ), 'body' => $BODY, 'slug' => 'aied-createpost-rest-' . $run, 'token' => $dr['data']['token'] ?? '' ] );
    $restId = (int) ( $rr['data']['post']['id'] ?? 0 );
    $addBatch( $restId, $rr['data']['batch'] ?? null );
    $dm = $mcpTool( 'create_post', [ 'layout_id' => $L1, 'title' => $title( 'mcp' ), 'body' => $BODY, 'slug' => 'aied-createpost-mcp-' . $run, 'dry_run' => true ], 1 );
    $rm = $mcpTool( 'create_post', [ 'layout_id' => $L1, 'title' => $title( 'mcp' ), 'body' => $BODY, 'slug' => 'aied-createpost-mcp-' . $run, 'token' => $dm['result']['token'] ?? '' ], 1 );
    $mcpId = (int) ( $rm['result']['post']['id'] ?? 0 );
    $addBatch( $mcpId, $rm['result']['batch'] ?? null );
    $check( 200 === $dr['status'] && 200 === $rr['status'] && $restId > 0 && $mcpId > 0 && false === $dm['isError'] && false === $rm['isError'], '4. REST and MCP both dry-run and create a post', [ $dr['status'], $rr['status'], $dm['isError'], $rm['isError'] ] );
    $check( $stored( $restId ) === $content && $stored( $mcpId ) === $content, '4. the content REST and MCP saved equals the direct run\'s, byte for byte' );
    $check( ( $dr['data']['report'] ?? null ) === ( $dm['result']['report'] ?? 'x' ), '4. the dry-run report over REST equals the one over MCP' );

    // 5. the front end: Divi renders the saved post
    [ $code, $html ] = $render( $mainId );
    $check( 200 === $code && '' !== $html, '5. a logged-in front-end request of the draft answers 200', (string) $code );
    foreach ( $WORDS as $w ) {
        $check( 1 === $count( $html, htmlspecialchars( $w, ENT_NOQUOTES ) ) || 1 === $count( $html, $w ), '5. the rendered post shows "' . substr( $w, 0, 40 ) . '" exactly once', (string) max( $count( $html, $w ), $count( $html, htmlspecialchars( $w, ENT_NOQUOTES ) ) ) );
    }
    $check( 1 === $count( $html, 'Author box fixed text' ) && 1 === $count( $html, 'Disclaimer one.' ) && 1 === $count( $html, 'Disclaimer four.' ), '5. the author box and the disclaimers each show exactly once (the layout\'s fixed parts)' );
    $check( 0 === $count( $html, 'Body placeholder' ) && 0 === $count( $html, '<!-- wp:' ), '5. the BODY placeholder text is gone and no block comment leaks' );
    $check( $count( $html, htmlspecialchars( $title( 'main' ), ENT_NOQUOTES ) ) >= 2, '5. the title shows in the page title and in the dynamic post-title module', (string) $count( $html, htmlspecialchars( $title( 'main' ), ENT_NOQUOTES ) ) );
    $check( 1 === preg_match_all( '/<h1\b/', $html ), '5. one h1 on the page', (string) preg_match_all( '/<h1\b/', $html ) );
    $check( 0 === preg_match( '/(Fatal error|Warning:|Notice:|Deprecated:)[^<]{0,100}/', $html ), '5. no PHP error text on the page' );
    $info( 'body_class', preg_match( '/<body[^>]*class="([^"]*)"/', $html, $bc ) ? $bc[1] : null );
    $mainDone = true;

    // 6. a hostile body
    $hostile = '<p>Pay $variable(x)$ and {{aied:color:accent}} and [et_pb_section] and <!-- wp:divi/section --> &lt;b&gt;literal&lt;/b&gt; "quotes" <</p><script>alert(1)</script><p>Hostile-unique-word</p>';
    $dh = $tool->run( [ 'layout_id' => $L1, 'title' => $title( 'hostile' ), 'body' => $hostile, 'slug' => 'aied-createpost-hostile-' . $run, 'dry_run' => true ] );
    $rh = $tool->run( [ 'layout_id' => $L1, 'title' => $title( 'hostile' ), 'body' => $hostile, 'slug' => 'aied-createpost-hostile-' . $run, 'token' => $dh['token'] ] );
    $hostileId = (int) ( $rh['post']['id'] ?? 0 );
    $addBatch( $hostileId, $rh['batch'] ?? null );
    $hc = $stored( $hostileId );
    $check( $hostileId > 0 && LayoutGate::check( $hc )->isValid() && 3 === preg_match_all( '/<!-- wp:divi\/section /', $hc ) && false === strpos( $hc, '<script' ), '6. a hostile body is saved as words: the layout is still valid, still three sections, no script', [ preg_match_all( '/<!-- wp:divi\/section /', $hc ) ] );
    [ $c6, $h6 ] = $render( $hostileId );
    $h6 = html_entity_decode( $h6, ENT_QUOTES | ENT_HTML5 ); // what a reader sees: the stored `&#36;` is a `$` on screen
    $check( 200 === $c6 && 1 === $count( $h6, '$variable(x)$' ) && 1 === $count( $h6, '{{aied:color:accent}}' ) && 1 === $count( $h6, 'Hostile-unique-word' ), '6. Divi shows the lookalike text literally ($variable(x)$, a token, a marker word)', [ $count( $h6, '$variable(x)$' ), $count( $h6, '{{aied:color:accent}}' ) ] );
    $check( 0 === $count( $h6, 'alert(1)' ) && 0 === $count( $h6, '<!-- wp:' ), '6. the script never reaches the page and no block comment leaks' );
    $check( 1 === $count( $h6, '[et_pb_section]' ), '6. a Divi 4 shortcode in the article is shown as text, not run', (string) $count( $h6, '[et_pb_section]' ) );

    // 7. permissions
    wp_set_current_user( $S );
    $ref = $refusal( static fn () => $tool->run( [ 'action' => 'layouts' ] ) );
    $check( false !== strpos( $ref, 'permission' ), '7. a subscriber is refused by the tool and learns nothing', $ref );
    $rs = $rest( 'create_post', [ 'action' => 'layouts' ] );
    $check( 403 === $rs['status'], '7. over REST a subscriber gets 403', (string) $rs['status'] );
    wp_set_current_user( 1 );
    $beforeOwn = $own();
    wp_set_current_user( $E );
    $gone = $refusal( static fn () => $tool->run( [ 'layout_id' => 99999999, 'title' => $title( 'x' ), 'body' => '<p>x</p>', 'dry_run' => true ] ) );
    $hid  = wp_insert_post( wp_slash( [ 'post_type' => 'et_pb_layout', 'post_status' => 'draft', 'post_title' => $title( 'draft-layout' ), 'post_content' => $fixture( false ) ] ) );
    $draftRef = $refusal( static fn () => $tool->run( [ 'layout_id' => (int) $hid, 'title' => $title( 'x' ), 'body' => '<p>x</p>', 'dry_run' => true ] ) );
    $check( str_starts_with( $gone, 'NOT_FOUND' ) && $gone === $draftRef, '7. a missing id and a draft Library layout are refused in the same words', $gone . ' | ' . $draftRef );
    $check( $beforeOwn === $own(), '7. nothing was created by the refused calls' );
    wp_set_current_user( 1 );

    // 8. token reuse and a layout edited between dry run and create
    $d8 = $tool->run( [ 'layout_id' => $L1, 'title' => $title( 'reuse' ), 'body' => '<p>Reuse-unique-word</p>', 'slug' => 'aied-createpost-reuse-' . $run, 'dry_run' => true ] );
    $r8 = $tool->run( [ 'layout_id' => $L1, 'title' => $title( 'reuse' ), 'body' => '<p>Reuse-unique-word</p>', 'slug' => 'aied-createpost-reuse-' . $run, 'token' => $d8['token'] ] );
    $reuseId = (int) ( $r8['post']['id'] ?? 0 );
    $addBatch( $reuseId, $r8['batch'] ?? null );
    $again = $refusal( static fn () => $tool->run( [ 'layout_id' => $L1, 'title' => $title( 'reuse' ), 'body' => '<p>Reuse-unique-word</p>', 'slug' => 'aied-createpost-reuse2-' . $run, 'token' => $d8['token'] ] ) );
    $same = $refusal( static fn () => $tool->run( [ 'layout_id' => $L1, 'title' => $title( 'reuse' ), 'body' => '<p>Reuse-unique-word</p>', 'slug' => 'aied-createpost-reuse-' . $run, 'token' => $d8['token'] ] ) );
    $check( '' !== $again && '' !== $same && 1 === count( array_filter( $own(), static fn ( $i ) => $i === $reuseId ) ), '8. a spent token is refused (same arguments and changed ones)', [ $again, $same ] );
    $d8b = $tool->run( [ 'layout_id' => $L1, 'title' => $title( 'late' ), 'body' => '<p>Late-unique-word</p>', 'slug' => 'aied-createpost-late-' . $run, 'dry_run' => true ] );
    $origLayout = (string) get_post( $L1 )->post_content;
    wp_update_post( wp_slash( [ 'ID' => $L1, 'post_content' => $origLayout . '<!-- wp:divi/text {"content":{"innerContent":{"desktop":{"value":"<p>Added after the dry run</p>"}}}} /-->' ] ) );
    $late = $refusal( static fn () => $tool->run( [ 'layout_id' => $L1, 'title' => $title( 'late' ), 'body' => '<p>Late-unique-word</p>', 'slug' => 'aied-createpost-late-' . $run, 'token' => $d8b['token'] ] ) );
    wp_update_post( wp_slash( [ 'ID' => $L1, 'post_content' => $origLayout ] ) );
    $check( false !== strpos( $late, 'layout changed since your dry run' ) && [] === get_posts( [ 'post_type' => 'post', 'name' => 'aied-createpost-late-' . $run, 'post_status' => 'any', 'fields' => 'ids' ] ), '8. a layout edited between the dry run and the create is refused and nothing is made', $late );
    $check( $stored( $L1 ) === $origLayout, '8. the Library layout is back to its original bytes' );

    // 9. undo
    $batchId = (int) ( $r['batch']['id'] ?? 0 );
    $undo    = Batches::undo();
    $u       = $batchId > 0 ? $undo->undo( $batchId ) : [];
    if ( isset( $u['undo_batch']['id'] ) ) {
        add_post_meta( $mainId, '_aied_cp_batch', (int) $u['undo_batch']['id'] );
    }
    $check( true === ( $u['fully_undone'] ?? false ) && 'trash' === $status( $mainId ), '9. undo_batch trashes the draft post', [ $u['fully_undone'] ?? null, $status( $mainId ) ] );
    $uu = isset( $u['undo_batch']['id'] ) ? $undo->undo( (int) $u['undo_batch']['id'] ) : [];
    if ( isset( $uu['undo_batch']['id'] ) ) {
        add_post_meta( $mainId, '_aied_cp_batch', (int) $uu['undo_batch']['id'] );
    }
    $check( 'draft' === $status( $mainId ) && $stored( $mainId ) === $content, '9. undoing the undo brings the draft back with the same bytes' );
    $restBatch = (int) ( $rr['data']['batch']['id'] ?? 0 );
    wp_update_post( wp_slash( [ 'ID' => $restId, 'post_content' => $stored( $restId ) . '<!-- wp:divi/text {"content":{"innerContent":{"desktop":{"value":"<p>Edited by hand</p>"}}}} /-->' ] ) );
    $ue = $restBatch > 0 ? $undo->undo( $restBatch ) : [];
    if ( isset( $ue['undo_batch']['id'] ) ) {
        add_post_meta( $restId, '_aied_cp_batch', (int) $ue['undo_batch']['id'] );
    }
    $check( 'draft' === $status( $restId ) && false === ( $ue['fully_undone'] ?? true ), '9. a post edited since it was created is left alone and reported, not trashed', [ $status( $restId ), $ue['fully_undone'] ?? null ] );

    // 10. the container layout end to end
    $d10 = $tool->run( [ 'layout_id' => $L2, 'title' => $title( 'container' ), 'body' => $BODY . '<img src="https://elsewhere.invalid/x.jpg" alt="An image elsewhere">', 'slug' => 'aied-createpost-container-' . $run, 'dry_run' => true ] );
    $r10 = $tool->run( [ 'layout_id' => $L2, 'title' => $title( 'container' ), 'body' => $BODY . '<img src="https://elsewhere.invalid/x.jpg" alt="An image elsewhere">', 'slug' => 'aied-createpost-container-' . $run, 'token' => $d10['token'] ] );
    $contId = (int) ( $r10['post']['id'] ?? 0 );
    $addBatch( $contId, $r10['batch'] ?? null );
    $check( $contId > 0 && 'draft' === $status( $contId ) && LayoutGate::check( $stored( $contId ) )->isValid(), '10. the container (BODY group) layout creates a valid draft post' );
    $check( 1 === count( $d10['report']['unplaced'] ) && 'not_in_media_library' === $d10['report']['unplaced'][0]['reason'], '10. an image that is not in the Media Library is listed as unplaced (it becomes a placeholder)', $d10['report']['unplaced'] );
    $strict = $refusal( static fn () => $tool->run( [ 'layout_id' => $L2, 'title' => $title( 'strict' ), 'body' => '<p>x</p><img src="https://elsewhere.invalid/x.jpg" alt="y">', 'require_images' => true, 'dry_run' => true ] ) );
    $check( false !== strpos( $strict, 'require_images' ), '10. require_images refuses instead of using a placeholder', $strict );
    [ $c10, $h10 ] = $render( $contId );
    $check( 200 === $c10 && 1 === $count( $h10, 'Zebra-unique-word closes the article' ) && 1 === $count( $h10, 'Disclaimer four.' ) && 1 === $count( $h10, 'Author box fixed text' ), '10. the container post renders each client word and each fixed part once', (string) $c10 );

    // 11. the Theme Builder post template
    $tb = (array) get_posts( [ 'post_type' => 'et_template', 'post_status' => 'any', 'numberposts' => -1 ] );
    $hasPostTemplate = false;
    foreach ( $tb as $t ) {
        $uses = (array) get_post_meta( $t->ID, '_et_use_on', false );
        foreach ( $uses as $u2 ) {
            if ( false !== strpos( (string) $u2, 'post_type:post:all' ) ) {
                $hasPostTemplate = true;
            }
        }
    }
    $check( $hasPostTemplate, '11. the dev site has a Theme Builder template for all Posts, so check 5 rendered through it' );
    $check( false !== strpos( (string) ( $bc[1] ?? '' ), 'et-tb-has-template' ), '11. the page was drawn through that template (body class et-tb-has-template) and each word still shows once', (string) ( $bc[1] ?? '' ) );

    // 12. Suggestion mode on still creates the draft
    SuggestionMode::set( true );
    try {
        $d12 = $tool->run( [ 'layout_id' => $L1, 'title' => $title( 'suggest' ), 'body' => '<p>Suggest-unique-word</p>', 'slug' => 'aied-createpost-suggest-' . $run, 'dry_run' => true ] );
        $r12 = $tool->run( [ 'layout_id' => $L1, 'title' => $title( 'suggest' ), 'body' => '<p>Suggest-unique-word</p>', 'slug' => 'aied-createpost-suggest-' . $run, 'token' => $d12['token'] ] );
    } finally {
        SuggestionMode::set( null === $suggestionBefore ? false : (bool) $suggestionBefore );
        if ( null === $suggestionBefore ) {
            delete_option( 'ai_editor_divi5_suggestion_mode' );
        }
    }
    $sugId = (int) ( $r12['post']['id'] ?? 0 );
    $addBatch( $sugId, $r12['batch'] ?? null );
    $check( $sugId > 0 && 'draft' === $status( $sugId ) && ! isset( $r12['proposed'] ), '12. with Suggestion mode on the draft is still created (a new draft is not a held change)' );

    // 13. kses: an editor without unfiltered_html
    wp_set_current_user( $W );
    $d13 = $refusal( static function () use ( $tool, $L1, $title, $run, &$d13tok, $BODY ) {
        $d = $tool->run( [ 'layout_id' => $L1, 'title' => $title( 'kses' ), 'body' => $BODY, 'slug' => 'aied-createpost-kses-' . $run, 'dry_run' => true ] );
        $d13tok = $d['token'];
    } );
    if ( '' === $d13 ) {
        $e13 = $refusal( static function () use ( $tool, $L1, $title, $run, &$d13tok, $BODY, &$r13 ) {
            $r13 = $tool->run( [ 'layout_id' => $L1, 'title' => $title( 'kses' ), 'body' => $BODY, 'slug' => 'aied-createpost-kses-' . $run, 'token' => $d13tok ] );
        } );
        $ksesId = (int) ( $r13['post']['id'] ?? 0 );
        $addBatch( $ksesId, $r13['batch'] ?? null );
        $check( ( $ksesId > 0 && $stored( $ksesId ) === $content ) || ( 0 === $ksesId && false !== strpos( $e13, 'WordPress changed the layout' ) ), '13. an editor without unfiltered_html either gets exactly the same bytes or an honest refusal (never filtered HTML saved)', $ksesId > 0 ? 'created, identical' : $e13 );
        $info( 'kses_outcome', $ksesId > 0 ? 'created_identical' : 'refused: ' . substr( $e13, 0, 120 ) );
    } else {
        $check( false !== strpos( $d13, 'permission' ), '13. that editor is refused for lack of the Library permission (so kses cannot be tested with this role)', $d13 );
        $info( 'kses_outcome', 'refused at dry run: ' . substr( $d13, 0, 120 ) );
    }
    wp_set_current_user( 1 );

    $info( 'ids', [ 'main' => $mainId, 'hostile' => $hostileId, 'container' => $contId ] );
} catch ( \Throwable $e ) {
    $check( false, 'the run ended with an exception: ' . get_class( $e ) . ': ' . $e->getMessage(), $e->getFile() . ':' . $e->getLine() );
}
$check( $mainDone, 'the run reached the render checks' );

exit( [] === $failures ? 0 : 1 );
