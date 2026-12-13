<?php
declare(strict_types=1);
require __DIR__ . '/private/lib.php';

$token = (string)($_GET['t'] ?? $_POST['t'] ?? '');
$sub = find_subscriber_by_token($token);
$cam = (string)($_GET['cam'] ?? $_POST['cam'] ?? '');
// Per-cam unsubscribing only applies to a subscriber who has that cam as a rule.
// Anyone else (a filter subscriber, or an old link) is offered, or given, "stop all".
if ($sub && $cam !== '' && !in_array(['cam', $cam], subscriber_rules((int)$sub['id']), true)) {
    $cam = '';
}

// One-click unsubscribe from mail clients (RFC 8058) arrives as a POST.
$isPost = $_SERVER['REQUEST_METHOD'] === 'POST';

if ($sub && $isPost) {
    $pdo = db();
    if ($cam !== '' && isset(cams()[$cam])) {
        delete_subscriber_rule((int)$sub['id'], 'cam', $cam);
    }
    // Stopping all alerts, or removing the last cam, ends the subscription.
    if ($cam === '' || !subscriber_rules((int)$sub['id'])) {
        $pdo->prepare('DELETE FROM subscription_rules WHERE subscriber_id = ?')->execute([$sub['id']]);
        $pdo->prepare('DELETE FROM subscribers WHERE id = ?')->execute([$sub['id']]);
    }
}

page_header('Spotted: unsubscribe');
if (!$sub) {
    echo $isPost
        ? '<p class="flash">You\'re unsubscribed.</p>'
        : '<p class="flash">That link isn\'t valid, or you\'re already unsubscribed.</p>';
} elseif ($isPost) {
    $what = ($cam !== '' && isset(cams()[$cam])) ? 'the ' . h(cams()[$cam]['name']) . ' camera feed' : 'all Spotted alerts';
    echo "<p class=\"flash\">Done. You won't get emails about $what any more.</p>";
} else {
    // Confirm with a button so link scanners in mail systems can't unsubscribe people.
    $camName = ($cam !== '' && isset(cams()[$cam])) ? cams()[$cam]['name'] : '';
    ?>
    <section class="signup">
      <h2>Unsubscribe</h2>
      <form method="post">
        <input type="hidden" name="t" value="<?= h($token) ?>">
        <?php if ($camName): ?>
          <p>Stop alerts for <strong><?= h($camName) ?></strong> to <?= h($sub['email']) ?>?</p>
          <button name="cam" value="<?= h($cam) ?>">Stop <?= h($camName) ?> alerts</button>
          <button name="cam" value="" class="secondary">Stop all alerts</button>
        <?php else: ?>
          <?php $rules = subscriber_rules((int)$sub['id']); ?>
          <p>Stop all Spotted alerts to <?= h($sub['email']) ?>?</p>
          <button>Unsubscribe</button>
          <?php if ($rules && !rules_are_cams_only($rules)): ?>
            <p class="fine">You get alerts for <?= h(implode('; ', describe_rules($rules))) ?>.
            Or <a href="./?<?= h(filter_query($rules)) ?>#signup">change your alerts</a> instead.</p>
          <?php endif; ?>
        <?php endif; ?>
      </form>
    </section>
    <?php
}
page_footer();
