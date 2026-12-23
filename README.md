# codeBoard

Vizualizace architektury softwaru z Git repozitáře. Zadáte adresu repozitáře, codeBoard ho stáhne,
projde importy ve zdrojových souborech a nakreslí vrstvený diagram modulů a jejich závislostí.
Stejný stack a vzhled jako FlowArchitect: PHP 8 + čisté JS + SVG, bez build kroku.

## Spuštění

    ./start.sh                     # http://127.0.0.1:8082
    CB_HOST=0.0.0.0 ./start.sh     # dostupné i z jiných strojů (aplikace nemá přihlášení!)

Potřebuje `git` (bez něj umí jen GitHub a GitLab přes ZIP s rozšířením PHP zip).
Analýzy se ukládají do `data/analyses/*.json`, klony do `data/work/` a po analýze se mažou.

## Struktura

- `src/repo.php` – kontrola adresy (jen HTTPS, žádné neveřejné adresy), `git clone --depth 1` v izolovaném prostředí
- `src/analyze.php` – průchod souborů, importy pro JS/TS, Python, PHP, Java/Kotlin/Scala, C#, Go, Rust, Ruby, C/C++, Dart
- `src/tech.php` – rozpoznání frameworků a infrastruktury z manifestů
- `src/store.php`, `public/api.php` – uložení a API (`list`, `get`, `analyze`, `delete`)
- `public/assets/app.js` – strom modulů, vrstvené rozložení, plátno, inspektor, exporty (SVG, PNG, Mermaid, JSON)
