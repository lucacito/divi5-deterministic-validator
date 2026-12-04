<?php

declare(strict_types=1);

namespace AiEditorDivi5\Pro\Tests;

use AiEditorDivi5\Pro\Design\Design;
use AiEditorDivi5\Pro\SuggestionGate;
use AiEditorDivi5\Pro\ThemeBuilder\LayoutWriter;
use AiEditorDivi5\Pro\Tools\EditThemeLayout;
use AiEditorDivi5\Pro\Tools\FindReplaceSite;
use AiEditorDivi5\Pro\Tools\SwitchDesign;
use AiEditorDivi5\Pro\Tools\UpdateThemeLayout;
use AiEditorDivi5\WP\ImageTokens;
use AiEditorDivi5\WP\SectionRecipes;
use AiEditorDivi5\WP\SuggestionMode;
use AiEditorDivi5\WP\SuggestionService;
use AiEditorDivi5\WP\SuggestionStore;
use AiEditorDivi5\WP\SuggestionTable;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/ThemeLayoutFixture.php';
require_once __DIR__ . '/WpSiteShims.php';

/**
 * Suggestion mode for the Pro tools that change the content of existing pages and layouts (SuggestionGate): with the mode on,
 * a page's change is checked and HELD (nothing written, no batch), a header, footer or body is refused, and an approved
 * suggestion is the same content a normal run would have saved.
 */
final class SuggestionGateTest extends TestCase
{
    use ThemeLayoutFixture;

    private int $now = 1000000;

    private static function text( string $word ): string
    {
        return '<!-- wp:divi/placeholder --><!-- wp:divi/section {"builderVersion":"5.14.0"} --><!-- wp:divi/row {"builderVersion":"5.14.0"} --><!-- wp:divi/column {"module":{"advanced":{"type":{"desktop":{"value":"4_4"}}}},"builderVersion":"5.14.0"} --><!-- wp:divi/heading {"title":{"innerContent":{"desktop":{"value":"' . $word . '"}}},"builderVersion":"5.14.0"} /--><!-- /wp:divi/column --><!-- /wp:divi/row --><!-- /wp:divi/section --><!-- /wp:divi/placeholder -->';
    }

    private static function designed( string $language, string $kit ): string
    {
        $d    = Design::make( $language, $kit );
        $body = '';
        foreach ( [ 'pricing-three-tier', 'faq-accordion' ] as $r ) {
            $body .= ImageTokens::resolve( (string) SectionRecipes::rawMarkup( $r ), '' );
        }
        $page = SectionRecipes::resolveMarkup( '<!-- wp:divi/placeholder -->' . $body . '<!-- /wp:divi/placeholder -->', $d->language, $d->kit );
        self::assertIsString( $page );

        return $page;
    }

    protected function setUp(): void
    {
        $this->setUpThemeBuilder();
        $GLOBALS['wpdb']->createSuggestionTable();
        $GLOBALS['__wp_options'][ SuggestionTable::DB_VERSION_OPTION ] = SuggestionTable::DB_VERSION;
        $GLOBALS['__wp_transients']                                    = [];
        $GLOBALS['__wp_current_user_id']                               = 7;
        $GLOBALS['__wp_caps']['edit_posts']                            = true;
        foreach ( [ 11, 12 ] as $id ) {
            $this->themePost( $id, 'page', 'publish', [ '_et_pb_use_divi_5' => 'on' ], self::text( 'Hello AIED-OLD world' ) );
        }
        $this->themePost( 31, 'page', 'publish', [ '_et_pb_use_divi_5' => 'on' ], self::designed( 'editorial', 'quiet-solid' ) );
        $this->themePost( 32, 'page', 'draft', [ '_et_pb_use_divi_5' => 'on' ], self::designed( 'editorial', 'quiet-solid' ) );
        $GLOBALS['__wp_posts'][201]->post_content = self::text( 'Header AIED-OLD' );
        $GLOBALS['__wp_posts'][202]->post_content = self::text( 'Footer AIED-OLD' );
        $GLOBALS['__wp_posts'][5]->post_content   = '';
    }

    protected function tearDown(): void
    {
        unset( $GLOBALS['__wp_current_user_id'] );
        $this->tearDownThemeBuilder();
    }

    private function modeOn( bool $on = true ): void
    {
        SuggestionMode::set( $on );
    }

    /** @param array<string,mixed> $args @return array<string,mixed> */
    private function twoStep( object $tool, array $args ): array
    {
        $p = $tool->run( $args + [ 'dry_run' => true ] );
        $this->assertArrayHasKey( 'token', $p );

        return $tool->run( $args + [ 'token' => $p['token'] ] );
    }

    private function findReplace(): FindReplaceSite
    {
        return new FindReplaceSite( $this->log, null, fn (): int => $this->now );
    }

    private function switcher(): SwitchDesign
    {
        return new SwitchDesign( $this->log, null, fn (): int => $this->now );
    }

    /** @return array<string,mixed> */
    private function switchArgs(): array
    {
        return [ 'page_ids' => [ 31, 32 ], 'from_language' => 'editorial', 'from_kit' => 'quiet-solid', 'to_language' => 'luxe', 'to_kit' => 'gilt-hairline' ];
    }

    // ---- the gate ----------------------------------------------------------------------

    public function testTheGateIsOffByDefaultAndHoldsNothing(): void
    {
        $this->assertFalse( SuggestionGate::active() );
        $this->assertNull( SuggestionGate::hold( 11, 'find_replace_site', self::text( 'x' ) ) );
        $this->assertSame( 0, SuggestionStore::pendingCount() );
    }

    public function testWithTheModeOnTheGateHoldsOneSuggestionForTheStoredPage(): void
    {
        $this->modeOn();
        $this->assertTrue( SuggestionGate::active() );
        $held = SuggestionGate::hold( 11, 'find_replace_site', self::text( 'Hello AIED-NEW world' ) );
        $this->assertSame( SuggestionGate::REASON_HELD, $held['reason'] );
        $this->assertGreaterThan( 0, $held['suggestion_id'] );
        $this->assertSame( 1, SuggestionStore::pendingCount() );
        $this->assertSame( self::text( 'Hello AIED-OLD world' ), $GLOBALS['__wp_posts'][11]->post_content, 'holding writes nothing' );
    }

    // ---- find_replace_site -------------------------------------------------------------

    public function testFindReplaceHoldsPagesAndRefusesLayoutsWithTheModeOn(): void
    {
        $this->modeOn();
        $r = $this->twoStep( $this->findReplace(), [ 'find' => 'AIED-OLD', 'replace' => 'AIED-NEW', 'scope' => 'all' ] );

        $this->assertFalse( $r['changed'] );
        $this->assertSame( 0, $r['replaced_in'] );
        $this->assertSame( [ 'held' => 2, 'refused' => 2 ], $r['suggestion_mode'] );
        $this->assertStringContainsString( 'Suggestion mode is on', $r['message'] );
        $reasons = [];
        foreach ( $r['skipped'] as $row ) {
            $reasons[ $row['id'] ] = $row['reason'];
        }
        $this->assertSame( SuggestionGate::REASON_HELD, $reasons[11] );
        $this->assertSame( SuggestionGate::REASON_HELD, $reasons[12] );
        $this->assertSame( SuggestionGate::REASON_UNSUPPORTED, $reasons[201] );
        $this->assertSame( SuggestionGate::REASON_UNSUPPORTED, $reasons[202] );
        $this->assertSame( 2, SuggestionStore::pendingCount() );
        $this->assertSame( [], $this->repo->rows, 'nothing was written, so there is no batch to undo' );
        $this->assertSame( 0, $GLOBALS['__wp_update_calls'] );
        $this->assertSame( self::text( 'Header AIED-OLD' ), $this->layoutContent( 201 ) );
        $this->assertSame( self::text( 'Hello AIED-OLD world' ), $this->layoutContent( 11 ) );
    }

    public function testAnApprovedSuggestionSavesExactlyWhatANormalRunSaves(): void
    {
        $normal = $this->findReplace();
        $normal->run( [ 'find' => 'AIED-OLD', 'replace' => 'AIED-NEW', 'token' => $normal->run( [ 'find' => 'AIED-OLD', 'replace' => 'AIED-NEW', 'dry_run' => true ] )['token'] ] );
        $expected = $this->layoutContent( 11 );
        $this->assertSame( self::text( 'Hello AIED-NEW world' ), $expected );

        foreach ( [ 11, 12 ] as $id ) {
            $GLOBALS['__wp_posts'][ $id ]->post_content = self::text( 'Hello AIED-OLD world' );
        }
        $GLOBALS['__wp_transients'] = [];
        $this->repo->rows           = [];
        $this->modeOn();
        $r = $this->twoStep( $this->findReplace(), [ 'find' => 'AIED-OLD', 'replace' => 'AIED-NEW' ] );
        $this->assertSame( 2, $r['suggestion_mode']['held'] );
        $id = 0;
        foreach ( $r['skipped'] as $row ) {
            if ( 11 === $row['id'] ) {
                $id = $row['suggestion_id'];
            }
        }
        $this->assertGreaterThan( 0, $id );

        $done = SuggestionService::approve( $id );
        $this->assertSame( 'OK', $done['code'], $done['message'] );
        $this->assertSame( $expected, $this->layoutContent( 11 ), 'approval writes the held content, byte for byte' );
        $this->assertSame( 1, $this->historyRows( 11 ), 'and keeps one undo snapshot' );
    }

    public function testAPageEditedAfterTheHoldMakesTheSuggestionStaleInsteadOfOverwritingIt(): void
    {
        $this->modeOn();
        $r  = $this->twoStep( $this->findReplace(), [ 'find' => 'AIED-OLD', 'replace' => 'AIED-NEW' ] );
        $id = (int) array_values( array_filter( $r['skipped'], static fn ( $row ) => 11 === $row['id'] ) )[0]['suggestion_id'];
        $GLOBALS['__wp_posts'][11]->post_content = self::text( 'The owner rewrote this' );

        $done = SuggestionService::approve( $id );
        $this->assertSame( 'STALE', $done['code'], 'a changed page must not be overwritten' );
        $this->assertSame( self::text( 'The owner rewrote this' ), $this->layoutContent( 11 ) );
    }

    public function testAFullQueueRefusesInsteadOfSaving(): void
    {
        for ( $i = 0; $i < SuggestionStore::MAX_PENDING; $i++ ) {
            $this->assertTrue( SuggestionStore::add( 9, 1000 + $i, 'x', hash( 'sha256', (string) $i ), self::text( 'q' ), [] )['ok'] );
        }
        $this->modeOn();
        $r = $this->twoStep( $this->findReplace(), [ 'find' => 'AIED-OLD', 'replace' => 'AIED-NEW' ] );
        $this->assertFalse( $r['changed'] );
        $this->assertSame( [ 'held' => 0, 'refused' => 2 ], $r['suggestion_mode'] );
        foreach ( $r['skipped'] as $row ) {
            $this->assertSame( SuggestionGate::REASON_FULL, $row['reason'] );
        }
        $this->assertSame( self::text( 'Hello AIED-OLD world' ), $this->layoutContent( 11 ) );
        $this->assertSame( [], $this->repo->rows );
    }

    public function testFindReplaceIsUnchangedWithTheModeOff(): void
    {
        $r = $this->twoStep( $this->findReplace(), [ 'find' => 'AIED-OLD', 'replace' => 'AIED-NEW' ] );
        $this->assertTrue( $r['changed'] );
        $this->assertArrayNotHasKey( 'suggestion_mode', $r );
        $this->assertSame( self::text( 'Hello AIED-NEW world' ), $this->layoutContent( 11 ) );
        $this->assertSame( 0, SuggestionStore::pendingCount() );
    }

    // ---- switch_design -----------------------------------------------------------------

    public function testSwitchDesignHoldsEachPageAndApprovalEqualsTheNormalSwitch(): void
    {
        $tool = $this->switcher();
        $this->twoStep( $tool, $this->switchArgs() );
        $expected = [ 31 => $this->layoutContent( 31 ), 32 => $this->layoutContent( 32 ) ];
        $this->assertNotSame( self::designed( 'editorial', 'quiet-solid' ), $expected[31], 'a normal switch really changes the page' );

        foreach ( [ 31, 32 ] as $id ) {
            $GLOBALS['__wp_posts'][ $id ]->post_content = self::designed( 'editorial', 'quiet-solid' );
        }
        $GLOBALS['__wp_transients'] = [];
        $this->repo->rows           = [];
        $this->modeOn();

        $r = $this->twoStep( $this->switcher(), $this->switchArgs() );
        $this->assertFalse( $r['changed'] );
        $this->assertSame( 0, $r['switched'] );
        $this->assertSame( [ 'held' => 2, 'refused' => 0 ], $r['suggestion_mode'] );
        $this->assertSame( [], $this->repo->rows );
        $this->assertSame( self::designed( 'editorial', 'quiet-solid' ), $this->layoutContent( 31 ), 'nothing was saved' );

        foreach ( $r['skipped'] as $row ) {
            $this->assertSame( SuggestionGate::REASON_HELD, $row['reason'] );
            $done = SuggestionService::approve( (int) $row['suggestion_id'] );
            $this->assertSame( 'OK', $done['code'], $done['message'] );
        }
        $this->assertSame( $expected[31], $this->layoutContent( 31 ) );
        $this->assertSame( $expected[32], $this->layoutContent( 32 ) );
    }

    public function testSwitchDesignPreviewIsStillAPreviewWithTheModeOn(): void
    {
        $this->modeOn();
        $p = $this->switcher()->run( $this->switchArgs() + [ 'dry_run' => true ] );
        $this->assertTrue( $p['dry_run'] );
        $this->assertSame( 0, SuggestionStore::pendingCount(), 'a preview holds nothing' );
    }

    // ---- the layout write path ---------------------------------------------------------

    public function testAHeaderEditIsRefusedWithTheModeOnAndNothingChanges(): void
    {
        $this->modeOn();
        $before = [ $this->layoutContent( 201 ), $GLOBALS['__wp_update_calls'], $this->historyRows( 201 ), count( $this->repo->rows ), $GLOBALS['__divi_cache_clears'] ];
        try {
            ( new UpdateThemeLayout( $this->log ) )->run( [ 'layout_id' => 201, 'content' => self::otherHeader() ] );
            $this->fail( 'expected a refusal' );
        } catch ( \InvalidArgumentException $e ) {
            $this->assertSame( SuggestionGate::layoutRefusal(), $e->getMessage() );
        }
        $this->assertSame( $before, [ $this->layoutContent( 201 ), $GLOBALS['__wp_update_calls'], $this->historyRows( 201 ), count( $this->repo->rows ), $GLOBALS['__divi_cache_clears'] ] );

        try {
            ( new EditThemeLayout( $this->log ) )->run( [ 'layout_id' => 201, 'find' => 'Header AIED-OLD', 'replace' => 'x' ] );
            $this->fail( 'expected a refusal' );
        } catch ( \InvalidArgumentException $e ) {
            $this->assertStringContainsString( 'Suggestion mode is on', $e->getMessage() );
        }
        $this->assertSame( self::text( 'Header AIED-OLD' ), $this->layoutContent( 201 ) );
    }

    public function testAHeaderPreviewStillWorksWithTheModeOn(): void
    {
        $this->modeOn();
        $r = ( new UpdateThemeLayout( $this->log ) )->run( [ 'layout_id' => 201, 'content' => self::otherHeader(), 'dry_run' => true ] );
        $this->assertTrue( $r['dry_run'] );
        $this->assertSame( LayoutWriter::DRY_NOTE, $r['note'] );
    }

    public function testAHeaderEditStillWorksWithTheModeOff(): void
    {
        $r = ( new UpdateThemeLayout( $this->log ) )->run( [ 'layout_id' => 201, 'content' => self::otherHeader() ] );
        $this->assertTrue( $r['changed'] );
        $this->assertSame( self::otherHeader(), $this->layoutContent( 201 ) );
    }

    public function testTheMessagesNameTheOwnersNextStep(): void
    {
        $this->assertStringContainsString( 'Do not repeat the call', SuggestionGate::message( 2, 0 ) );
        $this->assertStringContainsString( 'turn Suggestion mode off', SuggestionGate::message( 0, 1 ) );
        $this->assertStringContainsString( 'Settings', SuggestionGate::layoutRefusal() );
    }
}
