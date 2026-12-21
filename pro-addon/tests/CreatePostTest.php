<?php

declare(strict_types=1);

namespace AiEditorDivi5\Pro\Tests;

use AiEditorDivi5\Pro\Batch\BatchLog;
use AiEditorDivi5\Pro\Batch\BatchUndo;
use AiEditorDivi5\Pro\Batch\Batches;
use AiEditorDivi5\Pro\Rest\ProOpenApi;
use AiEditorDivi5\Pro\Rest\ProRest;
use AiEditorDivi5\Pro\ToolRegistry;
use AiEditorDivi5\WP\SuggestionMode;
use AiEditorDivi5\Pro\Tools;
use AiEditorDivi5\Pro\Tools\CreatePost;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../wp-plugin/src/autoload.php';
require_once __DIR__ . '/../src/autoload.php';
require_once __DIR__ . '/../../tests/WpInsertPostShims.php';
require_once __DIR__ . '/InMemoryBatchRepository.php';
require_once __DIR__ . '/WpSiteShims.php';
require_once __DIR__ . '/WpBuildShims.php';
require_once __DIR__ . '/DiviComponentShims.php';
require_once __DIR__ . '/DiviThemeBuilderShims.php';
require_once __DIR__ . '/../../tests/WpPreviewShims.php';
require_once __DIR__ . '/WpRestRouteShims.php';

/** create_post: the Library layouts, a dry run, and one draft Post with the client's words in the BODY layer. */
class CreatePostTest extends TestCase
{
    private const LAYOUT = 31;
    private const BODY   = '<h2>Roth or traditional?</h2><p>Some <strong>words</strong> and a <a href="https://example.com/x">link</a>.</p><ul><li>One</li><li>Two</li></ul>';

    private InMemoryBatchRepository $repo;
    private BatchLog $log;
    private CreatePost $tool;
    private int $now = 1_800_000_000;

    private static function fixture( bool $container = false ): string
    {
        return (string) file_get_contents( __DIR__ . '/fixtures/' . ( $container ? 'create-post-layout-container.txt' : 'create-post-layout.txt' ) );
    }

    private function item( int $id, string $content, string $type = 'et_pb_layout', string $status = 'publish' ): void
    {
        $p               = new \WP_Post();
        $p->ID           = $id;
        $p->post_type    = $type;
        $p->post_status  = $status;
        $p->post_title   = 'Blog layout ' . $id;
        $p->post_content = $content;
        $GLOBALS['__wp_posts'][ $id ] = $p;
    }

    protected function setUp(): void
    {
        $this->repo = new InMemoryBatchRepository();
        $this->log  = new BatchLog( $this->repo );
        $this->now  = 1_800_000_000;
        $this->tool = new CreatePost( $this->log, fn (): int => $this->now, static fn ( string $url ): bool => str_contains( $url, '/wp-content/uploads/' ) );
        $GLOBALS['__wp_posts']        = [];
        $GLOBALS['__wp_postmeta']     = [];
        $GLOBALS['__wp_options']      = [];
        $GLOBALS['__wp_transients']   = [];
        $GLOBALS['__wp_insert_fail']  = false;
        $GLOBALS['__wp_inserts']      = [];
        $GLOBALS['__divi_components'] = [];
        $GLOBALS['__wp_current_user_id'] = 7;
        $GLOBALS['__wp_caps']         = [ 'edit_posts' => true, 'read_post' => true, 'edit_post' => true, 'delete_post' => true ];
        unset( $GLOBALS['__divi_role_allowed'] );
        $this->item( self::LAYOUT, self::fixture() );
    }

    protected function tearDown(): void
    {
        unset( $GLOBALS['__wp_caps'], $GLOBALS['__wp_current_user_id'], $GLOBALS['__divi_role_allowed'], $GLOBALS['__wp_trash_fail'] );
        $GLOBALS['__wp_insert_fail'] = false;
    }

    /** @param array<string,mixed> $extra @return array<string,mixed> */
    private function args( array $extra = [] ): array
    {
        return $extra + [ 'action' => 'create', 'layout_id' => self::LAYOUT, 'title' => 'Roth or traditional 401(k)', 'body' => self::BODY ];
    }

    /** Dry run, then the real run with its token. @param array<string,mixed> $extra @return array<string,mixed> */
    private function create( array $extra = [] ): array
    {
        $dry = $this->tool->run( $this->args( [ 'dry_run' => true ] + $extra ) );
        $this->assertTrue( $dry['dry_run'] );

        return $this->tool->run( $this->args( [ 'token' => $dry['token'] ] + $extra ) );
    }

    private function refusedWith( callable $call, string $message ): void
    {
        $posts = $GLOBALS['__wp_posts'];
        $rows  = $this->repo->rows;
        try {
            $call();
            $this->fail( 'expected InvalidArgumentException containing: ' . $message );
        } catch ( \InvalidArgumentException $e ) {
            $this->assertStringContainsString( $message, $e->getMessage() );
        }
        $this->assertEquals( $posts, $GLOBALS['__wp_posts'], 'a refused call creates and changes nothing' );
        $this->assertSame( $rows, $this->repo->rows, 'and records nothing' );
    }

    private function createdPost(): object
    {
        $ids = $GLOBALS['__wp_inserts'];
        $this->assertCount( 1, $ids, 'exactly one post was inserted' );

        return $GLOBALS['__wp_posts'][ $ids[0] ];
    }

    public function testItIsAProToolForPeopleWhoWritePosts(): void
    {
        $d = $this->tool->definition();
        $this->assertSame( 'create_post', $d['name'] );
        $this->assertSame( 'edit_posts', $this->tool->capability() );
        $this->assertLessThanOrEqual( 400, strlen( $d['description'] ) );
        $this->assertSame( [ 'layouts', 'create' ], $d['inputSchema']['properties']['action']['enum'] );
        foreach ( [ 'limit', 'layout_id', 'title', 'body', 'slug', 'dry_run', 'token', 'require_images' ] as $p ) {
            $this->assertArrayHasKey( $p, $d['inputSchema']['properties'], $p );
        }
        $this->assertContains( 'create_post', array_map( static fn ( $t ) => $t->name(), Tools::all() ) );
        $this->assertContains( 'create_post', ProOpenApi::MCP_REST_ONLY );
    }

    public function testTheLayoutsActionListsItemsWithoutContent(): void
    {
        $r = $this->tool->run( [ 'action' => 'layouts' ] );
        $this->assertSame( [ [ 'id' => self::LAYOUT, 'title' => 'Blog layout 31', 'divi5' => true, 'marker' => 'text', 'component' => false ] ], $r['layouts'] );
        $this->assertStringNotContainsString( 'Disclaimer', (string) json_encode( $r ) );
    }

    public function testADryRunReturnsTheReportAndATokenAndCreatesNothing(): void
    {
        $r = $this->tool->run( $this->args( [ 'dry_run' => true ] ) );
        $this->assertTrue( $r['dry_run'] );
        $this->assertSame( [ 'Roth or traditional 401(k)', 'roth-or-traditional-401-k' ], [ $r['post']['title'], $r['post']['slug'] ] );
        $this->assertNotSame( '', $r['token'] );
        $rep = $r['report'];
        $this->assertSame( [ 'headings' => 1, 'paragraphs' => 1, 'list_items' => 2, 'images' => 0 ], $rep['placed'] );
        $this->assertTrue( $rep['words_kept'] );
        $this->assertTrue( $rep['outside_unchanged'] );
        $this->assertSame( [ 'valid' => true ], $rep['gate'] );
        $this->assertSame( [], $rep['unplaced'] );
        $this->assertSame( [], $GLOBALS['__wp_inserts'], 'a dry run inserts nothing' );
        $this->assertSame( [], $this->repo->rows, 'and records nothing' );
    }

    public function testACreateNeedsTheToken(): void
    {
        $this->refusedWith( fn () => $this->tool->run( $this->args() ), 'needs the token from a dry run' );
        $this->refusedWith( fn () => $this->tool->run( $this->args( [ 'token' => 'nonsense' ] ) ), 'needs the token from a dry run' );
    }

    public function testATokenWorksOnceOnly(): void
    {
        $dry = $this->tool->run( $this->args( [ 'dry_run' => true ] ) );
        $this->tool->run( $this->args( [ 'token' => $dry['token'] ] ) );
        $this->refusedWith( fn () => $this->tool->run( $this->args( [ 'token' => $dry['token'], 'slug' => 'second' ] ) ), 'needs the token from a dry run' );
        $before = $GLOBALS['__wp_posts'];
        try {
            $this->tool->run( $this->args( [ 'token' => $dry['token'] ] ) );
            $this->fail( 'a spent token must be refused' );
        } catch ( \InvalidArgumentException $e ) {
            $this->assertStringContainsString( 'needs the token from a dry run', $e->getMessage() );
        }
        $this->assertCount( count( $before ), $GLOBALS['__wp_posts'] );
    }

    public function testATokenFromAnotherUserIsRefused(): void
    {
        $dry = $this->tool->run( $this->args( [ 'dry_run' => true ] ) );
        $GLOBALS['__wp_current_user_id'] = 8;
        $this->refusedWith( fn () => $this->tool->run( $this->args( [ 'token' => $dry['token'] ] ) ), 'needs the token from a dry run' );
    }

    public function testAnExpiredTokenIsRefused(): void
    {
        $dry      = $this->tool->run( $this->args( [ 'dry_run' => true ] ) );
        $this->now += 1801;
        $this->refusedWith( fn () => $this->tool->run( $this->args( [ 'token' => $dry['token'] ] ) ), 'needs the token from a dry run' );
    }

    public function testAChangedLayoutSinceTheDryRunIsRefused(): void
    {
        $dry = $this->tool->run( $this->args( [ 'dry_run' => true ] ) );
        $this->item( self::LAYOUT, self::fixture() . '<!-- wp:divi/text {"content":{"innerContent":{"desktop":{"value":"<p>Added later</p>"}}}} /-->' );
        $this->refusedWith( fn () => $this->tool->run( $this->args( [ 'token' => $dry['token'] ] ) ), 'layout changed since your dry run' );
    }

    public function testAChangedBodyTitleOrSlugNeedsANewDryRun(): void
    {
        $dry = $this->tool->run( $this->args( [ 'dry_run' => true ] ) );
        foreach ( [ [ 'body' => '<p>Other words.</p>' ], [ 'title' => 'Another title' ], [ 'slug' => 'another-slug' ], [ 'require_images' => true ] ] as $change ) {
            $this->refusedWith( fn () => $this->tool->run( $this->args( [ 'token' => $dry['token'] ] + $change ) ), 'needs the token from a dry run' );
        }
        $this->assertSame( [], $GLOBALS['__wp_inserts'] );
    }

    public function testItCreatesOneDraftPostWithTheBuilderFlags(): void
    {
        $r = $this->create();
        $this->assertTrue( $r['created'] );
        $post = $this->createdPost();
        $this->assertSame( [ 'post', 'draft', 'roth-or-traditional-401-k', 'Roth or traditional 401(k)' ], [ $post->post_type, $post->post_status, $post->post_name, $post->post_title ] );
        $this->assertSame( [ '_et_pb_use_divi_5' => 'on', '_et_pb_use_builder' => 'on' ], $GLOBALS['__wp_postmeta'][ $post->ID ] );
        $this->assertSame( [ $post->ID, 'draft', 'post' ], [ $r['post']['id'], $r['post']['status'], get_post( $post->ID )->post_type ] );
        $this->assertStringContainsString( 'Roth or traditional?', $post->post_content );
        $this->assertStringNotContainsString( 'Body placeholder', $post->post_content );
        $this->assertTrue( $r['batch']['undoable'] );
        $this->assertCount( 1, $this->repo->rows );
        $item = $this->repo->rows[1]['items'][0];
        $this->assertSame( [ 'post_created', (string) $post->ID, 'Created post "Roth or traditional 401(k)" (#' . $post->ID . ')' ], [ $item['kind'], $item['ref'], $item['label'] ] );
    }

    public function testTheFixedPartsAreByteIdentical(): void
    {
        $r    = $this->create();
        $post = $this->createdPost();
        $this->assertTrue( $r['report']['outside_unchanged'] );
        foreach ( [ 'Author box fixed text', 'Disclaimer one.', 'Disclaimer four.', 'wp:divi/post-title {"builderVersion":"5.15.1"} /' ] as $fixed ) {
            $this->assertStringContainsString( $fixed, $post->post_content );
        }
        $layout = self::fixture();
        $cut    = strpos( $layout, '<!-- wp:divi/text {"module":{"meta":{"adminLabel":{"desktop":{"value":"BODY client text"' );
        $this->assertSame( substr( $layout, 0, $cut ), substr( $post->post_content, 0, $cut ), 'everything before the BODY layer is the layout\'s own bytes' );
    }

    public function testAHostileBodyStaysLiteral(): void
    {
        $body = '<p>Pay $variable(abc)$ and {{aied:color:accent}} and [et_pb_section] and <!-- wp:divi/section --> &amp; "quotes" <</p><script>alert(1)</script>';
        $this->create( [ 'body' => $body ] );
        $post = $this->createdPost();
        $this->assertStringNotContainsString( '<script', $post->post_content );
        $this->assertStringNotContainsString( '{{aied', $post->post_content );
        $this->assertStringNotContainsString( '[et_pb_section]', $post->post_content, 'a shortcode in the article is never run by WordPress' );
        $this->assertSame( 3, preg_match_all( '/<!-- wp:divi\/section /', $post->post_content ), 'the layout has three sections; a body that looks like a block adds none' );
        $this->assertStringContainsString( 'Pay \\u0026#36;variable(abc)\\u0026#36; and \\u0026#123;\\u0026#123;aied:color:accent}}', $post->post_content, 'the words are all there, as characters nothing can read as machinery' );
    }

    public function testTwoMarkersAreRefusedBeforeAnythingIsCreated(): void
    {
        $two = (string) preg_replace( '/"adminLabel":\{"desktop":\{"value":"Author box[^"]*"\}\}/', '', self::fixture() );
        $two = (string) preg_replace( '/<!-- wp:divi\/text \{"content":\{"innerContent":\{"desktop":\{"value":"\\\\u003cp\\\\u003eAuthor box fixed text/', '<!-- wp:divi/text {"module":{"meta":{"adminLabel":{"desktop":{"value":"BODY second"}}}},"content":{"innerContent":{"desktop":{"value":"<p>Author box fixed text', $two, 1 );
        $this->assertNotSame( self::fixture(), $two );
        $this->item( 32, $two );
        $this->refusedWith( fn () => $this->tool->run( $this->args( [ 'layout_id' => 32, 'dry_run' => true ] ) ), 'MANY_MARKERS' );
    }

    public function testNoMarkerAnswersWithCandidates(): void
    {
        $this->item( 33, str_replace( 'BODY client text', 'Main words', self::fixture() ) );
        $this->refusedWith( fn () => $this->tool->run( $this->args( [ 'layout_id' => 33, 'dry_run' => true ] ) ), 'NO_MARKER' );
        try {
            $this->tool->run( $this->args( [ 'layout_id' => 33, 'dry_run' => true ] ) );
        } catch ( \InvalidArgumentException $e ) {
            $this->assertStringContainsString( 'Main words', $e->getMessage(), 'the candidates are named so the layer can be renamed' );
            $this->assertStringContainsString( 'BODY', $e->getMessage() );
        }
    }

    public function testBodyguardIsNotAMarker(): void
    {
        $this->item( 34, str_replace( 'BODY client text', 'Bodyguard text', self::fixture() ) );
        $this->refusedWith( fn () => $this->tool->run( $this->args( [ 'layout_id' => 34, 'dry_run' => true ] ) ), 'NO_MARKER' );
    }

    public function testALockedAncestorIsRefused(): void
    {
        $locked = str_replace( '<!-- wp:divi/column {"module":{"advanced":{"type":{"desktop":{"value":"4_4"}}}},"builderVersion":"5.15.1"} --><!-- wp:divi/text {"module":{"meta":{"adminLabel":{"desktop":{"value":"BODY', '<!-- wp:divi/column {"module":{"meta":{"adminLabel":{"desktop":{"value":"LOCK column"}}},"advanced":{"type":{"desktop":{"value":"4_4"}}}},"builderVersion":"5.15.1"} --><!-- wp:divi/text {"module":{"meta":{"adminLabel":{"desktop":{"value":"BODY', self::fixture() );
        $this->assertNotSame( self::fixture(), $locked );
        $this->item( 35, $locked );
        $this->refusedWith( fn () => $this->tool->run( $this->args( [ 'layout_id' => 35, 'dry_run' => true ] ) ), 'MARKER_LOCKED' );
    }

    public function testDivi4AndComponentAndMissingLayoutsAreRefused(): void
    {
        $this->item( 36, '[et_pb_section][/et_pb_section]' );
        $this->refusedWith( fn () => $this->tool->run( $this->args( [ 'layout_id' => 36, 'dry_run' => true ] ) ), 'NOT_DIVI_5' );
        $GLOBALS['__divi_components'] = [ self::LAYOUT ];
        $this->refusedWith( fn () => $this->tool->run( $this->args( [ 'dry_run' => true ] ) ), 'GLOBAL_COMPONENT' );
        $GLOBALS['__divi_components'] = [];
        $this->item( 37, self::fixture(), 'et_pb_layout', 'draft' );
        $missing = null;
        foreach ( [ 999, 37 ] as $id ) {
            try {
                $this->tool->run( $this->args( [ 'layout_id' => $id, 'dry_run' => true ] ) );
            } catch ( \InvalidArgumentException $e ) {
                $this->assertStringContainsString( 'NOT_FOUND', $e->getMessage() );
                $missing = $missing ?? $e->getMessage();
                $this->assertSame( $missing, $e->getMessage(), 'a draft and a missing id are answered alike' );
            }
        }
    }

    public function testEmptyAndOversizedBodiesAreRefused(): void
    {
        $this->refusedWith( fn () => $this->tool->run( $this->args( [ 'body' => '   ', 'dry_run' => true ] ) ), 'body' );
        $this->refusedWith( fn () => $this->tool->run( $this->args( [ 'body' => '<p> </p><div></div>', 'dry_run' => true ] ) ), 'EMPTY_BODY' );
        $this->refusedWith( fn () => $this->tool->run( $this->args( [ 'body' => '<p>' . str_repeat( 'a', 200001 ) . '</p>', 'dry_run' => true ] ) ), 'BODY_TOO_LARGE' );
    }

    public function testRequireImagesRefusesAPlaceholder(): void
    {
        $container = [ 'layout_id' => 40 ];
        $this->item( 40, self::fixture( true ) );
        $body = '<p>Words here.</p><img src="https://elsewhere.test/x.jpg" alt="x">';
        $r    = $this->tool->run( $this->args( $container + [ 'body' => $body, 'dry_run' => true ] ) );
        $this->assertCount( 1, $r['report']['unplaced'] );
        $this->assertSame( 'not_in_media_library', $r['report']['unplaced'][0]['reason'] );
        $this->refusedWith( fn () => $this->tool->run( $this->args( $container + [ 'body' => $body, 'dry_run' => true, 'require_images' => true ] ) ), 'require_images' );
    }

    public function testATextMarkerListsItsImagesAsUnplaced(): void
    {
        $r = $this->tool->run( $this->args( [ 'body' => '<p>Words.</p><img src="https://x.test/a.jpg" alt="a">', 'dry_run' => true ] ) );
        $this->assertSame( 'text_marker_holds_no_images', $r['report']['unplaced'][0]['reason'] );
    }

    public function testALeftoverStaticTitleIsListed(): void
    {
        $this->item( 41, str_replace( 'Author box fixed text', 'Title here', self::fixture() ) );
        $r = $this->tool->run( $this->args( [ 'layout_id' => 41, 'dry_run' => true ] ) );
        $this->assertSame( 2, $r['report']['layout_static_text']['count'], 'the changed title and the disclaimer module; the BODY layer is not counted' );
        $this->assertContains( 'Title here', $r['report']['layout_static_text']['examples'] );
        $this->assertLessThanOrEqual( 5, count( $r['report']['layout_static_text']['examples'] ) );
        $this->assertNotContains( 'Body placeholder', $r['report']['layout_static_text']['examples'], 'the BODY layer itself is not leftover text' );
    }

    public function testALayoutWithAPostTitleModuleIsNoted(): void
    {
        // Found on the live site: the Theme Builder post template drew the title AND the layout's own post-title module drew it again.
        $r = $this->tool->run( $this->args( [ 'dry_run' => true ] ) );
        $this->assertSame( 1, $r['report']['layout_title_modules'] );
        $this->assertNotEmpty( array_filter( $r['report']['notes'], static fn ( string $n ): bool => str_contains( $n, 'Post Title module' ) && str_contains( $n, 'twice' ) ) );
        $this->item( 42, str_replace( '<!-- wp:divi/post-title {"builderVersion":"5.15.1"} /-->', '', self::fixture() ) );
        $none = $this->tool->run( $this->args( [ 'layout_id' => 42, 'dry_run' => true ] ) );
        $this->assertSame( 0, $none['report']['layout_title_modules'] );
        $this->assertEmpty( array_filter( $none['report']['notes'], static fn ( string $n ): bool => str_contains( $n, 'Post Title module' ) ) );
    }

    public function testATakenSlugIsRefused(): void
    {
        $p              = new \WP_Post();
        $p->ID          = 80;
        $p->post_type   = 'post';
        $p->post_status = 'publish';
        $p->post_name   = 'taken';
        $GLOBALS['__wp_posts'][80] = $p;
        $this->refusedWith( fn () => $this->tool->run( $this->args( [ 'slug' => 'taken', 'dry_run' => true ] ) ), 'already used' );
        $p->post_type = 'page';
        $this->tool->run( $this->args( [ 'slug' => 'taken', 'dry_run' => true ] ) );
        $this->addToAssertionCount( 1 );
    }

    public function testUnknownKeysAndWrongTypesAreRefusedByName(): void
    {
        $this->refusedWith( fn () => $this->tool->run( $this->args( [ 'layoutid' => 1 ] ) ), '"layoutid"' );
        $this->refusedWith( fn () => $this->tool->run( $this->args( [ 'dry_run' => 'yes' ] ) ), '"dry_run" must be true or false' );
        $this->refusedWith( fn () => $this->tool->run( $this->args( [ 'require_images' => 1 ] ) ), '"require_images" must be true or false' );
        $this->refusedWith( fn () => $this->tool->run( $this->args( [ 'layout_id' => '31' ] ) ), '"layout_id" must be an integer' );
        $this->refusedWith( fn () => $this->tool->run( $this->args( [ 'title' => [ 'x' ] ] ) ), 'title' );
        $this->refusedWith( fn () => $this->tool->run( $this->args( [ 'body' => 5 ] ) ), '"body" must be a string' );
        $this->refusedWith( fn () => $this->tool->run( $this->args( [ 'action' => 'delete' ] ) ), '"action"' );
        $this->refusedWith( fn () => $this->tool->run( [ 'action' => 'layouts', 'title' => 'x' ] ), '"title"' );
        $this->refusedWith( fn () => $this->tool->run( $this->args( [ 'title' => '<b>x</b>' ] ) ), 'title' );
    }

    public function testAFailedInsertLeavesNothing(): void
    {
        $dry = $this->tool->run( $this->args( [ 'dry_run' => true ] ) );
        $GLOBALS['__wp_insert_fail'] = true;
        $this->refusedWith( fn () => $this->tool->run( $this->args( [ 'token' => $dry['token'] ] ) ), 'could not create the post' );
    }

    public function testAFailedBatchAppendDeletesThePost(): void
    {
        $this->repo->failInsert = true;
        $dry = $this->tool->run( $this->args( [ 'dry_run' => true ] ) );
        $this->refusedWith( fn () => $this->tool->run( $this->args( [ 'token' => $dry['token'] ] ) ), 'could not be recorded' );
        $this->assertSame( [ self::LAYOUT ], array_keys( $GLOBALS['__wp_posts'] ), 'the post that was inserted is gone again' );
    }

    public function testUndoBatchTrashesTheDraft(): void
    {
        $r    = $this->create();
        $id   = $r['post']['id'];
        $undo = new BatchUndo( Batches::kinds(), $this->log );
        $out  = $undo->undo( (int) $r['batch']['id'], false );
        $this->assertSame( 'trash', $GLOBALS['__wp_posts'][ $id ]->post_status );
        $this->assertSame( 'post', $GLOBALS['__wp_posts'][ $id ]->post_type );
        $this->assertNotEmpty( $out );
    }

    public function testAUserWithoutEditPostsIsRefused(): void
    {
        $GLOBALS['__wp_caps']['edit_posts'] = false;
        $this->refusedWith( fn () => $this->tool->run( $this->args( [ 'dry_run' => true ] ) ), 'permission' );
        $this->refusedWith( fn () => $this->tool->run( [ 'action' => 'layouts' ] ), 'permission' );
    }

    public function testADisabledLibraryIsRefusedLikeAMissingLayout(): void
    {
        $GLOBALS['__divi_role_allowed'] = false;
        $this->refusedWith( fn () => $this->tool->run( $this->args( [ 'dry_run' => true ] ) ), 'permission' );
    }

    public function testTheContainerLayoutWorksEndToEnd(): void
    {
        $this->item( 40, self::fixture( true ) );
        $r = $this->create( [ 'layout_id' => 40 ] );
        $this->assertTrue( $r['created'] );
        $this->assertSame( 1, $r['report']['placed']['headings'] );
        $this->assertStringContainsString( 'Roth or traditional?', $this->createdPost()->post_content );
        $this->assertStringContainsString( 'Disclaimer four.', $this->createdPost()->post_content );
    }

    public function testAnOlderFreePluginRefusesThisToolAlone(): void
    {
        $tool = new CreatePost( $this->log, fn (): int => $this->now, null, static fn ( string $c ): bool => 'AiEditorDivi5\\WP\\HtmlToDivi' !== $c && class_exists( $c ) );
        $this->refusedWith( fn () => $tool->run( $this->args( [ 'dry_run' => true ] ) ), 'needs a newer version of the free plugin' );
    }

    public function testCreatePostIsExemptFromSuggestionMode(): void
    {
        // Suggestion mode holds changes to EXISTING content; a tool that only creates a draft of its own is outside it, as build_site is.
        SuggestionMode::set( true );
        try {
            $r = $this->create();
        } finally {
            SuggestionMode::set( false );
        }
        $this->assertTrue( $r['created'] );
        $this->assertSame( 'draft', $this->createdPost()->post_status );
    }

    public function testCreatePostIsReachableOverRest(): void
    {
        $GLOBALS['__wp_logged_in'] = true;
        $rest = new ProRest( new ToolRegistry( [ $this->tool ], static fn (): bool => true ) );

        $GLOBALS['__wp_caps']['edit_posts'] = false;
        $denied = $rest->handle( 'create_post', new \WP_REST_Request( [ 'action' => 'layouts' ] ) );
        $this->assertSame( [ 'forbidden', 403 ], [ $denied->code, $denied->data['status'] ] );

        $GLOBALS['__wp_caps']['edit_posts'] = true;
        $ok = $rest->handle( 'create_post', new \WP_REST_Request( [ 'action' => 'layouts' ] ) );
        $this->assertInstanceOf( \WP_REST_Response::class, $ok );
        $this->assertSame( 200, $ok->get_status() );
        $this->assertSame( self::LAYOUT, $ok->get_data()['layouts'][0]['id'] );
        $GLOBALS['__wp_logged_in'] = false;
    }
}
