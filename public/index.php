<?php
declare(strict_types=1);
$v = static fn(string $f): int => (int)@filemtime(__DIR__ . '/assets/' . $f);
?>
<!DOCTYPE html>
<html lang="cs">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>codeBoard</title>
<link rel="icon" href="data:image/svg+xml,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 16 16'><defs><linearGradient id='g' x1='0' y1='0' x2='1' y2='1'><stop offset='0' stop-color='%230d99ff'/><stop offset='1' stop-color='%237b61ff'/></linearGradient></defs><rect width='16' height='16' rx='4' fill='url(%23g)'/><path d='M4 5h3v2H4zM9 9h3v2H9zM5.5 7v3.5H9' stroke='white' fill='none'/></svg>">
<link rel="stylesheet" href="/assets/app.css?v=<?= $v('app.css') ?>">
</head>
<body>

<svg id="canvas" xmlns="http://www.w3.org/2000/svg">
  <defs>
    <pattern id="grid" width="20" height="20" patternUnits="userSpaceOnUse">
      <circle cx="1" cy="1" r="1" fill="#d4d4d8"/>
    </pattern>
  </defs>
  <rect id="bg" width="100%" height="100%" fill="url(#grid)"/>
  <g id="world">
    <g id="layer-groups"></g>
    <g id="layer-edges"></g>
    <g id="layer-nodes"></g>
  </g>
</svg>

<div id="empty-state" hidden>
  <div class="es-logo"></div>
  <h1>codeBoard</h1>
  <p>Architektura softwaru z Git repozitáře</p>
</div>

<header id="menubar" class="panel">
  <div class="brand"><span class="logo"></span>codeBoard</div>
  <nav class="menus">
    <div class="menu" data-menu="file">
      <button class="menu-btn">File</button>
      <div class="menu-pop">
        <button class="mi" data-cmd="new"><span>Nová analýza…</span><kbd>N</kbd></button>
        <button class="mi needs-data" data-cmd="reanalyze"><span>Znovu analyzovat</span><kbd>aktuální stav větve</kbd></button>
        <div class="mi has-sub needs-data">
          <span>Export</span><span class="chev">›</span>
          <div class="menu-pop sub">
            <div class="mh">Obrázky</div>
            <button class="mi" data-cmd="export-svg"><span>SVG</span><kbd>.svg</kbd></button>
            <button class="mi" data-cmd="export-png"><span>PNG</span><kbd>.png</kbd></button>
            <div class="sep"></div>
            <div class="mh">Dokumentace a data</div>
            <button class="mi two" data-cmd="export-mermaid"><span>Mermaid<small>pro README, GitHub, GitLab, Notion…</small></span><kbd>.mmd</kbd></button>
            <button class="mi two" data-cmd="export-json"><span>codeBoard JSON<small>kompletní výsledek analýzy</small></span><kbd>.json</kbd></button>
          </div>
        </div>
        <div class="sep"></div>
        <div class="mh">Nedávné</div>
        <div id="recent-list"></div>
      </div>
    </div>
    <div class="menu needs-data" data-menu="view">
      <button class="menu-btn">View</button>
      <div class="menu-pop">
        <button class="mi check" data-cmd="toggle-tests"><span class="tick"></span><span>Testy</span><kbd>T</kbd></button>
        <button class="mi check deps-only" data-cmd="toggle-ext"><span class="tick"></span><span>Externí knihovny</span><kbd>E</kbd></button>
        <button class="mi check" data-cmd="toggle-isolated"><span class="tick"></span><span>Prvky bez vazeb</span></button>
        <button class="mi check" data-cmd="toggle-edges"><span class="tick"></span><span>Spojnice</span><kbd>L</kbd></button>
        <button class="mi check" data-cmd="toggle-docs"><span class="tick"></span><span>Popisy z komentářů</span><kbd>D</kbd></button>
        <button class="mi check" data-cmd="toggle-grid"><span class="tick"></span><span>Mřížka</span></button>
        <div class="sep"></div>
        <button class="mi" data-cmd="expand-level"><span>Rozbalit o úroveň</span><kbd>]</kbd></button>
        <button class="mi" data-cmd="expand-all"><span>Rozbalit vše</span><kbd>⇧]</kbd></button>
        <button class="mi" data-cmd="collapse-all"><span>Sbalit vše</span><kbd>[</kbd></button>
        <button class="mi" data-cmd="auto-expand"><span>Výchozí rozbalení</span><kbd>R</kbd></button>
        <button class="mi" data-cmd="reset-layout"><span>Zrušit ruční posuny</span></button>
        <div class="sep"></div>
        <button class="mi" data-cmd="mode-deps"><span>Pohled: závislosti</span><kbd>1</kbd></button>
        <button class="mi" data-cmd="mode-calls"><span>Pohled: volání funkcí</span><kbd>2</kbd></button>
        <div class="sep"></div>
        <button class="mi" data-cmd="zoom-fit"><span>Zobrazit vše</span><kbd>⇧1</kbd></button>
        <button class="mi" data-cmd="zoom-100"><span>Zoom 100 %</span><kbd>⌘0</kbd></button>
      </div>
    </div>
  </nav>
  <div class="mb-sep needs-data"></div>
  <div class="seg needs-data" role="tablist" aria-label="Pohled">
    <button class="seg-btn" data-cmd="mode-deps" title="Moduly a jejich importy (1)">Závislosti</button>
    <button class="seg-btn" data-cmd="mode-calls" title="Funkce a která volá kterou (2)">Volání</button>
  </div>
  <div class="mb-sep needs-data"></div>
  <a id="repo-name" class="needs-data" target="_blank" rel="noopener"></a>
  <span id="repo-branch" class="chip needs-data"></span>
  <button id="copy-link" class="doc-btn primary needs-data" title="Zkopírovat odkaz na tuto analýzu">
    <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"><path d="M6.5 9.5a3 3 0 0 0 4.2 0l2-2a3 3 0 0 0-4.2-4.2l-.8.8M9.5 6.5a3 3 0 0 0-4.2 0l-2 2a3 3 0 0 0 4.2 4.2l.8-.8"/></svg>
    <span>Kopírovat odkaz</span>
  </button>
</header>

<aside id="sidebar" class="panel needs-data">
  <section id="repo-card"></section>
  <div class="search">
    <svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"><circle cx="7" cy="7" r="4.5"/><path d="M10.5 10.5 14 14"/></svg>
    <input id="search" type="search" placeholder="Hledat soubor nebo složku…  /" spellcheck="false" autocomplete="off">
  </div>
  <div id="tree" class="tree"></div>
  <details id="legend" open>
    <summary>Legenda</summary>
    <div id="legend-body"></div>
  </details>
</aside>

<aside id="inspector" class="panel" hidden></aside>

<section id="code-view" class="panel" hidden>
  <div id="cv-resize" title="Táhnutím změníte výšku"></div>
  <div id="cv-head"></div>
  <div id="cv-body"></div>
</section>

<div id="toolbar" class="panel needs-data">
  <button class="tool" data-cmd="collapse-all" data-tip="Sbalit vše  [">
    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path d="M8 4l4 4 4-4M8 20l4-4 4 4"/></svg>
  </button>
  <button class="tool" data-cmd="expand-level" data-tip="Rozbalit o úroveň  ]">
    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path d="M8 8l4-4 4 4M8 16l4 4 4-4"/></svg>
  </button>
  <button class="tool" data-cmd="expand-all" data-tip="Rozbalit vše  ⇧]">
    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path d="M8 7l4-4 4 4M8 11l4-4 4 4M8 13l4 4 4-4M8 17l4 4 4-4"/></svg>
  </button>
  <button class="tool" data-cmd="auto-expand" data-tip="Výchozí rozbalení  R">
    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><rect x="4" y="4" width="7" height="6" rx="1.5"/><rect x="13" y="14" width="7" height="6" rx="1.5"/><rect x="4" y="14" width="7" height="6" rx="1.5"/><path d="M7.5 10v4M11 17h2"/></svg>
  </button>
  <span class="tool-sep"></span>
  <button class="tool toggle" data-cmd="toggle-tests" data-tip="Testy  T">
    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path d="M9 3h6M10 3v6l-5 9a2 2 0 0 0 1.7 3h10.6A2 2 0 0 0 19 18l-5-9V3M7.5 14h9"/></svg>
  </button>
  <button class="tool toggle" data-cmd="toggle-edges" data-tip="Spojnice  L">
    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><circle cx="5.5" cy="6" r="2.5"/><circle cx="18.5" cy="18" r="2.5"/><path d="M8 6h4a3 3 0 0 1 3 3v6a3 3 0 0 0 3 3"/></svg>
  </button>
  <button class="tool toggle deps-only" data-cmd="toggle-ext" data-tip="Externí knihovny  E">
    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3 4 7.5v9L12 21l8-4.5v-9z"/><path d="M4 7.5 12 12l8-4.5M12 12v9"/></svg>
  </button>
</div>

<div id="minimap" class="panel needs-data">
  <canvas width="220" height="140"></canvas>
  <div class="zoom-ctl">
    <button data-zoom="out" title="Oddálit (Ctrl −)">−</button>
    <button data-zoom="reset" id="zoom-label" title="Zobrazit 100 % (Ctrl 0)">100 %</button>
    <button data-zoom="in" title="Přiblížit (Ctrl +)">+</button>
    <button data-zoom="fit" title="Zobrazit vše (Shift 1)">Vše</button>
  </div>
</div>

<div id="tooltip" hidden></div>
<div id="toast"></div>

<dialog id="start-dialog">
  <form id="start-form" method="dialog">
    <div class="sd-head"><span class="logo lg"></span><div><h2>Analyzovat repozitář</h2><p>codeBoard repozitář stáhne, projde importy ve zdrojových souborech a nakreslí z nich architekturu.</p></div></div>
    <label class="field">
      <span>Adresa Git repozitáře</span>
      <input id="sd-url" name="url" type="text" placeholder="https://github.com/vlastnik/projekt" required spellcheck="false" autocomplete="url">
    </label>
    <details class="sd-more">
      <summary>Větev a soukromé repozitáře</summary>
      <label class="field">
        <span>Větev <small>(nepovinné, jinak výchozí)</small></span>
        <input id="sd-branch" name="branch" type="text" placeholder="main" spellcheck="false">
      </label>
      <p class="hint">Analyzovat jde jen veřejné repozitáře.</p>
    </details>
    <p id="sd-error" class="sd-error" hidden></p>
    <div class="sd-actions">
      <span id="sd-progress" class="sd-progress" hidden><span class="spinner"></span><span id="sd-progress-text">Stahuji repozitář…</span></span>
      <button type="button" class="btn" id="sd-cancel">Zrušit</button>
      <button type="submit" class="btn btn-primary" id="sd-submit">Analyzovat</button>
    </div>
    <p class="hint langs">JavaScript · TypeScript · Python · PHP · Java · Kotlin · C# · Go · Rust · Ruby · C/C++ · Dart</p>
  </form>
  <div id="sd-recent-wrap" hidden>
    <div class="sd-recent-title">Nedávné analýzy</div>
    <div id="sd-recent"></div>
  </div>
</dialog>

<script src="/assets/app.js?v=<?= $v('app.js') ?>"></script>
<script src="/assets/code.js?v=<?= $v('code.js') ?>"></script>
</body>
</html>
