<?php
declare(strict_types=1);
require_once __DIR__ . '/repo.php';
require_once __DIR__ . '/analyze.php';
require_once __DIR__ . '/store.php';
require_once __DIR__ . '/sources.php';
require_once __DIR__ . '/limits.php';

/**
 * Clones the repository, analyses it and stores the result (shared by the web API and the MCP server).
 * An analysis already stored for the same URL and branch is reused unless $force is set. Limits: src/limits.php.
 * Returns ['id' => …, 'cached' => bool].
 */
function cb_run_analysis(string $url, ?string $branch, bool $force = false): array {
    [$cloneUrl, $displayUrl, $name, $ips] = repo_parse_url($url);
    $branch = trim((string)$branch) ?: null;
    $id = store_id($displayUrl, $branch);
    $exists = store_load_raw($id) !== null;
    if ($exists && !$force) return ['id' => $id, 'cached' => true];
    if ($exists && !cb_is_admin()) {
        $age = time() - (int)filemtime(store_path($id));
        if ($age < CB_REANALYZE_COOLDOWN) {
            throw new CbLimitException('Tento repozitář byl analyzován před ' . cb_minutes($age) . '. Znovu ho jde analyzovat za '
                . cb_minutes(CB_REANALYZE_COOLDOWN - $age) . '.', CB_REANALYZE_COOLDOWN - $age);
        }
    }

    $lock = cb_analysis_lock();
    try {
        // Someone may have analysed the same repository while we waited.
        if (!$force && store_load_raw($id) !== null) return ['id' => $id, 'cached' => true];
        cb_take_analysis();
        // Only one analysis runs at a time, so anything left in data/work is from one that crashed (memory, time limit).
        foreach (glob(cb_data_dir('work') . '/*') ?: [] as $old) { is_dir($old) ? cb_rrmdir($old) : @unlink($old); }

        set_time_limit(CB_CLONE_TIMEOUT + 180);
        ignore_user_abort(true);
        $work = cb_data_dir('work') . '/' . $id . '-' . bin2hex(random_bytes(4));
        try {
            $info = repo_fetch($cloneUrl, $branch, $work, $ips);
            $analysis = analyze_repo($work, [
                'name' => $name,
                'url' => $displayUrl,
                'branch' => $info['branch'],
                'requestedBranch' => $branch,
                'commit' => $info['commit'],
                'commitDate' => $info['commitDate'],
                'analyzedAt' => gmdate('c'),
            ]);
            try { $analysis['sources'] = sources_save($id, $work, $analysis['files']); }
            catch (Throwable $e) { error_log('codeBoard sources: ' . $e); $analysis['sources'] = 0; }
        } finally {
            cb_rrmdir($work);
            @unlink($work . '.zip');
        }
        store_save($id, $analysis);
        try { cb_enforce_quota($id); } catch (Throwable $e) { error_log('codeBoard quota: ' . $e); }
    } finally {
        cb_analysis_unlock($lock);
    }
    return ['id' => $id, 'cached' => false];
}
