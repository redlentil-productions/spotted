<?php
declare(strict_types=1);
require __DIR__ . '/private/lib.php';

$cams = listed_cams();
$latest = [];
foreach ($cams as $slug => $_) {
    $latest[$slug] = recent_sightings(1, $slug)[0] ?? null;
}
$recent = recent_sightings(24);
$flash = $_GET['m'] ?? '';
$messages = [
    'check' => 'Almost done: check your email for a link to confirm your alerts.',
    'wait'  => 'We just sent you an email. Please check your inbox (and spam folder) before trying again.',
    'bad'   => 'Please enter a valid email address and pick at least one cam.',
];

page_header('Spotted: Beardsley Zoo cam alerts');
?>
<?php if (isset($messages[$flash])): ?>
<p class="flash"><?= h($messages[$flash]) ?></p>
<?php endif; ?>

<section class="cams">
<?php foreach ($cams as $slug => $cam): $s = $latest[$slug]; ?>
  <article class="cam<?= $cam['enabled'] ? '' : ' off' ?>">
    <?php if ($s): ?>
      <a href="uploads/<?= h($s['image']) ?>"><img src="uploads/<?= h($s['image']) ?>" alt="Latest sighting on the <?= h($cam['name']) ?> cam" loading="lazy"></a>
    <?php else: ?>
      <div class="placeholder"><?= $cam['enabled'] ? 'No sightings yet' : 'Cam not live yet' ?></div>
    <?php endif; ?>
    <div class="body">
      <h2><?= h($cam['name']) ?></h2>
      <p class="meta">
        <?php if (!$cam['enabled']): ?><?= h($cam['note'] ?? 'Not being watched right now.') ?>
        <?php elseif ($s): ?>Last spotted <?= h(ago((int)$s['created_at'])) ?>
        <?php else: ?>Watching&hellip;<?php endif; ?>
      </p>
      <p class="links"><a href="<?= h($cam['page']) ?>">Watch live</a>
      <?php if ($cam['enabled'] && ($t = ntfy_topic($slug))): ?>
        · <a href="<?= h(ntfy_server() . '/' . $t) ?>">Push alerts (ntfy)</a>
      <?php endif; ?></p>
    </div>
  </article>
<?php endforeach; ?>
</section>

<section class="signup" id="signup">
  <h2>Get an email when they're active</h2>
  <p>Spotted checks the cams every few minutes from 8:30 a.m. to 6 p.m. and emails you when it sees movement. One email per cam at most every 45 minutes or so.</p>
  <form method="post" action="subscribe.php">
    <fieldset>
      <legend>Which animals?</legend>
      <?php foreach ($cams as $slug => $cam): if (!$cam['enabled']) continue; ?>
        <label><input type="checkbox" name="cams[]" value="<?= h($slug) ?>"> <?= h($cam['name']) ?></label>
      <?php endforeach; ?>
    </fieldset>
    <label class="email">Email <input type="email" name="email" required autocomplete="email" placeholder="you@example.com"></label>
    <div class="hp" aria-hidden="true"><label>Leave this empty <input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>
    <button type="submit">Send me alerts</button>
  </form>
  <p class="fine">We only use your email for these alerts. Every email has a one-click unsubscribe link.
  <?php if (ntfy_topic('x') !== null): ?>Prefer phone notifications? Install the free <a href="https://ntfy.sh/">ntfy</a> app and subscribe to a cam's push link above.<?php endif; ?></p>
</section>

<?php if ($recent): ?>
<section class="recent">
  <h2>Recent sightings</h2>
  <div class="grid">
  <?php foreach ($recent as $s): $cam = cams()[$s['cam']] ?? ['name' => $s['cam']]; ?>
    <figure><a href="uploads/<?= h($s['image']) ?>"><img src="uploads/<?= h($s['image']) ?>" alt="<?= h($cam['name']) ?>" loading="lazy"></a>
      <figcaption><?= h($cam['name']) ?> · <?= h(ago((int)$s['created_at'])) ?></figcaption></figure>
  <?php endforeach; ?>
  </div>
</section>
<?php endif; ?>
<?php page_footer();
