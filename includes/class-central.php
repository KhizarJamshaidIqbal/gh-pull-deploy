<?php
/**
 * GH Pull Deploy — deploy messages of CSM Central.
 *
 * Such a message names the exact commit. It comes to the webhook address of the source, with
 * the signature of the source, as one member "ghpd" in the body. Off until wp-config.php has
 * a public key of CSM Central, the same line that CSM itself reads:
 *
 *   define('CSM_CENTRAL_PUBLIC_KEY', 'k20261222abcdef:<base64url>');   // several: separated by a comma
 *
 * The key only switches this on. The message (version 1) is signed with the webhook secret,
 * not with that key.
 *
 * Two rows in the options table per source, both "<number>" or "<number> <json>":
 *
 *   ghpd_seq_<source>      the highest number accepted; it only rises, so an old message is refused
 *   ghpd_target_<source>   the deploy that waits or runs; only the number is left when it is settled
 *
 * They are read and written past the options cache, each change in one SQL statement.
 *
 * @package gh-pull-deploy
 */

if (!defined('ABSPATH')) {
    exit;
}

final class GHPullDeploy_Central {

    public const JOB = 'ghpd_run_central_deploy';

    private const MAX_BODY         = 4096;
    private const MAX_CLOCK_AHEAD  = 300;
    private const PUBLIC_KEY_BYTES = 32;
    /** CSM Central numbers by the time in seconds. A huge number would block every later message. */
    private const MAX_SEQ_AHEAD    = YEAR_IN_SECONDS;

    public static function is_on(): bool {
        $text = defined('CSM_CENTRAL_PUBLIC_KEY') ? constant('CSM_CENTRAL_PUBLIC_KEY') : '';
        foreach (is_string($text) ? explode(',', $text) : [] as $pair) {
            [$kid, $key] = explode(':', trim($pair), 2) + ['', ''];
            $raw = base64_decode(strtr($key, '-_', '+/'), true);
            if (preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $kid) && is_string($raw) && strlen($raw) === self::PUBLIC_KEY_BYTES) {
                return true;
            }
        }
        return false;
    }

    /**
     * Answer a message whose signature fits this source.
     *
     * @param mixed $message the member "ghpd"
     * @return array{0: int, 1: array<string, mixed>} status and reply
     */
    public static function receive(mixed $message, array $source, int $body_size): array {
        if (!self::is_on()) {
            return self::refuse(403, 'central_off', 'This store does not take deploys from CSM Central.');
        }
        if ($body_size > self::MAX_BODY || !self::is_well_formed($message)) {
            return self::refuse(400, 'bad_message', 'The message is not a deploy message of version 1.');
        }
        if (!self::is_for_source($message, $source)) {
            return self::refuse(422, 'wrong_source', 'The repository or the branch is not the one of this source.');
        }
        if (!in_array($message['aud'], self::hosts(), true)) {
            return self::refuse(421, 'wrong_store', 'The message is for another store.');
        }
        if ($message['exp'] < time() || $message['iat'] > time() + self::MAX_CLOCK_AHEAD) {
            return self::refuse(410, 'expired', 'The message is too old, or the clocks differ.');
        }

        $id  = (string) $source['id'];
        $seq = $message['seq'];
        $is_newer = self::raise('ghpd_seq_' . $id, $seq);
        if ($is_newer === null) {
            return self::refuse(503, 'not_now', 'The database did not take the message.');
        }
        if (!$is_newer) {
            return self::refuse(409, 'old_message', 'This message is not newer than the last one.', ['last_seq' => self::read('ghpd_seq_' . $id)[0]]);
        }

        $is_busy = (bool) get_transient(GHPD_DEPLOY_LOCK_KEY . '_' . $id);
        if ($message['kind'] === 'test') {
            return self::accept(200, 'test_ok', $seq, self::last_commit($id), ['plugin_version' => GHPD_VERSION, 'busy' => $is_busy]);
        }

        $target = array_intersect_key($message, array_flip(['commit', 'version', 'id', 'repo', 'branch']));
        if (self::raise('ghpd_target_' . $id, $seq, (string) wp_json_encode($target)) === null
            || !self::queue($id, $is_busy ? MINUTE_IN_SECONDS : 0)) {
            return self::refuse(503, 'not_now', 'The deploy could not be queued.');
        }
        return self::accept(202, $is_busy ? 'waiting' : 'queued', $seq, $target['commit']);
    }

    /** The reply when the signature fits no source. Null when the body is not for this class. */
    public static function bad_signature(string $body): ?array {
        if (!self::is_on() || strlen($body) > self::MAX_BODY) {
            return null;
        }
        $data = json_decode($body, true);
        return is_array($data) && array_key_exists('ghpd', $data)
            ? self::refuse(403, 'bad_signature', 'The signature fits no source of this store.')
            : null;
    }

    /** The job: deploy the waiting target. It stays in its row until the deploy is settled. */
    public static function run_job(string $source_id = '', bool $is_second_try = false): void {
        [$seq, $target] = self::read('ghpd_target_' . $source_id);
        if ($target === null) {
            return; // An earlier job has done it.
        }
        if (!self::is_on()) {
            GHPullDeploy_Webhook::log_failure('CSM Central: not deployed, because the public key is no longer in wp-config.php.', $source_id);
        } else {
            $result = GHPullDeploy_Webhook::run_async_deploy($source_id, $is_second_try, $target);
            if (!empty($result['busy'])) {
                return; // Queued again.
            }
        }
        self::settle($source_id, $seq);
        if (self::read('ghpd_target_' . $source_id)[1] !== null) {
            self::queue($source_id, 0); // A newer one came meanwhile. Its own job may be lost.
        }
    }

    /** Do the repository and the branch of a message fit the source? */
    public static function is_for_source(array $message, array $source): bool {
        return strcasecmp((string) $message['repo'], (string) ($source['repo'] ?? '')) === 0
            && (string) $message['branch'] === (string) ($source['branch'] ?? 'main');
    }

    /** Only for a source that is gone or has a new secret: messages accepted before must stay refused. */
    public static function forget_source(string $source_id): void {
        delete_option('ghpd_seq_' . $source_id);
        delete_option('ghpd_target_' . $source_id);
    }

    /* ═══════════════════ Message ═══════════════════ */

    private static function is_well_formed(mixed $m): bool {
        if (!is_array($m) || ($m['v'] ?? null) !== 1 || !in_array($m['kind'] ?? null, ['deploy', 'test'], true)) {
            return false;
        }
        foreach (['commit', 'aud', 'repo', 'branch', 'version', 'id'] as $text) {
            if (!is_string($m[$text] ?? null)) {
                return false;
            }
        }
        foreach (['seq', 'iat', 'exp'] as $number) {
            if (!is_int($m[$number] ?? null) || $m[$number] < 1) {
                return false;
            }
        }
        if ($m['seq'] > time() + self::MAX_SEQ_AHEAD || !preg_match('/^[A-Za-z0-9_]{0,40}$/D', $m['id'])) {
            return false;
        }
        return $m['kind'] === 'test'
            ? $m['commit'] === ''
            : preg_match('/^(?!0{40})[0-9a-f]{40}$/D', $m['commit']) && preg_match('/^[0-9][0-9A-Za-z.+-]{0,39}$/D', $m['version']);
    }

    /** @return string[] the names of this store, with a port only when it is not 443 */
    private static function hosts(): array {
        $hosts = [];
        foreach ([site_url(), home_url()] as $url) {
            $port    = (int) wp_parse_url($url, PHP_URL_PORT);
            $hosts[] = strtolower((string) wp_parse_url($url, PHP_URL_HOST)) . ($port && $port !== 443 ? ':' . $port : '');
        }
        return array_filter($hosts);
    }

    private static function accept(int $status, string $code, int $seq, string $commit, array $more = []): array {
        return [$status, ['ok' => true, 'v' => 1, 'code' => $code, 'seq' => $seq, 'commit' => $commit] + $more];
    }

    private static function refuse(int $status, string $code, string $message, array $more = []): array {
        return [$status, ['ok' => false, 'v' => 1, 'code' => $code, 'message' => $message] + $more];
    }

    private static function last_commit(string $source_id): string {
        foreach (array_reverse((array) get_option(GHPD_LOG_KEY, [])) as $row) {
            if (!empty($row['success']) && ($row['source_id'] ?? '') === $source_id && !empty($row['commit'])) {
                return (string) $row['commit'];
            }
        }
        return '';
    }

    /* ═══════════════════ Rows and queue ═══════════════════ */

    /** True when the job is in the queue, also when it was there before: it reads the newest target. */
    private static function queue(string $source_id, int $delay): bool {
        return wp_next_scheduled(self::JOB, [$source_id])
            || wp_schedule_single_event(time() + $delay, self::JOB, [$source_id]) === true;
    }

    /**
     * Write the row if its number is lower. Of two requests with the same number one gets true.
     *
     * @return bool|null null: the database failed
     */
    private static function raise(string $name, int $seq, string $json = ''): ?bool {
        global $wpdb;
        $made = $wpdb->query($wpdb->prepare(
            "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, '0', 'no')",
            $name
        ));
        if ($made === false) {
            return null;
        }
        $changed = $wpdb->query($wpdb->prepare(
            "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND CAST(SUBSTRING_INDEX(option_value, ' ', 1) AS UNSIGNED) < %d",
            rtrim("{$seq} {$json}"),
            $name,
            $seq
        ));
        return $changed === false ? null : $changed === 1;
    }

    /** @return array{0: int, 1: ?array} the number, and the target when one waits */
    private static function read(string $name): array {
        global $wpdb;
        $row    = (string) $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name));
        $parts  = explode(' ', $row, 2);
        $target = json_decode($parts[1] ?? '', true);
        return [(int) $parts[0], is_array($target) ? $target : null];
    }

    /** Take this target out of its row, unless a newer one is there. */
    private static function settle(string $source_id, int $seq): void {
        global $wpdb;
        $wpdb->query($wpdb->prepare(
            "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND SUBSTRING_INDEX(option_value, ' ', 1) = %s",
            (string) $seq,
            'ghpd_target_' . $source_id,
            (string) $seq
        ));
    }
}
