<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';

/*
 * Source code of analysed files, kept so the app can show it: data/sources/<analysis id>/<file index>.gz.
 * Only files of the graph (source files up to CB_MAX_PARSE_BYTES) are kept, CB_MAX_SOURCE_STORE bytes in all.
 * Names are numeric indexes into the analysis' "files", so no repository path ever becomes a file name.
 */

const CB_MAX_SOURCE_STORE = 120_000_000;

function sources_dir(string $id): string { return cb_data_dir('sources') . '/' . $id; }

/** Stores the sources of $files (from the analysis) read from the checkout in $root. Returns the number stored. */
function sources_save(string $id, string $root, array $files): int {
    $tmp = sources_dir($id) . '.tmp' . bin2hex(random_bytes(4));
    mkdir($tmp, 0775, true);
    $total = 0;
    $n = 0;
    try {
        foreach ($files as $i => $f) {
            $abs = $root . '/' . $f['path'];
            if (is_link($abs) || !is_file($abs)) continue;
            $size = filesize($abs) ?: 0;
            if ($size > CB_MAX_PARSE_BYTES || $total + $size > CB_MAX_SOURCE_STORE) continue;
            $src = an_read($abs);
            file_put_contents("$tmp/$i.gz", gzencode($src, 6));
            $total += $size;
            $n++;
        }
        $old = sources_dir($id) . '.old' . bin2hex(random_bytes(4));
        if (is_dir(sources_dir($id))) rename(sources_dir($id), $old);
        rename($tmp, sources_dir($id));
        if (isset($old) && is_dir($old)) cb_rrmdir($old);
    } catch (Throwable $e) {
        cb_rrmdir($tmp);
        throw $e;
    }
    return $n;
}

function sources_get(string $id, int $index): ?string {
    if (!preg_match('~^[A-Za-z0-9]{12}$~', $id) || $index < 0) return null;
    $p = sources_dir($id) . "/$index.gz";
    if (!is_file($p)) return null;
    $s = gzdecode((string)file_get_contents($p));
    return $s === false ? null : $s;
}

function sources_delete(string $id): void {
    if (preg_match('~^[A-Za-z0-9]{12}$~', $id)) cb_rrmdir(sources_dir($id));
}
