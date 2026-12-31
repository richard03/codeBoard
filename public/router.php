<?php
// Router for PHP's built-in server (start.sh) and for Apache via .htaccess.
declare(strict_types=1);

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?: '/';

// Existing static files and PHP scripts (assets, api.php) are served directly.
if ($path !== '/' && is_file(__DIR__ . $path) && PHP_SAPI === 'cli-server') return false;

if ($path === '/mcp' || $path === '/mcp/') {
    require __DIR__ . '/mcp.php';
    exit;
}

if ($path === '/' || preg_match('#^/r/[A-Za-z0-9]{12}/?$#', $path)) {
    require __DIR__ . '/index.php';
    exit;
}

http_response_code(404);
header('Content-Type: text/plain; charset=utf-8');
echo "Stránka nenalezena\n";
