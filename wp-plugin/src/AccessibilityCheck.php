<?php

declare(strict_types=1);

namespace AiEditorDivi5\WP;

use Divi5Validator\Block;
use Divi5Validator\BlockParser;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/ContrastCheck.php';

/**
 * Advice about what a layout would make hard for a visitor who cannot see it, cannot read small or pale print, or does not use a
 * mouse. Pure and deterministic: the same markup always gives the same answer; nothing is changed, blocked or fetched.
 *
 * Two tiers, so a clean report is never louder than the evidence:
 *  - definite: the markup itself proves it (a heading level that jumps from h2 to h4, an empty heading, a button or form field
 *    with a blank label), and unreadable colours as ContrastCheck proves them;
 *  - possible: it depends on the owner's intent (an image with no alt text may be decorative, and Divi may fall back to the Media
 *    Library's alt; a vague button label may be clear from the page; an alt text that is a file name is rarely meant).
 *
 * It is advice, not a statement of compliance with WCAG, the European Accessibility Act or any law: keyboard use, focus, screen
 * reader behaviour, the quality of alt text, captions and motion are not judged, and the advice says so. It reads only the
 * desktop values written in the layout; anything the site's presets or theme decide is not seen.
 */
final class AccessibilityCheck
{
    /** The most findings listed per tier; the real count is always given. */
    public const MAX_LISTED = 25;

    public const NOT_JUDGED = 'Not judged: keyboard use and focus order, screen reader behaviour, the quality of alt text, video captions, motion, link purpose from context, and anything the theme or the site\'s presets decide.';

    /** Button labels that say nothing about where they lead, whatever the page around them says. */
    private const VAGUE = [ 'click here', 'click', 'here', 'tap here', 'this', 'this link', 'link', 'more' ];

    private const FILE_EXT = '/\.(?:jpe?g|png|gif|webp|svg|avif|bmp|tiff?)$/i';
    private const CAMERA   = '/^(?:img|dsc|dscn|image|photo|pic|picture|screenshot|untitled)[\s_\-]*\d+(?:\s*\(\d+\))?$/i';
    private const ALT_MAX  = 150;

    /**
     * @return array{definite:list<array<string,string>>, possible:list<array<string,string>>, contrast:list<array<string,mixed>>, not_checked:list<string>}
     */
    public static function check( string $content ): array
    {
        $none = [ 'definite' => [], 'possible' => [], 'contrast' => [], 'not_checked' => [] ];
        if ( '' === trim( $content ) ) {
            return $none;
        }
        $parsed = ( new BlockParser() )->parse( $content );
        if ( ! $parsed->isOk() || null === $parsed->root() ) {
            return [ 'not_checked' => [ 'not_parseable' ] ] + $none;
        }

        $definite = [];
        $possible = [];

        // Heading order is judged on the headings that wrote a level, in page order. A heading directly followed by a
        // higher-ranked one (an h4 label above an h2 title) is that title's kicker and stays out of the order.
        $levels = [];
        $parsed->root()->walk( static function ( Block $block, string $path ) use ( &$levels ): void {
            if ( 'divi/heading' !== $block->name() ) {
                return;
            }
            $level = self::level( $block->attr( 'title.decoration.font.font.desktop.value.headingLevel' ) );
            if ( null !== $level ) {
                $levels[ $path ] = $level;
            }
        } );
        $order = [];
        $paths = array_keys( $levels );
        foreach ( $paths as $i => $path ) {
            $next = $paths[ $i + 1 ] ?? null;
            if ( null !== $next && $levels[ $next ] < $levels[ $path ] ) {
                continue;
            }
            $order[ $path ] = $levels[ $path ];
        }
        $last = null;

        $parsed->root()->walk( static function ( Block $block, string $path ) use ( &$definite, &$possible, &$last, $order ): void {
            switch ( $block->name() ) {
                case 'divi/heading':
                    $text = self::plain( $block->attr( 'title.innerContent.desktop.value' ) );
                    if ( null !== $text && '' === $text ) {
                        $definite[] = self::finding( 'HEADING_EMPTY', $path, 'A heading has no text, so a screen reader announces an empty heading.', 'Give the heading its text, or remove the module.' );
                    }
                    $level = $order[ $path ] ?? null;
                    if ( null !== $level ) {
                        if ( null !== $last && $level > $last + 1 ) {
                            $definite[] = self::finding(
                                'HEADING_LEVEL_SKIPPED',
                                $path,
                                sprintf( 'The heading level jumps from h%d to h%d. People who move through a page by its headings lose their place.', $last, $level ),
                                sprintf( 'Use h%d here (look is set by size and weight, not by the level).', $last + 1 )
                            );
                        }
                        $last = $level;
                    }
                    break;
                case 'divi/button':
                    $label = self::plain( $block->attr( 'button.innerContent.desktop.value.text' ) );
                    if ( null === $label ) {
                        break;
                    }
                    if ( '' === $label ) {
                        $definite[] = self::finding( 'BUTTON_NO_TEXT', $path, 'A button has no label, so it has no name for a screen reader.', 'Give the button a label that says what it does.' );
                    } elseif ( in_array( self::normal( $label ), self::VAGUE, true ) ) {
                        $possible[] = self::finding( 'LINK_TEXT_VAGUE', $path, sprintf( 'The button label "%s" does not say where it leads.', self::cut( $label ) ), 'Name the destination or the action, for example "Download the price list".' );
                    }
                    break;
                case 'divi/image':
                    $src = $block->attr( 'image.innerContent.desktop.value.src' );
                    if ( ! is_string( $src ) || '' === trim( $src ) ) {
                        break;
                    }
                    $alt = self::plain( $block->attr( 'image.innerContent.desktop.value.alt' ) );
                    if ( null === $alt || '' === $alt ) {
                        $possible[] = self::finding( 'IMAGE_ALT_MISSING', $path, 'The image has no alt text written in the layout. Divi may use the alt text from the Media Library instead; if there is none, a screen reader skips or reads the file name.', 'Write a short description of what the picture shows, or leave it empty on purpose only when the picture is decoration.' );
                    } elseif ( 1 === preg_match( self::FILE_EXT, $alt ) || 1 === preg_match( self::CAMERA, $alt ) ) {
                        $possible[] = self::finding( 'IMAGE_ALT_IS_FILENAME', $path, sprintf( 'The alt text "%s" looks like a file name, not a description.', self::cut( $alt ) ), 'Describe what the picture shows.' );
                    } elseif ( self::length( $alt ) > self::ALT_MAX ) {
                        $possible[] = self::finding( 'IMAGE_ALT_TOO_LONG', $path, sprintf( 'The alt text is %d characters. Screen readers handle a short description best.', self::length( $alt ) ), 'Keep it to a sentence; put longer text in the page itself.' );
                    }
                    break;
                case 'divi/contact-field':
                    $label = self::plain( $block->attr( 'fieldItem.innerContent.desktop.value' ) );
                    if ( '' === $label ) {
                        $definite[] = self::finding( 'FORM_FIELD_NO_LABEL', $path, 'A form field has no label, so a screen reader cannot say what to type.', 'Give the field a label such as "Name" or "Email address".' );
                    }
                    break;
            }
        } );

        $contrast = ContrastCheck::check( $content );

        return [
            'definite'    => $definite,
            'possible'    => $possible,
            'contrast'    => (array) $contrast['problems'],
            'not_checked' => [],
        ];
    }

    /**
     * The advisory attached to a save, a validation and a dry run: null when nothing is found.
     *
     * @return ?array{note:string, counts:array{definite:int,possible:int,contrast:int}, definite:list<array<string,string>>, possible:list<array<string,string>>, contrast:list<array<string,mixed>>, not_judged:string}
     */
    public static function advise( string $content ): ?array
    {
        $r = self::check( $content );
        if ( [] === $r['definite'] && [] === $r['possible'] && [] === $r['contrast'] ) {
            return null;
        }

        return [
            'note'       => 'This is advice only, not a statement of compliance with any standard or law: nothing was changed or blocked. "definite" means the layout itself proves it; "possible" depends on what the owner meant.',
            'counts'     => [ 'definite' => count( $r['definite'] ), 'possible' => count( $r['possible'] ), 'contrast' => count( $r['contrast'] ) ],
            'definite'   => array_slice( $r['definite'], 0, self::MAX_LISTED ),
            'possible'   => array_slice( $r['possible'], 0, self::MAX_LISTED ),
            'contrast'   => array_slice( $r['contrast'], 0, self::MAX_LISTED ),
            'not_judged' => self::NOT_JUDGED,
        ];
    }

    /** @return array{code:string,path:string,message:string,fix:string} */
    private static function finding( string $code, string $path, string $message, string $fix ): array
    {
        return [ 'code' => $code, 'path' => $path, 'message' => $message, 'fix' => $fix ];
    }

    /** The visible text of a value (tags and entities removed, trimmed), or null when it is not written as text. */
    private static function plain( mixed $value ): ?string
    {
        if ( ! is_string( $value ) ) {
            return null;
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- exact PHP strip_tags: the visible text of a heading or label, with entities decoded after; wp_strip_all_tags is not available to the pure tests and also deletes script and style contents.
        $text = html_entity_decode( strip_tags( $value ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
        $text = preg_replace( '/^[\s\x{00A0}]+|[\s\x{00A0}]+$/u', '', $text );

        return is_string( $text ) ? $text : '';
    }

    private static function normal( string $label ): string
    {
        return trim( (string) preg_replace( '/[\s\p{P}]+/u', ' ', strtolower( $label ) ) );
    }

    private static function level( mixed $value ): ?int
    {
        return is_string( $value ) && 1 === preg_match( '/^h([1-6])$/', $value, $m ) ? (int) $m[1] : null;
    }

    private static function length( string $text ): int
    {
        return function_exists( 'mb_strlen' ) ? mb_strlen( $text, 'UTF-8' ) : strlen( $text );
    }

    private static function cut( string $text ): string
    {
        return 1 === preg_match( '/^.{0,60}/su', $text, $m ) ? $m[0] : '';
    }
}
