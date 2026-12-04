<?php

declare(strict_types=1);

namespace Divi5Validator\Tests;

use AiEditorDivi5\WP\LayoutGate;
use AiEditorDivi5\WP\LockedBlocks;
use AiEditorDivi5\WP\StyleGuide;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/WpRestShims.php';
require_once __DIR__ . '/../wp-plugin/src/StyleGuide.php';
require_once __DIR__ . '/../wp-plugin/src/CodePolicy.php';
require_once __DIR__ . '/../wp-plugin/src/PreservedBlocks.php';
require_once __DIR__ . '/../wp-plugin/src/LockedBlocks.php';
require_once __DIR__ . '/../wp-plugin/src/LayoutGate.php';

/**
 * The default guide tells an assistant that a layer named LOCK is the owner's, so it does not waste a round trip trying to change
 * one. The sentence has to say what the rule really is: the label the code recognises and the code the refusal carries. It was
 * fitted into the guide without growing it (the default guide's size is pinned in many places, so a longer one means re-pinning
 * every budget), so the size is pinned here too.
 */
class GuideTeachesLocksTest extends TestCase
{
    public function testTheDefaultGuideNamesTheLockLabelAndTheRefusalCode(): void
    {
        $guide = StyleGuide::markdown();
        $this->assertStringContainsString( 'starts with LOCK', $guide );
        $this->assertStringContainsString( LockedBlocks::E_LOCKED, $guide, 'the refusal code the guide names is the one the gate returns' );
    }

    public function testTheLabelTheGuideNamesReallyLocks(): void
    {
        $this->assertTrue( LockedBlocks::isLockLabel( 'LOCK: pricing' ) );
        $this->assertTrue( LockedBlocks::isLockLabel( 'LOCK' ) );
    }

    public function testTheGuideStaysExactlyTheSizeEveryBudgetPins(): void
    {
        $this->assertSame( 28982, strlen( StyleGuide::markdown() ), 'the lock sentence replaced words, it did not add bytes' );
    }

    public function testTheUndoSectionStillTeachesHowToUndo(): void
    {
        $guide = StyleGuide::markdown();
        foreach ( [ 'list_page_history', 'restore_page_version', 'history.stored', 'last 10 versions' ] as $needle ) {
            $this->assertStringContainsString( $needle, $guide );
        }
        $this->assertTrue( class_exists( LayoutGate::class ) );
    }
}
