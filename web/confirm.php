<?php
declare(strict_types=1);
require __DIR__ . '/private/lib.php';

$sub = find_subscriber_by_token((string)($_GET['t'] ?? ''));
page_header('Spotted: confirm alerts');

if (!$sub) {
    echo '<p class="flash">That link has expired or isn\'t valid. You can <a href="./#signup">sign up again</a>.</p>';
} else {
    if ($sub['pending_cams'] !== '') {
        set_subscriber_cams((int)$sub['id'], explode(',', $sub['pending_cams']));
    }
    db()->prepare("UPDATE subscribers SET confirmed = 1, pending_cams = '' WHERE id = ?")->execute([$sub['id']]);
    $names = array_map(fn($s) => cams()[$s]['name'] ?? $s, subscriber_cams((int)$sub['id']));
    echo '<section class="signup"><h2>You\'re all set</h2><p>We\'ll email <strong>' . h($sub['email'])
        . '</strong> when there\'s activity on:</p><ul><li>' . implode('</li><li>', array_map('h', $names))
        . '</li></ul><p><a href="unsubscribe.php?t=' . h($sub['token']) . '">Unsubscribe</a> any time. <a href="./">Back to the cams</a></p></section>';
}
page_footer();
