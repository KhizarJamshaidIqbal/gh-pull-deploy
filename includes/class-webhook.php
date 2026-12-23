<?php
/**
 * GH Pull Deploy — webhook receiver (multi-source).
 *
 * Listens on `?ghpd=webhook` (and legacy `?nd_webhook=1`). Identifies the
 * source by trying each source's webhook_secret against the HMAC signature.
 *
 * @package gh-pull-deploy
 */

if (!defined('ABSPATH')) {
    exit;
}

class GHPullDeploy_Webhook {

    public static function register(): void {
        add_action('init', [self::class, 'handle_request'], 1);
    }

    public static function handle_request(): void {
        $is_new_url    = isset($_GET['ghpd']) && $_GET['ghpd'] === 'webhook';
        $is_legacy_url = isset($_GET['nd_webhook']);
        if (!$is_new_url && !$is_legacy_url) {
            return;
        }

        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            self::respond(405, 'POST only');
        }

        self::respond(...self::answer(
            (string) file_get_contents('php://input'),
            (string) ($_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? ''),
            (string) ($_SERVER['HTTP_X_GITHUB_EVENT'] ?? '')
        ));
    }

    /**
     * Check a message, queue its deploy and say what to reply.
     *
     * @return array{0: int, 1: string|array} status and body; an array is sent as JSON
     */
    public static function answer(string $payload, string $signature_header, string $event): array {
        if ($payload === '') {
            return [400, 'Empty payload'];
        }

        $sources = self::get_sources();
        if (empty($sources)) {
            return [503, 'No sources configured'];
        }

        $matched_source = null;
        foreach ($sources as $source) {
            $secret = (string) ($source['webhook_secret'] ?? '');
            if ($secret === '') {
                continue;
            }
            $expected = 'sha256=' . hash_hmac('sha256', $payload, $secret);
            if (hash_equals($expected, $signature_header)) {
                $matched_source = $source;
                break;
            }
        }

        if ($matched_source === null) {
            return GHPullDeploy_Central::bad_signature($payload) ?? [403, 'Signature mismatch (no source matched)'];
        }

        $data = json_decode($payload, true);
        if (!is_array($data)) {
            return [400, 'Invalid JSON'];
        }

        // Before the checks of a GitHub push: such a message must never end as "deploy the newest commit".
        if (array_key_exists('ghpd', $data)) {
            $reply = GHPullDeploy_Central::receive($data['ghpd'], $matched_source, strlen($payload));
            if ($reply[0] === 202) {
                spawn_cron();
            }
            return $reply;
        }

        if ($event === 'ping') {
            return [200, 'pong — matched source: ' . ($matched_source['label'] ?? $matched_source['id'])];
        }

        $watch_branch = (string) ($matched_source['branch'] ?? 'main');
        $expected_ref = 'refs/heads/' . $watch_branch;
        if (($data['ref'] ?? '') !== $expected_ref) {
            return [200, 'Ignored: ref ' . ($data['ref'] ?? 'missing') . ' does not match ' . $watch_branch];
        }

        $source_id  = (string) $matched_source['id'];
        $label      = $matched_source['label'] ?? $source_id;
        $is_running = (bool) get_transient(GHPD_DEPLOY_LOCK_KEY . '_' . $source_id);
        if (!wp_next_scheduled('ghpd_run_webhook_deploy', [$source_id])) {
            // The running deploy may have downloaded the code before this push.
            wp_schedule_single_event(time() + ($is_running ? MINUTE_IN_SECONDS : 0), 'ghpd_run_webhook_deploy', [$source_id]);
        }
        if ($is_running) {
            return [202, "Deploy already running for {$label}. This push is kept and deployed after it."];
        }
        spawn_cron();

        $commit = substr((string) ($data['after'] ?? 'unknown'), 0, 12);
        return [202, "Deploy queued for {$label} commit {$commit}"];
    }

    /**
     * @param bool       $is_second_try The first try was stopped by the system; it is not tried a third time.
     * @param array|null $target        What CSM Central named (commit, version, id, repo, branch). Null: the newest commit.
     * @return array|null the result of the deployer; null when no deploy was started or it threw
     */
    public static function run_async_deploy(string $source_id = '', bool $is_second_try = false, ?array $target = null): ?array {
        $sources = self::get_sources();

        // Legacy: empty source_id → deploy first source (backward compat).
        if ($source_id === '' && !empty($sources)) {
            $source_id = (string) $sources[0]['id'];
        }

        $source = null;
        foreach ($sources as $s) {
            if ((string) ($s['id'] ?? '') === $source_id) {
                $source = $s;
                break;
            }
        }

        if ($source === null) {
            self::log_failure("Webhook deploy: source '{$source_id}' not found.", $source_id);
            return null;
        }
        if ($target !== null && !GHPullDeploy_Central::is_for_source($target, $source)) {
            self::log_failure('CSM Central: not deployed, because the repository or branch of this source was changed.', $source_id);
            return null;
        }

        $hook   = $target === null ? 'ghpd_run_webhook_deploy' : GHPullDeploy_Central::JOB;
        $origin = $target === null ? 'webhook: ' : "CSM Central {$target['version']} {$target['id']}: ";

        $lock_key = GHPD_DEPLOY_LOCK_KEY . '_' . $source_id;
        set_transient($lock_key, time(), 5 * MINUTE_IN_SECONDS);

        try {
            $repo     = (string) ($source['repo']   ?? '');
            $branch   = (string) ($source['branch'] ?? 'main');
            $stored   = (string) ($source['token']  ?? '');
            $mappings = (array)  ($source['mappings'] ?? []);

            $token = self::decrypt_token($stored);
            if ($token === '' || $repo === '' || empty($mappings)) {
                self::log_failure('Webhook deploy: missing config (token/repo/mappings).', $source_id);
                return null;
            }

            $deployer = new GHPullDeploy_Deployer();
            $result   = $deployer->deploy($repo, $branch, $token, $mappings, $target['commit'] ?? '', !empty($source['allow_delete_first']), $source_id, !$is_second_try, $target !== null);
            self::read_queue_again();

            // Another deploy (a manual one, or another source) has the folder. Without a second
            // try this push would never go live.
            if (!empty($result['busy']) && !wp_next_scheduled($hook, [$source_id])) {
                wp_schedule_single_event(time() + MINUTE_IN_SECONDS, $hook, [$source_id]);
                $result['message'] .= ' Trying again in one minute.';
            }

            $log = (array) get_option(GHPD_LOG_KEY, []);
            $log[] = [
                'time'           => current_time('mysql'),
                'success'        => (bool) $result['success'],
                'message'        => $origin . (string) $result['message'],
                'commit'         => $result['commit_sha'] ?? $target['commit'] ?? null,
                'commit_message' => $result['commit_message'] ?? null,
                'commit_author'  => $result['commit_author'] ?? null,
                'repo'           => $repo,
                'log'            => $result['log'] ?? [],
                'source_id'      => $source_id,
                'label'          => (string) ($source['label'] ?? $repo),
            ];
            update_option(GHPD_LOG_KEY, array_slice($log, -100), false);
            return $result;
        } catch (Throwable $e) {
            self::log_failure('Webhook deploy threw: ' . $e->getMessage(), $source_id);
            return null;
        } finally {
            delete_transient($lock_key);
        }
    }

    /**
     * WordPress keeps the list of its events in the memory of each process and writes it back whole.
     * After a long deploy that copy is old, and would wipe out a job that was queued meanwhile.
     */
    private static function read_queue_again(): void {
        foreach (['alloptions', 'cron'] as $key) {
            wp_cache_delete($key, 'options');
        }
    }

    private static function get_sources(): array {
        $sources = get_option(GHPD_SOURCES_KEY);
        return is_array($sources) ? $sources : [];
    }

    public static function log_failure(string $msg, string $source_id = ''): void {
        $log = (array) get_option(GHPD_LOG_KEY, []);
        $log[] = [
            'time'      => current_time('mysql'),
            'success'   => false,
            'message'   => $msg,
            'commit'    => null,
            'log'       => [],
            'source_id' => $source_id,
        ];
        update_option(GHPD_LOG_KEY, array_slice($log, -100), false);
    }

    private static function decrypt_token(string $stored): string {
        if ($stored === '') {
            return '';
        }
        if (strpos($stored, 'enc:') !== 0) {
            $maybe = base64_decode($stored, true);
            return $maybe === false ? '' : (string) $maybe;
        }
        if (!function_exists('openssl_decrypt')) {
            return '';
        }
        $raw = base64_decode(substr($stored, 4), true);
        if ($raw === false || strlen($raw) < 17) {
            return '';
        }
        $iv  = substr($raw, 0, 16);
        $ct  = substr($raw, 16);
        $key = hash('sha256', wp_salt('auth'), true);
        $pt  = openssl_decrypt($ct, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv);
        return $pt === false ? '' : $pt;
    }

    private static function respond(int $status, string|array $body): void {
        status_header($status);
        header('Content-Type: ' . (is_array($body) ? 'application/json' : 'text/plain') . '; charset=utf-8');
        echo is_array($body) ? wp_json_encode($body, JSON_UNESCAPED_SLASHES) : $body;
        exit;
    }
}
