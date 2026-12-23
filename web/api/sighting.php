<?php
// Receives a sighting from the GitHub Actions watcher, stores the snapshot,
// and notifies subscribers. Requests must be signed with the shared secret.
declare(strict_types=1);
require __DIR__ . '/../private/lib.php';

header('Content-Type: application/json');

function fail(int $code, string $msg): never {
    http_response_code($code);
    echo json_encode(['ok' => false, 'error' => $msg]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    fail(405, 'POST only');
}

$secret = (string)(config()['secret'] ?? '');
if ($secret === '' || $secret === 'CHANGE_ME') {
    fail(503, 'not configured');
}

$ts = (string)($_SERVER['HTTP_X_SPOTTED_TIMESTAMP'] ?? '');
$sig = (string)($_SERVER['HTTP_X_SPOTTED_SIGNATURE'] ?? '');
$slug = (string)($_POST['cam'] ?? '');
$file = $_FILES['image'] ?? null;

if (!ctype_digit($ts) || abs(time() - (int)$ts) > 300) {
    fail(401, 'stale or missing timestamp');
}
if (!$file || ($file['error'] ?? 1) !== UPLOAD_ERR_OK || $file['size'] > 8 * 1024 * 1024) {
    fail(400, 'missing or oversized image');
}
$bytes = (string)file_get_contents($file['tmp_name']);
$expected = hash_hmac('sha256', $ts . '.' . $slug . '.' . hash('sha256', $bytes), $secret);
if (!hash_equals($expected, $sig)) {
    fail(401, 'bad signature');
}

$cam = cams()[$slug] ?? null;
if (!$cam || !$cam['enabled']) {
    fail(400, 'unknown cam');
}
$info = @getimagesizefromstring($bytes);
if (!$info || $info[2] !== IMAGETYPE_JPEG) {
    fail(400, 'not a JPEG');
}

// Store the image under uploads/YYYY/MM/.
$rel = date('Y/m') . '/' . $slug . '-' . date('Ymd-His') . '-' . bin2hex(random_bytes(3)) . '.jpg';
$dest = __DIR__ . '/../uploads/' . $rel;
if (!is_dir(dirname($dest)) && !mkdir(dirname($dest), 0755, true)) {
    fail(500, 'cannot create upload folder');
}
if (file_put_contents($dest, $bytes) === false) {
    fail(500, 'cannot save image');
}

$pdo = db();
$now = time();
$cooldown = 60 * (int)(config()['alert_cooldown_min'] ?? 30);
$st = $pdo->prepare('SELECT MAX(created_at) AS t FROM sightings WHERE cam = ? AND notified = 1');
$st->execute([$slug]);
$lastNotified = (int)($st->fetch()['t'] ?? 0);
// Trial cams, shown on the site as "Calibrating" (or the watcher saying a cam is on trial, in case
// this server's cams.json lags behind), are stored and shown: nobody is emailed or pushed.
$trial = !empty($cam['trial']) || (string)($_POST['trial'] ?? '') === '1';
$notify = !$trial && $now - $lastNotified >= $cooldown;

$pdo->prepare('INSERT INTO sightings (cam, image, score, notified, taken_at, created_at) VALUES (?, ?, ?, ?, ?, ?)')
    ->execute([$slug, $rel, (float)($_POST['score'] ?? 0), $notify ? 1 : 0, substr((string)($_POST['taken_at'] ?? ''), 0, 40), $now]);

$sent = 0;
if ($notify) {
    $imageUrl = base_url() . '/uploads/' . $rel;
    $title = $cam['name'] . ' are active!';
    ntfy_publish($slug, $title, "Spotted saw movement on the {$cam['name']} camera feed just now.", $imageUrl, $cam['page']);

    // Each email carries a smaller copy of the snapshot, embedded rather than linked (see mail.php).
    $image = ['cid' => 'snapshot-' . bin2hex(random_bytes(6)) . '@spotted', 'bytes' => alert_image($dest), 'name' => $slug . '.jpg'];
    foreach (subscribers_for_cam($slug) as $row) {
        $mail = alert_email($cam, $slug, $row, $imageUrl, $image['cid']);
        if (send_message($row['email'], $title, $mail['text'], $mail['html'], $image, [
            'List-Unsubscribe' => '<' . $mail['unsubscribe'] . '>',
            'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
        ])) {
            $sent++;
        }
    }
}

// Keep the uploads folder from growing forever. The limit is per cam, so busy cams don't push out
// the photos of quiet ones. Only this cam just gained a photo, so only its older ones need checking.
$keep = max(1, (int)(config()['keep_per_cam'] ?? 40));
$old = $pdo->prepare('SELECT id, image FROM sightings WHERE cam = ? ORDER BY created_at DESC, id DESC LIMIT 100000 OFFSET ' . $keep);
$old->execute([$slug]);
$delete = $pdo->prepare('DELETE FROM sightings WHERE id = ?');
foreach ($old->fetchAll() as $o) {
    @unlink(__DIR__ . '/../uploads/' . $o['image']);
    $delete->execute([$o['id']]);
}

echo json_encode(['ok' => true, 'trial' => $trial, 'notified' => $notify, 'emails' => $sent, 'image' => $rel]);
