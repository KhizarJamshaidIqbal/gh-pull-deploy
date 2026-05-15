=== GH Pull Deploy ===
Tags: deploy, github, webhook, sync, gitops
Requires at least: 6.5
Tested up to: 6.9
Requires PHP: 8.1
Stable tag: 0.2.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Pulls a GitHub repository on push (via webhook) or on demand and syncs configurable folder mappings into wp-content.

== Description ==

Generic GitOps-style deploy plugin for WordPress. Configure a source GitHub repository, a Personal Access Token with read access, and one or more `repo_path -> wp_path` mappings. Pushes to the watched branch fire a webhook -> plugin verifies HMAC signature -> pulls the zipball -> extracts and copies each mapping into `wp-content/`.

Security model:

* Token is encrypted at rest with AES-256-CBC keyed via `wp_salt('auth')`.
* Webhook payloads must carry a valid `X-Hub-Signature-256` header. Invalid or missing signatures are rejected (HTTP 403).
* Path-traversal (`..`) in any mapping is rejected.
* Every destination is checked with `realpath()` against `WP_CONTENT_DIR` -- writes outside `wp-content/` cannot happen.
* Async deploys are guarded by a 5-minute transient lock to prevent concurrent runs.

See `AI_GUIDE.md` inside the plugin folder for a comprehensive setup walkthrough including an AI prompt template.

== Installation ==

1. Upload `gh-pull-deploy.zip` via Plugins -> Add New -> Upload Plugin
2. Activate
3. Tools -> GH Pull Deploy
4. Enter GitHub repo, branch, click "Set GitHub token" -> paste a fine-grained PAT
5. Add at least one mapping (e.g. `child-theme/my-theme` -> `themes/my-theme`)
6. Save settings -> click "Deploy now" to seed
7. Configure GitHub webhook with the displayed Payload URL and Secret

== Frequently Asked Questions ==

= Why not GitHub Actions? =

For sites where SSH key auth is blocked at the host level, this plugin avoids needing any inbound SSH credentials. The plugin pulls FROM GitHub instead of GitHub pushing TO the server.

= How is the GitHub token stored? =

Encrypted in `wp_options` via AES-256-CBC keyed by `wp_salt('auth')`. The salt itself lives in `wp-config.php` so a DB-only attacker cannot decrypt without separately compromising the filesystem.

== Changelog ==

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
