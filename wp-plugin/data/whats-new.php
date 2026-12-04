<?php
/**
 * The "What's new" panel on the plugin's own Dashboard: ONE announcement, all of its text in this file.
 *
 * To announce something new, change this file and raise `version`: the panel then shows once more for everyone who dismissed the
 * earlier one. Keep it short: a title, three to five one-line bullets and one link. Strings are written as translatable literals
 * so they can be extracted; this file is only read on the plugin's own screens (see WhatsNew).
 *
 * @package JHMG_AI_Editor_For_Divi_5
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

return [
    'version' => '4.20',
    'title'   => __( 'What\'s new in 4.20', 'jhmg-ai-editor-for-divi-5' ),
    'bullets' => [
        __( 'Lock a part of a page: name its layer LOCK in Divi and no change made through this plugin can touch it.', 'jhmg-ai-editor-for-divi-5' ),
        __( 'New tool page_texts: your assistant rewrites only the words of a page, for example to translate it into a draft.', 'jhmg-ai-editor-for-divi-5' ),
        __( 'Optional Suggestion mode (Settings): your assistant\'s changes wait on the Dashboard for you to approve.', 'jhmg-ai-editor-for-divi-5' ),
        __( 'Plain accessibility advice on every check, and Settings can learn the look of your own pages.', 'jhmg-ai-editor-for-divi-5' ),
        __( 'These are new and not yet confirmed with every assistant.', 'jhmg-ai-editor-for-divi-5' ),
    ],
    'link'    => [
        'label' => __( 'See the full changelog', 'jhmg-ai-editor-for-divi-5' ),
        'url'   => 'https://wordpress.org/plugins/jhmg-ai-editor-for-divi-5/#developers',
    ],
];
