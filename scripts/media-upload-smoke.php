<?php

/**
 * Smoke test for media->upload of the OmniSocials PHP SDK, against a loopback
 * stub server (`php -S` on 127.0.0.1). No composer install needed. Run with:
 *
 *   php scripts/media-upload-smoke.php
 *
 * Security scan 2026-12-01, F97: `file` took a path or the raw contents and
 * decided with is_file() on the value itself. An integrator who passed bytes a
 * user uploaded (the documented raw-bytes form) uploaded a file of their own
 * server instead when those "bytes" were a path such as /etc/hosts. Now
 * `path` is a file on disk and `contents` raw bytes; `file` takes a CURLFile
 * or SplFileInfo (a file) or a string (raw bytes). A `file` string that names
 * an existing file is refused before anything is read or sent.
 *
 * Verifies what the stub receives as the multipart `file` part (its name and
 * bytes) for every form, and that the refused form sends no request.
 */

declare(strict_types=1);

error_reporting(E_ALL);

spl_autoload_register(static function (string $class): void {
    $prefix = 'OmniSocials\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $path = __DIR__ . '/../src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_file($path)) {
        require $path;
    }
});

use OmniSocials\Client;

$failures = 0;

function check(bool $condition, string $label): void
{
    global $failures;
    if ($condition) {
        echo "  ok: {$label}\n";
    } else {
        $failures++;
        echo "  FAIL: {$label}\n";
    }
}

echo "== media->upload against a loopback stub server ==\n";

// The router logs the multipart file part it received. Loopback only.
$stubDir = sys_get_temp_dir() . '/omnisocials-php-media-' . bin2hex(random_bytes(4));
mkdir($stubDir);
file_put_contents($stubDir . '/router.php', <<<'PHP'
<?php
$file = $_FILES['file'] ?? null;
file_put_contents(__DIR__ . '/requests.jsonl', json_encode([
    'uri' => $_SERVER['REQUEST_URI'],
    'filename' => $file['name'] ?? null,
    'bytes' => $file ? base64_encode((string) file_get_contents($file['tmp_name'])) : null,
    'name' => $_POST['name'] ?? null,
]) . "\n", FILE_APPEND);
header('Content-Type: application/json');
http_response_code(201);
echo '{"data":{"id":"77"}}';
PHP);

// A file of the integrator's own server that no upload should reach.
$secretFile = $stubDir . '/server-secret.txt';
file_put_contents($secretFile, 'fake-server-secret: not for upload');
$photo = $stubDir . '/photo.jpg';
$photoBytes = "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00fake jpeg bytes";
file_put_contents($photo, $photoBytes);

$probe = stream_socket_server('tcp://127.0.0.1:0');
$port = (int) substr(strrchr(stream_socket_get_name($probe, false), ':'), 1);
fclose($probe);
$server = proc_open(
    [PHP_BINARY, '-S', "127.0.0.1:{$port}", $stubDir . '/router.php'],
    [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
    $serverPipes
);
$ready = false;
for ($i = 0; $i < 50 && !$ready; $i++) {
    $conn = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
    if ($conn !== false) {
        fclose($conn);
        $ready = true;
    } else {
        usleep(100_000);
    }
}
check($ready, "stub server listens on 127.0.0.1:{$port}");

$sent = static function () use ($stubDir): array {
    $lines = @file($stubDir . '/requests.jsonl', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
    file_put_contents($stubDir . '/requests.jsonl', '');
    return array_map(static function (string $line): array {
        $r = json_decode($line, true);
        $r['bytes'] = $r['bytes'] === null ? null : base64_decode($r['bytes']);
        return $r;
    }, $lines);
};

try {
    $client = new Client(apiKey: 'omsk_live_fake_php_smoke', baseUrl: "http://127.0.0.1:{$port}/v1", maxRetries: 0);
    $sent();

    // 1. The attack: "raw contents" from a user that name a file of the server.
    $refused = false;
    try {
        $client->media->upload(['file' => $secretFile, 'filename' => 'avatar.png']);
    } catch (\InvalidArgumentException $e) {
        $refused = str_contains($e->getMessage(), "'path'");
    }
    $requests = $sent();
    $leaked = array_filter($requests, static fn (array $r): bool => str_contains((string) $r['bytes'], 'fake-server-secret'));
    check($leaked === [], "a 'file' string that names a server file is never read and sent");
    check($refused && $requests === [], "it is refused with a pointer to 'path', and nothing is sent");

    // 2. Raw bytes in 'file' (binary, the documented form) still upload.
    $client->media->upload(['file' => $photoBytes, 'filename' => 'product.jpg']);
    $r = $sent()[0] ?? [];
    check(($r['bytes'] ?? null) === $photoBytes && ($r['filename'] ?? null) === 'product.jpg', "'file' => raw bytes uploads those bytes");

    // 3. 'contents' is always bytes, even when it reads like a path.
    $client->media->upload(['contents' => $secretFile, 'filename' => 'notes.txt']);
    $r = $sent()[0] ?? [];
    check(($r['bytes'] ?? null) === $secretFile, "'contents' uploads the string itself, never the file it names");

    // 4. 'path' reads the file from disk, named after it.
    $client->media->upload(['path' => $photo, 'name' => 'product-hero']);
    $r = $sent()[0] ?? [];
    check(($r['bytes'] ?? null) === $photoBytes && ($r['filename'] ?? null) === 'photo.jpg' && ($r['name'] ?? null) === 'product-hero', "'path' uploads the file on disk");

    // 5. A file object in 'file' is a file.
    $client->media->upload(['file' => new \SplFileInfo($photo)]);
    $r = $sent()[0] ?? [];
    check(($r['bytes'] ?? null) === $photoBytes, "'file' => SplFileInfo uploads the file");
    $client->media->upload(['file' => new \CURLFile($photo, 'image/jpeg', 'own-name.jpg')]);
    $r = $sent()[0] ?? [];
    check(($r['bytes'] ?? null) === $photoBytes && ($r['filename'] ?? null) === 'own-name.jpg', "'file' => CURLFile uploads the file");

    // 6. A 'path' that is no file is refused, nothing sent.
    $refused = false;
    try {
        $client->media->upload(['path' => $stubDir . '/missing.jpg']);
    } catch (\InvalidArgumentException $e) {
        $refused = true;
    }
    check($refused && $sent() === [], "'path' to a missing file is refused before sending");
} finally {
    proc_terminate($server);
    proc_close($server);
    array_map('unlink', glob($stubDir . '/*') ?: []);
    rmdir($stubDir);
}

echo "\n";
if ($failures > 0) {
    echo "MEDIA UPLOAD SMOKE FAILED: {$failures} check(s) failed.\n";
    exit(1);
}
echo "All media upload smoke tests passed.\n";
