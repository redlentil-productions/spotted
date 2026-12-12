# Spotted: notes for Claude

See README.md for how the project works. This file covers how changes are merged and deployed.

## Writing

- Use American English spelling in everything: site text, emails, docs, comments and commit messages
  (favorite, color, behavior, organize, license, gray). The `LICENSE` file is the GNU text and stays verbatim.

## Merging

- Work on the session's `claude/...` branch. When the user asks to merge, merge that branch into `main`
  (fetch `main` first; it is usually a fast-forward) and push `main`.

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
6. Bump `SPOTTED_VERSION` in `web/private/lib.php` whenever CSS or JS changes. It cache-busts `style.css`
   and `lightbox.js`.
7. Verify: fetch https://spotted.lentil.red/ and check for a 200 and the new markup. Then load it in Playwright, check
   for script errors and screenshot it.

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
- Things already tried and rejected, so don't re-propose them without new evidence:
  - A thin-shape filter for swaying ropes (spider monkey cam): ropes that move enough to trigger are as wide as
    real animals, which are often half-hidden.
  - A texture (gradient) based shadow filter: sunlit leaf litter changes texture in shade. The color-change
    filter (`shadow_filter`) is what works.
- Decisions the user made: watch the otter pond except its middle, where the floating disc drifts; leave rope-sway
  alerts on the indoor spider monkey cam (they usually mean a monkey or keeper is nearby).
- Ask before changing detection settings or masks that weren't requested.
