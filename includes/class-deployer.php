<?php
/**
 * GH Pull Deploy — core sync logic.
 *
 * Downloads the configured GitHub repo as a zipball, extracts it, and copies
 * each configured mapping (repo_path → wp_path) into wp-content. Each wp_path
 * is forced to live inside WP_CONTENT_DIR via realpath() check.
 *
 * @package gh-pull-deploy
 */

if (!defined('ABSPATH')) {
    exit;
}

class GHPullDeploy_Deployer {

    private array $log = [];

    /**
     * Execute a deploy.
     *
     * @param string $repo     "owner/repo" format
     * @param string $branch   Branch name (e.g. "main")
     * @param string $token    GitHub Personal Access Token (plaintext)
     * @param array  $mappings List of {repo_path, wp_path, required}
     * @return array {success: bool, message: string, log: string[], commit_sha: ?string}
     */
    public function deploy(string $repo, string $branch, string $token, array $mappings): array {
        $this->log = [];
        $tmp_dir = null;

        try {
            if (!preg_match('#^[\w.-]+/[\w.-]+$#', $repo)) {
                throw new Exception('Repo must be in "owner/name" format.');
            }
            if (!preg_match('#^[\w./-]+$#', $branch)) {
                throw new Exception('Branch name has invalid characters.');
            }
            $token = trim($token, " \t\n\r\0\x0B\"'`");
            if (empty($token) || !preg_match('#^(ghp_|github_pat_|gho_)[A-Za-z0-9_]{20,255}$#', $token)) {
                throw new Exception('GitHub token looks malformed (must start with ghp_, github_pat_, or gho_).');
            }
            if (empty($mappings)) {
                throw new Exception('No mappings configured. Add at least one repo_path → wp_path pair in settings.');
            }

            $this->add_log("Starting deploy: {$repo} branch {$branch}");
            $this->add_log("Mappings: " . count($mappings));

            if (!function_exists('WP_Filesystem')) {
                require_once ABSPATH . 'wp-admin/includes/file.php';
            }
            WP_Filesystem();
            global $wp_filesystem;
            if (!$wp_filesystem) {
                throw new Exception('Could not initialize WP_Filesystem.');
            }

            $upload = wp_upload_dir();
            $tmp_dir = trailingslashit($upload['basedir']) . 'ghpd-tmp-' . wp_generate_password(8, false);
            if (!wp_mkdir_p($tmp_dir)) {
                throw new Exception("Could not create temp dir at {$tmp_dir}");
            }
            $this->add_log("Temp dir: {$tmp_dir}");

            $zip_path = trailingslashit($tmp_dir) . 'source.zip';
            $commit_sha = $this->download_zipball($repo, $branch, $token, $zip_path);
            $this->add_log("Downloaded zipball ({$commit_sha})");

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

            $wp_content_real = realpath(WP_CONTENT_DIR);
            $synced = 0;
            $skipped = 0;

            foreach ($mappings as $i => $m) {
                $repo_path = (string) ($m['repo_path'] ?? '');
                $wp_path   = (string) ($m['wp_path']   ?? '');
                $required  = !empty($m['required']);

                if ($repo_path === '' || $wp_path === '') {
                    throw new Exception("Mapping #{$i} has empty repo_path or wp_path.");
                }
                if (str_contains($repo_path, '..') || str_contains($wp_path, '..')) {
                    throw new Exception("Mapping #{$i} contains '..' (path traversal — refused).");
                }

                $src  = trailingslashit($inner) . ltrim($repo_path, '/');
                $dest = trailingslashit(WP_CONTENT_DIR) . ltrim($wp_path, '/');

                $parent_real = realpath(dirname($dest));
                if (!$parent_real || strpos($parent_real, $wp_content_real) !== 0) {
                    throw new Exception("Mapping #{$i} dest path safety check failed: {$dest}");
                }

                if (!is_dir($src)) {
                    if ($required) {
                        throw new Exception("Mapping #{$i} required source missing in repo: {$repo_path}");
                    }
                    $this->add_log("Mapping #{$i}: source absent ({$repo_path}) — skipping (optional)");
                    $skipped++;
                    continue;
                }

                $this->sync_dir($src, $dest);
                $this->add_log("Mapping #{$i} synced: {$repo_path} → {$wp_path}");
                $synced++;
            }

            $this->add_log("Done: {$synced} synced, {$skipped} skipped");

            $this->safe_remove_tmp($tmp_dir);
            $this->add_log('Cleaned up temp dir');

            return [
                'success'    => true,
                'message'    => "Deploy complete ({$synced} synced, {$skipped} skipped).",
                'log'        => $this->log,
                'commit_sha' => $commit_sha,
            ];

        } catch (Throwable $e) {
            $this->add_log('ERROR: ' . $e->getMessage());

            if ($tmp_dir) {
                $this->safe_remove_tmp($tmp_dir);
            }

            return [
                'success'    => false,
                'message'    => $e->getMessage(),
                'log'        => $this->log,
                'commit_sha' => null,
            ];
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

    private function sync_dir(string $src, string $dest): void {
        global $wp_filesystem;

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
}
