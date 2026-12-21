<?php

declare(strict_types=1);

namespace AiEditorDivi5\WP;

if ( ! defined( 'ABSPATH' ) ) exit;

// The extension guard is also loaded by autoload.php; requiring it here keeps this file safe on its own.
require_once __DIR__ . '/ExtensionGuard.php';

/**
 * Top-level admin experience — a guided, outcome-focused app:
 * Connect · Dashboard · Features · Lab · Settings (one menu item, internal views).
 */
final class AdminPage
{
    private const SLUG = 'ai-editor-divi5';
    private const HOOK = 'toplevel_page_ai-editor-divi5';
    private const PRO_URL = 'https://divi5lab.com/plugins/divi-5-ai-editor';

    public function register(): void
    {
        add_action('admin_menu',            [$this, 'addMenu']);
        add_action('admin_enqueue_scripts', [$this, 'enqueueAssets']);
        add_action('admin_post_ai_editor_divi5_regenerate_key',     [$this, 'handleRegenerate']);
        add_action('admin_post_ai_editor_divi5_clear_usage',        [$this, 'handleClearUsage']);
        add_action('admin_post_ai_editor_divi5_restore_page',       [$this, 'handleRestorePage']);
        add_action('admin_post_ai_editor_divi5_dismiss_pro_card',   [$this, 'handleDismissProCard']);
        add_action('admin_post_ai_editor_divi5_pro_card_later',     [$this, 'handleProCardLater']);
        add_action('admin_post_ai_editor_divi5_review_later',       [$this, 'handleReviewLater']);
        add_action('admin_post_ai_editor_divi5_review_done',        [$this, 'handleReviewDone']);
        add_action('admin_post_ai_editor_divi5_toggle_approval', [$this, 'handleToggleApproval']);
        add_action('admin_post_ai_editor_divi5_history_sources', [$this, 'handleHistorySources']);
        add_action('admin_post_ai_editor_divi5_toggle_suggestions', [$this, 'handleToggleSuggestions']);
        add_action('admin_post_ai_editor_divi5_suggestion_decide', [$this, 'handleSuggestionDecide']);
        add_action('admin_post_ai_editor_divi5_suggestion_preview', [$this, 'handleSuggestionPreview']);
        add_action('admin_post_ai_editor_divi5_site_dna', [$this, 'handleSiteDna']);
        add_action('admin_post_' . WhatsNew::ACTION, [$this, 'handleDismissWhatsNew']);
        add_action('wp_ajax_ai_editor_divi5_diagnose', [$this, 'handleDiagnose']);
        add_action('wp_ajax_ai_editor_divi5_connect_status', [$this, 'handleConnectStatus']);
        StudioAjax::register();
        OAuthAdmin::registerHooks();
    }

    public function addMenu(): void
    {
        add_menu_page(
            __( 'JHMG AI Editor for Divi 5', 'jhmg-ai-editor-for-divi-5' ),
            __( 'AI Editor', 'jhmg-ai-editor-for-divi-5' ),
            'manage_options',
            self::SLUG,
            [$this, 'render'],
            'dashicons-edit-large',
            58
        );
    }

    public function enqueueAssets(string $hook): void
    {
        if ($hook !== self::HOOK) {
            return;
        }
        wp_enqueue_style('ai-editor-divi5-admin', plugin_dir_url(AI_EDITOR_DIVI5_FILE) . 'assets/admin.css', [], AI_EDITOR_DIVI5_VERSION);
        wp_enqueue_script('ai-editor-divi5-admin', plugin_dir_url(AI_EDITOR_DIVI5_FILE) . 'assets/admin.js', [], AI_EDITOR_DIVI5_VERSION, true);

        // The Connect screen's "Test connection" button: the probes run in the browser (the plugin may not make
        // HTTP requests itself) and only small facts come back to handleDiagnose() for the plain-English verdict.
        wp_localize_script(
            'ai-editor-divi5-admin',
            'aiedAdminConfig',
            [
                'mcpUrl'  => rtrim( get_site_url(), '/' ) . '/wp-json/ai-editor-divi5/v1/mcp',
                'ajaxUrl' => admin_url( 'admin-ajax.php' ),
                'nonce'   => wp_create_nonce( 'ai_editor_divi5_diagnose' ),
                // Set only while the OAuth sign-in is on: the browser then also checks the sign-in details.
                'oauth'   => OAuthSettings::enabled()
                    ? [ 'asUrl' => rtrim( get_site_url(), '/' ) . '/.well-known/oauth-authorization-server', 'prmUrl' => OAuthRuntime::config()->resourceMetadataUrl ]
                    : null,
                'i18n'    => [
                    'copied'         => __( 'Copied!', 'jhmg-ai-editor-for-divi-5' ),
                    'show'           => __( 'Show', 'jhmg-ai-editor-for-divi-5' ),
                    'hide'           => __( 'Hide', 'jhmg-ai-editor-for-divi-5' ),
                    'testing'        => __( 'Testing…', 'jhmg-ai-editor-for-divi-5' ),
                    'testAgain'      => __( 'Test again', 'jhmg-ai-editor-for-divi-5' ),
                    'diagnoseFailed' => __( 'The test could not finish.', 'jhmg-ai-editor-for-divi-5' ),
                    'tryAgain'       => __( 'Reload the page and try again. If it keeps failing, check that you are still logged in.', 'jhmg-ai-editor-for-divi-5' ),
                ],
            ]
        );

        // The Connect tab (the default until a request has been recorded) loads its own script and nothing else does.
        $tabs = array_keys( self::tabs( apply_filters( 'jhmg_aied_admin_tabs', [] ) ) );
        if ( self::isConnectTab( $tabs, [ self::class, 'everConnected' ] ) ) {
            ConnectScreen::enqueue();
        }

        // The Lab tab (internal name Studio) loads its own assets and nothing else does.
        if ( 'studio' === self::currentTab( self::CORE_TABS ) ) {
            StudioScreen::enqueue();
        }
    }

    /** The core tab slugs, in order. An add-on can add tabs after them but never take one of these. */
    private const CORE_TABS = [ 'connect', 'dashboard', 'features', 'studio', 'settings' ];

    /**
     * The tabs of the screen (slug => label): the core tabs, then whatever the extension filter added and the guard allows.
     *
     * @return array<string,string>
     */
    public static function tabs( mixed $filtered ): array
    {
        $tabs = [
            'connect'   => __( 'Connect', 'jhmg-ai-editor-for-divi-5' ),
            'dashboard' => __( 'Dashboard', 'jhmg-ai-editor-for-divi-5' ),
            'features'  => __( 'Features', 'jhmg-ai-editor-for-divi-5' ),
            'studio'    => __( 'Lab', 'jhmg-ai-editor-for-divi-5' ),
            'settings'  => __( 'Settings', 'jhmg-ai-editor-for-divi-5' ),
        ];
        foreach ( ExtensionGuard::tabs( $filtered, self::CORE_TABS ) as $xslug => $xlabel ) {
            $tabs[ $xslug ] = $xlabel;
        }

        return $tabs;
    }

    /**
     * The tab shown when the address names none (or an unknown one): Connect until an assistant has reached the site,
     * the Dashboard afterwards.
     */
    public static function defaultTab( bool $everConnected ): string
    {
        return $everConnected ? 'dashboard' : 'connect';
    }

    /**
     * @param list<string|int> $allowed the slugs that exist
     * @param string $default what a missing or unknown tab becomes (see defaultTab())
     */
    public static function currentTab( array $allowed, string $default = 'dashboard' ): string
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only nav.
        $raw = isset( $_GET['tab'] ) ? wp_unslash( $_GET['tab'] ) : $default; // phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized on the next line.
        $tab = is_string( $raw ) ? sanitize_key( $raw ) : $default;

        return in_array( $tab, array_map( 'strval', $allowed ), true ) ? $tab : $default;
    }

    /** Whether an assistant has ever reached the site: any recorded request (the Dashboard's own rule). */
    public static function everConnected(): bool
    {
        return UsageTracker::hasAny();
    }

    /**
     * Whether this request shows the Connect tab: asked for by name, or no valid tab named and Connect is the default
     * (no request ever recorded). `$everConnected` is only called when the address does not decide it.
     *
     * @param list<string|int> $allowed the slugs that exist
     * @param callable():bool  $everConnected
     */
    public static function isConnectTab( array $allowed, callable $everConnected ): bool
    {
        $named = self::currentTab( $allowed, '' );
        if ( '' !== $named ) {
            return 'connect' === $named;
        }

        return 'connect' === self::defaultTab( (bool) $everConnected() );
    }

    /** The little status dot on the Connect tab: green once an assistant has reached the site, amber until then. */
    public static function connectDot( bool $connected ): string
    {
        return '<span class="aied-nav__dot aied-nav__dot--' . ( $connected ? 'ok' : 'wait' ) . '" aria-hidden="true"></span>'
            . '<span class="screen-reader-text">' . esc_html( $connected ? __( 'connected', 'jhmg-ai-editor-for-divi-5' ) : __( 'not connected yet', 'jhmg-ai-editor-for-divi-5' ) ) . '</span>';
    }

    // ---------------------------------------------------------------
    // Form handlers (nonce + capability protected)
    // ---------------------------------------------------------------

    private function redirect(string $tab, string $notice = ''): void
    {
        $args = ['page' => self::SLUG, 'tab' => $tab];
        if ($notice !== '') {
            $args['notice'] = $notice;
        }
        wp_safe_redirect(add_query_arg($args, admin_url('admin.php')));
        exit;
    }

    private function guard(string $nonce): void
    {
        if (!current_user_can('manage_options')) {
            wp_die( esc_html__( 'Unauthorized.', 'jhmg-ai-editor-for-divi-5' ) );
        }
        check_admin_referer($nonce);
    }

    public function handleRegenerate(): void
    {
        $this->guard('ai_editor_divi5_regenerate_key');
        ApiKey::generate();
        $this->redirect('settings', 'key_regenerated');
    }

    public function handleClearUsage(): void
    {
        $this->guard('ai_editor_divi5_clear_usage');
        UsageTracker::clear();
        $this->redirect('dashboard', 'usage_cleared');
    }

    public function handleToggleApproval(): void
    {
        $this->guard('ai_editor_divi5_toggle_approval'); // guard() verifies the nonce via check_admin_referer().
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() verified the nonce above.
        $on = '1' === sanitize_text_field( wp_unslash( $_POST['require_preview'] ?? '' ) );
        ApprovalMode::set( $on );
        $this->redirect('settings', $on ? 'approval_on' : 'approval_off');
    }

    /** The Settings card for "Your site's look": read the site, show the look, use it or remove it. One action, three buttons. */
    public function handleSiteDna(): void
    {
        $this->guard('ai_editor_divi5_site_dna'); // guard() verifies the nonce via check_admin_referer().
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() verified the nonce above.
        $do = isset( $_POST['site_dna'] ) ? sanitize_key( wp_unslash( $_POST['site_dna'] ) ) : '';
        $user = get_current_user_id();
        if ( 'read' === $do ) {
            SiteDnaService::remember( $user, SiteDnaService::analyse() );
            $this->redirect( 'settings', 'site_dna_ready' );
        }
        if ( 'use' === $do ) {
            $this->redirect( 'settings', SiteDnaService::adopt( $user ) ? 'site_dna_used' : 'site_dna_failed' );
        }
        if ( 'discard' === $do ) {
            SiteDnaService::forget( $user );
            $this->redirect( 'settings' );
        }
        if ( 'remove' === $do ) {
            SiteDnaStore::delete();
            $this->redirect( 'settings', 'site_dna_removed' );
        }
        $this->redirect( 'settings', 'site_dna_failed' );
    }

    public function handleToggleSuggestions(): void
    {
        $this->guard('ai_editor_divi5_toggle_suggestions'); // guard() verifies the nonce via check_admin_referer().
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() verified the nonce above.
        $on = '1' === sanitize_text_field( wp_unslash( $_POST['suggestion_mode'] ?? '' ) );
        SuggestionMode::set( $on );
        $this->redirect('settings', $on ? 'suggestions_on' : 'suggestions_off');
    }

    /** Approve or reject one held suggestion. The id is the only thing trusted from the form; the service checks the rest. */
    public function handleSuggestionDecide(): void
    {
        $this->guard('ai_editor_divi5_suggestion_decide'); // guard() verifies the nonce via check_admin_referer().
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() verified the nonce above.
        $id = isset( $_POST['suggestion_id'] ) ? absint( wp_unslash( $_POST['suggestion_id'] ) ) : 0;
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() verified the nonce above.
        $decision = isset( $_POST['decision'] ) ? sanitize_key( wp_unslash( $_POST['decision'] ) ) : '';
        if ( 'approve' !== $decision && 'reject' !== $decision ) {
            $this->redirect( 'dashboard', 'suggestion_failed' );
        }
        $out    = 'approve' === $decision ? SuggestionService::approve( $id ) : SuggestionService::reject( $id );
        $notice = match ( $out['code'] ) {
            SuggestionService::OK    => 'approve' === $decision ? 'suggestion_approved' : 'suggestion_rejected',
            SuggestionService::STALE => 'suggestion_stale',
            SuggestionService::INVALID => 'suggestion_invalid',
            SuggestionService::NOT_PENDING => 'suggestion_done',
            default => 'suggestion_failed',
        };
        $this->redirect( 'dashboard', $notice );
    }

    /** Opens a held suggestion as a page, on the person's own temporary preview draft. */
    public function handleSuggestionPreview(): void
    {
        $this->guard('ai_editor_divi5_suggestion_preview'); // guard() verifies the nonce via check_admin_referer().
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() verified the nonce above.
        $id  = isset( $_POST['suggestion_id'] ) ? absint( wp_unslash( $_POST['suggestion_id'] ) ) : 0;
        $out = SuggestionService::preview( $id );
        if ( SuggestionService::OK !== $out['code'] ) {
            $this->redirect( 'dashboard', 'suggestion_failed' );
        }
        if ( isset( $out['url'] ) && is_string( $out['url'] ) && '' !== $out['url'] ) {
            wp_safe_redirect( $out['url'] );
            exit;
        }
        // The preview draft could not be made: show the suggested markup as inert text instead.
        wp_die( '<pre style="white-space:pre-wrap">' . esc_html( (string) ( $out['html'] ?? '' ) ) . '</pre>', esc_html__( 'Suggestion (markup)', 'jhmg-ai-editor-for-divi-5' ), [ 'response' => 200, 'back_link' => true ] );
    }

    public function handleHistorySources(): void
    {
        $this->guard('ai_editor_divi5_history_sources'); // guard() verifies the nonce via check_admin_referer().
        $chosen = [];
        foreach ( array_keys( HistorySources::DEFAULTS ) as $type ) {
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() verified the nonce above.
            $chosen[ $type ] = isset( $_POST['sources'][ $type ] ) && '1' === sanitize_text_field( wp_unslash( $_POST['sources'][ $type ] ) );
        }
        HistorySources::save( $chosen );
        $this->redirect('settings', 'history_sources_saved');
    }

    /** "Got it" on the What's new panel: hidden for this user until the announcement's version changes. */
    public function handleDismissWhatsNew(): void
    {
        $this->guard( WhatsNew::ACTION ); // guard() verifies the nonce via check_admin_referer().
        $content = WhatsNew::content();
        if ( null !== $content ) {
            WhatsNew::dismiss( get_current_user_id(), $content['version'] );
        }
        $this->redirect('dashboard');
    }

    /** "Don't ask again" on the add-on card: hidden for good, per user. */
    public function handleDismissProCard(): void
    {
        $this->guard('ai_editor_divi5_dismiss_pro_card'); // guard() verifies the nonce via check_admin_referer().
        update_user_meta( get_current_user_id(), AddOnNote::META, AddOnNote::done() );
        $this->redirect('dashboard');
    }

    /** "Maybe later" on the add-on card: hidden for AddOnNote::SNOOZE_DAYS, per user; remembers which text was put off. */
    public function handleProCardLater(): void
    {
        $this->guard('ai_editor_divi5_pro_card_later');
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- guard() verified the nonce just above.
        $variant = isset( $_POST['variant'] ) && is_string( $_POST['variant'] ) ? sanitize_key( wp_unslash( $_POST['variant'] ) ) : '';
        update_user_meta( get_current_user_id(), AddOnNote::META, AddOnNote::later( time(), AddOnNote::isVariant( $variant ) ? $variant : '' ) );
        $this->redirect('dashboard');
    }

    /** "Maybe later" on the review reminder: hidden for ReviewPrompt::SNOOZE_DAYS, per user. */
    public function handleReviewLater(): void
    {
        $this->guard('ai_editor_divi5_review_later');
        update_user_meta( get_current_user_id(), ReviewPrompt::META, ReviewPrompt::later( time() ) );
        $this->redirect('dashboard');
    }

    /** "Don't ask again" on the review reminder: hidden for good, per user. */
    public function handleReviewDone(): void
    {
        $this->guard('ai_editor_divi5_review_done');
        update_user_meta( get_current_user_id(), ReviewPrompt::META, ReviewPrompt::done() );
        $this->redirect('dashboard');
    }

    /** Plain-English verdict for the "Test connection" button. Needs manage_options and the button's nonce. */
    public function handleDiagnose(): void
    {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( [ 'message' => __( 'You are not allowed to run this test.', 'jhmg-ai-editor-for-divi-5' ) ], 403 );
        }
        if ( false === check_ajax_referer( 'ai_editor_divi5_diagnose', 'nonce', false ) ) {
            wp_send_json_error( [ 'message' => __( 'This page has expired. Reload it and try again.', 'jhmg-ai-editor-for-divi-5' ) ], 403 );
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- verified above; sanitizeProbes() validates every field strictly.
        $raw    = isset( $_POST['probes'] ) && is_string( $_POST['probes'] ) ? wp_unslash( $_POST['probes'] ) : '';
        $probes = ConnectionDiagnosis::sanitizeProbes( strlen( $raw ) <= 8192 ? json_decode( $raw, true ) : null );

        $divi = DiviCompat::installedVersion();
        $site = [
            'permalinks_plain' => '' === (string) get_option( 'permalink_structure' ),
            'is_local'         => self::isLocalSite(),
            'scheme'           => 'http' === wp_parse_url( get_site_url(), PHP_URL_SCHEME ) ? 'http' : 'https',
            'key_owner_ok'     => PageAccess::keyOwnerCanUse( ApiKey::getUserId(), 'user_can' ),
            'divi'             => $divi,
            'oauth'            => OAuthSettings::enabled(),
            'issuer'           => OAuthRuntime::config()->issuer,
            'resource'         => OAuthRuntime::config()->resource,
        ];

        wp_send_json_success( [ 'findings' => ConnectionDiagnosis::explain( $probes, $site ) ] );
    }

    /**
     * The Connect screen's poll: has an assistant reached the site since the screen opened? Needs manage_options and
     * the screen's nonce. Reads only the usage log and, when the sign-in is on, the live grants; sends nothing out.
     */
    public function handleConnectStatus(): void
    {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_send_json_error( [ 'message' => __( 'You are not allowed to check this.', 'jhmg-ai-editor-for-divi-5' ) ], 403 );
        }
        if ( false === check_ajax_referer( 'ai_editor_divi5_connect_status', 'nonce', false ) ) {
            wp_send_json_error( [ 'message' => __( 'This page has expired. Reload it and try again.', 'jhmg-ai-editor-for-divi-5' ) ], 403 );
        }

        // phpcs:disable WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- verified above; the row id is cast and the families are validated strictly.
        $since       = isset( $_POST['since'] ) ? absint( wp_unslash( $_POST['since'] ) ) : 0;
        $sinceTs     = isset( $_POST['since_ts'] ) ? absint( wp_unslash( $_POST['since_ts'] ) ) : 0;
        $rawFamilies = isset( $_POST['families'] ) && is_string( $_POST['families'] ) ? wp_unslash( $_POST['families'] ) : '';
        // phpcs:enable WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
        $families = ConnectStatus::sanitizeFamilies( strlen( $rawFamilies ) <= 8192 ? json_decode( $rawFamilies, true ) : null );

        $grants = ConnectScreen::grants(); // none while the sign-in is off

        wp_send_json_success( ConnectStatus::state( $since, $sinceTs, UsageTracker::latestSuccess(), $families, $grants ) );
    }

    /** Whether the site address is a local development address (localhost, *.local, *.test and similar). */
    private static function isLocalSite(): bool
    {
        if ( function_exists( 'wp_get_environment_type' ) && 'local' === wp_get_environment_type() ) {
            return true;
        }
        $host = strtolower( (string) wp_parse_url( get_site_url(), PHP_URL_HOST ) );

        return in_array( $host, [ 'localhost', '127.0.0.1', '[::1]', '::1' ], true )
            || 1 === preg_match( '/\.(local|test|localhost|invalid)$/', $host );
    }

    /** The Restore button may touch exactly what the tools may: a page or Divi Project the user can edit. */
    public static function mayRestore( int $id ): bool
    {
        return null === EditTarget::resolve( $id )['error'];
    }

    public function handleRestorePage(): void
    {
        $this->guard('ai_editor_divi5_restore_page'); // guard() verifies the nonce via check_admin_referer().
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in guard().
        $pageId    = isset( $_POST['page_id'] ) ? absint( wp_unslash( $_POST['page_id'] ) ) : 0;
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified in guard().
        $versionId = isset( $_POST['version_id'] ) ? absint( wp_unslash( $_POST['version_id'] ) ) : 0;

        if ( ! self::mayRestore( $pageId ) ) {
            $this->redirect( 'dashboard', 'restore_failed' );
        }

        $result = HistoryService::restore( $pageId, $versionId );
        UsageTracker::log( 'restore_version', $pageId, $result['ok'] ? 'valid' : 'error' );

        if ( ! $result['ok'] ) {
            $this->redirect( 'dashboard', 'restore_failed' );
        }
        // Only claim the replaced version was kept when it really was (stored, or identical to the newest snapshot).
        $kept = ! empty( $result['snapshot']['stored'] ) || 'duplicate' === ( $result['snapshot']['reason'] ?? null );
        $this->redirect( 'dashboard', $kept ? 'version_restored' : 'version_restored_no_undo' );
    }

    // ---------------------------------------------------------------
    // Derived data (no new storage — computed from existing classes)
    // ---------------------------------------------------------------

    /**
     * @param array{total:int,saved:int,reads:int,invalid:int,today:int,byClient:list<array<string,mixed>>} $summary the usage summary, read once by the Dashboard
     * @return array{steps: list<array{label:string, done:bool}>, done:int, total:int, pct:int}
     */
    private function setupProgress( array $summary ): array
    {
        $steps = [
            ['label' => __( 'Plugin activated', 'jhmg-ai-editor-for-divi-5' ),            'done' => true],
            ['label' => __( 'AI assistant connected', 'jhmg-ai-editor-for-divi-5' ),      'done' => (int) $summary['total'] > 0],
            ['label' => __( 'First page edit saved', 'jhmg-ai-editor-for-divi-5' ),       'done' => (int) $summary['saved'] > 0],
        ];
        $done  = count(array_filter($steps, static fn($s) => $s['done']));
        $total = count($steps);
        return ['steps' => $steps, 'done' => $done, 'total' => $total, 'pct' => (int) round($done / $total * 100)];
    }

    /**
     * Pure per-assistant connection data. No WordPress calls beyond wp_json_encode
     * (shimmed in tests), so it is unit-testable directly with synthetic inputs.
     *
     * Snippet formats intentionally differ per client:
     *  - Cursor / Other MCP clients: {"mcpServers":{...}} with a bare url.
     *  - Claude Desktop: {"mcpServers":{...}} that runs the mcp-remote helper through npx
     *    (its config file runs local commands only, so a remote server needs the bridge; needs Node.js).
     *  - VS Code (mcp.json): {"servers":{...}} with "type":"http".
     *  - Gemini CLI: one `gemini mcp add` command, not a config file.
     *  - Claude Code: one `claude mcp add` command with the real address and key (the Connect screen's own choice).
     *  - ChatGPT: no snippet. It connects as a custom MCP connector that signs in with OAuth (mcpUrl, plus the
     *    sign-in switch); the older custom GPT Action (specUrl) is kept as a legacy route while OpenAI retires custom GPTs.
     *
     * `format` says what the snippet is ('json' = merged into a config file, 'command' = typed in a terminal).
     *
     * @return array<string, array{transport:string, snippet:?string, format:?string, guide:?string, specUrl:?string, mcpUrl?:string}>
     */
    public static function connectClients(string $siteUrl, string $apiKey): array
    {
        $siteUrl = rtrim($siteUrl, '/');
        $mcpUrl  = $siteUrl . '/wp-json/ai-editor-divi5/v1/mcp';
        $specUrl = $siteUrl . '/wp-json/ai-editor-divi5/v1/openapi.json';
        $bearer  = "Bearer {$apiKey}";
        $flags   = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES;

        $mcpSnippet = (string) wp_json_encode([
            'mcpServers' => ['ai-editor-divi5' => [
                'url'     => $mcpUrl,
                'headers' => ['Authorization' => $bearer],
            ]],
        ], $flags);

        // Claude Desktop: the key travels in env so the header argument has no space in it.
        $claudeSnippet = (string) wp_json_encode([
            'mcpServers' => ['ai-editor-divi5' => [
                'command' => 'npx',
                'args'    => ['-y', 'mcp-remote', $mcpUrl, '--header', 'Authorization:${AIED_AUTH}'],
                'env'     => ['AIED_AUTH' => $bearer],
            ]],
        ], $flags);

        $geminiCommand = 'gemini mcp add --transport http --header "Authorization: ' . $bearer . '" ai-editor-divi5 ' . $mcpUrl;

        $vscodeSnippet = (string) wp_json_encode([
            'servers' => ['ai-editor-divi5' => [
                'type'    => 'http',
                'url'     => $mcpUrl,
                'headers' => ['Authorization' => $bearer],
            ]],
        ], $flags);

        $guides = 'https://divi5lab.com/guides/';

        return [
            'claude'  => ['transport' => 'mcp',     'snippet' => $claudeSnippet, 'format' => 'json',    'guide' => $guides . 'connect-claude-to-divi-5', 'specUrl' => null],
            'cursor'  => ['transport' => 'mcp',     'snippet' => $mcpSnippet,    'format' => 'json',    'guide' => $guides . 'connect-cursor-to-divi-5', 'specUrl' => null],
            'vscode'  => ['transport' => 'mcp',     'snippet' => $vscodeSnippet, 'format' => 'json',    'guide' => $guides . 'connect-cursor-to-divi-5', 'specUrl' => null],
            'gemini'  => ['transport' => 'mcp',     'snippet' => $geminiCommand, 'format' => 'command', 'guide' => null, 'specUrl' => null],
            'chatgpt' => ['transport' => 'connector', 'snippet' => null,         'format' => null,      'guide' => $guides . 'connect-chatgpt-to-divi-5', 'specUrl' => $specUrl, 'mcpUrl' => $mcpUrl],
            'other'   => ['transport' => 'mcp',     'snippet' => $mcpSnippet,    'format' => 'json',    'guide' => null, 'specUrl' => null],
            'claude-code' => ['transport' => 'mcp', 'snippet' => 'claude mcp add --transport http ai-editor-divi5 ' . $mcpUrl . ' --header "Authorization: ' . $bearer . '"', 'format' => 'command', 'guide' => $guides . 'connect-claude-to-divi-5', 'specUrl' => null],
        ];
    }

    // ---------------------------------------------------------------
    // Render shell
    // ---------------------------------------------------------------

    public function render(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }
        // Extension point: add-ons may contribute extra tabs (slug => label).
        $filtered = apply_filters( 'jhmg_aied_admin_tabs', [] );
        $extra    = ExtensionGuard::tabs( $filtered, self::CORE_TABS );
        $tabs     = self::tabs( $filtered );
        $connected = self::everConnected();
        $tab      = self::currentTab( array_keys( $tabs ), self::defaultTab( $connected ) );
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- set by our own nonce-verified redirects.
        $notice  = sanitize_key( $_GET['notice'] ?? '' );
        ?>
        <div class="wrap aied<?php echo 'studio' === $tab ? ' aied--lab' : ''; ?>">
            <div class="aied-topbar">
                <div class="aied-topbar__brand">
                    <span class="aied-logo">&#10086;</span>
                    <div>
                        <strong><?php esc_html_e( 'JHMG AI Editor for Divi 5', 'jhmg-ai-editor-for-divi-5' ); ?></strong>
                        <span class="aied-topbar__ver">v<?php echo esc_html( AI_EDITOR_DIVI5_VERSION ); ?></span>
                    </div>
                </div>
            </div>

            <nav class="aied-nav">
                <?php foreach ( $tabs as $slug => $tlabel ) :
                    $url = add_query_arg(['page' => self::SLUG, 'tab' => $slug], admin_url('admin.php')); ?>
                    <a href="<?php echo esc_url( $url ); ?>" class="aied-nav__item <?php echo $tab === (string) $slug ? 'is-active' : ''; ?>">
                        <?php echo esc_html( $tlabel ); ?>
                        <?php if ( 'connect' === (string) $slug ) { echo wp_kses( self::connectDot( $connected ), [ 'span' => [ 'class' => [], 'aria-hidden' => [] ] ] ); } ?>
                    </a>
                <?php endforeach; ?>
            </nav>

            <?php $this->notice( $notice ); ?>
            <?php $this->diviCompatNotice(); ?>

            <div class="aied-view">
                <?php
                switch ( $tab ) {
                    case 'connect': ConnectScreen::render( ConnectScreen::context() ); break;
                    case 'features': $this->viewFeatures(); break;
                    case 'studio': StudioScreen::render(); break;
                    case 'settings': $this->viewSettings(); break;
                    default:
                        if ( isset( $extra[ $tab ] ) ) {
                            do_action( 'jhmg_aied_render_admin_tab', $tab );
                        } else {
                            $this->viewDashboard();
                        }
                        break;
                }
                ?>
            </div>
        </div>
        <?php
    }

    private function notice( string $notice ): void
    {
        $map = [
            'key_regenerated'    => __( 'API key regenerated. Update your AI assistant configuration.', 'jhmg-ai-editor-for-divi-5' ),
            'usage_cleared'      => __( 'Activity log cleared.', 'jhmg-ai-editor-for-divi-5' ),
            'approval_on'        => __( 'Approval mode is on. Your AI assistant must preview every edit to a page\'s content before it can save it.', 'jhmg-ai-editor-for-divi-5' ),
            'approval_off'       => __( 'Approval mode is off.', 'jhmg-ai-editor-for-divi-5' ),
            'suggestions_on'     => __( 'Suggestion mode is on. Your AI assistant\'s changes now wait here for your approval before anything is saved.', 'jhmg-ai-editor-for-divi-5' ),
            'suggestions_off'    => __( 'Suggestion mode is off. Your AI assistant\'s changes are saved as soon as they pass the checks. Suggestions already waiting stay on the Dashboard.', 'jhmg-ai-editor-for-divi-5' ),
            'site_dna_ready'     => __( 'Your site was read. Look at the result below and use it, or discard it.', 'jhmg-ai-editor-for-divi-5' ),
            'site_dna_used'      => __( 'Your site\'s look is on. It is now a design language called "site" that your AI assistant and Lab can use for new pages.', 'jhmg-ai-editor-for-divi-5' ),
            'site_dna_removed'   => __( 'Your site\'s look was removed. The ten built-in looks are unchanged.', 'jhmg-ai-editor-for-divi-5' ),
            'suggestion_approved' => __( 'Approved and saved. You can undo it from Recent AI edits below.', 'jhmg-ai-editor-for-divi-5' ),
            'suggestion_rejected' => __( 'Rejected. The page was not changed.', 'jhmg-ai-editor-for-divi-5' ),
            'history_sources_saved' => __( 'Undo history settings saved.', 'jhmg-ai-editor-for-divi-5' ),
            'oauth_on'           => __( 'Sign-in is on.', 'jhmg-ai-editor-for-divi-5' ),
            'oauth_off'          => __( 'Sign-in is off, and every connected app was disconnected.', 'jhmg-ai-editor-for-divi-5' ),
            'oauth_revoked'      => __( 'The app was disconnected.', 'jhmg-ai-editor-for-divi-5' ),
            'version_restored'   => __( 'Previous version restored. The version it replaced was saved too, so you can undo this.', 'jhmg-ai-editor-for-divi-5' ),
        ];
        if ( isset( $map[ $notice ] ) ) {
            printf('<div class="notice notice-success is-dismissible"><p>%s</p></div>', esc_html( $map[ $notice ] ));
        } elseif ( $notice === 'version_restored_no_undo' ) {
            printf('<div class="notice notice-warning is-dismissible"><p>%s</p></div>', esc_html__( 'Previous version restored, but the version it replaced could not be kept, so this restore cannot be undone from here.', 'jhmg-ai-editor-for-divi-5' ));
        } elseif ( $notice === 'oauth_failed' ) {
            printf('<div class="notice notice-error is-dismissible"><p>%s</p></div>', esc_html__( 'Sign-in could not be turned on: the database table could not be created. Ask your host to let WordPress create tables, then try again.', 'jhmg-ai-editor-for-divi-5' ));
        } elseif ( $notice === 'site_dna_failed' ) {
            printf('<div class="notice notice-error is-dismissible"><p>%s</p></div>', esc_html__( 'That look could not be used: it expired (they are kept for 15 minutes) or it did not pass the readability checks. Read your site again.', 'jhmg-ai-editor-for-divi-5' ));
        } elseif ( $notice === 'suggestion_stale' ) {
            printf('<div class="notice notice-warning is-dismissible"><p>%s</p></div>', esc_html__( 'The page changed after that suggestion was made, so it no longer applies and nothing was saved. Ask your assistant to make the change again.', 'jhmg-ai-editor-for-divi-5' ));
        } elseif ( $notice === 'suggestion_invalid' ) {
            printf('<div class="notice notice-warning is-dismissible"><p>%s</p></div>', esc_html__( 'That suggestion no longer passes the checks (for example a block was protected with LOCK since), so it was not saved. You can reject it.', 'jhmg-ai-editor-for-divi-5' ));
        } elseif ( $notice === 'suggestion_done' ) {
            printf('<div class="notice notice-info is-dismissible"><p>%s</p></div>', esc_html__( 'That suggestion was already decided.', 'jhmg-ai-editor-for-divi-5' ));
        } elseif ( $notice === 'suggestion_failed' ) {
            printf('<div class="notice notice-error is-dismissible"><p>%s</p></div>', esc_html__( 'That suggestion could not be used: it may be gone, or you may not have permission to edit its page.', 'jhmg-ai-editor-for-divi-5' ));
        } elseif ( $notice === 'restore_failed' ) {
            printf('<div class="notice notice-error is-dismissible"><p>%s</p></div>', esc_html__( 'Could not restore that version.', 'jhmg-ai-editor-for-divi-5' ));
        }
    }

    private function diviCompatNotice(): void
    {
        $status = DiviCompat::status( DiviCompat::installedVersion() );
        if ( 'newer' !== $status['level'] ) {
            return;
        }
        echo '<div class="notice notice-info inline"><p>' . esc_html( $status['message'] ) . '</p></div>';
    }

    // ---------------------------------------------------------------
    // View: Dashboard
    // ---------------------------------------------------------------

    private function historySection(): void
    {
        $rows = HistoryService::recent( 5 );
        if ( [] === $rows ) {
            return;
        }
        ?>
        <h3 class="aied-section-title"><?php esc_html_e( 'Recent AI edits', 'jhmg-ai-editor-for-divi-5' ); ?></h3>
        <div class="aied-card">
            <p class="aied-muted"><?php esc_html_e( 'Every save made by an AI tool keeps the previous version when it can, whichever tool made it. The source is shown beside each one. Restore it here if an edit was not what you wanted.', 'jhmg-ai-editor-for-divi-5' ); ?></p>
            <table class="widefat striped">
                <tbody>
                <?php foreach ( $rows as $row ) :
                    $title = '' === $row['title'] ? __( '(no title)', 'jhmg-ai-editor-for-divi-5' ) : $row['title']; ?>
                    <tr>
                        <td><strong><?php echo esc_html( $title ); ?></strong></td>
                        <?php
                        $savedAt = (string) $row['saved_at'];
                        $ts      = strtotime( $savedAt );
                        $when    = false === $ts
                            ? $savedAt
                            /* translators: %s: how long ago, e.g. "5 minutes" */
                            : sprintf( __( '%s ago', 'jhmg-ai-editor-for-divi-5' ), human_time_diff( $ts ) );
                        ?>
                        <td title="<?php echo esc_attr( $savedAt ); ?>"><?php echo esc_html( $when ); ?></td>
                        <td><code><?php echo esc_html( HistorySources::describe( (string) $row['tool'], isset( $row['label'] ) ? (string) $row['label'] : null ) ); ?></code></td>
                        <td>
                            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"
                                  data-confirm="<?php echo esc_attr__( 'Restore the version saved before this AI edit?', 'jhmg-ai-editor-for-divi-5' ); ?>">
                                <input type="hidden" name="action" value="ai_editor_divi5_restore_page">
                                <input type="hidden" name="page_id" value="<?php echo esc_attr( (string) $row['page_id'] ); ?>">
                                <input type="hidden" name="version_id" value="<?php echo esc_attr( (string) $row['version_id'] ); ?>">
                                <?php wp_nonce_field( 'ai_editor_divi5_restore_page' ); ?>
                                <button type="submit" class="button"><?php esc_html_e( 'Restore previous version', 'jhmg-ai-editor-for-divi-5' ); ?></button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php
    }

    /**
     * The "What's new" panel: the top of the plugin's own Dashboard tab and nowhere else (it is called from viewDashboard only,
     * and is never an admin notice). Once per version per user; it carries no offer.
     */
    private function whatsNewCard(): void
    {
        $content = WhatsNew::content();
        if ( ! WhatsNew::shouldShow( $content, get_user_meta( get_current_user_id(), WhatsNew::META, true ), current_user_can( 'edit_pages' ) ) ) {
            return;
        }
        ?>
        <div class="aied-card aied-whats-new">
            <div class="aied-card__head">
                <h3><?php echo esc_html( $content['title'] ); ?></h3>
            </div>
            <ul class="ul-disc">
                <?php foreach ( $content['bullets'] as $bullet ) : ?>
                    <li><?php echo esc_html( $bullet ); ?></li>
                <?php endforeach; ?>
            </ul>
            <div class="aied-review__actions">
                <a href="<?php echo esc_url( $content['link']['url'] ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $content['link']['label'] ); ?><span class="screen-reader-text"> <?php esc_html_e( '(opens in a new tab)', 'jhmg-ai-editor-for-divi-5' ); ?></span></a>
                <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                    <input type="hidden" name="action" value="<?php echo esc_attr( WhatsNew::ACTION ); ?>">
                    <?php wp_nonce_field( WhatsNew::ACTION ); ?>
                    <button type="submit" class="button"><?php esc_html_e( 'Got it', 'jhmg-ai-editor-for-divi-5' ); ?></button>
                </form>
            </div>
        </div>
        <?php
    }

    /** One line when another tool's Divi abilities are present: the plugin's guidance, checks and undo work with them. */
    private function companionNotice(): void
    {
        $mcp = DiviMcpDetector::current();
        if ( ! $mcp['present'] ) {
            return;
        }
        ?>
        <div class="notice notice-info inline"><p><strong><?php esc_html_e( 'Designed to work alongside Divi\'s upcoming MCP:', 'jhmg-ai-editor-for-divi-5' ); ?></strong>
            <?php esc_html_e( 'design guidance, validation and undo are active.', 'jhmg-ai-editor-for-divi-5' ); ?></p></div>
        <?php
    }

    private function viewDashboard(): void
    {
        $summary  = UsageTracker::getSummary();
        $progress = $this->setupProgress( $summary );
        $connected = (int) $summary['total'] > 0;
        ?>
        <?php $this->whatsNewCard(); ?>
        <?php $this->suggestionsCard(); ?>
        <div class="aied-hello">
            <h1><?php esc_html_e( 'Welcome 👋', 'jhmg-ai-editor-for-divi-5' ); ?></h1>
            <p><?php esc_html_e( 'Edit your Divi 5 site by chatting with your AI assistant. Here’s what to do next.', 'jhmg-ai-editor-for-divi-5' ); ?></p>
        </div>

        <?php $this->companionNotice(); ?>

        <div class="aied-grid aied-grid--2">
            <!-- Primary action -->
            <div class="aied-card aied-card--primary">
                <?php if ( ! $connected ) : ?>
                    <span class="aied-eyebrow"><?php esc_html_e( 'Start here', 'jhmg-ai-editor-for-divi-5' ); ?></span>
                    <h2><?php esc_html_e( 'Connect your AI assistant', 'jhmg-ai-editor-for-divi-5' ); ?></h2>
                    <p><?php esc_html_e( 'Paste one config into Claude, Cursor, VS Code, Gemini, or ChatGPT — then edit your site in plain English.', 'jhmg-ai-editor-for-divi-5' ); ?></p>
                    <a class="button button-primary button-hero" href="<?php echo esc_url( add_query_arg(['page' => self::SLUG, 'tab' => 'connect'], admin_url('admin.php')) ); ?>">
                        <?php esc_html_e( 'Connect now', 'jhmg-ai-editor-for-divi-5' ); ?>
                    </a>
                <?php else : ?>
                    <span class="aied-eyebrow aied-eyebrow--ok">&#10003; <?php esc_html_e( 'Connected', 'jhmg-ai-editor-for-divi-5' ); ?></span>
                    <h2><?php esc_html_e( 'Try this in your AI assistant', 'jhmg-ai-editor-for-divi-5' ); ?></h2>
                    <p class="aied-try">“<?php esc_html_e( 'Change the hero heading on my Home page to “Built for you”.', 'jhmg-ai-editor-for-divi-5' ); ?>”</p>
                    <a class="button button-secondary" href="<?php echo esc_url( admin_url('edit.php?post_type=page') ); ?>"><?php esc_html_e( 'View your pages', 'jhmg-ai-editor-for-divi-5' ); ?></a>
                <?php endif; ?>
            </div>

            <!-- Setup progress -->
            <div class="aied-card">
                <div class="aied-card__head">
                    <h3><?php esc_html_e( 'Setup progress', 'jhmg-ai-editor-for-divi-5' ); ?></h3>
                    <span class="aied-muted"><?php echo esc_html( $progress['done'] . '/' . $progress['total'] ); ?></span>
                </div>
                <div class="aied-progress aied-progress--<?php echo esc_attr( (string) $progress['pct'] ); ?>"><span></span></div>
                <ul class="aied-checklist">
                    <?php foreach ( $progress['steps'] as $s ) : ?>
                        <li class="<?php echo $s['done'] ? 'is-done' : ''; ?>">
                            <span class="aied-check"><?php echo $s['done'] ? '&#10003;' : '&#9675;'; ?></span>
                            <?php echo esc_html( $s['label'] ); ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </div>
        </div>

        <?php $this->proCard(); ?>

        <!-- Achievements -->
        <h3 class="aied-section-title"><?php esc_html_e( 'Your results', 'jhmg-ai-editor-for-divi-5' ); ?></h3>
        <?php if ( $connected ) : ?>
            <div class="aied-stats">
                <div class="aied-stat"><span class="aied-stat__n"><?php echo esc_html( $summary['total'] ); ?></span><span class="aied-stat__l"><?php esc_html_e( 'AI edits processed', 'jhmg-ai-editor-for-divi-5' ); ?></span></div>
                <div class="aied-stat"><span class="aied-stat__n aied-pos"><?php echo esc_html( $summary['saved'] ); ?></span><span class="aied-stat__l"><?php esc_html_e( 'Changes saved', 'jhmg-ai-editor-for-divi-5' ); ?></span></div>
                <div class="aied-stat"><span class="aied-stat__n aied-warn"><?php echo esc_html( $summary['invalid'] ); ?></span><span class="aied-stat__l"><?php esc_html_e( 'Invalid layouts rejected', 'jhmg-ai-editor-for-divi-5' ); ?></span></div>
                <div class="aied-stat"><span class="aied-stat__n"><?php echo esc_html( $summary['today'] ); ?></span><span class="aied-stat__l"><?php esc_html_e( 'Today', 'jhmg-ai-editor-for-divi-5' ); ?></span></div>
            </div>
        <?php else : ?>
            <div class="aied-card aied-empty">
                <p><strong><?php esc_html_e( 'No activity yet', 'jhmg-ai-editor-for-divi-5' ); ?></strong></p>
                <p class="aied-muted"><?php esc_html_e( 'Connect your AI assistant and make your first edit — your results will show up here.', 'jhmg-ai-editor-for-divi-5' ); ?></p>
            </div>
        <?php endif; ?>

        <?php $this->reviewCard( (int) $summary['saved'] ); ?>

        <?php $this->historySection(); ?>
        <?php
    }

    /**
     * The one review reminder: Dashboard only, once the plugin has saved real work, per user, easy to dismiss.
     * No incentive, no pre-selected rating: it only links to this plugin's own review page.
     */
    private function reviewCard( int $saved ): void
    {
        $uid = get_current_user_id();
        if ( ! ReviewPrompt::shouldShow( $saved, get_user_meta( $uid, ReviewPrompt::META, true ), time() ) ) {
            return;
        }
        ?>
        <div class="aied-card aied-review">
            <div class="aied-card__head">
                <h3><?php esc_html_e( 'Is the AI Editor saving you time?', 'jhmg-ai-editor-for-divi-5' ); ?></h3>
            </div>
            <p class="aied-muted">
                <?php
                /* translators: %s: how many changes the AI assistant has saved so far. */
                echo esc_html( sprintf( _n( 'Your AI assistant has saved %s change so far. If the plugin works well for you, a short review on WordPress.org helps other Divi users find it. Honest feedback of any kind is welcome.', 'Your AI assistant has saved %s changes so far. If the plugin works well for you, a short review on WordPress.org helps other Divi users find it. Honest feedback of any kind is welcome.', $saved, 'jhmg-ai-editor-for-divi-5' ), number_format_i18n( $saved ) ) );
                ?>
            </p>
            <div class="aied-review__actions">
                <a class="button button-primary" href="<?php echo esc_url( ReviewPrompt::URL ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Leave a review', 'jhmg-ai-editor-for-divi-5' ); ?><span class="screen-reader-text"> <?php esc_html_e( '(opens in a new tab)', 'jhmg-ai-editor-for-divi-5' ); ?></span></a>
                <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                    <input type="hidden" name="action" value="ai_editor_divi5_review_later">
                    <?php wp_nonce_field( 'ai_editor_divi5_review_later' ); ?>
                    <button type="submit" class="button"><?php esc_html_e( 'Maybe later', 'jhmg-ai-editor-for-divi-5' ); ?></button>
                </form>
                <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                    <input type="hidden" name="action" value="ai_editor_divi5_review_done">
                    <?php wp_nonce_field( 'ai_editor_divi5_review_done' ); ?>
                    <button type="submit" class="button-link"><?php esc_html_e( 'Already did, or don\'t ask again', 'jhmg-ai-editor-for-divi-5' ); ?></button>
                </form>
            </div>
        </div>
        <?php
    }

    /**
     * The one Pro add-on notice: Dashboard only, dismissible per user. It has nine texts and shows the one that fits what
     * the person has already done (AddOnNote picks it from AddOnSignals); "Maybe later" hides it for 30 days,
     * "Don't ask again" for good. It is the only place in this plugin that names the Pro add-on.
     */
    private function proCard(): void
    {
        $uid     = get_current_user_id();
        $state   = AddOnNote::stateFromMeta( get_user_meta( $uid, AddOnNote::META, true ), get_user_meta( $uid, AddOnNote::LEGACY_META, true ) );
        if ( AddOnNote::hidden( $state, time() ) ) {
            return; // Put away: the usage log is not read at all.
        }
        $variant = AddOnNote::choose( AddOnSignals::gather(), $state, time() );
        if ( null === $variant ) {
            return;
        }
        $texts = [
            'shop'       => [ __( 'Changing prices or products?', 'jhmg-ai-editor-for-divi-5' ), __( 'The Pro add-on can create products as drafts, edit existing ones, and change regular prices across a category or a filter. You see before and after first, and recent changes can be undone.', 'jhmg-ai-editor-for-divi-5' ) ],
            'fields'     => [ __( 'Filling in custom fields?', 'jhmg-ai-editor-for-divi-5' ), __( 'The Pro add-on can write custom field values for you, for field keys your site already uses, with a preview and undo.', 'jhmg-ai-editor-for-divi-5' ) ],
            'components' => [ __( 'Editing a Divi Component?', 'jhmg-ai-editor-for-divi-5' ), __( 'The Pro add-on can change an existing Component and shows you where it appears first. Undo is included.', 'jhmg-ai-editor-for-divi-5' ) ],
            'text'       => [ __( 'Same change on many pages?', 'jhmg-ai-editor-for-divi-5' ), __( 'The Pro add-on can find and replace text across your site in one previewed, undoable step.', 'jhmg-ai-editor-for-divi-5' ) ],
            'menu'       => [ __( 'Want a mega menu?', 'jhmg-ai-editor-for-divi-5' ), __( 'The Pro add-on can turn your header menu into a mega menu with 14 layouts, and you can edit the result in Divi.', 'jhmg-ai-editor-for-divi-5' ) ],
            'styles'     => [ __( 'Your colours and fonts', 'jhmg-ai-editor-for-divi-5' ), __( 'The Pro add-on can create and change global colours, variables and presets for you, with undo.', 'jhmg-ai-editor-for-divi-5' ) ],
            'edited'     => [ __( 'Several pages, one look', 'jhmg-ai-editor-for-divi-5' ), __( 'You\'ve edited several pages. The Pro add-on can move all of them to a new design in one step, with a preview first. Recent changes can be undone.', 'jhmg-ai-editor-for-divi-5' ) ],
            'created'    => [ __( 'Building a whole site?', 'jhmg-ai-editor-for-divi-5' ), __( 'You\'ve created several pages. The Pro add-on can build a multi-page site as drafts you can review before anything goes live. Recent steps can be undone.', 'jhmg-ai-editor-for-divi-5' ) ],
            'default'    => [ __( 'Restyle a whole site in one step', 'jhmg-ai-editor-for-divi-5' ), __( 'The Pro add-on switches a page, or up to 25 pages at once, to another design. You see a preview first, and recent changes can be undone. It can also build a multi-page site as drafts and add a mega menu to your header.', 'jhmg-ai-editor-for-divi-5' ) ],
        ];
        [ $title, $body ] = $texts[ $variant ];
        ?>
        <div class="aied-card aied-procard">
            <div class="aied-card__head">
                <h3><?php echo esc_html( $title ); ?></h3>
            </div>
            <p class="aied-muted"><?php echo esc_html( $body ); ?></p>
            <div class="aied-procard__actions">
                <a class="button" href="<?php echo esc_url( self::PRO_URL ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'See what the Pro add-on does', 'jhmg-ai-editor-for-divi-5' ); ?><span class="screen-reader-text"> <?php esc_html_e( '(opens in a new tab)', 'jhmg-ai-editor-for-divi-5' ); ?></span></a>
                <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                    <input type="hidden" name="action" value="ai_editor_divi5_pro_card_later">
                    <input type="hidden" name="variant" value="<?php echo esc_attr( $variant ); ?>">
                    <?php wp_nonce_field( 'ai_editor_divi5_pro_card_later' ); ?>
                    <button type="submit" class="button"><?php esc_html_e( 'Maybe later', 'jhmg-ai-editor-for-divi-5' ); ?></button>
                </form>
                <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                    <input type="hidden" name="action" value="ai_editor_divi5_dismiss_pro_card">
                    <?php wp_nonce_field( 'ai_editor_divi5_dismiss_pro_card' ); ?>
                    <button type="submit" class="button-link"><?php esc_html_e( 'Don\'t ask again', 'jhmg-ai-editor-for-divi-5' ); ?></button>
                </form>
            </div>
        </div>
        <?php
    }

    // ---------------------------------------------------------------
    // View: Features
    // ---------------------------------------------------------------

    private function viewFeatures(): void
    {
        // [title, description, tools it covers] — the 23 tools your AI assistant can call.
        $features = [
            [ __( 'Edit pages in plain English', 'jhmg-ai-editor-for-divi-5' ), __( 'Tell your AI what to change and it updates the live Divi 5 layout — no builder, no copy-paste.', 'jhmg-ai-editor-for-divi-5' ), 'update_page_layout, edit_page_content' ],
            [ __( 'Validated, safe saves', 'jhmg-ai-editor-for-divi-5' ), __( 'Every change is checked against fixed rules for more than 80 Divi 5 block types before saving. A broken layout is refused with the exact reason, so it is never saved.', 'jhmg-ai-editor-for-divi-5' ), 'validate_layout' ],
            [ __( 'Read & understand any page', 'jhmg-ai-editor-for-divi-5' ), __( 'Your AI can list and read existing pages to make precise, context-aware edits.', 'jhmg-ai-editor-for-divi-5' ), 'list_divi_pages, get_page_layout' ],
            [ __( 'Match your site\'s colors and presets', 'jhmg-ai-editor-for-divi-5' ), __( 'Your AI can look up your site\'s own Divi colors, variables and presets and reuse them, and it is told when a page uses one your site does not have. This is read-only: it never creates, changes or deletes your global colors, variables or presets.', 'jhmg-ai-editor-for-divi-5' ), 'list_global_styles' ],
            [ __( 'Fit your site (post types, image sizes, ACF)', 'jhmg-ai-editor-for-divi-5' ), __( 'Your AI can look up your custom post types, taxonomies, image sizes and Advanced Custom Fields field groups (read-only), so pages match how your site is set up. It reads a page\'s or Project\'s custom field values only when it asks about that one post, and never your theme files.', 'jhmg-ai-editor-for-divi-5' ), 'get_site_structure' ],
            [ __( 'Know your WooCommerce products', 'jhmg-ai-editor-for-divi-5' ), __( 'Your AI can list and count your WooCommerce products with their prices, stock and categories (read-only), so shop pages and product copy use real data. It never changes a product.', 'jhmg-ai-editor-for-divi-5' ), 'list_products, get_product' ],
            [ __( 'Undo AI edits', 'jhmg-ai-editor-for-divi-5' ), __( 'Every AI save keeps the previous version, so you or your AI can browse the history and restore an earlier one.', 'jhmg-ai-editor-for-divi-5' ), 'list_page_history, get_page_history_entry, restore_page_version' ],
            [ __( 'Approval mode (optional)', 'jhmg-ai-editor-for-divi-5' ), __( 'Turn on "Require a preview before every save" in Settings and your AI must show a preview of every edit to a page\'s content before it can save it. Off by default.', 'jhmg-ai-editor-for-divi-5' ), 'dry_run' ],
            [ __( 'Lock parts of a page', 'jhmg-ai-editor-for-divi-5' ), __( 'Name a section or block LOCK in Divi\'s Layers panel and no change your AI makes through this plugin can alter or remove it. Rename the layer to release it. Changes made in the Divi builder itself are not stopped.', 'jhmg-ai-editor-for-divi-5' ), 'update_page_layout, edit_page_content, restore_page_version' ],
            [ __( 'Rewrite only the words', 'jhmg-ai-editor-for-divi-5' ), __( 'Your AI reads a page\'s words as a short table and writes new ones back, for example to translate a page into a new draft or proofread it. Only the words change, which is checked before saving.', 'jhmg-ai-editor-for-divi-5' ), 'page_texts' ],
            [ __( 'Suggestion mode (optional)', 'jhmg-ai-editor-for-divi-5' ), __( 'Turn it on in Settings and your AI\'s changes are checked and then wait on the Dashboard for you to preview, approve or reject. Off by default.', 'jhmg-ai-editor-for-divi-5' ), 'update_page_layout, edit_page_content, page_texts' ],
            [ __( 'Plain accessibility advice', 'jhmg-ai-editor-for-divi-5' ), __( 'Every save, check and preview says if heading levels are skipped, a heading, button or form field is empty or unlabeled, an image has no alt text, or text is hard to read. Advice only: it never blocks a save and is not a statement of compliance.', 'jhmg-ai-editor-for-divi-5' ), 'validate_layout, update_page_layout, edit_page_content' ],
            [ __( 'Match your own pages', 'jhmg-ai-editor-for-divi-5' ), __( 'In Settings, "Your site\'s look" reads your published pages and offers a design language made from your own colors, fonts, button corners and spacing. It is used only when you press the button.', 'jhmg-ai-editor-for-divi-5' ), 'get_style_guide, get_section_recipes' ],
            [ __( 'Create new pages (as drafts)', 'jhmg-ai-editor-for-divi-5' ), __( 'Generate brand-new pages from a prompt — always saved as a draft, validated, ready for you to review and publish.', 'jhmg-ai-editor-for-divi-5' ), 'create_page' ],
            [ __( 'Turn existing HTML into a Divi page', 'jhmg-ai-editor-for-divi-5' ), __( 'Give your AI some HTML and it rebuilds the content as a Divi 5 page: sections, columns, headings, text, buttons, images and every link. It previews first and saves only a draft. Scripts, forms, embeds and site navigation are never converted, and it tells you what it left out.', 'jhmg-ai-editor-for-divi-5' ), 'html_to_divi' ],
            [ __( 'Lab: answer a few questions, see a preview', 'jhmg-ai-editor-for-divi-5' ), __( 'The Lab tab builds a page from a few answers, with a live preview, and saves a draft. Your AI can fill in the words of a brief you started and never overwrites what you changed meanwhile. New: not yet confirmed with every assistant.', 'jhmg-ai-editor-for-divi-5' ), 'lab_build' ],
            [ __( 'Build entire websites', 'jhmg-ai-editor-for-divi-5' ), __( 'A built-in blueprint helps your AI plan a cohesive multi-page site (home, about, services, contact) with shared styling and links between the pages, then tells you how to finish setting it up yourself.', 'jhmg-ai-editor-for-divi-5' ), 'get_site_guide' ],
            [ __( 'Conversion-focused page generation', 'jhmg-ai-editor-for-divi-5' ), __( 'A built-in landing-page blueprint, design vocabulary and proven section patterns guide the AI to produce polished, on-brand pages with a strategic structure built to convert.', 'jhmg-ai-editor-for-divi-5' ), 'get_landing_guide, get_style_guide, get_section_recipes' ],
            [ __( 'Ten design languages', 'jhmg-ai-editor-for-divi-5' ), __( 'Colors, fonts, shape, spacing and things to avoid for ten complete looks, with text and background pairings checked for contrast. Your AI picks one before it builds, with any tool. Offered as a WordPress ability on WordPress 6.9 and later.', 'jhmg-ai-editor-for-divi-5' ), 'get-design-languages, get_style_guide' ],
            [ __( 'Proven section recipes', 'jhmg-ai-editor-for-divi-5' ), __( '71 tested section patterns your AI can filter by role, layout, mood, density and the persuasion stage of the page, then use in a design language and style kit.', 'jhmg-ai-editor-for-divi-5' ), 'get_section_recipes, get-variety-advice' ],
            [ __( 'Design check for any page', 'jhmg-ai-editor-for-divi-5' ), __( 'An advisory check of any Divi 5 page, whoever built it: text that cannot be read, Divi\'s grey placeholder images and stock buttons, ids your site does not have, and repetitive sections. It never blocks or changes anything and says what it could not check.', 'jhmg-ai-editor-for-divi-5' ), 'check-design' ],
            [ __( 'Undo for every tool', 'jhmg-ai-editor-for-divi-5' ), __( 'The previous version of a Divi page is kept before any tool changes it, including Divi\'s upcoming MCP (not yet tested against it), an application password or the REST API, and the Dashboard shows where each change came from. Choose the sources in Settings.', 'jhmg-ai-editor-for-divi-5' ), 'list-page-history, restore-page-version' ],
            [ __( 'Relevant images', 'jhmg-ai-editor-for-divi-5' ), __( 'Your AI looks in your Media Library first (read-only) and otherwise uses the built-in image pack, so pages do not ship with empty image slots. Nothing is downloaded from other sites.', 'jhmg-ai-editor-for-divi-5' ), 'list_media_images, get_image_guide' ],
        ];
        ?>
        <div class="aied-hello"><h1><?php esc_html_e( 'Features', 'jhmg-ai-editor-for-divi-5' ); ?></h1>
            <p><?php esc_html_e( 'Everything JHMG AI Editor for Divi 5 lets your AI assistant do on your Divi 5 site.', 'jhmg-ai-editor-for-divi-5' ); ?></p></div>

        <div class="aied-grid aied-grid--2">
            <?php foreach ( $features as [$t, $d, $tools] ) : ?>
                <div class="aied-card aied-feature">
                    <span class="aied-feature__badge aied-feature__badge--ok">&#10003;</span>
                    <div><h4><?php echo esc_html( $t ); ?></h4><p class="aied-muted"><?php echo esc_html( $d ); ?></p><p class="aied-muted"><code><?php echo esc_html( $tools ); ?></code></p></div>
                </div>
            <?php endforeach; ?>
        </div>
        <?php
    }

    // ---------------------------------------------------------------
    // View: Settings
    // ---------------------------------------------------------------

    /** The text a person pastes into their assistant so it uses this plugin's abilities beside Divi's own tools. */
    public static function aiInstructions(): string
    {
        return "When you work on a Divi 5 page, use the JHMG AI Editor abilities alongside the Divi tools:\n"
            . "1. Before building, call jhmg-ai-editor/get-design-languages and jhmg-ai-editor/get-section-recipes, pick one design language and the section recipes that fit, and read jhmg-ai-editor/get-style-guide.\n"
            . "2. Build or edit the page with any tool you like.\n"
            . "3. After building, call jhmg-ai-editor/validate-layout and jhmg-ai-editor/check-design on the page, and fix what they report.\n"
            . "4. If a change was wrong, undo it with jhmg-ai-editor/list-page-history and jhmg-ai-editor/restore-page-version.";
    }

    /** The Settings card with the paste-in text. */
    public function aiInstructionsCard(): void
    {
        $text = self::aiInstructions();
        ?>
        <div class="aied-card">
            <h3><?php esc_html_e( 'Instructions for your AI', 'jhmg-ai-editor-for-divi-5' ); ?></h3>
            <p class="aied-muted"><?php esc_html_e( 'Paste this into Claude, ChatGPT or Codex (a project, custom instructions or AGENTS.md) so your assistant uses this plugin\'s design guidance, checks and undo together with Divi\'s upcoming MCP. The abilities need WordPress 6.9 or later.', 'jhmg-ai-editor-for-divi-5' ); ?></p>
            <textarea class="large-text code" rows="8" readonly id="aied-ai-instructions"><?php echo esc_textarea( $text ); ?></textarea>
            <p><button type="button" class="button button-primary" data-copy="<?php echo esc_attr( $text ); ?>"><?php esc_html_e( 'Copy', 'jhmg-ai-editor-for-divi-5' ); ?></button></p>
        </div>
        <?php
    }

    /** The Settings card that chooses which sources of page changes keep an undo point. */
    public function historySourcesCard(): void
    {
        $settings = HistorySources::settings();
        ?>
        <div class="aied-card">
            <h3><?php esc_html_e( 'Undo for changes made by other tools', 'jhmg-ai-editor-for-divi-5' ); ?></h3>
            <p class="aied-muted"><?php esc_html_e( 'Before a Divi page is changed, the plugin keeps the previous version so you can restore it, even when the change was made by another tool, such as Divi\'s upcoming MCP. Choose which sources keep an undo point. The last 10 versions of each page are kept. A previous version is the page\'s content only, and it stays in your own database.', 'jhmg-ai-editor-for-divi-5' ); ?></p>
            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                <input type="hidden" name="action" value="ai_editor_divi5_history_sources">
                <?php wp_nonce_field( 'ai_editor_divi5_history_sources' ); ?>
                <?php foreach ( HistorySources::names() as $type => $name ) : ?>
                    <p><label>
                        <input type="checkbox" name="sources[<?php echo esc_attr( $type ); ?>]" value="1"<?php checked( $settings[ $type ] ); ?>>
                        <?php echo esc_html( $name ); ?>
                    </label></p>
                <?php endforeach; ?>
                <button type="submit" class="button"><?php esc_html_e( 'Save', 'jhmg-ai-editor-for-divi-5' ); ?></button>
            </form>
        </div>
        <?php
    }

    /** One swatch of a derived palette. Only a #rrggbb value is ever written into the style attribute. */
    private static function swatch( string $label, mixed $hex ): void
    {
        if ( ! is_string( $hex ) || 1 !== preg_match( '/^#[0-9a-f]{6}$/i', $hex ) ) {
            return;
        }
        printf(
            '<span style="display:inline-block;margin:0 10px 6px 0;text-align:center"><span style="display:block;width:56px;height:32px;border:1px solid #c3c4c7;background:%s"></span><small>%s</small></span>',
            esc_attr( $hex ),
            esc_html( $label )
        );
    }

    /** The Settings card that takes a design language from the site's own pages (Site DNA). */
    public function siteDnaCard(): void
    {
        $active  = SiteDnaStore::get();
        $user    = get_current_user_id();
        $preview = SiteDnaService::preview( $user );
        $lang    = null !== $preview && $preview['ok'] && is_array( $preview['language'] ) ? $preview['language'] : $active;
        $button  = static function ( string $do, string $label, bool $primary = false ): void {
            ?>
            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block">
                <input type="hidden" name="action" value="ai_editor_divi5_site_dna">
                <input type="hidden" name="site_dna" value="<?php echo esc_attr( $do ); ?>">
                <?php wp_nonce_field( 'ai_editor_divi5_site_dna' ); ?>
                <button type="submit" class="button<?php echo $primary ? ' button-primary' : ''; ?>"><?php echo esc_html( $label ); ?></button>
            </form>
            <?php
        };
        ?>
        <div class="aied-card" id="aied-site-dna">
            <h3><?php esc_html_e( 'Your site\'s look', 'jhmg-ai-editor-for-divi-5' ); ?></h3>
            <p class="aied-muted"><?php esc_html_e( 'New pages can look like the pages you already have. This reads the colours, fonts, button corners and section spacing your own pages use (it only reads, and changes nothing), makes a look from them called "site", and checks that every built-in section stays readable in it. Colours are changed only where they would not be readable, and the result lists every change. Nothing is used until you press the button.', 'jhmg-ai-editor-for-divi-5' ); ?></p>
            <?php if ( null !== $preview && ! $preview['ok'] ) : ?>
                <div class="notice notice-warning inline"><p><strong><?php esc_html_e( 'Not enough to make a look:', 'jhmg-ai-editor-for-divi-5' ); ?></strong>
                    <?php echo esc_html( implode( ' ', array_map( 'strval', $preview['problems'] ) ) ); ?></p></div>
            <?php endif; ?>
            <?php if ( null !== $lang ) :
                $colors = (array) $lang['colors'];
                $report = null !== $preview && $preview['ok'] ? (array) $preview['report'] : [];
                ?>
                <p><strong><?php echo esc_html( null !== $preview && $preview['ok'] ? __( 'The look found on your site:', 'jhmg-ai-editor-for-divi-5' ) : __( 'Your site\'s look is on:', 'jhmg-ai-editor-for-divi-5' ) ); ?></strong></p>
                <p>
                    <?php foreach ( [ 'bg' => __( 'Page', 'jhmg-ai-editor-for-divi-5' ), 'surface' => __( 'Cards', 'jhmg-ai-editor-for-divi-5' ), 'text' => __( 'Text', 'jhmg-ai-editor-for-divi-5' ), 'muted' => __( 'Quiet text', 'jhmg-ai-editor-for-divi-5' ), 'accent' => __( 'Accent', 'jhmg-ai-editor-for-divi-5' ), 'accent_text' => __( 'On accent', 'jhmg-ai-editor-for-divi-5' ), 'border' => __( 'Lines', 'jhmg-ai-editor-for-divi-5' ) ] as $key => $label ) {
                        self::swatch( $label, $colors[ $key ] ?? null );
                    } ?>
                </p>
                <p class="aied-muted"><?php
                    /* translators: 1: display font, 2: body font, 3: style kit id, 4: desktop section padding in px */
                    echo esc_html( sprintf( __( 'Fonts: %1$s and %2$s. Buttons and cards: the "%3$s" look. Sections: %4$dpx top and bottom on desktop.', 'jhmg-ai-editor-for-divi-5' ), (string) $lang['fonts']['display'], (string) $lang['fonts']['body'], (string) $lang['kit'], (int) $lang['section_space']['desktop'] ) );
                ?></p>
                <?php foreach ( [ 'adjusted' => __( 'Changed to stay readable', 'jhmg-ai-editor-for-divi-5' ), 'kept' => __( 'Kept from the built-in look', 'jhmg-ai-editor-for-divi-5' ) ] as $key => $heading ) :
                    $items = (array) ( $report[ $key ] ?? [] );
                    if ( [] === $items ) {
                        continue;
                    } ?>
                    <p><strong><?php echo esc_html( $heading ); ?>:</strong></p>
                    <ul class="ul-disc"><?php foreach ( $items as $item ) : ?><li><?php echo esc_html( (string) $item ); ?></li><?php endforeach; ?></ul>
                <?php endforeach; ?>
            <?php endif; ?>
            <p>
                <?php
                if ( null !== $preview && $preview['ok'] ) {
                    $button( 'use', __( 'Use this look', 'jhmg-ai-editor-for-divi-5' ), true );
                    $button( 'discard', __( 'Discard', 'jhmg-ai-editor-for-divi-5' ) );
                } else {
                    $button( 'read', null !== $active ? __( 'Read my site again', 'jhmg-ai-editor-for-divi-5' ) : __( 'Read my site\'s look', 'jhmg-ai-editor-for-divi-5' ), null === $active );
                    if ( null !== $active ) {
                        $button( 'remove', __( 'Remove it', 'jhmg-ai-editor-for-divi-5' ) );
                    }
                }
                ?>
            </p>
        </div>
        <?php
    }

    /** The Settings card for the optional Suggestion mode: changes wait for a person's approval. */
    public function suggestionModeCard(): void
    {
        $on = SuggestionMode::enabled();
        ?>
        <div class="aied-card">
            <h3><?php esc_html_e( 'Suggestion mode', 'jhmg-ai-editor-for-divi-5' ); ?></h3>
            <p class="aied-muted"><?php esc_html_e( 'When this is on, your AI assistant cannot change a page by itself. Its change is checked as always and then waits on the Dashboard, where you see the words that change, can open a real preview, and approve or reject it. An approved change is saved like any other and can be undone. Changes made in the Divi builder, new draft pages and the tools of other plugins are not held.', 'jhmg-ai-editor-for-divi-5' ); ?></p>
            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                <input type="hidden" name="action" value="ai_editor_divi5_toggle_suggestions">
                <?php wp_nonce_field( 'ai_editor_divi5_toggle_suggestions' ); ?>
                <label>
                    <input type="checkbox" name="suggestion_mode" value="1"<?php checked( $on ); ?>>
                    <?php esc_html_e( 'Hold every change for my approval', 'jhmg-ai-editor-for-divi-5' ); ?>
                </label>
                <button type="submit" class="button"><?php esc_html_e( 'Save', 'jhmg-ai-editor-for-divi-5' ); ?></button>
            </form>
        </div>
        <?php
    }

    /** The Dashboard card listing the suggestions waiting for a decision. Nothing at all when none waits. */
    private function suggestionsCard(): void
    {
        $rows = SuggestionStore::pending();
        if ( [] === $rows || ! current_user_can( 'edit_pages' ) ) {
            return;
        }
        ?>
        <div class="aied-card" id="aied-suggestions">
            <div class="aied-card__head">
                <h3><?php
                /* translators: %d: number of suggestions waiting */
                echo esc_html( sprintf( _n( '%d suggestion waiting for your approval', '%d suggestions waiting for your approval', count( $rows ), 'jhmg-ai-editor-for-divi-5' ), count( $rows ) ) ); ?></h3>
            </div>
            <p class="aied-muted"><?php esc_html_e( 'Your AI assistant proposed these changes. Nothing on the page has changed yet. Preview opens the suggested page in a new tab.', 'jhmg-ai-editor-for-divi-5' ); ?></p>
            <table class="widefat striped">
                <tbody>
                <?php foreach ( $rows as $row ) :
                    $title   = (string) get_the_title( (int) $row['page_id'] );
                    $title   = '' === $title ? __( '(no title)', 'jhmg-ai-editor-for-divi-5' ) : $title;
                    $ts      = strtotime( (string) $row['created_at'] . ' UTC' );
                    $when    = false === $ts ? (string) $row['created_at'] : sprintf( /* translators: %s: how long ago */ __( '%s ago', 'jhmg-ai-editor-for-divi-5' ), human_time_diff( $ts ) );
                    $full    = SuggestionStore::get( (int) $row['id'] );
                    $texts   = is_array( $full ) ? (array) ( $full['summary']['texts'] ?? [] ) : [];
                    ?>
                    <tr>
                        <td>
                            <strong><?php echo esc_html( $title ); ?></strong>
                            <div class="aied-muted"><?php echo esc_html( self::suggestionLine( (array) $row['summary'] ) ); ?> · <?php echo esc_html( $when ); ?> · <code><?php echo esc_html( (string) $row['tool'] ); ?></code></div>
                            <?php if ( [] !== $texts ) : ?>
                                <details>
                                    <summary><?php esc_html_e( 'Show the words that change', 'jhmg-ai-editor-for-divi-5' ); ?></summary>
                                    <ul>
                                    <?php foreach ( $texts as $t ) : ?>
                                        <li><del><?php echo esc_html( (string) ( $t['before'] ?? '' ) ); ?></del> → <ins><?php echo esc_html( (string) ( $t['after'] ?? '' ) ); ?></ins></li>
                                    <?php endforeach; ?>
                                    </ul>
                                </details>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php foreach ( [ 'preview' => [ 'ai_editor_divi5_suggestion_preview', '', __( 'Preview', 'jhmg-ai-editor-for-divi-5' ), 'button' ], 'approve' => [ 'ai_editor_divi5_suggestion_decide', 'approve', __( 'Approve and save', 'jhmg-ai-editor-for-divi-5' ), 'button button-primary' ], 'reject' => [ 'ai_editor_divi5_suggestion_decide', 'reject', __( 'Reject', 'jhmg-ai-editor-for-divi-5' ), 'button' ] ] as $kind => [ $action, $decision, $label, $class ] ) : ?>
                                <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block"<?php echo 'preview' === $kind ? ' target="_blank"' : ''; ?>>
                                    <input type="hidden" name="action" value="<?php echo esc_attr( $action ); ?>">
                                    <input type="hidden" name="suggestion_id" value="<?php echo esc_attr( (string) $row['id'] ); ?>">
                                    <?php if ( '' !== $decision ) : ?><input type="hidden" name="decision" value="<?php echo esc_attr( $decision ); ?>"><?php endif; ?>
                                    <?php wp_nonce_field( $action ); ?>
                                    <button type="submit" class="<?php echo esc_attr( $class ); ?>"><?php echo esc_html( $label ); ?></button>
                                </form>
                            <?php endforeach; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php
    }

    /**
     * One plain line about a suggestion for the Dashboard: how many words change, how many blocks, a new title.
     *
     * @param array<string,mixed> $summary SuggestionMode::summary()
     */
    public static function suggestionLine( array $summary ): string
    {
        $parts = [];
        $words = (int) ( $summary['text_changes'] ?? 0 );
        if ( $words > 0 ) {
            /* translators: %d: number of changed texts */
            $parts[] = sprintf( _n( '%d text changes', '%d texts change', $words, 'jhmg-ai-editor-for-divi-5' ), $words );
        }
        $layout = is_array( $summary['layout'] ?? null ) ? $summary['layout'] : [];
        $blocks = (int) ( $layout['added'] ?? 0 ) + (int) ( $layout['removed'] ?? 0 ) + (int) ( $layout['changed'] ?? 0 );
        if ( $blocks > 0 ) {
            /* translators: 1: blocks added, 2: removed, 3: changed */
            $parts[] = sprintf( __( 'blocks: %1$d added, %2$d removed, %3$d changed', 'jhmg-ai-editor-for-divi-5' ), (int) $layout['added'], (int) $layout['removed'], (int) $layout['changed'] );
        }
        if ( isset( $summary['new_title'] ) && is_string( $summary['new_title'] ) ) {
            /* translators: %s: the new page title */
            $parts[] = sprintf( __( 'new title: %s', 'jhmg-ai-editor-for-divi-5' ), $summary['new_title'] );
        }

        return [] === $parts ? __( 'a change to the page', 'jhmg-ai-editor-for-divi-5' ) : implode( ' · ', $parts );
    }

    /** The Settings card for the optional "Require a preview before every save" mode. */
    public function approvalCard(): void
    {
        $on = ApprovalMode::enabled();
        ?>
        <div class="aied-card">
            <h3><?php esc_html_e( 'Approval mode', 'jhmg-ai-editor-for-divi-5' ); ?></h3>
            <p class="aied-muted"><?php esc_html_e( 'When this is on, your AI assistant must preview every edit to a page\'s content before it can save it: it asks for a preview (nothing is saved), shows you the result, and only then repeats the change to save it. New pages are always drafts, and restoring an earlier version is the undo and needs no preview. Every save can still be undone. Off by default.', 'jhmg-ai-editor-for-divi-5' ); ?></p>
            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                <input type="hidden" name="action" value="ai_editor_divi5_toggle_approval">
                <?php wp_nonce_field( 'ai_editor_divi5_toggle_approval' ); ?>
                <label>
                    <input type="checkbox" name="require_preview" value="1"<?php checked( $on ); ?>>
                    <?php esc_html_e( 'Require a preview before every save', 'jhmg-ai-editor-for-divi-5' ); ?>
                </label>
                <button type="submit" class="button"><?php esc_html_e( 'Save', 'jhmg-ai-editor-for-divi-5' ); ?></button>
            </form>
        </div>
        <?php
    }

    /**
     * One truthful line for the Connect screen: has an AI assistant actually reached this site, and when. It reads the
     * usage log only, so it proves a request arrived (not merely that the endpoint answers in a browser).
     *
     * @param ?array{endpoint:string, client:string, age:int} $last the newest logged request, or null when there is none
     * @param string $ago a human "3 mins" for $last['age'] (the caller formats it, so this stays pure)
     */
    public static function lastRequestText( ?array $last, string $ago ): string
    {
        if ( null === $last ) {
            return __( 'No request from an AI assistant has reached this site yet. To set it up, open the Connect tab, then ask your assistant to list your Divi pages.', 'jhmg-ai-editor-for-divi-5' );
        }

        return sprintf(
            /* translators: 1: how long ago, such as "3 mins"; 2: the action the assistant ran; 3: the assistant's name */
            __( 'Last request from an AI assistant: %1$s ago (%2$s, %3$s).', 'jhmg-ai-editor-for-divi-5' ),
            $ago,
            $last['endpoint'],
            '' !== $last['client'] ? $last['client'] : __( 'unknown assistant', 'jhmg-ai-editor-for-divi-5' )
        );
    }

    private function viewSettings(): void
    {
        $key = ApiKey::get();
        // The key acts as one WordPress user; if that user cannot edit pages every call is refused (403).
        $keyUnusable = ! PageAccess::keyOwnerCanUse( ApiKey::getUserId(), 'user_can' );
        ?>
        <div class="aied-hello"><h1><?php esc_html_e( 'Settings', 'jhmg-ai-editor-for-divi-5' ); ?></h1>
            <p><?php esc_html_e( 'Your API key, sign-in and the rules for what your assistant may do.', 'jhmg-ai-editor-for-divi-5' ); ?></p></div>

        <?php if ( $keyUnusable ) : ?>
            <div class="notice notice-warning inline"><p><?php esc_html_e( 'The API key’s user can’t edit pages, so your AI assistant will be refused. Press “Regenerate” to create a key owned by you.', 'jhmg-ai-editor-for-divi-5' ); ?></p></div>
        <?php endif; ?>

        <!-- API key -->
        <div class="aied-card">
            <h3><?php esc_html_e( 'Your API key', 'jhmg-ai-editor-for-divi-5' ); ?></h3>
            <p class="aied-muted"><?php esc_html_e( 'Your API key authorizes your AI assistant to read and edit this site. Keep it private.', 'jhmg-ai-editor-for-divi-5' ); ?></p>
            <div class="aied-key-row">
                <code class="aied-key" id="aied-api-key" data-key="<?php echo esc_attr( $key ); ?>">••••••••••••••••••••••••</code>
                <button type="button" class="button" id="aied-toggle-key"><?php esc_html_e( 'Show', 'jhmg-ai-editor-for-divi-5' ); ?></button>
                <button type="button" class="button button-primary" data-copy="<?php echo esc_attr( $key ); ?>"><?php esc_html_e( 'Copy', 'jhmg-ai-editor-for-divi-5' ); ?></button>
                <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="aied-inline-form"
                      data-confirm="<?php echo esc_attr__( 'Regenerate the key? You will need to update your AI assistant.', 'jhmg-ai-editor-for-divi-5' ); ?>">
                    <input type="hidden" name="action" value="ai_editor_divi5_regenerate_key">
                    <?php wp_nonce_field( 'ai_editor_divi5_regenerate_key' ); ?>
                    <button type="submit" class="button aied-btn-danger"><?php esc_html_e( 'Regenerate', 'jhmg-ai-editor-for-divi-5' ); ?></button>
                </form>
            </div>
            <p class="aied-muted"><a href="<?php echo esc_url( add_query_arg( [ 'page' => self::SLUG, 'tab' => 'connect' ], admin_url( 'admin.php' ) ) ); ?>"><?php esc_html_e( 'To set up an assistant, open Connect', 'jhmg-ai-editor-for-divi-5' ); ?></a></p>
        </div>

        <?php $this->approvalCard(); ?>
        <?php $this->suggestionModeCard(); ?>
        <?php $this->siteDnaCard(); ?>
        <?php $this->historySourcesCard(); ?>
        <?php $this->aiInstructionsCard(); ?>
        <?php OAuthAdmin::card(); ?>

        <!-- Activity log -->
        <?php $recent = UsageTracker::getRecent(10); if ( ! empty( $recent ) ) : ?>
        <div class="aied-card">
            <div class="aied-card__head">
                <h3><?php esc_html_e( 'Recent activity', 'jhmg-ai-editor-for-divi-5' ); ?></h3>
                <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                    <input type="hidden" name="action" value="ai_editor_divi5_clear_usage">
                    <?php wp_nonce_field( 'ai_editor_divi5_clear_usage' ); ?>
                    <button type="submit" class="button"><?php esc_html_e( 'Clear log', 'jhmg-ai-editor-for-divi-5' ); ?></button>
                </form>
            </div>
            <table class="widefat striped aied-usage-table">
                <thead><tr>
                    <th><?php esc_html_e( 'Time', 'jhmg-ai-editor-for-divi-5' ); ?></th>
                    <th><?php esc_html_e( 'Action', 'jhmg-ai-editor-for-divi-5' ); ?></th>
                    <th><?php esc_html_e( 'Result', 'jhmg-ai-editor-for-divi-5' ); ?></th>
                    <th><?php esc_html_e( 'Assistant', 'jhmg-ai-editor-for-divi-5' ); ?></th>
                </tr></thead>
                <tbody>
                    <?php foreach ( $recent as $row ) : ?>
                        <tr>
                            <td><?php echo esc_html( date_i18n( 'M j, H:i', strtotime( $row['created_at'] ) ) ); ?></td>
                            <td><code><?php echo esc_html( $row['endpoint'] ); ?></code></td>
                            <td><span class="aied-result aied-result--<?php echo esc_attr( $row['result'] ); ?>"><?php echo esc_html( strtoupper( $row['result'] ) ); ?></span></td>
                            <td><?php echo $row['client'] ? esc_html( $row['client'] ) : '&#8212;'; ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
        <?php
    }
}
