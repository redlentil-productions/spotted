# Spotted: notes for Claude sessions

Alerts when animals on public zoo cams are active. The README covers setup and the overall design; this file covers
what isn't obvious from the code. This repository is public: keep account names, credentials and similar
details out of it.

## What's live, and what merging does

- **The watcher runs from `main`.** A Hostinger cron job runs `web/private/trigger.php` every 5 minutes, which
  starts `.github/workflows/watch.yml` on `main`. Merging to `main` changes the live watcher at the next run.
- **Alerts are real.** The `DRY_RUN` repository variable is off, so non-trial cams email real subscribers.
- **The website is not deployed by merging.** It changes only when someone uploads the build (see Deploying).
  The server keeps its own copy of `cams.json` in `private/`, which `trigger.php` reads for camera hours, so a
  zoo with new hours only extends the cron window once the site is redeployed.

## Deploying the website (spotted.lentil.red)

1. `scripts/build-web.sh` builds `dist/spotted/`. It runs `scripts/check-cams.py` first.
2. Upload **each file separately** with the Hostinger connector: `hosting_files_generate-upload-url` for the
   `spotted.lentil.red` website (find its account with `hosting_websites_list`), then a TUS `POST` + `PATCH` per
   file with `?override=true`. Paths are relative to the subdomain's own folder (`public_html/apps/spotted`).
3. **Never** use an archive deploy (`hosting_websites_deploy-static-site-archive`) or `hostinger up`: they
   replace the folder's contents and would delete `private/config.php` (database credentials, not in git) and
   `uploads/` (sighting images).
4. Don't touch the rest of lentil.red. Its main site is a separate website at `public_html`.
5. Check afterwards: the home page renders, and `private/config.php` returns 403.

The Hostinger connector cannot run SQL. To look at data, get a phpMyAdmin sign-in link with
`hosting_databases_phpmyadmin-link` and give it to the user.

PHP compatibility: the code avoids PHP 8-only features (`match`, `str_contains`), because the server's PHP
version has not been checked.

## Cams

- `cams.json` is shared by the watcher and the site. Run `python3 scripts/check-cams.py` after editing it.
- New cams start with `"trial": true`: watched and detections saved (as workflow artifacts), but no alerts and
  hidden on the site. Before removing `trial`, review a few days of detection images and draw `ignore`
  polygons (0-1 coordinates) over visitor areas, overlays, water and wind-blown trees. Drawing them from a
  daytime snapshot with a 10% grid laid over it works well.
- Outdoor cams use `"detection": { "shadow_filter": true }`. Leave it off for indoor cams and infrared or
  night-mode feeds, which have no color to compare.

### Sources (`watcher/sources.py`)

- **ozolio**: easiest, no new code needed. Ozolio's public directory at `ozolio.com/explore/<ID>` lists cams;
  the poster API needs the ID with a `CID_` prefix (Beardsley's own embeds use `EMB_…` IDs). A black ~33 KB image
  means the cam is offline. Posters are cached for up to 15 minutes, and some cams stop refreshing outside zoo
  hours (the watcher reports these as `stale`, which never alerts). The directory also lists Beardsley's cams
  under other IDs, so compare snapshots before adding anything that looks new.
- **hls**: public `.m3u8` streams. Downloads one segment per frame (Chattanooga: about 7.8 MB).
- **twitch**: the channel's public preview image, which changes about every 5 minutes (a "slow" source). The
  Edmonton stream switches between two cameras, which limits what it can detect.
- **Not used:** cams whose owner restricts where they can play. For example, Buttonwood Park Zoo's IPCamLive
  feeds are locked to the zoo's own domain; we plan to ask zoos like that for permission later rather than
  work around the lock. YouTube is unsupported: the watch page blocks automated requests, and the one feed
  tried had been removed.

## Testing locally

- PHP: copy `web/` somewhere outside the repository, add `private/config.php` with
  `'db_dsn' => 'sqlite:/path/test.sqlite'` and `'mail_mode' => 'log'` (emails go to `private/mail.log`), copy
  `cams.json` into `private/`, and run `php -S`. To test the multi-zoo layout, remove the `trial` flags in that
  copy of `cams.json`.
- Sightings: `POST api/sighting.php` signed with HMAC-SHA256 of `"{ts}.{cam}.{sha256(image)}"` (see
  `sign()` in `watcher/watch.py`). The image must be a real JPEG.
- Watcher: `python3 watcher/watch.py --state /tmp/s.json --out /tmp/out --frames 2 --interval 5 --cam <slug>`.
  Add `--force` outside camera hours. Without `SPOTTED_ENDPOINT` it's a dry run.

## Cloud sandbox network

Claude's cloud sandbox only reaches allowlisted hosts (GitHub Actions has no such limit). Hosts added so far
include the zoo sites, the Ozolio relay, the Chattanooga stream server, Twitch's preview image server and
Hostinger's file server. A new cam provider or zoo site usually needs its host added first.

## Status and next steps

- Done: multiple zoos (zoos, animals, subscription rules), source adapters, the filter panel and
  filter-based signup.
- Database: subscriptions were moved into `subscription_rules`; the old table is kept as `subscriptions_v1`
  and can be dropped.
- Trial cams: Chattanooga (red pandas), Edmonton (red pandas), Stone Zoo (river otters), Franklin Park
  (gorillas), The Living Desert (African wild dogs), Pittsburgh (cheetahs), Oakland (giraffes). The otter and
  gorilla cams still need ignore areas, and the camera hours of all but Stone Zoo are estimates to check
  against each zoo's site.
- Step 4, before many cams leave trial: a per-subscriber email limit (or digest), ntfy topics per zoo and
  animal, and alert subjects that name the zoo.
