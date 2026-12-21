<?php

declare(strict_types=1);

namespace AiEditorDivi5\Pro\Tools;

use AiEditorDivi5\Pro\Args;
use AiEditorDivi5\Pro\Batch\BatchLog;
use AiEditorDivi5\Pro\Canon;
use AiEditorDivi5\Pro\Kinds\PostCreatedKind;
use AiEditorDivi5\Pro\Posts\BodyConverter;
use AiEditorDivi5\Pro\Posts\BodyMarker;
use AiEditorDivi5\Pro\Posts\BodySplice;
use AiEditorDivi5\Pro\Posts\LayoutSource;
use AiEditorDivi5\Pro\Posts\PostReport;
use AiEditorDivi5\Pro\Posts\PostSupport;
use AiEditorDivi5\Pro\Posts\PostTarget;
use AiEditorDivi5\Pro\ProTool;
use AiEditorDivi5\Pro\Site\PreviewToken;
use AiEditorDivi5\WP\LayoutGate;
use AiEditorDivi5\WP\PageTitle;
use AiEditorDivi5\WP\StyleReferences;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Starts a blog Post from a Divi Library layout (spec 2026-12-19-pro-create-post-design.md): the client's HTML goes into the
 * layer whose name starts with BODY, everything else in the layout (the title module, the author box, the disclaimers) stays
 * byte for byte, and the result is saved as ONE draft Post. A dry run shows what would be made and returns a single-use token;
 * a real run needs that token, checks the layout is still the one previewed, saves the draft and records one undoable batch.
 * The words of the body are proven to survive (`words_kept`) and the layout outside the body to be untouched
 * (`outside_unchanged`) before anything is saved; a layout that fails the checks makes nothing.
 */
final class CreatePost implements ProTool
{
    public const NAME = 'create_post';

    private const DEFAULT_LIMIT = 20;
    private const MAX_LIMIT     = 50;

    /** What a person may pass, per action. */
    private const KEYS = [
        'layouts' => [ 'action', 'limit' ],
        'create'  => [ 'action', 'layout_id', 'title', 'body', 'slug', 'dry_run', 'token', 'require_images' ],
    ];

    private \Closure $clock;
    private \Closure $isSiteImage;
    private ?\Closure $classExists;

    /**
     * @param (\Closure():int)|null          $clock       fn(): unix time
     * @param (\Closure(string):bool)|null   $isSiteImage whether an address is an image of this site's Media Library
     * @param (\Closure(string):bool)|null   $classExists seam for the free-plugin guard
     */
    public function __construct( private BatchLog $log, ?\Closure $clock = null, ?\Closure $isSiteImage = null, ?\Closure $classExists = null )
    {
        $this->clock       = $clock ?? static fn (): int => time();
        $this->isSiteImage = $isSiteImage ?? static fn ( string $url ): bool => function_exists( 'attachment_url_to_postid' ) && (int) attachment_url_to_postid( $url ) > 0;
        $this->classExists = $classExists;
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function capability(): string
    {
        return 'edit_posts';
    }

    public function definition(): array
    {
        return [
            'name'        => self::NAME,
            'description' => 'Create a draft blog Post from a Divi Library layout: your HTML goes into the layer named BODY, the rest of the layout stays untouched. action "layouts" lists the layouts. Always dry_run=true first, then repeat with the token. Undoable.',
            'inputSchema' => [
                'type'       => 'object',
                'properties' => [
                    'action'         => [ 'type' => 'string', 'enum' => [ 'layouts', 'create' ], 'description' => '"layouts" lists the Library layouts you can start from; "create" (default) makes the draft Post' ],
                    'limit'          => [ 'type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_LIMIT, 'description' => 'For "layouts": how many to list (default ' . self::DEFAULT_LIMIT . ')' ],
                    'layout_id'      => [ 'type' => 'integer', 'minimum' => 1, 'description' => 'The Divi Library layout to start from (from "layouts"). It needs one layer whose name starts with BODY' ],
                    'title'          => [ 'type' => 'string', 'description' => 'The Post title (plain text, one line, at most 200 characters)' ],
                    'body'           => [ 'type' => 'string', 'description' => 'The article as HTML (headings, paragraphs, lists, links, bold, italic; images that are in the Media Library)' ],
                    'slug'           => [ 'type' => 'string', 'description' => 'Optional URL slug; made from the title when left out' ],
                    'dry_run'        => [ 'type' => 'boolean', 'description' => 'Preview only: nothing is created; returns the report and the token a real run needs' ],
                    'token'          => [ 'type' => 'string', 'description' => 'The token from your dry run of the same arguments; it works once, within 30 minutes' ],
                    'require_images' => [ 'type' => 'boolean', 'description' => 'Refuse instead of using a placeholder when an image of the body cannot be placed' ],
                ],
            ],
        ];
    }

    public function run( array $arguments ): array
    {
        $why = PostSupport::unsupported( self::NAME, $this->classExists );
        if ( null !== $why ) {
            throw new \InvalidArgumentException( $why );
        }
        $action = Args::string( $arguments, 'action', false, 20 ) ?? 'create';
        if ( ! isset( self::KEYS[ $action ] ) ) {
            throw new \InvalidArgumentException( '"action" must be "layouts" or "create".' );
        }
        foreach ( array_keys( $arguments ) as $key ) {
            if ( ! in_array( (string) $key, self::KEYS[ $action ], true ) ) {
                throw new \InvalidArgumentException( 'The argument "' . $key . '" is not used by the action "' . $action . '".' );
            }
        }
        if ( ! PostTarget::canCreate() || ! LayoutSource::allowed() ) {
            throw new \InvalidArgumentException( 'create_post needs permission to write posts and to use the Divi Library. Your account has not.' );
        }

        return 'layouts' === $action ? $this->layouts( $arguments ) : $this->create( $arguments );
    }

    /** @param array<string,mixed> $a @return array<string,mixed> */
    private function layouts( array $a ): array
    {
        $limit = Args::int( $a, 'limit', false ) ?? self::DEFAULT_LIMIT;
        if ( $limit > self::MAX_LIMIT ) {
            throw new \InvalidArgumentException( '"limit" must be at most ' . self::MAX_LIMIT . '.' );
        }

        return [
            'layouts' => LayoutSource::listing( $limit ),
            'note'    => 'A layout can be used when its marker is "text" or "container": one layer whose name starts with BODY. Rename the layer in Divi once if it says "none".',
        ];
    }

    /** @param array<string,mixed> $a @return array<string,mixed> */
    private function create( array $a ): array
    {
        $layoutId = (int) Args::int( $a, 'layout_id' );
        $title    = PageTitle::parse( $a, 'title' );
        if ( true !== $title['ok'] ) {
            throw new \InvalidArgumentException( (string) $title['error'] );
        }
        if ( ! $title['present'] ) {
            throw new \InvalidArgumentException( '"title" is required.' );
        }
        $title = (string) $title['title'];
        $body  = (string) Args::string( $a, 'body', true, 2000000 );
        $slug  = sanitize_title( Args::string( $a, 'slug', false, 200 ) ?? $title );
        if ( '' === $slug ) {
            throw new \InvalidArgumentException( '"slug" must contain letters or digits.' );
        }
        if ( strlen( $slug ) > 200 ) {
            throw new \InvalidArgumentException( '"slug" is too long: at most 200 characters once cleaned.' );
        }
        $dry     = Args::bool( $a, 'dry_run' );
        $require = Args::bool( $a, 'require_images' );
        $token   = Args::string( $a, 'token', false, 8000 );
        $userId  = (int) get_current_user_id();
        $now     = ( $this->clock )();

        $argsHash = Canon::hash( [ 'tool' => self::NAME, 'layout_id' => $layoutId, 'title' => $title, 'body' => Canon::hash( $body ), 'slug' => $slug, 'require_images' => $require ] );

        $layout = LayoutSource::read( $layoutId );
        if ( true !== $layout['ok'] ) {
            throw new \InvalidArgumentException( self::layoutRefusal( (string) $layout['error'] ) );
        }

        if ( ! $dry ) {
            $map = null === $token ? null : PreviewToken::open( $token, $argsHash, $now, $userId );
            if ( null === $map ) {
                throw new \InvalidArgumentException( 'A real run needs the token from a dry run of the same arguments, made by you in the last 30 minutes and not used before. Call again with dry_run=true.' );
            }
            if ( ( $map[ $layoutId ] ?? null ) !== $layout['hash'] ) {
                throw new \InvalidArgumentException( 'The layout changed since your dry run. Call again with dry_run=true.' );
            }
        }

        $plan = $this->plan( $layout, $title, $body, $slug, $require );

        if ( $dry ) {
            return [
                'dry_run' => true,
                'post'    => [ 'title' => $title, 'slug' => $slug ],
                'report'  => $plan['report'],
                'token'   => PreviewToken::make( $argsHash, [ $layoutId => $layout['hash'] ], $now, $userId ),
            ];
        }

        PreviewToken::spend( (string) $token );

        return $this->save( $plan, $title, $slug, $layoutId );
    }

    /**
     * Everything that can be checked before a post exists.
     *
     * @param array{post:?object,content:string,hash:string} $layout
     * @return array{content:string, report:array<string,mixed>}
     */
    private function plan( array $layout, string $title, string $body, string $slug, bool $require ): array
    {
        $found = BodyMarker::find( $layout['content'] );
        if ( true !== $found['ok'] || null === $found['marker'] ) {
            throw new \InvalidArgumentException( self::markerRefusal( (string) $found['error'], $found['candidates'] ) );
        }
        $marker = $found['marker'];

        if ( 'text' === $marker['kind'] ) {
            $conv   = BodyConverter::forText( $body );
            $piece  = $conv['html'] ?? '';
            $module = false;
        } else {
            $conv   = BodyConverter::forContainer( $body, $this->isSiteImage );
            $piece  = $conv['modules'] ?? '';
            $module = true;
        }
        if ( true !== $conv['ok'] ) {
            throw new \InvalidArgumentException( (string) $conv['error'] . ': ' . (string) $conv['message'] );
        }
        if ( true !== $conv['words_kept'] ) {
            throw new \InvalidArgumentException( 'WORDS_NOT_KEPT: the words of the body could not be proven to survive the conversion, so nothing was created. Simplify the HTML and try again.' );
        }

        $spliced = BodySplice::apply( $layout['content'], $marker, $piece );
        if ( true !== $spliced['outside_unchanged'] ) {
            throw new \InvalidArgumentException( 'LAYOUT_CHANGED_OUTSIDE_BODY: the layout outside the BODY layer could not be kept byte for byte, so nothing was created.' );
        }
        $content = $spliced['content'];

        $verdict = LayoutGate::check( $content );
        if ( ! $verdict->isValid() ) {
            throw new \InvalidArgumentException( self::gateRefusal( $verdict->violations() ) );
        }

        $unplaced = [];
        foreach ( $conv['images'] as $img ) {
            if ( true !== $img['placed'] ) {
                $unplaced[] = [ 'what' => $img['src'], 'reason' => (string) $img['reason'] ];
            }
        }
        if ( $require && [] !== $unplaced ) {
            throw new \InvalidArgumentException( 'require_images: ' . count( $unplaced ) . ' image(s) of the body cannot be placed (' . $unplaced[0]['reason'] . '), so nothing was created. Upload them to the Media Library, or leave out require_images.' );
        }

        $taken = PostTarget::slugTaken( $slug );
        if ( null !== $taken ) {
            throw new \InvalidArgumentException( 'The slug "' . $slug . '" is already used by ' . ( current_user_can( 'edit_post', $taken ) ? 'post #' . $taken : 'another post' ) . '. Choose a different slug.' );
        }

        $advisories = StyleReferences::attach( [], $content )['advisories'] ?? [];
        $titleModules = (int) preg_match_all( '/<!--\s+wp:divi\/post-title[\s}\/]/', $layout['content'] );
        $notes        = $conv['notes'];
        if ( $titleModules > 0 ) {
            $notes[] = 'The layout has a Post Title module. If your Theme Builder post template also shows the title, the title will appear twice on the page.';
        }

        return [
            'content' => $content,
            'report'  => [
                'placed'            => PostReport::placed( $piece, $module, $conv['images'] ),
                'unplaced'          => $unplaced,
                'words_kept'        => true,
                'outside_unchanged' => true,
                'layout_static_text' => PostReport::staticText( $layout['content'], $marker ),
                'gate'              => [ 'valid' => true ],
                'advisories'        => $advisories,
                'layout_title_modules' => $titleModules,
                'notes'             => $notes,
            ],
        ];
    }

    /**
     * @param array{content:string, report:array<string,mixed>} $plan
     * @return array<string,mixed>
     */
    private function save( array $plan, string $title, string $slug, int $layoutId ): array
    {
        $id = wp_insert_post( wp_slash( [
            'post_type'    => PostTarget::TYPE,
            'post_title'   => $title,
            'post_content' => $plan['content'],
            'post_status'  => 'draft',
            'post_name'    => $slug,
            'meta_input'   => [ '_et_pb_use_divi_5' => 'on', '_et_pb_use_builder' => 'on' ],
        ] ), true );
        if ( is_wp_error( $id ) ) {
            throw new \InvalidArgumentException( 'WordPress could not create the post. Nothing was changed; try again.' );
        }
        $post = get_post( (int) $id );
        if ( ! $post || PostTarget::TYPE !== $post->post_type ) {
            wp_delete_post( (int) $id, true );
            throw new \InvalidArgumentException( 'WordPress could not create the post. Nothing was changed; try again.' );
        }
        if ( (string) $post->post_content !== $plan['content'] ) {
            wp_delete_post( (int) $id, true );
            throw new \InvalidArgumentException( 'WordPress changed the layout while saving it (for example by filtering its HTML), so the post was removed again and nothing was created.' );
        }

        $batch = $this->log->record( self::NAME, 'Created post "' . $title . '"', [ PostCreatedKind::itemFor( $post, [ 'layout_id' => $layoutId ] ) ] );
        if ( null === $batch ) {
            wp_delete_post( (int) $id, true );
            throw new \InvalidArgumentException( 'The post could not be recorded as an undoable change, so it was removed again. Try again.' );
        }

        return BatchLog::attach( [
            'created' => true,
            'post'    => [
                'id'        => (int) $id,
                'title'     => (string) $post->post_title,
                'slug'      => (string) $post->post_name,
                'status'    => 'draft',
                'link'      => get_permalink( (int) $id ),
                'edit_link' => get_edit_post_link( (int) $id, 'raw' ),
            ],
            'report'  => $plan['report'],
        ], $batch );
    }

    private static function layoutRefusal( string $code ): string
    {
        return match ( $code ) {
            LayoutSource::NOT_DIVI_5       => 'NOT_DIVI_5: that Library layout is in the Divi 4 format (shortcodes). Save it again in Divi 5, or pick another layout.',
            LayoutSource::GLOBAL_COMPONENT => 'GLOBAL_COMPONENT: that Library item is a global Component, not a page layout. Pick a layout.',
            default                        => 'NOT_FOUND: no published Divi Library layout with that id is available to you. Call create_post with action "layouts" to list them.',
        };
    }

    /** @param list<array{block:string,label:string,path:string}> $candidates */
    private static function markerRefusal( string $code, array $candidates ): string
    {
        $named = [];
        foreach ( array_slice( $candidates, 0, 12 ) as $c ) {
            $named[] = '"' . $c['label'] . '" (' . $c['block'] . ')';
        }
        $list = [] === $named ? '' : ' Layers that could hold it: ' . implode( ', ', $named ) . '.';

        return match ( $code ) {
            BodyMarker::NO_MARKER          => 'NO_MARKER: the layout has no layer whose name starts with BODY. In the Divi builder, rename the text module (or the group) that should hold the article to "BODY ..." and save the layout.' . $list,
            BodyMarker::MANY_MARKERS       => 'MANY_MARKERS: more than one layer name starts with BODY, so the article has no single place. Rename all but one.' . $list,
            BodyMarker::MARKER_WRONG_BLOCK => 'MARKER_WRONG_BLOCK: the BODY layer must be a Text module, a Group or a Column.' . $list,
            BodyMarker::MARKER_LOCKED      => 'MARKER_LOCKED: the BODY layer is inside or holds a layer named LOCK, which this tool never changes. Rename that layer in Divi first.',
            default                        => 'UNREADABLE_LAYOUT: the layout could not be read as Divi 5 blocks.',
        };
    }

    /** @param list<\Divi5Validator\Violation> $violations */
    private static function gateRefusal( array $violations ): string
    {
        $lines = [];
        foreach ( array_slice( $violations, 0, 10 ) as $v ) {
            $a       = $v->toArray();
            $lines[] = $a['code'] . ' at ' . $a['path'] . ': ' . $a['message'];
        }
        $more = count( $violations ) > 10 ? ' (and ' . ( count( $violations ) - 10 ) . ' more)' : '';

        return 'The post was not created: the result failed the checks. ' . implode( '; ', $lines ) . $more;
    }
}
