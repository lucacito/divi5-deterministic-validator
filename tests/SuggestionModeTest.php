<?php

declare(strict_types=1);

namespace Divi5Validator\Tests;

use AiEditorDivi5\WP\ApprovalMode;
use AiEditorDivi5\WP\HistoryStore;
use AiEditorDivi5\WP\HistoryTable;
use AiEditorDivi5\WP\McpHandler;
use AiEditorDivi5\WP\PageTexts;
use AiEditorDivi5\WP\RestController;
use AiEditorDivi5\WP\SuggestionMode;
use AiEditorDivi5\WP\SuggestionService;
use AiEditorDivi5\WP\SuggestionStore;
use AiEditorDivi5\WP\SuggestionTable;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/FakeWpdb.php';
require_once __DIR__ . '/WpRestShims.php';
require_once __DIR__ . '/WpInsertPostShims.php';
require_once __DIR__ . '/../wp-plugin/src/autoload.php';

/**
 * Suggestion mode: with it on, every page-saving entry point holds the change instead of saving it; a person approves or
 * rejects it; an approved change is an ordinary, undoable save with every guard a save has.
 */
final class SuggestionModeTest extends TestCase
{
    private const BV = '"builderVersion":"5.19.1"';

    private static function layout( string $headline = 'Fresh bread, daily', bool $locked = false ): string
    {
        $meta = $locked ? '"module":{"meta":{"adminLabel":{"desktop":{"value":"LOCK: price"}}}},' : '';

        return '<!-- wp:divi/placeholder --><!-- wp:divi/section {' . self::BV . '} --><!-- wp:divi/row {' . self::BV . '} -->'
            . '<!-- wp:divi/column {"module":{"advanced":{"type":{"desktop":{"value":"4_4"}}}},' . self::BV . '} -->'
            . '<!-- wp:divi/heading {"title":{"innerContent":{"desktop":{"value":' . json_encode( $headline ) . '}}},' . self::BV . '} /-->'
            . '<!-- wp:divi/heading {' . $meta . '"title":{"innerContent":{"desktop":{"value":"Price 10"}}},' . self::BV . '} /-->'
            . '<!-- /wp:divi/column --><!-- /wp:divi/row --><!-- /wp:divi/section --><!-- /wp:divi/placeholder -->';
    }

    private function page( string $content, int $id = 5 ): void
    {
        $p               = new \WP_Post();
        $p->ID           = $id;
        $p->post_type    = 'page';
        $p->post_status  = 'publish';
        $p->post_title   = 'Bakery';
        $p->post_content = $content;
        $GLOBALS['__wp_posts'][ $id ] = $p;
    }

    protected function setUp(): void
    {
        $GLOBALS['wpdb'] = new FakeWpdb();
        $GLOBALS['wpdb']->createHistoryTable();
        $GLOBALS['wpdb']->createSuggestionTable();
        $GLOBALS['__wp_options']         = [ HistoryTable::DB_VERSION_OPTION => HistoryTable::STAGE_MIGRATED, SuggestionTable::DB_VERSION_OPTION => SuggestionTable::DB_VERSION ];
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
        SuggestionMode::set( true );
    }

    protected function tearDown(): void
    {
        $GLOBALS['wpdb']            = null;
        $GLOBALS['__wp_options']    = [];
        $GLOBALS['__wp_transients'] = [];
        $GLOBALS['__wp_can']        = true;
        unset( $GLOBALS['__wp_caps'], $GLOBALS['__wp_current_user_id'] );
    }

    /** @return array{0:?int,1:array<string,mixed>,2:bool} */
    private function mcp( string $tool, array $args ): array
    {
        $req  = new \WP_REST_Request( [ 'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => [ 'name' => $tool, 'arguments' => $args ] ] );
        $data = ( new McpHandler() )->handle( $req )->get_data();
        if ( isset( $data['error'] ) ) {
            return [ $data['error']['code'], [ 'error' => $data['error']['message'] ], true ];
        }

        return [ null, (array) json_decode( $data['result']['content'][0]['text'], true ), (bool) ( $data['result']['isError'] ?? false ) ];
    }

    /** @return array{0:int,1:array<string,mixed>} */
    private function rest( string $method, array $body ): array
    {
        $r = ( new RestController() )->$method( new \WP_REST_Request( $body, [ 'id' => 5 ] ) );
        if ( $r instanceof \WP_Error ) {
            return [ (int) ( $r->data['status'] ?? 0 ), [ 'error' => $r->get_error_message() ] ];
        }

        return [ $r->get_status(), (array) $r->get_data() ];
    }

    private function content(): string
    {
        return $GLOBALS['__wp_posts'][5]->post_content;
    }

    private function nothingWasSaved(): void
    {
        $this->assertSame( 0, $GLOBALS['__wp_update_calls'], 'wp_update_post was called' );
        $this->assertSame( 0, count( HistoryStore::summaries( 5 ) ), 'a history snapshot was taken' );
        $this->assertSame( self::layout(), $this->content() );
    }

    public function testOffByDefaultAndTheOptionIsOurOwn(): void
    {
        $GLOBALS['__wp_options'] = [];
        $this->assertFalse( SuggestionMode::enabled() );
        SuggestionMode::set( true );
        $this->assertTrue( SuggestionMode::enabled() );
        $this->assertSame( 'ai_editor_divi5_suggestion_mode', SuggestionMode::OPTION );
    }

    public function testUpdatePageLayoutIsHeldOverMcp(): void
    {
        [ , $r, $err ] = $this->mcp( 'update_page_layout', [ 'page_id' => 5, 'post_content' => self::layout( 'Pan fresco' ) ] );
        $this->assertFalse( $err );
        $this->assertFalse( $r['saved'] );
        $this->assertTrue( $r['proposed'] );
        $this->assertSame( 'SUGGESTED', $r['code'] );
        $this->assertStringContainsString( 'NOT saved', $r['message'] );
        $this->nothingWasSaved();
        $row = SuggestionStore::get( $r['suggestion_id'] );
        $this->assertSame( self::layout( 'Pan fresco' ), $row['content'] );
        $this->assertSame( 'update_page_layout', $row['tool'] );
        $this->assertSame( 7, $row['created_by'] );
        $this->assertSame( hash( 'sha256', self::layout() ), $row['base_hash'] );
        $this->assertSame( 1, $row['summary']['text_changes'] );
        $this->assertSame( [ 'id' => 'heading.0', 'before' => 'Fresh bread, daily', 'after' => 'Pan fresco' ], $row['summary']['texts'][0] );
    }

    public function testUpdatePageIsHeldOverRestWith202(): void
    {
        [ $status, $r ] = $this->rest( 'update_page', [ 'post_content' => self::layout( 'Pan fresco' ) ] );
        $this->assertSame( 202, $status );
        $this->assertTrue( $r['proposed'] );
        $this->nothingWasSaved();
        $this->assertSame( 1, SuggestionStore::pendingCount() );
    }

    public function testEditPageContentIsHeldOverMcpAndRest(): void
    {
        [ , $r ] = $this->mcp( 'edit_page_content', [ 'page_id' => 5, 'find' => 'Fresh bread, daily', 'replace' => 'Pan fresco' ] );
        $this->assertTrue( $r['proposed'] );
        [ $status, $r2 ] = $this->rest( 'edit_page', [ 'find' => 'Fresh bread, daily', 'replace' => 'Pan fresco' ] );
        $this->assertSame( 202, $status );
        $this->assertTrue( $r2['proposed'] );
        $this->nothingWasSaved();
        $this->assertSame( 1, SuggestionStore::pendingCount(), 'the second suggestion replaced the first (same page, same proposer)' );
    }

    public function testPageTextsWriteIsHeld(): void
    {
        $hash = PageTexts::hash( $this->content() );
        [ , $r, $err ] = $this->mcp( 'page_texts', [ 'action' => 'write', 'page_id' => 5, 'base_hash' => $hash, 'texts' => [ 'heading.0' => 'Pan fresco' ] ] );
        $this->assertFalse( $err );
        $this->assertTrue( $r['proposed'] );
        $this->nothingWasSaved();
    }

    public function testATitleChangeIsHeldToo(): void
    {
        [ , $r, $err ] = $this->mcp( 'update_page_layout', [ 'page_id' => 5, 'title' => 'New title' ] );
        $this->assertFalse( $err );
        $this->assertTrue( $r['proposed'] );
        $this->assertSame( 'Bakery', $GLOBALS['__wp_posts'][5]->post_title );
        $row = SuggestionStore::get( $r['suggestion_id'] );
        $this->assertSame( 'New title', $row['summary']['new_title'] );
    }

    public function testDryRunStillPreviewsAndHoldsNothing(): void
    {
        [ , $r ] = $this->mcp( 'update_page_layout', [ 'page_id' => 5, 'post_content' => self::layout( 'Pan fresco' ), 'dry_run' => true ] );
        $this->assertTrue( $r['dry_run'] );
        $this->assertSame( 0, SuggestionStore::pendingCount() );
    }

    public function testAnInvalidChangeIsRefusedAsBeforeAndNeverHeld(): void
    {
        $bad = str_replace( 'wp:divi/heading', 'wp:divi/not-a-module', self::layout( 'x' ) );
        [ , $r, $err ] = $this->mcp( 'update_page_layout', [ 'page_id' => 5, 'post_content' => $bad ] );
        $this->assertTrue( $err );
        $this->assertFalse( $r['valid'] );
        $this->assertSame( 0, SuggestionStore::pendingCount() );
    }

    public function testALockedBlockIsRefusedBeforeItIsEverHeld(): void
    {
        $this->page( self::layout( 'Fresh bread, daily', true ) );
        $changed = str_replace( 'Price 10', 'Price 1', self::layout( 'Fresh bread, daily', true ) );
        [ , $r, $err ] = $this->mcp( 'update_page_layout', [ 'page_id' => 5, 'post_content' => $changed ] );
        $this->assertTrue( $err );
        $this->assertSame( 'LOCKED_BLOCK_CHANGED', $r['violations'][0]['code'] );
        $this->assertSame( 0, SuggestionStore::pendingCount() );
    }

    public function testCreatePageIsNotHeld(): void
    {
        [ , $r ] = $this->mcp( 'create_page', [ 'title' => 'New', 'post_content' => self::layout( 'Hi' ) ] );
        $this->assertTrue( $r['created'] );
        $this->assertSame( 0, SuggestionStore::pendingCount() );
    }

    public function testASuggestionWinsOverApprovalMode(): void
    {
        ApprovalMode::set( true );
        [ , $r, $err ] = $this->mcp( 'update_page_layout', [ 'page_id' => 5, 'post_content' => self::layout( 'Pan fresco' ) ] );
        $this->assertFalse( $err, 'a person approves, so no preview is demanded first' );
        $this->assertTrue( $r['proposed'] );
        ApprovalMode::set( false );
    }

    public function testWhenTheModeIsOffTheSaveIsNormal(): void
    {
        SuggestionMode::set( false );
        [ , $r ] = $this->mcp( 'update_page_layout', [ 'page_id' => 5, 'post_content' => self::layout( 'Pan fresco' ) ] );
        $this->assertTrue( $r['saved'] );
        $this->assertSame( 0, SuggestionStore::pendingCount() );
    }

    public function testApprovingSavesIntoHistoryAndIsUndoable(): void
    {
        [ , $r ] = $this->mcp( 'update_page_layout', [ 'page_id' => 5, 'post_content' => self::layout( 'Pan fresco' ) ] );
        $out = SuggestionService::approve( $r['suggestion_id'] );
        $this->assertSame( 'OK', $out['code'], $out['message'] );
        $this->assertSame( self::layout( 'Pan fresco' ), $this->content() );
        $this->assertSame( 1, count( HistoryStore::summaries( 5 ) ), 'one undo snapshot' );
        $this->assertTrue( $out['history']['stored'] );
        $this->assertSame( 'approved', SuggestionStore::get( $r['suggestion_id'] )['status'] );
        $this->assertSame( 0, SuggestionStore::pendingCount() );
    }

    public function testApprovingATitleChangeRenamesThePage(): void
    {
        [ , $r ] = $this->mcp( 'update_page_layout', [ 'page_id' => 5, 'title' => 'New title' ] );
        $this->assertSame( 'OK', SuggestionService::approve( $r['suggestion_id'] )['code'] );
        $this->assertSame( 'New title', $GLOBALS['__wp_posts'][5]->post_title );
        $this->assertSame( self::layout(), $this->content() );
    }

    public function testApprovingTheSameSuggestionTwiceSavesOnce(): void
    {
        [ , $r ] = $this->mcp( 'update_page_layout', [ 'page_id' => 5, 'post_content' => self::layout( 'Pan fresco' ) ] );
        $this->assertSame( 'OK', SuggestionService::approve( $r['suggestion_id'] )['code'] );
        $this->assertSame( 'NOT_PENDING', SuggestionService::approve( $r['suggestion_id'] )['code'] );
        $this->assertSame( 1, $GLOBALS['__wp_update_calls'] );
        $this->assertSame( 'NOT_PENDING', SuggestionService::reject( $r['suggestion_id'] )['code'] );
    }

    public function testAPageChangedSinceMakesTheSuggestionStaleAndSavesNothing(): void
    {
        [ , $r ] = $this->mcp( 'update_page_layout', [ 'page_id' => 5, 'post_content' => self::layout( 'Pan fresco' ) ] );
        $this->page( self::layout( 'Edited by a person meanwhile' ) );
        $out = SuggestionService::approve( $r['suggestion_id'] );
        $this->assertSame( 'STALE', $out['code'] );
        $this->assertSame( self::layout( 'Edited by a person meanwhile' ), $this->content() );
        $this->assertSame( 0, $GLOBALS['__wp_update_calls'] );
        $this->assertSame( 'stale', SuggestionStore::get( $r['suggestion_id'] )['status'] );
    }

    public function testALockAddedSinceStillHoldsAtApproval(): void
    {
        [ , $r ] = $this->mcp( 'update_page_layout', [ 'page_id' => 5, 'post_content' => str_replace( 'Price 10', 'Price 1', self::layout() ) ] );
        $this->assertTrue( $r['proposed'] );
        // The owner locks the price block in Divi, which also changes the stored page: the suggestion would go stale first,
        // so lock it by changing the stored page and the suggestion's base together.
        $locked = self::layout( 'Fresh bread, daily', true );
        $row    = SuggestionStore::get( $r['suggestion_id'] );
        $this->assertNotNull( $row );
        $this->page( $locked );
        $GLOBALS['wpdb']->query( "UPDATE {$GLOBALS['wpdb']->prefix}ai_editor_divi5_suggestions SET base_hash = '" . hash( 'sha256', $locked ) . "' WHERE id = " . (int) $r['suggestion_id'] );
        $out = SuggestionService::approve( $r['suggestion_id'] );
        $this->assertSame( 'INVALID', $out['code'] );
        $this->assertSame( 'LOCKED_BLOCK_CHANGED', $out['violations'][0]['code'] );
        $this->assertSame( 'pending', SuggestionStore::get( $r['suggestion_id'] )['status'], 'still there to reject' );
        $this->assertSame( 0, $GLOBALS['__wp_update_calls'] );
    }

    public function testRejectingLeavesThePageAlone(): void
    {
        [ , $r ] = $this->mcp( 'update_page_layout', [ 'page_id' => 5, 'post_content' => self::layout( 'Pan fresco' ) ] );
        $this->assertSame( 'OK', SuggestionService::reject( $r['suggestion_id'] )['code'] );
        $this->nothingWasSaved();
        $this->assertSame( 'rejected', SuggestionStore::get( $r['suggestion_id'] )['status'] );
    }

    public function testAPersonWhoCannotEditThePageCannotDecide(): void
    {
        [ , $r ] = $this->mcp( 'update_page_layout', [ 'page_id' => 5, 'post_content' => self::layout( 'Pan fresco' ) ] );
        $GLOBALS['__wp_caps'] = [ 'edit_pages' => true, 'edit_post' => false ];
        $this->assertSame( 'FORBIDDEN', SuggestionService::approve( $r['suggestion_id'] )['code'] );
        $this->assertSame( 'FORBIDDEN', SuggestionService::reject( $r['suggestion_id'] )['code'] );
        $this->assertSame( 'FORBIDDEN', SuggestionService::preview( $r['suggestion_id'] )['code'] );
        $this->assertSame( 'pending', SuggestionStore::get( $r['suggestion_id'] )['status'] );
        $this->assertSame( 0, $GLOBALS['__wp_update_calls'] );
    }

    public function testAMissingSuggestionOrPageIsNotFound(): void
    {
        $this->assertSame( 'NOT_FOUND', SuggestionService::approve( 999 )['code'] );
        $this->assertSame( 'NOT_FOUND', SuggestionService::reject( 999 )['code'] );
        [ , $r ] = $this->mcp( 'update_page_layout', [ 'page_id' => 5, 'post_content' => self::layout( 'Pan fresco' ) ] );
        unset( $GLOBALS['__wp_posts'][5] );
        $this->assertSame( 'NOT_FOUND', SuggestionService::approve( $r['suggestion_id'] )['code'] );
    }

    public function testAFullQueueRefusesLoudlyAndNothingIsSaved(): void
    {
        for ( $i = 1; $i <= SuggestionStore::MAX_PENDING; $i++ ) {
            $this->page( self::layout( 'P' . $i ), 100 + $i );
            SuggestionStore::add( 7, 100 + $i, 't', hash( 'sha256', 'x' ), 'C', [] );
        }
        [ , $r, $err ] = $this->mcp( 'update_page_layout', [ 'page_id' => 5, 'post_content' => self::layout( 'Pan fresco' ) ] );
        $this->assertTrue( $err );
        $this->assertSame( 'SUGGESTION_QUEUE_FULL', $r['code'] );
        $this->nothingWasSaved();
        [ $status ] = $this->rest( 'update_page', [ 'post_content' => self::layout( 'Pan fresco' ) ] );
        $this->assertSame( 429, $status );
    }

    public function testThePreviewIsAnApprovalOnlyMatter(): void
    {
        [ , $r ] = $this->mcp( 'update_page_layout', [ 'page_id' => 5, 'post_content' => self::layout( 'Pan fresco' ) ] );
        $shown = SuggestionService::preview( $r['suggestion_id'] );
        $this->assertSame( 'OK', $shown['code'] );
        $this->assertContains( $shown['mode'], [ 'draft', 'approximation' ] );
        $this->nothingWasSaved();
        $this->assertSame( 'pending', SuggestionStore::get( $r['suggestion_id'] )['status'] );
    }

    public function testARestoreByAnAssistantIsHeldToo(): void
    {
        SuggestionMode::set( false );
        [ , $m ] = $this->mcp( 'update_page_layout', [ 'page_id' => 5, 'post_content' => self::layout( 'Pan fresco' ) ] );
        $this->assertTrue( $m['saved'] );
        $version = (int) HistoryStore::summaries( 5 )[0]['id'];
        SuggestionMode::set( true );
        $now = $this->content();
        [ , $r, $err ] = $this->mcp( 'restore_page_version', [ 'page_id' => 5, 'version_id' => $version ] );
        $this->assertFalse( $err );
        $this->assertTrue( $r['proposed'] );
        $this->assertSame( $now, $this->content(), 'nothing was restored yet' );
        $this->assertSame( 'OK', SuggestionService::approve( $r['suggestion_id'] )['code'] );
        $this->assertSame( self::layout(), $this->content() );
        // The person's own Restore button is not held.
        $result = \AiEditorDivi5\WP\HistoryService::restore( 5, $version );
        $this->assertTrue( $result['ok'] );
    }

    public function testAFailedInsertKeepsTheOlderSuggestion(): void
    {
        [ , $first ] = $this->mcp( 'update_page_layout', [ 'page_id' => 5, 'post_content' => self::layout( 'First idea' ) ] );
        $GLOBALS['wpdb']->failInserts = true;
        [ , $second, $err ] = $this->mcp( 'update_page_layout', [ 'page_id' => 5, 'post_content' => self::layout( 'Second idea' ) ] );
        $GLOBALS['wpdb']->failInserts = false;
        $this->assertTrue( $err );
        $this->assertSame( 'SUGGESTION_NOT_STORED', $second['code'] );
        $this->assertNotNull( SuggestionStore::get( $first['suggestion_id'] ), 'the first suggestion is not lost' );
        $this->assertSame( 1, SuggestionStore::pendingCount() );
    }
}
