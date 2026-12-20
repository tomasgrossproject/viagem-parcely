<?php

declare(strict_types=1);

/**
 * Jednoduchý PSR-4 autoloader – projekt nemá žádné závislosti,
 * takže nepotřebuje Composer. Namespace Viagem\ = složka src/.
 */
spl_autoload_register(static function (string $class): void {
    $prefix = 'Viagem\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $file = __DIR__ . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

return require dirname(__DIR__) . '/config/config.php';
