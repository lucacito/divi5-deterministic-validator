<?php
/**
 * Dev-only: (re)writes the differential corpus files of HtmlStylesTest::testTheBrowserAgrees from what the resolver claims NOW.
 * Run it ONLY after scripts/html-styles-differential.cjs reported every claimed value equal to Chromium's for the same cases
 * (`node scripts/html-styles-differential.cjs corpus`, or the JSON files given here): this script does not measure anything.
 *
 *   php scripts/html-styles-record.php rewrite                       tests/Support/html-styles-browser-cases.php, HTML kept, expectations renewed
 *   php scripts/html-styles-record.php add <out.php> <cases.json>... a new corpus file from {name: html} files (the header is kept when the file exists)
 */
declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/../tests/bootstrap.php';
require_once __DIR__ . '/../wp-plugin/src/autoload.php';

use AiEditorDivi5\WP\HtmlSource;
use AiEditorDivi5\WP\HtmlStyles;
use Divi5Validator\Tests\HtmlStylesTest;

/** @return array<string,array<string,mixed>>|null */
function aied_claims( string $html ): ?array {
    $s = HtmlSource::parse( $html );
    if ( null !== $s['error'] ) {
        return null;
    }
    $r      = HtmlStyles::resolve( $s['body'], $s['css'], $s['inline'], $s['presentational'], HtmlStyles::document( $s ) );
    $xp     = new DOMXPath( $s['body']->ownerDocument );
    $claims = [];
    foreach ( $xp->query( '//*[@role]' ) as $el ) {
        $role = $el->getAttribute( 'role' );
        if ( isset( $claims[ $role ] ) || ! isset( $r['nodes'][ $el->getNodePath() ] ) ) {
            continue;
        }
        foreach ( [ 'color', 'family', 'size', 'weight', 'align', 'background', 'padding', 'max_width', 'radius' ] as $prop ) {
            $claims[ $role ][ $prop ] = HtmlStylesTest::summary( $prop, $r['nodes'][ $el->getNodePath() ][ $prop ] );
        }
    }

    return $claims;
}

function aied_line( string $name, string $html, array $claims ): string {
    return '    ' . var_export( $name, true ) . ' => [ ' . var_export( $html, true ) . ', ' . preg_replace( '/\n\s*/', ' ', var_export( $claims, true ) ) . ' ],';
}

$mode = $argv[1] ?? '';
if ( 'rewrite' === $mode ) {
    $file    = __DIR__ . '/../tests/Support/html-styles-browser-cases.php';
    $src     = (string) file_get_contents( $file );
    $head    = substr( $src, 0, strpos( $src, "\nreturn [\n" ) );
    $lines   = [];
    $changed = 0;
    foreach ( require $file as $name => $case ) {
        $claims = str_contains( $name, 'dt-bom' ) ? $case[1] : aied_claims( $case[0] ); // the BOM case is measured through a file load
        if ( null === $claims ) {
            fwrite( STDERR, "not parsed: $name\n" );
            exit( 1 );
        }
        // Only the roles the corpus already pins (elements only one parser builds were left out when it was recorded).
        $claims  = array_intersect_key( $claims, $case[1] ) + array_diff_key( $case[1], $claims );
        $changed += $claims === $case[1] ? 0 : 1;
        $lines[] = aied_line( $name, $case[0], $claims === $case[1] ? $case[1] : $claims );
    }
    file_put_contents( $file, $head . "\nreturn [\n" . implode( "\n", $lines ) . "\n];\n" );
    echo count( $lines ) . " cases, $changed with changed expectations\n";
    exit( 0 );
}
if ( 'add' === $mode && isset( $argv[2], $argv[3] ) ) {
    $file  = $argv[2];
    $head  = "<?php\n\nreturn [";
    if ( is_file( $file ) ) {
        $src  = (string) file_get_contents( $file );
        $head = substr( $src, 0, strpos( $src, "\nreturn [\n" ) ) . "\nreturn [";
    }
    $lines = [];
    foreach ( array_slice( $argv, 3 ) as $json ) {
        foreach ( json_decode( (string) file_get_contents( $json ), true, 512, JSON_THROW_ON_ERROR ) as $name => $html ) {
            $claims = aied_claims( $html );
            if ( null !== $claims && array() !== $claims ) {
                $lines[ $name ] = aied_line( $name, $html, $claims );
            }
        }
    }
    file_put_contents( $file, $head . "\n" . implode( "\n", $lines ) . "\n];\n" );
    echo count( $lines ) . " cases written to $file\n";
    exit( 0 );
}
fwrite( STDERR, "usage: html-styles-record.php rewrite | add <out.php> <cases.json>...\n" );
exit( 2 );
