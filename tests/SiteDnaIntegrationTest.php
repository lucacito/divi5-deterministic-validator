<?php

declare(strict_types=1);

namespace Divi5Validator\Tests;

use AiEditorDivi5\WP\DesignLanguages;
use AiEditorDivi5\WP\LayoutGate;
use AiEditorDivi5\WP\SectionRecipes;
use AiEditorDivi5\WP\SiteDna;
use AiEditorDivi5\WP\SiteDnaScan;
use AiEditorDivi5\WP\SiteDnaService;
use AiEditorDivi5\WP\SiteDnaStore;
use AiEditorDivi5\WP\StudioBrief;
use AiEditorDivi5\WP\StudioCompiler;
use AiEditorDivi5\WP\StyleGuide;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/WpRestShims.php';
require_once __DIR__ . '/../wp-plugin/src/autoload.php';

/** Once the owner uses their site's look, `site` is a language like the ten that ship: guides, recipes and Lab all take it. */
final class SiteDnaIntegrationTest extends TestCase
{
    private const BV = '"builderVersion":"5.19.1"';

    private static function sitePage(): string
    {
        return '<!-- wp:divi/placeholder --><!-- wp:divi/section {"module":{"decoration":{"background":{"desktop":{"value":{"color":"#ffffff"}}},"spacing":{"desktop":{"value":{"padding":{"top":"96px","bottom":"96px"}}}}}},' . self::BV . '} -->'
            . '<!-- wp:divi/row {' . self::BV . '} --><!-- wp:divi/column {' . self::BV . '} -->'
            . '<!-- wp:divi/heading {"title":{"innerContent":{"desktop":{"value":"Hello"}},"decoration":{"font":{"font":{"desktop":{"value":{"headingLevel":"h1","color":"#102a43"}}}}}},' . self::BV . '} /-->'
            . '<!-- wp:divi/button {"button":{"innerContent":{"desktop":{"value":{"text":"Go"}}},"decoration":{"background":{"desktop":{"value":{"color":"#0b6bcb"}}},"border":{"desktop":{"value":{"radius":{"topLeft":"8px"}}}}}},' . self::BV . '} /-->'
            . '<!-- /wp:divi/column --><!-- /wp:divi/row --><!-- /wp:divi/section --><!-- /wp:divi/placeholder -->';
    }

    protected function setUp(): void
    {
        $GLOBALS['__wp_options']         = [];
        $GLOBALS['__wp_transients']      = [];
        $GLOBALS['__wp_current_user_id'] = 7;
        DesignLanguages::clearCache();
    }

    protected function tearDown(): void
    {
        $GLOBALS['__wp_options']    = [];
        $GLOBALS['__wp_transients'] = [];
        unset( $GLOBALS['__wp_current_user_id'] );
        DesignLanguages::clearCache();
    }

    private function adopt(): void
    {
        $r = SiteDnaService::analyseContents( [ self::sitePage() ] );
        $this->assertTrue( $r['ok'], json_encode( $r['problems'] ) );
        SiteDnaService::remember( 7, $r );
        $this->assertTrue( SiteDnaService::adopt( 7 ) );
    }

    public function testWithoutTheOwnersChoiceThereAreTenLanguagesAndNoSiteLanguage(): void
    {
        $this->assertCount( 10, DesignLanguages::ids() );
        $this->assertNull( DesignLanguages::get( 'site' ) );
        $this->assertNull( SectionRecipes::recipe( 'hero-cta', 'site' ) );
    }

    public function testAdoptingMakesSiteALanguageNextToTheTen(): void
    {
        $this->adopt();
        $this->assertCount( 11, DesignLanguages::ids() );
        $this->assertSame( 'site', DesignLanguages::ids()[10] );
        $lang = DesignLanguages::get( 'site' );
        $this->assertSame( '#0b6bcb', $lang['colors']['accent'] );
        $this->assertNull( SiteDnaService::preview( 7 ), 'the preview is used up' );
    }

    public function testRecipesAreServedInTheSitesColoursAndStayValid(): void
    {
        $this->adopt();
        foreach ( SectionRecipes::names() as $name ) {
            $markup = SectionRecipes::recipe( $name, 'site' );
            $this->assertNotNull( $markup, $name );
            $this->assertStringNotContainsString( '{{aied:', $markup, $name );
        }
        $hero = (string) SectionRecipes::recipe( 'hero-cta', 'site' );
        $this->assertStringContainsString( '#0b6bcb', $hero );
        $page = '<!-- wp:divi/placeholder -->' . $hero . '<!-- /wp:divi/placeholder -->';
        $this->assertTrue( LayoutGate::check( $page )->isValid() );
    }

    public function testGuidesNameAndDescribeTheSiteLook(): void
    {
        $this->adopt();
        $this->assertStringContainsString( 'site', DesignLanguages::markdown() );
        $brief = DesignLanguages::markdown( 'site' );
        $this->assertStringContainsString( 'Your site', $brief );
        $this->assertStringContainsString( '#0b6bcb', $brief );
        $topic = StyleGuide::markdown( 'design-language:site' );
        $this->assertStringContainsString( 'Your site', $topic );
        $this->assertLessThanOrEqual( 10000, strlen( $topic ) );
    }

    public function testLabTakesTheSiteLanguage(): void
    {
        $this->adopt();
        $brief = [
            'version' => 1, 'title' => 'About', 'goal' => 'explain', 'language' => 'site',
            'sections' => [ [ 'recipe' => 'hero-cta' ], [ 'recipe' => 'card-grid-3' ] ],
        ];
        $this->assertSame( [], StudioBrief::check( $brief )['problems'] ?? [] );
        $built = StudioCompiler::compile( $brief );
        $this->assertTrue( $built['ok'], json_encode( $built['refused'] ?? [] ) );
        $this->assertStringContainsString( '#0b6bcb', (string) $built['markup'] );
    }

    public function testALanguageThatFailsTheProofIsNeverStored(): void
    {
        $r = SiteDnaService::analyseContents( [ self::sitePage() ] );
        $bad = $r['language'];
        $bad['colors']['text'] = '#cccccc';
        $this->assertFalse( SiteDnaStore::save( $bad ) );
        $this->assertCount( 10, DesignLanguages::ids() );
        $this->assertFalse( SiteDnaStore::save( [ 'id' => 'editorial' ] + $bad ) );
    }

    public function testACorruptOrStaleStoredValueIsIgnored(): void
    {
        foreach ( [ 'not json', '{"id":"site"}', json_encode( [ 'id' => 'other' ] ), '[]', '' ] as $junk ) {
            $GLOBALS['__wp_options'][ SiteDnaStore::OPTION ] = $junk;
            DesignLanguages::clearCache();
            $this->assertCount( 10, DesignLanguages::ids(), (string) $junk );
        }
        $r = SiteDnaService::analyseContents( [ self::sitePage() ] );
        $stale = $r['language'];
        $stale['kit'] = 'a-kit-that-was-removed';
        $GLOBALS['__wp_options'][ SiteDnaStore::OPTION ] = json_encode( $stale );
        DesignLanguages::clearCache();
        $this->assertCount( 10, DesignLanguages::ids() );
    }

    public function testRemovingItBringsBackTheTen(): void
    {
        $this->adopt();
        SiteDnaStore::delete();
        $this->assertCount( 10, DesignLanguages::ids() );
        $this->assertNull( DesignLanguages::get( 'site' ) );
    }

    public function testTheSiteLanguageCannotShadowAShippedOne(): void
    {
        $r = SiteDnaService::analyseContents( [ self::sitePage() ] );
        $l = $r['language'];
        $GLOBALS['__wp_options'][ SiteDnaStore::OPTION ] = json_encode( [ 'id' => 'editorial' ] + $l );
        DesignLanguages::clearCache();
        $this->assertSame( 'Editorial', DesignLanguages::get( 'editorial' )['title'] );
        $this->assertCount( 10, DesignLanguages::ids() );
    }

    public function testNothingToReadMeansNothingToAdopt(): void
    {
        $r = SiteDnaService::analyseContents( [] );
        SiteDnaService::remember( 7, $r );
        $this->assertFalse( SiteDnaService::adopt( 7 ) );
        $this->assertCount( 10, DesignLanguages::ids() );
        $this->assertFalse( SiteDnaService::adopt( 8 ), 'a look remembered for one person is not used by another' );
    }
}
