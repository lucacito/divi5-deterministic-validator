<?php

declare(strict_types=1);

namespace Divi5Validator\Tests;

use AiEditorDivi5\WP\AdminPage;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/WpRestShims.php';
require_once __DIR__ . '/../wp-plugin/src/autoload.php';

/** The Suggestion-mode screens: the plain line about a suggestion, and the wiring (nonces, capability, uninstall). */
final class SuggestionAdminTest extends TestCase
{
    private function src( string $file ): string
    {
        return (string) file_get_contents( __DIR__ . '/../wp-plugin/' . $file );
    }

    public function testTheLineSaysWhatChanges(): void
    {
        $this->assertSame( '1 text changes · blocks: 1 added, 0 removed, 2 changed · new title: New', AdminPage::suggestionLine( [ 'text_changes' => 1, 'layout' => [ 'added' => 1, 'removed' => 0, 'changed' => 2 ], 'new_title' => 'New' ] ) );
        $this->assertSame( '3 texts change', AdminPage::suggestionLine( [ 'text_changes' => 3, 'layout' => [ 'added' => 0, 'removed' => 0, 'changed' => 0 ] ] ) );
        $this->assertSame( 'a change to the page', AdminPage::suggestionLine( [] ) );
    }

    public function testEveryHandlerIsNonceAndCapabilityGuarded(): void
    {
        $src = $this->src( 'src/AdminPage.php' );
        foreach ( [ 'handleToggleSuggestions' => 'ai_editor_divi5_toggle_suggestions', 'handleSuggestionDecide' => 'ai_editor_divi5_suggestion_decide', 'handleSuggestionPreview' => 'ai_editor_divi5_suggestion_preview' ] as $method => $nonce ) {
            $this->assertMatchesRegularExpression( '/function ' . $method . '\(\): void\s*\{\s*\$this->guard\(\'' . $nonce . '\'\)/', $src, $method );
            $this->assertStringContainsString( "add_action('admin_post_{$nonce}'", $src );
        }
        $this->assertStringContainsString( "wp_nonce_field( 'ai_editor_divi5_toggle_suggestions' )", $src, 'the Settings card' );
        // The Dashboard card builds its three forms from the action names.
        $this->assertStringContainsString( 'wp_nonce_field( $action )', $src );
    }

    public function testOnlyTheSuggestionIdAndTheDecisionAreReadFromTheForm(): void
    {
        $src = $this->src( 'src/AdminPage.php' );
        $this->assertStringContainsString( "absint( wp_unslash( \$_POST['suggestion_id'] ) )", $src );
        $this->assertStringContainsString( "sanitize_key( wp_unslash( \$_POST['decision'] ) )", $src );
        $this->assertStringContainsString( "'approve' !== \$decision && 'reject' !== \$decision", $src );
    }

    public function testUninstallAndActivationKnowTheTable(): void
    {
        $this->assertStringContainsString( 'SuggestionStore::deleteAll()', $this->src( 'uninstall.php' ) );
        $this->assertStringContainsString( 'SuggestionTable::drop()', $this->src( 'uninstall.php' ) );
        $this->assertStringContainsString( 'SuggestionMode::OPTION', $this->src( 'uninstall.php' ) );
        $this->assertStringContainsString( 'SuggestionTable::ensureReady(true)', $this->src( 'jhmg-ai-editor-for-divi-5.php' ) );
    }

    public function testApprovedSuggestionsAreLabelledOnTheDashboard(): void
    {
        $this->assertSame( 'Approved suggestion', \AiEditorDivi5\WP\HistorySources::describe( 'suggestion' ) );
    }
}
