<?php

declare(strict_types=1);

namespace AiEditorDivi5\Pro\Tests;

use AiEditorDivi5\Pro\Posts\BodyConverter;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../src/autoload.php';

class BodyConverterTest extends TestCase
{
    private const SAMPLE = '<h1>Big title</h1><p>Intro <strong>bold</strong> and <a href="https://example.com/x">a link</a>.</p><h2>Sub head</h2><ul><li>One</li><li>Two</li></ul><p>Last.</p>';

    private static function noImages(): \Closure
    {
        return static fn ( string $url ): bool => false;
    }

    /** @return list<\stdClass> the attribute objects of the modules, by block name */
    private static function attrsOf( string $modules, string $block ): array
    {
        preg_match_all( '/<!-- wp:divi\/' . $block . ' (\{.*?\}) \/-->/s', $modules, $m );

        return array_map( static fn ( string $j ): \stdClass => json_decode( $j, false ), $m[1] );
    }

    public function testHeadingsParagraphsAndListsKeepEveryWordForText(): void
    {
        $r = BodyConverter::forText( self::SAMPLE );
        $this->assertTrue( $r['ok'], (string) $r['error'] );
        $this->assertTrue( $r['words_kept'] );
        $this->assertStringContainsString( '<h2>Big title</h2>', $r['html'], 'a second h1 would compete with the post title' );
        $this->assertStringContainsString( '<h2>Sub head</h2>', $r['html'] );
        $this->assertStringContainsString( '<ul><li>One</li><li>Two</li></ul>', $r['html'] );
        $this->assertStringContainsString( '<strong>bold</strong>', $r['html'] );
        $this->assertStringContainsString( '<a href="https://example.com/x">a link</a>', $r['html'] );
        $this->assertSame( 1, preg_match( '/^<h2>Big title<\/h2><p>Intro/', $r['html'] ) );
    }

    public function testAHeadingInsideAWrapperStaysAHeading(): void
    {
        $r = BodyConverter::forText( '<div class="post"><div><h3>Deep</h3><p>Text</p></div></div>' );
        $this->assertStringContainsString( '<h3>Deep</h3><p>Text</p>', $r['html'] );
        $this->assertTrue( $r['words_kept'] );
    }

    public function testHeadingsParagraphsAndListsKeepEveryWordForContainer(): void
    {
        $r = BodyConverter::forContainer( self::SAMPLE, self::noImages() );
        $this->assertTrue( $r['ok'], (string) $r['error'] );
        $this->assertTrue( $r['words_kept'] );
        $this->assertSame( 2, substr_count( $r['modules'], '<!-- wp:divi/heading ' ) );
        $this->assertStringContainsString( '<!-- wp:divi/text ', $r['modules'] );
        foreach ( [ 'section', 'row', 'column', 'placeholder' ] as $structural ) {
            $this->assertStringNotContainsString( 'wp:divi/' . $structural, $r['modules'] );
        }
        $this->assertStringNotContainsString( '"headingLevel":"h1"', $r['modules'], 'the post title is the h1' );
        $this->assertStringContainsString( '"headingLevel":"h2"', $r['modules'] );
    }

    public function testScriptAndHandlersAreDroppedAndReported(): void
    {
        $html = '<p>Hi there</p><script>alert(1)</script><p onclick="boom()">Yo <a href="javascript:alert(2)">the link</a></p>';
        $t    = BodyConverter::forText( $html );
        $c    = BodyConverter::forContainer( $html, self::noImages() );
        foreach ( [ $t['html'], $c['modules'] ] as $out ) {
            foreach ( [ 'alert', 'onclick', 'boom', 'javascript:' ] as $bad ) {
                $this->assertStringNotContainsString( $bad, $out, $bad );
            }
            $this->assertStringContainsString( 'the link', $out );
        }
        $this->assertNotSame( [], $t['notes'] );
        $this->assertNotSame( [], $c['notes'] );
        $this->assertTrue( $t['words_kept'] );
        $this->assertTrue( $c['words_kept'] );
    }

    public function testMachineryLookingTextStaysLiteral(): void
    {
        $html = '<p>{{aied:image:card-blue-1}} $variable({"type":"content"})$ &amp; &lt;b&gt;</p>';
        $t    = BodyConverter::forText( $html );
        $this->assertStringNotContainsString( '{{', $t['html'] );
        $this->assertStringNotContainsString( '$variable(', $t['html'] );
        $this->assertStringContainsString( '&#123;&#123;aied:image:card-blue-1}}', $t['html'] );
        $this->assertStringContainsString( '&#36;variable(', $t['html'] );
        $this->assertStringContainsString( '&amp; &lt;b&gt;', $t['html'] );
        $this->assertTrue( $t['words_kept'] );

        $c    = BodyConverter::forContainer( $html, self::noImages() );
        $this->assertTrue( $c['ok'], (string) $c['error'] );
        $text = self::attrsOf( $c['modules'], 'text' )[0]->content->innerContent->desktop->value;
        $this->assertStringNotContainsString( '{{', $text );
        $this->assertStringNotContainsString( '$variable(', $text );
        $this->assertStringContainsString( '&#123;&#123;aied:image:card-blue-1}}', $text );
        $this->assertStringNotContainsString( 'assets/images', $c['modules'], 'a token in text is never turned into a picture' );
        $this->assertTrue( $c['words_kept'] );
    }

    public function testShortcodeLookingTextStaysLiteral(): void
    {
        // WordPress runs [shortcodes] over the text of a post: found on the live site, "[et_pb_section]" in a body drew an empty section.
        $html = '<p>See [gallery ids="1"] and [et_pb_section] too</p><h2>[contact-form-7 id="1"] now</h2>';
        $t    = BodyConverter::forText( $html );
        $this->assertTrue( $t['ok'], (string) $t['error'] );
        $this->assertStringNotContainsString( '[', $t['html'] );
        $this->assertStringContainsString( '&#91;gallery ids="1"]', $t['html'] );
        $this->assertTrue( $t['words_kept'] );

        $c = BodyConverter::forContainer( $html, self::noImages() );
        $this->assertTrue( $c['ok'], (string) $c['error'] );
        $text    = self::attrsOf( $c['modules'], 'text' )[0]->content->innerContent->desktop->value;
        $heading = self::attrsOf( $c['modules'], 'heading' )[0]->title->innerContent->desktop->value;
        $this->assertStringNotContainsString( '[', $text );
        $this->assertStringNotContainsString( '[', $heading );
        $this->assertStringContainsString( '&#91;gallery', $text );
        $this->assertTrue( $c['words_kept'] );
    }

    public function testMachineryInAHeadingAndAButtonLabelStaysLiteral(): void
    {
        $r = BodyConverter::forContainer( '<h2>$variable({"a":1})$ {{aied:image:x}}</h2><p><a class="btn" href="https://example.com/">Go {{x}}</a></p>', self::noImages() );
        $this->assertTrue( $r['ok'], (string) $r['error'] );
        $this->assertStringNotContainsString( '$variable(', $r['modules'] );
        $this->assertStringNotContainsString( '{{', $r['modules'] );
    }

    public function testAnImageOutsideTheLibraryIsAPlaceholderAndListed(): void
    {
        $r = BodyConverter::forContainer( '<p>Words</p><img src="https://example.com/a.jpg" alt="A cat">', self::noImages() );
        $this->assertTrue( $r['ok'], (string) $r['error'] );
        $this->assertCount( 1, $r['images'] );
        $this->assertSame( 'https://example.com/a.jpg', $r['images'][0]['src'] );
        $this->assertFalse( $r['images'][0]['placed'] );
        $this->assertSame( 'not_in_media_library', $r['images'][0]['reason'] );
        $this->assertStringNotContainsString( 'example.com/a.jpg', $r['modules'] );
        $this->assertStringNotContainsString( '{{aied', $r['modules'], 'the placeholder token is resolved' );
    }

    public function testAnImageInTheLibraryIsKept(): void
    {
        $r = BodyConverter::forContainer( '<p>Words</p><img src="https://example.com/a.jpg" alt="A cat">', static fn ( string $u ): bool => 'https://example.com/a.jpg' === $u );
        $this->assertTrue( $r['images'][0]['placed'] );
        $this->assertNull( $r['images'][0]['reason'] );
        $this->assertStringContainsString( 'https://example.com/a.jpg', $r['modules'] );
    }

    public function testAnImageInATextBodyIsListedAsUnplaced(): void
    {
        $r = BodyConverter::forText( '<p>Words</p><img src="https://example.com/a.jpg" alt="A cat">' );
        $this->assertTrue( $r['ok'] );
        $this->assertTrue( $r['words_kept'] );
        $this->assertStringNotContainsString( 'example.com', $r['html'] );
        $this->assertSame( [ [ 'src' => 'https://example.com/a.jpg', 'placed' => false, 'reason' => 'text_marker_holds_no_images' ] ], $r['images'] );
    }

    public function testEmptyAndWhitespaceBodiesAreRefused(): void
    {
        foreach ( [ '', "  \n\t ", '<p> </p>', '<script>x()</script>', '<div></div>' ] as $html ) {
            $t = BodyConverter::forText( $html );
            $c = BodyConverter::forContainer( $html, self::noImages() );
            $this->assertFalse( $t['ok'], json_encode( $html ) );
            $this->assertSame( 'EMPTY_BODY', $t['error'], json_encode( $html ) );
            $this->assertFalse( $c['ok'], json_encode( $html ) );
            $this->assertSame( 'EMPTY_BODY', $c['error'], json_encode( $html ) );
        }
    }

    public function testABodyOverTheCapIsRefused(): void
    {
        $html = '<p>' . str_repeat( 'a', BodyConverter::MAX_BYTES ) . '</p>';
        $this->assertSame( 'BODY_TOO_LARGE', BodyConverter::forText( $html )['error'] );
        $this->assertSame( 'BODY_TOO_LARGE', BodyConverter::forContainer( $html, self::noImages() )['error'] );
    }

    public function testInvalidUtf8IsRefusedNotMangled(): void
    {
        $this->assertSame( 'BODY_UNREADABLE', BodyConverter::forText( "<p>caf\xE9</p>" )['error'] );
        $this->assertSame( 'BODY_UNREADABLE', BodyConverter::forContainer( "<p>caf\xE9</p>", self::noImages() )['error'] );
    }

    public function testSeparateDivLinesStayWordsApartForText(): void
    {
        // Review I1: "<div>" per line (what a mail or Word paste gives) was run together as "First line.Second line." with words_kept true.
        $r = BodyConverter::forText( '<p>Fine.</p><div>Div line one.</div><div>Div line two.</div><span>a</span><span>b</span>' );
        $this->assertTrue( $r['ok'], (string) $r['error'] );
        $this->assertStringNotContainsString( 'one.Div', $r['html'] );
        $this->assertStringNotContainsString( 'Div line one.Div line two.', $r['html'] );
        $this->assertSame( 1, preg_match( '#Div line one\.\s*</p>#', $r['html'] ), $r['html'] );
        $this->assertTrue( $r['words_kept'] );
        $two = BodyConverter::forText( '<div>First line.</div><div>Second line.</div>' );
        $this->assertSame( 2, substr_count( $two['html'], '<p>' ), $two['html'] );
    }

    public function testOrdinaryMailAndWordShapesKeepTheirWords(): void
    {
        foreach ( [
            '<p>Line one<br>Line two<br/>Line three</p>',
            '<div>Intro <b>bold</b> text<div>Nested block</div>tail words</div>',
            '<table><tr><td>Cell a</td><td>Cell b</td></tr></table><p>After</p>',
            '<blockquote>Quoted <em>words</em></blockquote><ul><li>One<ul><li>Inner</li></ul></li></ul>',
            'Loose start<p>Para</p>loose end',
            '<span>Only</span> <span>spans</span>',
        ] as $html ) {
            $r = BodyConverter::forText( $html );
            $this->assertTrue( $r['ok'], $html . ' ' . (string) $r['error'] );
            $this->assertTrue( $r['words_kept'], $html . ' => ' . $r['html'] );
        }
    }

    public function testTheWordCheckSeesWordsRunTogether(): void
    {
        $this->assertFalse( BodyConverter::sameWordSequence( 'First line. Second line.', 'First line.Second line.' ) );
        $this->assertTrue( BodyConverter::sameWordSequence( "First  line.\n Second\u{00A0}line.", 'First line. Second line.' ) );
    }

    public function testAnImageTokenInAltTextIsNotResolved(): void
    {
        // Review I2: client alt text "{{aied:image:...}}" was rewritten into a plugin URL.
        $r = BodyConverter::forContainer( '<p>Words</p><img src="https://elsewhere.test/a.png" alt="{{aied:image:hero-abstract}} see">', self::noImages() );
        $this->assertTrue( $r['ok'], (string) $r['error'] );
        $img = self::attrsOf( $r['modules'], 'image' )[0];
        $json = json_encode( $img );
        $this->assertStringContainsString( '&#123;&#123;aied:image:hero-abstract', $json );
        $this->assertStringNotContainsString( '.svg see', $json );
        $this->assertNotEmpty( $r['images'] );
        $this->assertFalse( $r['images'][0]['placed'] );
    }

    public function testBracketsInAWebAddressAreEncoded(): void
    {
        // Review I3: WordPress also runs shortcodes found in attribute values.
        $r = BodyConverter::forContainer( '<p>x</p><a class="btn" href="https://x.test/[gallery]?a=[et_pb_section]">Buy</a>', self::noImages() );
        $this->assertTrue( $r['ok'], (string) $r['error'] );
        $this->assertStringContainsString( 'wp:divi/button', $r['modules'], 'the link must be a button for this to test linkUrl' );
        $this->assertStringNotContainsString( '[gallery]', $r['modules'] );
        $this->assertStringNotContainsString( '[et_pb_section]', $r['modules'] );
        $this->assertStringContainsString( '%5Bgallery%5D', $r['modules'] );
    }

    public function testSameWordsIgnoresWhitespaceButNotWords(): void
    {
        $this->assertTrue( BodyConverter::sameWords( "one  two\n three", 'one two three' ) );
        $this->assertTrue( BodyConverter::sameWords( 'a b', "a\u{00A0}b" ) );
        $this->assertFalse( BodyConverter::sameWords( 'one two three', 'one three' ) );
        $this->assertFalse( BodyConverter::sameWords( 'Color', 'Colour' ) );
        $this->assertFalse( BodyConverter::sameWords( 'a', '' ) );
    }
}
