<?php

declare(strict_types=1);

/**
 * Generátor syntetického VFR souboru pro zátěžový test (bez připojení k ČÚZK).
 *
 * Vytvoří území velikosti okresu Jičín (~45 × 35 km) rozdělené na katastrální
 * území a parcely: ve "vesnicích" malé parcely (desítky metrů), mimo ně velké
 * pole a lesy. Hrany jsou zhuštěné body s malým šumem, aby počet vrcholů
 * odpovídal reálným datům (~15–25 na parcelu).
 *
 *   php tests/generate-synthetic.php [počet_parcel_cílově=250000] > data/synthetic.xml
 */

mt_srand(42);
$target = (int) ($argv[1] ?? 250000);

// Rozsah okresu Jičín v S-JTSK (EPSG:5514)
$minX = -695000.0;
$maxX = -650000.0;
$minY = -1035000.0;
$maxY = -1000000.0;
$kuSize = 3500.0;

// Středy obcí – kolem nich se parcely zahušťují
$villages = [];
for ($i = 0; $i < 110; $i++) {
    $villages[] = [$minX + mt_rand() / mt_getrandmax() * ($maxX - $minX), $minY + mt_rand() / mt_getrandmax() * ($maxY - $minY), 300 + mt_rand(0, 900)];
}
$villages[] = [-671975.0, -1013076.0, 2500]; // Jičín

$area = ($maxX - $minX) * ($maxY - $minY);
// minimální velikost listu kvadrantového stromu nastavená tak, aby vyšel cílový počet parcel
$scale = sqrt($area / $target) / 140;

echo '<?xml version="1.0" encoding="UTF-8"?>', "\n";
echo '<vf:VymennyFormat xmlns:gml="http://www.opengis.net/gml/3.2" xmlns:com="urn:cz:isvs:ruian:schemas:CommonTypy:v1" xmlns:kui="urn:cz:isvs:ruian:schemas:KatUzIntTypy:v1" xmlns:obi="urn:cz:isvs:ruian:schemas:ObecIntTypy:v1" xmlns:pai="urn:cz:isvs:ruian:schemas:ParcelaIntTypy:v1" xmlns:vf="urn:cz:isvs:ruian:schemas:VymennyFormatTypy:v1"><vf:Data>';
echo '<vf:Obce><vf:Obec gml:id="OB.1"><obi:Kod>1</obi:Kod><obi:Nazev>Syntetická obec</obi:Nazev></vf:Obec></vf:Obce><vf:KatastralniUzemi>';

$kuCodes = [];
$k = 0;
for ($x = $minX; $x < $maxX; $x += $kuSize) {
    for ($y = $minY; $y < $maxY; $y += $kuSize) {
        $kod = 900000 + (++$k);
        $kuCodes[] = [$kod, $x, $y];
        $ring = posList(densify([[$x, $y], [$x + $kuSize, $y], [$x + $kuSize, $y + $kuSize], [$x, $y + $kuSize], [$x, $y]], 25, 3.0));
        echo "<vf:KatastralniUzemi gml:id=\"KU.$kod\"><kui:Kod>$kod</kui:Kod><kui:Nazev>Katastr $k</kui:Nazev><kui:Obec><obi:Kod>1</obi:Kod></kui:Obec>",
            '<kui:Geometrie><kui:DefinicniBod><gml:Point gml:id="DKU.', $kod, '"><gml:pos>', $x + $kuSize / 2, ' ', $y + $kuSize / 2, '</gml:pos></gml:Point></kui:DefinicniBod>',
            '<kui:OriginalniHranice><gml:MultiSurface gml:id="HKU.', $kod, '"><gml:surfaceMember><gml:Polygon gml:id="HKU.', $kod, '.1"><gml:exterior><gml:LinearRing><gml:posList>', $ring,
            '</gml:posList></gml:LinearRing></gml:exterior></gml:Polygon></gml:surfaceMember></gml:MultiSurface></kui:OriginalniHranice></kui:Geometrie></vf:KatastralniUzemi>';
    }
}
echo '</vf:KatastralniUzemi><vf:Parcely>';

$id = 1000000000;
$count = 0;
foreach ($kuCodes as [$kod, $x, $y]) {
    $stack = [[$x, $y, $kuSize, $kuSize]];
    while ($stack) {
        [$px, $py, $w, $h] = array_pop($stack);
        $cx = $px + $w / 2;
        $cy = $py + $h / 2;
        $minSize = 600 * $scale; // pole
        foreach ($villages as [$vx, $vy, $vr]) {
            $d = hypot($cx - $vx, $cy - $vy);
            if ($d < $vr) {
                $minSize = min($minSize, 25 * $scale + $d / $vr * 120 * $scale); // zahrady a domy
            }
        }
        if (max($w, $h) > $minSize * (0.7 + mt_rand(0, 60) / 100)) {
            // dělení na pruhy (typické pro pole) nebo na čtvrtiny
            if ($w > $h * 1.5 || ($w >= $h && mt_rand(0, 1))) {
                $f = 0.3 + mt_rand(0, 40) / 100;
                $stack[] = [$px, $py, $w * $f, $h];
                $stack[] = [$px + $w * $f, $py, $w * (1 - $f), $h];
            } else {
                $f = 0.3 + mt_rand(0, 40) / 100;
                $stack[] = [$px, $py, $w, $h * $f];
                $stack[] = [$px, $py + $h * $f, $w, $h * (1 - $f)];
            }
            continue;
        }
        $id++;
        $count++;
        $druh = $w * $h > 20000 ? [2, 2, 2, 7, 10, 10][mt_rand(0, 5)] : [5, 13, 13, 14, 7][mt_rand(0, 4)];
        $ring = posList(densify([[$px, $py], [$px + $w, $py], [$px + $w, $py + $h], [$px, $py + $h], [$px, $py]], max(5.0, max($w, $h) / 6), 0.2));
        echo "<vf:Parcela gml:id=\"PA.$id\"><pai:Id>$id</pai:Id><pai:KmenoveCislo>", $count % 4000 + 1, '</pai:KmenoveCislo>',
            $count % 3 ? '<pai:PododdeleniCisla>' . ($count % 40 + 1) . '</pai:PododdeleniCisla>' : '',
            '<pai:VymeraParcely>', (int) round($w * $h), '</pai:VymeraParcely><pai:DruhCislovaniKod>', $druh === 13 ? 1 : 2,
            "</pai:DruhCislovaniKod><pai:DruhPozemkuKod>$druh</pai:DruhPozemkuKod><pai:KatastralniUzemi><kui:Kod>$kod</kui:Kod></pai:KatastralniUzemi>",
            '<pai:PlatiOd>2024-01-01T00:00:00</pai:PlatiOd><pai:Geometrie><pai:DefinicniBod><gml:Point gml:id="DPA.', $id, '"><gml:pos>', round($cx, 2), ' ', round($cy, 2),
            '</gml:pos></gml:Point></pai:DefinicniBod><pai:OriginalniHranice><gml:Polygon gml:id="HPA.', $id, '"><gml:exterior><gml:LinearRing><gml:posList>', $ring,
            '</gml:posList></gml:LinearRing></gml:exterior></gml:Polygon></pai:OriginalniHranice></pai:Geometrie></vf:Parcela>';
    }
}
echo '</vf:Parcely></vf:Data></vf:VymennyFormat>', "\n";
fwrite(STDERR, "Vygenerováno $count parcel v " . count($kuCodes) . " KÚ\n");

/** Zhustí hrany bodem každých $step metrů s náhodným posunem ±$jitter (rohy zůstávají). */
function densify(array $ring, float $step, float $jitter): array
{
    $out = [];
    for ($i = 0; $i < count($ring) - 1; $i++) {
        [$ax, $ay] = $ring[$i];
        [$bx, $by] = $ring[$i + 1];
        $n = max(1, (int) floor(hypot($bx - $ax, $by - $ay) / $step));
        $n = min($n, 8);
        for ($j = 0; $j < $n; $j++) {
            $t = $j / $n;
            $out[] = $j === 0 ? [$ax, $ay] : [$ax + ($bx - $ax) * $t + (mt_rand(-100, 100) / 100) * $jitter, $ay + ($by - $ay) * $t + (mt_rand(-100, 100) / 100) * $jitter];
        }
    }
    $out[] = $ring[0];
    return $out;
}

function posList(array $ring): string
{
    return implode(' ', array_map(static fn ($p) => sprintf('%.2f %.2f', $p[0], $p[1]), $ring));
}
