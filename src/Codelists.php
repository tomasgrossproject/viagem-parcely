<?php

declare(strict_types=1);

namespace Viagem;

/**
 * Číselníky ČÚZK – převod kódů z dat na čitelné názvy.
 * Zdroj: https://services.cuzk.cz/sestavy/cis/ (JSON-LD, stav 12/2026).
 *
 * Číselníky se mění zřídka, proto jsou v kódu natvrdo. Neznámý kód se
 * zobrazí jako "kód N", takže aplikace kvůli novému kódu nespadne.
 */
final class Codelists
{
    /** SC_D_POZEMKU */
    public const DRUH_POZEMKU = [
        2 => 'orná půda',
        3 => 'chmelnice',
        4 => 'vinice',
        5 => 'zahrada',
        6 => 'ovocný sad',
        7 => 'trvalý travní porost',
        10 => 'lesní pozemek',
        11 => 'vodní plocha',
        13 => 'zastavěná plocha a nádvoří',
        14 => 'ostatní plocha',
    ];

    /** SC_ZP_VYUZITI_POZ */
    public const ZPUSOB_VYUZITI = [
        1 => 'skleník, pařeniště', 2 => 'školka', 3 => 'plantáž dřevin',
        4 => 'les jiný než hospodářský', 5 => 'lesní pozemek, na kterém je budova', 6 => 'rybník',
        7 => 'koryto vodního toku přirozené nebo upravené', 8 => 'koryto vodního toku umělé',
        9 => 'vodní nádrž přírodní', 10 => 'vodní nádrž umělá', 11 => 'zamokřená plocha',
        12 => 'společný dvůr', 13 => 'zbořeniště', 14 => 'dráha', 15 => 'dálnice', 16 => 'silnice',
        17 => 'ostatní komunikace', 18 => 'ostatní dopravní plocha', 19 => 'zeleň',
        20 => 'sportoviště a rekreační plocha', 21 => 'pohřebiště', 22 => 'kulturní a osvětová plocha',
        23 => 'manipulační plocha', 24 => 'dobývací prostor', 25 => 'skládka', 26 => 'jiná plocha',
        27 => 'neplodná půda', 28 => 'vodní plocha, na které je budova', 29 => 'fotovoltaická elektrárna',
        30 => 'mez, stráň',
    ];

    /** SC_ZP_OCHRANY_NEM */
    public const ZPUSOB_OCHRANY = [
        1 => 'menší chráněné území', 2 => 'rozsáhlé chráněné území',
        3 => 'vnitřní lázeňské území, ložisko slatin a rašeliny, ochranné pásmo 1. st.',
        4 => 'památkově chráněné území', 5 => 'značka geodetického bodu a její chráněné území',
        6 => 'národní park – I. zóna', 7 => 'národní park – II. zóna', 8 => 'národní park – III. zóna',
        9 => 'ochranné pásmo národního parku', 10 => 'CHKO – I. zóna', 11 => 'CHKO – II.–IV. zóna',
        12 => 'národní přírodní rezervace nebo národní přírodní památka',
        13 => 'přírodní rezervace nebo přírodní památka',
        14 => 'ochranné pásmo jiného zvlášť chráněného území nebo památného stromu',
        15 => 'nemovitá národní kulturní památka',
        16 => 'památková rezervace – budova, pozemek v památkové rezervaci',
        17 => 'památková zóna – budova, pozemek v památkové zóně',
        18 => 'nemovitá kulturní památka',
        19 => 'ochranné pásmo kulturní památky, památkové zóny nebo rezervace',
        20 => 'vnitřní území lázeňského místa',
        21 => 'přírodní léčivý zdroj nebo zdroj přírodní minerální vody',
        22 => 'ochranné pásmo přírodního léčivého zdroje nebo minerální vody',
        23 => 'chráněné ložiskové území, chráněné území pro zvláštní zásahy do zemské kůry',
        24 => 'chráněná značka geodetického bodu', 25 => 'chráněné území značky geodetického bodu',
        26 => 'pozemek určený k plnění funkcí lesa', 27 => 'zemědělský půdní fond',
        28 => 'ochranné pásmo vodního díla', 29 => 'ochranné pásmo vodního zdroje',
        30 => 'ochranné pásmo vodního díla 1. stupně', 31 => 'ochranné pásmo vodního díla 2. stupně',
        32 => 'ochranné pásmo vodního zdroje 1. stupně', 33 => 'ochranné pásmo vodního zdroje 2. stupně',
        34 => 'evropsky významná lokalita', 35 => 'ptačí oblast',
        36 => 'pozemek určený k plnění funkcí lesa – dočasně odňato',
        37 => 'zemědělský půdní fond – dočasně odňato', 38 => 'národní park', 39 => 'chráněná krajinná oblast',
        40 => 'národní park – zóna přírodní', 41 => 'národní park – zóna přírodě blízká',
        42 => 'národní park – zóna soustředěné péče', 43 => 'národní park – zóna kulturní krajina',
        44 => 'CHKO – II. zóna', 45 => 'CHKO – III. zóna', 46 => 'CHKO – IV. zóna',
        47 => 'národní přírodní rezervace', 48 => 'národní přírodní památka', 49 => 'přírodní rezervace',
        50 => 'přírodní památka', 51 => 'ochranné pásmo národní přírodní rezervace',
        52 => 'ochranné pásmo národní přírodní památky', 53 => 'ochranné pásmo přírodní rezervace',
        54 => 'ochranné pásmo přírodní památky', 55 => 'ochranné pásmo památného stromu',
        56 => 'chráněné ložiskové území', 57 => 'chráněné území pro zvláštní zásahy do zemské kůry',
    ];

    /** CE_ZPUSOB_VYUZITI_OBJEKTU */
    public const ZPUSOB_VYUZITI_STAVBY = [
        1 => 'průmyslový objekt', 2 => 'zemědělská usedlost', 3 => 'objekt k bydlení',
        4 => 'objekt lesního hospodářství', 5 => 'objekt občanské vybavenosti', 6 => 'bytový dům',
        7 => 'rodinný dům', 8 => 'stavba pro rodinnou rekreaci',
        9 => 'stavba pro shromažďování většího počtu osob', 10 => 'stavba pro obchod',
        11 => 'stavba ubytovacího zařízení', 12 => 'stavba pro výrobu a skladování',
        13 => 'zemědělská stavba', 14 => 'stavba pro administrativu', 15 => 'stavba občanského vybavení',
        16 => 'stavba technického vybavení', 17 => 'stavba pro dopravu', 18 => 'garáž', 19 => 'jiná stavba',
        20 => 'víceúčelová stavba', 21 => 'skleník', 22 => 'přehrada',
        23 => 'hráz přehrazující vodní tok nebo údolí',
        24 => 'hráz k ochraně nemovitostí před zaplavením při povodni',
        25 => 'hráz ohrazující umělou vodní nádrž', 26 => 'jez',
        27 => 'stavba k plavebním účelům v korytech nebo na březích vodních toků',
        28 => 'vodní elektrárna', 29 => 'stavba odkaliště', 30 => 'rozestavěné jednotky',
    ];

    /** CS_TYP_STAVEBNIHO_OBJEKTU */
    public const TYP_STAVBY = [
        1 => 'budova s číslem popisným',
        2 => 'budova s číslem evidenčním',
        3 => 'budova bez č.p./č.ev.',
    ];

    public static function name(array $codelist, ?int $code): ?string
    {
        if ($code === null) {
            return null;
        }
        return $codelist[$code] ?? "kód $code";
    }

    /**
     * Parcelní číslo tak, jak se píše v katastru: "1854/42", stavební parcela "st. 412".
     */
    public static function parcelNumber(?int $kmenove, ?int $pododdeleni, ?int $druhCislovani): string
    {
        $text = (string) $kmenove;
        if ($pododdeleni !== null) {
            $text .= '/' . $pododdeleni;
        }
        return $druhCislovani === 1 ? 'st. ' . $text : $text;
    }
}
