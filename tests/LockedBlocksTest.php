<?php

declare(strict_types=1);

namespace Divi5Validator\Tests;

use AiEditorDivi5\WP\LayoutGate;
use AiEditorDivi5\WP\LockedBlocks;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../wp-plugin/src/CodePolicy.php';
require_once __DIR__ . '/../wp-plugin/src/PreservedBlocks.php';
require_once __DIR__ . '/../wp-plugin/src/LockedBlocks.php';
require_once __DIR__ . '/../wp-plugin/src/LayoutGate.php';

/**
 * Locks: a block whose Divi layer name starts with LOCK (or the padlock sign) is the owner's. A save may not change or
 * remove it, whoever makes the save (an AI, a Pro tool). The owner unlocks it by renaming the layer in Divi. A brand-new
 * page has nothing to lock, and a restore is the person's own earlier content (it never passes the gate).
 */
class LockedBlocksTest extends TestCase
{
    private const BV = '"builderVersion":"5.19.1"';

    private static function heading( string $text, string $label = '' ): string
    {
        $meta = '' === $label ? '' : '"module":{"meta":{"adminLabel":{"desktop":{"value":' . json_encode( $label ) . '}}}},';

        return '<!-- wp:divi/heading {' . $meta . '"title":{"innerContent":{"desktop":{"value":' . json_encode( $text ) . '}}},' . self::BV . '} /-->';
    }

    private static function page( string $inColumn, string $sectionLabel = '' ): string
    {
        $meta = '' === $sectionLabel ? '' : '"module":{"meta":{"adminLabel":{"desktop":{"value":' . json_encode( $sectionLabel ) . '}}}},';

        return '<!-- wp:divi/placeholder --><!-- wp:divi/section {' . $meta . self::BV . '} --><!-- wp:divi/row {' . self::BV . '} -->'
            . '<!-- wp:divi/column {"module":{"advanced":{"type":{"desktop":{"value":"4_4"}}}},' . self::BV . '} -->'
            . $inColumn
            . '<!-- /wp:divi/column --><!-- /wp:divi/row --><!-- /wp:divi/section --><!-- /wp:divi/placeholder -->';
    }

    /** @return list<string> */
    private static function codes( string $content, ?string $baseline ): array
    {
        return array_map( static fn ( $v ) => $v->code(), LayoutGate::check( $content, $baseline )->violations() );
    }

    public function testALockedBlockLeftAloneIsFine(): void
    {
        $before = self::page( self::heading( 'Price: 10', 'LOCK: price' ) . self::heading( 'Hello' ) );
        $after  = self::page( self::heading( 'Price: 10', 'LOCK: price' ) . self::heading( 'Hello there' ) );
        $this->assertSame( [], self::codes( $after, $before ) );
    }

    public function testChangingALockedBlockIsRefused(): void
    {
        $before = self::page( self::heading( 'Price: 10', 'LOCK: price' ) );
        $after  = self::page( self::heading( 'Price: 1', 'LOCK: price' ) );
        $this->assertSame( [ 'LOCKED_BLOCK_CHANGED' ], self::codes( $after, $before ) );
    }

    public function testRemovingALockedBlockIsRefused(): void
    {
        $before = self::page( self::heading( 'Price: 10', 'LOCK: price' ) . self::heading( 'Hello' ) );
        $after  = self::page( self::heading( 'Hello' ) );
        $this->assertSame( [ 'LOCKED_BLOCK_CHANGED' ], self::codes( $after, $before ) );
    }

    public function testRenamingTheLayerToUnlockItInTheSameSaveIsRefused(): void
    {
        $before = self::page( self::heading( 'Price: 10', 'LOCK: price' ) );
        $after  = self::page( self::heading( 'Price: 1', 'price' ) );
        $this->assertSame( [ 'LOCKED_BLOCK_CHANGED' ], self::codes( $after, $before ) );
    }

    public function testTheOwnerUnlocksByRenamingInDiviSoTheNextSaveMayChangeIt(): void
    {
        // The stored page no longer carries the lock (the owner renamed the layer in the builder).
        $before = self::page( self::heading( 'Price: 10', 'price' ) );
        $after  = self::page( self::heading( 'Price: 1', 'price' ) );
        $this->assertSame( [], self::codes( $after, $before ) );
    }

    public function testALockedSectionProtectsEverythingInsideIt(): void
    {
        $before = self::page( self::heading( 'Legal text' ), 'LOCK: legal' );
        $this->assertSame( [], self::codes( $before, $before ) );
        $changed = self::page( self::heading( 'Legal text, edited' ), 'LOCK: legal' );
        $this->assertSame( [ 'LOCKED_BLOCK_CHANGED' ], self::codes( $changed, $before ) );
    }

    public function testRestampingTheBuilderVersionIsNotAChange(): void
    {
        // Assistants often re-stamp builderVersion on every block; the layout diff ignores that key and so does a lock.
        $before = self::page( self::heading( 'Price: 10', 'LOCK: price' ) );
        $after  = str_replace( '5.19.1', '5.8.0', $before );
        $this->assertSame( [], self::codes( $after, $before ) );
        $changed = str_replace( 'Price: 10', 'Price: 1', $after );
        $this->assertSame( [ 'LOCKED_BLOCK_CHANGED' ], self::codes( $changed, $before ) );
    }

    public function testMovingALockedBlockUnchangedIsAllowed(): void
    {
        $before = self::page( self::heading( 'Price: 10', 'LOCK: price' ) . self::heading( 'Hello' ) );
        $after  = self::page( self::heading( 'Hello' ) . self::heading( 'Price: 10', 'LOCK: price' ) );
        $this->assertSame( [], self::codes( $after, $before ) );
    }

    public function testTheSameLockedBlockTwiceNeedsTwoCopies(): void
    {
        $lock   = self::heading( 'Terms', 'LOCK: terms' );
        $before = self::page( $lock . $lock );
        $this->assertSame( [], self::codes( self::page( $lock . $lock . $lock ), $before ) );
        $this->assertSame( [ 'LOCKED_BLOCK_CHANGED' ], self::codes( self::page( $lock ), $before ) );
    }

    public function testANewPageHasNothingToLock(): void
    {
        $this->assertSame( [], self::codes( self::page( self::heading( 'Hi', 'LOCK: new' ) ), null ) );
        $this->assertSame( [], self::codes( self::page( self::heading( 'Hi', 'LOCK: new' ) ), '' ) );
    }

    /** @return array<string, array{string, bool}> */
    public static function labels(): array
    {
        return [
            'upper with colon'   => [ 'LOCK: price', true ],
            'lower'              => [ 'lock price', true ],
            'mixed and spaced'   => [ '  Lock - legal', true ],
            'locked'             => [ 'LOCKED footer', true ],
            'padlock'            => [ "\u{1F512} Prices", true ],
            'just the word'      => [ 'LOCK', true ],
            'a company name'     => [ 'Lockheed Martin logos', false ],
            'word inside'        => [ 'Block of text', false ],
            'later in the label' => [ 'Pricing LOCK', false ],
            'unlock'             => [ 'unlock me', false ],
            'empty'              => [ '', false ],
        ];
    }

    /** @dataProvider labels */
    public function testWhichLayerNamesLock( string $label, bool $locks ): void
    {
        $this->assertSame( $locks, LockedBlocks::isLockLabel( $label ) );
    }

    public function testTheViolationNamesTheLayerAndHowToUnlock(): void
    {
        $before = self::page( self::heading( 'Price: 10', 'LOCK: price' ) );
        $after  = self::page( self::heading( 'Price: 1', 'LOCK: price' ) );
        $v      = LayoutGate::check( $after, $before )->violations()[0];
        $this->assertStringContainsString( 'LOCK: price', $v->message() );
        $this->assertStringContainsString( 'rename the layer', $v->message() );
        $this->assertNotSame( '', $v->path() );
    }

    public function testAnUnreadableStoredPageThatCarriesALockRefusesInsteadOfLettingItThrough(): void
    {
        $broken = '<!-- wp:divi/heading {"module":{"meta":{"adminLabel":{"desktop":{"value":"LOCK: price"}}}} /-->';
        $codes  = self::codes( self::page( self::heading( 'x' ) ), $broken );
        $this->assertContains( 'LOCKED_BLOCK_CHANGED', $codes );
    }

    public function testAnUnreadableStoredPageWhoseLayerIsNamedLikeAWordStartingWithLockIsNotBlocked(): void
    {
        $broken = '<!-- wp:divi/heading {"module":{"meta":{"adminLabel":{"desktop":{"value":"Lockheed Martin logos"}}}} /-->';
        $this->assertNotContains( 'LOCKED_BLOCK_CHANGED', self::codes( self::page( self::heading( 'x' ) ), $broken ) );
    }

    public function testAnUnreadableStoredPageWithoutALockIsNotBlockedByLocks(): void
    {
        $broken = '<!-- wp:divi/heading {"nope" /-->';
        $this->assertNotContains( 'LOCKED_BLOCK_CHANGED', self::codes( self::page( self::heading( 'x' ) ), $broken ) );
    }

    public function testListsTheLockedLayersOfAPage(): void
    {
        $page = self::page( self::heading( 'a', 'LOCK: one' ) . self::heading( 'b' ), 'LOCK: two' );
        $this->assertSame( [ 'LOCK: two', 'LOCK: one' ], LockedBlocks::labels( $page ) );
        $this->assertSame( [], LockedBlocks::labels( self::page( self::heading( 'a' ) ) ) );
    }
}
