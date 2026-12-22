<?php
/**
 * GH Pull Deploy — safe replacement of one live folder.
 *
 * The new version is copied next to the live folder, checked there, and put in
 * place with two renames. The live folder is not touched before that.
 *
 * Everything this class creates sits in one work folder beside the live one:
 *
 *   plugins/my-plugin                    the live folder
 *   plugins/.ghpd/my-plugin/lock         held while a deploy runs; freed by the system when PHP dies
 *   plugins/.ghpd/my-plugin/new-<run>    the copy being made
 *   plugins/.ghpd/my-plugin/old-<run>    the former live folder, while the swap is not confirmed
 *   plugins/.ghpd/my-plugin/kept-<run>   the release before, kept until the next deploy succeeded
 *
 * The names are the only record that is needed: an "old-" folder without a live
 * folder means that a run was stopped between the two renames. WordPress skips
 * names that start with a dot when it looks for plugins and themes.
 *
 * @package gh-pull-deploy
 */

if (!defined('ABSPATH')) {
    exit;
}

/** This host (or this folder) does not allow a swap. The live folder is as it was. */
class GHPullDeploy_Swap_Not_Possible extends Exception {}

/** Another deploy holds the same folder. Nothing was changed. */
class GHPullDeploy_Busy extends Exception {}

final class GHPullDeploy_Swap {

    /** The only names this class ever deletes, and only directly inside its own work folder. */
    private const OWN_NAME = '#^(new|old|kept)-(\d{14})-[0-9a-f]{8}$#';

    /** Without a working lock, a leftover younger than this may belong to a running deploy. */
    private const UNLOCKED_LEFTOVER_AGE = 3600;

    private string $dest;
    private string $base;
    private string $work;
    private string $new;
    private string $old;
    private string $kept;

    /** @var resource|null */
    private $lock = null;

    /** @var array<string, int> relative path => size, of the checked copy */
    private array $files = [];

    /** True from the first rename until the swap is confirmed or undone. */
    private bool $moving = false;

    /**
     * @param string $dest  Full path of the live folder.
     * @param string $outer When $dest lies inside another folder that the same deploy replaces: that
     *                      folder. The work folder then sits beside it, and never inside a live folder.
     */
    public function __construct(string $dest, string $outer = '') {
        $this->dest = untrailingslashit($dest);
        $this->base = dirname(untrailingslashit($outer !== '' ? $outer : $dest));
        $this->work = $this->base . '/.ghpd/' . str_replace('/', '~', substr($this->dest, strlen($this->base) + 1));
        $run        = gmdate('YmdHis') . '-' . bin2hex(random_bytes(4));
        $this->new  = $this->work . '/new-' . $run;
        $this->old  = $this->work . '/old-' . $run;
        $this->kept = $this->work . '/kept-' . $run;
    }

    /* ═══════════════════ One deploy at a time ═══════════════════ */

    /**
     * Take the lock of this folder without waiting.
     *
     * @return string "held", "busy" (another deploy has it) or "none" (this host cannot lock)
     */
    public function lock(): string {
        if (!$this->make_work_dir()) {
            return 'none';
        }
        $handle = @fopen($this->work . '/lock', 'c');
        if (!$handle) {
            return 'none';
        }
        $would_block = 0;
        if (flock($handle, LOCK_EX | LOCK_NB, $would_block)) {
            $this->lock = $handle;
            return 'held';
        }
        fclose($handle);
        return $would_block ? 'busy' : 'none';
    }

    /** The lock file itself stays: removing it would let two deploys lock two different files. */
    public function unlock(): void {
        if ($this->lock) {
            flock($this->lock, LOCK_UN);
            fclose($this->lock);
            $this->lock = null;
        }
    }

    /* ═══════════════════ After a run that was stopped ═══════════════════ */

    /**
     * Put the former folder back when a run was stopped between the two renames.
     * Renames only, so it is cheap enough for a normal page request.
     */
    public function put_back_after_stop(): bool {
        clearstatcache(true);
        if (file_exists($this->dest) || is_link($this->dest)) {
            return false;
        }
        foreach ($this->own_folders('old') as $path) {
            if (self::move($path, $this->dest)) {
                self::forget_compiled_code($this->dest);
                return true;
            }
        }
        return false;
    }

    /**
     * Deal with what an earlier, stopped run left behind.
     *
     * @return string[] lines for the deploy log
     */
    public function recover(): array {
        $notes = [];
        if ($this->put_back_after_stop()) {
            $notes[] = 'An earlier deploy was stopped in the middle of the swap: the former version of '
                . basename($this->dest) . ' was put back.';
        }
        // Nothing live and the put-back failed: that "old-" folder is the only copy there is.
        $kinds = file_exists($this->dest) ? 'new|old' : 'new';
        foreach ($this->own_folders($kinds) as $path) {
            if (!$this->lock && $this->age($path) < self::UNLOCKED_LEFTOVER_AGE) {
                continue;
            }
            $notes[] = $this->remove($path)
                ? 'Removed a leftover of an earlier deploy: ' . basename($path)
                : 'Could not remove a leftover of an earlier deploy: ' . basename($path);
        }
        return $notes;
    }

    /** True while there is no live version, but a former one that could still be put back. */
    private function is_broken(): bool {
        clearstatcache(true);
        return !file_exists($this->dest) && $this->own_folders('old') !== [];
    }

    /** For hosts without file locks: no live folder, and the run that took it away cannot be running any more. */
    private function was_lost_long_ago(): bool {
        return $this->is_broken() && $this->age($this->own_folders('old')[0]) >= self::UNLOCKED_LEFTOVER_AGE;
    }

    /* ═══════════════════ Copy and check ═══════════════════ */

    /**
     * Copy the new version next to the live folder and check it. Never touches the live folder.
     *
     * @throws GHPullDeploy_Swap_Not_Possible When this folder cannot be swapped at all.
     * @throws Exception                      When the copy or a check failed.
     */
    public function stage(string $src): void {
        if (is_link($this->dest)) {
            throw new GHPullDeploy_Swap_Not_Possible('the live folder is a link to another place');
        }
        if (!$this->make_work_dir()) {
            if (!is_writable($this->base)) {
                throw new GHPullDeploy_Swap_Not_Possible('PHP may not write in ' . $this->base);
            }
            throw new Exception("Could not create the work folder {$this->work} (disk full?).");
        }

        $problem = self::problem($src, $this->dest);
        if ($problem !== null) {
            throw new Exception("The new version was refused: {$problem}");
        }
        if (!wp_mkdir_p($this->new)) {
            throw new Exception("Could not create the staging folder {$this->new} (disk full?).");
        }
        $result = copy_dir($src, $this->new);
        if (is_wp_error($result)) {
            throw new Exception('The copy to the staging folder failed: ' . $result->get_error_message());
        }

        $this->files = self::files($this->new);
        $difference  = self::difference(self::files($src), $this->files);
        $problem     = $difference ?? self::problem($this->new, $this->dest);
        if ($problem !== null) {
            throw new Exception("The staged copy was refused: {$problem}");
        }
    }

    /** @return int number of files in the checked copy */
    public function file_count(): int {
        return count($this->files);
    }

    /**
     * Is this folder fit to become the live one?
     *
     * @return string|null the reason when it is not
     */
    public static function problem(string $dir, string $dest): ?string {
        if (self::files($dir) === []) {
            return 'it has no files';
        }

        $parse = [];
        if (self::is_plugin_folder($dest)) {
            $parse = self::main_files($dir);
            $live  = self::main_files($dest);
            // WordPress switches a plugin off when the main file it knows is gone.
            $lost = array_diff(array_intersect($live, self::active_files($dest)), $parse);
            if ($lost !== []) {
                return 'the main plugin file ' . implode(', ', $lost) . ' of the active plugin is missing';
            }
            if ($live !== [] && $parse === []) {
                return 'it has no main plugin file (a PHP file with a "Plugin Name" header)';
            }
        } elseif (self::same_path(dirname($dest), WP_CONTENT_DIR . '/themes')) {
            if (is_file($dest . '/style.css') && !is_file($dir . '/style.css')) {
                return 'style.css of the theme is missing';
            }
            $parse = is_file($dir . '/functions.php') ? ['functions.php'] : [];
        }

        foreach ($parse as $file) {
            $error = self::syntax_error($dir . '/' . $file);
            if ($error !== null) {
                return "{$file} is not valid PHP: {$error}";
            }
        }
        return null;
    }

    /** A folder directly in wp-content/plugins without a plugin header: allowed, but worth a line in the log. */
    public static function lacks_plugin_header(string $dir, string $dest): bool {
        return self::is_plugin_folder($dest) && self::main_files($dir) === [];
    }

    /**
     * Every file below a folder with its size.
     *
     * @return array<string, int>
     */
    public static function files(string $dir): array {
        clearstatcache(true);
        $files    = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $file) {
            $files[str_replace('\\', '/', $iterator->getSubPathname())] = (int) $file->getSize();
        }
        ksort($files);
        return $files;
    }

    /**
     * Compare the files of the source with the files of a copy.
     *
     * @param array<string, int> $source
     * @param array<string, int> $copy
     */
    public static function difference(array $source, array $copy): ?string {
        if ($source === $copy) {
            return null;
        }
        $wrong = [];
        foreach ($source + $copy as $path => $size) {
            if (($source[$path] ?? null) !== ($copy[$path] ?? null)) {
                $wrong[] = $path;
            }
        }
        return sprintf(
            '%d of %d files are missing or have another size (first: %s)',
            count($wrong),
            count($source),
            implode(', ', array_slice($wrong, 0, 3))
        );
    }

    /* ═══════════════════ Swap ═══════════════════ */

    /**
     * Two renames: live to old, new to live. Puts the old folder back when the second one fails.
     *
     * @throws GHPullDeploy_Swap_Not_Possible When a rename failed; the live folder is as it was.
     * @throws Exception                      When the old folder could not be put back.
     */
    public function swap(): void {
        clearstatcache(true);
        $this->moving = true;

        if (file_exists($this->dest) && !self::move($this->dest, $this->old)) {
            $reason       = self::last_error();
            $this->moving = false;
            throw new GHPullDeploy_Swap_Not_Possible("the live folder could not be renamed{$reason}");
        }

        $moved = self::move($this->new, $this->dest);
        if ($moved && $this->is_in_place()) {
            self::forget_compiled_code($this->dest);
            return;
        }

        $reason = $moved ? ': the new folder is not complete after the rename' : self::last_error();
        if ($this->restore() === 'lost') {
            throw new Exception(
                "The new version could not be put in place{$reason}, and the former version could not be put back."
                . " It is safe in {$this->old}. The next page request and the next deploy try again."
            );
        }
        throw new GHPullDeploy_Swap_Not_Possible("the staged folder could not be renamed{$reason}");
    }

    /**
     * Undo this swap, wherever it was stopped. Renames only.
     *
     * @return string "nothing" (no rename was done), "restored", or "lost" (a former version
     *                exists but could not be put back)
     */
    public function restore(): string {
        if (!$this->moving) {
            return 'nothing';
        }
        clearstatcache(true);
        // The second rename took the staging folder away: what is live now is the new version.
        if (!file_exists($this->new) && file_exists($this->dest) && !self::move($this->dest, $this->new)) {
            return 'lost';
        }
        if (!file_exists($this->dest) && is_dir($this->old)) {
            if (!self::move($this->old, $this->dest)) {
                return 'lost';
            }
            self::forget_compiled_code($this->dest);
        }
        $this->moving = false;
        return 'restored';
    }

    /**
     * The whole deploy succeeded: keep the former version as "the release before" and
     * remove the one kept until now.
     *
     * @return string[] lines for the deploy log
     */
    public function confirm(): array {
        $this->moving = false;
        if (!file_exists($this->old) || !self::move($this->old, $this->kept)) {
            return [];
        }
        $notes = ['The former version is kept until the next deploy, in ' . substr($this->kept, strlen($this->base) + 1)];
        foreach ($this->own_folders('kept') as $path) {
            if ($path !== $this->kept && !$this->remove($path)) {
                $notes[] = 'Could not remove ' . basename($path) . '; the next deploy tries again.';
            }
        }
        return $notes;
    }

    /** Remove the staging folder of this run, if it is still there. */
    public function discard(): void {
        if (is_dir($this->new)) {
            $this->remove($this->new);
        }
    }

    /**
     * Runs on every request, but does nothing unless a deploy did not finish: puts a
     * live folder back that was lost between the two renames.
     */
    public static function heal_after_stop(): void {
        $pending = get_option(GHPD_SWAP_KEY);
        if (!is_array($pending) || $pending === []) {
            return;
        }
        $watched = [];
        foreach ($pending as $path => $outer) {
            if (!is_string($outer) || str_contains($path . $outer, '..')) {
                continue;
            }
            $swap = new self(WP_CONTENT_DIR . '/' . $path, WP_CONTENT_DIR . '/' . $outer);
            if (!is_dir($swap->work)) {
                continue;
            }
            $state = $swap->lock();
            if ($state === 'busy' || ($state === 'none' && !$swap->was_lost_long_ago())) {
                $watched[$path] = $outer; // A deploy is running (or may be) and looks after its own folders.
                continue;
            }
            $swap->put_back_after_stop();
            if ($swap->is_broken()) {
                $watched[$path] = $outer;
            }
            $swap->unlock();
        }
        if ($watched !== $pending) {
            update_option(GHPD_SWAP_KEY, $watched, true);
        }
    }

    /* ═══════════════════ Helpers ═══════════════════ */

    /** Renaming a folder keeps every file, so one look at the folder and at one file is enough. */
    private function is_in_place(): bool {
        clearstatcache(true);
        $first = (string) array_key_first($this->files);
        return is_dir($this->dest)
            && is_file($this->dest . '/' . $first)
            && filesize($this->dest . '/' . $first) === $this->files[$first];
    }

    /** Create the work folder, closed for the web: it holds complete copies of plugin code. */
    private function make_work_dir(): bool {
        if (!is_dir($this->base) || !wp_mkdir_p($this->work)) {
            return false;
        }
        $root  = dirname($this->work);
        $guard = [
            '.htaccess' => "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n"
                . "<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n",
            'index.php' => "<?php\n// Silence is golden.\n",
        ];
        foreach ($guard as $name => $content) {
            if (!file_exists("{$root}/{$name}")) {
                @file_put_contents("{$root}/{$name}", $content);
            }
        }
        return true;
    }

    /**
     * Folders in the work folder that carry one of our names, newest first.
     *
     * @param string $kinds "new", "old", "kept" or several, separated by |
     * @return string[]
     */
    private function own_folders(string $kinds): array {
        $found = [];
        foreach (is_dir($this->work) ? (array) scandir($this->work, SCANDIR_SORT_DESCENDING) : [] as $name) {
            $path = $this->work . '/' . $name;
            if (preg_match(self::OWN_NAME, (string) $name, $m)
                && in_array($m[1], explode('|', $kinds), true)
                && is_dir($path) && !is_link($path)) {
                $found[] = $path;
            }
        }
        return $found;
    }

    /** Seconds since the run that made this folder started. */
    private function age(string $path): int {
        preg_match(self::OWN_NAME, basename($path), $m);
        return time() - (int) strtotime(($m[2] ?? gmdate('YmdHis')) . ' UTC');
    }

    /** Delete one of our own folders. A link inside it is removed as a link; what it points to stays. */
    private function remove(string $path): bool {
        global $wp_filesystem;
        if (dirname($path) !== $this->work || !preg_match(self::OWN_NAME, basename($path)) || is_link($path)) {
            return false;
        }
        $links = [];
        try {
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::SELF_FIRST
            );
            foreach ($iterator as $item) {
                if ($item->isLink()) {
                    $links[] = $item->getPathname();
                }
            }
        } catch (Throwable $e) { // A folder that cannot be read may hold a link: leave it alone.
            return false;
        }
        unset($iterator, $item);
        foreach ($links as $link) {
            if (!@unlink($link) && !@rmdir($link)) {
                return false;
            }
        }
        $wp_filesystem->delete($path, true);
        clearstatcache(true);
        return !file_exists($path);
    }

    /** Rename, never over something that exists. Tries three times, for a file that is open for a moment. */
    private static function move(string $from, string $to): bool {
        global $wp_filesystem;
        for ($try = 0; $try < 3; $try++) {
            if ($try > 0) {
                usleep(50000);
            }
            clearstatcache(true);
            if (file_exists($to) || is_link($to)) {
                return false;
            }
            error_clear_last();
            try {
                $done = $wp_filesystem ? $wp_filesystem->move($from, $to) : @rename($from, $to);
            } catch (Throwable $e) { // rename() is switched off on this host.
                return false;
            }
            if ($done) {
                clearstatcache(true);
                return true;
            }
        }
        return false;
    }

    private static function last_error(): string {
        $error = error_get_last();
        return $error ? ' (' . $error['message'] . ')' : '';
    }

    /** copy_dir() did this for the staging path; the server knows the code under the live path. */
    private static function forget_compiled_code(string $dir): void {
        global $wp_filesystem;
        if ($wp_filesystem && function_exists('wp_opcache_invalidate_directory')) {
            wp_opcache_invalidate_directory($dir);
        }
    }

    private static function is_plugin_folder(string $dest): bool {
        return self::same_path(dirname($dest), WP_PLUGIN_DIR);
    }

    private static function same_path(string $a, string $b): bool {
        return untrailingslashit(wp_normalize_path($a)) === untrailingslashit(wp_normalize_path($b));
    }

    /**
     * Files WordPress would list as plugins: PHP files at the top with a "Plugin Name" header.
     *
     * @return string[]
     */
    private static function main_files(string $dir): array {
        $found = [];
        foreach (is_dir($dir) ? (array) scandir($dir) : [] as $name) {
            if (!str_ends_with((string) $name, '.php') || !is_file("{$dir}/{$name}")) {
                continue;
            }
            // Same 8 KB and same pattern as get_file_data() in WordPress.
            $head = str_replace("\r", "\n", (string) file_get_contents("{$dir}/{$name}", false, null, 0, 8192));
            if (preg_match('/^(?:[ \t]*<\?php)?[ \t\/*#@]*Plugin Name:[ \t]*\S/mi', $head)) {
                $found[] = $name;
            }
        }
        return $found;
    }

    /**
     * Main files of this folder that WordPress has as active.
     *
     * @return string[]
     */
    private static function active_files(string $dest): array {
        $active = array_merge(
            (array) get_option('active_plugins', []),
            is_multisite() ? array_keys((array) get_site_option('active_sitewide_plugins', [])) : []
        );
        $files = [];
        foreach ($active as $plugin) {
            if (dirname((string) $plugin) === basename($dest)) {
                $files[] = basename((string) $plugin);
            }
        }
        return $files;
    }

    private static function syntax_error(string $file): ?string {
        if (!function_exists('token_get_all')) {
            return null;
        }
        try {
            token_get_all((string) file_get_contents($file), TOKEN_PARSE);
        } catch (Error $e) {
            return $e->getMessage() . ' on line ' . $e->getLine();
        }
        return null;
    }
}
