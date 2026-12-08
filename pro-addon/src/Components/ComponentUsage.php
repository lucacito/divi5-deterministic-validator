<?php

declare(strict_types=1);

namespace AiEditorDivi5\Pro\Components;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/** Where a component appears, so a person can see what one save changes. Read only. */
final class ComponentUsage
{
    public const MAX_LISTED = 25;
    public const MAX_ROWS   = 500;

    private const THEME_BUILDER = [ 'et_header_layout', 'et_body_layout', 'et_footer_layout' ];

    /** @param (\Closure(int):list<array<string,mixed>>)|null $fetch rows with ID, post_type, post_status, post_title */
    public function __construct( private ?\Closure $fetch = null )
    {
    }

    /** @return array{total:int, pages:list<array<string,mixed>>, theme_builder:list<array<string,mixed>>, inside_components:list<array<string,mixed>>, not_listed:int, truncated:bool} truncated: more than MAX_ROWS places, so total is a floor */
    public function of( int $id ): array
    {
        $rows  = ( $this->fetch ?? [ $this, 'query' ] )( $id );
        $out   = [ 'total' => 0, 'pages' => [], 'theme_builder' => [], 'inside_components' => [], 'not_listed' => 0, 'truncated' => count( $rows ) > self::MAX_ROWS ];
        foreach ( array_slice( $rows, 0, self::MAX_ROWS ) as $row ) {
            $post = (int) $row['ID'];
            if ( $post === $id ) {
                continue;
            }
            ++$out['total'];
            $type  = (string) $row['post_type'];
            $group = in_array( $type, self::THEME_BUILDER, true ) ? 'theme_builder' : ( 'et_pb_layout' === $type ? 'inside_components' : 'pages' );
            // A title is only shown to someone who may read that post; it still counts.
            if ( count( $out[ $group ] ) >= self::MAX_LISTED || ! current_user_can( 'read_post', $post ) ) {
                ++$out['not_listed'];
                continue;
            }
            $out[ $group ][] = [ 'id' => $post, 'title' => (string) $row['post_title'], 'type' => $type, 'status' => (string) $row['post_status'] ];
        }

        return $out;
    }

    /** @return list<array<string,mixed>> */
    private function query( int $id ): array
    {
        global $wpdb;
        $needles = [ '"globalModule":"' . $id . '"', '"globalModule":' . $id . ',', '"globalModule":' . $id . '}', 'global_module="' . $id . '"' ];
        $like    = array_map( static fn ( string $n ): string => '%' . $wpdb->esc_like( $n ) . '%', $needles );

        return (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            $wpdb->prepare(
                "SELECT ID, post_type, post_status, post_title FROM {$wpdb->posts} WHERE post_type <> 'revision' AND post_status NOT IN ('trash','auto-draft','inherit') AND (post_content LIKE %s OR post_content LIKE %s OR post_content LIKE %s OR post_content LIKE %s) ORDER BY ID LIMIT %d",
                $like[0],
                $like[1],
                $like[2],
                $like[3],
                self::MAX_ROWS + 1
            ),
            ARRAY_A
        );
    }
}
