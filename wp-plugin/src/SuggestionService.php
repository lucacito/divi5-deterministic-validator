<?php

declare(strict_types=1);

namespace AiEditorDivi5\WP;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * What a person does with a held suggestion: preview it, approve it or reject it. The Dashboard handlers call this; it checks
 * the person's right to edit the page itself and never trusts what the screen sent beyond the suggestion's id.
 *
 * Approving is an ordinary save, with every guard a save has: the page must still be exactly as it was when the suggestion was
 * made (otherwise the suggestion is marked stale and nothing is written), the layout gate runs again with the stored page as the
 * baseline (a block locked since is still refused), the save is one history snapshot (undoable), and the decision is claimed
 * first with a compare-and-set so two people approving at once cannot both apply it.
 */
final class SuggestionService
{
    public const OK          = 'OK';
    public const NOT_FOUND   = 'NOT_FOUND';
    public const NOT_PENDING = 'NOT_PENDING';
    public const FORBIDDEN   = 'FORBIDDEN';
    public const STALE       = 'STALE';
    public const INVALID     = 'INVALID';
    public const FAILED      = 'FAILED';

    /**
     * @return array{code:string, message:string, history?:array<string,mixed>, violations?:list<array<string,mixed>>}
     */
    public static function approve( int $id ): array
    {
        $row = SuggestionStore::get( $id );
        if ( null === $row ) {
            return self::answer( self::NOT_FOUND, 'That suggestion no longer exists.' );
        }
        if ( SuggestionStore::PENDING !== $row['status'] ) {
            return self::answer( self::NOT_PENDING, 'That suggestion was already decided.' );
        }
        $target = EditTarget::resolve( (int) $row['page_id'] );
        if ( EditTarget::NOT_FOUND === $target['error'] ) {
            return self::answer( self::NOT_FOUND, 'The page this suggestion was for no longer exists.' );
        }
        if ( EditTarget::FORBIDDEN === $target['error'] ) {
            return self::answer( self::FORBIDDEN, 'You do not have permission to edit that page.' );
        }
        $post   = $target['post'];
        $stored = (string) $post->post_content;
        $pageId = (int) $post->ID;

        if ( ! hash_equals( (string) $row['base_hash'], hash( 'sha256', $stored ) ) ) {
            SuggestionStore::decide( $id, SuggestionStore::STALE, get_current_user_id() );

            return self::answer( self::STALE, 'The page changed after this suggestion was made, so it no longer applies and nothing was saved. Ask your assistant to make the change again.' );
        }
        $content = (string) $row['content'];
        $gate    = LayoutGate::check( $content, $stored );
        if ( ! $gate->isValid() ) {
            return self::answer( self::INVALID, 'The change no longer passes the checks (for example a block was locked since), so it was not saved. You can reject it.' ) + [ 'violations' => ViolationReport::compact( $gate->violations() ) ];
        }

        // Claim the decision first: only one approval can win.
        if ( ! SuggestionStore::decide( $id, SuggestionStore::APPROVED, get_current_user_id() ) ) {
            return self::answer( self::NOT_PENDING, 'That suggestion was just decided by someone else.' );
        }
        // The page is read again now that this approval owns the decision: a save that landed since the first check reopens it.
        $fresh = get_post( $pageId );
        if ( ! $fresh instanceof \WP_Post || ! hash_equals( (string) $row['base_hash'], hash( 'sha256', (string) $fresh->post_content ) ) ) {
            SuggestionStore::reopen( $id );
            SuggestionStore::decide( $id, SuggestionStore::STALE, get_current_user_id() );

            return self::answer( self::STALE, 'The page changed while you were approving, so the suggestion no longer applies and nothing was saved. Ask your assistant to make the change again.' );
        }
        $newTitle = isset( $row['summary']['new_title'] ) && is_string( $row['summary']['new_title'] ) ? $row['summary']['new_title'] : null;
        if ( $content === $stored && null !== $newTitle ) {
            $write = HistoryService::writeTitle( $pageId, $newTitle, 'suggestion' );
        } else {
            $write = HistoryService::write( $pageId, $content, 'suggestion', $newTitle );
        }
        if ( ! $write['ok'] ) {
            SuggestionStore::reopen( $id );

            return self::answer( self::FAILED, 'The page could not be saved, so the suggestion is still waiting: ' . (string) $write['message'] );
        }

        return self::answer( self::OK, 'Saved. The change is on the page, and you can undo it from the Dashboard.' ) + [ 'history' => (array) ( $write['snapshot'] ?? [] ) ];
    }

    /** @return array{code:string, message:string} */
    public static function reject( int $id ): array
    {
        $row = SuggestionStore::get( $id );
        if ( null === $row ) {
            return self::answer( self::NOT_FOUND, 'That suggestion no longer exists.' );
        }
        if ( SuggestionStore::PENDING !== $row['status'] ) {
            return self::answer( self::NOT_PENDING, 'That suggestion was already decided.' );
        }
        $target = EditTarget::resolve( (int) $row['page_id'] );
        if ( EditTarget::FORBIDDEN === $target['error'] ) {
            return self::answer( self::FORBIDDEN, 'You do not have permission to edit that page.' );
        }
        if ( ! SuggestionStore::decide( $id, SuggestionStore::REJECTED, get_current_user_id() ) ) {
            return self::answer( self::NOT_PENDING, 'That suggestion was just decided by someone else.' );
        }

        return self::answer( self::OK, 'Rejected. The page was not changed.' );
    }

    /**
     * Where to look at the suggestion as a page: the person's own preview draft, updated with the suggested content.
     *
     * @return array{code:string, message:string, mode?:string, url?:?string, html?:?string}
     */
    public static function preview( int $id ): array
    {
        $row = SuggestionStore::get( $id );
        if ( null === $row ) {
            return self::answer( self::NOT_FOUND, 'That suggestion no longer exists.' );
        }
        $target = EditTarget::resolve( (int) $row['page_id'] );
        if ( EditTarget::NOT_FOUND === $target['error'] ) {
            return self::answer( self::NOT_FOUND, 'The page this suggestion was for no longer exists.' );
        }
        if ( EditTarget::FORBIDDEN === $target['error'] ) {
            return self::answer( self::FORBIDDEN, 'You do not have permission to edit that page.' );
        }
        $shown = StudioPreview::url( get_current_user_id(), (string) $row['content'] );

        return self::answer( self::OK, '' ) + $shown;
    }

    /** @return array{code:string, message:string} */
    private static function answer( string $code, string $message ): array
    {
        return [ 'code' => $code, 'message' => $message ];
    }
}
