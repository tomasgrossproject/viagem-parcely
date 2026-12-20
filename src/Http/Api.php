<?php

declare(strict_types=1);

namespace Viagem\Http;

use PDO;
use Viagem\Database;
use Viagem\Repository\ParcelRepository;
use Viagem\Tiles\TileBuilder;
use Viagem\Tiles\TileCache;

/**
 * Routování a obsluha HTTP požadavků.
 *
 *   GET /tiles/{z}/{x}/{y}.pbf   vektorová dlaždice (MVT)
 *   GET /api/parcely/{id}        detail parcely
 *   GET /api/hledat?q=…          vyhledání parcely / katastrálního území
 *   GET /api/ku                  seznam katastrálních území
 *   GET /api/stav                souhrn dat (počty, datum importu, rozsah)
 *
 * Záměrně bez frameworku: čtyři routy zvládne jeden match na regulární výrazy
 * a kód zůstane čitelný. S růstem aplikace (autentizace, zápisy, víc rout)
 * bych sáhl po Slim nebo Symfony.
 */
final class Api
{
    private ?PDO $pdo = null;

    public function __construct(private readonly array $config)
    {
    }

    public function handle(string $method, string $path, array $query): Response
    {
        if ($method !== 'GET' && $method !== 'HEAD') {
            return Response::error(405, 'Povolena je jen metoda GET');
        }

        try {
            if (preg_match('#^/tiles/(\d+)/(\d+)/(\d+)\.pbf$#', $path, $m)) {
                return $this->tile((int) $m[1], (int) $m[2], (int) $m[3]);
            }
            if (preg_match('#^/api/parcely/(\d+)$#', $path, $m)) {
                $detail = $this->repository()->detail((int) $m[1]);
                return $detail === null
                    ? Response::error(404, 'Parcela nenalezena')
                    : Response::json($detail, maxAge: 3600);
            }
            return match ($path) {
                '/api/hledat' => Response::json($this->repository()->search((string) ($query['q'] ?? ''))),
                '/api/ku' => Response::json($this->repository()->areas(), maxAge: 3600),
                '/api/stav' => Response::json($this->repository()->summary()),
                default => Response::error(404, 'Neznámá adresa'),
            };
        } catch (\Throwable $e) {
            error_log((string) $e);
            return Response::error(500, $e instanceof \RuntimeException ? $e->getMessage() : 'Interní chyba serveru');
        }
    }

    private function tile(int $z, int $x, int $y): Response
    {
        $max = 2 ** min($z, 30);
        if ($z > 22 || $x >= $max || $y >= $max) {
            return Response::error(400, 'Neplatná dlaždice');
        }
        $headers = ['Content-Type' => 'application/vnd.mapbox-vector-tile', 'Cache-Control' => 'public, max-age=86400'];
        if ($z < $this->config['tiles']['min_zoom'] || $z > $this->config['tiles']['max_zoom']) {
            return new Response(200, '', $headers); // mimo rozsah zoomů: prázdná dlaždice, do cache se neukládá
        }
        $cache = new TileCache($this->config['tile_cache_dir']);
        $data = $cache->get($z, $x, $y);
        $hit = $data !== null;
        if (!$hit) {
            $data = (new TileBuilder($this->pdo(), $this->config['tiles']))->build($z, $x, $y);
            $cache->put($z, $x, $y, $data);
        }
        return new Response(200, $data, $headers + ['X-Tile-Cache' => $hit ? 'HIT' : 'MISS']);
    }

    private function repository(): ParcelRepository
    {
        return new ParcelRepository($this->pdo());
    }

    private function pdo(): PDO
    {
        return $this->pdo ??= Database::connect($this->config['db_path']);
    }
}
