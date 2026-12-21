<?php

declare(strict_types=1);

namespace Divi5Validator\Tests;

use AiEditorDivi5\WP\AddOnNote;
use AiEditorDivi5\WP\AddOnSignals;
use AiEditorDivi5\WP\UsageTracker;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../wp-plugin/src/UsageTracker.php';
require_once __DIR__ . '/../wp-plugin/src/AddOnNote.php';
require_once __DIR__ . '/../wp-plugin/src/AddOnSignals.php';
require_once __DIR__ . '/../wp-plugin/src/ProductGateway.php';
require_once __DIR__ . '/../wp-plugin/src/WooProductGateway.php';
require_once __DIR__ . '/../wp-plugin/src/ComponentReader.php';

/** What the card knows about the person: counts from the usage log and three read-only site checks. */
final class AddOnSignalsTest extends TestCase
{
    private const NOW = 1_800_000_000;

    protected function setUp(): void
    {
        $GLOBALS['__wp_transients'] = [];
    }

    protected function tearDown(): void
    {
        $GLOBALS['wpdb'] = null;
    }

    public function testShopNeedsTheShopAndAProductRead(): void
    {
        $this->assertFalse( AddOnSignals::fromCounts( [ 'list_products' => 4 ], 0, 0, false, false, false, false )['shop'] );
        $this->assertTrue( AddOnSignals::fromCounts( [ 'get_product' => 1 ], 0, 0, true, false, false, false )['shop'] );
        $this->assertFalse( AddOnSignals::fromCounts( [], 0, 0, true, false, false, false )['shop'] );
    }

    public function testFieldsStylesAndCreatedComeFromTheirOwnEndpoints(): void
    {
        $s = AddOnSignals::fromCounts( [ 'custom_fields' => 2, 'list_global_styles' => 1, 'create_page' => 5 ], 0, 0, false, false, false, false );
        $this->assertTrue( $s['fields'] );
        $this->assertTrue( $s['styles'] );
        $this->assertSame( 5, $s['created_pages'] );
        $none = AddOnSignals::fromCounts( [], 0, 0, false, false, false, false );
        $this->assertFalse( $none['fields'] );
        $this->assertFalse( $none['styles'] );
        $this->assertSame( 0, $none['created_pages'] );
    }

    public function testTheRestPassesThroughUnderTheChoosersKeys(): void
    {
        $s = AddOnSignals::fromCounts( [], 4, 6, false, true, true, true );
        $this->assertSame( 4, $s['text_pages'] );
        $this->assertSame( 6, $s['edited_pages'] );
        $this->assertTrue( $s['components'] );
        $this->assertTrue( $s['menu'] );
        $this->assertTrue( $s['active'] );
    }

    public function testNothingKnownGivesTheDefaultText(): void
    {
        $signals = AddOnSignals::fromCounts( [], 0, 0, false, false, false, false );
        $this->assertSame( 'default', AddOnNote::choose( $signals, '', self::NOW ) );
    }

    public function testASubMenuIsAnItemWithAParent(): void
    {
        $flat   = [ (object) [ 'menu_item_parent' => '0' ], (object) [ 'menu_item_parent' => 0 ] ];
        $nested = [ (object) [ 'menu_item_parent' => '0' ], (object) [ 'menu_item_parent' => '12' ] ];
        $this->assertFalse( AddOnSignals::subMenuIn( [ 'a' ], static fn() => $flat ) );
        $this->assertTrue( AddOnSignals::subMenuIn( [ 'a' ], static fn() => $nested ) );
    }

    public function testBadMenuAnswersAreNoSignalNotAnError(): void
    {
        $this->assertFalse( AddOnSignals::subMenuIn( new \WP_Error( 'x', 'y' ), static fn() => [] ) );
        $this->assertFalse( AddOnSignals::subMenuIn( [], static fn() => [] ) );
        $this->assertFalse( AddOnSignals::subMenuIn( [ 'a' ], static fn() => false ) );
        $this->assertFalse( AddOnSignals::subMenuIn( [ 'a' ], static fn() => new \WP_Error( 'x', 'y' ) ) );
    }

    public function testComponentsAreOneOrMoreFound(): void
    {
        $this->assertFalse( AddOnSignals::componentsIn( null ) );
        $this->assertFalse( AddOnSignals::componentsIn( [ 'components' => [], 'truncated' => false ] ) );
        $this->assertTrue( AddOnSignals::componentsIn( [ 'components' => [ [ 'id' => 3 ] ], 'truncated' => false ] ) );
    }

    public function testEndpointCountsReadOnlyGoodRowsAndGroupThem(): void
    {
        $db = new class {
            public string $prefix = 'wp_';
            public string $sql = '';
            public function get_results( string $sql, $output = null ): array
            {
                $this->sql = $sql;
                return [ [ 'endpoint' => 'create_page', 'n' => '4' ], [ 'endpoint' => 'custom_fields', 'n' => '1' ] ];
            }
        };
        $GLOBALS['wpdb'] = $db;
        $this->assertSame( [ 'create_page' => 4, 'custom_fields' => 1 ], UsageTracker::endpointCounts() );
        $this->assertStringContainsString( 'wp_ai_editor_divi5_usage', $db->sql );
        $this->assertStringContainsString( "result IN ('valid','read')", $db->sql );
        $this->assertStringContainsString( 'GROUP BY endpoint', $db->sql );
    }

    public function testDistinctPagesBindsTheEndpointsAndCountsSavedWorkOnly(): void
    {
        $db = new class {
            public string $prefix = 'wp_';
            public string $sql = '';
            public array $args = [];
            public function prepare( string $sql, ...$args ): string
            {
                $this->args = $args;
                return vsprintf( str_replace( '%s', "'%s'", $sql ), $args );
            }
            public function get_var( string $sql ): string
            {
                $this->sql = $sql;
                return '5';
            }
        };
        $GLOBALS['wpdb'] = $db;
        $this->assertSame( 5, UsageTracker::distinctPages( [ 'edit_content', 'edit_page' ] ) );
        $this->assertSame( [ 'edit_content', 'edit_page' ], $db->args );
        $this->assertStringContainsString( 'COUNT(DISTINCT page_id)', $db->sql );
        $this->assertStringContainsString( "result = 'valid'", $db->sql );
        $this->assertStringContainsString( 'page_id IS NOT NULL', $db->sql );
        $this->assertSame( 0, UsageTracker::distinctPages( [] ) );
    }

    public function testNoDatabaseOrAnErrorGivesZeroNotAWarning(): void
    {
        $GLOBALS['wpdb'] = null;
        $this->assertSame( [], UsageTracker::endpointCounts() );
        $this->assertSame( 0, UsageTracker::distinctPages( [ 'edit_page' ] ) );
        $GLOBALS['wpdb'] = new class {
            public string $prefix = 'wp_';
            public function get_results( string $sql, $output = null ) { return null; }
            public function prepare( string $sql, ...$args ): string { return $sql; }
            public function get_var( string $sql ) { return null; }
        };
        $this->assertSame( [], UsageTracker::endpointCounts() );
        $this->assertSame( 0, UsageTracker::distinctPages( [ 'edit_page' ] ) );
    }

    public function testGatherWithoutADatabaseIsTheEmptyShape(): void
    {
        $GLOBALS['wpdb'] = null;
        $s = AddOnSignals::gather();
        $this->assertFalse( $s['shop'] );
        $this->assertFalse( $s['fields'] );
        $this->assertFalse( $s['styles'] );
        $this->assertSame( 0, $s['text_pages'] );
        $this->assertSame( 0, $s['edited_pages'] );
        $this->assertSame( 0, $s['created_pages'] );
        $this->assertSame( 'default', AddOnNote::choose( $s, '', self::NOW ) );
    }

    public function testGatherCachesTheTwoSiteChecks(): void
    {
        $GLOBALS['wpdb'] = null;
        AddOnSignals::gather();
        $this->assertSame( '0', $GLOBALS['__wp_transients']['aied_note_components'] ?? null );
        $this->assertSame( '0', $GLOBALS['__wp_transients']['aied_note_menu'] ?? null );
        $GLOBALS['__wp_transients']['aied_note_menu'] = '1';
        $this->assertTrue( AddOnSignals::gather()['menu'] );
    }

    public function testSourceHasNoWordPro(): void
    {
        $src = (string) file_get_contents( dirname( __DIR__ ) . '/wp-plugin/src/AddOnSignals.php' );
        $this->assertSame( 0, preg_match( '/\bPro\b/i', $src ) );
    }
}
