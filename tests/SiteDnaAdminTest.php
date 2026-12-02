<?php

declare(strict_types=1);

namespace Divi5Validator\Tests;

use AiEditorDivi5\WP\AdminPage;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/WpRestShims.php';
require_once __DIR__ . '/../wp-plugin/src/autoload.php';

/** The "Your site's look" card: guarded, owner-only, and it writes nothing until the owner presses the button. */
final class SiteDnaAdminTest extends TestCase
{
    private function src( string $file ): string
    {
        return (string) file_get_contents( __DIR__ . '/../wp-plugin/' . $file );
    }

    public function testTheHandlerIsNonceAndCapabilityGuardedAndRegistered(): void
    {
        $src = $this->src( 'src/AdminPage.php' );
        $this->assertMatchesRegularExpression( '/function handleSiteDna\(\): void\s*\{\s*\$this->guard\(\'ai_editor_divi5_site_dna\'\)/', $src );
        $this->assertStringContainsString( "add_action('admin_post_ai_editor_divi5_site_dna'", $src );
        $this->assertStringContainsString( "wp_nonce_field( 'ai_editor_divi5_site_dna' )", $src );
    }

    public function testOnlyTheFourKnownActionsDoAnything(): void
    {
        $src = $this->src( 'src/AdminPage.php' );
        foreach ( [ 'read', 'use', 'discard', 'remove' ] as $do ) {
            $this->assertStringContainsString( "'{$do}' === \$do", $src );
        }
        $this->assertStringContainsString( "sanitize_key( wp_unslash( \$_POST['site_dna'] ) )", $src );
    }

    public function testOnlyAHexColourIsEverWrittenIntoAStyleAttribute(): void
    {
        $src = $this->src( 'src/AdminPage.php' );
        $this->assertStringContainsString( "preg_match( '/^#[0-9a-f]{6}\$/i', \$hex )", $src );
        // The swatch is the only place a colour reaches a style attribute.
        $this->assertSame( 1, substr_count( $src, 'background:%s' ) );
    }

    public function testUninstallRemovesTheStoredLook(): void
    {
        $this->assertStringContainsString( 'SiteDnaStore::OPTION', $this->src( 'uninstall.php' ) );
    }

    public function testReadingTheSiteIsReadOnly(): void
    {
        $src = $this->src( 'src/SiteDnaService.php' ) . $this->src( 'src/SiteDnaScan.php' ) . $this->src( 'src/SiteDna.php' );
        foreach ( [ 'wp_update_post', 'wp_insert_post', 'update_post_meta', 'add_post_meta', 'delete_post_meta', 'save_data', 'set_global_colors' ] as $write ) {
            $this->assertStringNotContainsString( $write, $src, $write );
        }
        $this->assertSame( 1, substr_count( $this->src( 'src/SiteDnaStore.php' ), 'update_option(' ), 'the one write is the owner\'s own option' );
    }
}
