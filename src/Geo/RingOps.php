<?php

declare(strict_types=1);

namespace Viagem\Geo;

/**
 * Operace nad prstenci polygonů v rovinných souřadnicích (souřadnice dlaždice).
 * Prstenec = list bodů [x, y], uzavřený (první bod == poslední).
 */
final class RingOps
{
    /** Plocha se znaménkem (shoelace). V souřadnicích s osou y dolů je kladná pro směr hodinových ručiček. */
    public static function signedArea(array $ring): float
    {
        $sum = 0.0;
        for ($i = 0, $n = count($ring) - 1; $i < $n; $i++) {
            $sum += $ring[$i][0] * $ring[$i + 1][1] - $ring[$i + 1][0] * $ring[$i][1];
        }
        return $sum / 2;
    }

    /**
     * Douglas–Peuckerovo zjednodušení: vynechá body, které od spojnice sousedů
     * odstupují méně než $tolerance. Na malých zoomech tím výrazně zmenšíme dlaždice,
     * aniž by to bylo na obrazovce vidět.
     */
    public static function simplify(array $ring, float $tolerance): array
    {
        $n = count($ring);
        if ($n <= 4 || $tolerance <= 0) {
            return $ring;
        }
        $keep = array_fill(0, $n, false);
        $keep[0] = $keep[$n - 1] = true;
        $sqTol = $tolerance * $tolerance;

        // iterativně (zásobník) místo rekurze – u dlouhých hranic KÚ by rekurze byla hluboká
        $stack = [[0, $n - 1]];
        while ($stack) {
            [$first, $last] = array_pop($stack);
            $maxDist = 0.0;
            $index = -1;
            [$ax, $ay] = $ring[$first];
            [$bx, $by] = $ring[$last];
            $dx = $bx - $ax;
            $dy = $by - $ay;
            $len = $dx * $dx + $dy * $dy;
            for ($i = $first + 1; $i < $last; $i++) {
                [$px, $py] = $ring[$i];
                if ($len == 0.0) {
                    $d = ($px - $ax) ** 2 + ($py - $ay) ** 2;
                } else {
                    $t = max(0.0, min(1.0, (($px - $ax) * $dx + ($py - $ay) * $dy) / $len));
                    $d = ($px - $ax - $t * $dx) ** 2 + ($py - $ay - $t * $dy) ** 2;
                }
                if ($d > $maxDist) {
                    $maxDist = $d;
                    $index = $i;
                }
            }
            if ($maxDist > $sqTol) {
                $keep[$index] = true;
                $stack[] = [$first, $index];
                $stack[] = [$index, $last];
            }
        }

        $out = [];
        foreach ($ring as $i => $p) {
            if ($keep[$i]) {
                $out[] = $p;
            }
        }
        return $out;
    }

    /**
     * Ořez polygonu obdélníkem (Sutherland–Hodgman). Pro konvexní ořezové okno
     * (obdélník dlaždice) dává správný výsledek i pro nekonvexní polygony;
     * případné "nulové" hrany po okraji nevadí, leží mimo viditelnou část.
     */
    public static function clip(array $ring, float $minX, float $minY, float $maxX, float $maxY): array
    {
        // rychlá cesta: prstenec celý uvnitř
        $inside = true;
        foreach ($ring as [$x, $y]) {
            if ($x < $minX || $x > $maxX || $y < $minY || $y > $maxY) {
                $inside = false;
                break;
            }
        }
        if ($inside) {
            return $ring;
        }

        $points = $ring;
        array_pop($points); // pracujeme s otevřeným prstencem
        foreach ([[0, $minX, true], [0, $maxX, false], [1, $minY, true], [1, $maxY, false]] as [$axis, $edge, $isMin]) {
            $n = count($points);
            if ($n === 0) {
                return [];
            }
            $out = [];
            $prev = $points[$n - 1];
            $prevIn = $isMin ? $prev[$axis] >= $edge : $prev[$axis] <= $edge;
            foreach ($points as $cur) {
                $curIn = $isMin ? $cur[$axis] >= $edge : $cur[$axis] <= $edge;
                if ($curIn !== $prevIn) {
                    $out[] = self::intersect($prev, $cur, $axis, $edge);
                }
                if ($curIn) {
                    $out[] = $cur;
                }
                $prev = $cur;
                $prevIn = $curIn;
            }
            $points = $out;
        }
        if (count($points) < 3) {
            return [];
        }
        $points[] = $points[0];
        return $points;
    }

    private static function intersect(array $a, array $b, int $axis, float $edge): array
    {
        $other = 1 - $axis;
        $t = ($edge - $a[$axis]) / ($b[$axis] - $a[$axis]);
        $p = [];
        $p[$axis] = $edge;
        $p[$other] = $a[$other] + $t * ($b[$other] - $a[$other]);
        ksort($p);
        return $p;
    }
}
