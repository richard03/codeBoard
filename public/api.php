<?php
declare(strict_types=1);
require_once __DIR__ . '/../src/run.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function reply(mixed $data, int $code = 200): never {
    http_response_code($code);
    echo is_string($data) ? $data : json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}
function fail(string $msg, int $code = 400): never { reply(['error' => $msg], $code); }

$action = $_GET['action'] ?? '';
$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'POST') {
    // Only the app's own pages send this header; a cross-site form can't (it would need a CORS preflight).
    if (($_SERVER['HTTP_X_CODEBOARD'] ?? '') !== '1') fail('Chybí hlavička X-Codeboard.', 403);
    $body = json_decode((string)file_get_contents('php://input'), true) ?: [];
}

try {
    cb_throttle_request();
    switch ("$method $action") {
        case 'GET list':
            reply(['analyses' => store_list()]);

        case 'GET get':
            $raw = store_load_raw((string)($_GET['id'] ?? ''));
            if ($raw === null) fail('Analýza neexistuje.', 404);
            reply($raw);

        case 'GET source':
            $f = (string)($_GET['f'] ?? '');
            $text = ctype_digit($f) ? sources_get((string)($_GET['id'] ?? ''), (int)$f) : null;
            if ($text === null) fail('Zdrojový kód tohoto souboru není uložený. Znovu analyzujte repozitář.', 404);
            reply(['text' => $text]);

        case 'POST analyze':
            reply(cb_run_analysis((string)($body['url'] ?? ''), (string)($body['branch'] ?? ''), !empty($body['force'])));

        default:
            fail('Neznámá akce.', 404);
    }
} catch (CbLimitException $e) {
    header('Retry-After: ' . $e->retryAfter);
    fail($e->getMessage(), 429);
} catch (InvalidArgumentException $e) {
    fail($e->getMessage(), 422);
} catch (Throwable $e) {
    error_log('codeBoard: ' . $e);
    fail($e->getMessage(), 500);
}
