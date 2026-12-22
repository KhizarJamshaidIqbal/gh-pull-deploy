<?php
declare(strict_types=1);

/** One deploy with several mappings: all folders go live together, also when the run is stopped. */
final class SeveralFoldersTest extends GHPD_Deploy_Test_Case {

    private const TWO    = [self::MAPPING, ['repo_path' => 'extra', 'wp_path' => 'plugins/extra', 'required' => true]];
    private const NESTED = [self::MAPPING, ['repo_path' => 'build', 'wp_path' => 'plugins/store/build', 'required' => true]];

    private static function extra(string $version): array {
        return ['extra.php' => "<?php\n/* Plugin Name: Extra */\n// {$version}\n"];
    }

    /** Version 1.0 is live and GitHub has 2.0, for both sets of mappings. */
    protected function setUp(): void {
        parent::setUp();
        self::put(self::LIVE, self::plugin('1.0', ['build/app.js' => 'built 1.0']));
        self::put(WP_PLUGIN_DIR . '/extra', self::extra('1.0'));
        self::serve('2.0');
    }

    private static function serve(string $version): void {
        self::github(self::under('plugin/store', self::plugin($version, ['build/old-build.js' => 'x'])) + self::under('extra', self::extra($version)) + ['build/app.js' => "built {$version}"]);
    }

    /** Asserts one version in every folder of the set; "2.0" has what the repository holds. */
    private static function assert_all(string $version, array $mappings): void {
        if ($mappings === self::TWO) {
            self::assertSame(self::extra($version), self::snapshot(WP_PLUGIN_DIR . '/extra'));
            self::assert_live($version, $version === '1.0' ? ['build/app.js' => 'built 1.0'] : ['build/old-build.js' => 'x']);
            return;
        }
        self::assert_live($version, ['build/app.js' => "built {$version}"]);
    }

    /** @return array<string, array{0: array}> */
    public static function sets(): array {
        return ['side by side' => [self::TWO], 'one inside the other' => [self::NESTED]];
    }

    #[PHPUnit\Framework\Attributes\DataProvider('sets')]
    public function test_nothing_live_changes_until_every_copy_is_ready(array $mappings): void {
        $copies = 0;
        $GLOBALS['wp_filesystem']->before = static function (string $did) use ($mappings, &$copies): ?bool {
            if (in_array($did, ['copy', 'mkdir'], true)) {
                $copies++;
                self::assert_all('1.0', $mappings);
            }
            return null;
        };

        $result = self::deploy($mappings);

        self::assertTrue($result['success'], $result['message']);
        self::assertGreaterThan(5, $copies);
        self::assert_all('2.0', $mappings);
        self::assert_no_leftovers();
    }

    public function test_the_renames_of_all_folders_follow_each_other(): void {
        $actions = [];
        $GLOBALS['wp_filesystem']->before = static function (string $did, string ...$paths) use (&$actions): ?bool {
            $actions[] = $did === 'move' ? preg_replace('#-\d{14}-[0-9a-f]{8}$#', '', basename($paths[0])) : $did;
            return null;
        };

        self::deploy(self::TWO);

        $renames = array_slice($actions, (int) array_search('store', $actions, true), 11);
        self::assertSame(['store', 'new', 'extra', 'new', 'old', 'old'], array_values(array_diff($renames, ['moved', 'unlink'])));
    }

    #[PHPUnit\Framework\Attributes\DataProvider('sets')]
    public function test_killed_while_the_second_folder_is_copied(array $mappings): void {
        self::kill(self::start_child('copying-second', $mappings));
        self::assert_all('1.0', $mappings);

        self::page_request();

        self::assert_all('1.0', $mappings);
        self::assertSame([], get_option(GHPD_SWAP_KEY));
    }

    /** @return array<string, array{0: string, 1: string, 2: bool, 3: string}> */
    public static function kills(): array {
        return [
            'in the first swap'     => ['between-renames', '1.0', false, 'The former version was put back'],
            'between the two swaps' => ['after-swap', '1.0', false, 'The former version was put back'],
            'after the last swap'   => ['after-last-swap', '2.0', true, 'The new version stays'],
        ];
    }

    #[PHPUnit\Framework\Attributes\DataProvider('kills')]
    public function test_a_killed_deploy_never_leaves_a_mix(string $point, string $version, bool $success, string $message): void {
        self::kill(self::start_child($point, self::TWO));

        self::page_request();

        self::assert_all($version, self::TWO);
        self::assertSame([], get_option(GHPD_SWAP_KEY));
        self::assertSame([], self::work('old'));
        self::assertCount(1, self::log_rows());
        self::assertSame($success, self::log_rows()[0]['success']);
        self::assertStringContainsString($message, self::log_rows()[0]['message']);
        self::assertSame(!$success, wp_next_scheduled('ghpd_run_webhook_deploy', ['abc', true]) !== false);

        self::page_request();
        self::assertCount(1, self::log_rows(), 'logged once');
    }

    public function test_killed_between_the_swaps_of_a_first_deploy_removes_the_new_folder_again(): void {
        rename(self::LIVE, WP_CONTENT_DIR . '/away');

        self::kill(self::start_child('after-swap', self::TWO));
        self::assertDirectoryExists(self::LIVE);
        self::page_request();

        self::assertDirectoryDoesNotExist(self::LIVE);
        self::assertSame(self::extra('1.0'), self::snapshot(WP_PLUGIN_DIR . '/extra'));
    }

    public function test_when_php_stops_in_the_clean_up_every_folder_stays_new_and_the_log_says_so(): void {
        self::assertTrue(self::deploy(self::TWO)['success']);
        self::serve('3.0');

        self::wait_for(self::start_child('exit-cleaning', self::TWO));

        self::assert_all('3.0', self::TWO);
        self::assertSame([], get_option(GHPD_SWAP_KEY));
        self::assertSame([], glob(WP_CONTENT_DIR . '/uploads/ghpd-tmp-*'));
        self::assertTrue(self::log_rows()[0]['success']);
        self::assertStringContainsString('The new version is live', self::log_rows()[0]['message']);
    }

    public function test_killed_in_the_clean_up_every_folder_stays_new(): void {
        self::assertTrue(self::deploy(self::TWO)['success']);
        self::serve('3.0');

        self::kill(self::start_child('cleaning', self::TWO));
        self::page_request();

        self::assert_all('3.0', self::TWO);
        self::assertTrue(self::log_rows()[0]['success']);
        self::assertFalse(wp_next_scheduled('ghpd_run_webhook_deploy', ['abc', true]));
    }

    public function test_an_inner_folder_is_swapped_alone_when_the_outer_source_is_absent(): void {
        self::github(['build/app.js' => 'built 2.0']);

        $result = self::deploy([['repo_path' => 'gone', 'required' => false] + self::MAPPING, self::NESTED[1]]);

        self::assertTrue($result['success'], $result['message']);
        self::assert_live('1.0', ['build/app.js' => 'built 2.0']);
        self::assert_no_leftovers();
    }

    public function test_the_old_way_puts_the_inner_folder_in_as_well(): void {
        self::make_fail('move', 0);

        $result = self::deploy(self::NESTED, true);

        self::assertTrue($result['success'], $result['message']);
        self::assert_all('2.0', self::NESTED);
        self::assert_no_leftovers();
    }

    public function test_a_stop_in_the_old_way_is_logged_and_not_called_a_success(): void {
        mkdir(self::WORK, 0755, true);
        update_option(GHPD_SWAP_KEY, ['20260101000000-0123abcd' => [
            'state' => 'delete-first', 'repo' => 'o/r', 'folders' => ['plugins/store' => ['plugins/store', null]],
        ]]);

        self::page_request();

        self::assertSame([], get_option(GHPD_SWAP_KEY));
        self::assertFalse(self::log_rows()[0]['success']);
        self::assertStringContainsString('may be incomplete', self::log_rows()[0]['message']);
    }

    /** flock() can be switched off in php.ini. 0.6.0 did not need it. */
    public function test_a_host_without_flock_still_deploys(): void {
        $env    = ['GHPD_TEST_ROOT' => GHPD_TEST_ROOT, 'GHPD_STOP_AT' => 'copying-second', 'GHPD_MAPPINGS' => json_encode([self::MAPPING])] + getenv();
        $child  = proc_open([PHP_BINARY, '-d', 'disable_functions=flock', __DIR__ . '/child.php'], [1 => ['pipe', 'w']], $pipes, null, $env);
        $output = stream_get_contents($pipes[1]);
        proc_close($child);

        self::assertTrue(json_decode($output, true)['success'] ?? false, $output);
        self::assert_live('2.0', ['build/old-build.js' => 'x']);
    }
}
