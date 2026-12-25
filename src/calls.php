<?php
declare(strict_types=1);

/*
 * Call graph: which function calls which.
 *
 * For every source file: comments and string literals are blanked out, function and method definitions
 * are found with per-language patterns (body = matching braces, or indentation in Python and Ruby),
 * and every "name(" inside a body is a call. Calls are then resolved to definitions by name, preferring
 * the same class, the same file, files this file imports, the same package and finally a name that is
 * unique in the whole repository. It is static and heuristic: dynamic dispatch, callbacks and calls
 * through variables of unknown type are partly missed or guessed.
 *
 * Result: functions [[fileIndex, name, class|null, line, lines, doc|null]], calls [[fromFn, toFn, count]].
 */

const CG_MAX_FUNCTIONS = 80000;
const CG_MAX_RAW_CALLS = 600000;

const CG_KEYWORDS = ['if', 'for', 'foreach', 'while', 'switch', 'catch', 'return', 'function', 'typeof', 'sizeof', 'await',
    'yield', 'new', 'delete', 'super', 'import', 'require', 'define', 'using', 'lock', 'fixed', 'checked', 'unchecked',
    'when', 'match', 'assert', 'elseif', 'elif', 'else', 'do', 'try', 'with', 'except', 'raise', 'throw', 'throws', 'def',
    'fn', 'func', 'fun', 'case', 'select', 'go', 'defer', 'and', 'or', 'not', 'in', 'is', 'lambda', 'print', 'echo',
    'isset', 'unset', 'empty', 'array', 'list', 'include', 'include_once', 'require_once', 'void', 'instanceof', 'as',
    'constructor', 'loop', 'unsafe', 'async', 'static', 'public', 'private', 'protected', 'synchronized', 'nameof',
    'default', 'where', 'from', 'let', 'var', 'const', 'struct', 'class', 'interface', 'enum', 'type', 'impl', 'mod',
    'pub', 'macro_rules', 'operator', 'decltype', 'alignof', 'static_assert', 'static_cast', 'dynamic_cast',
    'reinterpret_cast', 'const_cast', 'Some', 'Ok', 'Err', 'None', 'vec', 'println', 'format', 'panic'];

/** Names too common to link across files only because they are unique in the repository. */
const CG_GENERIC = ['get', 'set', 'add', 'remove', 'delete', 'update', 'create', 'find', 'map', 'filter', 'reduce', 'forEach',
    'push', 'pop', 'shift', 'then', 'log', 'error', 'warn', 'info', 'debug', 'toString', 'equals', 'hashCode', 'init', 'run',
    'call', 'apply', 'bind', 'emit', 'on', 'off', 'send', 'open', 'close', 'start', 'stop', 'write', 'read', 'render',
    'handle', 'execute', 'process', 'parse', 'format', 'build', 'next', 'resolve', 'reject', 'validate', 'test', 'it',
    'describe', 'expect', 'len', 'str', 'int', 'dict', 'range', 'append', 'extend', 'keys', 'values', 'items', 'join',
    'split', 'replace', 'trim', 'length', 'size', 'clear', 'has', 'contains', 'index', 'main', 'value', 'data', 'load',
    'save', 'fetch', 'request', 'response', 'setup', 'reset', 'refresh', 'register', 'list', 'show', 'hide', 'check',
    'compare', 'copy', 'clone', 'merge', 'sort', 'count', 'sum', 'min', 'max', 'toJSON', 'fromJSON', 'serialize',
    'deserialize', 'encode', 'decode', 'convert', 'transform', 'invoke', 'dispatch', 'notify', 'subscribe', 'listen',
    'connect', 'disconnect', 'getValue', 'setValue', 'getName', 'getId', 'setId', 'isEmpty', 'iterator', 'lock', 'unlock',
    'wait', 'flush', 'dispose', 'destroy', 'mount', 'unmount', 'handler', 'callback', 'done', 'fail', 'success', 'Error'];

const CG_SELF = ['this', 'self', '$this', 'static', 'cls', 'Self'];
const CG_IMPLICIT_THIS = ['java', 'csharp', 'kotlin', 'scala', 'dart', 'swift', 'cpp', 'c', 'objc', 'groovy', 'ruby'];
const CG_CTORS = ['constructor', '__construct', '__init__', 'init', 'initialize', 'new'];

/* ---------------- Masking ---------------- */

/** Replaces comments and string literals by spaces (newlines are kept, so offsets and line numbers stay). */
function cg_mask(string $src, string $lang): string {
    $hash = in_array($lang, ['python', 'ruby', 'shell', 'elixir'], true);
    $parts = [];
    if ($lang === 'python') $parts[] = '"""[\s\S]*?(?:"""|$)|\'\'\'[\s\S]*?(?:\'\'\'|$)';
    if (!$hash) $parts[] = '//[^\n]*+|/\*[\s\S]*?(?:\*/|$)';
    if ($hash || $lang === 'php') $parts[] = '#(?!\[)[^\n]*+';
    $parts[] = '"(?:\\\\.|[^"\\\\\n])*+"';
    $parts[] = $lang === 'rust' ? '\'(?:\\\\.[^\']{0,8}|[^\'\\\\\n])\'' : '\'(?:\\\\.|[^\'\\\\\n])*+\'';
    if (in_array($lang, ['javascript', 'typescript', 'vue', 'svelte', 'astro', 'go'], true)) $parts[] = '`(?:\\\\.|[^`\\\\])*+`';
    $re = '~' . implode('|', $parts) . '~';
    $out = preg_replace_callback($re, fn($m) => preg_replace('~[^\n]~', ' ', $m[0]), $src);
    return $out ?? $src;
}

/** Positions of matching brackets: open offset → close offset. */
function cg_pairs(string $s, string $open, string $close): array {
    $pairs = [];
    $stack = [];
    if (!preg_match_all('~[' . preg_quote($open . $close, '~') . ']~', $s, $m, PREG_OFFSET_CAPTURE)) return $pairs;
    foreach ($m[0] as [$ch, $pos]) {
        if ($ch === $open) $stack[] = $pos;
        elseif ($stack) $pairs[array_pop($stack)] = $pos;
    }
    return $pairs;
}

/* ---------------- Definitions ---------------- */

/**
 * @return array{defs: list<array{0:string,1:?string,2:int,3:int}>, classes: list<array{0:string,1:int,2:int}>}
 *   defs: [name, class, bodyStart, bodyEnd]; classes: [name, start, end]
 */
function cg_definitions(string $m, string $lang): array {
    $braces = cg_pairs($m, '{', '}');
    $parens = cg_pairs($m, '(', ')');
    $defs = [];
    $classes = [];

    $classRe = match (true) {
        in_array($lang, ['javascript', 'typescript', 'vue', 'svelte', 'astro'], true) => '~\bclass\s+([A-Za-z_$][\w$]*)[^{;]*\{~',
        $lang === 'php' => '~\b(?:class|trait|interface|enum)\s+(\w+)[^{;]*\{~',
        in_array($lang, ['java', 'csharp', 'dart', 'groovy'], true) => '~\b(?:class|interface|enum|record|struct)\s+(\w+)[^{;]*\{~',
        in_array($lang, ['kotlin', 'scala'], true) => '~\b(?:class|object|interface|trait)\s+(\w+)[^{\n]*\{~',
        $lang === 'swift' => '~\b(?:class|struct|enum|extension|protocol|actor)\s+(\w+)[^{]*\{~',
        $lang === 'rust' => '~\b(?:impl\b(?:\s*<[^{]*?>)?\s+(?:[\w:<>,\s&\']+?\s+for\s+)?(?:[\w]+::)*(\w+)(?:<[^{]*?>)?|trait\s+(\w+)[^{]*?)\s*(?:where[^{]*)?\{~',
        in_array($lang, ['c', 'cpp', 'objc'], true) => '~\b(?:class|struct)\s+(\w+)[^{;()]*\{~',
        default => null,
    };
    if ($classRe && preg_match_all($classRe, $m, $mm, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
        foreach ($mm as $c) {
            $name = ($c[1][0] ?? '') !== '' ? $c[1][0] : ($c[2][0] ?? '');
            $open = $c[0][1] + strlen($c[0][0]) - 1;
            if ($name !== '' && isset($braces[$open])) $classes[] = [$name, $open, $braces[$open], $c[0][1]];
        }
    }

    // [regex, mode]; mode "lenient": a keyword-introduced definition, body found after the parameter list;
    // "strict": a method-like header that must be followed directly by a body.
    $ident = '[A-Za-z_$][\w$]*';
    $patterns = match (true) {
        in_array($lang, ['javascript', 'typescript', 'vue', 'svelte', 'astro'], true) => [
            ['~\bfunction\s*\*?\s*(' . $ident . ')\s*(?:<[^>()]*>)?\s*\(~', 'lenient'],
            ['~\b(?:const|let|var)\s+(' . $ident . ')\s*(?::[^=\n]+)?=\s*(?:async\s+)?(?:function\b\s*\*?\s*[\w$]*\s*\(|(?:\((?:[^()]|\([^()]*\))*\)|' . $ident . ')\s*(?::\s*[^=\n]+?)?\s*=>)~', 'assign'],
            ['~^[ \t]*(?:(?:public|private|protected|static|async|override|readonly|abstract|get|set)\s+)*\*?(' . $ident . ')\s*(?:<[^>()]*>)?\s*\(~m', 'strict'],
            ['~\b(' . $ident . ')\s*:\s*(?:async\s+)?(?:function\b\s*\*?\s*[\w$]*\s*\(|(?:\([^()]*\)|' . $ident . ')\s*=>\s*(?=\{))~', 'assign'],
        ],
        $lang === 'php' => [['~\bfunction\s+&?\s*(\w+)\s*\(~', 'lenient']],
        in_array($lang, ['java', 'csharp', 'dart', 'groovy'], true) => [
            ['~^[ \t]*(?:\[[^\]\n]*\]\s*)*(?:@\w+(?:\([^)\n]*\))?\s+)*(?:(?:public|private|protected|internal|static|final|abstract|virtual|override|async|synchronized|native|sealed|extern|unsafe|partial|new|default|external|factory|Future<[^>]*>|@\w+(?:\([^)\n]*\))?|<[^()\n;=]*>)\s+)*(?:[\w<>\[\],.?]+(?:<[^()\n]*>)?[\[\]?]*\s+)?(\w+)\s*(?:<[^()\n]*>)?\s*\(~m', 'strict'],
        ],
        $lang === 'kotlin' => [['~\bfun\s+(?:<[^>]*>\s*)?(?:[\w.<>?]+\.)?(\w+)\s*\(~', 'lenient']],
        $lang === 'scala' => [['~\bdef\s+(\w+)\s*(?:\[[^\]]*\])?\s*\(~', 'lenient']],
        $lang === 'swift' => [['~\bfunc\s+(\w+)\s*(?:<[^>]*>)?\s*\(~', 'lenient'], ['~\b(init)\??\s*\(~', 'lenient']],
        $lang === 'go' => [['~^func\s+(?:\(\s*\w*\s*\*?\s*(\w+)(?:\[[^\]]*\])?\s*\)\s*)?(\w+)\s*(?:\[[^\]]*\])?\s*\(~m', 'go']],
        $lang === 'rust' => [['~\bfn\s+(\w+)\s*(?:<[^{(]*?>)?\s*\(~', 'lenient']],
        in_array($lang, ['c', 'cpp', 'objc'], true) => [
            ['~^[ \t]*(?:(?:static|inline|virtual|extern|explicit|constexpr|const|unsigned|signed|struct|enum|friend)\s+)*(?:[\w:<>,*&\s]+?[\s*&]+)?((?:\w+::)*~?\w+)\s*\(~m', 'strict'],
        ],
        default => [],
    };

    $seen = [];
    foreach ($patterns as [$re, $mode]) {
        if (!preg_match_all($re, $m, $mm, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) continue;
        foreach ($mm as $d) {
            $cls = null;
            if ($mode === 'go') { $name = $d[2][0]; $cls = $d[1][0] !== '' ? $d[1][0] : null; $nameOff = $d[2][1]; }
            else { $name = $d[1][0]; $nameOff = $d[1][1]; }
            if (in_array($name, CG_KEYWORDS, true) && $name !== 'constructor') continue;
            if (isset($seen[$nameOff])) continue;
            $end = $d[0][1] + strlen($d[0][0]);
            $body = $mode === 'assign' ? cg_body_after_assign($m, $end, $braces, $parens)
                : cg_body_after_params($m, $end - 1, $braces, $parens, $mode === 'strict', $lang);
            if ($body === 'decl') {
                // a method declared without a body (interface, trait, abstract): keep it when it sits
                // directly in a class body, so calls through interfaces can be resolved
                $inner = null;
                foreach ($braces as $o => $c) if ($o < $nameOff && $nameOff < $c && ($inner === null || $o > $inner)) $inner = $o;
                $own = null;
                foreach ($classes as $c) if ($c[1] === $inner) $own = $c;
                if ($own === null) continue;
                $body = [$end, $end];
            }
            if (!$body) continue;
            $seen[$nameOff] = true;
            if (str_contains($name, '::')) { $p = explode('::', $name); $name = array_pop($p); $cls = end($p) ?: null; }
            $defs[] = [$name, $cls, $body[0], $body[1], $nameOff];
        }
    }
    return ['defs' => $defs, 'classes' => $classes];
}

/** $paren is the offset of "(" that opens the parameter list. Returns [bodyStart, bodyEnd] or null. */
function cg_body_after_params(string $m, int $paren, array $braces, array $parens, bool $strict, string $lang): array|string|null {
    if (($m[$paren] ?? '') !== '(' || !isset($parens[$paren])) return null;
    $i = $parens[$paren] + 1;
    $tail = substr($m, $i, 400);
    if ($strict) {
        if (!preg_match('~^\s*(?:const\s*)?(?:noexcept\s*)?(?:override\s*)?(?:final\s*)?(?:throws\s+[\w.,\s]+?)?(?:->\s*[^{;=]+?)?(?::\s*[^{};=]+?)?\s*(\{|=>|;)~', $tail, $t, PREG_OFFSET_CAPTURE)) return null;
        $at = $i + $t[1][1];
        if ($t[1][0] === ';') return 'decl';
        if ($t[1][0] === '{') return isset($braces[$at]) ? [$at, $braces[$at]] : null;
        return [$at, cg_expr_end($m, $at + 2)];
    }
    $depth = 0;
    $n = strlen($tail);
    for ($k = 0; $k < $n; $k++) {
        $c = $tail[$k];
        if ($c === '(' || $c === '[') $depth++;
        elseif ($c === ')' || $c === ']') $depth--;
        elseif ($depth > 0) continue;
        elseif ($c === '{') { $at = $i + $k; return isset($braces[$at]) ? [$at, $braces[$at]] : null; }
        elseif ($c === ';') return 'decl';
        elseif ($c === '=' && ($tail[$k + 1] ?? '') === '>') return [$i + $k, cg_expr_end($m, $i + $k + 2)];
        elseif ($c === '=' && in_array($lang, ['kotlin', 'scala'], true)) return [$i + $k, cg_expr_end($m, $i + $k + 1)];
        elseif ($c === "\n" && in_array($lang, ['kotlin', 'swift', 'scala'], true) && trim(substr($tail, 0, $k)) !== '' && !preg_match('~[:,(]\s*$~', substr($tail, 0, $k))) return 'decl';
    }
    return null;
}

function cg_body_after_assign(string $m, int $end, array $braces, array $parens): ?array {
    if (($m[$end - 1] ?? '') === '(') { $b = cg_body_after_params($m, $end - 1, $braces, $parens, false, 'javascript'); return is_array($b) ? $b : null; }
    // arrow function: body starts after "=>"
    $k = $end;
    while (isset($m[$k]) && ctype_space($m[$k])) $k++;
    if (($m[$k] ?? '') === '{') return isset($braces[$k]) ? [$k, $braces[$k]] : null;
    return [$k, cg_expr_end($m, $k)];
}

/** End of an expression body: the first ";" or line end outside brackets. */
function cg_expr_end(string $m, int $from): int {
    $depth = 0;
    $n = min(strlen($m), $from + 20000);
    for ($k = $from; $k < $n; $k++) {
        $c = $m[$k];
        if ($c === '(' || $c === '[' || $c === '{') $depth++;
        elseif ($c === ')' || $c === ']' || $c === '}') { if (--$depth < 0) return $k; }
        elseif ($depth === 0 && ($c === ';' || $c === "\n" || $c === ',')) return $k;
    }
    return $n;
}

/** Python and Ruby: bodies by indentation. */
function cg_definitions_indent(string $m, string $lang): array {
    $defs = [];
    $classes = [];
    $lines = explode("\n", $m);
    $offs = [];
    $o = 0;
    foreach ($lines as $l) { $offs[] = $o; $o += strlen($l) + 1; }
    $n = count($lines);
    $defRe = $lang === 'python' ? '~^([ \t]*)(?:async[ \t]+)?def[ \t]+(\w+)~' : '~^([ \t]*)def[ \t]+(?:self\.)?(\w+[?!=]?)~';
    $clsRe = $lang === 'python' ? '~^([ \t]*)class[ \t]+(\w+)~' : '~^([ \t]*)(?:class|module)[ \t]+(?:[\w:]+::)?(\w+)~';
    for ($i = 0; $i < $n; $i++) {
        $isDef = preg_match($defRe, $lines[$i], $d);
        $isCls = !$isDef && preg_match($clsRe, $lines[$i], $d);
        if (!$isDef && !$isCls) continue;
        $ind = strlen(str_replace("\t", '    ', $d[1]));
        $j = $i + 1;
        for (; $j < $n; $j++) {
            $t = $lines[$j];
            if (trim($t) === '') continue;
            preg_match('~^[ \t]*~', $t, $w);
            if (strlen(str_replace("\t", '    ', $w[0])) <= $ind) {
                if ($lang === 'ruby' && preg_match('~^\s*end\b~', $t)) $j++;
                break;
            }
        }
        $start = $offs[$i] + strlen($lines[$i]);
        $end = ($j < $n ? $offs[$j] : strlen($m)) - 1;
        if ($isDef) $defs[] = [$d[2], null, $start, max($start, $end), $offs[$i] + strpos($lines[$i], $d[2])];
        else $classes[] = [$d[2], $offs[$i], max($offs[$i], $end), $offs[$i]];
    }
    return ['defs' => $defs, 'classes' => $classes];
}

/* ---------------- Per-file collection ---------------- */

/** Finds definitions and raw calls of one file and stores them in the context. */
function cg_collect(AnCtx $ctx, int $file, string $lang, string $src): void {
    if (count($ctx->fns) >= CG_MAX_FUNCTIONS || $ctx->rawCallCount >= CG_MAX_RAW_CALLS) return;
    if (in_array($lang, ['shell', 'sql', 'lua', 'elixir'], true)) return;
    $m = cg_mask($src, $lang);
    $r = in_array($lang, ['python', 'ruby'], true) ? cg_definitions_indent($m, $lang) : cg_definitions($m, $lang);
    $defs = $r['defs'];
    $classes = $r['classes'];

    // line starts for line numbers
    preg_match_all('~\n~', $m, $nl, PREG_OFFSET_CAPTURE);
    $lineStarts = array_merge([0], array_map(fn($x) => $x[1] + 1, $nl[0]));
    $lineOf = function (int $off) use ($lineStarts): int {
        $lo = 0; $hi = count($lineStarts) - 1;
        while ($lo < $hi) { $mid = ($lo + $hi + 1) >> 1; if ($lineStarts[$mid] <= $off) $lo = $mid; else $hi = $mid - 1; }
        return $lo + 1;
    };

    // descriptions from comments (docs.php)
    $srcLines = explode("\n", $src);
    $mLines = $lang === 'python' ? explode("\n", $m) : [];
    $docOf = function (int $idx) use ($srcLines, $mLines, $lineStarts, $src, $lang): ?string {
        try {
            if ($lang === 'python' && ($d = doc_py_docstring($src, $lineStarts, $mLines, $idx)) !== null) return $d;
            return doc_above($srcLines, $idx, $lang);
        } catch (Throwable $e) { return null; }
    };
    $typeDecls = [];
    foreach ($classes as $c) $typeDecls[] = [$c[0], $c[3]];
    // types whose methods live elsewhere (Rust impl blocks, Go receivers): the doc sits on the declaration
    $typeRe = match ($lang) {
        'rust' => '~^[ \t]*(?:pub(?:\([^)\n]*\))?\s+)?(?:struct|enum|union|trait)\s+(\w+)~m',
        'go' => '~^type\s+(\w+)\b~m',
        'typescript', 'javascript' => '~^[ \t]*(?:export\s+)?(?:default\s+)?(?:declare\s+)?(?:abstract\s+)?(?:interface|class)\s+(\w+)~m',
        default => null,
    };
    if ($typeRe && preg_match_all($typeRe, $m, $tm, PREG_OFFSET_CAPTURE)) foreach ($tm[1] as [$nm, $off]) $typeDecls[] = [$nm, $off];
    $seenCls = [];
    foreach ($typeDecls as [$nm, $off]) {
        if (isset($seenCls[$nm])) continue;
        $doc = $docOf($lineOf($off) - 1);
        $ctx->classCount[$file] = ($ctx->classCount[$file] ?? 0) + 1;
        $seenCls[$nm] = true;
        if ($doc !== null) $ctx->classDocs[] = [$file, $nm, $doc];
    }

    // owning class: innermost class range around the definition
    usort($defs, fn($a, $b) => $a[2] <=> $b[2] ?: $b[3] <=> $a[3]);
    $ids = [];
    foreach ($defs as $k => $d) {
        $cls = $d[1];
        if ($cls === null) {
            $best = null;
            foreach ($classes as $c) if ($c[1] <= $d[4] && $d[4] <= $c[2] && ($best === null || $c[1] >= $best[1])) $best = $c;
            // a function nested in another function belongs to no class
            if ($best) {
                foreach ($defs as $o) if ($o !== $d && $o[2] < $d[2] && $o[3] >= $d[3] && $o[2] > $best[1]) { $best = null; break; }
            }
            $cls = $best[0] ?? null;
        }
        $id = count($ctx->fns);
        $line = $lineOf($d[4]);
        $ctx->fns[] = [$file, $d[0], $cls, $line, max(1, $lineOf($d[3]) - $line + 1), $docOf($line - 1)];
        $ctx->fnByName[$d[0]][] = $id;
        $ids[$k] = $id;
    }

    // calls; each one belongs to the innermost definition around it
    $ident = '[A-Za-z_$][\w$]*';
    $re = '~(?:(' . $ident . '|\))\s*(?:\.|\?\.|->|::)\s*|(?<![\w$.>:]))(' . $ident . '[?!]?)\s*(?:<[\w\s,.<>\[\]]*>)?\s*\(~';
    $raw = [];
    if (preg_match_all($re, $m, $mm, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
        foreach ($mm as $c) {
            if ($c[0][1] > 0 && $m[$c[0][1] - 1] === '@') continue;     // annotations and decorators
            $raw[] = [$c[2][1], $c[2][0], $c[1][1] >= 0 ? $c[1][0] : '', $c[0][1]];
        }
    }
    if (in_array($lang, ['javascript', 'typescript'], true) && preg_match('~\.(jsx|tsx)$~', $ctx->files[$file]['path'])
        || in_array($lang, ['vue', 'svelte', 'astro'], true)) {
        if (preg_match_all('~<([A-Z][\w$]*)(?=[\s/>])~', $m, $mm, PREG_OFFSET_CAPTURE)) {
            foreach ($mm[1] as [$name, $pos]) $raw[] = [$pos, $name, '', $pos];
        }
    }
    if (!$raw) return;
    $defStarts = [];
    foreach ($defs as $d) $defStarts[$d[4]] = true;
    $order = array_keys($defs);
    $moduleFn = null;
    foreach ($raw as [$pos, $name, $recv, $start]) {
        if (isset($defStarts[$pos])) continue;
        if (in_array($name, CG_KEYWORDS, true)) continue;
        if (preg_match('~\b(?:new)\s+$~', substr($m, max(0, $start - 8), $start - max(0, $start - 8)))) $recv = '#new';
        $owner = null;
        foreach ($order as $k) {
            $d = $defs[$k];
            if ($d[2] > $pos) break;
            if ($pos <= $d[3]) $owner = $ids[$k];      // later (inner) definitions win
        }
        if ($owner === null) {
            // module-level code: scripts, route tables, top-level wiring
            if ($moduleFn === null) {
                $moduleFn = count($ctx->fns);
                $ctx->fns[] = [$file, '‹modul›', null, 1, count($lineStarts), null];
            }
            $owner = $moduleFn;
        }
        $ctx->rawCalls[$owner][] = [$name, $recv];
        if (++$ctx->rawCallCount >= CG_MAX_RAW_CALLS) break;
    }
}

/* ---------------- Resolution ---------------- */

function cg_resolve(AnCtx $ctx): array {
    // indexes
    $byFile = [];        // file → name → [fn]
    $byClass = [];       // class → name → [fn]
    $classFiles = [];    // class → [file => true]
    foreach ($ctx->fns as $id => [$f, $name, $cls]) {
        $byFile[$f][$name][] = $id;
        if ($cls !== null) { $byClass[$cls][$name][] = $id; $classFiles[$cls][$f] = true; }
    }
    // files each file imports (Go/Java packages: directories → their files)
    $filesInDir = [];
    foreach ($ctx->files as $i => $f) $filesInDir[an_dirname($f['path'])][] = $i;
    $imports = [];
    foreach ($ctx->edges as $from => $targets) {
        foreach ($targets as $k => $_) {
            if ($k[0] === 'f') $imports[$from][(int)substr($k, 1)] = true;
            else foreach ($filesInDir[substr($k, 1)] ?? [] as $j) $imports[$from][$j] = true;
        }
    }
    $generic = array_flip(CG_GENERIC);

    $pickIn = function (array $cands, callable $filter) use ($ctx): ?int {
        $hit = array_values(array_filter($cands, $filter));
        if (!$hit) return null;
        // prefer free functions over methods, then the first definition
        usort($hit, fn($a, $b) => ($ctx->fns[$a][2] === null ? 0 : 1) <=> ($ctx->fns[$b][2] === null ? 0 : 1) ?: $a <=> $b);
        return $hit[0];
    };

    $out = [];
    foreach ($ctx->rawCalls as $from => $calls) {
        [$file, , $cls] = $ctx->fns[$from];
        $lang = $ctx->files[$file]['lang'];
        $dir = an_dirname($ctx->files[$file]['path']);
        $imp = $imports[$file] ?? [];
        foreach ($calls as [$name, $recv]) {
            $cands = $ctx->fnByName[$name] ?? null;
            $to = null;
            $isNew = $recv === '#new';
            if ($isNew || (!$cands && isset($classFiles[$name]))) {
                // constructor call: new Foo(…), Foo(…) in Python/Kotlin/Swift
                foreach (CG_CTORS as $ctor) if (isset($byClass[$name][$ctor])) { $to = $byClass[$name][$ctor][0]; break; }
                if ($to === null && isset($byClass[$name][$name])) $to = $byClass[$name][$name][0];   // Java/C#/C++ constructor
                if ($to !== null) { $out[$from][$to] = ($out[$from][$to] ?? 0) + 1; }
                continue;
            }
            if (!$cands) continue;
            if ($recv !== '' && in_array($recv, CG_SELF, true)) {
                if ($cls !== null && isset($byClass[$cls][$name])) $to = $pickIn($byClass[$cls][$name], fn($c) => $ctx->fns[$c][0] === $file) ?? $byClass[$cls][$name][0];
                $to ??= $pickIn($cands, fn($c) => $ctx->fns[$c][0] === $file);
                $to ??= $pickIn($cands, fn($c) => isset($imp[$ctx->fns[$c][0]]) && $ctx->fns[$c][2] !== null);
            } elseif ($recv === 'super' || $recv === 'parent') {
                $to = $pickIn($cands, fn($c) => $ctx->fns[$c][2] !== $cls && isset($imp[$ctx->fns[$c][0]]));
            } elseif ($recv !== '' && isset($byClass[$recv][$name])) {
                $to = $pickIn($byClass[$recv][$name], fn($c) => true);                           // Foo.bar(), Foo::bar()
            } elseif ($recv === '' || $recv === ')') {
                if ($cls !== null && in_array($lang, CG_IMPLICIT_THIS, true) && isset($byClass[$cls][$name])) $to = $byClass[$cls][$name][0];
                $to ??= $pickIn($cands, fn($c) => $ctx->fns[$c][0] === $file && ($ctx->fns[$c][2] === null || $ctx->fns[$c][2] === $cls));
                $to ??= $pickIn($cands, fn($c) => isset($imp[$ctx->fns[$c][0]]) && $ctx->fns[$c][2] === null);
                $to ??= $pickIn($cands, fn($c) => an_dirname($ctx->files[$ctx->fns[$c][0]]['path']) === $dir && $ctx->fns[$c][2] === null);
                if ($to === null && $recv === ')') $to = $pickIn($cands, fn($c) => isset($imp[$ctx->fns[$c][0]]));
                if ($to === null && count($cands) === 1 && !isset($generic[$name]) && strlen($name) >= 4) $to = $cands[0];
            } else {
                // obj.method(): the type of obj is unknown
                $inImp = array_values(array_filter($cands, fn($c) => isset($imp[$ctx->fns[$c][0]]) || $ctx->fns[$c][0] === $file));
                if (count($inImp) === 1) $to = $inImp[0];
                elseif (!$inImp && count($cands) === 1 && !isset($generic[$name]) && strlen($name) >= 5) $to = $cands[0];
            }
            if ($to !== null && $to !== $from) $out[$from][$to] = ($out[$from][$to] ?? 0) + 1;
        }
    }

    // Module pseudo-functions ("‹modul›") stay only when they call something; ids are renumbered.
    $keep = [];
    foreach ($ctx->fns as $id => $fn) if ($fn[1] !== '‹modul›' || !empty($out[$id])) $keep[$id] = count($keep);
    $functions = [];
    foreach ($keep as $id => $_) $functions[] = $ctx->fns[$id];
    $calls = [];
    foreach ($out as $from => $targets) foreach ($targets as $to => $n) $calls[] = [$keep[$from], $keep[$to], $n];
    return [$functions, $calls];
}
