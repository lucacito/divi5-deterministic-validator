<?php

declare(strict_types=1);

namespace Divi5Validator\Tests\Support;

/**
 * A stand-in for $wpdb that answers only what UsageTracker::getSummary() asks: the total count of logged requests.
 * Counts how often it was asked, so a test can prove a code path did NOT touch the database.
 */
final class FakeUsageDb
{
    public string $prefix = 'wp_';
    public int $queries = 0;

    public function __construct( private int $total )
    {
    }

    /** @return array<string,int> */
    public function get_row( string $sql, mixed $output = null ): array
    {
        ++$this->queries;

        return [ 'total' => $this->total, 'saved' => 0, 'read_calls' => 0, 'invalid' => 0, 'today' => 0 ];
    }

    /** @return list<array<string,mixed>> */
    public function get_results( string $sql, mixed $output = null ): array
    {
        ++$this->queries;

        return [];
    }
}
