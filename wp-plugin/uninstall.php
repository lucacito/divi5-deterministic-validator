<?php
// Runs when the plugin is deleted from the WordPress admin.

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

require_once __DIR__ . '/src/autoload.php';
AiEditorDivi5\WP\UsageTracker::dropTable();
AiEditorDivi5\WP\ApiKey::delete();
// Studio preview drafts first: deleting them also removes their history rows, so the history table must still exist.
AiEditorDivi5\WP\StudioPreview::cleanupAll();
AiEditorDivi5\WP\HistoryStore::deleteAll();
AiEditorDivi5\WP\OAuthTable::drop();
AiEditorDivi5\WP\StudioStore::deleteAll();
AiEditorDivi5\WP\StudioTable::drop();
AiEditorDivi5\WP\SuggestionStore::deleteAll();
AiEditorDivi5\WP\SuggestionTable::drop();
delete_transient( AiEditorDivi5\WP\StudioAjax::SWEEP_TRANSIENT );
delete_option('ai_editor_divi5_db_version');
delete_option( AiEditorDivi5\WP\ApprovalMode::OPTION );
delete_option( AiEditorDivi5\WP\SuggestionMode::OPTION );
delete_option( AiEditorDivi5\WP\SiteDnaStore::OPTION );
delete_option( AiEditorDivi5\WP\OAuthSettings::OPTION );
delete_option( AiEditorDivi5\WP\HistorySources::OPTION );
// The aied_prev_* preview transients are not deleted here: each one expires on its own within 30 minutes.
delete_metadata( 'user', 0, 'aied_pro_card_dismissed', '', true );
delete_metadata( 'user', 0, AiEditorDivi5\WP\AddOnNote::META, '', true );
delete_metadata( 'user', 0, AiEditorDivi5\WP\ReviewPrompt::META, '', true );
delete_metadata( 'user', 0, AiEditorDivi5\WP\WhatsNew::META, '', true );
