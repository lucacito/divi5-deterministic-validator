<?php

declare(strict_types=1);

namespace AiEditorDivi5\WP;

use Divi5Validator\Block;
use Divi5Validator\BlockParser;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * What a site's own Divi 5 pages say about its look: which colours its sections, text and buttons use, which fonts its
 * headings and body text name, how round its buttons are and how much room its sections have. Pure and deterministic: the
 * pages come in as markup, a plain tally comes out, nothing is read from the site here (SiteDnaService does that).
 *
 * Only plain values written in the layout are counted (#rgb, #rrggbb, opaque rgb()), so a colour that is a global colour id
 * counts when the caller supplies the global colours to resolve it, and anything else (a variable, a gradient, a name) is left
 * out and counted as `skipped` rather than guessed.
 */
final class SiteDnaScan
{
    /** The most pages a scan reads. */
    public const MAX_PAGES = 30;

    /** Content over this many bytes is not read. */
    public const MAX_BYTES = 400000;

    private const BG      = 'module.decoration.background.desktop.value.color';
    private const HEADING = 'title.decoration.font.font.desktop.value.color';
    private const BODY    = 'content.decoration.bodyFont.body.font.desktop.value.color';

    private const BUTTON_BG    = 'button.decoration.background.desktop.value.color';
    private const BUTTON_LABEL = 'button.decoration.font.font.desktop.value.color';

    private const HEADING_FONT = 'title.decoration.font.font.desktop.value.family';
    private const BODY_FONT    = 'content.decoration.bodyFont.body.font.desktop.value.family';

    private const BUTTON_RADIUS  = 'button.decoration.border.desktop.value.radius.topLeft';
    private const SECTION_TOP    = 'module.decoration.spacing.desktop.value.padding.top';
    private const SECTION_BOTTOM = 'module.decoration.spacing.desktop.value.padding.bottom';

    /**
     * @param list<string>          $contents page contents (post_content), at most MAX_PAGES are read
     * @param array<string,string>  $globalColors Divi global colour id (gcid-...) => hex, to resolve references
     * @return array{pages:int, bg:array<string,int>, text:array<string,int>, button_bg:array<string,int>, accents:array<string,int>, fonts:array{display:array<string,int>,body:array<string,int>}, radius:array<int,int>, padding:array<int,int>, skipped:int}
     */
    public static function scan( array $contents, array $globalColors = [] ): array
    {
        $out = [ 'pages' => 0, 'bg' => [], 'text' => [], 'button_bg' => [], 'accents' => [], 'fonts' => [ 'display' => [], 'body' => [] ], 'radius' => [], 'padding' => [], 'skipped' => 0 ];
        foreach ( array_slice( array_values( $contents ), 0, self::MAX_PAGES ) as $content ) {
            if ( ! is_string( $content ) || '' === trim( $content ) || strlen( $content ) > self::MAX_BYTES || CodePolicy::tooDeep( $content ) ) {
                continue;
            }
            $parsed = ( new BlockParser() )->parse( $content );
            if ( ! $parsed->isOk() || null === $parsed->root() ) {
                continue;
            }
            $seen = 0;
            $parsed->root()->walk( static function ( Block $block ) use ( &$out, $globalColors, &$seen ): void {
                if ( str_starts_with( $block->name(), 'divi/' ) ) {
                    ++$seen;
                }
                self::block( $block, $out, $globalColors );
            } );
            if ( $seen > 0 ) {
                ++$out['pages'];
            }
        }
        foreach ( [ 'bg', 'text', 'button_bg', 'accents' ] as $k ) {
            arsort( $out[ $k ] );
        }

        return $out;
    }

    /** @param array<string,mixed> $out @param array<string,string> $global */
    private static function block( Block $b, array &$out, array $global ): void
    {
        $name = $b->name();
        if ( 'divi/section' === $name ) {
            $bg = self::colour( $b->attr( self::BG ), $global, $out );
            if ( null !== $bg ) {
                self::tally( $out['bg'], $bg );
                if ( self::chromatic( $bg ) ) {
                    self::tally( $out['accents'], $bg );
                }
            }
            foreach ( [ self::SECTION_TOP, self::SECTION_BOTTOM ] as $path ) {
                $px = self::px( $b->attr( $path ) );
                if ( null !== $px ) {
                    self::tally( $out['padding'], $px );
                }
            }
        }
        if ( 'divi/heading' === $name ) {
            $c = self::colour( $b->attr( self::HEADING ), $global, $out );
            if ( null !== $c ) {
                self::tally( $out['text'], $c );
                if ( self::chromatic( $c ) ) {
                    self::tally( $out['accents'], $c );
                }
            }
            self::font( $out['fonts']['display'], $b->attr( self::HEADING_FONT ) );
        }
        if ( 'divi/text' === $name || 'divi/blurb' === $name ) {
            $c = self::colour( $b->attr( self::BODY ), $global, $out );
            if ( null !== $c ) {
                self::tally( $out['text'], $c );
            }
            if ( 'divi/text' === $name ) {
                self::font( $out['fonts']['body'], $b->attr( self::BODY_FONT ) );
            }
        }
        if ( 'divi/button' === $name ) {
            $c = self::colour( $b->attr( self::BUTTON_BG ), $global, $out );
            if ( null !== $c && self::chromatic( $c ) ) {
                self::tally( $out['button_bg'], $c );
            }
            $px = self::px( $b->attr( self::BUTTON_RADIUS ) );
            if ( null !== $px ) {
                self::tally( $out['radius'], $px );
            }
        }
    }

    /** A plain colour as lower-case #rrggbb, resolving a global colour id; null (and counted as skipped) when it is anything else. */
    private static function colour( mixed $value, array $global, array &$out ): ?string
    {
        if ( ! is_string( $value ) || '' === trim( $value ) ) {
            return null;
        }
        $v = trim( $value );
        if ( isset( $global[ $v ] ) ) {
            $v = $global[ $v ];
        }
        $rgb = ContrastCheck::parse( $v );
        if ( null === $rgb ) {
            ++$out['skipped'];

            return null;
        }

        return sprintf( '#%02x%02x%02x', $rgb[0], $rgb[1], $rgb[2] );
    }

    /** @param array<string,int>|array<int,int> $into */
    private static function tally( array &$into, string|int $key ): void
    {
        $into[ $key ] = ( $into[ $key ] ?? 0 ) + 1;
    }

    /** @param array<string,int> $into */
    private static function font( array &$into, mixed $family ): void
    {
        if ( is_string( $family ) && 1 === preg_match( '/^[A-Za-z0-9][A-Za-z0-9 -]{0,60}$/', trim( $family ) ) ) {
            self::tally( $into, trim( $family ) );
        }
    }

    /** Whole pixels from a value like "24px", or null. */
    private static function px( mixed $value ): ?int
    {
        if ( is_int( $value ) ) {
            return $value >= 0 && $value <= 1000 ? $value : null;
        }

        return is_string( $value ) && 1 === preg_match( '/^\s*(\d{1,4})(?:\.\d+)?\s*px\s*$/', $value, $m ) && (int) $m[1] <= 1000 ? (int) $m[1] : null;
    }

    /** A colour with real hue: not a grey, white or black. */
    public static function chromatic( string $hex ): bool
    {
        $hsl = self::hsl( $hex );

        return null !== $hsl && $hsl['l'] >= 0.1 && $hsl['l'] <= 0.92 && $hsl['s'] >= 0.2;
    }

    /**
     * A colour that can be the page itself: a grey or off-white, a tinted near-white, or a deep dark tone such as navy, but not a
     * saturated brand colour (that is a band, not a page).
     */
    public static function backdrop( string $hex ): bool
    {
        $hsl = self::hsl( $hex );

        return null !== $hsl && ( $hsl['s'] <= 0.35 || $hsl['l'] <= 0.2 || $hsl['l'] >= 0.9 );
    }

    /** @return ?array{s:float,l:float} saturation and lightness (0 to 1) of a #rrggbb colour */
    private static function hsl( string $hex ): ?array
    {
        $rgb = ContrastCheck::parse( $hex );
        if ( null === $rgb ) {
            return null;
        }
        [ $r, $g, $b ] = array_map( static fn ( int $c ): float => $c / 255, $rgb );
        $max = max( $r, $g, $b );
        $min = min( $r, $g, $b );
        $l   = ( $max + $min ) / 2;
        if ( $max === $min ) {
            return [ 's' => 0.0, 'l' => $l ];
        }

        return [ 's' => ( $max - $min ) / ( 1 - abs( 2 * $l - 1 ) ), 'l' => $l ];
    }
}
