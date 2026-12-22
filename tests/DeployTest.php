<?php
declare(strict_types=1);

/** Deploys that work, and new versions that must be refused. */
final class DeployTest extends GHPD_Deploy_Test_Case {

    public function test_first_deploy_of_a_new_plugin(): void {
        self::github_plugin('1.0');

        $result = self::deploy();

        self::assertTrue($result['success'], $result['message']);
        self::assertSame('Deploy complete (1 synced, 0 skipped).', $result['message']);
        self::assertFalse($result['busy']);
        self::assertSame(str_repeat('a', 40), $result['commit_sha']);
        self::assert_live('1.0');
        self::assertSame([], self::work(), 'nothing was live before, so nothing is kept');
        self::assert_no_leftovers();
    }

    public function test_the_live_folder_is_complete_during_the_whole_copy(): void {
        self::put(self::LIVE, self::plugin('1.0'));
        self::github_plugin('2.0');
        $actions = [];
        $GLOBALS['wp_filesystem']->before = static function (string $did, string ...$paths) use (&$actions): ?bool {
            if (in_array($did, ['copy', 'mkdir', 'put'], true)) {
                self::assert_live('1.0');
                self::assertStringNotContainsString('/plugins/store', $paths[1] ?? $paths[0], 'written in the live folder');
            }
            $actions[] = $did;
            return null;
        };

        $result = self::deploy();

        self::assertTrue($result['success'], $result['message']);
        self::assertContains('copy', $actions);
        self::assert_live('2.0');
        self::assert_no_leftovers();
    }

    public function test_only_two_renames_put_the_new_version_live(): void {
        self::put(self::LIVE, self::plugin('1.0'));
        self::github_plugin('2.0');
        $moves = [];
        $GLOBALS['wp_filesystem']->before = static function (string $did, string ...$paths) use (&$moves): ?bool {
            if ($did === 'move') {
                $moves[] = preg_replace('#-\d{14}-[0-9a-f]{8}$#', '', basename($paths[0])) . ' > '
                    . preg_replace('#-\d{14}-[0-9a-f]{8}$#', '', basename($paths[1]));
            }
            return null;
        };

        self::deploy();

        self::assertSame(['store > old', 'new > store', 'old > kept'], $moves);
    }

    public function test_the_release_before_is_kept_and_only_that_one(): void {
        foreach (['1.0', '2.0', '3.0'] as $version) {
            self::github_plugin($version);
            self::assertTrue(self::deploy()['success']);
        }

        self::assert_live('3.0');
        self::assertCount(1, self::work('kept'));
        self::assertSame(self::sorted(self::plugin('2.0')), self::snapshot(self::WORK . '/' . self::work('kept')[0]));
        self::assert_no_leftovers();
    }

    public function test_wordpress_does_not_see_the_work_folder_and_the_web_server_keeps_it_closed(): void {
        self::put(self::LIVE, self::plugin('1.0'));
        self::github_plugin('2.0');

        self::deploy();

        // get_plugins() and search_theme_directories() skip every name that starts with a dot.
        $visible = array_values(array_filter(scandir(WP_PLUGIN_DIR), static fn($name) => $name[0] !== '.'));
        self::assertSame(['store'], $visible);
        self::assertStringContainsString('denied', (string) file_get_contents(WP_PLUGIN_DIR . '/.ghpd/.htaccess'));
        self::assertFileDoesNotExist(self::LIVE . '/.htaccess');
    }

    public function test_the_server_forgets_the_compiled_code_of_the_live_path(): void {
        self::put(self::LIVE, self::plugin('1.0'));
        self::github_plugin('2.0');

        self::deploy();

        self::assertSame(
            [self::LIVE . '/includes/orders.php', self::LIVE . '/store.php'],
            $GLOBALS['ghpd_test']['forgotten'],
            'every PHP file once, and the main file last'
        );
    }

    public function test_themes_and_plain_folders_work_as_before(): void {
        self::put(WP_CONTENT_DIR . '/themes/shop', ['style.css' => 'old', 'functions.php' => "<?php\n"]);
        self::put(WP_CONTENT_DIR . '/languages', ['a.txt' => 'old']);
        self::github([
            'theme/style.css'     => '/* Theme Name: Shop */',
            'theme/functions.php' => "<?php\n// new\n",
            'lang/deep/b.txt'     => 'new',
        ]);

        $result = self::deploy([
            ['repo_path' => 'theme', 'wp_path' => 'themes/shop', 'required' => true],
            ['repo_path' => '/lang', 'wp_path' => '/languages/', 'required' => true],
        ]);

        self::assertTrue($result['success'], $result['message']);
        self::assertSame(['functions.php' => "<?php\n// new\n", 'style.css' => '/* Theme Name: Shop */'], self::snapshot(WP_CONTENT_DIR . '/themes/shop'));
        self::assertSame(['deep/b.txt' => 'new'], self::snapshot(WP_CONTENT_DIR . '/languages'));
    }

    public function test_a_folder_inside_another_mapped_folder_works_on_first_and_later_deploys(): void {
        $mappings = [self::MAPPING, ['repo_path' => 'build', 'wp_path' => 'plugins/store/build', 'required' => true]];
        foreach (['1.0', '2.0', '3.0'] as $version) {
            self::github(self::under('plugin/store', self::plugin($version)) + ['build/app.js' => "built {$version}"]);

            $result = self::deploy($mappings);

            self::assertTrue($result['success'], $result['message']);
            self::assert_live($version, ['build/app.js' => "built {$version}"]);
            self::assert_no_leftovers();
        }
    }

    public function test_two_sources_for_one_folder_leave_the_last_one_live_as_before(): void {
        self::put(self::LIVE, self::plugin('1.0'));
        self::github(self::under('a', self::plugin('2.0')) + self::under('b', self::plugin('3.0')));

        $result = self::deploy([
            ['repo_path' => 'a', 'wp_path' => 'plugins/store', 'required' => true],
            ['repo_path' => 'b', 'wp_path' => 'plugins/store', 'required' => true],
        ]);

        self::assertTrue($result['success'], $result['message']);
        self::assert_live('3.0');
    }

    public function test_a_plugin_folder_without_a_plugin_header_still_deploys_with_a_note(): void {
        self::github(['lib/readme.txt' => 'shared files']);

        $result = self::deploy([['repo_path' => 'lib', 'wp_path' => 'plugins/lib', 'required' => true]]);

        self::assertTrue($result['success'], $result['message']);
        self::assert_log('no PHP file with a "Plugin Name" header', $result);
    }

    /** @return array<string, array{0: array<string, mixed>, 1: string}> changes to version 2.0, and what the log must say */
    public static function bad_versions(): array {
        return [
            'main file missing'       => [['store.php' => null], 'main plugin file store.php of the active plugin is missing'],
            'main file has new name'  => [['store.php' => null, 'shop.php' => "<?php\n/* Plugin Name: Store */\n"], 'main plugin file store.php of the active plugin is missing'],
            'main file is empty'      => [['store.php' => ''], 'main plugin file store.php of the active plugin is missing'],
            'main file does not parse' => [['store.php' => "<?php\n/* Plugin Name: Store */\nfunction ( {\n"], 'store.php is not valid PHP'],
            'another file does not parse' => [['includes/orders.php' => "<?php\nfunction ( {\n"], 'includes/orders.php is not valid PHP'],
            'main file is cut off'    => [['store.php' => "<?php\n/* Plugin Name: Store */\nif (true) {\n"], 'store.php is not valid PHP'],
        ];
    }

    #[PHPUnit\Framework\Attributes\DataProvider('bad_versions')]
    public function test_a_bad_version_is_refused_and_the_live_folder_stays(array $change, string $reason): void {
        update_option('active_plugins', ['other/other.php', 'store/store.php']);
        self::put(self::LIVE, self::plugin('1.0'));
        self::github_plugin('2.0', $change);

        // The setting for hosts without rename must not open a way around the check.
        foreach ([false, true] as $allow_delete_first) {
            $result = self::deploy(null, $allow_delete_first);

            self::assertFalse($result['success']);
            self::assertStringContainsString($reason, $result['message']);
            self::assert_live('1.0');
            self::assert_no_leftovers();
        }
    }

    public function test_a_file_that_is_live_already_or_belongs_to_a_library_is_not_parsed(): void {
        $odd = "<?php\nfunction ( {\n";
        self::put(self::LIVE, self::plugin('1.0', ['includes/template.php' => $odd]));
        self::github_plugin('2.0', ['includes/template.php' => $odd, 'vendor/x/php99.php' => $odd, 'tests/broken.php' => $odd]);

        $result = self::deploy();

        self::assertTrue($result['success'], $result['message']);
    }

    public function test_file_names_that_look_like_numbers_are_compared_right(): void {
        self::assertNull(GHPullDeploy_Swap::difference(['10' => 1, '1a' => 2, '2' => 3], ['2' => 3, '10' => 1, '1a' => 2]));

        self::github_plugin('2.0', ['10' => 'a', '1a' => 'b', '2' => 'c', '1e3' => 'd', '1000.0' => 'e']);
        $result = self::deploy();
        self::assertTrue($result['success'], $result['message']);
    }

    public function test_a_plugin_that_is_not_active_may_rename_its_main_file(): void {
        self::put(self::LIVE, self::plugin('1.0'));
        self::github_plugin('2.0', ['store.php' => null, 'shop.php' => "<?php\n/* Plugin Name: Store */\n"]);

        self::assertTrue(self::deploy()['success']);
        self::assertFileExists(self::LIVE . '/shop.php');
    }

    public function test_a_theme_without_its_stylesheet_or_with_broken_functions_is_refused(): void {
        $theme   = ['style.css' => 'live', 'functions.php' => "<?php\n"];
        $mapping = [['repo_path' => 'theme', 'wp_path' => 'themes/shop', 'required' => true]];
        self::put(WP_CONTENT_DIR . '/themes/shop', $theme);

        self::github(['theme/index.php' => "<?php\n"]);
        self::assertStringContainsString('style.css of the theme is missing', self::deploy($mapping)['message']);

        self::github(['theme/style.css' => 'x', 'theme/functions.php' => "<?php\nfoo(\n"]);
        self::assertStringContainsString('functions.php is not valid PHP', self::deploy($mapping)['message']);

        self::assertSame(self::sorted($theme), self::snapshot(WP_CONTENT_DIR . '/themes/shop'));
    }

    public function test_a_required_source_that_is_not_in_the_zip_stops_before_any_folder_changes(): void {
        self::put(self::LIVE, self::plugin('1.0'));
        self::github_plugin('2.0');

        $result = self::deploy([self::MAPPING, ['repo_path' => 'plugin/gone', 'wp_path' => 'plugins/gone', 'required' => true]]);

        self::assertFalse($result['success']);
        self::assertStringContainsString('required source missing in repo: plugin/gone', $result['message']);
        self::assert_live('1.0');
        self::assertDirectoryDoesNotExist(WP_PLUGIN_DIR . '/gone');
        self::assert_no_leftovers();
    }

    public function test_an_optional_source_that_is_not_in_the_zip_is_skipped(): void {
        self::put(self::LIVE, self::plugin('1.0'));
        self::put(WP_PLUGIN_DIR . '/gone', ['stays.txt' => 'x']);
        self::github_plugin('2.0');

        $result = self::deploy([['repo_path' => 'plugin/gone', 'wp_path' => 'plugins/gone', 'required' => false], self::MAPPING]);

        self::assertSame('Deploy complete (1 synced, 1 skipped).', $result['message']);
        self::assert_live('2.0');
        self::assertSame(['stays.txt' => 'x'], self::snapshot(WP_PLUGIN_DIR . '/gone'));
    }

    public function test_paths_outside_wp_content_are_refused_before_the_download(): void {
        self::github_plugin('2.0');
        $GLOBALS['ghpd_test']['on_download'] = static fn() => self::fail('downloaded');

        foreach (['../store', 'plugins/../../store'] as $path) {
            $result = self::deploy([['wp_path' => $path] + self::MAPPING]);
            self::assertStringContainsString('path traversal', $result['message']);
        }
        unset($GLOBALS['ghpd_test']['on_download']);
        self::assertStringContainsString('dest path safety check failed', self::deploy([['wp_path' => 'nowhere/store'] + self::MAPPING])['message']);
    }
}
