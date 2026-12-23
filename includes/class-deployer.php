<?php
/**
 * GH Pull Deploy — core sync logic.
 *
 * Downloads the configured GitHub repo as a zipball, extracts it, and puts
 * each configured mapping (repo_path → wp_path) into wp-content. Each wp_path
 * is forced to live inside WP_CONTENT_DIR via realpath() check.
 *
 * A live folder is never deleted first: GHPullDeploy_Swap copies the new version
 * next to it, checks the copy and swaps the two by renaming. The swaps start when
 * the copies of all mappings are ready, and follow each other directly. If one
 * fails, all folders of the deploy get their former version back.
 *
 * @package gh-pull-deploy
 */

if (!defined('ABSPATH')) {
    exit;
}

class GHPullDeploy_Deployer {

    /** A download folder older than this belongs to a run that was stopped. */
    private const STALE_TMP_AGE = HOUR_IN_SECONDS;

    private array $log = [];

    /** @var array<string, GHPullDeploy_Swap> one per live folder of the mappings; holds its lock */
    private array $folders = [];

    /** @var array<string, GHPullDeploy_Swap> those of them that this deploy swaps, in order */
    private array $swaps = [];

    /** @var array<string, string> live folder => the outermost folder of this deploy it lies in (or itself) */
    private array $outer = [];

    private string $run = '';
    private ?GHPullDeploy_Watch $watch = null;
    private ?string $tmp_dir = null;

    /** True from the first lock until everything is settled. */
    private bool $open = false;

    /** Every folder has its new version. From here on nothing is put back. */
    private bool $is_live = false;

    /**
     * Execute a deploy.
     *
     * @param string $repo     "owner/repo" format
     * @param string $branch   Branch name (e.g. "main")
     * @param string $token    GitHub Personal Access Token (plaintext)
     * @param array  $mappings List of {repo_path, wp_path, required}
     * @param string $ref      Optional specific commit SHA to deploy (rollback / redeploy).
     *                         Empty string = deploy the branch HEAD (default, unchanged behaviour).
     * @param bool   $allow_delete_first Setting of the source: when this host cannot rename a folder,
     *                         delete the live folder and copy the new one, as before 0.7.0.
     * @param string $source_id   For the log row of a deploy that was stopped.
     * @param bool   $queue_again Queue the webhook job of that source once more when this deploy is stopped.
     * @param bool   $is_named    CSM Central named $ref: deploy exactly this commit or nothing, only from $branch, and never a lower version.
     * @return array {success: bool, message: string, log: string[], commit_sha: ?string,
     *                commit_message: ?string, commit_author: ?string, commit_date: ?string, repo: string,
     *                busy: bool (another deploy holds the same folder; try again later)}
     */
    public function deploy(
        string $repo,
        string $branch,
        string $token,
        array $mappings,
        string $ref = '',
        bool $allow_delete_first = false,
        string $source_id = '',
        bool $queue_again = false,
        bool $is_named = false
    ): array {
        $this->log     = [];
        $this->folders = [];
        $this->swaps   = [];
        $this->outer   = [];
        $this->is_live = false;
        $this->tmp_dir = null;
        $this->run     = GHPullDeploy_Swap::new_run();
        $this->watch   = new GHPullDeploy_Watch($this->run, $repo, $source_id, $queue_again, $is_named ? GHPullDeploy_Central::JOB : 'ghpd_run_webhook_deploy');
        $this->prepare_php();

        try {
            if (!preg_match('#^[\w.-]+/[\w.-]+$#', $repo)) {
                throw new Exception('Repo must be in "owner/name" format.');
            }
            if (!preg_match('#^[\w./-]+$#', $branch)) {
                throw new Exception('Branch name has invalid characters.');
            }
            $ref = trim($ref);
            if ($ref !== '' && !preg_match('#^[0-9a-f]{7,40}$#', $ref)) {
                throw new Exception('Commit ref must be a 7–40 character hex SHA.');
            }
            if ($is_named && strlen($ref) !== 40) {
                throw new Exception('A named commit needs all 40 characters.');
            }
            // Target ref: a specific commit SHA when redeploying/rolling back, else the
            // branch HEAD (unchanged default). Both are valid GitHub zipball/commit refs.
            $target = $ref !== '' ? $ref : $branch;
            $token = trim($token, " \t\n\r\0\x0B\"'`");
            if (empty($token) || !preg_match('#^(ghp_|github_pat_|gho_)[A-Za-z0-9_]{20,255}$#', $token)) {
                throw new Exception('GitHub token looks malformed (must start with ghp_, github_pat_, or gho_).');
            }
            if (empty($mappings)) {
                throw new Exception('No mappings configured. Add at least one repo_path → wp_path pair in settings.');
            }

            $this->add_log("Starting deploy: {$repo} " . ($ref !== '' ? "commit {$ref}" : "branch {$branch}"));
            $this->add_log("Mappings: " . count($mappings));
            foreach ($mappings as $i => $m) {
                if ((string) ($m['repo_path'] ?? '') === '' || (string) ($m['wp_path'] ?? '') === '') {
                    throw new Exception("Mapping #{$i} has empty repo_path or wp_path.");
                }
                if (str_contains($m['repo_path'], '..') || str_contains($m['wp_path'], '..')) {
                    throw new Exception("Mapping #{$i} contains '..' (path traversal — refused).");
                }
            }

            if (!function_exists('WP_Filesystem')) {
                require_once ABSPATH . 'wp-admin/includes/file.php';
            }
            WP_Filesystem();
            global $wp_filesystem;
            if (!$wp_filesystem) {
                throw new Exception('Could not initialize WP_Filesystem.');
            }

            GHPullDeploy_Watch::heal_after_stop($source_id);

            // Before the download, so that of two deploys the later one also fetches the later code.
            $this->lock_folders($mappings);
            $this->remove_stale_tmp_dirs();
            if ($is_named) {
                $this->check_branch($repo, $branch, $ref, $token);
            }

            $upload = wp_upload_dir();
            $tmp_dir = trailingslashit($upload['basedir']) . 'ghpd-tmp-' . wp_generate_password(8, false);
            $this->tmp_dir = $tmp_dir;
            if (!wp_mkdir_p($tmp_dir)) {
                throw new Exception("Could not create temp dir at {$tmp_dir}");
            }
            GHPullDeploy_Swap::close_for_web($tmp_dir);
            $this->add_log("Temp dir: {$tmp_dir}");

            $zip_path = trailingslashit($tmp_dir) . 'source.zip';
            $header_sha = $this->download_zipball($repo, $target, $token, $zip_path);
            $this->add_log("Downloaded zipball ({$header_sha})");

            // Authoritative commit metadata (SHA + message + author) from the GitHub
            // commits API. Never throws — labelling must never fail a working deploy.
            $meta = $this->fetch_commit_meta($repo, $target, $token);
            $commit_sha = $meta['sha']
                ?: ($header_sha !== '' && $header_sha !== 'unknown' ? $header_sha : null);
            $this->watch->set_commit($commit_sha);
            if ($commit_sha !== null) {
                $this->add_log('Commit: ' . substr($commit_sha, 0, 8)
                    . ($meta['message'] !== null ? ' — ' . self::first_line((string) $meta['message']) : ''));
            }

            $extract_dir = trailingslashit($tmp_dir) . 'extracted';
            if (!wp_mkdir_p($extract_dir)) {
                throw new Exception("Could not create extract dir at {$extract_dir}");
            }
            $unzip = unzip_file($zip_path, $extract_dir);
            if (is_wp_error($unzip)) {
                throw new Exception('Unzip failed: ' . $unzip->get_error_message());
            }
            $this->add_log("Extracted to {$extract_dir}");

            $inner = $this->find_single_subdir($extract_dir);
            if (!$inner) {
                throw new Exception('Extracted zip does not contain a single root folder.');
            }
            $this->add_log("Inner dir: " . basename($inner));
            if ($is_named) {
                self::check_commit($ref, $meta['sha'], $header_sha, basename($inner));
            }

            // All sources first: a missing one must not stop the deploy after half the folders are live.
            foreach ($mappings as $i => $m) {
                if (!empty($m['required']) && !is_dir($this->source_path($inner, $m))) {
                    throw new Exception("Mapping #{$i} required source missing in repo: {$m['repo_path']}");
                }
            }

            [$units, $synced, $skipped] = $this->plan($mappings, $inner);
            if ($is_named) {
                $this->check_versions($units);
            }
            $this->replace_folders($units, $allow_delete_first);
            foreach ($synced as $line) {
                $this->add_log($line);
            }
            $this->go_live();
            $this->clean_up();

            $message = sprintf('%d synced, %d skipped', count($synced), $skipped);
            $this->add_log("Done: {$message}");

            return [
                'success'        => true,
                'message'        => "Deploy complete ({$message}).",
                'log'            => $this->log,
                'commit_sha'     => $commit_sha,
                'commit_message' => $meta['message'],
                'commit_author'  => $meta['author'],
                'commit_date'    => $meta['date'],
                'repo'           => $repo,
                'busy'           => false,
            ];

        } catch (Throwable $e) {
            $this->add_log('ERROR: ' . $e->getMessage());
            $this->roll_back();
            $this->remove_tmp_dir();

            return [
                'success'        => false,
                'message'        => $e->getMessage(),
                'log'            => $this->log,
                'commit_sha'     => null,
                'commit_message' => null,
                'commit_author'  => null,
                'commit_date'    => null,
                'repo'           => $repo,
                'busy'           => $e instanceof GHPullDeploy_Busy,
            ];
        }
    }

    /**
     * What goes where. A mapping inside the folder of another one becomes a part of that folder's
     * copy, so that both go live with the same rename.
     *
     * @return array{0: array<string, array{index: int|string, parts: array<int, array{0: string, 1: string}>}>, 1: string[], 2: int}
     *         live folder => its parts; one log line per mapping that is synced; number of skipped mappings
     */
    private function plan(array $mappings, string $inner): array {
        $present = [];
        $synced  = [];
        foreach ($mappings as $i => $m) {
            $dest = $this->live_path($m);
            if (!$this->is_inside_wp_content($this->outer[$dest])) {
                throw new Exception("Mapping #{$i} dest path safety check failed: {$dest}");
            }
            $src = $this->source_path($inner, $m);
            if (!is_dir($src)) {
                $this->add_log("Mapping #{$i}: source absent ({$m['repo_path']}) — skipping (optional)");
                continue;
            }
            $present[$i] = [$src, $dest];
            $synced[]    = "Mapping #{$i} synced: {$m['repo_path']} → {$m['wp_path']}";
        }

        $units = [];
        foreach ($present as $i => [$src, $dest]) {
            $root = self::outermost($dest, array_column($present, 1));
            if ($dest === $root) {
                if (!$this->is_inside_wp_content($root)) {
                    throw new Exception("Mapping #{$i} dest path safety check failed: {$dest}");
                }
                // The whole folder is replaced, with everything mapped into it so far.
                $units[$root] = ['index' => $i, 'parts' => []];
            }
            if (!isset($units[$root])) {
                $this->add_log("Mapping #{$i}: has no effect, because a later mapping replaces the whole folder around it");
                continue;
            }
            $units[$root]['parts'][] = [substr($dest, strlen($root)), $src];
        }
        return [$units, $synced, count($mappings) - count($present)];
    }

    /**
     * The named commit has to be on the branch of the source. Else a stolen webhook secret could install
     * code that was never merged. GitHub says "behind" or "identical" when the branch holds the commit.
     */
    private function check_branch(string $repo, string $branch, string $ref, string $token): void {
        $response = wp_remote_get("https://api.github.com/repos/{$repo}/compare/" . rawurlencode($branch) . "...{$ref}", [
            'headers' => [
                'Authorization'        => 'Bearer ' . $token,
                'Accept'               => 'application/vnd.github+json',
                'User-Agent'           => 'gh-pull-deploy/' . GHPD_VERSION,
                'X-GitHub-Api-Version' => '2022-11-28',
            ],
            'timeout'   => 15,
            'sslverify' => true,
        ]);
        $code   = is_wp_error($response) ? 0 : (int) wp_remote_retrieve_response_code($response);
        $data   = $code === 200 ? json_decode(wp_remote_retrieve_body($response), true) : null;
        $status = is_array($data) && is_string($data['status'] ?? null) ? $data['status'] : '';
        if (!in_array($status, ['behind', 'identical'], true)) {
            $answer = $status ?: ($code !== 0 && $code !== 200 ? "HTTP {$code}" : 'no answer');
            throw new Exception("GitHub did not confirm that commit {$ref} is on branch {$branch} ({$answer}). Nothing was changed.");
        }
    }

    /** GitHub has to confirm the named commit, and the download must not say that it is another one. */
    private static function check_commit(string $ref, ?string $confirmed, string $header_sha, string $folder): void {
        if ($confirmed !== $ref) {
            throw new Exception("GitHub did not confirm commit {$ref} (" . ($confirmed ?? 'no answer') . '). Nothing was changed.');
        }
        // GitHub names the folder in the zip owner-repo-<commit>, often shortened.
        $in_zip = preg_match('/-([0-9a-f]{7,40})$/', $folder, $m) ? $m[1] : 'unknown';
        foreach ([$header_sha, $in_zip] as $sha) {
            if ($sha !== 'unknown' && !str_starts_with($ref, $sha)) {
                throw new Exception("GitHub sent commit {$sha} in place of {$ref}. Nothing was changed.");
            }
        }
    }

    /** An older build on a newer database breaks a store. A way back is always a new release. */
    private function check_versions(array $units): void {
        foreach ($units as $dest => ['index' => $i, 'parts' => $parts]) {
            $live = GHPullDeploy_Swap::version($dest, $dest);
            if ($live === null) {
                continue;
            }
            $new = GHPullDeploy_Swap::version($parts[0][1], $dest);
            if ($new === null || version_compare($new, $live, '<')) {
                throw new Exception("Mapping #{$i}: version " . ($new ?? 'unknown') . " is not as new as the live version {$live}. Nothing was changed.");
            }
            $this->add_log("Mapping #{$i}: version {$live} → {$new}");
        }
    }

    /** The shortest of these paths that contains $dest, or $dest itself. */
    private static function outermost(string $dest, array $paths): string {
        $around = array_filter($paths, static fn($other) => str_starts_with($dest . '/', $other . '/'));
        usort($around, static fn($a, $b) => strlen($a) <=> strlen($b));
        return $around[0];
    }

    /**
     * Copy and check every folder first, then swap them all directly after each other. A folder that
     * this host cannot rename comes last, the old way, and only if the setting of the source allows it.
     */
    private function replace_folders(array $units, bool $allow_delete_first): void {
        $by_hand = [];
        foreach ($units as $dest => ['index' => $i, 'parts' => $parts]) {
            $swap = $this->swaps[$dest] = $this->folders[$dest];
            try {
                $swap->stage($parts);
                $this->add_log("Mapping #{$i}: copied next to the live folder and checked ({$swap->file_count()} files)");
            } catch (GHPullDeploy_Swap_Not_Possible $e) {
                $this->allow_old_way($i, $e, $allow_delete_first);
                $by_hand[$dest] = $units[$dest];
            }
            if (GHPullDeploy_Swap::lacks_plugin_header($parts[0][1], $dest)) {
                $this->add_log("Mapping #{$i}: note, no PHP file with a \"Plugin Name\" header in this folder");
            }
        }

        $this->renew_time_limit();
        foreach (array_diff_key($this->swaps, $by_hand) as $dest => $swap) {
            $this->watch->add($this->relative($dest), $this->relative($this->outer[$dest]), $swap->has_live());
        }
        $this->watch->save($by_hand === [] ? GHPullDeploy_Watch::SWAP : GHPullDeploy_Watch::DELETE_FIRST);
        foreach (array_diff_key($units, $by_hand) as $dest => $unit) {
            try {
                $this->swaps[$dest]->swap();
                $this->add_log("Mapping #{$unit['index']}: swapped with the live folder");
            } catch (GHPullDeploy_Swap_Not_Possible $e) {
                $this->allow_old_way($unit['index'], $e, $allow_delete_first);
                $by_hand[$dest] = $unit;
            }
        }

        if ($by_hand !== []) {
            foreach (array_keys($by_hand) as $dest) {
                $this->watch->add($this->relative($dest), $this->relative($this->outer[$dest]));
            }
            $this->watch->save(GHPullDeploy_Watch::DELETE_FIRST);
        }
        foreach ($by_hand as $dest => $unit) {
            $this->swaps[$dest]->discard();
            $this->add_log("Mapping #{$unit['index']}: old way used (delete, then copy), because this source allows it. It cannot be undone");
            foreach ($unit['parts'] as [$below, $src]) {
                $this->delete_then_copy($src, $dest . $below);
            }
        }
    }

    private function allow_old_way(int|string $i, GHPullDeploy_Swap_Not_Possible $e, bool $is_allowed): void {
        $this->add_log("Mapping #{$i}: folders cannot be swapped on this host: {$e->getMessage()}");
        if (!$is_allowed) {
            throw new Exception(
                "Mapping #{$i} was not deployed: folders cannot be swapped on this host ({$e->getMessage()})."
                . ' The live folder was not changed. To use the old way, tick "Delete first" for this source.'
            );
        }
    }

    private function download_zipball(string $repo, string $branch, string $token, string $dest_path): string {
        $url = "https://api.github.com/repos/{$repo}/zipball/{$branch}";

        $response = wp_remote_get($url, [
            'headers' => [
                'Authorization'        => 'Bearer ' . $token,
                'Accept'               => 'application/vnd.github+json',
                'User-Agent'           => 'gh-pull-deploy/' . GHPD_VERSION,
                'X-GitHub-Api-Version' => '2022-11-28',
            ],
            'timeout'   => 120,
            'stream'    => true,
            'filename'  => $dest_path,
            'sslverify' => true,
        ]);

        if (is_wp_error($response)) {
            throw new Exception('Download failed: ' . $response->get_error_message());
        }

        $code = wp_remote_retrieve_response_code($response);
        if ($code < 200 || $code >= 300) {
            $body = '';
            if (file_exists($dest_path)) {
                $body = @file_get_contents($dest_path);
                global $wp_filesystem;
                if ($wp_filesystem && $this->is_safe_temp_path($dest_path)) {
                    $wp_filesystem->delete($dest_path);
                }
            }
            throw new Exception("GitHub returned HTTP {$code}: " . substr($body, 0, 200));
        }

        if (!file_exists($dest_path) || filesize($dest_path) < 1000) {
            throw new Exception('Downloaded zip is missing or too small.');
        }

        $disp = wp_remote_retrieve_header($response, 'content-disposition');
        if (is_string($disp) && preg_match('/-([0-9a-f]{7,40})\.zip/', $disp, $m)) {
            return $m[1];
        }
        return 'unknown';
    }

    /**
     * Fetch authoritative commit metadata for a ref from the GitHub commits API.
     *
     * Used to label deploys with the real commit SHA + message + author, since the
     * zipball filename only (sometimes) carries a short SHA and never the message.
     * This is best-effort: any failure returns nulls and is logged, NEVER thrown —
     * a working deploy must not break just because labelling could not be fetched.
     *
     * @return array{sha: ?string, message: ?string, author: ?string, date: ?string}
     */
    private function fetch_commit_meta(string $repo, string $branch, string $token): array {
        $empty = ['sha' => null, 'message' => null, 'author' => null, 'date' => null];

        // $repo and $branch are already validated in deploy(); guard again defensively.
        if (!preg_match('#^[\w.-]+/[\w.-]+$#', $repo) || !preg_match('#^[\w./-]+$#', $branch)) {
            return $empty;
        }

        // Branch chars are restricted to a URL-path-safe set by the regex above,
        // so it can sit in the path directly (slashes in e.g. "feature/x" are fine).
        $url = "https://api.github.com/repos/{$repo}/commits/{$branch}";

        $response = wp_remote_get($url, [
            'headers' => [
                'Authorization'        => 'Bearer ' . $token,
                'Accept'               => 'application/vnd.github+json',
                'User-Agent'           => 'gh-pull-deploy/' . GHPD_VERSION,
                'X-GitHub-Api-Version' => '2022-11-28',
            ],
            'timeout'   => 15,
            'sslverify' => true,
        ]);

        if (is_wp_error($response)) {
            $this->add_log('Commit meta unavailable (request error): ' . $response->get_error_message());
            return $empty;
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        if ($code < 200 || $code >= 300) {
            $this->add_log("Commit meta unavailable (HTTP {$code})");
            return $empty;
        }

        $data = json_decode(wp_remote_retrieve_body($response), true);
        if (!is_array($data) || empty($data['sha'])) {
            $this->add_log('Commit meta unavailable (unexpected response shape)');
            return $empty;
        }

        $message = trim((string) ($data['commit']['message'] ?? ''));
        if (strlen($message) > 500) {
            $message = substr($message, 0, 500) . '…';
        }

        $author = (string) ($data['commit']['author']['name'] ?? '');
        if ($author === '') {
            $author = (string) ($data['author']['login'] ?? '');
        }

        return [
            'sha'     => (string) $data['sha'],
            'message' => $message !== '' ? $message : null,
            'author'  => $author !== '' ? $author : null,
            'date'    => (string) ($data['commit']['author']['date'] ?? '') ?: null,
        ];
    }

    /** First line of a (possibly multi-line) commit message, trimmed. */
    private static function first_line(string $text): string {
        $line = strtok($text, "\n");
        return $line === false ? '' : trim($line);
    }

    /**
     * List recent commits on a ref from the GitHub commits API (read-only).
     *
     * Powers the "Browse commits" picker so an operator can deploy any commit,
     * including ones that were never auto-deployed. Best-effort: returns [] on
     * any failure. Performs NO writes and NO deploy — purely informational.
     *
     * @return array<int, array{sha:string, short:string, message:string, author:string, date:string}>
     */
    public function list_commits(string $repo, string $branch, string $token, int $count = 20): array {
        if (!preg_match('#^[\w.-]+/[\w.-]+$#', $repo) || !preg_match('#^[\w./-]+$#', $branch)) {
            return [];
        }
        $count = max(1, min(50, $count));
        $url   = "https://api.github.com/repos/{$repo}/commits?sha=" . rawurlencode($branch) . "&per_page={$count}";

        $response = wp_remote_get($url, [
            'headers' => [
                'Authorization'        => 'Bearer ' . $token,
                'Accept'               => 'application/vnd.github+json',
                'User-Agent'           => 'gh-pull-deploy/' . GHPD_VERSION,
                'X-GitHub-Api-Version' => '2022-11-28',
            ],
            'timeout'   => 15,
            'sslverify' => true,
        ]);

        if (is_wp_error($response)) {
            return [];
        }
        $code = (int) wp_remote_retrieve_response_code($response);
        if ($code < 200 || $code >= 300) {
            return [];
        }
        $data = json_decode(wp_remote_retrieve_body($response), true);
        if (!is_array($data)) {
            return [];
        }

        $out = [];
        foreach ($data as $c) {
            if (!is_array($c) || empty($c['sha'])) {
                continue;
            }
            $sha    = (string) $c['sha'];
            $author = (string) ($c['commit']['author']['name'] ?? '');
            if ($author === '') {
                $author = (string) ($c['author']['login'] ?? '');
            }
            $out[] = [
                'sha'     => $sha,
                'short'   => substr($sha, 0, 8),
                'message' => self::first_line((string) ($c['commit']['message'] ?? '')),
                'author'  => $author,
                'date'    => (string) ($c['commit']['author']['date'] ?? ''),
            ];
        }
        return $out;
    }

    private function find_single_subdir(string $dir): ?string {
        $found = null;
        foreach ((array) glob(trailingslashit($dir) . '*', GLOB_ONLYDIR) as $candidate) {
            if ($found !== null) {
                return null;
            }
            $found = $candidate;
        }
        return $found;
    }

    /** The way before 0.7.0. The folder is gone or incomplete until the copy ends. */
    private function delete_then_copy(string $src, string $dest): void {
        global $wp_filesystem;

        GHPullDeploy_Swap::check_source($src, $dest);

        if ($wp_filesystem->exists($dest)) {
            if (is_dir($dest) && !is_link($dest) && !GHPullDeploy_Swap::remove_links($dest)) {
                throw new Exception("A link inside {$dest} could not be removed. Nothing else in it was changed.");
            }
            $wp_filesystem->delete($dest, true);
        }

        if (!wp_mkdir_p($dest)) {
            throw new Exception("Could not create destination {$dest}");
        }

        $result = copy_dir($src, $dest);
        if (is_wp_error($result)) {
            throw new Exception('copy_dir failed: ' . $result->get_error_message());
        }

        $missing = array_diff_key(GHPullDeploy_Swap::files($src), GHPullDeploy_Swap::files($dest));
        if ($missing !== []) {
            throw new Exception(count($missing) . " files are missing in {$dest} after the copy. Deploy again.");
        }
    }

    /* ═══════════════════ One deploy at a time, all or nothing ═══════════════════ */

    /**
     * Take the lock of every folder this deploy replaces, and repair what a stopped run left there.
     *
     * @throws GHPullDeploy_Busy When another deploy works on one of them.
     */
    private function lock_folders(array $mappings): void {
        $this->open = true;
        $paths = array_unique(array_map([$this, 'live_path'], $mappings));
        foreach ($paths as $dest) {
            $this->outer[$dest] = self::outermost($dest, $paths);
            if (!$this->is_inside_wp_content($this->outer[$dest])) {
                continue; // Refused later on, when its turn comes.
            }
            $folder = new GHPullDeploy_Swap($dest, $this->outer[$dest], $this->run);
            $state  = $folder->lock();
            if ($state === 'busy') {
                throw new GHPullDeploy_Busy('Another deploy is working on ' . basename($dest) . '. Nothing was changed.');
            }
            if ($state === 'none') {
                $this->add_log('This host cannot lock ' . basename($dest) . '; do not start two deploys at the same time');
            }
            $this->folders[$dest] = $folder;
            $this->add_logs($folder->recover());
            $this->watch->add($this->relative($dest), $this->relative($this->outer[$dest]));
        }
        $this->watch->save(GHPullDeploy_Watch::COPY);
    }

    /** All folders are new: settle that first, with a few renames, before any slow clean-up. */
    private function go_live(): void {
        $this->is_live = true;
        $this->watch->save(GHPullDeploy_Watch::DONE);
        foreach ($this->swaps as $swap) {
            $this->add_logs($swap->finish());
        }
    }

    /** Still under the lock. A problem here is worth a line in the log, but the deploy has succeeded. */
    private function clean_up(): void {
        try {
            $this->renew_time_limit();
            foreach ($this->folders as $folder) {
                $this->add_logs($folder->clean_up());
            }
            $this->remove_tmp_dir();
            $this->add_log('Cleaned up temp dir');
        } catch (Throwable $e) {
            $this->add_log('The clean-up is not complete: ' . $e->getMessage());
        }
        $this->watch->remove();
        $this->close();
    }

    /** Undo every swap of this deploy, last one first. A folder that is still lost stays on the watch list. */
    private function roll_back(): void {
        $restored = 0;
        $lost     = [];
        foreach (array_reverse($this->swaps) as $dest => $swap) {
            $result    = $swap->restore();
            $restored += $result === 'restored' ? 1 : 0;
            if ($result === 'lost' && $swap->can_try_again()) {
                $lost[] = $this->relative($dest);
            } else {
                $swap->discard();
            }
        }
        foreach ($this->folders as $dest => $folder) {
            if ($folder->is_broken()) {
                $lost[] = $this->relative($dest);
            }
        }
        if ($restored > 0) {
            $this->add_log("Put the former version back: {$restored} folder(s)");
        }
        if ($lost !== []) {
            $this->add_log('A former version could not be put back; the next page request and the next deploy try again');
            $this->watch->save(GHPullDeploy_Watch::LOST, $lost);
        } elseif ($this->folders !== []) {
            $this->watch->remove();
        }
        $this->close();
    }

    private function close(): void {
        foreach ($this->folders as $folder) {
            $folder->unlock();
        }
        $this->folders = [];
        $this->swaps   = [];
        $this->open    = false;
    }

    /** A closed browser must not stop a deploy, and a stop by PHP itself must not leave it half done. */
    private function prepare_php(): void {
        ignore_user_abort(true);
        $this->renew_time_limit();
        register_shutdown_function(function (): void {
            if (!$this->open) {
                return;
            }
            $this->renew_time_limit();
            $this->add_log('ERROR: PHP stopped during the deploy (time or memory limit?)');
            if ($this->is_live) {
                foreach ($this->swaps as $swap) {
                    $swap->finish();
                }
                $this->watch->remove();
                $this->close();
            } else {
                $this->roll_back();
            }
            $this->watch->log_stop($this->is_live, $this->log);
            $this->remove_tmp_dir(); // Last, because it is slow.
        });
    }

    /** Start the clock again, with at least 300 seconds. */
    private function renew_time_limit(): void {
        $limit = (int) ini_get('max_execution_time');
        if ($limit > 0 && function_exists('set_time_limit')) {
            @set_time_limit(max(300, $limit));
        }
    }

    /* ═══════════════════ Paths ═══════════════════ */

    private function source_path(string $root, array $mapping): string {
        return trailingslashit($root) . ltrim((string) $mapping['repo_path'], '/');
    }

    private function live_path(array $mapping): string {
        return untrailingslashit(trailingslashit(WP_CONTENT_DIR) . ltrim((string) $mapping['wp_path'], '/'));
    }

    private function relative(string $path): string {
        return ltrim(substr($path, strlen(untrailingslashit(WP_CONTENT_DIR))), '/');
    }

    private function is_inside_wp_content(string $dest): bool {
        $parent = realpath(dirname($dest));
        return $parent && strpos($parent, (string) realpath(WP_CONTENT_DIR)) === 0;
    }

    /** Remove download folders of runs that were stopped. They hold the whole repository. */
    private function remove_stale_tmp_dirs(): void {
        $upload = wp_upload_dir();
        foreach ((array) glob(trailingslashit($upload['basedir']) . 'ghpd-tmp-*', GLOB_ONLYDIR) as $dir) {
            if (preg_match('#^ghpd-tmp-[A-Za-z0-9]{8}$#', basename((string) $dir))
                && !is_link($dir)
                && time() - (int) filemtime($dir) > self::STALE_TMP_AGE) {
                $this->safe_remove_tmp($dir);
                $this->add_log('Removed the download folder of an earlier deploy: ' . basename($dir));
            }
        }
    }

    private function remove_tmp_dir(): void {
        if ($this->tmp_dir !== null) {
            $this->safe_remove_tmp($this->tmp_dir);
            $this->tmp_dir = null;
        }
    }

    private function safe_remove_tmp(string $dir): void {
        global $wp_filesystem;
        if (!$wp_filesystem || !$this->is_safe_temp_path($dir)) {
            return;
        }
        if ($wp_filesystem->exists($dir)) {
            $wp_filesystem->delete($dir, true);
        }
    }

    private function is_safe_temp_path(string $path): bool {
        $upload   = wp_upload_dir();
        $basedir  = realpath($upload['basedir'] ?? '');
        $resolved = realpath($path);
        if (!$basedir || !$resolved) {
            $lex_basedir = wp_normalize_path((string)($upload['basedir'] ?? ''));
            $lex_path    = wp_normalize_path($path);
            if ($lex_basedir === '' || strpos($lex_path, trailingslashit($lex_basedir)) !== 0) {
                return false;
            }
            $segment = substr($lex_path, strlen(trailingslashit($lex_basedir)));
            return (bool) preg_match('#^ghpd-tmp-[A-Za-z0-9]+(/|$)#', $segment);
        }
        if (strpos($resolved, $basedir) !== 0) {
            return false;
        }
        $segment = ltrim(wp_normalize_path(substr($resolved, strlen($basedir))), '/');
        return (bool) preg_match('#^ghpd-tmp-[A-Za-z0-9]+(/|$)#', $segment);
    }

    private function add_log(string $msg): void {
        $this->log[] = '[' . current_time('mysql') . '] ' . $msg;
    }

    /** @param string[] $messages */
    private function add_logs(array $messages): void {
        array_map([$this, 'add_log'], $messages);
    }
}
