<?php
declare(strict_types=1);

const CB_ROOT = __DIR__ . '/..';
const CB_CLONE_TIMEOUT = 240;          // seconds for git clone / archive download
const CB_MAX_FILES = 60000;            // files walked in a repository
const CB_MAX_SOURCE = 15000;           // source files put into the graph
const CB_MAX_PARSE_BYTES = 1_000_000;  // larger source files are listed but not parsed
const CB_MAX_ARCHIVE_BYTES = 300_000_000;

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
