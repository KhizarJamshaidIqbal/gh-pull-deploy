<?php
/**
 * GH Pull Deploy — core sync logic.
 *
 * Downloads the configured GitHub repo as a zipball, extracts it, and puts
 * each configured mapping (repo_path → wp_path) into wp-content. Each wp_path
 * is forced to live inside WP_CONTENT_DIR via realpath() check.
 *
 * A live folder is never deleted first: GHPullDeploy_Swap copies the new version
 * next to it, checks the copy and swaps the two by renaming. All mappings of a
 * deploy go live together or not at all.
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

    /** @var GHPullDeploy_Swap[] one per live folder, only to hold its lock */
    private array $locks = [];

    /** @var GHPullDeploy_Swap[] swaps of this deploy, in order */
    private array $swaps = [];

    /** @var array<string, string> live folder => the outermost folder of this deploy it lies in (or itself) */
    private array $outer = [];

    /** @var array<string, string> the same, relative to wp-content: this deploy's part of the watch list */
    private array $watched = [];

    /** True from the first lock until everything is settled. */
    private bool $open = false;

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
        bool $allow_delete_first = false
    ): array {
        $this->log     = [];
        $this->locks   = [];
        $this->swaps   = [];
        $this->outer   = [];
        $this->watched = [];
        $tmp_dir = null;
        $this->prepare_php($repo);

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

            // Before the download, so that of two deploys the later one also fetches the later code.
            $this->lock_folders($mappings);
            $this->remove_stale_tmp_dirs();

            $upload = wp_upload_dir();
            $tmp_dir = trailingslashit($upload['basedir']) . 'ghpd-tmp-' . wp_generate_password(8, false);
            if (!wp_mkdir_p($tmp_dir)) {
                throw new Exception("Could not create temp dir at {$tmp_dir}");
            }
            $this->add_log("Temp dir: {$tmp_dir}");

            $zip_path = trailingslashit($tmp_dir) . 'source.zip';
            $header_sha = $this->download_zipball($repo, $target, $token, $zip_path);
            $this->add_log("Downloaded zipball ({$header_sha})");

            // Authoritative commit metadata (SHA + message + author) from the GitHub
            // commits API. Never throws — labelling must never fail a working deploy.
            $meta = $this->fetch_commit_meta($repo, $target, $token);
            $commit_sha = $meta['sha']
                ?: ($header_sha !== '' && $header_sha !== 'unknown' ? $header_sha : null);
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

            // All sources first: a missing one must not stop the deploy after half the folders are live.
            foreach ($mappings as $i => $m) {
                if (!empty($m['required']) && !is_dir($this->source_path($inner, $m))) {
                    throw new Exception("Mapping #{$i} required source missing in repo: {$m['repo_path']}");
                }
            }

            $synced = 0;
            $skipped = 0;

            foreach ($mappings as $i => $m) {
                $src  = $this->source_path($inner, $m);
                $dest = $this->live_path($m);

                if (!$this->is_inside_wp_content($dest)) {
                    throw new Exception("Mapping #{$i} dest path safety check failed: {$dest}");
                }
                if (!is_dir($src)) {
                    $this->add_log("Mapping #{$i}: source absent ({$m['repo_path']}) — skipping (optional)");
                    $skipped++;
                    continue;
                }

                $this->replace_folder($i, $src, $dest, $allow_delete_first);
                $this->add_log("Mapping #{$i} synced: {$m['repo_path']} → {$m['wp_path']}");
                $synced++;
            }

            foreach ($this->swaps as $swap) {
                $this->add_logs($swap->confirm());
            }
            $this->close();
            $this->add_log("Done: {$synced} synced, {$skipped} skipped");

            $this->safe_remove_tmp($tmp_dir);
            $this->add_log('Cleaned up temp dir');

            return [
                'success'        => true,
                'message'        => "Deploy complete ({$synced} synced, {$skipped} skipped).",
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

            if ($tmp_dir) {
                $this->safe_remove_tmp($tmp_dir);
            }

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
     * Copy, check and swap one folder. When this host cannot rename the folder, the old way
     * (delete, then copy) is used only if the setting of the source allows it.
     */
    private function replace_folder(int|string $i, string $src, string $dest, bool $allow_delete_first): void {
        $swap = new GHPullDeploy_Swap($dest, $this->outer[$dest]);
        $this->swaps[] = $swap;
        try {
            $swap->stage($src);
            $this->add_log("Mapping #{$i}: copied next to the live folder and checked ({$swap->file_count()} files)");
            if (GHPullDeploy_Swap::lacks_plugin_header($src, $dest)) {
                $this->add_log("Mapping #{$i}: note, no PHP file with a \"Plugin Name\" header in this folder");
            }
            $swap->swap();
            $this->add_log("Mapping #{$i}: swapped with the live folder");
        } catch (GHPullDeploy_Swap_Not_Possible $e) {
            $swap->discard();
            $this->add_log("Mapping #{$i}: folders cannot be swapped on this host: {$e->getMessage()}");
            if (!$allow_delete_first) {
                throw new Exception(
                    "Mapping #{$i} was not deployed: folders cannot be swapped on this host ({$e->getMessage()})."
                    . ' The live folder was not changed. To use the old way, tick "Delete first" for this source.'
                );
            }
            $this->add_log("Mapping #{$i}: old way used (delete, then copy), because this source allows it. It cannot be undone");
            $this->delete_then_copy($src, $dest);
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

        $problem = GHPullDeploy_Swap::problem($src, $dest);
        if ($problem !== null) {
            throw new Exception("The new version was refused: {$problem}");
        }

        if ($wp_filesystem->exists($dest)) {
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
            $around = array_filter($paths, static fn($other) => str_starts_with($dest . '/', $other . '/'));
            usort($around, static fn($a, $b) => strlen($a) <=> strlen($b));
            $this->outer[$dest] = $around[0];
            if (!$this->is_inside_wp_content($around[0])) {
                continue; // Refused later on, when its turn comes.
            }
            $swap  = new GHPullDeploy_Swap($dest, $around[0]);
            $state = $swap->lock();
            if ($state === 'busy') {
                throw new GHPullDeploy_Busy('Another deploy is working on ' . basename($dest) . '. Nothing was changed.');
            }
            if ($state === 'none') {
                $this->add_log('This host cannot lock ' . basename($dest) . '; do not start two deploys at the same time');
            }
            $this->locks[] = $swap;
            $this->add_logs($swap->recover());
            $this->watched[$this->relative($dest)] = $this->relative($around[0]);
        }
        $this->watch(true);
    }

    /**
     * Put the folders of this deploy on the watch list, or take them off. A page request puts a watched
     * folder back when this process died between the two renames. Autoloaded, so that costs no query.
     */
    private function watch(bool $on): void {
        // A deploy of another folder may have changed the list since this process read it.
        foreach (['alloptions', 'notoptions', GHPD_SWAP_KEY] as $key) {
            wp_cache_delete($key, 'options');
        }
        $list = array_diff_key((array) get_option(GHPD_SWAP_KEY, []), $this->watched);
        update_option(GHPD_SWAP_KEY, $on ? $list + $this->watched : $list, true);
    }

    /** Undo every swap of this deploy, last one first. */
    private function roll_back(): void {
        $results = array_map(static fn(GHPullDeploy_Swap $swap) => $swap->restore(), array_reverse($this->swaps));
        foreach ($this->swaps as $swap) {
            $swap->discard();
        }
        $restored = count(array_keys($results, 'restored', true));
        $is_lost  = in_array('lost', $results, true);
        if ($restored > 0) {
            $this->add_log("Put the former version back: {$restored} folder(s)");
        }
        if ($is_lost) {
            $this->add_log('A former version could not be put back; the next page request and the next deploy try again');
        }
        $this->close(!$is_lost);
    }

    /** End of the deploy: free the locks, and stop watching unless a folder is still lost. */
    private function close(bool $settled = true): void {
        if ($settled && $this->watched !== []) {
            $this->watch(false);
        }
        foreach ($this->locks as $swap) {
            $swap->unlock();
        }
        $this->locks = [];
        $this->swaps = [];
        $this->open  = false;
    }

    /** A closed browser must not stop a deploy, and a stop by PHP itself must not leave it half done. */
    private function prepare_php(string $repo): void {
        ignore_user_abort(true);
        $limit = (int) ini_get('max_execution_time');
        if ($limit > 0 && $limit < 300 && function_exists('set_time_limit')) {
            @set_time_limit(300);
        }
        register_shutdown_function(function () use ($repo): void {
            if (!$this->open) {
                return;
            }
            $this->add_log('ERROR: PHP stopped during the deploy (time or memory limit?)');
            $this->roll_back();
            $log   = (array) get_option(GHPD_LOG_KEY, []);
            $log[] = [
                'time'    => current_time('mysql'),
                'success' => false,
                'message' => 'PHP stopped during the deploy (time or memory limit?)',
                'commit'  => null,
                'repo'    => $repo,
                'label'   => $repo,
                'log'     => $this->log,
            ];
            update_option(GHPD_LOG_KEY, array_slice($log, -100), false);
        });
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
