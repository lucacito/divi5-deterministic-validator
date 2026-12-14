<?php

declare(strict_types=1);

namespace Divi5Validator\Tests;

use AiEditorDivi5\WP\AdminPage;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/AdminFormShims.php';
require_once __DIR__ . '/StudioScreenShims.php';
require_once __DIR__ . '/../wp-plugin/src/AdminPage.php';

/** The tab bar: Connect comes first and is the default until an assistant has reached the site. */
final class AdminTabsTest extends TestCase
{
    protected function tearDown(): void
    {
        $_GET = [];
    }

    private function src(string $rel): string
    {
        return (string) file_get_contents(__DIR__ . '/../wp-plugin/' . $rel);
    }

    public function testConnectIsTheFirstCoreTab(): void
    {
        $tabs = AdminPage::tabs([]);
        $this->assertSame(['connect', 'dashboard', 'features', 'studio', 'settings'], array_keys($tabs));
        $this->assertSame('Connect', $tabs['connect']);
    }

    public function testAnAddOnCannotTakeTheConnectSlug(): void
    {
        $this->assertSame('Connect', AdminPage::tabs(['connect' => 'Hijack'])['connect']);
        $this->assertSame(
            ['connect', 'dashboard', 'features', 'studio', 'settings', 'extra'],
            array_keys(AdminPage::tabs(['connect' => 'Hijack', 'extra' => 'Extra']))
        );
    }

    public function testTheDefaultTabFollowsWhetherAnAssistantEverConnected(): void
    {
        $this->assertSame('connect', AdminPage::defaultTab(false));
        $this->assertSame('dashboard', AdminPage::defaultTab(true));
    }

    public function testAMissingOrUnknownTabFallsBackToTheGivenDefault(): void
    {
        $allowed = ['connect', 'dashboard'];
        $_GET    = [];
        $this->assertSame('connect', AdminPage::currentTab($allowed, 'connect'));
        $this->assertSame('dashboard', AdminPage::currentTab($allowed), 'the default default is the dashboard');
        $_GET['tab'] = 'nope';
        $this->assertSame('dashboard', AdminPage::currentTab($allowed, 'dashboard'));
        $this->assertSame('connect', AdminPage::currentTab($allowed, 'connect'));
        $_GET['tab'] = ['connect'];
        $this->assertSame('dashboard', AdminPage::currentTab($allowed, 'dashboard'), 'an array is not a tab');
    }

    public function testAnExplicitTabWinsOverTheDefault(): void
    {
        $_GET['tab'] = 'dashboard';
        $this->assertSame('dashboard', AdminPage::currentTab(['connect', 'dashboard'], 'connect'));
        $_GET['tab'] = 'connect';
        $this->assertSame('connect', AdminPage::currentTab(['connect', 'dashboard'], 'dashboard'));
    }

    public function testTheConnectNavItemCarriesAStatusDotWithATextAlternative(): void
    {
        $on = AdminPage::connectDot(true);
        $this->assertStringContainsString('aied-nav__dot aied-nav__dot--ok', $on);
        $this->assertStringContainsString('<span class="screen-reader-text">connected</span>', $on);
        $off = AdminPage::connectDot(false);
        $this->assertStringContainsString('aied-nav__dot aied-nav__dot--wait', $off);
        $this->assertStringContainsString('<span class="screen-reader-text">not connected yet</span>', $off);
    }

    public function testRenderRoutesConnectAndPassesTheUsageTotal(): void
    {
        $php = $this->src('src/AdminPage.php');
        $this->assertSame(1, substr_count($php, "case 'connect':"));
        $this->assertStringContainsString('ConnectScreen::render( ConnectScreen::context() )', $php);
        $this->assertMatchesRegularExpression("/UsageTracker::getSummary\(\);\s+\\\$connected = \(int\) \\\$summary\['total'\] > 0;/", $php);
        $this->assertStringContainsString('self::defaultTab(', $php);
    }

    public function testSettingsNoLongerRendersTheConnectCard(): void
    {
        $php = $this->src('src/AdminPage.php');
        foreach (['aied-llm-tab', 'function connectCard', 'function connectPanelBody', 'function mcpSteps', 'aied-test-connection'] as $gone) {
            $this->assertStringNotContainsString($gone, $php, $gone);
        }
        $this->assertStringContainsString('To set up an assistant, open', $php);
    }

    public function testEveryConnectLinkGoesToTheConnectTab(): void
    {
        $php = $this->src('src/AdminPage.php');
        $this->assertStringNotContainsString("'tab' => 'settings'", $php, 'nothing links to Settings to connect');
        $start = (int) strpos($php, 'Connect now');
        $this->assertGreaterThan(0, $start);
        $this->assertStringContainsString("'tab' => 'connect'", substr($php, $start - 400, 400));
    }

    public function testTheSignInNoticesReadOnEitherTab(): void
    {
        $page = new AdminPage();
        $m    = new \ReflectionMethod($page, 'notice');
        foreach (['oauth_on' => 'Sign-in is on.', 'oauth_off' => 'Sign-in is off'] as $key => $text) {
            ob_start();
            $m->invoke($page, $key);
            $html = (string) ob_get_clean();
            $this->assertStringContainsString($text, $html, $key);
            $this->assertStringNotContainsString('below', $html, $key);
            $this->assertStringNotContainsString('OAuth', $html, $key);
        }
    }

    public function testTheDashboardAndTheLastRequestLineSendPeopleToConnect(): void
    {
        $this->assertStringContainsString('open the Connect tab', AdminPage::lastRequestText(null, ''));
        $this->assertStringNotContainsString('Paste the setup below', AdminPage::lastRequestText(null, ''));
    }
}
