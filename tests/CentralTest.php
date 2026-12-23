<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

/** Deploy messages of CSM Central: the exact commit, never twice, never lost, never an older version. */
final class CentralTest extends GHPD_Deploy_Test_Case {

    private const SECRET = '0123456789abcdef0123456789abcdef0123456789abcdef';
    /** The zip of the test has the folder owner-repo-abc1234. */
    private const COMMIT = 'abc1234000000000000000000000000000000001';

    protected function setUp(): void {
        parent::setUp();
        self::put(self::LIVE, self::plugin('1.0'));
        self::github_plugin('2.0');
        $GLOBALS['ghpd_test']['sha'] = self::COMMIT;
        update_option(GHPD_SOURCES_KEY, [[
            'id' => 'abc', 'label' => 'Store', 'repo' => 'owner/repo', 'branch' => 'main',
            'token' => base64_encode('ghp' . '_' . str_repeat('x', 30)), 'mappings' => [self::MAPPING], 'webhook_secret' => self::SECRET,
        ]]);
    }

    private static function switch_on(): void {
        if (!defined('CSM_CENTRAL_PUBLIC_KEY')) {
            define('CSM_CENTRAL_PUBLIC_KEY', 'k_test:' . rtrim(strtr(base64_encode(str_repeat("\xfb", 32)), '+/', '-_'), '='));
        }
    }

    private static function message(array $more = []): array {
        return $more + [
            'v' => 1, 'kind' => 'deploy', 'commit' => self::COMMIT, 'seq' => 1800000000, 'iat' => time(), 'exp' => time() + 600,
            'aud' => 'shop.example.com', 'repo' => 'Owner/Repo', 'branch' => 'main', 'version' => '2.0', 'id' => 'dep_1',
        ];
    }

    private static function post(array $body, string $secret = self::SECRET, string $event = ''): array {
        $json = json_encode($body, JSON_UNESCAPED_SLASHES);
        return GHPullDeploy_Webhook::answer($json, 'sha256=' . hash_hmac('sha256', $json, $secret), $event);
    }

    private static function send(array $more = []): array {
        self::switch_on();
        return self::post(['ghpd' => self::message($more)]);
    }

    private static function push(): array {
        return self::post(['ref' => 'refs/heads/main', 'after' => str_repeat('d', 40)]);
    }

    /** Run a queued job the way WP-Cron does: it is taken from the list first. */
    private static function run_queued(string $hook, array $args = ['abc']): void {
        self::assertNotFalse(wp_next_scheduled($hook, $args), "{$hook} is not queued");
        unset($GLOBALS['ghpd_test']['events'][$hook . serialize($args)]);
        foreach ($GLOBALS['ghpd_test']['actions'][$hook] as $job) {
            $job(...$args);
        }
    }

    private static function run_central(): void {
        self::run_queued(GHPullDeploy_Central::JOB);
    }

    private static function row(string $name): ?string {
        global $wpdb;
        return $wpdb->get_var($wpdb->prepare('SELECT option_value FROM wp_options WHERE option_name = %s', $name));
    }

    private static function last_log(): array {
        return array_slice(get_option(GHPD_LOG_KEY), -1)[0];
    }

    private static function assert_refused(int $status, string $code, array $answer): void {
        self::assertSame([$status, false, 1, $code], [$answer[0], $answer[1]['ok'], $answer[1]['v'], $answer[1]['code']]);
        self::assertSame([], $GLOBALS['ghpd_test']['events'], 'a job was queued');
        self::assertNull(self::row('ghpd_target_abc'), 'a target was saved');
    }

    /* ═════════ A plain GitHub push ═════════ */

    public function test_a_push_answers_and_deploys_as_before(): void {
        self::assertSame([202, 'Deploy queued for Store commit dddddddddddd'], self::push());
        self::assertSame(1, $GLOBALS['ghpd_test']['spawned']);

        self::run_queued('ghpd_run_webhook_deploy');

        self::assert_live('2.0');
        self::assertSame('webhook: Deploy complete (1 synced, 0 skipped).', self::last_log()['message']);
        self::assertNull(self::row('ghpd_seq_abc'));
    }

    public function test_the_other_answers_are_as_before(): void {
        self::assertSame([400, 'Empty payload'], GHPullDeploy_Webhook::answer('', '', ''));
        self::assertSame([403, 'Signature mismatch (no source matched)'], self::post(['ref' => 'refs/heads/main'], 'wrong'));
        self::assertSame([200, 'pong — matched source: Store'], self::post(['zen' => 'x'], self::SECRET, 'ping'));
        self::assertSame([200, 'Ignored: ref refs/heads/dev does not match main'], self::post(['ref' => 'refs/heads/dev']));
        self::assertSame([400, 'Invalid JSON'], GHPullDeploy_Webhook::answer('x', 'sha256=' . hash_hmac('sha256', 'x', self::SECRET), ''));
        self::assertSame([], $GLOBALS['ghpd_test']['events']);
        update_option(GHPD_SOURCES_KEY, []);
        self::assertSame([503, 'No sources configured'], self::push());
    }

    public function test_a_push_during_a_running_deploy_is_kept(): void {
        $answer = null;
        $GLOBALS['ghpd_test']['on_download'] = static function () use (&$answer): void {
            unset($GLOBALS['ghpd_test']['on_download']);
            $answer = self::push(); // After the download of 2.0 ...
            self::github_plugin('3.0');
        };
        self::push();
        self::run_queued('ghpd_run_webhook_deploy');

        self::assert_live('2.0');
        self::assertSame(202, $answer[0]);
        self::assertStringStartsWith('Deploy already running for Store', $answer[1]);
        self::assertGreaterThan(time() + 30, wp_next_scheduled('ghpd_run_webhook_deploy', ['abc']));
        self::run_queued('ghpd_run_webhook_deploy');
        self::assert_live('3.0'); // ... 3.0 is not lost.
    }

    /** A push may still go back to an older version. Only a named commit may not. */
    public function test_a_push_has_no_version_check(): void {
        self::github_plugin('0.9');
        self::push();
        self::run_queued('ghpd_run_webhook_deploy');
        self::assert_live('0.9');
    }

    /* ═════════ Off ═════════ */

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_without_a_public_key_a_message_does_nothing(): void {
        self::assertFalse(GHPullDeploy_Central::is_on());
        // Also with a "ref": never "deploy the newest commit" in place of the named one.
        self::assert_refused(403, 'central_off', self::post(['ghpd' => self::message(), 'ref' => 'refs/heads/main']));
        self::assertNull(self::row('ghpd_seq_abc'));
        self::assertSame([403, 'Signature mismatch (no source matched)'], self::post(['ghpd' => self::message()], 'wrong'));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function test_a_broken_public_key_leaves_it_off(): void {
        define('CSM_CENTRAL_PUBLIC_KEY', 'k_test:c2hvcnQ, , :' . base64_encode(str_repeat('a', 32)));
        self::assertFalse(GHPullDeploy_Central::is_on());
    }

    /* ═════════ A message ═════════ */

    public function test_the_example_of_the_contract_has_the_signature_of_the_contract(): void {
        self::switch_on();
        $body = '{"ghpd":{"v":1,"kind":"deploy","commit":"0123456789abcdef0123456789abcdef01234567","seq":1800000000,"iat":1800000000,"exp":1800000600,"aud":"shop.example.com","repo":"example-owner/example-repo","branch":"main","version":"1.200.0","id":"dep_00000000000000000000000000000001"}}';
        $answer = GHPullDeploy_Webhook::answer($body, 'sha256=f1d4254b297021d43fab82d6c15e7c9c880a46f4aa447cd9483c4999db05d74c', '');
        self::assert_refused(422, 'wrong_source', $answer); // Signature and form are right; it is for another repository.
    }

    public function test_a_message_deploys_exactly_the_named_commit(): void {
        $asked = [];
        $GLOBALS['ghpd_test']['on_request'] = static function (string $url) use (&$asked): void { $asked[] = $url; };

        self::assertSame([202, ['ok' => true, 'v' => 1, 'code' => 'queued', 'seq' => 1800000000, 'commit' => self::COMMIT]], self::send());
        self::assertSame(1, $GLOBALS['ghpd_test']['spawned']);
        self::run_central();

        self::assertSame([
            'https://api.github.com/repos/owner/repo/compare/main...' . self::COMMIT,
            'https://api.github.com/repos/owner/repo/zipball/' . self::COMMIT,
            'https://api.github.com/repos/owner/repo/commits/' . self::COMMIT,
        ], $asked);
        self::assert_live('2.0');
        self::assertSame('CSM Central 2.0 dep_1: Deploy complete (1 synced, 0 skipped).', self::last_log()['message']);
        self::assertSame(self::COMMIT, self::last_log()['commit']);
        self::assertSame('1800000000', self::row('ghpd_target_abc'));

        // The same commit once more, as after a lost answer.
        self::assertSame('queued', self::send(['seq' => 1800000001])[1]['code']);
        self::run_central();
        self::assertTrue(self::last_log()['success']);
        self::assert_live('2.0');
    }

    public function test_the_same_or_an_older_message_is_refused(): void {
        self::assertSame(202, self::send(['seq' => 999])[0]);
        self::assertSame(202, self::send(['seq' => 1800000005])[0]); // Compared as numbers, not as text.
        $GLOBALS['ghpd_test']['events'] = [];
        foreach ([1800000005, 1800000004, 999] as $seq) {
            [$status, $reply] = self::send(['seq' => $seq, 'commit' => str_repeat('b', 40)]);
            self::assertSame([409, 'old_message', 1800000005], [$status, $reply['code'], $reply['last_seq']]);
        }
        self::assertSame([], $GLOBALS['ghpd_test']['events']);
        self::assertStringContainsString(self::COMMIT, self::row('ghpd_target_abc'));
    }

    /** One such number would block every later message. CSM Central believes a number up to one year ahead. */
    public function test_a_number_far_ahead_is_refused_and_not_kept(): void {
        foreach ([PHP_INT_MAX, time() * 1000, time() + YEAR_IN_SECONDS + 60] as $seq) {
            self::assert_refused(400, 'bad_message', self::send(['seq' => $seq]));
            self::assertNull(self::row('ghpd_seq_abc'));
        }
        self::assertSame(202, self::send(['seq' => time() + YEAR_IN_SECONDS - 60])[0]);
    }

    public function test_a_new_secret_starts_the_counter_again_and_drops_a_waiting_deploy(): void {
        self::send(['seq' => time() + YEAR_IN_SECONDS - 60, 'commit' => str_repeat('e', 40)]);
        $admin = new GHPullDeploy_Admin();
        $admin->register_settings();
        self::assertTrue($admin->replace_secret('abc'));

        self::assertNull(self::row('ghpd_target_abc'));
        self::run_central(); // The job that was queued for it finds nothing.
        self::assertSame([], self::log_rows());
        self::assert_live('1.0');

        self::assertSame(403, self::send(['seq' => time() + YEAR_IN_SECONDS - 30])[0]); // The old secret.
        self::assertNull(self::row('ghpd_seq_abc'));
        $secret = get_option(GHPD_SOURCES_KEY)[0]['webhook_secret'];
        self::assertSame(202, self::post(['ghpd' => self::message()], $secret)[0]);
        self::run_central();
        self::assertSame(self::COMMIT, self::last_log()['commit']);
        self::assert_live('2.0');
    }

    public function test_saving_the_settings_does_not_reset_the_counter(): void {
        self::send();
        $admin = new GHPullDeploy_Admin();
        update_option(GHPD_SOURCES_KEY, $admin->sanitize_sources(get_option(GHPD_SOURCES_KEY)));
        self::assertSame(409, self::send()[0]);
    }

    public static function bad_messages(): array {
        return [
            'version of the form'  => [400, 'bad_message', ['v' => 2]],
            'version as text'      => [400, 'bad_message', ['v' => '1']],
            'kind'                 => [400, 'bad_message', ['kind' => 'rollback']],
            'short commit'         => [400, 'bad_message', ['commit' => 'abc1234']],
            'upper case commit'    => [400, 'bad_message', ['commit' => strtoupper(self::COMMIT)]],
            'line break in commit' => [400, 'bad_message', ['commit' => self::COMMIT . "\n"]],
            'zero commit'          => [400, 'bad_message', ['commit' => str_repeat('0', 40)]],
            'a branch'             => [400, 'bad_message', ['commit' => 'main']],
            'no commit'            => [400, 'bad_message', ['commit' => null]],
            'counter as text'      => [400, 'bad_message', ['seq' => '1800000000']],
            'counter too large'    => [400, 'bad_message', ['seq' => 1.0e30]],
            'counter not positive' => [400, 'bad_message', ['seq' => 0]],
            'no version'           => [400, 'bad_message', ['version' => '']],
            'too long'             => [400, 'bad_message', ['more' => str_repeat('x', 4096)]],
            'other repository'     => [422, 'wrong_source', ['repo' => 'owner/other']],
            'other branch'         => [422, 'wrong_source', ['branch' => 'dev']],
            'other store'          => [421, 'wrong_store', ['aud' => 'other.example.com']],
            'without the port'     => [421, 'wrong_store', ['aud' => 'www.example.com']],
            'too old'              => [410, 'expired', ['iat' => 1000, 'exp' => 1600]],
            'from the future'      => [410, 'expired', ['iat' => 9000000000, 'exp' => 9000000600]],
        ];
    }

    #[DataProvider('bad_messages')]
    public function test_a_wrong_message_changes_nothing(int $status, string $code, array $more): void {
        self::assert_refused($status, $code, self::send($more));
        self::assertNull(self::row('ghpd_seq_abc'), 'the counter was changed');
    }

    public function test_a_member_that_is_not_an_object_is_never_a_push(): void {
        self::switch_on();
        foreach ([null, 'x', 1, [], [self::message()]] as $member) {
            self::assert_refused(400, 'bad_message', self::post(['ghpd' => $member, 'ref' => 'refs/heads/main']));
        }
    }

    public function test_a_wrong_signature_changes_nothing(): void {
        self::switch_on();
        self::assert_refused(403, 'bad_signature', self::post(['ghpd' => self::message()], 'wrong'));
        self::assertNull(self::row('ghpd_seq_abc'));
    }

    public function test_a_store_address_with_a_port_and_a_new_member_are_fine(): void {
        self::assertSame(202, self::send(['aud' => 'www.example.com:8443', 'release' => ['later' => 1]])[0]);
    }

    public function test_a_test_message_uses_up_its_number_and_keeps_a_waiting_deploy(): void {
        self::send();
        $target = self::row('ghpd_target_abc');
        [$status, $reply] = self::send(['kind' => 'test', 'commit' => '', 'version' => '', 'seq' => 1800000001]);
        self::assertSame(200, $status);
        self::assertSame(['ok' => true, 'v' => 1, 'code' => 'test_ok', 'seq' => 1800000001, 'commit' => '', 'plugin_version' => GHPD_VERSION, 'busy' => false], $reply);
        self::assertSame($target, self::row('ghpd_target_abc'));
        self::assertSame(409, self::send(['seq' => 1800000001])[0]);

        self::run_central();
        self::assertSame(self::COMMIT, self::send(['kind' => 'test', 'commit' => '', 'version' => '', 'seq' => 1800000002])[1]['commit']);
    }

    public function test_a_database_failure_is_not_now_and_not_queued(): void {
        $GLOBALS['wpdb']->is_down = true;
        $answer = self::send();
        $GLOBALS['wpdb']->is_down = false;
        self::assert_refused(503, 'not_now', $answer);
    }

    /* ═════════ During another deploy ═════════ */

    public function test_a_message_during_a_running_deploy_is_kept_and_deployed_after_it(): void {
        $next   = 'abc1234000000000000000000000000000000002';
        $answer = null;
        $GLOBALS['ghpd_test']['on_download'] = static function () use (&$answer, $next): void {
            unset($GLOBALS['ghpd_test']['on_download']);
            $answer = self::send(['seq' => 1800000001, 'commit' => $next, 'version' => '3.0', 'id' => 'dep_2']);
            // The running process writes back its old list of events: the queued job is lost.
            $GLOBALS['ghpd_test']['events'] = [];
            self::github_plugin('3.0');
        };
        self::send();
        self::run_central();

        self::assertSame([202, 'waiting', $next], [$answer[0], $answer[1]['code'], $answer[1]['commit']]);
        self::assert_live('2.0');
        $GLOBALS['ghpd_test']['sha'] = $next;
        self::run_central();
        self::assert_live('3.0');
        self::assertSame($next, self::last_log()['commit']);
        self::assertSame('1800000001', self::row('ghpd_target_abc'));
    }

    public function test_a_newer_message_replaces_one_that_still_waits(): void {
        $next = 'abc1234000000000000000000000000000000002';
        self::send();
        self::send(['seq' => 1800000001, 'commit' => $next]);
        self::assertCount(1, $GLOBALS['ghpd_test']['events']);
        $GLOBALS['ghpd_test']['sha'] = $next;
        self::run_central();
        self::assertSame($next, self::last_log()['commit']);
        self::assertCount(1, self::log_rows());
    }

    public function test_a_job_that_meets_a_deploy_by_hand_tries_again(): void {
        $child = self::start_child('copying');
        self::send();
        self::run_central();
        self::kill($child);

        self::assertStringContainsString('Trying again in one minute', self::last_log()['message']);
        self::assert_live('1.0');
        self::run_central();
        self::assertTrue(self::last_log()['success'], self::last_log()['message']);
        self::assert_live('2.0');
    }

    /** The second try has to bring the named commit, not the newest one. */
    public function test_a_stopped_job_is_tried_once_more_with_the_same_commit(): void {
        $record = $target = null;
        $GLOBALS['ghpd_test']['on_download'] = static function () use (&$record, &$target): void {
            self::new_request();
            $record = get_option(GHPD_SWAP_KEY);
            $target = self::row('ghpd_target_abc');
        };
        self::send();
        self::run_central();
        // As it was when the process was killed during the download.
        update_option(GHPD_SWAP_KEY, $record);
        $GLOBALS['wpdb']->query($GLOBALS['wpdb']->prepare("UPDATE wp_options SET option_value = %s WHERE option_name = 'ghpd_target_abc'", $target));
        self::page_request();

        self::assertFalse(wp_next_scheduled('ghpd_run_webhook_deploy', ['abc', true]));
        self::run_queued(GHPullDeploy_Central::JOB, ['abc', true]);
        self::assertSame(self::COMMIT, self::last_log()['commit']);
        self::assertTrue(self::last_log()['success']);
        self::assertSame('1800000000', self::row('ghpd_target_abc'));
    }

    /* ═════════ Stop before the first file ═════════ */

    private static function assert_stopped(string $why): void {
        self::send();
        self::run_central();
        self::assertFalse(self::last_log()['success']);
        self::assertStringContainsString($why, self::last_log()['message']);
        self::assert_live('1.0');
        self::assert_no_leftovers();
        self::assertSame('1800000000', self::row('ghpd_target_abc'));
        self::assertSame([], $GLOBALS['ghpd_test']['events']);
    }

    /** Seen from the branch: "behind" and "identical" are on it, the others are not. */
    public static function not_on_the_branch(): array {
        return [
            'not merged'       => ['ahead', ['code' => 200, 'body' => '{"status":"ahead"}']],
            'another history'  => ['diverged', ['code' => 200, 'body' => '{"status":"diverged"}']],
            'unknown commit'   => ['HTTP 404', ['code' => 404, 'body' => '{"status":"404"}']],
            'not JSON'         => ['no answer', ['code' => 200, 'body' => 'x']],
            'no status'        => ['no answer', ['code' => 200, 'body' => '{}']],
            'no connection'    => ['no answer', new WP_Error('http_request_failed', 'timeout')],
        ];
    }

    #[DataProvider('not_on_the_branch')]
    public function test_it_stops_before_the_download_when_the_commit_is_not_on_the_branch(string $why, mixed $compare): void {
        $GLOBALS['ghpd_test']['compare']     = $compare;
        $GLOBALS['ghpd_test']['on_download'] = static fn() => self::fail('it was downloaded');
        self::assert_stopped('is on branch main (' . $why . ')');
    }

    public function test_the_newest_commit_of_the_branch_is_on_the_branch(): void {
        $GLOBALS['ghpd_test']['compare'] = ['code' => 200, 'body' => '{"status":"identical"}'];
        self::send();
        self::run_central();
        self::assert_live('2.0');
    }

    /** "Redeploy" by hand and a push ask GitHub nothing new. */
    public function test_only_a_named_commit_is_compared_with_the_branch(): void {
        $GLOBALS['ghpd_test']['on_request'] = static fn(string $url) => self::assertStringNotContainsString('/compare/', $url);
        self::push();
        self::run_queued('ghpd_run_webhook_deploy');
        self::assert_live('2.0');
    }

    public function test_it_stops_when_github_reports_another_commit(): void {
        $GLOBALS['ghpd_test']['sha'] = str_repeat('e', 40);
        self::assert_stopped('GitHub did not confirm commit');
    }

    public function test_it_stops_when_github_reports_no_commit(): void {
        $GLOBALS['ghpd_test']['sha'] = '';
        self::assert_stopped('(no answer)');
    }

    public function test_it_stops_when_the_zip_is_another_commit(): void {
        $other = str_repeat('f', 40);
        $GLOBALS['ghpd_test']['sha'] = $other;
        self::send(['commit' => $other]);
        self::run_central();
        self::assertStringContainsString('GitHub sent commit abc1234', self::last_log()['message']);
        self::assert_live('1.0');
    }

    public function test_it_never_installs_a_lower_version(): void {
        self::put(self::LIVE, ['store.php' => "<?php\n/**\n * Plugin Name: Store\n * Version: 2.10\n */\n"]);
        $before = self::snapshot(self::LIVE);
        self::send();
        self::run_central();
        self::assertStringContainsString('version 2.0 is not as new as the live version 2.10', self::last_log()['message']);
        self::assertSame($before, self::snapshot(self::LIVE));
    }

    public function test_it_stops_when_the_new_version_has_no_number(): void {
        self::github_plugin('2.0', ['store.php' => "<?php\n/**\n * Plugin Name: Store\n */\n"]);
        self::assert_stopped('version unknown');
    }

    public function test_it_stops_when_the_source_was_changed_meanwhile(): void {
        self::send();
        $source = get_option(GHPD_SOURCES_KEY)[0];
        update_option(GHPD_SOURCES_KEY, [['repo' => 'owner/other'] + $source]);
        self::run_central();
        self::assertStringContainsString('was changed', self::last_log()['message']);
        self::assert_live('1.0');
    }
}
