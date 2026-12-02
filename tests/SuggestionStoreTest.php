<?php

declare(strict_types=1);

namespace Divi5Validator\Tests;

use AiEditorDivi5\WP\SuggestionStore;
use AiEditorDivi5\WP\SuggestionTable;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/FakeWpdb.php';
require_once __DIR__ . '/WpRestShims.php';
require_once __DIR__ . '/../wp-plugin/src/autoload.php';

final class SuggestionStoreTest extends TestCase
{
    private static function hash( string $seed = 'a' ): string
    {
        return hash( 'sha256', $seed );
    }

    protected function setUp(): void
    {
        $GLOBALS['wpdb'] = new FakeWpdb();
        $GLOBALS['wpdb']->createSuggestionTable();
        $GLOBALS['__wp_options']    = [ SuggestionTable::DB_VERSION_OPTION => SuggestionTable::DB_VERSION ];
        $GLOBALS['__wp_transients'] = [];
    }

    protected function tearDown(): void
    {
        $GLOBALS['wpdb']            = null;
        $GLOBALS['__wp_options']    = [];
        $GLOBALS['__wp_transients'] = [];
    }

    public function testAddAndReadBack(): void
    {
        $r = SuggestionStore::add( 7, 5, 'update_page_layout', self::hash(), 'NEW CONTENT', [ 'text_changes' => 2 ] );
        $this->assertTrue( $r['ok'] );
        $row = SuggestionStore::get( $r['id'] );
        $this->assertSame( 'NEW CONTENT', $row['content'] );
        $this->assertSame( 'pending', $row['status'] );
        $this->assertSame( 5, $row['page_id'] );
        $this->assertSame( 7, $row['created_by'] );
        $this->assertSame( [ 'text_changes' => 2 ], $row['summary'] );
        $this->assertSame( hash( 'sha256', 'NEW CONTENT' ), $row['content_hash'] );
        $this->assertSame( 1, SuggestionStore::pendingCount() );
    }

    public function testTheListingNeverCarriesTheContent(): void
    {
        SuggestionStore::add( 7, 5, 't', self::hash(), 'SECRET CONTENT', [] );
        $this->assertArrayNotHasKey( 'content', SuggestionStore::pending()[0] );
    }

    public function testANewerSuggestionForTheSamePageAndProposerReplacesTheOlder(): void
    {
        $a = SuggestionStore::add( 7, 5, 't', self::hash(), 'ONE', [] );
        $b = SuggestionStore::add( 7, 5, 't', self::hash(), 'TWO', [] );
        $this->assertNull( SuggestionStore::get( $a['id'] ) );
        $this->assertSame( 'TWO', SuggestionStore::get( $b['id'] )['content'] );
        $this->assertSame( 1, SuggestionStore::pendingCount() );
        SuggestionStore::add( 8, 5, 't', self::hash(), 'OTHER USER', [] );
        SuggestionStore::add( 7, 6, 't', self::hash(), 'OTHER PAGE', [] );
        $this->assertSame( 3, SuggestionStore::pendingCount() );
    }

    public function testDecidingIsACompareAndSet(): void
    {
        $id = SuggestionStore::add( 7, 5, 't', self::hash(), 'X', [] )['id'];
        $this->assertTrue( SuggestionStore::decide( $id, SuggestionStore::APPROVED, 1 ) );
        $this->assertFalse( SuggestionStore::decide( $id, SuggestionStore::REJECTED, 2 ), 'a decided suggestion cannot be decided again' );
        $row = SuggestionStore::get( $id );
        $this->assertSame( 'approved', $row['status'] );
        $this->assertSame( 1, $row['decided_by'] );
        $this->assertNotNull( $row['decided_at'] );
        $this->assertSame( 0, SuggestionStore::pendingCount() );
        $this->assertSame( [ $id ], array_column( SuggestionStore::decided(), 'id' ) );
    }

    public function testOnlyRealDecisionsAreAccepted(): void
    {
        $id = SuggestionStore::add( 7, 5, 't', self::hash(), 'X', [] )['id'];
        $this->assertFalse( SuggestionStore::decide( $id, 'pending', 1 ) );
        $this->assertFalse( SuggestionStore::decide( $id, 'whatever', 1 ) );
        $this->assertFalse( SuggestionStore::decide( 9999, SuggestionStore::REJECTED, 1 ) );
        $this->assertSame( 'pending', SuggestionStore::get( $id )['status'] );
    }

    public function testAFullQueueRefusesLoudlyAndDropsNothing(): void
    {
        for ( $page = 1; $page <= SuggestionStore::MAX_PENDING; $page++ ) {
            $this->assertTrue( SuggestionStore::add( 7, $page, 't', self::hash(), 'C' . $page, [] )['ok'] );
        }
        $r = SuggestionStore::add( 7, 999, 't', self::hash(), 'ONE TOO MANY', [] );
        $this->assertFalse( $r['ok'] );
        $this->assertSame( SuggestionStore::TOO_MANY, $r['code'] );
        $this->assertSame( SuggestionStore::MAX_PENDING, SuggestionStore::pendingCount() );
        // Replacing an existing page's suggestion still works when the queue is full.
        $this->assertTrue( SuggestionStore::add( 7, 1, 't', self::hash(), 'REPLACED', [] )['ok'] );
    }

    public function testTooLargeAndBadInputsAreRefused(): void
    {
        $this->assertSame( SuggestionStore::TOO_LARGE, SuggestionStore::add( 7, 5, 't', self::hash(), str_repeat( 'x', SuggestionStore::MAX_BYTES + 1 ), [] )['code'] );
        $this->assertSame( SuggestionStore::STORE_FAILED, SuggestionStore::add( 0, 5, 't', self::hash(), 'X', [] )['code'] );
        $this->assertSame( SuggestionStore::STORE_FAILED, SuggestionStore::add( 7, 0, 't', self::hash(), 'X', [] )['code'] );
        $this->assertSame( SuggestionStore::STORE_FAILED, SuggestionStore::add( 7, 5, 't', 'not-a-hash', 'X', [] )['code'] );
        $this->assertSame( 0, SuggestionStore::pendingCount() );
    }

    public function testDecidedRowsAreTrimmedToTheNewestFifty(): void
    {
        for ( $i = 1; $i <= SuggestionStore::MAX_DECIDED + 5; $i++ ) {
            $id = SuggestionStore::add( 7, $i, 't', self::hash(), 'C' . $i, [] )['id'];
            SuggestionStore::decide( $id, SuggestionStore::REJECTED, 1 );
        }
        $this->assertCount( SuggestionStore::MAX_DECIDED, SuggestionStore::decided( SuggestionStore::MAX_DECIDED ) );
    }

    public function testAMissingTableIsNotAFatal(): void
    {
        $GLOBALS['wpdb']         = new FakeWpdb();
        $GLOBALS['__wp_options'] = [];
        $this->assertSame( 0, SuggestionStore::pendingCount() );
        $this->assertSame( [], SuggestionStore::pending() );
        $this->assertNull( SuggestionStore::get( 1 ) );
        $this->assertSame( SuggestionStore::STORE_FAILED, SuggestionStore::add( 7, 5, 't', self::hash(), 'X', [] )['code'] );
    }
}
