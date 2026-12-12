<?php
declare(strict_types=1);

const SPOTTED_VERSION = '1.0';

function config(): array {
    static $cfg = null;
    if ($cfg === null) {
        $path = __DIR__ . '/config.php';
        if (!is_file($path)) {
            http_response_code(500);
            exit('Spotted is not configured yet: copy private/config.sample.php to private/config.php.');
        }
        $cfg = require $path;
    }
    return $cfg;
}

/** Cam list shared with the watcher. Deployed copy first, repo copy for local dev. */
function cams(): array {
    static $cams = null;
    if ($cams === null) {
        foreach ([__DIR__ . '/cams.json', __DIR__ . '/../../cams.json'] as $p) {
            if (is_file($p)) {
                $data = json_decode((string)file_get_contents($p), true);
                $cams = [];
                foreach ($data['cams'] as $c) {
                    $cams[$c['slug']] = $c;
                }
                return $cams;
            }
        }
        $cams = [];
    }
    return $cams;
}

function db(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        $c = config();
        $pdo = new PDO($c['db_dsn'], $c['db_user'] ?? null, $c['db_pass'] ?? null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        ensure_schema($pdo);
    }
    return $pdo;
}

function ensure_schema(PDO $pdo): void {
    $mysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    $id = $mysql ? 'INT UNSIGNED AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
    $tail = $mysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' : '';
    $pdo->exec("CREATE TABLE IF NOT EXISTS subscribers (
        id $id,
        email VARCHAR(254) NOT NULL UNIQUE,
        token CHAR(32) NOT NULL,
        confirmed TINYINT NOT NULL DEFAULT 0,
        pending_cams VARCHAR(1000) NOT NULL DEFAULT '',
        last_mail_at INT NOT NULL DEFAULT 0,
        created_at INT NOT NULL
    )$tail");
    $pdo->exec("CREATE TABLE IF NOT EXISTS subscriptions (
        subscriber_id INT NOT NULL,
        cam VARCHAR(64) NOT NULL,
        PRIMARY KEY (subscriber_id, cam)
    )$tail");
    $pdo->exec("CREATE TABLE IF NOT EXISTS sightings (
        id $id,
        cam VARCHAR(64) NOT NULL,
        image VARCHAR(255) NOT NULL,
        score FLOAT NOT NULL DEFAULT 0,
        notified TINYINT NOT NULL DEFAULT 0,
        taken_at VARCHAR(40) NOT NULL DEFAULT '',
        created_at INT NOT NULL
    )$tail");
}

function h(?string $s): string {
    return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function base_url(): string {
    return rtrim(config()['base_url'], '/');
}

function new_token(): string {
    return bin2hex(random_bytes(16));
}

function find_subscriber_by_token(string $token): ?array {
    if (!preg_match('/^[a-f0-9]{32}$/', $token)) {
        return null;
    }
    $st = db()->prepare('SELECT * FROM subscribers WHERE token = ?');
    $st->execute([$token]);
    return $st->fetch() ?: null;
}

function subscriber_cams(int $id): array {
    $st = db()->prepare('SELECT cam FROM subscriptions WHERE subscriber_id = ?');
    $st->execute([$id]);
    return array_column($st->fetchAll(), 'cam');
}

function set_subscriber_cams(int $id, array $slugs): void {
    $pdo = db();
    $pdo->beginTransaction();
    $pdo->prepare('DELETE FROM subscriptions WHERE subscriber_id = ?')->execute([$id]);
    $ins = $pdo->prepare('INSERT INTO subscriptions (subscriber_id, cam) VALUES (?, ?)');
    foreach (array_unique($slugs) as $slug) {
        if (isset(cams()[$slug])) {
            $ins->execute([$id, $slug]);
        }
    }
    $pdo->commit();
}

function send_mail(string $to, string $subject, string $body, array $extraHeaders = []): bool {
    $c = config();
    $headers = array_merge([
        'From' => $c['mail_from'],
        'Reply-To' => $c['mail_reply_to'] ?? $c['mail_from'],
        'MIME-Version' => '1.0',
        'Content-Type' => 'text/plain; charset=UTF-8',
        'X-Mailer' => 'Spotted/' . SPOTTED_VERSION,
    ], $extraHeaders);
    if (($c['mail_mode'] ?? 'mail') === 'log') {
        $line = "To: $to\nSubject: $subject\n" . json_encode($headers) . "\n\n$body\n----\n";
        return file_put_contents(__DIR__ . '/mail.log', $line, FILE_APPEND) !== false;
    }
    $encodedSubject = '=?UTF-8?B?' . base64_encode($subject) . '?=';
    return mail($to, $encodedSubject, $body, $headers);
}

function ntfy_topic(string $slug): ?string {
    $prefix = config()['ntfy_prefix'] ?? '';
    return $prefix === '' ? null : $prefix . '-' . $slug;
}

function ntfy_server(): string {
    return rtrim(config()['ntfy_server'] ?? 'https://ntfy.sh', '/');
}

function ntfy_publish(string $slug, string $title, string $message, string $imageUrl, string $clickUrl): void {
    $topic = ntfy_topic($slug);
    if ($topic === null || !function_exists('curl_init')) {
        return;
    }
    $ch = curl_init(ntfy_server() . '/' . rawurlencode($topic));
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $message,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_HTTPHEADER => [
            'Title: ' . $title,
            'Tags: paw_prints',
            'Click: ' . $clickUrl,
            'Attach: ' . $imageUrl,
        ],
    ]);
    curl_exec($ch);
    curl_close($ch);
}

function recent_sightings(int $limit, ?string $cam = null): array {
    $limit = max(1, min(200, $limit));
    if ($cam !== null) {
        $st = db()->prepare("SELECT * FROM sightings WHERE cam = ? ORDER BY created_at DESC LIMIT $limit");
        $st->execute([$cam]);
    } else {
        $st = db()->query("SELECT * FROM sightings ORDER BY created_at DESC LIMIT $limit");
    }
    return $st->fetchAll();
}

function ago(int $ts): string {
    $d = time() - $ts;
    if ($d < 90) return 'just now';
    if ($d < 3600) return round($d / 60) . ' min ago';
    if ($d < 86400) return round($d / 3600) . ' hr ago';
    return date('M j', $ts);
}

function page_header(string $title): void {
    ?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= h($title) ?></title>
<link rel="stylesheet" href="style.css?v=<?= SPOTTED_VERSION ?>">
</head>
<body>
<header class="top"><a href="./" class="brand">Spotted<span>.</span></a>
<p class="tag">Alerts when the animals on the Beardsley Zoo cams are up and about.</p></header>
<main>
<?php
}

function page_footer(): void {
    ?></main>
<footer>
<p>Spotted is an unofficial fan project and is not affiliated with Connecticut's Beardsley Zoo.
Camera images come from the zoo's public <a href="https://beardsleyzoo.org/plan-your-visit/zoo-cams/">Zoo Cams</a>.
Love the animals? <a href="https://beardsleyzoo.org/">Visit or support the zoo</a>.</p>
</footer>
</body>
</html>
<?php
}
