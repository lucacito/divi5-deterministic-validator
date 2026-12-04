<?php
/**
 * The "What's new" panel at the top of the Pro tab: ONE announcement, all of its text in this file.
 *
 * To announce something new, change this file and raise `version`: the panel then shows once more for everyone who dismissed the
 * earlier one. Keep it short: a title, three to five one-line bullets and one link.
 *
 * @package JHMG_AI_Editor_For_Divi_5_Pro
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

return [
    'version' => '0.16',
    'title'   => __( 'What\'s new in Pro 0.16', 'jhmg-ai-editor-for-divi-5-pro' ),
    'bullets' => [
        __( 'Suggestion mode now covers find_replace_site and switch_design: each page\'s change waits for your approval.', 'jhmg-ai-editor-for-divi-5-pro' ),
        __( 'Header, footer and body edits and lab_restyle are refused while the mode is on; nothing is saved unapproved.', 'jhmg-ai-editor-for-divi-5-pro' ),
        __( 'Needs the free plugin 4.20.0; with an older one nothing is held and the tools work as before.', 'jhmg-ai-editor-for-divi-5-pro' ),
        __( 'New: not yet confirmed with every assistant.', 'jhmg-ai-editor-for-divi-5-pro' ),
    ],
    'link'    => [
        'label' => __( 'Read the full list of changes', 'jhmg-ai-editor-for-divi-5-pro' ),
        'url'   => 'https://divi5lab.com/plugins/divi-5-ai-editor',
    ],
];
