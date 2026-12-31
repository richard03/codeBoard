<?php
/*
 * MCP server (Model Context Protocol, Streamable HTTP transport, stateless): lets agents analyse a Git
 * repository, map its architecture and assess its quality. Endpoint: POST /mcp with JSON-RPC 2.0 messages;
 * answers are plain JSON (no SSE streams, no sessions).
 *
 * Open to anyone, within the limits of src/limits.php (requests per minute, new analyses per hour, one at a time).
 * CB_ADMIN_KEY ("Authorization: Bearer <key>" or "?key=<key>") lifts the limits.
 */
declare(strict_types=1);
ini_set('display_errors', '0');   // a PHP warning in the body would break the JSON-RPC answer
require_once __DIR__ . '/../src/run.php';
require_once __DIR__ . '/../src/architecture.php';

const MCP_VERSIONS = ['2025-11-25', '2025-06-18', '2025-03-26', '2024-11-05'];
const MCP_SERVER_VERSION = '1.0.0';

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function mcp_http(int $code, ?array $body = null): never {
    http_response_code($code);
    if ($body !== null) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }
    exit;
}

// --- Origin (DNS rebinding protection), key and rate limit ---
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($origin !== '') {
    $oh = strtolower((string)parse_url($origin, PHP_URL_HOST));
    $host = strtolower(preg_replace('~:\d+$~', '', (string)($_SERVER['HTTP_HOST'] ?? '')));
    $allowed = array_filter(array_map('trim', explode(',', (string)(getenv('CB_MCP_ORIGINS') ?: (defined('CB_MCP_ORIGINS') ? CB_MCP_ORIGINS : '')))));
    if ($oh !== $host && !in_array($origin, $allowed, true)) mcp_http(403, ['error' => 'Origin not allowed']);
    header('Access-Control-Allow-Origin: ' . $origin);
    header('Vary: Origin');
    header('Access-Control-Allow-Headers: Content-Type, Authorization, Mcp-Protocol-Version, Mcp-Session-Id');
    header('Access-Control-Allow-Methods: POST, OPTIONS');
}
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') mcp_http(204);

// A key that is sent but wrong is refused, so a typo does not silently fall back to the limits.
if (cb_given_key() !== '' && !cb_is_admin()) {
    header('WWW-Authenticate: Bearer realm="codeBoard"');
    mcp_http(401, ['error' => 'Wrong key. The server is open without a key; a key only lifts the limits.']);
}
try {
    cb_throttle_request();
} catch (CbLimitException $e) {
    header('Retry-After: ' . $e->retryAfter);
    mcp_http(429, ['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32000, 'message' => $e->getMessage()]]);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST, OPTIONS');
    mcp_http(405, ['error' => 'This MCP endpoint accepts JSON-RPC messages by POST only (no SSE stream).']);
}

// --- Tools ---

function mcp_tools(): array {
    $analysis = ['type' => 'string', 'description' => 'Analysis id (from list_analyses or analyze_repository), or the URL of an analysed repository.'];
    $level = ['type' => ['integer', 'string'], 'description' => 'Module granularity: folder depth below the project root (1 = top-level folders). Default "auto" picks 6–40 modules.'];
    $ro = ['readOnlyHint' => true, 'openWorldHint' => false];
    return [
        [
            'name' => 'list_analyses',
            'title' => 'List analysed repositories',
            'description' => 'Repositories already analysed on this server, newest first: id, name, URL, branch, date, size.',
            'inputSchema' => ['type' => 'object', 'properties' => (object)[]],
            'annotations' => $ro,
        ],
        [
            'name' => 'analyze_repository',
            'title' => 'Analyse a Git repository',
            'description' => 'Clones a public Git repository over HTTPS (GitHub, GitLab, Bitbucket, any git server) and analyses it: files, imports between them, external libraries, functions and calls, comments. Takes seconds to a few minutes. An existing analysis of the same URL and branch is reused unless force is true (reusing is free; check list_analyses first). Public repositories only. Limits: ' . CB_LIMIT_ANALYSES_PER_IP . ' new analyses per hour per client, one analysis at a time on the server. Returns the analysis id for the other tools.',
            'inputSchema' => ['type' => 'object', 'properties' => [
                'url' => ['type' => 'string', 'description' => 'Repository: https://github.com/owner/repo, owner/repo (GitHub), or any HTTPS git URL.'],
                'branch' => ['type' => 'string', 'description' => 'Branch or tag; default branch when omitted.'],
                'force' => ['type' => 'boolean', 'description' => 'Analyse again even if an analysis exists (to pick up new commits).'],
            ], 'required' => ['url']],
            'annotations' => ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => true],
        ],
        [
            'name' => 'get_architecture',
            'title' => 'Architecture overview',
            'description' => 'Map of the architecture: repository stats, technologies, modules (folders) with role, size, documentation, dependencies on other modules and stability, entry points and external libraries. Start here.',
            'inputSchema' => ['type' => 'object', 'properties' => ['analysis' => $analysis, 'level' => $level], 'required' => ['analysis']],
            'annotations' => $ro,
        ],
        [
            'name' => 'assess_architecture',
            'title' => 'Assess architecture quality',
            'description' => 'Heuristic quality assessment: score 0–100 and grade A–E, metrics, and findings with examples for dependency cycles, layer violations (UI → API → logic → data → utilities), coupling and hub files, stable dependencies, oversized files, long functions and god classes, modularity, tests and documentation. Confirm findings by reading the code before recommending changes.',
            'inputSchema' => ['type' => 'object', 'properties' => ['analysis' => $analysis, 'level' => $level], 'required' => ['analysis']],
            'annotations' => $ro,
        ],
        [
            'name' => 'get_module',
            'title' => 'Folder or file detail',
            'description' => 'Drill down. For a folder: subfolders, files with roles and comments, and which folders it depends on and is used by. For a file: imports, importers, external libraries and its functions with line numbers.',
            'inputSchema' => ['type' => 'object', 'properties' => [
                'analysis' => $analysis,
                'path' => ['type' => 'string', 'description' => 'Folder or file path from the repository root (a unique file name suffix also works); "" for the root.'],
            ], 'required' => ['analysis', 'path']],
            'annotations' => $ro,
        ],
        [
            'name' => 'get_call_graph',
            'title' => 'Call graph of a file',
            'description' => 'Functions and methods of a file with the functions each calls and is called by (statically resolved by name).',
            'inputSchema' => ['type' => 'object', 'properties' => [
                'analysis' => $analysis,
                'path' => ['type' => 'string', 'description' => 'File path.'],
                'function' => ['type' => 'string', 'description' => 'Optional: only this function ("name" or "Class.name").'],
            ], 'required' => ['analysis', 'path']],
            'annotations' => $ro,
        ],
        [
            'name' => 'search',
            'title' => 'Search files and functions',
            'description' => 'Finds files, functions, classes and folders by name or by text of their comments.',
            'inputSchema' => ['type' => 'object', 'properties' => [
                'analysis' => $analysis,
                'query' => ['type' => 'string'],
                'limit' => ['type' => 'integer', 'description' => 'Maximum results, default 40.'],
            ], 'required' => ['analysis', 'query']],
            'annotations' => $ro,
        ],
        [
            'name' => 'get_source',
            'title' => 'Source code of a file',
            'description' => 'Source code of a file as of the analysed commit, with line numbers; up to 1000 lines per call (default 400 from start_line).',
            'inputSchema' => ['type' => 'object', 'properties' => [
                'analysis' => $analysis,
                'path' => ['type' => 'string', 'description' => 'File path.'],
                'start_line' => ['type' => 'integer'],
                'end_line' => ['type' => 'integer'],
            ], 'required' => ['analysis', 'path']],
            'annotations' => $ro,
        ],
    ];
}

function mcp_call_tool(string $name, array $args): array {
    $s = fn(string $k) => isset($args[$k]) && $args[$k] !== '' ? (string)$args[$k] : null;
    $need = function (string $k) use ($args): string {
        if (!isset($args[$k]) || !is_scalar($args[$k])) throw new InvalidArgumentException("Missing argument '$k'.");
        return (string)$args[$k];
    };
    switch ($name) {
        case 'list_analyses':
            return ['analyses' => store_list(200)];
        case 'analyze_repository':
            $r = cb_run_analysis($need('url'), $s('branch'), !empty($args['force']));
            $a = arch_load($r['id']);
            return ['analysis' => $r['id'], 'reusedExisting' => $r['cached']] + arch_repo_summary($a)
                + ['next' => 'Call get_architecture for the module map, assess_architecture for the quality review.'];
        case 'get_architecture':
            return arch_overview($need('analysis'), $args['level'] ?? null);
        case 'assess_architecture':
            return arch_assess($need('analysis'), $args['level'] ?? null);
        case 'get_module':
            return arch_module_detail($need('analysis'), (string)($args['path'] ?? ''));
        case 'get_call_graph':
            return arch_call_graph($need('analysis'), $need('path'), $s('function'));
        case 'search':
            return arch_search($need('analysis'), $need('query'), isset($args['limit']) ? (int)$args['limit'] : 40);
        case 'get_source':
            return arch_source($need('analysis'), $need('path'),
                isset($args['start_line']) ? (int)$args['start_line'] : null, isset($args['end_line']) ? (int)$args['end_line'] : null);
    }
    throw new DomainException("Unknown tool '$name'.");
}

// --- Prompts ---

function mcp_prompts(): array {
    return [[
        'name' => 'review_architecture',
        'title' => 'Review the architecture of a repository',
        'description' => 'Map the architecture of a Git repository and write a review of its quality with concrete recommendations.',
        'arguments' => [
            ['name' => 'repository', 'description' => 'Repository URL or owner/repo', 'required' => true],
            ['name' => 'branch', 'description' => 'Branch (optional)', 'required' => false],
        ],
    ]];
}

function mcp_get_prompt(string $name, array $args): array {
    if ($name !== 'review_architecture') throw new DomainException("Unknown prompt '$name'.");
    $repo = trim((string)($args['repository'] ?? ''));
    if ($repo === '') throw new InvalidArgumentException("Missing argument 'repository'.");
    $branch = trim((string)($args['branch'] ?? ''));
    $text = "Review the software architecture of the repository $repo" . ($branch !== '' ? " (branch $branch)" : '') . " using the codeBoard tools.\n\n"
        . "1. analyze_repository to get the analysis id.\n"
        . "2. get_architecture: describe the main modules, their responsibilities and how they depend on each other.\n"
        . "3. assess_architecture: take the score, metrics and findings.\n"
        . "4. For the most important findings, confirm them with get_module, get_call_graph and get_source; drop findings that turn out to be false positives (roles are guessed from names).\n"
        . "5. Write the review: a short description of the architecture (layers/modules and data flow), strengths, problems ordered by impact with concrete files, and recommended refactorings with their expected benefit.";
    return ['description' => 'Architecture review of ' . $repo, 'messages' => [['role' => 'user', 'content' => ['type' => 'text', 'text' => $text]]]];
}

// --- JSON-RPC ---

const MCP_INSTRUCTIONS = 'codeBoard maps the architecture of Git repositories. Typical flow: analyze_repository (or list_analyses) → get_architecture (module map) → assess_architecture (quality score and findings) → get_module / get_call_graph / search / get_source to verify and explain details. Roles and layers are inferred from folder and file names, and imports/calls are found statically, so treat the assessment as evidence to check, not a verdict.';

function mcp_handle(array $msg): ?array {
    $id = $msg['id'] ?? null;
    $method = $msg['method'] ?? null;
    if (!is_string($method)) {
        // A response from the client (we never send requests) or garbage.
        return array_key_exists('id', $msg) && (isset($msg['result']) || isset($msg['error'])) ? null
            : ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => -32600, 'message' => 'Invalid request']];
    }
    $isNotification = !array_key_exists('id', $msg);
    $params = is_array($msg['params'] ?? null) ? $msg['params'] : [];
    $ok = fn($result) => ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
    $err = fn(int $code, string $m) => ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $m]];
    if ($isNotification) return null;

    try {
        switch ($method) {
            case 'initialize':
                $v = (string)($params['protocolVersion'] ?? '');
                return $ok([
                    'protocolVersion' => in_array($v, MCP_VERSIONS, true) ? $v : MCP_VERSIONS[0],
                    'capabilities' => ['tools' => ['listChanged' => false], 'prompts' => ['listChanged' => false]],
                    'serverInfo' => ['name' => 'codeboard', 'title' => 'codeBoard', 'version' => MCP_SERVER_VERSION],
                    'instructions' => MCP_INSTRUCTIONS,
                ]);
            case 'ping':
                return $ok((object)[]);
            case 'tools/list':
                return $ok(['tools' => mcp_tools()]);
            case 'tools/call':
                $name = (string)($params['name'] ?? '');
                $args = is_array($params['arguments'] ?? null) ? $params['arguments'] : [];
                if (!in_array($name, array_column(mcp_tools(), 'name'), true)) return $err(-32602, "Unknown tool '$name'");
                try {
                    $data = mcp_call_tool($name, $args);
                    $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
                    return $ok(['content' => [['type' => 'text', 'text' => $json]]]);
                } catch (CbLimitException $e) {
                    return $ok(['content' => [['type' => 'text', 'text' => $e->getMessage() . " (retry after {$e->retryAfter} s)"]], 'isError' => true]);
                } catch (InvalidArgumentException | DomainException $e) {
                    return $ok(['content' => [['type' => 'text', 'text' => $e->getMessage()]], 'isError' => true]);
                } catch (Throwable $e) {
                    error_log('codeBoard MCP ' . $name . ': ' . $e);
                    return $ok(['content' => [['type' => 'text', 'text' => 'Tool failed: ' . $e->getMessage()]], 'isError' => true]);
                }
            case 'prompts/list':
                return $ok(['prompts' => mcp_prompts()]);
            case 'prompts/get':
                return $ok(mcp_get_prompt((string)($params['name'] ?? ''), is_array($params['arguments'] ?? null) ? $params['arguments'] : []));
            case 'resources/list':
                return $ok(['resources' => []]);
            case 'resources/templates/list':
                return $ok(['resourceTemplates' => []]);
            default:
                return $err(-32601, "Method not found: $method");
        }
    } catch (InvalidArgumentException | DomainException $e) {
        return $err(-32602, $e->getMessage());
    } catch (Throwable $e) {
        error_log('codeBoard MCP: ' . $e);
        return $err(-32603, 'Internal error');
    }
}

$raw = (string)file_get_contents('php://input');
$in = json_decode($raw, true);
if (!is_array($in)) mcp_http(400, ['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32700, 'message' => 'Parse error']]);

if (array_is_list($in) && $in) {
    $out = array_values(array_filter(array_map(fn($m) => is_array($m) ? mcp_handle($m) : ['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32600, 'message' => 'Invalid request']], $in)));
    $out ? mcp_http(200, $out) : mcp_http(202);
}
$res = mcp_handle($in);
$res === null ? mcp_http(202) : mcp_http(200, $res);
