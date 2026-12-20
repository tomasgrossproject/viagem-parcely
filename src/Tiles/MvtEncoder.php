<?php

declare(strict_types=1);

namespace Viagem\Tiles;

/**
 * Kodér vektorových dlaždic Mapbox Vector Tile (MVT) 2.1 v čistém PHP.
 *
 * MVT je binární formát (Protocol Buffers), kterému rozumí MapLibre, Mapbox,
 * OpenLayers, Leaflet (plugin) i QGIS. Specifikace:
 * https://github.com/mapbox/vector-tile-spec/tree/master/2.1
 *
 * Proč vlastní kodér: žádná knihovna pro PHP není standardní/udržovaná
 * a formát je jednoduchý – ~150 řádků. Protobuf potřebujeme jen pro zápis:
 *   - varint: celé číslo po 7 bitech, nejvyšší bit = "pokračuje další bajt"
 *   - pole zprávy: klíč (číslo_pole << 3 | typ) + hodnota
 *   - typ 0 = varint, typ 2 = délka + bajty (řetězce, vnořené zprávy, packed pole)
 *
 * Použití:
 *   $layer = $enc->layer('parcely');
 *   $enc->addPolygon('parcely', $rings, ['druh' => 2], $id);
 *   $binary = $enc->encode();
 */
final class MvtEncoder
{
    private const GEOM_POINT = 1;
    private const GEOM_POLYGON = 3;

    private const CMD_MOVE_TO = 1;
    private const CMD_LINE_TO = 2;
    private const CMD_CLOSE_PATH = 7;

    /** @var array<string, array{features: list<string>, keys: array<string,int>, values: array<string,int>, valueBytes: list<string>}> */
    private array $layers = [];

    public function __construct(private readonly int $extent = 4096)
    {
    }

    /**
     * Polygon v souřadnicích dlaždice (0..extent, osa y dolů).
     * Prstence musí být uzavřené nebo ne – poslední bod se případně vynechá.
     * Orientaci prstenců zajišťuje volající (viz TileBuilder).
     *
     * @param list<list<array{0:int,1:int}>> $rings
     */
    public function addPolygon(string $layer, array $rings, array $properties, ?int $id = null): void
    {
        $geometry = [];
        $cx = 0;
        $cy = 0;
        foreach ($rings as $ring) {
            $n = count($ring);
            if ($n > 1 && $ring[0] === $ring[$n - 1]) {
                $n--; // uzavírající bod nahrazuje příkaz ClosePath
            }
            if ($n < 3) {
                continue;
            }
            $geometry[] = self::command(self::CMD_MOVE_TO, 1);
            $geometry[] = self::zigzag($ring[0][0] - $cx);
            $geometry[] = self::zigzag($ring[0][1] - $cy);
            [$cx, $cy] = $ring[0];
            $geometry[] = self::command(self::CMD_LINE_TO, $n - 1);
            for ($i = 1; $i < $n; $i++) {
                $geometry[] = self::zigzag($ring[$i][0] - $cx);
                $geometry[] = self::zigzag($ring[$i][1] - $cy);
                [$cx, $cy] = $ring[$i];
            }
            $geometry[] = self::command(self::CMD_CLOSE_PATH, 1);
        }
        if ($geometry !== []) {
            $this->addFeature($layer, self::GEOM_POLYGON, $geometry, $properties, $id);
        }
    }

    public function addPoint(string $layer, int $x, int $y, array $properties, ?int $id = null): void
    {
        $geometry = [self::command(self::CMD_MOVE_TO, 1), self::zigzag($x), self::zigzag($y)];
        $this->addFeature($layer, self::GEOM_POINT, $geometry, $properties, $id);
    }

    public function isEmpty(): bool
    {
        return $this->layers === [];
    }

    /** Binární obsah dlaždice (zpráva Tile). */
    public function encode(): string
    {
        $tile = '';
        foreach ($this->layers as $name => $layer) {
            $msg = self::field(15, 0) . self::varint(2)                              // version = 2
                . self::bytesField(1, (string) $name);                               // name
            foreach ($layer['features'] as $feature) {
                $msg .= self::bytesField(2, $feature);                               // features
            }
            foreach (array_keys($layer['keys']) as $key) {
                $msg .= self::bytesField(3, (string) $key);                          // keys
            }
            foreach ($layer['valueBytes'] as $value) {
                $msg .= self::bytesField(4, $value);                                 // values
            }
            $msg .= self::field(5, 0) . self::varint($this->extent);                 // extent
            $tile .= self::bytesField(3, $msg);                                      // Tile.layers = 3
        }
        return $tile;
    }

    private function addFeature(string $layerName, int $type, array $geometry, array $properties, ?int $id): void
    {
        $this->layers[$layerName] ??= ['features' => [], 'keys' => [], 'values' => [], 'valueBytes' => []];
        $layer = &$this->layers[$layerName];

        // Vlastnosti se ukládají jako indexy do společných tabulek klíčů a hodnot vrstvy
        // (každý řetězec "orná půda" je v dlaždici jen jednou).
        $tags = [];
        foreach ($properties as $key => $value) {
            if ($value === null) {
                continue;
            }
            $tags[] = $layer['keys'][$key] ??= count($layer['keys']);
            $encoded = self::encodeValue($value);
            if (!isset($layer['values'][$encoded])) {
                $layer['values'][$encoded] = count($layer['valueBytes']);
                $layer['valueBytes'][] = $encoded;
            }
            $tags[] = $layer['values'][$encoded];
        }

        $feature = '';
        if ($id !== null) {
            $feature .= self::field(1, 0) . self::varint($id);
        }
        if ($tags !== []) {
            $feature .= self::bytesField(2, self::packed($tags));
        }
        $feature .= self::field(3, 0) . self::varint($type);
        $feature .= self::bytesField(4, self::packed($geometry));
        $layer['features'][] = $feature;
    }

    /** Zpráva Value: string = pole 1, double = pole 3, sint = pole 6, bool = pole 7. */
    private static function encodeValue(mixed $value): string
    {
        return match (true) {
            is_bool($value) => self::field(7, 0) . self::varint($value ? 1 : 0),
            is_int($value) => self::field(6, 0) . self::varint(self::zigzag($value)),
            is_float($value) => self::field(3, 1) . pack('e', $value),
            default => self::bytesField(1, (string) $value),
        };
    }

    private static function command(int $id, int $count): int
    {
        return ($id & 0x7) | ($count << 3);
    }

    /** ZigZag: záporná čísla na kladná (0→0, -1→1, 1→2, -2→3 …), aby byl varint krátký. */
    private static function zigzag(int $n): int
    {
        return ($n << 1) ^ ($n >> 63);
    }

    private static function varint(int $n): string
    {
        $out = '';
        // pro záporné n by (n >> 7) nikdy neskončilo – po zigzagu je ale vše kladné
        while ($n > 0x7F || $n < 0) {
            $out .= chr(($n & 0x7F) | 0x80);
            $n = ($n >> 7) & 0x01FFFFFFFFFFFFFF;
        }
        return $out . chr($n);
    }

    private static function field(int $number, int $wireType): string
    {
        return self::varint(($number << 3) | $wireType);
    }

    private static function bytesField(int $number, string $bytes): string
    {
        return self::field($number, 2) . self::varint(strlen($bytes)) . $bytes;
    }

    /** @param list<int> $values */
    private static function packed(array $values): string
    {
        $out = '';
        foreach ($values as $v) {
            $out .= self::varint($v);
        }
        return $out;
    }
}
