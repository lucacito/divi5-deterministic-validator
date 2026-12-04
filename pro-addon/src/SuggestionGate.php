<?php

declare(strict_types=1);

namespace AiEditorDivi5\Pro;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Suggestion mode (the free plugin's optional "hold every change for the owner to approve") for the Pro tools that change the
 * content of EXISTING pages and layouts.
 *
 * - `find_replace_site` and `switch_design` change many pages in one call. With the mode on, each page's change is checked as
 *   usual and then HELD as one suggestion (the owner approves or rejects it in the free plugin's Dashboard, where an approved
 *   change is an ordinary undoable save). Nothing is written for a held page, so it is not part of the call's batch.
 * - A change that cannot be held faithfully is REFUSED while the mode is on rather than saved: a header, footer or body (they are
 *   not pages, so the Dashboard cannot approve them) and `lab_restyle` (it changes a page and its Lab brief together). The
 *   tool says so and the owner can turn the mode off for that call.
 *
 * Tools that do not change a page's content (settings, menus, status, products, the design tokens) and tools that only create
 * drafts are outside the mode, as in the free plugin. A free plugin without Suggestion mode has nothing to hold, so the mode is
 * reported as off.
 */
final class SuggestionGate
{
    public const REASON_HELD        = 'held_for_approval';
    public const REASON_FULL        = 'suggestion_queue_full';
    public const REASON_NOT_STORED  = 'suggestion_not_stored';
    public const REASON_UNSUPPORTED = 'suggestion_mode_not_supported';

    private const MODE = 'AiEditorDivi5\\WP\\SuggestionMode';

    public static function active(): bool
    {
        return class_exists( self::MODE ) && method_exists( self::MODE, 'hold' ) && (bool) \call_user_func( [ self::MODE, 'enabled' ] );
    }

    /**
     * Holds one page's change. Null when the mode is off (the caller saves as usual); otherwise the skip reason for the row.
     *
     * @return array{reason:string, suggestion_id?:int}|null
     */
    public static function hold( int $pageId, string $tool, string $after ): ?array
    {
        if ( ! self::active() ) {
            return null;
        }
        $post   = get_post( $pageId );
        $before = $post ? (string) $post->post_content : '';
        $held   = \call_user_func( [ self::MODE, 'hold' ], $pageId, $before, $after, $tool );
        if ( ! is_array( $held ) ) {
            return null;
        }
        $body = is_array( $held['body'] ?? null ) ? $held['body'] : [];
        if ( 202 === ( $held['status'] ?? 0 ) ) {
            return [ 'reason' => self::REASON_HELD, 'suggestion_id' => (int) ( $body['suggestion_id'] ?? 0 ) ];
        }

        return [ 'reason' => 429 === ( $held['status'] ?? 0 ) ? self::REASON_FULL : self::REASON_NOT_STORED ];
    }

    /** The plain sentence a tool result adds when Suggestion mode kept it from saving. */
    public static function message( int $held, int $refused ): string
    {
        $parts = [];
        if ( $held > 0 ) {
            $parts[] = sprintf( '%d change(s) were checked and are waiting for the site owner to approve them (JHMG AI Editor, Dashboard, "Suggestions waiting"); nothing was saved for them. Do not repeat the call', $held );
        }
        if ( $refused > 0 ) {
            $parts[] = sprintf( '%d change(s) were not saved because Suggestion mode is on and a change like that cannot be held for approval (see each item\'s reason). Ask the owner to turn Suggestion mode off for that change', $refused );
        }

        return 'Suggestion mode is on. ' . implode( '. ', $parts ) . '.';
    }

    /** The refusal a layout write throws while the mode is on. */
    public static function layoutRefusal(): string
    {
        return 'Suggestion mode is on, and a header, footer or body cannot be held for approval, so nothing was saved. Ask the site owner to turn Suggestion mode off (JHMG AI Editor, Settings) for this change, or make it in the Divi builder.';
    }
}
