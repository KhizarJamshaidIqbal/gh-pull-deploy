# Changelog

All notable changes to **GH Pull Deploy** are documented here.

The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and the project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

---

## [0.8.0] — 2026-12-23

### Added

- **Deploy messages of CSM Central** (`GHPullDeploy_Central`, `includes/class-central.php`). A signed message can name the exact commit to deploy. It comes to the same webhook address with the same signature, as one member `ghpd` in the body. **Off** until `wp-config.php` has a usable `CSM_CENTRAL_PUBLIC_KEY`. That key only switches the messages on: version 1 of the message is signed with the webhook secret of the source, not with the key.
- **An old message is refused.** Each message has a number that must be higher than the last one of that source. The number is claimed in one SQL statement and lives in its own option row (`ghpd_seq_<source>`), so saving the settings does not reset it. A number more than one year ahead of the clock is refused, because it would block every later message. Messages that are expired, for another store, repository or branch, or not well formed are refused too, and none of them ever falls back to "deploy the newest commit".
- **A named commit is deployed exactly or not at all.** The deploy stops before the first live file changes when GitHub does not confirm the commit, when the commit is not on the branch of the source, when the zip is another commit, or when the version of a plugin or theme would go down. "Deploy", "Redeploy" and a GitHub push have no such version check.
- A named deploy that was stopped by the system is tried once more with the same commit.
- **"Make a new secret"** per source. The old secret stops working at once. The message counter of the source starts again, and a deploy of CSM Central that still waits is dropped.

### Changed

- **The webhook secret is no longer on the admin page.** It is shown once, right after a source was added or a new secret was made.
- **A message that arrives during a running deploy is kept.** Until now it was answered 202 and dropped, so a push during a deploy could stay undeployed until the next push. Now it is deployed about one minute later. This is also so for a plain GitHub push.
- After a deploy the list of WordPress events is read again, so that a job queued meanwhile is not wiped out by the old copy in memory.

### Compatibility

- Without `CSM_CENTRAL_PUBLIC_KEY` a GitHub push is checked, answered, queued and deployed as in 0.7.0, except for the kept push above. Nothing to set up, no migration.
- Before going back to 0.7.0 or older, remove the store from the rollouts of CSM Central. Those versions ignore its messages.

---

## [0.7.0] — 2026-12-23

### Changed

- **A deploy no longer deletes the live folder first.** Until now it deleted the live folder and then copied the new one, so the site ran without that plugin or theme for as long as the copy took, and a copy that failed half way left it broken. Now the new version is copied to a staging folder beside the live one, checked, and put in place with two renames (`GHPullDeploy_Swap`, `includes/class-swap.php`).
- Checks before the swap: not empty; the same files with the same sizes as in the repository; for plugins, the main file is there (for an active plugin, the very file WordPress has as active); for themes, `style.css` is there; every PHP file that is new or differs from the live one is valid PHP (`token_get_all`), except in folders named `vendor`, `node_modules`, `test` or `tests`. If one fails, the deploy fails and the live version stays.
- All mappings of a deploy go live together: every copy is made and checked first, then the folders are swapped directly after each other. When one swap fails, the others get their former version back. A mapping inside the folder of another one is put into that folder's copy and goes live with the same rename. Exception: a folder replaced the old way ("Delete first") cannot be put back. A required source that is missing in the repository now stops the deploy before any folder changes.
- The release before is kept in `.ghpd/<folder>/kept-…` beside the live folder until the next deploy has succeeded. **Disk space:** a deploy needs room for the download, the staged copy and that kept release. The folder is closed for the web (`.htaccess`), and WordPress does not list it.

### Added

- **Repair after a stopped run.** When PHP was stopped between the two renames, the former version is put back by the shutdown handler, else by the next page request, else by the next deploy (`GHPullDeploy_Watch`, `includes/class-watch.php`). A run that was stopped between two folders never leaves a mix: when every folder has its new version they all stay new, else all go back. The deploy log gets a row for it, and a webhook deploy is tried once more. Leftovers of stopped runs are removed; only names this plugin made itself, inside its own folder, are ever deleted.
- **One deploy at a time per folder**, with a lock file that the system frees when the process ends. The second deploy stops before it downloads anything. A webhook deploy that meets a running one is queued again one minute later. `deploy()` returns `busy` for this.
- **"Delete first"** per source (`allow_delete_first`, off by default). When a host cannot rename the folder, the deploy log says so and why. The old way (delete, then copy) is used only if this box is ticked; else the deploy fails and the live version stays.
- Tests (`phpunit.xml.dist`, `tests/`): plain PHPUnit with real folders and stand-ins for the WordPress functions, without WordPress and without network. Leave `tests/` and `phpunit.xml.dist` out of the zip.

### Compatibility

- Nothing to set up and no migration. Sources, tokens, webhook URLs and secrets, mappings and log rows of 0.6.0 work as before, and so does the first deploy of a new folder.
- A new version that would break an active plugin (main file missing or renamed, or a PHP file that does not parse) is now refused. Before, it went live. The files are parsed with the PHP version of the site, so code for a newer PHP is refused too.

---

## [0.6.0] — 2026-05-30

### Added

- **"Browse commits" picker.** Each ready source now has a collapsible *Browse commits* panel that lists the most recent commits on its branch — fetched live from GitHub, including commits that were never auto-deployed — each with a one-click **Deploy** button. This complements 0.5.0's per-log-row rollback by letting you reach any commit, not just previously-deployed ones.

### How it works / safety

- A new read-only, nonce-protected admin-ajax endpoint `ghpd_list_commits` (handler `GHPullDeploy_Admin::handle_list_commits()`) returns the commit list; `GHPullDeploy_Deployer::list_commits()` performs the `GET /repos/{owner}/{repo}/commits?sha={branch}` lookup. Best-effort — returns an empty list (and a friendly notice) on any failure.
- The list **lazy-loads** only when the panel is opened (no extra GitHub calls on normal page loads).
- Deploying from the picker reuses the **same** `ghpd_redeploy` action from 0.5.0: a shared hidden form (outside the settings form, so no nested-form issue) is filled via JavaScript and submitted, with the same confirmation dialog and server-side `^[0-9a-f]{7,40}$` SHA validation. Commit rows are built with `textContent` (no HTML injection from commit messages).
- **No writes to GitHub. Webhook auto-deploy path untouched.**

---

## [0.5.0] — 2026-05-30

### Added

- **Redeploy / rollback to any past commit.** Every row in the "Recent deploys" log now has a **Redeploy** button that deploys that exact commit's code to the live site again. This is a one-click rollback to a previous version (or roll-forward to a newer one) — the time-machine behaviour familiar from tools like Lovable.

### How it works / safety

- `GHPullDeploy_Deployer::deploy()` gained an optional `$ref` parameter (a commit SHA). When empty (the default, and what every existing caller passes) behaviour is **identical to before** — the branch HEAD is deployed. When a SHA is supplied, that commit's zipball + commit metadata are used instead. SHA is validated as `^[0-9a-f]{7,40}$`.
- A new, separate admin action `ghpd_redeploy` (handler `GHPullDeploy_Admin::handle_redeploy()`) drives the button — the existing `ghpd_deploy` "deploy latest" path is untouched.
- **Non-destructive to GitHub:** redeploy only pulls the chosen commit into `wp-content`. The repository and its branch are never modified; the action is fully reversible by deploying the branch HEAD again.
- A JavaScript confirmation dialog guards every redeploy. Only rows carrying a valid commit SHA (0.4.0+ deploys) show the button.
- The webhook auto-deploy path is **not touched** by this release.

---

## [0.4.0] — 2026-05-30

### Added

- **Real commit identity on every deploy.** The "Recent deploys" table now shows the commit each deploy shipped: the short SHA (linked to the commit page on GitHub), the commit message, and the author. Previously the Commit column read `unknown` and the commit message was never captured at all.
- Commit metadata is read from the GitHub commits API (`GET /repos/{owner}/{repo}/commits/{branch}`) using the same encrypted token as the deploy. It works for **both** manual (button) and automatic (webhook) deploys, across all sources and branches.

### Why "unknown" happened before

The previous code tried to recover the commit SHA by parsing the `Content-Disposition` filename of the streamed zipball download. With `stream => true` plus the `api.github.com → codeload.github.com` redirect, that header is not reliably exposed on every host, so the SHA fell back to `unknown` — and the zipball filename never contains the commit *message*, so the message could not be shown by that approach at all.

### Changed

- `GHPullDeploy_Deployer::deploy()` now returns `commit_message`, `commit_author`, `commit_date`, and `repo` alongside `commit_sha`. The new `fetch_commit_meta()` helper performs the API lookup.
- The manual (`GHPullDeploy_Admin::handle_deploy()`) and webhook (`GHPullDeploy_Webhook::run_async_deploy()`) log writers persist the new fields; `render_log()` renders the linked SHA + message + author. Old log rows without these fields degrade gracefully.

### Safety

- Commit-metadata fetch is **best-effort and never throws**: on request error, non-2xx, rate-limit, or unexpected payload it logs a note and the deploy proceeds and is recorded exactly as before, with the commit shown as `unknown`. The download/extract/sync path is untouched — no behavior change to what gets deployed, to the webhook receiver, to token encryption, or to migration.

---

## [0.3.1] — 2026-05-26

### Fixed

- **The manual "Deploy" button did nothing and redirected to the WordPress "All Settings" (`options.php`) page.** The per-source Deploy and Delete `<form>` elements were nested inside the settings `<form action="options.php">`. HTML forbids nested forms, so the browser re-parented the Deploy button into the settings form; clicking it submitted to `options.php` with `action=ghpd_deploy`, which WordPress's options handler does not recognize — it rendered the raw "All Settings" page and the deploy never ran. The Deploy/Delete forms now live **outside** the settings form, and the buttons reference them via the HTML5 `form=""` attribute, so they post correctly to `admin-post.php` (`ghpd_deploy` / `ghpd_delete_source`).
- `readme.txt` `Stable tag` was stale at `0.2.1`; bumped to match the plugin version.

### Added

- Deploy result feedback. Manual deploy success/failure and source add/delete now surface as dismissible admin notices on the GH Pull Deploy page, so real failures (malformed token, private-repo `404`/`401`, missing mapping, etc.) are visible instead of silent.

### Changed

- The deploy-spinner JavaScript now locates the Deploy button via its `form` attribute, since the button is no longer a child of the form element.

Patch release — bug fix plus user feedback. No behavior change to the webhook receiver, token encryption, or migration logic.

---

## [0.3.0] — 2026-05-15

### Changed

- Admin UI redesigned into a modern GitHub/Vercel-inspired **multi-source dashboard**: collapsible per-source cards, status badges (Ready / Incomplete / No token), inline path-mappings table, per-source webhook setup with copy-to-clipboard buttons, and a sticky save bar.

### Added

- **Multi-source support.** Connect multiple GitHub repositories, each with its own branch, token, mappings, and webhook secret; deploy per source. Existing v1 single-source settings auto-migrate to the v2 multi-source structure on load.

> Backfilled entry — this release originally shipped without a changelog record.

---

## [0.2.1]

### Changed

- Recent deploys list is now collapsible and auto-opens when the most-recent deploy failed, so failures stay visible. Summary line shows count + latest status colorized (green = OK, red = FAIL). No behavior change to deploys, webhook, encryption, or migration.

## [0.2.0]

### Changed

- Renamed from `niagara-deployer` to `gh-pull-deploy` for generic reuse.
- Configuration moved from hardcoded constants to `wp_options`; the settings UI gained a Mappings table for arbitrary `repo_path → wp_path` pairs.
- Webhook URL is now `?ghpd=webhook` (the legacy `?nd_webhook=1` URL is still accepted for migrated sites).
- Class names `Niagara_Deployer*` → `GHPullDeploy_*`; constants `NIAGARA_DEPLOYER_*` → `GHPD_*`.

### Added

- Migration class auto-copies token, webhook secret, and deploy log from the `niagara_deployer_*` option keys on first activation, and seeds a default mapping so existing auto-sync continues uninterrupted.

## [0.1.x] — predecessor: niagara-deployer

- Series of patches culminating in webhook auto-deploy + AJAX token save. Superseded by 0.2.0.
