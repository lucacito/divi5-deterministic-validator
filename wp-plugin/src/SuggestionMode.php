<?php

declare(strict_types=1);

namespace AiEditorDivi5\WP;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Optional "Suggestion mode" (off by default). When it is on, the free plugin's page-saving entry points do not save: the
 * change an assistant makes is checked exactly as before (the layout gate, locks, history rules) and then HELD as a
 * suggestion for a person to approve or reject in the plugin's Dashboard, with a real preview and a plain list of the words that
 * change. Nothing on the page changes until a person approves, and an approved change is an ordinary undoable save.
 *
 * It sits in the same handlers as ApprovalMode and runs before it (a person's decision replaces the need for a preview). Like
 * ApprovalMode it does not cover create_page (a new draft is not live), restore, or another plugin's tools, which have their
 * own preview and undo.
 */
final class SuggestionMode
{
    public const OPTION = 'ai_editor_divi5_suggestion_mode';

    public const CODE_HELD  = 'SUGGESTED';
    public const CODE_FULL  = 'SUGGESTION_QUEUE_FULL';
    public const CODE_ERROR = 'SUGGESTION_NOT_STORED';

    private const MAX_TEXTS      = 20;
    private const MAX_TEXT_CHARS = 160;

    public static function enabled(): bool
    {
        return '1' === get_option( self::OPTION, '0' );
    }

    public static function set( bool $on ): void
    {
        update_option( self::OPTION, $on ? '1' : '0', false );
    }

    /**
     * Holds a change instead of saving it. Null when the mode is off (the caller carries on and saves as usual).
     *
     * @param ?string $newTitle the new page title when the call also changes it (applied on approval); null when it does not
     * @return array{status:int, body:array<string,mixed>}|null
     */
    public static function hold( int $pageId, string $before, string $after, string $tool, ?string $newTitle = null ): ?array
    {
        if ( ! self::enabled() ) {
            return null;
        }
        $summary = self::summary( $before, $after, $newTitle );
        $stored  = SuggestionStore::add( get_current_user_id(), $pageId, $tool, hash( 'sha256', $before ), $after, $summary );
        if ( $stored['ok'] ) {
            UsageTracker::log( $tool, $pageId, UsageTracker::RESULT_READ );

            return [ 'status' => 202, 'body' => [
                'saved'         => false,
                'proposed'      => true,
                'code'          => self::CODE_HELD,
                'suggestion_id' => $stored['id'],
                'page'          => [ 'id' => $pageId ],
                'message'       => 'Suggestion mode is on: your change was NOT saved. It was checked and is now waiting for the site owner to approve it (JHMG AI Editor, Dashboard, "Suggestions waiting"). Nothing on the page changed. Tell the owner it is waiting; do not repeat the call.',
            ] ];
        }
        UsageTracker::log( $tool, $pageId, 'error' );
        if ( SuggestionStore::TOO_MANY === $stored['code'] ) {
            return [ 'status' => 429, 'body' => [
                'saved'   => false,
                'code'    => self::CODE_FULL,
                'message' => 'Suggestion mode is on and ' . SuggestionStore::MAX_PENDING . ' suggestions are already waiting for the owner. Nothing was saved or queued. Ask the owner to approve or reject some, then try again.',
            ] ];
        }

        return [ 'status' => 500, 'body' => [
            'saved'   => false,
            'code'    => self::CODE_ERROR,
            'message' => SuggestionStore::TOO_LARGE === $stored['code'] ? 'The change is too large to hold as a suggestion. Nothing was saved.' : 'The suggestion could not be stored, so nothing was saved.',
        ] ];
    }

    /**
     * A small, JSON-safe description of a change for the review screen: how many blocks, the words that change, a new title.
     *
     * @return array<string,mixed>
     */
    public static function summary( string $before, string $after, ?string $newTitle = null ): array
    {
        $out  = [ 'layout' => null, 'text_changes' => 0, 'texts' => [] ];
        $diff = LayoutDiff::compare( $before, $after );
        if ( is_array( $diff['diff'] ?? null ) && is_array( $diff['diff']['summary'] ?? null ) ) {
            $s             = $diff['diff']['summary'];
            $out['layout'] = [ 'added' => (int) ( $s['added'] ?? 0 ), 'removed' => (int) ( $s['removed'] ?? 0 ), 'changed' => (int) ( $s['changed'] ?? 0 ) ];
        }
        $was = [];
        foreach ( PageTexts::slots( $before ) as $row ) {
            $was[ $row['id'] ] = $row['text'];
        }
        $changes = [];
        foreach ( PageTexts::slots( $after ) as $row ) {
            if ( isset( $was[ $row['id'] ] ) && $was[ $row['id'] ] !== $row['text'] ) {
                $changes[] = [ 'id' => $row['id'], 'before' => self::cut( $was[ $row['id'] ] ), 'after' => self::cut( $row['text'] ) ];
            }
        }
        $out['text_changes'] = count( $changes );
        $out['texts']        = array_slice( $changes, 0, self::MAX_TEXTS );
        if ( null !== $newTitle ) {
            $out['new_title'] = $newTitle;
        }

        return $out;
    }

    private static function cut( string $text ): string
    {
        return 1 === preg_match( '/^.{0,' . self::MAX_TEXT_CHARS . '}/su', $text, $m ) ? $m[0] : '';
    }
}
