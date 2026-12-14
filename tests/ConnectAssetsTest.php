<?php

declare(strict_types=1);

namespace Divi5Validator\Tests;

use AiEditorDivi5\WP\AdminPage;
use AiEditorDivi5\WP\ConnectScreen;
use Divi5Validator\Tests\Support\FakeUsageDb;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/AdminFormShims.php';
require_once __DIR__ . '/StudioScreenShims.php';
require_once __DIR__ . '/../wp-plugin/src/AdminPage.php';
require_once __DIR__ . '/../wp-plugin/src/ConnectScreen.php';

/**
 * The Connect screen's script: loaded on the Connect tab only (and on the default tab while no request was ever
 * recorded), localised with every word it writes, and kept free of markup building and remote calls.
 */
final class ConnectAssetsTest extends TestCase
{
    private const HOOK = 'toplevel_page_ai-editor-divi5';

    protected function setUp(): void
    {
        $GLOBALS['__enqueued']   = [];
        $GLOBALS['__wp_filters'] = [];
        $GLOBALS['__wp_caps']    = [ 'manage_options' => true ];
        $_GET                    = [];
    }

    protected function tearDown(): void
    {
        $_GET = [];
        $GLOBALS['wpdb'] = null;
        unset( $GLOBALS['__enqueued'], $GLOBALS['__wp_caps'] );
    }

    private function src( string $rel ): string
    {
        return (string) file_get_contents( __DIR__ . '/../wp-plugin/' . $rel );
    }

    /** @return array{0:bool,1:int} whether the script loaded, and how many times the database was asked */
    private function enqueueFor( array $get, int $total ): array
    {
        $GLOBALS['__enqueued'] = [];
        $db                    = new FakeUsageDb( $total );
        $GLOBALS['wpdb']       = $db;
        $_GET                  = $get;
        ( new AdminPage() )->enqueueAssets( self::HOOK );

        return [ isset( $GLOBALS['__enqueued']['script'][ ConnectScreen::HANDLE ] ), $db->queries ];
    }

    public function testTheScriptLoadsOnTheConnectTab(): void
    {
        [ $loaded ] = $this->enqueueFor( [ 'tab' => 'connect' ], 5 );
        $this->assertTrue( $loaded );
        $enq = $GLOBALS['__enqueued'];
        $this->assertStringEndsWith( 'assets/connect-core.js', $enq['script'][ ConnectScreen::CORE_HANDLE ]['src'] );
        $this->assertStringEndsWith( 'assets/connect.js', $enq['script'][ ConnectScreen::HANDLE ]['src'] );
        $this->assertContains( ConnectScreen::CORE_HANDLE, $enq['script'][ ConnectScreen::HANDLE ]['deps'] );
        $this->assertContains( 'ai-editor-divi5-admin', $enq['script'][ ConnectScreen::HANDLE ]['deps'], 'the Test connection script is revealed first' );
        $this->assertArrayHasKey( 'aiedConnect', $enq['localize'][ ConnectScreen::HANDLE ] );
    }

    public function testNoOtherTabLoadsIt(): void
    {
        foreach ( [ 'dashboard', 'features', 'settings', 'studio', 'nonsense-but-defaults-to-dashboard-when-connected' ] as $tab ) {
            [ $loaded ] = $this->enqueueFor( [ 'tab' => $tab ], 5 );
            $this->assertFalse( $loaded, $tab );
        }
    }

    public function testTheDefaultTabLoadsItWhileNoRequestWasEverRecorded(): void
    {
        // No tab in the address: the default is Connect until a request exists, so a new user gets the script.
        [ $loaded, $queries ] = $this->enqueueFor( [], 0 );
        $this->assertTrue( $loaded );
        $this->assertGreaterThan( 0, $queries );

        // An unknown tab falls back to the same default.
        [ $loaded ] = $this->enqueueFor( [ 'tab' => 'nonsense' ], 0 );
        $this->assertTrue( $loaded );

        // After a first request the default is the Dashboard: no script.
        [ $loaded ] = $this->enqueueFor( [], 7 );
        $this->assertFalse( $loaded );
    }

    public function testANamedTabNeverTouchesTheDatabaseToDecide(): void
    {
        [ , $queries ] = $this->enqueueFor( [ 'tab' => 'connect' ], 0 );
        $this->assertSame( 0, $queries );
        [ , $queries ] = $this->enqueueFor( [ 'tab' => 'settings' ], 0 );
        $this->assertSame( 0, $queries );
    }

    public function testIsConnectTabIsPureAndLazy(): void
    {
        $tabs   = [ 'connect', 'dashboard', 'features', 'studio', 'settings', 'extra' ];
        $never  = static function (): bool { throw new \LogicException( 'asked although the address decides' ); };
        $_GET   = [ 'tab' => 'connect' ];
        $this->assertTrue( AdminPage::isConnectTab( $tabs, $never ) );
        $_GET = [ 'tab' => 'extra' ];
        $this->assertFalse( AdminPage::isConnectTab( $tabs, $never ) );
        $_GET = [];
        $this->assertTrue( AdminPage::isConnectTab( $tabs, static fn (): bool => false ) );
        $this->assertFalse( AdminPage::isConnectTab( $tabs, static fn (): bool => true ) );
        $_GET = [ 'tab' => [ 'connect' ] ];
        $this->assertTrue( AdminPage::isConnectTab( $tabs, static fn (): bool => false ), 'an array value is no tab: the default decides' );
    }

    public function testConfigCarriesTheNonceAjaxUrlAndEveryWordTheScriptWrites(): void
    {
        $cfg = ConnectScreen::config();
        $this->assertSame( 'nonce-for-ai_editor_divi5_connect_status', $cfg['nonce'] );
        $this->assertStringEndsWith( 'admin-ajax.php', $cfg['ajaxUrl'] );
        // Every i18n key the two scripts read must exist and be a non-empty string.
        $js = $this->src( 'assets/connect.js' ) . $this->src( 'assets/connect-core.js' );
        preg_match_all( '/\bt\.(\w+)|i18n\.(\w+)/', $js, $m );
        $keys = array_unique( array_filter( array_merge( $m[1], $m[2] ) ) );
        $this->assertNotEmpty( $keys );
        foreach ( $keys as $key ) {
            $this->assertArrayHasKey( $key, $cfg['i18n'], $key );
            $this->assertIsString( $cfg['i18n'][ $key ] );
            $this->assertNotSame( '', $cfg['i18n'][ $key ], $key );
        }
        foreach ( [ 'waiting', 'waitingSub', 'signedIn', 'connected', 'connectedSub', 'unknownAssistant', 'stopped', 'expired', 'dotConnected' ] as $key ) {
            $this->assertArrayHasKey( $key, $cfg['i18n'], $key );
        }
        $this->assertArrayNotHasKey( 'baseline', $cfg, 'the baseline travels on the status element, next to its state' );
    }

    public function testTheAdminScriptTakesItsWordsFromTheServer(): void
    {
        $GLOBALS['__enqueued'] = [];
        $GLOBALS['wpdb']       = new FakeUsageDb( 1 );
        $_GET                  = [ 'tab' => 'settings' ];
        ( new AdminPage() )->enqueueAssets( self::HOOK );
        $i18n = $GLOBALS['__enqueued']['localize']['ai-editor-divi5-admin']['aiedAdminConfig']['i18n'];
        foreach ( [ 'copied', 'show', 'hide' ] as $key ) {
            $this->assertArrayHasKey( $key, $i18n, $key );
        }
        $js = $this->src( 'assets/admin.js' );
        foreach ( [ "'Copied!'", "'Show'", "'Hide'" ] as $literal ) {
            $this->assertSame( 1, substr_count( $js, $literal ), $literal . ' appears once, as the fallback of word()' );
            $this->assertMatchesRegularExpression( '/word\(\'\w+\', ' . preg_quote( $literal, '/' ) . '\)/', $js );
        }
    }

    public function testTheHelperLineIsNotServerRenderedBecauseItIsOnlyTrueWithTheScript(): void
    {
        $ctx = [
            'assistant' => 'claude', 'clients' => AdminPage::connectClients( 'https://acme.example', 'k' ), 'oauth_on' => false,
            'https' => true, 'subfolder' => false, 'resource' => 'https://acme.example/mcp', 'key' => 'k', 'last' => null,
            'baseline' => [ 'row_id' => 0, 'row_ts' => 0, 'families' => [] ], 'self_url' => '',
        ];
        ob_start();
        ConnectScreen::render( $ctx );
        $html = (string) ob_get_clean();
        $this->assertStringContainsString( 'Waiting for your assistant’s first request…', $html );
        $this->assertStringNotContainsString( ConnectScreen::statusTexts()['waitingSub'], $html );
        $this->assertStringContainsString( 'id="aied-connect-status-line"', $html );
        $this->assertSame( ConnectScreen::statusTexts()['waitingSub'], ConnectScreen::config()['i18n']['waitingSub'] );
    }

    public function testTheScriptsBuildNoMarkupAndMakeNoRemoteCalls(): void
    {
        foreach ( [ 'assets/connect.js', 'assets/connect-core.js' ] as $f ) {
            $js = $this->src( $f );
            foreach ( [ 'innerHTML', 'outerHTML', 'insertAdjacentHTML', 'document.write', 'eval(', 'new Function', 'createContextualFragment', 'dangerouslySet' ] as $bad ) {
                $this->assertStringNotContainsString( $bad, $js, $f . ': ' . $bad );
            }
            $this->assertDoesNotMatchRegularExpression( '#https?://#i', preg_replace( '#^\s*(//|\*|/\*).*$#m', '', $js ), $f . ': no address in code' );
        }
        $js = $this->src( 'assets/connect.js' );
        $this->assertStringContainsString( "credentials: 'same-origin'", $js );
        $this->assertStringContainsString( 'cfg.ajaxUrl', $js );
        $this->assertStringContainsString( "'since_ts'", $js, 'without it the server calls any existing row new' );
    }

    public function testNoStringLiteralShownToThePersonIsHardCodedInTheScript(): void
    {
        // The only text the script writes goes through setText() / cfg.i18n. Catch a literal assigned to textContent.
        $js = $this->src( 'assets/connect.js' );
        $this->assertDoesNotMatchRegularExpression( '/textContent\s*=\s*[\'"]/', $js );
        $this->assertDoesNotMatchRegularExpression( '/setText\([^,]+,\s*[\'"][^\'"]/', $js );
    }

    public function testTheDeadSixTabCardStylesAreGone(): void
    {
        foreach ( [ 'assets/admin.css', 'assets/admin.js' ] as $f ) {
            $this->assertStringNotContainsString( 'aied-llm-', $this->src( $f ), $f );
            $this->assertStringNotContainsString( 'aied-last-request', $this->src( $f ), $f );
        }
    }

    public function testEveryConnectClassTheMarkupUsesHasARuleOrIsJustAHook(): void
    {
        $css  = $this->src( 'assets/admin.css' );
        foreach ( [ 'aied-connect-choices', 'aied-choice', 'aied-choice.is-on', 'aied-subchoice', 'aied-connect-status', 'aied-connect-status__icon', 'aied-nav__dot--ok', 'aied-nav__dot--wait', 'aied-connect-step__num', 'aied-connect-address' ] as $class ) {
            $this->assertStringContainsString( '.' . $class, $css, $class );
        }
        $this->assertStringContainsString( 'prefers-reduced-motion', $css );
        $this->assertMatchesRegularExpression( '/@media \(max-width: 760px\)[^}]*\.aied-connect-choices \{ grid-template-columns: repeat\(2/', $css );
        $this->assertMatchesRegularExpression( '/@media \(max-width: 420px\)[\s\S]*?\.aied-connect-choices \{ grid-template-columns: minmax\(0, 1fr\)/', $css );
    }
}
