<?php

declare(strict_types=1);

namespace AiEditorDivi5\WP;

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * What the add-on card knows about the person, as the signals array AddOnNote::choose() reads.
 *
 * Everything is read locally: counts from this plugin's own usage log, whether the shop plugin is active, whether
 * the site has Divi Components and whether a navigation menu has sub-items. The last two are cached for six hours.
 * Nothing is sent anywhere and nothing is written except those two cache values.
 */
final class AddOnSignals
{
    public const CACHE_SECONDS = 6 * 3600;

    /** Endpoints whose saved changes touch a page's text. */
    private const TEXT_ENDPOINTS = [ 'edit_content', 'edit_page' ];

    /** Endpoints whose saved changes touch a page at all. */
    private const EDIT_ENDPOINTS = [ 'update_layout', 'update_page', 'edit_content', 'edit_page' ];

    /**
     * The pure part: usage counts and facts in, signals out.
     *
     * @param array<string,int> $counts good requests per endpoint (UsageTracker::endpointCounts())
     * @return array{active:bool,shop:bool,fields:bool,components:bool,text_pages:int,menu:bool,styles:bool,edited_pages:int,created_pages:int}
     */
    public static function fromCounts( array $counts, int $textPages, int $editedPages, bool $wooActive, bool $components, bool $menu, bool $active ): array
    {
        $n = static fn( string $endpoint ): int => max( 0, (int) ( $counts[ $endpoint ] ?? 0 ) );

        return [
            'active'        => $active,
            'shop'          => $wooActive && ( $n( 'list_products' ) > 0 || $n( 'get_product' ) > 0 ),
            'fields'        => $n( 'custom_fields' ) > 0,
            'components'    => $components,
            'text_pages'    => max( 0, $textPages ),
            'menu'          => $menu,
            'styles'        => $n( 'list_global_styles' ) > 0,
            'edited_pages'  => max( 0, $editedPages ),
            'created_pages' => $n( 'create_page' ),
        ];
    }

    /** The signals for this site and this log. Never throws; anything it cannot read counts as "no". */
    public static function gather(): array
    {
        $active = defined( 'AIED_PRO_VERSION' );
        if ( $active ) {
            return self::fromCounts( [], 0, 0, false, false, false, true );
        }

        return self::fromCounts(
            UsageTracker::endpointCounts(),
            UsageTracker::distinctPages( self::TEXT_ENDPOINTS ),
            UsageTracker::distinctPages( self::EDIT_ENDPOINTS ),
            ( new WooProductGateway() )->isActive(),
            self::cached( 'aied_note_components', static fn(): bool => self::componentsIn( ComponentReader::discover() ) ),
            self::cached( 'aied_note_menu', static fn(): bool => self::subMenuIn( function_exists( 'wp_get_nav_menus' ) ? wp_get_nav_menus() : [], 'wp_get_nav_menu_items' ) ),
            false
        );
    }

    /** @param ?array{components:list<array<string,mixed>>,truncated:bool} $found ComponentReader::discover() */
    public static function componentsIn( ?array $found ): bool
    {
        return is_array( $found ) && ! empty( $found['components'] );
    }

    /**
     * Whether any menu has an item that sits under another item.
     *
     * @param mixed    $menus wp_get_nav_menus() (anything that is not a list counts as none)
     * @param callable $items Given a menu, returns its items (wp_get_nav_menu_items)
     */
    public static function subMenuIn( $menus, callable $items ): bool
    {
        if ( ! is_array( $menus ) ) {
            return false;
        }
        foreach ( $menus as $menu ) {
            $list = $items( $menu );
            if ( ! is_array( $list ) ) {
                continue;
            }
            foreach ( $list as $item ) {
                if ( is_object( $item ) && (int) ( $item->menu_item_parent ?? 0 ) > 0 ) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @param callable():bool $compute */
    private static function cached( string $key, callable $compute ): bool
    {
        $hit = function_exists( 'get_transient' ) ? get_transient( $key ) : false;
        if ( '1' === $hit || '0' === $hit ) {
            return '1' === $hit;
        }
        $value = false;
        try {
            $value = (bool) $compute();
        } catch ( \Throwable $e ) {
            $value = false;
        }
        if ( function_exists( 'set_transient' ) ) {
            set_transient( $key, $value ? '1' : '0', self::CACHE_SECONDS );
        }

        return $value;
    }
}
