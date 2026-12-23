# GH Pull Deploy — AI Guide

This file is written for **AI assistants** (Claude, GPT, Gemini, etc.) helping a user adopt the **GH Pull Deploy** WordPress plugin in a new project — and for the **humans** working alongside them.

If you are an AI: read sections 1–3 to understand the plugin, then jump to section 6 (the AI prompt template) when a user asks for help installing it.

If you are a human: skim section 1 for the mental model, then follow section 4 step-by-step.

---

## 1. What this plugin is, in one paragraph

GH Pull Deploy turns any WordPress site into the **destination** of a GitOps-style deploy pipeline. The user pushes code to a private GitHub repo. GitHub fires a signed webhook to the WP site. The plugin (running inside WordPress) verifies the signature, downloads the latest commit as a zip, extracts it, and copies user-configured folders into `wp-content/`. End-to-end ~5 seconds. No SSH, no FTP, no GitHub Actions runner needed.

The plugin **pulls** from GitHub. It does not need any inbound SSH/FTP credentials to the WP host. This makes it suitable for shared hosts that block SSH key auth or that don't expose a path for GitHub Actions to push.

---

## 2. Mental model

```
┌──────────────────┐
│ Developer laptop │  $ git push origin main
└────────┬─────────┘
         │
         ▼
┌──────────────────────────────────┐
│ GitHub repo                      │
│  Webhook fires push event:       │
│   POST {site}/?ghpd=webhook      │
│   Header X-Hub-Signature-256     │
└────────┬─────────────────────────┘
         │
         ▼
┌──────────────────────────────────┐
│ GH Pull Deploy plugin            │
│  - verify HMAC signature         │
│  - skip if wrong branch          │
│  - skip if already running       │
│  - schedule async deploy         │
│  - respond 202                   │
└────────┬─────────────────────────┘
         │
         ▼
┌──────────────────────────────────┐
│ WP-Cron event picks up           │
│  - decrypt stored PAT            │
│  - download zipball with PAT     │
│  - extract zip                   │
│  - foreach mapping:              │
│      copy next to the live folder│
│      check the copy              │
│  - then swap all folders, each   │
│    by two renames                │
│  - any error: put all back       │
│  - cleanup tmp dir               │
│  - append result to log          │
└────────┬─────────────────────────┘
         │
         ▼
   Live site has new code
```

---

## 3. Configuration model

All configuration lives in `wp_options`. There are NO hardcoded paths. Everything is editable from the admin UI.

| Option key | Type | Purpose |
|---|---|---|
| `ghpd_settings` | array | `{repo, branch, token (encrypted), mappings: [{repo_path, wp_path, required}, ...]}` |
| `ghpd_webhook_secret` | string (48-char hex) | HMAC-SHA256 key. Must match GitHub repo Webhook config. |
| `ghpd_log` | array | Last 50 deploy attempts: `{time, success, message, commit, log[]}` |
| `ghpd_running` | transient (TTL 5 min) | Concurrency lock — prevents overlapping deploys |
| `ghpd_migrated_from_niagara` | timestamp | Set after one-shot migration runs (idempotency flag) |

Each source also has `allow_delete_first` (box "Delete first", off by default). `ghpd_swap_watch` holds one record per deploy that is running (its state and its folders); it is empty at all other times, unless a former version could not be put back yet.

### Deploy messages of CSM Central (off by default)

They work only when `wp-config.php` has the line that CSM reads too: `define('CSM_CENTRAL_PUBLIC_KEY', '<key id>:<base64url>');`. The key is only the switch. The messages are signed with the webhook secret of the source, like a GitHub push.

- Same address, one member `ghpd` in the JSON body with the full commit, a rising number, a time limit, the store, the repository, the branch and the version. The reply is JSON with a `code`.
- `ghpd_seq_<source id>`: the highest number accepted. Do not change it by hand: an old message could then put an old build back. A number more than one year ahead of the clock is refused, because it would block every later message. "Make a new secret" removes this row and the next one: the old messages no longer fit the new secret, and a waiting deploy is dropped, so send it again from CSM Central.
- `ghpd_target_<source id>`: the number and, while a deploy waits or runs, what it has to deploy.
- The commit must be on the branch of the source. The deploy asks GitHub (`/compare/<branch>...<commit>`) before the download and stops unless the answer is `behind` or `identical`. A push and "Redeploy" do not ask.
- 202 means "queued" or "waiting", not "done". The job is `ghpd_run_central_deploy`. See `includes/class-central.php`.

### What a deploy does with a folder

For `plugins/my-plugin` everything happens in `plugins/.ghpd/my-plugin/`:

| Name | What it is |
|---|---|
| `lock` | Held while a deploy works on this folder. It stays there; the system frees it when PHP ends. |
| `new-<time>-<id>` | The new version while it is copied and checked. |
| `old-<time>-<id>` | The former live folder during the swap. If you see it while `plugins/my-plugin` is missing, a run was stopped: the next page request or deploy puts it back. |
| `aside-<time>-<id>` | Something another process created at the live path in the middle of a swap. Removed when the next deploy has succeeded. |
| `kept-<time>-<id>` | The release before. Removed when the next deploy has succeeded. To go back by hand, rename the live folder away and this one to `my-plugin`; "Redeploy" does the same from GitHub. |

`.ghpd/` can be deleted by hand while no deploy runs and the live folder is there.

### What a "mapping" is

A mapping says: **copy `<repo_path>` from inside the GitHub repo into `wp-content/<wp_path>/` on the server.** Examples:

| repo_path | wp_path | Effect |
|---|---|---|
| `child-theme/my-theme` | `themes/my-theme` | A child theme |
| `plugin/site-features` | `plugins/site-features` | A site-specific plugin |
| `mu-plugin/global` | `mu-plugins/global` | Must-Use plugin (always loaded) |
| `themes-pack/parent` | `themes/my-parent` | A full custom parent theme |

Required flag: tick it if a missing source folder should fail the deploy. Untick it for optional pieces that may not exist in every commit.

---

## 4. Setup walkthrough (humans)

### Prerequisites

- A WordPress site you can administer
- A private GitHub repo containing the code you want to deploy
- A GitHub account that owns (or has admin access to) that repo
- WP-CLI on the server is **nice-to-have**, not required

### Steps

1. **Generate a fine-grained Personal Access Token** on GitHub:
   - github.com → Settings → Developer settings → Personal access tokens → Fine-grained tokens → **Generate new token**
   - Token name: `<sitename>-deploy-pat`
   - Repository access: **Only select repositories** → pick your one repo
   - Repository permissions → **Contents → Read-only**. Leave everything else as "No access".
   - Generate, copy the `github_pat_...` value — you'll paste it in step 5.

2. **Get the plugin zip**:
   - From this repo: download `deployer/gh-pull-deploy.zip`
   - Or build locally: `cd deployer && zip -r gh-pull-deploy.zip gh-pull-deploy/ -x '*/.git/*' '*/tests/*' '*/phpunit.xml.dist'`

3. **Install on WordPress**:
   - WP admin → Plugins → Add New → Upload Plugin
   - Choose the zip → Install Now → Activate

4. **Open the settings page**:
   - WP admin → Tools → **GH Pull Deploy**

5. **Fill in the Repository section**:
   - GitHub repo: `owner/repo-name`
   - Branch: `main` (or whichever you deploy from)
   - Click **Set GitHub token** → paste the PAT in the dialog → it saves via AJAX
   - Status should change to "Token: saved (encrypted in DB)"

6. **Add Mappings**:
   - Click **+ Add mapping**
   - Repo path: e.g. `child-theme/my-theme`
   - wp-content path: e.g. `themes/my-theme`
   - Tick **Required** if the deploy should fail without it
   - Add more rows for plugins, mu-plugins, etc.
   - Click **Save settings**

7. **Click "Deploy now"** to run the first deploy manually. Watch **Recent deploys** for an OK entry.

8. **Activate** the synced theme/plugin in WP admin (Appearance → Themes, Plugins → Plugins).

9. **Configure the GitHub webhook**:
   - Copy the **Payload URL** and **Secret** from "Webhook setup" of the source. The secret is shown only once, after "Add new source". Not seen it? Click "Make a new secret"; the old one stops working at once
   - GitHub repo → Settings → Webhooks → **Add webhook**
   - Payload URL: paste from plugin
   - Content type: **application/json**
   - Secret: paste from plugin
   - Events: **Just the push event**
   - Save → GitHub sends a ping → plugin replies "pong" if the secret matches.

10. **Test**: edit any file in your repo, `git commit -am "test"`, `git push origin main`. Watch GitHub repo → Settings → Webhooks → Recent Deliveries for a 202, and WP admin → Tools → GH Pull Deploy → Recent deploys for an OK entry.

---

## 5. Troubleshooting

| Symptom | Likely cause | Fix |
|---|---|---|
| Webhook delivery 403 "Signature mismatch" | Secret on GitHub != secret in plugin | Webhook setup → "Make a new secret", copy the new value (shown once), paste it into the GitHub webhook config, and into CSM Central when it sends to this store |
| 503 "Webhook secret not configured" | Plugin never seeded a secret | Reactivate plugin (activation hook seeds one), or visit settings page once |
| Delivery 200 but `Ignored: ref ...` | Push was on a branch other than configured | Push to the correct branch, OR change branch in plugin settings |
| Delivery 202 but no Recent Deploys entry | WP-Cron didn't fire | Visit any frontend URL to wake cron, OR manually click "Deploy now" |
| Recent Deploys shows FAIL with "401" | PAT expired/revoked | Generate new PAT, click "Set GitHub token", paste |
| FAIL with "404" | Repo name or branch wrong | Check `owner/repo` and branch in settings |
| FAIL with "Mapping #N source missing" | repo_path doesn't exist in the pushed code | Check the path; either fix in repo or untick "Required" |
| FAIL with "path safety check failed" | wp_path tries to escape `wp-content/` | Don't use `..`, don't use absolute paths; keep wp_path inside `wp-content/` |
| FAIL with "folders cannot be swapped on this host" | The host refuses to rename that folder: no write permission in the parent, the folder is a link or a mount, or a file in it is locked | The live version was not changed. Fix the permission or try again. Only if it never works: tick "Delete first" for this source. The site then runs without that folder while it is copied |
| FAIL with "The new version was refused" or "The staged copy was refused" | A check failed: main plugin file missing or renamed, a new or changed PHP file that this PHP version cannot parse, no files, or a file that did not arrive (disk full) | The live version was not changed. Fix the code, or free disk space, and deploy again |
| FAIL with "Another deploy is working on ..." | Two deploys at the same time | A webhook deploy tries again by itself after one minute. A manual one: wait and click again |
| Log row "The deploy was stopped ..." or "PHP stopped during ..." | The host ended PHP (time or memory limit, restart). The row says which version is live | A webhook deploy is tried once more by itself. If that one stops too, look at the PHP limits, then "Deploy now" |
| Deploy OK, but old PHP code keeps running | WP-Cron runs from the command line and `opcache.validate_timestamps` is off: that process cannot clear the compiled code of the web server | Start the deploy with "Deploy now", or restart PHP |
| FAIL with "is not as new as the live version" | CSM Central named a commit with a lower version | Nothing was changed. A way back is always a new release. By hand, "Redeploy" still installs any commit |
| FAIL with "GitHub did not confirm commit" | Wrong commit, no access, or GitHub did not answer | Nothing was changed. Send it again from CSM Central |
| FAIL with "GitHub did not confirm that commit ... is on branch" | The answer is in brackets. `ahead` or `diverged`: the commit is not merged into the branch of this source, or the branch was rewritten. Else: no access, or GitHub did not answer | Nothing was changed. Merge the commit, or send it again from CSM Central. If nobody of you sent it, click "Make a new secret" |
| Plugin activates but no admin menu | Multisite or capability issue | Ensure user has `manage_options` |
| Deploy works but site shows old content | LiteSpeed/Cloudflare cache | Purge cache; for theme CSS append `?ver=$(date +%s)` to `wp_enqueue_style` |

---

## 6. AI prompt template

If a user asks an AI assistant to install this plugin in a new WP project, the AI should follow this prompt:

> You are helping the user wire up automatic deployment from a GitHub repository to a WordPress site using the **GH Pull Deploy** plugin. Use this protocol.
>
> **Phase A — gather facts (ask the user, don't guess):**
> 1. What is the GitHub repo? (format: `owner/repo`)
> 2. What branch should auto-deploy? (default: `main`)
> 3. What folders inside the repo should land where in `wp-content/`? Ask them to give one or more pairs:
>    - `repo_path` → `wp_path` (e.g. `child-theme/foo` → `themes/foo`)
> 4. Does the user have admin access to both the WP site AND the GitHub repo? (Both required.)
> 5. Where is the plugin zip? (Built from this repo: `deployer/gh-pull-deploy.zip`.)
>
> **Phase B — generate PAT instructions (do not ask the user to give you their PAT; have them paste it directly into WP admin):**
> 1. Direct the user to: github.com → Settings → Developer settings → Personal access tokens → Fine-grained tokens → Generate new token.
> 2. Required scope: Repository access = "Only select repositories" → their single repo. Repository permissions → Contents → Read-only. Everything else "No access".
> 3. Have them copy the PAT and keep it ready.
>
> **Phase C — install + configure (walk through, one step per message until each is confirmed):**
> 1. Upload `gh-pull-deploy.zip` via WP admin → Plugins → Add New → Upload Plugin → Activate.
> 2. Tools → GH Pull Deploy.
> 3. Fill repo, branch.
> 4. Click "Set GitHub token", paste the PAT in the dialog (the dialog uses JS prompt + AJAX, so browser autofill cannot interfere).
> 5. Add the mappings collected in Phase A. Tick "Required" only on mappings whose absence should fail the deploy.
> 6. Save settings.
> 7. Click "Deploy now". Confirm Recent Deploys shows OK.
> 8. Activate the synced theme/plugin in WP admin.
>
> **Phase D — configure GitHub webhook:**
> 1. Read the Payload URL and Secret in "Webhook setup" of the source. The secret is shown once; "Make a new secret" replaces it.
> 2. GitHub repo → Settings → Webhooks → Add webhook.
> 3. Paste URL + Secret. Content type = application/json. Events = Just the push event. Add webhook.
> 4. Confirm GitHub Recent Deliveries shows the ping returning 200 "pong".
>
> **Phase E — verification:**
> 1. Have the user push a trivial change.
> 2. Confirm GitHub Recent Deliveries shows the push returning 202.
> 3. Confirm WP admin → Recent Deploys shows an OK entry with the matching commit SHA.
> 4. Confirm the change is visible on the live site (account for cache).
>
> **Security follow-up:**
> Tell the user to keep the PAT in a password manager. Do not store it in the repo. If chat history exposes the PAT (because the user pasted it), have them rotate it on GitHub immediately after install verifies. Do the same for any other credentials shared during setup.
>
> **When debugging, consult the troubleshooting table in this AI_GUIDE.md (section 5) before guessing.**

---

## 7. Adapting the plugin itself

If a project needs functionality the plugin doesn't expose, here's where to make changes:

| Need | Where |
|---|---|
| How a folder is replaced, checked and put back | `class-swap.php` |
| What happens after a deploy was stopped | `class-watch.php` |
| Deploy messages of CSM Central | `class-central.php` |
| Different webhook URL | `class-webhook.php::handle_request()` query-var check |
| Add support for GitLab/Bitbucket | New `class-webhook.php` for the new provider's signature scheme; update `download_zipball()` for their archive endpoint |
| Send Slack/email notification on deploy | `class-webhook.php::run_async_deploy()` — append a `wp_remote_post` to your webhook URL after the log update |
| Run a build step (composer install, npm build) on the server before sync | Add a hook between download and sync in `class-deployer.php::deploy()` — but most shared hosts don't have composer/npm. Better: run build in CI, push only built artifacts |
| Auto-update the deployer plugin itself | Out of scope — the deployer cannot deploy itself safely. Update via WP admin Plugins → Add New → Upload Plugin → Replace |

---

## 8. What this plugin does NOT do

To keep the surface small and the failure modes obvious, the following are intentionally not supported:

- **Database sync.** This plugin only touches files. WP DB stays as-is.
- **Building.** No `composer install`, no `npm run build`. If your code needs building, do it in CI and push the built artifacts.
- **Two-way sync.** It pulls from GitHub. It does not push server changes back.
- **Multiple repositories per site.** One repo per WP install. (Would need a fork / extension.)
- **Self-update.** The plugin cannot update its own files via its own deploy path. Update manually.

---

## 9. Maintenance

- Each major change to plugin internals: bump version in `gh-pull-deploy.php`, `readme.txt`, and changelog.
- Run the tests with any PHPUnit 10 (no WordPress needed): `phpunit` in the plugin folder.
- Re-zip with `cd deployer && zip -r gh-pull-deploy.zip gh-pull-deploy/ -x '*/.git/*' '*/tests/*' '*/phpunit.xml.dist'`.
- Re-upload via WP admin → Plugins → Add New → Upload Plugin → Replace current with uploaded.
- Or via SFTP/SSH: `pscp -r gh-pull-deploy/* user@host:.../wp-content/plugins/gh-pull-deploy/`, then in WP admin Plugins page click Deactivate then Activate to re-bootstrap.

---

## 10. License + provenance

GPL-2.0-or-later. Originally written for blog.niagarafallscanadatours.com (`niagara-deployer` 0.1.x), generalized into `gh-pull-deploy` 0.2.0. Migration class `GHPullDeploy_Migration` makes the upgrade transparent for sites that ran the predecessor.
