<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/tech.php';
require_once __DIR__ . '/calls.php';
require_once __DIR__ . '/docs.php';

/*
 * Static analysis of a checked-out repository.
 *
 * Result:
 *   files:     [{ path, lang, lines, test? }]                 source files only
 *   edges:     [[fromFileIndex, toFileIndex | "dir/path", importCount]]
 *   externals: [{ name, eco, files: [fileIndex...] }]          third-party packages
 *   stats, tech, warnings
 *
 * Imports are found with regular expressions per language and resolved to files in the repository
 * wherever that can be done without a compiler: relative paths, tsconfig aliases, workspace packages,
 * Python packages, PHP/Java/C# class names, Go modules, Rust crates…
 */

const AN_SKIP_DIRS = [
    'node_modules', 'vendor', 'bower_components', 'jspm_packages', 'dist', 'build', 'out', 'target', 'obj',
    '__pycache__', 'venv', 'site-packages', 'coverage', 'htmlcov', 'Pods', 'Carthage', 'DerivedData',
    'third_party', 'third-party', '3rdparty', 'deps', '_deps', 'bazel-out', 'storybook-static', 'public/build',
];

const AN_LANGS = [
    'js' => 'javascript', 'jsx' => 'javascript', 'mjs' => 'javascript', 'cjs' => 'javascript',
    'ts' => 'typescript', 'tsx' => 'typescript', 'mts' => 'typescript', 'cts' => 'typescript',
    'vue' => 'vue', 'svelte' => 'svelte', 'astro' => 'astro',
    'py' => 'python', 'php' => 'php',
    'java' => 'java', 'kt' => 'kotlin', 'kts' => 'kotlin', 'scala' => 'scala', 'groovy' => 'groovy',
    'go' => 'go', 'cs' => 'csharp', 'rb' => 'ruby', 'rs' => 'rust',
    'c' => 'c', 'h' => 'c', 'cc' => 'cpp', 'cpp' => 'cpp', 'cxx' => 'cpp', 'hpp' => 'cpp', 'hh' => 'cpp', 'hxx' => 'cpp',
    'm' => 'objc', 'mm' => 'objc', 'swift' => 'swift', 'dart' => 'dart', 'ex' => 'elixir', 'exs' => 'elixir',
    'lua' => 'lua', 'sh' => 'shell', 'sql' => 'sql',
];

const AN_JS_EXT = ['.ts', '.tsx', '.js', '.jsx', '.mjs', '.cjs', '.mts', '.cts', '.vue', '.svelte', '.astro', '.d.ts'];

const AN_NODE_BUILTINS = ['assert', 'async_hooks', 'buffer', 'child_process', 'cluster', 'console', 'constants', 'crypto',
    'dgram', 'dns', 'domain', 'events', 'fs', 'http', 'http2', 'https', 'inspector', 'module', 'net', 'os', 'path',
    'perf_hooks', 'process', 'punycode', 'querystring', 'readline', 'repl', 'stream', 'string_decoder', 'timers',
    'tls', 'trace_events', 'tty', 'url', 'util', 'v8', 'vm', 'wasi', 'worker_threads', 'zlib', 'test'];

const AN_PY_STDLIB = ['__future__', '_typeshed', 'abc', 'argparse', 'array', 'ast', 'asyncio', 'atexit', 'base64', 'binascii', 'bisect',
    'builtins', 'bz2', 'calendar', 'cmath', 'cmd', 'codecs', 'collections', 'colorsys', 'concurrent', 'configparser',
    'contextlib', 'contextvars', 'copy', 'copyreg', 'csv', 'ctypes', 'dataclasses', 'datetime', 'dbm', 'decimal',
    'difflib', 'dis', 'doctest', 'email', 'encodings', 'enum', 'errno', 'faulthandler', 'fcntl', 'filecmp', 'fileinput',
    'fnmatch', 'fractions', 'ftplib', 'functools', 'gc', 'getopt', 'getpass', 'gettext', 'glob', 'graphlib', 'gzip',
    'hashlib', 'heapq', 'hmac', 'html', 'http', 'imaplib', 'importlib', 'inspect', 'io', 'ipaddress', 'itertools',
    'json', 'keyword', 'linecache', 'locale', 'logging', 'lzma', 'mailbox', 'marshal', 'math', 'mimetypes', 'mmap',
    'multiprocessing', 'netrc', 'numbers', 'operator', 'optparse', 'os', 'pathlib', 'pdb', 'pickle', 'pkgutil',
    'platform', 'plistlib', 'poplib', 'posixpath', 'pprint', 'profile', 'pstats', 'pty', 'pwd', 'queue', 'quopri',
    'random', 're', 'readline', 'reprlib', 'resource', 'runpy', 'sched', 'secrets', 'select', 'selectors', 'shelve',
    'shlex', 'shutil', 'signal', 'site', 'smtplib', 'socket', 'socketserver', 'sqlite3', 'ssl', 'stat', 'statistics',
    'string', 'stringprep', 'struct', 'subprocess', 'symtable', 'sys', 'sysconfig', 'syslog', 'tarfile', 'tempfile',
    'termios', 'textwrap', 'threading', 'time', 'timeit', 'tkinter', 'token', 'tokenize', 'tomllib', 'trace',
    'traceback', 'tracemalloc', 'tty', 'turtle', 'types', 'typing', 'typing_extensions', 'unicodedata', 'unittest',
    'urllib', 'uuid', 'venv', 'warnings', 'wave', 'weakref', 'webbrowser', 'winreg', 'wsgiref', 'xml', 'xmlrpc',
    'zipapp', 'zipfile', 'zipimport', 'zlib', 'zoneinfo', '_thread'];

/** Analysis context shared by the language handlers. */
final class AnCtx {
    public string $root;
    /** @var array<int, array> */ public array $files = [];
    /** @var array<string, int> */ public array $byPath = [];
    /** @var array<string, true> dirs that contain source files (directly) */ public array $srcDirs = [];
    /** @var array<string, array<string,int>> */ public array $edges = [];
    /** @var array<string, array> */ public array $ext = [];
    public array $allPaths = [];
    public array $classDocs = [];      // [[file index, class name, doc]]
    public array $classCount = [];     // file index → number of type declarations
    // Indexes
    public array $jsAliases = [];      // [[prefix, star, [targets]]]
    public array $jsBaseUrls = [];
    public array $npmPkgs = [];        // name → dir
    public array $pyMods = [];         // dotted → file index
    public array $phpClasses = [];     // lower FQCN → file index
    public array $jvmClasses = [];     // FQCN → file index
    public array $jvmPkgs = [];        // pkg → [SimpleName → file index]
    public array $csNs = [];           // ns → [Type → [file index...]]
    public array $goMods = [];         // module path → dir
    public array $rustCrates = [];     // crate_name → src dir
    public array $dartPkgs = [];       // name → dir
    public array $cByBase = [];        // basename → [file index...]
    public array $declNs = [];         // file index → namespace / package (php, jvm, cs)
    // Call graph (calls.php)
    public array $fns = [];            // [file, name, class|null, line, lines]
    public array $fnByName = [];       // name → [fn id]
    public array $rawCalls = [];       // fn id → [[name, receiver]]
    public int $rawCallCount = 0;

    public function edge(int $from, int|string $to): void {
        if ($to === $from) return;
        $k = is_int($to) ? 'f' . $to : 'd' . $to;
        $this->edges[$from][$k] = ($this->edges[$from][$k] ?? 0) + 1;
    }
    public function external(int $from, string $eco, string $name): void {
        $name = trim($name);
        if ($name === '' || strlen($name) > 120) return;
        $k = $eco . ':' . $name;
        $this->ext[$k] ??= ['name' => $name, 'eco' => $eco, 'files' => []];
        $this->ext[$k]['files'][$from] = true;
    }
    public function idx(string $path): ?int { return $this->byPath[$path] ?? null; }
}

function analyze_repo(string $root, array $meta = []): array {
    $t0 = microtime(true);
    $ctx = new AnCtx();
    $ctx->root = rtrim($root, '/');
    $warnings = [];

    $all = an_walk($ctx->root, $truncatedWalk);
    if ($truncatedWalk) $warnings[] = 'Repozitář má víc než ' . CB_MAX_FILES . ' souborů; zbytek nebyl prohledán.';
    $ctx->allPaths = $all;

    // Pass 1: source files, line counts, declarations (namespaces, classes, packages).
    $langStats = [];
    $skippedLarge = 0;
    foreach ($all as $rel) {
        $lang = an_lang($rel);
        if (!$lang) continue;
        if (count($ctx->files) >= CB_MAX_SOURCE) { $warnings[] = 'Do grafu se vešlo prvních ' . CB_MAX_SOURCE . ' zdrojových souborů.'; break; }
        $abs = $ctx->root . '/' . $rel;
        $size = @filesize($abs) ?: 0;
        if ($size > CB_MAX_PARSE_BYTES) { $skippedLarge++; continue; }
        $src = an_read($abs);
        $lines = $src === '' ? 0 : substr_count($src, "\n") + 1;
        if ($lines < 4 && $size > 20000) continue;                          // minified bundle
        if (preg_match('~\.min\.(js|css)$|\.(bundle|chunk)\.js$~', $rel)) continue;
        $i = count($ctx->files);
        $f = ['path' => $rel, 'lang' => $lang, 'lines' => $lines];
        if (an_is_test($rel)) $f['test'] = true;
        try { $doc = doc_file($src, $lang); } catch (Throwable $e) { $doc = null; }
        if ($doc !== null) $f['doc'] = $doc;
        $ctx->files[] = $f;
        $ctx->byPath[$rel] = $i;
        $ctx->srcDirs[an_dirname($rel)] = true;
        $langStats[$lang] ??= ['files' => 0, 'lines' => 0];
        $langStats[$lang]['files']++;
        $langStats[$lang]['lines'] += $lines;
        an_declarations($ctx, $i, $lang, $src);
    }
    if ($skippedLarge) $warnings[] = "$skippedLarge velkých souborů (nad " . round(CB_MAX_PARSE_BYTES / 1e6) . ' MB) bylo vynecháno.';

    an_build_indexes($ctx);

    // Pass 2: imports.
    foreach ($ctx->files as $i => $f) {
        if (in_array($f['lang'], ['shell', 'sql', 'lua', 'elixir'], true)) continue;
        $src = an_read($ctx->root . '/' . $f['path']);
        try {
            match ($f['lang']) {
                'javascript', 'typescript', 'vue', 'svelte', 'astro' => an_js($ctx, $i, $src),
                'python' => an_py($ctx, $i, $src),
                'php' => an_php($ctx, $i, $src),
                'java', 'kotlin', 'scala' => an_jvm($ctx, $i, $src),
                'csharp' => an_cs($ctx, $i, $src),
                'go' => an_go($ctx, $i, $src),
                'rust' => an_rust($ctx, $i, $src),
                'c', 'cpp', 'objc' => an_c($ctx, $i, $src),
                'ruby' => an_ruby($ctx, $i, $src),
                'dart' => an_dart($ctx, $i, $src),
                'swift' => an_swift($ctx, $i, $src),
                default => null,
            };
        } catch (Throwable $e) {
            // A pathological file must not break the whole analysis.
        }
        try { cg_collect($ctx, $i, $f['lang'], $src); } catch (Throwable $e) { /* same */ }
    }
    [$functions, $calls] = cg_resolve($ctx);

    // A file without a header comment is described by its class: the one named like the file, or its only one.
    foreach ($ctx->classDocs as [$fi, $cls, $doc]) {
        $f = &$ctx->files[$fi];
        $base = preg_replace('~\..*$~', '', basename($f['path']));
        $onePerFile = in_array($f['lang'], ['java', 'csharp', 'kotlin', 'scala', 'swift', 'dart', 'php', 'typescript', 'javascript'], true);
        if (!isset($f['doc']) && (strcasecmp($base, $cls) === 0 || ($onePerFile && ($ctx->classCount[$fi] ?? 0) === 1))) $f['doc'] = $doc;
        unset($f);
    }
    try { $dirDocs = doc_dirs($ctx->root, $all, $ctx->files); } catch (Throwable $e) { $dirDocs = []; }
    if (count($ctx->fns) >= CG_MAX_FUNCTIONS || $ctx->rawCallCount >= CG_MAX_RAW_CALLS) {
        $warnings[] = 'Graf volání je neúplný: repozitář má příliš mnoho funkcí nebo volání.';
    }

    $edges = [];
    foreach ($ctx->edges as $from => $targets) {
        foreach ($targets as $k => $n) {
            $to = $k[0] === 'f' ? (int)substr($k, 1) : substr($k, 1);
            if (is_string($to) && !isset($ctx->srcDirs[$to])) continue;
            $edges[] = [$from, $to, $n];
        }
    }
    $externals = [];
    foreach ($ctx->ext as $e) {
        $e['files'] = array_map('intval', array_keys($e['files']));
        $externals[] = $e;
    }
    usort($externals, fn($a, $b) => count($b['files']) <=> count($a['files']) ?: strcmp($a['name'], $b['name']));

    uasort($langStats, fn($a, $b) => $b['lines'] <=> $a['lines']);
    return [
        'version' => 3,
        'repo' => $meta,
        'stats' => [
            'files' => count($all),
            'sourceFiles' => count($ctx->files),
            'lines' => array_sum(array_column($langStats, 'lines')),
            'languages' => $langStats,
            'edges' => count($edges),
            'functions' => count($functions),
            'calls' => count($calls),
            'seconds' => round(microtime(true) - $t0, 2),
        ],
        'tech' => tech_detect($ctx->root, $all),
        'files' => $ctx->files,
        'edges' => $edges,
        'externals' => $externals,
        'functions' => $functions,
        'calls' => $calls,
        'classes' => $ctx->classDocs,
        'dirDocs' => (object)$dirDocs,
        'warnings' => $warnings,
    ];
}

/* ---------------- Walking ---------------- */

/** File contents without a UTF-8 byte order mark (it would hide "namespace" from ^-anchored patterns). */
function an_read(string $abs): string {
    $s = (string)@file_get_contents($abs);
    return str_starts_with($s, "\xEF\xBB\xBF") ? substr($s, 3) : $s;
}

function an_walk(string $root, ?bool &$truncated): array {
    $truncated = false;
    $out = [];
    $stack = [''];
    while ($stack) {
        $rel = array_pop($stack);
        $dir = $root . ($rel === '' ? '' : '/' . $rel);
        $list = @scandir($dir);
        if (!$list) continue;
        foreach ($list as $name) {
            if ($name === '.' || $name === '..') continue;
            $p = $rel === '' ? $name : $rel . '/' . $name;
            $abs = $root . '/' . $p;
            if (is_link($abs)) continue;                        // never follow symlinks out of the checkout
            if (is_dir($abs)) {
                if ($name[0] === '.' && $name !== '.github') continue;
                if (in_array($name, AN_SKIP_DIRS, true) || in_array($p, AN_SKIP_DIRS, true)) continue;
                if (preg_match('~^(\.?venv|env)$~', $name) && is_file($abs . '/pyvenv.cfg')) continue;
                $stack[] = $p;
            } elseif (is_file($abs)) {
                $out[] = $p;
                if (count($out) >= CB_MAX_FILES) { $truncated = true; return $out; }
            }
        }
    }
    sort($out, SORT_STRING);
    return $out;
}

function an_lang(string $path): ?string {
    $base = basename($path);
    if (str_ends_with($base, '.d.ts')) return 'typescript';
    $dot = strrpos($base, '.');
    if ($dot === false) return null;
    return AN_LANGS[strtolower(substr($base, $dot + 1))] ?? null;
}

function an_is_test(string $p): bool {
    return (bool)preg_match('~(^|/)(tests?|__tests__|__mocks__|spec|specs|e2e|testing|test_?data|fixtures|testdata)(/|$)'
        . '|\.(test|spec|e2e|cy|stories)\.[a-z]+$|_test\.(go|py|rb|exs|[cm]?[jt]sx?)$|(^|/)test_[^/]+\.(py|[cm]?[jt]sx?)$|(^|/)conftest\.py$'
        . '|Tests?\.(java|kt|cs|scala|swift)$|_spec\.rb$|Spec\.(scala|kt|groovy)$~', $p);
}

function an_dirname(string $p): string {
    $d = dirname($p);
    return $d === '.' ? '' : $d;
}

/** Normalises "a/./b/../c" → "a/c". Returns null when the path climbs out of the repository. */
function an_norm(string $p): ?string {
    $out = [];
    foreach (explode('/', $p) as $seg) {
        if ($seg === '' || $seg === '.') continue;
        if ($seg === '..') { if (!$out) return null; array_pop($out); continue; }
        $out[] = $seg;
    }
    return implode('/', $out);
}

function an_join(string $dir, string $rel): ?string {
    return an_norm(($dir === '' ? '' : $dir . '/') . $rel);
}

/* ---------------- Declarations and indexes ---------------- */

function an_declarations(AnCtx $ctx, int $i, string $lang, string $src): void {
    $path = $ctx->files[$i]['path'];
    switch ($lang) {
        case 'php':
            $ns = preg_match('~^\s*namespace\s+([\w\\\\]+)\s*[;{]~m', $src, $m) ? $m[1] : '';
            $ctx->declNs[$i] = $ns;
            if (preg_match_all('~^\s*(?:(?:abstract|final|readonly)\s+)*(?:class|interface|trait|enum)\s+(\w+)~m', $src, $mm)) {
                foreach ($mm[1] as $c) $ctx->phpClasses[strtolower(($ns ? $ns . '\\' : '') . $c)] ??= $i;
            }
            break;
        case 'java': case 'kotlin': case 'scala':
            $pkg = preg_match('~^\s*package\s+([\w.]+)~m', $src, $m) ? $m[1] : '';
            $ctx->declNs[$i] = $pkg;
            $names = [pathinfo($path, PATHINFO_FILENAME)];
            if (preg_match_all('~^(?:(?:public|internal|private|abstract|open|data|sealed|final|inline|value|annotation|case)\s+)*(?:class|interface|object|enum\s+class|enum|record|trait)\s+(\w+)~m', $src, $mm)) {
                $names = array_merge($names, $mm[1]);
            }
            foreach (array_unique($names) as $c) {
                $ctx->jvmClasses[($pkg ? $pkg . '.' : '') . $c] ??= $i;
                $ctx->jvmPkgs[$pkg][$c] ??= $i;
            }
            break;
        case 'csharp':
            $ns = preg_match('~^\s*namespace\s+([\w.]+)~m', $src, $m) ? $m[1] : '';
            $ctx->declNs[$i] = $ns;
            if (preg_match_all('~\b(?:class|interface|struct|enum|record)\s+(\w+)~', $src, $mm)) {
                foreach (array_unique($mm[1]) as $c) $ctx->csNs[$ns][$c][] = $i;
            }
            break;
        case 'c': case 'cpp': case 'objc':
            $ctx->cByBase[strtolower(basename($path))][] = $i;
            break;
    }
}

function an_build_indexes(AnCtx $ctx): void {
    $root = $ctx->root;
    $manifests = array_filter($ctx->allPaths, fn($p) => substr_count($p, '/') <= 4 && preg_match(
        '~(^|/)(package\.json|tsconfig[\w.-]*\.json|jsconfig\.json|go\.mod|Cargo\.toml|pubspec\.yaml|setup\.py|setup\.cfg|pyproject\.toml)$~', $p));

    foreach ($manifests as $m) {
        $dir = an_dirname($m);
        $base = basename($m);
        $text = (string)@file_get_contents($root . '/' . $m);
        if ($base === 'package.json') {
            $j = json_decode($text, true);
            if (is_array($j) && !empty($j['name']) && is_string($j['name'])) {
                $ctx->npmPkgs[$j['name']] = ['dir' => $dir, 'entry' => array_values(array_filter([
                    $j['source'] ?? null, $j['module'] ?? null, $j['main'] ?? null, is_string($j['types'] ?? null) ? $j['types'] : null,
                ], 'is_string'))];
            }
        } elseif (str_starts_with($base, 'tsconfig') || $base === 'jsconfig.json') {
            $j = json_decode(an_strip_jsonc($text), true);
            $co = is_array($j) ? ($j['compilerOptions'] ?? []) : [];
            if (!is_array($co)) continue;
            $baseUrl = an_join($dir, is_string($co['baseUrl'] ?? null) ? $co['baseUrl'] : '.') ?? $dir;
            if (isset($co['baseUrl'])) $ctx->jsBaseUrls[$baseUrl] = true;
            foreach ((is_array($co['paths'] ?? null) ? $co['paths'] : []) as $pat => $targets) {
                if (!is_array($targets)) continue;
                $star = str_ends_with($pat, '*');
                $prefix = $star ? substr($pat, 0, -1) : $pat;
                $t = [];
                foreach ($targets as $tg) {
                    if (!is_string($tg)) continue;
                    $tp = an_join($baseUrl, $star ? rtrim(substr($tg, 0, -1), '/') : $tg);
                    if ($tp !== null) $t[] = $tp;
                }
                if ($t && $prefix !== '') $ctx->jsAliases[] = [$prefix, $star, $t];
            }
        } elseif ($base === 'go.mod') {
            if (preg_match('~^module\s+(\S+)~m', $text, $mm)) $ctx->goMods[$mm[1]] = $dir;
        } elseif ($base === 'Cargo.toml') {
            if (preg_match('~\[package\][^\[]*?\bname\s*=\s*"([^"]+)"~s', $text, $mm)) {
                $ctx->rustCrates[str_replace('-', '_', $mm[1])] = ($dir === '' ? '' : $dir . '/') . 'src';
            }
        } elseif ($base === 'pubspec.yaml') {
            if (preg_match('~^name:\s*([\w]+)~m', $text, $mm)) $ctx->dartPkgs[$mm[1]] = $dir;
        }
    }
    // Common defaults for frameworks that set the alias outside tsconfig (Vite, Nuxt, Vue CLI).
    $has = fn($p) => array_filter($ctx->jsAliases, fn($a) => $a[0] === $p);
    foreach (['@/', '~/', '#/'] as $p) {
        if (!$has($p)) foreach (['src', 'app', 'resources/js'] as $d) {
            if (isset($ctx->srcDirs[$d]) || an_has_src_under($ctx, $d)) { $ctx->jsAliases[] = [$p, true, [$d]]; break; }
        }
    }
    if (!$has('~') && is_dir($root . '/src')) $ctx->jsAliases[] = ['~', true, ['src']];
    usort($ctx->jsAliases, fn($a, $b) => strlen($b[0]) <=> strlen($a[0]));
    uksort($ctx->npmPkgs, fn($a, $b) => strlen($b) <=> strlen($a));
    uksort($ctx->goMods, fn($a, $b) => strlen($b) <=> strlen($a));

    // Python: module names from every plausible source root.
    $pyRoots = [''];
    foreach ($ctx->allPaths as $p) {
        if (preg_match('~(^|/)(setup\.py|pyproject\.toml|setup\.cfg)$~', $p)) {
            $d = an_dirname($p);
            $pyRoots[] = $d;
            $pyRoots[] = ($d === '' ? '' : $d . '/') . 'src';
        }
    }
    foreach (['src', 'lib', 'python', 'app'] as $d) $pyRoots[] = $d;
    $pyRoots = array_unique($pyRoots);
    foreach ($ctx->files as $i => $f) {
        if ($f['lang'] !== 'python') continue;
        foreach ($pyRoots as $r) {
            if ($r !== '' && !str_starts_with($f['path'], $r . '/')) continue;
            $rel = $r === '' ? $f['path'] : substr($f['path'], strlen($r) + 1);
            $mod = preg_replace('~(/__init__)?\.py$~', '', $rel);
            if ($mod === '__init__' || $mod === '') continue;
            $ctx->pyMods[str_replace('/', '.', $mod)] ??= $i;
        }
    }
}

function an_has_src_under(AnCtx $ctx, string $d): bool {
    foreach ($ctx->srcDirs as $s => $_) if (str_starts_with($s, $d . '/')) return true;
    return false;
}

/** JSON with comments and trailing commas (tsconfig) → JSON. */
function an_strip_jsonc(string $s): string {
    $out = '';
    $n = strlen($s);
    $inStr = false;
    for ($i = 0; $i < $n; $i++) {
        $c = $s[$i];
        if ($inStr) {
            $out .= $c;
            if ($c === '\\' && $i + 1 < $n) { $out .= $s[++$i]; continue; }
            if ($c === '"') $inStr = false;
            continue;
        }
        if ($c === '"') { $inStr = true; $out .= $c; continue; }
        if ($c === '/' && ($s[$i + 1] ?? '') === '/') { while ($i < $n && $s[$i] !== "\n") $i++; $out .= "\n"; continue; }
        if ($c === '/' && ($s[$i + 1] ?? '') === '*') { $e = strpos($s, '*/', $i + 2); $i = $e === false ? $n : $e + 1; continue; }
        $out .= $c;
    }
    return preg_replace('~,(\s*[}\]])~', '$1', $out);
}

/* ---------------- JavaScript / TypeScript ---------------- */

function an_js(AnCtx $ctx, int $i, string $src): void {
    $specs = [];
    if (preg_match_all('~(?:^|[^\w$.])(?:import|export)\s+(?:type\s+)?(?:[\w$*{}\s,]+?\s+from\s+)?[\'"]([^\'"\n]+)[\'"]~m', $src, $m)) $specs = $m[1];
    if (preg_match_all('~(?:^|[^\w$.])(?:require|import)\s*\(\s*[\'"]([^\'"\n]+)[\'"]\s*\)~', $src, $m)) $specs = array_merge($specs, $m[1]);
    foreach ($specs as $spec) {
        $spec = preg_replace('~[?#].*$~', '', $spec);
        if ($spec === '') continue;
        $r = an_js_resolve($ctx, $i, $spec);
        if ($r === null) continue;
        if (is_int($r)) $ctx->edge($i, $r);
        else $ctx->external($i, 'npm', $r[1]);
    }
}

/** Returns a file index, ['x', packageName] for third-party packages, or null. */
function an_js_resolve(AnCtx $ctx, int $i, string $spec): int|array|null {
    $from = an_dirname($ctx->files[$i]['path']);
    if ($spec[0] === '.') {
        $p = an_join($from, $spec);
        return $p === null ? null : an_js_try($ctx, $p);
    }
    if ($spec[0] === '/') return an_js_try($ctx, ltrim($spec, '/'));
    if (str_starts_with($spec, 'node:') || in_array(explode('/', $spec)[0], AN_NODE_BUILTINS, true)) return null;

    foreach ($ctx->jsAliases as [$prefix, $star, $targets]) {
        if ($star ? str_starts_with($spec, $prefix) : $spec === $prefix) {
            $rest = $star ? substr($spec, strlen($prefix)) : '';
            foreach ($targets as $t) {
                $p = an_norm($t . ($rest !== '' ? '/' . $rest : ''));
                if ($p !== null && ($r = an_js_try($ctx, $p)) !== null) return $r;
            }
        }
    }
    foreach ($ctx->npmPkgs as $name => $pkg) {
        if ($spec === $name || str_starts_with($spec, $name . '/')) {
            $rest = substr($spec, strlen($name) + 1);
            $dir = $pkg['dir'];
            $cands = $rest !== ''
                ? [an_join($dir, $rest), an_join($dir, 'src/' . $rest), an_join($dir, 'lib/' . $rest)]
                : array_merge(array_map(fn($e) => an_join($dir, $e), $pkg['entry']), [an_join($dir, 'src/index'), an_join($dir, 'index'), an_join($dir, 'src/main'), an_join($dir, 'lib/index')]);
            foreach ($cands as $c) {
                if ($c === null) continue;
                if (($r = an_js_try($ctx, $c)) !== null) return $r;
                // "main": "dist/index.js" → look for the source next to it
                $alt = preg_replace('~^(.*/)?(dist|lib|build|out)/~', '$1src/', $c);
                if ($alt !== $c && ($r = an_js_try($ctx, $alt)) !== null) return $r;
            }
            if ($rest === '') return ($r = an_js_first_in($ctx, $dir)) !== null ? $r : null;
        }
    }
    foreach ($ctx->jsBaseUrls as $b => $_) {
        $p = an_join($b, $spec);
        if ($p !== null && ($r = an_js_try($ctx, $p)) !== null) return $r;
    }
    if (preg_match('~^[a-z]+:~i', $spec)) return null;               // virtual:, data:, http:
    $parts = explode('/', $spec);
    $name = $spec[0] === '@' && count($parts) > 1 ? $parts[0] . '/' . $parts[1] : $parts[0];
    if (!preg_match('~^@?[\w.-]+(/[\w.-]+)?$~', $name)) return null;
    return ['x', $name];
}

function an_js_try(AnCtx $ctx, string $p): ?int {
    if (isset($ctx->byPath[$p])) return $ctx->byPath[$p];
    $noExt = preg_replace('~\.(m|c)?jsx?$~', '', $p);
    foreach (AN_JS_EXT as $e) {
        if (isset($ctx->byPath[$noExt . $e])) return $ctx->byPath[$noExt . $e];
    }
    foreach (AN_JS_EXT as $e) {
        if (isset($ctx->byPath[$p . '/index' . $e])) return $ctx->byPath[$p . '/index' . $e];
    }
    return null;
}

function an_js_first_in(AnCtx $ctx, string $dir): ?int {
    foreach (['src/index', 'index', 'src/main', 'main', 'lib/index'] as $c) {
        if (($r = an_js_try($ctx, an_join($dir, $c) ?? '')) !== null) return $r;
    }
    return null;
}

/* ---------------- Python ---------------- */

function an_py(AnCtx $ctx, int $i, string $src): void {
    $path = $ctx->files[$i]['path'];
    if (preg_match_all('~^[ \t]*import[ \t]+([\w.]+(?:[ \t]+as[ \t]+\w+)?(?:[ \t]*,[ \t]*[\w.]+(?:[ \t]+as[ \t]+\w+)?)*)~m', $src, $m)) {
        foreach ($m[1] as $list) {
            foreach (explode(',', $list) as $item) {
                $mod = trim(preg_replace('~\s+as\s+\w+~', '', $item));
                if ($mod !== '') an_py_abs($ctx, $i, $mod, []);
            }
        }
    }
    if (preg_match_all('~^[ \t]*from[ \t]+(\.*)([\w.]*)[ \t]+import[ \t]+(\([^)]*\)|[^\n#]+)~m', $src, $m, PREG_SET_ORDER)) {
        foreach ($m as [, $dots, $mod, $names]) {
            $names = array_filter(array_map(fn($n) => trim(preg_replace('~\s+as\s+\w+~', '', $n)), explode(',', trim($names, "() \t\r\n\\"))),
                fn($n) => $n !== '' && $n !== '*' && preg_match('~^\w+$~', $n));
            if ($dots === '') { an_py_abs($ctx, $i, $mod, $names); continue; }
            $base = an_dirname($path);
            for ($k = 1; $k < strlen($dots); $k++) $base = an_dirname($base);
            $modPath = $mod === '' ? $base : an_join($base, str_replace('.', '/', $mod));
            if ($modPath === null) continue;
            $found = false;
            foreach ($names as $n) {
                if (($r = an_py_file($ctx, an_join($modPath, $n) ?? '')) !== null) { $ctx->edge($i, $r); $found = true; }
            }
            if (!$found && ($r = an_py_file($ctx, $modPath)) !== null) $ctx->edge($i, $r);
        }
    }
}

function an_py_file(AnCtx $ctx, string $p): ?int {
    return $ctx->byPath[$p . '.py'] ?? $ctx->byPath[($p === '' ? '' : $p . '/') . '__init__.py'] ?? null;
}

function an_py_abs(AnCtx $ctx, int $i, string $mod, array $names): void {
    foreach ($names as $n) {
        if (isset($ctx->pyMods[$mod . '.' . $n])) { $ctx->edge($i, $ctx->pyMods[$mod . '.' . $n]); $hit = true; }
    }
    if (!empty($hit)) return;
    $parts = explode('.', $mod);
    for ($k = count($parts); $k > 0; $k--) {
        $m = implode('.', array_slice($parts, 0, $k));
        if (isset($ctx->pyMods[$m])) { $ctx->edge($i, $ctx->pyMods[$m]); return; }
    }
    $top = $parts[0];
    if ($top !== '' && !in_array($top, AN_PY_STDLIB, true)) $ctx->external($i, 'pip', $top);
}

/* ---------------- PHP ---------------- */

function an_php(AnCtx $ctx, int $i, string $src): void {
    $ns = $ctx->declNs[$i] ?? '';
    $alias = [];
    if (preg_match_all('~^[ \t]*use\s+(?!function\b|const\b)([^;(]+);~m', $src, $m)) {
        foreach ($m[1] as $u) {
            $u = trim($u);
            if (preg_match('~^([\w\\\\]+)\\\\\{([^}]*)\}$~', $u, $g)) {
                $items = array_map(fn($x) => $g[1] . '\\' . trim($x), explode(',', $g[2]));
            } else {
                $items = explode(',', $u);
            }
            foreach ($items as $it) {
                $it = trim($it);
                if ($it === '' || str_contains($it, '{')) continue;
                [$fq, $as] = preg_match('~^(.+?)\s+as\s+(\w+)$~i', $it, $a) ? [trim($a[1]), $a[2]] : [$it, null];
                $fq = ltrim($fq, '\\');
                $short = substr(strrchr('\\' . $fq, '\\'), 1);
                $alias[strtolower($as ?? $short)] = $fq;
                $hit = $ctx->phpClasses[strtolower($fq)] ?? null;
                if ($hit === null && !str_contains($fq, '\\') && $ns !== '') $hit = $ctx->phpClasses[strtolower($ns . '\\' . $fq)] ?? null;  // trait use
                if ($hit !== null) $ctx->edge($i, $hit);
                elseif (str_contains($fq, '\\')) $ctx->external($i, 'composer', an_php_vendor($fq));
            }
        }
    }
    $refs = [];
    if (preg_match_all('~\b(?:new|extends|instanceof|catch\s*\()\s*(\\\\?[A-Za-z_][\w\\\\]*)~', $src, $m)) $refs = $m[1];
    if (preg_match_all('~\bimplements\s+([\w\\\\,\s]+?)\s*\{~', $src, $m)) foreach ($m[1] as $l) $refs = array_merge($refs, array_map('trim', explode(',', $l)));
    if (preg_match_all('~(?<![\w$>\\\\])(\\\\?[A-Z][\w\\\\]*)::~', $src, $m)) $refs = array_merge($refs, $m[1]);
    foreach (array_unique($refs) as $r) {
        if ($r === '' || in_array(strtolower($r), ['self', 'static', 'parent'], true)) continue;
        if ($r[0] === '\\') $fq = substr($r, 1);
        else {
            $first = strtolower(explode('\\', $r)[0]);
            $fq = isset($alias[$first]) ? $alias[$first] . substr($r, strlen($first)) : ($ns !== '' ? $ns . '\\' . $r : $r);
        }
        if (($hit = $ctx->phpClasses[strtolower($fq)] ?? null) !== null) $ctx->edge($i, $hit);
    }
    if (preg_match_all('~\b(?:require|include)(?:_once)?\s*\(?\s*(?:(__DIR__|dirname\(__FILE__\))\s*\.\s*)?[\'"]([^\'"]+\.php)[\'"]~', $src, $m, PREG_SET_ORDER)) {
        $dir = an_dirname($ctx->files[$i]['path']);
        foreach ($m as $mm) {
            $p = $mm[2];
            $cands = [an_join($dir, ltrim($p, '/')), an_norm($p)];
            foreach ($cands as $c) if ($c !== null && isset($ctx->byPath[$c])) { $ctx->edge($i, $ctx->byPath[$c]); break; }
        }
    }
}

function an_php_vendor(string $fq): string {
    $p = explode('\\', $fq);
    // Big frameworks are more telling with their component: Symfony\Component\HttpKernel → Symfony\HttpKernel
    if (count($p) >= 3 && in_array($p[0], ['Symfony', 'Illuminate', 'Laminas', 'Zend', 'Doctrine', 'Nette', 'Google', 'Aws'], true)) {
        return $p[0] . '\\' . ($p[1] === 'Component' || $p[1] === 'Bundle' ? $p[2] : $p[1]);
    }
    return $p[0];
}

/* ---------------- Java / Kotlin / Scala ---------------- */

function an_jvm(AnCtx $ctx, int $i, string $src): void {
    $pkg = $ctx->declNs[$i] ?? '';
    $visible = [$pkg => true];
    if (preg_match_all('~^\s*import\s+(?:static\s+)?([\w.]+?)(\.\*|\._|\.\{[^}]*\})?\s*(?:as\s+\w+)?;?\s*$~m', $src, $m, PREG_SET_ORDER)) {
        foreach ($m as $mm) {
            $name = $mm[1];
            $wild = $mm[2] ?? '';
            if ($wild === '.*' || $wild === '._') { if (isset($ctx->jvmPkgs[$name])) $visible[$name] = true; else an_jvm_ext($ctx, $i, $name); continue; }
            if (str_starts_with($wild, '.{')) {
                foreach (explode(',', trim($wild, '.{}')) as $n) {
                    $n = trim(preg_replace('~\s*=>.*$~', '', $n));
                    if (isset($ctx->jvmClasses[$name . '.' . $n])) $ctx->edge($i, $ctx->jvmClasses[$name . '.' . $n]);
                }
                continue;
            }
            $hit = $ctx->jvmClasses[$name] ?? null;
            $parts = explode('.', $name);
            while ($hit === null && count($parts) > 1) { array_pop($parts); $hit = $ctx->jvmClasses[implode('.', $parts)] ?? null; }
            if ($hit !== null) $ctx->edge($i, $hit); else an_jvm_ext($ctx, $i, $name);
        }
    }
    // Classes of the same package (and wildcard imports) are used without an import.
    if (preg_match_all('~\b[A-Z]\w*\b~', $src, $m)) {
        $idents = array_flip($m[0]);
        foreach ($visible as $p => $_) {
            $classes = $ctx->jvmPkgs[$p] ?? [];
            if (count($classes) > 400) continue;
            foreach ($classes as $c => $j) if ($j !== $i && isset($idents[$c])) $ctx->edge($i, $j);
        }
    }
}

function an_jvm_ext(AnCtx $ctx, int $i, string $name): void {
    if (preg_match('~^(java|javax|kotlin|kotlinx|scala|jdk|sun|android\.(?!x))\b~', $name)) return;
    $p = explode('.', $name);
    $n = count($p) >= 3 && in_array($p[0], ['org', 'com', 'io', 'net', 'dev', 'de', 'cz', 'me'], true) ? $p[0] . '.' . $p[1] . '.' . $p[2] : implode('.', array_slice($p, 0, 2));
    $ctx->external($i, 'maven', $n);
}

/* ---------------- C# ---------------- */

function an_cs(AnCtx $ctx, int $i, string $src): void {
    $ns = $ctx->declNs[$i] ?? '';
    $visible = [];
    for ($p = $ns; $p !== ''; $p = (string)substr($p, 0, max(0, (int)strrpos($p, '.')))) {
        $visible[$p] = true;
        if (!str_contains($p, '.')) break;
    }
    $visible[''] = true;
    if (preg_match_all('~^\s*(?:global\s+)?using\s+(?:static\s+)?([\w.]+)\s*;~m', $src, $m)) {
        foreach ($m[1] as $u) {
            if (isset($ctx->csNs[$u])) { $visible[$u] = true; continue; }
            $internal = false;
            foreach ($ctx->csNs as $k => $_) if ($k !== '' && (str_starts_with($u, $k . '.') || str_starts_with($k, $u . '.'))) { $internal = true; break; }
            if ($internal || str_starts_with($u, 'System')) continue;
            $p = explode('.', $u);
            $ctx->external($i, 'nuget', implode('.', array_slice($p, 0, $p[0] === 'Microsoft' ? 3 : 2)));
        }
    }
    if (preg_match_all('~\b[A-Z]\w*\b~', $src, $m)) {
        $idents = array_flip($m[0]);
        foreach ($visible as $p => $_) {
            foreach ($ctx->csNs[$p] ?? [] as $c => $list) {
                if (!isset($idents[$c])) continue;
                foreach ($list as $j) if ($j !== $i) $ctx->edge($i, $j);
            }
        }
    }
}

/* ---------------- Go ---------------- */

function an_go(AnCtx $ctx, int $i, string $src): void {
    $imports = [];
    if (preg_match_all('~^\s*import\s+(?:[\w.]+\s+)?"([^"]+)"~m', $src, $m)) $imports = $m[1];
    if (preg_match_all('~^\s*import\s*\(([^)]*)\)~ms', $src, $m)) {
        foreach ($m[1] as $block) if (preg_match_all('~"([^"]+)"~', $block, $mm)) $imports = array_merge($imports, $mm[1]);
    }
    foreach (array_unique($imports) as $imp) {
        foreach ($ctx->goMods as $mod => $dir) {
            if ($imp === $mod || str_starts_with($imp, $mod . '/')) {
                $target = an_join($dir, substr($imp, strlen($mod) + 1));
                if ($target !== null && isset($ctx->srcDirs[$target]) && $target !== an_dirname($ctx->files[$i]['path'])) $ctx->edge($i, $target);
                continue 2;
            }
        }
        $p = explode('/', $imp);
        if (!str_contains($p[0], '.')) continue;                 // standard library
        $n = in_array($p[0], ['github.com', 'gitlab.com', 'bitbucket.org', 'golang.org', 'gopkg.in'], true) ? implode('/', array_slice($p, 0, 3)) : implode('/', array_slice($p, 0, 2));
        $ctx->external($i, 'go', $n);
    }
}

/* ---------------- Rust ---------------- */

function an_rust(AnCtx $ctx, int $i, string $src): void {
    $path = $ctx->files[$i]['path'];
    $crateSrc = null;
    foreach ($ctx->rustCrates as $dir) if (str_starts_with($path, $dir . '/') && ($crateSrc === null || strlen($dir) > strlen($crateSrc))) $crateSrc = $dir;
    $crateSrc ??= preg_match('~^(.*?/)?src/~', $path, $m) ? ($m[1] ?? '') . 'src' : an_dirname($path);
    $base = basename($path);
    $selfDir = in_array($base, ['mod.rs', 'lib.rs', 'main.rs'], true) ? an_dirname($path) : an_join(an_dirname($path), substr($base, 0, -3));

    if (!preg_match_all('~^\s*(?:pub(?:\([^)]*\))?\s+)?use\s+([^;]+);~m', $src, $m)) return;
    foreach ($m[1] as $u) {
        $paths = an_rust_use_tree(preg_replace('~\s+~', '', $u));
        foreach ($paths as $p) {
            $segs = array_values(array_filter(explode('::', preg_replace('~\bas\w+$~', '', $p)), fn($s) => $s !== '' && $s !== '*'));
            if (!$segs) continue;
            $first = array_shift($segs);
            if ($first === 'crate') $dir = $crateSrc;
            elseif ($first === 'self') $dir = $selfDir;
            elseif ($first === 'super') { $dir = an_dirname((string)$selfDir); while ($segs && $segs[0] === 'super') { array_shift($segs); $dir = an_dirname($dir); } }
            elseif (isset($ctx->rustCrates[$first])) $dir = $ctx->rustCrates[$first];
            else { if (!in_array($first, ['std', 'core', 'alloc'], true)) $ctx->external($i, 'cargo', $first); continue; }
            $hit = null;
            if (!$segs) $hit = $ctx->byPath[an_join($dir, 'lib.rs') ?? ''] ?? $ctx->byPath[an_join($dir, 'mod.rs') ?? ''] ?? null;
            foreach ($segs as $s) {
                $f = $ctx->byPath[$dir . '/' . $s . '.rs'] ?? $ctx->byPath[$dir . '/' . $s . '/mod.rs'] ?? null;
                if ($f === null) break;
                $hit = $f;
                $dir .= '/' . $s;
            }
            if ($hit !== null) $ctx->edge($i, $hit);
        }
    }
}

/** Expands a Rust use tree: "a::{b::C, d::{e, f}}" → ["a::b::C", "a::d::e", "a::d::f"]. */
function an_rust_use_tree(string $u, string $prefix = ''): array {
    $open = strpos($u, '{');
    if ($open === false) return [$prefix . $u];
    $head = substr($u, 0, $open);
    $inner = substr($u, $open + 1, strrpos($u, '}') - $open - 1);
    $out = [];
    $depth = 0; $start = 0;
    for ($k = 0, $n = strlen($inner); $k <= $n; $k++) {
        $c = $inner[$k] ?? ',';
        if ($c === '{') $depth++;
        elseif ($c === '}') $depth--;
        elseif ($c === ',' && $depth === 0) {
            $item = substr($inner, $start, $k - $start);
            if ($item !== '' && $item !== 'self') $out = array_merge($out, an_rust_use_tree($item, $prefix . $head));
            elseif ($item === 'self') $out[] = rtrim($prefix . $head, ':');
            $start = $k + 1;
        }
    }
    return $out;
}

/* ---------------- C / C++ / Objective-C ---------------- */

function an_c(AnCtx $ctx, int $i, string $src): void {
    if (!preg_match_all('~^\s*#\s*(?:include|import)\s*([<"])([^>"]+)[>"]~m', $src, $m, PREG_SET_ORDER)) return;
    $dir = an_dirname($ctx->files[$i]['path']);
    foreach ($m as [, $q, $spec]) {
        if ($q === '"' && ($p = an_join($dir, $spec)) !== null && isset($ctx->byPath[$p])) { $ctx->edge($i, $ctx->byPath[$p]); continue; }
        $cands = $ctx->cByBase[strtolower(basename($spec))] ?? [];
        if ($q === '<' && !str_contains($spec, '/') && count($cands) !== 1) continue;
        $best = null;
        foreach ($cands as $j) {
            $fp = $ctx->files[$j]['path'];
            if ($fp === $spec || str_ends_with($fp, '/' . $spec)) { $best = $j; break; }
        }
        if ($best !== null) $ctx->edge($i, $best);
    }
}

/* ---------------- Ruby, Dart, Swift ---------------- */

function an_ruby(AnCtx $ctx, int $i, string $src): void {
    $dir = an_dirname($ctx->files[$i]['path']);
    if (preg_match_all('~^\s*require_relative\s*\(?\s*[\'"]([^\'"]+)[\'"]~m', $src, $m)) {
        foreach ($m[1] as $s) {
            $p = an_join($dir, preg_replace('~\.rb$~', '', $s) . '.rb');
            if ($p !== null && isset($ctx->byPath[$p])) $ctx->edge($i, $ctx->byPath[$p]);
        }
    }
    if (preg_match_all('~^\s*require\s*\(?\s*[\'"]([^\'"]+)[\'"]~m', $src, $m)) {
        foreach ($m[1] as $s) {
            $s = preg_replace('~\.rb$~', '', $s);
            foreach (['lib/' . $s . '.rb', $s . '.rb', 'app/' . $s . '.rb'] as $c) {
                if (isset($ctx->byPath[$c])) { $ctx->edge($i, $ctx->byPath[$c]); continue 2; }
            }
            $ctx->external($i, 'gem', explode('/', $s)[0]);
        }
    }
}

function an_dart(AnCtx $ctx, int $i, string $src): void {
    if (!preg_match_all('~^\s*(?:import|export|part)\s+[\'"]([^\'"]+)[\'"]~m', $src, $m)) return;
    $dir = an_dirname($ctx->files[$i]['path']);
    foreach ($m[1] as $s) {
        if (str_starts_with($s, 'dart:')) continue;
        if (preg_match('~^package:(\w+)/(.+)$~', $s, $pm)) {
            if (isset($ctx->dartPkgs[$pm[1]])) {
                $p = an_join($ctx->dartPkgs[$pm[1]], 'lib/' . $pm[2]);
                if ($p !== null && isset($ctx->byPath[$p])) $ctx->edge($i, $ctx->byPath[$p]);
            } else $ctx->external($i, 'pub', $pm[1]);
            continue;
        }
        $p = an_join($dir, $s);
        if ($p !== null && isset($ctx->byPath[$p])) $ctx->edge($i, $ctx->byPath[$p]);
    }
}

function an_swift(AnCtx $ctx, int $i, string $src): void {
    if (!preg_match_all('~^\s*(?:@testable\s+)?import\s+(?:class\s+|struct\s+|enum\s+|func\s+)?(\w+)~m', $src, $m)) return;
    $apple = ['Foundation', 'UIKit', 'SwiftUI', 'Combine', 'AppKit', 'CoreData', 'CoreGraphics', 'XCTest', 'os', 'Darwin', 'Dispatch', 'ObjectiveC', 'Swift', 'CoreLocation', 'MapKit', 'AVFoundation', 'WebKit', 'Security', 'StoreKit', 'Cocoa'];
    foreach (array_unique($m[1]) as $mod) if (!in_array($mod, $apple, true)) $ctx->external($i, 'swift', $mod);
}
