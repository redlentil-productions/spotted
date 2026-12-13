<?php
declare(strict_types=1);

const SPOTTED_VERSION = '1.15';

/** Where the source code is published, as the AGPL asks: linked from every page. */
const SPOTTED_SOURCE_URL = 'https://github.com/redlentil-productions/spotted';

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

/** cams.json, shared with the watcher. Deployed copy first, repo copy for local dev. */
function cams_config(): array {
    static $data = null;
    if ($data === null) {
        $data = ['sites' => [], 'animals' => [], 'cams' => []];
        foreach ([__DIR__ . '/cams.json', __DIR__ . '/../../cams.json'] as $p) {
            if (is_file($p)) {
                $data = array_merge($data, json_decode((string)file_get_contents($p), true));
                // Before sites were renamed, cams.json called them 'zoos' and each cam's 'zoo'.
                if (!$data['sites'] && !empty($data['zoos'])) {
                    $data['sites'] = $data['zoos'];
                }
                break;
            }
        }
    }
    return $data;
}

/**
 * Preview mode shows trial cams too, for whoever is tuning them. Visiting ?preview=1 turns it on
 * for this browser (a cookie, kept 30 days) and ?preview=0 turns it off. It isn't a secret or a
 * login: it only reveals cams that aren't finished yet. Call it once before any output so the
 * cookie can be set; later calls reuse the answer.
 */
function preview_mode(): bool {
    static $on = null;
    if ($on === null) {
        $q = $_GET['preview'] ?? null;
        if ($q === '1' || $q === '0') {
            $on = $q === '1';
            if (!headers_sent()) {
                setcookie('spotted_preview', $on ? '1' : '', [
                    'expires' => $on ? time() + 30 * 86400 : time() - 3600,
                    'path' => '/', 'secure' => !empty($_SERVER['HTTPS']), 'httponly' => true, 'samesite' => 'Lax',
                ]);
            }
        } else {
            $on = ($_COOKIE['spotted_preview'] ?? '') === '1';
        }
    }
    return $on;
}

/** Cams shown on the site: all but trial cams (watched without alerts while being tuned), unless previewing. */
function listed_cams(): array {
    return preview_mode() ? cams() : array_filter(cams(), fn($c) => empty($c['trial']));
}

/**
 * Feeds Spotted can't watch, by their "via" in cams.json: who plays them (shown as "Plays on …"),
 * the link's words, and a short reason. Keep the keys in step with VIA in scripts/check-cams.py.
 */
const FEED_VIA = [
    'youtube' => ['host' => 'YouTube', 'action' => 'Watch on YouTube', 'why' => 'On YouTube'],
    'zoolife' => ['host' => 'Zoolife', 'action' => 'Watch on Zoolife', 'why' => 'Zoolife sign-in needed'],
    'earthcam' => ['host' => 'EarthCam', 'action' => 'Watch on EarthCam', 'why' => 'On EarthCam'],
    'zoo-site' => ['host' => 'the zoo’s site', 'action' => 'Watch on the zoo’s site', 'why' => 'Plays only on the zoo’s site'],
    'busy' => ['host' => 'the zoo’s site', 'action' => 'Watch live', 'why' => 'Always moving, so no alerts'],
];

/** Whether Spotted watches a cam and can alert about it. False for links to feeds it can't watch. */
function cam_has_alerts(array $cam): bool {
    return ($cam['alerts'] ?? true) !== false;
}

/**
 * The YouTube player for a cam without alerts, or null: a video ("youtube": id) or whatever a channel
 * has live ("youtube_channel": UC… id). Loaded only when the visitor presses play, so the page itself
 * still loads nothing from other sites. youtube-nocookie.com sets no cookies until the video plays.
 */
function youtube_embed_url(array $cam): ?string {
    $q = 'autoplay=1&playsinline=1&rel=0';
    if (preg_match('/^[A-Za-z0-9_-]{11}$/', (string)($cam['youtube'] ?? ''))) {
        return 'https://www.youtube-nocookie.com/embed/' . $cam['youtube'] . '?' . $q;
    }
    if (preg_match('/^UC[A-Za-z0-9_-]{22}$/', (string)($cam['youtube_channel'] ?? ''))) {
        return 'https://www.youtube-nocookie.com/embed/live_stream?channel=' . $cam['youtube_channel'] . '&' . $q;
    }
    return null;
}

/** The cams that can send alerts, keeping keys. */
function alert_cams(array $cams): array {
    return array_filter($cams, 'cam_has_alerts');
}

/** Sites (zoos, aquariums and so on) with at least one listed cam, keyed by slug, in cams.json order. */
function listed_sites(): array {
    $used = array_column(listed_cams(), 'site');
    return array_filter(sites(), fn($z) => in_array($z['slug'], $used, true));
}

/** Animals on at least one listed cam, keyed by slug, in cams.json order. */
function listed_animals(): array {
    $used = array_merge([], ...array_column(listed_cams(), 'animals'));
    return array_filter(animals(), fn($a) => in_array($a['slug'], $used, true));
}

/**
 * The visitor's filter from the query string, as rules: ?site=a,b&animal=c&q=text.
 * Also accepts site[]=a&site[]=b, which is what the filter form sends without JavaScript,
 * and ?zoo=, which links used before sites were renamed.
 * Only sites and animals shown on Spotted are kept; q becomes a 'search' rule.
 */
function filter_from_query(array $q): array {
    $rules = [];
    $search = normalize_search(is_string($q['q'] ?? null) ? $q['q'] : '');
    if ($search !== '') {
        $rules[] = ['search', $search];
    }
    foreach (['site' => listed_sites(), 'animal' => listed_animals()] as $kind => $known) {
        $raw = $q[$kind] ?? ($kind === 'site' ? $q['zoo'] ?? [] : []);
        $values = is_array($raw) ? $raw : explode(',', (string)$raw);
        foreach ($values as $v) {
            if (is_string($v) && isset($known[trim($v)])) {
                $rules[] = [$kind, trim($v)];
            }
        }
    }
    return array_values(array_unique($rules, SORT_REGULAR));
}

/** The query string for a filter, e.g. "site=beardsley&animal=red-panda,river-otter". */
function filter_query(array $rules): string {
    $parts = [];
    foreach (['site' => 'site', 'animal' => 'animal', 'cam' => 'cam', 'search' => 'q'] as $kind => $param) {
        $values = array_column(array_filter($rules, fn($r) => $r[0] === $kind), 1);
        if ($values) {
            $parts[] = $param . '=' . implode(',', array_map('rawurlencode', $values));
        }
    }
    return implode('&', $parts);
}

/**
 * A search as it is matched and stored: lower case, letters, digits, spaces, hyphens and
 * apostrophes only (so it can't break the comma-separated pending rules), at most 40 characters.
 */
function normalize_search(string $s): string {
    $s = function_exists('mb_strtolower') ? mb_strtolower($s, 'UTF-8') : strtolower($s);
    $s = (string)preg_replace("/[^\p{L}\p{N}' -]+/u", ' ', $s);
    $s = trim((string)preg_replace('/\s+/u', ' ', $s));
    return preg_match('/^.{0,40}/u', $s, $m) ? rtrim($m[0]) : '';
}

/** The text a search is matched against: the cam's name, its site's names and its animals' names. */
function cam_search_text(array $cam): string {
    $site = sites()[$cam['site']] ?? [];
    $parts = [$cam['name'], $site['name'] ?? '', $site['short_name'] ?? ''];
    foreach ($cam['animals'] as $a) {
        $parts[] = animals()[$a]['name'] ?? $a;
    }
    $text = implode(' ', $parts);
    return function_exists('mb_strtolower') ? mb_strtolower($text, 'UTF-8') : strtolower($text);
}

/** The cams a filter covers; an empty filter covers them all. */
function cams_matching(array $rules, array $cams): array {
    return $rules ? array_filter($cams, fn($c) => rules_match_cam($rules, $c)) : $cams;
}

/** True when every rule is a single cam: how subscriptions were made before filters. */
function rules_are_cams_only(array $rules): bool {
    return $rules && !array_filter($rules, fn($r) => $r[0] !== 'cam');
}

/** Sites (zoos, aquariums and so on) keyed by slug. */
function sites(): array {
    static $sites = null;
    if ($sites === null) {
        $sites = array_column(cams_config()['sites'], null, 'slug');
    }
    return $sites;
}

/** Animals (species) keyed by slug. */
function animals(): array {
    static $animals = null;
    if ($animals === null) {
        $animals = array_column(cams_config()['animals'], null, 'slug');
    }
    return $animals;
}

/** Cams keyed by slug, each with a 'site' slug and an 'animals' list. */
function cams(): array {
    static $cams = null;
    if ($cams === null) {
        $cams = [];
        foreach (cams_config()['cams'] as $c) {
            $c['site'] = (string)($c['site'] ?? $c['zoo'] ?? '');
            $c['animals'] = array_values((array)($c['animals'] ?? []));
            $cams[$c['slug']] = $c;
        }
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
    // What each subscriber wants alerts for: rows of (kind, value), where kind is
    // 'site', 'animal', 'cam' or 'search'. See rules_match_cam() for how they combine.
    $pdo->exec("CREATE TABLE IF NOT EXISTS subscription_rules (
        subscriber_id INT NOT NULL,
        kind VARCHAR(16) NOT NULL,
        value VARCHAR(64) NOT NULL,
        PRIMARY KEY (subscriber_id, kind, value)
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
    $pdo->exec("CREATE TABLE IF NOT EXISTS meta (
        name VARCHAR(64) NOT NULL PRIMARY KEY,
        value VARCHAR(255) NOT NULL
    )$tail");
    migrate($pdo);
}

const SCHEMA_VERSION = 3;

/** One-time upgrades of an existing database, tracked in meta.schema_version. */
function migrate(PDO $pdo): void {
    $st = $pdo->query("SELECT value FROM meta WHERE name = 'schema_version'");
    $version = (int)($st->fetchColumn() ?: 1);
    if ($version >= SCHEMA_VERSION) {
        return;
    }
    if ($version < 2) {
        // v1 kept one row per (subscriber, cam) in `subscriptions`. Copy those over as
        // 'cam' rules, then keep the old table as subscriptions_v1 in case of trouble.
        if (table_exists($pdo, 'subscriptions')) {
            $pdo->exec("INSERT INTO subscription_rules (subscriber_id, kind, value)
                SELECT s.subscriber_id, 'cam', s.cam FROM subscriptions s
                WHERE NOT EXISTS (SELECT 1 FROM subscription_rules r
                    WHERE r.subscriber_id = s.subscriber_id AND r.kind = 'cam' AND r.value = s.cam)");
            try {
                $pdo->exec('ALTER TABLE subscriptions RENAME TO subscriptions_v1');
            } catch (PDOException $e) {
                // Another request renamed it first.
            }
        }
    }
    if ($version < 3) {
        // 'zoo' rules became 'site' rules when zoos were renamed to sites. Pending signups
        // (subscribers.pending_cams) are left as they are: parse_rules() reads 'zoo:' as 'site:'.
        $pdo->exec("UPDATE subscription_rules SET kind = 'site' WHERE kind = 'zoo'");
    }
    $pdo->prepare('DELETE FROM meta WHERE name = ?')->execute(['schema_version']);
    $pdo->prepare('INSERT INTO meta (name, value) VALUES (?, ?)')->execute(['schema_version', (string)SCHEMA_VERSION]);
}

function table_exists(PDO $pdo, string $table): bool {
    try {
        $pdo->query("SELECT 1 FROM $table LIMIT 1");
        return true;
    } catch (PDOException $e) {
        return false;
    }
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

/**
 * Parses "kind:value,kind:value" (as stored in subscribers.pending_cams) into rules.
 * A bare value is a cam slug, which is how v1 stored pending signups, and 'zoo' is the old
 * name for 'site'. Unknown kinds and values are dropped.
 */
function parse_rules(string $s): array {
    $rules = [];
    foreach (explode(',', $s) as $item) {
        $item = trim($item);
        if ($item === '') {
            continue;
        }
        [$kind, $value] = strpos($item, ':') !== false ? explode(':', $item, 2) : ['cam', $item];
        $kind = $kind === 'zoo' ? 'site' : $kind;
        if (rule_is_valid($kind, $value)) {
            $rules[] = [$kind, $value];
        }
    }
    return array_values(array_unique($rules, SORT_REGULAR));
}

function format_rules(array $rules): string {
    return implode(',', array_map(fn($r) => $r[0] . ':' . $r[1], $rules));
}

function rule_is_valid(string $kind, string $value): bool {
    if ($kind === 'search') {
        return $value !== '' && normalize_search($value) === $value;
    }
    $known = ['site' => sites(), 'animal' => animals(), 'cam' => cams()];
    return isset($known[$kind][$value]);
}

/** A subscriber's rules as [kind, value] pairs. */
function subscriber_rules(int $id): array {
    $st = db()->prepare('SELECT kind, value FROM subscription_rules WHERE subscriber_id = ? ORDER BY kind, value');
    $st->execute([$id]);
    return array_map(fn($r) => [$r['kind'], $r['value']], $st->fetchAll());
}

function set_subscriber_rules(int $id, array $rules): void {
    $pdo = db();
    $pdo->beginTransaction();
    $pdo->prepare('DELETE FROM subscription_rules WHERE subscriber_id = ?')->execute([$id]);
    $ins = $pdo->prepare('INSERT INTO subscription_rules (subscriber_id, kind, value) VALUES (?, ?, ?)');
    foreach (array_unique($rules, SORT_REGULAR) as [$kind, $value]) {
        if (rule_is_valid($kind, $value)) {
            $ins->execute([$id, $kind, $value]);
        }
    }
    $pdo->commit();
}

function delete_subscriber_rule(int $id, string $kind, string $value): void {
    db()->prepare('DELETE FROM subscription_rules WHERE subscriber_id = ? AND kind = ? AND value = ?')
        ->execute([$id, $kind, $value]);
}

/**
 * Whether a subscriber's rules cover a cam. Rules of the same kind are alternatives
 * (any one may match); different kinds must all match; a kind with no rules matches
 * anything. So {animal: red-panda} is every red panda cam at any site, and
 * {site: beardsley, animal: river-otter} is otter cams at Beardsley only. A 'search' rule matches
 * cams whose name, site or animals contain its text.
 * No rules at all matches nothing.
 */
function rules_match_cam(array $rules, array $cam): bool {
    if (!$rules) {
        return false;
    }
    $byKind = [];
    foreach ($rules as [$kind, $value]) {
        $byKind[$kind][] = $value;
    }
    $camValues = ['site' => [$cam['site']], 'animal' => $cam['animals'], 'cam' => [$cam['slug']]];
    foreach ($byKind as $kind => $wanted) {
        if ($kind === 'search') {
            $text = cam_search_text($cam);
            if (!array_filter($wanted, fn($w) => $w !== '' && strpos($text, $w) !== false)) {
                return false;
            }
            continue;
        }
        if (!array_intersect($wanted, $camValues[$kind] ?? [])) {
            return false;
        }
    }
    return true;
}

/** Confirmed subscribers, keyed by id, each with their 'rules'. */
function confirmed_subscribers(): array {
    $rows = db()->query('SELECT s.id, s.email, s.token, r.kind, r.value FROM subscribers s
        JOIN subscription_rules r ON r.subscriber_id = s.id WHERE s.confirmed = 1 ORDER BY s.id')->fetchAll();
    $subs = [];
    foreach ($rows as $r) {
        $subs[$r['id']] = $subs[$r['id']] ?? ['id' => (int)$r['id'], 'email' => $r['email'], 'token' => $r['token'], 'rules' => []];
        $subs[$r['id']]['rules'][] = [$r['kind'], $r['value']];
    }
    return $subs;
}

/** Confirmed subscribers whose rules cover a cam (direct cam rules or a site/animal filter), each with 'rules'. */
function subscribers_for_cam(string $slug): array {
    $cam = cams()[$slug] ?? null;
    if ($cam === null || !cam_has_alerts($cam)) {
        return [];
    }
    return array_values(array_filter(confirmed_subscribers(), fn($s) => rules_match_cam($s['rules'], $cam)));
}

/**
 * How many confirmed subscribers each of these cams would alert, keyed by cam slug: people subscribed
 * to the cam itself plus those whose site or animal filter includes it, each counted once.
 */
function follower_counts(array $cams): array {
    $subs = confirmed_subscribers();
    $out = [];
    foreach ($cams as $slug => $cam) {
        $out[$slug] = cam_has_alerts($cam) ? count(array_filter($subs, fn($s) => rules_match_cam($s['rules'], $cam))) : 0;
    }
    return $out;
}

/** Human-readable lines for a subscriber's rules, e.g. "Red Pandas at Beardsley Zoo". */
function describe_rules(array $rules): array {
    $names = ['site' => [], 'animal' => [], 'cam' => [], 'search' => []];
    foreach ($rules as [$kind, $value]) {
        if ($kind === 'search') {
            $names[$kind][] = '“' . $value . '”';
        } elseif ($kind === 'site') {
            $names[$kind][] = sites()[$value]['short_name'] ?? sites()[$value]['name'] ?? $value;
        } elseif ($kind === 'animal' || $kind === 'cam') {
            $names[$kind][] = ($kind === 'animal' ? animals() : cams())[$value]['name'] ?? $value;
        }
    }
    // v1-style subscriptions are cam rules only: list each cam.
    if ($names['cam'] && !$names['site'] && !$names['animal'] && !$names['search']) {
        return $names['cam'];
    }
    $matching = $names['search'] ? 'matching ' . implode(' or ', $names['search']) : '';
    if ($matching !== '' && !$names['site'] && !$names['animal']) {
        $line = 'Cams ' . $matching;
    } else {
        $what = $names['animal'] ? implode(', ', $names['animal']) : 'All animals';
        $where = $names['site'] ? ' at ' . implode(', ', $names['site']) : ' anywhere';
        $line = $what . $where . ($matching !== '' ? ', ' . $matching : '');
    }
    if ($names['cam']) {
        $line .= ' (' . implode(', ', $names['cam']) . ' only)';
    }
    return [$line];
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

/** Recent sightings from any of the given cams. */
function recent_sightings_for(array $slugs, int $limit): array {
    $slugs = array_values($slugs);
    if (!$slugs) {
        return [];
    }
    $limit = max(1, min(200, $limit));
    $in = implode(',', array_fill(0, count($slugs), '?'));
    $st = db()->prepare("SELECT * FROM sightings WHERE cam IN ($in) ORDER BY created_at DESC LIMIT $limit");
    $st->execute($slugs);
    return $st->fetchAll();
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

/** "a", "a and b", "a, b and c". */
function list_words(array $items): string {
    $items = array_values($items);
    if (count($items) < 2) {
        return (string)($items[0] ?? '');
    }
    return implode(', ', array_slice($items, 0, -1)) . ' and ' . end($items);
}

function site_tagline(): string {
    $zs = listed_sites();
    return count($zs) === 1
        ? 'Alerts when the animals on the ' . reset($zs)['short_name'] . ' cams are up and about.'
        : 'Alerts when the animals on zoo cams are up and about.';
}

function page_header(string $title): void {
    ?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= h($title) ?></title>
<?php if (preview_mode()): ?><meta name="robots" content="noindex">
<?php endif; ?><link rel="stylesheet" href="style.css?v=<?= SPOTTED_VERSION ?>">
</head>
<body>
<header class="top"><a href="./" class="brand">Spotted<span>.</span></a>
<p class="tag"><?= h(site_tagline()) ?></p></header>
<main>
<?php
}

function page_footer(): void {
    ?></main>
<footer>
<?php $zs = listed_sites() ?: sites(); ?>
<p>Spotted is an unofficial fan project and is not affiliated with <?= h(list_words(array_column($zs, 'name'))) ?>.
<?php $watched = array_column(alert_cams(listed_cams()), 'site'); $iz = array_filter($zs, fn($z) => in_array($z['slug'], $watched, true)) ?: $zs; ?>
Camera images come from public cams at
<?= implode(', ', array_map(fn($z) => '<a href="' . h($z['cams_page'] ?? $z['website'] ?? '#') . '" target="_blank" rel="noopener">' . h($z['short_name'] ?? $z['name']) . '</a>', $iz)) ?>.
Love the animals? Visit or support the places that care for them:
<?= implode(', ', array_map(fn($z) => '<a href="' . h($z['website'] ?? $z['cams_page'] ?? '#') . '" target="_blank" rel="noopener">' . h($z['short_name'] ?? $z['name']) . '</a>', $zs)) ?>.</p>
<p>&copy; 2026 <a href="https://lentil.red/" target="_blank" rel="noopener">Red Lentil Productions</a> · <a href="about.php">About Spotted</a> · <a href="about.php#safe">Privacy and safety</a> ·
Free software under the <a href="https://www.gnu.org/licenses/agpl-3.0.html" target="_blank" rel="noopener">AGPL-3.0</a>:
<a href="<?= h(SPOTTED_SOURCE_URL) ?>" target="_blank" rel="noopener">source code</a></p>
</footer>
<script src="lightbox.js?v=<?= SPOTTED_VERSION ?>" defer></script>
</body>
</html>
<?php
}
