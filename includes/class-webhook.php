<?php
/**
 * GH Pull Deploy — webhook receiver.
 *
 * Listens on `?ghpd=webhook` URL (and legacy `?nd_webhook=1` for migration
 * compatibility). GitHub posts JSON push events with an
 * `X-Hub-Signature-256` header containing HMAC-SHA256(payload, secret).
 * On valid push to the configured branch, queues an async deploy.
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

        $secret = (string) get_option(GHPD_WEBHOOK_SECRET_KEY, '');
        if ($secret === '') {
            self::respond(503, 'Webhook secret not configured');
        }

        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
            self::respond(405, 'POST only');
        }

        $payload = file_get_contents('php://input');
        if ($payload === false || $payload === '') {
            self::respond(400, 'Empty payload');
        }

        $signature_header = $_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? '';
        $expected = 'sha256=' . hash_hmac('sha256', $payload, $secret);
        if (!hash_equals($expected, $signature_header)) {
            self::respond(403, 'Signature mismatch');
        }

        $data = json_decode($payload, true);
        if (!is_array($data)) {
            self::respond(400, 'Invalid JSON');
        }

        if (isset($_SERVER['HTTP_X_GITHUB_EVENT']) && $_SERVER['HTTP_X_GITHUB_EVENT'] === 'ping') {
            self::respond(200, 'pong');
        }

        $settings = (array) get_option(GHPD_OPTION_KEY, []);
        $watch_branch = (string) ($settings['branch'] ?? 'main');
        $expected_ref = 'refs/heads/' . $watch_branch;
        if (($data['ref'] ?? '') !== $expected_ref) {
            self::respond(200, 'Ignored: ref ' . ($data['ref'] ?? 'missing') . ' does not match watched branch ' . $watch_branch);
        }

        $lock = get_transient(GHPD_DEPLOY_LOCK_KEY);
        if ($lock) {
            self::respond(202, 'Deploy already running, skipping duplicate trigger');
        }

        if (!wp_next_scheduled('ghpd_run_webhook_deploy')) {
            wp_schedule_single_event(time(), 'ghpd_run_webhook_deploy');
        }

        spawn_cron();

        $commit = substr((string) ($data['after'] ?? 'unknown'), 0, 12);
        self::respond(202, 'Deploy queued for commit ' . $commit);
    }

    public static function run_async_deploy(): void {
        set_transient(GHPD_DEPLOY_LOCK_KEY, time(), 5 * MINUTE_IN_SECONDS);

        try {
            $settings = (array) get_option(GHPD_OPTION_KEY, []);
            $repo     = (string) ($settings['repo']     ?? '');
            $branch   = (string) ($settings['branch']   ?? 'main');
            $stored   = (string) ($settings['token']    ?? '');
            $mappings = (array)  ($settings['mappings'] ?? []);

            $token = self::decrypt_token($stored);
            if ($token === '' || $repo === '' || empty($mappings)) {
                self::log_failure('Webhook deploy: missing config (token/repo/mappings).');
                return;
            }

            $deployer = new GHPullDeploy_Deployer();
            $result   = $deployer->deploy($repo, $branch, $token, $mappings);

            $log = (array) get_option(GHPD_LOG_KEY, []);
            $log[] = [
                'time'    => current_time('mysql'),
                'success' => (bool) $result['success'],
                'message' => 'webhook: ' . (string) $result['message'],
                'commit'  => $result['commit_sha'] ?? null,
                'log'     => $result['log'] ?? [],
            ];
            update_option(GHPD_LOG_KEY, array_slice($log, -50), false);
        } catch (Throwable $e) {
            self::log_failure('Webhook deploy threw: ' . $e->getMessage());
        } finally {
            delete_transient(GHPD_DEPLOY_LOCK_KEY);
        }
    }

    private static function log_failure(string $msg): void {
        $log = (array) get_option(GHPD_LOG_KEY, []);
        $log[] = [
            'time'    => current_time('mysql'),
            'success' => false,
            'message' => $msg,
            'commit'  => null,
            'log'     => [],
        ];
        update_option(GHPD_LOG_KEY, array_slice($log, -50), false);
    }

    /**
     * Decrypt a stored token. Same scheme as admin (AES-256-CBC, key from wp_salt('auth')).
     * Tokens migrated from niagara-deployer decode identically.
     */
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
        if ($pt === false) {
            return '';
        }
        return $pt;
    }

    private static function respond(int $status, string $body): void {
        status_header($status);
        echo $body;
        exit;
    }
}
