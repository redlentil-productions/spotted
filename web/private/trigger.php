<?php
// Run by a Hostinger cron job every 5 minutes. Starts the "Watch zoo cams"
// GitHub Actions workflow during camera hours, because GitHub's own scheduler
// is often late or skips runs. Command-line only; private/ is not web-served.
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$cfg = require __DIR__ . '/config.php';
$token = (string)($cfg['github_token'] ?? '');
$repo = (string)($cfg['github_repo'] ?? 'redlentil-productions/spotted');
$workflow = (string)($cfg['github_workflow'] ?? 'watch.yml');
$ref = (string)($cfg['github_ref'] ?? 'main');

if ($token === '' || $token === 'CHANGE_ME') {
    fwrite(STDERR, "spotted trigger: github_token is not set in private/config.php\n");
    exit(1);
}

// Only while at least one zoo with a live cam is within its camera hours
// (from cams.json, in that zoo's time zone). The watcher skips the closed ones.
$camsCfg = json_decode((string)file_get_contents(__DIR__ . '/cams.json'), true);
$liveZoos = [];
foreach ($camsCfg['cams'] as $c) {
    if (!empty($c['enabled'])) {
        $liveZoos[$c['zoo'] ?? ''] = true;
    }
}
$open = false;
foreach ($camsCfg['zoos'] ?? [] as $zoo) {
    if (!isset($liveZoos[$zoo['slug']])) {
        continue;
    }
    $hm = (new DateTimeImmutable('now', new DateTimeZone($zoo['timezone'])))->format('H:i');
    if ($hm >= $zoo['hours']['start'] && $hm <= $zoo['hours']['end']) {
        $open = true;
        break;
    }
}
if (!$open) {
    exit(0);
}
$now = new DateTimeImmutable('now');

$ch = curl_init("https://api.github.com/repos/$repo/actions/workflows/$workflow/dispatches");
curl_setopt_array($ch, [
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => json_encode(['ref' => $ref]),
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT => 20,
    CURLOPT_HTTPHEADER => [
        'Accept: application/vnd.github+json',
        'Authorization: Bearer ' . $token,
        'X-GitHub-Api-Version: 2022-11-28',
        'User-Agent: spotted-trigger',
        'Content-Type: application/json',
    ],
]);
$body = curl_exec($ch);
$code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
$err = curl_error($ch);
curl_close($ch);

if ($code !== 204) {
    fwrite(STDERR, "spotted trigger: GitHub answered $code $err " . substr((string)$body, 0, 300) . "\n");
    exit(1);
}
echo $now->format('c') . " started $workflow on $ref\n";
