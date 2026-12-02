<?php

declare(strict_types=1);

namespace AiEditorDivi5\WP;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * The only code that queries the suggestions table (see SuggestionTable for the schema).
 *
 * A suggestion is a whole new content for one page, held until a person decides. At most one pending suggestion exists per
 * page and proposer (a newer one replaces the older one, so the person never reviews a stale draft), and at most MAX_PENDING in
 * all: a full queue refuses new suggestions loudly (TOO_MANY) instead of dropping one. Decided rows are kept for review and
 * trimmed to the newest MAX_DECIDED. The content is stored as given; the caller has already run the layout gate on it.
 */
final class SuggestionStore
{
    public const PENDING  = 'pending';
    public const APPROVED = 'approved';
    public const REJECTED = 'rejected';
    public const STALE    = 'stale';

    /** The largest content one suggestion holds (the same bound as one history snapshot). */
    public const MAX_BYTES = 524288;

    public const MAX_PENDING = 25;
    public const MAX_DECIDED = 50;

    public const TOO_LARGE    = 'TOO_LARGE';
    public const TOO_MANY     = 'TOO_MANY';
    public const STORE_FAILED = 'STORE_FAILED';

    /**
     * @param array<string,mixed> $summary a small, JSON-safe description of the change for the review screen
     * @return array{ok:bool, id:int, code:?string}
     */
    public static function add( int $user, int $pageId, string $tool, string $baseHash, string $content, array $summary ): array
    {
        global $wpdb;

        if ( $user <= 0 || $pageId <= 0 || 1 !== preg_match( '/^[0-9a-f]{64}$/', $baseHash ) || ! SuggestionTable::ensureReady() ) {
            return self::fail( self::STORE_FAILED );
        }
        if ( strlen( $content ) > self::MAX_BYTES ) {
            return self::fail( self::TOO_LARGE );
        }
        $json = wp_json_encode( $summary );
        if ( ! is_string( $json ) ) {
            return self::fail( self::STORE_FAILED );
        }
        $table = SuggestionTable::name();

        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
        // The queue is full only counting what stays: a newer suggestion for the same page by the same proposer replaces the older one.
        $others = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE status = %s AND NOT (page_id = %d AND created_by = %d)", self::PENDING, $pageId, $user ) );
        if ( $others >= self::MAX_PENDING ) {
            return self::fail( self::TOO_MANY );
        }
        $ok = $wpdb->insert(
            $table,
            [
                'page_id'      => $pageId,
                'created_by'   => $user,
                'tool'         => substr( $tool, 0, 40 ),
                'base_hash'    => $baseHash,
                'content'      => $content,
                'content_hash' => hash( 'sha256', $content ),
                'summary'      => $json,
                'status'       => self::PENDING,
                'created_at'   => gmdate( 'Y-m-d H:i:s' ),
            ],
            [ '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s' ]
        );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
        if ( false === $ok ) {
            return self::fail( self::STORE_FAILED ); // the older suggestion is still there
        }
        $newId = (int) $wpdb->insert_id;
        // Only now, with the new one safely stored, the older pending ones of this page and proposer go.
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
        $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE page_id = %d AND created_by = %d AND status = %s AND id <> %d", $pageId, $user, self::PENDING, $newId ) );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter

        return [ 'ok' => true, 'id' => $newId, 'code' => null ];
    }

    /** One suggestion, with its content, or null. @return array<string,mixed>|null */
    public static function get( int $id ): ?array
    {
        global $wpdb;

        if ( $id <= 0 || ! SuggestionTable::ensureReady() ) {
            return null;
        }
        $table = SuggestionTable::name();
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
        $rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ), ARRAY_A );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter

        return is_array( $rows ) && isset( $rows[0] ) ? self::shape( $rows[0], true ) : null;
    }

    /**
     * The suggestions waiting for a decision, newest first, without their content.
     *
     * @return list<array<string,mixed>>
     */
    public static function pending( int $limit = self::MAX_PENDING ): array
    {
        return self::listing( self::PENDING, $limit );
    }

    /** @return list<array<string,mixed>> the newest decided suggestions (approved, rejected or stale), without their content */
    public static function decided( int $limit = 10 ): array
    {
        global $wpdb;

        $limit = max( 0, min( $limit, self::MAX_DECIDED ) );
        if ( 0 === $limit || ! SuggestionTable::ensureReady() ) {
            return [];
        }
        $table = SuggestionTable::name();
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
        $rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, page_id, created_by, tool, base_hash, content_hash, summary, status, created_at, decided_at, decided_by FROM {$table} WHERE status <> %s ORDER BY decided_at DESC, id DESC LIMIT %d", self::PENDING, $limit ), ARRAY_A );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter

        return self::shapeAll( $rows );
    }

    public static function pendingCount(): int
    {
        global $wpdb;

        if ( ! SuggestionTable::ensureReady() ) {
            return 0;
        }
        $table = SuggestionTable::name();
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
        $count = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE status = %s", self::PENDING ) );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter

        return max( 0, (int) $count );
    }

    /**
     * Moves a PENDING suggestion to a decided status. A compare-and-set: it only happens while the row is still pending, so two
     * people deciding at once cannot both win. True when this call made the change.
     */
    public static function decide( int $id, string $status, int $by ): bool
    {
        global $wpdb;

        if ( ! in_array( $status, [ self::APPROVED, self::REJECTED, self::STALE ], true ) || $id <= 0 || ! SuggestionTable::ensureReady() ) {
            return false;
        }
        $table = SuggestionTable::name();
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
        $changed = $wpdb->query( $wpdb->prepare(
            "UPDATE {$table} SET status = %s, decided_at = %s, decided_by = %d WHERE id = %d AND status = %s",
            $status,
            gmdate( 'Y-m-d H:i:s' ),
            $by,
            $id,
            self::PENDING
        ) );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
        if ( 1 !== (int) $changed ) {
            return false;
        }
        self::trimDecided();

        return true;
    }

    /** Puts an APPROVED suggestion back to pending (its page could not be saved after the decision was claimed). */
    public static function reopen( int $id ): bool
    {
        global $wpdb;

        if ( $id <= 0 || ! SuggestionTable::ensureReady() ) {
            return false;
        }
        $table = SuggestionTable::name();
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
        $changed = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = %s, decided_at = NULL, decided_by = NULL WHERE id = %d AND status = %s", self::PENDING, $id, self::APPROVED ) );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter

        return 1 === (int) $changed;
    }

    /** Removes every stored suggestion (the table itself is dropped on uninstall by SuggestionTable::drop()). */
    public static function deleteAll(): void
    {
        global $wpdb;

        $table = SuggestionTable::name();
        $prev  = $wpdb->suppress_errors( true );
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
        $wpdb->query( "DELETE FROM {$table}" );
        $wpdb->suppress_errors( $prev );
    }

    /** @return list<array<string,mixed>> */
    private static function listing( string $status, int $limit ): array
    {
        global $wpdb;

        $limit = max( 0, min( $limit, self::MAX_PENDING ) );
        if ( 0 === $limit || ! SuggestionTable::ensureReady() ) {
            return [];
        }
        $table = SuggestionTable::name();
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
        $rows = $wpdb->get_results( $wpdb->prepare( "SELECT id, page_id, created_by, tool, base_hash, content_hash, summary, status, created_at, decided_at, decided_by FROM {$table} WHERE status = %s ORDER BY created_at DESC, id DESC LIMIT %d", $status, $limit ), ARRAY_A );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter

        return self::shapeAll( $rows );
    }

    /** Keeps the newest MAX_DECIDED decided rows. */
    private static function trimDecided(): void
    {
        global $wpdb;

        $table = SuggestionTable::name();
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
        $ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$table} WHERE status <> %s ORDER BY decided_at DESC, id DESC", self::PENDING ) );
        foreach ( array_slice( is_array( $ids ) ? $ids : [], self::MAX_DECIDED ) as $old ) {
            $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE id = %d", (int) $old ) );
        }
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
    }

    /**
     * @param mixed $rows
     * @return list<array<string,mixed>>
     */
    private static function shapeAll( mixed $rows ): array
    {
        $out = [];
        foreach ( is_array( $rows ) ? $rows : [] as $row ) {
            $out[] = self::shape( (array) $row, false );
        }

        return $out;
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private static function shape( array $row, bool $withContent ): array
    {
        $summary = json_decode( (string) ( $row['summary'] ?? '' ), true );
        $out     = [
            'id'           => (int) $row['id'],
            'page_id'      => (int) $row['page_id'],
            'created_by'   => (int) $row['created_by'],
            'tool'         => (string) $row['tool'],
            'base_hash'    => (string) $row['base_hash'],
            'content_hash' => (string) $row['content_hash'],
            'summary'      => is_array( $summary ) ? $summary : [],
            'status'       => (string) $row['status'],
            'created_at'   => (string) $row['created_at'],
            'decided_at'   => isset( $row['decided_at'] ) && '' !== (string) $row['decided_at'] ? (string) $row['decided_at'] : null,
            'decided_by'   => isset( $row['decided_by'] ) && '' !== (string) $row['decided_by'] ? (int) $row['decided_by'] : null,
        ];
        if ( $withContent ) {
            $out['content'] = (string) ( $row['content'] ?? '' );
        }

        return $out;
    }

    /** @return array{ok:bool, id:int, code:?string} */
    private static function fail( string $code ): array
    {
        return [ 'ok' => false, 'id' => 0, 'code' => $code ];
    }
}
