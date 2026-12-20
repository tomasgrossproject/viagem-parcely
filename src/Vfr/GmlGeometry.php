<?php

declare(strict_types=1);

namespace Viagem\Vfr;

use DOMElement;

/**
 * Čtení plošné geometrie GML 3.2 z výměnného formátu RÚIAN.
 *
 * V datech se vyskytují tyto tvary (ověřeno na reálném souboru obce Jičín):
 *   - gml:Polygon s gml:LinearRing / gml:posList (naprostá většina parcel)
 *   - gml:Polygon s gml:Ring složeným z gml:curveMember:
 *       gml:LineString, nebo gml:Curve/gml:segments s gml:ArcString či gml:Circle
 *     (oblouky – zaoblené hranice parcel podél silnic, kruhové "díry" po studních apod.)
 *   - gml:MultiSurface/gml:surfaceMember/gml:Polygon (katastrální území, budovy)
 *
 * Oblouky se při čtení nahradí lomenou čarou (zhuštění bodů), protože
 * webové mapy ani formát MVT oblouky neumí.
 *
 * Výstup: list polygonů, polygon = list prstenců, prstenec = list [x, y] v S-JTSK.
 */
final class GmlGeometry
{
    public const NS = 'http://www.opengis.net/gml/3.2';

    /** Maximální odchylka tětivy od oblouku při zhušťování (v metrech). */
    private const ARC_TOLERANCE = 0.05;

    /** @return list<list<list<array{0: float, 1: float}>>> */
    public static function parseSurfaces(DOMElement $container): array
    {
        $polygons = [];
        foreach (self::findPolygons($container) as $polygonEl) {
            $rings = [];
            foreach (self::childElements($polygonEl) as $boundary) {
                if ($boundary->localName !== 'exterior' && $boundary->localName !== 'interior') {
                    continue;
                }
                $ring = self::parseRing($boundary);
                if (count($ring) >= 4) {
                    $rings[] = $ring;
                }
            }
            if ($rings !== []) {
                $polygons[] = $rings;
            }
        }
        return $polygons;
    }

    /** Vrátí první gml:pos (definiční bod) uvnitř elementu. */
    public static function parsePoint(DOMElement $container): ?array
    {
        $pos = $container->getElementsByTagNameNS(self::NS, 'pos')->item(0);
        if ($pos === null) {
            return null;
        }
        $v = self::numbers($pos->textContent);
        return count($v) >= 2 ? [$v[0], $v[1]] : null;
    }

    /** @return list<DOMElement> */
    private static function findPolygons(DOMElement $container): array
    {
        if ($container->namespaceURI === self::NS
            && ($container->localName === 'Polygon' || $container->localName === 'PolygonPatch')) {
            return [$container];
        }
        $found = [];
        foreach (['Polygon', 'PolygonPatch'] as $name) {
            foreach ($container->getElementsByTagNameNS(self::NS, $name) as $el) {
                $found[] = $el;
            }
        }
        return $found;
    }

    /** @return list<array{0: float, 1: float}> */
    private static function parseRing(DOMElement $boundary): array
    {
        $ringEl = self::firstChildElement($boundary);
        if ($ringEl === null) {
            return [];
        }
        if ($ringEl->localName === 'LinearRing') {
            return self::closeRing(self::readPositions($ringEl));
        }
        // gml:Ring = posloupnost křivek (curveMember), které na sebe navazují
        $points = [];
        foreach ($ringEl->getElementsByTagNameNS(self::NS, 'curveMember') as $member) {
            $curve = self::firstChildElement($member);
            if ($curve === null) {
                continue;
            }
            if ($curve->localName === 'Curve') {
                foreach ($curve->getElementsByTagNameNS(self::NS, 'segments') as $segments) {
                    foreach (self::childElements($segments) as $segment) {
                        self::append($points, self::segmentPoints($segment));
                    }
                }
            } else {
                // LineString, LineStringSegment
                self::append($points, self::readPositions($curve));
            }
        }
        return self::closeRing($points);
    }

    /** @return list<array{0: float, 1: float}> */
    private static function segmentPoints(DOMElement $segment): array
    {
        $pts = self::readPositions($segment);
        switch ($segment->localName) {
            case 'Arc':
            case 'ArcString':
                // posList obsahuje body 0-1-2(-3-4...), každá trojice určuje jeden oblouk
                $out = [$pts[0]];
                for ($i = 0; $i + 2 < count($pts); $i += 2) {
                    $arc = self::densifyArc($pts[$i], $pts[$i + 1], $pts[$i + 2], false);
                    array_shift($arc);
                    array_push($out, ...$arc);
                }
                return $out;
            case 'Circle':
                return count($pts) >= 3 ? self::densifyArc($pts[0], $pts[1], $pts[2], true) : $pts;
            default:
                return $pts;
        }
    }

    /**
     * Nahradí kruhový oblouk určený třemi body (začátek, bod na oblouku, konec)
     * lomenou čarou. U plné kružnice (gml:Circle) se obejde celých 360°.
     *
     * @return list<array{0: float, 1: float}>
     */
    private static function densifyArc(array $p0, array $p1, array $p2, bool $fullCircle): array
    {
        [$ax, $ay] = $p0;
        [$bx, $by] = $p1;
        [$cx, $cy] = $p2;
        $d = 2 * ($ax * ($by - $cy) + $bx * ($cy - $ay) + $cx * ($ay - $by));
        if (abs($d) < 1e-9) {
            return [$p0, $p1, $p2]; // body leží na přímce
        }
        // střed kružnice opsané trojúhelníku
        $a2 = $ax * $ax + $ay * $ay;
        $b2 = $bx * $bx + $by * $by;
        $c2 = $cx * $cx + $cy * $cy;
        $ux = ($a2 * ($by - $cy) + $b2 * ($cy - $ay) + $c2 * ($ay - $by)) / $d;
        $uy = ($a2 * ($cx - $bx) + $b2 * ($ax - $cx) + $c2 * ($bx - $ax)) / $d;
        $r = hypot($ax - $ux, $ay - $uy);

        $start = atan2($ay - $uy, $ax - $ux);
        $end = atan2($cy - $uy, $cx - $ux);
        // směr oběhu podle orientace trojice bodů (kladný = proti směru hodinových ručiček)
        $ccw = (($bx - $ax) * ($cy - $by) - ($by - $ay) * ($cx - $bx)) > 0;
        if ($fullCircle) {
            $sweep = $ccw ? 2 * M_PI : -2 * M_PI;
        } else {
            $sweep = $end - $start;
            if ($ccw && $sweep <= 0) {
                $sweep += 2 * M_PI;
            } elseif (!$ccw && $sweep >= 0) {
                $sweep -= 2 * M_PI;
            }
        }

        // krok tak, aby se tětiva od oblouku odchýlila nejvýš o ARC_TOLERANCE
        $maxStep = $r > self::ARC_TOLERANCE ? 2 * acos(1 - self::ARC_TOLERANCE / $r) : M_PI / 4;
        $steps = max(2, (int) ceil(abs($sweep) / max($maxStep, 1e-3)));
        $steps = min($steps, 128);

        $out = [$p0];
        for ($i = 1; $i < $steps; $i++) {
            $angle = $start + $sweep * $i / $steps;
            $out[] = [$ux + $r * cos($angle), $uy + $r * sin($angle)];
        }
        $out[] = $fullCircle ? $p0 : $p2;
        return $out;
    }

    /** @return list<array{0: float, 1: float}> */
    private static function readPositions(DOMElement $el): array
    {
        $posList = $el->getElementsByTagNameNS(self::NS, 'posList')->item(0);
        $values = [];
        if ($posList !== null) {
            $values = self::numbers($posList->textContent);
        } else {
            foreach ($el->getElementsByTagNameNS(self::NS, 'pos') as $pos) {
                array_push($values, ...self::numbers($pos->textContent));
            }
        }
        $points = [];
        for ($i = 0, $n = count($values) - 1; $i < $n; $i += 2) {
            $points[] = [$values[$i], $values[$i + 1]];
        }
        return $points;
    }

    /** @return list<float> */
    private static function numbers(string $text): array
    {
        $parts = preg_split('/\s+/', trim($text), -1, PREG_SPLIT_NO_EMPTY);
        return array_map('floatval', $parts ?: []);
    }

    /** Připojí body křivky; navazující bod (shodný s posledním) vynechá. */
    private static function append(array &$points, array $more): void
    {
        foreach ($more as $p) {
            $last = end($points);
            if ($last === false || $last[0] !== $p[0] || $last[1] !== $p[1]) {
                $points[] = $p;
            }
        }
    }

    private static function closeRing(array $points): array
    {
        if ($points === []) {
            return [];
        }
        $first = $points[0];
        $last = $points[count($points) - 1];
        if ($first[0] !== $last[0] || $first[1] !== $last[1]) {
            $points[] = $first;
        }
        return $points;
    }

    private static function firstChildElement(DOMElement $el): ?DOMElement
    {
        foreach ($el->childNodes as $child) {
            if ($child instanceof DOMElement) {
                return $child;
            }
        }
        return null;
    }

    /** @return list<DOMElement> */
    private static function childElements(DOMElement $el): array
    {
        $out = [];
        foreach ($el->childNodes as $child) {
            if ($child instanceof DOMElement) {
                $out[] = $child;
            }
        }
        return $out;
    }
}
