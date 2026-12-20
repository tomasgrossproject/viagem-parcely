<?php

declare(strict_types=1);

/**
 * Import parcel z výměnného formátu RÚIAN (ČÚZK) do SQLite.
 *
 * Použití:
 *   php bin/import.php                    celý okres Jičín (111 obcí, stáhne ~100 MB)
 *   php bin/import.php --obce=572659      jen obec Jičín (5 katastrálních území = povinné minimum)
 *   php bin/import.php --obce=572659,573701,573043
 *   php bin/import.php --soubor=data.xml  import z lokálního souboru (XML nebo .xml.zip), lze opakovat
 *   php bin/import.php --znovu-stahnout   ignoruje dříve stažené soubory
 */

use Viagem\Import\Importer;
use Viagem\Import\VfrDownloader;
use Viagem\Tiles\TileCache;

if (PHP_SAPI !== 'cli') {
    exit("Spouštěj z příkazové řádky.\n");
}

$config = require __DIR__ . '/../src/bootstrap.php';
ini_set('memory_limit', '1G');

$options = getopt('', ['obce:', 'soubor:', 'znovu-stahnout', 'help']);
if (isset($options['help'])) {
    echo <<<TXT
        php bin/import.php                    celý okres Jičín (111 obcí)
        php bin/import.php --obce=572659      jen obec Jičín (5 katastrálních území)
        php bin/import.php --soubor=x.xml     import z lokálního souboru (XML nebo .xml.zip)
        php bin/import.php --znovu-stahnout   stáhnout data znovu, i když už jsou v data/vfr

        TXT;
    exit(0);
}

$log = static fn (string $msg) => fwrite(STDOUT, '[' . date('H:i:s') . "] $msg\n");

set_exception_handler(static function (Throwable $e): void {
    fwrite(STDERR, "\nChyba: {$e->getMessage()}\n");
    fwrite(STDERR, "Už stažené soubory zůstaly v data/vfr, opakovaný import pokračuje od chybějících.\n");
    exit(1);
});

// Co importovat: buď lokální soubory, nebo seznam obcí ke stažení
$sources = [];
if (isset($options['soubor'])) {
    foreach ((array) $options['soubor'] as $file) {
        $sources[] = ['label' => basename($file), 'path' => $file];
    }
} else {
    $obce = $config['obce'];
    if (isset($options['obce'])) {
        $kody = array_map('intval', explode(',', (string) $options['obce']));
        $obce = array_intersect_key($obce, array_flip($kody)) + array_fill_keys($kody, '?');
    }
    $downloader = new VfrDownloader($config['vfr_base_url'], $config['download_dir']);
    $i = 0;
    foreach ($obce as $kod => $nazev) {
        $i++;
        $log(sprintf('Data obce %d/%d: %s (%d)', $i, count($obce), $nazev, $kod));
        $sources[] = [
            'label' => "$nazev ($kod)",
            'path' => $downloader->fetch((int) $kod, isset($options['znovu-stahnout'])),
        ];
    }
}

$started = microtime(true);
$importer = new Importer($config['db_path']);
foreach ($sources as $source) {
    $uri = xmlUri($source['path']);
    $t = microtime(true);
    $stats = $importer->importFile($uri);
    $log(sprintf(
        'Načteno %s: %d parcel, %d KÚ, %d budov (%.1f s)',
        $source['label'],
        $stats['parcela'] ?? 0,
        $stats['ku'] ?? 0,
        $stats['stavebni_objekt'] ?? 0,
        microtime(true) - $t,
    ));
}

$total = $importer->finish(['zdroje' => count($sources)]);
(new TileCache($config['tile_cache_dir']))->clear();

$log(sprintf(
    'Hotovo za %.0f s (paměť max. %d MB): %d parcel, %d katastrálních území, %d budov, %d adres. Databáze: %s',
    microtime(true) - $started,
    memory_get_peak_usage(true) / 1048576,
    $total['parcela'] ?? 0,
    $total['ku'] ?? 0,
    $total['stavebni_objekt'] ?? 0,
    $total['adresni_misto'] ?? 0,
    $config['db_path'],
));
$log('Dlaždice se budou generovat při prvním zobrazení. Pro rychlý start: php bin/warm-tiles.php');

/**
 * XML ze ZIPu čteme přímo přes stream wrapper zip:// – bez rozbalování na disk.
 * Když chybí rozšíření zip, rozbalíme systémovým příkazem unzip.
 */
function xmlUri(string $path): string
{
    if (!str_ends_with($path, '.zip')) {
        return $path;
    }
    $inner = basename($path, '.zip');
    if (extension_loaded('zip')) {
        return 'zip://' . realpath($path) . '#' . $inner;
    }
    $target = dirname($path) . '/' . $inner;
    if (!is_file($target)) {
        exec('unzip -o ' . escapeshellarg($path) . ' -d ' . escapeshellarg(dirname($path)), $out, $code);
        if ($code !== 0) {
            throw new RuntimeException("Nelze rozbalit $path (chybí rozšíření zip i příkaz unzip)");
        }
    }
    return $target;
}
