<?php

declare(strict_types=1);

namespace AiEditorDivi5\Pro\Tools;

use AiEditorDivi5\Pro\Args;
use AiEditorDivi5\Pro\Batch\BatchLog;
use AiEditorDivi5\Pro\Components\ComponentShape;
use AiEditorDivi5\Pro\Components\ComponentTarget;
use AiEditorDivi5\Pro\Components\ComponentUsage;
use AiEditorDivi5\Pro\Components\ComponentWriter;
use AiEditorDivi5\Pro\ProTool;
use AiEditorDivi5\Pro\ThemeBuilder\LayoutWriter;
use AiEditorDivi5\WP\PageEditor;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Read and change an existing Divi Component (global module): restyle it or rewrite its words once, for every page that
 * shows it. It never creates, converts, detaches or deletes a component.
 */
final class ManageComponent implements ProTool
{
    public const NAME = 'manage_component';

    private ComponentWriter $writer;
    private ComponentUsage $usage;

    public function __construct( BatchLog $log, ?ComponentWriter $writer = null, ?ComponentUsage $usage = null )
    {
        $this->usage  = $usage ?? new ComponentUsage();
        $this->writer = $writer ?? new ComponentWriter( $log, $this->usage );
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function capability(): string
    {
        return 'edit_others_pages';
    }

    public function definition(): array
    {
        return [
            'name'        => self::NAME,
            'description' => 'Restyle or rewrite a Divi Component (global module), once for every page using it; a page edit cannot, and this replaces any advice to use the builder. get it, then update or edit with dry_run=true, show the user used_on, then repeat with preview_token. Undoable.',
            'inputSchema' => [
                'type'       => 'object',
                'properties' => [
                    'action'        => [ 'type' => 'string', 'enum' => [ 'get', 'update', 'edit' ], 'description' => 'get: content, Slots, where it appears. update: replace the content. edit: find and replace inside it' ],
                    'component_id'  => [ 'type' => 'integer', 'description' => 'A component id from get_site_structure (include=components), or a page block\'s globalModule' ],
                    'content'       => [ 'type' => 'string', 'description' => 'update: the whole component. Keep the root block, every Slot and its slotId, and the syncNodeId and localAttrsMap of existing blocks' ],
                    'find'          => [ 'type' => 'string', 'description' => 'edit: exact text to find (must match one place, unless expect_count says otherwise)' ],
                    'replace'       => [ 'type' => 'string', 'description' => 'edit: text to put in its place (may be empty)' ],
                    'expect_count'  => [ 'type' => 'integer', 'description' => 'edit: replace all of exactly this many matches' ],
                    'dry_run'       => [ 'type' => 'boolean', 'description' => 'Preview: the diff, the checks, where it appears, and the preview_token' ],
                    'preview_token' => [ 'type' => 'string', 'description' => 'Required to save: the token of a preview of this same change' ],
                ],
                'required'   => [ 'action', 'component_id' ],
            ],
        ];
    }

    public function run( array $arguments ): array
    {
        $action = (string) Args::string( $arguments, 'action' );
        if ( ! in_array( $action, [ 'get', 'update', 'edit' ], true ) ) {
            throw new \InvalidArgumentException( '"action" must be "get", "update" or "edit".' );
        }
        $id = (int) Args::int( $arguments, 'component_id' );

        if ( 'get' === $action ) {
            return $this->read( $id );
        }

        $dry   = Args::bool( $arguments, 'dry_run' );
        $token = Args::string( $arguments, 'preview_token', false );

        if ( 'update' === $action ) {
            $content = (string) Args::string( $arguments, 'content', true, LayoutWriter::MAX_BYTES );

            return $this->writer->apply( $id, self::NAME, [ $action, $content ], static fn ( string $stored ): array => [ 'content' => $content, 'extra' => [] ], $dry, $token );
        }

        $find    = (string) Args::string( $arguments, 'find', true, LayoutWriter::MAX_BYTES );
        $replace = Args::string( $arguments, 'replace', false, LayoutWriter::MAX_BYTES );
        if ( null === $replace ) {
            throw new \InvalidArgumentException( '"replace" is required (it may be an empty string).' );
        }
        $expect = Args::int( $arguments, 'expect_count', false );

        return $this->writer->apply(
            $id,
            self::NAME,
            [ $action, $find, $replace, $expect ],
            static function ( string $stored ) use ( $find, $replace, $expect ): array {
                $edit = PageEditor::apply( $stored, $find, $replace, $expect );
                if ( ! $edit['ok'] ) {
                    throw new \InvalidArgumentException( $edit['error'] );
                }

                return [ 'content' => $edit['content'], 'extra' => [ 'replaced' => $edit['count'] ] ];
            },
            $dry,
            $token
        );
    }

    /** @return array<string,mixed> */
    private function read( int $id ): array
    {
        $post    = ComponentTarget::mustResolve( $id );
        $content = (string) $post->post_content;
        $own     = ComponentShape::ownContent( $content );
        $out     = [
            'component'         => [ 'id' => $id, 'name' => (string) $post->post_title, 'kind' => ComponentShape::kind( $content ) ],
            'content'           => $content,
            'slots'             => ComponentShape::slots( $content ),
            'per_page_settings' => ComponentShape::perPage( $content ),
            'own_content_per_page' => $own,
            'used_on'           => $this->usage->of( $id ),
        ];
        if ( [] !== $own ) {
            $out['warning'] = ComponentWriter::INNER_NOTE;
        }

        return $out;
    }
}
