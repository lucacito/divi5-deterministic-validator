<?php

declare(strict_types=1);

namespace Divi5Validator\Tests;

use AiEditorDivi5\WP\HistoryStore;
use AiEditorDivi5\WP\HistoryTable;
use AiEditorDivi5\WP\McpHandler;
use AiEditorDivi5\WP\RestController;
use Divi5Validator\Validator;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/FakeWpdb.php';
require_once __DIR__ . '/WpRestShims.php';
require_once __DIR__ . '/WpInsertPostShims.php';
require_once __DIR__ . '/../wp-plugin/src/UsageTracker.php';
require_once __DIR__ . '/../wp-plugin/src/PageHistory.php';
require_once __DIR__ . '/../wp-plugin/src/HistoryTable.php';
require_once __DIR__ . '/../wp-plugin/src/HistoryStore.php';
require_once __DIR__ . '/../wp-plugin/src/EditTarget.php';
require_once __DIR__ . '/../wp-plugin/src/HistoryService.php';
require_once __DIR__ . '/../wp-plugin/src/PageEditor.php';
require_once __DIR__ . '/../wp-plugin/src/DraftPage.php';
require_once __DIR__ . '/../wp-plugin/src/LayoutDiff.php';
require_once __DIR__ . '/../wp-plugin/src/GlobalStyles.php';
require_once __DIR__ . '/../wp-plugin/src/CustomFields.php';
require_once __DIR__ . '/../wp-plugin/src/StyleReferences.php';
require_once __DIR__ . '/../wp-plugin/src/CodePolicy.php';
require_once __DIR__ . '/../wp-plugin/src/PreservedBlocks.php';
require_once __DIR__ . '/../wp-plugin/src/LockedBlocks.php';
require_once __DIR__ . '/../wp-plugin/src/LayoutGate.php';
require_once __DIR__ . '/../wp-plugin/src/DryRun.php';
require_once __DIR__ . '/../wp-plugin/src/ApprovalMode.php';
require_once __DIR__ . '/../wp-plugin/src/StyleGuide.php';
require_once __DIR__ . '/../wp-plugin/src/RestController.php';
require_once __DIR__ . '/../wp-plugin/src/McpHandler.php';
require_once __DIR__ . '/../wp-plugin/src/autoload.php';

/** A locked block (layer name LOCK...) holds on every write path: MCP and REST, update and edit, dry run, and a title-only change leaves it alone. */
class LockedBlocksHandlersTest extends TestCase
{
    private static function layout( string $price = '10', string $hello = 'Hello', bool $locked = true ): string
    {
        $meta = $locked ? '"module":{"meta":{"adminLabel":{"desktop":{"value":"LOCK: price"}}}},' : '';

        return '<!-- wp:divi/placeholder --><!-- wp:divi/section {"builderVersion":"5.14.0"} --><!-- wp:divi/row {"builderVersion":"5.14.0"} -->'
            . '<!-- wp:divi/column {"module":{"advanced":{"type":{"desktop":{"value":"4_4"}}}},"builderVersion":"5.14.0"} -->'
            . '<!-- wp:divi/heading {' . $meta . '"title":{"innerContent":{"desktop":{"value":"Price ' . $price . '"}}},"builderVersion":"5.14.0"} /-->'
            . '<!-- wp:divi/heading {"title":{"innerContent":{"desktop":{"value":"' . $hello . '"}}},"builderVersion":"5.14.0"} /-->'
            . '<!-- /wp:divi/column --><!-- /wp:divi/row --><!-- /wp:divi/section --><!-- /wp:divi/placeholder -->';
    }

    private function page( string $content ): void
    {
        $p               = new \WP_Post();
        $p->ID           = 5;
        $p->post_type    = 'page';
        $p->post_status  = 'publish';
        $p->post_title   = 'Page 5';
        $p->post_content = $content;
        $GLOBALS['__wp_posts'][5] = $p;
    }

    protected function setUp(): void
    {
        $GLOBALS['wpdb'] = new FakeWpdb();
        $GLOBALS['wpdb']->createHistoryTable();
        $GLOBALS['__wp_options']      = [ HistoryTable::DB_VERSION_OPTION => HistoryTable::STAGE_MIGRATED ];
        $GLOBALS['__wp_posts']        = [];
        $GLOBALS['__wp_postmeta']     = [];
        $GLOBALS['__wp_update_fail']  = false;
        $GLOBALS['__wp_update_calls'] = 0;
        $GLOBALS['__wp_inserts']      = [];
        $GLOBALS['__wp_can']          = true;
        unset( $GLOBALS['__wp_caps'] );
        $this->page( self::layout() );
    }

    protected function tearDown(): void
    {
        $GLOBALS['wpdb']         = null;
        $GLOBALS['__wp_options'] = [];
        $GLOBALS['__wp_can']     = true;
    }

    /** @return array{0:?int,1:array<string,mixed>} JSON-RPC error code (or null), decoded payload */
    private function mcp( string $tool, array $args ): array
    {
        $req  = new \WP_REST_Request( [ 'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => [ 'name' => $tool, 'arguments' => $args ] ] );
        $data = ( new McpHandler() )->handle( $req )->get_data();
        if ( isset( $data['error'] ) ) {
            return [ $data['error']['code'], [] ];
        }

        return [ null, (array) json_decode( $data['result']['content'][0]['text'], true ) ];
    }

    /** @return array{0:int,1:array<string,mixed>} */
    private function rest( string $method, array $body, array $params = [ 'id' => 5 ] ): array
    {
        $r = ( new RestController() )->$method( new \WP_REST_Request( $body, $params ) );
        if ( $r instanceof \WP_Error ) {
            return [ (int) ( $r->data['status'] ?? 0 ), [ 'error' => $r->code ] ];
        }

        return [ $r->get_status(), (array) $r->get_data() ];
    }

    /** @param array<string,mixed> $payload @return list<string> */
    private static function codes( array $payload ): array
    {
        return array_map( static fn ( $v ) => (string) $v['code'], (array) ( $payload['violations'] ?? [] ) );
    }

    private function content(): string
    {
        return $GLOBALS['__wp_posts'][5]->post_content;
    }

    private function historyRows(): int
    {
        return count( HistoryStore::summaries( 5 ) );
    }

    public function testUpdateRefusesAChangeToTheLockedBlockOverMcpAndRest(): void
    {
        $before = $this->content();
        [ , $m ] = $this->mcp( 'update_page_layout', [ 'page_id' => 5, 'post_content' => self::layout( '1' ) ] );
        $this->assertFalse( $m['saved'] );
        $this->assertSame( [ 'LOCKED_BLOCK_CHANGED' ], self::codes( $m ) );

        [ $status, $r ] = $this->rest( 'update_page', [ 'post_content' => self::layout( '1' ) ] );
        $this->assertSame( 422, $status );
        $this->assertSame( [ 'LOCKED_BLOCK_CHANGED' ], self::codes( $r ) );

        $this->assertSame( $before, $this->content() );
        $this->assertSame( 0, $GLOBALS['__wp_update_calls'] );
        $this->assertSame( 0, $this->historyRows() );
    }

    public function testUpdateAllowsChangesAroundTheLockedBlock(): void
    {
        [ , $m ] = $this->mcp( 'update_page_layout', [ 'page_id' => 5, 'post_content' => self::layout( '10', 'Hello world' ) ] );
        $this->assertTrue( $m['saved'] );
        $this->assertStringContainsString( 'Hello world', $this->content() );
        $this->assertStringContainsString( 'LOCK: price', $this->content() );
    }

    public function testEditContentCannotReachIntoTheLockedBlock(): void
    {
        $find    = 'Price 10';
        $replace = 'Price 1';
        [ , $m ] = $this->mcp( 'edit_page_content', [ 'page_id' => 5, 'find' => $find, 'replace' => $replace ] );
        $this->assertFalse( $m['saved'] );
        $this->assertSame( [ 'LOCKED_BLOCK_CHANGED' ], self::codes( $m ) );

        [ $status, $r ] = $this->rest( 'edit_page', [ 'find' => $find, 'replace' => $replace ] );
        $this->assertSame( 422, $status );
        $this->assertSame( [ 'LOCKED_BLOCK_CHANGED' ], self::codes( $r ) );
        $this->assertSame( 0, $GLOBALS['__wp_update_calls'] );
    }

    public function testEditContentOutsideTheLockedBlockWorks(): void
    {
        [ , $m ] = $this->mcp( 'edit_page_content', [ 'page_id' => 5, 'find' => 'Hello', 'replace' => 'Howdy' ] );
        $this->assertTrue( $m['saved'] );
        $this->assertStringContainsString( 'Howdy', $this->content() );
    }

    public function testADryRunShowsTheRefusalAndTouchesNothing(): void
    {
        [ , $m ] = $this->mcp( 'update_page_layout', [ 'page_id' => 5, 'post_content' => self::layout( '1' ), 'dry_run' => true ] );
        $this->assertFalse( $m['saved'] ?? false );
        $this->assertFalse( $m['valid'] );
        $this->assertSame( [ 'LOCKED_BLOCK_CHANGED' ], self::codes( $m ) );
        $this->assertSame( 0, $GLOBALS['__wp_update_calls'] );
    }

    public function testAnUnlockedPageIsNotAffected(): void
    {
        $this->page( self::layout( '10', 'Hello', false ) );
        [ , $m ] = $this->mcp( 'update_page_layout', [ 'page_id' => 5, 'post_content' => self::layout( '1', 'Hello', false ) ] );
        $this->assertTrue( $m['saved'] );
    }

    public function testCreatePageIsNotAffectedBecauseThereIsNothingStored(): void
    {
        [ , $m ] = $this->mcp( 'create_page', [ 'title' => 'New', 'post_content' => self::layout( '5' ) ] );
        $this->assertTrue( $m['created'] );
    }

    /** The owner locked the price after an earlier AI edit; restoring the older version would put the old price back. */
    private function historyWithAnOlderPrice(): int
    {
        // v1 = the stored page with price 10 (the snapshot taken by the first save), then the owner edits the price and locks it.
        [ , $m ] = $this->mcp( 'update_page_layout', [ 'page_id' => 5, 'post_content' => self::layout( '10', 'Hello world', false ) ] );
        $this->assertTrue( $m['saved'] );
        $this->page( str_replace( 'Price 10', 'Price 12', self::layout( '10', 'Hello world', true ) ) );

        return (int) HistoryStore::summaries( 5 )[0]['id'];
    }

    public function testARestoreByAnAssistantCannotUndoALockOverMcpAndRest(): void
    {
        $this->page( self::layout( '10', 'Hello', false ) );
        $version = $this->historyWithAnOlderPrice();
        $current = $this->content();

        [ , $m ] = $this->mcp( 'restore_page_version', [ 'page_id' => 5, 'version_id' => $version ] );
        $this->assertFalse( $m['restored'] );
        $this->assertSame( 'LOCKED_BLOCK_CHANGED', $m['violations'][0]['code'] );
        $this->assertSame( $current, $this->content() );

        $r = ( new RestController() )->history_restore( new \WP_REST_Request( [ 'version_id' => $version ], [ 'id' => 5 ] ) );
        $this->assertSame( 422, $r->get_status() );
        $this->assertSame( $current, $this->content() );
    }

    public function testTheAdminRestoreButtonIsThePersonsOwnActAndStillWorks(): void
    {
        $this->page( self::layout( '10', 'Hello', false ) );
        $version = $this->historyWithAnOlderPrice();
        $result  = \AiEditorDivi5\WP\HistoryService::restore( 5, $version );
        $this->assertTrue( $result['ok'] );
        $this->assertStringContainsString( 'Price 10', $this->content() );
    }

    public function testARestoreThatTouchesNoLockedBlockStillWorks(): void
    {
        $this->page( self::layout( '10', 'Hello', true ) );
        [ , $m ] = $this->mcp( 'update_page_layout', [ 'page_id' => 5, 'post_content' => self::layout( '10', 'Hello again', true ) ] );
        $this->assertTrue( $m['saved'] );
        $version = (int) HistoryStore::summaries( 5 )[0]['id'];
        [ , $r ] = $this->mcp( 'restore_page_version', [ 'page_id' => 5, 'version_id' => $version ] );
        $this->assertTrue( $r['restored'] );
        $this->assertStringContainsString( '"Hello"', $this->content() );
    }
}
