<?php

declare(strict_types=1);

namespace AiEditorDivi5\Pro\Tests;

use AiEditorDivi5\Pro\Components\ComponentShape;
use AiEditorDivi5\WP\LayoutGate;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/ComponentFixture.php';

/** The rules that keep pages linked to a component after it is edited, on the real 5.15 builder templates. */
class ComponentShapeTest extends TestCase
{
    use ComponentFixture;

    private const SLOT    = '18e7a400-ee42-4cf5-808c-e8db870de7ce';
    private const HEADING = 'fc2c5484-71bd-485c-86a1-0ed9b523183b';

    /** @return array<string,array{string,string}> */
    public static function templates(): array
    {
        return [ 'section' => [ 'section-with-slot', 'section' ], 'row' => [ 'row', 'row' ], 'module' => [ 'module', 'module' ], 'nested' => [ 'nested', 'section' ] ];
    }

    /** @dataProvider templates */
    public function testEveryRealTemplatePassesTheGateOnceWrappedAndIsUnchangedByTheRules( string $name, string $kind ): void
    {
        $c = self::template( $name );
        $this->assertSame( $kind, ComponentShape::kind( $c ) );
        $this->assertSame( [], array_map( static fn ( $v ) => $v->toArray(), LayoutGate::check( ComponentShape::forGate( $c ), ComponentShape::forGate( $c ) )->violations() ) );
        $this->assertSame( [], ComponentShape::violations( $c, $c ) );
        $this->assertSame( $c, ComponentShape::prepare( $c, $c, 301 ) );
    }

    public function testItReadsSlotsAndPerPageSettings(): void
    {
        $c = self::template( 'section-with-slot' );
        $this->assertSame( [ self::SLOT ], ComponentShape::slots( $c ) );
        $this->assertSame( [], ComponentShape::perPage( $c ) );
        $this->assertSame(
            [ [ 'block' => 'divi/heading', 'sync_node_id' => self::HEADING, 'settings' => [ 'title.innerContent' ] ] ],
            ComponentShape::perPage( self::withPerPage( $c ) )
        );
    }

    private static function withPerPage( string $c ): string
    {
        return str_replace(
            '"syncNodeId":"' . self::HEADING . '","localAttrsMap":[]',
            '"syncNodeId":"' . self::HEADING . '","localAttrsMap":[{"attrName":"title.innerContent"}]',
            $c
        );
    }

    private function assertViolation( string $stored, string $new, string $needle ): void
    {
        $v = ComponentShape::violations( $stored, $new );
        $this->assertNotSame( [], $v );
        $this->assertStringContainsString( $needle, implode( ' | ', $v ) );
    }

    public function testARemovedOrRenamedSlotIsRefused(): void
    {
        $c = self::template( 'section-with-slot' );
        $this->assertViolation( $c, (string) preg_replace( '/<!-- wp:divi\/global-slot .*?\/-->/', '', $c ), self::SLOT );
        $this->assertViolation( $c, str_replace( self::SLOT, 'another-id', $c ), self::SLOT );
    }

    public function testACopiedSlotOrSyncIdIsRefused(): void
    {
        $c = self::template( 'section-with-slot' );
        preg_match( '/<!-- wp:divi\/global-slot .*?\/-->/', $c, $slot );
        $this->assertViolation( $c, str_replace( $slot[0], $slot[0] . $slot[0], $c ), 'twice' );
        preg_match( '/<!-- wp:divi\/heading .*?\/-->/', $c, $heading );
        $this->assertViolation( $c, str_replace( $heading[0], $heading[0] . $heading[0], $c ), 'twice' );
    }

    public function testTheRootMustStayTheSameBlock(): void
    {
        $this->assertViolation( self::template( 'module' ), str_replace( 'wp:divi/heading', 'wp:divi/text', self::template( 'module' ) ), 'divi/heading' );
        $two = str_replace( '<!-- wp:divi/heading', '<!-- wp:divi/heading {"builderVersion":"5.15.1"} /--><!-- wp:divi/heading', self::template( 'module' ) );
        $this->assertViolation( self::template( 'module' ), $two, 'one' );
        $c = self::template( 'section-with-slot' );
        $this->assertViolation( $c, str_replace( '"blockName":"divi/section"', '"blockName":"divi/row"', $c ), 'blockName' );
        $this->assertViolation( $c, str_replace( '"blockName":"divi/section",', '"blockName":"divi/section","localChildren":true,', $c ), 'localChildren' );
    }

    public function testABlockThatTakesItsContentFromEachPageKeepsThatAtAnyDepth(): void
    {
        $plain = self::template( 'section-with-slot' );
        $own   = str_replace( '"syncNodeId":"f3d2ccb0-0696-4631-a193-4c44dc286332"', '"syncNodeId":"f3d2ccb0-0696-4631-a193-4c44dc286332","localChildren":true', $plain );
        $this->assertNotSame( $plain, $own );
        $this->assertSame( [], ComponentShape::violations( $own, $own ) );
        $this->assertViolation( $own, $plain, 'localChildren' );
        $this->assertViolation( $plain, $own, 'localChildren' );
        $this->assertSame( [ [ 'block' => 'divi/row', 'sync_node_id' => 'f3d2ccb0-0696-4631-a193-4c44dc286332' ] ], ComponentShape::ownContent( $own ) );
        $this->assertSame( [], ComponentShape::ownContent( $plain ) );
    }

    public function testAnUntouchedBlockThatNeverHadAnIdIsLeftExactlyAsItIs(): void
    {
        $c = str_replace( ',"syncNodeId":"4790835f-915c-4b55-ac74-4a7d3977c629"', '', self::template( 'section-with-slot' ) );
        $this->assertSame( $c, ComponentShape::prepare( $c, $c, 301 ) );
        $new = str_replace( 'Component probe', 'New words', $c );
        $this->assertSame( $new, ComponentShape::prepare( $new, $c, 301 ) );
    }

    public function testAnEmptySyncIdIsFilledInPlaceNotRepeated(): void
    {
        $c = self::template( 'section-with-slot' );
        foreach ( [ '""', 'null' ] as $empty ) {
            $out = ComponentShape::prepare( str_replace( '"' . self::HEADING . '"', $empty, $c ), $c, 301 );
            $this->assertSame( $c, $out, $empty );
        }
    }

    public function testABlockWithPerPageSettingsKeepsItsIdAndSettings(): void
    {
        $c = self::withPerPage( self::template( 'section-with-slot' ) );
        $this->assertViolation( $c, (string) preg_replace( '/<!-- wp:divi\/heading .*?\/-->/', '', $c ), 'per-page' );
        $this->assertViolation( $c, str_replace( '[{"attrName":"title.innerContent"}]', '[]', $c ), 'per-page' );
    }

    public function testASyncIdMayNotMoveToAnotherBlockType(): void
    {
        $c = self::template( 'section-with-slot' );
        $this->assertViolation( $c, str_replace( 'wp:divi/heading {', 'wp:divi/text {', $c ), 'divi/heading' );
    }

    public function testUnreadableContentIsRefused(): void
    {
        $c = self::template( 'module' );
        $this->assertViolation( $c, 'plain text', 'Divi 5' );
        $this->assertViolation( $c, '<!-- wp:divi/heading {not json} /-->', 'Divi 5' );
        $this->assertViolation( $c, '<!-- wp:divi/section {"a":1} -->', 'Divi 5' );
    }

    public function testADroppedSyncIdIsPutBack(): void
    {
        $c       = self::template( 'section-with-slot' );
        $dropped = str_replace( ',"syncNodeId":"' . self::HEADING . '"', '', $c );
        $this->assertNotSame( $c, $dropped );
        $out = ComponentShape::prepare( $dropped, $c, 301 );
        $this->assertStringContainsString( '"syncNodeId":"' . self::HEADING . '"', $out );
        $this->assertSame( [], ComponentShape::violations( $c, $out ) );
    }

    public function testANewBlockGetsADeterministicSyncIdAndNothingElseChanges(): void
    {
        $c     = self::template( 'section-with-slot' );
        $new   = str_replace( '<!-- wp:divi/global-slot', '<!-- wp:divi/button {"button":{"innerContent":{"desktop":{"value":{"text":"Go"}}}},"builderVersion":"5.20.1"} /-->' . "\n\n" . '<!-- wp:divi/global-slot', $c );
        $a     = ComponentShape::prepare( $new, $c, 301 );
        $this->assertSame( $a, ComponentShape::prepare( $new, $c, 301 ) );
        $this->assertSame( 1, preg_match( '/wp:divi\/button \{.*?"syncNodeId":"([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})"\} \/-->/', $a, $m ) );
        $this->assertSame( $new, str_replace( ',"syncNodeId":"' . $m[1] . '"', '', $a ) );
        $this->assertSame( [], ComponentShape::violations( $c, $a ) );
        $this->assertDoesNotMatchRegularExpression( '/global-slot [^>]*syncNodeId/', $a );
    }

    public function testABlockWrittenWithoutAttributesStillGetsAnId(): void
    {
        $c   = self::template( 'section-with-slot' );
        $new = str_replace( '<!-- wp:divi/global-slot', '<!-- wp:divi/divider /--><!-- wp:divi/global-slot', $c );
        $this->assertMatchesRegularExpression( '/wp:divi\/divider \{"syncNodeId":"[0-9a-f-]{36}"\} \/-->/', ComponentShape::prepare( $new, $c, 301 ) );
    }

    public function testTheRootOfARowComponentGetsNoIdAndContentWithoutThePlaceholderIsWrapped(): void
    {
        $c    = self::template( 'row' );
        $bare = str_replace( [ '<!-- wp:divi/placeholder -->', '<!-- /wp:divi/placeholder -->' ], '', $c );
        $this->assertSame( $c, ComponentShape::prepare( $bare, $c, 302 ) );
    }

    public function testViolationsOfTheValidatorStillShowThroughTheWrapper(): void
    {
        $bad = str_replace( 'wp:divi/heading', 'wp:divi/not-a-module', self::template( 'row' ) );
        $this->assertFalse( LayoutGate::check( ComponentShape::forGate( $bad ), ComponentShape::forGate( self::template( 'row' ) ) )->isValid() );
    }
}
