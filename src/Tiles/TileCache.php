<?php

declare(strict_types=1);

namespace Viagem\Tiles;

/**
 * Souborová cache dlaždic: public/tiles/{z}/{x}/{y}.pbf
 *
 * Data se mění jen importem, takže jednou vygenerovaná dlaždice platí
 * až do dalšího importu (ten cache smaže). Protože soubory leží ve veřejné
 * složce, webový server je příště vrátí přímo, PHP se vůbec nespustí.
 */
final class TileCache
{
    public function __construct(private readonly string $dir)
    {
    }

    public function path(int $z, int $x, int $y): string
    {
        return "{$this->dir}/$z/$x/$y.pbf";
    }

    public function get(int $z, int $x, int $y): ?string
    {
        $path = $this->path($z, $x, $y);
        return is_file($path) ? (string) file_get_contents($path) : null;
    }

    public function put(int $z, int $x, int $y, string $data): void
    {
        $path = $this->path($z, $x, $y);
        $dir = dirname($path);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        // zápis přes dočasný soubor + rename: souběžný požadavek nikdy nepřečte půlku souboru
        $tmp = $path . '.' . getmypid() . '.tmp';
        if (file_put_contents($tmp, $data) !== false) {
            rename($tmp, $path);
        }
    }

    public function clear(): void
    {
        if (!is_dir($this->dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
    }
}
