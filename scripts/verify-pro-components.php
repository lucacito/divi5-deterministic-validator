<?php
/**
 * The PHP half of `make verify-pro-components` (see scripts/verify-pro-components.cjs): dev site only.
 *
 * Stages: setup (the four real component templates and two PUBLISHED pages that use them, from the builder's own
 * exports), edit (every component restyled or rewritten through the real ToolRegistry, plus the refusals and a real
 * REST call), undo (every batch undone, the stored components byte for byte as before), cleanup.
 * Everything it creates is titled `aied comp <run> ...` and removed by that exact run token.
 */

use AiEditorDivi5\Pro\Batch\BatchTable;
use AiEditorDivi5\Pro\ToolRegistry;
use AiEditorDivi5\Pro\Tools;

require_once __DIR__ . '/dev-guard.php';
aied_require_dev_site();

[ $stage, $run ] = [ (string) ( $args[0] ?? '' ), (string) ( $args[1] ?? '' ) ];
if ( 1 !== preg_match( '/^[a-z0-9]{6,16}$/', $run ) ) {
    WP_CLI::error( 'usage: wp eval-file /scripts/verify-pro-components.php <setup|edit|undo|cleanup> <run token> --user=1' );
}
if ( ! class_exists( \AiEditorDivi5\Pro\Tools\ManageComponent::class ) ) {
    WP_CLI::error( 'Activate jhmg-ai-editor-for-divi-5 and jhmg-ai-editor-for-divi-5-pro on this site first.' );
}
global $wpdb;

$prefix = "aied comp {$run} ";
$option = "aied_comp_gate_{$run}";
$failures = [];
$check    = static function ( bool $ok, string $label, string $detail = '' ) use ( &$failures ): void {
    if ( ! $ok ) {
        $failures[] = $label;
    }
    WP_CLI::log( ( $ok ? 'PASS ' : 'FAIL ' ) . $label . ( $ok || '' === $detail ? '' : ' (' . substr( $detail, 0, 400 ) . ')' ) );
};
$content = static function ( int $id ): string {
    clean_post_cache( $id );

    return (string) get_post( $id )->post_content;
};
$registry = new ToolRegistry( Tools::all(), static fn (): bool => true );
$call     = static function ( string $name, array $arguments ) use ( $registry ): array {
    $res  = $registry->claim( null, $name, $arguments, 1 );
    $data = $res instanceof WP_REST_Response ? (array) $res->get_data() : [ 'error' => [ 'message' => 'not claimed' ] ];
    if ( isset( $data['error'] ) ) {
        return [ 'error' => (string) $data['error']['message'], 'result' => null ];
    }

    return [ 'error' => null, 'result' => (array) json_decode( (string) $data['result']['content'][0]['text'], true ) ];
};

if ( 'cleanup' === $stage ) {
    $ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_title LIKE %s", $wpdb->esc_like( $prefix ) . '%' ) ); // phpcs:ignore
    foreach ( $ids as $id ) {
        wp_delete_post( (int) $id, true );
    }
    $table = BatchTable::name();
    $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE summary LIKE %s OR items LIKE %s", '%' . $wpdb->esc_like( $prefix ) . '%', '%' . $wpdb->esc_like( $prefix ) . '%' ) ); // phpcs:ignore
    delete_option( $option );
    $left = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_title LIKE %s", $wpdb->esc_like( $prefix ) . '%' ) ); // phpcs:ignore
    $check( 0 === $left, 'every throwaway page and component was deleted' );

    return;
}

if ( 'setup' === $stage ) {
    $library = json_decode( (string) file_get_contents( '/fixtures/components/library-5.15.json' ), true );
    $map     = [];
    $ids     = [];
    foreach ( $library['templates'] as $key => $t ) {
        $new = (int) wp_insert_post( [ 'post_type' => 'et_pb_layout', 'post_status' => 'publish', 'post_title' => $prefix . $key, 'post_content' => wp_slash( (string) $t['post_content'] ) ] );
        wp_set_object_terms( $new, $t['scope'], 'scope' );
        wp_set_object_terms( $new, $t['layout_type'], 'layout_type' );
        foreach ( $t['meta'] as $mk => $mv ) {
            update_post_meta( $new, $mk, $mv );
        }
        $map[ $t['id'] ] = $new;
        $ids[ $key ]     = $new;
    }
    $remap = static function ( string $c ) use ( $map ): string {
        foreach ( $map as $old => $new ) {
            $c = str_replace( '"globalModule":"' . $old . '"', '"globalModule":"' . $new . '"', $c );
        }

        return $c;
    };
    wp_update_post( [ 'ID' => $ids['nested'], 'post_content' => wp_slash( $remap( $content( $ids['nested'] ) ) ) ] );
    $inner = static function ( string $name ) use ( $remap ): string {
        $fx = json_decode( (string) file_get_contents( "/fixtures/valid/{$name}-5.15.json" ), true );

        return $remap( str_replace( [ '<!-- wp:divi/placeholder -->', '<!-- /wp:divi/placeholder -->' ], '', (string) $fx['post_content'] ) );
    };
    $pages = [
        'a' => $inner( 'component-instance-slot-filled' ),
        'b' => $inner( 'component-instance-row' ) . $inner( 'component-instance-module' ) . $inner( 'component-nested' ),
    ];
    foreach ( $pages as $key => $c ) {
        $ids[ "page-{$key}" ] = (int) wp_insert_post( [ 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => $prefix . "page {$key}", 'post_content' => wp_slash( '<!-- wp:divi/placeholder -->' . $c . '<!-- /wp:divi/placeholder -->' ), 'meta_input' => [ '_et_pb_use_builder' => 'on', '_et_pb_use_divi_5' => 'on' ] ] );
    }
    update_option( $option, [ 'ids' => $ids, 'batches' => [], 'originals' => [] ], false );
    foreach ( $ids as $key => $id ) {
        WP_CLI::log( "INFO {$key} {$id}" );
        WP_CLI::log( "INFO url-{$key} " . get_permalink( $id ) );
    }
    $check( 6 === count( array_filter( $ids ) ), 'four components and two published pages exist' );

    return;
}

$state = (array) get_option( $option );
$ids   = $state['ids'];

if ( 'edit' === $stage ) {
    $components = [ 'section-with-slot', 'row', 'module', 'nested' ];
    foreach ( $components as $key ) {
        $state['originals'][ $key ] = $content( $ids[ $key ] );
    }
    $section = $ids['section-with-slot'];

    $got = $call( 'manage_component', [ 'action' => 'get', 'component_id' => $section ] );
    $check( null === $got['error'] && 'section' === ( $got['result']['component']['kind'] ?? '' ), 'get reads the section component', (string) $got['error'] );
    $check( in_array( $ids['page-a'], array_column( $got['result']['used_on']['pages'] ?? [], 'id' ), true ), 'get lists the page that uses it' );
    $nestedUse = $call( 'manage_component', [ 'action' => 'get', 'component_id' => $ids['module'] ] );
    $check( in_array( $ids['nested'], array_column( $nestedUse['result']['used_on']['inside_components'] ?? [], 'id' ), true ), 'get lists the component that holds this one' );

    $new = static function ( string $c ): string {
        $c = str_replace( '{"builderVersion":"5.15.1","blockName":"divi/section"', '{"module":{"decoration":{"background":{"desktop":{"value":{"color":"#123456"}}}}},"builderVersion":"5.15.1","blockName":"divi/section"', $c );

        return str_replace( '"title":{"innerContent":{"desktop":{"value":"Component probe"}}}', '"title":{"innerContent":{"desktop":{"value":"Restyled by the assistant"}},"decoration":{"font":{"font":{"desktop":{"value":{"color":"#ff8800"}}}}}}', $c );
    };
    $edits = [
        'section-with-slot' => $new( $state['originals']['section-with-slot'] ),
        // a NEW module inside the row component, written without any syncNodeId
        'row'               => str_replace( '<!-- /wp:divi/column -->', '<!-- wp:divi/button {"button":{"innerContent":{"desktop":{"value":{"text":"Added to the row"}}}},"builderVersion":"5.20.1"} /--><!-- /wp:divi/column -->', $state['originals']['row'] ),
        'module'            => str_replace( 'Module component probe', 'Module restyled once', $state['originals']['module'] ),
        'nested'            => str_replace( 'Module body', 'Outer body rewritten', $state['originals']['nested'] ),
    ];
    foreach ( $edits as $key => $next ) {
        $args    = [ 'action' => 'update', 'component_id' => $ids[ $key ], 'content' => $next ];
        $preview = $call( 'manage_component', $args + [ 'dry_run' => true ] );
        $valid   = true === ( $preview['result']['valid'] ?? null );
        $check( $valid && $content( $ids[ $key ] ) === $state['originals'][ $key ], "{$key}: the preview passes and saves nothing", (string) ( $preview['error'] ?? wp_json_encode( $preview['result']['violations'] ?? null ) ) );
        if ( ! $valid ) {
            continue;
        }
        $saved = $call( 'manage_component', $args + [ 'preview_token' => $preview['result']['preview_token'] ] );
        $check( null === $saved['error'] && true === ( $saved['result']['changed'] ?? null ) && true === ( $saved['result']['batch']['undoable'] ?? null ), "{$key}: saved, with an undo point", (string) $saved['error'] );
        if ( isset( $saved['result']['batch']['id'] ) ) {
            $state['batches'][] = (int) $saved['result']['batch']['id'];
        }
        $again = $call( 'manage_component', $args + [ 'preview_token' => $preview['result']['preview_token'] ] );
        $check( null !== $again['error'] || false === ( $again['result']['changed'] ?? null ), "{$key}: the same token does not write twice" );
    }
    update_option( $option, $state, false );
    $check( 1 === preg_match( '/wp:divi\/button \{[^}]*.*?"syncNodeId":"[0-9a-f-]{36}"/', $content( $ids['row'] ) ), 'the new module in the row component was given a syncNodeId and WordPress stored it' );
    $check( str_contains( $content( $section ), '"slotId":"18e7a400-ee42-4cf5-808c-e8db870de7ce"' ), 'the Slot is still there with its id' );

    // refusals, each leaving the component untouched
    $before  = $content( $section );
    $noSlot  = (string) preg_replace( '/<!-- wp:divi\/global-slot .*?\/-->/', '', $before );
    $refused = $call( 'manage_component', [ 'action' => 'update', 'component_id' => $section, 'content' => $noSlot, 'dry_run' => true ] );
    $check( false === ( $refused['result']['valid'] ?? null ) && ! isset( $refused['result']['preview_token'] ), 'removing the Slot is refused' );
    $css     = $call( 'manage_component', [ 'action' => 'edit', 'component_id' => $section, 'find' => '"syncNodeId":"fc2c5484', 'replace' => '"css":{"desktop":{"value":{"freeForm":"a{b:c}"}}},"syncNodeId":"fc2c5484', 'dry_run' => true ] );
    $check( false === ( $css['result']['valid'] ?? null ), 'custom CSS is refused' );
    $page = $call( 'manage_component', [ 'action' => 'get', 'component_id' => $ids['page-a'] ] );
    $check( null !== $page['error'] && str_contains( $page['error'], 'not a Divi component' ), 'a page id is refused', (string) $page['error'] );
    $noToken = $call( 'manage_component', [ 'action' => 'edit', 'component_id' => $section, 'find' => 'Some body text', 'replace' => 'x' ] );
    $check( null !== $noToken['error'] && str_contains( $noToken['error'], 'preview_token' ), 'a save without a preview is refused' );
    $author = (int) wp_insert_user( [ 'user_login' => "aied_comp_{$run}", 'user_pass' => wp_generate_password(), 'role' => 'author', 'user_email' => "aied_comp_{$run}@example.com" ] );
    wp_set_current_user( $author );
    $denied = $call( 'manage_component', [ 'action' => 'get', 'component_id' => $section ] );
    wp_set_current_user( 1 );
    require_once ABSPATH . 'wp-admin/includes/user.php';
    wp_delete_user( $author );
    $check( null !== $denied['error'], 'an author is refused', (string) $denied['error'] );
    $check( $content( $section ) === $before, 'none of the refusals changed the component' );

    foreach ( $components as $key ) {
        $state['edited'][ $key ] = $content( $ids[ $key ] );
    }
    $state['page_before'] = $content( $ids['page-a'] );
    update_option( $option, $state, false );

    // the real REST route
    $request = new WP_REST_Request( 'POST', '/ai-editor-divi5/v1/pro/manage_component' );
    $request->set_header( 'content-type', 'application/json' );
    $request->set_header( 'authorization', 'Bearer ' . \AiEditorDivi5\WP\ApiKey::get() );
    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . \AiEditorDivi5\WP\ApiKey::get();
    $request->set_body( wp_json_encode( [ 'action' => 'get', 'component_id' => $section ] ) );
    $response = rest_do_request( $request );
    $status   = (int) $response->get_status();
    WP_CLI::log( "INFO rest-status {$status}" );

    return;
}

if ( 'afterbuilder' === $stage ) {
    foreach ( $state['edited'] as $key => $expected ) {
        $check( $content( $ids[ $key ] ) === $expected, "{$key}: a Save in the builder left the edited component as it was", $content( $ids[ $key ] ) );
    }
    $page = $content( $ids['page-a'] );
    $check( str_contains( $page, 'Slot Button' ), 'and the page keeps its Slot content' );
    WP_CLI::log( 'INFO page-rewritten ' . ( $page === $state['page_before'] ? 'no' : 'yes' ) );
    WP_CLI::log( 'INFO page-has-new-words ' . ( str_contains( $page, 'Restyled by the assistant' ) ? 'yes' : 'no' ) );

    return;
}

if ( 'undo' === $stage ) {
    foreach ( array_reverse( $state['batches'] ) as $batch ) {
        $r = $call( 'undo_batch', [ 'batch_id' => $batch ] );
        $check( null === $r['error'] && true === ( $r['result']['fully_undone'] ?? null ), "batch {$batch} fully undone", (string) ( $r['error'] ?? wp_json_encode( $r['result'] ) ) );
    }
    foreach ( $state['originals'] as $key => $original ) {
        $check( $content( $ids[ $key ] ) === $original, "{$key}: back to the original, byte for byte" );
    }

    return;
}

WP_CLI::error( 'unknown stage' );
