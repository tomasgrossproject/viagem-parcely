<?php

declare(strict_types=1);

namespace Viagem\Repository;

use PDO;
use Viagem\Codelists;
use Viagem\Geo\Wkb;

/**
 * Čtení parcel a katastrálních území z databáze pro API.
 */
final class ParcelRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /** Kompletní informace o parcele pro panel v aplikaci. */
    public function detail(int $id): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT p.*, ku.nazev AS ku_nazev, o.nazev AS obec_nazev, o.kod AS obec_kod
             FROM parcely p
             LEFT JOIN katastralni_uzemi ku ON ku.kod = p.ku_kod
             LEFT JOIN obce o ON o.kod = ku.obec_kod
             WHERE p.id = ?'
        );
        $stmt->execute([$id]);
        $p = $stmt->fetch();
        if ($p === false) {
            return null;
        }

        $cislo = Codelists::parcelNumber($p['kmenove_cislo'], $p['pododdeleni'], $p['druh_cislovani']);
        $ochrany = array_map(
            static fn (int $kod) => ['kod' => $kod, 'nazev' => Codelists::name(Codelists::ZPUSOB_OCHRANY, $kod)],
            json_decode($p['ochrany'] ?? '[]', true),
        );
        $bpej = json_decode($p['bpej'] ?? '[]', true);
        $geometry = $p['geom'] !== null ? self::toGeoJson(Wkb::decode($p['geom'])) : null;

        return [
            'id' => (int) $p['id'],
            'cislo' => $cislo,
            'typ' => $p['druh_cislovani'] === 1 ? 'stavební parcela' : 'pozemková parcela',
            'katastralni_uzemi' => ['kod' => (int) $p['ku_kod'], 'nazev' => $p['ku_nazev']],
            'obec' => $p['obec_kod'] ? ['kod' => (int) $p['obec_kod'], 'nazev' => $p['obec_nazev']] : null,
            'vymera_m2' => $p['vymera'] === null ? null : (int) $p['vymera'],
            'druh_pozemku' => [
                'kod' => $p['druh_pozemku'],
                'nazev' => Codelists::name(Codelists::DRUH_POZEMKU, $p['druh_pozemku']),
            ],
            'zpusob_vyuziti' => $p['zpusob_vyuziti'] === null ? null : [
                'kod' => $p['zpusob_vyuziti'],
                'nazev' => Codelists::name(Codelists::ZPUSOB_VYUZITI, $p['zpusob_vyuziti']),
            ],
            'zpusoby_ochrany' => $ochrany,
            'bpej' => $bpej,
            'plati_od' => $p['plati_od'],
            'stavby' => $this->buildings((int) $p['id']),
            'definicni_bod' => $p['label_lon'] === null ? null : [(float) $p['label_lon'], (float) $p['label_lat']],
            'geometrie' => $geometry,
            'odkazy' => [
                'nahlizeni_kn' => 'https://nahlizenidokn.cuzk.cz/ZobrazObjekt.aspx?typ=parcela&id=' . $p['id'],
                'mapy_cz' => $p['label_lon'] === null ? null : sprintf(
                    'https://mapy.cz/letecka?x=%.6F&y=%.6F&z=19',
                    $p['label_lon'],
                    $p['label_lat'],
                ),
            ],
        ];
    }

    /** Budovy, jejichž identifikační parcelou je tato parcela, včetně adres. */
    private function buildings(int $parcelId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT so.*, co.nazev AS cast_obce
             FROM stavebni_objekty so
             LEFT JOIN casti_obci co ON co.kod = so.cast_obce_kod
             WHERE so.parcela_id = ?'
        );
        $stmt->execute([$parcelId]);
        $buildings = [];
        foreach ($stmt as $so) {
            $buildings[] = [
                'kod' => (int) $so['kod'],
                'typ' => Codelists::name(Codelists::TYP_STAVBY, $so['typ']),
                'cisla_domovni' => $so['cisla_domovni'] ?: null,
                'cast_obce' => $so['cast_obce'],
                'zpusob_vyuziti' => Codelists::name(Codelists::ZPUSOB_VYUZITI_STAVBY, $so['zpusob_vyuziti']),
                'dokonceni' => $so['dokonceni'],
                'pocet_podlazi' => $so['pocet_podlazi'],
                'pocet_bytu' => $so['pocet_bytu'],
                'zastavena_plocha_m2' => $so['zastavena_plocha'],
                'adresy' => $this->addresses((int) $so['kod'], $so['cast_obce']),
            ];
        }
        return $buildings;
    }

    private function addresses(int $soKod, ?string $castObce): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT am.*, u.nazev AS ulice FROM adresni_mista am
             LEFT JOIN ulice u ON u.kod = am.ulice_kod
             WHERE am.so_kod = ? ORDER BY am.cislo_orientacni'
        );
        $stmt->execute([$soKod]);
        $out = [];
        foreach ($stmt as $a) {
            // Formát adresy: "Husova 123/4, 506 01 Jičín", bez ulice "Dvorce 12, 506 01 Jičín"
            $number = (string) $a['cislo_domovni'];
            if ($a['cislo_orientacni'] !== null) {
                $number .= '/' . $a['cislo_orientacni'] . ($a['cislo_orientacni_pismeno'] ?? '');
            }
            $psc = $a['psc'] ? substr((string) $a['psc'], 0, 3) . ' ' . substr((string) $a['psc'], 3) : '';
            $out[] = $a['ulice'] !== null
                ? trim("{$a['ulice']} $number, $psc $castObce")
                : trim("$castObce $number, $psc");
        }
        return $out;
    }

    /**
     * Vyhledávání: "1854/42", "st. 412", "Jičín 1854/42", "Robousy 12" nebo jen název KÚ.
     *
     * @return list<array>
     */
    public function search(string $query, int $limit = 20): array
    {
        $query = trim(preg_replace('/\s+/u', ' ', $query));
        if ($query === '') {
            return [];
        }
        if (!preg_match('~^(?<ku>.*?)\s*(?<st>st\.?\s*)?(?<km>\d+)(?:\s*/\s*(?<pod>\d+))?$~ui', $query, $m)) {
            return $this->searchAreas($query, $limit); // bez čísla = hledáme katastrální území
        }

        $sql = 'SELECT p.id, p.kmenove_cislo, p.pododdeleni, p.druh_cislovani, p.vymera, p.druh_pozemku,
                       p.label_lon, p.label_lat, ku.nazev AS ku_nazev
                FROM parcely p JOIN katastralni_uzemi ku ON ku.kod = p.ku_kod
                WHERE p.kmenove_cislo = ?';
        $params = [(int) $m['km']];
        if (($m['pod'] ?? '') !== '') {
            $sql .= ' AND p.pododdeleni = ?';
            $params[] = (int) $m['pod'];
        }
        if (($m['st'] ?? '') !== '') {
            $sql .= ' AND p.druh_cislovani = 1';
        }
        $kuName = trim($m['ku']);
        if ($kuName !== '') {
            $codes = array_column($this->matchAreas($kuName), 'kod');
            if ($codes === []) {
                return [];
            }
            $sql .= ' AND p.ku_kod IN (' . implode(',', array_map('intval', $codes)) . ')';
        }
        $sql .= ' ORDER BY ku.nazev, p.druh_cislovani DESC, p.pododdeleni LIMIT ' . $limit;

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $out = [];
        foreach ($stmt as $r) {
            $out[] = [
                'typ' => 'parcela',
                'id' => (int) $r['id'],
                'nazev' => Codelists::parcelNumber($r['kmenove_cislo'], $r['pododdeleni'], $r['druh_cislovani'])
                    . ' – k.ú. ' . $r['ku_nazev'],
                'popis' => Codelists::name(Codelists::DRUH_POZEMKU, $r['druh_pozemku']) . ', ' . $r['vymera'] . ' m²',
                'bod' => [(float) $r['label_lon'], (float) $r['label_lat']],
            ];
        }
        return $out;
    }

    /** Seznam katastrálních území (pro vyhledávání a přehled). */
    public function areas(): array
    {
        $rows = $this->pdo->query(
            'SELECT ku.kod, ku.nazev, o.nazev AS obec, ku.min_lon, ku.min_lat, ku.max_lon, ku.max_lat,
                    (SELECT COUNT(*) FROM parcely p WHERE p.ku_kod = ku.kod) AS pocet_parcel
             FROM katastralni_uzemi ku LEFT JOIN obce o ON o.kod = ku.obec_kod
             ORDER BY ku.nazev'
        )->fetchAll();
        return array_map(static fn (array $r) => [
            'kod' => (int) $r['kod'],
            'nazev' => $r['nazev'],
            'obec' => $r['obec'],
            'pocet_parcel' => (int) $r['pocet_parcel'],
            'bbox' => [(float) $r['min_lon'], (float) $r['min_lat'], (float) $r['max_lon'], (float) $r['max_lat']],
        ], $rows);
    }

    public function summary(): array
    {
        $meta = $this->pdo->query('SELECT klic, hodnota FROM meta')->fetchAll(PDO::FETCH_KEY_PAIR);
        $bbox = $this->pdo->query(
            'SELECT MIN(min_lon), MIN(min_lat), MAX(max_lon), MAX(max_lat) FROM katastralni_uzemi'
        )->fetch(PDO::FETCH_NUM);
        return [
            'pocet_parcel' => (int) $this->pdo->query('SELECT COUNT(*) FROM parcely')->fetchColumn(),
            'pocet_ku' => (int) $this->pdo->query('SELECT COUNT(*) FROM katastralni_uzemi')->fetchColumn(),
            'pocet_obci' => (int) $this->pdo->query('SELECT COUNT(*) FROM obce')->fetchColumn(),
            'importovano' => $meta['importovano'] ?? null,
            'bbox' => $bbox[0] === null ? null : array_map('floatval', $bbox),
        ];
    }

    private function searchAreas(string $query, int $limit): array
    {
        return array_map(static fn (array $ku) => [
            'typ' => 'ku',
            'kod' => $ku['kod'],
            'nazev' => 'k.ú. ' . $ku['nazev'],
            'popis' => 'obec ' . $ku['obec'] . ', ' . $ku['pocet_parcel'] . ' parcel',
            'bbox' => $ku['bbox'],
        ], array_slice($this->matchAreas($query), 0, $limit));
    }

    /** Katastrální území podle názvu – bez ohledu na velikost písmen a diakritiku ("jicin" najde "Jičín"). */
    private function matchAreas(string $name): array
    {
        $needle = self::normalize($name);
        $exact = [];
        $prefix = [];
        foreach ($this->areas() as $ku) {
            $hay = self::normalize($ku['nazev']);
            if ($hay === $needle) {
                $exact[] = $ku;
            } elseif (str_starts_with($hay, $needle) || str_contains($hay, ' ' . $needle)) {
                $prefix[] = $ku;
            }
        }
        return $exact !== [] ? $exact : $prefix;
    }

    private static function normalize(string $s): string
    {
        $s = mb_strtolower($s, 'UTF-8');
        $s = strtr($s, [
            'á' => 'a', 'č' => 'c', 'ď' => 'd', 'é' => 'e', 'ě' => 'e', 'í' => 'i', 'ň' => 'n',
            'ó' => 'o', 'ř' => 'r', 'š' => 's', 'ť' => 't', 'ú' => 'u', 'ů' => 'u', 'ý' => 'y', 'ž' => 'z',
        ]);
        return trim($s);
    }

    /** WKB multipolygon -> GeoJSON geometrie (souřadnice zaokrouhlené na ~1 cm). */
    private static function toGeoJson(array $multiPolygon): array
    {
        $round = static fn (array $ring) => array_map(
            static fn (array $p) => [round($p[0], 7), round($p[1], 7)],
            $ring,
        );
        $polygons = array_map(static fn (array $poly) => array_map($round, $poly), $multiPolygon);
        return count($polygons) === 1
            ? ['type' => 'Polygon', 'coordinates' => $polygons[0]]
            : ['type' => 'MultiPolygon', 'coordinates' => $polygons];
    }
}
