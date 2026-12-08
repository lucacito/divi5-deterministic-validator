<?php

declare(strict_types=1);

namespace AiEditorDivi5\Pro\Components;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Pure rules for the saved blocks of a Divi Component (a Divi Library item), so that editing it does not cut the link
 * pages have to it. Read from Divi 5.20.1's own render code: a page draws the component's blocks, and only matches its own
 * Slot contents back by `slotId` and its per-page ("unsynced") values by `syncNodeId` + `localAttrsMap`.
 *
 * - `violations()`: what a new version must not do (change the root block, lose a Slot, break per-page settings).
 * - `prepare()`: wraps the content as stored and gives every block a `syncNodeId` again (deterministic, so a preview
 *   equals the save).
 * - `forGate()`: a row, column or module component is checked inside a temporary section/row/column, because the
 *   validator judges whole layouts.
 */
final class ComponentShape
{
    private const PLACEHOLDER_OPEN  = '<!-- wp:divi/placeholder -->';
    private const PLACEHOLDER_CLOSE = '<!-- /wp:divi/placeholder -->';
    private const TOKEN             = '/<!--\s+(\/)?wp:((?:[a-z][a-z0-9_-]*\/)?[a-z][a-z0-9_-]*)\s+(?:(\{(?:(?!\}\s+\/?-->).)*+\})\s+)?(\/)?-->/s';
    private const WRAP_VERSION      = '"builderVersion":"5.15.1"';

    public const UNREADABLE = 'The content is not readable Divi 5 block markup.';

    /** 'section', 'row', 'column', 'module', 'layout' (several sections) or null when unreadable. */
    public static function kind( string $content ): ?string
    {
        $tree = self::parse( $content );
        if ( null === $tree ) {
            return null;
        }
        $names = array_map( [ self::class, 'standsFor' ], $tree['roots'] );
        if ( [ 'divi/section' ] === array_values( array_unique( $names ) ) ) {
            return 1 === count( $names ) ? 'section' : 'layout';
        }

        return match ( $names[0] ) {
            'divi/row'    => 'row',
            'divi/column' => 'column',
            default       => 'module',
        };
    }

    public static function forGate( string $content ): string
    {
        $tree = self::parse( $content );
        $kind = self::kind( $content );
        if ( null === $tree || 'section' === $kind || 'layout' === $kind ) {
            return $content;
        }
        $section = [ '<!-- wp:divi/section {' . self::WRAP_VERSION . '} -->', '<!-- /wp:divi/section -->' ];
        $row     = [ '<!-- wp:divi/row {' . self::WRAP_VERSION . '} -->', '<!-- /wp:divi/row -->' ];
        $column  = [ '<!-- wp:divi/column {"module":{"advanced":{"type":{"desktop":{"value":"4_4"}}}},' . self::WRAP_VERSION . '} -->', '<!-- /wp:divi/column -->' ];
        $around  = match ( $kind ) {
            'row'    => [ $section ],
            'column' => [ $section, $row ],
            default  => [ $section, $row, $column ],
        };

        return self::PLACEHOLDER_OPEN
            . implode( '', array_column( $around, 0 ) )
            . $tree['inner']
            . implode( '', array_reverse( array_column( $around, 1 ) ) )
            . self::PLACEHOLDER_CLOSE;
    }

    /** @return list<string> */
    public static function slots( string $content ): array
    {
        return array_values( array_unique( self::slotIds( self::parse( $content )['roots'] ?? [] ) ) );
    }

    /** Blocks whose settings each page may set for itself. @return list<array{block:string,sync_node_id:?string,settings:list<string>}> */
    public static function perPage( string $content ): array
    {
        $out = [];
        foreach ( self::synced( self::parse( $content )['roots'] ?? [], true ) as $node ) {
            $names = [];
            foreach ( (array) ( $node['attrs']['localAttrsMap'] ?? [] ) as $entry ) {
                if ( is_array( $entry ) && is_string( $entry['attrName'] ?? null ) ) {
                    $names[] = $entry['attrName'] . ( is_string( $entry['subName'] ?? null ) ? '.' . $entry['subName'] : '' );
                }
            }
            if ( [] !== $names ) {
                $out[] = [ 'block' => $node['name'], 'sync_node_id' => self::syncId( $node ), 'settings' => $names ];
            }
        }

        return $out;
    }

    /**
     * Blocks whose inner blocks each page supplies itself (`localChildren`, at any depth): changes inside them do not show
     * on pages that already use the component.
     *
     * @return list<array{block:string,sync_node_id:?string}>
     */
    public static function ownContent( string $content ): array
    {
        $out = [];
        foreach ( self::synced( self::parse( $content )['roots'] ?? [], true ) as $node ) {
            if ( true === ( $node['attrs']['localChildren'] ?? false ) ) {
                $out[] = [ 'block' => $node['name'], 'sync_node_id' => self::syncId( $node ) ];
            }
        }

        return $out;
    }

    /** @return list<string> why `$new` must not replace `$stored`; empty = it may (the validator still has its say) */
    public static function violations( string $stored, string $new ): array
    {
        $old = self::parse( $stored );
        $now = self::parse( $new );
        if ( null === $old || null === $now ) {
            return [ self::UNREADABLE ];
        }
        $out = [];

        $oldRoots = array_column( $old['roots'], 'name' );
        $newRoots = array_column( $now['roots'], 'name' );
        if ( $oldRoots !== $newRoots ) {
            return [ sprintf( 'The component must keep its %s root block(s) (%s); the new content has %s.', 1 === count( $oldRoots ) ? 'one' : (string) count( $oldRoots ), implode( ', ', $oldRoots ), implode( ', ', $newRoots ) ) ];
        }
        foreach ( $old['roots'] as $i => $root ) {
            foreach ( [ 'blockName' => null, 'localAttrsMap' => [] ] as $key => $absent ) {
                if ( self::canon( $root['attrs'][ $key ] ?? $absent ) !== self::canon( $now['roots'][ $i ]['attrs'][ $key ] ?? $absent ) ) {
                    $out[] = sprintf( 'The root block\'s %s must stay as it is: Divi matches pages to the component with it.', $key );
                }
            }
        }

        $newSlots = self::slotIds( $now['roots'] );
        foreach ( array_unique( self::slotIds( $old['roots'] ) ) as $id ) {
            if ( ! in_array( $id, $newSlots, true ) ) {
                $out[] = sprintf( 'The Slot %s is missing. Keep it with the same slotId, or pages that put their own modules in it would lose them.', $id );
            }
        }
        foreach ( array_count_values( $newSlots ) as $id => $count ) {
            if ( $count > 1 ) {
                $out[] = sprintf( 'The Slot %s appears twice.', $id );
            }
        }

        // A block with localChildren takes its inner blocks from each page's own copy: adding, dropping or moving the flag
        // would change what every page shows.
        if ( self::ownKeys( $old['roots'] ) !== self::ownKeys( $now['roots'] ) ) {
            $out[] = 'localChildren must stay on the same block(s) and be added to no other: it decides whether each page shows its own inner blocks there.';
        }

        $newById = [];
        foreach ( self::synced( $now['roots'], false ) as $node ) {
            $id = self::syncId( $node );
            if ( null === $id ) {
                continue;
            }
            if ( isset( $newById[ $id ] ) ) {
                $out[] = sprintf( 'The syncNodeId %s appears twice. Leave syncNodeId out of a copied block; it is given a new one.', $id );
            }
            $newById[ $id ] = $node;
        }
        foreach ( self::synced( $old['roots'], false ) as $node ) {
            $id = self::syncId( $node );
            if ( null === $id ) {
                continue;
            }
            $kept = $newById[ $id ] ?? null;
            if ( null !== $kept && $kept['name'] !== $node['name'] ) {
                $out[] = sprintf( 'The syncNodeId %s belongs to a %s, not a %s. Leave syncNodeId out of a block you replace.', $id, $node['name'], $kept['name'] );
            }
            $map = $node['attrs']['localAttrsMap'] ?? [];
            if ( [] !== $map && ( null === $kept || self::canon( $kept['attrs']['localAttrsMap'] ?? [] ) !== self::canon( $map ) ) ) {
                $out[] = sprintf( 'The %s with syncNodeId %s has per-page settings: keep the block, its syncNodeId and its localAttrsMap.', $node['name'], $id );
            }
        }

        return $out;
    }

    /** The content to save: wrapped the way the stored component is, every inner block carrying its syncNodeId. */
    public static function prepare( string $new, string $stored, int $componentId ): string
    {
        $old = self::parse( $stored );
        $now = self::parse( $new );
        if ( null === $old || null === $now ) {
            return $new;
        }
        if ( $old['wrapped'] && ! $now['wrapped'] ) {
            $new = self::PLACEHOLDER_OPEN . trim( $new ) . self::PLACEHOLDER_CLOSE;
            $now = self::parse( $new );
        }

        $oldNodes = self::synced( $old['roots'], false );
        $oldIds   = array_values( array_filter( array_map( [ self::class, 'syncId' ], $oldNodes ) ) );
        // A component with inner blocks and no ids at all is an older one: Divi gives it ids itself, so leave it alone.
        if ( [] === $oldIds && [] !== $oldNodes ) {
            return $new;
        }
        $oldByPath = array_column( $oldNodes, null, 'path' );
        $nodes     = self::synced( $now['roots'], false );
        $used      = array_values( array_filter( array_map( [ self::class, 'syncId' ], $nodes ) ) );
        $edits     = [];
        foreach ( $nodes as $node ) {
            if ( null !== self::syncId( $node ) ) {
                continue;
            }
            $before = $oldByPath[ $node['path'] ] ?? null;
            // Stored without an id and untouched: leave it byte for byte (a locked layer must not change under the owner).
            if ( null !== $before && $before['name'] === $node['name'] && null === self::syncId( $before ) && self::canon( $before['attrs'] ) === self::canon( $node['attrs'] ) ) {
                continue;
            }
            $id     = null !== $before && $before['name'] === $node['name'] ? self::syncId( $before ) : null;
            if ( null === $id || in_array( $id, $used, true ) ) {
                $n = 0;
                do {
                    $id = self::uuid( "aied-sync-node:{$componentId}:{$node['path']}:" . $n++ );
                } while ( in_array( $id, $used, true ) || in_array( $id, $oldIds, true ) );
            }
            $used[] = $id;
            $pair   = '"syncNodeId":' . json_encode( $id, JSON_UNESCAPED_SLASHES );
            if ( null !== $node['json'] ) {
                [ $at, $json ] = $node['json'];
                $filled        = (string) preg_replace( '/"syncNodeId":(?:""|null)/', $pair, $json, 1, $replaced );
                $edits[]       = [ $at, strlen( $json ), $replaced ? $filled : ( '{}' === $json ? '{' . $pair . '}' : substr( $json, 0, -1 ) . ',' . $pair . '}' ) ];
            } else {
                $edits[] = [ $node['end'] - ( $node['self'] ? 4 : 3 ), 0, '{' . $pair . '} ' ];
            }
        }
        foreach ( array_reverse( $edits ) as [ $at, $length, $text ] ) {
            $new = substr_replace( $new, $text, $at, $length );
        }

        return $new;
    }

    /** @return array{wrapped:bool, inner:string, roots:list<array<string,mixed>>}|null */
    private static function parse( string $content ): ?array
    {
        if ( false === preg_match_all( self::TOKEN, $content, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) || [] === $matches ) {
            return null;
        }
        $stack = [ [ 'name' => '', 'children' => [] ] ];
        $last  = 0;
        foreach ( $matches as $m ) {
            [ $token, $at ] = $m[0];
            if ( 1 === count( $stack ) && '' !== trim( substr( $content, $last, $at - $last ) ) ) {
                return null;
            }
            $last = $at + strlen( $token );
            $name = $m[2][0];
            if ( '/' === ( $m[1][0] ?? '' ) ) {
                $node = array_pop( $stack );
                if ( [] === $stack || $node['name'] !== $name ) {
                    return null;
                }
                $node['close'] = $at;
                $stack[ count( $stack ) - 1 ]['children'][] = $node;
                continue;
            }
            $json  = isset( $m[3] ) && -1 !== $m[3][1] && '' !== $m[3][0] ? $m[3][0] : null;
            $attrs = null === $json ? [] : json_decode( $json, true );
            if ( ! is_array( $attrs ) ) {
                return null;
            }
            $self = '/' === ( $m[4][0] ?? '' );
            $node = [ 'name' => $name, 'attrs' => $attrs, 'json' => null === $json ? null : [ $m[3][1], $json ], 'self' => $self, 'end' => $last, 'close' => null, 'children' => [] ];
            if ( $self ) {
                $stack[ count( $stack ) - 1 ]['children'][] = $node;
            } else {
                $stack[] = $node;
            }
        }
        if ( 1 !== count( $stack ) || '' !== trim( substr( $content, $last ) ) ) {
            return null;
        }
        $roots   = $stack[0]['children'];
        $wrapped = 1 === count( $roots ) && 'divi/placeholder' === $roots[0]['name'] && ! $roots[0]['self'];
        $inner   = $wrapped ? substr( $content, $roots[0]['end'], $roots[0]['close'] - $roots[0]['end'] ) : $content;
        if ( $wrapped ) {
            $roots = $roots[0]['children'];
        }

        return [] === $roots ? null : [ 'wrapped' => $wrapped, 'inner' => $inner, 'roots' => $roots ];
    }

    /**
     * The blocks that carry a syncNodeId: everything below the roots (and the roots themselves when asked), leaving out
     * Slots and the stored copy inside a nested component (that one belongs to the other component).
     *
     * @param list<array<string,mixed>> $roots
     * @return list<array<string,mixed>>
     */
    private static function synced( array $roots, bool $withRoots ): array
    {
        $out  = [];
        $walk = static function ( array $node, string $path, bool $isRoot ) use ( &$walk, &$out, $withRoots ): void {
            if ( 'divi/global-slot' === $node['name'] ) {
                return;
            }
            if ( ! $isRoot || $withRoots ) {
                $out[] = [ 'path' => $path ] + $node;
            }
            if ( 'divi/global-layout' === $node['name'] ) {
                return;
            }
            foreach ( $node['children'] as $i => $child ) {
                $walk( $child, $path . '.' . $i, false );
            }
        };
        foreach ( $roots as $i => $root ) {
            $walk( $root, (string) $i, true );
        }

        return $out;
    }

    /** @param list<array<string,mixed>> $roots @return list<string> where localChildren is set, by sync id (or position) */
    private static function ownKeys( array $roots ): array
    {
        $keys = [];
        foreach ( self::synced( $roots, true ) as $node ) {
            if ( true === ( $node['attrs']['localChildren'] ?? false ) ) {
                $keys[] = $node['name'] . ' ' . ( self::syncId( $node ) ?? $node['path'] );
            }
        }
        sort( $keys );

        return $keys;
    }

    /** @param list<array<string,mixed>> $nodes @return list<string> */
    private static function slotIds( array $nodes ): array
    {
        $ids = [];
        foreach ( $nodes as $node ) {
            if ( 'divi/global-slot' === $node['name'] && is_string( $node['attrs']['slotId'] ?? null ) && '' !== $node['attrs']['slotId'] ) {
                $ids[] = $node['attrs']['slotId'];
            }
            $ids = array_merge( $ids, self::slotIds( $node['children'] ) );
        }

        return $ids;
    }

    /** @param array<string,mixed> $node */
    private static function standsFor( array $node ): string
    {
        return 'divi/global-layout' === $node['name'] && is_string( $node['attrs']['blockName'] ?? null ) ? $node['attrs']['blockName'] : $node['name'];
    }

    /** @param array<string,mixed> $node */
    private static function syncId( array $node ): ?string
    {
        $id = $node['attrs']['syncNodeId'] ?? null;

        return is_string( $id ) && '' !== $id ? $id : null;
    }

    private static function canon( mixed $value ): string
    {
        if ( is_array( $value ) && ! array_is_list( $value ) ) {
            ksort( $value );
        }

        return (string) json_encode( is_array( $value ) ? array_map( [ self::class, 'canon' ], $value ) : $value );
    }

    private static function uuid( string $seed ): string
    {
        $h = hash( 'sha256', $seed );

        return substr( $h, 0, 8 ) . '-' . substr( $h, 8, 4 ) . '-' . substr( $h, 12, 4 ) . '-' . substr( $h, 16, 4 ) . '-' . substr( $h, 20, 12 );
    }
}
