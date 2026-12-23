<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';

/* Analyses are stored as JSON files in data/analyses/<id>.json. The id is derived from the repository
 * URL and branch, so analysing the same repository again keeps its link. */

function store_id(string $displayUrl, ?string $branch): string {
    $h = hash('sha256', strtolower($displayUrl) . '#' . ($branch ?? ''));
    $alphabet = 'abcdefghijkmnopqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $id = '';
    for ($i = 0; $i < 12; $i++) $id .= $alphabet[hexdec(substr($h, $i * 2, 2)) % strlen($alphabet)];
    return $id;
}

function store_valid_id(string $id): bool { return (bool)preg_match('~^[A-Za-z0-9]{12}$~', $id); }

function store_path(string $id): string { return cb_data_dir('analyses') . '/' . $id . '.json'; }

function store_save(string $id, array $analysis): void {
    $json = json_encode($analysis, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    if ($json === false) throw new RuntimeException('Výsledek analýzy nelze uložit: ' . json_last_error_msg());
    $tmp = store_path($id) . '.tmp' . bin2hex(random_bytes(4));
    file_put_contents($tmp, $json);
    rename($tmp, store_path($id));
}

function store_load_raw(string $id): ?string {
    if (!store_valid_id($id)) return null;
    $p = store_path($id);
    return is_file($p) ? (string)file_get_contents($p) : null;
}

function store_delete(string $id): bool {
    return store_valid_id($id) && is_file(store_path($id)) && unlink(store_path($id));
}

/** Short summaries of stored analyses, newest first. */
function store_list(int $limit = 100): array {
    $files = glob(cb_data_dir('analyses') . '/*.json') ?: [];
    usort($files, fn($a, $b) => filemtime($b) <=> filemtime($a));
    $out = [];
    foreach (array_slice($files, 0, $limit) as $f) {
        // Read only the head of the file: "repo" and "stats" come first.
        $head = (string)file_get_contents($f, false, null, 0, 4000);
        $repo = preg_match('~"repo":(\{[^{}]*\})~', $head, $m) ? json_decode($m[1], true) : null;
        $files_ = preg_match('~"sourceFiles":(\d+)~', $head, $m) ? (int)$m[1] : null;
        $lines = preg_match('~"lines":(\d+)~', $head, $m) ? (int)$m[1] : null;
        if (!$repo) continue;
        $out[] = ['id' => basename($f, '.json'), 'name' => $repo['name'] ?? '', 'url' => $repo['url'] ?? '', 'branch' => $repo['branch'] ?? '',
            'analyzedAt' => $repo['analyzedAt'] ?? '', 'sourceFiles' => $files_, 'lines' => $lines];
    }
    return $out;
}
