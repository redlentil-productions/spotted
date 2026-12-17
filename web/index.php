<?php
declare(strict_types=1);
require __DIR__ . '/private/lib.php';

$sites = listed_sites();
$animals = listed_animals();
$listed = listed_cams();
$filter = filter_from_query($_GET);
// Cams without alerts are links to feeds Spotted can't watch. They're shown unless the visitor
// ticks "Hide cams without alerts" (hide=1), which also leaves them out of the counts.
$hasFeeds = count(alert_cams($listed)) < count($listed);
$hide = $hasFeeds && ($_GET['hide'] ?? '') === '1';
$pool = $hide ? alert_cams($listed) : $listed;
$picked = fn(string $kind, string $slug) => in_array([$kind, $slug], $filter, true);
$search = '';
foreach ($filter as [$kind, $value]) {
    if ($kind === 'search') {
        $search = $value;
    }
}
$cams = cams_matching($filter, $pool);
$matching = cams_matching($filter, $listed);
$alertMatches = alert_cams($matching);
$calibratingMatches = array_filter($alertMatches, 'cam_calibrating');
$hasCalibrating = (bool)array_filter($listed, 'cam_calibrating');
$feedMatches = array_diff_key($matching, $alertMatches);
// Sites and animals whose only cams are ones without alerts: hidden from the lists while hiding those.
$feedOnly = ['site' => [], 'animal' => []];
foreach ($listed as $c) {
    foreach (['site' => [$c['site']], 'animal' => $c['animals']] as $kind => $values) {
        foreach ($values as $v) {
            $feedOnly[$kind][$v] = ($feedOnly[$kind][$v] ?? true) && !cam_has_alerts($c);
        }
    }
}

// Tabs: the cams come first; a site or animal tab only when there's a choice to make.
$tabs = ['cams' => 'Cams'];
if (count($sites) > 1) {
    $tabs['sites'] = 'Sites';
}
if (count($animals) > 1) {
    $tabs['animals'] = 'Animals';
}
$tab = (string)($_GET['tab'] ?? 'cams');
$tab = $tab === 'zoos' ? 'sites' : $tab; // the tab's name in links from before sites were renamed
if (!isset($tabs[$tab])) {
    $tab = 'cams';
}

/** A link to the home page with these rules and tab. */
$link = function (array $rules, string $tab = 'cams') use ($hide): string {
    $parts = array_filter([filter_query($rules), $hide ? 'hide=1' : '', $tab === 'cams' ? '' : 'tab=' . $tab]);
    return './' . ($parts ? '?' . implode('&', $parts) : '');
};

// Every listed cam is on the page, A–Z by cam name (cams without alerts mixed in), and cams with the same name
// by site, ignoring a leading "The". "Cam 2" sorts before "cam 10". The ones the filter leaves out are hidden,
// so the filter can change in the browser without reloading.
$siteSortName = function (array $cam): string {
    $z = sites()[$cam['site']] ?? [];
    return preg_replace('/^the\s+/i', '', (string)($z['short_name'] ?? $z['name'] ?? ''));
};
$allCams = $listed;
uasort($allCams, fn($a, $b) => strnatcasecmp($a['name'], $b['name']) ?: strnatcasecmp($siteSortName($a), $siteSortName($b)));

// Each site's and animal's count is the cams it would show alongside the visitor's other picks.
$without = fn(string $kind) => array_values(array_filter($filter, fn($r) => $r[0] !== $kind));
$siteCounts = array_count_values(array_column(cams_matching($without('site'), $pool), 'site'));
$animalCounts = array_count_values(array_merge([], ...array_column(cams_matching($without('animal'), $pool), 'animals')));
/** A checklist: items with something to show (or already picked) first, then by name. */
$checklist = function (array $items, array $counts, string $kind) use ($picked, $feedOnly): array {
    $out = [];
    foreach ($items as $slug => $item) {
        $out[] = ['slug' => $slug, 'name' => $item['short_name'] ?? $item['name'], 'n' => $counts[$slug] ?? 0, 'on' => $picked($kind, $slug),
            'feedOnly' => $feedOnly[$kind][$slug] ?? false];
    }
    usort($out, fn($a, $b) => [($b['n'] || $b['on']) ? 1 : 0, strtolower($a['name'])] <=> [($a['n'] || $a['on']) ? 1 : 0, strtolower($b['name'])]);
    return $out;
};
$hint = function (string $kind) use ($filter, $hasFeeds, $hide): string {
    $others = array_filter($filter, fn($r) => $r[0] !== $kind);
    $noun = $kind === 'site' ? 'Sites' : 'Animals';
    $text = $others
        ? "Numbers count camera feeds that match your other picks. $noun without any are faded at the end."
        : 'Numbers count each ' . $kind . '’s camera feeds.';
    if ($hasFeeds) {
        $text .= $hide ? " $noun with only camera feeds Spotted can’t check are hidden." : ' “No alerts” marks ones whose camera feeds Spotted can’t check.';
    }
    return $text;
};
/** The note under the cam search: what's shown, and what the hide box is hiding. */
$camNote = function () use ($hide, $feedMatches): string {
    $n = count($feedMatches);
    if ($hide && $n) {
        return ($n === 1 ? '1 more camera feed matches but can’t send alerts.' : "$n more camera feeds match but can’t send alerts.")
            . ' Untick “Hide cams without alerts” to see ' . ($n === 1 ? 'it' : 'them') . '.';
    }
    if (!$hide && $n) {
        return 'Searches camera feed, site and animal names. Camera feeds marked “No alerts” can be watched, but Spotted can’t check them, so they’re left out of alerts.';
    }
    return 'Searches camera feed, site and animal names. A search is kept with your picks, so your alerts can follow it too.';
};

// Each cam's recent photos, newest first: the first is shown on its card, and the
// lightbox steps through them all when that card's image is opened.
$camPhotos = [];
$latest = [];
foreach ($allCams as $slug => $cam) {
    $rows = cam_has_alerts($cam) ? recent_sightings(20, $slug) : [];
    $latest[$slug] = $rows[0] ?? null;
    $camPhotos[$slug] = array_map(fn($s) => [
        'src' => 'uploads/' . $s['image'],
        'caption' => $cam['name'] . ' · ' . ago((int)$s['created_at']),
        'alt' => 'Sighting on the ' . $cam['name'] . ' camera feed',
    ], $rows);
}
$recent = recent_sightings_for(array_keys($cams), 24);
$followers = follower_counts($allCams);
$what = $filter ? describe_rules($filter)[0] : '';
$flash = $_GET['m'] ?? '';
$messages = [
    'check' => 'Almost done: check your email for a link to confirm your alerts.',
    'wait'  => 'We just sent you an email. Please check your inbox (and spam folder) before trying again.',
    'bad'   => 'Please enter a valid email address.',
    'nofilter' => 'Pick at least one site or animal, or search the camera feeds, then sign up for alerts.',
    'noalerts' => 'None of the camera feeds that match can send alerts yet. Pick a site or animal Spotted checks, then sign up.',
];
// What the browser needs to filter the cams itself: each cam's site, animals and search text.
$camData = [];
foreach ($allCams as $slug => $cam) {
    $camData[$slug] = ['site' => $cam['site'], 'animals' => $cam['animals'], 'text' => cam_search_text($cam)] + (cam_has_alerts($cam) ? [] : ['feed' => 1]);
}
$names = [];
foreach ($sites as $slug => $z) {
    $names['site'][$slug] = $z['short_name'] ?? $z['name'];
}
foreach ($animals as $slug => $a) {
    $names['animal'][$slug] = $a['name'];
}
$x = '<svg aria-hidden="true" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round"><path d="M6 6l12 12M18 6L6 18"/></svg>';
$ext = '<svg aria-hidden="true" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 4h6v6"/><path d="M20 4l-9 9"/><path d="M18 14v5a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V7a1 1 0 0 1 1-1h5"/></svg>';
$play = '<svg aria-hidden="true" width="34" height="34" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="M10 8.5l5.5 3.5-5.5 3.5z" fill="currentColor"/></svg>';
$lens = '<svg aria-hidden="true" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><circle cx="11" cy="11" r="7"/><path d="M20 20l-4-4"/></svg>';

page_header(count($sites) === 1 ? 'Spotted: ' . reset($sites)['short_name'] . ' cam alerts' : 'Spotted: zoo and wildlife cam alerts');
?>
<?php /* An accordion: open by default. Collapsing it is remembered in this browser (browse.js), and the script
   after the summary closes it again before it's drawn. Without JavaScript it still opens and closes. */ ?>
<details class="intro" open data-intro>
  <summary><h2>How it works</h2><svg class="chevron" aria-hidden="true" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M6 9l6 6 6-6"/></svg></summary>
  <script>try { if (localStorage.getItem('spotted-intro-collapsed') || localStorage.getItem('spotted-intro-closed')) document.currentScript.parentNode.removeAttribute('open'); } catch (e) {}</script>
  <div class="intro-main">
    <div class="intro-lead">
      <p>Every five minutes, this site compares a few snapshots from each camera feed. When movement is detected, a picture is
      posted here with a box around each spot that changed. Since it looks for movement, not animals, a box sometimes
      lands on a keeper, a shadow or a swaying branch. We try to “tune” the process to reduce the number of erroneous
      detections, but some mistakes should be expected.</p>
      <p>Use the search box and filter tabs below to find the camera feeds you want to watch. You can also
      <a href="#signup">sign up to receive alerts</a> by entering your email. We only use it for alerts and never share
      it, and every email has a one-click unsubscribe link.</p>
    </div>
    <figure class="intro-example">
      <img src="example-sighting.jpg" width="640" height="360" alt="A sighting: a yellow box drawn around a red panda on top of its climbing tower">
      <figcaption>A sighting on Beardsley Zoo’s indoor red panda camera feed</figcaption>
    </figure>
    <?php if ($hasCalibrating || $hasFeeds): ?>
    <div class="intro-cols">
      <?php if ($hasFeeds): ?>
      <p>Camera feeds marked <span class="pill-tag">No alerts</span> never send alert emails. They’re on YouTube or other sites
      we can’t check. You can click to watch them.</p>
      <?php endif; ?>
      <?php if ($hasCalibrating): ?>
      <p>Camera feeds marked <span class="badge">Calibrating</span> are new. Their sightings show here, but no alert emails
      go out until they’re tuned. You can subscribe to them now.</p>
      <?php endif; ?>
    </div>
    <?php endif; ?>
    <p class="intro-links"><a href="about.php">About Spotted</a> · <a href="about.php#safe">Privacy and safety</a> · <a href="about.php#source">Open source</a></p>
  </div>
</details>
<?php if (isset($messages[$flash])): ?>
<p class="flash"><?= h($messages[$flash]) ?></p>
<?php endif; ?>

<div class="browse" id="cams" data-browse data-tab="<?= h($tab) ?>">
  <div class="picks">
    <span class="picks-label">Showing <strong data-total-text><?= count($cams) ?> cam<?= count($cams) === 1 ? '' : 's' ?></strong> of</span>
    <span class="pills" data-pills>
    <?php foreach ($filter as $rule): [$kind, $value] = $rule; $rest = array_values(array_filter($filter, fn($r) => $r !== $rule)); ?>
      <?php if ($kind === 'search'): ?>
      <a class="pill search" href="<?= h($link($rest, $tab)) ?>" data-kind="search" aria-label="Remove search <?= h($value) ?>"><?= $lens ?><span>“<?= h($value) ?>”</span><?= $x ?></a>
      <?php else: ?>
      <a class="pill" href="<?= h($link($rest, $tab)) ?>" data-kind="<?= h($kind) ?>" data-value="<?= h($value) ?>" aria-label="Remove <?= h($names[$kind][$value] ?? $value) ?>"><span><?= h($names[$kind][$value] ?? $value) ?></span><?= $x ?></a>
      <?php endif; ?>
    <?php endforeach; ?>
    </span>
    <span class="picks-none" data-none<?= $filter ? ' hidden' : '' ?>>every site and animal</span>
    <span class="picks-actions" data-actions<?= $filter ? '' : ' hidden' ?>>
      <a href="<?= h($link([], $tab)) ?>" class="clear" data-clear>Clear all</a>
      <a href="#signup" class="subscribe" data-subscribe<?= $alertMatches ? '' : ' hidden' ?>><svg aria-hidden="true" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9"/><path d="M10.3 21a1.94 1.94 0 0 0 3.4 0"/></svg>Subscribe</a>
    </span>
  </div>

  <form method="get" action="./#cams" data-filters>
    <input type="hidden" name="tab" value="<?= h($tab) ?>" data-tab-input>
    <div class="tabs" role="tablist" aria-label="Browse">
    <?php foreach ($tabs as $key => $label): ?>
      <a role="tab" id="tab-<?= $key ?>" href="<?= h($link($filter, $key)) ?>#cams" aria-controls="panel-<?= $key ?>" aria-selected="<?= $key === $tab ? 'true' : 'false' ?>" data-tab="<?= $key ?>"><?= $label ?> (<span data-<?= $key === 'cams' ? 'total' : 'listcount' ?>><?= $key === 'cams' ? count($cams) : count(array_filter(array_keys($key === 'sites' ? $sites : $animals), fn($slug) => !$hide || !($feedOnly[$key === 'sites' ? 'site' : 'animal'][$slug] ?? false) || $picked($key === 'sites' ? 'site' : 'animal', $slug))) ?></span>)</a>
    <?php endforeach; ?>
    </div>
    <div class="panel">
      <section id="panel-cams" role="tabpanel" aria-labelledby="tab-cams" data-panel="cams"<?= $tab === 'cams' ? '' : ' hidden' ?>>
        <div class="panel-bar">
          <label class="searchbox"><?= $lens ?><span class="sr">Search cams</span><input type="search" name="q" value="<?= h($search) ?>" placeholder="Search cams, sites or animals" maxlength="40" data-search></label>
          <?php if ($hasFeeds): ?>
          <label class="hidefeeds"><input type="checkbox" name="hide" value="1"<?= $hide ? ' checked' : '' ?> data-hide>Hide cams without alerts <span class="n">(<span data-feed-count><?= count($feedMatches) ?></span>)</span></label>
          <?php endif; ?>
          <button type="submit" class="secondary" data-nojs>Search</button>
        </div>
        <p class="panel-note" data-cam-note><?= h($camNote()) ?></p>
        <div class="cams">
        <?php foreach ($allCams as $slug => $cam): $s = $latest[$slug]; $z = sites()[$cam['site']] ?? null; $via = cam_has_alerts($cam) ? null : (FEED_VIA[$cam['via'] ?? ''] ?? FEED_VIA['zoo-site']); ?>
          <?php if ($via): ?>
          <article class="cam feed" data-cam="<?= h($slug) ?>"<?= isset($cams[$slug]) ? '' : ' hidden' ?>>
            <?php if ($embed = youtube_embed_url($cam)): ?>
            <div class="feed-tile" data-player>
              <a class="play" href="<?= h($cam['page']) ?>" target="_blank" rel="noopener" data-embed="<?= h($embed) ?>" data-title="<?= h($cam['name'] . ', ' . ($z['short_name'] ?? $z['name'] ?? '')) ?>"><?= $play ?><span class="label">Play here</span><span class="sr"> <?= h($cam['name']) ?></span><span class="from">Loads YouTube’s player</span></a>
              <span class="tag">No alerts</span>
            </div>
            <?php else: ?>
            <?php /* The whole tile opens the cam, like a photo. It's the same link as "Watch on …" below, so it's skipped by keyboard and screen readers. */ ?>
            <a class="feed-tile" href="<?= h($cam['page']) ?>" target="_blank" rel="noopener" tabindex="-1" aria-hidden="true"><?= $play ?><span class="label">Plays on <?= h($via['host']) ?></span><span class="tag">No alerts</span></a>
            <?php endif; ?>
            <div class="body">
              <h3><?= h($cam['name']) ?></h3>
              <p class="meta"><?php if (count($sites) > 1 && $z): ?><?= h($z['short_name'] ?? $z['name']) ?> · <?php endif; ?><?= h($cam['why'] ?? $via['why']) ?></p>
              <p class="links"><a href="<?= h($cam['page']) ?>" target="_blank" rel="noopener" class="out"><?= h($via['action']) ?><?= $ext ?><span class="sr"> (opens <?= h($via['host']) ?>)</span></a></p>
            </div>
          </article>
          <?php continue; endif; ?>
          <article class="cam<?= $cam['enabled'] ? '' : ' off' ?><?= cam_calibrating($cam) ? ' calibrating' : '' ?>" data-cam="<?= h($slug) ?>"<?= isset($cams[$slug]) ? '' : ' hidden' ?>>
            <?php if ($s): ?>
              <a href="uploads/<?= h($s['image']) ?>" data-lightbox="cam" data-caption="<?= h($cam['name'] . ' · ' . ago((int)$s['created_at'])) ?>" data-gallery="<?= h(json_encode($camPhotos[$slug], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) ?>"><img src="uploads/<?= h($s['image']) ?>" alt="Latest sighting on the <?= h($cam['name']) ?> camera feed" loading="lazy"></a>
            <?php else: ?>
              <div class="placeholder"><?= $cam['enabled'] ? 'No sightings yet' : 'Camera feed not live yet' ?></div>
            <?php endif; ?>
            <?php if (cam_calibrating($cam)): ?><span class="badge on-img" title="New cam: sightings are shown, but no alerts are sent until it’s tuned">Calibrating</span><?php endif; ?>
            <div class="body">
              <h3><?= h($cam['name']) ?></h3>
              <p class="meta">
                <?php if (count($sites) > 1 && $z): ?><?= h($z['short_name'] ?? $z['name']) ?> · <?php endif; ?>
                <?php if (!$cam['enabled']): ?><?= h($cam['note'] ?? 'Not being watched right now.') ?>
                <?php elseif ($s): ?>Last spotted <?= h(ago((int)$s['created_at'])) ?>
                <?php else: ?>Watching&hellip;<?php endif; ?>
                <?php if ($cam['enabled'] && $followers[$slug] > 0): ?><span class="followers">· <?= $followers[$slug] ?> <?= $followers[$slug] === 1 ? 'person' : 'people' ?> following</span><?php endif; ?>
              </p>
              <p class="links"><a href="<?= h($cam['page']) ?>" target="_blank" rel="noopener">Watch live</a>
              <?php if ($cam['enabled'] && !cam_calibrating($cam) && ($t = ntfy_topic($slug))): ?>
                · <a href="<?= h(ntfy_server() . '/' . $t) ?>" target="_blank" rel="noopener">Push alerts (ntfy)</a>
              <?php endif; ?></p>
            </div>
          </article>
        <?php endforeach; ?>
        </div>
        <p class="panel-empty" data-empty<?= $cams ? ' hidden' : '' ?>>No cams <?= $hide ? 'with alerts ' : '' ?>match all of your picks. Remove one above, or <a href="./" data-clear>show all cams</a>.</p>
      </section>
      <?php foreach (['sites' => ['site', $sites, $siteCounts, 'Find a site'], 'animals' => ['animal', $animals, $animalCounts, 'Find an animal']] as $key => [$kind, $items, $counts, $find]): ?>
        <?php if (isset($tabs[$key])): ?>
      <section id="panel-<?= $key ?>" role="tabpanel" aria-labelledby="tab-<?= $key ?>" data-panel="<?= $key ?>"<?= $tab === $key ? '' : ' hidden' ?>>
        <div class="panel-bar" data-jsonly hidden>
          <label class="searchbox"><?= $lens ?><span class="sr"><?= $find ?></span><input type="search" placeholder="<?= $find ?>" data-find></label>
        </div>
        <p class="panel-note" data-hint="<?= $kind ?>"><?= h($hint($kind)) ?></p>
        <div class="checklist">
        <?php foreach ($checklist($items, $counts, $kind) as $item): ?>
          <label class="check<?= ($item['n'] || $item['on']) ? '' : ' zero' ?><?= $hide && $item['feedOnly'] && !$item['on'] ? ' gone' : '' ?>" data-name="<?= h(strtolower($item['name'])) ?>"<?= $item['feedOnly'] ? ' data-feed-only' : '' ?>><input type="checkbox" name="<?= $kind ?>[]" value="<?= h($item['slug']) ?>"<?= $item['on'] ? ' checked' : '' ?>><span><?= h($item['name']) ?></span><span class="n">(<span data-count><?= $item['n'] ?></span>)</span><?php if ($item['feedOnly']): ?><span class="x">no alerts</span><?php endif; ?></label>
        <?php endforeach; ?>
        </div>
        <p class="panel-empty" data-nomatch hidden>No matches.</p>
        <p class="panel-actions" data-nojs><button type="submit" class="secondary">Show</button></p>
      </section>
        <?php endif; ?>
      <?php endforeach; ?>
    </div>
  </form>
</div>
<script type="application/json" id="cam-data"><?= json_encode(['cams' => $camData, 'names' => $names], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>

<section class="signup" id="signup">
  <h2>Get an email when they're active</h2>
  <p>Spotted checks the camera feeds every few minutes during each site's camera hours and emails you when it sees movement. One email per camera feed at most every 45 minutes or so.</p>
  <?php if ($filter && !$alertMatches): ?>
    <p class="nothing">None of the camera feeds that match can send alerts yet, so there’s nothing to subscribe to. Pick a site or animal Spotted checks, or watch these live above.</p>
  <?php elseif (!$filter): ?>
    <p><strong>First, pick the sites or animals you want alerts for above, or search the camera feeds.</strong> Your alerts follow that choice, so they'll include new camera feeds that match it as Spotted adds them.</p>
  <?php else: ?>
  <form method="post" action="subscribe.php">
    <p class="picked">Alerts for: <strong><?= h($what) ?></strong>
      <span class="fine">(<?= count($alertMatches) ?> camera feed<?= count($alertMatches) === 1 ? '' : 's' ?> now, plus any new ones that match. Change it above.)</span></p>
    <?php if ($calibratingMatches): ?>
    <p class="fine not-included"><?= count($calibratingMatches) === count($alertMatches)
        ? (count($alertMatches) === 1 ? 'That camera feed is' : 'Those camera feeds are') . ' still calibrating, so your alerts will start once ' . (count($alertMatches) === 1 ? 'it’s' : 'they’re') . ' tuned.'
        : count($calibratingMatches) . ' of them ' . (count($calibratingMatches) === 1 ? 'is' : 'are') . ' still calibrating: alerts for ' . (count($calibratingMatches) === 1 ? 'it' : 'those') . ' start once ' . (count($calibratingMatches) === 1 ? 'it’s' : 'they’re') . ' tuned.' ?></p>
    <?php endif; ?>
    <?php if ($feedMatches): $f = reset($feedMatches); ?>
    <p class="fine not-included"><?= count($feedMatches) === 1
        ? 'Not included: ' . h($f['name']) . ' at ' . h(sites()[$f['site']]['short_name'] ?? sites()[$f['site']]['name'] ?? $f['site']) . ', which can’t send alerts.'
        : 'Not included: ' . count($feedMatches) . ' camera feeds that match but can’t send alerts.' ?></p>
    <?php endif; ?>
    <?php foreach ($filter as [$kind, $value]): ?>
      <input type="hidden" name="<?= $kind === 'search' ? 'q' : h($kind) . '[]' ?>" value="<?= h($value) ?>">
    <?php endforeach; ?>
    <label class="email">Email <input type="email" name="email" required autocomplete="email" placeholder="you@example.com"></label>
    <div class="hp" aria-hidden="true"><label>Leave this empty <input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>
    <button type="submit">Send me alerts</button>
  </form>
  <?php endif; ?>
  <p class="fine">We only use your email for these alerts. Every email has a one-click unsubscribe link. Signing up again with the same address replaces your earlier choice.
  <?php if (ntfy_topic('x') !== null): ?>Prefer phone notifications? Install the free <a href="https://ntfy.sh/" target="_blank" rel="noopener">ntfy</a> app and subscribe to a camera feed’s push link above.<?php endif; ?></p>
</section>

<section class="recent" id="recent">
  <h2>Recent sightings <span><?= $filter ? 'on the camera feeds you picked' : 'on all camera feeds' ?></span></h2>
  <?php if ($recent): ?>
  <div class="grid">
  <?php foreach ($recent as $s): $cam = cams()[$s['cam']] ?? ['name' => $s['cam'], 'site' => '']; $z = sites()[$cam['site']] ?? null; ?>
    <?php $caption = $cam['name'] . (count($sites) > 1 && $z ? ' · ' . ($z['short_name'] ?? $z['name']) : '') . ' · ' . ago((int)$s['created_at']); ?>
    <figure><a href="uploads/<?= h($s['image']) ?>" data-lightbox="recent" data-caption="<?= h($caption) ?>"><img src="uploads/<?= h($s['image']) ?>" alt="<?= h($cam['name']) ?>" loading="lazy"></a>
      <figcaption><?= h($caption) ?></figcaption></figure>
  <?php endforeach; ?>
  </div>
  <?php else: ?>
  <p class="fine">No sightings yet on the camera feeds that match.</p>
  <?php endif; ?>
</section>

<script src="browse.js?v=<?= SPOTTED_VERSION ?>" defer></script>
<?php page_footer();
