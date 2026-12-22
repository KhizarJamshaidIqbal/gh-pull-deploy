<?php
declare(strict_types=1);

/** The disk or the host says no. In every case the former version must be live afterwards. */
final class FailureTest extends GHPD_Deploy_Test_Case {

    protected function setUp(): void {
        parent::setUp();
        self::put(self::LIVE, self::plugin('1.0'));
        self::github_plugin('2.0');
    }

    private static function assert_refused(array $result, string $reason): void {
        self::assertFalse($result['success']);
        self::assertStringContainsString($reason, $result['message']);
        self::assert_live('1.0');
        self::assert_no_leftovers();
    }

    public function test_the_copy_fails_half_way(): void {
        // copy_dir() tries every file twice, so from the third copy on nothing works.
        $copies = 0;
        $GLOBALS['wp_filesystem']->before = static function (string $did) use (&$copies): ?bool {
            return $did === 'copy' && ++$copies > 2 ? false : null;
        };

        $result = self::deploy(null, true);

        self::assertGreaterThan(2, $copies);
        self::assert_refused($result, 'copy to the staging folder failed');
        self::assertStringNotContainsString('Put the former version back', implode("\n", $result['log']));
    }

    public function test_a_full_disk_that_cuts_a_file_without_an_error(): void {
        self::make_fail('copy', 0, static fn($from) => str_ends_with($from, 'app.js'), static function (string $from, string $to): bool {
            file_put_contents($to, substr((string) file_get_contents($from), 0, 100));
            return true;
        });

        self::assert_refused(self::deploy(null, true), '1 of 5 files are missing or have another size (first: admin/app.js)');
    }

    public function test_a_file_that_was_not_copied_without_an_error(): void {
        self::make_fail('copy', 0, static fn($from) => str_ends_with($from, 'map.json'), static fn(): bool => true);

        self::assert_refused(self::deploy(null, true), '(first: admin/.vite/map.json)');
    }

    public function test_a_full_disk_while_unpacking(): void {
        self::make_fail('put', 3);

        self::assert_refused(self::deploy(null, true), 'Unzip failed');
    }

    /** Never "this host cannot swap": the old way would delete the live folder on a full disk. */
    public function test_a_full_disk_when_the_staging_folder_is_made(): void {
        foreach (['/new-', '/.ghpd/store'] as $folder) {
            self::make_fail('mkdir', 0, static fn($path) => str_contains($path, $folder));

            $result = self::deploy(null, true);

            self::assertFalse($result['success']);
            self::assertStringContainsString('disk full?', $result['message']);
            self::assert_live('1.0');
        }
    }

    public function test_the_live_folder_is_locked(): void {
        self::make_fail('move', 0, static fn($from) => $from === self::LIVE);

        $result = self::deploy();

        self::assert_refused($result, 'folders cannot be swapped on this host');
        self::assertStringContainsString('The live folder was not changed', $result['message']);
        self::assertStringContainsString('tick "Delete first"', $result['message']);
    }

    public function test_a_file_that_is_open_for_a_moment_does_not_stop_the_deploy(): void {
        self::make_fail('move', 1, static fn($from) => $from === self::LIVE);

        self::assertTrue(self::deploy()['success']);
        self::assert_live('2.0');
    }

    public function test_the_live_folder_is_really_locked_by_an_open_file(): void {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('Only Windows refuses to rename a folder with an open file.');
        }
        $handle = fopen(self::LIVE . '/store.php', 'r');
        $result = self::deploy();
        fclose($handle);

        self::assert_refused($result, 'the live folder could not be renamed');

        self::assertTrue(self::deploy()['success'], 'works again when the file is closed');
        self::assert_live('2.0');
    }

    public function test_the_second_rename_fails_and_the_old_folder_is_put_back(): void {
        self::make_fail('move', 0, static fn($from) => str_contains($from, '/new-'));

        self::assert_refused(self::deploy(), 'the staged folder could not be renamed');
    }

    public function test_rename_is_switched_off_on_the_host(): void {
        self::make_fail('move', 0, null, static fn() => throw new Error('Call to undefined function rename()'));

        self::assert_refused(self::deploy(), 'folders cannot be swapped on this host');
    }

    public function test_the_old_way_is_used_only_when_the_setting_allows_it(): void {
        foreach ([static fn($from) => $from === self::LIVE, static fn($from) => str_contains($from, '/new-')] as $which) {
            self::make_fail('move', 0, $which);

            $result = self::deploy(null, true);

            self::assertTrue($result['success'], $result['message']);
            self::assert_log('folders cannot be swapped on this host', $result);
            self::assert_log('old way used (delete, then copy), because this source allows it', $result);
            self::assert_live('2.0');
            self::assert_no_leftovers();

            self::put(self::LIVE, self::plugin('1.0'));
            unlink(self::LIVE . '/only-2.0.txt');
        }
    }

    public function test_the_setting_changes_nothing_on_a_host_that_can_rename(): void {
        $result = self::deploy(null, true);

        self::assertTrue($result['success']);
        self::assertStringNotContainsString('old way', implode("\n", $result['log']));
        self::assertCount(1, self::work('kept'));
    }

    public function test_the_live_folder_is_a_link(): void {
        $target = WP_CONTENT_DIR . '/elsewhere';
        rename(self::LIVE, $target);
        self::link_folder($target, self::LIVE);

        $result = self::deploy();

        self::assertFalse($result['success']);
        self::assertStringContainsString('is a link', $result['message']);
        self::assertSame(self::sorted(self::plugin('1.0')), self::snapshot($target));
        self::assert_live('1.0');
    }

    /** A running request does "mkdir -p" in the plugin folder at the wrong moment. */
    public function test_a_folder_made_in_the_live_place_between_the_renames_does_not_lose_the_plugin(): void {
        $GLOBALS['wp_filesystem']->before = static function (string $did, string ...$paths): ?bool {
            if ($did === 'moved' && str_contains($paths[1], '/old-')) {
                mkdir(self::LIVE . '/cache', 0755, true);
            }
            return null;
        };

        $result = self::deploy();

        self::assert_refused($result, 'The live folder was not changed');
        self::assertCount(1, self::work('aside'));

        $GLOBALS['wp_filesystem']->before = null;
        self::assertTrue(self::deploy()['success']);
        self::assert_live('2.0');
        self::assertSame([], self::work('aside'));
    }

    public function test_the_only_former_copy_survives_a_later_deploy_that_fails(): void {
        self::put(self::WORK . '/old-20260101000000-0123abcd', self::plugin('1.0'));
        file_put_contents(GHPD_TEST_ROOT . '/github.zip', str_repeat('x', 5000));

        self::assertFalse(self::deploy()['success']);

        self::assertSame(['old-20260101000000-0123abcd'], self::work('old'));
    }

    public function test_a_lost_folder_stays_watched_when_the_next_deploy_fails_too(): void {
        $GLOBALS['wp_filesystem']->before = static fn(string $did, string ...$paths): ?bool
            => $did === 'move' && $paths[0] !== self::LIVE ? false : null;
        self::deploy();
        self::assertDirectoryDoesNotExist(self::LIVE);
        file_put_contents(GHPD_TEST_ROOT . '/github.zip', str_repeat('x', 5000));

        self::assertFalse(self::deploy()['success']);
        self::assertSame(['plugins/store'], array_values(array_unique(self::watched())));

        $GLOBALS['wp_filesystem']->before = null;
        self::page_request();
        self::assert_live('1.0');
        self::assertSame([], get_option(GHPD_SWAP_KEY));
    }

    public function test_a_rename_that_reports_a_failure_although_it_was_done(): void {
        self::make_fail('move', 0, null, static function (string $from, string $to): bool {
            rename($from, $to);
            return false;
        });

        self::assertTrue(self::deploy()['success']);
        self::assert_live('2.0');
        self::assert_no_leftovers();
    }

    public function test_when_nothing_can_be_put_back_the_next_page_request_repairs_it(): void {
        $broken = true;
        $GLOBALS['wp_filesystem']->before = static function (string $did, string ...$paths) use (&$broken): ?bool {
            return $broken && $did === 'move' && $paths[0] !== self::LIVE ? false : null;
        };

        $result = self::deploy(null, true);

        self::assertFalse($result['success']);
        self::assertStringContainsString('It is safe in', $result['message']);
        self::assertDirectoryDoesNotExist(self::LIVE);
        self::assertSame(['plugins/store'], self::watched());

        $broken = false;
        self::page_request();

        self::assert_live('1.0');
        self::assertSame([], get_option(GHPD_SWAP_KEY));
    }

    public function test_when_the_second_mapping_fails_the_first_one_goes_back(): void {
        self::put(WP_PLUGIN_DIR . '/extra', ['extra.php' => "<?php\n/* Plugin Name: Extra */\n", 'v1' => '1']);
        self::github(self::under('plugin/store', self::plugin('2.0')) + ['extra/extra.php' => "<?php\n/* Plugin Name: Extra */\n"]);
        self::make_fail('move', 0, static fn($from) => $from === WP_PLUGIN_DIR . '/extra');

        $result = self::deploy([self::MAPPING, ['repo_path' => 'extra', 'wp_path' => 'plugins/extra', 'required' => true]]);

        self::assert_refused($result, 'the live folder could not be renamed');
        self::assert_log('swapped with the live folder', $result);
        self::assert_log('Put the former version back: 1 folder(s)', $result);
        self::assertFileExists(WP_PLUGIN_DIR . '/extra/v1');
        $php = [self::LIVE . '/includes/orders.php', self::LIVE . '/store.php'];
        self::assertSame([...$php, ...$php], $GLOBALS['ghpd_test']['forgotten'], 'compiled code is forgotten after the way back too');
    }

    public function test_a_failed_first_deploy_leaves_no_folder(): void {
        $extra = ['repo_path' => 'extra', 'wp_path' => 'plugins/extra', 'required' => true];
        self::github(self::under('extra', ['extra.php' => "<?php\n/* Plugin Name: Extra */\n"]) + self::under('plugin/store', self::plugin('2.0', ['store.php' => "<?php\n/* Plugin Name: Store */\nif (\n"])));

        self::assertFalse(self::deploy([$extra, self::MAPPING])['success']);
        self::assertDirectoryDoesNotExist(WP_PLUGIN_DIR . '/extra');

        self::github(self::under('extra', ['extra.php' => "<?php\n/* Plugin Name: Extra */\n"]) + self::under('plugin/store', self::plugin('2.0')));
        self::make_fail('move', 0, static fn($from) => $from === self::LIVE);
        self::assertFalse(self::deploy([$extra, self::MAPPING])['success']);
        self::assertDirectoryDoesNotExist(WP_PLUGIN_DIR . '/extra');
        self::assert_live('1.0');
    }
}
