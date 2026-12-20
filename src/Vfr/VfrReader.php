<?php

declare(strict_types=1);

namespace Viagem\Vfr;

use DOMDocument;
use DOMElement;
use Generator;
use RuntimeException;
use XMLReader;

/**
 * Proudové čtení souboru výměnného formátu RÚIAN (VFR).
 *
 * Soubor obce má desítky MB XML (Jičín ~38 MB, 17 tis. parcel). Načíst ho celý
 * do DOM/SimpleXML by zabralo stovky MB paměti, proto ho čteme přes XMLReader
 * (jako proud) a do DOM rozbalujeme vždy jen jeden záznam (jednu parcelu apod.).
 * Paměť je tak konstantní bez ohledu na velikost souboru.
 *
 * Generátor vrací dvojice [typ, data], kde typ je jedna z konstant níže.
 */
final class VfrReader
{
    public const VF_NS = 'urn:cz:isvs:ruian:schemas:VymennyFormatTypy:v1';

    public const OBEC = 'obec';
    public const CAST_OBCE = 'cast_obce';
    public const KATASTRALNI_UZEMI = 'ku';
    public const ULICE = 'ulice';
    public const PARCELA = 'parcela';
    public const STAVEBNI_OBJEKT = 'stavebni_objekt';
    public const ADRESNI_MISTO = 'adresni_misto';

    /**
     * Elementy, které nás zajímají. Pozor: v datech se stejně jmenuje kontejner
     * i položka (<vf:KatastralniUzemi> obsahuje <vf:KatastralniUzemi gml:id="KU.…">),
     * proto položku poznáme podle atributu gml:id.
     */
    private const ELEMENTS = [
        'Obec' => self::OBEC,
        'CastObce' => self::CAST_OBCE,
        'KatastralniUzemi' => self::KATASTRALNI_UZEMI,
        'Ulice' => self::ULICE,
        'Parcela' => self::PARCELA,
        'StavebniObjekt' => self::STAVEBNI_OBJEKT,
        'AdresniMisto' => self::ADRESNI_MISTO,
    ];

    private DOMDocument $doc;

    public function __construct()
    {
        $this->doc = new DOMDocument();
    }

    /** @return Generator<int, array{0: string, 1: array<string, mixed>}> */
    public function read(string $uri): Generator
    {
        $reader = new XMLReader();
        if (!@$reader->open($uri, null, LIBXML_NONET | LIBXML_COMPACT | LIBXML_PARSEHUGE)) {
            throw new RuntimeException("Nelze otevřít VFR soubor: $uri");
        }

        try {
            $ok = $reader->read();
            while ($ok) {
                $type = $this->matchRecord($reader);
                if ($type === null) {
                    $ok = $reader->read();
                    continue;
                }
                $node = $reader->expand($this->doc);
                if ($node instanceof DOMElement) {
                    $record = $this->parseRecord($type, $node);
                    if ($record !== null) {
                        yield [$type, $record];
                    }
                }
                // next() přeskočí celý podstrom – nechceme procházet souřadnice uzel po uzlu
                $ok = $reader->next();
            }
        } finally {
            $reader->close();
        }
    }

    private function matchRecord(XMLReader $reader): ?string
    {
        if ($reader->nodeType !== XMLReader::ELEMENT || $reader->namespaceURI !== self::VF_NS) {
            return null;
        }
        $type = self::ELEMENTS[$reader->localName] ?? null;
        if ($type === null || $reader->getAttributeNs('id', GmlGeometry::NS) === null) {
            return null;
        }
        return $type;
    }

    private function parseRecord(string $type, DOMElement $el): ?array
    {
        return match ($type) {
            self::OBEC => [
                'kod' => self::int($el, 'Kod'),
                'nazev' => self::text($el, 'Nazev'),
            ],
            self::CAST_OBCE => [
                'kod' => self::int($el, 'Kod'),
                'nazev' => self::text($el, 'Nazev'),
                'obec_kod' => self::int($el, 'Obec', 'Kod'),
            ],
            self::ULICE => [
                'kod' => self::int($el, 'Kod'),
                'nazev' => self::text($el, 'Nazev'),
            ],
            self::KATASTRALNI_UZEMI => [
                'kod' => self::int($el, 'Kod'),
                'nazev' => self::text($el, 'Nazev'),
                'obec_kod' => self::int($el, 'Obec', 'Kod'),
                'definicni_bod' => self::point($el, 'Geometrie', 'DefinicniBod'),
                'geometrie' => self::surfaces($el, 'Geometrie', 'OriginalniHranice'),
            ],
            self::PARCELA => $this->parseParcela($el),
            self::STAVEBNI_OBJEKT => $this->parseStavebniObjekt($el),
            self::ADRESNI_MISTO => [
                'kod' => self::int($el, 'Kod'),
                'cislo_domovni' => self::int($el, 'CisloDomovni'),
                'cislo_orientacni' => self::int($el, 'CisloOrientacni'),
                'cislo_orientacni_pismeno' => self::text($el, 'CisloOrientacniPismeno'),
                'psc' => self::int($el, 'Psc'),
                'so_kod' => self::int($el, 'StavebniObjekt', 'Kod'),
                'ulice_kod' => self::int($el, 'Ulice', 'Kod'),
            ],
        };
    }

    private function parseParcela(DOMElement $el): array
    {
        $ochrany = [];
        foreach (self::children(self::child($el, 'ZpusobyOchranyPozemku')) as $zo) {
            $kod = self::int($zo, 'Kod');
            if ($kod !== null) {
                $ochrany[] = $kod;
            }
        }
        $bpej = [];
        foreach (self::children(self::child($el, 'BonitovaneDily')) as $bd) {
            $bpej[] = [
                'kod' => self::text($bd, 'BonitovanaJednotkaKod'),
                'vymera' => self::int($bd, 'Vymera'),
            ];
        }

        return [
            'id' => self::int($el, 'Id'),
            'ku_kod' => self::int($el, 'KatastralniUzemi', 'Kod'),
            'kmenove_cislo' => self::int($el, 'KmenoveCislo'),
            'pododdeleni' => self::int($el, 'PododdeleniCisla'),
            'druh_cislovani' => self::int($el, 'DruhCislovaniKod'),
            'druh_pozemku' => self::int($el, 'DruhPozemkuKod'),
            'zpusob_vyuziti' => self::int($el, 'ZpusobyVyuzitiPozemku'),
            'vymera' => self::int($el, 'VymeraParcely'),
            'plati_od' => substr((string) self::text($el, 'PlatiOd'), 0, 10) ?: null,
            'ochrany' => $ochrany,
            'bpej' => $bpej,
            'definicni_bod' => self::point($el, 'Geometrie', 'DefinicniBod'),
            'geometrie' => self::surfaces($el, 'Geometrie', 'OriginalniHranice'),
        ];
    }

    private function parseStavebniObjekt(DOMElement $el): array
    {
        $cisla = [];
        foreach (self::children(self::child($el, 'CislaDomovni')) as $c) {
            $cisla[] = (int) $c->textContent;
        }
        return [
            'kod' => self::int($el, 'Kod'),
            'parcela_id' => self::int($el, 'IdentifikacniParcela', 'Id'),
            'typ' => self::int($el, 'TypStavebnihoObjektuKod'),
            'cisla_domovni' => implode(', ', $cisla),
            'cast_obce_kod' => self::int($el, 'CastObce', 'Kod'),
            'zpusob_vyuziti' => self::int($el, 'ZpusobVyuzitiKod'),
            'dokonceni' => substr((string) self::text($el, 'Dokonceni'), 0, 4) ?: null,
            'pocet_podlazi' => self::int($el, 'PocetPodlazi'),
            'pocet_bytu' => self::int($el, 'PocetBytu'),
            'zastavena_plocha' => self::int($el, 'ZastavenaPlocha'),
        ];
    }

    // --- pomocné funkce pro procházení DOM podle lokálních názvů (bez ohledu na prefix) ---

    private static function child(?DOMElement $el, string ...$path): ?DOMElement
    {
        foreach ($path as $name) {
            if ($el === null) {
                return null;
            }
            $found = null;
            foreach ($el->childNodes as $c) {
                if ($c instanceof DOMElement && $c->localName === $name) {
                    $found = $c;
                    break;
                }
            }
            $el = $found;
        }
        return $el;
    }

    /** @return list<DOMElement> */
    private static function children(?DOMElement $el): array
    {
        $out = [];
        if ($el !== null) {
            foreach ($el->childNodes as $c) {
                if ($c instanceof DOMElement) {
                    $out[] = $c;
                }
            }
        }
        return $out;
    }

    private static function text(DOMElement $el, string ...$path): ?string
    {
        $c = self::child($el, ...$path);
        return $c?->textContent;
    }

    private static function int(DOMElement $el, string ...$path): ?int
    {
        $t = self::text($el, ...$path);
        return $t === null || $t === '' ? null : (int) $t;
    }

    private static function point(DOMElement $el, string ...$path): ?array
    {
        $c = self::child($el, ...$path);
        return $c === null ? null : GmlGeometry::parsePoint($c);
    }

    private static function surfaces(DOMElement $el, string ...$path): array
    {
        $c = self::child($el, ...$path);
        return $c === null ? [] : GmlGeometry::parseSurfaces($c);
    }
}
