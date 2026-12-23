<?php
/**
 * A small site on disk and a "GitHub" zip for every test.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit;
}

abstract class GHPD_Deploy_Test_Case extends PHPUnit\Framework\TestCase {

    protected const LIVE = WP_PLUGIN_DIR . '/store';
    protected const WORK = WP_PLUGIN_DIR . '/.ghpd/store';
    protected const MAPPING = ['repo_path' => 'plugin/store', 'wp_path' => 'plugins/store', 'required' => true];

    protected function setUp(): void {
        // A virus scanner can hold a file of the test before for a moment.
        for ($i = 0; $i < 100 && file_exists(GHPD_TEST_ROOT); $i++) {
            self::wipe(GHPD_TEST_ROOT);
            clearstatcache(true);
            usleep($i * 1000);
        }
        mkdir(WP_PLUGIN_DIR, 0755, true);
        mkdir(WP_CONTENT_DIR . '/uploads');
        mkdir(WP_CONTENT_DIR . '/themes');
        $GLOBALS['wp_filesystem'] = new Fake_Filesystem();
        $GLOBALS['wpdb']          = new Fake_Wpdb();
        $GLOBALS['ghpd_test']     = ['events' => [], 'forgotten' => [], 'actions' => $GLOBALS['ghpd_test']['actions'] ?? []];
    }

    protected function tearDown(): void {
        $GLOBALS['wp_filesystem']->before = null;
        self::wipe(GHPD_TEST_ROOT);
    }

    /** The files of one version of the test plugin. */
    protected static function plugin(string $version, array $more = []): array {
        return array_filter($more + [
            'store.php'            => "<?php\n/**\n * Plugin Name: Store\n * Version: {$version}\n */\nreturn '{$version}';\n",
            'includes/orders.php'  => "<?php\n// orders {$version}\n",
            'admin/app.js'         => str_repeat("/* {$version} */", 20),
            'admin/.vite/map.json' => "{\"v\":\"{$version}\"}",
            'only-' . $version . '.txt' => $version,
        ], 'is_string');
    }

    /** What GitHub serves next. Keys are paths in the repository. */
    protected static function github(array $files): void {
        $zip = new ZipArchive();
        $zip->open(GHPD_TEST_ROOT . '/github.zip', ZipArchive::CREATE | ZipArchive::OVERWRITE);
        // Real zipballs hold other files too, and the plugin refuses a zip below 1000 bytes.
        foreach ($files + ['README.md' => bin2hex(random_bytes(2000))] as $path => $content) {
            $zip->addFromString("owner-repo-abc1234/{$path}", $content);
        }
        $zip->close();
    }

    protected static function under(string $folder, array $files): array {
        return array_combine(array_map(static fn($path) => "{$folder}/{$path}", array_keys($files)), $files);
    }

    protected static function github_plugin(string $version, array $more = []): void {
        self::github(self::under('plugin/store', self::plugin($version, $more)));
    }

    protected static function put(string $dir, array $files): void {
        foreach ($files as $path => $content) {
            if (!is_dir(dirname("{$dir}/{$path}"))) {
                mkdir(dirname("{$dir}/{$path}"), 0755, true);
            }
            file_put_contents("{$dir}/{$path}", $content);
        }
    }

    protected static function deploy(?array $mappings = null, bool $allow_delete_first = false): array {
        // Made here, so that no string in this repository looks like a key.
        $token = 'ghp' . '_' . str_repeat('x', 30);
        return (new GHPullDeploy_Deployer())->deploy('owner/repo', 'main', $token, $mappings ?? [self::MAPPING], '', $allow_delete_first);
    }

    /** Every file below a folder with its content. */
    protected static function snapshot(string $dir): array {
        clearstatcache(true);
        $files = [];
        foreach (is_dir($dir) ? new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) : [] as $file) {
            $files[substr(str_replace('\\', '/', $file->getPathname()), strlen($dir) + 1)] = (string) file_get_contents($file->getPathname());
        }
        ksort($files);
        return $files;
    }

    protected static function sorted(array $files): array {
        ksort($files);
        return $files;
    }

    protected static function assert_live(string $version, array $more = []): void {
        self::assertSame(self::sorted(self::plugin($version, $more)), self::snapshot(self::LIVE), "live folder is not version {$version}");
    }

    /** @return string[] names in the work folder that start with one of the kinds */
    protected static function work(string $kinds = 'new|old|kept', string $dir = self::WORK): array {
        clearstatcache(true);
        return array_values(preg_grep("#^({$kinds})-#", is_dir($dir) ? scandir($dir) : []));
    }

    protected static function assert_no_leftovers(): void {
        self::assertSame([], self::work('new|old'), 'staging or old folders are left');
        self::assertSame([], glob(WP_CONTENT_DIR . '/uploads/ghpd-tmp-*'), 'a download folder is left');
        self::assertSame([], get_option(GHPD_SWAP_KEY), 'a folder is still on the watch list');
    }

    protected static function assert_log(string $needle, array $result): void {
        self::assertStringContainsString($needle, implode("\n", $result['log']));
    }

    /** Make the n-th action of a kind fail (0 = every one). */
    protected static function make_fail(string $action, int $nth, ?callable $when = null, ?callable $instead = null): void {
        $count = 0;
        $GLOBALS['wp_filesystem']->before = static function (string $did, string ...$paths) use ($action, $nth, $when, $instead, &$count): ?bool {
            if ($did !== $action || ($when && !$when(...$paths))) {
                return null;
            }
            $count++;
            if ($nth !== 0 && $count !== $nth) {
                return null;
            }
            return $instead ? $instead(...$paths) : false;
        };
    }

    /** Start a deploy in a second PHP process and wait until it stands still at $stop_at. */
    protected static function start_child(string $stop_at, ?array $mappings = null): mixed {
        $env   = ['GHPD_TEST_ROOT' => GHPD_TEST_ROOT, 'GHPD_STOP_AT' => $stop_at, 'GHPD_MAPPINGS' => json_encode($mappings ?? [self::MAPPING])] + getenv();
        $child = proc_open([PHP_BINARY, __DIR__ . '/child.php'], [0 => ['pipe', 'r'], 1 => ['file', GHPD_TEST_ROOT . '/child.log', 'w'], 2 => ['file', GHPD_TEST_ROOT . '/child.err', 'w']], $pipes, null, $env);
        $until = microtime(true) + 120;
        while (!is_file(GHPD_TEST_ROOT . '/child-stopped')) {
            if (microtime(true) > $until || !proc_get_status($child)['running']) {
                self::fail('The second process did not reach the point ' . $stop_at . "\n"
                    . file_get_contents(GHPD_TEST_ROOT . '/child.log') . file_get_contents(GHPD_TEST_ROOT . '/child.err'));
            }
            usleep(20000);
        }
        self::new_request();
        return $child;
    }

    /** Wait until it has ended by itself. */
    protected static function wait_for(mixed $child): void {
        while (proc_get_status($child)['running']) {
            usleep(10000);
        }
        proc_close($child);
        self::new_request();
    }

    /** Kill it the hard way: no catch, no finally, no shutdown function. */
    protected static function kill(mixed $child): void {
        proc_terminate($child, 9);
        self::wait_for($child);
    }

    /** What follows runs as if it were another request: it reads the options again. */
    protected static function new_request(): void {
        unset($GLOBALS['ghpd_test']['cache']);
    }

    /** A link, or on Windows a junction when this user may not create links. */
    protected static function link_folder(string $target, string $link): void {
        if (@symlink($target, $link)) {
            return;
        }
        exec('cmd /c mklink /J "' . str_replace('/', '\\', $link) . '" "' . str_replace('/', '\\', $target) . '" 2>&1', $output, $code);
        if ($code !== 0) {
            self::markTestSkipped('This user may not create links.');
        }
        clearstatcache(true);
    }

    /** A normal page request: it has no WP_Filesystem and reads the options again. */
    protected static function page_request(): void {
        $filesystem = $GLOBALS['wp_filesystem'];
        unset($GLOBALS['wp_filesystem']);
        self::new_request();
        foreach ($GLOBALS['ghpd_test']['actions']['plugins_loaded'] as $callback) {
            $callback();
        }
        $GLOBALS['wp_filesystem'] = $filesystem;
        clearstatcache(true);
    }

    /** @return string[] folders on the watch list */
    protected static function watched(): array {
        $paths = [];
        foreach ((array) get_option(GHPD_SWAP_KEY, []) as $record) {
            array_push($paths, ...array_keys($record['folders']));
        }
        return $paths;
    }

    /** @return array<int, array<string, mixed>> */
    protected static function log_rows(): array {
        return (array) get_option(GHPD_LOG_KEY, []);
    }

    private static function wipe(string $dir): void {
        // rmdir() also removes a junction, and only the junction; it fails for a folder with files.
        if (is_link($dir) || is_file($dir) || @rmdir($dir)) {
            @unlink($dir) || @rmdir($dir);
            return;
        }
        foreach (is_dir($dir) ? array_diff(scandir($dir), ['.', '..']) : [] as $name) {
            self::wipe("{$dir}/{$name}");
        }
        @rmdir($dir);
    }
}
