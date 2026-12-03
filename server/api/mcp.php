<?php
// ===========================================================================
// mcp.php - ZoltanStudios site connector for Claude (Model Context Protocol)
// ===========================================================================
//
// Lets Claude read and update the website's files (public_html) as a custom
// connector. Runs as the cPanel user, so it needs no cPanel password.
//
// Safety:
//   - Every request needs the key from ~/zs-mcp/config.json, sent in the
//     X-ZS-Key header (or "Authorization: Bearer <key>").
//   - Only public_html. Never config.php, .htpasswd, .user.ini, php.ini, the
//     customer photo store (testtag_uploads) or anything in .git.
//   - Every overwrite backs up the old file first; nothing is deleted (it is
//     moved to ~/zs-mcp/trash); every change is logged and can be undone.
//
// State lives OUTSIDE public_html, in ~/zs-mcp/:
//   config.json  {"key": "..."}  - created on first visit if missing
//   log.jsonl    one line per change (and per refused key)
//   backups/     copies of files before they were changed
//   trash/       files "deleted" through the connector
//
// Transport: MCP Streamable HTTP, stateless (POST JSON-RPC, JSON responses).
// Written for PHP 7.4+.

declare(strict_types=1);

const ZS_MCP_VERSION   = '1.0.0';
const ZS_MAX_READ      = 2 * 1024 * 1024;   // 2 MB
const ZS_MAX_WRITE     = 8 * 1024 * 1024;   // 8 MB
const ZS_MAX_LIST      = 2000;
const ZS_PROTOCOLS     = ['2025-06-18', '2025-03-26', '2024-11-05'];

// Paths can be overridden for testing (never set these on the live server).
$ZS_SITE  = getenv('ZS_MCP_SITE_ROOT') ?: realpath(__DIR__ . '/..');           // public_html
$ZS_STATE = getenv('ZS_MCP_STATE_DIR') ?: dirname((string)$ZS_SITE) . '/zs-mcp'; // ~/zs-mcp

// ---------------------------------------------------------------------------
// HTTP plumbing
// ---------------------------------------------------------------------------

function zs_send(int $code, $body = null, array $headers = []): void {
    http_response_code($code);
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    foreach ($headers as $h) header($h);
    if ($body !== null) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }
    exit;
}

function zs_state_dir(): string {
    global $ZS_STATE;
    foreach (['', '/backups', '/trash'] as $sub) {
        $d = $ZS_STATE . $sub;
        if (!is_dir($d) && !@mkdir($d, 0700, true)) {
            zs_send(500, ['error' => 'Could not create ' . $d]);
        }
    }
    $deny = $ZS_STATE . '/.htaccess';   // belt and braces if it ever ends up web-visible
    if (!file_exists($deny)) @file_put_contents($deny, "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Order allow,deny\n    Deny from all\n</IfModule>\n");
    return $ZS_STATE;
}

function zs_config(): array {
    $file = zs_state_dir() . '/config.json';
    if (!file_exists($file)) {
        // First visit: make a key. It is NOT shown here - read it in cPanel's
        // File Manager (~/zs-mcp/config.json), so nobody who finds this URL
        // first can see it.
        $key = 'zsk_' . bin2hex(random_bytes(32));
        file_put_contents($file, json_encode(['key' => $key, 'created' => gmdate('c')], JSON_PRETTY_PRINT) . "\n", LOCK_EX);
        @chmod($file, 0600);
        zs_send(201, [
            'setup' => 'A key was created in zs-mcp/config.json in your home folder (next to public_html). '
                     . 'Open it in cPanel File Manager and copy the "key" value into the connector settings.',
        ]);
    }
    $cfg = json_decode((string)file_get_contents($file), true);
    if (!is_array($cfg) || empty($cfg['key']) || strlen((string)$cfg['key']) < 32) {
        zs_send(500, ['error' => 'zs-mcp/config.json is unreadable or its key is too short (32+ characters)']);
    }
    return $cfg;
}

function zs_given_key(): string {
    $h = $_SERVER['HTTP_X_ZS_KEY'] ?? '';
    if ($h !== '') return trim($h);
    $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    if (stripos($auth, 'Bearer ') === 0) return trim(substr($auth, 7));
    return '';
}

function zs_log(array $entry): void {
    $entry = ['time' => gmdate('c'), 'ip' => $_SERVER['REMOTE_ADDR'] ?? ''] + $entry;
    @file_put_contents(zs_state_dir() . '/log.jsonl',
        json_encode($entry, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND | LOCK_EX);
}

// ---------------------------------------------------------------------------
// Paths: everything is relative to public_html and must stay inside it
// ---------------------------------------------------------------------------

class ZsToolError extends Exception {}

function zs_site(): string {
    global $ZS_SITE;
    if (!$ZS_SITE || !is_dir($ZS_SITE)) throw new ZsToolError('Site folder not found');
    return rtrim($ZS_SITE, '/');
}

// Clean a user path into "a/b/c.ext" (no leading slash). "" means the site root.
function zs_clean(string $path): string {
    $path = str_replace('\\', '/', trim($path));
    $path = preg_replace('#^/?public_html(/|$)#', '', $path);
    $parts = [];
    foreach (explode('/', $path) as $p) {
        if ($p === '' || $p === '.') continue;
        if ($p === '..') throw new ZsToolError('".." is not allowed in paths');
        if (strpos($p, "\0") !== false) throw new ZsToolError('Bad path');
        $parts[] = $p;
    }
    return implode('/', $parts);
}

// Why a path is off-limits, or null if it's fine.
function zs_blocked(string $rel): ?string {
    $lower = strtolower($rel);
    $base  = basename($lower);
    if (in_array($base, ['config.php', '.htpasswd', '.user.ini', 'php.ini', 'wp-config.php', '.env'], true)) {
        return "$base holds passwords or server settings and is never read or changed through the connector";
    }
    foreach (explode('/', $lower) as $seg) {
        if ($seg === 'testtag_uploads') return 'customer photos and signatures (testtag_uploads) are off-limits';
        if ($seg === '.git') return '.git folders are off-limits';
    }
    return null;
}

// Absolute path for $rel, checked to be inside public_html (following any
// symlinks). $mustExist: the target itself must exist.
function zs_abs(string $rel, bool $mustExist): string {
    $site = zs_site();
    $why = zs_blocked($rel);
    if ($why !== null) throw new ZsToolError($why);
    $abs = $rel === '' ? $site : $site . '/' . $rel;
    if (file_exists($abs) || is_link($abs)) {
        $real = realpath($abs);
        if ($real === false || ($real !== $site && strpos($real, $site . '/') !== 0)) {
            throw new ZsToolError('That path leads outside public_html');
        }
        return $abs;
    }
    if ($mustExist) throw new ZsToolError("Not found: $rel");
    // New file: the nearest existing parent must be inside the site.
    $parent = dirname($abs);
    while (!file_exists($parent) && $parent !== $site && strlen($parent) > strlen($site)) $parent = dirname($parent);
    $real = realpath($parent);
    if ($real === false || ($real !== $site && strpos($real, $site . '/') !== 0)) {
        throw new ZsToolError('That path leads outside public_html');
    }
    return $abs;
}

function zs_is_text(string $data): bool {
    if ($data === '') return true;
    if (strpos($data, "\0") !== false) return false;
    return function_exists('mb_check_encoding') ? mb_check_encoding($data, 'UTF-8') : (bool)preg_match('//u', $data);
}

function zs_change_id(): string {
    return gmdate('Ymd-His') . '-' . bin2hex(random_bytes(3));
}

// Copy $abs into backups/<id>/<rel> and return the backup's relative path.
function zs_backup(string $abs, string $rel, string $id): string {
    $dest = zs_state_dir() . '/backups/' . $id . '/' . $rel;
    if (!is_dir(dirname($dest)) && !@mkdir(dirname($dest), 0700, true)) throw new ZsToolError('Could not make a backup folder');
    if (!@copy($abs, $dest)) throw new ZsToolError('Could not back up ' . $rel . ' - nothing was changed');
    return 'backups/' . $id . '/' . $rel;
}

function zs_write_atomic(string $abs, string $data): void {
    $dir = dirname($abs);
    if (!is_dir($dir) && !@mkdir($dir, 0755, true)) throw new ZsToolError('Could not create folder ' . $dir);
    $tmp = $dir . '/.zs-tmp-' . bin2hex(random_bytes(4));
    if (@file_put_contents($tmp, $data, LOCK_EX) !== strlen($data)) {
        @unlink($tmp);
        throw new ZsToolError('Could not write the file (disk full or no permission?)');
    }
    $mode = file_exists($abs) ? (fileperms($abs) & 0777) : 0644;
    @chmod($tmp, $mode);
    if (!@rename($tmp, $abs)) {
        @unlink($tmp);
        throw new ZsToolError('Could not replace the file');
    }
}

function zs_read_log(): array {
    $file = zs_state_dir() . '/log.jsonl';
    if (!file_exists($file)) return [];
    $out = [];
    foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $e = json_decode($line, true);
        if (is_array($e) && !empty($e['change'])) $out[] = $e;
    }
    return $out;
}

function zs_fmt_size(int $b): string {
    if ($b >= 1048576) return round($b / 1048576, 1) . ' MB';
    if ($b >= 1024) return round($b / 1024, 1) . ' KB';
    return $b . ' B';
}

// ---------------------------------------------------------------------------
// Tools
// ---------------------------------------------------------------------------

function zs_tools(): array {
    $path = ['type' => 'string', 'description' => 'Path inside public_html, e.g. "testtag-app.html" or "api/services.php". A leading "public_html/" is allowed.'];
    return [
        [
            'name' => 'list_files',
            'title' => 'List files',
            'description' => 'List files and folders in public_html (or a folder inside it), with size and last-modified time.',
            'inputSchema' => ['type' => 'object', 'properties' => [
                'path' => $path + ['default' => ''],
                'recursive' => ['type' => 'boolean', 'default' => false, 'description' => 'Include subfolders (max 2000 entries).'],
            ]],
            'annotations' => ['readOnlyHint' => true],
        ],
        [
            'name' => 'read_file',
            'title' => 'Read a file',
            'description' => 'Read a file from public_html (up to 2 MB). Text comes back as text; images and other binary files as base64.',
            'inputSchema' => ['type' => 'object', 'properties' => ['path' => $path], 'required' => ['path']],
            'annotations' => ['readOnlyHint' => true],
        ],
        [
            'name' => 'write_file',
            'title' => 'Create or replace a file',
            'description' => 'Create or replace a file in public_html. The old version is backed up first and the change can be undone with undo_change. '
                . 'Use content_base64 for binary files, and for PHP/JS if the host\'s firewall rejects the request. '
                . 'Pass expected_sha256 (from read_file) to refuse the write if the file changed since you read it.',
            'inputSchema' => ['type' => 'object', 'properties' => [
                'path' => $path,
                'content' => ['type' => 'string', 'description' => 'New file contents as text.'],
                'content_base64' => ['type' => 'string', 'description' => 'New file contents, base64-encoded (instead of content).'],
                'expected_sha256' => ['type' => 'string', 'description' => 'Optional: SHA-256 the current file must have.'],
                'note' => ['type' => 'string', 'description' => 'Optional: why, shown in the change log.'],
            ], 'required' => ['path']],
            'annotations' => ['destructiveHint' => false, 'idempotentHint' => true],
        ],
        [
            'name' => 'move_to_trash',
            'title' => 'Move a file to the trash',
            'description' => 'Take a file off the site by moving it to ~/zs-mcp/trash (nothing is deleted). Undo with undo_change.',
            'inputSchema' => ['type' => 'object', 'properties' => [
                'path' => $path,
                'note' => ['type' => 'string'],
            ], 'required' => ['path']],
            'annotations' => ['destructiveHint' => true],
        ],
        [
            'name' => 'list_changes',
            'title' => 'List recent changes',
            'description' => 'The change log: what the connector wrote or trashed, when, and the change id to undo it.',
            'inputSchema' => ['type' => 'object', 'properties' => [
                'limit' => ['type' => 'integer', 'default' => 30, 'minimum' => 1, 'maximum' => 500],
                'path' => ['type' => 'string', 'description' => 'Only changes to this file.'],
            ]],
            'annotations' => ['readOnlyHint' => true],
        ],
        [
            'name' => 'undo_change',
            'title' => 'Undo a change',
            'description' => 'Put a file back the way it was before a change (by change id from list_changes). A file the change created is moved to the trash. '
                . 'The undo is itself logged and can be undone.',
            'inputSchema' => ['type' => 'object', 'properties' => [
                'change_id' => ['type' => 'string'],
                'path' => ['type' => 'string', 'description' => 'For a change that touched several files (a deploy): only this file. Omit to undo all of them.'],
            ], 'required' => ['change_id']],
            'annotations' => ['destructiveHint' => true],
        ],
        [
            'name' => 'read_error_log',
            'title' => 'Read PHP error logs',
            'description' => 'The last lines of the PHP error_log files in public_html (the site root and api/ by default).',
            'inputSchema' => ['type' => 'object', 'properties' => [
                'folder' => ['type' => 'string', 'description' => 'Only this folder\'s error_log, e.g. "api".'],
                'lines' => ['type' => 'integer', 'default' => 80, 'minimum' => 1, 'maximum' => 2000],
            ]],
            'annotations' => ['readOnlyHint' => true],
        ],
        [
            'name' => 'site_info',
            'title' => 'Site info',
            'description' => 'PHP version, free disk space, server time and the connector\'s version.',
            'inputSchema' => ['type' => 'object', 'properties' => new stdClass()],
            'annotations' => ['readOnlyHint' => true],
        ],
    ];
}

function zs_arg(array $a, string $k, $default = null) {
    return array_key_exists($k, $a) ? $a[$k] : $default;
}

function tool_list_files(array $a): string {
    $rel = zs_clean((string)zs_arg($a, 'path', ''));
    $abs = zs_abs($rel, true);
    if (!is_dir($abs)) throw new ZsToolError("$rel is a file, not a folder");
    $recursive = (bool)zs_arg($a, 'recursive', false);
    $site = zs_site();
    $rows = [];
    $walk = function (string $dir) use (&$walk, &$rows, $recursive, $site) {
        $names = @scandir($dir) ?: [];
        foreach ($names as $n) {
            if ($n === '.' || $n === '..') continue;
            if (count($rows) >= ZS_MAX_LIST) return;
            $p = $dir . '/' . $n;
            $r = ltrim(substr($p, strlen($site)), '/');
            if (zs_blocked($r) !== null) continue;
            $isDir = is_dir($p);
            $rows[] = ($isDir ? 'dir   ' : 'file  ') . str_pad($isDir ? '' : zs_fmt_size((int)@filesize($p)), 10)
                . gmdate('Y-m-d H:i', (int)@filemtime($p)) . 'Z  ' . $r . ($isDir ? '/' : '');
            if ($isDir && $recursive && !is_link($p)) $walk($p);
        }
    };
    $walk($abs);
    $head = 'public_html/' . $rel . ($rel === '' ? '' : '/') . ' - ' . count($rows) . ' entries'
        . (count($rows) >= ZS_MAX_LIST ? ' (stopped at ' . ZS_MAX_LIST . ')' : '');
    return $head . "\n" . implode("\n", $rows);
}

function tool_read_file(array $a): array {
    $rel = zs_clean((string)zs_arg($a, 'path', ''));
    if ($rel === '') throw new ZsToolError('Give a file path');
    $abs = zs_abs($rel, true);
    if (is_dir($abs)) throw new ZsToolError("$rel is a folder - use list_files");
    $size = (int)filesize($abs);
    if ($size > ZS_MAX_READ) throw new ZsToolError("$rel is " . zs_fmt_size($size) . ' - too big to read (2 MB max)');
    $data = (string)file_get_contents($abs);
    $meta = "public_html/$rel - " . zs_fmt_size($size) . ', modified ' . gmdate('Y-m-d H:i:s', (int)filemtime($abs))
        . 'Z, sha256 ' . hash('sha256', $data);
    if (zs_is_text($data)) return [$meta . "\n\n" . $data];
    return [$meta . "\n\nBinary file, base64 below.", base64_encode($data)];
}

function zs_content_from(array $a): string {
    $b64 = zs_arg($a, 'content_base64');
    if ($b64 !== null && $b64 !== '') {
        $data = base64_decode(preg_replace('/\s+/', '', (string)$b64), true);
        if ($data === false) throw new ZsToolError('content_base64 is not valid base64');
        return $data;
    }
    $c = zs_arg($a, 'content');
    if ($c === null) throw new ZsToolError('Give content or content_base64');
    return (string)$c;
}

// Write one file as part of change $id. Returns the log entry for it.
function zs_put(string $rel, string $data, string $id, ?string $expect): array {
    if ($rel === '') throw new ZsToolError('Give a file path');
    $abs = zs_abs($rel, false);
    if (is_dir($abs)) throw new ZsToolError("$rel is a folder");
    if (strlen($data) > ZS_MAX_WRITE) throw new ZsToolError('Too big (8 MB max)');
    $existed = file_exists($abs);
    $old = $existed ? (string)file_get_contents($abs) : null;
    if ($expect !== null && $expect !== '') {
        $have = $existed ? hash('sha256', $old) : '(none)';
        if (!hash_equals(strtolower($expect), $have)) {
            throw new ZsToolError("$rel has changed since it was read (sha256 is now $have) - nothing was written");
        }
    }
    $newHash = hash('sha256', $data);
    if ($existed && hash('sha256', $old) === $newHash) {
        return ['path' => $rel, 'action' => 'unchanged', 'sha256' => $newHash, 'size' => strlen($data)];
    }
    $backup = $existed ? zs_backup($abs, $rel, $id) : null;
    zs_write_atomic($abs, $data);
    return ['path' => $rel, 'action' => $existed ? 'replaced' : 'created', 'backup' => $backup,
            'sha256' => $newHash, 'old_sha256' => $existed ? hash('sha256', $old) : null, 'size' => strlen($data)];
}

function tool_write_file(array $a): string {
    $rel = zs_clean((string)zs_arg($a, 'path', ''));
    $data = zs_content_from($a);
    $id = zs_change_id();
    $f = zs_put($rel, $data, $id, zs_arg($a, 'expected_sha256'));
    if ($f['action'] === 'unchanged') return "public_html/$rel already has exactly this content - nothing changed.";
    zs_log(['change' => $id, 'tool' => 'write_file', 'note' => (string)zs_arg($a, 'note', ''), 'files' => [$f]]);
    return ucfirst($f['action']) . " public_html/$rel (" . zs_fmt_size($f['size']) . ").\nChange id: $id"
        . ($f['backup'] ? "\nPrevious version backed up; undo_change with this id puts it back." : "\nNew file; undo_change with this id moves it to the trash.");
}

function tool_move_to_trash(array $a): string {
    $rel = zs_clean((string)zs_arg($a, 'path', ''));
    if ($rel === '') throw new ZsToolError('Give a file path');
    $abs = zs_abs($rel, true);
    if (is_dir($abs)) throw new ZsToolError('Folders can\'t be trashed through the connector - move the files one at a time');
    $id = zs_change_id();
    $dest = zs_state_dir() . '/trash/' . $id . '/' . $rel;
    if (!is_dir(dirname($dest)) && !@mkdir(dirname($dest), 0700, true)) throw new ZsToolError('Could not make a trash folder');
    if (!@rename($abs, $dest)) throw new ZsToolError('Could not move the file');
    zs_log(['change' => $id, 'tool' => 'move_to_trash', 'note' => (string)zs_arg($a, 'note', ''),
            'files' => [['path' => $rel, 'action' => 'trashed', 'backup' => 'trash/' . $id . '/' . $rel]]]);
    return "Moved public_html/$rel to the trash.\nChange id: $id (undo_change puts it back)";
}

function tool_list_changes(array $a): string {
    $limit = max(1, min(500, (int)zs_arg($a, 'limit', 30)));
    $only = zs_arg($a, 'path') !== null ? zs_clean((string)$a['path']) : null;
    $log = array_reverse(zs_read_log());
    $lines = [];
    foreach ($log as $e) {
        $files = $e['files'] ?? [];
        if ($only !== null) $files = array_values(array_filter($files, function ($f) use ($only) { return ($f['path'] ?? '') === $only; }));
        if ($only !== null && !$files) continue;
        $desc = [];
        foreach (array_slice($files, 0, 20) as $f) $desc[] = ($f['action'] ?? '?') . ' ' . ($f['path'] ?? '?');
        if (count($files) > 20) $desc[] = '... +' . (count($files) - 20) . ' more';
        $lines[] = $e['change'] . '  ' . $e['time'] . '  ' . ($e['tool'] ?? '') . (($e['note'] ?? '') !== '' ? '  "' . $e['note'] . '"' : '')
            . "\n    " . implode("\n    ", $desc);
        if (count($lines) >= $limit) break;
    }
    return $lines ? implode("\n", $lines) : 'No changes logged yet.';
}

function tool_undo_change(array $a): string {
    $id = trim((string)zs_arg($a, 'change_id', ''));
    $only = zs_arg($a, 'path') !== null ? zs_clean((string)$a['path']) : null;
    $entry = null;
    foreach (zs_read_log() as $e) if (($e['change'] ?? '') === $id) $entry = $e;
    if ($entry === null) throw new ZsToolError("No change with id $id - see list_changes");
    $state = zs_state_dir();
    $undoId = zs_change_id();
    $done = [];
    $report = [];
    foreach ($entry['files'] ?? [] as $f) {
        $rel = (string)($f['path'] ?? '');
        if ($only !== null && $rel !== $only) continue;
        $action = $f['action'] ?? '';
        if ($action === 'unchanged') continue;
        $abs = zs_abs($rel, false);
        if ($action === 'created') {
            if (!file_exists($abs)) { $report[] = "skipped $rel (already gone)"; continue; }
            $dest = $state . '/trash/' . $undoId . '/' . $rel;
            @mkdir(dirname($dest), 0700, true);
            if (!@rename($abs, $dest)) throw new ZsToolError("Could not move $rel to the trash");
            $done[] = ['path' => $rel, 'action' => 'trashed', 'backup' => 'trash/' . $undoId . '/' . $rel];
            $report[] = "removed $rel (it was new) - now in the trash";
            continue;
        }
        $src = $state . '/' . ($f['backup'] ?? '');
        if (empty($f['backup']) || !file_exists($src)) { $report[] = "skipped $rel (no backup kept)"; continue; }
        $data = (string)file_get_contents($src);
        if ($action === 'trashed') {
            if (file_exists($abs)) {
                $done[] = zs_put($rel, $data, $undoId, null);
            } else {
                @mkdir(dirname($abs), 0755, true);
                if (!@rename($src, $abs)) throw new ZsToolError("Could not restore $rel");
                $done[] = ['path' => $rel, 'action' => 'created'];
            }
            $report[] = "restored $rel from the trash";
        } else {
            $done[] = zs_put($rel, $data, $undoId, null);
            $report[] = "restored the previous $rel";
        }
    }
    if (!$report) throw new ZsToolError($only !== null ? "Change $id didn't touch $only" : "Nothing to undo in $id");
    if ($done) zs_log(['change' => $undoId, 'tool' => 'undo_change', 'note' => "undo $id" . ($only ? " ($only)" : ''), 'files' => $done]);
    return implode("\n", $report) . ($done ? "\nUndo logged as $undoId (undo that to redo)." : '');
}

function tool_read_error_log(array $a): string {
    $n = max(1, min(2000, (int)zs_arg($a, 'lines', 80)));
    $site = zs_site();
    $folders = zs_arg($a, 'folder') !== null ? [zs_clean((string)$a['folder'])] : ['', 'api'];
    $out = [];
    foreach ($folders as $f) {
        $rel = ($f === '' ? '' : $f . '/') . 'error_log';
        $abs = zs_abs($rel, false);
        if (!file_exists($abs)) { $out[] = "== public_html/$rel: none"; continue; }
        $size = (int)filesize($abs);
        $fh = fopen($abs, 'rb');
        $chunk = min($size, 512 * 1024);
        fseek($fh, -$chunk, SEEK_END);
        $tail = (string)fread($fh, $chunk);
        fclose($fh);
        $lines = preg_split('/\r?\n/', rtrim($tail));
        if ($chunk < $size) array_shift($lines);  // first line is probably cut
        $lines = array_slice($lines, -$n);
        $out[] = "== public_html/$rel (" . zs_fmt_size($size) . ', last ' . count($lines) . " lines)\n" . implode("\n", $lines);
    }
    return implode("\n\n", $out);
}

function tool_site_info(array $a): string {
    $site = zs_site();
    $free = @disk_free_space($site);
    return implode("\n", [
        'Connector ' . ZS_MCP_VERSION,
        'PHP ' . PHP_VERSION,
        'Server time ' . date('Y-m-d H:i:s T'),
        'Free disk ' . ($free === false ? 'unknown' : zs_fmt_size((int)$free)),
        'Changes logged ' . count(zs_read_log()),
    ]);
}

// Deploy several files as ONE change (used by the GitHub deploy workflow):
// all are checked first, then written; one change id undoes the lot.
function tool_deploy_files(array $a): string {
    $files = zs_arg($a, 'files');
    if (!is_array($files) || !$files) throw new ZsToolError('Give files: [{path, content_base64}]');
    $prepared = [];
    foreach ($files as $f) {
        if (!is_array($f)) throw new ZsToolError('Each file needs path and content_base64');
        $rel = zs_clean((string)($f['path'] ?? ''));
        zs_abs($rel, false);                       // path check before anything is written
        $prepared[] = [$rel, zs_content_from($f)];
    }
    $id = zs_change_id();
    $done = [];
    $report = [];
    try {
        foreach ($prepared as [$rel, $data]) {
            $r = zs_put($rel, $data, $id, null);
            if ($r['action'] !== 'unchanged') $done[] = $r;
            $report[] = str_pad($r['action'], 10) . $rel;
        }
    } finally {
        if ($done) zs_log(['change' => $id, 'tool' => 'deploy_files', 'note' => (string)zs_arg($a, 'note', ''), 'files' => $done]);
    }
    return count($done) . ' of ' . count($prepared) . " files changed.\n" . implode("\n", $report)
        . ($done ? "\nChange id: $id (undo_change puts every file back)" : '');
}

// SHA-256 of several files at once (missing files -> null), so a deploy can
// skip the ones that haven't changed.
function tool_file_hashes(array $a): string {
    $paths = zs_arg($a, 'paths');
    if (!is_array($paths) || !$paths) throw new ZsToolError('Give paths: ["a.js", ...]');
    $out = [];
    foreach (array_slice($paths, 0, 500) as $p) {
        $rel = zs_clean((string)$p);
        try {
            $abs = zs_abs($rel, false);
            $out[$rel] = (file_exists($abs) && is_file($abs)) ? hash_file('sha256', $abs) : null;
        } catch (ZsToolError $e) {
            $out[$rel] = 'refused: ' . $e->getMessage();
        }
    }
    return json_encode($out, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
}

$ZS_HANDLERS = [
    'file_hashes' => 'tool_file_hashes',
    'list_files' => 'tool_list_files', 'read_file' => 'tool_read_file', 'write_file' => 'tool_write_file',
    'move_to_trash' => 'tool_move_to_trash', 'list_changes' => 'tool_list_changes', 'undo_change' => 'tool_undo_change',
    'read_error_log' => 'tool_read_error_log', 'site_info' => 'tool_site_info', 'deploy_files' => 'tool_deploy_files',
];

function zs_tool_list(): array {
    $tools = zs_tools();
    $tools[] = [
        'name' => 'file_hashes',
        'title' => 'File checksums',
        'description' => 'SHA-256 of several files in public_html (null if missing), as JSON. Used to check what a deploy needs to send.',
        'inputSchema' => ['type' => 'object', 'properties' => [
            'paths' => ['type' => 'array', 'items' => ['type' => 'string']],
        ], 'required' => ['paths']],
        'annotations' => ['readOnlyHint' => true],
    ];
    $tools[] = [
        'name' => 'deploy_files',
        'title' => 'Deploy several files',
        'description' => 'Write several files as one change (one id undoes them all). Each file: {path, content_base64}. Used by the GitHub deploy workflow.',
        'inputSchema' => ['type' => 'object', 'properties' => [
            'files' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
                'path' => ['type' => 'string'], 'content_base64' => ['type' => 'string'], 'content' => ['type' => 'string'],
            ], 'required' => ['path']]],
            'note' => ['type' => 'string'],
        ], 'required' => ['files']],
        'annotations' => ['destructiveHint' => false],
    ];
    return $tools;
}

// ---------------------------------------------------------------------------
// JSON-RPC
// ---------------------------------------------------------------------------

function zs_rpc(array $msg): ?array {
    global $ZS_HANDLERS;
    $id = $msg['id'] ?? null;
    $method = $msg['method'] ?? '';
    $isNotification = !array_key_exists('id', $msg);
    $ok = function ($result) use ($id) { return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result]; };
    $err = function (int $code, string $m) use ($id) { return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $m]]; };

    if ($isNotification) return null;   // notifications/initialized, cancelled... nothing to say

    switch ($method) {
        case 'initialize':
            $want = (string)($msg['params']['protocolVersion'] ?? '');
            return $ok([
                'protocolVersion' => in_array($want, ZS_PROTOCOLS, true) ? $want : ZS_PROTOCOLS[0],
                'capabilities' => ['tools' => ['listChanged' => false]],
                'serverInfo' => ['name' => 'zoltanstudios-site', 'title' => 'ZoltanStudios website (cPanel)', 'version' => ZS_MCP_VERSION],
                'instructions' => 'Files of zoltanstudios.au (public_html). Every write is backed up and logged; use list_changes and undo_change to roll back. '
                    . 'Read a file (and pass its sha256 as expected_sha256) before replacing it. config.php and customer uploads are off-limits.',
            ]);
        case 'ping':
            return $ok(new stdClass());
        case 'tools/list':
            return $ok(['tools' => zs_tool_list()]);
        case 'tools/call':
            $name = (string)($msg['params']['name'] ?? '');
            $args = $msg['params']['arguments'] ?? [];
            if (!isset($ZS_HANDLERS[$name])) return $err(-32602, "Unknown tool: $name");
            if (!is_array($args)) $args = [];
            try {
                $res = call_user_func($ZS_HANDLERS[$name], $args);
                $content = [];
                foreach ((array)$res as $part) $content[] = ['type' => 'text', 'text' => (string)$part];
                return $ok(['content' => $content, 'isError' => false]);
            } catch (ZsToolError $e) {
                return $ok(['content' => [['type' => 'text', 'text' => $e->getMessage()]], 'isError' => true]);
            } catch (Throwable $e) {
                zs_log(['error' => get_class($e) . ': ' . $e->getMessage(), 'tool' => $name]);
                return $ok(['content' => [['type' => 'text', 'text' => 'Server error: ' . $e->getMessage()]], 'isError' => true]);
            }
        case 'resources/list':
            return $ok(['resources' => []]);
        case 'prompts/list':
            return $ok(['prompts' => []]);
        default:
            return $err(-32601, "Method not found: $method");
    }
}

// ---------------------------------------------------------------------------
// Entry
// ---------------------------------------------------------------------------

if (php_sapi_name() !== 'cli' || getenv('ZS_MCP_SERVE')) {
    $cfg = zs_config();
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if ($method === 'OPTIONS') zs_send(204, null, ['Allow: POST, OPTIONS']);
    if ($method !== 'POST') zs_send(405, ['error' => 'This is an MCP endpoint - POST JSON-RPC only'], ['Allow: POST']);

    $given = zs_given_key();
    if ($given === '' || !hash_equals((string)$cfg['key'], $given)) {
        zs_log(['refused' => $given === '' ? 'no key' : 'wrong key']);
        usleep(300000);
        zs_send(401, ['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32001, 'message' => 'Missing or wrong key (X-ZS-Key header)']]);
    }

    $raw = (string)file_get_contents('php://input');
    $body = json_decode($raw, true);
    if (!is_array($body)) zs_send(400, ['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32700, 'message' => 'Parse error']]);

    $isBatch = array_keys($body) === range(0, count($body) - 1);
    $replies = [];
    foreach ($isBatch ? $body : [$body] as $m) {
        $r = is_array($m) ? zs_rpc($m) : ['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32600, 'message' => 'Invalid request']];
        if ($r !== null) $replies[] = $r;
    }
    if (!$replies) zs_send(202);
    zs_send(200, $isBatch ? $replies : $replies[0]);
}
