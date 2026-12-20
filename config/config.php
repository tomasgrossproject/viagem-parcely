<?php

declare(strict_types=1);

$root = dirname(__DIR__);

return [
    // SQLite databáze s naimportovanými daty
    'db_path' => getenv('VIAGEM_DB') ?: $root . '/data/parcely.sqlite',

    // Kam se ukládají stažené VFR soubory (zip), aby se při dalším importu nestahovaly znovu
    'download_dir' => $root . '/data/vfr',

    // Cache vygenerovaných dlaždic. Leží uvnitř public/, takže je server
    // (php -S i nginx/Apache) při dalším požadavku vrátí jako statický soubor bez PHP.
    'tile_cache_dir' => $root . '/public/tiles',

    // Výdejní služba VFR RÚIAN (soubory "OB_<kód obce>_UKSH" = úplná data obce
    // včetně parcel a originálních hranic)
    'vfr_base_url' => 'https://vdp.cuzk.gov.cz/vymenny_format/soucasna/',

    // Obce, které se importují ve výchozím stavu (celý okres Jičín)
    'obce' => require __DIR__ . '/obce.php',

    'tiles' => [
        'extent' => 4096,      // rozlišení souřadnic v dlaždici (standard MVT)
        'buffer' => 64,        // přesah dlaždice, aby na hranách nebyly švy
        'min_zoom' => 7,       // pod tímto zoomem nevracíme nic
        'max_zoom' => 16,      // nad tímto zoomem si klient dlaždice sám zvětšuje (overzoom)
        'parcel_min_zoom' => 10,
        // Na menších zoomech vynecháváme parcely menší než N jednotek dlaždice
        // (4096 jednotek = šířka dlaždice). Jinak by dlaždice celého okresu
        // obsahovala statisíce neviditelných polygonů.
        'parcel_min_size' => [10 => 110, 11 => 80, 12 => 60, 13 => 34, 14 => 10],
        // Pojistka: maximální počet parcel v jedné dlaždici (bereme největší)
        'parcel_max_features' => 12000,
        'label_min_zoom' => 15,
    ],
];
