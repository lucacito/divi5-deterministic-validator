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
    'version' => '0.18',
    'title'   => __( 'What\'s new in Pro 0.18', 'jhmg-ai-editor-for-divi-5-pro' ),
    'bullets' => [
        __( 'Your assistant can now turn a client\'s article into a draft blog post from a saved Divi Library layout.', 'jhmg-ai-editor-for-divi-5-pro' ),
        __( 'You rename one layer of the layout to start with BODY, once; everything else in the layout stays as it was.', 'jhmg-ai-editor-for-divi-5-pro' ),
        __( 'You see a preview first, the post is always a draft, and it can be undone under Recent Pro changes.', 'jhmg-ai-editor-for-divi-5-pro' ),
        __( 'New: not yet confirmed with a real client\'s own layout.', 'jhmg-ai-editor-for-divi-5-pro' ),
    ],
    'link'    => [
        'label' => __( 'Read the full list of changes', 'jhmg-ai-editor-for-divi-5-pro' ),
        'url'   => 'https://divi5lab.com/plugins/divi-5-ai-editor',
    ],
];
