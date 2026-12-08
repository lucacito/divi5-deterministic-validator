<?php

declare(strict_types=1);

namespace AiEditorDivi5\Pro\Kinds;

use AiEditorDivi5\Pro\Batch\Item;
use AiEditorDivi5\Pro\Batch\ItemKind;
use AiEditorDivi5\Pro\Components\ComponentTarget;
use AiEditorDivi5\Pro\ThemeBuilder\LayoutCaches;
use AiEditorDivi5\WP\HistoryService;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * The content of a Divi Component. The previous content lives in the free plugin's history; undo re-checks that the item
 * is STILL a component the user may edit, restores the recorded version and clears Divi's caches.
 */
final class ComponentContentKind implements ItemKind
{
    public const NAME = 'component_content';

    public function name(): string
    {
        return self::NAME;
    }

    /**
     * @param array{stored?:bool, version_id?:?int, reason?:?string} $snapshot HistoryService::write()'s `snapshot`
     * @return array<string,mixed>
     */
    public static function itemFor( int $id, string $title, string $newContent, array $snapshot ): array
    {
        return Item::make( self::NAME, (string) $id, "Content of the component \"{$title}\" (#{$id})", null, $newContent, PostContentKind::undoPoint( $snapshot ) );
    }

    public function current( array $item ): mixed
    {
        $post = get_post( (int) $item['ref'] );

        return $post ? (string) $post->post_content : null;
    }

    public function allowed( array $item ): bool
    {
        return null === ComponentTarget::resolve( (int) $item['ref'] )['error'];
    }

    public function restore( array $item ): array
    {
        $id        = (int) $item['ref'];
        $versionId = (int) ( $item['undo']['version_id'] ?? 0 );
        if ( $versionId < 1 ) {
            return [ 'ok' => false, 'reason' => 'no_version' ];
        }
        $r = HistoryService::restore( $id, $versionId );
        if ( empty( $r['ok'] ) ) {
            return [ 'ok' => false, 'reason' => (string) ( $r['error'] ?? 'restore_failed' ) ];
        }
        LayoutCaches::clear();

        return [
            'ok'      => true,
            'inverse' => Item::make( self::NAME, (string) $id, (string) $item['label'], null, $this->current( $item ), PostContentKind::undoPoint( is_array( $r['snapshot'] ?? null ) ? $r['snapshot'] : [] ) ),
        ];
    }
}
