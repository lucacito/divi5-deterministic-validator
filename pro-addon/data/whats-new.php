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
    'version' => '0.17',
    'title'   => __( 'What\'s new in Pro 0.17', 'jhmg-ai-editor-for-divi-5-pro' ),
    'bullets' => [
        __( 'Your assistant can now restyle or rewrite a Divi Component, once for every page that uses it.', 'jhmg-ai-editor-for-divi-5-pro' ),
        __( 'You see the list of pages first, and every change can be undone under Recent Pro changes.', 'jhmg-ai-editor-for-divi-5-pro' ),
        __( 'It changes existing components only: creating and detaching stay in the Divi builder.', 'jhmg-ai-editor-for-divi-5-pro' ),
        __( 'New: not yet confirmed with every assistant.', 'jhmg-ai-editor-for-divi-5-pro' ),
    ],
    'link'    => [
        'label' => __( 'Read the full list of changes', 'jhmg-ai-editor-for-divi-5-pro' ),
        'url'   => 'https://divi5lab.com/plugins/divi-5-ai-editor',
    ],
];
