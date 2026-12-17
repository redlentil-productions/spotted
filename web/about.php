<?php
declare(strict_types=1);
require __DIR__ . '/private/lib.php';

$zs = listed_sites() ?: sites();
$detection = cams_config()['detection'] ?? [];
$cooldown = (int)($detection['cooldown_min'] ?? 45);
$frames = (int)($detection['burst_frames'] ?? 3);
$siteLinks = implode(', ', array_map(
    fn($z) => '<a href="' . h($z['cams_page'] ?? $z['website'] ?? '#') . '" target="_blank" rel="noopener">' . h($z['name']) . '</a>',
    $zs
));

page_header('About Spotted');
?>
<article class="about">
  <h1>About Spotted</h1>
  <p class="lede">Zoo and wildlife camera feeds are wonderful, but the animals spend a lot of the day asleep or out of view. Spotted watches the camera feeds
    for you and sends an email when something is moving, so you can tune in while they're up and about.</p>
  <p>It's an unofficial fan project, built for fun and not for profit. It isn't affiliated with or endorsed by any zoo or wildlife agency.
    Right now it watches the public camera feeds of <?= $siteLinks ?>.</p>

  <h2 id="how">How it works</h2>
  <ol>
    <li><strong>Looking.</strong> Every five minutes, during each site's camera hours only, a small program takes
      <?= $frames ?> still snapshots from each camera feed, about a minute apart. It uses the same public images anyone sees on
      the camera feed’s own page.</li>
    <li><strong>Spotting.</strong> It compares the snapshots to find what changed between them. It ignores parts of the
      picture that always move, such as trees, water or an on-screen clock, and allows for clouds and changing light.
      No AI is involved: it's simple picture comparison, so it's sometimes fooled by a keeper, a bird or a shadow.
      Each spot that changed gets a box drawn around it, which is why a box doesn't always frame an animal.</li>
    <li><strong>Double-checking.</strong> Movement has to show up on two checks in a row before it counts, which
      filters out most one-off flickers.</li>
    <li><strong>Telling you.</strong> When it counts, the snapshot is posted on the
      <a href="./">home page</a> and subscribers to that camera feed get an email with a link to watch live.
      Each camera feed sends at most one alert every <?= $cooldown ?> minutes or so, so you won't be flooded.</li>
  </ol>
  <p>New camera feeds start out <strong>calibrating</strong>. Their sightings are posted on the home page, but no emails go out
    until we've looked through them and marked the parts of the picture to ignore. You can sign up for a calibrating
    camera feed now: your alerts start once it's tuned.</p>
  <p>By the time you open the camera feed, the animals may have wandered off again. That's animals for you.</p>

  <h2 id="safe">Why it's safe</h2>

  <h3>For you</h3>
  <ul>
    <li><strong>Your email is only used for alerts.</strong> It isn't shared, sold or used for anything else, and
      there are no newsletters or ads.</li>
    <li><strong>Nobody can sign you up but you.</strong> Signing up sends a confirmation link, and nothing is sent
      after that until you click it. Signups for the same address are limited to one every ten minutes, so the form
      can't be used to flood someone's inbox.</li>
    <li><strong>Leaving takes one click.</strong> Every alert has an unsubscribe link. Stopping all alerts deletes
      your address rather than just hiding it.</li>
    <li><strong>No tracking.</strong> The site sets no cookies, has no analytics, ads or social media trackers, and
      loads nothing from other sites, unless you press “Play here” on a YouTube camera feed: that loads YouTube’s player
      (from youtube-nocookie.com), and YouTube’s own privacy policy applies to it. The only thing stored about you is your email address and what you asked to be
      alerted about. If you collapse the “How it works” box on the home page, your own browser remembers that; nothing
      is sent to us.</li>
  </ul>

  <h3>For the camera owners and their animals</h3>
  <ul>
    <li><strong>Only public images.</strong> Spotted uses camera feeds that zoos and wildlife agencies already share openly with the public, and
      leaves out any camera feed whose owner has limited where it can be shown.</li>
    <li><strong>A light touch.</strong> A handful of still images every five minutes, only while the cameras are
      meant to be on, is far less than one person watching the stream. Spotted never records video.</li>
    <li><strong>Visitors go back to the source.</strong> Every alert and every camera feed links to its owner's own live stream, and
      only the most recent few hundred snapshots are kept here.</li>
    <li><strong>Nothing changes for the animals.</strong> Spotted only looks at pictures that are already online. It
      has no connection to the cameras or the systems behind them.</li>
  </ul>

  <h3>Under the hood</h3>
  <ul>
    <li>Only Spotted's own watcher can post a sighting: each one is signed with a secret key and checked before it's
      accepted, so nobody else can post pictures to the site.</li>
    <li>Sighting images are checked to be real JPEG pictures, and the folder they're kept in can't run code.</li>
    <li>The site's settings, passwords and subscriber list are kept on the server, out of reach of the web.</li>
    <li>All of the code is public, so anyone can check that it does what this page says.</li>
  </ul>

  <h2 id="source">Open source</h2>
  <p>Spotted is free software. The code is on GitHub at
    <a href="<?= h(SPOTTED_SOURCE_URL) ?>" target="_blank" rel="noopener"><?= h(preg_replace('#^https://#', '', SPOTTED_SOURCE_URL)) ?></a>,
    under the <a href="https://www.gnu.org/licenses/agpl-3.0.html" target="_blank" rel="noopener">GNU Affero General
    Public License, version 3</a> (AGPL-3.0).</p>
  <p>That means you're welcome to use it, change it and run your own copy, for your favorite zoo or anything else.
    In return, if you share it or run a changed version as a website, you must make your source code available to
    its users under the same license. That keeps Spotted and everything built from it open for everyone.</p>
  <p class="fine">The license covers Spotted's code. The camera images belong to the zoos and agencies that publish them.</p>

  <h2 id="support">Love the animals?</h2>
  <p>The real work is done by the zoos, their keepers and the wildlife agencies. If you enjoy the camera feeds, please visit or support them:
    <?= implode(', ', array_map(fn($z) => '<a href="' . h($z['website'] ?? $z['cams_page'] ?? '#') . '" target="_blank" rel="noopener">' . h($z['name']) . '</a>', $zs)) ?>.</p>
  <p><a href="./">&larr; Back to the camera feeds</a></p>
</article>
<?php page_footer();
