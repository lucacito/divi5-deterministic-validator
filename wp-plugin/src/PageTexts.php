<?php

declare(strict_types=1);

namespace AiEditorDivi5\WP;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * The text layer of a Divi 5 page: its words, apart from its markup. A page is read as a flat table of text slots (a heading,
 * a paragraph, a button label, a picture's alt text, a form label) and written back as a table of new texts, so an assistant
 * that only wants to translate, proofread or reword never reads or writes a layout, and cannot break one.
 *
 * It is built on StudioSlots, the same slot extraction Lab uses, applied to any page's markup. The promise is checked, not
 * assumed: verify() proves that a rewritten page differs from the stored one in slot text and nothing else (same blocks in the
 * same order, every other attribute identical, the markup between blocks identical, a paragraph's inline tags unchanged), and
 * apply() returns nothing unless it holds.
 *
 * Text is data, never markup: a plain slot is HTML-escaped with `{` and `$` written as entities, so a written text cannot form
 * a Divi block, a colour token or a dynamic-content token. A paragraph that carries inline markup (a link, bold text) is shown
 * with its inner HTML and may be rewritten only with exactly the same tags and attributes, in a balanced order: the words
 * change, the links stay the owner's. Pure and deterministic: no site access.
 */
final class PageTexts
{
    /** Slot kinds the text layer exposes: words and alt texts. Links and pictures are not text. */
    private const KINDS = [ 'text', 'alt' ];

    /** Tags that never close. */
    private const VOID = [ 'br', 'hr', 'img', 'wbr' ];

    /** A short fingerprint of the content: the writer must quote it back, so a page changed since the read is never overwritten. */
    public static function hash( string $content ): string
    {
        return substr( hash( 'sha256', $content ), 0, 16 );
    }

    /**
     * The page's text slots in page order.
     *
     * @return list<array{id:string,role:string,block:string,text:string,rich:bool,html?:string}>
     */
    public static function slots( string $content ): array
    {
        $out    = [];
        $fields = [];
        foreach ( StudioSlots::extract( $content ) as $s ) {
            if ( ! in_array( $s['kind'], self::KINDS, true ) ) {
                continue;
            }
            $row = [
                'id'    => $s['id'],
                'role'  => $s['role'],
                'block' => $s['block'],
                'text'  => null === $s['element'] ? html_entity_decode( $s['sample'], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) : $s['sample'],
                'rich'  => $s['rich'],
            ];
            if ( $s['rich'] && null !== $s['element'] ) {
                $field = self::field( $content, $s['block'], $s['index'], $s['path'], $fields );
                $inner = null === $field ? null : StudioSlots::innerHtml( $field, $s['element'] );
                if ( null !== $inner ) {
                    $row['html'] = $inner;
                }
            }
            $out[] = $row;
        }

        return $out;
    }

    /**
     * Write new texts into a page.
     *
     * @param array<string|int,mixed> $values slot id => new text (a paragraph with inline markup: the same inner HTML with new words)
     * @return array{ok:bool, content:string, applied:list<string>, unchanged:list<string>, unknown:list<string>, refused:array<string,string>, error?:string}
     */
    public static function apply( string $content, array $values ): array
    {
        $slots   = [];
        foreach ( self::slots( $content ) as $row ) {
            $slots[ $row['id'] ] = $row;
        }
        $unknown   = [];
        $refused   = [];
        $unchanged = [];
        $fill      = [];
        $trusted   = [];
        foreach ( $values as $id => $value ) {
            $id = (string) $id;
            if ( ! isset( $slots[ $id ] ) ) {
                $unknown[] = $id;
                continue;
            }
            $slot  = $slots[ $id ];
            $check = self::clean( $value );
            if ( isset( $check['refused'] ) ) {
                $refused[ $id ] = $check['refused'];
                continue;
            }
            $text = $check['text'];
            if ( $slot['rich'] && isset( $slot['html'] ) ) {
                $html = self::richHtml( $slot['html'], $text );
                if ( isset( $html['refused'] ) ) {
                    $refused[ $id ] = $html['refused'];
                    continue;
                }
                if ( $html['html'] === self::canonical( $slot['html'] ) ) {
                    $unchanged[] = $id;
                    continue;
                }
                $fill[ $id ]  = $html['html'];
                $trusted[]    = $id;
                continue;
            }
            if ( $text === $slot['text'] ) {
                $unchanged[] = $id;
                continue;
            }
            $fill[ $id ] = $text;
        }

        $new     = $content;
        $applied = [];
        if ( [] !== $fill ) {
            $filled = StudioSlots::fill( $content, $fill, $trusted );
            foreach ( $filled['refused'] as $id => $code ) {
                $refused[ (string) $id ] = (string) $code;
            }
            $new     = $filled['markup'];
            $applied = $filled['filled'];
            if ( ! self::verify( $content, $new ) ) {
                return [ 'ok' => false, 'content' => $content, 'applied' => [], 'unchanged' => $unchanged, 'unknown' => $unknown, 'refused' => $refused, 'error' => 'The rewritten page would differ from the stored one in more than its words, so nothing was written.' ];
            }
        }

        return [ 'ok' => true, 'content' => $new, 'applied' => $applied, 'unchanged' => $unchanged, 'unknown' => $unknown, 'refused' => $refused ];
    }

    /**
     * Whether $after differs from $before in slot text and nothing else: the same blocks in the same order, every attribute
     * outside the text slots identical (an HTML field compared with its words removed, so its tags and their attributes are), and
     * the same markup between the blocks.
     */
    public static function verify( string $before, string $after ): bool
    {
        $a = self::blocks( $before );
        $b = self::blocks( $after );
        if ( null === $a || null === $b || count( $a['blocks'] ) !== count( $b['blocks'] ) || $a['between'] !== $b['between'] ) {
            return false;
        }
        $mask = [];
        foreach ( StudioSlots::extract( $before ) as $s ) {
            if ( in_array( $s['kind'], self::KINDS, true ) ) {
                $mask[ $s['block'] . '#' . $s['index'] ][ $s['path'] ] = null === $s['element'];
            }
        }
        $counts = [];
        foreach ( $a['blocks'] as $i => $one ) {
            $two = $b['blocks'][ $i ];
            if ( $one['name'] !== $two['name'] || $one['open'] !== $two['open'] || $one['close'] !== $two['close'] ) {
                return false;
            }
            $n    = $counts[ $one['name'] ] = ( $counts[ $one['name'] ] ?? -1 ) + 1;
            $x    = BlockAttrs::decode( $one['json'] );
            $y    = BlockAttrs::decode( $two['json'] );
            if ( null === $x || null === $y ) {
                return false;
            }
            foreach ( $mask[ $one['name'] . '#' . $n ] ?? [] as $path => $plain ) {
                self::blank( $x, (string) $path, $plain );
                self::blank( $y, (string) $path, $plain );
            }
            if ( json_encode( $x ) !== json_encode( $y ) ) {
                return false;
            }
        }

        return true;
    }

    /** @return array{refused:string}|array{text:string} */
    private static function clean( mixed $value ): array
    {
        if ( ! is_string( $value ) ) {
            return [ 'refused' => 'WRONG_TYPE' ];
        }
        if ( 1 !== preg_match( '//u', $value ) ) {
            return [ 'refused' => 'INVALID_UTF8' ];
        }
        if ( 1 === preg_match( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value ) ) {
            return [ 'refused' => 'TEXT_INVALID' ];
        }
        $text = preg_replace( '/^[\s\x{00A0}]+|[\s\x{00A0}]+$/u', '', $value ) ?? '';
        if ( '' === $text ) {
            return [ 'refused' => 'EMPTY' ];
        }

        return [ 'text' => $text ];
    }

    /**
     * New inner HTML for a paragraph that carries inline markup: the tags are the original's, no more, no fewer, balanced; the
     * text between them is escaped.
     *
     * @return array{refused:string}|array{html:string}
     */
    private static function richHtml( string $original, string $new ): array
    {
        $old = self::tags( $original );
        $got = self::pieces( $new );
        if ( null === $got ) {
            return [ 'refused' => 'MARKUP_INVALID' ];
        }
        $have = array_column( array_filter( $got, static fn ( array $p ): bool => $p['tag'] ), 'raw' );
        $want = $old;
        sort( $have );
        sort( $want );
        if ( $have !== $want ) {
            return [ 'refused' => 'MARKUP_CHANGED' ];
        }
        $stack = [];
        $html  = '';
        foreach ( $got as $p ) {
            if ( ! $p['tag'] ) {
                $html .= self::escape( $p['raw'] );
                continue;
            }
            if ( 1 === preg_match( '#^<\s*/\s*([a-z0-9]+)#i', $p['raw'], $m ) ) {
                if ( strtolower( $m[1] ) !== array_pop( $stack ) ) {
                    return [ 'refused' => 'MARKUP_UNBALANCED' ];
                }
            } elseif ( 1 === preg_match( '#^<\s*([a-z0-9]+)#i', $p['raw'], $m ) && ! in_array( strtolower( $m[1] ), self::VOID, true ) && ! str_ends_with( $p['raw'], '/>' ) ) {
                $stack[] = strtolower( $m[1] );
            }
            $html .= $p['raw'];
        }
        if ( [] !== $stack ) {
            return [ 'refused' => 'MARKUP_UNBALANCED' ];
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- exact PHP strip_tags: only whether any visible text is left, the same reading StudioSlots uses; wp_strip_all_tags is not available to the pure tests.
        if ( '' === trim( html_entity_decode( strip_tags( $html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) ) {
            return [ 'refused' => 'EMPTY' ];
        }

        return [ 'html' => $html ];
    }

    /** The inner HTML the way richHtml() would write it, for the "unchanged" test. */
    private static function canonical( string $html ): string
    {
        $out = '';
        foreach ( self::pieces( $html ) ?? [] as $p ) {
            $out .= $p['tag'] ? $p['raw'] : self::escape( $p['raw'] );
        }

        return $out;
    }

    /** @return list<string> the tags of an HTML string, as written */
    private static function tags( string $html ): array
    {
        return array_column( array_filter( self::pieces( $html ) ?? [], static fn ( array $p ): bool => $p['tag'] ), 'raw' );
    }

    /**
     * Splits HTML into tags and the text between them. null when a stray `<` or `>` is left in a text part (a tag the splitter
     * does not recognise): never guessed at.
     *
     * @return list<array{tag:bool,raw:string}>|null
     */
    private static function pieces( string $html ): ?array
    {
        $parts = preg_split( '/(<\/?[a-zA-Z][^<>]*>)/', $html, -1, PREG_SPLIT_DELIM_CAPTURE );
        if ( false === $parts ) {
            return null;
        }
        $out = [];
        foreach ( $parts as $i => $part ) {
            if ( '' === $part ) {
                continue;
            }
            $isTag = 1 === $i % 2;
            if ( ! $isTag && 1 === preg_match( '/[<>]/', $part ) ) {
                return null;
            }
            $out[] = [ 'tag' => $isTag, 'raw' => $part ];
        }

        return $out;
    }

    /** Text as stored: entities decoded once, then escaped; `{` and `$` as entities so no token can be formed. */
    private static function escape( string $text ): string
    {
        $plain = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );

        return str_replace( [ '{', '$' ], [ '&#123;', '&#36;' ], htmlspecialchars( $plain, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' ) );
    }

    /**
     * The decoded attribute object of block $index of a kind, read from the content once.
     *
     * @param array<string,array<int,?string>> $cache
     */
    private static function field( string $content, string $block, int $index, string $path, array &$cache ): ?string
    {
        if ( ! isset( $cache[ $block ] ) ) {
            $cache[ $block ] = [];
            if ( false !== preg_match_all( BlockAttrs::BLOCK, $content, $all, PREG_SET_ORDER ) ) {
                $n = [];
                foreach ( $all as $m ) {
                    $k                      = $n[ $m[2] ] = ( $n[ $m[2] ] ?? -1 ) + 1;
                    $cache[ $m[2] ][ $k ]   = $m[3];
                }
            }
        }
        $json  = $cache[ $block ][ $index ] ?? null;
        $attrs = null === $json ? null : BlockAttrs::decode( $json );
        $value = null === $attrs ? null : StudioSlots::get( $attrs, $path );

        return is_string( $value ) ? $value : null;
    }

    /**
     * Every block comment (name, opening and closing text around the attributes, attribute JSON) and the text between them.
     *
     * @return array{blocks:list<array{name:string,open:string,close:string,json:string}>,between:string}|null
     */
    private static function blocks( string $content ): ?array
    {
        if ( false === preg_match_all( BlockAttrs::BLOCK, $content, $all, PREG_SET_ORDER ) ) {
            return null;
        }
        $blocks = [];
        foreach ( $all as $m ) {
            $blocks[] = [ 'name' => $m[2], 'open' => $m[1], 'close' => $m[4], 'json' => $m[3] ];
        }
        $between = preg_replace( BlockAttrs::BLOCK, "\x01", $content );

        return null === $between ? null : [ 'blocks' => $blocks, 'between' => $between ];
    }

    /** Blanks the words at $path: a plain value becomes '', an HTML field keeps its structure and its inline tags. */
    private static function blank( \stdClass $attrs, string $path, bool $plain ): void
    {
        $keys = explode( '.', $path );
        $last = array_pop( $keys );
        $node = $attrs;
        foreach ( $keys as $key ) {
            if ( ! $node instanceof \stdClass || ! property_exists( $node, $key ) ) {
                return;
            }
            $node = $node->{$key};
        }
        if ( ! $node instanceof \stdClass || ! property_exists( $node, $last ) ) {
            return;
        }
        // A plain value keeps nothing; an HTML field keeps its structure and, in each paragraph, its inline tags (sorted) without the words.
        $node->{$last} = $plain || ! is_string( $node->{$last} )
            ? ''
            : StudioSlots::mapInner( $node->{$last}, static function ( string $inner ): string {
                $tags = self::tags( $inner );
                sort( $tags );

                return implode( '', $tags );
            } );
    }
}
