<?php

declare(strict_types=1);

namespace Divi5Validator\Tests;

use AiEditorDivi5\WP\AccessibilityCheck;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../wp-plugin/src/autoload.php';
require_once __DIR__ . '/../wp-plugin/src/AccessibilityCheck.php';

/**
 * AccessibilityCheck: advice about what a layout would make hard for a visitor who cannot see it, read small print or use a mouse.
 * Only what the markup proves is reported as "definite"; what depends on a person's intent (an image that may be decorative, a
 * link label that may be clear from context) is "possible". It never blocks, never rewrites, and never claims a page complies
 * with anything.
 */
class AccessibilityCheckTest extends TestCase
{
    private const BV = '"builderVersion":"5.19.1"';

    private static function heading( string $text, ?string $level ): string
    {
        $font = null === $level ? '' : ',"decoration":{"font":{"font":{"desktop":{"value":{"headingLevel":"' . $level . '"}}}}}';

        return '<!-- wp:divi/heading {"title":{"innerContent":{"desktop":{"value":' . json_encode( $text ) . '}}' . $font . '},' . self::BV . '} /-->';
    }

    private static function image( ?string $alt, string $src = 'https://example.com/a.jpg' ): string
    {
        $v = [ 'src' => $src ];
        if ( null !== $alt ) {
            $v['alt'] = $alt;
        }

        return '<!-- wp:divi/image {"image":{"innerContent":{"desktop":{"value":' . json_encode( $v ) . '}}},' . self::BV . '} /-->';
    }

    private static function button( string $text ): string
    {
        return '<!-- wp:divi/button {"button":{"innerContent":{"desktop":{"value":{"text":' . json_encode( $text ) . ',"linkUrl":"https://example.com/x"}}}},' . self::BV . '} /-->';
    }

    private static function page( string $inColumn ): string
    {
        return '<!-- wp:divi/placeholder --><!-- wp:divi/section {' . self::BV . '} --><!-- wp:divi/row {' . self::BV . '} -->'
            . '<!-- wp:divi/column {"module":{"advanced":{"type":{"desktop":{"value":"4_4"}}}},' . self::BV . '} -->'
            . $inColumn
            . '<!-- /wp:divi/column --><!-- /wp:divi/row --><!-- /wp:divi/section --><!-- /wp:divi/placeholder -->';
    }

    /** @return list<string> the codes of definite and possible findings, in order */
    private static function codes( string $inColumn ): array
    {
        $r = AccessibilityCheck::check( self::page( $inColumn ) );

        return array_merge( array_column( $r['definite'], 'code' ), array_column( $r['possible'], 'code' ) );
    }

    public function testACleanPageHasNothingAndNoAdvisory(): void
    {
        $page = self::page( self::heading( 'Title', 'h1' ) . self::heading( 'Part', 'h2' ) . self::image( 'A red bicycle leaning on a wall' ) . self::button( 'Book a visit' ) );
        $r    = AccessibilityCheck::check( $page );
        $this->assertSame( [], $r['definite'] );
        $this->assertSame( [], $r['possible'] );
        $this->assertNull( AccessibilityCheck::advise( $page ) );
    }

    public function testASkippedHeadingLevelIsDefinite(): void
    {
        $this->assertSame( [ 'HEADING_LEVEL_SKIPPED' ], self::codes( self::heading( 'A', 'h2' ) . self::heading( 'B', 'h4' ) ) );
    }

    public function testGoingBackUpOrDownByOneIsFine(): void
    {
        $this->assertSame( [], self::codes( self::heading( 'A', 'h2' ) . self::heading( 'B', 'h3' ) . self::heading( 'C', 'h4' ) . self::heading( 'D', 'h2' ) . self::heading( 'E', 'h3' ) ) );
    }

    public function testTheFirstHeadingMayStartAnywhere(): void
    {
        $this->assertSame( [], self::codes( self::heading( 'A', 'h3' ) ) );
    }

    public function testAKickerAboveAHigherRankedHeadingDoesNotTakePartInTheOrder(): void
    {
        // The eyebrow pattern the library uses: a small h4 label, then the real h2 or h3 title.
        $this->assertSame( [], self::codes( self::heading( 'Label', 'h4' ) . self::heading( 'Title', 'h2' ) . self::heading( 'Label', 'h4' ) . self::heading( 'Item', 'h3' ) . self::heading( 'Label', 'h4' ) . self::heading( 'Item 2', 'h3' ) ) );
    }

    public function testAKickerAfterAnH2WhoseTitleFollowsIsStillAKicker(): void
    {
        $this->assertSame( [], self::codes( self::heading( 'Title', 'h2' ) . self::heading( 'Next label', 'h4' ) . self::heading( 'Next title', 'h2' ) ) );
    }

    public function testADeeperHeadingFollowedByAnEqualOrDeeperOneIsNotAKicker(): void
    {
        $this->assertSame( [ 'HEADING_LEVEL_SKIPPED' ], self::codes( self::heading( 'Title', 'h2' ) . self::heading( 'Deep', 'h4' ) . self::heading( 'Deeper', 'h5' ) ) );
        $this->assertSame( [ 'HEADING_LEVEL_SKIPPED' ], self::codes( self::heading( 'Title', 'h2' ) . self::heading( 'Deep', 'h4' ) . self::heading( 'Same', 'h4' ) ) );
    }

    public function testAKickerStillCountsAsEmptyWhenItHasNoText(): void
    {
        $this->assertSame( [ 'HEADING_EMPTY' ], self::codes( self::heading( '', 'h4' ) . self::heading( 'Title', 'h2' ) ) );
    }

    public function testAHeadingWithoutAWrittenLevelIsNeitherJudgedNorBreaksTheOrder(): void
    {
        $this->assertSame( [], self::codes( self::heading( 'A', 'h2' ) . self::heading( 'B', null ) . self::heading( 'C', 'h3' ) ) );
    }

    public function testAnEmptyHeadingIsDefinite(): void
    {
        $this->assertSame( [ 'HEADING_EMPTY' ], self::codes( self::heading( '', 'h2' ) ) );
        $this->assertSame( [ 'HEADING_EMPTY' ], self::codes( self::heading( ' <br> ', 'h2' ) ) );
    }

    public function testAnEmptyButtonLabelIsDefinite(): void
    {
        $this->assertSame( [ 'BUTTON_NO_TEXT' ], self::codes( self::button( '  ' ) ) );
    }

    /** @return array<string, array{string, bool}> */
    public static function vague(): array
    {
        return [
            'click here'    => [ 'Click here', true ],
            'here'          => [ 'here.', true ],
            'link'          => [ 'Link', true ],
            'more'          => [ 'More', true ],
            'a real label'  => [ 'Download the price list', false ],
            'read more'     => [ 'Read more', false ],
            'contains here' => [ 'Find us here in town', false ],
        ];
    }

    /** @dataProvider vague */
    public function testVagueButtonLabelsArePossible( string $label, bool $flagged ): void
    {
        $this->assertSame( $flagged ? [ 'LINK_TEXT_VAGUE' ] : [], self::codes( self::button( $label ) ) );
    }

    public function testAnImageWithoutAltIsPossibleNotDefinite(): void
    {
        $r = AccessibilityCheck::check( self::page( self::image( null ) ) );
        $this->assertSame( [], $r['definite'] );
        $this->assertSame( [ 'IMAGE_ALT_MISSING' ], array_column( $r['possible'], 'code' ) );
        $this->assertStringContainsString( 'Media Library', $r['possible'][0]['message'] );
        $this->assertSame( [ 'IMAGE_ALT_MISSING' ], self::codes( self::image( '   ' ) ) );
    }

    public function testAnImageWithNoPictureIsNotJudged(): void
    {
        $this->assertSame( [], self::codes( self::image( null, '' ) ) );
    }

    /** @return array<string, array{string, bool}> */
    public static function alts(): array
    {
        return [
            'file name'       => [ 'IMG_4821.jpg', true ],
            'camera number'   => [ 'DSC 0042', true ],
            'plain extension' => [ 'team-photo.png', true ],
            'a description'   => [ 'The team at the 2025 open day', false ],
            'image word'      => [ 'Image of a harbour at dusk', false ],
        ];
    }

    /** @dataProvider alts */
    public function testAnAltThatIsAFileNameIsPossible( string $alt, bool $flagged ): void
    {
        $this->assertSame( $flagged ? [ 'IMAGE_ALT_IS_FILENAME' ] : [], self::codes( self::image( $alt ) ) );
    }

    public function testAVeryLongAltIsPossible(): void
    {
        $this->assertSame( [ 'IMAGE_ALT_TOO_LONG' ], self::codes( self::image( str_repeat( 'word ', 40 ) ) ) );
    }

    public function testAContactFieldWithoutALabelIsDefinite(): void
    {
        $field = '<!-- wp:divi/contact-field {"fieldItem":{"advanced":{"type":{"desktop":{"value":"input"}}},"innerContent":{"desktop":{"value":""}}},' . self::BV . '} /-->';
        $this->assertSame( [ 'FORM_FIELD_NO_LABEL' ], self::codes( $field ) );
        $named = '<!-- wp:divi/contact-field {"fieldItem":{"innerContent":{"desktop":{"value":"Name"}}},' . self::BV . '} /-->';
        $this->assertSame( [], self::codes( $named ) );
    }

    public function testContrastFailuresAreCarriedAlongFromTheContrastCheck(): void
    {
        $page = '<!-- wp:divi/placeholder --><!-- wp:divi/section {"module":{"decoration":{"background":{"desktop":{"value":{"color":"#ffffff"}}}}},' . self::BV . '} -->'
            . '<!-- wp:divi/row {' . self::BV . '} --><!-- wp:divi/column {' . self::BV . '} -->'
            . '<!-- wp:divi/heading {"title":{"innerContent":{"desktop":{"value":"Pale"}},"decoration":{"font":{"font":{"desktop":{"value":{"headingLevel":"h2","color":"#dddddd"}}}}}},' . self::BV . '} /-->'
            . '<!-- /wp:divi/column --><!-- /wp:divi/row --><!-- /wp:divi/section --><!-- /wp:divi/placeholder -->';
        $r = AccessibilityCheck::check( $page );
        $this->assertSame( 'LOW_CONTRAST', $r['contrast'][0]['code'] );
        $this->assertNotNull( AccessibilityCheck::advise( $page ) );
    }

    public function testTheAdviceIsHonestAboutWhatItDoesNotJudge(): void
    {
        $advice = AccessibilityCheck::advise( self::page( self::heading( 'A', 'h2' ) . self::heading( 'B', 'h5' ) ) );
        $this->assertNotNull( $advice );
        $this->assertStringContainsString( 'advice', strtolower( $advice['note'] ) );
        $this->assertStringContainsString( 'not a statement of compliance', $advice['note'] );
        $this->assertStringContainsString( 'keyboard', $advice['not_judged'] );
        $this->assertSame( 1, $advice['counts']['definite'] );
    }

    public function testFindingsAreCappedAndTheRestCounted(): void
    {
        $many = str_repeat( self::button( '' ), 40 );
        $r    = AccessibilityCheck::advise( self::page( $many ) );
        $this->assertNotNull( $r );
        $this->assertCount( AccessibilityCheck::MAX_LISTED, $r['definite'] );
        $this->assertSame( 40, $r['counts']['definite'] );
    }

    public function testEachFindingNamesItsBlockPathAndHowToFixIt(): void
    {
        $r = AccessibilityCheck::check( self::page( self::heading( 'A', 'h2' ) . self::heading( 'B', 'h4' ) ) );
        $f = $r['definite'][0];
        $this->assertStringContainsString( 'divi/heading', $f['path'] );
        $this->assertNotSame( '', $f['message'] );
        $this->assertNotSame( '', $f['fix'] );
    }

    public function testItIsDeterministicAndHarmlessOnGarbage(): void
    {
        $page = self::page( self::heading( 'A', 'h2' ) . self::heading( 'B', 'h4' ) );
        $this->assertSame( AccessibilityCheck::check( $page ), AccessibilityCheck::check( $page ) );
        $this->assertNull( AccessibilityCheck::advise( '' ) );
        $this->assertNull( AccessibilityCheck::advise( '<!-- wp:divi/heading {nope' ) );
    }
}
