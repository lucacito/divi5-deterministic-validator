<?php

declare(strict_types=1);

namespace AiEditorDivi5\Pro\Posts;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * The rules of the one kind of post `create_post` makes: a blog post (`post`), created as a draft by someone who may write
 * posts. Pro owns this on purpose: the free plugin's `EditTarget` stays pages and Divi Projects, and widening it would also
 * widen every Pro tool that calls it.
 */
final class PostTarget
{
    public const TYPE = 'post';

    /** Any status in which a post still holds its slug (a trashed one gives it up). */
    private const HOLDING = [ 'publish', 'draft', 'pending', 'private', 'future' ];

    public static function canCreate(): bool
    {
        return current_user_can( 'edit_posts' );
    }

    /** The id of the post that already uses this slug, or null. Pages and trashed posts do not count. */
    public static function slugTaken( string $slug ): ?int
    {
        $ids = get_posts( [ 'post_type' => self::TYPE, 'name' => $slug, 'post_status' => self::HOLDING, 'fields' => 'ids', 'posts_per_page' => 1, 'no_found_rows' => true ] );

        return [] === $ids ? null : (int) $ids[0];
    }
}
