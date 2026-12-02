<?php

declare(strict_types=1);

namespace AiEditorDivi5\WP;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Reads the site (its Divi pages and global colours, read-only), asks SiteDna for a look, and keeps the preview for the person
 * who asked until they use it or discard it. Nothing here writes to the site's content or to Divi: the only write is the owner's
 * own option (SiteDnaStore), and only after they press "Use this look".
 */
final class SiteDnaService
{
    public const PREVIEW_TTL = 900;

    /**
     * @param list<string>         $contents page contents
     * @param array<string,string> $global   global colour id => hex
     * @return array{ok:bool, language:?array<string,mixed>, report:array<string,mixed>, problems:list<string>}
     */
    public static function analyseContents( array $contents, array $global = [] ): array
    {
        return SiteDna::derive( SiteDnaScan::scan( $contents, $global ) );
    }

    /** Reads the newest Divi pages and Projects the person can edit, and the global colours. @return array{ok:bool, language:?array<string,mixed>, report:array<string,mixed>, problems:list<string>} */
    public static function analyse(): array
    {
        $contents = [];
        if ( function_exists( 'get_posts' ) ) {
            $posts = get_posts( [
                'post_type'        => [ 'page', 'project' ],
                'post_status'      => 'publish',
                'posts_per_page'   => SiteDnaScan::MAX_PAGES * 2,
                'orderby'          => 'modified',
                'order'            => 'DESC',
                'no_found_rows'    => true,
                'suppress_filters' => true,
            ] );
            foreach ( is_array( $posts ) ? $posts : [] as $post ) {
                if ( $post instanceof \WP_Post && str_contains( (string) $post->post_content, '<!-- wp:divi/' ) && current_user_can( 'edit_post', $post->ID ) ) {
                    $contents[] = (string) $post->post_content;
                }
            }
        }
        $global = [];
        foreach ( (array) ( GlobalStyles::catalog()['colors'] ?? [] ) as $c ) {
            if ( is_array( $c ) && is_string( $c['id'] ?? null ) && is_string( $c['color'] ?? null ) ) {
                $global[ $c['id'] ] = $c['color'];
            }
        }

        return self::analyseContents( $contents, $global );
    }

    public static function previewKey( int $user ): string
    {
        return 'aied_site_dna_' . $user;
    }

    /** @param array<string,mixed> $result analyse() */
    public static function remember( int $user, array $result ): void
    {
        set_transient( self::previewKey( $user ), $result, self::PREVIEW_TTL );
    }

    /** @return ?array{ok:bool, language:?array<string,mixed>, report:array<string,mixed>, problems:list<string>} */
    public static function preview( int $user ): ?array
    {
        $v = get_transient( self::previewKey( $user ) );

        return is_array( $v ) && isset( $v['ok'], $v['report'], $v['problems'] ) ? $v : null;
    }

    public static function forget( int $user ): void
    {
        delete_transient( self::previewKey( $user ) );
    }

    /** Uses the remembered look: proven again, then stored. True when it was stored. */
    public static function adopt( int $user ): bool
    {
        $p = self::preview( $user );
        self::forget( $user );
        if ( null === $p || ! $p['ok'] || ! is_array( $p['language'] ) ) {
            return false;
        }

        return SiteDnaStore::save( $p['language'] );
    }
}
