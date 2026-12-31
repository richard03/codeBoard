<?php
declare(strict_types=1);
require_once __DIR__ . '/store.php';
require_once __DIR__ . '/sources.php';

/*
 * Architecture model on top of a stored analysis, for the MCP server: modules (folded directories at a chosen
 * depth), their roles and dependencies, drill-down into folders, files and functions, and a heuristic
 * assessment of architecture quality (cycles, layering, coupling, size, tests, documentation).
 * Roles follow the same rules as the web app (public/assets/app.js, roleOf).
 */

const ARCH_ROLE_NAMES = [
    'entry' => 'entry point', 'ui' => 'presentation / UI', 'api' => 'API / interface', 'domain' => 'logic / services',
    'data' => 'data / persistence', 'infra' => 'infrastructure', 'util' => 'shared / utilities', 'test' => 'tests', 'none' => 'other',
];
const ARCH_ROLE_WORDS = [
    'ui' => 'components component views view pages page screens screen ui widgets widget templates template layouts layout frontend client web www static assets styles presentation presenters presenter themes theme gui renderer render frontend-app',
    'api' => 'api apis routes route router routers controllers controller handlers handler endpoints endpoint resolvers graphql rest http server grpc rpc middleware middlewares cmd cli commands command webhooks',
    'domain' => 'services service domain domains usecases use_cases usecase core business application app logic features feature modules module internal engine workflows jobs workers tasks',
    'data' => 'models model entities entity db database repositories repository repos dao schema schemas migrations migration store stores persistence orm data storage prisma sql state reducers slices queries dto dtos',
    'infra' => 'infra infrastructure adapters adapter clients client integrations integration config configs configuration settings deploy deployment docker scripts build ci k8s bin providers provider platform devops',
    'util' => 'utils util utilities helpers helper lib libs common shared pkg support hooks types typings constants i18n locales locale tools toolkit extensions',
];
const ARCH_ENTRY_FILES = '~^(main|index|app|server|program|startup|bootstrap|manage|wsgi|asgi|cli|__main__|lib|mod)\.[a-z]+$~i';
const ARCH_TEST_DIR = '~(^|/)(tests?|__tests__|spec|specs|e2e|testing|fixtures)(/|$)~i';
/** Code that is not part of the product: examples, scripts, tools, docs (consumers of the product code). */
const ARCH_AUX = '~(^|/)(examples?|samples?|demos?|scripts?|tools|benchmarks?|bench|docs?|playground|sandbox)(/|$)~i';
/** Vendored third-party code and generated code: not judged at all. */
const ARCH_VENDOR = '~(^|/)(thirdparty|third[_-]party|vendors?|external|extern|deps|node_modules|bower_components|generated)(/|$)|\.generated\.|\.g\.[a-z]+$|\.pb\.[a-z]+$|_pb2\.py$~i';
/** Files that re-export a package (barrels); many imports are their purpose. */
const ARCH_BARREL = '~(^|/)(index\.(m?js|cjs|jsx?|tsx?)|__init__\.py|mod\.rs|lib\.rs)$~';
/** Diagram order: presentation on top, data at the bottom. */
const ARCH_TIER = ['entry' => 0, 'test' => 0, 'ui' => 0, 'api' => 1, 'data' => 3];
/** Allowed direction of dependencies: a role may depend only on roles with a higher rank. */
const ARCH_RANK = ['ui' => 0, 'api' => 1, 'domain' => 2, 'data' => 3, 'util' => 4];

const ARCH_BIG_FILE = 800;        // lines
const ARCH_LONG_FN = 100;         // lines
const ARCH_GOD_CLASS = 40;        // methods
const ARCH_HIGH_FANOUT = 15;      // distinct internal files imported

final class Arch {
    public string $id;
    public array $A;
    /** @var array<int,array> */ public array $files;
    public string $root = '';
    /** @var array<string,int[]> */ public array $dirFiles = [];
    /** @var array<string,array<string,true>> */ public array $dirKids = [];
    /** @var array<string,int> */ public array $fdepth = [];
    /** @var array<string,int> */ public array $byPath = [];
    /** @var array<int,array<int,int>> file → file → import count */ public array $out = [];
    /** @var array<int,array<int,int>> */ public array $in = [];
    /** @var array<int,array<string,int>> file → directory (package import) → count */ public array $dirOut = [];
    /** @var array<int,string[]> */ public array $ext = [];
    /** @var array<int,int[]> file → function ids */ public array $fileFns = [];
    /** @var array<int,array<int,int>> */ public array $callOut = [];
    /** @var array<int,array<int,int>> */ public array $callIn = [];
    public array $roleCache = [];
}

function arch_dir(string $p): string { $d = dirname($p); return $d === '.' ? '' : $d; }

/** Loads an analysis by id, or by the repository URL it was made from. */
function arch_load(string $ref): Arch {
    static $cache = [];
    $id = arch_resolve_id($ref);
    if (isset($cache[$id])) return $cache[$id];
    $raw = store_load_raw($id);
    if ($raw === null) throw new InvalidArgumentException("Analysis '$ref' does not exist. Use list_analyses, or analyze_repository first.");
    $A = json_decode($raw, true, 512, JSON_INVALID_UTF8_SUBSTITUTE);
    if (!is_array($A) || !isset($A['files'])) throw new RuntimeException("Analysis '$id' is damaged; analyse the repository again.");

    $a = new Arch();
    $a->id = $id;
    $a->A = $A;
    $a->files = $A['files'];
    foreach ($a->files as $i => $f) {
        $a->byPath[$f['path']] = $i;
        $d = arch_dir($f['path']);
        $a->dirFiles[$d][] = $i;
        $a->dirKids[$d] ??= [];
        for (; $d !== ''; $d = $p) {
            $p = arch_dir($d);
            if (isset($a->dirKids[$p][$d])) break;
            $a->dirKids[$p][$d] = true;
            $a->dirKids[$d] ??= [];
        }
    }
    // Effective root: skip directories that only wrap one other directory ("src/main/java/org/acme").
    $r = '';
    while (empty($a->dirFiles[$r]) && count($a->dirKids[$r] ?? []) === 1) $r = array_key_first($a->dirKids[$r]);
    $a->root = $r;
    // Folded depth: a directory with a single subdirectory and no files is one node with that subdirectory.
    $a->fdepth[$r] = 0;
    $queue = [$r];
    while ($queue) {
        $d = array_shift($queue);
        $pass = $d !== $r && empty($a->dirFiles[$d]) && count($a->dirKids[$d]) === 1;
        foreach ($a->dirKids[$d] as $c => $_) {
            $a->fdepth[$c] = $a->fdepth[$d] + ($pass ? 0 : 1);
            $queue[] = $c;
        }
    }

    foreach ($A['edges'] ?? [] as [$from, $to, $n]) {
        if (is_int($to)) {
            if ($to === $from || !isset($a->files[$to])) continue;
            $a->out[$from][$to] = ($a->out[$from][$to] ?? 0) + $n;
            $a->in[$to][$from] = ($a->in[$to][$from] ?? 0) + $n;
        } else {
            $a->dirOut[$from][$to] = ($a->dirOut[$from][$to] ?? 0) + $n;
        }
    }
    foreach ($A['externals'] ?? [] as $x) foreach ($x['files'] as $fi) $a->ext[$fi][] = $x['name'];
    foreach ($A['functions'] ?? [] as $k => $fn) $a->fileFns[$fn[0]][] = $k;
    foreach ($A['calls'] ?? [] as [$from, $to, $n]) {
        $a->callOut[$from][$to] = $n;
        $a->callIn[$to][$from] = $n;
    }
    return $cache[$id] = $a;
}

function arch_resolve_id(string $ref): string {
    $ref = trim($ref);
    if (store_valid_id($ref)) return $ref;
    if (preg_match('~^https://codeboard[^/]*/r/([A-Za-z0-9]{12})~i', $ref, $m) || preg_match('~/r/([A-Za-z0-9]{12})/?$~', $ref, $m)) return $m[1];
    // A repository URL: the id of its analysis on the default branch, or of the newest one with that URL.
    $norm = strtolower(preg_replace(['~^(https?://)?~i', '~\.git$~', '~/+$~'], ['', '', ''], $ref));
    if (preg_match('~^[\w.-]+/[\w.-]+$~', $norm)) $norm = 'github.com/' . $norm;
    $id = store_id('https://' . $norm, null);
    if (store_load_raw($id) !== null) return $id;
    foreach (store_list(1000) as $s) {
        if (strtolower(preg_replace('~^https://~', '', $s['url'])) === $norm) return $s['id'];
    }
    throw new InvalidArgumentException("No analysis found for '$ref'. Use list_analyses, or analyze_repository first.");
}

/* ---------- Paths, modules, roles ---------- */

function arch_rel(Arch $a, string $d): string {
    if ($a->root === '') return $d;
    if ($d === $a->root) return '';
    return str_starts_with($d, $a->root . '/') ? substr($d, strlen($a->root) + 1) : $d;
}

/** The module (folded directory at depth ≤ $level) a directory belongs to. */
function arch_module_of_dir(Arch $a, string $d, int $level): string {
    $best = $a->root;
    for ($x = $d; ; $x = arch_dir($x)) {
        if (isset($a->fdepth[$x]) && $a->fdepth[$x] <= $level) { $best = $x; break; }
        if ($x === '' || $x === $a->root) break;
    }
    return $best;
}

function arch_module_of_file(Arch $a, int $i, int $level): string {
    return arch_module_of_dir($a, arch_dir($a->files[$i]['path']), $level);
}

function arch_module_label(Arch $a, string $m): string { return $m === '' ? '(root)' : $m; }

function arch_dir_role(Arch $a, string $d): string {
    if (isset($a->roleCache["d:$d"])) return $a->roleCache["d:$d"];
    static $wordRole = null;
    if ($wordRole === null) {
        $wordRole = [];
        foreach (ARCH_ROLE_WORDS as $r => $words) foreach (explode(' ', $words) as $w) $wordRole[$w] ??= $r;
    }
    $role = 'none';
    if ($d !== '' && preg_match(ARCH_TEST_DIR, $d)) $role = 'test';
    else {
        $rel = arch_rel($a, $d);
        if ($rel === '') $rel = $d;   // the root's own name still says something ("src/server")
        foreach (array_reverse(explode('/', strtolower($rel))) as $s) {
            $s = ltrim($s, '@_.');
            if (isset($wordRole[$s])) { $role = $wordRole[$s]; break; }
        }
    }
    return $a->roleCache["d:$d"] = $role;
}

function arch_file_role(Arch $a, int $i): string {
    if (isset($a->roleCache[$i])) return $a->roleCache[$i];
    $f = $a->files[$i];
    $name = basename($f['path']);
    $d = arch_dir($f['path']);
    if (!empty($f['test'])) $role = 'test';
    elseif (($a->fdepth[$d] ?? 0) <= 2 && preg_match(ARCH_ENTRY_FILES, $name)) $role = 'entry';
    elseif (preg_match('~(controller|handler|route|router|endpoint|resolver|api)s?$|(service|usecase|manager|interactor)s?$|(model|entity|repository|repo|dao|schema|migration|store|query|dto)s?$|(component|view|page|screen|widget|layout|presenter|template)s?$|(config|settings|client|adapter|provider)s?$|(util|utils|helper|helpers|constants|types)$~',
        strtolower(preg_replace('~\.[^.]+$~', '', $name)), $m)) {
        $role = ($m[1] ?? '') !== '' ? 'api' : (($m[2] ?? '') !== '' ? 'domain' : (($m[3] ?? '') !== '' ? 'data'
            : (($m[4] ?? '') !== '' ? 'ui' : (($m[5] ?? '') !== '' ? 'infra' : 'util'))));
    } else $role = arch_dir_role($a, $d);
    return $a->roleCache[$i] = $role;
}

/** Module role: the directory's own role, or the role most of its code (by lines) has. */
function arch_module_role(Arch $a, string $m, array $fileIdx): string {
    $r = arch_dir_role($a, $m);
    if ($r !== 'none' && $m !== $a->root) return $r;
    $w = [];
    foreach ($fileIdx as $i) {
        $fr = arch_file_role($a, $i);
        if ($fr !== 'none' && $fr !== 'entry') $w[$fr] = ($w[$fr] ?? 0) + max(1, $a->files[$i]['lines']);
    }
    if (!$w) return $m === $a->root && $r !== 'none' ? $r : (array_filter($fileIdx, fn($i) => arch_file_role($a, $i) === 'entry') ? 'entry' : 'none');
    arsort($w);
    return (string)array_key_first($w);
}

/** Module level giving a readable number of modules (6–40) for the production code. */
function arch_auto_level(Arch $a): int {
    $prod = array_keys(array_filter($a->files, fn($f) => empty($f['test'])));
    if (!$prod) $prod = array_keys($a->files);
    $prev = 1;
    for ($l = 1; $l <= 8; $l++) {
        $mods = [];
        foreach ($prod as $i) $mods[arch_module_of_file($a, $i, $l)] = true;
        $n = count($mods);
        if ($n > 40) return $prev;
        if ($n >= 6) return $l;
        $prev = $l;
    }
    return $prev;
}

/**
 * Modules at $level with files, lines and dependencies between them.
 * Returns [modules => [m => [...]], edges => ["a|b" => [imports, filePairs]], fileModule => [i => m]].
 */
function arch_modules(Arch $a, int $level): array {
    $fm = [];
    $mods = [];
    foreach ($a->files as $i => $f) {
        $m = arch_module_of_file($a, $i, $level);
        $fm[$i] = $m;
        $mods[$m] ??= ['files' => [], 'lines' => 0, 'tests' => 0];
        $mods[$m]['files'][] = $i;
        $mods[$m]['lines'] += $f['lines'];
        if (!empty($f['test'])) $mods[$m]['tests']++;
    }
    $edges = [];
    foreach ($a->out as $from => $tos) foreach ($tos as $to => $n) {
        $ma = $fm[$from]; $mb = $fm[$to];
        if ($ma === $mb) continue;
        $k = "$ma|$mb";
        $edges[$k] ??= [0, 0];
        $edges[$k][0] += $n;
        $edges[$k][1]++;
    }
    foreach ($a->dirOut as $from => $dirs) foreach ($dirs as $d => $n) {
        if (!isset($a->fdepth[$d])) continue;
        $ma = $fm[$from]; $mb = arch_module_of_dir($a, $d, $level);
        if ($ma === $mb || !isset($mods[$mb])) continue;
        $k = "$ma|$mb";
        $edges[$k] ??= [0, 0];
        $edges[$k][0] += $n;
        $edges[$k][1]++;
    }
    foreach ($mods as $m => &$x) {
        $x['role'] = arch_module_role($a, $m, $x['files']);
        $x['named'] = $m !== $a->root && arch_dir_role($a, $m) !== 'none';   // role from the folder name, not guessed from content
        $x['ce'] = 0; $x['ca'] = 0;
    }
    unset($x);
    foreach ($edges as $k => $_) {
        [$ma, $mb] = explode('|', $k, 2);
        $mods[$ma]['ce']++;
        $mods[$mb]['ca']++;
    }
    return ['modules' => $mods, 'edges' => $edges, 'fileModule' => $fm];
}

function arch_level_arg(Arch $a, mixed $level): int {
    if ($level === null || $level === '' || $level === 'auto') return arch_auto_level($a);
    return max(1, min(10, (int)$level));
}

/* ---------- Graph helpers ---------- */

/**
 * Strongly connected components with more than one node (= dependency cycles), iterative Tarjan.
 * @param array<int|string,array<int|string,mixed>> $adj
 * @return list<list<int|string>>
 */
function arch_cycles(array $adj): array {
    $index = []; $low = []; $on = []; $stack = []; $out = []; $n = 0;
    $nodes = array_keys($adj);
    foreach ($adj as $tos) foreach ($tos as $t => $_) $nodes[] = $t;
    foreach (array_unique($nodes, SORT_REGULAR) as $s) {
        if (isset($index[$s])) continue;
        $work = [[$s, array_keys($adj[$s] ?? []), 0]];
        $index[$s] = $low[$s] = $n++; $stack[] = $s; $on[$s] = true;
        while ($work) {
            $top = &$work[count($work) - 1];
            [$v, $succ, $pos] = $top;
            if ($pos < count($succ)) {
                $top[2]++;
                $w = $succ[$pos];
                unset($top);
                if (!isset($index[$w])) {
                    $index[$w] = $low[$w] = $n++; $stack[] = $w; $on[$w] = true;
                    $work[] = [$w, array_keys($adj[$w] ?? []), 0];
                } elseif (!empty($on[$w])) {
                    $low[$v] = min($low[$v], $index[$w]);
                }
                continue;
            }
            unset($top);
            array_pop($work);
            if ($work) { $p = $work[count($work) - 1][0]; $low[$p] = min($low[$p], $low[$v]); }
            if ($low[$v] === $index[$v]) {
                $comp = [];
                do { $w = array_pop($stack); $on[$w] = false; $comp[] = $w; } while ($w !== $v);
                if (count($comp) > 1) $out[] = $comp;
            }
        }
    }
    usort($out, fn($x, $y) => count($y) <=> count($x));
    return $out;
}

/** One concrete cycle inside a component, as a readable path "a → b → a" (BFS from its first node). */
function arch_cycle_path(array $adj, array $comp, callable $label): string {
    $in = array_flip(array_map('strval', $comp));
    $s = $comp[0];
    $prev = [(string)$s => null];
    $q = [$s];
    while ($q) {
        $v = array_shift($q);
        foreach ($adj[$v] ?? [] as $w => $_) {
            if (!isset($in[(string)$w])) continue;
            if ((string)$w === (string)$s) {
                $path = [];
                for ($x = $v; $x !== null; $x = $prev[(string)$x]) $path[] = $label($x);
                $path = array_reverse($path);
                $path[] = $label($s);
                return implode(' → ', $path);
            }
            if (!array_key_exists((string)$w, $prev)) { $prev[(string)$w] = $v; $q[] = $w; }
        }
    }
    return implode(' → ', array_map($label, $comp));
}

/* ---------- Tools ---------- */

function arch_repo_summary(Arch $a): array {
    $A = $a->A;
    return [
        'analysis' => $a->id,
        'repository' => $A['repo'] ?? [],
        'stats' => array_diff_key($A['stats'] ?? [], ['seconds' => 1]),
        'technologies' => $A['tech'] ?? [],
        'warnings' => $A['warnings'] ?? [],
    ];
}

function arch_overview(string $ref, mixed $level = null): array {
    $a = arch_load($ref);
    $lvl = arch_level_arg($a, $level);
    ['modules' => $mods, 'edges' => $edges] = arch_modules($a, $lvl);
    $deps = [];
    foreach ($edges as $k => [$n, $pairs]) {
        [$ma, $mb] = explode('|', $k, 2);
        $deps[$ma][] = ['module' => arch_module_label($a, $mb), 'imports' => $n];
    }
    $docs = $a->A['dirDocs'] ?? [];
    $list = [];
    foreach ($mods as $m => $x) {
        $d = $deps[$m] ?? [];
        usort($d, fn($p, $q) => $q['imports'] <=> $p['imports']);
        $extN = [];
        foreach ($x['files'] as $i) foreach ($a->ext[$i] ?? [] as $e) $extN[$e] = ($extN[$e] ?? 0) + 1;
        arsort($extN);
        $item = [
            'module' => arch_module_label($a, $m),
            'role' => $x['role'],
            'files' => count($x['files']),
            'lines' => $x['lines'],
        ];
        if ($x['tests']) $item['testFiles'] = $x['tests'];
        if (!empty($docs[$m])) $item['doc'] = mb_strimwidth((string)$docs[$m], 0, 240, '…');
        $item['usedByModules'] = $x['ca'];
        $item['instability'] = $x['ca'] + $x['ce'] ? round($x['ce'] / ($x['ca'] + $x['ce']), 2) : null;
        $item['dependsOn'] = $d;
        if ($extN) $item['externalLibraries'] = array_slice(array_keys($extN), 0, 8);
        $list[] = $item;
    }
    usort($list, fn($p, $q) => (ARCH_TIER[$p['role']] ?? 2) <=> (ARCH_TIER[$q['role']] ?? 2) ?: $q['lines'] <=> $p['lines']);
    $total = count($list);
    $entry = [];
    foreach ($a->files as $i => $f) if (arch_file_role($a, $i) === 'entry') $entry[] = $f['path'];
    $ext = array_map(fn($x) => ['name' => $x['name'], 'ecosystem' => $x['eco'], 'usedInFiles' => count($x['files'])], array_slice($a->A['externals'] ?? [], 0, 25));

    return arch_repo_summary($a) + [
        'root' => $a->root === '' ? '(repository root)' : $a->root,
        'moduleLevel' => $lvl,
        'moduleCount' => $total,
        'modules' => array_slice($list, 0, 80),
        'modulesOmitted' => max(0, $total - 80),
        'entryPoints' => array_slice($entry, 0, 20),
        'externalLibraries' => $ext,
        'externalLibraryCount' => count($a->A['externals'] ?? []),
        'notes' => [
            'Modules are folders at folded depth ' . $lvl . ' below the root (single-child folder chains count as one level). Pass level for a finer or coarser view.',
            'Roles are guessed from folder and file names: ' . implode(', ', array_map(fn($k, $v) => "$k = $v", array_keys(ARCH_ROLE_NAMES), ARCH_ROLE_NAMES)) . '.',
            'instability = outgoing / (incoming + outgoing) module dependencies: 0 = stable (many depend on it), 1 = unstable.',
            'Drill down with get_module (a folder or file path), get_call_graph and get_source.',
        ],
    ];
}

function arch_find_path(Arch $a, string $path): array {
    $p = trim(str_replace('\\', '/', $path));
    $p = preg_replace('~^(\./|/)+~', '', $p);
    $p = rtrim($p, '/');
    if ($p === '' || $p === '.' || $p === '(root)') return ['dir', $a->root];
    if (isset($a->byPath[$p])) return ['file', $a->byPath[$p]];
    if (isset($a->dirKids[$p])) return ['dir', $p];
    if ($a->root !== '') {
        $q = $a->root . '/' . $p;
        if (isset($a->byPath[$q])) return ['file', $a->byPath[$q]];
        if (isset($a->dirKids[$q])) return ['dir', $q];
    }
    // A unique suffix match ("UserService.java", "models/user.py").
    $hits = array_values(array_filter(array_keys($a->byPath), fn($x) => $x === $p || str_ends_with($x, '/' . $p)));
    if (count($hits) === 1) return ['file', $a->byPath[$hits[0]]];
    if ($hits) throw new InvalidArgumentException("Path '$path' is ambiguous: " . implode(', ', array_slice($hits, 0, 10)));
    throw new InvalidArgumentException("Path '$path' is not a source file or folder of this analysis.");
}

function arch_fn_label(Arch $a, int $k, bool $withFile = true): string {
    [$fi, $name, $cls] = $a->A['functions'][$k];
    $n = ($cls !== null ? "$cls." : '') . $name;
    return $withFile ? $a->files[$fi]['path'] . ':' . $n : $n;
}

function arch_module_detail(string $ref, string $path): array {
    $a = arch_load($ref);
    [$kind, $x] = arch_find_path($a, $path);
    if ($kind === 'file') {
        $i = $x;
        $f = $a->files[$i];
        $imports = array_map(fn($t) => $a->files[$t]['path'], array_keys($a->out[$i] ?? []));
        $by = array_map(fn($t) => $a->files[$t]['path'], array_keys($a->in[$i] ?? []));
        $fns = [];
        foreach ($a->fileFns[$i] ?? [] as $k) {
            [, , , $line, $lines] = $a->A['functions'][$k];
            $doc = $a->A['functions'][$k][5] ?? null;   // older analyses have no function comments
            $e = ['function' => arch_fn_label($a, $k, false), 'line' => $line, 'lines' => $lines,
                'calls' => count($a->callOut[$k] ?? []), 'calledBy' => count($a->callIn[$k] ?? [])];
            if ($doc) $e['doc'] = mb_strimwidth((string)$doc, 0, 200, '…');
            $fns[] = $e;
        }
        return [
            'analysis' => $a->id,
            'kind' => 'file',
            'path' => $f['path'],
            'language' => $f['lang'],
            'lines' => $f['lines'],
            'role' => arch_file_role($a, $i),
            'test' => !empty($f['test']),
            'doc' => $f['doc'] ?? null,
            'imports' => array_slice($imports, 0, 100),
            'importsCount' => count($imports),
            'packageImports' => array_keys($a->dirOut[$i] ?? []),
            'importedBy' => array_slice($by, 0, 100),
            'importedByCount' => count($by),
            'externalLibraries' => $a->ext[$i] ?? [],
            'functions' => array_slice($fns, 0, 150),
            'functionCount' => count($fns),
            'sourceAvailable' => sources_get($a->id, $i) !== null,
        ];
    }

    $d = $x;
    $inside = fn(int $i) => $d === '' || str_starts_with($a->files[$i]['path'], $d . '/');
    $files = []; $lines = 0; $members = [];
    foreach ($a->files as $i => $f) if ($inside($i)) { $members[$i] = true; $lines += $f['lines']; }
    foreach ($a->dirFiles[$d] ?? [] as $i) {
        $f = $a->files[$i];
        $e = ['path' => $f['path'], 'lines' => $f['lines'], 'role' => arch_file_role($a, $i)];
        if (!empty($f['test'])) $e['test'] = true;
        if (!empty($f['doc'])) $e['doc'] = mb_strimwidth((string)$f['doc'], 0, 160, '…');
        $e['imports'] = count($a->out[$i] ?? []);
        $e['importedBy'] = count($a->in[$i] ?? []);
        $files[] = $e;
    }
    $subs = [];
    foreach ($a->dirKids[$d] ?? [] as $c => $_) {
        $end = $c;   // follow a folded chain to the folder that holds something
        while (empty($a->dirFiles[$end]) && count($a->dirKids[$end]) === 1) $end = array_key_first($a->dirKids[$end]);
        $n = 0; $l = 0; $idx = [];
        foreach ($members as $i => $_) if (str_starts_with($a->files[$i]['path'], $c . '/')) { $n++; $l += $a->files[$i]['lines']; $idx[] = $i; }
        $subs[] = ['folder' => $end, 'files' => $n, 'lines' => $l, 'role' => arch_module_role($a, $end, $idx)];
    }
    usort($subs, fn($p, $q) => $q['lines'] <=> $p['lines']);
    // Dependencies crossing the folder boundary, grouped by the folder of the other file.
    $outDeps = []; $inDeps = [];
    foreach ($members as $i => $_) {
        foreach ($a->out[$i] ?? [] as $t => $n) if (!isset($members[$t])) { $k = arch_dir($a->files[$t]['path']); $outDeps[$k] = ($outDeps[$k] ?? 0) + $n; }
        foreach ($a->in[$i] ?? [] as $t => $n) if (!isset($members[$t])) { $k = arch_dir($a->files[$t]['path']); $inDeps[$k] = ($inDeps[$k] ?? 0) + $n; }
    }
    arsort($outDeps); arsort($inDeps);
    $fmt = fn(array $m) => array_map(fn($k, $n) => ['folder' => $k === '' ? '(root)' : $k, 'imports' => $n], array_keys($m), $m);
    $docs = $a->A['dirDocs'] ?? [];
    return [
        'analysis' => $a->id,
        'kind' => 'folder',
        'path' => $d === '' ? '(root)' : $d,
        'role' => $d === $a->root ? null : arch_module_role($a, $d, array_keys($members)),
        'doc' => $docs[$d] ?? null,
        'totalFiles' => count($members),
        'totalLines' => $lines,
        'subfolders' => array_slice($subs, 0, 60),
        'files' => array_slice($files, 0, 150),
        'filesOmitted' => max(0, count($files) - 150),
        'dependsOnFolders' => array_slice($fmt($outDeps), 0, 40),
        'usedByFolders' => array_slice($fmt($inDeps), 0, 40),
    ];
}

function arch_call_graph(string $ref, string $path, ?string $function = null): array {
    $a = arch_load($ref);
    [$kind, $i] = arch_find_path($a, $path);
    if ($kind !== 'file') throw new InvalidArgumentException('get_call_graph needs a file path; use get_module for folders.');
    $ks = $a->fileFns[$i] ?? [];
    if ($function !== null && trim($function) !== '') {
        $q = strtolower(trim($function, " ()"));
        $ks = array_values(array_filter($ks, fn($k) => strtolower($a->A['functions'][$k][1]) === $q || strtolower(arch_fn_label($a, $k, false)) === $q));
        if (!$ks) throw new InvalidArgumentException("Function '$function' is not defined in {$a->files[$i]['path']}.");
    }
    $out = [];
    foreach (array_slice($ks, 0, 80) as $k) {
        $fn = $a->A['functions'][$k];
        $calls = $a->callOut[$k] ?? []; arsort($calls);
        $by = $a->callIn[$k] ?? []; arsort($by);
        $out[] = [
            'function' => arch_fn_label($a, $k, false),
            'line' => $fn[3],
            'lines' => $fn[4],
            'calls' => array_map(fn($t) => arch_fn_label($a, $t), array_slice(array_keys($calls), 0, 60)),
            'calledBy' => array_map(fn($t) => arch_fn_label($a, $t), array_slice(array_keys($by), 0, 60)),
        ];
    }
    return [
        'analysis' => $a->id,
        'file' => $a->files[$i]['path'],
        'functions' => $out,
        'functionCount' => count($ks),
        'note' => 'Calls are resolved statically by name (same class, same file, imported files, same package); dynamic calls and callbacks may be missing. "‹modul›" is the file\'s top-level code.',
    ];
}

function arch_search(string $ref, string $query, int $limit = 40): array {
    $a = arch_load($ref);
    $q = mb_strtolower(trim($query));
    if ($q === '') throw new InvalidArgumentException('Empty query.');
    $limit = max(1, min(200, $limit));
    $hits = [];
    foreach ($a->files as $i => $f) {
        if (str_contains(mb_strtolower($f['path']), $q)) $hits[] = ['kind' => 'file', 'path' => $f['path'], 'match' => 'path', 'score' => 3];
        elseif (!empty($f['doc']) && str_contains(mb_strtolower((string)$f['doc']), $q)) $hits[] = ['kind' => 'file', 'path' => $f['path'], 'match' => 'doc', 'doc' => mb_strimwidth((string)$f['doc'], 0, 160, '…'), 'score' => 1];
    }
    foreach ($a->A['functions'] ?? [] as $k => $fn) {
        $label = arch_fn_label($a, $k, false);
        if (str_contains(mb_strtolower($label), $q)) $hits[] = ['kind' => 'function', 'path' => $a->files[$fn[0]]['path'], 'function' => $label, 'line' => $fn[3], 'match' => 'name', 'score' => mb_strtolower($fn[1]) === $q ? 4 : 2];
        elseif (!empty($fn[5]) && str_contains(mb_strtolower((string)$fn[5]), $q)) $hits[] = ['kind' => 'function', 'path' => $a->files[$fn[0]]['path'], 'function' => $label, 'line' => $fn[3], 'match' => 'doc', 'score' => 1];
    }
    foreach ($a->A['dirDocs'] ?? [] as $d => $doc) {
        if (str_contains(mb_strtolower((string)$doc), $q)) $hits[] = ['kind' => 'folder', 'path' => $d === '' ? '(root)' : $d, 'match' => 'doc', 'doc' => mb_strimwidth((string)$doc, 0, 160, '…'), 'score' => 1];
    }
    usort($hits, fn($x, $y) => $y['score'] <=> $x['score']);
    $total = count($hits);
    return ['analysis' => $a->id, 'query' => $query, 'total' => $total,
        'results' => array_map(fn($h) => array_diff_key($h, ['score' => 1]), array_slice($hits, 0, $limit))];
}

function arch_source(string $ref, string $path, ?int $start = null, ?int $end = null): array {
    $a = arch_load($ref);
    [$kind, $i] = arch_find_path($a, $path);
    if ($kind !== 'file') throw new InvalidArgumentException('get_source needs a file path.');
    $text = sources_get($a->id, $i);
    if ($text === null) throw new InvalidArgumentException('The source of this file is not stored. Analyse the repository again (analyze_repository with force=true).');
    $lines = preg_split('~\r\n|\n|\r~', $text);
    $n = count($lines);
    $s = max(1, $start ?? 1);
    $e = min($n, $end ?? ($s + 399));
    if ($e - $s > 999) $e = $s + 999;
    $out = [];
    for ($l = $s; $l <= $e; $l++) $out[] = str_pad((string)$l, 5, ' ', STR_PAD_LEFT) . '  ' . $lines[$l - 1];
    return ['analysis' => $a->id, 'path' => $a->files[$i]['path'], 'language' => $a->files[$i]['lang'],
        'totalLines' => $n, 'from' => $s, 'to' => $e, 'more' => $e < $n, 'source' => implode("\n", $out)];
}

/* ---------- Assessment ---------- */

function arch_assess(string $ref, mixed $level = null): array {
    $a = arch_load($ref);
    $lvl = arch_level_arg($a, $level);
    ['modules' => $mods, 'edges' => $medges, 'fileModule' => $fm] = arch_modules($a, $lvl);
    $kinds = [];
    foreach ($a->files as $i => $_) $kinds[$i] = arch_kind($a, $i);
    $prod = array_keys(array_filter($kinds, fn($k) => $k === 'prod'));
    $N = count($prod);
    $prodSet = array_flip($prod);
    $prodLines = array_sum(array_map(fn($i) => $a->files[$i]['lines'], $prod));
    $testLines = 0;
    foreach ($kinds as $i => $k) if ($k === 'test') $testLines += $a->files[$i]['lines'];
    $kindCount = array_count_values($kinds);
    $findings = [];
    $penalty = [];
    $plab = fn($i) => $a->files[$i]['path'];
    $mlab = fn($m) => arch_module_label($a, (string)$m);

    // Import graph between production files.
    $adj = [];
    $edgeCount = 0;
    foreach ($a->out as $from => $tos) {
        if (!isset($prodSet[$from])) continue;
        foreach ($tos as $to => $_) if (isset($prodSet[$to])) { $adj[$from][$to] = 1; $edgeCount++; }
    }
    $connected = [];
    foreach ($adj as $f => $tos) { $connected[$f] = true; foreach ($tos as $t => $_) $connected[$t] = true; }
    foreach ($prod as $i) if (!empty($a->dirOut[$i])) $connected[$i] = true;
    $resolved = $N ? count($connected) / $N : 0;

    // 1. Cycles
    $fileCycles = arch_cycles($adj);
    $inCycle = array_sum(array_map('count', $fileCycles));
    // Module graph from production imports only.
    $prodEdges = [];
    foreach ($adj as $f => $tos) foreach ($tos as $t => $_) if ($fm[$f] !== $fm[$t]) $prodEdges[$fm[$f] . '|' . $fm[$t]] = true;
    $madj = [];
    foreach ($prodEdges as $k => $_) {
        [$ma, $mb] = explode('|', $k, 2);
        $madj[$ma][$mb] = 1;
    }
    $modCycles = arch_cycles($madj);
    $p = min(25, (int)round(50 * ($N ? $inCycle / $N : 0)) + 4 * count($modCycles));
    if ($inCycle) $p = max($p, 3);
    $penalty['cycles'] = $p;
    if ($modCycles) {
        $findings[] = ['severity' => count($modCycles[0]) > 2 ? 'high' : 'medium', 'category' => 'cycles',
            'title' => count($modCycles) . ' cyclic dependency group(s) between modules',
            'detail' => 'Modules that depend on each other cannot be understood, tested or released separately. Break the cycle by moving the shared part down or by inverting a dependency (interface owned by the lower module).',
            'examples' => array_map(fn($c) => arch_cycle_path($madj, $c, $mlab), array_slice($modCycles, 0, 5))];
    }
    if ($fileCycles) {
        $findings[] = ['severity' => $inCycle > 0.15 * $N ? 'high' : ($inCycle > 0.05 * $N ? 'medium' : 'low'), 'category' => 'cycles',
            'title' => "$inCycle files (" . arch_pct($inCycle, $N) . ' of production code) are in import cycles; largest cycle has ' . count($fileCycles[0]) . ' files',
            'detail' => 'Circular imports between files usually mean responsibilities are not separated well.',
            'examples' => array_map(fn($c) => arch_cycle_path($adj, $c, $plab), array_slice($fileCycles, 0, 5))];
    }

    // 2. Layering: dependencies against the expected direction (UI → API → logic → data → utilities).
    $viol = []; $cross = 0; $toTests = [];
    foreach ($a->out as $from => $tos) {
        if (!isset($prodSet[$from])) continue;
        foreach ($tos as $to => $_) {
            if ($fm[$from] === $fm[$to]) continue;
            if ($kinds[$to] === 'test') { $toTests[] = $plab($from) . ' → ' . $plab($to); continue; }
            if (!isset($prodSet[$to])) continue;
            $cross++;
            $ma = $mods[$fm[$from]]; $mb = $mods[$fm[$to]];
            if (!$ma['named'] || !$mb['named']) continue;   // judge only roles that the folder names state
            $ra = $ma['role']; $rb = $mb['role'];
            if (isset(ARCH_RANK[$ra], ARCH_RANK[$rb]) && ARCH_RANK[$ra] > ARCH_RANK[$rb]) {
                $viol["$ra → $rb"][] = $plab($from) . ' → ' . $plab($to);
            }
        }
    }
    $vn = array_sum(array_map('count', $viol));
    $p = $cross ? min(20, (int)round(100 * $vn / $cross)) : 0;
    if ($vn) $p = max($p, 3);
    if ($toTests) $p = min(20, $p + 3);
    $penalty['layering'] = $p;
    if ($viol) {
        uasort($viol, fn($x, $y) => count($y) <=> count($x));
        $findings[] = ['severity' => $vn > 0.1 * max(1, $cross) ? 'high' : 'medium', 'category' => 'layering',
            'title' => "$vn imports go against the expected layer direction (" . arch_pct($vn, $cross) . ' of imports between modules)',
            'detail' => 'Expected direction: UI → API → logic/services → data → shared utilities. Lower layers depending on higher ones couple stable code to volatile code. Roles are inferred from names; verify that the roles are right before acting.',
            'examples' => array_merge(...array_map(fn($k, $v) => array_map(fn($e) => "[$k] $e", array_slice($v, 0, 3)), array_keys($viol), $viol))];
    }
    if ($toTests) {
        $findings[] = ['severity' => 'medium', 'category' => 'layering', 'title' => count($toTests) . ' production files import test code',
            'detail' => 'Production code should never depend on tests or test fixtures.', 'examples' => array_slice($toTests, 0, 8)];
    }

    // 3. Size and complexity
    $big = array_values(array_filter($prod, fn($i) => $a->files[$i]['lines'] > ARCH_BIG_FILE));
    usort($big, fn($x, $y) => $a->files[$y]['lines'] <=> $a->files[$x]['lines']);
    $fns = []; $methods = [];
    foreach ($a->A['functions'] ?? [] as $k => $fn) {
        if (!isset($prodSet[$fn[0]]) || $fn[1] === '‹modul›') continue;
        $fns[] = $k;
        if ($fn[2] !== null) $methods[$fn[0] . "\0" . $fn[2]] = ($methods[$fn[0] . "\0" . $fn[2]] ?? 0) + 1;
    }
    $long = array_values(array_filter($fns, fn($k) => $a->A['functions'][$k][4] > ARCH_LONG_FN));
    usort($long, fn($x, $y) => $a->A['functions'][$y][4] <=> $a->A['functions'][$x][4]);
    $god = array_filter($methods, fn($n) => $n > ARCH_GOD_CLASS);
    arsort($god);
    $p = (int)round(60 * ($N ? count($big) / $N : 0) + 100 * ($fns ? count($long) / count($fns) : 0) + 2 * count($god));
    $penalty['size'] = min(20, $p);
    if ($big) $findings[] = ['severity' => count($big) > 0.1 * $N ? 'high' : 'medium', 'category' => 'size',
        'title' => count($big) . ' production files have more than ' . ARCH_BIG_FILE . ' lines',
        'detail' => 'Very large files tend to mix several responsibilities; split them along the seams visible in get_call_graph.',
        'examples' => array_map(fn($i) => $plab($i) . ' (' . $a->files[$i]['lines'] . ' lines)', array_slice($big, 0, 8))];
    if ($long) $findings[] = ['severity' => count($long) > 0.05 * count($fns) ? 'medium' : 'low', 'category' => 'size',
        'title' => count($long) . ' functions have more than ' . ARCH_LONG_FN . ' lines (' . arch_pct(count($long), count($fns)) . ' of functions)',
        'detail' => 'Long functions are hard to test and reuse.',
        'examples' => array_map(fn($k) => arch_fn_label($a, $k) . ' (' . $a->A['functions'][$k][4] . ' lines, line ' . $a->A['functions'][$k][3] . ')', array_slice($long, 0, 8))];
    if ($god) $findings[] = ['severity' => 'medium', 'category' => 'size',
        'title' => count($god) . ' classes have more than ' . ARCH_GOD_CLASS . ' methods',
        'detail' => '"God classes" concentrate too much behaviour; look for groups of methods that work on separate data.',
        'examples' => array_map(fn($k, $n) => $a->files[(int)explode("\0", $k)[0]]['path'] . ': ' . explode("\0", $k)[1] . " ($n methods)", array_keys(array_slice($god, 0, 8, true)), array_slice($god, 0, 8, true))];

    // 4. Coupling: files that import very many others, and hubs that are both heavily used and heavy users.
    $fanOut = []; $fanIn = [];
    foreach ($adj as $f => $tos) { $fanOut[$f] = count($tos); foreach ($tos as $t => $_) $fanIn[$t] = ($fanIn[$t] ?? 0) + 1; }
    $barrel = fn($f) => (bool)preg_match(ARCH_BARREL, $a->files[$f]['path']);
    $highOut = array_filter($fanOut, fn($n, $f) => $n > ARCH_HIGH_FANOUT && !$barrel($f), ARRAY_FILTER_USE_BOTH);
    arsort($highOut);
    $hubMin = max(10, (int)ceil(0.1 * $N));
    $hubs = array_filter($fanIn, fn($n, $f) => $n >= $hubMin && ($fanOut[$f] ?? 0) >= 8 && !$barrel($f), ARRAY_FILTER_USE_BOTH);
    arsort($hubs);
    $penalty['coupling'] = min(15, (int)round(100 * ($N ? count($highOut) / $N : 0)) + 2 * count($hubs));
    if ($highOut) $findings[] = ['severity' => count($highOut) > 0.05 * $N ? 'medium' : 'low', 'category' => 'coupling',
        'title' => count($highOut) . ' files import more than ' . ARCH_HIGH_FANOUT . ' other project files',
        'detail' => 'High fan-out means a file knows about too much of the system; it changes whenever any of its dependencies changes.',
        'examples' => array_map(fn($f, $n) => $plab($f) . " ($n imports)", array_keys(array_slice($highOut, 0, 8, true)), array_slice($highOut, 0, 8, true))];
    if ($hubs) $findings[] = ['severity' => 'medium', 'category' => 'coupling',
        'title' => count($hubs) . ' hub files are both widely used and depend on much of the system',
        'detail' => 'A change in a hub ripples in both directions. Split it into a stable part (used by many) and the part that needs the other modules.',
        'examples' => array_map(fn($f, $n) => $plab($f) . " (used by $n, uses " . $fanOut[$f] . ')', array_keys(array_slice($hubs, 0, 8, true)), array_slice($hubs, 0, 8, true))];
    // Stable dependencies principle: depending on something less stable than yourself.
    $inst = [];
    foreach ($mods as $m => $x) $inst[$m] = $x['ca'] + $x['ce'] ? $x['ce'] / ($x['ca'] + $x['ce']) : 0.0;
    $sdp = [];
    foreach ($madj as $ma => $tos) foreach ($tos as $mb => $_) {
        if ($inst[$mb] > $inst[$ma] + 0.3 && $mods[$mb]['ca'] >= 1) $sdp[] = sprintf('%s (I=%.2f) → %s (I=%.2f)', $mlab($ma), $inst[$ma], $mlab($mb), $inst[$mb]);
    }
    if ($sdp) $findings[] = ['severity' => 'low', 'category' => 'coupling',
        'title' => count($sdp) . ' module dependencies point to a less stable module',
        'detail' => 'Stable dependencies principle: depend in the direction of stability (instability I = outgoing / all dependencies).',
        'examples' => array_slice($sdp, 0, 8)];

    // 5. Modularity
    $prodMods = [];
    foreach ($prod as $i) $prodMods[$fm[$i]] = ['lines' => ($prodMods[$fm[$i]]['lines'] ?? 0) + $a->files[$i]['lines']];
    $penalty['modularity'] = 0;
    if ($prodMods && $prodLines > 3000) {
        $maxM = null; $maxL = 0;
        foreach ($prodMods as $m => $x) if ($x['lines'] > $maxL) { $maxL = $x['lines']; $maxM = $m; }
        if (count($prodMods) === 1 && $N > 30) {
            $penalty['modularity'] = 5;
            $findings[] = ['severity' => 'medium', 'category' => 'modularity', 'title' => "All $N production files are in one module",
                'detail' => 'No folder structure separates the parts of the system; group files by feature or layer.', 'examples' => [$mlab($maxM)]];
        } elseif (count($prodMods) > 2 && $maxL > 0.6 * $prodLines) {
            $penalty['modularity'] = 4;
            $findings[] = ['severity' => 'low', 'category' => 'modularity', 'title' => $mlab($maxM) . ' holds ' . arch_pct($maxL, $prodLines) . ' of the production code',
                'detail' => 'One module dominates; look at it with get_module (or a deeper level) to see whether it should be split.', 'examples' => []];
        }
    }
    $orphans = array_values(array_filter($prod, fn($i) => !isset($connected[$i]) && arch_file_role($a, $i) !== 'entry' && $a->files[$i]['lines'] > 20
        && !in_array($a->files[$i]['lang'], ['sql', 'shell', 'css', 'scss', 'less', 'html'], true)));
    if ($N > 10 && $resolved >= 0.4 && count($orphans) > 0.1 * $N) $findings[] = ['severity' => 'low', 'category' => 'modularity',
        'title' => count($orphans) . ' production files neither import nor are imported by project files',
        'detail' => 'They may be dead code, scripts, or loaded dynamically (plugins, framework conventions). Check before deleting.',
        'examples' => array_map($plab, array_slice($orphans, 0, 8))];

    // 6. Tests
    $testFiles = $kindCount['test'] ?? 0;
    $ratio = $prodLines ? $testLines / $prodLines : 0;
    $penalty['tests'] = $testFiles === 0 ? 10 : ($ratio < 0.1 ? 6 : ($ratio < 0.3 ? 3 : 0));
    if ($penalty['tests']) $findings[] = ['severity' => $testFiles === 0 ? 'high' : 'medium', 'category' => 'tests',
        'title' => $testFiles === 0 ? 'No test files found' : 'Little test code: ' . round($ratio, 2) . ' lines of tests per line of production code',
        'detail' => 'Tests are recognised by path (test/, tests/, spec/, *_test.*, *.spec.*, …). Without tests, refactoring the architecture is risky.', 'examples' => []];

    // 7. Documentation
    $documented = count(array_filter($prod, fn($i) => !empty($a->files[$i]['doc'])));
    $docRatio = $N ? $documented / $N : 0;
    $docFns = count(array_filter($fns, fn($k) => !empty($a->A['functions'][$k][5])));
    $penalty['documentation'] = $docRatio < 0.1 ? 5 : ($docRatio < 0.3 ? 3 : ($docRatio < 0.5 ? 1 : 0));
    if ($penalty['documentation'] >= 3) $findings[] = ['severity' => 'low', 'category' => 'documentation',
        'title' => 'Only ' . arch_pct($documented, $N) . ' of production files have a header or class comment',
        'detail' => 'Short comments saying what a file or class is for make the architecture readable to people and agents.', 'examples' => []];

    $score = max(0, 100 - array_sum($penalty));
    $grade = $score >= 85 ? 'A' : ($score >= 70 ? 'B' : ($score >= 55 ? 'C' : ($score >= 40 ? 'D' : 'E')));
    $rank = ['high' => 0, 'medium' => 1, 'low' => 2];
    usort($findings, fn($x, $y) => $rank[$x['severity']] <=> $rank[$y['severity']]);

    $caveats = ['The score is a heuristic from static import and call analysis; use it to find places to look at, then confirm by reading code (get_module, get_call_graph, get_source).',
        'Only production code is judged: tests, auxiliary code (examples, scripts, tools, docs) and vendored or generated code (thirdparty/, vendor/, generated/, *.generated.*) are left out. Layer direction is judged only between modules whose folder names state their role.'];
    $langs = array_keys($a->A['stats']['languages'] ?? []);
    if (array_intersect($langs, ['python', 'typescript'])) $caveats[] = 'Python and TypeScript imports used only for type checking (if TYPE_CHECKING, import type) are counted like other imports, so some cycles may exist only for the type checker.';
    if ($N > 10 && $resolved < 0.4) $caveats[] = 'Only ' . arch_pct((int)round($resolved * $N), $N) . ' of production files have resolved imports to other project files (unsupported language, generated code or framework autoloading); cycle, layering and coupling results are incomplete.';
    if (!empty($a->A['warnings'])) $caveats = array_merge($caveats, $a->A['warnings']);

    $roles = [];
    foreach ($mods as $m => $x) $roles[$x['role']] = ($roles[$x['role']] ?? 0) + 1;
    return [
        'analysis' => $a->id,
        'repository' => $a->A['repo'] ?? [],
        'score' => $score,
        'grade' => $grade,
        'penalties' => $penalty,
        'maxPenalties' => ['cycles' => 25, 'layering' => 20, 'size' => 20, 'coupling' => 15, 'modularity' => 5, 'tests' => 10, 'documentation' => 5],
        'metrics' => [
            'productionFiles' => $N,
            'productionLines' => $prodLines,
            'testFiles' => $testFiles,
            'auxiliaryFiles' => $kindCount['aux'] ?? 0,
            'vendoredOrGeneratedFiles' => $kindCount['vendor'] ?? 0,
            'testToCodeRatio' => round($ratio, 2),
            'moduleLevel' => $lvl,
            'modules' => count($mods),
            'modulesByRole' => $roles,
            'moduleDependencies' => count($medges),
            'fileImports' => $edgeCount,
            'filesWithResolvedImports' => round($resolved, 2),
            'filesInCycles' => $inCycle,
            'fileCycles' => count($fileCycles),
            'moduleCycles' => count($modCycles),
            'layerViolations' => $vn,
            'importsBetweenModules' => $cross,
            'filesOver' . ARCH_BIG_FILE . 'Lines' => count($big),
            'functions' => count($fns),
            'functionsOver' . ARCH_LONG_FN . 'Lines' => count($long),
            'averageFunctionLines' => $fns ? round(array_sum(array_map(fn($k) => $a->A['functions'][$k][4], $fns)) / count($fns), 1) : null,
            'maxFileFanOut' => $fanOut ? max($fanOut) : 0,
            'maxFileFanIn' => $fanIn ? max($fanIn) : 0,
            'documentedFiles' => round($docRatio, 2),
            'documentedFunctions' => $fns ? round($docFns / count($fns), 2) : null,
            'externalLibraries' => count($a->A['externals'] ?? []),
        ],
        'findings' => $findings,
        'caveats' => $caveats,
    ];
}

/** prod, test, aux (examples, scripts, tools, docs) or vendor (third-party and generated code). */
function arch_kind(Arch $a, int $i): string {
    $p = $a->files[$i]['path'];
    if (preg_match(ARCH_VENDOR, $p)) return 'vendor';
    if (!empty($a->files[$i]['test']) || arch_file_role($a, $i) === 'test') return 'test';
    // Only near the top ("examples/", "packages/x/scripts/"), not inside package paths like org/acme/samples.
    if (preg_match(ARCH_AUX, implode('/', array_slice(explode('/', arch_dir($p)), 0, 2)) . '/')) return 'aux';
    return 'prod';
}

function arch_pct(int|float $a, int|float $b): string { return $b ? round(100 * $a / $b) . ' %' : '0 %'; }
