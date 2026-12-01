<?php

declare(strict_types=1);

namespace Divi5Validator\Tests;

use AiEditorDivi5\WP\CodePolicy;
use AiEditorDivi5\WP\LayoutGate;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../wp-plugin/src/CodePolicy.php';
require_once __DIR__ . '/../wp-plugin/src/PreservedBlocks.php';
require_once __DIR__ . '/../wp-plugin/src/LayoutGate.php';

/**
 * A page that already holds a Divi module the validator has not render-verified (a WooCommerce page module, Contact Form 7,
 * Gravity Forms ...) can still be edited: the unknown block is kept as it is, and only a NEW or CHANGED unknown block is refused.
 * The same module on a brand-new page, or edited, is still refused (the gate stays shut for anything the AI makes up).
 */
class PreservedBlocksTest extends TestCase
{
    private const BV = '"builderVersion":"5.19.1"';

    private static function heading( string $text ): string
    {
        return '<!-- wp:divi/heading {"title":{"innerContent":{"desktop":{"value":"' . $text . '"}}},' . self::BV . '} /-->';
    }

    /** @param string $inColumn the blocks inside the one column */
    private static function page( string $inColumn ): string
    {
        return '<!-- wp:divi/placeholder --><!-- wp:divi/section {' . self::BV . '} --><!-- wp:divi/row {' . self::BV . '} -->'
            . '<!-- wp:divi/column {"module":{"advanced":{"type":{"desktop":{"value":"4_4"}}}},' . self::BV . '} -->'
            . $inColumn
            . '<!-- /wp:divi/column --><!-- /wp:divi/row --><!-- /wp:divi/section --><!-- /wp:divi/placeholder -->';
    }

    private static function woo( string $attrs = '' ): string
    {
        return '<!-- wp:divi/woocommerce-product-title {' . self::BV . $attrs . '} /-->';
    }

    /** @return list<string> */
    private static function codes( string $content, ?string $baseline ): array
    {
        return array_map( static fn ( $v ) => $v->code(), LayoutGate::check( $content, $baseline )->violations() );
    }

    public function testAnUnknownModuleOnANewPageIsStillRefused(): void
    {
        $codes = self::codes( self::page( self::heading( 'Hi' ) . self::woo() ), null );
        $this->assertContains( 'UNKNOWN_MODULE_TYPE', $codes );
    }

    public function testAnUnknownModuleAlreadyOnThePageIsKeptWhenItIsUntouched(): void
    {
        $before = self::page( self::heading( 'Old' ) . self::woo() );
        $after  = self::page( self::heading( 'New' ) . self::woo() );
        $this->assertSame( [], self::codes( $after, $before ) );
    }

    public function testItIsKeptWhereverItMoves(): void
    {
        $before = self::page( self::heading( 'A' ) . self::woo() );
        $after  = self::page( self::woo() . self::heading( 'A' ) . self::heading( 'B' ) );
        $this->assertSame( [], self::codes( $after, $before ) );
    }

    public function testAChangedUnknownModuleIsRefused(): void
    {
        $before = self::page( self::woo() );
        $after  = self::page( self::woo( ',"title":{"innerContent":{"desktop":{"value":"x"}}}' ) );
        $this->assertContains( 'UNKNOWN_MODULE_TYPE', self::codes( $after, $before ) );
    }

    public function testADifferentUnknownModuleIsRefused(): void
    {
        $before = self::page( self::woo() );
        $after  = self::page( self::woo() . '<!-- wp:divi/made-up-widget {' . self::BV . '} /-->' );
        $codes  = self::codes( $after, $before );
        $this->assertContains( 'UNKNOWN_MODULE_TYPE', $codes );
        $this->assertCount( 2, $codes, 'the made-up block is refused and nothing else: ' . implode( ',', $codes ) );
    }

    public function testACopyOfAnUnknownModuleIsRefusedBecauseThePageHadOnlyOne(): void
    {
        $before = self::page( self::woo() );
        $after  = self::page( self::woo() . self::woo() );
        $this->assertContains( 'UNKNOWN_MODULE_TYPE', self::codes( $after, $before ) );
    }

    public function testEveryOtherRuleStillApplies(): void
    {
        $before = self::page( self::woo() );
        // A heading with no builderVersion beside the kept unknown module is still caught.
        $after = self::page( '<!-- wp:divi/heading {"title":{"innerContent":{"desktop":{"value":"x"}}}} /-->' . self::woo() );
        $this->assertSame( [ 'MISSING_REQUIRED_FIELD' ], self::codes( $after, $before ) );
    }

    public function testAnUnknownModuleKeptInsideAnotherUnknownWrapper(): void
    {
        $inner  = '<!-- wp:divi/some-plugin-tabs {' . self::BV . '} --><!-- wp:divi/some-plugin-tab {' . self::BV . '} /--><!-- /wp:divi/some-plugin-tabs -->';
        $before = self::page( $inner );
        $after  = self::page( self::heading( 'x' ) . $inner );
        $this->assertSame( [], self::codes( $after, $before ) );
    }

    public function testAnEmptyBaselineKeepsNothing(): void
    {
        $this->assertContains( 'UNKNOWN_MODULE_TYPE', self::codes( self::page( self::woo() ), '' ) );
    }

    public function testAMalformedBaselineKeepsNothing(): void
    {
        $this->assertContains( 'UNKNOWN_MODULE_TYPE', self::codes( self::page( self::woo() ), '<!-- wp:divi/section' ) );
    }

    public function testTheKeptBlocksAreCountedForTheReply(): void
    {
        $before = self::page( self::woo() );
        $this->assertSame( [ 'divi/woocommerce-product-title' ], \AiEditorDivi5\WP\PreservedBlocks::kept( self::page( self::heading( 'x' ) . self::woo() ), $before ) );
        $this->assertSame( [], \AiEditorDivi5\WP\PreservedBlocks::kept( self::page( self::woo() ), null ) );
    }
}
