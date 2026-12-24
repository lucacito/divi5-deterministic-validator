<?php
/**
 * Dev-only half of scripts/html-styles-differential.cjs: prints, for every case, what HtmlStyles::resolve() claims for each
 * element marked role="k...". Usage: php scripts/html-styles-differential.php corpus|<cases.json>   (JSON on stdout)
 * `corpus` reads tests/Support/html-styles-browser-cases.php; a JSON file is {name: html}.
 */
declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/../tests/bootstrap.php';
require_once __DIR__ . '/../wp-plugin/src/autoload.php';

use AiEditorDivi5\WP\HtmlSource;
use AiEditorDivi5\WP\HtmlStyles;

function aied_summary( string $prop, mixed $got ): mixed {
    if ( in_array( $prop, [ 'padding', 'max_width', 'radius' ], true ) ) {
        return $got;
    }
    if ( 'background' === $prop ) {
        return 'set' === $got['state'] ? $got['value'] : $got['state'];
    }
    if ( 'unresolved' === $got['state'] ) {
        return 'unresolved';
    }

    return null === $got['value'] ? 'no-value' : $got['value'];
}

$arg   = $argv[1] ?? 'corpus';
$cases = [];
if ( 'corpus' === $arg ) {
    foreach ( require __DIR__ . '/../tests/Support/html-styles-browser-cases.php' as $name => $case ) {
        $cases[ $name ] = $case[0];
    }
} else {
    $cases = json_decode( (string) file_get_contents( $arg ), true, 512, JSON_THROW_ON_ERROR );
}
$out = [];
foreach ( $cases as $name => $html ) {
    $s = HtmlSource::parse( $html );
    if ( null !== $s['error'] ) {
        $out[ $name ] = [ 'html' => $html, 'error' => $s['error'], 'claims' => [] ];
        continue;
    }
    $r      = HtmlStyles::resolve( $s['body'], $s['css'], $s['inline'], $s['presentational'], HtmlStyles::document( $s ) );
    $xp     = new DOMXPath( $s['body']->ownerDocument );
    $claims = [];
    foreach ( $xp->query( '//*[@role]' ) as $el ) {
        $role = $el->getAttribute( 'role' );
        if ( isset( $claims[ $role ] ) || ! isset( $r['nodes'][ $el->getNodePath() ] ) ) {
            continue;
        }
        $rec = $r['nodes'][ $el->getNodePath() ];
        $c   = [];
        foreach ( [ 'color', 'family', 'size', 'weight', 'align', 'background', 'padding', 'max_width', 'radius' ] as $prop ) {
            $c[ $prop ] = aied_summary( $prop, $rec[ $prop ] );
        }
        $claims[ $role ] = $c;
    }
    $out[ $name ] = [ 'html' => $html, 'error' => null, 'claims' => $claims, 'repaired' => $r['repaired'] ];
}
echo json_encode( $out, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE );
