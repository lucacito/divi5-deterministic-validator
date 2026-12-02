<?php

declare(strict_types=1);

namespace Divi5Validator\Tests;

use AiEditorDivi5\WP\ApprovalMode;
use AiEditorDivi5\WP\HistoryStore;
use AiEditorDivi5\WP\HistoryTable;
use AiEditorDivi5\WP\McpHandler;
use AiEditorDivi5\WP\OpenApiSpec;
use AiEditorDivi5\WP\PageTexts;
use AiEditorDivi5\WP\RestController;
use AiEditorDivi5\WP\ToolCatalog;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/FakeWpdb.php';
require_once __DIR__ . '/WpRestShims.php';
require_once __DIR__ . '/WpInsertPostShims.php';
require_once __DIR__ . '/../wp-plugin/src/autoload.php';

/** page_texts: the same meaning over MCP and REST; one implementation; all or nothing; the gates of an edit; not in the ChatGPT spec. */
final class PageTextsServiceTest extends TestCase
{
    private const BV = '"builderVersion":"5.19.1"';

    private static function layout( string $headline = 'Fresh bread, daily', bool $locked = false ): string
    {
        $meta = $locked ? '"module":{"meta":{"adminLabel":{"desktop":{"value":"LOCK: price"}}}},' : '';

        return '<!-- wp:divi/placeholder --><!-- wp:divi/section {' . self::BV . '} --><!-- wp:divi/row {' . self::BV . '} -->'
            . '<!-- wp:divi/column {"module":{"advanced":{"type":{"desktop":{"value":"4_4"}}}},' . self::BV . '} -->'
            . '<!-- wp:divi/heading {"title":{"innerContent":{"desktop":{"value":' . json_encode( $headline ) . '}},"decoration":{"font":{"font":{"desktop":{"value":{"headingLevel":"h1"}}}}}},' . self::BV . '} /-->'
            . '<!-- wp:divi/heading {' . $meta . '"title":{"innerContent":{"desktop":{"value":"Price 10"}},"decoration":{"font":{"font":{"desktop":{"value":{"headingLevel":"h2"}}}}}},' . self::BV . '} /-->'
            . '<!-- wp:divi/text {"content":{"innerContent":{"desktop":{"value":"<p>Visit our <a href=\"https://example.com/menu\">menu</a> today.</p>"}}},' . self::BV . '} /-->'
            . '<!-- wp:divi/button {"button":{"innerContent":{"desktop":{"value":{"text":"Order now","linkUrl":"https://example.com/order"}}}},' . self::BV . '} /-->'
            . '<!-- /wp:divi/column --><!-- /wp:divi/row --><!-- /wp:divi/section --><!-- /wp:divi/placeholder -->';
    }

    private function page( string $content, string $type = 'page' ): void
    {
        $p               = new \WP_Post();
        $p->ID           = 5;
        $p->post_type    = $type;
        $p->post_status  = 'publish';
        $p->post_title   = 'Bakery';
        $p->post_content = $content;
        $GLOBALS['__wp_posts'][5] = $p;
    }

    protected function setUp(): void
    {
        $GLOBALS['wpdb'] = new FakeWpdb();
        $GLOBALS['wpdb']->createHistoryTable();
        $GLOBALS['__wp_options']         = [ HistoryTable::DB_VERSION_OPTION => HistoryTable::STAGE_MIGRATED ];
        $GLOBALS['__wp_transients']      = [];
        $GLOBALS['__wp_transient_ttl']   = [];
        $GLOBALS['__wp_posts']           = [];
        $GLOBALS['__wp_postmeta']        = [];
        $GLOBALS['__wp_update_fail']     = false;
        $GLOBALS['__wp_update_calls']    = 0;
        $GLOBALS['__wp_inserts']         = [];
        $GLOBALS['__wp_can']             = true;
        $GLOBALS['__wp_current_user_id'] = 7;
        unset( $GLOBALS['__wp_caps'] );
        $this->page( self::layout() );
    }

    protected function tearDown(): void
    {
        $GLOBALS['wpdb']            = null;
        $GLOBALS['__wp_options']    = [];
        $GLOBALS['__wp_transients'] = [];
        $GLOBALS['__wp_can']        = true;
        unset( $GLOBALS['__wp_caps'], $GLOBALS['__wp_current_user_id'] );
    }

    /** @return array{0:?int,1:array<string,mixed>,2:bool} JSON-RPC error code, decoded result, isError */
    private function mcp( array $args ): array
    {
        $req  = new \WP_REST_Request( [ 'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => [ 'name' => 'page_texts', 'arguments' => $args ] ] );
        $data = ( new McpHandler() )->handle( $req )->get_data();
        if ( isset( $data['error'] ) ) {
            return [ $data['error']['code'], [ 'error' => $data['error']['message'] ], true ];
        }

        return [ null, (array) json_decode( $data['result']['content'][0]['text'], true ), (bool) ( $data['result']['isError'] ?? false ) ];
    }

    /** @return array{0:int,1:array<string,mixed>} */
    private function rest( array $body ): array
    {
        $r = ( new RestController() )->page_texts( new \WP_REST_Request( $body, [] ) );
        if ( $r instanceof \WP_Error ) {
            return [ (int) ( $r->data['status'] ?? 0 ), [ 'error' => $r->get_error_message() ] ];
        }

        return [ $r->get_status(), (array) $r->get_data() ];
    }

    private function content(): string
    {
        return $GLOBALS['__wp_posts'][5]->post_content;
    }

    /** @return string the base_hash a read gives */
    private function hash(): string
    {
        return (string) $this->mcp( [ 'action' => 'read', 'page_id' => 5 ] )[1]['base_hash'];
    }

    public function testReadGivesTheWordsAsATableWithAHash(): void
    {
        [ $code, $r, $err ] = $this->mcp( [ 'action' => 'read', 'page_id' => 5 ] );
        $this->assertNull( $code );
        $this->assertFalse( $err );
        $this->assertSame( 5, $r['page_id'] );
        $this->assertSame( 'page', $r['post_type'] );
        $this->assertSame( PageTexts::hash( $this->content() ), $r['base_hash'] );
        $this->assertSame( [ 'heading.0', 'heading.1', 'text.0.body.0', 'button.0.text' ], array_column( $r['texts'], 'id' ) );
        $this->assertSame( 4, $r['total'] );
        $this->assertFalse( $r['more'] );
        $this->assertSame( 'Visit our <a href="https://example.com/menu">menu</a> today.', $r['texts'][2]['html'] );
    }

    public function testReadPagesThroughALongPage(): void
    {
        [ , $r ] = $this->mcp( [ 'action' => 'read', 'page_id' => 5, 'limit' => 3 ] );
        $this->assertSame( 3, $r['count'] );
        $this->assertTrue( $r['more'] );
        [ , $r2 ] = $this->mcp( [ 'action' => 'read', 'page_id' => 5, 'limit' => 3, 'offset' => 3 ] );
        $this->assertSame( [ 'button.0.text' ], array_column( $r2['texts'], 'id' ) );
        $this->assertFalse( $r2['more'] );
    }

    public function testMcpAndRestAnswerTheSameRead(): void
    {
        [ , $m ] = $this->mcp( [ 'action' => 'read', 'page_id' => 5 ] );
        [ $status, $r ] = $this->rest( [ 'action' => 'read', 'page_id' => 5 ] );
        $this->assertSame( 200, $status );
        $this->assertSame( $m, $r );
    }

    public function testWriteChangesOnlyTheWordsAndIsUndoable(): void
    {
        $before = $this->content();
        $hash   = $this->hash();
        [ , $w, $err ] = $this->mcp( [ 'action' => 'write', 'page_id' => 5, 'base_hash' => $hash, 'texts' => [ 'heading.0' => 'Pan fresco, cada día', 'button.0.text' => 'Pide ahora', 'text.0.body.0' => 'Visita nuestro <a href="https://example.com/menu">menú</a> hoy.' ] ] );
        $this->assertFalse( $err, json_encode( $w ) );
        $this->assertTrue( $w['saved'] );
        $this->assertSame( [ 'heading.0', 'text.0.body.0', 'button.0.text' ], $w['applied'] );
        $this->assertSame( PageTexts::hash( $this->content() ), $w['base_hash'] );
        $this->assertTrue( PageTexts::verify( $before, $this->content() ) );
        $this->assertTrue( $w['history']['stored'] );
        $this->assertSame( 1, count( HistoryStore::summaries( 5 ) ) );
        $this->assertStringContainsString( '"linkUrl":"https://example.com/order"', $this->content() );
    }

    public function testStaleHashIsAConflictAndWritesNothing(): void
    {
        $hash = $this->hash();
        $this->page( self::layout( 'Someone else changed this' ) );
        $before = $this->content();
        [ , $w, $err ] = $this->mcp( [ 'action' => 'write', 'page_id' => 5, 'base_hash' => $hash, 'texts' => [ 'heading.0' => 'Mine' ] ] );
        $this->assertTrue( $err );
        $this->assertSame( 'CONFLICT', $w['code'] );
        $this->assertSame( PageTexts::hash( $before ), $w['current_base_hash'] );
        $this->assertSame( $before, $this->content() );
        $this->assertSame( 0, $GLOBALS['__wp_update_calls'] );
        [ $status ] = $this->rest( [ 'action' => 'write', 'page_id' => 5, 'base_hash' => $hash, 'texts' => [ 'heading.0' => 'Mine' ] ] );
        $this->assertSame( 409, $status );
    }

    public function testAWriteIsAllOrNothing(): void
    {
        $before = $this->content();
        [ , $w, $err ] = $this->mcp( [ 'action' => 'write', 'page_id' => 5, 'base_hash' => $this->hash(), 'texts' => [ 'heading.0' => 'Fine', 'nope.9' => 'x', 'button.0.text' => '' ] ] );
        $this->assertTrue( $err );
        $this->assertSame( 'TEXTS_REFUSED', $w['code'] );
        $this->assertSame( [ 'nope.9' ], $w['unknown'] );
        $this->assertSame( [ 'button.0.text' => 'EMPTY' ], $w['refused'] );
        $this->assertSame( $before, $this->content(), 'the valid heading was not written either' );
        $this->assertSame( 0, $GLOBALS['__wp_update_calls'] );
    }

    public function testChangedMarkupInAParagraphIsRefused(): void
    {
        [ , $w, $err ] = $this->mcp( [ 'action' => 'write', 'page_id' => 5, 'base_hash' => $this->hash(), 'texts' => [ 'text.0.body.0' => 'Visit <a href="https://evil.example/">menu</a> today.' ] ] );
        $this->assertTrue( $err );
        $this->assertSame( [ 'text.0.body.0' => 'MARKUP_CHANGED' ], $w['refused'] );
    }

    public function testALockedBlockKeepsItsWords(): void
    {
        $this->page( self::layout( 'Fresh bread, daily', true ) );
        $before = $this->content();
        [ , $w, $err ] = $this->mcp( [ 'action' => 'write', 'page_id' => 5, 'base_hash' => $this->hash(), 'texts' => [ 'heading.1' => 'Price 1' ] ] );
        $this->assertTrue( $err );
        $this->assertSame( 'LOCKED_BLOCK_CHANGED', $w['violations'][0]['code'] );
        $this->assertSame( $before, $this->content() );
        // The words around it are still the assistant's to change.
        [ , $ok, $err2 ] = $this->mcp( [ 'action' => 'write', 'page_id' => 5, 'base_hash' => $this->hash(), 'texts' => [ 'heading.0' => 'Pan fresco' ] ] );
        $this->assertFalse( $err2 );
        $this->assertTrue( $ok['saved'] );
    }

    public function testDryRunPreviewsAndTouchesNothing(): void
    {
        $before = $this->content();
        [ , $w, $err ] = $this->mcp( [ 'action' => 'write', 'page_id' => 5, 'base_hash' => $this->hash(), 'texts' => [ 'heading.0' => 'Preview only' ], 'dry_run' => true ] );
        $this->assertFalse( $err );
        $this->assertTrue( $w['valid'] );
        $this->assertSame( [ 'heading.0' ], $w['applied'] );
        $this->assertSame( $before, $this->content() );
        $this->assertSame( 0, $GLOBALS['__wp_update_calls'] );
        $this->assertSame( 0, count( HistoryStore::summaries( 5 ) ) );
    }

    public function testApprovalModeNeedsAPreviewFirst(): void
    {
        ApprovalMode::set( true );
        $args = [ 'action' => 'write', 'page_id' => 5, 'base_hash' => $this->hash(), 'texts' => [ 'heading.0' => 'Approved words' ] ];
        [ , $refused, $err ] = $this->mcp( $args );
        $this->assertTrue( $err );
        $this->assertSame( 'PREVIEW_REQUIRED', $refused['code'] );
        $this->assertSame( 0, $GLOBALS['__wp_update_calls'] );
        $this->mcp( $args + [ 'dry_run' => true ] );
        [ , $saved, $err2 ] = $this->mcp( $args );
        $this->assertFalse( $err2 );
        $this->assertTrue( $saved['saved'] );
        ApprovalMode::set( false );
    }

    public function testACopyMakesANewDraftAndLeavesTheOriginalAlone(): void
    {
        $before = $this->content();
        [ , $w, $err ] = $this->mcp( [ 'action' => 'write', 'page_id' => 5, 'base_hash' => $this->hash(), 'copy_title' => 'Panadería', 'texts' => [ 'heading.0' => 'Pan fresco, cada día' ] ] );
        $this->assertFalse( $err, json_encode( $w ) );
        $this->assertTrue( $w['saved'] );
        $this->assertSame( 'draft', $w['copy']['status'] );
        $this->assertSame( 'Panadería', $w['copy']['title'] );
        $this->assertSame( $before, $this->content(), 'the original is untouched' );
        $this->assertSame( 0, $GLOBALS['__wp_update_calls'] );
        $this->assertCount( 1, $GLOBALS['__wp_inserts'] );
        $copy = $GLOBALS['__wp_posts'][ $GLOBALS['__wp_inserts'][0] ];
        $this->assertSame( $w['copy']['id'], $copy->ID );
        $this->assertSame( 'draft', $copy->post_status );
        $this->assertSame( 'page', $copy->post_type );
        $this->assertSame( 'Panadería', $copy->post_title );
        $this->assertStringContainsString( 'Pan fresco, cada día', $copy->post_content );
        $this->assertTrue( PageTexts::verify( $before, $copy->post_content ) );
        $this->assertSame( 'on', $GLOBALS['__wp_postmeta'][ $copy->ID ]['_et_pb_use_divi_5'] );
    }

    public function testACopyNeedsThePermissionToCreatePages(): void
    {
        $GLOBALS['__wp_caps'] = [ 'edit_pages' => true, 'edit_post' => true ];
        [ $code, $w ] = $this->mcp( [ 'action' => 'write', 'page_id' => 5, 'base_hash' => $this->hash(), 'copy_title' => 'Copy', 'texts' => [ 'heading.0' => 'x' ] ] );
        $this->assertSame( -32602, $code );
        $this->assertStringContainsString( 'permission to create pages', $w['error'] );
        $this->assertSame( [], $GLOBALS['__wp_inserts'] );
    }

    public function testACopyOfAProjectIsRefused(): void
    {
        $this->page( self::layout(), 'project' );
        [ $code, $w ] = $this->mcp( [ 'action' => 'write', 'page_id' => 5, 'base_hash' => $this->hash(), 'copy_title' => 'Copy', 'texts' => [ 'heading.0' => 'x' ] ] );
        $this->assertSame( -32602, $code );
        $this->assertStringContainsString( 'Divi Project', $w['error'] );
    }

    public function testNothingToChangeIsNotASave(): void
    {
        [ , $w, $err ] = $this->mcp( [ 'action' => 'write', 'page_id' => 5, 'base_hash' => $this->hash(), 'texts' => [ 'heading.0' => 'Fresh bread, daily' ] ] );
        $this->assertFalse( $err );
        $this->assertFalse( $w['saved'] );
        $this->assertSame( [ 'heading.0' ], $w['unchanged'] );
        $this->assertSame( 0, $GLOBALS['__wp_update_calls'] );
    }

    /** @return array<string,array{array<string,mixed>,string}> */
    public static function badArgs(): array
    {
        return [
            'unknown key'         => [ [ 'action' => 'read', 'page_id' => 5, 'extra' => 1 ], 'Unknown argument' ],
            'no action'           => [ [ 'page_id' => 5 ], 'action must be' ],
            'bad action'          => [ [ 'action' => 'delete', 'page_id' => 5 ], 'action must be' ],
            'string page id'      => [ [ 'action' => 'read', 'page_id' => '5' ], 'page_id must be' ],
            'zero page id'        => [ [ 'action' => 'read', 'page_id' => 0 ], 'page_id must be' ],
            'bad limit'           => [ [ 'action' => 'read', 'page_id' => 5, 'limit' => 9999 ], 'limit' ],
            'string offset'       => [ [ 'action' => 'read', 'page_id' => 5, 'offset' => '1' ], 'offset' ],
            'string dry run'      => [ [ 'action' => 'write', 'page_id' => 5, 'dry_run' => 'false' ], 'dry_run must be a boolean' ],
            'texts as a list'     => [ [ 'action' => 'write', 'page_id' => 5, 'texts' => [ 'a', 'b' ], 'base_hash' => 'aaaaaaaaaaaaaaaa' ], 'texts must be an object' ],
            'write without texts' => [ [ 'action' => 'write', 'page_id' => 5, 'base_hash' => 'aaaaaaaaaaaaaaaa' ], 'needs texts' ],
            'write without hash'  => [ [ 'action' => 'write', 'page_id' => 5, 'texts' => [ 'heading.0' => 'x' ] ], 'needs base_hash' ],
            'bad hash'            => [ [ 'action' => 'write', 'page_id' => 5, 'texts' => [ 'heading.0' => 'x' ], 'base_hash' => 'nothex' ], 'base_hash must be' ],
            'markup in the title' => [ [ 'action' => 'write', 'page_id' => 5, 'texts' => [ 'heading.0' => 'x' ], 'base_hash' => 'aaaaaaaaaaaaaaaa', 'copy_title' => '<b>x</b>' ], 'copy_title' ],
        ];
    }

    /** @dataProvider badArgs */
    public function testStrictArgumentsAreRefusedNeverCast( array $args, string $message ): void
    {
        [ $code, $r ] = $this->mcp( $args );
        $this->assertSame( -32602, $code );
        $this->assertStringContainsString( $message, $r['error'] );
        [ $status, $rr ] = $this->rest( $args );
        $this->assertSame( 400, $status );
        $this->assertStringContainsString( $message, $rr['error'] );
        $this->assertSame( 0, $GLOBALS['__wp_update_calls'] );
    }

    public function testAMissingPageAndAMissingRight(): void
    {
        [ $code, $r ] = $this->mcp( [ 'action' => 'read', 'page_id' => 999 ] );
        $this->assertSame( -32602, $code );
        $this->assertStringContainsString( 'not found', $r['error'] );
        [ $status ] = $this->rest( [ 'action' => 'read', 'page_id' => 999 ] );
        $this->assertSame( 404, $status );

        $GLOBALS['__wp_can'] = false;
        [ $code2 ] = $this->mcp( [ 'action' => 'read', 'page_id' => 5 ] );
        $this->assertSame( -32602, $code2 );
        [ $status2 ] = $this->rest( [ 'action' => 'read', 'page_id' => 5 ] );
        $this->assertSame( 403, $status2 );
    }

    public function testItIsAnMcpAndRestToolAndNotInTheChatGptSpec(): void
    {
        $names = array_column( ToolCatalog::definitions(), 'name' );
        $this->assertContains( 'page_texts', $names );
        $spec = json_encode( OpenApiSpec::spec( 'https://x.example/wp-json/ai-editor-divi5/v1', '9.9.9' ) );
        $this->assertStringNotContainsString( 'page_texts', (string) $spec );
        $this->assertStringNotContainsString( 'page-texts', (string) $spec );
    }
}
