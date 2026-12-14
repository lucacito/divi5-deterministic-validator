<?php

declare(strict_types=1);

namespace Divi5Validator\Tests;

use AiEditorDivi5\WP\AdminPage;
use AiEditorDivi5\WP\ConnectScreen;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/AdminFormShims.php';
require_once __DIR__ . '/../wp-plugin/src/AdminPage.php';
require_once __DIR__ . '/../wp-plugin/src/ConnectScreen.php';

/** Admin markup hygiene a reviewer reads first: no inline handlers, no silenced escaping, no hosted-service wording. */
class AdminMarkupTest extends TestCase
{
    private function src(string $rel): string
    {
        return (string) file_get_contents(__DIR__ . '/../wp-plugin/' . $rel);
    }

    public function testNoInlineEventHandlersInAdminMarkup(): void
    {
        $this->assertDoesNotMatchRegularExpression('/\son(click|submit|change|load)\s*=/i', $this->src('src/AdminPage.php'));
    }

    public function testConfirmsUseADataAttributeHandledByAdminJs(): void
    {
        $php = $this->src('src/AdminPage.php');
        $this->assertSame(2, substr_count($php, 'data-confirm="<?php echo esc_attr__('), 'Regenerate and Restore both ask first');
        $js = $this->src('assets/admin.js');
        $this->assertStringContainsString("addEventListener('submit'", $js);
        $this->assertStringContainsString("getAttribute('data-confirm')", $js);
        $this->assertStringContainsString('window.confirm(', $js);
        $this->assertStringContainsString('preventDefault()', $js);
    }

    public function testConnectStepsAreEscapedNotSilenced(): void
    {
        $php = $this->src('src/AdminPage.php');
        $this->assertStringContainsString("wp_kses( \$step, [ 'code' => [] ] )", $this->src('src/ConnectScreen.php'));
        foreach (['src/AdminPage.php', 'src/ConnectScreen.php', 'src/OAuthAdmin.php'] as $f) {
            $this->assertStringNotContainsString('OutputNotEscaped', $this->src($f), $f . ': no escaping check is silenced');
        }
        $this->assertStringNotContainsString('connectPanelBody', $php, 'the admin page renders no connect steps any more');
    }

    public function testStepTextIsUnchangedAndOnlyCodeSpansSurvive(): void
    {
        $html = (function (): string {
            ob_start();
            ConnectScreen::render([
                'assistant' => 'cursor',
                'clients'   => AdminPage::connectClients('https://acme.example', 'sk-test-abc123'),
                'oauth_on'  => false,
                'https'     => true,
                'resource'  => 'https://acme.example/wp-json/ai-editor-divi5/v1/mcp',
                'key'       => 'sk-test-abc123',
                'last'      => null,
                'baseline'  => ['row_id' => 0, 'row_ts' => 0, 'families' => []],
                'self_url'  => 'https://acme.example/wp-admin/admin.php?page=ai-editor-divi5&tab=connect',
            ]);
            return (string) ob_get_clean();
        })();
        $this->assertStringContainsString('<code>.cursor/mcp.json</code>', $html);
        $this->assertStringContainsString('claude mcp add --transport http ai-editor-divi5 https://acme.example/wp-json/ai-editor-divi5/v1/mcp --header &quot;Authorization: Bearer sk-test-abc123&quot;', $html);
        $this->assertStringNotContainsString('<script', $html);
    }

    public function testNoHostedServiceWordingInTheAdminUi(): void
    {
        foreach (['src/AdminPage.php', 'assets/admin.css', 'assets/admin.js'] as $f) {
            $this->assertStringNotContainsStringIgnoringCase('saas', $this->src($f), $f);
        }
    }
}
