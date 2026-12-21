<?php

declare(strict_types=1);

namespace AiEditorDivi5\Pro\Tests;

use AiEditorDivi5\Pro\Batch\BatchLog;
use AiEditorDivi5\Pro\Batch\BatchUndo;
use AiEditorDivi5\Pro\Batch\Batches;
use AiEditorDivi5\Pro\Batch\Item;
use AiEditorDivi5\Pro\Canon;
use AiEditorDivi5\Pro\Kinds\PageCreatedKind;
use AiEditorDivi5\Pro\Kinds\PostCreatedKind;
use AiEditorDivi5\Pro\Kinds\PostTrashedKind;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../src/autoload.php';
require_once __DIR__ . '/InMemoryBatchRepository.php';
require_once __DIR__ . '/WpBuildShims.php';

/** A blog post create_post made, and how an undo takes it away again (and brings it back). */
class PostCreatedKindTest extends TestCase
{
    private InMemoryBatchRepository $repo;
    private BatchLog $log;

    protected function setUp(): void
    {
        $this->repo = new InMemoryBatchRepository();
        $this->log  = new BatchLog( $this->repo );
        $GLOBALS['__wp_posts'] = [ 60 => (object) [ 'ID' => 60, 'post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Roth or traditional', 'post_content' => 'C0', 'post_name' => 'roth' ] ];
        $GLOBALS['__wp_caps']  = [ 'edit_post' => true, 'delete_post' => true ];
        $GLOBALS['__wp_trash_fail']     = false;
        $GLOBALS['__wp_untrash_fail']   = false;
        $GLOBALS['__wp_untrash_vanish'] = false;
        PageCreatedKind::$trashEnabled  = null;
    }

    protected function tearDown(): void
    {
        PageCreatedKind::$trashEnabled = null;
        unset( $GLOBALS['__wp_caps'], $GLOBALS['__wp_trash_fail'], $GLOBALS['__wp_untrash_fail'], $GLOBALS['__wp_untrash_vanish'] );
    }

    /** @return array<string,mixed> */
    private function item(): array
    {
        return PostCreatedKind::itemFor( $GLOBALS['__wp_posts'][60], [ 'layout_id' => 31 ] );
    }

    private function undo(): BatchUndo
    {
        return new BatchUndo( Batches::kinds(), $this->log );
    }

    public function testPostCreatedIsRegistered(): void
    {
        $kinds = Batches::kinds();
        $this->assertInstanceOf( PostCreatedKind::class, $kinds['post_created'] );
        $this->assertInstanceOf( PostTrashedKind::class, $kinds['post_trashed'] );
        $this->assertSame( 'post_created', PostCreatedKind::NAME );
    }

    public function testTheItemRecordsThePostAndWhatItWasMadeFrom(): void
    {
        $i = $this->item();
        $this->assertSame( [ 'post_created', '60', null, 'applied' ], [ $i['kind'], $i['ref'], $i['before'], $i['state'] ] );
        $this->assertStringContainsString( 'Created post "Roth or traditional" (#60)', $i['label'] );
        $this->assertSame( Canon::hash( [ 'title' => 'Roth or traditional', 'content' => 'C0', 'slug' => 'roth' ] ), $i['after_hash'] );
        $this->assertSame( [ 'available' => true ], $i['undo'] );
        $this->assertSame( [ 'layout_id' => 31 ], $i['meta'] );
    }

    public function testUndoTrashesAnUntouchedDraft(): void
    {
        $batch = $this->log->record( 'create_post', 'Created a post', [ $this->item() ] );
        $u     = $this->undo()->undo( $batch['id'] );
        $this->assertTrue( $u['fully_undone'] );
        $this->assertSame( 'trash', $GLOBALS['__wp_posts'][60]->post_status );
    }

    public function testTheInverseUntrashesAsADraft(): void
    {
        $batch = $this->log->record( 'create_post', 'Created a post', [ $this->item() ] );
        $u     = $this->undo()->undo( $batch['id'] );
        $back  = $this->undo()->undo( (int) $u['undo_batch']['id'] );
        $this->assertTrue( $back['fully_undone'] );
        $this->assertSame( [ 'draft', 'roth', 'C0' ], [ $GLOBALS['__wp_posts'][60]->post_status, $GLOBALS['__wp_posts'][60]->post_name, $GLOBALS['__wp_posts'][60]->post_content ] );
        $again = $this->repo->rows[ (int) $back['undo_batch']['id'] ]['items'][0];
        $this->assertSame( 'post_created', $again['kind'], 'an undo can be undone again' );
        $this->assertSame( $this->item()['after_hash'], $again['after_hash'] );
    }

    public function testUndoSkipsAPostEditedSince(): void
    {
        $batch = $this->log->record( 'create_post', 'Created a post', [ $this->item() ] );
        $GLOBALS['__wp_posts'][60]->post_content = 'edited in the Divi builder';
        $u = $this->undo()->undo( $batch['id'] );
        $this->assertFalse( $u['fully_undone'] );
        $this->assertSame( 'changed_since', $u['items'][0]['result'] );
        $this->assertSame( 'draft', $GLOBALS['__wp_posts'][60]->post_status );
    }

    public function testUndoSkipsAPublishedPostEvenWhenForced(): void
    {
        foreach ( [ 'publish', 'private', 'pending', 'future' ] as $status ) {
            $GLOBALS['__wp_posts'][60]->post_status = 'draft';
            $batch = $this->log->record( 'create_post', 'Created a post', [ $this->item() ] );
            $GLOBALS['__wp_posts'][60]->post_status = $status;
            $this->assertNull( ( new PostCreatedKind() )->current( $this->item() ), $status );
            $this->assertFalse( $this->undo()->undo( $batch['id'] )['fully_undone'], $status );
            $this->assertFalse( $this->undo()->undo( $batch['id'], true )['fully_undone'], "{$status} forced" );
            $this->assertSame( [ 'ok' => false, 'reason' => 'not_draft' ], ( new PostCreatedKind() )->restore( $this->item() ), $status );
            $this->assertSame( $status, $GLOBALS['__wp_posts'][60]->post_status, "a {$status} post is never trashed" );
        }
    }

    public function testUndoNeverTouchesAPage(): void
    {
        $GLOBALS['__wp_posts'][61] = (object) [ 'ID' => 61, 'post_type' => 'page', 'post_status' => 'draft', 'post_title' => 'A page', 'post_content' => 'P', 'post_name' => 'a-page' ];
        $created = PostCreatedKind::itemFor( $GLOBALS['__wp_posts'][61], [] );
        $this->assertNull( ( new PostCreatedKind() )->current( $created ), 'a page is not a post' );
        $this->assertSame( [ 'ok' => false, 'reason' => 'missing' ], ( new PostCreatedKind() )->restore( $created ) );
        $this->assertSame( 'draft', $GLOBALS['__wp_posts'][61]->post_status );
        $GLOBALS['__wp_posts'][61]->post_status = 'trash';
        $trashed = Item::make( 'post_trashed', '61', 'x', null, 'trash' );
        $this->assertNull( ( new PostTrashedKind() )->current( $trashed ) );
        $this->assertSame( [ 'ok' => false, 'reason' => 'missing' ], ( new PostTrashedKind() )->restore( $trashed ) );
        $this->assertSame( 'trash', $GLOBALS['__wp_posts'][61]->post_status );
    }

    public function testWithTrashDisabledThereIsNoUndoPoint(): void
    {
        PageCreatedKind::$trashEnabled = static fn (): bool => false;
        $r = ( new PostCreatedKind() )->restore( $this->item() );
        $this->assertTrue( $r['ok'] );
        $this->assertSame( [ 'available' => false, 'reason' => 'trash_disabled' ], $r['inverse']['undo'] );
        $GLOBALS['__wp_posts'][60]->post_status = 'draft';
        $item = $this->item();
        $GLOBALS['__wp_posts'][60]->post_content = 'owner edit';
        $this->assertSame( [ 'ok' => false, 'reason' => 'would_delete_permanently' ], ( new PostCreatedKind() )->restore( $item ), 'an edited post is never deleted for good' );
        $this->assertSame( 'draft', $GLOBALS['__wp_posts'][60]->post_status );
    }

    public function testAUserWithoutDeleteCapabilityIsNotAllowed(): void
    {
        $this->assertTrue( ( new PostCreatedKind() )->allowed( $this->item() ) );
        $GLOBALS['__wp_caps'] = [ 'edit_post' => true, 'delete_post' => false ];
        $this->assertFalse( ( new PostCreatedKind() )->allowed( $this->item() ) );
        $this->assertFalse( ( new PostTrashedKind() )->allowed( Item::make( 'post_trashed', '60', 'x', null, 'trash' ) ) );
        $GLOBALS['__wp_caps'] = [ 'edit_post' => false, 'delete_post' => true ];
        $this->assertFalse( ( new PostCreatedKind() )->allowed( $this->item() ) );
    }

    public function testRestoreOfAMissingPostOrAFailedTrashIsReported(): void
    {
        $GLOBALS['__wp_trash_fail'] = true;
        $this->assertSame( [ 'ok' => false, 'reason' => 'trash_failed' ], ( new PostCreatedKind() )->restore( $this->item() ) );
        $GLOBALS['__wp_trash_fail'] = false;
        $item = $this->item();
        unset( $GLOBALS['__wp_posts'][60] );
        $this->assertSame( [ 'ok' => false, 'reason' => 'missing' ], ( new PostCreatedKind() )->restore( $item ) );
    }

    public function testTheTrashedKindReportsUntrashFailuresAndAVanishedPost(): void
    {
        $kind = new PostTrashedKind();
        $item = Item::make( 'post_trashed', '60', 'Created post "Roth or traditional" (#60)', null, 'trash' ) + [ 'meta' => [ 'layout_id' => 31 ] ];
        $this->assertSame( 'draft', $kind->current( $item ) );
        $this->assertSame( [ 'ok' => false, 'reason' => 'untrash_failed' ], $kind->restore( $item ), 'a draft cannot be untrashed' );
        wp_trash_post( 60 );
        $GLOBALS['__wp_untrash_fail'] = true;
        $this->assertSame( [ 'ok' => false, 'reason' => 'untrash_failed' ], $kind->restore( $item ) );
        $GLOBALS['__wp_untrash_fail']   = false;
        $GLOBALS['__wp_untrash_vanish'] = true;
        $r = $kind->restore( $item );
        $this->assertTrue( $r['ok'] );
        $this->assertSame( [ 'available' => false, 'reason' => 'missing' ], $r['inverse']['undo'] );
    }
}
