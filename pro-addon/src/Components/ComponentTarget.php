<?php

declare(strict_types=1);

namespace AiEditorDivi5\Pro\Components;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * The one rule for "which post may the component tool read and edit": a published Divi Library item Divi itself calls a
 * global component, for a user who passes Divi's own bar for saving global library items. Anything else is reported
 * like a missing post.
 */
final class ComponentTarget
{
    public const NOT_FOUND = 'not_found';
    public const FORBIDDEN = 'forbidden';

    /** What Divi's Library REST controller asks of a person who saves a global item (Divi 5.20.1). */
    private const DIVI_CAPS = [ 'divi_library', 'save_library', 'edit_global_library' ];

    private const READER = 'AiEditorDivi5\\WP\\ComponentReader';

    /** @return array{post: ?\WP_Post, error: ?string} */
    public static function resolve( int $id ): array
    {
        // Asked first, so a person without Divi's Library permissions learns nothing about which ids are components.
        if ( ! self::maySaveLibrary() ) {
            return [ 'post' => null, 'error' => self::FORBIDDEN ];
        }
        $post = $id > 0 ? get_post( $id ) : null;
        if ( ! $post || 'et_pb_layout' !== $post->post_type || 'publish' !== $post->post_status || ! class_exists( self::READER ) || true !== \call_user_func( [ self::READER, 'isComponent' ], $id ) ) {
            return [ 'post' => null, 'error' => self::NOT_FOUND ];
        }
        if ( ! current_user_can( 'edit_post', $id ) ) {
            return [ 'post' => null, 'error' => self::FORBIDDEN ];
        }

        return [ 'post' => $post, 'error' => null ];
    }

    /** @throws \InvalidArgumentException with a message that is safe to show the client */
    public static function mustResolve( int $id ): \WP_Post
    {
        if ( ! class_exists( self::READER ) ) {
            throw new \InvalidArgumentException( 'Editing components needs a newer version of the free plugin "JHMG AI Editor for Divi 5". Update it and try again.' );
        }
        $r = self::resolve( $id );
        if ( self::NOT_FOUND === $r['error'] ) {
            throw new \InvalidArgumentException( "{$id} is not a Divi component on this site. Call get_site_structure with include=components for the component ids." );
        }
        if ( null === $r['post'] ) {
            throw new \InvalidArgumentException( "You do not have permission to edit component {$id}. It needs the right to edit other people's pages and Divi's Library permissions (Divi, Role Editor)." );
        }
        $content = (string) $r['post']->post_content;
        if ( ! str_contains( $content, '<!-- wp:divi/' ) && str_contains( $content, '[et_pb_' ) ) {
            throw new \InvalidArgumentException( "Component {$id} is still in the older Divi 4 format. Open it in the Divi 5 builder and save it once, then try again." );
        }

        return $r['post'];
    }

    private static function maySaveLibrary(): bool
    {
        if ( ! current_user_can( 'edit_others_pages' ) || ! function_exists( 'et_pb_is_allowed' ) ) {
            return false;
        }
        foreach ( self::DIVI_CAPS as $cap ) {
            if ( ! et_pb_is_allowed( $cap ) ) {
                return false;
            }
        }

        return true;
    }
}
