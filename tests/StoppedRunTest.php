<?php
declare(strict_types=1);

/** Deploys that are stopped by the system, and two deploys at the same time. Uses real second processes. */
final class StoppedRunTest extends GHPD_Deploy_Test_Case {

    protected function setUp(): void {
        parent::setUp();
        self::put(self::LIVE, self::plugin('1.0'));
        self::github_plugin('2.0');
    }

    /** @return array<string, array{0: string}> */
    public static function stops(): array {
        return ['while it copies' => ['copying'], 'between the two renames' => ['between-renames'], 'after the swap' => ['after-swap']];
    }

    #[PHPUnit\Framework\Attributes\DataProvider('stops')]
    public function test_the_next_deploy_works_after_the_process_was_killed(string $point): void {
        self::kill(self::start_child($point));
        self::github_plugin('3.0');

        $result = self::deploy();

        self::assertTrue($result['success'], $result['message']);
        self::assert_live('3.0');
        self::assertSame([], self::work('new|old'));
        self::assertSame([], get_option(GHPD_SWAP_KEY));
        self::assertCount(1, self::work('kept'));
    }

    public function test_killed_while_it_copies_the_former_version_stays_live(): void {
        self::kill(self::start_child('copying'));

        self::assert_live('1.0');
        self::assertCount(1, self::work('new'), 'the unfinished copy is still there');

        GHPullDeploy_Swap::heal_after_stop();

        self::assert_live('1.0');
        self::assertSame([], get_option(GHPD_SWAP_KEY));
    }

    public function test_killed_between_the_renames_the_next_page_request_puts_the_former_version_back(): void {
        self::kill(self::start_child('between-renames'));
        self::assertDirectoryDoesNotExist(self::LIVE);
        self::assertSame(['plugins/store' => 'plugins/store'], get_option(GHPD_SWAP_KEY));

        // A page request has no WP_Filesystem.
        unset($GLOBALS['wp_filesystem']);
        foreach ($GLOBALS['ghpd_test']['actions']['plugins_loaded'] as $callback) {
            $callback();
        }
        $GLOBALS['wp_filesystem'] = new Fake_Filesystem();

        self::assert_live('1.0');
        self::assertSame([], get_option(GHPD_SWAP_KEY));
    }

    public function test_killed_after_the_swap_the_checked_new_version_stays_live(): void {
        self::kill(self::start_child('after-swap'));

        GHPullDeploy_Swap::heal_after_stop();

        self::assert_live('2.0');
        self::assertSame([], get_option(GHPD_SWAP_KEY));
    }

    /** @return array<string, array{0: string}> */
    public static function exits(): array {
        return ['while it copies' => ['exit-while-copying'], 'between the two renames' => ['exit-between-renames']];
    }

    /** A time or memory limit ends PHP without catch and finally, but shutdown functions still run. */
    #[PHPUnit\Framework\Attributes\DataProvider('exits')]
    public function test_when_php_itself_stops_everything_is_put_right_at_once_and_logged(string $point): void {
        $child = self::start_child($point);
        while (proc_get_status($child)['running']) {
            usleep(10000);
        }
        proc_close($child);
        self::new_request();

        self::assert_live('1.0');
        self::assertSame([], self::work());
        self::assertSame([], get_option(GHPD_SWAP_KEY));
        $row = array_slice(get_option(GHPD_LOG_KEY), -1)[0];
        self::assertFalse($row['success']);
        self::assertStringContainsString('PHP stopped during the deploy', $row['message']);
    }

    public function test_a_second_deploy_at_the_same_time_changes_nothing(): void {
        $child  = self::start_child('copying');
        $before = [self::snapshot(self::LIVE), self::work()];
        $GLOBALS['ghpd_test']['on_download'] = static fn() => self::fail('the second deploy downloaded');

        $result = self::deploy(null, true);
        $page   = GHPullDeploy_Swap::heal_after_stop();
        $after  = [self::snapshot(self::LIVE), self::work()];
        $watch  = get_option(GHPD_SWAP_KEY);
        self::kill($child);

        self::assertFalse($result['success']);
        self::assertTrue($result['busy']);
        self::assertSame('Another deploy is working on store. Nothing was changed.', $result['message']);
        self::assertSame($before, $after);
        self::assertSame(['plugins/store' => 'plugins/store'], $watch, 'the first deploy is still watched');

        // The lock died with its process.
        unset($GLOBALS['ghpd_test']['on_download']);
        self::assertTrue(self::deploy()['success']);
        self::assert_live('2.0');
    }

    public function test_a_page_request_does_not_interfere_between_the_renames_of_a_running_deploy(): void {
        $child = self::start_child('between-renames');

        GHPullDeploy_Swap::heal_after_stop();
        $touched = is_dir(self::LIVE);
        self::kill($child);

        self::assertFalse($touched);
    }

    public function test_a_deploy_of_another_folder_is_not_held_up(): void {
        $child = self::start_child('copying');
        self::github(['theme/style.css' => 'new']);

        $result = self::deploy([['repo_path' => 'theme', 'wp_path' => 'themes/shop', 'required' => true]]);
        $watch  = get_option(GHPD_SWAP_KEY);
        self::kill($child);

        self::assertTrue($result['success'], $result['message']);
        self::assertSame(['plugins/store' => 'plugins/store'], $watch, 'the other deploy is still watched');
    }

    public function test_two_deploys_of_different_folders_do_not_drop_each_other_from_the_watch_list(): void {
        $child = null;
        $GLOBALS['ghpd_test']['on_download'] = static function () use (&$child): void {
            $known = $GLOBALS['ghpd_test']['cache'];
            $child = self::start_child('copying');
            $GLOBALS['ghpd_test']['cache'] = $known; // This process still has what it read before.
        };

        self::deploy([['repo_path' => 'plugin/store', 'wp_path' => 'plugins/copy', 'required' => true]]);
        self::new_request();
        $watch = get_option(GHPD_SWAP_KEY);
        self::kill($child);

        self::assertSame(['plugins/store' => 'plugins/store'], $watch);
    }

    public function test_leftovers_go_and_everything_that_is_not_ours_stays(): void {
        $file = ['file.txt' => 'x'];
        $ours = ['/new-20260101000000-0123abcd', '/old-20260101000000-0123abcd', '/kept-20260101000000-0123abcd'];
        $not_ours = [
            self::WORK . '/notes', self::WORK . '/new-', self::WORK . '/old-20260101000000-0123abcd.bak', self::WORK . '/my-old-20260101000000-0123abcd',
            WP_PLUGIN_DIR . '/.ghpd/other/new-20260101000000-0123abcd', WP_PLUGIN_DIR . '/store-old', WP_PLUGIN_DIR . '/.store',
            WP_PLUGIN_DIR . '/new-20260101000000-0123abcd', WP_CONTENT_DIR . '/uploads/ghpd-tmp-my-files', WP_CONTENT_DIR . '/uploads/ghpd-tmp-toolongname',
        ];
        foreach ($ours as $name) {
            self::put(self::WORK . $name, $file);
        }
        foreach ($not_ours as $path) {
            self::put($path, $file);
            touch($path, time() - 86400);
        }
        foreach (['stopped1' => 7200, 'running1' => 60] as $name => $age) {
            self::put(WP_CONTENT_DIR . '/uploads/ghpd-tmp-' . $name, $file);
            touch(WP_CONTENT_DIR . '/uploads/ghpd-tmp-' . $name, time() - $age);
        }

        $result = self::deploy();

        self::assertTrue($result['success'], $result['message']);
        self::assert_live('2.0');
        foreach ($ours as $name) {
            self::assertDirectoryDoesNotExist(self::WORK . $name);
        }
        foreach ($not_ours as $path) {
            self::assertSame($file, self::snapshot($path), $path);
        }
        self::assertDirectoryDoesNotExist(WP_CONTENT_DIR . '/uploads/ghpd-tmp-stopped1');
        self::assertDirectoryExists(WP_CONTENT_DIR . '/uploads/ghpd-tmp-running1', 'may belong to a running deploy');
        self::assert_log('Removed a leftover of an earlier deploy: old-20260101000000-0123abcd', $result);
    }

    public function test_the_kept_release_does_not_come_back_when_the_plugin_was_deleted_on_purpose(): void {
        self::assertTrue(self::deploy()['success']);
        rename(self::LIVE, WP_CONTENT_DIR . '/deleted-by-the-owner');
        self::github(['README' => 'no plugin here']);

        self::assertFalse(self::deploy()['success']);

        self::assertDirectoryDoesNotExist(self::LIVE);
        self::assertCount(1, self::work('kept'));
    }

    public function test_a_link_inside_an_old_folder_is_removed_but_not_what_it_points_to(): void {
        $target = WP_CONTENT_DIR . '/precious';
        self::put($target, ['file.txt' => 'x']);
        self::put(self::WORK . '/old-20260101000000-0123abcd', ['a.txt' => 'a']);
        self::link_folder($target, self::WORK . '/old-20260101000000-0123abcd/link');

        self::deploy();

        self::assertSame([], self::work('old'));
        self::assertSame(['file.txt' => 'x'], self::snapshot($target));
    }

    public function test_a_host_without_file_locks_still_deploys_and_spares_fresh_leftovers(): void {
        mkdir(self::WORK . '/lock', 0755, true); // fopen() of the lock file fails.
        $fresh = 'new-' . gmdate('YmdHis') . '-0123abcd';
        self::put(self::WORK . '/' . $fresh, ['a.txt' => 'maybe of a running deploy']);
        self::put(self::WORK . '/new-20260101000000-0123abcd', ['a.txt' => 'a']);

        $result = self::deploy();

        self::assertTrue($result['success'], $result['message']);
        self::assert_log('This host cannot lock store', $result);
        self::assert_live('2.0');
        self::assertSame([$fresh], self::work('new'));
    }

    public function test_a_host_without_file_locks_puts_a_lost_folder_back_when_no_deploy_can_be_running(): void {
        foreach ([[time() - 60, false], [time() - 7200, true]] as [$started, $is_back]) {
            mkdir(self::WORK . '/lock', 0755, true);
            rename(self::LIVE, self::WORK . '/old-' . gmdate('YmdHis', $started) . '-0123abcd');
            update_option(GHPD_SWAP_KEY, ['plugins/store' => 'plugins/store']);

            GHPullDeploy_Swap::heal_after_stop();

            self::assertSame($is_back, is_dir(self::LIVE));
            self::assertSame($is_back ? [] : ['plugins/store' => 'plugins/store'], get_option(GHPD_SWAP_KEY));
            if (!$is_back) {
                rename(self::WORK . '/' . self::work('old')[0], self::LIVE);
                rmdir(self::WORK . '/lock');
            }
        }
    }

    public function test_a_watch_list_with_strange_content_does_no_harm(): void {
        foreach (['', 'text', ['../../outside' => '../../outside'], ['plugins/never-deployed' => 'plugins/never-deployed'], ['plugins/store'], ['plugins/store' => ['x']]] as $value) {
            update_option(GHPD_SWAP_KEY, $value);
            GHPullDeploy_Swap::heal_after_stop();
            self::assert_live('1.0');
        }
        self::assertDirectoryDoesNotExist(WP_PLUGIN_DIR . '/.ghpd');
    }
}
