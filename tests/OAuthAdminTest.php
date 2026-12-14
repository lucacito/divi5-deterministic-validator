<?php

declare(strict_types=1);

namespace Divi5Validator\Tests;

use AiEditorDivi5\WP\OAuthAdmin;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/AdminFormShims.php';
require_once __DIR__ . '/StudioScreenShims.php';
require_once __DIR__ . '/../wp-plugin/src/OAuthAdmin.php';
require_once __DIR__ . '/../wp-plugin/src/ConnectScreen.php';

final class OAuthAdminTest extends TestCase
{
    public function testRowsJoinTheAppAndTheUser(): void
    {
        $rows = OAuthAdmin::rows(
            [
                ['family' => 'f1', 'client_id' => 'c1', 'user_id' => 7, 'created_at' => 100],
                ['family' => 'f2', 'client_id' => 'gone', 'user_id' => 9, 'created_at' => 50],
            ],
            static fn(string $id): string => 'c1' === $id ? 'Claude' : '',
            static fn(int $id): string => 'User ' . $id
        );

        $this->assertSame([
            ['family' => 'f1', 'app' => 'Claude', 'user' => 'User 7', 'since' => 100],
            ['family' => 'f2', 'app' => 'Unknown app', 'user' => 'User 9', 'since' => 50],
        ], $rows);
    }

    public function testNoGrantsNoRows(): void
    {
        $this->assertSame([], OAuthAdmin::rows([], static fn() => '', static fn() => ''));
    }

    public function testTheHandlersAreProtectedByCapabilityAndNonce(): void
    {
        $src = (string) file_get_contents(__DIR__ . '/../wp-plugin/src/OAuthAdmin.php');
        $this->assertStringContainsString("current_user_can( 'manage_options' )", $src);
        $this->assertSame(2, substr_count($src, 'self::guard('), 'both handlers call guard()');
        $this->assertStringContainsString('check_admin_referer( $nonce )', $src);
        $this->assertStringContainsString("preg_match( '/^[0-9a-f]{32}\$/', \$family )", $src, 'the family id is validated before it reaches a query');
    }

    public function testOnlyTheExactStringConnectReturnsToTheConnectTab(): void
    {
        $this->assertSame('connect', OAuthAdmin::returnTab('connect'));
        foreach (['settings', '', 'dashboard', 'Connect', 'connect ', 'connect&x=1', null, ['connect'], 7] as $v) {
            $this->assertSame('settings', OAuthAdmin::returnTab($v), var_export($v, true));
        }
    }

    public function testTheRedirectReturnsToTheTabItCameFrom(): void
    {
        $this->assertSame(
            ['page' => 'ai-editor-divi5', 'tab' => 'settings', 'notice' => 'oauth_on'],
            OAuthAdmin::backArgs('oauth_on', null, null),
            'the Settings forms send neither field'
        );
        $this->assertSame(
            ['page' => 'ai-editor-divi5', 'tab' => 'connect', 'notice' => 'oauth_on', 'assistant' => 'chatgpt'],
            OAuthAdmin::backArgs('oauth_on', 'connect', 'chatgpt')
        );
        $this->assertSame('claude', OAuthAdmin::backArgs('oauth_on', 'connect', '<script>')['assistant'], 'an unknown assistant is Claude');
        $this->assertSame('claude', OAuthAdmin::backArgs('oauth_off', 'connect', null)['assistant']);
        $this->assertArrayNotHasKey('assistant', OAuthAdmin::backArgs('oauth_off', 'settings', 'chatgpt'), 'the assistant only matters on Connect');
        $this->assertSame('settings', OAuthAdmin::backArgs('oauth_off', 'evil', 'chatgpt')['tab']);
    }

    public function testTheHandlersReadTheReturnFieldsOnlyThroughTheAllowlist(): void
    {
        $src = (string) file_get_contents(__DIR__ . '/../wp-plugin/src/OAuthAdmin.php');
        $this->assertStringContainsString("\$_POST['return_tab']", $src);
        $this->assertStringContainsString("\$_POST['assistant']", $src);
        $this->assertStringContainsString('self::returnTab(', $src);
        $this->assertStringContainsString('ConnectScreen::assistant(', $src);
    }

    public function testTheSettingsCardPointsToConnectInsteadOfListingTheSteps(): void
    {
        $src = (string) file_get_contents(__DIR__ . '/../wp-plugin/src/OAuthAdmin.php');
        $this->assertStringNotContainsString('<ol class="aied-steps">', $src);
        $this->assertStringContainsString("'tab' => 'connect'", $src);
        // The switch, the address, the table and both buttons stay.
        foreach (['oauth_toggle', 'oauth_revoke', 'aied-oauth-url', 'Connected apps', 'Turn off and disconnect every app', 'Turn on sign-in for Claude and ChatGPT'] as $kept) {
            $this->assertStringContainsString($kept, $src, $kept);
        }
    }
}
