<?php

declare(strict_types=1);

/**
 * Předgenerování dlaždic do cache (volitelné).
 *
 * Bez něj se dlaždice generují při prvním zobrazení (desítky až stovky ms na dlaždici).
 * Po předgenerování se všechny přehledové zoomy servírují jako statické soubory.
 *
 *   php bin/warm-tiles.php             zoomy 7–14 (vteřiny až minuty)
 *   php bin/warm-tiles.php --max=16    všechny zoomy včetně nejpodrobnějších
 *   php bin/warm-tiles.php --statistika  jen změří a vypíše velikosti/časy, cache nezapisuje
 */

use Viagem\Database;
use Viagem\Tiles\TileBuilder;
use Viagem\Tiles\TileCache;

$config = require __DIR__ . '/../src/bootstrap.php';
$options = getopt('', ['min:', 'max:', 'statistika']);
$minZoom = (int) ($options['min'] ?? $config['tiles']['min_zoom']);
$maxZoom = min((int) ($options['max'] ?? 14), $config['tiles']['max_zoom']);
$dryRun = isset($options['statistika']);

$pdo = Database::connect($config['db_path']);
$builder = new TileBuilder($pdo, $config['tiles']);
$cache = new TileCache($config['tile_cache_dir']);

[$minLon, $minLat, $maxLon, $maxLat] = $pdo->query(
    'SELECT MIN(min_lon), MIN(min_lat), MAX(max_lon), MAX(max_lat) FROM katastralni_uzemi'
)->fetch(PDO::FETCH_NUM);

printf("%-5s %7s %12s %12s %10s %10s\n", 'zoom', 'dlaždic', 'celkem', 'největší', 'průměr ms', 'max ms');
for ($z = $minZoom; $z <= $maxZoom; $z++) {
    [$x0, $y0] = tileOf($minLon, $maxLat, $z);
    [$x1, $y1] = tileOf($maxLon, $minLat, $z);
    $count = $bytes = $largest = 0;
    $totalMs = $maxMs = 0.0;
    for ($x = $x0; $x <= $x1; $x++) {
        for ($y = $y0; $y <= $y1; $y++) {
            $t = microtime(true);
            $data = $builder->build($z, $x, $y);
            $ms = (microtime(true) - $t) * 1000;
            if (!$dryRun) {
                $cache->put($z, $x, $y, $data);
            }
            $count++;
            $bytes += strlen($data);
            $largest = max($largest, strlen($data));
            $totalMs += $ms;
            $maxMs = max($maxMs, $ms);
        }
    }
    printf("%-5d %7d %10.1f kB %10.1f kB %10.1f %10.1f\n", $z, $count, $bytes / 1024, $largest / 1024, $totalMs / $count, $maxMs);
}

function tileOf(float $lon, float $lat, int $z): array
{
    $n = 2 ** $z;
    $x = (int) floor(($lon + 180) / 360 * $n);
    $y = (int) floor((1 - asinh(tan(deg2rad($lat))) / M_PI) / 2 * $n);
    return [$x, $y];
}
