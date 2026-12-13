<?php
declare(strict_types=1);
require __DIR__ . '/private/lib.php';

$sub = find_subscriber_by_token((string)($_GET['t'] ?? ''));
page_header('Spotted: confirm alerts');

if (!$sub) {
    echo '<p class="flash">That link has expired or isn\'t valid. You can <a href="./#signup">sign up again</a>.</p>';
} else {
    if ($sub['pending_cams'] !== '') {
        set_subscriber_rules((int)$sub['id'], parse_rules($sub['pending_cams']));
    }
    db()->prepare("UPDATE subscribers SET confirmed = 1, pending_cams = '' WHERE id = ?")->execute([$sub['id']]);
    $names = describe_rules(subscriber_rules((int)$sub['id']));
    echo '<section class="signup"><h2>You\'re all set</h2><p>We\'ll email <strong>' . h($sub['email'])
        . '</strong> when there\'s activity on:</p><ul><li>' . implode('</li><li>', array_map('h', $names))
        . '</li></ul><p><a href="unsubscribe.php?t=' . h($sub['token']) . '">Unsubscribe</a> any time. <a href="./">Back to the camera feeds</a></p></section>';
}
page_footer();
