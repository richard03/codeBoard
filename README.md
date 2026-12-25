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

Stejný stack a vzhled jako FlowArchitect: PHP 8 + čisté JS + SVG, bez build kroku.

## Spuštění

    ./start.sh                     # http://127.0.0.1:8082
    CB_HOST=0.0.0.0 ./start.sh     # dostupné i z jiných strojů (aplikace nemá přihlášení!)

Potřebuje `git` (bez něj umí jen GitHub a GitLab přes ZIP s rozšířením PHP zip).
Analýzy se ukládají do `data/analyses/*.json`, klony do `data/work/` a po analýze se mažou.

## Struktura

- `src/repo.php` – kontrola adresy (jen HTTPS, žádné neveřejné adresy), `git clone --depth 1` v izolovaném prostředí
- `src/analyze.php` – průchod souborů, importy pro JS/TS, Python, PHP, Java/Kotlin/Scala, C#, Go, Rust, Ruby, C/C++, Dart
- `src/calls.php` – graf volání: definice funkcí, volání v jejich tělech a jejich přiřazení
- `src/docs.php` – popisy z komentářů (doc komentáře, docstringy, hlavičky souborů, README složek)
- `src/tech.php` – rozpoznání frameworků a infrastruktury z manifestů
- `src/store.php`, `public/api.php` – uložení a API (`list`, `get`, `analyze`, `delete`)
- `public/assets/app.js` – oba pohledy, strom modulů, vrstvené rozložení, plátno, inspektor, exporty (SVG, PNG, Mermaid, JSON)
