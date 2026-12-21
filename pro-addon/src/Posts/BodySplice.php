<?php

declare(strict_types=1);

namespace AiEditorDivi5\Pro\Posts;

use AiEditorDivi5\Pro\Canon;
use AiEditorDivi5\WP\BlockAttrs;
use AiEditorDivi5\WP\DiviMarkup;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Puts a body at a BODY marker. It works on the layout string by the marker's byte offsets and never re-serialises the tree, so
 * every byte outside the marked block stays exactly as the library layout had it: the proof the tool reports as
 * `outside_unchanged` is read off the two strings, not assumed.
 *
 * A text marker gets the body as the module's text (only that block's attribute JSON is rewritten, in the form the plugin's
 * own writer uses); a container marker gets the body's modules between its opening and closing comments (a self-closing one is
 * opened up first).
 */
final class BodySplice
{
    /** The attribute path of a text module's text. */
    private const TEXT_PATH = [ 'content', 'innerContent', 'desktop', 'value' ];

    /**
     * @param array{kind:string,block:string,open_start:int,open_end:int,inner_start:int,inner_end:int,close_end:int} $marker from BodyMarker::find()
     * @return array{content:string, outside_unchanged:bool, outside_hash:string}
     */
    public static function apply( string $layout, array $marker, string $body ): array
    {
        $refuse = [ 'content' => $layout, 'outside_unchanged' => false, 'outside_hash' => '' ];
        $os     = $marker['open_start'];
        $oe     = $marker['open_end'];
        $is     = $marker['inner_start'];
        $ie     = $marker['inner_end'];
        $ce     = $marker['close_end'];
        if ( $os < 0 || $oe < $os || $is < $oe || $ie < $is || $ce < $ie || $ce > strlen( $layout ) || ! str_starts_with( substr( $layout, $os ), '<!-- wp:' . $marker['block'] ) ) {
            return $refuse;
        }

        $selfClosing = $oe === $ce;
        if ( 'text' === $marker['kind'] ) {
            $open = self::withText( substr( $layout, $os, $oe - $os ), $marker['block'], $body );
            if ( null === $open ) {
                return $refuse;
            }
            $cutStart = $os;
            $cutEnd   = $ce;
            $new      = $open;
        } elseif ( $selfClosing ) {
            $open = substr( $layout, $os, $oe - $os );
            if ( 1 !== preg_match( '/^(.*?)\s*\/-->$/s', $open, $m ) ) {
                return $refuse;
            }
            $cutStart = $os;
            $cutEnd   = $ce;
            $new      = $m[1] . ' -->' . $body . '<!-- /wp:' . $marker['block'] . ' -->';
        } else {
            $cutStart = $is;
            $cutEnd   = $ie;
            $new      = $body;
        }

        $content = substr( $layout, 0, $cutStart ) . $new . substr( $layout, $cutEnd );
        $before  = substr( $layout, 0, $cutStart );
        $after   = substr( $layout, $cutEnd );
        $unchanged = substr( $content, 0, $cutStart ) === $before && substr( $content, strlen( $content ) - strlen( $after ) ) === $after && strlen( $content ) === strlen( $before ) + strlen( $new ) + strlen( $after );

        return [ 'content' => $content, 'outside_unchanged' => $unchanged, 'outside_hash' => Canon::hash( $before . $after ) ];
    }

    /** The opening comment of a text module with its text replaced; null when its attributes cannot be read. */
    private static function withText( string $open, string $block, string $body ): ?string
    {
        if ( 1 !== preg_match( '/^<!--\s+wp:' . preg_quote( $block, '/' ) . '(?:\s+(\{.*\}))?\s*\/-->$/s', $open, $m ) ) {
            return null;
        }
        $attrs = '' === ( $m[1] ?? '' ) ? new \stdClass() : BlockAttrs::decode( $m[1] );
        if ( null === $attrs ) {
            return null;
        }
        $node = $attrs;
        $last = self::TEXT_PATH[ count( self::TEXT_PATH ) - 1 ];
        foreach ( array_slice( self::TEXT_PATH, 0, -1 ) as $key ) {
            if ( ! isset( $node->{$key} ) || ! $node->{$key} instanceof \stdClass ) {
                $node->{$key} = new \stdClass();
            }
            $node = $node->{$key};
        }
        $node->{$last} = $body;

        return '<!-- wp:' . $block . ' ' . DiviMarkup::attributes( (array) $attrs ) . ' /-->';
    }
}
