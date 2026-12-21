<?php

declare(strict_types=1);

namespace AiEditorDivi5\Pro\Tests;

use AiEditorDivi5\Pro\Compat;
use AiEditorDivi5\Pro\Posts\PostSupport;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../wp-plugin/src/autoload.php';
require_once __DIR__ . '/../src/autoload.php';

final class PostSupportTest extends TestCase
{
    public function testAllPresentIsSupported(): void
    {
        $this->assertNull( PostSupport::unsupported( 'create_post' ) );
    }

    public function testAMissingClassOrMethodGivesTheExactMessage(): void
    {
        $expected = 'create_post needs a newer version of the free plugin "JHMG AI Editor for Divi 5". Update the free plugin; the other Pro tools keep working.';
        $this->assertSame( $expected, PostSupport::message( 'create_post' ) );
        $noConverter = static fn ( string $c ): bool => 'AiEditorDivi5\\WP\\HtmlToDivi' !== $c && class_exists( $c );
        $this->assertSame( $expected, PostSupport::unsupported( 'create_post', \Closure::fromCallable( $noConverter ) ) );
        $noDecode = static fn ( string $c, string $m ): bool => ! ( 'AiEditorDivi5\\WP\\BlockAttrs' === $c && 'decode' === $m ) && method_exists( $c, $m );
        $this->assertSame( $expected, PostSupport::unsupported( 'create_post', null, \Closure::fromCallable( $noDecode ) ) );
    }

    public function testNoneOfItIsInCompat(): void
    {
        $this->assertSame( [], array_values( array_intersect( PostSupport::REQUIRED_CLASSES, Compat::REQUIRED_CLASSES ) ), 'a class every Pro tool needs would switch them all off on an older free plugin' );
    }

    public function testEveryRequiredMethodIsPublicStaticInTheFreePlugin(): void
    {
        foreach ( PostSupport::REQUIRED_METHODS as [ $class, $method ] ) {
            $m = new \ReflectionMethod( $class, $method );
            $this->assertTrue( $m->isPublic() && $m->isStatic(), $class . '::' . $method );
        }
    }
}
