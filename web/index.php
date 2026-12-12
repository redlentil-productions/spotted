<?php
declare(strict_types=1);
require __DIR__ . '/private/lib.php';

preview_mode(); // before any output: ?preview=1 sets its cookie

$zoos = site_zoos();
$animals = site_animals();
$filter = filter_from_query($_GET);
$picked = fn(string $kind, string $slug) => in_array([$kind, $slug], $filter, true);
$cams = cams_matching($filter, listed_cams());
$byZoo = [];
foreach ($cams as $slug => $cam) {
    $byZoo[$cam['zoo']][$slug] = $cam;
}
// Each cam's recent photos, newest first: the first is shown on its card, and the
// lightbox steps through them all when that card's image is opened.
$camPhotos = [];
$latest = [];
foreach ($cams as $slug => $cam) {
    $rows = recent_sightings(20, $slug);
    $latest[$slug] = $rows[0] ?? null;
    $camPhotos[$slug] = array_map(fn($s) => [
        'src' => 'uploads/' . $s['image'],
        'caption' => $cam['name'] . ' · ' . ago((int)$s['created_at']),
        'alt' => 'Sighting on the ' . $cam['name'] . ' cam',
    ], $rows);
}
$recent = recent_sightings_for(array_keys($cams), 24);
$followers = follower_counts($cams);
$what = $filter ? describe_rules($filter)[0] : '';
$flash = $_GET['m'] ?? '';
$messages = [
    'check' => 'Almost done: check your email for a link to confirm your alerts.',
    'wait'  => 'We just sent you an email. Please check your inbox (and spam folder) before trying again.',
    'bad'   => 'Please enter a valid email address.',
    'nofilter' => 'Pick at least one zoo or animal above, then sign up for alerts.',
];

page_header(count($zoos) === 1 ? 'Spotted: ' . reset($zoos)['short_name'] . ' cam alerts' : 'Spotted: zoo cam alerts');
?>
<?php if (preview_mode()): ?>
<p class="flash preview">Preview: trial cams are shown, marked "Trial". They're watched and their detections saved here, but nobody is alerted about them yet. <a href="./?preview=0">Leave preview</a></p>
<?php endif; ?>
<?php if (isset($messages[$flash])): ?>
<p class="flash"><?= h($messages[$flash]) ?></p>
<?php endif; ?>

<form class="filters" method="get" action="./#cams" data-filters>
  <?php if ($zoos): ?>
  <fieldset>
    <legend>Zoos</legend>
    <div class="chips">
    <?php foreach ($zoos as $slug => $zoo): ?>
      <label class="chip"><input type="checkbox" name="zoo[]" value="<?= h($slug) ?>"<?= $picked('zoo', $slug) ? ' checked' : '' ?>> <?= h($zoo['short_name'] ?? $zoo['name']) ?></label>
    <?php endforeach; ?>
    </div>
  </fieldset>
  <?php endif; ?>
  <?php if ($animals): ?>
  <fieldset>
    <legend>Animals</legend>
    <div class="chips">
    <?php foreach ($animals as $slug => $animal): ?>
      <label class="chip"><input type="checkbox" name="animal[]" value="<?= h($slug) ?>"<?= $picked('animal', $slug) ? ' checked' : '' ?>> <?= h($animal['name']) ?></label>
    <?php endforeach; ?>
    </div>
  </fieldset>
  <?php endif; ?>
  <p class="filter-actions">
    <button type="submit" class="secondary" data-nojs>Show</button>
    <?php if ($filter): ?><a href="./">Show all cams</a><?php endif; ?>
  </p>
</form>

<div id="cams">
<?php if (!$cams): ?>
  <p class="flash">No cams match: none of the zoos you picked show those animals. <a href="./">Show all cams</a></p>
<?php endif; ?>
<?php foreach ($byZoo as $zooSlug => $zooCams): $zoo = zoos()[$zooSlug] ?? null; ?>
  <?php if (count($zoos) > 1 && $zoo): ?>
  <h2 class="zoo"><?= h($zoo['name']) ?> <span><?= h($zoo['location'] ?? '') ?></span></h2>
  <?php endif; ?>
  <section class="cams">
  <?php foreach ($zooCams as $slug => $cam): $s = $latest[$slug]; ?>
    <article class="cam<?= $cam['enabled'] ? '' : ' off' ?><?= empty($cam['trial']) ? '' : ' trial' ?>">
      <?php if ($s): ?>
        <a href="uploads/<?= h($s['image']) ?>" data-lightbox="cam" data-caption="<?= h($cam['name'] . ' · ' . ago((int)$s['created_at'])) ?>" data-gallery="<?= h(json_encode($camPhotos[$slug], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) ?>"><img src="uploads/<?= h($s['image']) ?>" alt="Latest sighting on the <?= h($cam['name']) ?> cam" loading="lazy"></a>
      <?php else: ?>
        <div class="placeholder"><?= $cam['enabled'] ? 'No sightings yet' : 'Cam not live yet' ?></div>
      <?php endif; ?>
      <div class="body">
        <h3><?= h($cam['name']) ?><?php if (!empty($cam['trial'])): ?> <span class="badge">Trial</span><?php endif; ?></h3>
        <p class="meta">
          <?php if (!$cam['enabled']): ?><?= h($cam['note'] ?? 'Not being watched right now.') ?>
          <?php elseif ($s): ?>Last spotted <?= h(ago((int)$s['created_at'])) ?>
          <?php else: ?>Watching&hellip;<?php endif; ?>
          <?php if ($cam['enabled'] && $followers[$slug] > 0): ?><span class="followers">· <?= $followers[$slug] ?> <?= $followers[$slug] === 1 ? 'person' : 'people' ?> following</span><?php endif; ?>
        </p>
        <p class="links"><a href="<?= h($cam['page']) ?>" target="_blank" rel="noopener">Watch live</a>
        <?php if ($cam['enabled'] && empty($cam['trial']) && ($t = ntfy_topic($slug))): ?>
          · <a href="<?= h(ntfy_server() . '/' . $t) ?>" target="_blank" rel="noopener">Push alerts (ntfy)</a>
        <?php endif; ?></p>
      </div>
    </article>
  <?php endforeach; ?>
  </section>
<?php endforeach; ?>
</div>

<section class="signup" id="signup">
  <h2>Get an email when they're active</h2>
  <p>Spotted checks the cams every few minutes during each zoo's camera hours and emails you when it sees movement. One email per cam at most every 45 minutes or so.</p>
  <?php if (!$filter): ?>
    <p><strong>First, pick the zoos or animals you want alerts for above.</strong> Your alerts follow that choice, so they'll include new cams that match it as Spotted adds them.</p>
  <?php else: ?>
  <form method="post" action="subscribe.php">
    <p class="picked">Alerts for: <strong><?= h($what) ?></strong>
      <span class="fine">(<?= count($cams) ?> cam<?= count($cams) === 1 ? '' : 's' ?> now, plus any new ones that match. Change it above.)</span></p>
    <?php foreach ($filter as [$kind, $value]): ?>
      <input type="hidden" name="<?= h($kind) ?>[]" value="<?= h($value) ?>">
    <?php endforeach; ?>
    <label class="email">Email <input type="email" name="email" required autocomplete="email" placeholder="you@example.com"></label>
    <div class="hp" aria-hidden="true"><label>Leave this empty <input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>
    <button type="submit">Send me alerts</button>
  </form>
  <?php endif; ?>
  <p class="fine">We only use your email for these alerts. Every email has a one-click unsubscribe link. Signing up again with the same address replaces your earlier choice.
  <?php if (ntfy_topic('x') !== null): ?>Prefer phone notifications? Install the free <a href="https://ntfy.sh/" target="_blank" rel="noopener">ntfy</a> app and subscribe to a cam's push link above.<?php endif; ?></p>
</section>

<?php if ($recent): ?>
<section class="recent">
  <h2>Recent sightings</h2>
  <div class="grid">
  <?php foreach ($recent as $s): $cam = cams()[$s['cam']] ?? ['name' => $s['cam'], 'zoo' => '']; $z = zoos()[$cam['zoo']] ?? null; ?>
    <?php $caption = $cam['name'] . (count($zoos) > 1 && $z ? ' · ' . ($z['short_name'] ?? $z['name']) : '') . ' · ' . ago((int)$s['created_at']); ?>
    <figure><a href="uploads/<?= h($s['image']) ?>" data-lightbox="recent" data-caption="<?= h($caption) ?>"><img src="uploads/<?= h($s['image']) ?>" alt="<?= h($cam['name']) ?>" loading="lazy"></a>
      <figcaption><?= h($caption) ?></figcaption></figure>
  <?php endforeach; ?>
  </div>
</section>
<?php endif; ?>

<script>
// Apply a chip as soon as it's clicked, with a short URL: ?zoo=a,b&animal=c
document.querySelectorAll('[data-filters]').forEach(function (form) {
  form.querySelectorAll('[data-nojs]').forEach(function (b) { b.hidden = true; });
  form.addEventListener('change', function () {
    var q = [];
    ['zoo', 'animal'].forEach(function (kind) {
      var v = Array.prototype.map.call(form.querySelectorAll('input[name="' + kind + '[]"]:checked'), function (i) { return i.value; });
      if (v.length) q.push(kind + '=' + v.map(encodeURIComponent).join(','));
    });
    location.href = './' + (q.length ? '?' + q.join('&') : '') + '#cams';
  });
});
</script>
<?php page_footer();
