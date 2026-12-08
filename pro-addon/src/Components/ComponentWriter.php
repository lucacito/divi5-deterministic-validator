<?php

declare(strict_types=1);

namespace AiEditorDivi5\Pro\Components;

use AiEditorDivi5\Pro\Batch\BatchLog;
use AiEditorDivi5\Pro\Kinds\ComponentContentKind;
use AiEditorDivi5\Pro\Site\PreviewToken;
use AiEditorDivi5\Pro\SuggestionGate;
use AiEditorDivi5\Pro\ThemeBuilder\LayoutCaches;
use AiEditorDivi5\WP\DryRun;
use AiEditorDivi5\WP\HistoryService;
use AiEditorDivi5\WP\LayoutGate;
use AiEditorDivi5\WP\StyleReferences;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * The one write path for a component: build the new content from the stored one, keep the ids pages are matched by, run
 * the shared gate, preview (with the places the component appears and a single-use token) or save through the free
 * history, clear Divi's caches and record one undoable batch. A save without the token of a preview of the same change
 * is refused: one save changes every page that shows the component.
 */
final class ComponentWriter
{
    public const NOTE = 'A component is shown everywhere it is used. Divi\'s caches were cleared. Pages keep their own copy of the old blocks until they are saved in the builder, so get_page_layout can still show the old words; the visitor sees the new ones.';

    public const DRY_NOTE = 'Nothing was saved. Saving changes the component everywhere it is used: show the user the list in used_on first, then call again with the same arguments, without dry_run, with this preview_token.';

    /** The free history's per-snapshot limit (pinned by ManageComponentTest). */
    public const MAX_UNDO_BYTES = 524288;

    public const INNER_NOTE = 'Part of this component lets each page set its own inner blocks (see own_content_per_page), so changes inside that part do not show on pages that already use it.';

    public function __construct( private BatchLog $log, private ?ComponentUsage $usage = null )
    {
        $this->usage ??= new ComponentUsage();
    }

    /**
     * @param array<int,mixed> $request the arguments that define the change (bound into the preview token)
     * @param \Closure(string):array{content:string, extra:array<string,mixed>} $make
     * @return array<string,mixed>
     */
    public function apply( int $id, string $tool, array $request, \Closure $make, bool $dry, ?string $token ): array
    {
        $post      = ComponentTarget::mustResolve( $id );
        $title     = (string) $post->post_title;
        $stored    = (string) $post->post_content;
        $built     = $make( $stored );
        $new       = ComponentShape::prepare( $built['content'], $stored, $id );
        $extra     = $built['extra'];
        $component = [ 'id' => $id, 'name' => $title, 'kind' => ComponentShape::kind( $stored ) ];
        $argsHash  = hash( 'sha256', (string) json_encode( [ $tool, $id, $request ] ) );
        $own = ComponentShape::ownContent( $stored );
        if ( [] !== $own ) {
            $extra += [ 'warning' => self::INNER_NOTE, 'own_content_per_page' => $own ];
        }

        if ( $new === $stored ) {
            return [ 'changed' => false, 'dry_run' => $dry, 'component' => $component, 'message' => 'The component already holds exactly this content; nothing changed.' ] + $extra;
        }

        $broken = ComponentShape::violations( $stored, $new );
        if ( [] === $broken && self::cycles( $id, $new ) ) {
            $broken[] = 'A component cannot contain itself, directly or through another component.';
        }
        if ( strlen( $stored ) > self::MAX_UNDO_BYTES || strlen( $new ) > self::MAX_UNDO_BYTES ) {
            $broken[] = 'The component is too large for an undo point to be kept (' . self::MAX_UNDO_BYTES . ' bytes), so it is not changed here.';
        }
        $rules = array_map( static fn ( string $m ): array => [ 'code' => 'COMPONENT_RULE', 'message' => $m, 'path' => 'component' ], $broken );

        if ( $dry ) {
            $preview               = StyleReferences::attach( DryRun::preview( ComponentShape::forGate( $stored ), ComponentShape::forGate( $new ) ), $new, $stored );
            $preview['violations'] = array_merge( $rules, $preview['violations'] );
            $preview['valid']      = [] === $rules && $preview['valid'];
            if ( $preview['valid'] ) {
                $preview['preview_token'] = PreviewToken::make( $argsHash, [ $id => hash( 'sha256', $stored ) ], time(), (int) get_current_user_id() );
            }

            return $preview + [ 'component' => $component, 'used_on' => $this->usage->of( $id ), 'note' => self::DRY_NOTE ] + $extra;
        }

        if ( null === $token || '' === $token ) {
            throw new \InvalidArgumentException( 'Saving a component needs a preview_token. Call again with dry_run=true, show the user where the component appears, then repeat the call with the token it returns.' );
        }
        $items = PreviewToken::open( $token, $argsHash, time(), (int) get_current_user_id() );
        if ( null === $items || ! isset( $items[ $id ] ) ) {
            throw new \InvalidArgumentException( 'This preview_token is not for this change, was used already or has expired. Run the preview (dry_run=true) again.' );
        }
        if ( $items[ $id ] !== hash( 'sha256', $stored ) ) {
            throw new \InvalidArgumentException( 'The component changed since the preview, so nothing was saved. Read it again and run a new preview.' );
        }
        if ( [] !== $broken ) {
            throw new \InvalidArgumentException( 'The component was not saved. ' . implode( ' ', $broken ) );
        }
        $verdict = LayoutGate::check( ComponentShape::forGate( $new ), ComponentShape::forGate( $stored ) );
        if ( ! $verdict->isValid() ) {
            throw new \InvalidArgumentException( self::refusal( $verdict->violations() ) );
        }
        if ( SuggestionGate::active() ) {
            throw new \InvalidArgumentException( 'Suggestion mode is on, and a component cannot be held for approval, so nothing was saved. Ask the site owner to turn Suggestion mode off (JHMG AI Editor, Settings) for this change, or make it in the Divi builder.' );
        }

        PreviewToken::spend( $token );
        $result = HistoryService::write( $id, $new, $tool );
        if ( empty( $result['ok'] ) ) {
            throw new \RuntimeException( (string) ( $result['message'] ?? 'The component could not be saved.' ) );
        }
        LayoutCaches::clear();

        // Hash what is stored now, not what was sent: WordPress may normalise content on save.
        $now      = get_post( $id );
        $snapshot = is_array( $result['snapshot'] ?? null ) ? $result['snapshot'] : [];
        $batch    = $this->log->record(
            $tool,
            "Component \"{$title}\" (#{$id}) edited",
            [ ComponentContentKind::itemFor( $id, $title, $now ? (string) $now->post_content : $new, $snapshot ) ]
        );

        return BatchLog::attach(
            StyleReferences::attach(
                [ 'changed' => true, 'dry_run' => false, 'component' => $component, 'used_on' => $this->usage->of( $id ), 'snapshot' => $snapshot, 'note' => self::NOTE ] + $extra,
                $new,
                $stored
            ),
            $batch
        );
    }

    private static function cycles( int $id, string $content ): bool
    {
        $divi = 'ET\\Builder\\Packages\\GlobalLayout\\GlobalLayout';

        return is_callable( [ $divi, 'has_component_reference_cycle' ] ) && (bool) \call_user_func( [ $divi, 'has_component_reference_cycle' ], $id, $content );
    }

    /** @param list<\Divi5Validator\Violation> $violations */
    private static function refusal( array $violations ): string
    {
        $lines = [];
        foreach ( array_slice( $violations, 0, 10 ) as $v ) {
            $a       = $v->toArray();
            $lines[] = $a['code'] . ' at ' . $a['path'] . ': ' . $a['message'];
        }
        $more = count( $violations ) > 10 ? ' (and ' . ( count( $violations ) - 10 ) . ' more)' : '';

        return 'The component was not saved: it failed the checks. ' . implode( '; ', $lines ) . $more;
    }
}
