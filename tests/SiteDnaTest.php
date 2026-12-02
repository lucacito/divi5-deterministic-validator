<?php

declare(strict_types=1);

namespace Divi5Validator\Tests;

use AiEditorDivi5\WP\ContrastCheck;
use AiEditorDivi5\WP\DesignLanguages;
use AiEditorDivi5\WP\SectionRecipes;
use AiEditorDivi5\WP\SiteDna;
use AiEditorDivi5\WP\SiteDnaScan;
use AiEditorDivi5\WP\StyleKits;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/WpRestShims.php';
require_once __DIR__ . '/../wp-plugin/src/autoload.php';

/** Site DNA: a design language taken from a site's own pages, served only when it is proven readable. */
final class SiteDnaTest extends TestCase
{
    private const BV = '"builderVersion":"5.19.1"';

    /** A one-section page in the site's colours. */
    private static function page( string $bg, string $heading, string $body, string $button, int $radius = 8, int $padding = 96, string $family = 'Inter' ): string
    {
        $pad = '"spacing":{"desktop":{"value":{"padding":{"top":"' . $padding . 'px","bottom":"' . $padding . 'px"}}}}';

        return '<!-- wp:divi/placeholder --><!-- wp:divi/section {"module":{"decoration":{"background":{"desktop":{"value":{"color":"' . $bg . '"}}},' . $pad . '}},' . self::BV . '} -->'
            . '<!-- wp:divi/row {' . self::BV . '} --><!-- wp:divi/column {' . self::BV . '} -->'
            . '<!-- wp:divi/heading {"title":{"innerContent":{"desktop":{"value":"Hello"}},"decoration":{"font":{"font":{"desktop":{"value":{"headingLevel":"h1","color":"' . $heading . '","family":"' . $family . '"}}}}}},' . self::BV . '} /-->'
            . '<!-- wp:divi/text {"content":{"innerContent":{"desktop":{"value":"<p>Body</p>"}},"decoration":{"bodyFont":{"body":{"font":{"desktop":{"value":{"color":"' . $body . '","family":"' . $family . '"}}}}}}},' . self::BV . '} /-->'
            . '<!-- wp:divi/button {"button":{"innerContent":{"desktop":{"value":{"text":"Go"}}},"decoration":{"background":{"desktop":{"value":{"color":"' . $button . '"}}},"border":{"desktop":{"value":{"radius":{"topLeft":"' . $radius . 'px"}}}}}},' . self::BV . '} /-->'
            . '<!-- /wp:divi/column --><!-- /wp:divi/row --><!-- /wp:divi/section --><!-- /wp:divi/placeholder -->';
    }

    /** @return array<string,mixed> */
    private static function derive( string $bg, string $heading, string $body, string $button, int $radius = 8, int $padding = 96, string $family = 'Inter' ): array
    {
        return SiteDna::derive( SiteDnaScan::scan( [ self::page( $bg, $heading, $body, $button, $radius, $padding, $family ) ] ) );
    }

    public function testTheScanTalliesWhatThePagesSay(): void
    {
        $s = SiteDnaScan::scan( [ self::page( '#fafafa', '#112233', '#334455', '#e8590c', 12, 96 ), self::page( '#fafafa', '#112233', '#334455', '#e8590c', 12, 96 ) ] );
        $this->assertSame( 2, $s['pages'] );
        $this->assertSame( [ '#fafafa' => 2 ], $s['bg'] );
        $this->assertSame( [ '#112233' => 2, '#334455' => 2 ], $s['text'] );
        $this->assertSame( [ '#e8590c' => 2 ], $s['button_bg'] );
        $this->assertSame( [ 12 => 2 ], $s['radius'] );
        $this->assertSame( [ 96 => 4 ], $s['padding'] );
        $this->assertSame( [ 'Inter' => 2 ], $s['fonts']['display'] );
    }

    public function testAGlobalColourIdIsResolvedAndAnUnreadableValueIsCountedAsSkipped(): void
    {
        $page = str_replace( '#e8590c', 'gcid-brand', self::page( '#fafafa', '#112233', '#334455', '#e8590c' ) );
        $s    = SiteDnaScan::scan( [ $page ], [ 'gcid-brand' => '#0a7cff' ] );
        $this->assertSame( [ '#0a7cff' => 1 ], $s['button_bg'] );
        $s2 = SiteDnaScan::scan( [ str_replace( '#e8590c', 'var(--x)', self::page( '#fafafa', '#112233', '#334455', '#e8590c' ) ) ] );
        $this->assertSame( [], $s2['button_bg'] );
        $this->assertSame( 1, $s2['skipped'] );
    }

    public function testGarbageAndHugePagesAreSkippedNotFatal(): void
    {
        $s = SiteDnaScan::scan( [ '', 'not blocks at all', '<!-- wp:divi/section {nope', str_repeat( 'x', SiteDnaScan::MAX_BYTES + 1 ) ] );
        $this->assertSame( 0, $s['pages'] );
    }

    public function testASiteWithItsOwnColoursGetsALanguageMadeOfThem(): void
    {
        $r = self::derive( '#ffffff', '#102a43', '#243b53', '#0b6bcb', 8, 96 );
        $this->assertTrue( $r['ok'], json_encode( $r['problems'] ) );
        $l = $r['language'];
        $this->assertSame( 'site', $l['id'] );
        $this->assertSame( '#102a43', $l['colors']['text'] );
        $this->assertSame( '#0b6bcb', $l['colors']['accent'] );
        $this->assertSame( '#ffffff', $l['colors']['bg'] );
        $this->assertContains( 'accent', $r['report']['from_site'] );
        $this->assertContains( 'text', $r['report']['from_site'] );
        $this->assertSame( [], DesignLanguages::valid( $l, null, SiteDna::weights() ) );
        $this->assertSame( [], SiteDna::proof( $l ) );
        $this->assertNotNull( StyleKits::get( $l['kit'] ) );
        $this->assertSame( [ 'desktop' => 96, 'tablet' => 64, 'phone' => 48 ], $l['section_space'] );
    }

    public function testAnAccentThatCannotCarryALabelIsNudgedAndSaidSo(): void
    {
        $r = self::derive( '#ffffff', '#102a43', '#243b53', '#ffe066' ); // pale yellow: white and dark labels both read badly at first
        $this->assertTrue( $r['ok'], json_encode( $r['problems'] ) );
        $c = $r['language']['colors'];
        $this->assertGreaterThanOrEqual( 4.5, DesignLanguages::contrast( $c['accent_text'], $c['accent'] ) );
        $this->assertGreaterThanOrEqual( 3.0, DesignLanguages::contrast( $c['accent'], $c['bg'] ) );
        $this->assertNotEmpty( array_filter( $r['report']['adjusted'], static fn ( string $s ): bool => str_starts_with( $s, 'accent: nudged' ) ) );
    }

    public function testAWeakTextColourIsReplacedAndSaidSo(): void
    {
        $r = self::derive( '#ffffff', '#aaaaaa', '#bbbbbb', '#0b6bcb' );
        $this->assertTrue( $r['ok'], json_encode( $r['problems'] ) );
        $this->assertSame( '#1a1a1a', $r['language']['colors']['text'] );
        $this->assertNotEmpty( array_filter( $r['report']['adjusted'], static fn ( string $s ): bool => str_starts_with( $s, 'text:' ) ) );
    }

    public function testADarkSiteGetsADarkLook(): void
    {
        $r = self::derive( '#0d1b2a', '#e0e6ee', '#c9d3df', '#4cc9f0' );
        $this->assertTrue( $r['ok'], json_encode( $r['problems'] ) );
        $this->assertTrue( $r['report']['dark'] );
        $c = $r['language']['colors'];
        $this->assertSame( '#0d1b2a', $c['bg'] );
        $this->assertGreaterThanOrEqual( 4.5, DesignLanguages::contrast( $c['text'], $c['surface'] ) );
    }

    public function testASiteWithNoAccentUsesItsTextColourAndSaysSo(): void
    {
        $r = self::derive( '#ffffff', '#222222', '#333333', '#555555' );
        $this->assertTrue( $r['ok'], json_encode( $r['problems'] ) );
        $this->assertSame( '#222222', $r['language']['colors']['accent'] );
        $this->assertNotEmpty( array_filter( $r['report']['adjusted'], static fn ( string $s ): bool => str_starts_with( $s, 'accent: the site has no accent' ) ) );
    }

    public function testNothingReadableIsRefusedNotInvented(): void
    {
        $r = SiteDna::derive( SiteDnaScan::scan( [] ) );
        $this->assertFalse( $r['ok'] );
        $this->assertNull( $r['language'] );
        $this->assertStringContainsString( 'nothing to take a look from', $r['problems'][0] );
    }

    public function testAFontIsTakenOnlyWhereTheWeightsAreProven(): void
    {
        $known = self::derive( '#ffffff', '#102a43', '#243b53', '#0b6bcb', 8, 96, 'Public Sans' );
        $this->assertTrue( $known['ok'], json_encode( $known['problems'] ) );
        $this->assertSame( 'Public Sans', $known['language']['fonts']['display'] );
        $this->assertContains( 'font:display', $known['report']['from_site'] );

        $unknown = self::derive( '#ffffff', '#102a43', '#243b53', '#0b6bcb', 8, 96, 'Some Obscure Font' );
        $this->assertTrue( $unknown['ok'] );
        $this->assertSame( 'IBM Plex Sans', $unknown['language']['fonts']['display'], 'the skeleton\'s font stays' );
        $this->assertNotEmpty( array_filter( $unknown['report']['kept'], static fn ( string $s ): bool => str_starts_with( $s, 'font:display' ) ) );
    }

    public function testTheButtonRadiusPicksTheNearestShippedLook(): void
    {
        $square = self::derive( '#ffffff', '#102a43', '#243b53', '#0b6bcb', 0 );
        $round  = self::derive( '#ffffff', '#102a43', '#243b53', '#0b6bcb', 999 );
        $this->assertNotSame( $square['language']['kit'], $round['language']['kit'] );
        $this->assertLessThanOrEqual( 4, (int) StyleKits::get( $square['language']['kit'] )['radius']['control'] );
        $this->assertGreaterThanOrEqual( 12, (int) StyleKits::get( $round['language']['kit'] )['radius']['control'] );
    }

    public function testTheSpacingFollowsTheSiteAndStaysInBounds(): void
    {
        foreach ( [ 8 => 56, 40 => 56, 120 => 120, 400 => 200 ] as $px => $desktop ) {
            $r = self::derive( '#ffffff', '#102a43', '#243b53', '#0b6bcb', 8, $px );
            $this->assertSame( $desktop, $r['language']['section_space']['desktop'], "padding {$px}" );
            $this->assertSame( [], DesignLanguages::sectionSpaceProblems( $r['language'] ) );
        }
    }

    public function testTheDerivedLanguageMentionsNoColourAndNothingUnsafe(): void
    {
        $l = self::derive( '#ffffff', '#102a43', '#243b53', '#0b6bcb' )['language'];
        foreach ( [ 'summary', 'radius', 'section_padding', 'shadow', 'rhythm', 'hero', 'cta' ] as $k ) {
            $this->assertDoesNotMatchRegularExpression( '/#[0-9a-f]{3,6}\b|[<>`]|\{\{/i', $l[ $k ], $k );
        }
    }

    public function testProofRefusesALanguageWhoseRecipesWouldBeUnreadable(): void
    {
        $l = self::derive( '#ffffff', '#102a43', '#243b53', '#0b6bcb' )['language'];
        $bad = $l;
        $bad['colors']['text'] = '#cccccc';
        $problems = SiteDna::proof( $bad );
        $this->assertNotSame( [], $problems );
        $this->assertStringStartsWith( 'palette:', $problems[0] );

        $bad2 = $l;
        $bad2['kit'] = 'no-such-kit';
        $this->assertNotSame( [], SiteDna::proof( $bad2 ) );
    }

    public function testItIsDeterministic(): void
    {
        $this->assertSame( self::derive( '#fafafa', '#112233', '#334455', '#e8590c' ), self::derive( '#fafafa', '#112233', '#334455', '#e8590c' ) );
    }

    public function testTheRuntimeFontTableIsDivisOwnFileForTheShippedLanguages(): void
    {
        $this->assertSame( file_get_contents( __DIR__ . '/../fixtures/shapes/font-weights.json' ), file_get_contents( __DIR__ . '/../wp-plugin/data/font-weights.json' ), 'the shipped table is a byte copy of the fixture' );
    }

    /** The property: whatever palette a site has, a language that is served is readable, and one that is not is refused. */
    public function testRandomSitePalettesAreEitherServedReadableOrRefused(): void
    {
        mt_srand( (int) ( getenv( 'AIED_SEED' ) ?: 11 ) );
        $n       = (int) ( getenv( 'AIED_DNA_N' ) ?: 60 );
        $served  = 0;
        $refused = 0;
        for ( $i = 0; $i < $n; $i++ ) {
            $hex = static fn (): string => sprintf( '#%02x%02x%02x', mt_rand( 0, 255 ), mt_rand( 0, 255 ), mt_rand( 0, 255 ) );
            $r   = self::derive( $hex(), $hex(), $hex(), $hex(), mt_rand( 0, 40 ), mt_rand( 0, 220 ) );
            if ( ! $r['ok'] ) {
                ++$refused;
                $this->assertNull( $r['language'] );
                $this->assertNotSame( [], $r['problems'] );
                continue;
            }
            ++$served;
            $l = $r['language'];
            $c = $l['colors'];
            // Independent of SiteDna::proof(): the palette and every recipe, checked here again.
            $this->assertSame( [], DesignLanguages::valid( $l, null, SiteDna::weights() ), "palette {$i}" );
            $this->assertGreaterThanOrEqual( 4.5, DesignLanguages::contrast( $c['text'], $c['bg'] ), "palette {$i} text/bg" );
            $this->assertGreaterThanOrEqual( 4.5, DesignLanguages::contrast( $c['text'], $c['surface'] ), "palette {$i} text/surface" );
            $this->assertGreaterThanOrEqual( 4.5, DesignLanguages::contrast( $c['accent_text'], $c['accent'] ), "palette {$i} accent_text/accent" );
            $kit = StyleKits::get( $l['kit'] );
            foreach ( SectionRecipes::names() as $name ) {
                $markup = SectionRecipes::resolveMarkup( (string) SectionRecipes::rawMarkup( $name ), $l, $kit );
                $this->assertNotNull( $markup, "{$name} palette {$i}" );
                $this->assertSame( [], ContrastCheck::check( (string) $markup )['problems'], "{$name} palette {$i} " . json_encode( $c ) );
            }
        }
        fwrite( STDERR, sprintf( "\nSite DNA property run: %d palettes, %d served, %d refused.\n", $n, $served, $refused ) );
        $this->assertGreaterThan( 0, $served );
    }
}
