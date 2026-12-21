<?php

declare(strict_types=1);

namespace AiEditorDivi5\Pro\Tests;

use AiEditorDivi5\Pro\Canon;
use AiEditorDivi5\Pro\Posts\BodyConverter;
use AiEditorDivi5\Pro\Posts\BodyMarker;
use AiEditorDivi5\Pro\Posts\BodySplice;
use AiEditorDivi5\WP\LayoutGate;
use Divi5Validator\BlockParser;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../src/autoload.php';

class BodySpliceTest extends TestCase
{
    private const BODY = '<h2>A title</h2><p>Some <strong>words</strong> and a <a href="https://example.com/x">link</a>.</p><ul><li>One</li></ul>';

    private function layout( bool $container ): string
    {
        return (string) file_get_contents( __DIR__ . '/fixtures/' . ( $container ? 'create-post-layout-container.txt' : 'create-post-layout.txt' ) );
    }

    /** @return array{0:string,1:array} */
    private function splice( bool $container, string $body ): array
    {
        $layout = $this->layout( $container );
        $marker = BodyMarker::find( $layout );
        $this->assertTrue( $marker['ok'] );

        return [ $layout, $marker['marker'], BodySplice::apply( $layout, $marker['marker'], $body ) ];
    }

    public function testTextSpliceChangesOnlyTheBodyModule(): void
    {
        [ $layout, $marker, $r ] = $this->splice( false, self::BODY );
        $this->assertTrue( $r['outside_unchanged'] );
        $this->assertNotSame( $layout, $r['content'] );
        $this->assertSame( substr( $layout, 0, $marker['open_start'] ), substr( $r['content'], 0, $marker['open_start'] ) );
        $this->assertSame( substr( $layout, $marker['close_end'] ), substr( $r['content'], -strlen( substr( $layout, $marker['close_end'] ) ) ) );
        foreach ( [ 'Author box fixed text', 'Disclaimer one.', 'Disclaimer four.', 'divi/post-title' ] as $fixed ) {
            $this->assertSame( 1, substr_count( $r['content'], $fixed ), $fixed );
        }
        $this->assertSame( 0, substr_count( $r['content'], 'Body placeholder' ) );
        $this->assertSame( Canon::hash( substr( $layout, 0, $marker['open_start'] ) . substr( $layout, $marker['close_end'] ) ), $r['outside_hash'] );
    }

    public function testTheBodyIsTheTextModulesValueAndTheLabelIsKept(): void
    {
        [ , , $r ] = $this->splice( false, self::BODY );
        preg_match( '/<!-- wp:divi\/text (\{"module":\{"meta":.*?\}) \/-->/s', $r['content'], $m );
        $attrs = json_decode( $m[1], true );
        $this->assertSame( self::BODY, $attrs['content']['innerContent']['desktop']['value'] );
        $this->assertSame( 'BODY client text', $attrs['module']['meta']['adminLabel']['desktop']['value'] );
        $this->assertSame( '5.15.1', $attrs['builderVersion'] );
    }

    public function testContainerSpliceReplacesTheChildren(): void
    {
        $modules = BodyConverter::forContainer( self::BODY, static fn ( string $u ): bool => false )['modules'];
        [ $layout, $marker, $r ] = $this->splice( true, $modules );
        $this->assertTrue( $r['outside_unchanged'] );
        $this->assertSame( 0, substr_count( $r['content'], 'Body placeholder' ) );
        $this->assertStringContainsString( $modules, $r['content'] );
        $this->assertSame( substr( $layout, 0, $marker['inner_start'] ), substr( $r['content'], 0, $marker['inner_start'] ) );
        $this->assertSame( 1, substr_count( $r['content'], '<!-- /wp:divi/group -->' ) );
        $again = BodyMarker::find( $r['content'] );
        $this->assertTrue( $again['ok'] );
        $this->assertSame( 'container', $again['marker']['kind'] );
    }

    public function testASelfClosingContainerBecomesOpenAndClose(): void
    {
        $layout = (string) preg_replace( '/(<!-- wp:divi\/group \{.*?\}) --><!-- wp:divi\/text .*?\/--><!-- \/wp:divi\/group -->/s', '$1 /-->', $this->layout( true ), 1 );
        $this->assertStringNotContainsString( '<!-- /wp:divi/group -->', $layout );
        $marker = BodyMarker::find( $layout );
        $this->assertTrue( $marker['ok'] );
        $this->assertSame( $marker['marker']['open_end'], $marker['marker']['close_end'] );
        $modules = BodyConverter::forContainer( '<p>Only text</p>', static fn ( string $u ): bool => false )['modules'];
        $r       = BodySplice::apply( $layout, $marker['marker'], $modules );
        $this->assertTrue( $r['outside_unchanged'] );
        $this->assertSame( 1, substr_count( $r['content'], '<!-- /wp:divi/group -->' ) );
        $this->assertStringContainsString( '"value":"BODY client text"', $r['content'] );
        $this->assertTrue( LayoutGate::check( $r['content'] )->isValid() );
        $this->assertSame( 'container', BodyMarker::find( $r['content'] )['marker']['kind'] );
    }

    public function testTheResultPassesTheLayoutGate(): void
    {
        [ , , $text ] = $this->splice( false, self::BODY );
        $res          = LayoutGate::check( $text['content'] );
        $this->assertTrue( $res->isValid(), json_encode( $res->toArray() ) ?: '' );
        $modules = BodyConverter::forContainer( self::BODY . '<hr><img src="https://example.com/a.jpg" alt="a">', static fn ( string $u ): bool => false )['modules'];
        [ , , $box ] = $this->splice( true, $modules );
        $res         = LayoutGate::check( $box['content'] );
        $this->assertTrue( $res->isValid(), json_encode( $res->toArray() ) ?: '' );
    }

    public function testHostileBodyTextDoesNotBreakTheBlockJson(): void
    {
        $hostile = "<p>quote \" backslash \\ end --> start <!-- wp:divi/section {} --> \u{2028} line \u{1F600} tab\t \\u0022 and \\\\</p>";
        [ , , $r ] = $this->splice( false, $hostile );
        $parsed    = ( new BlockParser() )->parse( $r['content'] );
        $this->assertSame( [], $parsed->errors() );
        preg_match( '/<!-- wp:divi\/text (\{"module":\{"meta":.*?\}) \/-->/s', $r['content'], $m );
        $this->assertSame( $hostile, json_decode( $m[1], true )['content']['innerContent']['desktop']['value'] );
        $this->assertSame( 3, substr_count( $r['content'], '<!-- wp:divi/section ' ), 'no block comment was formed from the body' );
        $this->assertTrue( BodyMarker::find( $r['content'] )['ok'] );
    }

    public function testSplicingTwiceGivesTheSameBytes(): void
    {
        [ , , $a ] = $this->splice( false, self::BODY );
        [ , , $b ] = $this->splice( false, self::BODY );
        $this->assertSame( $a['content'], $b['content'] );
        $this->assertSame( $a['outside_hash'], $b['outside_hash'] );
    }

    public function testAMarkerThatDoesNotFitTheLayoutIsRefusedNotApplied(): void
    {
        $layout = $this->layout( false );
        $marker = BodyMarker::find( $layout )['marker'];
        $stale  = BodySplice::apply( 'x' . $layout, $marker, self::BODY );
        $this->assertFalse( $stale['outside_unchanged'] );
        $this->assertSame( 'x' . $layout, $stale['content'] );
    }
}
