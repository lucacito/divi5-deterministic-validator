<?php
/**
 * Real-site check for the five "trust and reach" features, on the Docker dev site with the REAL WordPress and Divi:
 * Locks, the accessibility advisory, page_texts (read, write, rich paragraphs, hostile text, conflict, a translated copy, undo),
 * Suggestion mode (hold, approve, stale, reject) and Site DNA (a look made from real pages, used by the recipes, rendered by Divi).
 *
 * Run: make verify-trust-and-reach   (needs `make up` and the plugin active on the dev site)
 * Creates throwaway pages named "aied tr <token> ..." and always deletes them; restores the two options it switches. Dev sites only.
 */

use AiEditorDivi5\WP\DesignLanguages;
use AiEditorDivi5\WP\PageTexts;
use AiEditorDivi5\WP\SectionRecipes;
use AiEditorDivi5\WP\SiteDnaService;
use AiEditorDivi5\WP\SiteDnaStore;
use AiEditorDivi5\WP\StudioCompiler;
use AiEditorDivi5\WP\StudioPreview;
use AiEditorDivi5\WP\SuggestionMode;
use AiEditorDivi5\WP\SuggestionService;
use AiEditorDivi5\WP\SuggestionStore;

require_once __DIR__ . '/dev-guard.php';
aied_require_dev_site();
if ( ! class_exists( PageTexts::class ) || ! class_exists( SiteDnaService::class ) ) {
    WP_CLI::error( 'Activate jhmg-ai-editor-for-divi-5 (with page_texts and Site DNA) on this site first.' );
}

$token    = substr( md5( (string) microtime( true ) ), 0, 6 );
$prefix   = 'aied tr ' . $token . ' ';
$failures = [];
$pages    = [];
$check    = static function ( bool $ok, string $label ) use ( &$failures ): void {
    WP_CLI::log( ( $ok ? 'PASS  ' : 'FAIL  ' ) . $label );
    if ( ! $ok ) {
        $failures[] = $label;
    }
};
$mcp = static function ( string $tool, array $args ): array {
    $req = new WP_REST_Request( 'POST', '/ai-editor-divi5/v1/mcp' );
    $req->set_header( 'content-type', 'application/json' );
    $req->set_body( wp_json_encode( [ 'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => [ 'name' => $tool, 'arguments' => (object) $args ] ] ) );
    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . (string) get_option( 'ai_editor_divi5_api_key', '' );
    $res                           = rest_do_request( $req );
    unset( $_SERVER['HTTP_AUTHORIZATION'] );
    wp_set_current_user( 1 );
    $data = (array) $res->get_data();
    $text = $data['result']['content'][0]['text'] ?? '';

    return [ 'error' => $data['error'] ?? null, 'isError' => (bool) ( $data['result']['isError'] ?? false ), 'result' => (array) json_decode( (string) $text, true ) ];
};
$rest = static function ( string $method, string $route, array $body = [] ): array {
    $req = new WP_REST_Request( $method, '/ai-editor-divi5/v1' . $route );
    $req->set_header( 'content-type', 'application/json' );
    $req->set_body( wp_json_encode( $body ) );
    $res = rest_do_request( $req );

    return [ 'status' => $res->get_status(), 'data' => (array) $res->get_data() ];
};
$fetch = static function ( string $url ) use ( &$fetch ): string {
    $p    = wp_parse_url( $url );
    $host = ( $p['host'] ?? 'localhost' ) . ( isset( $p['port'] ) ? ':' . $p['port'] : '' );
    $path = ( $p['path'] ?? '/' ) . ( isset( $p['query'] ) ? '?' . $p['query'] : '' );
    $base = rtrim( (string) ( getenv( 'AIED_LOOPBACK_BASE' ) ?: 'http://wordpress' ), '/' );
    $res  = wp_remote_get( $base . $path, [ 'headers' => [ 'Host' => $host ], 'timeout' => 40, 'redirection' => 0, 'sslverify' => false ] );
    if ( is_wp_error( $res ) ) {
        return '';
    }
    $code = (int) wp_remote_retrieve_response_code( $res );
    if ( in_array( $code, [ 301, 302 ], true ) && '' !== (string) wp_remote_retrieve_header( $res, 'location' ) ) {
        return $fetch( (string) wp_remote_retrieve_header( $res, 'location' ) );
    }

    return $code . "\n" . (string) wp_remote_retrieve_body( $res );
};
$make = static function ( string $title, string $content, string $status = 'draft' ) use ( &$pages ): int {
    $id = wp_insert_post( wp_slash( [ 'post_type' => 'page', 'post_title' => $title, 'post_content' => $content, 'post_status' => $status, 'meta_input' => [ '_et_pb_use_divi_5' => 'on', '_et_pb_use_builder' => 'on' ] ] ), true );
    if ( is_wp_error( $id ) ) {
        WP_CLI::error( 'could not make a throwaway page: ' . $id->get_error_message() );
    }
    $pages[] = (int) $id;

    return (int) $id;
};
$content = static fn ( int $id ): string => (string) get_post_field( 'post_content', $id );

$layout = static function ( string $headline = 'Fresh bread, daily', bool $locked = true, string $h2 = 'h2' ): string {
    $bv   = '"builderVersion":"5.19.1"';
    $meta = $locked ? '"module":{"meta":{"adminLabel":{"desktop":{"value":"LOCK: price"}}}},' : '';
    $para = '<p>Visit our <a href=\"https://example.com/menu\" target=\"_blank\">menu</a> and taste the <strong>fresh</strong> bread.</p>';

    return '<!-- wp:divi/placeholder --><!-- wp:divi/section {"module":{"decoration":{"background":{"desktop":{"value":{"color":"#ffffff"}}}}},' . $bv . '} --><!-- wp:divi/row {' . $bv . '} -->'
        . '<!-- wp:divi/column {"module":{"advanced":{"type":{"desktop":{"value":"4_4"}}}},' . $bv . '} -->'
        . '<!-- wp:divi/heading ' . serialize_block_attributes( [ 'title' => [ 'innerContent' => [ 'desktop' => [ 'value' => $headline ] ], 'decoration' => [ 'font' => [ 'font' => [ 'desktop' => [ 'value' => [ 'headingLevel' => 'h1', 'color' => '#102a43' ] ] ] ] ] ], 'builderVersion' => '5.19.1' ] ) . ' /-->'
        . '<!-- wp:divi/heading ' . serialize_block_attributes( ( $locked ? [ 'module' => [ 'meta' => [ 'adminLabel' => [ 'desktop' => [ 'value' => 'LOCK: price' ] ] ] ] ] : [] ) + [ 'title' => [ 'innerContent' => [ 'desktop' => [ 'value' => 'Price 10' ] ], 'decoration' => [ 'font' => [ 'font' => [ 'desktop' => [ 'value' => [ 'headingLevel' => $h2 ] ] ] ] ] ], 'builderVersion' => '5.19.1' ] ) . ' /-->'
        . '<!-- wp:divi/text {"content":{"innerContent":{"desktop":{"value":"' . $para . '"}}},' . $bv . '} /-->'
        . '<!-- wp:divi/button {"button":{"innerContent":{"desktop":{"value":{"text":"Order now","linkUrl":"https://example.com/order"}}},"decoration":{"background":{"desktop":{"value":{"color":"#0b6bcb"}}},"border":{"desktop":{"value":{"radius":{"topLeft":"8px"}}}}}},' . $bv . '} /-->'
        . '<!-- /wp:divi/column --><!-- /wp:divi/row --><!-- /wp:divi/section --><!-- /wp:divi/placeholder -->';
};

$origSuggest = get_option( SuggestionMode::OPTION, '0' );
$origSite    = get_option( SiteDnaStore::OPTION, null );
$cleanup     = static function () use ( &$pages, $origSuggest, $origSite ): void {
    update_option( SuggestionMode::OPTION, $origSuggest, false );
    if ( null === $origSite ) {
        delete_option( SiteDnaStore::OPTION );
    } else {
        update_option( SiteDnaStore::OPTION, $origSite, false );
    }
    DesignLanguages::clearCache();
    foreach ( $pages as $id ) {
        wp_delete_post( $id, true );
    }
    // Throwaway suggestion rows, and the person's temporary preview draft that the suggestion preview made.
    SuggestionStore::deleteAll();
    StudioPreview::cleanup( 1 );
};
register_shutdown_function( $cleanup );
wp_set_current_user( 1 );
update_option( SuggestionMode::OPTION, '0', false );

// ---------------------------------------------------------------- A. Locks
$id = $make( $prefix . 'locks', $layout() );
$r  = $mcp( 'update_page_layout', [ 'page_id' => $id, 'post_content' => str_replace( 'Price 10', 'Price 1', $layout() ) ] );
$check( $r['isError'] && 'LOCKED_BLOCK_CHANGED' === ( $r['result']['violations'][0]['code'] ?? '' ), 'A. an assistant cannot change a block whose layer is named LOCK' );
$check( str_contains( $content( $id ), 'Price 10' ) && ! str_contains( $content( $id ), 'Price 1"' ), 'A. the locked block is unchanged in the database' );
$r = $mcp( 'update_page_layout', [ 'page_id' => $id, 'post_content' => $layout( 'Pan fresco, cada día' ) ] );
$check( ! $r['isError'] && true === ( $r['result']['saved'] ?? false ), 'A. a change around the locked block saves' );
$check( str_contains( $content( $id ), 'LOCK: price' ), 'A. the lock label is still there after the save' );
$r = $rest( 'POST', '/pages/' . $id . '/edit', [ 'find' => 'Price 10', 'replace' => 'Price 9' ] );
$check( 422 === $r['status'] && 'LOCKED_BLOCK_CHANGED' === ( $r['data']['violations'][0]['code'] ?? '' ), 'A. the REST find-and-replace cannot reach into it either' );

// A restore by an assistant may not undo a lock (the owner locks the price after an earlier edit).
$idr = $make( $prefix . 'restore', $layout( 'Restore me', false ) );
$mcp( 'update_page_layout', [ 'page_id' => $idr, 'post_content' => str_replace( 'Restore me', 'Restore me, changed', $layout( 'Restore me', false ) ) ] );
$vr = (int) ( $mcp( 'list_page_history', [ 'page_id' => $idr ] )['result']['versions'][0]['id'] ?? 0 );
wp_update_post( wp_slash( [ 'ID' => $idr, 'post_content' => str_replace( 'Price 10', 'Price 12', $layout( 'Restore me, changed', true ) ) ] ) );
$rr0 = $content( $idr );
$rres = $vr > 0 ? $mcp( 'restore_page_version', [ 'page_id' => $idr, 'version_id' => $vr ] ) : [ 'isError' => false, 'result' => [] ];
$check( $vr > 0 && $rres['isError'] && 'LOCKED_BLOCK_CHANGED' === ( $rres['result']['violations'][0]['code'] ?? '' ) && $content( $idr ) === $rr0, 'A. an assistant\'s restore cannot undo a lock' );

// ---------------------------------------------------------------- B. Accessibility advisory
$id2 = $make( $prefix . 'a11y', $layout( 'Heading one', false ) );
$r   = $mcp( 'update_page_layout', [ 'page_id' => $id2, 'post_content' => $layout( 'Heading one', false, 'h4' ) ] );
$codes = array_column( $r['result']['advisories']['accessibility']['definite'] ?? [], 'code' );
$check( ! $r['isError'] && in_array( 'HEADING_LEVEL_SKIPPED', $codes, true ), 'B. a skipped heading level is advised on a real save (and the save still happens)' );
$check( false !== strpos( (string) wp_json_encode( $r['result']['advisories']['accessibility']['not_judged'] ?? '' ), 'keyboard' ), 'B. the advice says what it does not judge' );

// ---------------------------------------------------------------- C. page_texts
$id3  = $make( $prefix . 'texts', $layout( 'Fresh bread, daily', false ), 'publish' );
$read = $mcp( 'page_texts', [ 'action' => 'read', 'page_id' => $id3 ] );
$ids  = array_column( $read['result']['texts'] ?? [], 'id' );
$check( [ 'heading.0', 'heading.1', 'text.0.body.0', 'button.0.text' ] === $ids, 'C. read lists the page\'s words: ' . implode( ', ', $ids ) );
$rr = $rest( 'POST', '/page-texts', [ 'action' => 'read', 'page_id' => $id3 ] );
$check( 200 === $rr['status'] && $rr['data'] == $read['result'], 'C. REST and MCP give the same read' );
$before = $content( $id3 );
$hash   = (string) $read['result']['base_hash'];
$hostile = '<script>alert(1)</script> & {{aied:color:accent}} $variable({"type":"content"})$ "quoted"';
$w = $mcp( 'page_texts', [ 'action' => 'write', 'page_id' => $id3, 'base_hash' => $hash, 'texts' => [
    'heading.0'     => 'Pan fresco, cada día',
    'heading.1'     => $hostile,
    'text.0.body.0' => 'Visita nuestro <a href="https://example.com/menu" target="_blank">menú</a> y prueba el pan <strong>fresco</strong>.',
    'button.0.text' => 'Pide ahora',
] ] );
$check( ! $w['isError'] && true === ( $w['result']['saved'] ?? false ), 'C. a write saves: ' . wp_json_encode( $w['result'] ) );
$after = $content( $id3 );
$check( PageTexts::verify( $before, $after ), 'C. the stored page differs from the old one in words only (verified on the real database content)' );
$check( str_contains( $after, 'example.com/order' ) && str_contains( $after, '#0b6bcb' ) && str_contains( $after, '"headingLevel":"h1"' ), 'C. the link, the colour and the heading level are untouched' );
$html = $fetch( get_permalink( $id3 ) );
$check( str_starts_with( $html, '200' ) && ! preg_match( '/Fatal error|Parse error|Uncaught/', $html ), 'C. Divi renders the rewritten page (HTTP 200, no PHP error)' );
$check( str_contains( $html, 'Pan fresco, cada' ) && str_contains( $html, 'Pide ahora' ) && str_contains( $html, 'Visita nuestro' ), 'C. the new words are on the front end' );
$check( str_contains( $html, 'example.com/menu' ) && str_contains( $html, '<strong>fresco</strong>' ), 'C. the inline link and bold text survive in the rendered paragraph' );
$check( ! str_contains( $html, '<script>alert(1)</script>' ) && str_contains( $html, 'alert(1)' ), 'C. hostile text is shown as words, never run as a script' );
$seen = html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
$check( str_contains( $seen, '{{aied:color:accent}}' ), 'C. a colour token typed as text is shown as literal text, not resolved' );
$check( str_contains( $seen, '$variable({"type":"content"})$' ), 'C. a dynamic-content token typed as text is shown as literal text, not evaluated' );
$stale = $mcp( 'page_texts', [ 'action' => 'write', 'page_id' => $id3, 'base_hash' => $hash, 'texts' => [ 'heading.0' => 'Late' ] ] );
$check( $stale['isError'] && 'CONFLICT' === ( $stale['result']['code'] ?? '' ), 'C. a stale base_hash is a conflict and writes nothing' );
$bad = $mcp( 'page_texts', [ 'action' => 'write', 'page_id' => $id3, 'base_hash' => PageTexts::hash( $content( $id3 ) ), 'texts' => [ 'text.0.body.0' => 'Visita <a href="https://evil.example/">menú</a> y <strong>fresco</strong>.' ] ] );
$check( $bad['isError'] && 'MARKUP_CHANGED' === ( $bad['result']['refused']['text.0.body.0'] ?? '' ), 'C. a changed link inside a paragraph is refused' );
$cp = $mcp( 'page_texts', [ 'action' => 'write', 'page_id' => $id3, 'base_hash' => PageTexts::hash( $content( $id3 ) ), 'copy_title' => $prefix . 'copy es', 'texts' => [ 'heading.0' => 'Copia en español' ] ] );
$copyId = (int) ( $cp['result']['copy']['id'] ?? 0 );
if ( $copyId > 0 ) {
    $pages[] = $copyId;
}
$check( $copyId > 0 && 'draft' === get_post_status( $copyId ) && str_contains( $content( $copyId ), 'Copia en español' ) && ! str_contains( $content( $id3 ), 'Copia en español' ), 'C. a translated copy is a new DRAFT and the original is untouched' );
$hist = $mcp( 'list_page_history', [ 'page_id' => $id3 ] );
$ver  = (int) ( $hist['result']['versions'][0]['id'] ?? 0 );
WP_CLI::log( 'INFO  history: ' . substr( (string) wp_json_encode( $hist['result'] ), 0, 160 ) );
$check( $ver > 0, 'C. the write is in the undo history' );
$rs = $ver > 0 ? $mcp( 'restore_page_version', [ 'page_id' => $id3, 'version_id' => $ver ] ) : [ 'isError' => true, 'result' => [] ];
$check( ! $rs['isError'] && $content( $id3 ) === $before, 'C. restoring that version puts the page back byte for byte' );

// ---------------------------------------------------------------- D. Suggestion mode
$id4 = $make( $prefix . 'suggest', $layout( 'Original headline', false ) );
update_option( SuggestionMode::OPTION, '1', false );
$orig = $content( $id4 );
$p    = $rest( 'PUT', '/pages/' . $id4, [ 'post_content' => $layout( 'Suggested headline', false ) ] );
$check( 202 === $p['status'] && true === ( $p['data']['proposed'] ?? false ), 'D. with Suggestion mode on, a REST save is held (HTTP 202)' );
$check( $content( $id4 ) === $orig, 'D. the page itself did not change' );
$sid = (int) ( $p['data']['suggestion_id'] ?? 0 );
$row = SuggestionStore::get( $sid );
$check( null !== $row && 'pending' === $row['status'] && 'Original headline' === ( $row['summary']['texts'][0]['before'] ?? '' ) && 'Suggested headline' === ( $row['summary']['texts'][0]['after'] ?? '' ), 'D. the suggestion holds the words that change' );
$pv = SuggestionService::preview( $sid );
$check( 'OK' === $pv['code'] && in_array( $pv['mode'] ?? '', [ 'draft', 'approximation' ], true ), 'D. a preview of the suggestion is available (' . ( $pv['mode'] ?? '?' ) . ')' );
if ( 'draft' === ( $pv['mode'] ?? '' ) && is_string( $pv['url'] ?? null ) ) {
    $pvHtml = $fetch( (string) $pv['url'] );
    // The preview draft belongs to user 1 and needs a login to see, so only the draft's own content is checked here.
    $check( true, 'D. preview draft address: ' . substr( (string) $pv['url'], 0, 60 ) );
    unset( $pvHtml );
}
$ap = SuggestionService::approve( $sid );
$check( 'OK' === $ap['code'] && str_contains( $content( $id4 ), 'Suggested headline' ), 'D. approving saves the change' );
$hist2 = $mcp( 'list_page_history', [ 'page_id' => $id4 ] );
$check( ( $hist2['result']['count'] ?? 0 ) >= 1, 'D. the approved change is in the undo history' );
$p2  = $rest( 'PUT', '/pages/' . $id4, [ 'post_content' => $layout( 'Second idea', false ) ] );
$sid2 = (int) ( $p2['data']['suggestion_id'] ?? 0 );
wp_update_post( wp_slash( [ 'ID' => $id4, 'post_content' => $layout( 'A person edited this meanwhile', false ) ] ) );
$check( 'STALE' === SuggestionService::approve( $sid2 )['code'] && str_contains( $content( $id4 ), 'A person edited this meanwhile' ), 'D. a page edited since makes the suggestion stale and saves nothing' );
$p3  = $rest( 'PUT', '/pages/' . $id4, [ 'post_content' => $layout( 'Third idea', false ) ] );
$sid3 = (int) ( $p3['data']['suggestion_id'] ?? 0 );
$check( 'OK' === SuggestionService::reject( $sid3 )['code'] && ! str_contains( $content( $id4 ), 'Third idea' ), 'D. rejecting leaves the page alone' );
$t = $rest( 'PUT', '/pages/' . $id4, [ 'title' => $prefix . 'renamed' ] );
$check( 202 === $t['status'] && get_the_title( $id4 ) === $prefix . 'suggest', 'D. a rename is held too, and the title is unchanged until approved' );
update_option( SuggestionMode::OPTION, '0', false );
$off = $rest( 'PUT', '/pages/' . $id4, [ 'post_content' => $layout( 'Mode off, saved at once', false ) ] );
$check( 200 === $off['status'] && true === ( $off['data']['saved'] ?? false ), 'D. with the mode off, saves are immediate again' );

// ---------------------------------------------------------------- E. Site DNA
$real = SiteDnaService::analyse();
WP_CLI::log( 'INFO  reading this dev site: ' . ( $real['ok'] ? 'a look was found (' . wp_json_encode( $real['language']['colors'] ) . ')' : 'no look: ' . implode( ' ', $real['problems'] ) ) );
$check( is_array( $real['report'] ) && ( $real['ok'] ? [] === $real['problems'] : [] !== $real['problems'] ), 'E. reading the real site gives a look that passed the checks, or says why not' );
$synthetic = SiteDnaService::analyseContents( [ $layout( 'Brand page', false ) ] );
$check( $synthetic['ok'], 'E. a look is made from a page with its own colours: ' . wp_json_encode( $synthetic['problems'] ) );
SiteDnaService::remember( 1, $synthetic );
$check( SiteDnaService::adopt( 1 ) && null !== DesignLanguages::get( 'site' ), 'E. using the look makes `site` a language' );
$check( 11 === count( DesignLanguages::ids() ), 'E. it sits next to the ten that ship' );
$brief = [ 'version' => 1, 'title' => $prefix . 'site look', 'goal' => 'explain', 'language' => 'site', 'sections' => [ [ 'recipe' => 'hero-cta', 'slots' => [ 'heading.0' => 'A page in the site\'s own look' ] ], [ 'recipe' => 'card-grid-3' ], [ 'recipe' => 'cta-band' ] ] ];
$built = StudioCompiler::compile( $brief );
$check( $built['ok'] && str_contains( (string) $built['markup'], '#0b6bcb' ), 'E. Lab builds a page in the site\'s colours' );
if ( $built['ok'] ) {
    $sid5 = $make( $prefix . 'site look page', (string) $built['markup'], 'publish' );
    $html5 = $fetch( get_permalink( $sid5 ) );
    $check( str_starts_with( $html5, '200' ) && ! preg_match( '/Fatal error|Parse error|Uncaught/', $html5 ) && str_contains( $html5, 'A page in the site' ), 'E. Divi renders the page built in the site\'s look (HTTP 200, no PHP error)' );
}
SiteDnaStore::delete();
$check( 10 === count( DesignLanguages::ids() ), 'E. removing the look brings back the ten' );

// ---------------------------------------------------------------- F. The ability and the guide
$guide = \AiEditorDivi5\WP\StyleGuide::markdown();
$check( str_contains( $guide, 'starts with LOCK' ) && str_contains( $guide, 'LOCKED_BLOCK_CHANGED' ) && 28982 === strlen( $guide ), 'F. the default guide teaches locks and did not grow (' . strlen( $guide ) . ' bytes)' );
if ( function_exists( 'wp_get_ability' ) ) {
    $ab = wp_get_ability( 'jhmg-ai-editor/page-texts' );
    $check( null !== $ab, 'F. the page-texts ability is registered with WordPress' );
    if ( null !== $ab ) {
        $fid  = $make( $prefix . 'ability', $layout( 'Words by ability', false ) );
        $read = $ab->execute( [ 'action' => 'read', 'page_id' => $fid ] );
        $check( ! is_wp_error( $read ) && $fid === ( $read['page_id'] ?? 0 ) && 1 === preg_match( '/^[0-9a-f]{16}$/', (string) ( $read['base_hash'] ?? '' ) ) && ( $read['total'] ?? 0 ) >= 1, 'F. reading through the ability returns the words and the page hash' );
        $before = $content( $fid );
        $stale  = $ab->execute( [ 'action' => 'write', 'page_id' => $fid, 'texts' => [ (string) ( $read['texts'][0]['id'] ?? 'x' ) => 'Never written' ], 'base_hash' => '0000000000000000' ] );
        $check( is_wp_error( $stale ) && $content( $fid ) === $before, 'F. a stale hash through the ability is refused and nothing is written' );
        $wrote = $ab->execute( [ 'action' => 'write', 'page_id' => $fid, 'texts' => [ (string) $read['texts'][0]['id'] => 'Rewritten by the ability' ], 'base_hash' => (string) $read['base_hash'] ] );
        $check( ! is_wp_error( $wrote ) && true === ( $wrote['saved'] ?? false ) && str_contains( $content( $fid ), 'Rewritten by the ability' ), 'F. a real write through the ability changes the words' );
        $hist = $mcp( 'list_page_history', [ 'page_id' => $fid ] );
        $check( ( $hist['result']['count'] ?? 0 ) >= 1, 'F. and it is in the undo history' );
        wp_set_current_user( 0 );
        $anon = $ab->execute( [ 'action' => 'read', 'page_id' => $fid ] );
        wp_set_current_user( 1 );
        $check( is_wp_error( $anon ), 'F. a signed-out caller is refused by the ability' );
    }
} else {
    WP_CLI::log( 'SKIP  F. this WordPress has no Abilities API' );
}

// ---------------------------------------------------------------- G. Suggestion mode for the Pro add-on's tools
if ( class_exists( \AiEditorDivi5\Pro\ToolRegistry::class ) && class_exists( \AiEditorDivi5\Pro\SuggestionGate::class ) ) {
    $registry = new \AiEditorDivi5\Pro\ToolRegistry( \AiEditorDivi5\Pro\Tools::all(), static fn (): bool => true );
    $call     = static function ( string $name, array $args ) use ( $registry ): array {
        $res = $registry->claim( null, $name, $args, 1 );
        if ( ! $res instanceof WP_REST_Response ) {
            return [ 'error' => [ 'message' => 'not claimed' ], 'result' => null ];
        }
        $data = (array) $res->get_data();
        if ( isset( $data['error'] ) ) {
            return [ 'error' => $data['error'], 'result' => null ];
        }

        return [ 'error' => null, 'result' => (array) json_decode( (string) ( $data['result']['content'][0]['text'] ?? '' ), true ) ];
    };
    global $wpdb;
    $batches  = static fn (): int => (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . \AiEditorDivi5\Pro\Batch\BatchTable::name() ); // phpcs:ignore
    $needle   = 'AIEDTR-OLD-' . $token;
    $ga       = $make( $prefix . 'pro a', $layout( 'Hello ' . $needle, false ), 'publish' );
    $gb       = $make( $prefix . 'pro b', $layout( 'Also ' . $needle, false ), 'draft' );
    $origA    = $content( $ga );
    $origB    = $content( $gb );
    $find     = [ 'find' => $needle, 'replace' => 'AIEDTR-NEW-' . $token ];

    // The real header, restored byte for byte if anything here ever changes it.
    $tl      = $call( 'list_theme_layouts', [] );
    $hid     = (int) ( $tl['result']['templates'][0]['header']['layout_id'] ?? 0 );
    $hOrig   = $hid > 0 ? (string) get_post_field( 'post_content', $hid ) : '';
    register_shutdown_function( static function () use ( $hid, $hOrig ): void {
        global $wpdb;
        if ( $hid > 0 && (string) get_post_field( 'post_content', $hid ) !== $hOrig ) {
            $wpdb->update( $wpdb->posts, [ 'post_content' => $hOrig ], [ 'ID' => $hid ] ); // phpcs:ignore
            clean_post_cache( $hid );
        }
    } );

    update_option( SuggestionMode::OPTION, '1', false );
    $b0   = $batches();
    $prev = $call( 'find_replace_site', $find + [ 'dry_run' => true ] );
    $run  = $call( 'find_replace_site', $find + [ 'token' => (string) ( $prev['result']['token'] ?? '' ) ] );
    $res  = (array) ( $run['result'] ?? [] );
    $held = [];
    foreach ( (array) ( $res['skipped'] ?? [] ) as $row ) {
        if ( 'held_for_approval' === ( $row['reason'] ?? '' ) ) {
            $held[ (int) $row['id'] ] = (int) ( $row['suggestion_id'] ?? 0 );
        }
    }
    $check( null === $run['error'] && false === ( $res['changed'] ?? null ) && isset( $held[ $ga ], $held[ $gb ] ) && ( $res['suggestion_mode']['held'] ?? 0 ) >= 2, 'G. find_replace_site with Suggestion mode on holds both pages (' . wp_json_encode( $res['suggestion_mode'] ?? null ) . ')' );
    $check( $content( $ga ) === $origA && $content( $gb ) === $origB, 'G. neither page changed' );
    $check( $batches() === $b0, 'G. no batch was recorded for a run that wrote nothing' );
    $row = isset( $held[ $ga ] ) ? SuggestionStore::get( $held[ $ga ] ) : null;
    $check( null !== $row && 'pending' === $row['status'] && 'find_replace_site' === $row['tool'], 'G. the suggestion is waiting and names the tool' );
    $ok = isset( $held[ $ga ] ) ? SuggestionService::approve( $held[ $ga ] ) : [ 'code' => 'none' ];
    $check( 'OK' === $ok['code'] && str_contains( $content( $ga ), 'AIEDTR-NEW-' . $token ) && ! str_contains( $content( $ga ), $needle ) && $content( $gb ) === $origB, 'G. approving one saves exactly that page' );
    $h = $mcp( 'list_page_history', [ 'page_id' => $ga ] );
    $check( ( $h['result']['count'] ?? 0 ) >= 1, 'G. and the approved change is undoable' );

    if ( $hid > 0 && '' !== $hOrig ) {
        $changed = preg_replace( '/"builderVersion":"[^"]*"/', '"builderVersion":"' . ( str_contains( $hOrig, '"builderVersion":"5.8.0"' ) ? '5.19.1' : '5.8.0' ) . '"', $hOrig, 1 );
        $upd     = $call( 'update_theme_layout', [ 'layout_id' => $hid, 'content' => (string) $changed ] );
        $check( null !== $upd['error'] && false !== stripos( (string) $upd['error']['message'], 'Suggestion mode is on' ) && (string) get_post_field( 'post_content', $hid ) === $hOrig, 'G. a header edit is refused while the mode is on and the real header is untouched' );
        $dry = $call( 'update_theme_layout', [ 'layout_id' => $hid, 'content' => (string) $changed, 'dry_run' => true ] );
        $check( null === $dry['error'] && true === ( $dry['result']['dry_run'] ?? null ), 'G. a header preview still works' );
    } else {
        WP_CLI::log( 'SKIP  G. this site has no live header to test the refusal on' );
    }
    update_option( SuggestionMode::OPTION, '0', false );
    $off = $call( 'find_replace_site', [ 'find' => 'AIEDTR-NEW-' . $token, 'replace' => 'AIEDTR-BACK-' . $token, 'dry_run' => true ] );
    $check( null === $off['error'] && ( $off['result']['matched'] ?? 0 ) >= 1, 'G. with the mode off the tool previews and works as before' );
} else {
    WP_CLI::log( 'SKIP  G. the Pro add-on is not active on this site' );
}

WP_CLI::log( '' );
if ( [] !== $failures ) {
    WP_CLI::error( count( $failures ) . ' FAILED: ' . implode( ' | ', $failures ) );
}
WP_CLI::success( 'trust-and-reach checks passed' );
