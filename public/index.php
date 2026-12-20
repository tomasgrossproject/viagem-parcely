<?php

declare(strict_types=1);

/**
 * Vstupní bod (front controller).
 *
 * Spuštění pro vývoj:  php -S localhost:8000 -t public public/index.php
 * Na nginx/Apache: všechny požadavky, které nejsou existující soubor, přesměrovat sem.
 */

// Vestavěný server PHP: existující soubory (index.html, app.js, už vygenerované dlaždice
// v public/tiles/) vrátí server rovnou sám – PHP kód se vůbec nespouští.
if (PHP_SAPI === 'cli-server') {
    $file = __DIR__ . rawurldecode((string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));
    if ($file !== __DIR__ . '/' && !str_contains($file, '..') && is_file($file)) {
        return false;
    }
}

$config = require __DIR__ . '/../src/bootstrap.php';

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
if ($path === '/') {
    // Verze dat (datum importu) se přidává do adresy dlaždic. Po novém importu tak
    // prohlížeč nepoužije dlaždice ze své cache, které ještě odpovídají starým datům.
    $version = '0';
    try {
        $pdo = Viagem\Database::connect($config['db_path']);
        $version = (string) $pdo->query("SELECT hodnota FROM meta WHERE klic = 'importovano'")->fetchColumn();
    } catch (Throwable) {
        // bez databáze aplikace ukáže chybu ve stavovém řádku, stránka se načte i tak
    }
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-cache');
    echo str_replace(
        '<script src="app.js"></script>',
        '<script>window.DATA_VERSION = ' . json_encode($version) . ';</script>' . "\n"
            . '<script src="app.js?v=' . rawurlencode($version) . '"></script>',
        (string) file_get_contents(__DIR__ . '/index.html'),
    );
    return;
}

(new Viagem\Http\Api($config))
    ->handle($_SERVER['REQUEST_METHOD'] ?? 'GET', $path, $_GET)
    ->send();
