<?php

declare(strict_types=1);

namespace Divi5Validator\Tests\Support;

/**
 * A stand-in for $wpdb that answers what UsageTracker asks: the summary and the cheap hasAny() probe.
 * Counts how often it was asked, so a test can prove a code path did NOT touch the database.
 */
final class FakeUsageDb
{
    public string $prefix = 'wp_';
    public int $queries = 0;
    /** How many of the queries were the full summary (COUNT with GROUP BY), not the cheap "any row" probe. */
    public int $summaryQueries = 0;
    /** The last statement asked through get_var(). */
    public string $lastVarSql = '';

    public function __construct( private int $total, private bool $missingTable = false )
    {
    }

    /** The "is there any row" probe: "1" when a row exists, null when the table is empty or missing (as wpdb answers). */
    public function get_var( string $sql ): ?string
    {
        ++$this->queries;
        $this->lastVarSql = $sql;

        return ( ! $this->missingTable && $this->total > 0 ) ? '1' : null;
    }

    /** @return array<string,int> */
    public function get_row( string $sql, mixed $output = null ): array
    {
        ++$this->queries;
        ++$this->summaryQueries;

        return [ 'total' => $this->total, 'saved' => 0, 'read_calls' => 0, 'invalid' => 0, 'today' => 0 ];
    }

    /** @return list<array<string,mixed>> */
    public function get_results( string $sql, mixed $output = null ): array
    {
        ++$this->queries;
        ++$this->summaryQueries;

        return [];
    }
}
