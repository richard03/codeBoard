# codeBoard

Vizualizace architektury softwaru z Git repozitáře. Zadáte adresu repozitáře, codeBoard ho stáhne,
projde importy ve zdrojových souborech a nakreslí vrstvený diagram modulů a jejich závislostí.
Dva pohledy (přepínač v horní liště, klávesy 1 a 2):

- **Závislosti** – složky a soubory, šipka = import; moduly závislé na jiných jsou výš.
- **Volání** – funkce a metody uvnitř souborů a tříd, šipka = volání; volající je výš.
  Volání se odvozují staticky ze jmen (stejná třída, soubor, importované soubory, balíček),
  takže dynamická volání a callbacky mohou chybět.

Boxy nesou i krátký popis z komentářů v kódu, pokud tam nějaké jsou (klávesa D je skryje). U funkcí a tříd jde o doc
komentář nad definicí nebo o docstring, u souborů o hlavičkový komentář a u složek o popis z `package.json`/`Cargo.toml`,
první odstavec README nebo dokumentaci balíčku. Celý popis je v tooltipu a v inspektoru a dá se podle něj i hledat.

Zdrojový kód souboru, třídy nebo funkce se otevře dvojklikem na soubor či funkci, tlačítkem „Zdrojový kód“
v inspektoru nebo klávesou C. Panel dole zvýrazňuje syntaxi, označí řádky vybrané funkce a sleduje výběr
v diagramu. Kód se ukládá při analýze do `data/sources/<id>/` (komprimovaně, jen soubory z grafu).

Stejný stack a vzhled jako FlowArchitect: PHP 8 + čisté JS + SVG, bez build kroku.

## Spuštění

    ./start.sh                     # http://127.0.0.1:8082
    CB_HOST=0.0.0.0 ./start.sh     # dostupné i z jiných strojů (bez přihlášení, viz Veřejný provoz a limity)

Potřebuje `git` (bez něj umí jen GitHub a GitLab přes ZIP s rozšířením PHP zip).
Analýzy se ukládají do `data/analyses/*.json`, klony do `data/work/` a po analýze se mažou.

## MCP server pro agenty

Na adrese `/mcp` běží MCP server (Model Context Protocol, transport Streamable HTTP, bez sezení). Přes něj si agent
nechá analyzovat repozitář, projde jeho architekturu a dostane hodnocení její kvality.

| Nástroj | Co vrací |
|---|---|
| `list_analyses` | už analyzované repozitáře |
| `analyze_repository` | naklonuje a analyzuje repozitář (`url`, volitelně `branch`, `force`), vrátí id analýzy |
| `get_architecture` | moduly (složky) s rolí, velikostí, popisem, závislostmi a stabilitou; vstupní body, technologie, knihovny |
| `assess_architecture` | skóre 0–100 a známka A–E, metriky a nálezy s příklady: cykly, porušení vrstev, provázanost, velké soubory a funkce, testy, dokumentace |
| `get_module` | detail složky nebo souboru: podsložky, soubory, importy a kdo soubor importuje, funkce s řádky |
| `get_call_graph` | funkce souboru, co volají a kdo je volá |
| `search` | hledání souborů, funkcí a složek podle jména nebo komentáře |
| `get_source` | zdrojový kód souboru s čísly řádků |

Prompt `review_architecture` vede agenta celou revizí architektury. Místo id analýzy jde nástrojům předat i adresu
už analyzovaného repozitáře. Hodnocení posuzuje jen produkční kód. Testy, pomocný kód (`examples/`, `scripts/`,
`tools/`, `docs/`) a přibalený nebo generovaný kód (`thirdparty/`, `vendor/`, `*.generated.*`) vynechává.
Role modulů se odhadují z názvů složek a souborů, takže nálezy je potřeba ověřit v kódu.

Připojení, například v Claude Code:

    claude mcp add --transport http codeboard https://vase-domena.cz/mcp

## Veřejný provoz a limity

Aplikace i MCP server jsou otevřené komukoli, bez přihlášení. Aby server nepřetížily, platí limity:

| Limit | Výchozí hodnota | Konstanta |
|---|---|---|
| požadavky na API a MCP z jedné adresy | 300 za minutu | `CB_LIMIT_READS_PER_MINUTE` |
| nové analýzy z jedné adresy (IPv6 po /64) | 5 za hodinu | `CB_LIMIT_ANALYSES_PER_IP` |
| nové analýzy celkem | 30 za hodinu | `CB_LIMIT_ANALYSES_TOTAL` |
| opakovaná analýza stejného repozitáře | nejdřív po 10 minutách | `CB_REANALYZE_COOLDOWN` |
| souběžné analýzy | 1 (další čeká až 20 s) | `CB_ANALYSIS_WAIT` |
| uložená data (analýzy a zdrojáky) | 2 GB, mažou se nejdéle neotevřené | `CB_MAX_DATA_BYTES` |

Otevření už analyzovaného repozitáře se do limitu analýz nepočítá. Po vyčerpání limitu dostane klient HTTP 429
s hlavičkou `Retry-After` (MCP nástroj vrátí chybu s textem, kdy to zkusit znovu). Počítadla jsou soubory
v `data/limits/`, databáze není potřeba.

Další pravidla veřejného provozu:

- Analyzovat jdou jen veřejné repozitáře: adresa se jménem, heslem nebo tokenem se odmítne, takže na serveru
  není nic tajného.
- Analýzy nejde mazat. Místo uvolňuje jen kvóta na disk.
- Server stahuje jen z veřejných adres. `git` dostane adresu, kterou aplikace už ověřila
  (`http.curloptResolve`, git 2.37+), a nesmí následovat přesměrování, takže ho nejde poslat do vnitřní sítě.

Hodnoty jde změnit v souboru `src/config.local.php`, který není v gitu a deploy na FTP ho nenahraje ani nesmaže:

    <?php
    const CB_LIMIT_ANALYSES_PER_IP = 10;
    const CB_ADMIN_KEY = 'dlouhy-nahodny-retezec';

`CB_ADMIN_KEY` (nebo proměnná prostředí stejného jména) je klíč, se kterým limity neplatí, kromě jedné analýzy
najednou. Posílá se hlavičkou `Authorization: Bearer <klíč>` nebo v adrese `?key=<klíč>`, například
`claude mcp add --transport http codeboard https://vase-domena.cz/mcp --header "Authorization: Bearer <klíč>"`.

Požadavky na MCP s hlavičkou `Origin` z cizí domény server odmítne. Další povolené originy jdou zapsat
do `CB_MCP_ORIGINS` (seznam oddělený čárkami). Za proxy nebo CDN (třeba Cloudflare) by aplikace viděla
jen adresu proxy a limity na adresu by platily pro všechny dohromady.

## Struktura

- `src/repo.php` – kontrola adresy (jen HTTPS, žádné neveřejné adresy), `git clone --depth 1` v izolovaném prostředí
- `src/analyze.php` – průchod souborů, importy pro JS/TS, Python, PHP, Java/Kotlin/Scala, C#, Go, Rust, Ruby, C/C++, Dart
- `src/calls.php` – graf volání: definice funkcí, volání v jejich tělech a jejich přiřazení
- `src/docs.php` – popisy z komentářů (doc komentáře, docstringy, hlavičky souborů, README složek)
- `src/tech.php` – rozpoznání frameworků a infrastruktury z manifestů
- `src/store.php`, `src/sources.php`, `public/api.php` – uložení analýz a zdrojáků, API (`list`, `get`, `source`, `analyze`)
- `src/limits.php` – limity požadavků a analýz, zámek pro jednu analýzu najednou, kvóta na disk
- `src/run.php` – klonování a analýza repozitáře (sdílí ji webové API i MCP server)
- `src/architecture.php`, `public/mcp.php` – model architektury, hodnocení kvality a MCP server
- `public/assets/code.js` – prohlížeč zdrojového kódu se zvýrazněním syntaxe
- `public/assets/app.js` – oba pohledy, strom modulů, vrstvené rozložení, plátno, inspektor, exporty (SVG, PNG, Mermaid, JSON)
