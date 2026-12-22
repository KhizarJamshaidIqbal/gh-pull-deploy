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

        header('Content-Type: text/plain; charset=utf-8');

        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            self::respond(405, 'POST only');
        }

        $payload = file_get_contents('php://input');
        if ($payload === false || $payload === '') {
            self::respond(400, 'Empty payload');
        }

        $signature_header = $_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? '';
        $sources = self::get_sources();

        if (empty($sources)) {
            self::respond(503, 'No sources configured');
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
            self::respond(403, 'Signature mismatch (no source matched)');
        }

        $data = json_decode($payload, true);
        if (!is_array($data)) {
            self::respond(400, 'Invalid JSON');
        }

        if (isset($_SERVER['HTTP_X_GITHUB_EVENT']) && $_SERVER['HTTP_X_GITHUB_EVENT'] === 'ping') {
            self::respond(200, 'pong — matched source: ' . ($matched_source['label'] ?? $matched_source['id']));
        }

        $watch_branch = (string) ($matched_source['branch'] ?? 'main');
        $expected_ref = 'refs/heads/' . $watch_branch;
        if (($data['ref'] ?? '') !== $expected_ref) {
            self::respond(200, 'Ignored: ref ' . ($data['ref'] ?? 'missing') . ' does not match ' . $watch_branch);
        }

        $source_id = (string) $matched_source['id'];
        $lock_key = GHPD_DEPLOY_LOCK_KEY . '_' . $source_id;
        if (get_transient($lock_key)) {
            self::respond(202, 'Deploy already running for ' . ($matched_source['label'] ?? $source_id));
        }

        if (!wp_next_scheduled('ghpd_run_webhook_deploy', [$source_id])) {
            wp_schedule_single_event(time(), 'ghpd_run_webhook_deploy', [$source_id]);
        }
        spawn_cron();

        $commit = substr((string) ($data['after'] ?? 'unknown'), 0, 12);
        self::respond(202, 'Deploy queued for ' . ($matched_source['label'] ?? $source_id) . ' commit ' . $commit);
    }

    /** @param bool $is_second_try The first try was stopped by the system; it is not tried a third time. */
    public static function run_async_deploy(string $source_id = '', bool $is_second_try = false): void {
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
            return;
        }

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
                return;
            }

            $deployer = new GHPullDeploy_Deployer();
            $result   = $deployer->deploy($repo, $branch, $token, $mappings, '', !empty($source['allow_delete_first']), $source_id, !$is_second_try);

            // Another deploy (a manual one, or another source) has the folder. Without a second
            // try this push would never go live.
            if (!empty($result['busy']) && !wp_next_scheduled('ghpd_run_webhook_deploy', [$source_id])) {
                wp_schedule_single_event(time() + MINUTE_IN_SECONDS, 'ghpd_run_webhook_deploy', [$source_id]);
                $result['message'] .= ' Trying again in one minute.';
            }

            $log = (array) get_option(GHPD_LOG_KEY, []);
            $log[] = [
                'time'           => current_time('mysql'),
                'success'        => (bool) $result['success'],
                'message'        => 'webhook: ' . (string) $result['message'],
                'commit'         => $result['commit_sha'] ?? null,
                'commit_message' => $result['commit_message'] ?? null,
                'commit_author'  => $result['commit_author'] ?? null,
                'repo'           => $repo,
                'log'            => $result['log'] ?? [],
                'source_id'      => $source_id,
                'label'          => (string) ($source['label'] ?? $repo),
            ];
            update_option(GHPD_LOG_KEY, array_slice($log, -100), false);
        } catch (Throwable $e) {
            self::log_failure('Webhook deploy threw: ' . $e->getMessage(), $source_id);
        } finally {
            delete_transient($lock_key);
        }
    }

    private static function get_sources(): array {
        $sources = get_option(GHPD_SOURCES_KEY);
        return is_array($sources) ? $sources : [];
    }

    private static function log_failure(string $msg, string $source_id = ''): void {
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

    private static function respond(int $status, string $body): void {
        status_header($status);
        echo $body;
        exit;
    }
}
