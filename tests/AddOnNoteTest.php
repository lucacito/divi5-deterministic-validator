<?php

declare(strict_types=1);

namespace Divi5Validator\Tests;

use AiEditorDivi5\WP\AddOnNote;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../wp-plugin/src/AddOnNote.php';

/** Which of the nine card texts a person sees, and how the card is put away. */
class AddOnNoteTest extends TestCase
{
    private const NOW = 1_800_000_000;

    /** Every signal on, counts at the threshold. */
    private function all(): array
    {
        return [
            'active'        => false,
            'shop'          => true,
            'fields'        => true,
            'components'    => true,
            'text_pages'    => 3,
            'menu'          => true,
            'styles'        => true,
            'edited_pages'  => 3,
            'created_pages' => 3,
        ];
    }

    public function testNoSignalsGivesTheDefault(): void
    {
        $this->assertSame( 'default', AddOnNote::choose( [], '', self::NOW ) );
    }

    public function testActiveHidesEverything(): void
    {
        $this->assertNull( AddOnNote::choose( [ 'active' => true, 'shop' => true ], '', self::NOW ) );
    }

    public function testPriorityOrder(): void
    {
        $signals = $this->all();
        $flip    = [
            'shop'       => static function ( array $s ): array { $s['shop'] = false; return $s; },
            'fields'     => static function ( array $s ): array { $s['fields'] = false; return $s; },
            'components' => static function ( array $s ): array { $s['components'] = false; return $s; },
            'text'       => static function ( array $s ): array { $s['text_pages'] = 0; return $s; },
            'menu'       => static function ( array $s ): array { $s['menu'] = false; return $s; },
            'styles'     => static function ( array $s ): array { $s['styles'] = false; return $s; },
            'edited'     => static function ( array $s ): array { $s['edited_pages'] = 0; return $s; },
            'created'    => static function ( array $s ): array { $s['created_pages'] = 0; return $s; },
        ];
        foreach ( AddOnNote::VARIANTS as $expected ) {
            $this->assertSame( $expected, AddOnNote::choose( $signals, '', self::NOW ), "expected {$expected}" );
            if ( isset( $flip[ $expected ] ) ) {
                $signals = $flip[ $expected ]( $signals );
            }
        }
    }

    public function testPageThresholds(): void
    {
        $this->assertSame( 3, AddOnNote::PAGE_THRESHOLD );
        foreach ( [ 'text_pages' => 'text', 'edited_pages' => 'edited', 'created_pages' => 'created' ] as $key => $variant ) {
            $this->assertNotSame( $variant, AddOnNote::choose( [ $key => 2 ], '', self::NOW ), "{$key}=2" );
            $this->assertSame( $variant, AddOnNote::choose( [ $key => 3 ], '', self::NOW ), "{$key}=3" );
        }
    }

    public function testMaybeLaterHidesThirtyDays(): void
    {
        $state = AddOnNote::later( self::NOW, 'default' );
        $this->assertSame( 30, AddOnNote::SNOOZE_DAYS );
        $this->assertNull( AddOnNote::choose( [], $state, self::NOW ) );
        $this->assertNull( AddOnNote::choose( [], $state, self::NOW + 29 * 86400 ) );
        $this->assertSame( 'default', AddOnNote::choose( [], $state, self::NOW + 30 * 86400 + 1 ) );
    }

    public function testAfterLaterTheSameTextIsNotRepeatedWhenAnotherMatches(): void
    {
        $state = AddOnNote::later( self::NOW, 'shop' );
        $back  = self::NOW + 31 * 86400;
        $this->assertSame( 'fields', AddOnNote::choose( [ 'shop' => true, 'fields' => true ], $state, $back ) );
        $this->assertSame( 'default', AddOnNote::choose( [ 'shop' => true ], $state, $back ) );
        $this->assertSame( 'default', AddOnNote::choose( [], AddOnNote::later( self::NOW, 'default' ), $back ) );
    }

    public function testDoneHidesForever(): void
    {
        $this->assertNull( AddOnNote::choose( $this->all(), AddOnNote::done(), self::NOW + 10 * 365 * 86400 ) );
    }

    public function testUnknownStateCountsAsNeverAsked(): void
    {
        foreach ( [ '', 'x', 5, null, [ 'status' => 'weird' ], [ 'status' => 'later', 'until' => 'soon' ] ] as $state ) {
            $this->assertSame( 'default', AddOnNote::choose( [], $state, self::NOW ), var_export( $state, true ) );
        }
        $this->assertSame( '', AddOnNote::normalise( [ 'status' => 'later', 'until' => 1, 'last' => 'nonsense' ] )['last'] );
        $this->assertSame( 'shop', AddOnNote::normalise( [ 'status' => 'later', 'until' => 1, 'last' => 'shop' ] )['last'] );
    }

    public function testLegacyDismissalCountsAsDone(): void
    {
        $this->assertSame( AddOnNote::STATUS_DONE, AddOnNote::stateFromMeta( '', 1 )['status'] );
        $later = AddOnNote::later( self::NOW, 'menu' );
        $this->assertSame( $later, AddOnNote::stateFromMeta( $later, 1 ) );
        $this->assertSame( '', AddOnNote::stateFromMeta( '', '' )['status'] );
    }

    public function testIsVariantRejectsEverythingElse(): void
    {
        foreach ( AddOnNote::VARIANTS as $id ) {
            $this->assertTrue( AddOnNote::isVariant( $id ) );
        }
        foreach ( [ '', 'x', null, 5, [ 'shop' ] ] as $bad ) {
            $this->assertFalse( AddOnNote::isVariant( $bad ) );
        }
    }

    public function testHiddenSaysWhetherTheCardIsPutAwayWithoutLookingAtTheSignals(): void
    {
        $this->assertFalse( AddOnNote::hidden( '', self::NOW ) );
        $this->assertFalse( AddOnNote::hidden( AddOnNote::later( self::NOW, 'shop' ), self::NOW + 30 * 86400 + 1 ) );
        $this->assertTrue( AddOnNote::hidden( AddOnNote::later( self::NOW, 'shop' ), self::NOW + 86400 ) );
        $this->assertTrue( AddOnNote::hidden( AddOnNote::done(), self::NOW ) );
        $this->assertTrue( AddOnNote::hidden( [ 'status' => 'done' ], self::NOW ), 'a raw stored value works too' );
    }

    public function testNoWordProInTheClass(): void
    {
        $src = (string) file_get_contents( dirname( __DIR__ ) . '/wp-plugin/src/AddOnNote.php' );
        $this->assertSame( 0, preg_match( '/\bPro\b/i', $src ) );
    }
}
