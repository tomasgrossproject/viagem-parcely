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
    header('Content-Type: text/html; charset=utf-8');
    readfile(__DIR__ . '/index.html');
    return;
}

(new Viagem\Http\Api($config))
    ->handle($_SERVER['REQUEST_METHOD'] ?? 'GET', $path, $_GET)
    ->send();
