<?php

declare(strict_types=1);

namespace AiEditorDivi5\Pro\Posts;

use AiEditorDivi5\WP\LockedBlocks;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Finds the one block of a Divi 5 layout that holds a blog post's body: the block whose layer name starts with the word BODY.
 * Pure: it reads the layout string once and reports byte offsets, so the splice can change that one region and nothing else.
 *
 * A text module (`divi/text`) takes the body as its text; a `divi/group` or `divi/column` takes it as the modules it holds.
 * Everything else, no marker, two markers, a marker that sits in (or holds) a locked block and a layout that cannot be read
 * is refused with a code.
 */
final class BodyMarker
{
    /** A layer name that starts with the word BODY. `Bodyguard` and `Bodycopy` are not markers. */
    public const LABEL = '/^\s*body(?![a-z0-9])/iu';

    public const NO_MARKER          = 'NO_MARKER';
    public const MANY_MARKERS       = 'MANY_MARKERS';
    public const MARKER_WRONG_BLOCK = 'MARKER_WRONG_BLOCK';
    public const MARKER_LOCKED      = 'MARKER_LOCKED';
    public const UNREADABLE_LAYOUT  = 'UNREADABLE_LAYOUT';

    private const TEXT       = 'divi/text';
    private const CONTAINERS = [ 'divi/group', 'divi/column' ];

    /** One block comment: an opening or self-closing one (with optional attribute JSON), or a closing one. */
    private const TOKEN = '/<!--\s+(?:(?<close>\/)wp:(?<cname>[a-z0-9\/_-]+)|wp:(?<name>[a-z0-9\/_-]+)(?:\s+(?<attrs>\{(?:[^-}]++|-(?!->)|\}(?!\s+\/?-->))*+\}))?)\s+(?<self>\/?)-->/s';

    /**
     * @return array{ok:bool, marker:?array{kind:string, block:string, label:string, path:string, open_start:int, open_end:int, inner_start:int, inner_end:int, close_end:int, locked:bool}, error:?string, candidates:list<array{block:string,label:string,path:string}>}
     */
    public static function find( string $content ): array
    {
        $nodes = self::scan( $content );
        if ( null === $nodes ) {
            return self::fail( self::UNREADABLE_LAYOUT, [] );
        }

        $candidates = [];
        $marked     = [];
        foreach ( $nodes as $i => $n ) {
            if ( self::TEXT === $n['block'] || in_array( $n['block'], self::CONTAINERS, true ) ) {
                $candidates[] = [ 'block' => $n['block'], 'label' => $n['label'], 'path' => $n['path'] ];
            }
            if ( 1 === preg_match( self::LABEL, $n['label'] ) ) {
                $marked[] = $i;
            }
        }
        if ( [] === $marked ) {
            return self::fail( self::NO_MARKER, $candidates );
        }
        $list = array_map( static fn ( int $i ): array => [ 'block' => $nodes[ $i ]['block'], 'label' => $nodes[ $i ]['label'], 'path' => $nodes[ $i ]['path'] ], $marked );
        if ( count( $marked ) > 1 ) {
            return self::fail( self::MANY_MARKERS, $list );
        }
        $n = $nodes[ $marked[0] ];
        if ( self::TEXT !== $n['block'] && ! in_array( $n['block'], self::CONTAINERS, true ) ) {
            return self::fail( self::MARKER_WRONG_BLOCK, $list );
        }
        // A lock on the marker's ancestors, or on anything the marker holds, would make the splice change a locked block.
        $locked = false;
        foreach ( $nodes as $i => $other ) {
            if ( ! LockedBlocks::isLockLabel( $other['label'] ) ) {
                continue;
            }
            $ancestor   = $other['open_start'] < $n['open_start'] && $other['close_end'] >= $n['close_end'];
            $descendant = $other['open_start'] > $n['open_start'] && $other['close_end'] <= $n['close_end'];
            if ( $ancestor || $descendant ) {
                $locked = true;
            }
        }
        if ( $locked ) {
            return self::fail( self::MARKER_LOCKED, $list );
        }

        return [
            'ok'         => true,
            'marker'     => [
                'kind'        => self::TEXT === $n['block'] ? 'text' : 'container',
                'block'       => $n['block'],
                'label'       => $n['label'],
                'path'        => $n['path'],
                'open_start'  => $n['open_start'],
                'open_end'    => $n['open_end'],
                'inner_start' => $n['inner_start'],
                'inner_end'   => $n['inner_end'],
                'close_end'   => $n['close_end'],
                'locked'      => false,
            ],
            'error'      => null,
            'candidates' => $list,
        ];
    }

    /**
     * @param list<array{block:string,label:string,path:string}> $candidates
     * @return array{ok:bool, marker:?array, error:?string, candidates:list<array{block:string,label:string,path:string}>}
     */
    private static function fail( string $code, array $candidates ): array
    {
        return [ 'ok' => false, 'marker' => null, 'error' => $code, 'candidates' => $candidates ];
    }

    /**
     * Every Divi block of the content in document order with its offsets, or null when the content is not a readable Divi layout
     * (no Divi block, attribute JSON that does not decode, a block never closed or closed by another name).
     *
     * @return ?list<array{block:string,label:string,path:string,open_start:int,open_end:int,inner_start:int,inner_end:int,close_end:int}>
     */
    private static function scan( string $content ): ?array
    {
        if ( ! str_contains( $content, '<!-- wp:divi/' ) ) {
            return null;
        }
        if ( false === preg_match_all( self::TOKEN, $content, $all, PREG_SET_ORDER | PREG_OFFSET_CAPTURE ) ) {
            return null;
        }
        $nodes = [];
        $stack = [];       // indices into $nodes of the open blocks
        $count = [ 0 ];    // children seen so far, per depth
        foreach ( $all as $m ) {
            $start = $m[0][1];
            $end   = $start + strlen( $m[0][0] );
            if ( '' !== ( $m['close'][0] ?? '' ) ) {
                if ( [] === $stack ) {
                    return null;
                }
                $i = array_pop( $stack );
                array_pop( $count );
                if ( $nodes[ $i ]['name'] !== $m['cname'][0] ) {
                    return null;
                }
                $nodes[ $i ]['inner_end'] = $start;
                $nodes[ $i ]['close_end'] = $end;
                continue;
            }
            $name = (string) $m['name'][0];
            $attr = [];
            $raw  = (string) ( $m['attrs'][0] ?? '' );
            if ( '' !== $raw ) {
                $attr = json_decode( $raw, true );
                if ( ! is_array( $attr ) ) {
                    return null;
                }
            }
            $label = $attr['module']['meta']['adminLabel']['desktop']['value'] ?? '';
            $depth = count( $stack );
            $path  = [];
            foreach ( $stack as $k => $si ) {
                $path[] = $nodes[ $si ]['index'];
            }
            $index  = $count[ $depth ]++;
            $path[] = $index;
            $self   = '/' === (string) $m['self'][0];
            $nodes[] = [
                'name'        => $name,
                'block'       => $name,
                'label'       => is_string( $label ) ? $label : '',
                'index'       => $index,
                'path'        => implode( '.', $path ),
                'open_start'  => $start,
                'open_end'    => $end,
                'inner_start' => $end,
                'inner_end'   => $end,
                'close_end'   => $end,
            ];
            if ( ! $self ) {
                $stack[] = count( $nodes ) - 1;
                $count[] = 0;
            }
        }
        if ( [] !== $stack || [] === $nodes ) {
            return null;
        }
        $out = [];
        foreach ( $nodes as $n ) {
            if ( str_starts_with( $n['name'], 'divi/' ) ) {
                unset( $n['name'], $n['index'] );
                $out[] = $n;
            }
        }

        return [] === $out ? null : $out;
    }
}
