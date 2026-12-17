<?php
declare(strict_types=1);
require __DIR__ . '/private/lib.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ./#signup');
    exit;
}

// The filter from the home page (site[] and animal[]). cams[] is still accepted
// from the old cam checklist, in case someone has that page open.
$rules = filter_from_query($_POST);
foreach ((array)($_POST['cams'] ?? []) as $s) {
    if (is_string($s) && isset(listed_cams()[$s]) && cams()[$s]['enabled']) {
        $rules[] = ['cam', $s];
    }
}

/** Back to the home page with the same filter and a message. */
$back = function (string $m) use ($rules): void {
    $q = filter_query($rules);
    header('Location: ./?' . ($q === '' ? '' : $q . '&') . 'm=' . $m . '#signup');
    exit;
};

// Bots fill in the hidden field; pretend it worked.
if (($_POST['website'] ?? '') !== '') {
    $back('check');
}

$email = strtolower(trim((string)($_POST['email'] ?? '')));
if (!$rules) {
    $back('nofilter');
}
// Nothing to alert about when every cam that matches is one Spotted can't watch.
if (!cams_matching($rules, alert_cams(listed_cams()))) {
    $back('noalerts');
}
if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254) {
    $back('bad');
}

$pdo = db();
$st = $pdo->prepare('SELECT * FROM subscribers WHERE email = ?');
$st->execute([$email]);
$sub = $st->fetch();
$now = time();

// Don't let the form be used to flood someone's inbox.
if ($sub && $now - (int)$sub['last_mail_at'] < 600) {
    $back('wait');
}

// Changes only take effect once the address owner clicks the emailed link.
$pending = format_rules($rules);
if ($sub) {
    $pdo->prepare('UPDATE subscribers SET pending_cams = ?, last_mail_at = ? WHERE id = ?')
        ->execute([$pending, $now, $sub['id']]);
    $token = $sub['token'];
} else {
    $token = new_token();
    $pdo->prepare('INSERT INTO subscribers (email, token, confirmed, pending_cams, last_mail_at, created_at) VALUES (?, ?, 0, ?, ?, ?)')
        ->execute([$email, $token, $pending, $now, $now]);
}

$link = base_url() . '/confirm.php?t=' . $token;
$body = "Hi!\n\nSomeone (hopefully you) asked Spotted to email this address when zoo and wildlife camera feeds show activity for:\n\n"
    . '  - ' . implode("\n  - ", describe_rules($rules)) . "\n\n"
    . ($sub && (int)$sub['confirmed'] === 1 ? "This replaces the alerts you have now.\n\n" : '')
    . "Click to confirm:\n$link\n\n"
    . "If this wasn't you, ignore this email and nothing will happen.\n\n"
    . "- Spotted (an unofficial zoo and wildlife camera feed fan project)\n";
send_mail($email, 'Confirm your Spotted camera feed alerts', $body);

$back('check');
