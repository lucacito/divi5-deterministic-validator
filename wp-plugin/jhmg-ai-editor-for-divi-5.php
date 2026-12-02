<?php
/**
 * Plugin Name:       JHMG AI Editor for Divi 5
 * Description:       Let your AI assistant (Claude, ChatGPT, Cursor) read and edit Divi 5 pages with natural language. Every AI edit is checked before it is saved, so a broken page is never saved by an AI edit.
 * Version:           4.19.1
 * Requires at least: 6.0
 * Requires PHP:      8.1
 * Author:            JHMG
 * Author URI:        https://divi5lab.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       jhmg-ai-editor-for-divi-5
 * Domain Path:       /languages
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

define('AI_EDITOR_DIVI5_VERSION', '4.19.1');
define('AI_EDITOR_DIVI5_MIN_PHP', '8.1');
define('AI_EDITOR_DIVI5_MIN_WP',  '6.0');
define('AI_EDITOR_DIVI5_FILE',    __FILE__);

// ---------------------------------------------------------------
// Activation — check requirements, create DB table, generate API key
// ---------------------------------------------------------------

register_activation_hook(__FILE__, function (): void {
    if (version_compare(PHP_VERSION, AI_EDITOR_DIVI5_MIN_PHP, '<')) {
        deactivate_plugins(plugin_basename(__FILE__));
        wp_die(esc_html(sprintf(
            'JHMG AI Editor for Divi 5 requires PHP %s or higher. Your server is running PHP %s.',
            AI_EDITOR_DIVI5_MIN_PHP,
            PHP_VERSION
        )));
    }

    if (version_compare(get_bloginfo('version'), AI_EDITOR_DIVI5_MIN_WP, '<')) {
        deactivate_plugins(plugin_basename(__FILE__));
        wp_die(esc_html(sprintf(
            'JHMG AI Editor for Divi 5 requires WordPress %s or higher.',
            AI_EDITOR_DIVI5_MIN_WP
        )));
    }

    require_once __DIR__ . '/src/autoload.php';

    AiEditorDivi5\WP\UsageTracker::createTable();
    AiEditorDivi5\WP\HistoryTable::ensureReady(true);
    AiEditorDivi5\WP\StudioTable::ensureReady(true);
    AiEditorDivi5\WP\SuggestionTable::ensureReady(true);

    if (get_option('ai_editor_divi5_api_key', '') === '') {
        AiEditorDivi5\WP\ApiKey::generate();
    }

    flush_rewrite_rules();
});

// ---------------------------------------------------------------
// Deactivation
// ---------------------------------------------------------------

register_deactivation_hook(__FILE__, function (): void {
    flush_rewrite_rules();
});

// ---------------------------------------------------------------
// Runtime requirements check (graceful degradation)
// ---------------------------------------------------------------

if (version_compare(PHP_VERSION, AI_EDITOR_DIVI5_MIN_PHP, '<')) {
    add_action('admin_notices', function (): void {
        printf(
            '<div class="notice notice-error"><p><strong>JHMG AI Editor for Divi 5</strong> requires PHP %s or higher and has been disabled. Your server runs PHP %s.</p></div>',
            esc_html(AI_EDITOR_DIVI5_MIN_PHP),
            esc_html(PHP_VERSION)
        );
    });
    return;
}

// ---------------------------------------------------------------
// Load all plugin classes
// ---------------------------------------------------------------

require_once __DIR__ . '/src/autoload.php';

AiEditorDivi5\WP\HistoryTable::register();
AiEditorDivi5\WP\OAuthRoutes::register();
AiEditorDivi5\WP\Abilities::register();
AiEditorDivi5\WP\HistoryCapture::register();

// ---------------------------------------------------------------
// Register REST routes
// ---------------------------------------------------------------

add_action('rest_api_init', function (): void {
    (new AiEditorDivi5\WP\RestController())->register_routes();
    (new AiEditorDivi5\WP\McpHandler())->register_routes();
    (new AiEditorDivi5\WP\OpenApiSpec())->register_routes();
});

// ---------------------------------------------------------------
// Admin UI
// ---------------------------------------------------------------

if (is_admin()) {
    (new AiEditorDivi5\WP\AdminPage())->register();
}
