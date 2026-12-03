<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Bepaalt de bento-indeling van een fotoraster.
 *
 * Het raster heeft 12 kolommen. Elk blok is een rechthoek van 12 kolommen breed die volledig gevuld wordt
 * met tegels van verschillende grootte, dus er ontstaan nooit gaten. Blokken wisselen elkaar af en
 * worden zo gekozen dat grote tegels liever bij liggende foto's komen en hoge tegels bij staande foto's.
 * Een tegel is [kolom, rij, breedte, hoogte], met kolom en rij vanaf 1 binnen het blok.
 */
final class Bento
{
    private const BLOCKS = [
        'feature-left' => ['rows' => 4, 'tiles' => [[1, 1, 7, 4], [8, 1, 5, 2], [8, 3, 3, 2], [11, 3, 2, 2]]],
        'tall-pair' => ['rows' => 4, 'tiles' => [[1, 1, 4, 4], [5, 1, 4, 2], [5, 3, 4, 2], [9, 1, 4, 4]]],
        'rows' => ['rows' => 4, 'tiles' => [[1, 1, 5, 2], [6, 1, 7, 2], [1, 3, 3, 2], [4, 3, 4, 2], [8, 3, 5, 2]]],
        'feature-right' => ['rows' => 4, 'tiles' => [[6, 1, 7, 4], [1, 1, 5, 2], [1, 3, 2, 2], [3, 3, 3, 2]]],
        // Afsluiting voor de laatste 1, 2 of 3 foto's.
        'solo' => ['rows' => 4, 'tiles' => [[1, 1, 12, 4]]],
        'duo' => ['rows' => 4, 'tiles' => [[1, 1, 6, 4], [7, 1, 6, 4]]],
        'trio' => ['rows' => 3, 'tiles' => [[1, 1, 4, 3], [5, 1, 4, 3], [9, 1, 4, 3]]],
    ];

    private const CYCLE = ['feature-left', 'tall-pair', 'rows', 'feature-right'];
    private const TAILS = [1 => 'solo', 2 => 'duo', 3 => 'trio'];

    /**
     * @param list<string> $orientations per foto 'landscape', 'portrait', 'square' of '' (onbekend)
     * @return list<array{c: int, r: int, w: int, h: int, shape: string, feature: bool, mobileWide: bool}>
     */
    public static function layout(array $orientations): array
    {
        $orientations = array_values($orientations);
        $count = count($orientations);
        $cycleLength = count(self::CYCLE);
        $index = 0;
        $row = 1;
        $cyclePos = 0;
        $last = '';
        $tiles = [];

        while ($index < $count) {
            $remaining = $count - $index;

            if ($remaining <= 3) {
                $name = self::TAILS[$remaining];
            } else {
                $name = self::CYCLE[$cyclePos % $cycleLength];
                $bestScore = INF;
                $bestPos = $cyclePos % $cycleLength;
                for ($offset = 0; $offset < $cycleLength; $offset++) {
                    $pos = ($cyclePos + $offset) % $cycleLength;
                    $candidate = self::CYCLE[$pos];
                    $size = count(self::BLOCKS[$candidate]['tiles']);
                    if ($size > $remaining) {
                        continue;
                    }
                    $score = self::score($candidate, $orientations, $index);
                    $left = $remaining - $size;
                    if ($left === 1 || $left === 2) {
                        $score += 0.75; // liever geen losse laatste foto's
                    }
                    if ($candidate === $last) {
                        $score += 0.5; // niet twee keer hetzelfde blok achter elkaar
                    }
                    if ($score < $bestScore) {
                        $bestScore = $score;
                        $name = $candidate;
                        $bestPos = $pos;
                    }
                }
                $cyclePos = ($bestPos + 1) % $cycleLength;
            }

            $block = self::BLOCKS[$name];
            foreach ($block['tiles'] as [$c, $r, $w, $h]) {
                $tiles[] = [
                    'c' => $c,
                    'r' => $row + $r - 1,
                    'w' => $w,
                    'h' => $h,
                    'shape' => self::shape($w, $h),
                    'feature' => $w * $h >= 24,
                    'mobileWide' => false,
                ];
            }
            $index += count($block['tiles']);
            $row += $block['rows'];
            $last = $name;
        }

        self::mobile($tiles);
        return $tiles;
    }

    /** Vorm van een tegel, ervan uitgaande dat een rij ongeveer 1,4 keer een kolom hoog is. */
    public static function shape(int $w, int $h): string
    {
        $aspect = ($w / $h) * 0.7;
        return $aspect > 1.15 ? 'landscape' : ($aspect < 0.85 ? 'portrait' : 'square');
    }

    /** @param list<string> $orientations */
    private static function score(string $name, array $orientations, int $start): float
    {
        $score = 0.0;
        foreach (self::BLOCKS[$name]['tiles'] as $t => [$c, $r, $w, $h]) {
            $score += self::mismatch($orientations[$start + $t] ?? '', self::shape($w, $h));
        }
        return $score;
    }

    private static function mismatch(string $photo, string $shape): float
    {
        if ($photo === '' || $photo === $shape) {
            return 0.0;
        }
        if ($photo === 'square' || $shape === 'square') {
            return 0.5;
        }
        return 1.0;
    }

    /**
     * Op smalle schermen staat het raster in twee kolommen. Grote tegels nemen de volle breedte,
     * een alleenstaande kleine tegel ook, zodat er geen gaten vallen.
     *
     * @param list<array<string, mixed>> $tiles
     */
    private static function mobile(array &$tiles): void
    {
        $pending = null;
        foreach ($tiles as $i => $tile) {
            if ($tile['feature']) {
                if ($pending !== null) {
                    $tiles[$pending]['mobileWide'] = true;
                    $pending = null;
                }
                continue;
            }
            $pending = $pending === null ? $i : null;
        }
        if ($pending !== null) {
            $tiles[$pending]['mobileWide'] = true;
        }
    }
}
