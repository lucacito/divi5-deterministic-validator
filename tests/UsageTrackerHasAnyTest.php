<?php

declare(strict_types=1);

namespace Divi5Validator\Tests;

use AiEditorDivi5\WP\AdminPage;
use AiEditorDivi5\WP\UsageTracker;
use Divi5Validator\Tests\Support\FakeUsageDb;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/AdminFormShims.php';
require_once __DIR__ . '/../wp-plugin/src/UsageTracker.php';
require_once __DIR__ . '/../wp-plugin/src/AdminPage.php';

/**
 * "Has any request ever been recorded?" is answered by one cheap row probe, never by the full COUNT with GROUP BY
 * (the usage table is never pruned, so the summary grows with the site).
 */
final class UsageTrackerHasAnyTest extends TestCase
{
    protected function tearDown(): void
    {
        $GLOBALS['wpdb'] = null;
    }

    public function testRowsPresentIsTrue(): void
    {
        $GLOBALS['wpdb'] = new FakeUsageDb( 4 );
        $this->assertTrue( UsageTracker::hasAny() );
    }

    public function testAnEmptyTableIsFalse(): void
    {
        $GLOBALS['wpdb'] = new FakeUsageDb( 0 );
        $this->assertFalse( UsageTracker::hasAny() );
    }

    public function testAMissingTableIsFalseNotAnError(): void
    {
        $GLOBALS['wpdb'] = new FakeUsageDb( 9, true );
        $this->assertFalse( UsageTracker::hasAny() );
    }

    public function testItAsksForOneRowOnTheUsageTable(): void
    {
        $db              = new FakeUsageDb( 1 );
        $GLOBALS['wpdb'] = $db;
        UsageTracker::hasAny();
        $this->assertSame( 'SELECT 1 FROM wp_ai_editor_divi5_usage LIMIT 1', $db->lastVarSql );
        $this->assertSame( 0, $db->summaryQueries );
    }

    public function testTheConnectDecisionNeverRunsTheSummary(): void
    {
        foreach ( [ 0, 5 ] as $total ) {
            $db              = new FakeUsageDb( $total );
            $GLOBALS['wpdb'] = $db;
            $this->assertSame( $total > 0, AdminPage::everConnected() );
            $this->assertSame( 0, $db->summaryQueries, 'everConnected must not run the COUNT with GROUP BY' );
            $this->assertSame( 1, $db->queries );
        }
    }

    public function testTheDefaultTabRuleIsUnchanged(): void
    {
        $this->assertSame( 'connect', AdminPage::defaultTab( false ), 'no request recorded (or the log was cleared): connect' );
        $this->assertSame( 'dashboard', AdminPage::defaultTab( true ) );
    }

    public function testNoAdminCodeAsksTheSummaryJustToKnowIfAnythingWasRecorded(): void
    {
        $src = (string) file_get_contents( __DIR__ . '/../wp-plugin/src/AdminPage.php' );
        $this->assertSame( 1, substr_count( $src, 'UsageTracker::getSummary()' ), 'the Dashboard computes the summary once per request' );
        $this->assertStringNotContainsString( "getSummary()['total']", $src );
    }
}
