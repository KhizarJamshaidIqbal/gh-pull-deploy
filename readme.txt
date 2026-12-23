=== GH Pull Deploy ===
Tags: deploy, github, webhook, sync, gitops
Requires at least: 6.5
Tested up to: 6.9
Requires PHP: 8.1
Stable tag: 0.8.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Pulls a GitHub repository on push (via webhook) or on demand and syncs configurable folder mappings into wp-content.

== Description ==

Generic GitOps-style deploy plugin for WordPress. Configure a source GitHub repository, a Personal Access Token with read access, and one or more `repo_path -> wp_path` mappings. Pushes to the watched branch fire a webhook -> plugin verifies HMAC signature -> pulls the zipball -> extracts it, copies each mapping next to the live folder, checks the copy and swaps the two folders.

Security model:

* Token is encrypted at rest with AES-256-CBC keyed via `wp_salt('auth')`.
* Webhook payloads must carry a valid `X-Hub-Signature-256` header. Invalid or missing signatures are rejected (HTTP 403).
* Path-traversal (`..`) in any mapping is rejected.
* Every destination is checked with `realpath()` against `WP_CONTENT_DIR` -- writes outside `wp-content/` cannot happen.
* Only one deploy at a time works on a folder (a lock file that the system frees when PHP ends). Webhook jobs also hold a 5-minute lock per source.
* A live folder is replaced by renaming, after the new copy was checked. A failed deploy leaves the former version live.

See `AI_GUIDE.md` inside the plugin folder for a comprehensive setup walkthrough including an AI prompt template.

== Installation ==

1. Upload `gh-pull-deploy.zip` via Plugins -> Add New -> Upload Plugin
2. Activate
3. Tools -> GH Pull Deploy
4. Enter GitHub repo, branch, click "Set GitHub token" -> paste a fine-grained PAT
5. Add at least one mapping (e.g. `child-theme/my-theme` -> `themes/my-theme`)
6. Save settings -> click "Deploy now" to seed
7. Configure GitHub webhook with the displayed Payload URL and the Secret. The secret is shown once after you add a source; "Make a new secret" replaces it

== Frequently Asked Questions ==

= Why not GitHub Actions? =

For sites where SSH key auth is blocked at the host level, this plugin avoids needing any inbound SSH credentials. The plugin pulls FROM GitHub instead of GitHub pushing TO the server.

= How is the GitHub token stored? =

Encrypted in `wp_options` via AES-256-CBC keyed by `wp_salt('auth')`. The salt itself lives in `wp-config.php` so a DB-only attacker cannot decrypt without separately compromising the filesystem.

== Changelog ==

= 0.8.0 =
* Added: CSM Central can send a signed message that names the exact commit. Off until `CSM_CENTRAL_PUBLIC_KEY` is set in wp-config.php. An old or repeated message is refused, and a named commit must be on the branch of the source and never installs a lower version.
* Changed: the webhook secret is no longer shown on the admin page. It is shown once, after you add a source or click "Make a new secret". A secret that is in use keeps working.
* Changed: a push that arrives during a running deploy is kept and deployed about one minute later. Before, it was dropped.
* Nothing to set up. Existing sources, tokens, webhooks and mappings work as before.

= 0.7.0 =
* Changed: a deploy no longer deletes the live folder and then copies the new one. It copies the new version next to the live folder, checks it, and swaps the two folders by renaming. Before, a site ran without the plugin for as long as the copy took, and a copy that failed left it broken.
* Checks before the swap: the folder is not empty, every file arrived with the right size, the main plugin file is there, and every new or changed PHP file is valid PHP (not checked in vendor, node_modules and test folders). When a check fails, the live version stays.
* When something fails after the swap started, the former version is put back, for all mappings of that deploy. This also works when PHP was stopped in the middle: the next page request or the next deploy repairs it, writes a row in the deploy log, and a webhook deploy is tried once more.
* With several mappings, all copies are made and checked first; then the folders are swapped directly after each other.
* The release before is kept in `.ghpd/` beside the live folder until the next deploy has succeeded. Allow disk space for it.
* Two deploys at the same time no longer mix their files. The second one stops, and a webhook deploy tries again one minute later.
* New box "Delete first" per source, off by default: only for hosts that cannot rename folders, it allows the old way. The deploy log says when this is the case.
* Nothing to set up. Existing sources, tokens, webhooks and mappings work as before.

= 0.6.0 =
* Added: "Browse commits" panel on each ready source. It lists the most recent commits on the source's branch (fetched live from GitHub, including commits that were never auto-deployed) and lets you deploy any of them to the live site with one click.
* The list loads on demand (only when you open the panel) and the deploy reuses the same safe, confirmed, non-destructive redeploy path added in 0.5.0. GitHub is never modified.
* Read-only fetch via a nonce-protected admin-ajax endpoint; the webhook auto-deploy path remains untouched.

= 0.5.0 =
* Added: "Redeploy" button on every row of the "Recent deploys" log. Click it to deploy that exact commit's code to the live site again -- a one-click rollback to a previous version, or roll-forward to a newer one.
* Rollback is non-destructive: it only pulls the chosen commit into wp-content. The GitHub repository and its branch are never changed, and you can deploy the latest again at any time. A confirmation dialog guards each redeploy.
* Only rows with a known commit SHA (0.4.0+ deploys) show the button. The normal "Deploy latest" button and the webhook auto-deploy are unchanged.

= 0.4.0 =
* Added: deploys now record and display the real commit they shipped -- short SHA (clickable through to the commit on GitHub), the commit message, and the author -- in the "Recent deploys" table. Previously the Commit column showed "unknown" and the commit message was never captured.
* The commit metadata is fetched from the GitHub commits API (`GET /repos/{owner}/{repo}/commits/{branch}`) using the same encrypted token as the deploy. It is best-effort: if the API is unreachable or rate-limited the deploy still completes exactly as before and the commit simply shows as unknown. No deploy ever fails because commit labelling failed.
* Works for both manual (button) and automatic (webhook) deploys, across all sources and branches.
* The actual download/extract/sync path is unchanged -- this release only adds labelling on top of it.

= 0.3.1 =
* Fixed: the manual "Deploy" button did nothing and redirected to the WordPress "All Settings" (options.php) page. The per-source Deploy/Delete forms were nested inside the settings form, so the browser re-parented the Deploy button and the click posted to options.php instead of admin-post.php. Forms now sit outside the settings form and the buttons reference them via the HTML5 `form` attribute.
* Added: deploy success/failure (and source add/delete) now show as dismissible admin notices, so failures such as a bad token or private-repo HTTP 404 are visible instead of silent.
* Fixed: readme Stable tag was stale at 0.2.1.
* No behavior change to webhook, encryption, or migration.

= 0.3.0 =
* Admin UI redesigned into a modern GitHub/Vercel-inspired multi-source dashboard: collapsible per-source cards, status badges (Ready / Incomplete / No token), inline path-mappings table, per-source webhook setup with copy buttons, and a sticky save bar.
* Multi-source support: connect multiple GitHub repos, each with its own branch, token, mappings, and webhook secret. Existing v1 single-source settings auto-migrate to the v2 multi-source structure.
* (Backfilled -- this release originally shipped without a changelog entry.)

= 0.2.1 =
* Recent deploys list is now collapsible. Auto-opens when the most-recent deploy failed so failures stay visible.
* Summary line shows count + latest status colorized (green = OK, red = FAIL).
* No behavior change to deploys, webhook, encryption, or migration.

= 0.2.0 =
* Renamed from `niagara-deployer` to `gh-pull-deploy` for generic reuse.
* Configuration is now stored in `wp_options` instead of hardcoded constants. Settings UI gains a Mappings table for arbitrary `repo_path -> wp_path` pairs.
* Migration class auto-copies token, webhook secret, and deploy log from `niagara_deployer_*` option keys on first activation; seeds a default mapping so existing auto-sync continues uninterrupted.
* Webhook URL is now `?ghpd=webhook`. The legacy `?nd_webhook=1` URL is still accepted for sites migrated from the predecessor.
* Class names: `Niagara_Deployer*` -> `GHPullDeploy_*`. Constants: `NIAGARA_DEPLOYER_*` -> `GHPD_*`.

= 0.1.x (predecessor: niagara-deployer) =
* Series of patches culminating in webhook auto-deploy + AJAX token save. Superseded by 0.2.0.
