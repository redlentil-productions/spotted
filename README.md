# Spotted

Alerts when the animals on zoo and wildlife camera feeds, starting with [Connecticut's Beardsley Zoo cams](https://beardsleyzoo.org/plan-your-visit/zoo-cams/), are active. An unofficial fan project, not affiliated with the zoo.

## How it works

```
GitHub Actions, started every 5 min by a Hostinger cron job (while any site is within its camera hours)
  watcher/watch.py
    fetch 3 snapshots per cam, ~1 min apart (watcher/sources.py: one adapter per camera provider)
    look for movement between them (masked, brightness-compensated frame diff)
    movement on 2 runs in a row -> signed POST with the annotated snapshot
            |
            v
spotted.lentil.red (Hostinger, PHP + MySQL)
  api/sighting.php  verifies the signature, saves the image, emails confirmed
                    subscribers of that cam, optionally pushes to ntfy
  index.php         cams, latest sightings, email signup (double opt-in)
```

- `cams.json` lists the sites (zoos, aquariums and so on, each with its `website`, time zone and camera hours), the animals, and the cams, plus detection settings. Each cam names its `site`, the `animals` it shows, and its `source`: the camera provider and its ID for the cam, such as `{ "type": "ozolio", "id": "EMB_..." }`. It's shared by the watcher and the website. `scripts/check-cams.py` checks it for mistakes; `build-web.sh` runs it.
- Each cam can have its own `"detection"` overrides and `"ignore"` polygons (0-1 coordinates) for areas to skip, such as trees, water or a timestamp.
- The watcher's state (streaks, cooldowns, the last image from slow sources) is kept between runs in the Actions cache.
- Source types so far: `ozolio` (`id`), `hls` (`url` of a public `.m3u8` stream: one segment is downloaded per frame), `twitch` (`channel`: the public preview image, which changes about every 5 minutes, so each run also compares against the previous run's image), `ipcamlive` (`alias`: the player's snapshot; a cam whose owner turns on IPCamLive's domain lock is skipped) `camzone` (`channel`: the player's preview image, used by San Diego Zoo Wildlife Alliance and SeaWorld) and `hdontap` (`snapshot`: HDOnTap's public snapshot of a stream, refreshed every few minutes, so it's compared with the previous run's image like Twitch; used by the Pennsylvania Game Commission).
- [docs/cam-survey.md](docs/cam-survey.md) lists the North American zoo and wildlife agency cams that were found, which ones were added and why the rest were left out.
- A cam with `"trial": true` is watched and its detections are sent to the site, but nobody is emailed or pushed about them. The site shows it with a "Calibrating" badge, and its sightings appear like any other cam's. Use it while tuning a new cam's `ignore` areas. Visitors can subscribe to it; their alerts start when `trial` is removed.
- A cam with `"alerts": false` is a link to a feed Spotted can't watch: YouTube, Zoolife (sign-in), EarthCam, a player locked to the zoo's site, or a fish tank that never stops moving. It has a `page` and a `via` (`youtube`, `zoolife`, `earthcam`, `zoo-site`, `busy` or `hdontap`) and can have a `why` to replace the via's short reason instead of a `source`, and `"enabled": false`, so the watcher and the cron trigger skip it. The home page shows it with a "No alerts" tag; visitors can tick "Hide cams without alerts" (`?hide=1`), and alerts never include it. A site with only these needs no time zone or hours. A YouTube one can also have `"youtube"` (a video id) or `"youtube_channel"` (a channel id, for a channel with one live stream): its card then has a "Play here" button that swaps in YouTube's player from youtube-nocookie.com. Nothing loads from YouTube until it's pressed, which is what the About page's privacy note promises. Live stream ids change when a zoo restarts a stream; `https://www.youtube.com/oembed?format=json&url=https://www.youtube.com/watch?v=<id>` shows whether one still exists and allows embedding. They start with `"trial": true` like any new cam; for these it changes nothing on the site, since they never alert.
- To support another camera provider, add a `Source` subclass to `watcher/sources.py`. Only use public, unrestricted still images: leave out cams whose owner has limited where they can be shown, such as with a domain lock.

## Watcher

Run locally:

```bash
pip install -r watcher/requirements.txt
python watcher/watch.py --force          # --force runs outside camera hours
```

Without `SPOTTED_ENDPOINT` and `SPOTTED_SECRET` it's a dry run: detections are printed and saved to `out/`.

In GitHub, set:

- Secret `SPOTTED_ENDPOINT`: `https://spotted.lentil.red/api/sighting.php`
- Secret `SPOTTED_SECRET`: the same value as `secret` in the site's `config.php`
- Variable `DRY_RUN`: leave unset (dry run) while tuning; set to `0` to send alerts

Dry runs upload the detection images as workflow artifacts, kept for 7 days, so you can check what triggered.
The workflow has no GitHub schedule: the Hostinger cron job starts it (see below), or run it by hand from the Actions tab.

## Website

```bash
scripts/build-web.sh     # -> dist/spotted/
```

Upload the contents of `dist/spotted/` to the subdomain's folder only (`public_html/apps/spotted`). Don't deploy to the whole lentil.red site. Then, on the server:

1. Create a MySQL database and user in hPanel.
2. Copy `private/config.sample.php` to `private/config.php` and fill it in. Tables are created on first use.
3. Make sure the `mail_from` mailbox exists on lentil.red.

`private/` is blocked from the web by `.htaccess`, and `uploads/` can't run scripts.

Visitors filter the cams by site and animal and can search them by name (`?site=beardsley&animal=red-panda&q=otter`, so a filtered view can be shared; older `?zoo=` links still work), and signing up subscribes them to that filter. It includes new cams that match it as they're added. The home page puts the cams, sites and animals in tabs, with the picks shown as pills above them. `browse.js` filters the cams in the browser and refreshes the signup form and recent sightings from the server; without JavaScript the tabs and pills are plain links and the forms reload the page.

Alert subscriptions are stored as rules in `subscription_rules`: each row is a site, an animal, a search (text matched against the cam's, site's and animals' names) or a single cam.
Rules of the same kind are alternatives, and different kinds must all match: `animal: red-panda` means every
red panda cam at any site, and adding `site: beardsley` limits that to Beardsley. Databases from before this change
(or from before `zoo` rules were renamed `site`) are upgraded automatically on the first request. The old `subscriptions` table is kept as `subscriptions_v1`
and can be dropped once you're happy with the upgrade.

### Hostinger cron trigger

GitHub's scheduler ran late or not at all, so instead a Hostinger cron job (every 5 minutes) runs
`private/trigger.php`, which starts the workflow through GitHub's API during camera hours.
It needs `github_token` in `private/config.php`: a fine-grained token limited to this
repository with **Actions: Read and write**.

## License

Copyright (C) 2026 Red Lentil Productions.

Spotted is free software: you can redistribute it and/or modify it under the terms of the
[GNU Affero General Public License](LICENSE) as published by the Free Software Foundation, version 3
(AGPL-3.0). If you run a modified version as a website, you must offer its users the source code of
your version under the same license. The website links to this repository from every page for that reason
(`SPOTTED_SOURCE_URL` in `web/private/lib.php`): point it at your own copy if you run one.

The license covers Spotted's code. Camera images belong to the zoos that publish them.
