<?php

declare(strict_types=1);

namespace AiEditorDivi5\WP;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * The one implementation of the page_texts tool, called by both the MCP handler and the REST controller so the two cannot
 * drift: strict arguments, then `read` (a page's words as a table) or `write` (new words into that table).
 *
 * `write` is all or nothing: if any id is unknown or any text is refused, nothing is written and every problem is listed.
 * It is guarded by the page's hash (`base_hash` from the read), so a page that changed since is never overwritten, and it goes
 * through exactly the gates an edit does: the layout gate with the stored page as baseline (so a locked block holds), approval
 * mode, one history snapshot (undoable), `dry_run`. With `copy_title` the words go into a NEW DRAFT page copy instead of the stored
 * page, which stays as it is: that is how a page is translated. The copy carries the page's content only, not its page settings.
 */
final class PageTextsService
{
    public const ENDPOINT = 'page_texts';

    /** Keys the tool accepts. Anything else is refused by name rather than ignored. */
    private const KNOWN = [ 'action', 'page_id', 'offset', 'limit', 'texts', 'base_hash', 'dry_run', 'copy_title' ];

    private const ACTIONS = [ 'read', 'write' ];

    public const DEFAULT_LIMIT = 200;
    public const MAX_LIMIT     = 400;

    /** Texts one write may carry. */
    public const MAX_WRITE = 400;

    private const HASH_PATTERN = '/^[0-9a-f]{16}$/D';

    private const NOTE = 'Rewrite the words only: ids are fixed, links, pictures and layout cannot be changed here. A paragraph with "html" must come back with exactly the same tags and attributes (move them, do not edit them). Write needs the base_hash from read; if the page changed you get CONFLICT and nothing is written. A write is all or nothing.';

    /**
     * @param array<string,mixed> $args
     * @return array{status:int, body:array<string,mixed>} status: 200 ok, 400 bad input, 403 not allowed, 404 page not found, 409 page changed, 422 refused, 500 failure
     */
    public static function run( array $args ): array
    {
        if ( ! current_user_can( PageAccess::CAP ) ) {
            UsageTracker::log( self::ENDPOINT, null, 'error' );

            return self::fail( 403, 'You do not have permission to edit pages.' );
        }
        $unknown = array_diff( array_keys( $args ), self::KNOWN );
        if ( [] !== $unknown ) {
            return self::fail( 400, 'Unknown argument(s): ' . implode( ', ', array_map( 'strval', $unknown ) ) . '. Use: ' . implode( ', ', self::KNOWN ) . '.' );
        }
        $action = $args['action'] ?? null;
        if ( ! is_string( $action ) || ! in_array( $action, self::ACTIONS, true ) ) {
            return self::fail( 400, 'action must be "read" or "write".' );
        }
        if ( ! isset( $args['page_id'] ) || ! is_int( $args['page_id'] ) || $args['page_id'] < 1 ) {
            return self::fail( 400, 'page_id must be a positive integer.' );
        }
        $dryRun = PageAccess::boolArg( $args, 'dry_run' );
        if ( null === $dryRun ) {
            return self::fail( 400, 'dry_run must be a boolean (true or false).' );
        }
        $copy = PageTitle::parse( $args, 'copy_title' );
        if ( ! $copy['ok'] ) {
            return self::fail( 400, (string) $copy['error'] );
        }
        $offset = self::intArg( $args, 'offset', 0, 0, PHP_INT_MAX );
        $limit  = self::intArg( $args, 'limit', self::DEFAULT_LIMIT, 1, self::MAX_LIMIT );
        if ( null === $offset || null === $limit ) {
            return self::fail( 400, sprintf( 'offset must be an integer of 0 or more and limit an integer from 1 to %d.', self::MAX_LIMIT ) );
        }
        $baseHash = $args['base_hash'] ?? null;
        if ( null !== $baseHash && ( ! is_string( $baseHash ) || 1 !== preg_match( self::HASH_PATTERN, $baseHash ) ) ) {
            return self::fail( 400, 'base_hash must be the 16-character value read returned.' );
        }
        $texts = $args['texts'] ?? null;
        if ( null !== $texts && ( ! is_array( $texts ) || ( [] !== $texts && array_keys( $texts ) === range( 0, count( $texts ) - 1 ) ) ) ) {
            return self::fail( 400, 'texts must be an object of slot id to new text.' );
        }

        $pageId = $args['page_id'];
        $target = EditTarget::resolve( $pageId );
        if ( EditTarget::NOT_FOUND === $target['error'] ) {
            return self::fail( 404, "Page or Project {$pageId} not found." );
        }
        if ( EditTarget::FORBIDDEN === $target['error'] ) {
            return self::fail( 403, "You do not have permission to edit page or Project {$pageId}." );
        }
        $post    = $target['post'];
        $content = (string) $post->post_content;

        if ( 'read' === $action ) {
            return self::read( $post, $content, $offset, $limit );
        }

        // write
        if ( ! is_array( $texts ) || [] === $texts ) {
            return self::fail( 400, 'write needs texts: an object of slot id to new text.' );
        }
        if ( count( $texts ) > self::MAX_WRITE ) {
            return self::fail( 400, sprintf( 'texts holds %d entries; write at most %d at a time.', count( $texts ), self::MAX_WRITE ) );
        }
        if ( null === $baseHash ) {
            return self::fail( 400, 'write needs base_hash, the value read returned for this page.' );
        }
        if ( $copy['present'] && 'page' !== $post->post_type ) {
            return self::fail( 400, 'copy_title makes a copy of a page; this is a Divi Project. Write in place instead.' );
        }
        if ( $copy['present'] && ! current_user_can( 'publish_pages' ) ) {
            return self::fail( 403, 'You do not have permission to create pages.' );
        }

        return self::write( $post, $content, $texts, $baseHash, $dryRun, $copy['present'] ? (string) $copy['title'] : null );
    }

    /** @return array{status:int, body:array<string,mixed>} */
    private static function read( \WP_Post $post, string $content, int $offset, int $limit ): array
    {
        $all   = PageTexts::slots( $content );
        $slice = array_slice( $all, $offset, $limit );
        UsageTracker::log( self::ENDPOINT, (int) $post->ID, 'read' );

        return [ 'status' => 200, 'body' => [
            'page_id'   => (int) $post->ID,
            'title'     => (string) get_the_title( $post ),
            'post_type' => (string) $post->post_type,
            'base_hash' => PageTexts::hash( $content ),
            'total'     => count( $all ),
            'offset'    => $offset,
            'count'     => count( $slice ),
            'more'      => $offset + count( $slice ) < count( $all ),
            'texts'     => $slice,
            'note'      => self::NOTE,
        ] ];
    }

    /**
     * @param array<string|int,mixed> $texts
     * @return array{status:int, body:array<string,mixed>}
     */
    private static function write( \WP_Post $post, string $content, array $texts, string $baseHash, bool $dryRun, ?string $copyTitle ): array
    {
        $pageId  = (int) $post->ID;
        $current = PageTexts::hash( $content );
        if ( $baseHash !== $current ) {
            UsageTracker::log( self::ENDPOINT, $pageId, 'error' );

            return [ 'status' => 409, 'body' => [
                'saved'             => false,
                'code'              => 'CONFLICT',
                'message'           => 'The page changed since you read it. Nothing was written. Read it again and write with the new base_hash.',
                'current_base_hash' => $current,
            ] ];
        }

        $r = PageTexts::apply( $content, $texts );
        if ( [] !== $r['unknown'] || [] !== $r['refused'] || ! $r['ok'] ) {
            UsageTracker::log( self::ENDPOINT, $pageId, 'invalid' );

            return [ 'status' => 422, 'body' => array_filter( [
                'saved'   => false,
                'code'    => 'TEXTS_REFUSED',
                'message' => $r['error'] ?? 'Some texts could not be used, so nothing was written. Fix them and write again (a write is all or nothing).',
                'unknown' => $r['unknown'],
                'refused' => [] === $r['refused'] ? null : $r['refused'],
            ], static fn ( $v ): bool => null !== $v && [] !== $v ) ];
        }
        if ( [] === $r['applied'] ) {
            UsageTracker::log( self::ENDPOINT, $pageId, 'read' );

            return [ 'status' => 200, 'body' => [
                'saved'     => false,
                'message'   => 'Nothing to change: every text already reads as written.',
                'unchanged' => $r['unchanged'],
                'base_hash' => $current,
            ] ];
        }
        $new = $r['content'];

        // A copy is a new page: nothing stored to lock or approve. In place, the same gates as edit_page_content.
        $baseline = null === $copyTitle ? $content : null;
        $gate     = LayoutGate::check( $new, $baseline );
        if ( ! $gate->isValid() ) {
            UsageTracker::log( self::ENDPOINT, $pageId, 'invalid', count( $gate->violations() ) );

            return [ 'status' => 422, 'body' => [
                'saved'      => false,
                'valid'      => false,
                'violations' => ViolationReport::compact( $gate->violations() ),
            ] ];
        }

        if ( $dryRun ) {
            UsageTracker::log( DryRun::ENDPOINT, $pageId, UsageTracker::RESULT_READ );
            $preview = DryRun::preview( $content, $new );
            if ( null === $copyTitle ) {
                ApprovalMode::recordPreview( $pageId, $new, (bool) $preview['valid'], $content );
            }

            return [ 'status' => 200, 'body' => StyleReferences::attach( $preview + [ 'applied' => $r['applied'], 'unchanged' => $r['unchanged'], 'would_create_copy' => null !== $copyTitle ], $new, $content ) ];
        }

        if ( null !== $copyTitle ) {
            $id = DraftPage::insert( $copyTitle, $new, '' );
            if ( is_wp_error( $id ) ) {
                UsageTracker::log( self::ENDPOINT, $pageId, 'error' );

                return self::fail( 500, $id->get_error_message() );
            }
            UsageTracker::log( self::ENDPOINT, (int) $id, 'valid' );

            return [ 'status' => 200, 'body' => StyleReferences::attach( [
                'saved'     => true,
                'valid'     => true,
                'applied'   => $r['applied'],
                'unchanged' => $r['unchanged'],
                'copy'      => [ 'id' => (int) $id, 'title' => $copyTitle, 'status' => 'draft', 'link' => get_permalink( (int) $id ) ],
                'source'    => [ 'id' => $pageId, 'changed' => false ],
                'note'      => 'A new draft was made from the page. The original was not touched. The copy has the content only, not the page settings.',
            ], $new ) ];
        }

        $held = SuggestionMode::hold( $pageId, $content, $new, self::ENDPOINT );
        if ( null !== $held ) {
            return $held;
        }
        if ( ! ApprovalMode::consume( $pageId, $new, $content ) ) {
            UsageTracker::log( self::ENDPOINT, $pageId, 'error' );

            return [ 'status' => 428, 'body' => ApprovalMode::refusal() ];
        }
        $write = HistoryService::write( $pageId, $new, self::ENDPOINT );
        if ( ! $write['ok'] ) {
            UsageTracker::log( self::ENDPOINT, $pageId, 'error' );

            return self::fail( 500, (string) $write['message'] );
        }
        UsageTracker::log( self::ENDPOINT, $pageId, 'valid' );

        return [ 'status' => 200, 'body' => StyleReferences::attach( [
            'saved'     => true,
            'valid'     => true,
            'applied'   => $r['applied'],
            'unchanged' => $r['unchanged'],
            'base_hash' => PageTexts::hash( $new ),
            'history'   => $write['snapshot'],
            'page'      => [ 'id' => $pageId, 'title' => get_the_title( $pageId ) ],
        ], $new, $content ) ];
    }

    /** @param array<string,mixed> $args */
    private static function intArg( array $args, string $key, int $default, int $min, int $max ): ?int
    {
        if ( ! array_key_exists( $key, $args ) || null === $args[ $key ] ) {
            return $default;
        }

        return is_int( $args[ $key ] ) && $args[ $key ] >= $min && $args[ $key ] <= $max ? $args[ $key ] : null;
    }

    /** @return array{status:int, body:array{error:string}} */
    private static function fail( int $status, string $message ): array
    {
        return [ 'status' => $status, 'body' => [ 'error' => $message ] ];
    }
}
