<?php

declare(strict_types=1);

namespace Divi5Validator\Tests;

use AiEditorDivi5\WP\AdminPage;
use AiEditorDivi5\WP\UsageTracker;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../wp-plugin/src/AdminPage.php';
require_once __DIR__ . '/../wp-plugin/src/UsageTracker.php';

/** The one-line "has an assistant reached this site yet?" status on the Settings screen. */
class AdminLastRequestTest extends TestCase
{
    public function testWithNoRequestItSaysSoAndTellsTheOwnerWhatToDo(): void
    {
        $text = AdminPage::lastRequestText(null, '');
        $this->assertStringContainsString('No request from an AI assistant has reached this site yet', $text);
        $this->assertStringContainsString('ask your assistant to list your Divi pages', $text);
    }

    public function testWithARequestItNamesWhenWhatAndWho(): void
    {
        $text = AdminPage::lastRequestText(['endpoint' => 'update_layout', 'client' => 'Claude Code', 'age' => 180], '3 mins');
        $this->assertSame('Last request from an AI assistant: 3 mins ago (update_layout, Claude Code).', $text);
    }

    public function testAnUnknownAssistantIsNamedAsSuch(): void
    {
        $text = AdminPage::lastRequestText(['endpoint' => 'ping', 'client' => '', 'age' => 5], 'less than a minute');
        $this->assertSame('Last request from an AI assistant: less than a minute ago (ping, unknown assistant).', $text);
    }

    public function testNoSuccessfulRowShapesToNull(): void
    {
        $this->assertNull(UsageTracker::latestSuccessFromRow(null));
        $this->assertNull(UsageTracker::latestSuccessFromRow(['endpoint' => 'x']));
    }

    public function testASuccessfulRowComesBackTyped(): void
    {
        $this->assertSame(
            ['id' => 9, 'endpoint' => 'list_pages', 'client' => '', 'age' => 3, 'ts' => 1700000000],
            UsageTracker::latestSuccessFromRow(['id' => '9', 'endpoint' => 'list_pages', 'client' => '', 'age' => '3', 'ts' => '1700000000'])
        );
    }

    public function testTheSuccessQueryIgnoresErrorsAndTheHandlerIsGuarded(): void
    {
        $tracker = (string) file_get_contents(__DIR__ . '/../wp-plugin/src/UsageTracker.php');
        $this->assertStringContainsString("result <> 'error'", $tracker);

        $admin = (string) file_get_contents(__DIR__ . '/../wp-plugin/src/AdminPage.php');
        $start = strpos($admin, 'function handleConnectStatus');
        $this->assertNotFalse($start);
        $end   = strpos($admin, 'function ', (int) $start + 10);
        $body  = substr($admin, (int) $start, false === $end ? null : $end - (int) $start);
        $this->assertStringContainsString("current_user_can( 'manage_options' )", $body);
        $this->assertStringContainsString("ai_editor_divi5_connect_status", $body);
        $this->assertStringContainsString("since_ts", $body);
        $this->assertStringContainsString("wp_ajax_ai_editor_divi5_connect_status", $admin);
    }
}
