<?php

declare(strict_types=1);

namespace Viagem;

use PDO;

/**
 * Připojení k SQLite a schéma databáze.
 *
 * Proč SQLite: aplikace jen čte (data se mění jednou měsíčně importem),
 * jde o jediný soubor bez serveru a SQLite má vestavěný prostorový index R-Tree.
 * Spuštění na pohovoru je pak jen "php -S". Pro produkci s více uživateli a
 * zápisy bych zvolil PostgreSQL + PostGIS (viz README).
 */
final class Database
{
    public static function connect(string $path, bool $readOnly = true): PDO
    {
        if ($readOnly && !is_file($path)) {
            throw new \RuntimeException("Databáze $path neexistuje. Spusť nejdřív: php bin/import.php");
        }
        $dsn = 'sqlite:' . $path;
        $pdo = new PDO($dsn, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        if ($readOnly) {
            $pdo->exec('PRAGMA query_only = ON');
        }
        $pdo->exec('PRAGMA cache_size = -64000'); // 64 MB cache stránek
        $pdo->exec('PRAGMA mmap_size = 268435456');
        return $pdo;
    }

    public static function createSchema(PDO $pdo): void
    {
        $pdo->exec(<<<'SQL'
            CREATE TABLE meta (
                klic TEXT PRIMARY KEY,
                hodnota TEXT
            );

            CREATE TABLE obce (
                kod INTEGER PRIMARY KEY,
                nazev TEXT NOT NULL
            );

            CREATE TABLE casti_obci (
                kod INTEGER PRIMARY KEY,
                nazev TEXT NOT NULL,
                obec_kod INTEGER
            );

            CREATE TABLE ulice (
                kod INTEGER PRIMARY KEY,
                nazev TEXT NOT NULL
            );

            -- Katastrální území (KÚ) – parcelní čísla jsou unikátní jen v rámci KÚ
            CREATE TABLE katastralni_uzemi (
                kod INTEGER PRIMARY KEY,
                nazev TEXT NOT NULL,
                obec_kod INTEGER,
                label_lon REAL, label_lat REAL,
                min_lon REAL, min_lat REAL, max_lon REAL, max_lat REAL,
                geom BLOB                      -- WKB, WGS84
            );

            CREATE TABLE parcely (
                id INTEGER PRIMARY KEY,        -- ID parcely v ISKN (stejné jako v Nahlížení do KN)
                ku_kod INTEGER NOT NULL,
                kmenove_cislo INTEGER,
                pododdeleni INTEGER,
                druh_cislovani INTEGER,        -- 1 = stavební parcela ("st."), 2 = pozemková
                druh_pozemku INTEGER,
                zpusob_vyuziti INTEGER,
                vymera INTEGER,                -- úřední výměra v m²
                plati_od TEXT,
                ochrany TEXT,                  -- JSON pole kódů způsobu ochrany
                bpej TEXT,                     -- JSON [{kod, vymera}] – bonitované půdně ekologické jednotky
                label_lon REAL, label_lat REAL,-- definiční bod parcely
                geom BLOB                      -- WKB, WGS84
            );

            -- Prostorový index: obdélník (bounding box) každé parcely.
            -- Dotaz "které parcely leží v této dlaždici" je díky němu O(log n) místo průchodu všech parcel.
            CREATE VIRTUAL TABLE parcely_rtree USING rtree(id, min_lon, max_lon, min_lat, max_lat);

            CREATE TABLE stavebni_objekty (
                kod INTEGER PRIMARY KEY,
                parcela_id INTEGER,            -- identifikační parcela, na které budova stojí
                typ INTEGER,
                cisla_domovni TEXT,
                cast_obce_kod INTEGER,
                zpusob_vyuziti INTEGER,
                dokonceni TEXT,
                pocet_podlazi INTEGER,
                pocet_bytu INTEGER,
                zastavena_plocha INTEGER
            );

            CREATE TABLE adresni_mista (
                kod INTEGER PRIMARY KEY,
                so_kod INTEGER,
                ulice_kod INTEGER,
                cislo_domovni INTEGER,
                cislo_orientacni INTEGER,
                cislo_orientacni_pismeno TEXT,
                psc INTEGER
            );
            SQL);
    }

    /** Indexy se zakládají až po importu – vkládání do tabulky bez indexů je rychlejší. */
    public static function createIndexes(PDO $pdo): void
    {
        $pdo->exec(<<<'SQL'
            CREATE INDEX parcely_ku_cislo ON parcely (ku_kod, kmenove_cislo, pododdeleni);
            CREATE INDEX stavebni_objekty_parcela ON stavebni_objekty (parcela_id);
            CREATE INDEX adresni_mista_so ON adresni_mista (so_kod);
            CREATE INDEX katastralni_uzemi_nazev ON katastralni_uzemi (nazev);
            SQL);
    }
}
