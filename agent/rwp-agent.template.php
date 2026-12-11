<?php

/**
 * rwp agent — runs WP-CLI on this site over signed HTTPS requests, for hosts
 * without SSH. It is temporary: the `rwp` client uploads it with a fresh key,
 * runs the task, and deletes it. It also deletes itself once it expires.
 *
 * Protocol: POST, JSON body {ts, nonce, action, args?, runner?},
 * header X-Rwp-Signature = hex HMAC-SHA256(body, key).
 * Any request that isn't valid, signed, fresh and unique gets a plain 404.
 *
 * Response: frames  "<type><length>\n<bytes>". Types are O (stdout), E (stderr),
 * J (JSON) and X (exit code, last frame).
 *
 * This template is inert until `rwp` fills in the placeholders.
 *
 * Found this file on your site? It is a leftover of an interrupted rwp run. After its
 * expiry time (RWP_EXPIRES, a Unix timestamp; 15 minutes by default) it does nothing,
 * and it is safe to delete. `rwp <site> cleanup` removes such files.
 * Project: https://github.com/PetrJ-v/rwp-remote-wp-cli
 */

const RWP_KEY     = '__RWP_KEY__';
const RWP_EXPIRES = '__RWP_EXPIRES__';
const RWP_MODE    = '__RWP_MODE__';

const RWP_PHAR_URL     = 'https://raw.githubusercontent.com/wp-cli/builds/gh-pages/phar/wp-cli.phar';
const RWP_PHAR_MAX_AGE = 30 * 86400; // check the cached phar for a newer build after this many seconds

function rwpNotFound()
{
    http_response_code(404);
    header('Content-Type: text/plain');
    echo 'Not Found';
    exit;
}

// 1. A configured key. The raw template never gets past this check.
if (strlen(RWP_KEY) !== 64 || !ctype_xdigit(RWP_KEY)) {
    rwpNotFound();
}
if (time() > (int) RWP_EXPIRES) {
    @unlink(__FILE__);
    rwpNotFound();
}

// 2. Signature, freshness and a single-use nonce.
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    rwpNotFound();
}
$rwpBody = (string) file_get_contents('php://input');
$rwpSig  = (string) ($_SERVER['HTTP_X_RWP_SIGNATURE'] ?? '');
if (!hash_equals(hash_hmac('sha256', $rwpBody, hex2bin(RWP_KEY)), $rwpSig)) {
    rwpNotFound();
}
$rwpReq = json_decode($rwpBody, true);
if (!is_array($rwpReq) || abs(time() - (int) ($rwpReq['ts'] ?? 0)) > 300) {
    rwpNotFound();
}
$rwpNonce = (string) ($rwpReq['nonce'] ?? '');
if (!preg_match('/^[a-f0-9]{32}$/', $rwpNonce)) {
    rwpNotFound();
}
$rwpState = rwpStateDir();
$rwpNonceFh = @fopen($rwpState . '/n-' . $rwpNonce, 'x');
if (!$rwpNonceFh) {
    rwpNotFound(); // replay
}
fclose($rwpNonceFh);

// Authenticated from here on.
@set_time_limit(0);
@ini_set('display_errors', '0');
@ini_set('zlib.output_compression', '0');
ignore_user_abort(false);
while (ob_get_level()) {
    ob_end_clean();
}
header('Content-Type: application/octet-stream');
header('Cache-Control: no-store');
header('X-Accel-Buffering: no');
header('X-Robots-Tag: noindex');

$rwpAction = (string) ($rwpReq['action'] ?? '');

if ($rwpAction === 'destroy') {
    rwpRemoveDir($rwpState);
    $ok = @unlink(__FILE__);
    rwpFrame('J', json_encode(['deleted' => $ok]));
    rwpFrame('X', $ok ? '0' : '1');
    exit;
}

if ($rwpAction === 'ping') {
    // Cheap liveness check after upload: no WP-CLI discovery, no downloads.
    rwpFrame('J', json_encode(['mode' => RWP_MODE, 'wp_root' => rwpWpRoot() !== false]));
    rwpFrame('X', '0');
    exit;
}

if ($rwpAction === 'purge') {
    // End of work on this site: remove every trace rwp left in the temp dir (the cached
    // wp-cli.phar, state dirs of earlier agents) and the agent itself. Own dirs only.
    // The temp dir is shared with other users: skip symlinks (glob and fileowner follow
    // them, so a link to the site's own folder would pass) and anything not ours.
    $removed = [];
    $uid = rwpEuid();
    foreach ((array) glob(rtrim(sys_get_temp_dir(), '/') . '/rwp-*', GLOB_ONLYDIR) as $dir) {
        if ($dir === $rwpState || is_link($dir) || $uid === null || @fileowner($dir) !== $uid) {
            continue;
        }
        rwpRemoveDir($dir);
        if (!is_dir($dir)) {
            $removed[] = basename($dir);
        }
    }
    rwpRemoveDir($rwpState);
    $ok = @unlink(__FILE__);
    rwpFrame('J', json_encode(['removed' => $removed, 'agent_deleted' => $ok]));
    rwpFrame('X', $ok ? '0' : '1');
    exit;
}

if ($rwpAction === 'probe') {
    $found = rwpCanExec() ? rwpFindWp((string) ($rwpReq['runner'] ?? 'auto'), true) : ['error' => 'proc_open is disabled'];
    rwpFrame('J', json_encode([
        'php'         => PHP_VERSION,
        'sapi'        => PHP_SAPI,
        'user'        => rwpUser(),
        'home'        => rwpHome(),
        'wp_root'     => rwpWpRoot(),
        'proc_open'   => rwpCanExec(),
        'disabled'    => ini_get('disable_functions'),
        'state_dir'   => $rwpState,
        'mode'        => RWP_MODE,
        'expires'     => (int) RWP_EXPIRES,
        'server_time' => time(),
        'wp_cli'      => $found,
    ], JSON_UNESCAPED_SLASHES));
    rwpFrame('X', '0');
    exit;
}

if ($rwpAction === 'wp') {
    $args = $rwpReq['args'] ?? [];
    if (!is_array($args) || array_filter($args, 'is_string') !== $args) {
        rwpFail('args must be a list of strings');
    }
    $args = array_values($args);
    if (!rwpCanExec()) {
        rwpFail('proc_open is disabled on this host — WP-CLI cannot be started from PHP here.');
    }
    if (RWP_MODE !== 'write' && !rwpIsReadOnly($args)) {
        rwpFail("Refused: this looks like a write command and the agent is read-only.\nRerun with --write if you mean it.", 3);
    }
    $found = rwpFindWp((string) ($rwpReq['runner'] ?? 'auto'), true);
    if (empty($found['cmd'])) {
        rwpFail('WP-CLI not available: ' . ($found['error'] ?? 'unknown'));
    }
    $hasPath = false;
    foreach ($args as $a) {
        if (strpos($a, '--path=') === 0) {
            $hasPath = true;
        }
    }
    $cmd = array_merge($found['cmd'], $args, $hasPath ? [] : ['--path=' . (rwpWpRoot() ?: __DIR__)]);
    $code = rwpRun($cmd, true);
    rwpFrame('X', (string) $code);
    exit;
}

rwpFail('Unknown action');

// ---------------------------------------------------------------------------

/**
 * The WordPress root: the agent's own folder, or the folder above it. rwp uploads the
 * agent into a subfolder such as wp-content when the root itself is not writable
 * (for example a root owned by root, with only wp-content owned by the site user).
 */
function rwpWpRoot()
{
    foreach ([__DIR__, dirname(__DIR__)] as $dir) {
        if (is_file($dir . '/wp-load.php')) {
            return $dir;
        }
    }
    return false;
}

function rwpFrame($type, $data)
{
    echo $type . strlen($data) . "\n" . $data;
    flush();
}

function rwpFail($message, $code = 1)
{
    rwpFrame('E', $message . "\n");
    rwpFrame('X', (string) $code);
    exit;
}

function rwpStateDir()
{
    $dir = rtrim(sys_get_temp_dir(), '/') . '/rwp-' . substr(hash('sha256', __FILE__ . RWP_KEY), 0, 16);
    if (!is_dir($dir)) {
        @mkdir($dir, 0700, true);
    }
    // Drop nonces older than the freshness window.
    foreach ((array) glob($dir . '/n-*') as $f) {
        if (is_file($f) && filemtime($f) < time() - 900) {
            @unlink($f);
        }
    }
    return $dir;
}

function rwpRemoveDir($dir)
{
    if (!is_dir($dir) || is_link($dir)) {
        return;
    }
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $f) {
        $f->isDir() && !$f->isLink() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
    }
    @rmdir($dir);
}

/** Effective uid of this PHP process, or null if it can't be found. */
function rwpEuid()
{
    if (function_exists('posix_geteuid')) {
        return posix_geteuid();
    }
    // Without the posix extension: the owner of a file this process creates.
    $t = @tempnam(sys_get_temp_dir(), 'rwp-uid-');
    if ($t === false) {
        return null;
    }
    $uid = @fileowner($t);
    @unlink($t);
    return $uid === false ? null : $uid;
}

/** A real file or folder (not a symlink) owned by $uid that nobody else can write to. */
function rwpIsPrivate($path, $uid)
{
    clearstatcache(true, $path);
    return $uid !== null && !is_link($path) && file_exists($path)
        && @fileowner($path) === $uid && (@fileperms($path) & 0022) === 0;
}

/**
 * Where the cached wp-cli.phar lives: [path, note]. The cache folder has a predictable
 * name in the shared temp dir, so another user of the server could create it first and
 * plant a phar that would then run as this site's user. It is used only if this user
 * owns it and nobody else can write to it; otherwise this run downloads a fresh, checked
 * copy into its own state dir (random name, removed with the agent).
 */
function rwpPharPath()
{
    $uid = rwpEuid();
    $dir = dirname(rwpStateDir()) . '/rwp-cache-' . substr(hash('sha256', rwpUser()), 0, 8);
    $file = $dir . '/wp-cli.phar';
    if (!file_exists($dir) && !is_link($dir)) {
        @mkdir($dir, 0700);
    }
    if (rwpIsPrivate($dir, $uid)) {
        if ((file_exists($file) || is_link($file)) && !rwpIsPrivate($file, $uid)) {
            @unlink($file); // our folder, but a link or a file others can write: don't trust it
        }
        return [$file, null];
    }
    $state = rwpStateDir();
    if (!rwpIsPrivate($state, $uid)) {
        return [null, 'no private temp folder for wp-cli.phar'];
    }
    return [$state . '/wp-cli.phar', "$dir is not private to this user, so the cached wp-cli.phar is not used"];
}

function rwpCanExec()
{
    $disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));
    foreach (['proc_open', 'proc_close'] as $fn) {
        if (!function_exists($fn) || in_array($fn, $disabled, true)) {
            return false;
        }
    }
    return true;
}

function rwpUser()
{
    if (function_exists('posix_geteuid') && function_exists('posix_getpwuid')) {
        $pw = @posix_getpwuid(posix_geteuid());
        if (!empty($pw['name'])) {
            return $pw['name'];
        }
    }
    return get_current_user();
}

function rwpHome()
{
    if (function_exists('posix_geteuid') && function_exists('posix_getpwuid')) {
        $pw = @posix_getpwuid(posix_geteuid());
        if (!empty($pw['dir']) && is_dir($pw['dir'])) {
            return $pw['dir'];
        }
    }
    $home = getenv('HOME');
    return ($home && is_dir($home)) ? $home : rwpStateDir();
}

function rwpEnv()
{
    $home = rwpHome();
    return [
        'HOME'                              => $home,
        'PATH'                              => "$home/.cw/bin:$home/bin:$home/.local/bin:/usr/local/bin:/usr/bin:/bin",
        'LANG'                              => 'C.UTF-8',
        'WP_CLI_DISABLE_AUTO_CHECK_UPDATE'  => '1',
        'TERM'                              => 'dumb',
    ];
}

/**
 * Runs a command (argv array, no shell). When streaming, it sends O/E frames
 * and returns the exit code. Otherwise it returns [code, stdout, stderr].
 */
function rwpRun(array $cmd, $stream, $timeout = 0)
{
    $proc = @proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, rwpWpRoot() ?: __DIR__, rwpEnv());
    if (!is_resource($proc)) {
        return $stream ? 127 : [127, '', 'could not start ' . $cmd[0]];
    }
    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);
    $out = ['', ''];
    $open = [1 => $pipes[1], 2 => $pipes[2]];
    $start = time();
    while ($open) {
        $read = array_values($open);
        $w = $e = null;
        if (@stream_select($read, $w, $e, 1) === false) {
            break;
        }
        foreach ($open as $i => $p) {
            $chunk = fread($p, 65536);
            if ($chunk !== false && $chunk !== '') {
                if ($stream) {
                    rwpFrame($i === 1 ? 'O' : 'E', $chunk);
                } else {
                    $out[$i - 1] .= $chunk;
                }
            }
            if (feof($p)) {
                fclose($p);
                unset($open[$i]);
            }
        }
        if ($timeout && time() - $start > $timeout) {
            proc_terminate($proc);
            break;
        }
    }
    foreach ($open as $p) {
        fclose($p);
    }
    $code = proc_close($proc);
    return $stream ? $code : [$code, $out[0], $out[1]];
}

/**
 * Finds a way to run WP-CLI here:
 *   system — a `wp` already on the account's PATH (what the host set up);
 *   phar   — a PHP CLI binary plus a cached wp-cli.phar, downloaded if needed.
 */
function rwpFindWp($runner, $allowDownload)
{
    $notes = [];
    $mm = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
    $systemWp = null;

    if ($runner === 'auto' || $runner === 'system') {
        [$code, $path] = rwpRun(['/bin/sh', '-c', 'command -v wp'], false, 20);
        $path = trim($path);
        if ($code === 0 && $path !== '') {
            // `cli info` doesn't load WordPress, so it works even when plugins would fatal.
            [$vc, $info, $verr] = rwpRun([$path, 'cli', 'info', '--format=json'], false, 60);
            $j = $vc === 0 ? json_decode($info, true) : null;
            if (is_array($j)) {
                $cliPhp = (string) ($j['php_version'] ?? '');
                $systemWp = ['runner' => 'system', 'cmd' => [$path], 'path' => $path,
                             'version' => 'WP-CLI ' . ($j['wp_cli_version'] ?? '?'), 'cli_php' => $cliPhp];
                if ($runner === 'system' || $cliPhp === '' || strpos($cliPhp, $mm . '.') === 0) {
                    return $systemWp;
                }
                // Host's wp runs on a different PHP than the site: plugins may fatal there.
                $notes[] = "system wp runs on PHP $cliPhp, the site on $mm";
            } else {
                $notes[] = "system wp at $path failed: " . trim($verr . $info);
            }
        } else {
            $notes[] = 'no wp on PATH';
        }
        if ($runner === 'system') {
            return ['error' => implode('; ', $notes)];
        }
    }

    [$php, $phpVer] = rwpFindPhpCli();
    if ($systemWp && $phpVer !== $mm) {
        $notes[] = "no PHP $mm CLI found, so using system wp anyway";
        return $systemWp + ['notes' => $notes];
    }
    if (!$php) {
        $notes[] = 'no PHP CLI binary found';
        return ['error' => implode('; ', $notes)];
    }

    // Prefer the host's own WP-CLI file run with the right PHP (no download), if it is PHP and not a shell wrapper.
    $phar = null;
    $source = 'phar';
    $sysVer = $systemWp ? preg_replace('/^WP-CLI\s+/', '', $systemWp['version']) : '0';
    $sysModern = $systemWp && version_compare($sysVer, '2.8.0', '>=');
    if ($systemWp && !$sysModern) {
        $notes[] = "system WP-CLI $sysVer is too old for PHP $mm, so a current wp-cli.phar is used";
    }
    if ($systemWp && $sysModern) {
        $real = realpath($systemWp['path']);
        $head = $real ? (string) @file_get_contents($real, false, null, 0, 128) : '';
        if ($head !== '' && preg_match('/^#!\S*\s*(\S*\/)?(env\s+)?php/', $head)) {
            $phar = $real;
            $source = 'system wp + PHP ' . $mm;
        }
    }
    if (!$phar) {
        [$phar, $note] = rwpPharPath();
        if ($note) {
            $notes[] = $note;
        }
        if ($phar === null || !is_file($phar)) {
            if ($phar !== null && !$allowDownload) {
                return ['error' => 'wp-cli.phar not cached'];
            }
            $err = $phar === null ? 'no safe place to keep wp-cli.phar' : rwpDownloadPhar($phar);
            if ($err) {
                $notes[] = $err;
                $real = $systemWp ? realpath($systemWp['path']) : false;
                if (!$real) {
                    return $systemWp ? $systemWp + ['notes' => $notes] : ['error' => implode('; ', $notes)];
                }
                $phar = $real; // fall back to the host's old WP-CLI, run on the right PHP
                $source = 'system wp + PHP ' . $mm;
            }
        } elseif ($allowDownload && time() - (int) @filemtime($phar) > RWP_PHAR_MAX_AGE) {
            $err = rwpRefreshPhar($phar);
            if ($err) {
                $notes[] = $err;
            }
        }
    }
    [$vc, $ver, $verr] = rwpRun([$php, $phar, '--version'], false, 60);
    if ($vc !== 0) {
        $notes[] = 'phar failed: ' . trim($verr . $ver);
        return ['error' => implode('; ', $notes)];
    }
    // Give the CLI the same DB socket / limits the web PHP uses (the CLI php.ini often differs).
    // Old WP-CLI builds on new PHP spam deprecation notices; hide them, keep real errors.
    $ini = ['-d', 'memory_limit=512M', '-d', 'error_reporting=E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED'];
    foreach (['mysqli.default_socket', 'pdo_mysql.default_socket', 'mysqli.default_host', 'mysqli.default_port'] as $k) {
        $v = ini_get($k);
        if ($v !== false && $v !== '') {
            $ini[] = '-d';
            $ini[] = "$k=$v";
        }
    }
    return ['runner' => $source, 'cmd' => array_merge([$php], $ini, [$phar]), 'php_cli' => $php,
            'cli_php' => $phpVer, 'version' => trim($ver), 'notes' => $notes];
}

function rwpFindPhpCli()
{
    $mm = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
    $candidates = [
        PHP_BINDIR . '/php',
        PHP_BINDIR . '/php' . $mm,
        "/usr/bin/php$mm",
        "/usr/local/bin/php$mm",
        '/opt/cpanel/ea-php' . PHP_MAJOR_VERSION . PHP_MINOR_VERSION . '/root/usr/bin/php',
        '/opt/plesk/php/' . $mm . '/bin/php',
        '/usr/local/bin/php',
        '/usr/bin/php',
    ];
    if (PHP_BINARY && stripos(basename(PHP_BINARY), 'fpm') === false) {
        array_unshift($candidates, PHP_BINARY);
    } elseif (PHP_BINARY) {
        // php-fpm usually sits in sbin/ next to a bin/php of the same build.
        array_unshift($candidates, dirname(PHP_BINARY) . '/php', dirname(PHP_BINARY, 2) . '/bin/php');
    }
    [$c, $p] = rwpRun(['/bin/sh', '-c', 'command -v php'], false, 20);
    if ($c === 0 && trim($p) !== '') {
        $candidates[] = trim($p);
    }
    $fallback = [null, null];
    foreach (array_unique($candidates) as $bin) {
        if (!@is_executable($bin)) {
            continue;
        }
        [$code, $out] = rwpRun([$bin, '-r', 'echo PHP_SAPI, "|", PHP_MAJOR_VERSION, ".", PHP_MINOR_VERSION;'], false, 20);
        if ($code !== 0 || strpos($out, 'cli|') !== 0) {
            continue;
        }
        if (substr($out, 4) === $mm) {
            return [$bin, $mm]; // same version as the site runs
        }
        $fallback = $fallback[0] ? $fallback : [$bin, substr($out, 4)];
    }
    return $fallback;
}

/**
 * The cached phar is checked once it is older than RWP_PHAR_MAX_AGE: only the small
 * .sha512 file is fetched, and the phar is downloaded again only if the official build
 * changed. On success the file's time is reset, so the next check is a month away.
 * If the check fails (no outbound HTTPS), the cached phar is kept and used.
 */
function rwpRefreshPhar($phar)
{
    $sum = rwpHttpGet(RWP_PHAR_URL . '.sha512');
    if ($sum === null) {
        return 'could not check for a newer wp-cli.phar; using the cached one';
    }
    if (hash_equals(strtolower(trim(strtok($sum, " \n"))), (string) @hash_file('sha512', $phar))) {
        @touch($phar);
        return null;
    }
    $err = rwpDownloadPhar($phar);
    return $err ? $err . '; using the cached one' : null;
}

function rwpDownloadPhar($dest)
{
    $phar = rwpHttpGet(RWP_PHAR_URL);
    $sum  = rwpHttpGet(RWP_PHAR_URL . '.sha512');
    if ($phar === null || $sum === null) {
        return 'could not download wp-cli.phar (no outbound HTTPS?)';
    }
    if (!hash_equals(strtolower(trim(strtok($sum, " \n"))), hash('sha512', $phar))) {
        return 'wp-cli.phar checksum mismatch — not used';
    }
    if (!is_dir(dirname($dest)) && !@mkdir(dirname($dest), 0700, true)) {
        return 'cannot create cache dir ' . dirname($dest);
    }
    if (@file_put_contents($dest . '.tmp', $phar) === false || !@rename($dest . '.tmp', $dest)) {
        return 'cannot write ' . $dest;
    }
    @chmod($dest, 0600);
    return null;
}

function rwpHttpGet($url)
{
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 120]);
        $body = curl_exec($ch);
        $ok = $body !== false && curl_getinfo($ch, CURLINFO_HTTP_CODE) === 200;
        curl_close($ch);
        return $ok ? $body : null;
    }
    $body = @file_get_contents($url, false, stream_context_create(['http' => ['timeout' => 120]]));
    return $body === false ? null : $body;
}

/**
 * Read-only guard (default mode). This is a conservative deny-by-default
 * heuristic: a command passes only if it has a known read verb and no write verb.
 */
function rwpIsReadOnly(array $args)
{
    $pos = [];
    foreach ($args as $a) {
        if (preg_match('/^--(exec|require|ssh|http)(=|$)/', $a)) {
            return false;
        }
        if ($a === '-' || ($a !== '' && $a[0] !== '-')) {
            $pos[] = strtolower($a);
        }
    }
    if (!$pos || in_array($pos[0], ['help', 'cli'], true)) {
        return !in_array('update', $pos, true);
    }
    $head = array_slice($pos, 0, 3);
    switch ($pos[0]) {
        case 'eval':
        case 'eval-file':
        case 'shell':
        case 'export':
        case 'import':
            return false;
        case 'db':
            $sub = $pos[1] ?? '';
            if ($sub === 'export') {
                return ($pos[2] ?? '') === '-'; // only to stdout, never a file on the server
            }
            return in_array($sub, ['size', 'tables', 'prefix', 'columns', 'check'], true);
        case 'search-replace':
            return in_array('--dry-run', $args, true);
    }
    $write = ['update', 'set', 'add', 'delete', 'create', 'generate', 'install', 'activate', 'deactivate',
              'uninstall', 'toggle', 'reset', 'flush', 'patch', 'edit', 'remove', 'regenerate', 'replace',
              'migrate', 'enable', 'disable', 'empty', 'clean', 'purge', 'sync', 'run', 'destroy', 'spam',
              'unspam', 'approve', 'unapprove', 'trash', 'untrash', 'recount', 'import', 'export', 'download',
              'move', 'rename', 'assign', 'unassign', 'grant', 'revoke', 'switch-theme', 'repair', 'optimize',
              'query', 'cli', 'scaffold', 'make-json', 'make-pot', 'make-mo', 'make-php', 'delete-all', 'save',
              'upgrade', 'convert', 'fix', 'execute', 'schedule', 'unschedule', 'invalidate', 'apply'];
    $read  = ['get', 'list', 'status', 'info', 'version', 'path', 'is-installed', 'is-active', 'exists',
              'count', 'search', 'verify-checksums', 'check-update', 'pluck', 'diff', 'type', 'has',
              'supports', 'test', 'url', 'logs'];
    foreach ($head as $p) {
        if (in_array($p, $write, true)) {
            return false;
        }
    }
    foreach ($head as $p) {
        if (in_array($p, $read, true)) {
            return true;
        }
    }
    return false;
}
