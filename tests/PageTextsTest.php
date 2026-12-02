<?php

declare(strict_types=1);

namespace Divi5Validator\Tests;

use AiEditorDivi5\WP\LayoutGate;
use AiEditorDivi5\WP\PageTexts;
use AiEditorDivi5\WP\StudioSlots;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../wp-plugin/src/autoload.php';

/**
 * The text layer: a page read as a table of words and written back as a table of words. The promise under test is that only
 * words change: never a block, an attribute, a link, a colour or the order of anything, whatever text is written.
 */
final class PageTextsTest extends TestCase
{
    private const BV = '"builderVersion":"5.19.1"';

    private static function page(): string
    {
        $para = '<p>Visit our <a href=\"https://example.com/menu\" target=\"_blank\">menu</a> and taste the <strong>fresh</strong> bread.</p><p>Open daily &amp; late.</p>';

        return '<!-- wp:divi/placeholder --><!-- wp:divi/section {"module":{"decoration":{"background":{"desktop":{"value":{"color":"#101820"}}}}},' . self::BV . '} -->'
            . '<!-- wp:divi/row {' . self::BV . '} --><!-- wp:divi/column {"module":{"advanced":{"type":{"desktop":{"value":"4_4"}}}},' . self::BV . '} -->'
            . '<!-- wp:divi/heading {"title":{"innerContent":{"desktop":{"value":"Fresh bread, daily"}},"decoration":{"font":{"font":{"desktop":{"value":{"headingLevel":"h1","color":"#ffffff"}}}}}},' . self::BV . '} /-->'
            . '<!-- wp:divi/text {"content":{"innerContent":{"desktop":{"value":"' . $para . '"}}},' . self::BV . '} /-->'
            . '<!-- wp:divi/button {"button":{"innerContent":{"desktop":{"value":{"text":"Order now","linkUrl":"https://example.com/order"}}}},' . self::BV . '} /-->'
            . '<!-- wp:divi/image {"image":{"innerContent":{"desktop":{"value":{"src":"https://example.com/a.jpg","alt":"A loaf of bread"}}}},' . self::BV . '} /-->'
            . '<!-- /wp:divi/column --><!-- /wp:divi/row --><!-- /wp:divi/section --><!-- /wp:divi/placeholder -->';
    }

    /** @return array<string,array<string,mixed>> slots by id */
    private static function byId( string $content ): array
    {
        $out = [];
        foreach ( PageTexts::slots( $content ) as $row ) {
            $out[ $row['id'] ] = $row;
        }

        return $out;
    }

    public function testThePageReadsAsATableOfWords(): void
    {
        $slots = self::byId( self::page() );
        $this->assertSame( [ 'heading.0', 'text.0.body.0', 'text.0.body.1', 'button.0.text', 'image.0.alt' ], array_keys( $slots ) );
        $this->assertSame( 'Fresh bread, daily', $slots['heading.0']['text'] );
        $this->assertSame( 'headline', $slots['heading.0']['role'] );
        $this->assertSame( 'divi/heading', $slots['heading.0']['block'] );
        $this->assertSame( 'Order now', $slots['button.0.text']['text'] );
        $this->assertSame( 'A loaf of bread', $slots['image.0.alt']['text'] );
        $this->assertSame( 'Open daily & late.', $slots['text.0.body.1']['text'], 'entities are shown as the words they stand for' );
    }

    public function testAParagraphWithInlineMarkupShowsItsHtml(): void
    {
        $slots = self::byId( self::page() );
        $this->assertTrue( $slots['text.0.body.0']['rich'] );
        $this->assertSame( 'Visit our <a href="https://example.com/menu" target="_blank">menu</a> and taste the <strong>fresh</strong> bread.', $slots['text.0.body.0']['html'] );
        $this->assertFalse( $slots['text.0.body.1']['rich'] );
        $this->assertArrayNotHasKey( 'html', $slots['text.0.body.1'] );
    }

    public function testLinksAndPicturesAreNotText(): void
    {
        $ids = array_keys( self::byId( self::page() ) );
        foreach ( $ids as $id ) {
            $this->assertStringNotContainsString( 'link', $id );
            $this->assertNotSame( 'image.0', $id );
        }
    }

    public function testTheHashIsStableAndChangesWithTheContent(): void
    {
        $this->assertSame( PageTexts::hash( self::page() ), PageTexts::hash( self::page() ) );
        $this->assertNotSame( PageTexts::hash( self::page() ), PageTexts::hash( self::page() . ' ' ) );
        $this->assertSame( 16, strlen( PageTexts::hash( '' ) ) );
    }

    public function testRewritingWordsChangesOnlyWords(): void
    {
        $before = self::page();
        $r      = PageTexts::apply( $before, [
            'heading.0'     => 'Pan fresco, cada día',
            'button.0.text' => 'Pide ahora',
            'image.0.alt'   => 'Una hogaza de pan',
            'text.0.body.1' => 'Abierto todos los días y hasta tarde.',
        ] );
        $this->assertTrue( $r['ok'] );
        $this->assertSame( [ 'heading.0', 'text.0.body.1', 'button.0.text', 'image.0.alt' ], $r['applied'] );
        $this->assertTrue( PageTexts::verify( $before, $r['content'] ) );
        $after = self::byId( $r['content'] );
        $this->assertSame( 'Pan fresco, cada día', $after['heading.0']['text'] );
        $this->assertSame( 'Pide ahora', $after['button.0.text']['text'] );
        $this->assertSame( 'Una hogaza de pan', $after['image.0.alt']['text'] );
        // The link, the colour and the heading level are the owner's, and are still there.
        $this->assertStringContainsString( '"linkUrl":"https://example.com/order"', $r['content'] );
        $this->assertStringContainsString( '"color":"#ffffff"', $r['content'] );
        $this->assertStringContainsString( '"headingLevel":"h1"', $r['content'] );
        $this->assertTrue( LayoutGate::check( $r['content'], $before )->isValid() );
    }

    public function testABlockThatIsNotTouchedKeepsItsBytes(): void
    {
        $before = self::page();
        $r      = PageTexts::apply( $before, [ 'heading.0' => 'New headline' ] );
        $this->assertStringContainsString( '<!-- wp:divi/button {"button":{"innerContent":{"desktop":{"value":{"text":"Order now","linkUrl":"https://example.com/order"}}}},"builderVersion":"5.19.1"} /-->', $r['content'] );
    }

    public function testAParagraphKeepsItsLinkWhileTheWordsAroundItChange(): void
    {
        $before = self::page();
        $r      = PageTexts::apply( $before, [ 'text.0.body.0' => 'Visita nuestro <a href="https://example.com/menu" target="_blank">menú</a> y prueba el pan <strong>fresco</strong>.' ] );
        $this->assertTrue( $r['ok'] );
        $this->assertSame( [ 'text.0.body.0' ], $r['applied'] );
        $this->assertTrue( PageTexts::verify( $before, $r['content'] ) );
        $this->assertStringContainsString( 'href=\"https://example.com/menu\" target=\"_blank\"', str_replace( [ '\u003c', '\u003e' ], [ '<', '>' ], $r['content'] ) . '' ?: '' );
        $this->assertSame( 'Visita nuestro <a href="https://example.com/menu" target="_blank">menú</a> y prueba el pan <strong>fresco</strong>.', self::byId( $r['content'] )['text.0.body.0']['html'] );
    }

    /** @return array<string,array{string,string}> */
    public static function badMarkup(): array
    {
        return [
            'link target changed' => [ 'Visit <a href="https://evil.example/">menu</a> and <strong>fresh</strong>.', 'MARKUP_CHANGED' ],
            'link dropped'        => [ 'Visit the menu and <strong>fresh</strong> bread.', 'MARKUP_CHANGED' ],
            'a tag added'         => [ 'Visit <a href="https://example.com/menu" target="_blank">menu</a> and <strong>fresh</strong> <em>bread</em>.', 'MARKUP_CHANGED' ],
            'a script added'      => [ 'Visit <a href="https://example.com/menu" target="_blank">menu</a> and <strong>fresh</strong><script>x()</script>.', 'MARKUP_CHANGED' ],
            'closed out of order' => [ 'Visit </a>menu<a href="https://example.com/menu" target="_blank"> and <strong>fresh</strong>.', 'MARKUP_UNBALANCED' ],
            'a stray bracket'     => [ 'Visit <a href="https://example.com/menu" target="_blank">menu</a> and <strong>fresh</strong> 1 < 2.', 'MARKUP_INVALID' ],
            'a comment'           => [ 'Visit <a href="https://example.com/menu" target="_blank">menu</a> and <strong>fresh</strong><!-- x -->.', 'MARKUP_INVALID' ],
        ];
    }

    #[DataProvider( 'badMarkup' )]
    public function testInlineMarkupMayNotBeChangedOnlyMoved( string $value, string $code ): void
    {
        $before = self::page();
        $r      = PageTexts::apply( $before, [ 'text.0.body.0' => $value ] );
        $this->assertSame( [ 'text.0.body.0' => $code ], $r['refused'] );
        $this->assertSame( [], $r['applied'] );
        $this->assertSame( $before, $r['content'] );
    }

    public function testValuesThatAreNotUsableAreRefusedByReasonAndNothingElseIsLost(): void
    {
        $before = self::page();
        $r      = PageTexts::apply( $before, [
            'heading.0'     => 'Fine headline',
            'button.0.text' => '   ',
            'image.0.alt'   => 42,
            'nope.9'        => 'x',
            'text.0.body.1' => "bad\x01control",
        ] );
        $this->assertSame( [ 'heading.0' ], $r['applied'] );
        $this->assertSame( [ 'button.0.text' => 'EMPTY', 'image.0.alt' => 'WRONG_TYPE', 'text.0.body.1' => 'TEXT_INVALID' ], $r['refused'] );
        $this->assertSame( [ 'nope.9' ], $r['unknown'] );
        $this->assertTrue( PageTexts::verify( $before, $r['content'] ) );
    }

    public function testATextThatEqualsTheCurrentOneIsUnchangedAndWritesNothing(): void
    {
        $before = self::page();
        $r      = PageTexts::apply( $before, [ 'heading.0' => 'Fresh bread, daily', 'text.0.body.1' => 'Open daily & late.', 'text.0.body.0' => 'Visit our <a href="https://example.com/menu" target="_blank">menu</a> and taste the <strong>fresh</strong> bread.' ] );
        $this->assertSame( [], $r['applied'] );
        $this->assertSame( [ 'heading.0', 'text.0.body.1', 'text.0.body.0' ], $r['unchanged'] );
        $this->assertSame( $before, $r['content'] );
    }

    /** @return array<string,array{string}> */
    public static function hostile(): array
    {
        return [
            'script'           => [ '<script>alert(1)</script>' ],
            'block comment'    => [ '<!-- wp:divi/code {"x":1} /--> -->' ],
            'colour token'     => [ '{{aied:color:accent}}' ],
            'kit marker'       => [ '{"aied":{"kit":"control"}}' ],
            'dynamic content'  => [ '$variable({"type":"content","value":{"name":"post_title"}})$' ],
            'quotes'           => [ '"double" \'single\' `tick`' ],
            'backslash'        => [ 'C:\\path\\u003c\\n' ],
            'json breaker'     => [ '"}}} /-->' ],
            'html entity'      => [ '&lt;b&gt; &amp;amp; &#60;' ],
            'unicode'          => [ "日本語 – ñandú 😀 \u{202E}rtl" ],
            'long'             => [ str_repeat( 'word ', 4000 ) ],
        ];
    }

    #[DataProvider( 'hostile' )]
    public function testHostileTextIsStoredAsWordsAndNeverAsMarkup( string $text ): void
    {
        $before = self::page();
        $r      = PageTexts::apply( $before, [ 'heading.0' => $text, 'image.0.alt' => $text ] );
        $this->assertTrue( $r['ok'], 'refused: ' . json_encode( $r['refused'] ) );
        $this->assertSame( [ 'heading.0', 'image.0.alt' ], $r['applied'] );
        $this->assertTrue( PageTexts::verify( $before, $r['content'] ), 'only words changed' );
        $this->assertSame( array_keys( self::byId( $before ) ), array_keys( self::byId( $r['content'] ) ), 'the same slots, in the same order' );
        $this->assertSame( trim( $text ), trim( self::byId( $r['content'] )['heading.0']['text'] ), 'read back as the same words' );
        $verdict = LayoutGate::check( $r['content'], $before );
        $codes   = array_unique( array_map( static fn ( $v ) => $v->code(), $verdict->violations() ) );
        // Text that spells a Code module's block comment is refused by the gate even though it is stored escaped: it fails closed.
        $this->assertSame( str_contains( $text, 'wp:divi/code' ) ? [ 'CODE_MODULE_NOT_ALLOWED' ] : [], array_values( $codes ) );
        // The written text cannot open a block or form a token.
        $this->assertSame( substr_count( $before, '<!-- wp:divi/' ), substr_count( $r['content'], '<!-- wp:divi/' ) );
        $this->assertStringNotContainsString( '{{aied:', $r['content'] );
        $this->assertStringNotContainsString( '$variable(', $r['content'] );
    }

    public function testVerifyCatchesAnythingBeyondWords(): void
    {
        $before = self::page();
        $this->assertTrue( PageTexts::verify( $before, $before ) );
        $this->assertFalse( PageTexts::verify( $before, str_replace( '#101820', '#ffffff', $before ) ), 'a colour changed' );
        $this->assertFalse( PageTexts::verify( $before, str_replace( 'https://example.com/order', 'https://example.com/other', $before ) ), 'a link changed' );
        $this->assertFalse( PageTexts::verify( $before, str_replace( '"h1"', '"h2"', $before ) ), 'a heading level changed' );
        $this->assertFalse( PageTexts::verify( $before, str_replace( '<!-- wp:divi/button', '<!-- wp:divi/blurb', str_replace( '<!-- wp:divi/button', '<!-- wp:divi/button', $before ) ) ), 'a block type changed' );
        $this->assertFalse( PageTexts::verify( $before, str_replace( '<!-- /wp:divi/column -->', '', $before ) ), 'a block comment lost' );
        $this->assertFalse( PageTexts::verify( $before, $before . '<!-- wp:divi/divider {} /-->' ), 'a block added' );
        $this->assertFalse( PageTexts::verify( $before, str_replace( 'target=\"_blank\"', 'target=\"_self\"', $before ) ), 'an inline attribute changed' );
        $this->assertFalse( PageTexts::verify( $before, 'nonsense' . $before ), 'text between blocks added' );
        $this->assertTrue( PageTexts::verify( $before, str_replace( 'Fresh bread, daily', 'Anything', $before ) ), 'a headline rewritten' );
    }

    public function testRandomTextNeverBreaksTheInvariant(): void
    {
        mt_srand( (int) ( getenv( 'AIED_SEED' ) ?: 7 ) );
        $alphabet = [ '<', '>', '&', '"', "'", '{', '}', '$', '-', '\\', '/', '!', 'a', 'B', ' ', "\n", 'é', '日', '😀', '(', ')', '=', ';', '#', '%' ];
        $before   = self::page();
        for ( $i = 0; $i < 300; $i++ ) {
            $text = '';
            $len  = mt_rand( 1, 60 );
            for ( $j = 0; $j < $len; $j++ ) {
                $text .= $alphabet[ mt_rand( 0, count( $alphabet ) - 1 ) ];
            }
            $r = PageTexts::apply( $before, [ 'heading.0' => $text, 'button.0.text' => $text, 'image.0.alt' => $text, 'text.0.body.1' => $text, 'text.0.body.0' => $text ] );
            $this->assertTrue( $r['ok'], 'text: ' . json_encode( $text ) );
            $this->assertTrue( PageTexts::verify( $before, $r['content'] ), 'text: ' . json_encode( $text ) );
            $this->assertTrue( LayoutGate::check( $r['content'], $before )->isValid(), 'text: ' . json_encode( $text ) );
            $this->assertSame( substr_count( $before, '<!-- wp:divi/' ), substr_count( $r['content'], '<!-- wp:divi/' ) );
            if ( [] === $r['refused'] ) {
                $this->assertSame( trim( $text ), self::byId( $r['content'] )['heading.0']['text'] );
            }
        }
    }

    public function testItIsDeterministic(): void
    {
        $a = PageTexts::apply( self::page(), [ 'heading.0' => 'Same', 'button.0.text' => 'Go' ] );
        $b = PageTexts::apply( self::page(), [ 'button.0.text' => 'Go', 'heading.0' => 'Same' ] );
        $this->assertSame( $a, $b );
    }

    public function testSlotsReadTheRealBuilderExports(): void
    {
        foreach ( glob( __DIR__ . '/../fixtures/valid/*.json' ) ?: [] as $file ) {
            $j = json_decode( (string) file_get_contents( $file ), true );
            $c = is_array( $j ) ? ( $j['post_content'] ?? null ) : null;
            if ( ! is_string( $c ) ) {
                continue;
            }
            $slots = PageTexts::slots( $c );
            foreach ( $slots as $s ) {
                $this->assertContains( $s['block'], array_unique( array_column( StudioSlots::extract( $c ), 'block' ) ) );
            }
            if ( [] === $slots ) {
                continue;
            }
            // Rewriting every text slot with itself changes nothing, and with new words keeps the structure.
            $values = [];
            foreach ( $slots as $s ) {
                $values[ $s['id'] ] = $s['rich'] && isset( $s['html'] ) ? $s['html'] : $s['text'];
            }
            $same = PageTexts::apply( $c, $values );
            $this->assertTrue( $same['ok'], basename( $file ) );
            $this->assertSame( $c, $same['content'], basename( $file ) . ': writing the same words back is a no-op' );
            $new = [];
            foreach ( $slots as $s ) {
                $new[ $s['id'] ] = $s['rich'] && isset( $s['html'] ) ? $s['html'] : 'Changed ' . $s['id'];
            }
            $r = PageTexts::apply( $c, $new );
            $this->assertTrue( $r['ok'], basename( $file ) );
            $this->assertTrue( PageTexts::verify( $c, $r['content'] ), basename( $file ) );
        }
    }
}
