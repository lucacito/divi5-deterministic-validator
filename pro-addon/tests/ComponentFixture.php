<?php

declare(strict_types=1);

namespace AiEditorDivi5\Pro\Tests;

require_once __DIR__ . '/ThemeLayoutFixture.php';
require_once __DIR__ . '/DiviComponentShims.php';

/**
 * The real component templates of fixtures/components/library-5.15.json as library posts: 301 section with a Slot,
 * 302 row, 303 module, 304 a section holding another component; 305 a library item that is not global.
 */
trait ComponentFixture
{
    use ThemeLayoutFixture;

    private const SECTION = 301;
    private const ROW     = 302;
    private const MODULE  = 303;
    private const NESTED  = 304;

    private static function template( string $name ): string
    {
        $lib = json_decode( (string) file_get_contents( __DIR__ . '/../../fixtures/components/library-5.15.json' ), true );

        return (string) $lib['templates'][ $name ]['post_content'];
    }

    private function setUpComponents(): void
    {
        $this->setUpThemeBuilder();
        $this->themePost( self::SECTION, 'et_pb_layout', 'publish', [], self::template( 'section-with-slot' ) );
        $this->themePost( self::ROW, 'et_pb_layout', 'publish', [], self::template( 'row' ) );
        $this->themePost( self::MODULE, 'et_pb_layout', 'publish', [], self::template( 'module' ) );
        $this->themePost( self::NESTED, 'et_pb_layout', 'publish', [], self::template( 'nested' ) );
        $this->themePost( 305, 'et_pb_layout', 'publish', [], self::template( 'module' ) );
        $GLOBALS['__divi_components'] = [ self::SECTION, self::ROW, self::MODULE, self::NESTED ];
        $GLOBALS['__wp_transients']   = [];
        $GLOBALS['__wp_caps']['edit_others_pages'] = true;
        $GLOBALS['__wp_caps']['read_post']         = true;
    }

    private function tearDownComponents(): void
    {
        unset( $GLOBALS['__divi_components'] );
        $this->tearDownThemeBuilder();
    }
}
