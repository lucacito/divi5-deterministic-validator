<?php

declare(strict_types=1);

namespace Divi5Validator\Tests;

use AiEditorDivi5\WP\ConnectStatus;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../wp-plugin/src/ConnectStatus.php';

/** Evidence for the Connect screen: has an assistant really reached this site since the screen opened? */
final class ConnectStatusTest extends TestCase
{
    public function testWaitingWhenNothingIsNew(): void
    {
        $s = ConnectStatus::state(7, ['id' => 7, 'endpoint' => 'list_pages', 'client' => 'Claude Desktop', 'age' => 900], ['a'], [['family' => 'a', 'app' => 'Claude', 'user' => 'U', 'since' => 1]]);
        $this->assertSame('waiting', $s['state']);
    }

    public function testANewerSuccessfulRowMeansConnected(): void
    {
        $s = ConnectStatus::state(7, ['id' => 8, 'endpoint' => 'list_pages', 'client' => 'Claude Desktop', 'age' => 2], [], []);
        $this->assertSame(['state' => 'connected', 'row_id' => 8, 'client' => 'Claude Desktop', 'endpoint' => 'list_pages', 'app' => ''], $s);
    }

    public function testARowAfterAClearedLogStillCounts(): void
    {
        $this->assertSame('connected', ConnectStatus::state(40, ['id' => 1, 'endpoint' => 'list_pages', 'client' => 'Claude Desktop', 'age' => 1], [], [])['state']);
    }

    public function testANewFamilyMeansSignedInNotConnected(): void
    {
        $s = ConnectStatus::state(0, null, ['a'], [
            ['family' => 'a', 'app' => 'Old', 'user' => 'U', 'since' => 1],
            ['family' => 'b', 'app' => 'Claude', 'user' => 'U', 'since' => 5],
        ]);
        $this->assertSame('signed_in', $s['state']);
        $this->assertSame('Claude', $s['app']);
        $this->assertSame(0, $s['row_id']);
    }

    public function testTheNewestNewFamilyNamesTheApp(): void
    {
        $s = ConnectStatus::state(0, null, [], [
            ['family' => 'a', 'app' => 'Older', 'user' => 'U', 'since' => 1],
            ['family' => 'b', 'app' => 'Newer', 'user' => 'U', 'since' => 9],
        ]);
        $this->assertSame('Newer', $s['app']);
    }

    public function testAKnownFamilyRotatingIsStillWaiting(): void
    {
        $this->assertSame('waiting', ConnectStatus::state(0, null, ['a'], [['family' => 'a', 'app' => 'Claude', 'user' => 'U', 'since' => 99]])['state']);
    }

    public function testConnectedWinsOverSignedIn(): void
    {
        $s = ConnectStatus::state(1, ['id' => 2, 'endpoint' => 'x', 'client' => 'C', 'age' => 1], [], [['family' => 'b', 'app' => 'Claude', 'user' => 'U', 'since' => 5]]);
        $this->assertSame('connected', $s['state']);
    }

    public function testFamiliesAreValidated(): void
    {
        $ok = str_repeat('a', 32);
        $this->assertSame([$ok], ConnectStatus::sanitizeFamilies([$ok, 'nope', 5, str_repeat('g', 32), ['x']]));
        $this->assertSame([], ConnectStatus::sanitizeFamilies('x'));
        $this->assertCount(50, ConnectStatus::sanitizeFamilies(array_fill(0, 80, $ok)));
    }

    public function testBaselineRecordsTheNewestRowAndEveryFamily(): void
    {
        $b = ConnectStatus::baseline(['id' => 12, 'endpoint' => 'x', 'client' => '', 'age' => 1], [
            ['family' => 'a', 'app' => 'A', 'user' => 'U', 'since' => 1],
            ['family' => 'b', 'app' => 'B', 'user' => 'U', 'since' => 2],
        ]);
        $this->assertSame(['row_id' => 12, 'families' => ['a', 'b']], $b);
        $this->assertSame(['row_id' => 0, 'families' => []], ConnectStatus::baseline(null, []));
    }
}
