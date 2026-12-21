<?php

declare(strict_types=1);

namespace Divi5Validator\Tests;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../wp-plugin/src/AddOnNote.php';

class ProCardTest extends TestCase
{
    private function admin(): string
    {
        return (string) file_get_contents(dirname(__DIR__) . '/wp-plugin/src/AdminPage.php');
    }

    public function testCardIsRenderedOnlyFromTheDashboardView(): void
    {
        $src = $this->admin();
        $this->assertSame(1, substr_count($src, '$this->proCard()'), 'proCard() must be called exactly once');
        $start = strpos($src, 'private function viewDashboard()');
        $this->assertNotFalse($start);
        $end   = strpos($src, 'private function ', (int) $start + 10);
        $body  = substr($src, (int) $start, ($end === false ? strlen($src) : $end) - (int) $start);
        $this->assertStringContainsString('$this->proCard()', $body, 'the card belongs to the Dashboard tab only');
    }

    public function testDismissIsPerUserNonceProtectedAndPermanent(): void
    {
        $src = $this->admin();
        $this->assertStringContainsString("admin_post_ai_editor_divi5_dismiss_pro_card", $src);
        $this->assertStringContainsString("guard('ai_editor_divi5_dismiss_pro_card')", $src);
        $this->assertStringContainsString("update_user_meta", $src);
        $this->assertStringContainsString("AddOnNote::META", $src);
        $this->assertStringContainsString("AddOnNote::done()", $src);
        $this->assertStringContainsString("wp_nonce_field( 'ai_editor_divi5_dismiss_pro_card' )", $src);
    }

    public function testUninstallRemovesTheDismissalMeta(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__) . '/wp-plugin/uninstall.php');
        $this->assertStringContainsString("delete_metadata( 'user', 0, 'aied_pro_card_dismissed', '', true )", $src, 'the old flag of earlier versions');
        $this->assertStringContainsString("delete_metadata( 'user', 0, AiEditorDivi5\\WP\\AddOnNote::META, '', true )", $src);
    }

    public function testCopyDoesNotImplyTheFreePluginIsLimited(): void
    {
        $src = $this->admin();
        $this->assertStringNotContainsString('Want live stock photos?', $src, 'the stale text is gone');
        $this->assertStringNotContainsString('coming later', $src);
        // The card must not advertise remote-admin-style tools (WordPress.org review, fix round 1).
        foreach (['front page', 'menu setup', 'site tools', 'site-level'] as $bad) {
            $this->assertStringNotContainsStringIgnoringCase($bad, $src, "AdminPage must not advertise “{$bad}”");
        }
        foreach (['unlock', 'locked', 'trial', 'limited', 'upgrade now', 'only in pro', 'included with pro', 'free version'] as $bad) {
            $this->assertStringNotContainsStringIgnoringCase($bad, $src, "AdminPage must not contain “{$bad}”");
        }
    }

    /** The nine approved texts: [variant => [title, body]]. */
    private const COPY = [
        'shop'       => [ 'Changing prices or products?', 'The Pro add-on can create products as drafts, edit existing ones, and change regular prices across a category or a filter. You see before and after first, and recent changes can be undone.' ],
        'fields'     => [ 'Filling in custom fields?', 'The Pro add-on can write custom field values for you, for field keys your site already uses, with a preview and undo.' ],
        'components' => [ 'Editing a Divi Component?', 'The Pro add-on can change an existing Component and shows you where it appears first. Undo is included.' ],
        'text'       => [ 'Same change on many pages?', 'The Pro add-on can find and replace text across your site in one previewed, undoable step.' ],
        'menu'       => [ 'Want a mega menu?', 'The Pro add-on can turn your header menu into a mega menu with 14 layouts, and you can edit the result in Divi.' ],
        'styles'     => [ 'Your colours and fonts', 'The Pro add-on can create and change global colours, variables and presets for you, with undo.' ],
        'edited'     => [ 'Several pages, one look', "You've edited several pages. The Pro add-on can move all of them to a new design in one step, with a preview first. Recent changes can be undone." ],
        'created'    => [ 'Building a whole site?', "You've created several pages. The Pro add-on can build a multi-page site as drafts you can review before anything goes live. Recent steps can be undone." ],
        'default'    => [ 'Restyle a whole site in one step', 'The Pro add-on switches a page, or up to 25 pages at once, to another design. You see a preview first, and recent changes can be undone. It can also build a multi-page site as drafts and add a mega menu to your header.' ],
    ];

    private function cardRegion(): string
    {
        $src = $this->admin();
        $fn  = strpos($src, 'private function proCard()');
        $this->assertNotFalse($fn);
        $start = (int) strrpos(substr($src, 0, (int) $fn), '/**');
        $next  = strpos($src, 'private function ', (int) $fn + 10);

        return substr($src, $start, ($next === false ? strlen($src) : $next) - $start);
    }

    public function testLaterIsPerUserNonceProtected(): void
    {
        $src = $this->admin();
        $this->assertStringContainsString('admin_post_ai_editor_divi5_pro_card_later', $src);
        $this->assertStringContainsString("guard('ai_editor_divi5_pro_card_later')", $src);
        $this->assertStringContainsString("wp_nonce_field( 'ai_editor_divi5_pro_card_later' )", $src);
    }

    public function testTamperedVariantIsDropped(): void
    {
        $src   = $this->admin();
        $start = strpos($src, 'public function handleProCardLater()');
        $this->assertNotFalse($start);
        $body = substr($src, (int) $start, 700);
        $this->assertStringContainsString('AddOnNote::isVariant(', $body);
        $this->assertStringContainsString('AddOnNote::later(', $body);
    }

    public function testTheChooserDecidesWhetherTheCardShows(): void
    {
        $card = $this->cardRegion();
        $this->assertStringContainsString('AddOnNote::choose(', $card);
        $this->assertStringContainsString('AddOnSignals::gather()', $card);
        $this->assertMatchesRegularExpression('/null === \$variant\s*\)\s*\{\s*return;/', $card);
    }

    public function testASnoozedOrDismissedCardNeverReadsTheUsageLog(): void
    {
        $card = $this->cardRegion();
        $hide = strpos($card, 'AddOnNote::hidden(');
        $read = strpos($card, 'AddOnSignals::gather()');
        $this->assertNotFalse($hide, 'proCard() asks AddOnNote::hidden() first');
        $this->assertNotFalse($read);
        $this->assertLessThan($read, $hide, 'the stored choice is checked before any signal is gathered');
    }

    public function testUndoIsOnlyPromisedForRecentChanges(): void
    {
        $card = $this->cardRegion();
        foreach (['each change can be undone', 'every change can be undone', 'Every step can be undone', 'undo afterwards'] as $absolute) {
            $this->assertStringNotContainsString($absolute, $card, "Pro keeps the last 20 steps: “{$absolute}” promises more than that");
        }
    }

    public function testEveryVariantHasItsApprovedWording(): void
    {
        $src = $this->admin();
        $this->assertSame(\AiEditorDivi5\WP\AddOnNote::VARIANTS, array_keys(self::COPY), 'one text per variant');
        foreach (self::COPY as $variant => [$title, $body]) {
            foreach ([$title, $body] as $text) {
                $this->assertStringContainsString("__( '" . addcslashes($text, "'") . "', 'jhmg-ai-editor-for-divi-5' )", $src, "{$variant}: {$text}");
            }
        }
        foreach (['See what the Pro add-on does', 'Maybe later', "Don't ask again"] as $label) {
            $this->assertStringContainsString(addcslashes($label, "'"), $src, $label);
        }
    }

    public function testNoVariantUsesBannedWording(): void
    {
        $card = $this->cardRegion();
        foreach (['upgrade', 'unlock', 'premium', 'minutes', 'trial', 'limited', 'locked', 'free version', 'licence', 'license', 'coming later'] as $bad) {
            $this->assertStringNotContainsStringIgnoringCase($bad, $card, "the card must not say “{$bad}”");
        }
        $this->assertDoesNotMatchRegularExpression('/[$£€]\s?\d|\d\s?(USD|EUR)\b/', $card, 'no price');
        foreach (explode("\n", $card) as $line) {
            if (preg_match('/\bPro\b/', $line)) {
                $this->assertStringContainsString('Pro add-on', $line);
            }
        }
        foreach (self::COPY as [$title, $body]) {
            $this->assertDoesNotMatchRegularExpression('/\bPro\b(?! add-on)/', $title . ' ' . $body);
        }
    }

    public function testNoOtherScreenOrToolMentionsThePro(): void
    {
        $root = dirname(__DIR__) . '/wp-plugin';
        $hits = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            $p = $f->getPathname();
            if (!$f->isFile() || str_contains($p, '/validator/') || str_ends_with($p, 'readme.txt') || str_ends_with($p, 'AdminPage.php')) {
                continue;
            }
            if (preg_match('/divi5lab\.com|\bPro add-on\b|\bPro version\b/i', (string) file_get_contents($p), $m)) {
                // the plugin header may carry the Plugin URI
                if (!str_ends_with($p, 'jhmg-ai-editor-for-divi-5.php')) {
                    $hits[] = substr($p, strlen($root) + 1) . " ({$m[0]})";
                }
            }
        }
        $this->assertSame([], $hits, 'the Pro add-on may be mentioned only in AdminPage.php (the one card), the readme and the header');
    }
}
