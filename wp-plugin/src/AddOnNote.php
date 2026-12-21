<?php

declare(strict_types=1);

namespace AiEditorDivi5\WP;

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Which text the one add-on card on the Dashboard shows (pure: no WordPress calls, so it is testable).
 *
 * The card has nine texts. The one shown follows what the person has already done (the signals), most specific
 * first, and falls back to a general text. "Maybe later" hides the card for SNOOZE_DAYS and, when it comes back,
 * it does not repeat the text the person just put off if another one fits. "Don't ask again" hides it for good.
 * The state is one user meta value per user (removed on uninstall). Nothing is sent anywhere. The wording itself
 * lives with the card in AdminPage, not here.
 */
final class AddOnNote
{
    public const META          = 'aied_pro_card';
    public const LEGACY_META   = 'aied_pro_card_dismissed';
    public const SNOOZE_DAYS   = 30;
    public const PAGE_THRESHOLD = 3;
    public const STATUS_LATER  = 'later';
    public const STATUS_DONE   = 'done';

    /** The nine texts, most specific first; "default" always fits. */
    public const VARIANTS = [ 'shop', 'fields', 'components', 'text', 'menu', 'styles', 'edited', 'created', 'default' ];

    /**
     * The variant to show, or null for no card.
     *
     * @param array<string,mixed> $signals active, shop, fields, components, menu, styles (bool); text_pages, edited_pages, created_pages (int)
     * @param mixed               $state   The stored user meta value (anything; an unknown shape counts as "never asked").
     * @param int                 $now     The current time (a Unix timestamp).
     */
    public static function choose( array $signals, $state, int $now ): ?string
    {
        if ( ! empty( $signals['active'] ) ) {
            return null;
        }
        if ( self::hidden( $state, $now ) ) {
            return null;
        }
        $state = self::normalise( $state );

        $fits = [
            'shop'       => ! empty( $signals['shop'] ),
            'fields'     => ! empty( $signals['fields'] ),
            'components' => ! empty( $signals['components'] ),
            'text'       => (int) ( $signals['text_pages'] ?? 0 ) >= self::PAGE_THRESHOLD,
            'menu'       => ! empty( $signals['menu'] ),
            'styles'     => ! empty( $signals['styles'] ),
            'edited'     => (int) ( $signals['edited_pages'] ?? 0 ) >= self::PAGE_THRESHOLD,
            'created'    => (int) ( $signals['created_pages'] ?? 0 ) >= self::PAGE_THRESHOLD,
            'default'    => true,
        ];
        $matched = array_keys( array_filter( $fits ) );
        if ( self::STATUS_LATER === $state['status'] && '' !== $state['last'] ) {
            $others = array_values( array_diff( $matched, [ $state['last'] ] ) );
            if ( [] !== $others ) {
                $matched = $others;
            }
        }

        return $matched[0];
    }

    /**
     * Whether the person has put the card away ("Don't ask again", or "Maybe later" that has not run out). Answered from
     * the stored value alone, so the caller can skip reading the usage log when it is true.
     *
     * @param mixed $state The stored user meta value.
     */
    public static function hidden( $state, int $now ): bool
    {
        $state = self::normalise( $state );

        return self::STATUS_DONE === $state['status'] || ( self::STATUS_LATER === $state['status'] && $state['until'] > $now );
    }

    /** The value to store for "Maybe later". @return array{status:string,until:int,last:string} */
    public static function later( int $now, string $variant ): array
    {
        return [ 'status' => self::STATUS_LATER, 'until' => $now + self::SNOOZE_DAYS * 86400, 'last' => self::isVariant( $variant ) ? $variant : '' ];
    }

    /** The value to store for "Don't ask again". @return array{status:string,until:int,last:string} */
    public static function done(): array
    {
        return [ 'status' => self::STATUS_DONE, 'until' => 0, 'last' => '' ];
    }

    /**
     * @param mixed $raw
     * @return array{status:string,until:int,last:string}
     */
    public static function normalise( $raw ): array
    {
        if ( is_array( $raw ) && isset( $raw['status'] ) && in_array( $raw['status'], [ self::STATUS_LATER, self::STATUS_DONE ], true ) ) {
            return [
                'status' => (string) $raw['status'],
                'until'  => is_int( $raw['until'] ?? null ) ? max( 0, $raw['until'] ) : 0,
                'last'   => self::isVariant( $raw['last'] ?? null ) ? (string) $raw['last'] : '',
            ];
        }

        return [ 'status' => '', 'until' => 0, 'last' => '' ];
    }

    /**
     * The state from the two stored values: the current one, and the old "dismissed" flag of earlier versions,
     * which counts as "don't ask again" unless a current value exists.
     *
     * @param mixed $meta
     * @param mixed $legacy
     * @return array{status:string,until:int,last:string}
     */
    public static function stateFromMeta( $meta, $legacy ): array
    {
        $state = self::normalise( $meta );
        if ( '' === $state['status'] && ! empty( $legacy ) ) {
            return self::done();
        }

        return $state;
    }

    /** @param mixed $value */
    public static function isVariant( $value ): bool
    {
        return is_string( $value ) && in_array( $value, self::VARIANTS, true );
    }
}
