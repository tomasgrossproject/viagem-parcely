<?php

declare(strict_types=1);

namespace Viagem\Geo;

/**
 * Kódování geometrie do formátu WKB (Well-Known Binary), little-endian.
 *
 * Proč WKB: je to standard (umí ho PostGIS, GDAL, SpatiaLite...), je kompaktní
 * (8 bajtů na souřadnici) a dekódování přes unpack() je v PHP rychlé.
 * Kdyby projekt později přešel na PostGIS, data jdou přenést bez konverze.
 *
 * Interně: Polygon = list prstenců, prstenec = list bodů [lon, lat].
 * MultiPolygon = list polygonů.
 */
final class Wkb
{
    private const POLYGON = 3;
    private const MULTIPOLYGON = 6;

    /** @param list<list<list<array{0: float, 1: float}>>> $polygons */
    public static function encodeMultiPolygon(array $polygons): string
    {
        if (count($polygons) === 1) {
            return self::encodePolygon($polygons[0]);
        }
        $out = pack('CV', 1, self::MULTIPOLYGON) . pack('V', count($polygons));
        foreach ($polygons as $polygon) {
            $out .= self::encodePolygon($polygon);
        }
        return $out;
    }

    /** @param list<list<array{0: float, 1: float}>> $rings */
    public static function encodePolygon(array $rings): string
    {
        $out = pack('CVV', 1, self::POLYGON, count($rings));
        foreach ($rings as $ring) {
            $flat = [];
            foreach ($ring as [$x, $y]) {
                $flat[] = $x;
                $flat[] = $y;
            }
            $out .= pack('V', count($ring)) . pack('e*', ...$flat);
        }
        return $out;
    }

    /**
     * Vždy vrací MultiPolygon (i pro jednoduchý Polygon), aby s tím zbytek kódu
     * pracoval jednotně.
     *
     * @return list<list<list<array{0: float, 1: float}>>>
     */
    public static function decode(string $wkb): array
    {
        $offset = 0;
        $type = self::readHeader($wkb, $offset);
        if ($type === self::POLYGON) {
            return [self::readPolygonBody($wkb, $offset)];
        }
        if ($type !== self::MULTIPOLYGON) {
            throw new \InvalidArgumentException("Nepodporovaný WKB typ $type");
        }
        $count = unpack('V', $wkb, $offset)[1];
        $offset += 4;
        $polygons = [];
        for ($i = 0; $i < $count; $i++) {
            self::readHeader($wkb, $offset);
            $polygons[] = self::readPolygonBody($wkb, $offset);
        }
        return $polygons;
    }

    private static function readHeader(string $wkb, int &$offset): int
    {
        $h = unpack('Corder/Vtype', $wkb, $offset);
        if ($h['order'] !== 1) {
            throw new \InvalidArgumentException('Podporován je jen little-endian WKB');
        }
        $offset += 5;
        return $h['type'];
    }

    /** @return list<list<array{0: float, 1: float}>> */
    private static function readPolygonBody(string $wkb, int &$offset): array
    {
        $ringCount = unpack('V', $wkb, $offset)[1];
        $offset += 4;
        $rings = [];
        for ($r = 0; $r < $ringCount; $r++) {
            $n = unpack('V', $wkb, $offset)[1];
            $offset += 4;
            // unpack vrací pole s klíči 1..2n: x1, y1, x2, y2, ...
            $values = unpack('e' . (2 * $n), $wkb, $offset);
            $offset += 16 * $n;
            $ring = [];
            for ($i = 1; $i <= 2 * $n; $i += 2) {
                $ring[] = [$values[$i], $values[$i + 1]];
            }
            $rings[] = $ring;
        }
        return $rings;
    }
}
