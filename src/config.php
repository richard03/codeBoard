<?php
declare(strict_types=1);

const CB_ROOT = __DIR__ . '/..';
const CB_CLONE_TIMEOUT = 240;          // seconds for git clone / archive download
const CB_MAX_FILES = 60000;            // files walked in a repository
const CB_MAX_SOURCE = 15000;           // source files put into the graph
const CB_MAX_PARSE_BYTES = 1_000_000;  // larger source files are listed but not parsed
const CB_MAX_ARCHIVE_BYTES = 300_000_000;

// Server-specific settings (not in git): src/config.local.php can define any of the constants below first.
if (is_file(__DIR__ . '/config.local.php')) require_once __DIR__ . '/config.local.php';

// Limits that keep a public instance from being overloaded. They apply to everyone except holders of CB_ADMIN_KEY.
defined('CB_LIMIT_ANALYSES_PER_IP') || define('CB_LIMIT_ANALYSES_PER_IP', 5);     // new analyses per hour from one address
defined('CB_LIMIT_ANALYSES_TOTAL') || define('CB_LIMIT_ANALYSES_TOTAL', 30);      // new analyses per hour in all
defined('CB_REANALYZE_COOLDOWN') || define('CB_REANALYZE_COOLDOWN', 600);         // seconds before the same repository can be analysed again
defined('CB_LIMIT_READS_PER_MINUTE') || define('CB_LIMIT_READS_PER_MINUTE', 300); // API and MCP requests per minute from one address
defined('CB_MAX_DATA_BYTES') || define('CB_MAX_DATA_BYTES', 2_000_000_000);       // stored analyses and sources; the least recently used go first
defined('CB_ANALYSIS_WAIT') || define('CB_ANALYSIS_WAIT', 20);                    // seconds to wait while another analysis is running
// Key that lifts the limits (Authorization: Bearer <key> or ?key=<key>). Empty = no key.
defined('CB_ADMIN_KEY') || define('CB_ADMIN_KEY', (string)(getenv('CB_ADMIN_KEY') ?: ''));

function cb_data_dir(string $sub = ''): string {
    $d = CB_ROOT . '/data' . ($sub !== '' ? '/' . $sub : '');
    if (!is_dir($d) && !mkdir($d, 0775, true) && !is_dir($d)) {
        throw new RuntimeException('Nelze vytvořit složku ' . $d);
    }
    return $d;
}

/** Removes a directory tree without following symlinks. */
function cb_rrmdir(string $dir): void {
    if (is_link($dir) || is_file($dir)) { @unlink($dir); return; }
    if (!is_dir($dir)) return;
    foreach (scandir($dir) ?: [] as $f) {
        if ($f === '.' || $f === '..') continue;
        cb_rrmdir($dir . '/' . $f);
    }
    @rmdir($dir);
}
