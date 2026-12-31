<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/store.php';
require_once __DIR__ . '/sources.php';

/*
 * Limits that let anyone use a public instance without overloading it (no database: small files in data/limits/):
 * request rate per address, new analyses per address and in all, one analysis at a time, and a disk quota that
 * removes the least recently used analyses. Holders of CB_ADMIN_KEY are not limited (except one analysis at a time).
 */

final class CbLimitException extends RuntimeException {
    public function __construct(string $message, public readonly int $retryAfter) { parent::__construct($message); }
}

/** The client's address; IPv6 by /64, since one user usually has a whole /64. */
function cb_client_key(): string {
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? 'cli');
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
        return inet_ntop(substr((string)inet_pton($ip), 0, 8) . str_repeat("\0", 8)) . '/64';
    }
    return $ip;
}

/** Key sent by the client: "Authorization: Bearer <key>" or "?key=<key>". */
function cb_given_key(): string {
    $auth = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
    if (preg_match('~^Bearer\s+(\S+)~i', $auth, $m)) return $m[1];
    return is_string($_GET['key'] ?? null) ? $_GET['key'] : '';
}

function cb_is_admin(): bool {
    return CB_ADMIN_KEY !== '' && hash_equals(CB_ADMIN_KEY, cb_given_key());
}

function cb_minutes(int $s): string {
    return $s < 90 ? max(1, $s) . ' s' : (int)ceil($s / 60) . ' min';
}

/**
 * Sliding window: at most $max events in $window seconds per bucket. Returns 0 when one more event fits
 * (and records it when $take), otherwise the seconds until it will fit.
 */
function cb_window(string $bucket, int $max, int $window, bool $take): int {
    $f = cb_data_dir('limits') . '/w-' . substr(hash('sha256', $bucket), 0, 32) . '.json';
    $h = fopen($f, 'c+');
    if (!$h) return 0;   // a broken limits folder must not take the app down
    try {
        flock($h, LOCK_EX);
        $now = time();
        $ts = json_decode((string)stream_get_contents($h), true);
        $ts = array_values(array_filter(is_array($ts) ? $ts : [], fn($t) => is_int($t) && $t > $now - $window));
        if (count($ts) >= $max) return max(1, $ts[count($ts) - $max] + $window - $now);
        if ($take) {
            $ts[] = $now;
            ftruncate($h, 0);
            rewind($h);
            fwrite($h, json_encode($ts));
        }
        return 0;
    } finally {
        flock($h, LOCK_UN);
        fclose($h);
    }
}

/** Rate limit for every API and MCP request. */
function cb_throttle_request(): void {
    if (mt_rand(1, 500) === 1) cb_limits_cleanup();
    if (cb_is_admin()) return;
    $wait = cb_window('req:' . cb_client_key(), CB_LIMIT_READS_PER_MINUTE, 60, true);
    if ($wait) throw new CbLimitException('Příliš mnoho požadavků z vaší adresy (limit ' . CB_LIMIT_READS_PER_MINUTE . ' za minutu). Zkuste to znovu za ' . cb_minutes($wait) . '.', $wait);
}

/** Limits for one new analysis: called while holding the analysis lock, records the analysis when allowed. */
function cb_take_analysis(): void {
    if (cb_is_admin()) return;
    $mine = 'an:' . cb_client_key();
    if ($w = cb_window($mine, CB_LIMIT_ANALYSES_PER_IP, 3600, false)) {
        throw new CbLimitException('Limit nových analýz z vaší adresy (' . CB_LIMIT_ANALYSES_PER_IP . ' za hodinu) je vyčerpaný. Další půjde za ' . cb_minutes($w) . '. Už analyzované repozitáře jdou otevřít kdykoli.', $w);
    }
    if ($w = cb_window('an:all', CB_LIMIT_ANALYSES_TOTAL, 3600, false)) {
        throw new CbLimitException('Server vyčerpal limit nových analýz (' . CB_LIMIT_ANALYSES_TOTAL . ' za hodinu pro všechny). Další půjde za ' . cb_minutes($w) . '. Už analyzované repozitáře jdou otevřít kdykoli.', $w);
    }
    cb_window($mine, CB_LIMIT_ANALYSES_PER_IP, 3600, true);
    cb_window('an:all', CB_LIMIT_ANALYSES_TOTAL, 3600, true);
}

/** Only one analysis runs at a time; waits up to CB_ANALYSIS_WAIT seconds for the running one. Returns the lock. */
function cb_analysis_lock() {
    $h = fopen(cb_data_dir('limits') . '/analysis.lock', 'c');
    if (!$h) return null;
    $end = microtime(true) + CB_ANALYSIS_WAIT;
    while (!flock($h, LOCK_EX | LOCK_NB)) {
        if (microtime(true) > $end) {
            fclose($h);
            throw new CbLimitException('Server právě analyzuje jiný repozitář. Zkuste to znovu za chvíli.', 30);
        }
        usleep(500_000);
    }
    return $h;
}

function cb_analysis_unlock($h): void {
    if ($h) { flock($h, LOCK_UN); fclose($h); }
}

/** Removes the least recently used analyses until stored data fit into CB_MAX_DATA_BYTES; $keep stays. */
function cb_enforce_quota(string $keep): void {
    $items = [];
    $total = 0;
    foreach (glob(cb_data_dir('analyses') . '/*.json') ?: [] as $f) {
        $id = basename($f, '.json');
        $size = (int)@filesize($f);
        foreach (glob(sources_dir($id) . '/*') ?: [] as $g) $size += (int)@filesize($g);
        $items[] = ['id' => $id, 'size' => $size, 'used' => store_last_used($id)];
        $total += $size;
    }
    if ($total <= CB_MAX_DATA_BYTES) return;
    usort($items, fn($a, $b) => $a['used'] <=> $b['used']);
    foreach ($items as $it) {
        if ($total <= CB_MAX_DATA_BYTES) break;
        if ($it['id'] === $keep) continue;
        store_delete($it['id']);
        sources_delete($it['id']);
        $total -= $it['size'];
        error_log("codeBoard: quota, removed analysis {$it['id']}");
    }
}

/** Removes counters nobody has used for two hours. */
function cb_limits_cleanup(): void {
    $old = time() - 7200;
    foreach (glob(cb_data_dir('limits') . '/w-*.json') ?: [] as $f) if (@filemtime($f) < $old) @unlink($f);
}
