<?php

/**
 * Smoke test for automations->results, automations->eventStory, the `filter`
 * and `outcome` of automations->listEvents and the DM link button
 * (`actions.dm.button`) of the OmniSocials PHP SDK,
 * against a loopback stub server (`php -S` on 127.0.0.1). No composer
 * install needed. Run with:
 *
 *   php scripts/automation-results-smoke.php
 *
 * Verifies that automations->results sends GET /automations/{id}/results
 * with the id as one encoded segment and `period` / `time_zone` only when
 * given, refuses an id of "", "." or "..", returns the parsed answer; that
 * automations->listEvents sends `filter` and `outcome` `not_sent`; that
 * automations->eventStory sends GET /automations/{id}/events/{event_id}/story
 * with both ids encoded and refuses "", "." or ".." for either; and that a create carries
 * `actions.dm.button` and an update keeps `'button' => null` as JSON null.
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
use OmniSocials\Exception\OmniSocialsException;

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

echo "== automations->results, eventStory, listEvents filter and the DM link button against a loopback stub server ==\n";

$stubDir = sys_get_temp_dir() . '/omnisocials-php-automation-results-' . bin2hex(random_bytes(4));
mkdir($stubDir);
file_put_contents($stubDir . '/router.php', <<<'PHP'
<?php
$body = file_get_contents('php://input');
file_put_contents(__DIR__ . '/requests.jsonl', json_encode([
    'method' => $_SERVER['REQUEST_METHOD'],
    'uri' => $_SERVER['REQUEST_URI'],
    'body' => $body,
]) . "\n", FILE_APPEND);
header('Content-Type: application/json');
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (str_ends_with($path, '/results')) {
    echo json_encode(['data' => [
        'period' => '7d',
        'unit' => 'day',
        'time_zone' => 'Europe/Amsterdam',
        'steps' => ['commented' => 3, 'got_dm' => 3, 'clicked' => 1],
        'comments' => 5,
        'not_sent' => [['label' => 'Already answered', 'outcome' => 'skipped', 'count' => 1]],
        'series' => [[
            'day' => '2026-11-29', 'sent' => 3, 'clicked' => 1, 'commented' => 3, 'answered' => 0,
            'not_sent' => 1, 'tapped' => 0, 'got_link' => 0, 'follow_ups' => 0,
        ]],
        'posts' => [[
            'post_id' => '88123', 'day' => '2026-11-29', 'platform' => 'instagram', 'kind' => 'reel',
            'title' => 'Comment GUIDE', 'thumbnail' => null,
        ]],
    ]]);
} elseif (str_ends_with($path, '/story')) {
    echo json_encode(['data' => [
        'event_id' => '5521',
        'event' => ['id' => '5521', 'outcome' => 'sent'],
        'kind' => 'comment',
        'said' => 'GUIDE please',
        'post' => ['caption' => 'Comment GUIDE', 'thumbnail' => null],
        'dm' => ['text' => 'Here is the guide', 'button' => 'Get the guide'],
        'messages' => null,
    ]]);
} elseif (str_ends_with($path, '/events')) {
    echo json_encode(['data' => [], 'counts' => ['sent' => 3, 'clicked' => 1], 'pagination' => []]);
} else {
    echo json_encode(['data' => ['id' => '318']]);
}
PHP);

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
    $results = $client->automations->results('a/b', ['period' => '7d', 'time_zone' => 'Europe/Amsterdam']);
    $client->automations->results('318');
    $sent = $requests();
    check(
        $sent[0]['method'] === 'GET'
            && $sent[0]['uri'] === '/v1/automations/a%2Fb/results?period=7d&time_zone=Europe%2FAmsterdam',
        'automations->results sends GET /automations/{encoded id}/results with period and time_zone'
    );
    check($sent[1]['uri'] === '/v1/automations/318/results', 'automations->results sends no query when none is given');
    check(
        ($results['data']['steps']['commented'] ?? null) === 3
            && ($results['data']['series'][0]['day'] ?? null) === '2026-11-29'
            && ($results['data']['series'][0]['not_sent'] ?? null) === 1
            && ($results['data']['posts'][0]['post_id'] ?? null) === '88123',
        'automations->results returns the parsed answer (series counts and posts)'
    );

    $client->automations->listEvents('318', ['filter' => 'clicked', 'outcome' => 'sent', 'limit' => 10]);
    $events = $client->automations->listEvents('318', ['filter' => 'answered']);
    $sent = $requests();
    check(
        $sent[0]['uri'] === '/v1/automations/318/events?outcome=sent&filter=clicked&limit=10',
        'automations->listEvents sends filter next to outcome and limit'
    );
    check($sent[1]['uri'] === '/v1/automations/318/events?filter=answered', 'automations->listEvents sends filter alone');
    check(($events['counts']['clicked'] ?? null) === 1, 'automations->listEvents returns counts.clicked');

    $client->automations->listEvents('318', ['outcome' => 'not_sent']);
    $sent = $requests();
    check($sent[0]['uri'] === '/v1/automations/318/events?outcome=not_sent', 'automations->listEvents sends outcome not_sent');

    $story = $client->automations->eventStory('318', '5521');
    $client->automations->eventStory('a/b', 'c/d');
    $sent = $requests();
    check(
        $sent[0]['method'] === 'GET' && $sent[0]['uri'] === '/v1/automations/318/events/5521/story',
        'automations->eventStory sends GET /automations/{id}/events/{event_id}/story'
    );
    check($sent[1]['uri'] === '/v1/automations/a%2Fb/events/c%2Fd/story', 'automations->eventStory encodes both ids');
    check(
        ($story['data']['event']['outcome'] ?? null) === 'sent'
            && array_key_exists('messages', $story['data']) && $story['data']['messages'] === null,
        'automations->eventStory returns the parsed story (messages null without inbox:read)'
    );

    $client->automations->create([
        'post_id' => '1024',
        'trigger' => ['keywords' => ['guide']],
        'actions' => ['dm' => [
            'text' => 'Here you go',
            'button' => ['title' => 'Get the guide', 'url' => 'https://example.com/guide'],
        ]],
    ]);
    $client->automations->update('318', ['actions' => ['dm' => ['button' => null]]]);
    $sent = $requests();
    check(
        $sent[0]['method'] === 'POST' && $sent[0]['uri'] === '/v1/automations'
            && (json_decode($sent[0]['body'], true)['actions']['dm']['button'] ?? null)
                === ['title' => 'Get the guide', 'url' => 'https://example.com/guide'],
        'automations->create sends actions.dm.button'
    );
    check(
        $sent[1]['method'] === 'PATCH' && $sent[1]['uri'] === '/v1/automations/318'
            && $sent[1]['body'] === '{"actions":{"dm":{"button":null}}}',
        "automations->update keeps 'button' => null as JSON null (removes the button)"
    );

    foreach (['', '.', '..'] as $bad) {
        try {
            $client->automations->results($bad);
            check(false, "automations->results('{$bad}') is refused");
        } catch (OmniSocialsException $e) {
            check(
                str_starts_with($e->getMessage(), 'Invalid request path'),
                "automations->results('{$bad}') is refused before sending"
            );
        }
    }
    foreach (['', '.', '..'] as $bad) {
        foreach ([[$bad, '5521'], ['318', $bad]] as [$automationId, $eventId]) {
            try {
                $client->automations->eventStory($automationId, $eventId);
                check(false, "automations->eventStory('{$automationId}', '{$eventId}') is refused");
            } catch (OmniSocialsException $e) {
                check(
                    str_starts_with($e->getMessage(), 'Invalid request path'),
                    "automations->eventStory('{$automationId}', '{$eventId}') is refused before sending"
                );
            }
        }
    }
    check($requests() === [], 'a refused id sends nothing');
} finally {
    proc_terminate($server);
    proc_close($server);
    array_map('unlink', glob($stubDir . '/*') ?: []);
    rmdir($stubDir);
}

echo "\n";
if ($failures > 0) {
    echo "AUTOMATION RESULTS SMOKE FAILED: {$failures} check(s) failed.\n";
    exit(1);
}
echo "All automation results smoke tests passed.\n";
