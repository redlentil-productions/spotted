# Spotted: notes for Claude

See README.md for how the project works. This file covers how changes are merged and deployed.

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
