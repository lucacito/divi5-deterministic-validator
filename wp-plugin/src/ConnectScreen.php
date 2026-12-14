<?php

declare(strict_types=1);

namespace AiEditorDivi5\WP;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * The Connect tab: a guided screen that walks a new user through connecting one AI assistant, then watches for its
 * first request. Step 1 picks the assistant (kept in the address as `assistant`), step 2 shows that assistant's steps,
 * step 3 shows the connection status and Test connection.
 *
 * context() gathers the WordPress state; render() only prints what the context carries, so it is tested with a
 * synthetic context. Every panel is printed and none is hidden by the server: without JavaScript the whole screen
 * reads top to bottom; the script hides the panels that were not chosen.
 *
 * The "Open Claude's connector settings" button pre-fills Claude's "Add custom connector" window with a name and this
 * site's address. The link format (`modal=add-custom-connector`, `connectorName`, `connectorUrl` percent-encoded) is
 * documented by Anthropic on claude.com, page docs/connectors/building/directory-vs-custom, section "Custom connector
 * install link" (read 2026-12-14). It only fills the form: the person still checks the values and presses Add.
 */
final class ConnectScreen
{
    /** Every assistant the screen has a panel for, in panel order. */
    public const ASSISTANTS = [ 'claude', 'chatgpt', 'claude-code', 'cursor', 'vscode', 'gemini', 'other' ];

    /** The `assistant` value from the address: one of ASSISTANTS, anything else is Claude. */
    public static function assistant( mixed $raw ): string
    {
        return is_string( $raw ) && in_array( $raw, self::ASSISTANTS, true ) ? $raw : 'claude';
    }

    /** The step-1 choice an assistant belongs to: claude, chatgpt, claude-code, or other (cursor, vscode, gemini, other). */
    public static function group( string $assistant ): string
    {
        return in_array( $assistant, [ 'claude', 'chatgpt', 'claude-code' ], true ) ? $assistant : 'other';
    }

    /**
     * The status line's words, for this screen and for the script that updates it (%s placeholders as named).
     *
     * @return array<string,string>
     */
    public static function statusTexts(): array
    {
        return [
            'waiting'          => __( 'Waiting for your assistant’s first request…', 'jhmg-ai-editor-for-divi-5' ),
            'waitingSub'       => __( 'This page checks every few seconds. You can leave it open.', 'jhmg-ai-editor-for-divi-5' ),
            /* translators: %s: the name of the app that signed in, such as "Claude" */
            'signedIn'         => __( '%s has signed in. Now ask it to list your Divi pages.', 'jhmg-ai-editor-for-divi-5' ),
            'connected'        => __( 'Connected', 'jhmg-ai-editor-for-divi-5' ),
            /* translators: 1: the assistant's name; 2: the action it ran, such as "list_divi_pages" */
            'connectedSub'     => __( '%1$s ran %2$s a few seconds ago.', 'jhmg-ai-editor-for-divi-5' ),
            'unknownAssistant' => __( 'Your assistant', 'jhmg-ai-editor-for-divi-5' ),
            'stopped'          => __( 'Still nothing. Press Test connection.', 'jhmg-ai-editor-for-divi-5' ),
            'expired'          => __( 'This page could not check any more. Reload it, or press Test connection.', 'jhmg-ai-editor-for-divi-5' ),
        ];
    }

    /** Handle of the script that switches panels and watches for the first request. */
    public const HANDLE = 'ai-editor-divi5-connect';

    /** Handle of its pure part (no DOM), tested by scripts/test-connect-ui.cjs. */
    public const CORE_HANDLE = 'ai-editor-divi5-connect-core';

    /** The poll's nonce action (checked by AdminPage::handleConnectStatus). */
    public const NONCE_ACTION = 'ai_editor_divi5_connect_status';

    /**
     * The data the script needs: where to ask, the nonce and every word it writes. Plain data: the script writes it
     * with textContent and never as markup. The baseline is not here: it sits on the status element, next to the state
     * it belongs to.
     *
     * @return array<string,mixed>
     */
    public static function config(): array
    {
        return [
            'ajaxUrl' => admin_url( 'admin-ajax.php' ),
            'nonce'   => wp_create_nonce( self::NONCE_ACTION ),
            'i18n'    => self::statusTexts() + [
                'dotConnected' => __( 'connected', 'jhmg-ai-editor-for-divi-5' ),
            ],
        ];
    }

    /** Loads the Connect screen's script (its pure part first) and hands it its data. Only the Connect tab calls this. */
    public static function enqueue(): void
    {
        $base = plugin_dir_url( AI_EDITOR_DIVI5_FILE ) . 'assets/';
        wp_enqueue_script( self::CORE_HANDLE, $base . 'connect-core.js', [], AI_EDITOR_DIVI5_VERSION, true );
        wp_enqueue_script( self::HANDLE, $base . 'connect.js', [ self::CORE_HANDLE, 'ai-editor-divi5-admin' ], AI_EDITOR_DIVI5_VERSION, true );
        wp_localize_script( self::HANDLE, 'aiedConnect', self::config() );
    }

    /**
     * The "where does it go" steps of the clients that use a setup snippet. HTML-safe list items; inline code is
     * escaped here.
     *
     * @return list<string>
     */
    public static function clientSteps( string $id ): array
    {
        $code = static fn( string $s ): string => '<code>' . esc_html( $s ) . '</code>';
        switch ( $id ) {
            case 'claude':
                return [
                    esc_html__( 'Claude Desktop needs Node.js (free, from nodejs.org: choose the LTS version). It reaches your site through a small helper, mcp-remote, which runs on Node.js. Claude Code does not need it.', 'jhmg-ai-editor-for-divi-5' ),
                    esc_html__( 'Claude Desktop: open your config file —', 'jhmg-ai-editor-for-divi-5' ) . ' '
                        . $code( '~/Library/Application Support/Claude/claude_desktop_config.json' ) . ' '
                        . esc_html__( '(macOS) or', 'jhmg-ai-editor-for-divi-5' ) . ' '
                        . $code( '%APPDATA%\\Claude\\claude_desktop_config.json' ) . ' ' . esc_html__( '(Windows).', 'jhmg-ai-editor-for-divi-5' ),
                    esc_html__( 'Paste the snippet below, then fully quit and relaunch Claude Desktop (not just close the window).', 'jhmg-ai-editor-for-divi-5' ),
                ];
            case 'cursor':
                return [
                    esc_html__( 'Open Cursor Settings → MCP (or edit', 'jhmg-ai-editor-for-divi-5' ) . ' ' . $code( '.cursor/mcp.json' ) . ' ' . esc_html__( 'in your project).', 'jhmg-ai-editor-for-divi-5' ),
                    esc_html__( 'Add the snippet below, then use Cursor’s agent mode — plain chat mode will not call the tools.', 'jhmg-ai-editor-for-divi-5' ),
                ];
            case 'vscode':
                return [
                    esc_html__( 'Open Settings → Copilot → MCP Servers (search “MCP” if the path has moved).', 'jhmg-ai-editor-for-divi-5' ),
                    esc_html__( 'Add the snippet below, then use Copilot’s agent mode — standard chat mode will not reach the plugin.', 'jhmg-ai-editor-for-divi-5' ),
                ];
            case 'gemini':
                return [
                    esc_html__( 'Install Gemini CLI if you have not already, then run the command below in a terminal. It saves the connection for you, so there is no file to edit.', 'jhmg-ai-editor-for-divi-5' ),
                    esc_html__( 'Start Gemini CLI and ask it to list your Divi 5 pages to check that it is connected.', 'jhmg-ai-editor-for-divi-5' ),
                ];
            case 'other':
            default:
                return [
                    esc_html__( 'Add the snippet below to your assistant’s MCP configuration.', 'jhmg-ai-editor-for-divi-5' ),
                    esc_html__( 'Works with Windsurf and any client that supports MCP Streamable HTTP.', 'jhmg-ai-editor-for-divi-5' ),
                ];
        }
    }

    /**
     * The live sign-in grants as connected-app rows, or none while the sign-in is off.
     *
     * @return list<array{family:string,app:string,user:string,since:int}>
     */
    public static function grants(): array
    {
        if ( ! OAuthSettings::enabled() ) {
            return [];
        }

        return OAuthAdmin::rows(
            OAuthRuntime::store()->liveGrants( time(), ConnectStatus::MAX_FAMILIES ),
            static function ( string $id ): string {
                $client = OAuthRuntime::clients()->get( $id );

                return null === $client ? '' : $client['name'];
            },
            static function ( int $id ): string {
                $u = get_userdata( $id );

                return false === $u ? '' : (string) $u->display_name;
            }
        );
    }

    /** @return array<string,mixed> Everything render() prints, read from WordPress. */
    public static function context(): array
    {
        $key  = ApiKey::get();
        $cfg  = OAuthRuntime::config();
        $last = UsageTracker::latestSuccess();
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- a display choice, checked against a fixed list.
        $raw = isset( $_GET['assistant'] ) && is_string( $_GET['assistant'] ) ? sanitize_key( wp_unslash( $_GET['assistant'] ) ) : '';

        return [
            'assistant' => self::assistant( $raw ),
            'clients'   => AdminPage::connectClients( rtrim( get_site_url(), '/' ), $key ),
            'oauth_on'  => OAuthSettings::enabled(),
            'https'     => 0 === strpos( $cfg->issuer, 'https://' ),
            'subfolder' => '' !== $cfg->homePath,
            'resource'  => $cfg->resource,
            'key'       => $key,
            'last'      => $last,
            'baseline'  => ConnectStatus::baseline( $last, self::grants() ),
            'self_url'  => admin_url( 'admin.php?page=ai-editor-divi5&tab=connect' ),
        ];
    }

    /** @param array<string,mixed> $ctx see context() */
    public static function render( array $ctx ): void
    {
        $assistant = self::assistant( $ctx['assistant'] ?? '' );
        $group     = self::group( $assistant );
        $sub       = 'other' === $group ? $assistant : 'cursor';
        $https     = ! empty( $ctx['https'] );
        $choices   = [
            'claude'      => [ __( 'Claude', 'jhmg-ai-editor-for-divi-5' ), __( 'claude.ai or the desktop app', 'jhmg-ai-editor-for-divi-5' ) ],
            'chatgpt'     => [ __( 'ChatGPT', 'jhmg-ai-editor-for-divi-5' ), __( 'Paid plan with Developer mode', 'jhmg-ai-editor-for-divi-5' ) ],
            'claude-code' => [ __( 'Claude Code', 'jhmg-ai-editor-for-divi-5' ), __( 'One command in a terminal', 'jhmg-ai-editor-for-divi-5' ) ],
            'other'       => [ __( 'Cursor, VS Code, Gemini, other', 'jhmg-ai-editor-for-divi-5' ), __( 'Paste one setup snippet', 'jhmg-ai-editor-for-divi-5' ) ],
        ];
        $others = [
            'cursor' => __( 'Cursor', 'jhmg-ai-editor-for-divi-5' ),
            'vscode' => __( 'VS Code', 'jhmg-ai-editor-for-divi-5' ),
            'gemini' => __( 'Gemini', 'jhmg-ai-editor-for-divi-5' ),
            'other'  => __( 'Other MCP client', 'jhmg-ai-editor-for-divi-5' ),
        ];
        ?>
        <div class="aied-connect" id="aied-connect" data-assistant="<?php echo esc_attr( $assistant ); ?>" data-self-url="<?php echo esc_url( (string) ( $ctx['self_url'] ?? '' ) ); ?>">
            <div class="aied-hello"><h1><?php esc_html_e( 'Connect your AI assistant', 'jhmg-ai-editor-for-divi-5' ); ?></h1>
                <p><?php esc_html_e( 'Three short steps. When your assistant reaches this site, this page tells you.', 'jhmg-ai-editor-for-divi-5' ); ?></p></div>

            <div class="aied-card aied-connect-step">
                <span class="aied-connect-step__num" aria-hidden="true">1</span>
                <h2 id="aied-connect-which"><?php esc_html_e( 'Which assistant do you use?', 'jhmg-ai-editor-for-divi-5' ); ?></h2>
                <div class="aied-connect-choices" role="radiogroup" aria-labelledby="aied-connect-which">
                    <?php foreach ( $choices as $id => [ $label, $line ] ) : $on = $id === $group; ?>
                        <button type="button" class="aied-choice<?php echo $on ? ' is-on' : ''; ?>" data-group="<?php echo esc_attr( $id ); ?>" role="radio" aria-checked="<?php echo $on ? 'true' : 'false'; ?>" tabindex="<?php echo $on ? '0' : '-1'; ?>">
                            <strong><?php echo esc_html( $label ); ?></strong>
                            <span class="aied-choice__sub"><?php echo esc_html( $line ); ?></span>
                            <?php if ( 'claude' === $id && $https ) : ?>
                                <span class="aied-choice__tag"><?php esc_html_e( 'Easiest: nothing to install', 'jhmg-ai-editor-for-divi-5' ); ?></span>
                            <?php endif; ?>
                        </button>
                    <?php endforeach; ?>
                </div>
                <p class="aied-connect-reassure">
                    <strong><?php esc_html_e( 'MCP is an open standard', 'jhmg-ai-editor-for-divi-5' ); ?></strong> —
                    <?php esc_html_e( 'it works with any of these assistants. You don’t need a Claude account or subscription to use it.', 'jhmg-ai-editor-for-divi-5' ); ?>
                </p>
            </div>

            <div class="aied-card aied-connect-step">
                <span class="aied-connect-step__num" aria-hidden="true">2</span>
                <div class="aied-connect-group" data-group="claude"><?php self::claudePanel( $ctx ); ?></div>
                <div class="aied-connect-group" data-group="chatgpt"><?php self::chatgptPanel( $ctx ); ?></div>
                <div class="aied-connect-group" data-group="claude-code">
                    <div class="aied-connect-panel" data-assistant="claude-code">
                        <h2><?php esc_html_e( 'Run one command', 'jhmg-ai-editor-for-divi-5' ); ?></h2>
                        <p><?php esc_html_e( 'Paste this in a terminal. It already contains your key, so keep it private.', 'jhmg-ai-editor-for-divi-5' ); ?></p>
                        <?php self::snippet( 'claude-code', $ctx['clients']['claude-code'] ?? [] ); ?>
                    </div>
                </div>
                <div class="aied-connect-group" data-group="other">
                    <h2 id="aied-connect-others"><?php esc_html_e( 'Paste one setup snippet', 'jhmg-ai-editor-for-divi-5' ); ?></h2>
                    <div class="aied-connect-subchoices" role="radiogroup" aria-labelledby="aied-connect-others">
                        <?php foreach ( $others as $id => $label ) : $on = $id === $sub; ?>
                            <button type="button" class="aied-subchoice<?php echo $on ? ' is-on' : ''; ?>" data-assistant="<?php echo esc_attr( $id ); ?>" role="radio" aria-checked="<?php echo $on ? 'true' : 'false'; ?>" tabindex="<?php echo $on ? '0' : '-1'; ?>"><?php echo esc_html( $label ); ?></button>
                        <?php endforeach; ?>
                    </div>
                    <?php foreach ( $others as $id => $label ) : ?>
                        <div class="aied-connect-panel" data-assistant="<?php echo esc_attr( $id ); ?>">
                            <h3><?php echo esc_html( $label ); ?></h3>
                            <ol class="aied-steps"><?php foreach ( self::clientSteps( $id ) as $step ) {
                                // Each step is escaped text that may contain inline <code> spans; wp_kses keeps only those.
                                echo '<li>' . wp_kses( $step, [ 'code' => [] ] ) . '</li>';
                            } ?></ol>
                            <?php self::snippet( $id, $ctx['clients'][ $id ] ?? [] ); ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>

            <?php self::checkStep( $ctx ); ?>
        </div>
        <?php
    }

    /** @param array<string,mixed> $ctx */
    private static function claudePanel( array $ctx ): void
    {
        $https = ! empty( $ctx['https'] );
        $on    = ! empty( $ctx['oauth_on'] );
        $res   = (string) ( $ctx['resource'] ?? '' );
        $link  = 'https://claude.ai/customize/connectors?modal=add-custom-connector&connectorName='
            . rawurlencode( __( 'My Divi site', 'jhmg-ai-editor-for-divi-5' ) ) . '&connectorUrl=' . rawurlencode( $res );
        ?>
        <div class="aied-connect-panel" data-assistant="claude">
            <h2><?php esc_html_e( 'Add this site to Claude', 'jhmg-ai-editor-for-divi-5' ); ?></h2>
            <?php if ( ! $https ) : ?>
                <div class="notice notice-warning inline"><p><?php esc_html_e( 'Your site address does not start with https. Claude’s servers connect from the internet and only reach a public https address, so this will not work on a local or http-only site. Assistants on your own computer (Claude Code, Cursor, Gemini CLI) keep working with the API key.', 'jhmg-ai-editor-for-divi-5' ); ?></p></div>
                <?php self::claudeComputerRoute( $ctx ); ?>
            <?php endif; ?>
            <?php self::subfolderWarning( $ctx ); ?>
            <ol class="aied-steps aied-connect-steps">
                <?php self::signInStep( $on, 'claude', __( 'Claude', 'jhmg-ai-editor-for-divi-5' ) ); ?>
                <li>
                    <strong><?php esc_html_e( 'Copy this address.', 'jhmg-ai-editor-for-divi-5' ); ?></strong>
                    <?php self::address( $on, $res, true ); ?>
                </li>
                <li>
                    <strong><?php esc_html_e( 'In Claude, open Customize → Connectors → “+ Add” → “Add custom connector”.', 'jhmg-ai-editor-for-divi-5' ); ?></strong>
                    <?php esc_html_e( 'Give it any name (for example “My Divi site”), paste the address and leave the advanced settings empty. Press Continue, then Add.', 'jhmg-ai-editor-for-divi-5' ); ?>
                    <?php if ( $on ) : ?>
                        <span class="aied-connect-row">
                            <a class="button" id="aied-open-claude" href="<?php echo esc_url( $link ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Open Claude’s connector settings', 'jhmg-ai-editor-for-divi-5' ); ?><span class="screen-reader-text"> <?php esc_html_e( '(opens in a new tab)', 'jhmg-ai-editor-for-divi-5' ); ?></span></a>
                            <span class="aied-muted"><?php esc_html_e( 'It opens Claude’s “Add custom connector” window with the name and address filled in. Check them before you add it.', 'jhmg-ai-editor-for-divi-5' ); ?></span>
                        </span>
                    <?php endif; ?>
                    <span class="aied-muted aied-connect-line"><?php esc_html_e( 'On a Team or Enterprise plan, an owner adds it under Organization settings → Connectors.', 'jhmg-ai-editor-for-divi-5' ); ?></span>
                    <span class="aied-muted aied-connect-line"><?php esc_html_e( 'Claude changes its menu names from time to time. If one is not there, look for Connectors in Claude’s settings.', 'jhmg-ai-editor-for-divi-5' ); ?></span>
                </li>
                <li><strong><?php esc_html_e( 'Press Connect.', 'jhmg-ai-editor-for-divi-5' ); ?></strong> <?php esc_html_e( 'This site opens: press Allow.', 'jhmg-ai-editor-for-divi-5' ); ?></li>
            </ol>
            <?php if ( $https ) {
                self::claudeComputerRoute( $ctx );
            } ?>
            <?php self::guideLink( $ctx['clients']['claude'] ?? [] ); ?>
        </div>
        <?php
    }

    /** Claude Desktop with the mcp-remote helper: the route for a local or http-only site, collapsed (open when not https). */
    private static function claudeComputerRoute( array $ctx ): void
    {
        ?>
        <details class="aied-connect-computer"<?php echo empty( $ctx['https'] ) ? ' open' : ''; ?>>
            <summary><?php esc_html_e( 'My site is on my own computer, or has no https address', 'jhmg-ai-editor-for-divi-5' ); ?></summary>
            <p class="aied-muted"><?php esc_html_e( 'Claude on the web cannot reach a site like this. The Claude desktop app can, through a small helper on your computer:', 'jhmg-ai-editor-for-divi-5' ); ?></p>
            <ol class="aied-steps"><?php foreach ( self::clientSteps( 'claude' ) as $step ) {
                echo '<li>' . wp_kses( $step, [ 'code' => [] ] ) . '</li>';
            } ?></ol>
            <?php self::snippet( 'claude', $ctx['clients']['claude'] ?? [] ); ?>
            <p class="aied-note"><strong><?php esc_html_e( 'Error on Mac or Windows when connecting Claude Desktop?', 'jhmg-ai-editor-for-divi-5' ); ?></strong>
                <?php esc_html_e( 'If you see “spawn npx ENOENT”, “npx: command not found” or the server will not start, Node.js is missing. Install the LTS version from nodejs.org, then fully quit Claude Desktop (Cmd+Q on Mac) and open it again. If it still cannot find npx, run', 'jhmg-ai-editor-for-divi-5' ); ?>
                <code>which npx</code>
                <?php esc_html_e( '(Mac) or', 'jhmg-ai-editor-for-divi-5' ); ?>
                <code>where npx</code>
                <?php esc_html_e( '(Windows) in a terminal and put that full path in place of "npx" in the snippet.', 'jhmg-ai-editor-for-divi-5' ); ?>
            </p>
            <p class="aied-note aied-local-note">
                <strong><?php esc_html_e( 'Using a local site (localhost, .local, .test)?', 'jhmg-ai-editor-for-divi-5' ); ?></strong>
                <?php esc_html_e( 'Assistants that run on your own computer (Claude Code, Claude Desktop, Cursor, VS Code, Gemini CLI) should be able to reach it: use the exact http:// address your local site shows, and the Settings → Permalinks option must not be “Plain”. If Claude Desktop refuses a plain http:// address (for example a .local or .test one), add', 'jhmg-ai-editor-for-divi-5' ); ?>
                <code>"--allow-http"</code>
                <?php esc_html_e( 'to the args list. ChatGPT and other cloud-hosted assistants cannot reach a local site: they need a public https:// address.', 'jhmg-ai-editor-for-divi-5' ); ?>
            </p>
        </details>
        <?php
    }

    /** @param array<string,mixed> $ctx */
    private static function chatgptPanel( array $ctx ): void
    {
        $on     = ! empty( $ctx['oauth_on'] );
        $client = $ctx['clients']['chatgpt'] ?? [];
        $spec   = (string) ( $client['specUrl'] ?? '' );
        ?>
        <div class="aied-connect-panel" data-assistant="chatgpt">
            <h2><?php esc_html_e( 'Add this site to ChatGPT', 'jhmg-ai-editor-for-divi-5' ); ?></h2>
            <?php if ( empty( $ctx['https'] ) ) : ?>
                <div class="notice notice-warning inline"><p><?php esc_html_e( 'This site’s address does not start with https, so ChatGPT cannot reach it: ChatGPT calls your site from OpenAI’s servers and needs a public https address.', 'jhmg-ai-editor-for-divi-5' ); ?></p></div>
            <?php endif; ?>
            <?php self::subfolderWarning( $ctx ); ?>
            <p class="aied-note"><strong><?php esc_html_e( 'ChatGPT connects with a sign-in, not with the API key.', 'jhmg-ai-editor-for-divi-5' ); ?></strong></p>
            <ol class="aied-steps aied-connect-steps">
                <?php self::signInStep( $on, 'chatgpt', __( 'ChatGPT', 'jhmg-ai-editor-for-divi-5' ) ); ?>
                <li><?php esc_html_e( 'In ChatGPT, open Settings and turn on Developer mode (it sits with the apps or connectors settings; ChatGPT renames these menus from time to time).', 'jhmg-ai-editor-for-divi-5' ); ?></li>
                <li>
                    <?php esc_html_e( 'Add a custom connector (an MCP server) and paste this address:', 'jhmg-ai-editor-for-divi-5' ); ?>
                    <?php self::address( $on, (string) ( $ctx['resource'] ?? '' ), false ); ?>
                </li>
                <li><?php esc_html_e( 'Choose OAuth as the sign-in and leave any client ID and secret empty. Click Connect: this site opens, sign in if asked, then press Allow.', 'jhmg-ai-editor-for-divi-5' ); ?></li>
            </ol>
            <p class="aied-merge-warn"><?php esc_html_e( 'Needs a public https address: ChatGPT calls your site from OpenAI’s servers, so a local or http-only site will not work. Custom connectors also need a paid ChatGPT plan with Developer mode. We have followed OpenAI’s published requirements but have not yet confirmed this route with a real ChatGPT account. If it does not work for you, please tell us on the plugin’s support forum.', 'jhmg-ai-editor-for-divi-5' ); ?></p>
            <details class="aied-legacy-route">
                <summary><?php esc_html_e( 'Older route: a custom GPT with an Action (OpenAI is retiring custom GPTs)', 'jhmg-ai-editor-for-divi-5' ); ?></summary>
                <p class="aied-muted"><?php esc_html_e( 'OpenAI has announced it is retiring custom GPTs and their Actions (reported for 11 December 2026). A GPT you already built keeps working until then, but Actions do not carry over to the new plugins, so use the connector above for anything new.', 'jhmg-ai-editor-for-divi-5' ); ?></p>
                <ol class="aied-steps">
                    <li><?php esc_html_e( 'In ChatGPT, go to Explore GPTs → Create (or My GPTs → Create a GPT).', 'jhmg-ai-editor-for-divi-5' ); ?></li>
                    <li><?php esc_html_e( 'Under Actions, click “Create new action”, then “Import from URL”.', 'jhmg-ai-editor-for-divi-5' ); ?></li>
                    <li>
                        <?php esc_html_e( 'Import from this OpenAPI spec URL (copy the whole thing):', 'jhmg-ai-editor-for-divi-5' ); ?>
                        <span class="aied-spec-url-row">
                            <code class="aied-spec-url"><?php echo esc_html( $spec ); ?></code>
                            <button type="button" class="button aied-copy-inline" data-copy="<?php echo esc_attr( $spec ); ?>"><?php esc_html_e( 'Copy', 'jhmg-ai-editor-for-divi-5' ); ?></button>
                        </span>
                    </li>
                    <li><?php esc_html_e( 'Set Authentication to API Key, type Bearer, and paste your API key (you find it on the Settings tab).', 'jhmg-ai-editor-for-divi-5' ); ?></li>
                </ol>
                <p class="aied-merge-warn"><?php esc_html_e( 'The Action offers fewer tools than the connector and needs a paid ChatGPT plan and a public https address.', 'jhmg-ai-editor-for-divi-5' ); ?></p>
            </details>
            <?php self::guideLink( $client ); ?>
        </div>
        <?php
    }

    /** Step "allow <app> to sign in": the button while sign-in is off, a done line once it is on. */
    private static function signInStep( bool $on, string $assistant, string $app ): void
    {
        /* translators: %s: the assistant's name, such as "Claude" */
        $acts = sprintf( __( '%s will act as you, with your own permissions. You can turn this off at any time.', 'jhmg-ai-editor-for-divi-5' ), $app );
        if ( $on ) : ?>
            <li class="aied-connect-done"><strong><?php esc_html_e( 'Sign-in is on.', 'jhmg-ai-editor-for-divi-5' ); ?></strong> <span class="aied-muted"><?php echo esc_html( $acts ); ?></span></li>
        <?php else : ?>
            <li>
                <strong><?php
                    /* translators: %s: the assistant's name, such as "Claude" */
                    echo esc_html( sprintf( __( 'Allow %s to sign in to this site.', 'jhmg-ai-editor-for-divi-5' ), $app ) );
                ?></strong>
                <span class="aied-muted"><?php echo esc_html( $acts ); ?></span>
                <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="aied-signin-on">
                    <input type="hidden" name="action" value="ai_editor_divi5_oauth_toggle">
                    <input type="hidden" name="turn_on" value="1">
                    <input type="hidden" name="return_tab" value="connect">
                    <input type="hidden" name="assistant" value="<?php echo esc_attr( $assistant ); ?>">
                    <?php wp_nonce_field( 'ai_editor_divi5_oauth_toggle' ); ?>
                    <button type="submit" class="button button-primary"><?php esc_html_e( 'Turn on sign-in', 'jhmg-ai-editor-for-divi-5' ); ?></button>
                </form>
            </li>
        <?php endif;
    }

    /** The sign-in address with Copy once sign-in is on; before that, a line that it waits on step 1. */
    private static function address( bool $on, string $resource, bool $withId ): void
    {
        if ( ! $on ) : ?>
            <span class="aied-muted aied-connect-line"><?php esc_html_e( 'The address appears here once sign-in is on (step 1).', 'jhmg-ai-editor-for-divi-5' ); ?></span>
        <?php return; endif; ?>
        <span class="aied-connect-row">
            <code class="aied-connect-address"<?php echo $withId ? ' id="aied-connect-address"' : ''; ?>><?php echo esc_html( $resource ); ?></code>
            <button type="button" class="button" data-copy="<?php echo esc_attr( $resource ); ?>"><?php esc_html_e( 'Copy', 'jhmg-ai-editor-for-divi-5' ); ?></button>
        </span>
        <?php
    }

    /** @param array<string,mixed> $ctx */
    private static function subfolderWarning( array $ctx ): void
    {
        if ( ! empty( $ctx['subfolder'] ) ) : ?>
            <div class="notice notice-warning inline"><p><?php esc_html_e( 'Your site lives in a subfolder. Sign-in has only been verified on sites at the root of their domain, so it may not work here.', 'jhmg-ai-editor-for-divi-5' ); ?></p></div>
        <?php endif;
    }

    /** A client's setup snippet with Copy, the merge warning for config-file snippets, and its guide link. */
    private static function snippet( string $id, array $client ): void
    {
        if ( empty( $client['snippet'] ) ) {
            return;
        }
        $target = 'aied-connect-snippet-' . $id;
        ?>
        <div class="aied-snippet-wrap">
            <pre class="aied-snippet" id="<?php echo esc_attr( $target ); ?>"><?php echo esc_html( (string) $client['snippet'] ); ?></pre>
            <button type="button" class="button button-primary aied-copy-btn" data-target="<?php echo esc_attr( $target ); ?>"><?php esc_html_e( 'Copy', 'jhmg-ai-editor-for-divi-5' ); ?></button>
        </div>
        <?php if ( ( $client['format'] ?? 'json' ) === 'json' ) : ?>
            <p class="aied-merge-warn"><?php esc_html_e( 'Already have MCP servers configured? Paste only the inner "ai-editor-divi5": { … } entry into your existing list — not the whole snippet — or it will not load.', 'jhmg-ai-editor-for-divi-5' ); ?></p>
        <?php endif;
        if ( 'claude' !== $id ) {
            self::guideLink( $client );
        }
    }

    private static function guideLink( array $client ): void
    {
        if ( empty( $client['guide'] ) ) {
            return;
        }
        ?>
        <a class="aied-guide-link" href="<?php echo esc_url( (string) $client['guide'] ); ?>" target="_blank" rel="noopener noreferrer">
            <?php esc_html_e( 'Full step-by-step guide →', 'jhmg-ai-editor-for-divi-5' ); ?><span class="screen-reader-text"> <?php esc_html_e( '(opens in a new tab)', 'jhmg-ai-editor-for-divi-5' ); ?></span>
        </a>
        <?php
    }

    /** Step 3: the status line (from the server's evidence), what to try next, and Test connection. */
    private static function checkStep( array $ctx ): void
    {
        $texts = self::statusTexts();
        $last  = isset( $ctx['last'] ) && is_array( $ctx['last'] ) ? $ctx['last'] : null;
        if ( null === $last ) {
            // The "this page checks every few seconds" line is true only while the script runs, so the script adds it.
            [ $state, $title, $line ] = [ 'waiting', $texts['waiting'], '' ];
        } else {
            $age   = max( 0, (int) ( $last['age'] ?? 0 ) );
            $state = 'connected';
            $title = $texts['connected'];
            $line  = AdminPage::lastRequestText(
                [ 'endpoint' => (string) ( $last['endpoint'] ?? '' ), 'client' => (string) ( $last['client'] ?? '' ), 'age' => $age ],
                human_time_diff( time() - $age, time() )
            );
        }
        $baseline = is_array( $ctx['baseline'] ?? null ) ? $ctx['baseline'] : [ 'row_id' => 0, 'row_ts' => 0, 'families' => [] ];
        $key      = (string) ( $ctx['key'] ?? '' );
        ?>
        <div class="aied-card aied-connect-step" id="aied-connect-check">
            <span class="aied-connect-step__num" aria-hidden="true">3</span>
            <h2><?php esc_html_e( 'Check that it works', 'jhmg-ai-editor-for-divi-5' ); ?></h2>
            <p><?php esc_html_e( 'Ask your assistant:', 'jhmg-ai-editor-for-divi-5' ); ?> <em><?php esc_html_e( '“List my Divi pages.”', 'jhmg-ai-editor-for-divi-5' ); ?></em></p>
            <div class="aied-connect-status" id="aied-connect-status" role="status" aria-live="polite" data-state="<?php echo esc_attr( $state ); ?>" data-baseline="<?php echo esc_attr( (string) wp_json_encode( $baseline ) ); ?>">
                <span class="aied-connect-status__icon" aria-hidden="true"></span>
                <span class="aied-connect-status__text">
                    <strong id="aied-connect-status-title"><?php echo esc_html( $title ); ?></strong>
                    <span class="aied-muted" id="aied-connect-status-line"><?php echo esc_html( $line ); ?></span>
                </span>
            </div>
            <div class="aied-connect-after" id="aied-connect-after"<?php echo 'connected' === $state ? '' : ' hidden'; ?>>
                <p class="aied-connect-try"><?php esc_html_e( 'Now try: “Change the hero heading on my Home page to ‘Built for you’.”', 'jhmg-ai-editor-for-divi-5' ); ?></p>
                <a class="button button-primary" href="<?php echo esc_url( admin_url( 'admin.php?page=ai-editor-divi5&tab=dashboard' ) ); ?>"><?php esc_html_e( 'Go to the Dashboard', 'jhmg-ai-editor-for-divi-5' ); ?></a>
            </div>
            <div class="aied-test-connection" id="aied-test-connection" hidden>
                <span class="aied-muted"><?php esc_html_e( 'Nothing happening?', 'jhmg-ai-editor-for-divi-5' ); ?></span>
                <button type="button" class="button" id="aied-test-connection-btn"><?php esc_html_e( 'Test connection', 'jhmg-ai-editor-for-divi-5' ); ?></button>
                <span id="aied-api-key" data-key="<?php echo esc_attr( $key ); ?>" hidden></span>
                <div class="aied-test-result" id="aied-test-result" role="status" aria-live="polite" hidden></div>
            </div>
        </div>
        <?php
    }
}
