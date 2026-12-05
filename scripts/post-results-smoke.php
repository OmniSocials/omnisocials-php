<?php

/**
 * Smoke test for analytics->post of the OmniSocials PHP SDK since
 * 2026-12-05, against a loopback stub server (`php -S` on 127.0.0.1). No
 * composer install needed. Run with:
 *
 *   php scripts/post-results-smoke.php
 *
 * Verifies that analytics->post sends GET /analytics/posts/{id} and returns
 * the post page's numbers (post, totals, platform_totals, blocked_platforms,
 * checks, last_checked_at, series) next to `platforms`, untouched.
 */

declare(strict_types=1);

const POST_RESULTS = <<<'JSON'
{"data":{"post_id":"42","platforms":{"instagram":{"platform":"instagram","platform_post_id":"ig1","metrics":{"views":1000,"likes":40,"comments":5,"shares":3},"thread_parts":1,"collected_at":"2026-12-02T09:00:00Z"},"facebook":{"platform":"facebook","platform_post_id":"fb1","metrics":{"likes":12},"thread_parts":1,"collected_at":"2026-12-01T11:00:09Z"}},"post":{"id":"42","type":"reel","text":"Five layouts for a calm feed","picture":"https://cdn.example.com/cover.jpg","video":true,"video_url":null,"channels":["instagram","facebook"],"published_at":"2026-12-01T09:00:00.000Z","app_url":"https://app.omnisocials.com/posts/42","post_urls":{"instagram":"https://www.instagram.com/reel/abc/"}},"totals":{"views":1000,"likes":52,"comments":5,"shares":3,"engagements":60,"engagement_rate":4.8},"platform_totals":{"instagram":{"views":1000,"likes":40,"comments":5,"shares":3,"engagements":48,"engagement_rate":4.8},"facebook":{"views":0,"likes":12,"comments":0,"shares":0,"engagements":12,"engagement_rate":0}},"blocked_platforms":["facebook"],"checks":2,"last_checked_at":"2026-12-02T09:00:00.000Z","series":[{"checked_at":"2026-12-01T11:00:09.000Z","views":800,"likes":42,"comments":4,"shares":0,"engagements":46,"engagement_rate":4.25,"platforms":{"instagram":{"views":800,"likes":30,"comments":4,"shares":0,"engagements":34},"facebook":{"views":0,"likes":12,"comments":0,"shares":0,"engagements":12}}},{"checked_at":"2026-12-02T09:00:00.000Z","views":1000,"likes":52,"comments":5,"shares":3,"engagements":60,"engagement_rate":4.8,"platforms":{"instagram":{"views":1000,"likes":40,"comments":5,"shares":3,"engagements":48},"facebook":{"views":0,"likes":12,"comments":0,"shares":0,"engagements":12}}}]}}
JSON;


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

echo "== analytics->post: the post page's numbers against a loopback stub server ==\n";

$stubDir = sys_get_temp_dir() . '/omnisocials-php-post-results-' . bin2hex(random_bytes(4));
mkdir($stubDir);
file_put_contents($stubDir . '/router.php', <<<'PHP'
<?php
file_put_contents(__DIR__ . '/requests.jsonl', json_encode([
    'method' => $_SERVER['REQUEST_METHOD'],
    'uri' => $_SERVER['REQUEST_URI'],
]) . "\n", FILE_APPEND);
header('Content-Type: application/json');
echo file_get_contents(__DIR__ . '/answer.json');
PHP);
file_put_contents($stubDir . '/answer.json', POST_RESULTS);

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

$requests = static function () use ($stubDir): array {
    $lines = file($stubDir . '/requests.jsonl', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
    file_put_contents($stubDir . '/requests.jsonl', '');
    return array_map(static fn (string $line): array => json_decode($line, true), $lines);
};
file_put_contents($stubDir . '/requests.jsonl', '');

$client = new Client(apiKey: 'omsk_test_x', baseUrl: "http://127.0.0.1:{$port}/v1", maxRetries: 0);

try {
    $result = $client->analytics->post('42');
    $sent = $requests();
    check($sent[0]['method'] === 'GET' && $sent[0]['uri'] === '/v1/analytics/posts/42', 'analytics->post sends GET /analytics/posts/42');
    $d = $result['data'];
    check($d === json_decode(POST_RESULTS, true)['data'], 'analytics->post returns the answer untouched');
    check($d['post']['text'] === 'Five layouts for a calm feed' && $d['post']['video_url'] === null, 'analytics->post carries the post');
    check($d['totals']['views'] === 1000 && $d['totals']['engagement_rate'] === 4.8, 'analytics->post carries the totals');
    check($d['blocked_platforms'] === ['facebook'] && $d['checks'] === 2, 'analytics->post carries blocked_platforms and checks');
    $last = $d['series'][count($d['series']) - 1];
    unset($last['checked_at'], $last['platforms']);
    check($last === $d['totals'], 'the last check equals the totals');
} finally {
    proc_terminate($server);
    proc_close($server);
    array_map('unlink', glob($stubDir . '/*') ?: []);
    rmdir($stubDir);
}

echo "\n";
if ($failures > 0) {
    echo "POST RESULTS SMOKE FAILED: {$failures} check(s) failed.\n";
    exit(1);
}
echo "All post results smoke tests passed.\n";
