<?php

declare(strict_types=1);

namespace AiEditorDivi5\WP;

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Logs every API call to a custom DB table.
 * Schema is created on plugin activation via createTable().
 */
final class UsageTracker
{
    private const DB_VERSION_OPTION = 'ai_editor_divi5_db_version';
    private const DB_VERSION        = 1;

    /**
     * Result values stored in the `result` column (varchar(10)).
     *   valid   a successful WRITE (update, edit, create or restore saved a page)
     *   read    a successful read-only call (list, get, validate, history, media)
     *   invalid a layout the checker refused
     *   error   a call that failed (not found, not allowed, could not save)
     */
    public const RESULT_SAVED   = 'valid';
    public const RESULT_READ    = 'read';
    public const RESULT_INVALID = 'invalid';
    public const RESULT_ERROR   = 'error';

    public static function tableName(): string
    {
        global $wpdb;
        return esc_sql( $wpdb->prefix . 'ai_editor_divi5_usage' );
    }

    public static function createTable(): void
    {
        global $wpdb;

        if ((int) get_option(self::DB_VERSION_OPTION, 0) >= self::DB_VERSION) {
            return;
        }

        $table   = self::tableName();
        $charset = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE IF NOT EXISTS {$table} (
            id          bigint(20) UNSIGNED  NOT NULL AUTO_INCREMENT,
            created_at  datetime            NOT NULL DEFAULT CURRENT_TIMESTAMP,
            endpoint    varchar(50)         NOT NULL,
            page_id     bigint(20) UNSIGNED     NULL DEFAULT NULL,
            result      varchar(10)         NOT NULL,
            violations  tinyint(3) UNSIGNED NOT NULL DEFAULT 0,
            client      varchar(120)            NULL DEFAULT NULL,
            ip_hash     char(64)                NULL DEFAULT NULL,
            PRIMARY KEY (id),
            KEY idx_created (created_at),
            KEY idx_result  (result)
        ) {$charset};";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta($sql);

        update_option(self::DB_VERSION_OPTION, self::DB_VERSION, false);
    }

    public static function dropTable(): void
    {
        global $wpdb;
        $table = self::tableName();
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter
        $wpdb->query( "DROP TABLE IF EXISTS {$table}" );
        delete_option( self::DB_VERSION_OPTION );
    }

    // ---------------------------------------------------------------
    // Logging
    // ---------------------------------------------------------------

    public static function log(string $endpoint, ?int $pageId, string $result, int $violations = 0): void
    {
        global $wpdb;

        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.MissingUnslash
        $ua = sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ?? '' ) );
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.MissingUnslash
        $ip = sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ?? '' ) );

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
        $wpdb->insert(
            self::tableName(),
            [
                'endpoint'   => substr($endpoint, 0, 50),
                'page_id'    => $pageId,
                'result'     => substr($result, 0, 10),
                'violations' => $violations,
                'client'     => self::detectClient($ua),
                // Salted with the site's own secret (wp_hash), so the stored value cannot be reversed to the IP.
                'ip_hash'    => $ip ? wp_hash($ip) : null,
            ],
            ['%s', $pageId !== null ? '%d' : '%s', '%s', '%d', '%s', '%s']
        );
    }

    private static function detectClient(string $ua): string
    {
        $lower = strtolower($ua);
        $map   = [
            'claude'   => 'Claude Desktop',
            'cursor'   => 'Cursor',
            'windsurf' => 'Windsurf',
            'copilot'  => 'VS Code Copilot',
            'vscode'   => 'VS Code Copilot',
            'chatgpt'  => 'ChatGPT',
            'openai'   => 'ChatGPT',
            'gemini'   => 'Gemini',
            'google'   => 'Gemini',
        ];
        foreach ($map as $needle => $label) {
            if (str_contains($lower, $needle)) {
                return $label;
            }
        }
        return $ua !== '' ? substr($ua, 0, 80) : 'Unknown';
    }

    // ---------------------------------------------------------------
    // Queries for admin view
    // ---------------------------------------------------------------

    /**
     * Whether any request has ever been recorded: one row probe, cheap on a table that is never pruned.
     * False for an empty or missing table (wpdb answers null on an error).
     */
    public static function hasAny(): bool
    {
        global $wpdb;
        $table = self::tableName();

        // Table name from $wpdb->prefix (trusted); no user input in the query.
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
        $one = $wpdb->get_var( "SELECT 1 FROM {$table} LIMIT 1" );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter

        return null !== $one && false !== $one && '' !== (string) $one;
    }

    /**
     * How many good requests (saved or read) each endpoint has recorded. One grouped query; an empty list when the
     * table is missing or the query fails.
     *
     * @return array<string,int>
     */
    public static function endpointCounts(): array
    {
        global $wpdb;
        if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_results' ) ) {
            return [];
        }
        $table = self::tableName();

        // Table name from $wpdb->prefix (trusted); every other value is a static string literal — no user input.
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
        $rows = $wpdb->get_results( "SELECT endpoint, COUNT(*) AS n FROM {$table} WHERE result IN ('valid','read') GROUP BY endpoint", ARRAY_A );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter

        $out = [];
        foreach ( is_array( $rows ) ? $rows : [] as $row ) {
            if ( is_array( $row ) && isset( $row['endpoint'] ) ) {
                $out[ (string) $row['endpoint'] ] = (int) ( $row['n'] ?? 0 );
            }
        }

        return $out;
    }

    /**
     * How many different pages the given endpoints have saved changes to. 0 when there is nothing to count or the
     * query fails.
     *
     * @param list<string> $endpoints
     */
    public static function distinctPages( array $endpoints ): int
    {
        global $wpdb;
        $endpoints = array_values( array_filter( $endpoints, 'is_string' ) );
        if ( [] === $endpoints || ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_var' ) || ! method_exists( $wpdb, 'prepare' ) ) {
            return 0;
        }
        $table        = self::tableName();
        $placeholders = implode( ',', array_fill( 0, count( $endpoints ), '%s' ) );

        // Table name from $wpdb->prefix (trusted); the endpoints are bound through prepare().
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
        $count = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT page_id) FROM {$table} WHERE result = 'valid' AND page_id IS NOT NULL AND endpoint IN ({$placeholders})", ...$endpoints ) );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

        return is_numeric( $count ) ? max( 0, (int) $count ) : 0;
    }

    public static function getSummary(): array
    {
        global $wpdb;
        $table = self::tableName();

        // Table name from $wpdb->prefix (trusted); WHERE values are static string literals — no user input.
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
        $counts = $wpdb->get_row(
            "SELECT
                COUNT(*) AS total,
                SUM(result = 'valid') AS saved,
                SUM(result = 'read') AS read_calls,
                SUM(result = 'invalid') AS invalid,
                SUM(DATE(created_at) = CURDATE()) AS today
            FROM {$table}",
            ARRAY_A
        );

        $byClient = $wpdb->get_results(
            "SELECT client, COUNT(*) as cnt FROM {$table} GROUP BY client ORDER BY cnt DESC LIMIT 8",
            ARRAY_A
        ) ?: [];
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter

        return self::summaryFromCounts( is_array( $counts ) ? $counts : [], is_array( $byClient ) ? $byClient : [] );
    }

    /**
     * Pure shaping of the aggregate row. "saved" counts successful writes only,
     * "reads" successful read-only calls, "total" every logged call.
     *
     * @param array<string,mixed> $counts
     * @param list<array<string,mixed>> $byClient
     * @return array{total:int,saved:int,reads:int,invalid:int,today:int,byClient:list<array<string,mixed>>}
     */
    public static function summaryFromCounts(array $counts, array $byClient = []): array
    {
        return [
            'total'    => (int) ($counts['total']   ?? 0),
            'saved'    => (int) ($counts['saved']   ?? 0),
            'reads'    => (int) ($counts['read_calls'] ?? $counts['reads'] ?? 0),
            'invalid'  => (int) ($counts['invalid'] ?? 0),
            'today'    => (int) ($counts['today']   ?? 0),
            'byClient' => $byClient,
        ];
    }

    /**
     * The newest logged request and how long ago it was. The database computes the age (NOW() minus created_at) so both
     * sides use the same clock and a timezone difference between PHP and MySQL cannot show a wrong "hours ago".
     *
     * @return ?array{endpoint:string, client:string, age:int}
     */
    public static function lastRequest(): ?array
    {
        global $wpdb;
        $table = self::tableName();
        // Table name from $wpdb->prefix (trusted); no user input in the query.
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
        $row = $wpdb->get_row( "SELECT endpoint, client, TIMESTAMPDIFF(SECOND, created_at, NOW()) AS age FROM {$table} ORDER BY created_at DESC, id DESC LIMIT 1", ARRAY_A );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter

        return self::lastFromRow( is_array( $row ) ? $row : null );
    }

    /**
     * Pure shaping of the newest-row query result.
     *
     * @param ?array<string,mixed> $row
     * @return ?array{endpoint:string, client:string, age:int}
     */
    public static function lastFromRow(?array $row): ?array
    {
        if (!is_array($row) || !isset($row['endpoint'])) {
            return null;
        }

        return [
            'endpoint' => (string) $row['endpoint'],
            'client'   => (string) ($row['client'] ?? ''),
            'age'      => max(0, (int) ($row['age'] ?? 0)),
        ];
    }

    /**
     * The newest logged request that did not fail, with its row id and age in seconds (computed by the database, as in
     * lastRequest()). The Connect screen compares the id and the unix time (ids restart after the log is cleared) with the row it saw when it opened.
     *
     * @return ?array{id:int, endpoint:string, client:string, age:int, ts:int}
     */
    public static function latestSuccess(): ?array
    {
        global $wpdb;
        $table = self::tableName();
        // Table name from $wpdb->prefix (trusted); no user input in the query.
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
        $row = $wpdb->get_row( "SELECT id, endpoint, client, TIMESTAMPDIFF(SECOND, created_at, NOW()) AS age, UNIX_TIMESTAMP(created_at) AS ts FROM {$table} WHERE result <> 'error' ORDER BY created_at DESC, id DESC LIMIT 1", ARRAY_A );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter

        return self::latestSuccessFromRow( is_array( $row ) ? $row : null );
    }

    /**
     * Pure shaping of the latestSuccess() query result.
     *
     * @param ?array<string,mixed> $row
     * @return ?array{id:int, endpoint:string, client:string, age:int, ts:int}
     */
    public static function latestSuccessFromRow(?array $row): ?array
    {
        if (!is_array($row) || !isset($row['id'], $row['endpoint'])) {
            return null;
        }

        return [
            'id'       => (int) $row['id'],
            'endpoint' => (string) $row['endpoint'],
            'client'   => (string) ($row['client'] ?? ''),
            'age'      => max(0, (int) ($row['age'] ?? 0)),
            'ts'       => max(0, (int) ($row['ts'] ?? 0)),
        ];
    }

    public static function getRecent(int $limit = 50): array
    {
        global $wpdb;
        $table = self::tableName();
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
        $sql = $wpdb->prepare( "SELECT * FROM {$table} ORDER BY created_at DESC LIMIT %d", $limit );
        return $wpdb->get_results( $sql, ARRAY_A ) ?: [];
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
    }

    public static function clear(): void
    {
        global $wpdb;
        $table = self::tableName();
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter
        $wpdb->query( "TRUNCATE TABLE {$table}" );
    }
}
