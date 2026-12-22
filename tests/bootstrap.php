<?php
/**
 * Stand-ins for the few WordPress functions this plugin uses, on real folders of this disk.
 *
 * The file functions follow the code of WordPress 6.5+ (WP_Filesystem_Direct, copy_dir(),
 * unzip_file()). There is no database: options live in one file, so that a second PHP
 * process sees them too. GitHub is a zip file made by the test. Nothing uses the network.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit;
}

// A second process (tests/child.php) works on the folders of the test that started it.
define('GHPD_TEST_ROOT', getenv('GHPD_TEST_ROOT') ?: str_replace('\\', '/', (string) realpath(sys_get_temp_dir())) . '/ghpd-test-' . getmypid());
define('ABSPATH', GHPD_TEST_ROOT . '/site/');
define('WP_CONTENT_DIR', GHPD_TEST_ROOT . '/site/wp-content');
define('WP_PLUGIN_DIR', WP_CONTENT_DIR . '/plugins');
define('MINUTE_IN_SECONDS', 60);
define('HOUR_IN_SECONDS', 3600);
define('FS_CHMOD_FILE', 0644);
define('FS_CHMOD_DIR', 0755);

final class WP_Error {
    public function __construct(private string $code = '', private string $message = '', private mixed $data = null) {}
    public function get_error_message(): string { return $this->message; }
}

/** WP_Filesystem_Direct, plus one hook to make a single action fail the way a real disk can. */
final class Fake_Filesystem {

    /** @var callable|null fn(string $action, string ...$paths): ?bool — null means "do it for real" */
    public $before = null;

    private function interrupted(string $action, string ...$paths): ?bool {
        return $this->before ? ($this->before)($action, ...$paths) : null;
    }

    public function exists($path) { return file_exists($path); }
    public function is_file($path) { return @is_file($path); }
    public function is_dir($path) { return @is_dir($path); }

    public function copy($source, $destination, $overwrite = false, $mode = false) {
        $forced = $this->interrupted('copy', $source, $destination);
        if ($forced !== null) {
            return $forced;
        }
        if (!$overwrite && $this->exists($destination)) {
            return false;
        }
        $result = copy($source, $destination);
        if ($mode) {
            chmod($destination, $mode);
        }
        return $result;
    }

    public function move($source, $destination, $overwrite = false) {
        $forced = $this->interrupted('move', $source, $destination);
        if ($forced !== null) {
            return $forced;
        }
        if (!$overwrite && $this->exists($destination)) {
            return false;
        }
        $done = @rename($source, $destination);
        $this->interrupted('moved', $source, $destination);
        return $done;
    }

    public function mkdir($path) {
        $forced = $this->interrupted('mkdir', $path);
        return $forced ?? @mkdir($path);
    }

    public function chmod($path, $mode) { return @chmod($path, $mode); }

    public function put_contents($path, $contents) {
        $forced = $this->interrupted('put', $path);
        return $forced ?? file_put_contents($path, $contents) === strlen($contents);
    }

    public function delete($file, $recursive = false, $type = false) {
        if (empty($file)) {
            return false;
        }
        $file = str_replace('\\', '/', $file);
        if ('f' === $type || $this->is_file($file)) {
            $this->interrupted('unlink', $file);
            return @unlink($file);
        }
        if (!$recursive && $this->is_dir($file)) {
            return @rmdir($file);
        }
        $file   = trailingslashit($file);
        $result = true;
        foreach ($this->dirlist($file) ?: [] as $name => $info) {
            $result = $this->delete($file . $name, $recursive, $info['type']) && $result;
        }
        if (file_exists($file) && !@rmdir($file)) {
            $result = false;
        }
        return $result;
    }

    public function dirlist($path) {
        if (!$this->is_dir($path)) {
            return false;
        }
        $list = [];
        foreach (scandir($path) as $name) {
            if ($name !== '.' && $name !== '..') {
                $list[$name] = ['type' => is_dir(trailingslashit($path) . $name) ? 'd' : 'f'];
            }
        }
        return $list;
    }
}

function WP_Filesystem() {
    $GLOBALS['wp_filesystem'] ??= new Fake_Filesystem();
    return true;
}

function copy_dir($from, $to, $skip_list = []) {
    global $wp_filesystem;
    $dirlist = $wp_filesystem->dirlist($from);
    if (false === $dirlist) {
        return new WP_Error('dirlist_failed_copy_dir', 'Directory listing failed.', basename($from));
    }
    $from = trailingslashit($from);
    $to   = trailingslashit($to);
    if (!$wp_filesystem->exists($to) && !$wp_filesystem->mkdir($to)) {
        return new WP_Error('mkdir_destination_failed_copy_dir', 'Could not create the destination directory.', basename($to));
    }
    foreach ($dirlist as $filename => $info) {
        $filename = (string) $filename;
        if ('f' === $info['type']) {
            if (!$wp_filesystem->copy($from . $filename, $to . $filename, true, FS_CHMOD_FILE)
                && !$wp_filesystem->copy($from . $filename, $to . $filename, true, FS_CHMOD_FILE)) {
                return new WP_Error('copy_failed_copy_dir', 'Could not copy file.', $to . $filename);
            }
        } else {
            if (!$wp_filesystem->is_dir($to . $filename) && !$wp_filesystem->mkdir($to . $filename)) {
                return new WP_Error('mkdir_failed_copy_dir', 'Could not create directory.', $to . $filename);
            }
            $result = copy_dir($from . $filename, $to . $filename);
            if (is_wp_error($result)) {
                return $result;
            }
        }
    }
    return true;
}

function unzip_file($file, $to) {
    global $wp_filesystem;
    $zip = new ZipArchive();
    if (true !== $zip->open($file, ZipArchive::CHECKCONS)) {
        return new WP_Error('incompatible_archive', 'Incompatible Archive.');
    }
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $name = $zip->getNameIndex($i);
        if (str_ends_with($name, '/')) {
            wp_mkdir_p(trailingslashit($to) . $name);
            continue;
        }
        wp_mkdir_p(dirname(trailingslashit($to) . $name));
        if (!$wp_filesystem->put_contents(trailingslashit($to) . $name, $zip->getFromIndex($i))) {
            $zip->close();
            return new WP_Error('copy_failed_ziparchive', 'Could not copy file.', $name);
        }
    }
    $zip->close();
    return true;
}

function wp_mkdir_p($target) {
    $forced = isset($GLOBALS['wp_filesystem']->before) ? ($GLOBALS['wp_filesystem']->before)('mkdir', $target) : null;
    return $forced ?? (is_dir($target) || @mkdir($target, 0755, true));
}

function wp_opcache_invalidate($file, $force = false) { $GLOBALS['ghpd_test']['forgotten'][] = $file; return true; }

function trailingslashit($value) { return untrailingslashit($value) . '/'; }
function untrailingslashit($value) { return rtrim($value, '/\\'); }
function wp_normalize_path($path) { return ucfirst((string) preg_replace('|(?<=.)/+|', '/', str_replace('\\', '/', $path))); }
function wp_upload_dir() { return ['basedir' => WP_CONTENT_DIR . '/uploads']; }
function wp_generate_password($length = 12, $special = true) { return substr(bin2hex(random_bytes($length)), 0, $length); }
function current_time($type) { return gmdate('Y-m-d H:i:s'); }
function is_wp_error($thing) { return $thing instanceof WP_Error; }
function is_multisite() { return false; }
function is_admin() { return false; }
function wp_salt($scheme = 'auth') { return 'test-salt'; }
function sanitize_text_field($value) { return trim(strip_tags((string) $value)); }
function plugin_dir_path($file) { return trailingslashit(dirname($file)); }
function plugin_dir_url($file) { return 'http://store.test/'; }
function register_activation_hook($file, $callback) {}
function add_action($hook, $callback, $priority = 10, $args = 1) { $GLOBALS['ghpd_test']['actions'][$hook][] = $callback; }

function ghpd_test_options(?array $write = null): array {
    $file = GHPD_TEST_ROOT . '/options.ser';
    if ($write !== null) {
        file_put_contents($file, serialize($write), LOCK_EX);
        return $write;
    }
    return is_file($file) ? unserialize((string) file_get_contents($file)) : [];
}
// Like WordPress: every option is read once per process and then comes from the cache.
function get_option($key, $default = false) {
    $GLOBALS['ghpd_test']['cache'] ??= ghpd_test_options();
    return $GLOBALS['ghpd_test']['cache'][$key] ?? $default;
}
function update_option($key, $value, $autoload = null) {
    ghpd_test_options([$key => $value] + ghpd_test_options());
    if (isset($GLOBALS['ghpd_test']['cache'])) {
        $GLOBALS['ghpd_test']['cache'][$key] = $value;
    }
    return true;
}
function wp_cache_delete($key, $group = '') { unset($GLOBALS['ghpd_test']['cache']); return true; }
function get_transient($key) { return get_option('_transient_' . $key); }
function set_transient($key, $value, $ttl = 0) { return update_option('_transient_' . $key, $value); }
function delete_transient($key) { return update_option('_transient_' . $key, false); }
function wp_next_scheduled($hook, $args = []) { return $GLOBALS['ghpd_test']['events'][$hook . serialize($args)] ?? false; }
function wp_schedule_single_event($time, $hook, $args = []) { $GLOBALS['ghpd_test']['events'][$hook . serialize($args)] = $time; return true; }

/** GitHub: the zip of the test for the zipball address, a commit for the commits address. */
function wp_remote_get($url, $args = []) {
    if (str_contains($url, '/zipball/')) {
        copy(GHPD_TEST_ROOT . '/github.zip', $args['filename']);
        if (isset($GLOBALS['ghpd_test']['on_download'])) {
            ($GLOBALS['ghpd_test']['on_download'])();
        }
        return ['code' => 200, 'body' => ''];
    }
    return ['code' => 200, 'body' => json_encode(['sha' => str_repeat('a', 40), 'commit' => ['message' => 'Test', 'author' => ['name' => 'T', 'date' => 'd']]])];
}
function wp_remote_retrieve_response_code($response) { return $response['code']; }
function wp_remote_retrieve_body($response) { return $response['body']; }
function wp_remote_retrieve_header($response, $header) { return ''; }

require_once dirname(__DIR__) . '/gh-pull-deploy.php';
if (class_exists(PHPUnit\Framework\TestCase::class)) {
    require_once __DIR__ . '/class-deploy-test-case.php';
}
