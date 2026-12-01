<?php

declare(strict_types=1);

namespace AiEditorDivi5\WP;

use Divi5Validator\Block;
use Divi5Validator\BlockParser;
use Divi5Validator\SchemaRules;
use Divi5Validator\Validator;
use Divi5Validator\ValidationResult;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/CodePolicy.php';

/**
 * Lets a page that already holds a Divi module the validator has not render-verified (a WooCommerce page module, Contact Form 7,
 * Gravity Forms, a module from another plugin, a module newer than the plugin) be edited anyway.
 *
 * The validator refuses a block type it has no proof for, which is right for anything an AI makes up, and wrong for a page the
 * person built in the Visual Builder: the AI cannot touch that module, but the whole save used to be refused because it was there.
 * So an unknown block is kept, and not reported, when the stored page (the baseline) already holds the identical block: same type,
 * same attributes, same children. A block that is new, changed, or one copy more than the page had is refused exactly as before.
 * The same deterministic rule, the same two inputs, the same answer; nothing is inferred and nothing is rewritten. This is the same
 * baseline idea as CodePolicy: what the page already has is preserved untouched, only what is new is judged.
 *
 * Only the two verdicts the unknown block itself causes are lifted (UNKNOWN_MODULE_TYPE, and UNEXPECTED_CHILD_TYPE where it sits
 * in a parent that lists its allowed children). Every other rule still applies to the rest of the page. A block is compared by type,
 * attributes and children, not by its inner HTML, which the validator never reads.
 */
final class PreservedBlocks
{
    /** @return list<string> the types of the unknown blocks kept (sorted, each once) */
    public static function kept( string $content, ?string $baseline ): array
    {
        $names = [];
        foreach ( self::preserved( $content, $baseline ) as $name ) {
            $names[ $name ] = true;
        }
        $names = array_keys( $names );
        sort( $names );

        return $names;
    }

    public static function filter( ValidationResult $result, string $content, ?string $baseline ): ValidationResult
    {
        if ( $result->isValid() ) {
            return $result;
        }
        $preserved = self::preserved( $content, $baseline );
        if ( [] === $preserved ) {
            return $result;
        }
        // The violation for an unexpected child is reported at "<parent path>[i]", the block itself at "<parent path>[i]/<type>".
        $slots = [];
        foreach ( $preserved as $path => $name ) {
            $slots[ substr( $path, 0, -strlen( '/' . $name ) ) ] = true;
        }

        $left = [];
        foreach ( $result->violations() as $v ) {
            if ( Validator::E_UNKNOWN_MODULE_TYPE === $v->code() && isset( $preserved[ $v->path() ] ) ) {
                continue;
            }
            if ( Validator::E_UNEXPECTED_CHILD_TYPE === $v->code() && isset( $slots[ $v->path() ] ) ) {
                continue;
            }
            $left[] = $v;
        }

        return count( $left ) === count( $result->violations() ) ? $result : new ValidationResult( $left );
    }

    /** @return array<string, string> path of each kept unknown block => its type */
    private static function preserved( string $content, ?string $baseline ): array
    {
        // Nothing stored, or a stored page over the limits, keeps nothing: that fails closed (the same rule CodePolicy uses).
        if ( null === $baseline || '' === $baseline || CodePolicy::tooLarge( $baseline ) || CodePolicy::tooDeep( $baseline ) ) {
            return [];
        }
        $parser = new BlockParser();
        $before = $parser->parse( $baseline );
        $after  = $parser->parse( $content );
        if ( ! $before->isOk() || ! $after->isOk() || null === $before->root() || null === $after->root() ) {
            return [];
        }
        $schema = new SchemaRules();

        $have = [];
        self::collect( $before->root(), '', $schema, static function ( string $path, string $name, string $print ) use ( &$have ): void {
            $have[ $print ] = ( $have[ $print ] ?? 0 ) + 1;
        } );
        if ( [] === $have ) {
            return [];
        }

        $kept = [];
        self::collect( $after->root(), '', $schema, static function ( string $path, string $name, string $print ) use ( &$have, &$kept ): void {
            if ( ( $have[ $print ] ?? 0 ) > 0 ) {
                --$have[ $print ];
                $kept[ $path ] = $name;
            }
        } );

        return $kept;
    }

    /**
     * Walks like Block::walk (same paths) and reports each unknown block with a fingerprint of its type, attributes and children.
     *
     * @param callable(string, string, string): void $found
     */
    private static function collect( Block $block, string $path, SchemaRules $schema, callable $found ): string
    {
        $mine = '' === $path ? $block->name() : $path . '/' . $block->name();
        $kids = [];
        foreach ( $block->children() as $i => $child ) {
            $kids[] = self::collect( $child, $mine . '[' . $i . ']', $schema, $found );
        }
        $print = sha1( (string) json_encode( [ $block->name(), $block->attrs(), $kids ], JSON_PARTIAL_OUTPUT_ON_ERROR ) );
        if ( '__root__' !== $block->name() && ! $schema->isKnownType( $block->name() ) ) {
            $found( $mine, $block->name(), $print );
        }

        return $print;
    }
}
