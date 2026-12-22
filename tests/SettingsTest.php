<?php
declare(strict_types=1);

/** The settings of 0.6.0 keep working, and the webhook job uses the new setting. */
final class SettingsTest extends GHPD_Deploy_Test_Case {

    /** A source as 0.6.0 stored it. */
    private static function source(array $more = []): array {
        return $more + [
            'id' => 'abc', 'label' => 'Store', 'repo' => 'owner/repo', 'branch' => 'main',
            'token' => base64_encode('ghp' . '_' . str_repeat('x', 30)), 'mappings' => [self::MAPPING], 'webhook_secret' => 'kept',
        ];
    }

    private static function last_log(): array {
        return array_slice(get_option(GHPD_LOG_KEY), -1)[0];
    }

    protected function setUp(): void {
        parent::setUp();
        self::put(self::LIVE, self::plugin('1.0'));
        self::github_plugin('2.0');
    }

    public function test_a_source_stored_by_0_6_0_deploys_from_the_webhook_job(): void {
        update_option(GHPD_SOURCES_KEY, [self::source()]);

        GHPullDeploy_Webhook::run_async_deploy('abc');

        self::assert_live('2.0');
        self::assertTrue(self::last_log()['success']);
        self::assertSame('webhook: Deploy complete (1 synced, 0 skipped).', self::last_log()['message']);
        self::assertSame([], $GLOBALS['ghpd_test']['events']);
        self::assertFalse(get_transient(GHPD_DEPLOY_LOCK_KEY . '_abc'));
    }

    public function test_an_old_event_without_a_source_deploys_the_first_one(): void {
        update_option(GHPD_SOURCES_KEY, [self::source()]);

        ($GLOBALS['ghpd_test']['actions']['ghpd_run_webhook_deploy'][0])();

        self::assert_live('2.0');
    }

    public function test_the_webhook_job_follows_the_setting_on_a_host_without_rename(): void {
        self::make_fail('move', 0);

        update_option(GHPD_SOURCES_KEY, [self::source()]);
        GHPullDeploy_Webhook::run_async_deploy('abc');
        self::assertFalse(self::last_log()['success']);
        self::assert_live('1.0');

        update_option(GHPD_SOURCES_KEY, [self::source(['allow_delete_first' => true])]);
        GHPullDeploy_Webhook::run_async_deploy('abc');
        self::assertTrue(self::last_log()['success']);
        self::assert_live('2.0');
    }

    public function test_a_push_that_meets_a_running_deploy_is_tried_again(): void {
        update_option(GHPD_SOURCES_KEY, [self::source()]);
        $child = self::start_child('copying');

        $before = time();
        GHPullDeploy_Webhook::run_async_deploy('abc');
        $after = time();
        self::kill($child);

        self::assertStringContainsString('Trying again in one minute', self::last_log()['message']);
        $next = wp_next_scheduled('ghpd_run_webhook_deploy', ['abc']);
        self::assertGreaterThanOrEqual($before + 60, $next);
        self::assertLessThanOrEqual($after + 60, $next);
    }

    public function test_saving_keeps_every_old_field_and_the_new_box(): void {
        update_option(GHPD_SOURCES_KEY, [self::source(['id' => 'old']), self::source(['id' => 'abc', 'allow_delete_first' => true])]);
        $admin = new GHPullDeploy_Admin();
        $form  = static fn(string $id, array $more = []) => $more + [
            'id' => $id, 'label' => 'Store', 'repo' => 'owner/repo', 'branch' => 'main', 'token' => '', 'mappings' => [self::MAPPING],
        ];

        [$old, $ticked, $new] = $admin->sanitize_sources([$form('old'), $form('abc', ['allow_delete_first' => '1']), $form('new')]);

        self::assertSame(self::sorted(self::source(['id' => 'old', 'allow_delete_first' => false])), self::sorted($old));
        self::assertTrue($ticked['allow_delete_first']);
        self::assertFalse($new['allow_delete_first']);
        self::assertSame(48, strlen($new['webhook_secret']));

        // "Add source" and "Delete source" save the stored rows through the same filter.
        update_option(GHPD_SOURCES_KEY, [$old, $ticked, $new]);
        self::assertSame([$old, $ticked, $new], $admin->sanitize_sources([$old, $ticked, $new]));
    }
}
