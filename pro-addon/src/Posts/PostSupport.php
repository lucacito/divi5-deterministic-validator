<?php

declare(strict_types=1);

namespace AiEditorDivi5\Pro\Posts;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * The per-tool guard for `create_post`: it needs free-plugin classes that older free versions lack (the HTML converter, the block
 * decoder, the lock check). They are deliberately NOT in `Compat::REQUIRED_CLASSES` (that would switch every Pro tool off on an
 * older free plugin); `create_post` refuses alone, with a plain "update the free plugin" message (the pattern of `LabSupport`).
 */
final class PostSupport
{
    /** The free classes `create_post` calls beyond the ones every Pro tool already needs. */
    public const REQUIRED_CLASSES = [
        'AiEditorDivi5\\WP\\BlockAttrs',
        'AiEditorDivi5\\WP\\DiviMarkup',
        'AiEditorDivi5\\WP\\HtmlImages',
        'AiEditorDivi5\\WP\\HtmlProse',
        'AiEditorDivi5\\WP\\HtmlSource',
        'AiEditorDivi5\\WP\\HtmlToDivi',
        'AiEditorDivi5\\WP\\ImagePack',
        'AiEditorDivi5\\WP\\ImageTokens',
        'AiEditorDivi5\\WP\\LockedBlocks',
        'AiEditorDivi5\\WP\\PageTitle',
    ];

    /** @var list<array{string,string}> [class, method] pairs `create_post` calls (the signatures are pinned in FreeApiCompatTest). */
    public const REQUIRED_METHODS = [
        [ 'AiEditorDivi5\\WP\\HtmlToDivi', 'convert' ],
        [ 'AiEditorDivi5\\WP\\HtmlSource', 'parse' ],
        [ 'AiEditorDivi5\\WP\\HtmlSource', 'collapse' ],
        [ 'AiEditorDivi5\\WP\\HtmlProse', 'html' ],
        [ 'AiEditorDivi5\\WP\\HtmlProse', 'inner' ],
        [ 'AiEditorDivi5\\WP\\HtmlProse', 'plain' ],
        [ 'AiEditorDivi5\\WP\\BlockAttrs', 'decode' ],
        [ 'AiEditorDivi5\\WP\\DiviMarkup', 'attributes' ],
        [ 'AiEditorDivi5\\WP\\ImageTokens', 'resolve' ],
        [ 'AiEditorDivi5\\WP\\ImagePack', 'manifest' ],
        [ 'AiEditorDivi5\\WP\\LockedBlocks', 'isLockLabel' ],
        [ 'AiEditorDivi5\\WP\\PageTitle', 'parse' ],
    ];

    public static function message( string $tool ): string
    {
        return $tool . ' needs a newer version of the free plugin "JHMG AI Editor for Divi 5". Update the free plugin; the other Pro tools keep working.';
    }

    /**
     * @param (\Closure(string):bool)|null        $classExists  seam: whether a class is installed
     * @param (\Closure(string,string):bool)|null $methodExists seam: whether a class has a method
     * @return string|null the refusal message, or null when everything is there
     */
    public static function unsupported( string $tool, ?\Closure $classExists = null, ?\Closure $methodExists = null ): ?string
    {
        $classExists  ??= static fn ( string $class ): bool => class_exists( $class );
        $methodExists ??= static fn ( string $class, string $method ): bool => method_exists( $class, $method );

        foreach ( self::REQUIRED_CLASSES as $class ) {
            if ( ! $classExists( $class ) ) {
                return self::message( $tool );
            }
        }
        foreach ( self::REQUIRED_METHODS as [ $class, $method ] ) {
            if ( ! $methodExists( $class, $method ) ) {
                return self::message( $tool );
            }
        }

        return null;
    }
}
