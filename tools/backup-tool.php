<?php
/**
 * tools/backup-tool.php - The site owner's laptop helper for server backups. Do not upload.
 *
 *   php tools/backup-tool.php setup            Make the backup key and the config recovery keys.
 *   php tools/backup-tool.php drive ID SECRET  Authorise Google Drive once and print a refresh token.
 *   php tools/backup-tool.php open FILE        Unlock a downloaded config_*.enc or db_*.sql.gz.enc.
 */

declare(strict_types=1);

if (php_sapi_name() !== 'cli') exit;

function ask(string $prompt): string {
    fwrite(STDOUT, $prompt);
    $hidden = DIRECTORY_SEPARATOR === '/' && function_exists('shell_exec');
    if ($hidden) @shell_exec('stty -echo');
    $line = rtrim((string)fgets(STDIN), "\r\n");
    if ($hidden) { @shell_exec('stty echo'); fwrite(STDOUT, "\n"); }
    return $line;
}

function fail(string $msg): void {
    fwrite(STDERR, $msg . "\n");
    exit(1);
}

function lockPrivate(string $pem, string $password): string {
    $salt = random_bytes(16);
    $iv = random_bytes(12);
    $key = hash_pbkdf2('sha256', $password, $salt, 600000, 32, true);
    $tag = '';
    $ct = openssl_encrypt($pem, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
    if ($ct === false) fail('Could not protect the private key');
    return 'wruf1.' . base64_encode($salt . $iv . $tag . $ct);
}

function unlockPrivate(string $locked, string $password): string {
    $raw = (string)base64_decode(substr($locked, 6), true);
    $key = hash_pbkdf2('sha256', $password, substr($raw, 0, 16), 600000, 32, true);
    $pem = openssl_decrypt(substr($raw, 44), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($raw, 16, 12), substr($raw, 28, 16));
    if ($pem === false) fail('Wrong recovery password, or the file is damaged');
    return $pem;
}

function setupKeys(): void {
    $pw = ask('Choose a recovery password (at least 12 characters): ');
    if (strlen($pw) < 12) fail('Use at least 12 characters');
    if (ask('Type it again: ') !== $pw) fail('The passwords did not match');

    $opts = ['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 3072];
    $cnf = dirname(PHP_BINARY) . '/extras/ssl/openssl.cnf';
    if (!getenv('OPENSSL_CONF') && is_file($cnf)) $opts['config'] = $cnf;
    $pair = openssl_pkey_new($opts);
    if ($pair === false) fail('Could not make the keys: ' . openssl_error_string());
    $pem = '';
    openssl_pkey_export($pair, $pem, null, $opts);
    $public = base64_encode(openssl_pkey_get_details($pair)['key']);
    echo "\nPaste these into the backup section of the live config.php:\n\n";
    echo "    'key' => '" . bin2hex(random_bytes(32)) . "',\n";
    echo "    'config' => [\n";
    echo "        'public_key' => '{$public}',\n";
    echo "        'locked_private_key' => '" . lockPrivate($pem, $pw) . "',\n";
    echo "    ],\n\n";
    echo "Keep the recovery password in a password manager.\n";
}

function driveAuth(string $id, string $secret): void {
    $server = stream_socket_server('tcp://127.0.0.1:53682', $errno, $errstr);
    if ($server === false) fail("Could not listen on 53682: {$errstr}");
    $state = bin2hex(random_bytes(16));
    $redirect = 'http://127.0.0.1:53682';
    echo "Open this address in your browser and allow access:\n\nhttps://accounts.google.com/o/oauth2/v2/auth?" . http_build_query([
        'client_id' => $id, 'redirect_uri' => $redirect, 'response_type' => 'code',
        'scope' => 'https://www.googleapis.com/auth/drive.file', 'access_type' => 'offline',
        'prompt' => 'consent', 'state' => $state,
    ]) . "\n\nWaiting...\n";
    $code = '';
    while ($code === '') {
        $conn = stream_socket_accept($server, 600);
        if ($conn === false) fail('Timed out waiting for Google');
        $request = (string)fgets($conn);
        parse_str((string)parse_url((string)(explode(' ', $request)[1] ?? ''), PHP_URL_QUERY), $q);
        fwrite($conn, "HTTP/1.1 200 OK\r\nContent-Type: text/plain\r\nConnection: close\r\n\r\nDone. You can close this tab.");
        fclose($conn);
        if (isset($q['error'])) fail('Google refused: ' . $q['error']);
        if (($q['state'] ?? '') === $state) $code = (string)($q['code'] ?? '');
    }
    $ctx = stream_context_create(['http' => [
        'method' => 'POST', 'ignore_errors' => true,
        'header' => "Content-Type: application/x-www-form-urlencoded\r\n",
        'content' => http_build_query(['code' => $code, 'client_id' => $id, 'client_secret' => $secret, 'redirect_uri' => $redirect, 'grant_type' => 'authorization_code']),
    ]]);
    $token = json_decode((string)file_get_contents('https://oauth2.googleapis.com/token', false, $ctx), true);
    if (empty($token['refresh_token'])) fail('Google did not return a refresh token');
    echo "\nPut this in backup.google_drive.refresh_token of the live config.php:\n{$token['refresh_token']}\n";
}

function writeOut(string $path, string $data): void {
    if (is_file($path)) fail("{$path} already exists");
    file_put_contents($path, $data);
    echo "Saved {$path}\n";
}

function openBackup(string $file): void {
    if (!is_file($file)) fail("{$file} not found");
    $out = preg_replace('/\.enc$/', '', $file) ?? $file;
    if ($out === $file) $out .= '.out';
    $head = (string)file_get_contents($file, false, null, 0, 7);
    if ($head === 'WRUFDB1') {
        $keyIn = ask('Backup key, or the path to an unlocked config file: ');
        if (is_file($keyIn) && preg_match("/'key'\s*=>\s*'([a-f0-9]{64})'/i", (string)file_get_contents($keyIn), $m)) $keyIn = $m[1];
        if (!preg_match('/^[a-f0-9]{64}$/i', $keyIn)) fail('That is not a backup key');
        $key = (string)hex2bin($keyIn);
        $src = fopen($file, 'rb');
        fseek($src, 7);
        $plain = '';
        $n = 0;
        do {
            $h = (string)fread($src, 33);
            if (strlen($h) !== 33) fail('The file is incomplete');
            $last = ord($h[0]) === 1;
            $len = unpack('N', substr($h, 29, 4))[1];
            $ct = $len > 0 ? (string)fread($src, $len) : '';
            $chunk = openssl_decrypt($ct, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($h, 1, 12), substr($h, 13, 16), pack('Nc', $n++, $last ? 1 : 0));
            if ($chunk === false) fail('Wrong backup key, or the file is damaged');
            $plain .= $chunk;
        } while (!$last);
        fclose($src);
        writeOut($out, $plain);
        return;
    }
    $box = json_decode((string)file_get_contents($file), true);
    if (($box['format'] ?? '') !== 'wruf-config-1') fail('This is not a WhenRUFree backup');
    $pem = unlockPrivate((string)$box['private_key'], ask('Recovery password: '));
    $plain = '';
    if (!openssl_open((string)base64_decode($box['data']), $plain, (string)base64_decode($box['key']), $pem, 'aes-256-cbc', (string)base64_decode($box['iv']))) {
        fail('Could not open the config backup');
    }
    writeOut($out . '.php', $plain);
}

$cmd = $argv[1] ?? '';
if ($cmd === 'setup') setupKeys();
elseif ($cmd === 'drive' && isset($argv[3])) driveAuth($argv[2], $argv[3]);
elseif ($cmd === 'open' && isset($argv[2])) openBackup($argv[2]);
else echo "Usage:\n  php tools/backup-tool.php setup\n  php tools/backup-tool.php drive CLIENT_ID CLIENT_SECRET\n  php tools/backup-tool.php open FILE\n";
