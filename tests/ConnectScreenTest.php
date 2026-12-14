<?php

declare(strict_types=1);

namespace Divi5Validator\Tests;

use AiEditorDivi5\WP\AdminPage;
use AiEditorDivi5\WP\ConnectScreen;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/AdminFormShims.php';
require_once __DIR__ . '/../wp-plugin/src/AdminPage.php';
require_once __DIR__ . '/../wp-plugin/src/ConnectScreen.php';

/**
 * The guided Connect screen, rendered from a synthetic context: one panel per assistant (never server-hidden),
 * the sign-in route without the API key, the old guidance carried over from the Settings connect card, and the
 * status line starting from the server's own evidence.
 */
class ConnectScreenTest extends TestCase
{
    private const KEY      = 'sk-test-abc123';
    private const RESOURCE = 'https://acme.example/wp-json/ai-editor-divi5/v1/mcp';

    /** @param array<string,mixed> $over */
    private function render(array $over = []): string
    {
        $ctx = array_merge([
            'assistant' => 'claude',
            'clients'   => AdminPage::connectClients('https://acme.example', self::KEY),
            'oauth_on'  => false,
            'https'     => true,
            'subfolder' => false,
            'resource'  => self::RESOURCE,
            'key'       => self::KEY,
            'last'      => null,
            'baseline'  => ['row_id' => 0, 'row_ts' => 0, 'families' => []],
            'self_url'  => 'https://acme.example/wp-admin/admin.php?page=ai-editor-divi5&tab=connect',
        ], $over);
        ob_start();
        ConnectScreen::render($ctx);

        return (string) ob_get_clean();
    }

    /** One panel's markup, from its opening tag to the next panel or the end of step 2. */
    private function fullPanel(string $html, string $id): string
    {
        $start = strpos($html, 'class="aied-connect-panel" data-assistant="' . $id . '"');
        $this->assertNotFalse($start, "panel $id exists");
        $ends = array_filter([
            strpos($html, 'class="aied-connect-panel"', $start + 10),
            strpos($html, 'id="aied-connect-check"', $start),
        ], static fn ($p) => $p !== false);

        return [] === $ends ? substr($html, $start) : substr($html, $start, min($ends) - $start);
    }

    /** One panel's markup up to its first <details> (the sign-in route, without the collapsed computer route). */
    private function panel(string $html, string $id): string
    {
        $full = $this->fullPanel($html, $id);
        $cut  = strpos($full, '<details');

        return $cut === false ? $full : substr($full, 0, $cut);
    }

    public function testAssistantFallsBackToClaude(): void
    {
        foreach (['', 'nope', null, ['claude'], '<script>'] as $bad) {
            $this->assertSame('claude', ConnectScreen::assistant($bad));
        }
        $this->assertSame('gemini', ConnectScreen::assistant('gemini'));
        $this->assertSame('other', ConnectScreen::group('vscode'));
    }

    public function testGroups(): void
    {
        $this->assertSame(['claude', 'chatgpt', 'claude-code', 'cursor', 'vscode', 'gemini', 'other'], ConnectScreen::ASSISTANTS);
        $expected = ['claude' => 'claude', 'chatgpt' => 'chatgpt', 'claude-code' => 'claude-code', 'cursor' => 'other', 'vscode' => 'other', 'gemini' => 'other', 'other' => 'other'];
        foreach ($expected as $a => $g) {
            $this->assertSame($g, ConnectScreen::group($a), $a);
        }
    }

    public function testEveryAssistantHasAPanelAndNoneIsHidden(): void
    {
        $html = $this->render();
        foreach (ConnectScreen::ASSISTANTS as $a) {
            $this->assertStringContainsString('class="aied-connect-panel" data-assistant="' . $a . '"', $html);
        }
        $this->assertStringNotContainsString('aied-connect-panel" hidden', $html);
        $this->assertSame(count(ConnectScreen::ASSISTANTS), substr_count($html, 'class="aied-connect-panel"'));
    }

    public function testHeadingAndStepTitles(): void
    {
        $html = $this->render();
        $this->assertStringContainsString('Connect your AI assistant', $html);
        $this->assertStringContainsString('Which assistant do you use?', $html);
        $this->assertStringContainsString('Check that it works', $html);
        $this->assertStringContainsString('Add this site to Claude', $html);
        $this->assertStringContainsString('Add this site to ChatGPT', $html);
        $this->assertStringContainsString('Run one command', $html);
        $this->assertStringContainsString('Paste one setup snippet', $html);
    }

    public function testStepOneIsARadioGroupWithOneChoiceChecked(): void
    {
        $html = $this->render(['assistant' => 'gemini']);
        $this->assertStringContainsString('id="aied-connect" data-assistant="gemini"', $html);
        $this->assertStringContainsString('role="radiogroup"', $html);
        foreach (['claude', 'chatgpt', 'claude-code', 'other'] as $g) {
            $this->assertMatchesRegularExpression('/<button type="button" class="aied-choice[^"]*" data-group="' . preg_quote($g, '/') . '" role="radio"/', $html, $g);
        }
        $this->assertMatchesRegularExpression('/data-group="other" role="radio" aria-checked="true"/', $html);
        $this->assertSame(1, preg_match_all('/class="aied-choice[^"]*" data-group="[^"]+" role="radio" aria-checked="true"/', $html));
        foreach (['cursor', 'vscode', 'gemini', 'other'] as $a) {
            $this->assertMatchesRegularExpression('/<button type="button" class="aied-subchoice[^"]*" data-assistant="' . $a . '" role="radio"/', $html, $a);
        }
        $this->assertMatchesRegularExpression('/data-assistant="gemini" role="radio" aria-checked="true"/', $html);
        $this->assertStringContainsString('Paid plan with Developer mode', $html);
        $this->assertStringContainsString('One command in a terminal', $html);
        $this->assertStringContainsString('Cursor, VS Code, Gemini, other', $html);
        $this->assertStringContainsString('Easiest: nothing to install', $html);
    }

    public function testReassuresNoClaudeAccountNeeded(): void
    {
        $html = strtolower($this->render());
        $this->assertStringContainsString('open standard', $html);
        $this->assertStringContainsString('claude account', $html);
    }

    public function testSignInOffShowsTheButtonAndNoAddressOrKeyInTheClaudePanel(): void
    {
        $claude = $this->panel($this->render(), 'claude');
        $this->assertStringContainsString('/wp-admin/admin-post.php" class="aied-signin-on">', $claude);
        $this->assertStringContainsString('name="action" value="ai_editor_divi5_oauth_toggle"', $claude);
        $this->assertStringContainsString('name="turn_on" value="1"', $claude);
        $this->assertStringContainsString('name="return_tab" value="connect"', $claude);
        $this->assertStringContainsString('name="assistant" value="claude"', $claude);
        $this->assertStringContainsString('Turn on sign-in', $claude);
        $this->assertStringNotContainsString('aied-connect-address', $claude);
        $this->assertStringNotContainsString('aied-open-claude', $claude, 'no link before there is an address to paste');
        $this->assertStringNotContainsString(self::KEY, $claude);
    }

    public function testSignInOnShowsTheAddressAndTheClaudeLink(): void
    {
        $claude = $this->panel($this->render(['oauth_on' => true, 'resource' => self::RESOURCE]), 'claude');
        $this->assertStringContainsString('<code class="aied-connect-address" id="aied-connect-address">' . self::RESOURCE . '</code>', $claude);
        // Anthropic documents a link that opens "Add custom connector" with the name and address filled in.
        $this->assertStringContainsString('id="aied-open-claude" href="https://claude.ai/customize/connectors?modal=add-custom-connector&connectorName=My%20Divi%20site&connectorUrl=https%3A%2F%2Facme.example%2Fwp-json%2Fai-editor-divi5%2Fv1%2Fmcp"', $claude);
        $this->assertStringContainsString('target="_blank" rel="noopener noreferrer"', $claude);
        $this->assertStringContainsString('(opens in a new tab)', $claude);
        $this->assertStringContainsString('Sign-in is on', $claude);
        $this->assertStringNotContainsString('aied-signin-on', $claude);
        $this->assertStringNotContainsString(self::KEY, $claude);
    }

    public function testClaudeStepsUseClaudesOwnLabels(): void
    {
        $claude = $this->panel($this->render(['oauth_on' => true]), 'claude');
        $this->assertStringContainsString('Customize → Connectors → “+ Add” → “Add custom connector”', $claude);
        $this->assertStringContainsString('Continue', $claude);
        $this->assertStringContainsString('Add', $claude);
        $this->assertStringContainsString('Organization settings → Connectors', $claude);
        $this->assertStringContainsString('menu names', $claude);
        $this->assertStringContainsString('press Allow', $claude);
    }

    public function testChatgptPanelLeadsWithTheConnectorAndKeepsTheActionAsALegacyRoute(): void
    {
        $panel = $this->fullPanel($this->render(['oauth_on' => true]), 'chatgpt');
        $this->assertStringContainsString(self::RESOURCE, $panel, 'the connector address');
        $this->assertStringContainsString('Developer mode', $panel);
        $this->assertStringContainsString('OAuth', $panel);
        $this->assertStringContainsString('not with the API key', $panel);
        $this->assertStringContainsString('public https', $panel);
        $this->assertStringNotContainsString(self::KEY, $panel, 'ChatGPT cannot send the key, so the panel never prints it');
        $this->assertStringContainsString('<details class="aied-legacy-route">', $panel);
        $this->assertStringContainsString('Older route', $panel);
        $this->assertStringContainsString('openapi.json', $panel, 'the legacy Action spec URL is still offered');
        $this->assertLessThan(strpos($panel, '<details'), strpos($panel, 'Developer mode'), 'the connector comes before the legacy route');
        $this->assertStringContainsString('not yet confirmed', strtolower($panel), 'untested claims are labelled as such');
    }

    public function testChatgptSignInOffShowsItsOwnButtonAndNoAddress(): void
    {
        $panel = $this->panel($this->render(), 'chatgpt');
        $this->assertStringContainsString('class="aied-signin-on"', $panel);
        $this->assertStringContainsString('name="assistant" value="chatgpt"', $panel);
        $this->assertStringNotContainsString(self::RESOURCE, $panel);
        $this->assertStringNotContainsString(self::KEY, $panel);
    }

    public function testANonHttpsSiteLeadsWithTheComputerRouteAndSaysWhy(): void
    {
        $html = $this->render(['https' => false]);
        $this->assertStringNotContainsString('Easiest: nothing to install', $html);
        $claude = $this->fullPanel($html, 'claude');
        $this->assertMatchesRegularExpression('/<details[^>]*open/', $claude);
        $this->assertLessThan(strpos($claude, 'aied-signin-on'), strpos($claude, '<details'), 'the computer route comes first');
        $this->assertStringContainsString('does not start with https', $claude);
        $this->assertStringContainsString('public https', $this->fullPanel($html, 'chatgpt'));
        $this->assertStringContainsString('cannot reach', $this->fullPanel($html, 'chatgpt'));
    }

    public function testAnHttpsSiteKeepsTheComputerRouteCollapsedBelow(): void
    {
        $claude = $this->fullPanel($this->render(), 'claude');
        $this->assertStringContainsString('<details class="aied-connect-computer">', $claude);
        $this->assertStringContainsString('My site is on my own computer, or has no https address', $claude);
        $this->assertLessThan(strpos($claude, '<details'), strpos($claude, 'aied-signin-on'));
    }

    public function testSnippetsAreTheOnesConnectClientsGives(): void
    {
        $clients = AdminPage::connectClients('https://acme.example', self::KEY);
        $html    = $this->render();
        foreach (['cursor', 'vscode', 'gemini', 'other', 'claude-code', 'claude'] as $id) {
            $this->assertStringContainsString(esc_html($clients[$id]['snippet']), $html, $id);
        }
    }

    public function testClaudeCodePanelSaysTheCommandHoldsTheKey(): void
    {
        $panel = $this->fullPanel($this->render(), 'claude-code');
        $this->assertStringContainsString('claude mcp add --transport http ai-editor-divi5 ' . self::RESOURCE, $panel);
        $this->assertStringContainsString('contains your key', $panel);
        $this->assertStringNotContainsString('&lt;KEY&gt;', $panel);
    }

    public function testMcpPanelsShowMergeWarning(): void
    {
        $this->assertStringContainsString('only the inner', strtolower($this->fullPanel($this->render(), 'cursor')));
    }

    public function testLinksToEachGuide(): void
    {
        $html = $this->render();
        $this->assertStringContainsString('/guides/connect-claude-to-divi-5', $this->fullPanel($html, 'claude'));
        $this->assertStringContainsString('/guides/connect-cursor-to-divi-5', $this->fullPanel($html, 'cursor'));
        $this->assertStringContainsString('/guides/connect-cursor-to-divi-5', $this->fullPanel($html, 'vscode'));
        $this->assertStringContainsString('/guides/connect-chatgpt-to-divi-5', $this->fullPanel($html, 'chatgpt'));
    }

    public function testClaudeComputerRouteExplainsNodeJsAndTheMacTroubleshooting(): void
    {
        $panel = $this->fullPanel($this->render(), 'claude');
        foreach (['Node.js', 'nodejs.org', 'npx', 'ENOENT', 'which npx', 'claude_desktop_config.json'] as $s) {
            $this->assertStringContainsString($s, $panel, $s);
        }
        $this->assertStringNotContainsString('&lt;MCP-URL&gt;', $panel, 'Claude Code has its own choice now');
    }

    public function testNodeNoteIsOnlyOnTheClaudePanel(): void
    {
        $html = $this->render();
        foreach (['cursor', 'vscode', 'gemini', 'other', 'chatgpt', 'claude-code'] as $id) {
            $this->assertStringNotContainsString('ENOENT', $this->fullPanel($html, $id), $id);
        }
    }

    public function testGeminiPanelShowsTheCommandWithoutTheJsonMergeWarning(): void
    {
        $panel = $this->fullPanel($this->render(), 'gemini');
        $this->assertStringContainsString('gemini mcp add --transport http', $panel);
        $this->assertStringContainsString(self::KEY, $panel);
        $this->assertStringNotContainsString('inner', strtolower($panel), 'a command is not merged into a config file');
    }

    public function testLocalSiteNoteLivesInClaudesComputerRoute(): void
    {
        $html   = $this->render();
        $claude = $this->fullPanel($html, 'claude');
        $this->assertStringContainsString('local site', strtolower($claude));
        $this->assertStringContainsString('--allow-http', $claude);
        $this->assertStringContainsString('Gemini CLI', $claude);
        $this->assertSame(1, substr_count($html, 'aied-local-note'), 'one note, not one per panel');
    }

    public function testSubfolderWarning(): void
    {
        $this->assertStringNotContainsString('subfolder', $this->render());
        $html = $this->render(['subfolder' => true]);
        $this->assertStringContainsString('Your site lives in a subfolder', $this->panel($html, 'claude'));
        $this->assertStringContainsString('Your site lives in a subfolder', $this->panel($html, 'chatgpt'));
    }

    public function testStatusStartsFromTheServerState(): void
    {
        $waiting = $this->render();
        $this->assertStringContainsString('data-state="waiting"', $waiting);
        $this->assertStringContainsString('id="aied-connect-status" role="status" aria-live="polite"', $waiting);
        $this->assertStringContainsString('Waiting for your assistant’s first request…', $waiting);
        $this->assertMatchesRegularExpression('/id="aied-connect-after"[^>]*hidden/', $waiting);

        $connected = $this->render(['last' => ['id' => 4, 'endpoint' => 'list_pages', 'client' => 'Claude Desktop', 'age' => 120]]);
        $this->assertStringContainsString('data-state="connected"', $connected);
        $this->assertStringContainsString('(list_pages, Claude Desktop)', $connected);
        $this->assertDoesNotMatchRegularExpression('/id="aied-connect-after"[^>]*hidden/', $connected);
    }

    public function testStatusCarriesTheBaselineForTheScript(): void
    {
        $html = $this->render(['baseline' => ['row_id' => 9, 'row_ts' => 1700000000, 'families' => [str_repeat('a', 32)]]]);
        $this->assertStringContainsString('data-baseline="' . esc_attr(json_encode(['row_id' => 9, 'row_ts' => 1700000000, 'families' => [str_repeat('a', 32)]])) . '"', $html);
    }

    public function testEverythingFromTheContextIsEscaped(): void
    {
        $html = $this->render(['last' => ['id' => 1, 'endpoint' => '<b>x</b>', 'client' => '<script>alert(1)</script>', 'age' => 5], 'oauth_on' => true, 'resource' => 'https://acme.example/"><script>']);
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringNotContainsString('<b>x</b>', $html);
    }

    public function testTestConnectionBlockKeepsItsIdsAndCarriesTheKey(): void
    {
        $html  = $this->render();
        $start = strpos($html, 'id="aied-test-connection"');
        $this->assertNotFalse($start);
        $block = substr($html, $start, 1200);
        $this->assertStringContainsString('id="aied-test-connection-btn"', $block);
        $this->assertStringContainsString('id="aied-test-result"', $block);
        $this->assertStringContainsString('id="aied-api-key" data-key="' . self::KEY . '" hidden', $block);
        $this->assertSame(1, substr_count($html, 'id="aied-api-key"'));
    }

    public function testAfterConnectOffersAPromptAndTheDashboard(): void
    {
        $html  = $this->render();
        $start = strpos($html, 'id="aied-connect-after"');
        $this->assertNotFalse($start);
        $this->assertStringContainsString('tab=dashboard', substr($html, $start, 800));
        $this->assertStringContainsString('List my Divi pages', $html);
    }

    public function testRenderReadsNoWordPressStateForContextValues(): void
    {
        $src = (string) file_get_contents(__DIR__ . '/../wp-plugin/src/ConnectScreen.php');
        $render = substr($src, (int) strpos($src, 'public static function render('));
        foreach (['ApiKey::', 'OAuthSettings::', 'OAuthRuntime::', 'UsageTracker::latestSuccess', 'get_site_url', '$_GET'] as $call) {
            $this->assertStringNotContainsString($call, $render, $call);
        }
    }
}
