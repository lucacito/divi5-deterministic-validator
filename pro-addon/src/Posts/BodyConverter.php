<?php

declare(strict_types=1);

namespace AiEditorDivi5\Pro\Posts;

use AiEditorDivi5\WP\BlockAttrs;
use AiEditorDivi5\WP\DiviMarkup;
use AiEditorDivi5\WP\HtmlImages;
use AiEditorDivi5\WP\HtmlProse;
use AiEditorDivi5\WP\HtmlSource;
use AiEditorDivi5\WP\HtmlToDivi;
use AiEditorDivi5\WP\ImagePack;
use AiEditorDivi5\WP\ImageTokens;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Turns the client's body HTML into the two forms a BODY marker takes: the text of a text module, or the modules a group or
 * column holds. It writes nothing of its own: prose comes from `HtmlProse`, modules from `HtmlToDivi` (and so `DiviMarkup`, the
 * only block writer), with styles off so the layout's own look applies.
 *
 * Two promises. The client's words are kept, and the result says whether they were (`words_kept`: the visible text of the supplied
 * HTML, once scripts and the like are removed, equals the visible text of the result). And nothing in the client's text can act:
 * `{` and `$` are written as entities so no `{{aied:...}}` placeholder, kit marker or `$variable(...)$` dynamic-content token can
 * be formed from it, and a web address is percent-encoded the same way.
 */
final class BodyConverter
{
    public const MAX_BYTES = 200000;

    public const EMPTY_BODY       = 'EMPTY_BODY';
    public const BODY_TOO_LARGE   = 'BODY_TOO_LARGE';
    public const BODY_UNREADABLE  = 'BODY_UNREADABLE';
    public const CONVERT_FAILED   = 'CONVERT_FAILED';

    private const HEADINGS = [ 'h1', 'h2', 'h3', 'h4', 'h5', 'h6' ];

    /** Elements HtmlProse unwraps; one that holds a heading is walked so the heading stays a heading. */
    private const WRAPPERS = [ 'div', 'section', 'article', 'main', 'header', 'footer', 'aside', 'figure', 'span', 'font' ];

    private const ATTR = '(?:[^-}]++|-(?!->)|\}(?!\s+\/?-->))*+';

    /** The structure HtmlToDivi writes around the modules. */
    private const STRUCTURE = '/<!--\s+\/?wp:divi\/(?:placeholder|section|row|column)(?![a-z0-9-])(?:\s+\{' . self::ATTR . '\})?\s*\/?-->/s';

    /** A module HtmlToDivi writes: always a self-closing block. */
    private const MODULE = '/<!--\s+wp:divi\/(heading|text|button|divider|image)(?![a-z0-9-])(?:\s+(\{' . self::ATTR . '\}))?\s*\/-->/s';

    /**
     * The body as the HTML of a text module.
     *
     * @return array{ok:bool, error:?string, message:?string, html:string, words_kept:bool, images:list<array{src:string,placed:bool,reason:?string}>, notes:list<string>}
     */
    public static function forText( string $html ): array
    {
        $fail = self::precheck( $html );
        $out  = [ 'ok' => false, 'error' => null, 'message' => null, 'html' => '', 'words_kept' => false, 'images' => [], 'notes' => [] ];
        if ( null !== $fail ) {
            return [ 'error' => $fail[0], 'message' => $fail[1] ] + $out;
        }
        $source = HtmlSource::parse( $html );
        $body   = $source['body'];
        if ( null !== $source['error'] || ! $body instanceof \DOMElement ) {
            return [ 'error' => self::codeFor( (string) $source['error'] ), 'message' => (string) ( $source['error'] ?? 'The HTML has no content.' ) ] + $out;
        }

        $notes  = [];
        $result = trim( self::walk( $body, $notes ) );
        if ( '' === trim( HtmlProse::plain( $result ) ) ) {
            return [ 'error' => self::EMPTY_BODY, 'message' => 'The body has no visible text.' ] + $out;
        }
        $result = self::inert( $result );

        $images = [];
        foreach ( $body->getElementsByTagName( 'img' ) as $img ) {
            $images[] = [ 'src' => (string) $img->getAttribute( 'src' ), 'placed' => false, 'reason' => 'text_marker_holds_no_images' ];
        }

        return [
            'ok'         => true,
            'error'      => null,
            'message'    => null,
            'html'       => $result,
            'words_kept' => self::sameWordSequence( self::sourceText( $body ), self::resultText( $result ) ),
            'images'     => $images,
            'notes'      => self::notes( $source['flagged'], $notes ),
        ];
    }

    /**
     * The body as the modules a group or column holds (headings, text, buttons, dividers, images; no sections, rows or columns).
     *
     * @param ?callable(string):bool $isSiteImage whether an address is an image of this site's Media Library
     * @return array{ok:bool, error:?string, message:?string, modules:string, words_kept:bool, images:list<array{src:string,placed:bool,reason:?string}>, notes:list<string>}
     */
    public static function forContainer( string $html, ?callable $isSiteImage = null ): array
    {
        $fail = self::precheck( $html );
        $out  = [ 'ok' => false, 'error' => null, 'message' => null, 'modules' => '', 'words_kept' => false, 'images' => [], 'notes' => [] ];
        if ( null !== $fail ) {
            return [ 'error' => $fail[0], 'message' => $fail[1] ] + $out;
        }

        $result = HtmlToDivi::convert(
            $html,
            [ 'styles' => HtmlToDivi::STYLES_NONE, 'image_mode' => HtmlImages::MODE_KEEP ],
            ImagePack::manifest(),
            $isSiteImage ?? static fn ( string $url ): bool => false,
            null
        );
        if ( true !== $result['ok'] ) {
            $why = (string) $result['error'];

            return [ 'error' => self::codeFor( $why ), 'message' => $why ] + $out;
        }
        $modules = self::modules( (string) $result['layout'] );
        if ( null === $modules ) {
            return [ 'error' => self::CONVERT_FAILED, 'message' => 'The converted body could not be read back as modules.' ] + $out;
        }

        $report = (array) $result['report'];
        $images = [];
        foreach ( (array) ( $report['images'] ?? [] ) as $img ) {
            $placed   = str_contains( (string) ( $img['action'] ?? '' ), 'Media Library' );
            $images[] = [ 'src' => (string) ( $img['src'] ?? '' ), 'placed' => $placed, 'reason' => $placed ? null : 'not_in_media_library' ];
        }
        $notes = array_map( static fn ( $f ): string => (string) ( $f['type'] ?? '' ) . ': ' . (string) ( $f['reason'] ?? '' ), (array) ( $report['flagged'] ?? [] ) );
        foreach ( (array) ( $report['notes'] ?? [] ) as $n ) {
            $notes[] = (string) $n;
        }
        $lost = (array) ( $report['links']['lost'] ?? [] );
        if ( [] !== $lost ) {
            $notes[] = count( $lost ) . ' link(s) of the body were not kept.';
        }

        return [
            'ok'         => true,
            'error'      => null,
            'message'    => null,
            'modules'    => $modules,
            'words_kept' => true === ( $report['text_check']['equal'] ?? false ),
            'images'     => $images,
            'notes'      => array_slice( $notes, 0, 20 ),
        ];
    }

    /** True when both texts hold the same characters once all whitespace (non-breaking spaces included) is ignored. */
    public static function sameWords( string $a, string $b ): bool
    {
        $strip = static fn ( string $s ): string => (string) preg_replace( '/[\s\x{00A0}]+/u', '', $s );

        return $strip( $a ) === $strip( $b );
    }

    /** True when both texts hold the same words in the same order and no word was joined to or split from another (whitespace of any kind is one separator). */
    public static function sameWordSequence( string $a, string $b ): bool
    {
        $words = static fn ( string $s ): array => preg_split( '/[\s\x{00A0}]+/u', trim( (string) preg_replace( '/^[\s\x{00A0}]+|[\s\x{00A0}]+$/u', '', $s ) ), -1, PREG_SPLIT_NO_EMPTY ) ?: [];

        return $words( $a ) === $words( $b );
    }

    /** The visible text of a text-module body, with a break at every block boundary. */
    private static function resultText( string $html ): string
    {
        return HtmlProse::plain( (string) preg_replace( '#</?(?:h[1-6]|p|ul|ol|li|dl|dt|dd|blockquote|pre|table|tr|td|th|div|hr)\b[^>]*>|<br\s*/?>#i', ' ', $html ) );
    }

    /** @return ?array{0:string,1:string} an error code and message, or null when the HTML can be tried */
    private static function precheck( string $html ): ?array
    {
        if ( '' === trim( $html ) ) {
            return [ self::EMPTY_BODY, 'The body is empty.' ];
        }
        if ( strlen( $html ) > self::MAX_BYTES ) {
            return [ self::BODY_TOO_LARGE, 'The body is larger than ' . self::MAX_BYTES . ' bytes.' ];
        }
        if ( ! mb_check_encoding( $html, 'UTF-8' ) ) {
            return [ self::BODY_UNREADABLE, 'The body is not valid UTF-8.' ];
        }

        return null;
    }

    private static function codeFor( string $converterError ): string
    {
        if ( str_contains( $converterError, 'is empty' ) || str_contains( $converterError, 'Nothing to convert' ) || str_contains( $converterError, 'no content' ) ) {
            return self::EMPTY_BODY;
        }
        if ( str_contains( $converterError, 'larger than' ) ) {
            return self::BODY_TOO_LARGE;
        }

        return self::BODY_UNREADABLE;
    }

    /** The visible text of the parsed body, the way the converter's own text check reads it (navigation menus are never converted). */
    private static function sourceText( \DOMElement $body ): string
    {
        $clone = $body->cloneNode( true );
        if ( ! $clone instanceof \DOMElement ) {
            return '';
        }
        foreach ( iterator_to_array( $clone->getElementsByTagName( 'nav' ) ) as $nav ) {
            $nav->parentNode?->removeChild( $nav );
        }

        // A break at every block boundary, so text of two lines cannot read as one word.
        foreach ( iterator_to_array( $clone->getElementsByTagName( '*' ) ) as $el ) {
            if ( in_array( strtolower( $el->tagName ), [ 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'p', 'ul', 'ol', 'li', 'dl', 'dt', 'dd', 'blockquote', 'pre', 'table', 'tr', 'td', 'th', 'div', 'section', 'article', 'main', 'header', 'footer', 'aside', 'figure', 'br', 'hr' ], true ) ) {
                $el->parentNode?->insertBefore( $clone->ownerDocument->createTextNode( ' ' ), $el );
                $el->parentNode?->insertBefore( $clone->ownerDocument->createTextNode( ' ' ), $el->nextSibling );
            }
        }

        return HtmlSource::collapse( $clone->textContent );
    }

    /** @param list<array<string,mixed>> $flagged @param list<string> $notes @return list<string> */
    private static function notes( array $flagged, array $notes ): array
    {
        $out = array_map( static fn ( $f ): string => (string) ( $f['type'] ?? '' ) . ': ' . (string) ( $f['reason'] ?? '' ), $flagged );

        return array_slice( array_values( array_unique( array_merge( $out, $notes ) ) ), 0, 20 );
    }

    /** Elements that start a new line of text: a text run inside or between them is its own paragraph. */
    private const BLOCKS = [ 'p', 'ul', 'ol', 'dl', 'blockquote', 'pre', 'table', 'hr', 'div', 'section', 'article', 'main', 'header', 'footer', 'aside', 'figure', 'form', 'fieldset', 'address', 'details' ];

    /**
     * The prose of an element, with each heading kept as a heading (a first-level heading becomes second level: the post title is
     * the h1) and each block-level wrapper (a div per line, as a mail or Word paste gives) kept as its own paragraph, so two lines
     * are never run together. Loose inline content between blocks becomes a paragraph of its own.
     *
     * @param list<string> $notes
     */
    private static function walk( \DOMNode $node, array &$notes ): string
    {
        $out = '';
        $run = '';
        $flush = static function () use ( &$out, &$run ): void {
            if ( '' !== trim( HtmlProse::plain( $run ) ) ) {
                $out .= '<p>' . trim( $run ) . '</p>';
            }
            $run = '';
        };
        foreach ( $node->childNodes as $child ) {
            if ( $child instanceof \DOMText && '' === trim( (string) $child->nodeValue ) ) {
                $run .= ' ';
                continue;
            }
            if ( $child instanceof \DOMElement ) {
                $tag = strtolower( $child->tagName );
                if ( in_array( $tag, self::HEADINGS, true ) ) {
                    $flush();
                    $inner = trim( HtmlProse::inner( $child, $notes ) );
                    if ( '' !== trim( wp_strip_all_tags( $inner ) ) ) {
                        $level = max( 2, (int) substr( $tag, 1 ) );
                        $out  .= '<h' . $level . '>' . $inner . '</h' . $level . '>';
                    }
                    continue;
                }
                if ( in_array( $tag, [ 'div', 'section', 'article', 'main', 'header', 'footer', 'aside', 'figure' ], true ) ) {
                    $flush();
                    $out .= self::walk( $child, $notes );
                    continue;
                }
                if ( in_array( $tag, self::BLOCKS, true ) ) {
                    $flush();
                    $out .= HtmlProse::html( $child, $notes );
                    continue;
                }
                if ( in_array( $tag, self::WRAPPERS, true ) && self::holdsHeading( $child ) ) {
                    $flush();
                    $out .= self::walk( $child, $notes );
                    continue;
                }
            }
            $run .= HtmlProse::html( $child, $notes );
        }
        $flush();

        return $out;
    }

    private static function holdsHeading( \DOMElement $el ): bool
    {
        foreach ( self::HEADINGS as $h ) {
            if ( $el->getElementsByTagName( $h )->length > 0 ) {
                return true;
            }
        }

        return false;
    }

    /**
     * `{`, `$` and `[` as entities: text with them can never form a token or a shortcode (Divi shows the character). WordPress runs
     * [shortcodes] over a post's text, so a client's "[gallery]" or "[et_pb_section]" would otherwise run (live finding, 2026-12-21).
     */
    private static function inert( string $text ): string
    {
        return str_replace( [ '{', '$', '[' ], [ '&#123;', '&#36;', '&#91;' ], $text );
    }

    /** The same for a web address, which cannot carry an entity (WordPress also runs [shortcodes] found in attribute values, so brackets are encoded too). */
    private static function inertUrl( string $url ): string
    {
        return str_replace( [ '{', '}', '$', '[', ']' ], [ '%7B', '%7D', '%24', '%5B', '%5D' ], $url );
    }

    /**
     * The module blocks of a converted layout, in order, made inert, with image placeholders turned into this site's own
     * pack pictures and a first-level heading turned into a second-level one. Null when anything else is in the layout.
     */
    private static function modules( string $layout ): ?string
    {
        $rest = preg_replace( self::STRUCTURE, '', $layout );
        if ( ! is_string( $rest ) || false === preg_match_all( self::MODULE, $rest, $found, PREG_SET_ORDER ) || [] === $found ) {
            return null;
        }
        if ( '' !== trim( (string) preg_replace( self::MODULE, '', $rest ) ) ) {
            return null;
        }
        $out = [];
        foreach ( $found as $m ) {
            $block = $m[1];
            $json  = $m[2] ?? '';
            if ( '' === $json ) {
                $out[] = '<!-- wp:divi/' . $block . ' /-->';
                continue;
            }
            $attrs = BlockAttrs::decode( $json );
            if ( null === $attrs ) {
                return null;
            }
            // Image placeholder tokens are the converter's own and sit in `src` only; a token in the client's alt text stays text.
            $out[] = '<!-- wp:divi/' . $block . ' ' . DiviMarkup::attributes( (array) self::clean( $attrs, '', 'image' === $block ) ) . ' /-->';
        }

        return implode( "\n", $out );
    }

    /** An image `src` value with the converter's placeholder token turned into this site's own pack picture. */
    private static function resolveImage( string $value ): string
    {
        $base = defined( 'AI_EDITOR_DIVI5_FILE' ) && function_exists( 'plugins_url' ) ? plugins_url( 'assets/images/', AI_EDITOR_DIVI5_FILE ) : '';

        return ImageTokens::resolve(
            $value,
            $base,
            null,
            function_exists( 'apply_filters' ) ? static fn ( ?string $u, string $t ): ?string => apply_filters( 'jhmg_aied_image_token', $u, $t ) : null
        );
    }

    private static function clean( mixed $value, string $key, bool $isImage = false ): mixed
    {
        if ( is_string( $value ) ) {
            if ( 'src' === $key && $isImage ) {
                return self::inertUrl( self::resolveImage( $value ) );
            }
            if ( 'src' === $key || 'linkUrl' === $key ) {
                return self::inertUrl( $value );
            }

            return 'headingLevel' === $key && 'h1' === $value ? 'h2' : self::inert( $value );
        }
        if ( is_array( $value ) ) {
            return array_map( static fn ( $v ) => self::clean( $v, $key, $isImage ), $value );
        }
        if ( $value instanceof \stdClass ) {
            foreach ( get_object_vars( $value ) as $k => $v ) {
                $value->{$k} = self::clean( $v, (string) $k, $isImage );
            }
        }

        return $value;
    }
}
