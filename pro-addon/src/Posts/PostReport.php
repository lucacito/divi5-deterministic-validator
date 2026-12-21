<?php

declare(strict_types=1);

namespace AiEditorDivi5\Pro\Posts;

use AiEditorDivi5\WP\BlockAttrs;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * The pure parts of what `create_post` tells the person before and after it saves: how much of the body landed where, and which
 * words of the layout were left in place outside the body layer (a "Title here" the owner may have forgotten to remove).
 */
final class PostReport
{
    /** How many leftover texts are quoted. */
    public const EXAMPLES = 5;

    private const BLOCK = '/<!--\s+wp:divi\/(heading|text)(?![a-z0-9-])(?:\s+(\{(?:[^-}]++|-(?!->)|\}(?!\s+\/?-->))*+\}))?\s*\/?-->/s';

    /**
     * What the body became. Counts elements of the result, never of the source, so it says what is in the post.
     *
     * @param list<array{src:string,placed:bool,reason:?string}> $images
     * @return array{headings:int,paragraphs:int,list_items:int,images:int}
     */
    public static function placed( string $result, bool $modules, array $images ): array
    {
        // A module's text is stored with `<` as < inside the block comment; read both forms.
        $flat = str_replace( '\\u003c', '<', $result );

        return [
            'headings'   => $modules ? (int) preg_match_all( '/<!--\s+wp:divi\/heading[\s}]/', $result ) : (int) preg_match_all( '/<h[2-6][\s>]/', $flat ),
            'paragraphs' => (int) preg_match_all( '/<p[\s>]/', $flat ),
            'list_items' => (int) preg_match_all( '/<li[\s>]/', $flat ),
            'images'     => count( array_filter( $images, static fn ( array $i ): bool => true === $i['placed'] ) ),
        ];
    }

    /**
     * The visible text of the layout's headings and text modules that is NOT the body layer and not dynamic content.
     *
     * @param array{open_start:int,close_end:int} $marker
     * @return array{count:int, examples:list<string>}
     */
    public static function staticText( string $layout, array $marker ): array
    {
        $count    = 0;
        $examples = [];
        if ( false === preg_match_all( self::BLOCK, $layout, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
            return [ 'count' => 0, 'examples' => [] ];
        }
        foreach ( $m as $hit ) {
            $at = $hit[0][1];
            if ( $at >= $marker['open_start'] && $at < $marker['close_end'] ) {
                continue;
            }
            $attrs = isset( $hit[2] ) ? BlockAttrs::decode( $hit[2][0] ) : null;
            if ( null === $attrs ) {
                continue;
            }
            $path = 'heading' === $hit[1][0] ? [ 'title', 'innerContent', 'desktop', 'value' ] : [ 'content', 'innerContent', 'desktop', 'value' ];
            $text = self::at( $attrs, $path );
            if ( ! is_string( $text ) || str_contains( $text, '$variable(' ) ) {
                continue;
            }
            $plain = trim( (string) preg_replace( '/\s+/u', ' ', html_entity_decode( strip_tags( $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
            if ( '' === $plain ) {
                continue;
            }
            ++$count;
            if ( count( $examples ) < self::EXAMPLES ) {
                $examples[] = mb_substr( $plain, 0, 80 );
            }
        }

        return [ 'count' => $count, 'examples' => $examples ];
    }

    /** @param list<string> $path */
    private static function at( \stdClass $node, array $path ): mixed
    {
        $cur = $node;
        foreach ( $path as $key ) {
            if ( ! $cur instanceof \stdClass || ! isset( $cur->{$key} ) ) {
                return null;
            }
            $cur = $cur->{$key};
        }

        return $cur;
    }
}
