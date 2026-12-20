# Parcely okresu Jičín

Webová aplikace, která na mapě zobrazí všechny parcely okresu Jičín (111 obcí, cca 130 katastrálních
území) a po kliknutí ukáže informace o parcele: parcelní číslo, katastrální území, výměru, druh pozemku,
způsob využití, způsob ochrany, BPEJ, stavby na parcele včetně adres a odkaz do Nahlížení do KN.

Mapa zůstává plynulá i při pohledu na celý okres, protože prohlížeč nikdy nedostává „všechny parcely“:
backend v PHP generuje **vektorové dlaždice** (Mapbox Vector Tiles), které obsahují jen to, co je v daném
výřezu a zoomu vidět, a vykreslení dělá GPU přes MapLibre GL.

```
 ČÚZK (VFR RÚIAN, XML/GML, S-JTSK)
        │  php bin/import.php  – stáhne, proudově načte, převede souřadnice
        ▼
 SQLite  (parcely + R-Tree prostorový index, geometrie jako WKB ve WGS84)
        │  GET /tiles/{z}/{x}/{y}.pbf  – PHP vybere parcely v dlaždici, ořízne, zjednoduší, zakóduje do MVT
        │  GET /api/parcely/{id}        – detail parcely
        ▼
 Prohlížeč (MapLibre GL JS, WebGL)  +  cache dlaždic jako statických souborů
```

## Spuštění

### Předpoklady

- **PHP 8.1+** (testováno na 8.3) s rozšířeními `pdo_sqlite`, `xmlreader`, `dom`, `openssl`
  a ideálně `zip` (bez něj se použije systémový příkaz `unzip`). SQLite musí mít modul R-Tree –
  standardní buildy PHP (Homebrew, Debian/Ubuntu, Windows) ho mají.
- Žádný Composer, žádná databáze na serveru, žádný Node/build krok.
- Připojení k internetu pro import (data ČÚZK) a pro podkladovou mapu (OpenStreetMap / ortofoto ČÚZK).

macOS: `brew install php` · Ubuntu: `sudo apt install php-cli php-sqlite3 php-xml php-zip`

### Kroky

```bash
# 1) Import dat – celý okres Jičín (stáhne 111 souborů z ČÚZK, cca 100 MB, několik minut)
php bin/import.php

#    nebo jen povinné minimum: obec Jičín = 5 katastrálních území (Jičín, Robousy, Popovice
#    u Jičína, Moravčice, Hubálov) – stažení ~4 MB, import pár sekund
php bin/import.php --obce=572659

# 2) (volitelné) předgenerovat dlaždice přehledových zoomů, ať je první zobrazení okamžité
php bin/warm-tiles.php

# 3) Spustit server (4 procesy, aby se dlaždice generovaly paralelně)
PHP_CLI_SERVER_WORKERS=4 php -S localhost:8000 -t public public/index.php

# 4) Otevřít http://localhost:8000
```

Testy: `php tests/run.php`

Stažené soubory ČÚZK se ukládají do `data/vfr/`, opakovaný import je nestahuje znovu
(`--znovu-stahnout` vynutí čerstvá data). Import vytváří databázi do dočasného souboru a na konci ji
atomicky prohodí, takže běžící aplikace nikdy nevidí napůl naimportovaná data.

## Co aplikace umí

- celý okres na mapě, barvy podle druhu pozemku (orná půda, les, zahrada…), legenda
- hranice a názvy katastrálních území; klik do KÚ na malém zoomu přiblíží na celé KÚ
- detail parcely: číslo (`1854/42`, `st. 412`), KÚ, obec, výměra (m² / ha), druh pozemku, způsob
  využití, způsoby ochrany (ZPF, památková zóna, CHKO…), **BPEJ** (bonita půdy – důležité pro cenu
  zemědělské půdy), stavby na parcele (č.p., účel, rok dokončení, podlaží, byty, adresy)
- odkaz přímo na parcelu v Nahlížení do KN (vlastníci, LV) a na letecký snímek Mapy.cz
- vyhledávání: `1854/42`, `Jičín 2371`, `st. 412`, `robousy 12` (bez diakritiky), nebo jen název KÚ
- sdílitelný odkaz – vybraná parcela i pozice mapy jsou v URL (`?parcela=…#mapa=…`)
- podklad: OpenStreetMap nebo ortofoto ČÚZK; parcelní čísla jako popisky od zoomu 17
- přepínač „Kontrola: mapa KN“ – přes data položí oficiální katastrální mapu z WMS ČÚZK,
  aby šlo vizuálně ověřit, že geometrie sedí

## Struktura projektu

```
bin/import.php            import dat (CLI)
bin/warm-tiles.php        předgenerování dlaždic + statistika velikostí a časů
config/config.php         nastavení (cesty, parametry dlaždic)
config/obce.php           111 obcí okresu Jičín
public/index.php          front controller (routy /tiles, /api)
public/index.html, app.js, style.css   frontend (MapLibre GL JS, bez frameworku)
public/fonts/             glyfy fontu pro popisky v mapě
src/Vfr/                  čtení výměnného formátu RÚIAN (XMLReader + GML geometrie)
src/Geo/                  Křovák → WGS84, WKB, operace s polygony
src/Import/               stahování a import do SQLite
src/Tiles/                generování vektorových dlaždic (MVT kodér, projekce, cache)
src/Repository/           dotazy pro API (detail, vyhledávání, KÚ)
src/Http/                 routování a odpovědi
tests/                    testy, testovací výřez reálných dat, generátor zátěžových dat
```

## API

| Endpoint | Popis |
|---|---|
| `GET /tiles/{z}/{x}/{y}.pbf` | vektorová dlaždice: vrstvy `parcely`, `parcely_popisky`, `ku`, `ku_popisky` |
| `GET /api/parcely/{id}` | detail parcely (JSON, včetně geometrie GeoJSON) |
| `GET /api/hledat?q=…` | vyhledání parcel / katastrálních území |
| `GET /api/ku` | seznam katastrálních území s počtem parcel a rozsahem |
| `GET /api/stav` | souhrn: počty, datum importu, rozsah dat |

---

## Zápisník

### Rozhodnutí a proč

**Data předem stáhnout, ne tahat živě.** ČÚZK nabízí WFS (INSPIRE parcely) i výměnný formát RÚIAN (VFR).
Živé WFS pro „plynule celý okres“ nepřichází v úvahu: limit počtu prvků na dotaz, latence státní služby
a pro přehled okresu by se musely tahat statisíce polygonů při každém posunu mapy. VFR je kompletní
měsíční export po obcích (XML/GML) – obsahuje parcely s geometrií, výměrou, druhem pozemku, BPEJ,
ochranou, a navíc budovy a adresy. Data se mění jednou měsíčně, takže import 1× měsíčně je přirozený
model. Použil jsem soubory `OB_<kód obce>_UKSH` (úplná data, originální hranice).

**Proudové čtení XML.** Soubor obce Jičín má 38 MB XML. Čtu ho přes `XMLReader` a do DOM rozbaluji
vždy jen jeden záznam (`expand()`), pak `next()` přeskočí celý podstrom. Paměť je konstantní – import
250 tisíc parcel zabere ~2 MB paměti a ~20 s.

**SQLite + R-Tree místo PostGIS.** Aplikace jen čte, data jsou malá (stovky MB) a na pohovoru se má
spustit jedním příkazem. SQLite má vestavěný prostorový index R-Tree – dotaz „parcely v této dlaždici“
nesahá na celou tabulku. Geometrii ukládám jako WKB (standard – jde rovnou přenést do PostGIS).
Pro produkci s více uživateli, zápisy nebo prostorovými analýzami bych šel do PostgreSQL + PostGIS
(`ST_AsMVT` by pak nahradil můj kodér dlaždic).

**Vektorové dlaždice místo GeoJSON.** Hlavní rozhodnutí kvůli výkonu. Poslat parcely okresu jako GeoJSON
by byly stovky MB. Dlaždice (stejné schéma z/x/y jako OSM) obsahují jen viditelný výřez v přesnosti
odpovídající zoomu:
- na malých zoomech vynechávám parcely menší než ~pixel (stejně by nebyly vidět) – práh je v
  `config.php` (`parcel_min_size`), pro jistotu ještě strop počtu prvků na dlaždici;
- souřadnice se zaokrouhlí na mřížku 4096×4096, zjednoduší (Douglas–Peucker) a oříznou na hranu dlaždice;
- u polygonu nesu jen druh pozemku (barva), ID je ID prvku, parcelní číslo je jen ve vrstvě popisků;
- nad zoomem 16 už nové dlaždice nevznikají – MapLibre zvětšuje z16 (overzoom, přesnost ~15 cm).

Vykreslení dělá MapLibre GL přes WebGL, takže i tisíce polygonů na obrazovce jsou plynulé.

**Kodér MVT jsem napsal sám** (~200 řádků i s komentáři, `src/Tiles/MvtEncoder.php`). Pro PHP není standardní knihovna
a formát je jednoduchý (protobuf: varinty, zigzag, příkazy MoveTo/LineTo/ClosePath). Ověřeno dekódováním
v Pythonu (`mapbox-vector-tile`) a vykreslením v MapLibre.

**Cache dlaždic jako statické soubory.** Vygenerovaná dlaždice se uloží do `public/tiles/z/x/y.pbf`.
Příští požadavek obslouží webový server přímo ze souboru – PHP se vůbec nespustí. Import cache smaže.

**Převod souřadnic v PHP.** Data jsou v S-JTSK (Křovák, EPSG:5514). Převádím při importu (ne při
každém požadavku) vlastní implementací: inverzní Křovák → Bessel → Helmertova transformace → WGS84.
Odchylka proti knihovně PROJ je ~10 cm (pro mapu bohatě stačí; ověřeno v testech).

**Bez frameworku.** Pět rout, žádné formuláře ani přihlašování – framework by přidal víc kódu, než ušetří.
Kód je rozdělený podle odpovědnosti (čtení VFR / geometrie / import / dlaždice / API) a jde číst odshora
dolů. Při růstu aplikace bych přešel na Slim nebo Symfony.

**Rozsah: celý okres.** Povinné minimum (KÚ Jičín + 3 další) splňuje už samotná obec Jičín
(`--obce=572659`, 5 KÚ). Výchozí import je ale celý okres – je to stejný kód, jen víc souborů,
a právě na celém okrese se ukáže, jestli řešení výkonu funguje.

### Co mě překvapilo

- **Stejný název kontejneru i položky** ve VFR: `<vf:KatastralniUzemi>` obsahuje `<vf:KatastralniUzemi gml:id="KU.…">`.
  Položku poznám podle atributu `gml:id`.
- **Oblouky a kružnice v geometrii.** Některé hranice parcel nejsou lomené čáry, ale `gml:ArcString`
  (zaoblení podél silnic) a otvory tvaru `gml:Circle` (studny, kruhové stavby). Webové mapy oblouky
  neumí, proto je při importu nahrazuji body s odchylkou max. 5 cm. Kontrola: spočtená plocha
  reálných parcel z testovacího výřezu sedí s úřední výměrou (206 / 1537 / 4326 m²).
- **Data se dají stáhnout jen po obcích** (nebo celý stát), ne po okresech – okres je proto definovaný
  seznamem obcí, který jsem vytáhl z VDP RÚIAN.
- **PDO předává čísla jako text.** Podmínka `(max_lon - min_lon) >= :prah` pak tiše nevracela nic, protože
  SQLite porovnával číslo s textem. Na malých zoomech proto zmizely všechny parcely. Oprava: `CAST(:prah AS REAL)`.
- **Když se nenačte font pro popisky, MapLibre nevykreslí celou dlaždici** (ani polygony). Fonty jsem
  proto přibalil do projektu (`public/fonts`), aplikace tak nezávisí na cizím serveru.
- **Prohlížeč si držel staré dlaždice.** Po novém importu Safari ukazovalo dlaždice z dřívějšího importu,
  protože je měl v cache. Do adresy dlaždic proto přidávám datum importu (`?v=…`), takže každý import
  má vlastní adresy a cache prohlížeče se nemusí ručně mazat.
- **Vlastníci nejsou v otevřených datech.** RÚIAN neobsahuje vlastníky ani LV – ty jsou jen v Nahlížení
  do KN (omezeně) nebo placeně přes dálkový přístup ČÚZK. Proto odkaz na parcelu v Nahlížení do KN.

### Výkon (měřeno na skutečných datech)

Celý okres Jičín (MacBook Air, PHP 8.3, vestavěný server):

| | |
|---|---|
| import 111 obcí | **271 714 parcel**, 240 katastrálních území, 45 508 budov, 31 865 adres za **37 s**, max. **2 MB RAM** |
| přehled okresu (z10–z11) | dlaždice do ~100–200 kB |
| nejtěžší dlaždice (z12–z14, centrum Jičína) | ~210 kB, vygenerování do ~0,3 s, pak statický soubor |
| detail (z14) | průměrně ~28 ms na dlaždici |

Původní prahy dávaly na zoomu 11 dlaždice až 360 kB (skutečná pole jsou větší než v mém syntetickém testu,
takže se jich do přehledu vešlo víc). Po zvýšení prahů pro malé parcely na z10–z13 klesly největší dlaždice
na ~200 kB, detail od z14 se nezměnil.

Předtím jsem výkon ladil na syntetickém „okrese“ (250 tisíc parcel, `tests/generate-synthetic.php`)
ve stejném formátu jako data ČÚZK. Tabulku pro aktuální data vypíše
`php bin/warm-tiles.php --max=16 --statistika`.

### Co bych s víc časem řešil jinak / navíc

- **PostGIS + `ST_AsMVT`** místo vlastního kodéru, pokud by aplikace rostla (víc vrstev, analýzy).
- **Měsíční aktualizace přes změnové soubory VFR** místo plného reimportu a invalidace jen dotčených dlaždic.
- **Filtry pro výkup:** zobrazit jen ornou půdu nad X ha, podle BPEJ, podle ochrany (ZPF, CHKO), výběr
  více parcel a export do CSV/Excelu.
- **Orientační cena** zemědělských pozemků podle BPEJ (vyhláška o oceňování – základní ceny podle BPEJ).
- **Vlastníci** přes WSDP ČÚZK (placená služba) – pro výkup pozemků nejcennější informace.
- **Komprese dlaždic** (gzip) nebo jeden soubor PMTiles, HTTP/2 server místo vestavěného `php -S`.
- Docker image, CI s testy a end-to-end test frontendu (Playwright).
- Testy na kompletních reálných souborech v CI (teď testuji na výřezu reálných dat + syntetické zátěži).

### Čas a postup

Úlohu jsem řešil s AI asistentem (Claude), podobně jako bych ho používal v práci. Já jsem dělal zadání
a rozhodnutí o rozsahu (celý okres), testování a ověření výsledků na skutečných datech: import všech
111 obcí, porovnání detailu parcel s Nahlížením do KN, překryv s oficiální katastrální mapou ČÚZK
a odladění velikosti dlaždic podle měření (viz výše). Celkem zhruba 2 hodiny včetně důkladného přečtení
zadání, promyšlení postupu a kontroly výsledku.

---

Data: © ČÚZK (RÚIAN, ortofoto, katastrální mapa), © přispěvatelé OpenStreetMap.
Font Open Sans (Apache License 2.0) z projektu openmaptiles/fonts. Mapová knihovna MapLibre GL JS (BSD).
