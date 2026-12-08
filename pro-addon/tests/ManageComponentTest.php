<?php

declare(strict_types=1);

namespace AiEditorDivi5\Pro\Tests;

use AiEditorDivi5\Pro\Batch\BatchUndo;
use AiEditorDivi5\Pro\Components\ComponentUsage;
use AiEditorDivi5\Pro\Components\ComponentWriter;
use AiEditorDivi5\Pro\Kinds\ComponentContentKind;
use AiEditorDivi5\Pro\Rest\ProOpenApi;
use AiEditorDivi5\Pro\Tools\ManageComponent;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/ComponentFixture.php';

class ManageComponentTest extends TestCase
{
    use ComponentFixture;

    private ManageComponent $tool;

    protected function setUp(): void
    {
        $this->setUpComponents();
        $usage = new ComponentUsage( static fn ( int $id ): array => [
            [ 'ID' => 5, 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Home' ],
            [ 'ID' => 6, 'post_type' => 'project', 'post_status' => 'draft', 'post_title' => 'Case' ],
            [ 'ID' => 201, 'post_type' => 'et_header_layout', 'post_status' => 'publish', 'post_title' => 'Header' ],
            [ 'ID' => 304, 'post_type' => 'et_pb_layout', 'post_status' => 'publish', 'post_title' => 'Outer' ],
        ] );
        $this->tool = new ManageComponent( $this->log, new ComponentWriter( $this->log, $usage ), $usage );
    }

    protected function tearDown(): void
    {
        $this->tearDownComponents();
    }

    /** @param array<string,mixed> $args */
    private function refused( array $args, string $message ): void
    {
        $state = fn (): array => [ array_map( static fn ( $p ) => $p->post_content, $GLOBALS['__wp_posts'] ), $GLOBALS['__wp_update_calls'], count( $this->repo->rows ) ];
        $before = $state();
        try {
            $this->tool->run( $args );
            $this->fail( 'expected InvalidArgumentException: ' . $message );
        } catch ( \InvalidArgumentException $e ) {
            $this->assertStringContainsString( $message, $e->getMessage() );
        }
        $this->assertSame( $before, $state() );
    }

    /** @param array<string,mixed> $args @return array<string,mixed> a dry run followed by the real run with its token */
    private function apply( array $args ): array
    {
        $preview = $this->tool->run( $args + [ 'dry_run' => true ] );
        $this->assertTrue( $preview['valid'], (string) json_encode( $preview['violations'] ) );

        return $this->tool->run( $args + [ 'preview_token' => $preview['preview_token'] ] );
    }

    private const EDIT = [ 'action' => 'edit', 'component_id' => 301, 'find' => 'Component probe', 'replace' => 'New words' ];

    public function testGetReturnsTheComponentAndWhereItAppears(): void
    {
        $r = $this->tool->run( [ 'action' => 'get', 'component_id' => 301 ] );
        $this->assertSame( self::template( 'section-with-slot' ), $r['content'] );
        $this->assertSame( 'section', $r['component']['kind'] );
        $this->assertSame( [ '18e7a400-ee42-4cf5-808c-e8db870de7ce' ], $r['slots'] );
        $this->assertSame( [], $r['per_page_settings'] );
        $this->assertSame( 4, $r['used_on']['total'] );
        $this->assertSame( [ 5, 6 ], array_column( $r['used_on']['pages'], 'id' ) );
        $this->assertSame( [ 201 ], array_column( $r['used_on']['theme_builder'], 'id' ) );
        $this->assertSame( [ 304 ], array_column( $r['used_on']['inside_components'], 'id' ) );
        $this->assertSame( 0, $GLOBALS['__wp_update_calls'] );
    }

    public function testADryRunShowsTheChangeAndTheReachAndSavesNothing(): void
    {
        $r = $this->tool->run( self::EDIT + [ 'dry_run' => true ] );
        $this->assertTrue( $r['valid'] );
        $this->assertFalse( $r['saved'] );
        $this->assertSame( 4, $r['used_on']['total'] );
        $this->assertSame( 1, $r['replaced'] );
        $this->assertNotEmpty( $r['preview_token'] );
        $this->assertSame( 0, $GLOBALS['__wp_update_calls'] );
        $this->assertSame( [], $this->repo->rows );
    }

    public function testARealRunNeedsThePreviewTokenOfTheSameChange(): void
    {
        $this->refused( self::EDIT, 'preview_token' );
        $token = $this->tool->run( self::EDIT + [ 'dry_run' => true ] )['preview_token'];
        $this->refused( [ 'replace' => 'Other words' ] + self::EDIT + [ 'preview_token' => $token ], 'preview' );
        $GLOBALS['__wp_posts'][304]->post_content = self::template( 'section-with-slot' ); // same words, another component
        $this->refused( [ 'component_id' => 304 ] + self::EDIT + [ 'preview_token' => $token ], 'preview' );
    }

    public function testASaveWritesOnceClearsCachesAndCanBeUndone(): void
    {
        $before = self::template( 'section-with-slot' );
        $r      = $this->apply( self::EDIT );
        $this->assertTrue( $r['changed'] );
        $this->assertSame( str_replace( 'Component probe', 'New words', $before ), $this->layoutContent( 301 ) );
        $this->assertSame( [ 'all' ], $GLOBALS['__divi_cache_clears'] );
        $this->assertSame( 1, $this->historyRows( 301 ) );
        $this->assertTrue( $r['batch']['undoable'] );
        $undo = ( new BatchUndo( [ ComponentContentKind::NAME => new ComponentContentKind() ], $this->log ) )->undo( $r['batch']['id'] );
        $this->assertTrue( $undo['fully_undone'] );
        $this->assertSame( $before, $this->layoutContent( 301 ) );
    }

    public function testATokenWorksOnce(): void
    {
        $token = $this->tool->run( self::EDIT + [ 'dry_run' => true ] )['preview_token'];
        $this->tool->run( self::EDIT + [ 'preview_token' => $token ] );
        $GLOBALS['__wp_posts'][301]->post_content = self::template( 'section-with-slot' );
        $this->refused( self::EDIT + [ 'preview_token' => $token ], 'preview' );
    }

    public function testAComponentChangedSinceThePreviewIsNotOverwritten(): void
    {
        $token = $this->tool->run( self::EDIT + [ 'dry_run' => true ] )['preview_token'];
        $GLOBALS['__wp_posts'][301]->post_content = str_replace( 'Some body text', 'Edited in the builder', self::template( 'section-with-slot' ) );
        $this->refused( self::EDIT + [ 'preview_token' => $token ], 'changed since' );
    }

    public function testUpdateReplacesTheContentOfARowAndAModuleComponent(): void
    {
        foreach ( [ self::ROW => [ 'row', 'Row component probe' ], self::MODULE => [ 'module', 'Module component probe' ] ] as $id => [ $name, $words ] ) {
            $new = str_replace( $words, "Changed {$name}", self::template( $name ) );
            $r   = $this->apply( [ 'action' => 'update', 'component_id' => $id, 'content' => $new ] );
            $this->assertTrue( $r['changed'] );
            $this->assertSame( $new, $this->layoutContent( $id ) );
        }
    }

    public function testRulesAndTheGateRefuseWithoutSaving(): void
    {
        $c = self::template( 'section-with-slot' );
        $removed = (string) preg_replace( '/<!-- wp:divi\/global-slot .*?\/-->/', '', $c );
        $preview = $this->tool->run( [ 'action' => 'update', 'component_id' => 301, 'content' => $removed, 'dry_run' => true ] );
        $this->assertFalse( $preview['valid'] );
        $this->assertArrayNotHasKey( 'preview_token', $preview );
        $this->assertStringContainsString( 'Slot', (string) json_encode( $preview['violations'] ) );
        $css = str_replace( '"syncNodeId":"fc2c5484', '"css":{"desktop":{"value":{"freeForm":"a{b:c}"}}},"syncNodeId":"fc2c5484', $c );
        $preview = $this->tool->run( [ 'action' => 'update', 'component_id' => 301, 'content' => $css, 'dry_run' => true ] );
        $this->assertFalse( $preview['valid'] );
        $this->assertStringContainsString( 'CUSTOM_CSS_NOT_ALLOWED', (string) json_encode( $preview['violations'] ) );
        $this->assertArrayNotHasKey( 'preview_token', $preview );
    }

    public function testAComponentMayNotContainItself(): void
    {
        $c    = self::template( 'nested' );
        $self = str_replace( '"globalModule":"229387"', '"globalModule":"304"', $c );
        $preview = $this->tool->run( [ 'action' => 'update', 'component_id' => 304, 'content' => $self, 'dry_run' => true ] );
        $this->assertFalse( $preview['valid'] );
        $this->assertStringContainsString( 'contain itself', (string) json_encode( $preview['violations'] ) );
    }

    public function testOnlyGlobalComponentsCanBeReadOrChanged(): void
    {
        foreach ( [ 305, 5, 201, 9999 ] as $id ) {
            $this->refused( [ 'action' => 'get', 'component_id' => $id ], 'not a Divi component' );
        }
    }

    public function testDivisLibraryPermissionsAreRequired(): void
    {
        $GLOBALS['__divi_role_allowed'] = false;
        $this->refused( [ 'action' => 'get', 'component_id' => 301 ], 'permission' );
        unset( $GLOBALS['__divi_role_allowed'] );
        $GLOBALS['__wp_caps']['edit_post'] = false;
        $GLOBALS['__wp_can'] = false;
        $this->refused( [ 'action' => 'get', 'component_id' => 301 ], 'permission' );
    }

    public function testGetNamesTheBlocksThatTakeTheirContentFromEachPage(): void
    {
        $this->assertSame( [], $this->tool->run( [ 'action' => 'get', 'component_id' => 301 ] )['own_content_per_page'] );
        $GLOBALS['__wp_posts'][301]->post_content = str_replace( '"syncNodeId":"f3d2ccb0', '"localChildren":true,"syncNodeId":"f3d2ccb0', self::template( 'section-with-slot' ) );
        $r = $this->tool->run( [ 'action' => 'get', 'component_id' => 301 ] );
        $this->assertSame( 'divi/row', $r['own_content_per_page'][0]['block'] );
        $this->assertSame( ComponentWriter::INNER_NOTE, $r['warning'] );
    }

    public function testAReachTooBigToListSaysSo(): void
    {
        $rows = [];
        for ( $i = 1000; $i <= 1000 + ComponentUsage::MAX_ROWS; $i++ ) {
            $rows[] = [ 'ID' => $i, 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => "P{$i}" ];
        }
        $big = ( new ComponentUsage( static fn (): array => $rows ) )->of( 301 );
        $this->assertTrue( $big['truncated'] );
        $this->assertSame( ComponentUsage::MAX_ROWS, $big['total'] );
        $this->assertFalse( ( new ComponentUsage( static fn (): array => array_slice( $rows, 0, 3 ) ) )->of( 301 )['truncated'] );
    }

    public function testWithoutDivisLibraryPermissionEveryIdAnswersAlike(): void
    {
        $GLOBALS['__divi_role_allowed'] = false;
        foreach ( [ 301, 305, 5, 9999 ] as $id ) {
            $this->refused( [ 'action' => 'get', 'component_id' => $id ], 'permission' );
        }
    }

    public function testSuggestionModeRefusesTheSave(): void
    {
        $token = $this->tool->run( self::EDIT + [ 'dry_run' => true ] )['preview_token'];
        $GLOBALS['__wp_options']['ai_editor_divi5_suggestion_mode'] = '1';
        $this->refused( self::EDIT + [ 'preview_token' => $token ], 'Suggestion mode' );
    }

    public function testADivi4ComponentIsRefused(): void
    {
        $GLOBALS['__wp_posts'][303]->post_content = '[et_pb_text]old[/et_pb_text]';
        $this->refused( [ 'action' => 'get', 'component_id' => 303 ], 'older Divi 4 format' );
    }

    public function testAComponentTooLargeToUndoIsNotChanged(): void
    {
        $this->assertSame( \AiEditorDivi5\WP\PageHistory::MAX_BYTES, ComponentWriter::MAX_UNDO_BYTES );
        $big = str_replace( 'Some body text', str_repeat( 'a', ComponentWriter::MAX_UNDO_BYTES ), self::template( 'section-with-slot' ) );
        $r   = $this->tool->run( [ 'action' => 'update', 'component_id' => 301, 'content' => $big, 'dry_run' => true ] );
        $this->assertFalse( $r['valid'] );
        $this->assertArrayNotHasKey( 'preview_token', $r );
    }

    public function testBadArgumentsAreRejectedNotCast(): void
    {
        $this->refused( [ 'component_id' => 301 ], '"action" is required.' );
        $this->refused( [ 'action' => 'delete', 'component_id' => 301 ], '"action" must be' );
        $this->refused( [ 'action' => 'get' ], '"component_id" is required.' );
        $this->refused( [ 'action' => 'get', 'component_id' => '301' ], '"component_id" must be an integer.' );
        $this->refused( [ 'action' => 'update', 'component_id' => 301 ], '"content" is required.' );
        $this->refused( [ 'action' => 'edit', 'component_id' => 301, 'find' => 'a' ], '"replace" is required' );
        $this->refused( self::EDIT + [ 'dry_run' => 'yes' ], '"dry_run" must be true or false.' );
    }

    public function testItIsRegisteredOutsideTheChatGptSpec(): void
    {
        $this->assertContains( 'manage_component', array_map( static fn ( $t ) => $t->name(), \AiEditorDivi5\Pro\Tools::all() ) );
        $this->assertContains( 'manage_component', ProOpenApi::MCP_REST_ONLY );
        $this->assertArrayHasKey( ComponentContentKind::NAME, \AiEditorDivi5\Pro\Batch\Batches::kinds() );
        $this->assertSame( 'edit_others_pages', $this->tool->capability() );
        $this->assertLessThanOrEqual( 300, strlen( $this->tool->definition()['description'] ) );
    }
}
