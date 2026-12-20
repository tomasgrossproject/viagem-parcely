<?php

declare(strict_types=1);

namespace Viagem\Geo;

/**
 * Převod souřadnic S-JTSK (EPSG:5514, Křovákovo zobrazení) na WGS84 (EPSG:4326).
 *
 * Data z ČÚZK jsou v S-JTSK, webové mapy pracují ve WGS84 / Web Mercatoru.
 * Postup:
 *   1. inverzní Křovákovo zobrazení -> zeměpisné souřadnice na Besselově elipsoidu
 *   2. převod na pravoúhlé (kartézské) souřadnice X, Y, Z
 *   3. 7prvková Helmertova transformace mezi datumy S-JTSK a WGS84
 *   4. zpět na zeměpisné souřadnice na elipsoidu WGS84
 *
 * Přesnost je ~1 m, což pro zobrazení v mapě bohatě stačí (pro geodetické
 * účely by se použila zpřesněná transformace s tabulkou oprav, EPSG:5239 apod.).
 * Převod probíhá jednou při importu, ne při každém požadavku.
 */
final class Krovak
{
    // Parametry Křovákova zobrazení (Besselův elipsoid, kužel, Gaussova koule)
    private const E = 0.081696831215303;
    private const N = 0.97992470462083;
    private const RHO0_K = 12310230.12797036;
    private const SIN_UQ = 0.863499969506341;
    private const COS_UQ = 0.504348889819882;
    private const SIN_VQ = 0.420215144586493;
    private const COS_VQ = 0.907424504992097;
    private const ALPHA = 1.000597498371542;
    private const K = 1.003419163966575;

    // Besselův elipsoid
    private const BESSEL_A = 6377397.15508;
    private const BESSEL_F = 1 / 299.152812853;

    // WGS84
    private const WGS_A = 6378137.0;
    private const WGS_F = 1 / 298.257223563;

    // Helmertova transformace S-JTSK -> WGS84 (posuny v m, rotace v obloukových vteřinách, měřítko v ppm)
    private const DX = 570.69;
    private const DY = 85.69;
    private const DZ = 462.84;
    private const RX = 4.99821;
    private const RY = 1.58676;
    private const RZ = 5.2611;
    private const SCALE_PPM = 3.543;

    /** Průměrná nadmořská výška – její vliv na polohu je zanedbatelný. */
    private const HEIGHT = 300.0;

    /**
     * @param float $x souřadnice x v EPSG:5514 (záporná, např. -670735.49)
     * @param float $y souřadnice y v EPSG:5514 (záporná, např. -1012253.02)
     * @return array{0: float, 1: float} [lon, lat] ve stupních
     */
    public static function toWgs84(float $x, float $y): array
    {
        // EPSG:5514 má osy otočené a záporné; klasické Křovákovo Y (na západ) a X (na jih):
        $jY = -$x;
        $jX = -$y;

        // 1) inverzní Křovák -> Bessel (B, L)
        $rho = sqrt($jX * $jX + $jY * $jY);
        $epsilon = 2 * atan($jY / ($rho + $jX));
        $d = $epsilon / self::N;
        $s = 2 * atan(exp(1 / self::N * log(self::RHO0_K / $rho))) - M_PI_2;
        $sinS = sin($s);
        $cosS = cos($s);
        $sinU = self::SIN_UQ * $sinS - self::COS_UQ * $cosS * cos($d);
        $cosU = sqrt(1 - $sinU * $sinU);
        $sinDV = sin($d) * $cosS / $cosU;
        $cosDV = sqrt(1 - $sinDV * $sinDV);
        $sinV = self::SIN_VQ * $cosDV - self::COS_VQ * $sinDV;
        $cosV = self::COS_VQ * $cosDV + self::SIN_VQ * $sinDV;
        $lon = 2 * atan($sinV / (1 + $cosV)) / self::ALPHA;

        $t = exp(2 / self::ALPHA * log((1 + $sinU) / $cosU / self::K));
        $pom = ($t - 1) / ($t + 1);
        $iterations = 0;
        do {
            $sinB = $pom;
            $pom = $t * exp(self::E * log((1 + self::E * $sinB) / (1 - self::E * $sinB)));
            $pom = ($pom - 1) / ($pom + 1);
        } while (abs($pom - $sinB) > 1e-15 && ++$iterations < 50);
        $lat = atan($pom / sqrt(1 - $pom * $pom));

        // 2) Bessel (B, L, H) -> kartézské souřadnice
        $e2 = 1 - (1 - self::BESSEL_F) ** 2;
        $sinLat = sin($lat);
        $nRadius = self::BESSEL_A / sqrt(1 - $e2 * $sinLat * $sinLat);
        $cx = ($nRadius + self::HEIGHT) * cos($lat) * cos($lon);
        $cy = ($nRadius + self::HEIGHT) * cos($lat) * sin($lon);
        $cz = ((1 - $e2) * $nRadius + self::HEIGHT) * $sinLat;

        // 3) Helmertova transformace (malé úhly, tzv. coordinate frame rotation)
        $sec = M_PI / 180 / 3600;
        $wx = -self::RX * $sec;
        $wy = -self::RY * $sec;
        $wz = -self::RZ * $sec;
        $m = 1 + self::SCALE_PPM * 1e-6;
        $xn = self::DX + $m * ($cx + $wz * $cy - $wy * $cz);
        $yn = self::DY + $m * (-$wz * $cx + $cy + $wx * $cz);
        $zn = self::DZ + $m * ($wy * $cx - $wx * $cy + $cz);

        // 4) kartézské -> WGS84 (B, L), Bowringova metoda
        $a = self::WGS_A;
        $aB = 1 / (1 - self::WGS_F);
        $e2 = 1 - (1 - self::WGS_F) ** 2;
        $p = sqrt($xn * $xn + $yn * $yn);
        $theta = atan($zn * $aB / $p);
        $st = sin($theta);
        $ct = cos($theta);
        $tanLat = ($zn + $e2 * $aB * $a * $st ** 3) / ($p - $e2 * $a * $ct ** 3);
        $latWgs = atan($tanLat);
        $lonWgs = 2 * atan($yn / ($p + $xn));

        return [rad2deg($lonWgs), rad2deg($latWgs)];
    }
}
