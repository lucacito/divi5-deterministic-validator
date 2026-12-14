<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * WordPress.org cuts a readme section that is too long and only tells the plugin authors, after the release
 * ("The Faq section is too long and was truncated"). Its parser (plugin-directory/readme/class-parser.php) allows 5,000 words
 * for the FAQ and the Changelog and 2,500 for any other section, counted on the raw text split on whitespace.
 *
 * The ceilings here sit below those limits so that a release which grows a section fails here first. When one fails, remove
 * repetition from the FAQ, or move the oldest releases from the readme into wp-plugin/changelog.txt. Do not raise a ceiling
 * to the real limit.
 */
final class ReadmeSectionLengthTest extends TestCase
{
    private const CEILINGS = [
        'Frequently Asked Questions' => 4800,
        'Changelog'                  => 4000,
    ];

    /** Everything else is merged into or shown beside the Description. */
    private const OTHER_CEILING = 2300;

    /** @return array<string,string> section title => raw body */
    private function sections(): array
    {
        $readme = (string) file_get_contents( __DIR__ . '/../wp-plugin/readme.txt' );
        preg_match_all( '/^== (.+?) ==[ \t]*$(.*?)(?=^== |\z)/ms', $readme, $m, PREG_SET_ORDER );

        return array_column( array_map( static fn( array $s ): array => [ $s[1], trim( $s[2] ) ], $m ), 1, 0 );
    }

    private function words( string $text ): int
    {
        return count( preg_split( '/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY ) ?: [] );
    }

    public function testEverySectionFitsWithinWordPressOrgsWordLimits(): void
    {
        $sections = $this->sections();
        foreach ( array_keys( self::CEILINGS ) as $title ) {
            $this->assertArrayHasKey( $title, $sections );
        }
        $over = [];
        foreach ( $sections as $title => $body ) {
            $ceiling = self::CEILINGS[ $title ] ?? self::OTHER_CEILING;
            $count   = $this->words( $body );
            if ( $count > $ceiling ) {
                $over[] = "{$title}: {$count} words, ceiling {$ceiling}";
            }
        }
        $this->assertSame( [], $over );
    }

    /** The demo link sits in the Description (shown first on the plugin page), without the share-tracking query. */
    public function testTheDemoVideoLinkIsInTheDescription(): void
    {
        $description = $this->sections()['Description'];
        $this->assertStringContainsString( "\nWatch the demo: https://youtu.be/flWjFfPh9B4\n", "\n" . $description . "\n" );
        $this->assertStringNotContainsString( 'youtu.be/flWjFfPh9B4?', $description );
        // Plugin Check keeps the Description under 2,500 characters (owner's rule of 2026-11-05).
        $this->assertLessThan( 2500, strlen( $description ) );
    }

    public function testOlderReleasesStayAvailableInChangelogTxt(): void
    {
        $this->assertStringContainsString( 'changelog.txt', $this->sections()['Changelog'] );
        $older = __DIR__ . '/../wp-plugin/changelog.txt';
        $this->assertFileExists( $older );
        $this->assertStringContainsString( '= 1.0.0 =', (string) file_get_contents( $older ) );
    }
}
