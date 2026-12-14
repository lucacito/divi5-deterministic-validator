<?php

declare(strict_types=1);

namespace AiEditorDivi5\WP;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Evidence for the Connect screen: has an assistant really reached this site since the screen opened?
 *
 * Pure. The screen records a baseline when it opens (the newest successful request row and the sign-in
 * grants that already exist) and then asks `state()` again and again. "Connected" needs a request row
 * newer than the baseline; a new sign-in only means the person got as far as pressing Allow.
 */
final class ConnectStatus
{
    /** The most sign-in grants the browser may report (OAuthRuntime::store()->liveGrants() is read with the same limit). */
    public const MAX_FAMILIES = 50;

    /**
     * What the browser sends back as the known sign-in families: only 32-hex strings survive, at most 50.
     *
     * @return list<string>
     */
    public static function sanitizeFamilies( mixed $raw ): array
    {
        if ( ! is_array( $raw ) ) {
            return [];
        }
        $out = [];
        foreach ( $raw as $family ) {
            if ( is_string( $family ) && 1 === preg_match( '/^[0-9a-f]{32}$/', $family ) ) {
                $out[] = $family;
                if ( count( $out ) >= self::MAX_FAMILIES ) {
                    break;
                }
            }
        }

        return $out;
    }

    /**
     * @param ?array{id:int,endpoint:string,client:string,age:int,ts:int}  $latest        UsageTracker::latestSuccess()
     * @param list<string>                                                 $knownFamilies families that existed when the screen opened
     * @param list<array{family:string,app:string,user:string,since:int}>  $grants        OAuthAdmin::rows()
     * @return array{state:string,row_id:int,row_ts:int,client:string,endpoint:string,app:string}
     */
    public static function state( int $sinceRowId, int $sinceRowTs, ?array $latest, array $knownFamilies, array $grants ): array
    {
        $rowId = null === $latest ? 0 : $latest['id'];
        $rowTs = null === $latest ? 0 : $latest['ts'];

        // A row is "new" by its id OR its time: clearing the log restarts the ids, so a first request can reuse the baseline's id.
        if ( null !== $latest && ( $latest['id'] !== $sinceRowId || $latest['ts'] !== $sinceRowTs ) ) {
            return [
                'state'    => 'connected',
                'row_id'   => $rowId,
                'row_ts'   => $rowTs,
                'client'   => $latest['client'],
                'endpoint' => $latest['endpoint'],
                'app'      => '',
            ];
        }

        $new = [];
        foreach ( $grants as $grant ) {
            if ( ! in_array( $grant['family'], $knownFamilies, true ) ) {
                $new[] = $grant;
            }
        }
        if ( [] !== $new ) {
            usort( $new, static fn ( array $a, array $b ): int => $b['since'] <=> $a['since'] );

            return [ 'state' => 'signed_in', 'row_id' => $rowId, 'row_ts' => $rowTs, 'client' => '', 'endpoint' => '', 'app' => $new[0]['app'] ];
        }

        return [ 'state' => 'waiting', 'row_id' => $rowId, 'row_ts' => $rowTs, 'client' => '', 'endpoint' => '', 'app' => '' ];
    }

    /**
     * What the screen remembers when it opens.
     *
     * @param ?array{id:int,endpoint:string,client:string,age:int,ts:int}  $latest
     * @param list<array{family:string,app:string,user:string,since:int}>  $grants
     * @return array{row_id:int,row_ts:int,families:list<string>}
     */
    public static function baseline( ?array $latest, array $grants ): array
    {
        return [
            'row_id'   => null === $latest ? 0 : $latest['id'],
            'row_ts'   => null === $latest ? 0 : $latest['ts'],
            'families' => array_values( array_map( static fn ( array $g ): string => $g['family'], $grants ) ),
        ];
    }
}
