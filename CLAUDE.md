# Spotted: notes for Claude

See README.md for how the project works. This file covers how changes are merged and deployed.

## Writing

- Use American English spelling in everything: site text, emails, docs, comments and commit messages
  (favorite, color, behavior, organize, license, gray). The `LICENSE` file is the GNU text and stays verbatim.
- In site text, say "camera feed(s)" in sentences. "Cams" is only for short labels: the Cams tab, "Showing N cams",
  the search placeholder and the "Hide cams without alerts" checkbox. Emails say "camera feed" too.
- The home page's How it works panel calls Spotted "this site" or "we", not "Spotted".

## Merging

- Work on the session's `claude/...` branch. When the user asks to merge, merge that branch into `main`
  (fetch `main` first; it is usually a fast-forward) and push `main`.
- More than one session may be working on `main` at a time: fetch it before starting, and expect to merge.
- **Merging changes the live watcher** at its next run: the cron job always runs the workflow on `main`. As of
  Dec 2026 `DRY_RUN` is off (run logs show `alert -> 200`), so non-trial cams email real subscribers.
- **Merging doesn't change the website.** It only changes when files are uploaded (below). The server's own
  `private/cams.json` is what `trigger.php` reads for camera hours, so a new zoo's hours only widen the cron
  window once that file is deployed.

## Deploying the website ("put it live")

The site is spotted.lentil.red on Hostinger shared hosting. Its root is the subdomain's folder,
`public_html/apps/spotted` under lentil.red. Never deploy to the whole lentil.red site.

1. Run `scripts/build-web.sh`, which writes `dist/spotted/`. It also runs `scripts/check-cams.py`.
2. Work out which files changed since the last deploy: `git diff --stat <last deployed commit> -- web cams.json`.
   `cams.json` is deployed as `private/cams.json`.
3. Before overwriting anything, check that the live copies still match the last deployed version. Read them with the
   Hostinger connector's `hosting_files_website-content` (account username: from `hosting_websites_list`
   with domain `spotted.lentil.red`). If they differ, stop and ask the user.
4. Upload **only the changed files**:
   - Call `hosting_files_generate-upload-url` (username plus domain `spotted.lentil.red`).
   - Upload each file from `dist/spotted/` with curl's TUS steps: a POST, then a PATCH to
     `{url}/{path}?override=true`. Paths are relative to the subdomain's root, for example `index.php` or
     `private/lib.php`. The file server (`srv644-files.hstgr.io`) is on this environment's network allowlist.
   - Keep the auth keys in a scratchpad script only. Never commit them.
   - Upload a new file first, then fetch it from the site to confirm where the paths land. Upload
     `private/lib.php` and `style.css` before `index.php`.
   - A file removed from the repo is not removed from the server: ask the user before deleting it.
5. **Never** use `hostinger up`, an archive import or any full replace. They would delete the server-only files:
   `private/config.php` (secrets), `uploads/` (every sighting image) and `private/mail.log`.
6. Bump `SPOTTED_VERSION` in `web/private/lib.php` whenever CSS or JS changes. It cache-busts `style.css`,
   `lightbox.js` and `browse.js`.
7. Verify: fetch https://spotted.lentil.red/ and check for a 200 and the new markup. Then load it in Playwright, check
   for script errors and screenshot it.

- The Hostinger connector can't run SQL. To look at data, get a sign-in link with
  `hosting_databases_phpmyadmin-link` (database list: `hosting_databases_list`) and give it to the user.
- The server runs PHP 8.3 with GD (checked Dec 13, 2026). The code still avoids PHP 8-only features (`match`,
  `str_contains`), so it also runs on older PHP locally.
- Alert emails are built in `private/mail.php`: plain text plus HTML, with the snapshot shrunk to 960px (about
  70–100 KB) and embedded in the email. To try an email change on the server, upload `private/mail.php` first (the
  old `lib.php` doesn't load it) and run a one-off script that sends to the user only and deletes itself afterward
  (`@unlink(__FILE__)`): the connector can't delete single files.

## What a session can and can't reach

- **GitHub:** sessions can't read or change the repo's Actions secrets or variables (`SPOTTED_SECRET`,
  `SPOTTED_ENDPOINT`, `DRY_RUN`) or its settings (such as the default branch). Ask the user to change them.
- The session's proxy adds its own GitHub credentials to requests to `api.github.com`. So running
  `private/trigger.php` locally dispatches a **real** workflow run, even with a fake token.
- Run logs are readable with `gh api repos/redlentil-productions/spotted/actions/jobs/<job id>/logs`. Artifact
  downloads are not (their storage host is blocked), so to look at what triggered an alert, fetch the image from
  `https://spotted.lentil.red/uploads/<path>` (the path is in the log's `alert -> 200 {...}` line).
- Snapshots can be fetched directly from the providers on the allowlist, for example Ozolio:
  `https://relay.ozolio.com/pub.api?cmd=poster&oid=<id>`.

## Secrets

- Never read, print or commit `private/config.php`, the shared alert secret or the GitHub token. When one needs
  setting, tell the user where to put it (hPanel File Manager or GitHub's Actions settings) and let them do it.
- The GitHub token in `config.php` is fine-grained and expires. When the watcher stops running, check the cron job's
  output first (Hostinger connector: `hosting_cron-jobs_list`, then `hosting_cron-jobs_output`).

## How the watcher is run

- Only the Hostinger cron job (every 5 minutes, `private/trigger.php`) starts it. The workflow deliberately has no
  GitHub `schedule:`, because GitHub's scheduler ran late or not at all. Don't add one back: runs would double up
  and a cam would reach its 2 runs in a row in 5 minutes instead of 10.
- `DRY_RUN` unset or `1`: nothing is sent to the site. Note that a dry run's "would alert" still starts that cam's
  45-minute cooldown.

## Tuning detection

- Tune from real images, not guesses. Draw a proposed `ignore` polygon over several alert images and look at it
  before committing. Most Beardsley cams move between a few camera positions during the day, so a mask in 0–1
  coordinates lands in slightly different places: check it on images from each position.
- Detection thresholds are fractions of the *watched* area, so a big `ignore` mask makes a cam more sensitive. When a
  mask covers more than about a quarter of the picture, raise `min_blob_frac` and `min_total_frac` to match
  (base value divided by the fraction still watched).
- `detection.ignore_color` (HSV range plus `min_frac`) skips movement that is mostly one color: the blue floating disc in
  the Beardsley and Stone Zoo otter ponds, which drifts everywhere, so masks can't follow it. An otter pushing the disc
  can be skipped with it; one swimming clear of it isn't.
- The watcher skips a pair of frames when the camera switched between color and night vision, and drops partly decoded
  video frames (the last good row smeared downward, seen on Houston's elephants).
- The site keeps the newest `keep_per_cam` images for each cam (default 40, since Dec 23; before that 300 over all
  cams, about one day). Busy cams keep two or three days, quiet ones a week or more.
- Things already tried and rejected, so don't re-propose them without new evidence:
  - A thin-shape filter for swaying ropes (spider monkey cam): ropes that move enough to trigger are as wide as
    real animals, which are often half-hidden.
  - A texture (gradient) based shadow filter: sunlit leaf litter changes texture in shade. The color-change
    filter (`shadow_filter`) is what works.
- Cams whose framing changes: Beardsley's outdoor red pandas (several pan and zoom positions since Dec 22), Georgia's
  sea otters (a tighter view on Dec 23), San Diego's koalas (switches between views, so it has no masks), and Edmonton.
- Decisions the user made: watch the otter pond except its middle, where the floating disc drifts; leave rope-sway
  alerts on the indoor spider monkey cam (they usually mean a monkey or keeper is nearby).
- Ask before changing detection settings or masks that weren't requested.

## Cams and sources

- `cams.json` calls zoos, aquariums and any other cam owner (such as a state wildlife agency) "sites": the
  `sites` list, each cam's `site`, `?site=` links and `site` subscription rules. They were `zoo` until Dec 2026.
  The PHP still reads an old `cams.json` (`zoos`, `zoo`) and old `?zoo=` and `?tab=zoos` links, but the old PHP
  can't read the new `cams.json`: deploy the PHP files before `private/cams.json`, or the site breaks and
  `trigger.php` stops starting the watcher. Since the Pennsylvania Game Commission was added (Dec 17), the tagline,
  About page and signup email say "zoo and wildlife camera feeds"; the alert email subject is unchanged.

- New cams start with `"trial": true`: watched, and detections stored on the site with no alerts (the watcher
  sends `trial=1`; `sighting.php` also checks its own `cams.json`). Visitors see them with a "Calibrating" badge
  (the word the site uses for trial; "trial" sounded like a paid tier) and can subscribe ahead of time. Preview
  mode (`?preview=1`) was removed when they became visible.
  Deploy `api/sighting.php` before a watcher that posts trial sightings, or an old copy would email about them.
  Before removing `trial`, review a few days of detections and draw `ignore` polygons (visitor areas,
  stream overlays, water, wind-blown trees) on daytime snapshots, with a 10% grid laid over them.
- A cam turned off because its feed is frozen or offline has `"enabled": false`, `"hidden": true` and a `note`. Hidden
  cams, and sites or animals with only hidden cams, aren't listed on the site. To bring one back, remove all three.
- `shadow_filter` is for outdoor cams. Leave it off for indoor cams and night-mode feeds, which have no color to
  compare.
- Sources live in `watcher/sources.py`:
  - **ozolio:** no new code needed. Ozolio's public directory, `ozolio.com/explore/<ID>`, lists many zoo cams;
    the poster API needs the ID with a `CID_` prefix (Beardsley's embeds use `EMB_…` IDs). A black ~33 KB image
    means the cam is offline. Posters are cached for up to 15 minutes, and some stop refreshing outside zoo
    hours (reported as `stale`, which never alerts). A cam whose poster only refreshes every few minutes is
    `stale` in most runs: add `"slow": true` to its `source` so the watcher also compares it with the previous
    run's image, as it does for Twitch. A cam that's `stale` in every run is frozen or offline. The directory also lists Beardsley's cams under other IDs,
    so compare snapshots before adding one that looks new.
  - **hls:** public `.m3u8` streams. One segment is downloaded per frame (Chattanooga: about 7.8 MB).
  - **twitch:** the channel's public preview image, which changes about every 5 minutes. The watcher compares it
    with the previous run's image. Edmonton's stream switches between two cameras, which limits detection.
  - **ipcamlive:** the player's snapshot (`snapshot.php?alias=`). `prepare()` reads the cam's stream state and
    skips it if the owner has turned on the domain lock or it isn't streaming. Snapshots redirect to an
    `sNN.ipcamlive.com` server, so testing locally needs that host allowed too.
  - **camzone:** `https://<channel>.preview.api.camzonecdn.com/previewimage` (San Diego Zoo, Safari Park,
    SeaWorld). One host per channel. San Diego replays the day's footage after dark, so its hours end at 16:30.
  - **hdontap:** `https://portal.hdontap.com/snapshot/<snapshot>` (Pennsylvania Game Commission). The name is in
    the stream page's player settings (`previewImg`, or `previews` on multi-camera pages); `robots.txt` allows only
    `/snapshot/`. 500×281 or 640×360, `slow`. The images carry a LIVE badge and a timestamp, masked with `ignore`.
    The cams run all night in night vision, so the site's hours are daylight only. Nest cams use a 3-hour
    `cooldown_min`, since an eagle is often on the nest.
  - To check an Ozolio embed (`EMB_…`) for a domain lock, call
    `relay.ozolio.com/ses.api?cmd=init&oid=<id>&ver=5&channel=0&control=1&document=https%3A%2F%2Fspotted.lentil.red%2F`:
    it answers with the session and the cam's directory page (`home`). `EMB_` and `CID_` IDs are separate: the same
    suffix can be two different cams.
- `docs/cam-survey.md` records the Dec 2026 search of North American zoo cams: what was added and why the rest
  wasn't. `docs/cam-survey-international.md` does the same for the UK, Ireland, Australia, New Zealand and other
  English-speaking countries. Update them when cams are added or ruled out.
- Streamdays (`live.streamdays.com`), which most UK zoos use, answers every embed with a Cloudflare bot challenge:
  don't use it unless that changes.
- Don't use cams whose owner restricts where they play. Buttonwood Park Zoo's IPCamLive feeds are locked to the
  zoo's own domain; the plan is to ask zoos like that to take part once Spotted is further along. YouTube isn't
  supported: its watch pages block automated requests, and the one YouTube feed tried had been removed.
- A new provider or zoo site usually needs its host added to this environment's network allowlist first.
  GitHub Actions has no such limit.

## Testing locally

- PHP: copy `web/` outside the repository, add `private/config.php` with `'db_dsn' => 'sqlite:/path/x.sqlite'`
  and `'mail_mode' => 'log'` (emails go to `private/mail.log`), copy `cams.json` into `private/`, and run
  `php -S`.
- Sightings: `POST api/sighting.php`, signed with HMAC-SHA256 of `"{ts}.{cam}.{sha256(image)}"` (see `sign()`
  in `watcher/watch.py`). The image must be a real JPEG.
- Watcher: `python3 watcher/watch.py --state /tmp/s.json --out /tmp/out --frames 2 --interval 5 --cam <slug>`,
  with `--force` outside camera hours. Without `SPOTTED_ENDPOINT` set, it's a dry run.

## Status (Dec 2026)

- Done: several zoos (sites, animals and subscription rules in `cams.json` and the database), source adapters,
  the zoo and animal filter with a name search (tabs on the home page), and filter-based signup.
- The old subscriptions table is kept as `subscriptions_v1`; it can be dropped.
- Trial cams: everything outside Beardsley, about 85 cams at 26 zoos (see `docs/cam-survey.md`). None has
  ignore areas yet except Chattanooga, Edmonton and The Living Desert's wild dogs. Camera hours other than
  Stone Zoo's are estimates to check against each zoo's site. Houston's stream URLs are untested (port 5443
  isn't reachable from the dev environment): check the first runs' logs.
- International: one cam so far, Marwell Zoo's flamingos (HLS on port 8443: GitHub Actions reaches it, the dev
  environment's proxy can't, as it only allows port 443). The birds are distant, so it uses the smaller blob
  thresholds (0.0012) since Dec 13; check its trial detections before drawing `ignore` areas. Its Europe/London hours (10:00–16:00) start the cron window at 05:00 Eastern; zoos in Australia
  or New Zealand would run it through the US night. Everything else outside North America was YouTube, Streamdays
  (bot challenge) or sign-in only (see `docs/cam-survey-international.md`).
- State wildlife agencies: the Pennsylvania Game Commission (Dec 17). Farm Country's eagle nest is watched on trial,
  daylight only, with a 3-hour cooldown; Hanover's eagles and Middle Creek's snow geese are link-only cards. After about a
  week of trial detections, the user decides whether nest motion alerts are useful (see `docs/cam-survey.md`).
- Next (step 4), before many cams leave trial: a per-subscriber email limit or digest, ntfy topics per zoo and
  animal, and alert subjects that name the zoo.
