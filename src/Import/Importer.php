<?php

declare(strict_types=1);

namespace Viagem\Import;

use PDO;
use PDOStatement;
use Viagem\Database;
use Viagem\Geo\Krovak;
use Viagem\Geo\Wkb;
use Viagem\Vfr\VfrReader;

/**
 * Import souborů VFR do SQLite.
 *
 * Postup pro každý záznam:
 *   S-JTSK souřadnice -> WGS84 -> WKB, spočítat obdélník (bbox) pro R-Tree,
 *   uložit atributy. Vše po obcích v transakci (rychlost: SQLite bez transakce
 *   dělá fsync po každém INSERTu).
 *
 * Importuje se do nového souboru databáze, který se na konci atomicky
 * přejmenuje na místo starého. Běžící aplikace tak nikdy nevidí
 * napůl naimportovaná data.
 */
final class Importer
{
    private PDO $pdo;
    private VfrReader $reader;
    private string $tmpPath;

    /** @var array<string, PDOStatement> */
    private array $stmt = [];

    /** @var array<string, int> */
    private array $stats = [];

    public function __construct(private readonly string $targetPath)
    {
        $this->tmpPath = $targetPath . '.importing';
        @unlink($this->tmpPath);
        $this->pdo = Database::connect($this->tmpPath, readOnly: false);
        // Při importu nepotřebujeme ochranu proti výpadku proudu – soubor je dočasný.
        $this->pdo->exec('PRAGMA journal_mode = OFF');
        $this->pdo->exec('PRAGMA synchronous = OFF');
        Database::createSchema($this->pdo);
        $this->prepareStatements();
        $this->reader = new VfrReader();
    }

    /** Naimportuje jeden VFR soubor (cesta k XML nebo zip://…#….xml). */
    public function importFile(string $uri): array
    {
        $before = $this->stats;
        $this->pdo->beginTransaction();
        try {
            foreach ($this->reader->read($uri) as [$type, $record]) {
                $this->insert($type, $record);
                $this->stats[$type] = ($this->stats[$type] ?? 0) + 1;
            }
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
        $delta = [];
        foreach ($this->stats as $k => $v) {
            $delta[$k] = $v - ($before[$k] ?? 0);
        }
        return $delta;
    }

    /** Dokončí import: indexy, metadata, nahrazení původní databáze. */
    public function finish(array $meta = []): array
    {
        Database::createIndexes($this->pdo);
        $meta += ['importovano' => date('c')];
        $ins = $this->pdo->prepare('INSERT OR REPLACE INTO meta (klic, hodnota) VALUES (?, ?)');
        foreach ($meta as $k => $v) {
            $ins->execute([$k, (string) $v]);
        }
        $this->pdo->exec('ANALYZE');
        $this->stmt = [];
        unset($this->pdo);

        if (!rename($this->tmpPath, $this->targetPath)) {
            throw new \RuntimeException("Nelze přesunout databázi na {$this->targetPath}");
        }
        return $this->stats;
    }

    private function insert(string $type, array $r): void
    {
        switch ($type) {
            case VfrReader::OBEC:
                $this->stmt['obec']->execute([$r['kod'], $r['nazev']]);
                break;

            case VfrReader::CAST_OBCE:
                $this->stmt['cast_obce']->execute([$r['kod'], $r['nazev'], $r['obec_kod']]);
                break;

            case VfrReader::ULICE:
                $this->stmt['ulice']->execute([$r['kod'], $r['nazev']]);
                break;

            case VfrReader::KATASTRALNI_UZEMI:
                [$wkb, $bbox] = $this->transformGeometry($r['geometrie']);
                $label = $r['definicni_bod'] ? Krovak::toWgs84(...$r['definicni_bod']) : [null, null];
                $this->stmt['ku']->execute([
                    $r['kod'], $r['nazev'], $r['obec_kod'], $label[0], $label[1],
                    $bbox[0] ?? null, $bbox[1] ?? null, $bbox[2] ?? null, $bbox[3] ?? null, $wkb,
                ]);
                break;

            case VfrReader::PARCELA:
                [$wkb, $bbox] = $this->transformGeometry($r['geometrie']);
                $label = $r['definicni_bod'] ? Krovak::toWgs84(...$r['definicni_bod']) : [null, null];
                $this->stmt['parcela']->execute([
                    $r['id'], $r['ku_kod'], $r['kmenove_cislo'], $r['pododdeleni'], $r['druh_cislovani'],
                    $r['druh_pozemku'], $r['zpusob_vyuziti'], $r['vymera'], $r['plati_od'],
                    $r['ochrany'] ? json_encode($r['ochrany']) : null,
                    $r['bpej'] ? json_encode($r['bpej']) : null,
                    $label[0], $label[1], $wkb,
                ]);
                if ($bbox !== null) {
                    $this->stmt['rtree']->execute([$r['id'], $bbox[0], $bbox[2], $bbox[1], $bbox[3]]);
                }
                break;

            case VfrReader::STAVEBNI_OBJEKT:
                $this->stmt['so']->execute([
                    $r['kod'], $r['parcela_id'], $r['typ'], $r['cisla_domovni'], $r['cast_obce_kod'],
                    $r['zpusob_vyuziti'], $r['dokonceni'], $r['pocet_podlazi'], $r['pocet_bytu'],
                    $r['zastavena_plocha'],
                ]);
                break;

            case VfrReader::ADRESNI_MISTO:
                $this->stmt['am']->execute([
                    $r['kod'], $r['so_kod'], $r['ulice_kod'], $r['cislo_domovni'], $r['cislo_orientacni'],
                    $r['cislo_orientacni_pismeno'], $r['psc'],
                ]);
                break;
        }
    }

    /**
     * S-JTSK polygony -> WGS84, WKB a bbox [minLon, minLat, maxLon, maxLat].
     *
     * @return array{0: ?string, 1: ?array}
     */
    private function transformGeometry(array $polygons): array
    {
        if ($polygons === []) {
            return [null, null];
        }
        $minX = $minY = INF;
        $maxX = $maxY = -INF;
        foreach ($polygons as &$polygon) {
            foreach ($polygon as &$ring) {
                foreach ($ring as &$point) {
                    $point = Krovak::toWgs84($point[0], $point[1]);
                    $minX = min($minX, $point[0]);
                    $maxX = max($maxX, $point[0]);
                    $minY = min($minY, $point[1]);
                    $maxY = max($maxY, $point[1]);
                }
            }
        }
        unset($polygon, $ring, $point);
        return [Wkb::encodeMultiPolygon($polygons), [$minX, $minY, $maxX, $maxY]];
    }

    private function prepareStatements(): void
    {
        $p = $this->pdo;
        // INSERT OR REPLACE: některé záznamy (např. ulice) se mohou opakovat v souborech sousedních obcí
        $this->stmt = [
            'obec' => $p->prepare('INSERT OR REPLACE INTO obce (kod, nazev) VALUES (?, ?)'),
            'cast_obce' => $p->prepare('INSERT OR REPLACE INTO casti_obci (kod, nazev, obec_kod) VALUES (?, ?, ?)'),
            'ulice' => $p->prepare('INSERT OR REPLACE INTO ulice (kod, nazev) VALUES (?, ?)'),
            'ku' => $p->prepare('INSERT OR REPLACE INTO katastralni_uzemi
                (kod, nazev, obec_kod, label_lon, label_lat, min_lon, min_lat, max_lon, max_lat, geom)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'),
            'parcela' => $p->prepare('INSERT OR REPLACE INTO parcely
                (id, ku_kod, kmenove_cislo, pododdeleni, druh_cislovani, druh_pozemku, zpusob_vyuziti,
                 vymera, plati_od, ochrany, bpej, label_lon, label_lat, geom)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'),
            'rtree' => $p->prepare('INSERT OR REPLACE INTO parcely_rtree (id, min_lon, max_lon, min_lat, max_lat)
                VALUES (?, ?, ?, ?, ?)'),
            'so' => $p->prepare('INSERT OR REPLACE INTO stavebni_objekty
                (kod, parcela_id, typ, cisla_domovni, cast_obce_kod, zpusob_vyuziti, dokonceni,
                 pocet_podlazi, pocet_bytu, zastavena_plocha)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'),
            'am' => $p->prepare('INSERT OR REPLACE INTO adresni_mista
                (kod, so_kod, ulice_kod, cislo_domovni, cislo_orientacni, cislo_orientacni_pismeno, psc)
                VALUES (?, ?, ?, ?, ?, ?, ?)'),
        ];
    }
}
