<?php

declare(strict_types=1);

/** Stand-in for the two methods of Divi's GlobalLayout the component tool reads, driven by $GLOBALS. */

namespace ET\Builder\Packages\GlobalLayout {
    if ( ! class_exists( GlobalLayout::class, false ) ) {
        class GlobalLayout {
            public static function is_global_layout_template( $post_id ): bool {
                return in_array( (int) $post_id, (array) ( $GLOBALS['__divi_components'] ?? [] ), true );
            }

            public static function has_component_reference_cycle( int $layout_id, string $content ): bool {
                return str_contains( $content, '"globalModule":"' . $layout_id . '"' );
            }
        }
    }
}
