<?php

declare(strict_types=1);

namespace AiEditorDivi5\Pro\Tests;

use AiEditorDivi5\Pro\Canon;
use AiEditorDivi5\Pro\Posts\LayoutSource;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../wp-plugin/src/autoload.php';
require_once __DIR__ . '/../src/autoload.php';
require_once __DIR__ . '/WpSiteShims.php';
require_once __DIR__ . '/DiviComponentShims.php';
require_once __DIR__ . '/DiviThemeBuilderShims.php';

class LayoutSourceTest extends TestCase
{
    private function layout(): string
    {
        return (string) file_get_contents( __DIR__ . '/fixtures/create-post-layout.txt' );
    }

    private function item( int $id, string $content, string $type = 'et_pb_layout', string $status = 'publish', string $title = 'Library item' ): void
    {
        $p               = new \WP_Post();
        $p->ID           = $id;
        $p->post_type    = $type;
        $p->post_status  = $status;
        $p->post_title   = $title . ' ' . $id;
        $p->post_content = $content;
        $GLOBALS['__wp_posts'][ $id ] = $p;
    }

    protected function setUp(): void
    {
        $GLOBALS['__wp_posts']      = [];
        $GLOBALS['__wp_postmeta']   = [];
        $GLOBALS['__divi_components'] = [];
        $GLOBALS['__wp_caps']       = [ 'edit_posts' => true, 'read_post' => true ];
        unset( $GLOBALS['__divi_role_allowed'] );
        $this->item( 31, $this->layout() );
    }

    protected function tearDown(): void
    {
        unset( $GLOBALS['__wp_caps'], $GLOBALS['__divi_components'], $GLOBALS['__divi_role_allowed'] );
    }

    public function testReadsAPublishedDivi5Layout(): void
    {
        $r = LayoutSource::read( 31 );
        $this->assertTrue( $r['ok'], (string) $r['error'] );
        $this->assertNull( $r['error'] );
        $this->assertSame( $this->layout(), $r['content'] );
        $this->assertSame( Canon::hash( $this->layout() ), $r['hash'] );
        $this->assertSame( 31, $r['post']->ID );
    }

    public function testAMissingItemAndAForbiddenItemAnswerAlike(): void
    {
        $missing = LayoutSource::read( 999 );
        $GLOBALS['__wp_caps']['read_post'] = false;
        $forbidden = LayoutSource::read( 31 );
        $this->assertSame( 'NOT_FOUND', $missing['error'] );
        $this->assertSame( $missing, $forbidden, 'the answers are identical: nothing leaks about which ids exist' );
        $GLOBALS['__wp_caps']['read_post'] = true;
        $GLOBALS['__divi_role_allowed']    = false;
        $this->assertSame( $missing, LayoutSource::read( 31 ), 'Divi\'s Library permission' );
        unset( $GLOBALS['__divi_role_allowed'] );
        $GLOBALS['__wp_caps']['edit_posts'] = false;
        $this->assertSame( $missing, LayoutSource::read( 31 ), 'edit_posts' );
    }

    public function testAPageIsNotALibraryItem(): void
    {
        $this->item( 40, $this->layout(), 'page' );
        $this->assertSame( 'NOT_FOUND', LayoutSource::read( 40 )['error'] );
        $this->item( 41, $this->layout(), 'post' );
        $this->assertSame( 'NOT_FOUND', LayoutSource::read( 41 )['error'] );
    }

    public function testADraftLibraryItemIsRefused(): void
    {
        $this->item( 42, $this->layout(), 'et_pb_layout', 'draft' );
        $this->assertSame( 'NOT_FOUND', LayoutSource::read( 42 )['error'] );
        $this->item( 43, $this->layout(), 'et_pb_layout', 'trash' );
        $this->assertSame( 'NOT_FOUND', LayoutSource::read( 43 )['error'] );
    }

    public function testDivi4ShortcodesAreRefused(): void
    {
        $this->item( 44, '[et_pb_section][et_pb_row][et_pb_column type="4_4"][et_pb_text]BODY[/et_pb_text][/et_pb_column][/et_pb_row][/et_pb_section]' );
        $r = LayoutSource::read( 44 );
        $this->assertSame( 'NOT_DIVI_5', $r['error'] );
        $this->assertFalse( $r['ok'] );
        $this->assertSame( '', $r['content'] );
    }

    public function testAGlobalComponentIsRefused(): void
    {
        $this->item( 45, $this->layout() );
        $GLOBALS['__divi_components'] = [ 45 ];
        $this->assertSame( 'GLOBAL_COMPONENT', LayoutSource::read( 45 )['error'] );
        $this->assertTrue( LayoutSource::read( 31 )['ok'] );
    }

    public function testListingNeverReturnsContent(): void
    {
        $this->item( 32, $this->layout() );
        $rows = LayoutSource::listing( 10 );
        $this->assertSame( [ 32, 31 ], array_column( $rows, 'id' ), 'newest first' );
        foreach ( $rows as $row ) {
            $this->assertSame( [ 'id', 'title', 'divi5', 'marker', 'component' ], array_keys( $row ) );
        }
        $this->assertCount( 1, LayoutSource::listing( 1 ) );
        $this->assertStringNotContainsString( 'Author box fixed text', (string) json_encode( $rows ) );
    }

    public function testListingClassifiesTheMarker(): void
    {
        $this->item( 50, str_replace( 'BODY client text', 'Intro', $this->layout() ) );
        $this->item( 51, (string) file_get_contents( __DIR__ . '/fixtures/create-post-layout-container.txt' ) );
        $this->item( 52, (string) preg_replace( '/<!-- \/wp:divi\/column -->/', '<!-- wp:divi/text {"module":{"meta":{"adminLabel":{"desktop":{"value":"BODY two"}}}},"builderVersion":"5.15.1"} /--><!-- /wp:divi/column -->', $this->layout(), 1 ) );
        $this->item( 53, '[et_pb_section][/et_pb_section]' );
        $this->item( 54, $this->layout() );
        $GLOBALS['__divi_components'] = [ 54 ];
        $by = array_column( LayoutSource::listing( 20 ), null, 'id' );
        $this->assertSame( 'text', $by[31]['marker'] );
        $this->assertSame( 'none', $by[50]['marker'] );
        $this->assertSame( 'container', $by[51]['marker'] );
        $this->assertSame( 'many', $by[52]['marker'] );
        $this->assertFalse( $by[53]['divi5'] );
        $this->assertSame( 'none', $by[53]['marker'] );
        $this->assertTrue( $by[54]['component'] );
        $this->assertFalse( $by[31]['component'] );
    }

    public function testAnUnauthorisedUserGetsAnEmptyListing(): void
    {
        $GLOBALS['__divi_role_allowed'] = false;
        $this->assertSame( [], LayoutSource::listing( 10 ) );
    }
}
