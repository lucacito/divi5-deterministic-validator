<?php

declare(strict_types=1);

namespace AiEditorDivi5\Pro\Kinds;

use AiEditorDivi5\Pro\Batch\Item;
use AiEditorDivi5\Pro\Batch\ItemKind;
use AiEditorDivi5\Pro\Canon;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * A blog post `create_post` made: the twin of `PageCreatedKind` for the post type `post`. `ref` is the post id, `before` is
 * null, `after_hash` is a hash of the title, content and slug read back after the insert. Undo trashes the post, but only
 * while it still looks the way the tool left it: the title, content and slug are unchanged AND it is still a draft, so a post
 * edited in the Divi builder, published or made private by hand is skipped and reported, never trashed behind anyone's back.
 * Only a post is ever touched (a page with the same id is "missing"). With `EMPTY_TRASH_DAYS` 0 the trash is a permanent
 * delete, so the inverse has no undo point and an edited post is never trashed, forced or not.
 */
final class PostCreatedKind implements ItemKind
{
    public const NAME = 'post_created';

    private const TYPE = 'post';

    public function name(): string
    {
        return self::NAME;
    }

    /** @return array{title:string, content:string, slug:string} */
    public static function snapshot( object $post ): array
    {
        return PageCreatedKind::snapshot( $post );
    }

    /**
     * @param array<string,mixed> $meta
     * @return array<string,mixed>
     */
    public static function itemFor( object $post, array $meta ): array
    {
        $title = (string) $post->post_title;

        return Item::make( self::NAME, (string) $post->ID, "Created post \"{$title}\" (#{$post->ID})", null, self::snapshot( $post ) ) + [ 'meta' => $meta ];
    }

    public function current( array $item ): mixed
    {
        $post = get_post( (int) $item['ref'] );

        return $post && self::TYPE === $post->post_type && 'draft' === $post->post_status ? self::snapshot( $post ) : null;
    }

    public function allowed( array $item ): bool
    {
        $id = (int) $item['ref'];

        return current_user_can( 'edit_post', $id ) && current_user_can( 'delete_post', $id );
    }

    public function restore( array $item ): array
    {
        $id   = (int) $item['ref'];
        $post = get_post( $id );
        if ( ! $post || self::TYPE !== $post->post_type ) {
            return [ 'ok' => false, 'reason' => 'missing' ];
        }
        // `force` skips the changed-since rule, never this one: a post that is live (or private, or pending) is not the draft the tool left.
        if ( 'draft' !== $post->post_status ) {
            return [ 'ok' => false, 'reason' => 'not_draft' ];
        }
        if ( ! PageCreatedKind::trashEnabled() && Canon::hash( self::snapshot( $post ) ) !== (string) ( $item['after_hash'] ?? '' ) ) {
            return [ 'ok' => false, 'reason' => 'would_delete_permanently' ];
        }
        if ( ! wp_trash_post( $id ) ) {
            return [ 'ok' => false, 'reason' => 'trash_failed' ];
        }
        $undo = PageCreatedKind::trashEnabled() ? null : [ 'available' => false, 'reason' => 'trash_disabled' ];

        return [ 'ok' => true, 'inverse' => Item::make( PostTrashedKind::NAME, (string) $id, (string) $item['label'], null, 'trash', $undo ) + [ 'meta' => $item['meta'] ?? [] ] ];
    }
}
