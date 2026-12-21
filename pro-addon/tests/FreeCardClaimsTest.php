<?php

declare(strict_types=1);

namespace AiEditorDivi5\Pro\Tests;

use AiEditorDivi5\Pro\MegaMenu\Layouts;
use AiEditorDivi5\Pro\Tools\SwitchDesign;
use PHPUnit\Framework\TestCase;

/**
 * The free plugin's Dashboard card quotes two numbers from this add-on. They live in the free plugin's wording, so
 * this test (which can see both) is what keeps them true when the add-on changes.
 */
final class FreeCardClaimsTest extends TestCase
{
    private function card(): string
    {
        $src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/wp-plugin/src/AdminPage.php' );
        $fn  = strpos( $src, 'private function proCard()' );
        $this->assertNotFalse( $fn, 'the free plugin still has its add-on card' );
        $next = strpos( $src, 'private function ', (int) $fn + 10 );

        return substr( $src, (int) $fn, ( false === $next ? strlen( $src ) : $next ) - (int) $fn );
    }

    public function testTheMegaMenuLayoutCountMatches(): void
    {
        $this->assertStringContainsString( 'mega menu with 14 layouts', $this->card() );
        $this->assertCount( 14, Layouts::ids(), 'the card says 14 layouts: reword it in wp-plugin/src/AdminPage.php when the count changes' );
    }

    public function testTheDesignSwitchPageLimitMatches(): void
    {
        $this->assertStringContainsString( 'up to 25 pages at once', $this->card() );
        $this->assertSame( 25, SwitchDesign::MAX_PAGES, 'the card says 25 pages: reword it in wp-plugin/src/AdminPage.php when the limit changes' );
    }
}
