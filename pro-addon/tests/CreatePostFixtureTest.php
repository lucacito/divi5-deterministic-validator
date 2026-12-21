<?php

declare(strict_types=1);

namespace AiEditorDivi5\Pro\Tests;

use AiEditorDivi5\WP\LayoutGate;
use AiEditorDivi5\WP\LockedBlocks;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../src/autoload.php';

/** The two "library layout" fixtures every create_post test builds on. */
class CreatePostFixtureTest extends TestCase
{
    /** @return array<string,array{string}> */
    public static function fixtures(): array
    {
        return [ 'text marker' => [ 'create-post-layout.txt' ], 'container marker' => [ 'create-post-layout-container.txt' ] ];
    }

    #[DataProvider( 'fixtures' )]
    public function testFixturesPassTheLayoutGate( string $file ): void
    {
        $content = (string) file_get_contents( __DIR__ . '/fixtures/' . $file );
        $result  = LayoutGate::check( $content );
        $this->assertTrue( $result->isValid(), json_encode( $result->toArray() ) ?: '' );
        $this->assertSame( [], LockedBlocks::labels( $content ), 'a BODY marker must not read as a lock' );
        foreach ( [ 'Author box fixed text', 'Disclaimer one.', 'Disclaimer four.', 'divi/post-title', 'BODY client text', 'Body placeholder' ] as $needle ) {
            $this->assertSame( 1, substr_count( $content, $needle ), $needle );
        }
    }
}
