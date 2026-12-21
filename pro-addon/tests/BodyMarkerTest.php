<?php

declare(strict_types=1);

namespace AiEditorDivi5\Pro\Tests;

use AiEditorDivi5\Pro\Posts\BodyMarker;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../src/autoload.php';

class BodyMarkerTest extends TestCase
{
    private const LABEL = 'BODY client text';

    private function layout( bool $container = false, string $label = self::LABEL ): string
    {
        $c = (string) file_get_contents( __DIR__ . '/fixtures/' . ( $container ? 'create-post-layout-container.txt' : 'create-post-layout.txt' ) );

        return str_replace( self::LABEL, $label, $c );
    }

    public function testFindsATextModuleMarker(): void
    {
        $c = $this->layout();
        $r = BodyMarker::find( $c );
        $this->assertTrue( $r['ok'], (string) $r['error'] );
        $m = $r['marker'];
        $this->assertSame( 'text', $m['kind'] );
        $this->assertSame( 'divi/text', $m['block'] );
        $this->assertSame( self::LABEL, $m['label'] );
        $this->assertSame( '0.1.0.0.0', $m['path'] );
        $this->assertFalse( $m['locked'] );
        $open = substr( $c, $m['open_start'], $m['open_end'] - $m['open_start'] );
        $this->assertStringStartsWith( '<!-- wp:divi/text ', $open );
        $this->assertStringEndsWith( '/-->', $open );
        $this->assertSame( 1, substr_count( $open, 'Body placeholder' ) );
        $this->assertSame( $m['open_end'], $m['inner_start'], 'self-closing: no inner region' );
        $this->assertSame( $m['inner_start'], $m['inner_end'] );
        $this->assertSame( $m['open_end'], $m['close_end'] );
    }

    public function testFindsAContainerMarker(): void
    {
        $c = $this->layout( true );
        $m = BodyMarker::find( $c )['marker'];
        $this->assertSame( 'container', $m['kind'] );
        $this->assertSame( 'divi/group', $m['block'] );
        $this->assertSame( '0.1.0.0.0', $m['path'] );
        $this->assertSame( '<!-- wp:divi/group ', substr( $c, $m['open_start'], 19 ) );
        $this->assertStringEndsWith( ' -->', substr( $c, $m['open_start'], $m['open_end'] - $m['open_start'] ) );
        $this->assertStringNotContainsString( '/-->', substr( $c, $m['open_end'] - 4, 4 ) );
        $inner = substr( $c, $m['inner_start'], $m['inner_end'] - $m['inner_start'] );
        $this->assertStringStartsWith( '<!-- wp:divi/text ', $inner );
        $this->assertStringEndsWith( '/-->', $inner );
        $this->assertSame( '<!-- /wp:divi/group -->', substr( $c, $m['inner_end'], $m['close_end'] - $m['inner_end'] ) );
    }

    public function testNoMarkerListsTheCandidates(): void
    {
        $r = BodyMarker::find( $this->layout( false, 'Intro text' ) );
        $this->assertFalse( $r['ok'] );
        $this->assertSame( 'NO_MARKER', $r['error'] );
        $this->assertNull( $r['marker'] );
        $blocks = array_column( $r['candidates'], 'block' );
        $this->assertSame( 3, count( array_keys( $blocks, 'divi/text', true ) ) );
        $this->assertSame( 3, count( array_keys( $blocks, 'divi/column', true ) ) );
        $this->assertContains( 'Intro text', array_column( $r['candidates'], 'label' ) );
        $this->assertContains( '0.1.0.0.0', array_column( $r['candidates'], 'path' ) );
    }

    public function testTwoMarkersAreRefused(): void
    {
        $c   = $this->layout();
        $one = '<!-- wp:divi/text {"module":{"meta":{"adminLabel":{"desktop":{"value":"BODY second"}}}},"builderVersion":"5.15.1"} /-->';
        $r   = BodyMarker::find( (string) preg_replace( '/<!-- \/wp:divi\/column -->/', $one . '<!-- /wp:divi/column -->', $c, 1 ) );
        $this->assertSame( 'MANY_MARKERS', $r['error'] );
        $this->assertCount( 2, $r['candidates'] );
        $this->assertSame( [ 'BODY second', self::LABEL ], array_column( $r['candidates'], 'label' ) );
    }

    public function testBodyguardIsNotAMarker(): void
    {
        foreach ( [ 'Bodyguard', 'Bodycopy', 'Body2', 'Nobody', 'LOCK BODY' ] as $label ) {
            $this->assertSame( 'NO_MARKER', BodyMarker::find( $this->layout( false, $label ) )['error'], $label );
        }
    }

    public function testLowerCaseBodyAndBodyDashTextCount(): void
    {
        foreach ( [ 'body', 'Body', 'body-text', 'BODY: client words', '  Body text' ] as $label ) {
            $r = BodyMarker::find( $this->layout( false, $label ) );
            $this->assertTrue( $r['ok'], $label );
            $this->assertSame( $label, $r['marker']['label'] );
        }
    }

    public function testAMarkerOnAHeadingIsRefused(): void
    {
        $c = $this->layout();
        $h = '<!-- wp:divi/heading {"module":{"meta":{"adminLabel":{"desktop":{"value":"BODY heading"}}}},"builderVersion":"5.15.1"} /-->';
        $c = preg_replace( '/<!-- wp:divi\/text \{"module".*?\/-->/s', $h, $c, 1 );
        $r = BodyMarker::find( (string) $c );
        $this->assertSame( 'MARKER_WRONG_BLOCK', $r['error'] );
        $this->assertSame( 'divi/heading', $r['candidates'][0]['block'] );
    }

    public function testAMarkerInsideALockedBlockIsRefused(): void
    {
        $c = $this->layout();
        $c = preg_replace( '/(<!-- wp:divi\/section )(\{"builderVersion":"5.15.1"\} -->)(<!-- wp:divi\/row \{"builderVersion":"5.15.1"\} --><!-- wp:divi\/column [^>]*-->)(<!-- wp:divi\/text \{"module")/', '$1{"module":{"meta":{"adminLabel":{"desktop":{"value":"LOCK: body section"}}}},"builderVersion":"5.15.1"} -->$3$4', $c, 1 );
        $this->assertStringContainsString( 'LOCK: body section', (string) $c );
        $this->assertSame( 'MARKER_LOCKED', BodyMarker::find( (string) $c )['error'] );
    }

    public function testAContainerHoldingALockedBlockIsRefused(): void
    {
        $c = $this->layout( true );
        $c = preg_replace( '/<!-- wp:divi\/text \{"content"/', '<!-- wp:divi/text {"module":{"meta":{"adminLabel":{"desktop":{"value":"LOCK child"}}}},"content"', $c, 1 );
        $this->assertStringContainsString( 'LOCK child', $c );
        $this->assertSame( 'MARKER_LOCKED', BodyMarker::find( $c )['error'] );
    }

    public function testNonDiviContentIsUnreadable(): void
    {
        foreach ( [ '', '[et_pb_section][et_pb_text]BODY[/et_pb_text][/et_pb_section]', '<!-- wp:paragraph --><p>x</p><!-- /wp:paragraph -->', 'plain text' ] as $c ) {
            $this->assertSame( 'UNREADABLE_LAYOUT', BodyMarker::find( $c )['error'], $c );
        }
    }

    public function testAnUnclosedBlockIsUnreadable(): void
    {
        $c = str_replace( '<!-- /wp:divi/placeholder -->', '', $this->layout() );
        $this->assertSame( 'UNREADABLE_LAYOUT', BodyMarker::find( $c )['error'] );
        $c = str_replace( '<!-- /wp:divi/row -->', '<!-- /wp:divi/column -->', $this->layout() );
        $this->assertSame( 'UNREADABLE_LAYOUT', BodyMarker::find( $c )['error'] );
        $this->assertSame( 'UNREADABLE_LAYOUT', BodyMarker::find( str_replace( '{"builderVersion":"5.15.1"} -->', '{"builderVersion": -->', $this->layout() ) )['error'] );
    }
}
