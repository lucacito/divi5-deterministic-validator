<?php

declare(strict_types=1);

namespace AiEditorDivi5\WP;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * The look the site owner chose to take from their own site (Site DNA): one design language, stored as JSON in one option.
 *
 * Written only from the nonce-protected admin screen after SiteDna proved it, never by an AI tool. DesignLanguages reads it back
 * and serves it as the language `site` next to the ten that ship with the plugin; a stored value that is no longer a valid
 * language (a corrupt option, a kit that no longer exists) is ignored, never served.
 */
final class SiteDnaStore
{
    public const OPTION = 'ai_editor_divi5_site_language';

    /** The stored language when it is still a valid one, else null. @return array<string,mixed>|null */
    public static function get(): ?array
    {
        $raw = get_option( self::OPTION, '' );
        if ( ! is_string( $raw ) || '' === $raw ) {
            return null;
        }
        $lang = json_decode( $raw, true );
        if ( ! is_array( $lang ) || SiteDna::ID !== ( $lang['id'] ?? null ) || [] !== DesignLanguages::valid( $lang, null, SiteDna::weights() ) ) {
            return null;
        }

        return $lang;
    }

    /** Stores a language that passed SiteDna::proof(). False for anything else; nothing is written then. @param array<string,mixed> $language */
    public static function save( array $language ): bool
    {
        if ( SiteDna::ID !== ( $language['id'] ?? null ) || [] !== SiteDna::proof( $language ) ) {
            return false;
        }
        $json = wp_json_encode( $language );
        if ( ! is_string( $json ) ) {
            return false;
        }
        update_option( self::OPTION, $json, false );
        DesignLanguages::clearCache();

        return true;
    }

    public static function delete(): void
    {
        delete_option( self::OPTION );
        DesignLanguages::clearCache();
    }
}
