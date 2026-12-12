<?php
declare(strict_types=1);
require __DIR__ . '/private/lib.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ./#signup');
    exit;
}

// Bots fill in the hidden field; pretend it worked.
if (($_POST['website'] ?? '') !== '') {
    header('Location: ./?m=check');
    exit;
}

$email = strtolower(trim((string)($_POST['email'] ?? '')));
$picked = array_values(array_filter(
    (array)($_POST['cams'] ?? []),
    fn($s) => is_string($s) && isset(listed_cams()[$s]) && cams()[$s]['enabled']
));
if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254 || !$picked) {
    header('Location: ./?m=bad#signup');
    exit;
}

$pdo = db();
$st = $pdo->prepare('SELECT * FROM subscribers WHERE email = ?');
$st->execute([$email]);
$sub = $st->fetch();
$now = time();

// Don't let the form be used to flood someone's inbox.
if ($sub && $now - (int)$sub['last_mail_at'] < 600) {
    header('Location: ./?m=wait#signup');
    exit;
}

// Changes only take effect once the address owner clicks the emailed link.
$pending = format_rules(array_map(fn($s) => ['cam', $s], $picked));
if ($sub) {
    $pdo->prepare('UPDATE subscribers SET pending_cams = ?, last_mail_at = ? WHERE id = ?')
        ->execute([$pending, $now, $sub['id']]);
    $token = $sub['token'];
} else {
    $token = new_token();
    $pdo->prepare('INSERT INTO subscribers (email, token, confirmed, pending_cams, last_mail_at, created_at) VALUES (?, ?, 0, ?, ?, ?)')
        ->execute([$email, $token, $pending, $now, $now]);
}

$names = array_map(fn($s) => cams()[$s]['name'], $picked);
$link = base_url() . '/confirm.php?t=' . $token;
$body = "Hi!\n\nSomeone (hopefully you) asked Spotted to email this address when these zoo cams show activity:\n\n"
    . '  - ' . implode("\n  - ", $names) . "\n\n"
    . "Click to confirm:\n$link\n\n"
    . "If this wasn't you, ignore this email and nothing will happen.\n\n"
    . "- Spotted (an unofficial Beardsley Zoo cam fan project)\n";
send_mail($email, 'Confirm your Spotted zoo cam alerts', $body);

header('Location: ./?m=check');
