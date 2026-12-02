<?php

declare(strict_types=1);

namespace AiEditorDivi5\WP;

use Divi5Validator\Block;
use Divi5Validator\BlockParser;
use Divi5Validator\Violation;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/CodePolicy.php';

/**
 * Locks: the owner protects a part of a page from every plugin write by naming its layer in Divi with LOCK at the start
 * ("LOCK: pricing", "Lock - legal", or the padlock sign). A save that changes or removes a locked block is refused with
 * LOCKED_BLOCK_CHANGED, whoever makes it: an assistant, another plugin's tool, a site-wide find and replace. A locked block holds
 * everything inside it. It may be moved unchanged, and the owner unlocks it by renaming the layer in the builder.
 *
 * Nothing is stored: the lock is the layer name, which Divi keeps in the page itself (module.meta.adminLabel.desktop.value),
 * so it shows in the Layers panel, survives a copy, and cannot drift from the page. Like PreservedBlocks it judges the
 * stored page (the baseline) against the new content, so a brand-new page and a restore (the person's own earlier content,
 * which never passes the gate) are not affected. A block is compared by type, attributes and children, counted: two locked
 * copies need two copies back. Deterministic: the same two inputs always give the same answer.
 */
final class LockedBlocks
{
    public const E_LOCKED = 'LOCKED_BLOCK_CHANGED';

    /** The layer name starts with the padlock sign, or with LOCK or LOCKED as a word. */
    private const LABEL = '/^\s*(?:\x{1F512}|lock(?:ed)?(?![a-z0-9]))/iu';

    /** For a stored page that cannot be read: a layer name in the raw text that starts like a lock. */
    private const RAW = '/"adminLabel"\s*:\s*\{\s*"desktop"\s*:\s*\{\s*"value"\s*:\s*"\s*(?:lock(?:ed)?(?![a-z0-9])|\\\\ud83d\\\\udd12|\xF0\x9F\x94\x92)/i';

    public static function isLockLabel( string $label ): bool
    {
        return 1 === preg_match( self::LABEL, $label );
    }

    /**
     * The layer names of every locked block of the content, in page order (a block inside a locked one is listed too).
     *
     * @return list<string>
     */
    public static function labels( string $content ): array
    {
        $root = self::root( $content );
        if ( null === $root ) {
            return [];
        }
        $out = [];
        $root->walk( static function ( Block $block ) use ( &$out ): void {
            $label = self::label( $block );
            if ( null !== $label ) {
                $out[] = $label;
            }
        } );

        return $out;
    }

    /** @return list<Violation> */
    public static function violations( string $content, ?string $baseline ): array
    {
        if ( null === $baseline || '' === $baseline ) {
            return [];
        }
        if ( CodePolicy::tooLarge( $baseline ) || CodePolicy::tooDeep( $baseline ) ) {
            return self::unreadable( $baseline );
        }
        $before = self::root( $baseline );
        if ( null === $before ) {
            return self::unreadable( $baseline );
        }

        // The outermost locked blocks of the stored page, each with a fingerprint of its type, attributes and children.
        $locked = [];
        $unused = [];
        self::collect( $before, '', false, $locked, $unused, false );
        if ( [] === $locked ) {
            return [];
        }

        $after = self::root( $content );
        $have  = [];
        $none  = [];
        if ( null !== $after ) {
            self::collect( $after, '', false, $none, $have, true );
        }

        $out = [];
        foreach ( $locked as $item ) {
            if ( ( $have[ $item['print'] ] ?? 0 ) > 0 ) {
                --$have[ $item['print'] ];
                continue;
            }
            $out[] = new Violation(
                self::E_LOCKED,
                sprintf(
                    'The locked block "%s" was changed or removed. A block whose layer name starts with LOCK belongs to the owner: leave it exactly as it is (it may be moved). To change it, the owner must rename the layer in Divi to unlock it.',
                    self::shown( $item['label'] )
                ),
                $item['path']
            );
        }

        return $out;
    }

    /** @return list<Violation> */
    private static function unreadable( string $baseline ): array
    {
        if ( 1 !== preg_match( self::RAW, $baseline ) ) {
            return [];
        }

        return [ new Violation(
            self::E_LOCKED,
            'The stored page holds a locked block (a layer name that starts with LOCK) and could not be read to check it, so this save was refused. Ask the owner to save the page in Divi first, or to rename the layer to unlock it.',
            ''
        ) ];
    }

    private static function root( string $content ): ?Block
    {
        $parsed = ( new BlockParser() )->parse( $content );

        return $parsed->isOk() ? $parsed->root() : null;
    }

    /** The block's layer name when it is a lock, else null. */
    private static function label( Block $block ): ?string
    {
        $label = $block->attr( 'module.meta.adminLabel.desktop.value' );

        return is_string( $label ) && self::isLockLabel( $label ) ? $label : null;
    }

    /**
     * Fingerprints bottom-up. Without $count it records the outermost locked blocks into $locked (in page order); with
     * $count it counts every block's fingerprint into $have.
     *
     * @param list<array{path:string,label:string,print:string}> $locked
     * @param array<string,int>                                   $have
     */
    private static function collect( Block $block, string $path, bool $inside, array &$locked, array &$have, bool $count ): string
    {
        $mine   = '' === $path ? $block->name() : $path . '/' . $block->name();
        $label  = $count ? null : self::label( $block );
        $slot   = null;
        if ( null !== $label && ! $inside ) {
            $slot     = count( $locked );
            $locked[] = [ 'path' => $mine, 'label' => $label, 'print' => '' ];
        }
        $kids = [];
        foreach ( $block->children() as $i => $child ) {
            $kids[] = self::collect( $child, $mine . '[' . $i . ']', $inside || null !== $label, $locked, $have, $count );
        }
        // builderVersion is the one key that is not content: assistants re-stamp it on every block (LayoutDiff ignores it too).
        $attrs = $block->attrs();
        unset( $attrs['builderVersion'] );
        $print = sha1( (string) json_encode( [ $block->name(), $attrs, $kids ], JSON_PARTIAL_OUTPUT_ON_ERROR ) );
        if ( null !== $slot ) {
            $locked[ $slot ]['print'] = $print;
        }
        if ( $count ) {
            $have[ $print ] = ( $have[ $print ] ?? 0 ) + 1;
        }

        return $print;
    }

    /** A layer name as shown back: at most 80 characters, never invalid UTF-8. */
    private static function shown( string $label ): string
    {
        return 1 === preg_match( '/^.{0,80}/su', $label, $m ) ? $m[0] : '[layer]';
    }
}
