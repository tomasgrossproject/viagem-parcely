<?php

declare(strict_types=1);

/**
 * Jednoduché testy bez závislostí (záměrně bez PHPUnit, aby projekt nepotřeboval Composer).
 *   php tests/run.php
 */

use Viagem\Codelists;
use Viagem\Database;
use Viagem\Geo\Krovak;
use Viagem\Geo\RingOps;
use Viagem\Geo\Wkb;
use Viagem\Import\Importer;
use Viagem\Repository\ParcelRepository;
use Viagem\Tiles\MvtEncoder;
use Viagem\Tiles\TileBuilder;
use Viagem\Vfr\VfrReader;

$config = require __DIR__ . '/../src/bootstrap.php';

$tests = [];
$test = static function (string $name, callable $fn) use (&$tests): void {
    $tests[$name] = $fn;
};
$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};
$near = static function (float $a, float $b, float $eps, string $what) use ($assert): void {
    $assert(abs($a - $b) <= $eps, sprintf('%s: očekáváno %.8f, je %.8f', $what, $b, $a));
};

$fixture = __DIR__ . '/fixtures/OB_test_UKSH.xml';

$test('Křovák -> WGS84 odpovídá knihovně PROJ (pyproj) na ~1e-5°', function () use ($near) {
    // referenční hodnoty: pyproj Transformer.from_crs(5514, 4326)
    [$lon, $lat] = Krovak::toWgs84(-671975.00, -1013076.00); // definiční bod obce Jičín
    $near($lon, 15.35162428, 1e-5, 'lon Jičín');
    $near($lat, 50.43722624, 1e-5, 'lat Jičín');
    [$lon, $lat] = Krovak::toWgs84(-743000.0, -1043000.0); // Praha
    $near($lon, 14.41859389, 1e-5, 'lon Praha');
    $near($lat, 50.08734661, 1e-5, 'lat Praha');
});

$test('WKB: zakódování a dekódování vrátí stejnou geometrii', function () use ($assert) {
    $poly = [[[15.1, 50.1], [15.2, 50.1], [15.2, 50.2], [15.1, 50.1]], [[15.12, 50.12], [15.13, 50.12], [15.13, 50.13], [15.12, 50.12]]];
    $assert(Wkb::decode(Wkb::encodePolygon($poly)) === [$poly], 'Polygon');
    $multi = [$poly, [[[16.0, 49.0], [16.1, 49.0], [16.1, 49.1], [16.0, 49.0]]]];
    $assert(Wkb::decode(Wkb::encodeMultiPolygon($multi)) === $multi, 'MultiPolygon');
});

$test('VFR parser: plocha geometrie reálných parcel odpovídá úřední výměře (vč. oblouku)', function () use ($fixture, $assert) {
    $checked = 0;
    foreach ((new VfrReader())->read($fixture) as [$type, $r]) {
        if ($type !== VfrReader::PARCELA || $r['id'] >= 99000000000) {
            continue; // 99… jsou upravené testovací parcely
        }
        $area = 0;
        foreach ($r['geometrie'][0] as $i => $ring) {
            $area += ($i === 0 ? 1 : -1) * abs(RingOps::signedArea($ring));
        }
        $assert(abs($area - $r['vymera']) < 1.5, "parcela {$r['id']}: plocha $area vs výměra {$r['vymera']}");
        $checked++;
    }
    $assert($checked === 3, "zkontrolováno $checked parcel");
});

$test('VFR parser: kruhový otvor (gml:Circle) se převede na mnohoúhelník', function () use ($fixture, $assert) {
    foreach ((new VfrReader())->read($fixture) as [$type, $r]) {
        if ($type === VfrReader::PARCELA && $r['id'] === 99000000001) {
            $rings = $r['geometrie'][0];
            $assert(count($rings) === 3, 'vnější obrys + 2 otvory');
            $circle = $rings[2];
            $assert(count($circle) > 10, 'kružnice zhuštěná na víc bodů');
            $assert($circle[0] === $circle[count($circle) - 1], 'uzavřený prstenec');
            return;
        }
    }
    throw new RuntimeException('parcela nenalezena');
});

$test('MVT: bod (25,17) se zakóduje jako [9, 50, 34] (příklad ze specifikace)', function () use ($assert) {
    $enc = new MvtEncoder();
    $enc->addPoint('test', 25, 17, []);
    $assert(str_contains($enc->encode(), "\x22\x03\x09\x32\x22"), 'packed geometrie 9,50,34');
});

$test('Ořez a zjednodušení prstence', function () use ($assert) {
    $square = [[-10, -10], [110, -10], [110, 110], [-10, 110], [-10, -10]];
    $clipped = RingOps::clip($square, 0, 0, 100, 100);
    $assert(abs(RingOps::signedArea($clipped)) == 10000.0, 'ořez na 100×100');
    $line = [[0, 0], [50, 0.1], [100, 0], [100, 100], [0, 100], [0, 0]];
    $assert(count(RingOps::simplify($line, 1.0)) === 5, 'bod odchýlený o 0,1 se vypustí');
});

$test('Parcelní číslo v katastrálním formátu', function () use ($assert) {
    $assert(Codelists::parcelNumber(1854, 42, 2) === '1854/42', 'pozemková s pododdělením');
    $assert(Codelists::parcelNumber(412, null, 1) === 'st. 412', 'stavební');
});

$test('Import + API: detail, vyhledávání a dlaždice nad testovacími daty', function () use ($fixture, $assert, $config) {
    $db = sys_get_temp_dir() . '/viagem-test-' . getmypid() . '.sqlite';
    $importer = new Importer($db);
    $importer->importFile($fixture);
    $importer->finish();
    $pdo = Database::connect($db);
    $repo = new ParcelRepository($pdo);

    $detail = $repo->detail(99000000002);
    $assert($detail['cislo'] === 'st. 412', 'číslo stavební parcely');
    $assert($detail['katastralni_uzemi']['nazev'] === 'Jičín', 'název KÚ');
    $assert($detail['stavby'][0]['cisla_domovni'] === '1', 'budova s č.p. 1');
    $assert($detail['stavby'][0]['adresy'] === ['Jičín 1, 506 01'], 'adresa: ' . json_encode($detail['stavby'][0]['adresy'], JSON_UNESCAPED_UNICODE));
    $assert($repo->detail(1) === null, 'neexistující parcela');

    $found = $repo->search('jicin 1854/42');
    $assert(count($found) === 1 && $found[0]['id'] === 97638798010, 'hledání "jicin 1854/42" (bez diakritiky)');
    $assert($repo->search('st. 412')[0]['id'] === 99000000002, 'hledání stavební parcely');
    $assert($repo->search('Morav')[0]['typ'] === 'ku', 'hledání KÚ podle začátku názvu');
    $assert($repo->search('Praha 1') === [], 'neexistující KÚ');

    // dlaždice z16 s parcelou st. 412 musí parcelu obsahovat
    [$lon, $lat] = $detail['definicni_bod'];
    $z = 16;
    $n = 2 ** $z;
    $x = (int) floor(($lon + 180) / 360 * $n);
    $y = (int) floor((1 - asinh(tan(deg2rad($lat))) / M_PI) / 2 * $n);
    $tile = (new TileBuilder($pdo, $config['tiles']))->build($z, $x, $y);
    $assert(str_contains($tile, 'parcely') && str_contains($tile, 'st. 412'), 'dlaždice obsahuje parcelu a popisek');
    unset($pdo);
    @unlink($db);
});

$failed = 0;
foreach ($tests as $name => $fn) {
    try {
        $fn();
        echo "  OK    $name\n";
    } catch (Throwable $e) {
        $failed++;
        echo "  CHYBA $name\n        {$e->getMessage()}\n";
    }
}
echo $failed === 0 ? "\nVšech " . count($tests) . " testů prošlo.\n" : "\n$failed z " . count($tests) . " testů selhalo.\n";
exit($failed === 0 ? 0 : 1);
