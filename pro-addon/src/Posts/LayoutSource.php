<?php

declare(strict_types=1);

namespace AiEditorDivi5\Pro\Posts;

use AiEditorDivi5\Pro\Canon;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * The Divi Library layouts `create_post` may start from: published Library items in Divi 5 format that are not global
 * components. A missing item, one the user may not read and a draft are all answered `NOT_FOUND`, in the same words, so
 * nothing is learnt about ids the user cannot use.
 */
final class LayoutSource
{
    public const NOT_FOUND        = 'NOT_FOUND';
    public const NOT_DIVI_5       = 'NOT_DIVI_5';
    public const GLOBAL_COMPONENT = 'GLOBAL_COMPONENT';

    private const TYPE   = 'et_pb_layout';
    private const READER = 'AiEditorDivi5\\WP\\ComponentReader';

    /** Writes posts and may use Divi's Library (Role Editor can switch that off). */
    public static function allowed(): bool
    {
        return current_user_can( 'edit_posts' ) && function_exists( 'et_pb_is_allowed' ) && et_pb_is_allowed( 'divi_library' );
    }

    /**
     * @return array{ok:bool, error:?string, post:?object, content:string, hash:string}
     */
    public static function read( int $id ): array
    {
        $none = [ 'ok' => false, 'error' => self::NOT_FOUND, 'post' => null, 'content' => '', 'hash' => '' ];
        if ( ! self::allowed() || $id <= 0 ) {
            return $none;
        }
        $post = get_post( $id );
        if ( ! $post || self::TYPE !== $post->post_type || 'publish' !== $post->post_status || ! current_user_can( 'read_post', $id ) ) {
            return $none;
        }
        if ( self::isComponent( $id ) ) {
            return [ 'error' => self::GLOBAL_COMPONENT ] + $none;
        }
        $content = (string) $post->post_content;
        if ( ! str_contains( $content, '<!-- wp:divi/' ) ) {
            return [ 'error' => self::NOT_DIVI_5 ] + $none;
        }

        return [ 'ok' => true, 'error' => null, 'post' => $post, 'content' => $content, 'hash' => Canon::hash( $content ) ];
    }

    /**
     * The newest published Library items (never their content), with what the BODY marker of each looks like.
     *
     * @return list<array{id:int,title:string,divi5:bool,marker:string,component:bool}>
     */
    public static function listing( int $limit ): array
    {
        if ( ! self::allowed() || $limit < 1 ) {
            return [];
        }
        $posts = get_posts( [ 'post_type' => self::TYPE, 'post_status' => 'publish', 'posts_per_page' => 100, 'orderby' => 'ID', 'order' => 'DESC', 'no_found_rows' => true ] );
        usort( $posts, static fn ( $a, $b ): int => (int) $b->ID <=> (int) $a->ID );
        $out = [];
        foreach ( $posts as $post ) {
            $id = (int) $post->ID;
            if ( ! current_user_can( 'read_post', $id ) ) {
                continue;
            }
            $content = (string) $post->post_content;
            $divi5   = str_contains( $content, '<!-- wp:divi/' );
            $out[]   = [ 'id' => $id, 'title' => (string) $post->post_title, 'divi5' => $divi5, 'marker' => $divi5 ? self::markerOf( $content ) : 'none', 'component' => self::isComponent( $id ) ];
            if ( count( $out ) >= $limit ) {
                break;
            }
        }

        return $out;
    }

    /** `text`, `container`, `many` (two or more) or `none` (no usable marker). */
    private static function markerOf( string $content ): string
    {
        $r = BodyMarker::find( $content );
        if ( $r['ok'] ) {
            return (string) $r['marker']['kind'];
        }

        return BodyMarker::MANY_MARKERS === $r['error'] ? 'many' : 'none';
    }

    private static function isComponent( int $id ): bool
    {
        return class_exists( self::READER ) && true === \call_user_func( [ self::READER, 'isComponent' ], $id );
    }
}
