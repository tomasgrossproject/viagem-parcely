<?php

declare(strict_types=1);

namespace Viagem\Tiles;

use PDO;
use Viagem\Codelists;
use Viagem\Geo\RingOps;
use Viagem\Geo\Wkb;

/**
 * Sestavení jedné vektorové dlaždice z databáze.
 *
 * Klíčová myšlenka výkonu: prohlížeč nikdy nedostane "všechny parcely okresu".
 * Mapa je rozdělená na dlaždice (standardní schéma z/x/y jako OSM/Google) a každá
 * dlaždice obsahuje jen to, co je v ní vidět, v přesnosti odpovídající zoomu:
 *   - R-Tree index najde parcely v dlaždici bez procházení celé tabulky
 *   - na malých zoomech se vynechají parcely menší než ~pixel (stejně by nebyly vidět)
 *   - souřadnice se zaokrouhlí na mřížku dlaždice (4096×4096) a zjednoduší
 *   - polygony se oříznou na hranu dlaždice (+ malý přesah proti švům)
 * Vykreslení pak dělá GPU v prohlížeči (MapLibre GL / WebGL).
 *
 * Vrstvy v dlaždici:
 *   ku               – hranice katastrálních území (polygon)
 *   ku_popisky       – bod pro popisek KÚ
 *   parcely          – parcely (polygon): ID prvku = ID parcely, vlastnost druh
 *   parcely_popisky  – definiční bod parcely pro popisek parcelního čísla
 */
final class TileBuilder
{
    private int $extent;
    private int $buffer;

    public function __construct(private readonly PDO $pdo, private readonly array $config)
    {
        $this->extent = $config['extent'];
        $this->buffer = $config['buffer'];
    }

    public function build(int $z, int $x, int $y): string
    {
        if ($z < $this->config['min_zoom'] || $z > $this->config['max_zoom']) {
            return '';
        }
        $encoder = new MvtEncoder($this->extent);

        $projection = new TileProjection($z, $x, $y, $this->extent);
        $bbox = $projection->lonLatBounds($this->buffer / $this->extent);

        $this->addCadastralAreas($encoder, $projection, $bbox, $z);
        if ($z >= $this->config['parcel_min_zoom']) {
            $this->addParcels($encoder, $projection, $bbox, $z);
        }
        return $encoder->encode();
    }

    private function addCadastralAreas(MvtEncoder $enc, TileProjection $proj, array $bbox, int $z): void
    {
        $stmt = $this->pdo->prepare(
            'SELECT kod, nazev, label_lon, label_lat, geom FROM katastralni_uzemi
             WHERE max_lon >= ? AND min_lon <= ? AND max_lat >= ? AND min_lat <= ?'
        );
        $stmt->execute([$bbox[0], $bbox[2], $bbox[1], $bbox[3]]);
        foreach ($stmt as $row) {
            if ($row['geom'] === null) {
                continue;
            }
            $rings = $this->toTileRings(Wkb::decode($row['geom']), $proj, $z < 12 ? 2.0 : 1.0);
            if ($rings !== []) {
                $enc->addPolygon('ku', $rings, ['kod' => (int) $row['kod'], 'nazev' => $row['nazev']], (int) $row['kod']);
            }
            if ($row['label_lon'] !== null) {
                [$px, $py] = $proj->project((float) $row['label_lon'], (float) $row['label_lat']);
                if ($proj->isInside($px, $py)) {
                    $enc->addPoint('ku_popisky', (int) round($px), (int) round($py), ['nazev' => $row['nazev']]);
                }
            }
        }
    }

    private function addParcels(MvtEncoder $enc, TileProjection $proj, array $bbox, int $z): void
    {
        $sql = 'SELECT p.id, p.kmenove_cislo, p.pododdeleni, p.druh_cislovani, p.druh_pozemku,
                       p.label_lon, p.label_lat, p.geom
                FROM parcely_rtree r JOIN parcely p ON p.id = r.id
                WHERE r.max_lon >= :minLon AND r.min_lon <= :maxLon
                  AND r.max_lat >= :minLat AND r.min_lat <= :maxLat';
        $params = ['minLon' => $bbox[0], 'maxLon' => $bbox[2], 'minLat' => $bbox[1], 'maxLat' => $bbox[3]];

        $minSize = $this->config['parcel_min_size'][$z] ?? 0;
        if ($minSize > 0) {
            // Velikost v jednotkách dlaždice převedená na stupně. Zeměpisná šířka je v Mercatoru
            // "natažená" 1/cos(lat), proto je práh pro výšku menší.
            $unitDeg = 360 / (2 ** $z) / $this->extent;
            $cosLat = cos(deg2rad(($bbox[1] + $bbox[3]) / 2));
            // CAST: PDO předává čísla jako text a výraz (max - min) by se s textem porovnal špatně
            $sql .= ' AND ((r.max_lon - r.min_lon) >= CAST(:sx AS REAL) OR (r.max_lat - r.min_lat) >= CAST(:sy AS REAL))
                      ORDER BY (r.max_lon - r.min_lon) * (r.max_lat - r.min_lat) DESC
                      LIMIT ' . (int) $this->config['parcel_max_features'];
            $params += [
                'sx' => $minSize * $unitDeg,
                'sy' => $minSize * $unitDeg * $cosLat,
            ];
        }

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $withLabels = $z >= $this->config['label_min_zoom'];
        // tolerance zjednodušení v jednotkách dlaždice (4096 = šířka dlaždice, tj. ~8 jednotek na pixel)
        $tolerance = match (true) {
            $z >= $this->config['max_zoom'] => 0.5,
            $z >= 14 => 1.0,
            default => 2.0,
        };

        foreach ($stmt as $row) {
            $rings = $this->toTileRings(Wkb::decode($row['geom']), $proj, $tolerance);
            if ($rings === []) {
                continue;
            }
            $id = (int) $row['id'];
            // U polygonu jen to, co potřebuje vykreslení (barva podle druhu). ID je v ID prvku,
            // parcelní číslo je jen ve vrstvě popisků – každý bajt navíc se násobí tisíci parcel.
            $enc->addPolygon('parcely', $rings, [
                'druh' => $row['druh_pozemku'] === null ? null : (int) $row['druh_pozemku'],
            ], $id);

            if ($withLabels && $row['label_lon'] !== null) {
                [$px, $py] = $proj->project((float) $row['label_lon'], (float) $row['label_lat']);
                if ($proj->isInside($px, $py)) {
                    $cislo = Codelists::parcelNumber($row['kmenove_cislo'], $row['pododdeleni'], $row['druh_cislovani']);
                    $enc->addPoint('parcely_popisky', (int) round($px), (int) round($py), ['cislo' => $cislo], $id);
                }
            }
        }
    }

    /**
     * WGS84 multipolygon -> prstence v celočíselných souřadnicích dlaždice,
     * zjednodušené, oříznuté a se správnou orientací pro MVT
     * (vnější prstenec kladná plocha, otvory záporná).
     *
     * @return list<list<array{0:int,1:int}>>
     */
    private function toTileRings(array $multiPolygon, TileProjection $proj, float $tolerance): array
    {
        $min = -$this->buffer;
        $max = $this->extent + $this->buffer;
        $out = [];
        foreach ($multiPolygon as $polygon) {
            foreach ($polygon as $ringIndex => $ring) {
                $points = [];
                $last = null;
                foreach ($ring as [$lon, $lat]) {
                    [$px, $py] = $proj->project($lon, $lat);
                    $p = [(int) round($px), (int) round($py)];
                    if ($p !== $last) { // po zaokrouhlení splývající body vynecháme
                        $points[] = $p;
                        $last = $p;
                    }
                }
                if (count($points) < 4) {
                    if ($ringIndex === 0) {
                        break; // vnější obrys se po zaokrouhlení scvrkl do bodu -> celý polygon pryč
                    }
                    continue;
                }
                $points = RingOps::simplify($points, $tolerance);
                $points = RingOps::clip($points, $min, $min, $max, $max);
                if (count($points) < 4) {
                    if ($ringIndex === 0) {
                        break;
                    }
                    continue;
                }
                $points = array_map(static fn ($p) => [(int) round($p[0]), (int) round($p[1])], $points);
                $area = RingOps::signedArea($points);
                $isExterior = $ringIndex === 0;
                if ($area == 0.0) {
                    if ($isExterior) {
                        break; // bez vnějšího obrysu by otvory zůstaly "viset" – neplatná geometrie
                    }
                    continue;
                }
                if (($isExterior && $area < 0) || (!$isExterior && $area > 0)) {
                    $points = array_reverse($points);
                }
                $out[] = $points;
            }
        }
        return $out;
    }
}
