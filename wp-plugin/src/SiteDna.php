<?php

declare(strict_types=1);

namespace AiEditorDivi5\WP;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Site DNA: a design language taken from the site itself. The ten shipped languages decide the look of a new page; a site that
 * already has its own colours, fonts and spacing would see every new page look like a template next to the old ones. This turns
 * what SiteDnaScan read from the site's pages into one more language, `site`, that the guides, Lab and the recipes use like
 * any other.
 *
 * It is deterministic and conservative:
 *  - the colours are the site's own wherever they are readable, and adjusted by the smallest step where they are not (every
 *    adjustment is reported); a site with no readable colours of its own is refused, never invented;
 *  - the fonts are the site's only where the plugin has proof that the family has the weights the language uses
 *    (data/font-weights.json); otherwise the skeleton's fonts stay and the report says so;
 *  - the skeleton (type roles, which layouts are favoured, prose that names no colour) comes from a shipped language: a light
 *    one or a dark one, chosen by the site's background;
 *  - the result is only returned when proof() finds nothing: the palette invariants every shipped language meets, a valid
 *    language record, and every one of the recipes of the library resolved under it with no text a visitor cannot read.
 *    A language that fails is refused with the reasons, never served.
 */
final class SiteDna
{
    public const ID = 'site';

    private const WEIGHTS = __DIR__ . '/../data/font-weights.json';
    private const NAMES   = __DIR__ . '/../data/google-fonts-names.txt';

    private const LIGHT_BASE = 'corporate-trust';
    private const DARK_BASE  = 'glass-dark';

    /** Shipped kits are chosen among the default kits of the ten shipped languages, by the site's own button radius. */
    private const DEFAULT_RADIUS = 4;

    /** @var ?array<string,array<string,mixed>> */
    private static ?array $weights = null;

    /**
     * @param array<string,mixed> $scan SiteDnaScan::scan()
     * @return array{ok:bool, language:?array<string,mixed>, report:array<string,mixed>, problems:list<string>}
     */
    public static function derive( array $scan ): array
    {
        $report = [ 'pages' => (int) ( $scan['pages'] ?? 0 ), 'adjusted' => [], 'kept' => [], 'from_site' => [] ];
        $fail   = static fn ( string $why ): array => [ 'ok' => false, 'language' => null, 'report' => $report, 'problems' => [ $why ] ];

        $bgs   = array_keys( (array) ( $scan['bg'] ?? [] ) );
        $texts = array_keys( (array) ( $scan['text'] ?? [] ) );
        if ( [] === $bgs && [] === $texts && [] === (array) ( $scan['button_bg'] ?? [] ) && [] === (array) ( $scan['accents'] ?? [] ) ) {
            return $fail( 'The site\'s pages carry no colour of their own that can be read, so there is nothing to take a look from.' );
        }

        // Background: the most used neutral section colour, else white.
        $bg = '#ffffff';
        foreach ( $bgs as $c ) {
            if ( SiteDnaScan::backdrop( (string) $c ) ) {
                $bg = (string) $c;
                break;
            }
        }
        if ( '#ffffff' !== $bg ) {
            $report['from_site'][] = 'background';
        }
        $dark = self::lum( $bg ) < 0.18;

        $surface = $dark ? self::mix( $bg, '#ffffff', 0.08 ) : ( '#ffffff' === $bg ? '#f4f5f7' : '#ffffff' );

        // Text: the most used text colour that reads strongly on the page and on cards, else a plain one.
        $text = $dark ? '#f4f5f7' : '#1a1a1a';
        foreach ( $texts as $c ) {
            $c = (string) $c;
            if ( DesignLanguages::contrast( $c, $bg ) >= 7.0 && DesignLanguages::contrast( $c, $surface ) >= 7.0 ) {
                $text = $c;
                $report['from_site'][] = 'text';
                break;
            }
        }
        if ( ! in_array( 'text', $report['from_site'], true ) ) {
            $report['adjusted'][] = 'text: the site\'s text colours are not strong enough on its background, so a plain ' . ( $dark ? 'light' : 'dark' ) . ' text colour is used';
        }

        // Accent: the most used colour with real hue (button fills first), else the text colour (a monochrome site).
        $accent = null;
        $pool   = [];
        foreach ( (array) ( $scan['button_bg'] ?? [] ) as $c => $n ) {
            $pool[ (string) $c ] = ( $pool[ (string) $c ] ?? 0 ) + 3 * (int) $n;
        }
        foreach ( (array) ( $scan['accents'] ?? [] ) as $c => $n ) {
            $pool[ (string) $c ] = ( $pool[ (string) $c ] ?? 0 ) + (int) $n;
        }
        uksort( $pool, static fn ( string $a, string $b ): int => $pool[ $b ] <=> $pool[ $a ] ?: strcmp( $a, $b ) );
        foreach ( array_keys( $pool ) as $c ) {
            if ( SiteDnaScan::chromatic( $c ) ) {
                $accent = $c;
                break;
            }
        }
        if ( null === $accent ) {
            $accent                = $text;
            $report['adjusted'][]  = 'accent: the site has no accent colour of its own, so the text colour is used as the accent';
        } else {
            $report['from_site'][] = 'accent';
        }

        // The accent must carry a button label, and read on the page: nudge it by the smallest step that does.
        $accentText = self::bestLabel( $accent, [ '#ffffff', '#111111', $bg, $text ] );
        $steps      = 0;
        while ( ( DesignLanguages::contrast( $accentText, $accent ) < 4.5 || DesignLanguages::contrast( $accent, $bg ) < 3.0 ) && $steps < 20 ) {
            // Move away from the page background (darker on a light page, lighter on a dark one) until the label reads.
            $accent     = self::mix( $accent, $dark ? '#ffffff' : '#000000', 0.06 );
            $accentText = self::bestLabel( $accent, [ '#ffffff', '#111111', $bg, $text ] );
            ++$steps;
        }
        if ( $steps > 0 ) {
            $report['adjusted'][] = 'accent: nudged ' . $steps . ' step' . ( 1 === $steps ? '' : 's' ) . ' so button labels and the accent read on the page';
        }

        $muted = self::share( $text, $bg, [ $bg, $surface ], 4.5, 0.62 );
        $border = self::share( $text, $bg, [ $bg ], 1.15, 0.14 );
        $inverse = $dark ? $text : ( DesignLanguages::contrast( '#ffffff', $text ) >= 4.5 ? '#ffffff' : $bg );
        $overlay = self::overlay( $dark ? $bg : $text, $inverse );

        $base = DesignLanguages::get( $dark ? self::DARK_BASE : self::LIGHT_BASE );
        if ( null === $base ) {
            return $fail( 'The languages that ship with the plugin could not be read.' );
        }

        // Fonts: the site's own, only where the plugin can prove the family has the weights the language uses.
        $fonts = (array) $base['fonts'];
        foreach ( [ 'display' => [ 'display', 'eyebrow' ], 'body' => [ 'body' ] ] as $role => $targets ) {
            foreach ( array_keys( (array) ( $scan['fonts'][ $role ] ?? [] ) ) as $family ) {
                $family = (string) $family;
                $try    = $fonts;
                foreach ( $targets as $t ) {
                    $try[ $t ] = $family;
                }
                $candidate = [ 'fonts' => $try ] + $base;
                if ( isset( self::weights()[ $family ] ) && [] === DesignLanguages::typeProblems( $candidate, self::weights() ) ) {
                    $fonts                 = $try;
                    $report['from_site'][] = 'font:' . $role;
                    break;
                }
            }
            if ( ! in_array( 'font:' . $role, $report['from_site'], true ) && [] !== (array) ( $scan['fonts'][ $role ] ?? [] ) ) {
                $report['kept'][] = 'font:' . $role . ': the site\'s ' . $role . ' font is not one the plugin can prove has the weights this look uses, so ' . (string) $base['fonts'][ 'display' === $role ? 'display' : 'body' ] . ' stays';
            }
        }

        // Shape: the site's own button radius picks the closest of the shipped looks for buttons and cards.
        $radius = self::median( (array) ( $scan['radius'] ?? [] ) ) ?? self::DEFAULT_RADIUS;
        if ( [] !== (array) ( $scan['radius'] ?? [] ) ) {
            $report['from_site'][] = 'radius';
        }
        $kit = self::kitFor( $radius );

        // Space: the site's own section padding, in whole pixels per breakpoint.
        $space = (array) $base['section_space'];
        $pad   = self::median( (array) ( $scan['padding'] ?? [] ) );
        if ( null !== $pad ) {
            $desktop = max( 56, min( 200, intdiv( $pad + 4, 8 ) * 8 ) );
            $phone   = max( 28, min( 120, intdiv( (int) round( $desktop * 0.47 ) + 4, 8 ) * 8 ) );
            $tablet  = max( $phone, min( $desktop, intdiv( (int) round( $desktop * 0.67 ) + 4, 8 ) * 8 ) );
            $space   = [ 'desktop' => $desktop, 'tablet' => $tablet, 'phone' => $phone ];
            $report['from_site'][] = 'spacing';
        }

        $language = [
            'id'              => self::ID,
            'title'           => 'Your site',
            'summary'         => 'The look of this site itself: its own colours, fonts where the plugin can prove them, button corners and section spacing. Colours are adjusted only where they would not be readable.',
            'colors'          => [
                'bg' => $bg, 'surface' => $surface, 'text' => $text, 'muted' => $muted, 'accent' => $accent, 'accent_text' => $accentText,
                'border' => $border, 'inverse' => $inverse, 'overlay' => $overlay,
            ],
            'fonts'           => $fonts,
            'type'            => $base['type'],
            'radius'          => sprintf( '%dpx on cards and buttons, like this site\'s own buttons.', $radius ),
            'section_padding' => sprintf( '%dpx top and bottom on desktop, %dpx on tablet, %dpx on phone. When in doubt, add space, not content.', $space['desktop'], $space['tablet'], $space['phone'] ),
            'section_space'   => $space,
            'shadow'          => 'None on most elements. Separate blocks with a 1px border in the border colour.',
            'motion'          => 'subtle',
            'kit'             => $kit,
            'rhythm'          => 'Alternate the page background and the surface colour section by section. Keep one solid accent-coloured band for the closing call to action.',
            'favors'          => $base['favors'],
            'avoids'          => $base['avoids'],
            'hero'            => 'A clear headline, two short lines of copy and one primary button, with one picture beside or behind them.',
            'cta'             => 'A full-width band in the accent colour with one short headline, one sentence and a single button in the surface colour.',
        ];

        $problems = self::proof( $language );
        if ( [] !== $problems ) {
            return [ 'ok' => false, 'language' => null, 'report' => $report, 'problems' => $problems ];
        }
        $report['dark']  = $dark;
        $report['kit']   = $kit;
        $report['radius'] = $radius;

        return [ 'ok' => true, 'language' => $language, 'report' => $report, 'problems' => [] ];
    }

    /**
     * Everything a language must satisfy before it is served: the palette invariants every shipped language meets, a valid
     * record, and every library recipe resolved under it with no text a visitor cannot read. Empty list = fine.
     *
     * @param array<string,mixed> $language
     * @return list<string>
     */
    public static function proof( array $language ): array
    {
        $known = self::googleNames();
        $p     = DesignLanguages::valid( $language, $known, self::weights() );
        if ( [] !== $p ) {
            return array_map( static fn ( string $x ): string => 'record: ' . $x, $p );
        }
        $c = (array) $language['colors'];
        $need = [
            [ 'text', 'bg', 4.5 ], [ 'text', 'surface', 4.5 ], [ 'accent_text', 'accent', 4.5 ], [ 'muted', 'bg', 4.5 ], [ 'muted', 'surface', 4.5 ],
        ];
        foreach ( $need as [ $a, $b, $min ] ) {
            $r = DesignLanguages::contrast( (string) $c[ $a ], (string) $c[ $b ] );
            if ( $r < $min ) {
                $p[] = sprintf( 'palette: %s on %s is %.2f:1, below %.1f:1', $a, $b, $r, $min );
            }
        }
        $scrim = self::scrim( (string) $c['overlay'] );
        foreach ( [ '#ffffff', '#000000' ] as $photo ) {
            $r = DesignLanguages::contrast( (string) $c['inverse'], self::over( $scrim, $photo ) );
            if ( $r < 4.5 ) {
                $p[] = sprintf( 'palette: inverse text over the photo overlay over %s is %.2f:1, below 4.5:1', $photo, $r );
            }
        }
        if ( [] !== $p ) {
            return $p;
        }
        $kit = StyleKits::get( (string) $language['kit'] );
        if ( null === $kit ) {
            return [ 'record: the style kit does not exist' ];
        }
        $bad = [];
        foreach ( SectionRecipes::names() as $name ) {
            $raw = SectionRecipes::rawMarkup( $name );
            if ( null === $raw ) {
                continue;
            }
            $markup = SectionRecipes::resolveMarkup( $raw, $language, $kit );
            if ( null === $markup ) {
                $bad[] = 'recipe ' . $name . ' could not be resolved under this look';
                continue;
            }
            foreach ( ContrastCheck::check( $markup )['problems'] as $f ) {
                $bad[] = sprintf( 'recipe %s: %s %s on %s is %.2f:1', $name, (string) $f['element'], (string) $f['text_color'], (string) $f['background'], (float) $f['ratio'] );
            }
            if ( count( $bad ) >= 10 ) {
                break;
            }
        }

        return $bad;
    }

    /** @return array<string,array<string,mixed>> Divi's own font table for the families the languages use (data/font-weights.json) */
    public static function weights(): array
    {
        if ( null === self::$weights ) {
            $raw        = is_readable( self::WEIGHTS ) ? file_get_contents( self::WEIGHTS ) : false;
            $data       = false === $raw ? null : json_decode( $raw, true );
            self::$weights = is_array( $data ) && is_array( $data['families'] ?? null ) ? $data['families'] : [];
        }

        return self::$weights;
    }

    /** @return list<string> the Google font names Divi offers (data/google-fonts-names.txt) */
    private static function googleNames(): array
    {
        $raw = is_readable( self::NAMES ) ? file_get_contents( self::NAMES ) : false;

        return false === $raw ? [] : array_values( array_filter( array_map( 'trim', explode( "\n", $raw ) ), static fn ( string $l ): bool => '' !== $l ) );
    }

    /** The default kit of a shipped language whose corners are nearest the site's, preferring the quieter one on a tie. */
    private static function kitFor( int $radius ): string
    {
        $best  = null;
        $score = PHP_INT_MAX;
        foreach ( DesignLanguages::ids() as $id ) {
            if ( self::ID === $id ) {
                continue;
            }
            $kit = StyleKits::get( (string) ( DesignLanguages::get( $id )['kit'] ?? '' ) );
            if ( null === $kit ) {
                continue;
            }
            $r      = (int) ( $kit['radius']['control'] ?? 0 );
            $border = (int) ( $kit['border']['width'] ?? 0 );
            $shadow = 'none' === ( $kit['shadow']['rest'] ?? 'none' ) ? 0 : 2;
            $s      = abs( $r - $radius ) + 2 * $border + $shadow;
            if ( $s < $score || ( $s === $score && strcmp( (string) $kit['id'], (string) $best ) < 0 ) ) {
                $best  = (string) $kit['id'];
                $score = $s;
            }
        }

        return $best ?? 'quiet-solid';
    }

    /** @param array<int|string,int> $tally the most used value (ties: the smaller), as a median of the counted values */
    private static function median( array $tally ): ?int
    {
        if ( [] === $tally ) {
            return null;
        }
        $values = [];
        foreach ( $tally as $v => $n ) {
            for ( $i = 0; $i < min( (int) $n, 200 ); $i++ ) {
                $values[] = (int) $v;
            }
        }
        sort( $values );

        return $values[ intdiv( count( $values ) - 1, 2 ) ];
    }

    /** The label colour with the best contrast on $on. @param list<string> $options */
    private static function bestLabel( string $on, array $options ): string
    {
        $best  = $options[0];
        $score = -1.0;
        foreach ( $options as $o ) {
            $r = DesignLanguages::contrast( $o, $on );
            if ( $r > $score ) {
                $best  = $o;
                $score = $r;
            }
        }

        return $best;
    }

    /**
     * $towards mixed into $from in the smallest share (starting at $start, growing by 4 points) that reads at $min on every one of
     * $against; 100% $towards when none does.
     *
     * @param list<string> $against
     */
    private static function share( string $towards, string $from, array $against, float $min, float $start ): string
    {
        for ( $t = $start; $t < 1.0001; $t += 0.04 ) {
            $c  = self::mix( $from, $towards, min( 1.0, $t ) );
            $ok = true;
            foreach ( $against as $bg ) {
                if ( DesignLanguages::contrast( $c, $bg ) < $min ) {
                    $ok = false;
                    break;
                }
            }
            if ( $ok ) {
                return $c;
            }
        }

        return $towards;
    }

    /** rgba(r,g,b,a) scrim of the darkest of $base and near-black, dark enough for $inverse text over white and over black. */
    private static function overlay( string $base, string $inverse ): string
    {
        foreach ( [ $base, '#14110e', '#000000' ] as $try ) {
            foreach ( [ 0.72, 0.8 ] as $a ) {
                $rgb  = ContrastCheck::parse( $try ) ?? [ 0, 0, 0 ];
                $css  = sprintf( 'rgba(%d,%d,%d,%s)', $rgb[0], $rgb[1], $rgb[2], rtrim( rtrim( sprintf( '%.2F', $a ), '0' ), '.' ) );
                $ok   = true;
                foreach ( [ '#ffffff', '#000000' ] as $photo ) {
                    $ok = $ok && DesignLanguages::contrast( $inverse, self::over( self::scrim( $css ), $photo ) ) >= 4.5;
                }
                if ( $ok ) {
                    return $css;
                }
            }
        }

        return 'rgba(0,0,0,0.8)';
    }

    /** @return array{0:int,1:int,2:int,3:float} */
    private static function scrim( string $css ): array
    {
        if ( 1 === preg_match( '/^rgba\((\d+),(\d+),(\d+),([0-9.]+)\)$/', $css, $m ) ) {
            return [ (int) $m[1], (int) $m[2], (int) $m[3], (float) $m[4] ];
        }

        return [ 0, 0, 0, 1.0 ];
    }

    /** The colour of a scrim laid over a photo of one colour. @param array{0:int,1:int,2:int,3:float} $s */
    private static function over( array $s, string $photo ): string
    {
        $p = ContrastCheck::parse( $photo ) ?? [ 0, 0, 0 ];

        return sprintf( '#%02x%02x%02x', (int) round( $s[3] * $s[0] + ( 1 - $s[3] ) * $p[0] ), (int) round( $s[3] * $s[1] + ( 1 - $s[3] ) * $p[1] ), (int) round( $s[3] * $s[2] + ( 1 - $s[3] ) * $p[2] ) );
    }

    /** $a with $t of $b mixed in (0 = $a, 1 = $b), as #rrggbb. */
    private static function mix( string $a, string $b, float $t ): string
    {
        $x = ContrastCheck::parse( $a ) ?? [ 0, 0, 0 ];
        $y = ContrastCheck::parse( $b ) ?? [ 0, 0, 0 ];

        return sprintf( '#%02x%02x%02x', (int) round( $x[0] + ( $y[0] - $x[0] ) * $t ), (int) round( $x[1] + ( $y[1] - $x[1] ) * $t ), (int) round( $x[2] + ( $y[2] - $x[2] ) * $t ) );
    }

    /** Relative luminance of a #rrggbb colour. */
    private static function lum( string $hex ): float
    {
        $rgb = ContrastCheck::parse( $hex ) ?? [ 0, 0, 0 ];
        $lin = static function ( int $c ): float {
            $v = $c / 255;

            return $v <= 0.03928 ? $v / 12.92 : ( ( $v + 0.055 ) / 1.055 ) ** 2.4;
        };

        return 0.2126 * $lin( $rgb[0] ) + 0.7152 * $lin( $rgb[1] ) + 0.0722 * $lin( $rgb[2] );
    }
}
