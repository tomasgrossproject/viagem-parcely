<?php

declare(strict_types=1);

namespace Viagem\Tiles;

/**
 * Převod WGS84 (lon/lat) na souřadnice uvnitř dlaždice z/x/y ve Web Mercatoru (EPSG:3857).
 *
 * Svět na zoomu z = 2^z × 2^z dlaždic; každá dlaždice má vlastní souřadnice
 * 0..extent (osa y míří dolů). Stejné schéma používá OSM, Google, Mapy.cz.
 */
final class TileProjection
{
    private float $scale;
    private float $offsetX;
    private float $offsetY;

    public function __construct(
        private readonly int $z,
        private readonly int $x,
        private readonly int $y,
        private readonly int $extent,
    ) {
        $this->scale = (2 ** $z) * $extent;
        $this->offsetX = $x * $extent;
        $this->offsetY = $y * $extent;
    }

    /** @return array{0: float, 1: float} */
    public function project(float $lon, float $lat): array
    {
        $px = ($lon + 180) / 360 * $this->scale - $this->offsetX;
        $py = (1 - asinh(tan(deg2rad($lat))) / M_PI) / 2 * $this->scale - $this->offsetY;
        return [$px, $py];
    }

    public function isInside(float $px, float $py): bool
    {
        return $px >= 0 && $px < $this->extent && $py >= 0 && $py < $this->extent;
    }

    /**
     * Obdélník dlaždice ve WGS84, rozšířený o přesah (podíl šířky dlaždice).
     *
     * @return array{0: float, 1: float, 2: float, 3: float} [minLon, minLat, maxLon, maxLat]
     */
    public function lonLatBounds(float $bufferRatio = 0.0): array
    {
        $n = 2 ** $this->z;
        $x0 = $this->x - $bufferRatio;
        $x1 = $this->x + 1 + $bufferRatio;
        $y0 = $this->y - $bufferRatio;
        $y1 = $this->y + 1 + $bufferRatio;
        return [
            $x0 / $n * 360 - 180,
            self::tileYToLat($y1, $n),
            $x1 / $n * 360 - 180,
            self::tileYToLat($y0, $n),
        ];
    }

    private static function tileYToLat(float $ty, int $n): float
    {
        return rad2deg(atan(sinh(M_PI * (1 - 2 * $ty / $n))));
    }
}
