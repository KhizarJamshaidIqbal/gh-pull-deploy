# Changelog

All notable changes to **GH Pull Deploy** are documented here.

The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and the project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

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
