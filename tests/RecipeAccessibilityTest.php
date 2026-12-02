<?php

declare(strict_types=1);

namespace Divi5Validator\Tests;

use AiEditorDivi5\WP\AccessibilityCheck;
use AiEditorDivi5\WP\DesignCheck;
use AiEditorDivi5\WP\SectionRecipes;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../wp-plugin/src/autoload.php';

/**
 * The plugin's own library must pass the plugin's own accessibility advice: no recipe, in any design language, may carry a
 * skipped heading level, an empty heading, button or form label, an image without alt text or with a file name, or text
 * below the contrast floor. Cap 0, no named exemptions: a recipe that fails this is fixed, not excused.
 */
class RecipeAccessibilityTest extends TestCase
{
    public function testNoRecipeInAnyLanguageHasAnAccessibilityFinding(): void
    {
        $checked = 0;
        $bad     = [];
        foreach ( SectionRecipes::names() as $name ) {
            foreach ( [ null, 'editorial', 'glass-dark', 'brutalist-flat', 'luxe', 'playful-pastel' ] as $language ) {
                $markup = SectionRecipes::recipe( $name, $language );
                if ( null === $markup ) {
                    continue;
                }
                ++$checked;
                $r = AccessibilityCheck::check( $markup );
                foreach ( [ 'definite', 'possible' ] as $tier ) {
                    foreach ( $r[ $tier ] as $f ) {
                        $bad[] = $name . ' [' . ( $language ?? 'default' ) . '] ' . $f['code'] . ' ' . $f['path'];
                    }
                }
                foreach ( $r['contrast'] as $f ) {
                    $bad[] = $name . ' [' . ( $language ?? 'default' ) . '] LOW_CONTRAST ' . $f['block'];
                }
            }
        }
        $this->assertGreaterThan( 300, $checked );
        $this->assertSame( [], $bad );
    }

    public function testDesignCheckReportsTheAccessibilityStructureAndCountsIt(): void
    {
        $page = '<!-- wp:divi/placeholder --><!-- wp:divi/section {"builderVersion":"5.19.1"} --><!-- wp:divi/row {"builderVersion":"5.19.1"} --><!-- wp:divi/column {"builderVersion":"5.19.1"} -->'
            . '<!-- wp:divi/heading {"title":{"innerContent":{"desktop":{"value":"A"}},"decoration":{"font":{"font":{"desktop":{"value":{"headingLevel":"h2"}}}}}},"builderVersion":"5.19.1"} /-->'
            . '<!-- wp:divi/heading {"title":{"innerContent":{"desktop":{"value":"B"}},"decoration":{"font":{"font":{"desktop":{"value":{"headingLevel":"h5"}}}}}},"builderVersion":"5.19.1"} /-->'
            . '<!-- /wp:divi/column --><!-- /wp:divi/row --><!-- /wp:divi/section --><!-- /wp:divi/placeholder -->';
        $r = DesignCheck::run( $page, null );
        $this->assertSame( 'problems', $r['checks']['accessibility']['status'] );
        $this->assertSame( 'HEADING_LEVEL_SKIPPED', $r['checks']['accessibility']['definite'][0]['code'] );
        $this->assertGreaterThanOrEqual( 1, $r['problem_count'] );
        $clean = DesignCheck::run( str_replace( 'h5', 'h3', $page ), null );
        $this->assertSame( 'ok', $clean['checks']['accessibility']['status'] );
    }
}
