<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';

/**
 * Accepts "https://host/owner/repo(.git)", "host/owner/repo" and the GitHub shorthand "owner/repo".
 * Only public repositories: an address with a user name or password is refused, so nothing secret is ever stored.
 * Returns [cloneUrl, displayUrl, name, ips] where ips are the checked public addresses of the host.
 */
function repo_parse_url(string $input): array {
    $u = trim($input);
    if (preg_match('~^git@([\w.-]+):(.+)$~', $u, $m)) $u = 'https://' . $m[1] . '/' . $m[2];  // SSH form → HTTPS
    if (preg_match('~^[\w.-]+/[\w.-]+$~', $u)) $u = 'https://github.com/' . $u;
    elseif (!preg_match('~^[a-z][a-z0-9+.-]*://~i', $u)) $u = 'https://' . $u;

    $p = parse_url($u);
    if (!$p || strtolower($p['scheme'] ?? '') !== 'https' || empty($p['host'])) {
        throw new InvalidArgumentException('Zadejte HTTPS adresu Git repozitáře, např. https://github.com/vlastnik/projekt');
    }
    if (isset($p['port']) && (int)$p['port'] !== 443) throw new InvalidArgumentException('Jiný port než 443 není povolen.');
    $host = strtolower($p['host']);
    $path = preg_replace('~/+~', '/', $p['path'] ?? '');
    $path = rtrim($path, '/');
    if ($path === '' || $path === '/') throw new InvalidArgumentException('V adrese chybí cesta k repozitáři.');
    if (preg_match('#[^\w./~%-]#', $path) || str_contains($path, '..')) throw new InvalidArgumentException('Neplatná cesta k repozitáři.');

    // Web links like github.com/o/r/tree/main/... → the repository itself.
    if (in_array($host, ['github.com', 'gitlab.com', 'bitbucket.org'], true)) {
        $path = preg_replace('~^(/[^/]+/[^/]+?)(?:\.git)?(?:/(?:-/)?(?:tree|blob|src|commits?)/.*)?$~', '$1', $path);
    }
    if (isset($p['user']) || isset($p['pass'])) {
        throw new InvalidArgumentException('Adresa nesmí obsahovat jméno, heslo ani token: analyzovat jde jen veřejné repozitáře.');
    }
    $ips = repo_check_host($host);

    $display = 'https://' . $host . preg_replace('~\.git$~', '', $path);
    $name = basename(preg_replace('~\.git$~', '', $path));
    return ['https://' . $host . $path, $display, $name, $ips];
}

/**
 * Refuses hosts that resolve to private, loopback or reserved addresses (SSRF). Returns the checked addresses:
 * git is then told to connect only to them, so a second DNS answer cannot point it into the internal network.
 */
function repo_check_host(string $host): array {
    if (filter_var($host, FILTER_VALIDATE_IP)) {
        $ips = [$host];
    } else {
        $ips = gethostbynamel($host) ?: [];
        $v6 = @dns_get_record($host, DNS_AAAA) ?: [];
        foreach ($v6 as $r) if (!empty($r['ipv6'])) $ips[] = $r['ipv6'];
    }
    if (!$ips) throw new InvalidArgumentException("Server $host neexistuje.");
    foreach ($ips as $ip) {
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            throw new InvalidArgumentException("Adresa $host vede do neveřejné sítě; ta není povolena.");
        }
    }
    return array_values(array_unique($ips));
}

/** Runs a command without a shell. Returns [exitCode, stdout, stderr]. */
function repo_run(array $cmd, array $env, int $timeout, ?string $cwd = null): array {
    $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd, $env);
    if (!is_resource($proc)) throw new RuntimeException('Nelze spustit ' . $cmd[0]);
    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);
    $out = $err = '';
    $end = time() + $timeout;
    while (true) {
        $r = [$pipes[1], $pipes[2]]; $w = $e = null;
        if (@stream_select($r, $w, $e, 1) > 0) {
            foreach ($r as $s) {
                $chunk = fread($s, 65536);
                if ($s === $pipes[1]) $out .= $chunk; else $err .= substr($chunk, 0, 20000);
            }
        }
        $st = proc_get_status($proc);
        if (!$st['running']) {
            $out .= stream_get_contents($pipes[1]);
            $err .= stream_get_contents($pipes[2]);
            fclose($pipes[1]); fclose($pipes[2]);
            proc_close($proc);
            return [$st['exitcode'], $out, $err];
        }
        if (time() > $end) {
            proc_terminate($proc, 9);
            fclose($pipes[1]); fclose($pipes[2]);
            proc_close($proc);
            throw new RuntimeException('Stažení repozitáře trvalo příliš dlouho (limit ' . $timeout . ' s).');
        }
    }
}

function repo_git_available(): bool {
    static $ok = null;
    if ($ok === null) {
        try { [$c] = repo_run(['git', '--version'], repo_git_env(sys_get_temp_dir()), 10); $ok = $c === 0; }
        catch (Throwable) { $ok = false; }
    }
    return $ok;
}

function repo_git_env(string $home): array {
    return [
        'PATH' => getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin:/opt/homebrew/bin',
        'HOME' => $home,
        'GIT_TERMINAL_PROMPT' => '0',
        'GIT_ASKPASS' => 'true',
        'GIT_CONFIG_NOSYSTEM' => '1',
        'GIT_CONFIG_GLOBAL' => '/dev/null',   // no credential helpers or hooks from the server user
        'GIT_ALLOW_PROTOCOL' => 'https',
        'LC_ALL' => 'C',
    ];
}

/**
 * Downloads the repository into $dest (must not exist). Returns ['branch' => ..., 'commit' => ...].
 * Uses git when available, otherwise a ZIP archive (GitHub and GitLab only).
 */
function repo_fetch(string $cloneUrl, ?string $branch, string $dest, array $ips = []): array {
    if ($branch !== null && $branch !== '' && !preg_match('~^(?!-)[\w./-]{1,200}$~', $branch)) {
        throw new InvalidArgumentException('Neplatný název větve.');
    }
    $branch = $branch ?: null;
    if (repo_git_available()) {
        try {
            return repo_fetch_git($cloneUrl, $branch, $dest, $ips);
        } catch (RepoRedirectException $e) {
            // Redirects are not followed; GitLab and others redirect "/owner/repo" to "/owner/repo.git".
            if (str_ends_with($cloneUrl, '.git')) throw new RuntimeException($e->getMessage());
            cb_rrmdir($dest);
            try { return repo_fetch_git($cloneUrl . '.git', $branch, $dest, $ips); }
            catch (RepoRedirectException $e2) { throw new RuntimeException($e2->getMessage()); }
        }
    }
    return repo_fetch_zip($cloneUrl, $branch, $dest);
}

final class RepoRedirectException extends RuntimeException {}

/** git ≥ 2.37 can be told which address to connect to (http.curloptResolve). */
function repo_git_can_pin(): bool {
    static $ok = null;
    if ($ok === null) {
        try {
            [, $out] = repo_run(['git', '--version'], repo_git_env(sys_get_temp_dir()), 10);
            $ok = preg_match('~(\d+)\.(\d+)~', $out, $m) && ((int)$m[1] > 2 || ((int)$m[1] === 2 && (int)$m[2] >= 37));
        } catch (Throwable) { $ok = false; }
    }
    return $ok;
}

function repo_fetch_git(string $url, ?string $branch, string $dest, array $ips = []): array {
    $env = repo_git_env(dirname($dest));
    $cmd = ['git',
        '-c', 'protocol.allow=never', '-c', 'protocol.https.allow=always',
        '-c', 'http.followRedirects=false',       // a redirect could lead into the internal network
        '-c', 'core.symlinks=false', '-c', 'core.fsmonitor=false', '-c', 'core.hooksPath=/dev/null',
        '-c', 'http.lowSpeedLimit=1000', '-c', 'http.lowSpeedTime=60',
    ];
    $host = (string)parse_url($url, PHP_URL_HOST);
    if ($ips && repo_git_can_pin()) {
        $addr = implode(',', array_map(fn($ip) => str_contains($ip, ':') ? "[$ip]" : $ip, $ips));
        array_push($cmd, '-c', "http.curloptResolve=$host:443:$addr");
    }
    array_push($cmd, 'clone', '--depth', '1', '--single-branch', '--no-tags', '--filter=blob:limit=2m');
    if ($branch) array_push($cmd, '--branch', $branch);
    array_push($cmd, '--', $url, $dest);
    [$code, , $err] = repo_run($cmd, $env, CB_CLONE_TIMEOUT);
    if ($code !== 0) {
        $msg = trim($err);
        if (preg_match('~returned error: 30[1278]~', $msg)) {
            throw new RepoRedirectException('Server repozitář přesměrovává jinam (třeba po přejmenování). Zadejte jeho aktuální adresu.');
        }
        if (preg_match('~could not read Username|Authentication failed|not found|404~i', $msg)) {
            throw new RuntimeException('Repozitář neexistuje nebo je soukromý. Analyzovat jde jen veřejné repozitáře.');
        }
        if ($branch && preg_match('~Remote branch .* not found~i', $msg)) throw new RuntimeException("Větev „{$branch}“ v repozitáři není.");
        throw new RuntimeException('git clone selhal: ' . mb_substr($msg, 0, 500));
    }
    [, $commit] = repo_run(['git', 'rev-parse', 'HEAD'], $env, 20, $dest);
    [, $head] = repo_run(['git', 'rev-parse', '--abbrev-ref', 'HEAD'], $env, 20, $dest);
    [, $date] = repo_run(['git', 'log', '-1', '--format=%cI'], $env, 20, $dest);
    return ['branch' => trim($head) ?: $branch, 'commit' => trim($commit), 'commitDate' => trim($date)];
}

function repo_fetch_zip(string $url, ?string $branch, string $dest): array {
    $p = parse_url($url);
    $parts = explode('/', trim($p['path'], '/'));
    $repo = preg_replace('~\.git$~', '', end($parts));
    $ref = $branch ?: 'HEAD';
    if ($p['host'] === 'github.com' && count($parts) === 2) {
        $zipUrl = "https://codeload.github.com/{$parts[0]}/{$repo}/zip/" . ($branch ? 'refs/heads/' . $branch : 'HEAD');
    } elseif ($p['host'] === 'gitlab.com') {
        $proj = rawurlencode(preg_replace('~\.git$~', '', trim($p['path'], '/')));
        $zipUrl = "https://gitlab.com/api/v4/projects/{$proj}/repository/archive.zip?sha=" . rawurlencode($ref === 'HEAD' ? '' : $ref);
    } else {
        throw new RuntimeException('Na serveru chybí git; bez něj umím stáhnout jen repozitáře z GitHubu a GitLabu.');
    }
    if (!class_exists('ZipArchive')) throw new RuntimeException('Na serveru chybí git i rozšíření PHP zip.');

    $tmp = $dest . '.zip';
    $ctx = stream_context_create(['http' => ['timeout' => CB_CLONE_TIMEOUT, 'follow_location' => 1, 'max_redirects' => 3, 'user_agent' => 'codeBoard']]);
    $in = @fopen($zipUrl, 'rb', false, $ctx);
    if (!$in) throw new RuntimeException('Repozitář se nepodařilo stáhnout (neexistuje, je soukromý, nebo větev není).');
    $out = fopen($tmp, 'wb');
    $n = 0;
    while (!feof($in)) {
        $chunk = fread($in, 1 << 16);
        $n += strlen($chunk);
        if ($n > CB_MAX_ARCHIVE_BYTES) { fclose($in); fclose($out); @unlink($tmp); throw new RuntimeException('Repozitář je příliš velký.'); }
        fwrite($out, $chunk);
    }
    fclose($in); fclose($out);

    $zip = new ZipArchive();
    if ($zip->open($tmp) !== true) { @unlink($tmp); throw new RuntimeException('Stažený archiv je poškozený.'); }
    mkdir($dest, 0775, true);
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $name = $zip->getNameIndex($i);
        $rel = preg_replace('~^[^/]+/~', '', $name);           // archives wrap everything in "<repo>-<ref>/"
        if ($rel === '' || str_ends_with($rel, '/')) continue;
        if (str_contains('/' . $rel . '/', '/../') || str_starts_with($rel, '/')) continue;   // zip slip
        $stat = $zip->statIndex($i);
        if (($stat['size'] ?? 0) > CB_MAX_PARSE_BYTES * 4) continue;
        // Unix symlinks are stored with mode 0120000 in the external attributes: skip them.
        $zip->getExternalAttributesIndex($i, $opsys, $attr);
        if ($opsys === ZipArchive::OPSYS_UNIX && (($attr >> 16) & 0170000) === 0120000) continue;
        $target = $dest . '/' . $rel;
        if (!is_dir(dirname($target))) mkdir(dirname($target), 0775, true);
        file_put_contents($target, $zip->getFromIndex($i));
    }
    $comment = $zip->getArchiveComment();                     // GitHub puts the commit SHA here
    $zip->close();
    @unlink($tmp);
    return ['branch' => $branch ?: '(výchozí)', 'commit' => preg_match('~^[0-9a-f]{40}$~', (string)$comment) ? $comment : '', 'commitDate' => ''];
}
