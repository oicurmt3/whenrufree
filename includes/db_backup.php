<?php
/**
 * includes/db_backup.php - The site owner's whole-database and config.php backups.
 *
 * cleanup.php runs this before deleting anything, and Admin has a Back up now button.
 * A gzipped SQL dump is written to
 * ../whenrufree_backups. Locked copies can also go to Cloudflare R2, Google Drive and email,
 * each only when its config.php 'backup' values are filled in. Plain copies never leave the server.
 * tools/backup-tool.php (not uploaded) opens the locked copies.
 */

declare(strict_types=1);

const DB_BACKUP_DEFAULT_DAYS = 14;
const DB_BACKUP_MAX_DAYS = 30;
/** Tables whose structure is kept but whose short-lived rows are not. */
const DB_BACKUP_EMPTY_TABLES = ['account_sessions', 'account_app_links', 'api_rate_limit', 'access_grants', 'access_attempts', 'user_sessions', 'group_sessions'];
const DB_BACKUP_CHUNK = 1048576;
const DB_BACKUP_EMAIL_MAX = 15 * 1048576;

/** @return array{enabled: bool, keep_days: int} */
function dbBackupSettings(mixed $raw): array {
    $raw = is_array($raw) ? $raw : [];
    $days = is_numeric($raw['keep_days'] ?? null) ? (int)$raw['keep_days'] : DB_BACKUP_DEFAULT_DAYS;
    return ['enabled' => ($raw['enabled'] ?? true) !== false, 'keep_days' => max(1, min(DB_BACKUP_MAX_DAYS, $days))];
}

function dbBackupDir(array $config): string {
    $custom = trim((string)($config['backup']['dir'] ?? ''));
    $site = rtrim(str_replace('\\', '/', dirname(__DIR__)), '/');
    $dir = rtrim(str_replace('\\', '/', $custom !== '' ? $custom : dirname($site) . '/whenrufree_backups'), '/');
    if ($dir === $site || str_starts_with($dir . '/', $site . '/')) throw new RuntimeException('Backup folder must be outside the site');
    foreach (['public_html', 'sandgroper.net'] as $web) {
        if (in_array($web, explode('/', $dir), true)) throw new RuntimeException('Backup folder must be outside every website folder');
    }
    return $dir;
}

function dbBackupEnsureDir(string $dir): void {
    if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) throw new RuntimeException('Could not create the backup folder');
    @chmod($dir, 0700);
}

function dbBackupCfg(array $config, string $section): array {
    $v = $config['backup'][$section] ?? [];
    return is_array($v) ? $v : [];
}

function dbBackupKey(array $config): ?string {
    $hex = trim((string)($config['backup']['key'] ?? ''));
    return preg_match('/^[a-f0-9]{64}$/i', $hex) ? (string)hex2bin($hex) : null;
}

/** @return array{public: string, private: string}|null */
function dbBackupConfigKeys(array $config): ?array {
    $b = dbBackupCfg($config, 'config');
    $public = base64_decode((string)($b['public_key'] ?? ''), true);
    $private = trim((string)($b['locked_private_key'] ?? ''));
    if (!$public || !str_contains($public, 'BEGIN PUBLIC KEY') || !str_starts_with($private, 'wruf1.')) return null;
    return ['public' => $public, 'private' => $private];
}

function dbBackupR2Ready(array $config): bool {
    $r = dbBackupCfg($config, 'r2');
    foreach (['account_id', 'bucket', 'access_key_id', 'secret_access_key'] as $k) if (!dbBackupFilled($r[$k] ?? '')) return false;
    return (bool)preg_match('/^[a-f0-9]{32}$/i', trim((string)$r['account_id'])) && (bool)preg_match('/^[a-z0-9-]{3,63}$/', trim((string)$r['bucket']));
}

function dbBackupDriveReady(array $config): bool {
    $d = dbBackupCfg($config, 'google_drive');
    foreach (['client_id', 'client_secret', 'refresh_token'] as $k) if (!dbBackupFilled($d[$k] ?? '')) return false;
    return true;
}

/** Set and not left as a config.example.php placeholder. */
function dbBackupFilled(mixed $value): bool {
    $v = trim((string)$value);
    return $v !== '' && stripos($v, 'example') === false;
}

function dbBackupEmailReady(array $config): bool {
    $e = dbBackupCfg($config, 'email');
    return dbBackupFilled($e['to'] ?? '') && filter_var(trim((string)($e['to'] ?? '')), FILTER_VALIDATE_EMAIL) !== false
        && filter_var(trim((string)($e['from'] ?? '')), FILTER_VALIDATE_EMAIL) !== false;
}

function dbBackupReadState(string $dir): array {
    $raw = @file_get_contents($dir . '/status.json');
    $s = $raw !== false ? json_decode($raw, true) : null;
    return is_array($s) ? $s : [];
}

function dbBackupWriteState(string $dir, array $state): void {
    file_put_contents($dir . '/status.json', json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), LOCK_EX);
    @chmod($dir . '/status.json', 0600);
}

/** What Admin > Setup shows. Holds no secrets. */
function dbBackupStatus(array $config): array {
    try {
        $state = dbBackupReadState(dbBackupDir($config));
    } catch (Throwable $e) {
        $state = ['db' => ['ok' => false, 'note' => $e->getMessage()]];
    }
    $key = dbBackupKey($config) !== null;
    $dest = [];
    foreach (['r2' => dbBackupR2Ready($config), 'google_drive' => dbBackupDriveReady($config), 'email' => dbBackupEmailReady($config)] as $name => $on) {
        $s = is_array($state[$name] ?? null) ? $state[$name] : [];
        if ($name === 'email' && dbBackupConfigKeys($config) === null) $on = false;
        $dest[$name] = ['set_up' => $on && $key, 'ok' => $s['ok'] ?? null, 'at' => $s['at'] ?? null, 'note' => (string)($s['note'] ?? '')];
    }
    $db = is_array($state['db'] ?? null) ? $state['db'] : [];
    return [
        'at' => $db['at'] ?? null,
        'ok' => $db['ok'] ?? null,
        'size' => (int)($db['size'] ?? 0),
        'note' => (string)($db['note'] ?? ''),
        'config_locked' => dbBackupConfigKeys($config) !== null,
        'destinations' => $dest,
    ];
}

// -------------------------
// SQL dump
// -------------------------

function dbBackupIdent(string $name): string {
    return '`' . str_replace('`', '``', $name) . '`';
}

function dbBackupWrite(PDO $pdo, string $path): void {
    $buffered = defined('Pdo\Mysql::ATTR_USE_BUFFERED_QUERY') ? constant('Pdo\Mysql::ATTR_USE_BUFFERED_QUERY') : PDO::MYSQL_ATTR_USE_BUFFERED_QUERY;
    $gz = gzopen($path, 'wb6');
    if ($gz === false) throw new RuntimeException('Could not write the backup');
    try {
        $put = function (string $s) use ($gz): void {
            if (gzwrite($gz, $s) === false) throw new RuntimeException('Backup write failed');
        };
        $put("-- WhenRUFree database backup\nSET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS = 0;\nSET SQL_MODE = 'NO_AUTO_VALUE_ON_ZERO';\n\n");
        $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $pdo->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT');
        $tables = $pdo->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")->fetchAll(PDO::FETCH_NUM);
        foreach ($tables as [$name]) {
            $id = dbBackupIdent((string)$name);
            $create = (string)$pdo->query('SHOW CREATE TABLE ' . $id)->fetch(PDO::FETCH_NUM)[1];
            $put("DROP TABLE IF EXISTS {$id};\n{$create};\n");
            if (in_array($name, DB_BACKUP_EMPTY_TABLES, true)) { $put("\n"); continue; }

            $cols = [];
            $binary = [];
            foreach ($pdo->query('SHOW COLUMNS FROM ' . $id)->fetchAll(PDO::FETCH_ASSOC) as $i => $c) {
                $cols[] = dbBackupIdent((string)$c['Field']);
                $binary[$i] = (bool)preg_match('/binary|blob|bit/i', (string)$c['Type']);
            }
            $head = "INSERT INTO {$id} (" . implode(',', $cols) . ') VALUES ';
            $pdo->setAttribute($buffered, false);
            $stmt = $pdo->query('SELECT * FROM ' . $id);
            $batch = [];
            $bytes = 0;
            while (($row = $stmt->fetch(PDO::FETCH_NUM)) !== false) {
                $vals = [];
                foreach ($row as $i => $v) {
                    if ($v === null) $vals[] = 'NULL';
                    elseif ($binary[$i]) $vals[] = $v === '' ? "''" : '0x' . bin2hex((string)$v);
                    else $vals[] = $pdo->quote((string)$v);
                }
                $line = '(' . implode(',', $vals) . ')';
                $batch[] = $line;
                $bytes += strlen($line);
                if ($bytes > 262144) {
                    $put($head . implode(",\n", $batch) . ";\n");
                    $batch = [];
                    $bytes = 0;
                }
            }
            $stmt->closeCursor();
            $pdo->setAttribute($buffered, true);
            if ($batch) $put($head . implode(",\n", $batch) . ";\n");
            $put("\n");
        }
        $pdo->exec('COMMIT');
        $put("SET FOREIGN_KEY_CHECKS = 1;\n");
    } finally {
        gzclose($gz);
    }
}

// -------------------------
// Locking
// -------------------------

/**
 * AES-256-GCM in 1 MiB chunks. Layout: 'WRUFDB1' then per chunk a last flag (1), IV (12), tag (16),
 * length (4) and ciphertext. The chunk number and last-chunk flag are authenticated.
 */
function dbBackupEncryptFile(string $in, string $out, string $key): void {
    $src = fopen($in, 'rb');
    $dst = fopen($out, 'wb');
    if ($src === false || $dst === false) throw new RuntimeException('Could not lock the backup');
    @chmod($out, 0600);
    $size = (int)filesize($in);
    fwrite($dst, 'WRUFDB1');
    $done = 0;
    $n = 0;
    do {
        $chunk = (string)fread($src, DB_BACKUP_CHUNK);
        $done += strlen($chunk);
        $last = $done >= $size;
        $iv = random_bytes(12);
        $tag = '';
        $ct = openssl_encrypt($chunk, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, pack('Nc', $n++, $last ? 1 : 0));
        if ($ct === false) throw new RuntimeException('Could not lock the backup');
        fwrite($dst, pack('c', $last ? 1 : 0) . $iv . $tag . pack('N', strlen($ct)) . $ct);
    } while (!$last);
    fclose($src);
    fclose($dst);
}

/** Locks config.php with the public key. The password-protected private key travels with it. */
function dbBackupSealConfig(string $configPath, array $keys): string {
    $pub = openssl_pkey_get_public($keys['public']);
    if ($pub === false) throw new RuntimeException('Invalid config backup public key');
    $data = (string)file_get_contents($configPath);
    $sealed = '';
    $envKeys = [];
    $iv = null;
    if (!openssl_seal($data, $sealed, $envKeys, [$pub], 'aes-256-cbc', $iv)) throw new RuntimeException('Could not lock config.php');
    return (string)json_encode([
        'format' => 'wruf-config-1',
        'key' => base64_encode($envKeys[0]),
        'iv' => base64_encode((string)$iv),
        'data' => base64_encode($sealed),
        'private_key' => $keys['private'],
    ]);
}

// -------------------------
// Destinations
// -------------------------

/** @return array{0: int, 1: string} */
function dbBackupHttp(string $method, string $url, array $headers = [], ?string $body = null): array {
    $ch = curl_init($url);
    $opts = [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_TIMEOUT => 300,
    ];
    if ($body !== null) $opts[CURLOPT_POSTFIELDS] = $body;
    curl_setopt_array($ch, $opts);
    $res = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    unset($ch);
    if ($res === false) throw new RuntimeException('Network request failed');
    return [$code, (string)$res];
}

function dbBackupR2Put(array $config, string $object, string $body): void {
    $r = dbBackupCfg($config, 'r2');
    $host = trim((string)$r['account_id']) . '.r2.cloudflarestorage.com';
    $path = '/' . trim((string)$r['bucket']) . '/' . implode('/', array_map('rawurlencode', explode('/', $object)));
    $amz = gmdate('Ymd\THis\Z');
    $date = substr($amz, 0, 8);
    $hash = hash('sha256', $body);
    $signed = 'host;x-amz-content-sha256;x-amz-date';
    $canonical = "PUT\n{$path}\n\nhost:{$host}\nx-amz-content-sha256:{$hash}\nx-amz-date:{$amz}\n\n{$signed}\n{$hash}";
    $scope = "{$date}/auto/s3/aws4_request";
    $k = hash_hmac('sha256', $date, 'AWS4' . trim((string)$r['secret_access_key']), true);
    foreach (['auto', 's3', 'aws4_request'] as $part) $k = hash_hmac('sha256', $part, $k, true);
    $sig = hash_hmac('sha256', "AWS4-HMAC-SHA256\n{$amz}\n{$scope}\n" . hash('sha256', $canonical), $k);
    $auth = 'Authorization: AWS4-HMAC-SHA256 Credential=' . trim((string)$r['access_key_id']) . "/{$scope}, SignedHeaders={$signed}, Signature={$sig}";
    [$code] = dbBackupHttp('PUT', 'https://' . $host . $path, [
        'Expect:', "x-amz-content-sha256: {$hash}", "x-amz-date: {$amz}", $auth, 'Content-Type: application/octet-stream',
    ], $body);
    if ($code < 200 || $code > 299) throw new RuntimeException("R2 answered {$code}");
}

function dbBackupDriveToken(array $config): string {
    $d = dbBackupCfg($config, 'google_drive');
    [$code, $res] = dbBackupHttp('POST', 'https://oauth2.googleapis.com/token', ['Content-Type: application/x-www-form-urlencoded'], http_build_query([
        'client_id' => trim((string)$d['client_id']),
        'client_secret' => trim((string)$d['client_secret']),
        'refresh_token' => trim((string)$d['refresh_token']),
        'grant_type' => 'refresh_token',
    ]));
    $token = json_decode($res, true)['access_token'] ?? '';
    if ($code !== 200 || $token === '') throw new RuntimeException("Google Drive sign-in answered {$code}");
    return (string)$token;
}

function dbBackupDriveCall(string $token, string $method, string $url, ?string $body = null, string $type = 'application/json'): mixed {
    [$code, $res] = dbBackupHttp($method, $url, ['Expect:', "Authorization: Bearer {$token}", "Content-Type: {$type}"], $body);
    if ($code < 200 || $code > 299) throw new RuntimeException("Google Drive answered {$code}");
    return json_decode($res, true);
}

function dbBackupDriveList(string $token, string $q): array {
    $files = [];
    $page = '';
    do {
        $query = http_build_query(['q' => $q . ' and trashed = false', 'fields' => 'nextPageToken,files(id,name)', 'pageSize' => 1000]
            + ($page !== '' ? ['pageToken' => $page] : []));
        $r = dbBackupDriveCall($token, 'GET', 'https://www.googleapis.com/drive/v3/files?' . $query);
        foreach ($r['files'] ?? [] as $f) $files[] = $f;
        $page = (string)($r['nextPageToken'] ?? '');
    } while ($page !== '');
    return $files;
}

function dbBackupDriveFolder(string $token): string {
    $found = dbBackupDriveList($token, "name = 'WhenRUFree backups' and mimeType = 'application/vnd.google-apps.folder'");
    if ($found) return (string)$found[0]['id'];
    $r = dbBackupDriveCall($token, 'POST', 'https://www.googleapis.com/drive/v3/files', (string)json_encode([
        'name' => 'WhenRUFree backups', 'mimeType' => 'application/vnd.google-apps.folder',
    ]));
    return (string)$r['id'];
}

function dbBackupDriveUpload(string $token, string $folder, string $name, string $body): string {
    $session = '';
    $ch = curl_init('https://www.googleapis.com/upload/drive/v3/files?uploadType=resumable&fields=id');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => (string)json_encode(['name' => $name, 'parents' => [$folder]]),
        CURLOPT_HTTPHEADER => ["Authorization: Bearer {$token}", 'Content-Type: application/json; charset=UTF-8', 'X-Upload-Content-Type: application/octet-stream'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_TIMEOUT => 60,
        CURLOPT_HEADERFUNCTION => function ($c, string $line) use (&$session): int {
            if (stripos($line, 'location:') === 0) $session = trim(substr($line, 9));
            return strlen($line);
        },
    ]);
    curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    unset($ch);
    if ($code !== 200 || !str_starts_with($session, 'https://www.googleapis.com/')) throw new RuntimeException("Google Drive answered {$code}");
    $r = dbBackupDriveCall($token, 'PUT', $session, $body, 'application/octet-stream');
    return (string)$r['id'];
}

/** @param array<string, string> $files name => contents */
function dbBackupEmail(array $config, array $files, string $subject): string {
    $e = dbBackupCfg($config, 'email');
    $total = array_sum(array_map('strlen', $files));
    $boundary = 'wruf' . bin2hex(random_bytes(8));
    $text = $total > DB_BACKUP_EMAIL_MAX
        ? 'The WhenRUFree backup is too large to email. Use the copies on Cloudflare R2 or Google Drive.'
        : 'Your locked WhenRUFree backup is attached. Open it with tools/backup-tool.php.';
    $body = "--{$boundary}\r\nContent-Type: text/plain; charset=UTF-8\r\n\r\n{$text}\r\n";
    if ($total <= DB_BACKUP_EMAIL_MAX) {
        foreach ($files as $name => $data) {
            $body .= "--{$boundary}\r\nContent-Type: application/octet-stream; name=\"{$name}\"\r\n"
                . "Content-Transfer-Encoding: base64\r\nContent-Disposition: attachment; filename=\"{$name}\"\r\n\r\n"
                . chunk_split(base64_encode($data));
        }
    }
    $body .= "--{$boundary}--\r\n";
    $from = trim((string)$e['from']);
    $headers = "From: WhenRUFree <{$from}>\r\nMIME-Version: 1.0\r\nContent-Type: multipart/mixed; boundary=\"{$boundary}\"";
    if (!@mail(trim((string)$e['to']), $subject, $body, $headers, '-f' . $from)) throw new RuntimeException('The server did not send the email');
    return $total > DB_BACKUP_EMAIL_MAX ? 'Too large to attach' : '';
}

// -------------------------
// The run
// -------------------------

/** Database backup name => its date. */
function dbBackupDateOf(string $name): ?string {
    return preg_match('/^db_(\d{4}-\d{2}-\d{2})\.sql\.gz(\.enc)?$/', $name, $m) ? $m[1] : null;
}

/**
 * Makes a backup, one run at a time.
 * $fresh is the Admin "Back up now" button: it replaces today's copy and refuses when another run is busy.
 * The clean-up job reuses today's copy and waits for a run in progress.
 */
function dbBackupRun(PDO $pdo, array $config, string $configPath, array $settings, bool $fresh = false): array {
    $dir = dbBackupDir($config);
    if ($fresh && !$settings['enabled']) throw new RuntimeException('Tick Backups on and save first');
    if (!$settings['enabled'] && !is_dir($dir)) return ['Skipped: switched off'];
    dbBackupEnsureDir($dir);
    $lock = @fopen($dir . '/.lock', 'c');
    if ($lock === false) throw new RuntimeException('Could not lock the backup folder');
    @chmod($dir . '/.lock', 0600);
    try {
        $got = flock($lock, LOCK_EX | LOCK_NB);
        for ($i = 0; !$got && !$fresh && $i < 300; $i++) {
            sleep(1);
            $got = flock($lock, LOCK_EX | LOCK_NB);
        }
        if (!$got) throw new RuntimeException('A backup is already running. Try again in a minute.');
        return dbBackupRunLocked($pdo, $config, $configPath, $settings, $dir, $fresh);
    } finally {
        fclose($lock);
    }
}

function dbBackupRunLocked(PDO $pdo, array $config, string $configPath, array $settings, string $dir, bool $fresh): array {
    if (!$settings['enabled']) {
        if (is_dir($dir)) {
            foreach (glob($dir . '/db_*.sql.gz*') ?: [] as $f) @unlink($f);
            $state = dbBackupReadState($dir);
            $state['db'] = ['ok' => null, 'note' => 'Switched off'];
            dbBackupWriteState($dir, $state);
        }
        return ['Skipped: switched off'];
    }
    dbBackupEnsureDir($dir);
    $state = dbBackupReadState($dir);
    $now = gmdate('Y-m-d\TH:i:s\Z');
    $today = gmdate('Y-m-d');
    $cutoff = gmdate('Y-m-d', time() - ($settings['keep_days'] - 1) * 86400);
    $log = [];

    $file = "{$dir}/db_{$today}.sql.gz";
    if ($fresh || !is_file($file)) {
        $tmp = $file . '.tmp';
        try {
            dbBackupWrite($pdo, $tmp);
            @chmod($tmp, 0600);
            if (!@rename($tmp, $file)) throw new RuntimeException('Could not finish the backup');
        } catch (Throwable $e) {
            @unlink($tmp);
            $state['db'] = ['ok' => false, 'at' => $now, 'note' => 'Backup failed'];
            dbBackupWriteState($dir, $state);
            throw $e;
        }
    }
    $state['db'] = ['ok' => true, 'at' => $now, 'size' => (int)filesize($file)];
    dbBackupWriteState($dir, $state);
    $log[] = 'Saved ' . basename($file);

    foreach (glob($dir . '/db_*.sql.gz') ?: [] as $f) {
        $d = dbBackupDateOf(basename($f));
        if ($d !== null && $d < $cutoff) @unlink($f);
    }

    // config.php
    $hash = (string)hash_file('sha256', $configPath);
    dbBackupEnsureDir($dir . '/config');
    if (($state['config_hash'] ?? '') !== $hash) {
        $copy = "{$dir}/config/config_{$today}.php";
        if (!@copy($configPath, $copy)) throw new RuntimeException('Could not back up config.php');
        @chmod($copy, 0600);
        $copies = glob($dir . '/config/config_*.php') ?: [];
        sort($copies);
        foreach (array_slice($copies, 0, max(0, count($copies) - 5)) as $old) @unlink($old);
        $state['config_hash'] = $hash;
        $log[] = 'Saved a copy of config.php';
    }

    $key = dbBackupKey($config);
    if ($key === null) {
        dbBackupWriteState($dir, $state);
        return $log;
    }
    $locked = $file . '.enc';
    try {
        dbBackupEncryptFile($file, $locked, $key);
        $lockedBody = (string)file_get_contents($locked);
        $keys = dbBackupConfigKeys($config);
        $sealed = $keys !== null ? dbBackupSealConfig($configPath, $keys) : null;
    } catch (Throwable $e) {
        foreach (['r2' => dbBackupR2Ready($config), 'google_drive' => dbBackupDriveReady($config), 'email' => dbBackupEmailReady($config)] as $dest => $on) {
            if ($on) $state[$dest] = ['ok' => false, 'at' => $now, 'note' => 'Could not lock the copy'];
        }
        dbBackupWriteState($dir, $state);
        $log[] = 'ERROR: could not lock copies for other destinations';
        return $log;
    } finally {
        @unlink($locked);
    }
    $configName = 'config_' . gmdate('Y-m-d_His') . '.enc';
    $dbName = basename($locked);

    $attempt = function (string $dest, callable $fn) use (&$state, &$log, $now): void {
        try {
            $note = $fn() ?? '';
            $state[$dest] = ['ok' => true, 'at' => $now, 'note' => $note];
            $log[] = "{$dest}: done";
        } catch (Throwable $e) {
            $state[$dest] = ['ok' => false, 'at' => $now, 'note' => $e instanceof RuntimeException ? $e->getMessage() : 'Failed'];
            $log[] = "{$dest}: ERROR " . $state[$dest]['note'];
        }
    };
    $sent = fn (string $dest): bool => ($state['config_sent'][$dest] ?? '') === $hash;

    if (dbBackupR2Ready($config)) {
        $attempt('r2', function () use (&$state, $config, $dbName, $lockedBody, $sealed, $configName, $sent, $hash) {
            dbBackupR2Put($config, 'db/' . $dbName, $lockedBody);
            if ($sealed !== null && !$sent('r2')) {
                dbBackupR2Put($config, 'config/' . $configName, $sealed);
                $state['config_sent']['r2'] = $hash;
            }
            return '';
        });
    }
    if (dbBackupDriveReady($config)) {
        $attempt('google_drive', function () use (&$state, $config, $dbName, $lockedBody, $sealed, $configName, $sent, $hash, $cutoff, $fresh) {
            $token = dbBackupDriveToken($config);
            $folder = dbBackupDriveFolder($token);
            $existing = dbBackupDriveList($token, "'{$folder}' in parents");
            if ($fresh || !in_array($dbName, array_column($existing, 'name'), true)) dbBackupDriveUpload($token, $folder, $dbName, $lockedBody);
            $newConfig = false;
            if ($sealed !== null && !$sent('google_drive')) {
                dbBackupDriveUpload($token, $folder, $configName, $sealed);
                $state['config_sent']['google_drive'] = $hash;
                $newConfig = true;
            }
            foreach ($existing as $f) {
                $d = dbBackupDateOf((string)$f['name']);
                if (($d !== null && $d < $cutoff) || ($fresh && (string)$f['name'] === $dbName)
                    || ($newConfig && str_starts_with((string)$f['name'], 'config_'))) {
                    dbBackupDriveCall($token, 'DELETE', 'https://www.googleapis.com/drive/v3/files/' . rawurlencode((string)$f['id']));
                }
            }
            return '';
        });
    }
    if (dbBackupEmailReady($config) && $sealed !== null) {
        $every = max(1, (int)(dbBackupCfg($config, 'email')['every_days'] ?? 7));
        $due = (int)($state['email_last'] ?? 0) <= time() - $every * 86400 + 3600;
        $configNew = !$sent('email');
        if ($due || $configNew) {
            $attempt('email', function () use (&$state, $config, $due, $dbName, $lockedBody, $configName, $sealed, $hash) {
                $files = $due ? [$dbName => $lockedBody, $configName => $sealed] : [$configName => $sealed];
                $note = dbBackupEmail($config, $files, 'WhenRUFree backup ' . gmdate('Y-m-d'));
                if ($due) $state['email_last'] = time();
                $state['config_sent']['email'] = $hash;
                return $note;
            });
        }
    }
    dbBackupWriteState($dir, $state);
    return $log;
}
