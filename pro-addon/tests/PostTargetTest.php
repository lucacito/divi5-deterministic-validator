<?php

declare(strict_types=1);

namespace AiEditorDivi5\Pro\Tests;

use AiEditorDivi5\Pro\Posts\PostTarget;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../wp-plugin/src/autoload.php';
require_once __DIR__ . '/../src/autoload.php';
require_once __DIR__ . '/WpSiteShims.php';

class PostTargetTest extends TestCase
{
    private function post( int $id, string $type, string $status, string $slug ): void
    {
        $p              = new \WP_Post();
        $p->ID          = $id;
        $p->post_type   = $type;
        $p->post_status = $status;
        $p->post_name   = $slug;
        $GLOBALS['__wp_posts'][ $id ] = $p;
    }

    protected function setUp(): void
    {
        $GLOBALS['__wp_posts']    = [];
        $GLOBALS['__wp_postmeta'] = [];
        $GLOBALS['__wp_caps']     = [ 'edit_posts' => true ];
    }

    protected function tearDown(): void
    {
        unset( $GLOBALS['__wp_caps'] );
    }

    public function testItIsThePostType(): void
    {
        $this->assertSame( 'post', PostTarget::TYPE );
    }

    public function testSlugTakenIgnoresPagesAndTrash(): void
    {
        $this->post( 10, 'page', 'publish', 'about' );
        $this->post( 11, 'post', 'trash', 'old' );
        $this->post( 12, 'post', 'draft', 'new-one' );
        $this->post( 13, 'post', 'publish', 'live' );
        $this->assertNull( PostTarget::slugTaken( 'about' ), 'a page with that slug does not block a post' );
        $this->assertNull( PostTarget::slugTaken( 'old' ), 'a trashed post is gone' );
        $this->assertSame( 12, PostTarget::slugTaken( 'new-one' ) );
        $this->assertSame( 13, PostTarget::slugTaken( 'live' ) );
        $this->assertNull( PostTarget::slugTaken( 'free' ) );
    }

    public function testCanCreateNeedsEditPosts(): void
    {
        $this->assertTrue( PostTarget::canCreate() );
        $GLOBALS['__wp_caps']['edit_posts'] = false;
        $this->assertFalse( PostTarget::canCreate() );
    }
}
