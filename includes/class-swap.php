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
 *   plugins/.ghpd/my-plugin/aside-<run>  something that took the live place during the swap
 *   plugins/.ghpd/my-plugin/kept-<run>   the release before, kept until the next deploy succeeded
 *
 * An "old-" folder without a live folder means that a run was stopped between the
 * two renames; GHPullDeploy_Watch repairs that. WordPress skips names that start
 * with a dot when it looks for plugins and themes.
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
    private const OWN_NAME = '#^(new|old|aside|kept)-(\d{14})-[0-9a-f]{8}$#';

    /** Without a working lock, a leftover younger than this may belong to a running deploy. */
    private const UNLOCKED_LEFTOVER_AGE = 3600;

    /** Not parsed: such folders often hold code for other PHP versions, or broken on purpose. */
    private const NOT_PARSED = '#(^|/)(vendor|node_modules|tests?)/#i';

    private string $dest;
    private string $base;
    private string $work;
    private string $new;
    private string $old;
    private string $aside;
    private string $kept;

    /** @var resource|null */
    private $lock = null;

    /** @var array<string, int> relative path => size, of the checked copy */
    private array $files = [];

    /** True from the first rename until the swap is confirmed or undone. */
    private bool $moving = false;

    /** Was a former version live when the swap began? */
    private bool $had_live = false;

    /**
     * @param string $dest  Full path of the live folder.
     * @param string $outer When $dest lies inside another folder that the same deploy replaces: that
     *                      folder. The work folder then sits beside it, and never inside a live folder.
     * @param string $run   Id of the deploy, from new_run().
     */
    public function __construct(string $dest, string $outer, string $run) {
        $this->dest = untrailingslashit($dest);
        $this->base = dirname(untrailingslashit($outer));
        $this->work = $this->base . '/.ghpd/' . str_replace('/', '~', substr($this->dest, strlen($this->base) + 1));
        $this->new  = $this->work . '/new-' . $run;
        $this->old  = $this->work . '/old-' . $run;
        $this->aside = $this->work . '/aside-' . $run;
        $this->kept = $this->work . '/kept-' . $run;
    }

    public static function new_run(): string {
        return gmdate('YmdHis') . '-' . bin2hex(random_bytes(4));
    }

    public static function is_run(string $run): bool {
        return (bool) preg_match(self::OWN_NAME, 'new-' . $run);
    }

    /** For hosts without file locks: a run that started this long ago cannot be running any more. */
    public static function is_old_run(string $run): bool {
        return self::age('new-' . $run) >= self::UNLOCKED_LEFTOVER_AGE;
    }

    public function has_work_dir(): bool {
        return is_dir($this->work);
    }

    /* ═══════════════════ One deploy at a time ═══════════════════ */

    /**
     * Take the lock of this folder without waiting.
     *
     * @return string "held", "busy" (another deploy has it) or "none" (this host cannot lock)
     */
    public function lock(): string {
        if (!function_exists('flock') || !$this->make_work_dir()) {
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
     * Deal with what an earlier, stopped run left behind. An "old-" folder stays until this deploy
     * has succeeded: it may be the only good copy.
     *
     * @return string[] lines for the deploy log
     */
    public function recover(): array {
        $notes = [];
        if ($this->put_back_after_stop()) {
            $notes[] = 'An earlier deploy was stopped in the middle of the swap: the former version of '
                . basename($this->dest) . ' was put back.';
        }
        return array_merge($notes, $this->remove_leftovers('new'));
    }

    /** @return string[] lines for the deploy log */
    private function remove_leftovers(string $kinds): array {
        $notes = [];
        foreach ($this->own_folders($kinds) as $path) {
            if ($path === $this->old || (!$this->lock && self::age($path) < self::UNLOCKED_LEFTOVER_AGE)) {
                continue;
            }
            $notes[] = $this->remove($path)
                ? 'Removed a leftover of an earlier deploy: ' . basename($path)
                : 'Could not remove a leftover of an earlier deploy: ' . basename($path);
        }
        return $notes;
    }

    /** True while there is no live version, but a former one that could still be put back. */
    public function is_broken(): bool {
        clearstatcache(true);
        return !file_exists($this->dest) && $this->own_folders('old') !== [];
    }

    /* ═══════════════════ Copy and check ═══════════════════ */

    /**
     * Copy the new version next to the live folder and check it. Never touches the live folder.
     *
     * @param array<int, array{0: string, 1: string}> $parts [path below the live folder, source folder];
     *        the first one is the folder itself (''), others replace a folder inside the copy.
     * @throws GHPullDeploy_Swap_Not_Possible When this folder cannot be swapped at all.
     * @throws Exception                      When the copy or a check failed.
     */
    public function stage(array $parts): void {
        foreach ($parts as [$below, $src]) {
            self::check_source($src, $this->dest . $below);
        }
        if (self::is_link($this->dest)) {
            throw new GHPullDeploy_Swap_Not_Possible('the live folder is a link to another place');
        }
        if (!$this->make_work_dir()) {
            if (!is_writable($this->base)) {
                throw new GHPullDeploy_Swap_Not_Possible('PHP may not write in ' . $this->base);
            }
            throw new Exception("Could not create the work folder {$this->work} (disk full?).");
        }

        $expected = [];
        foreach ($parts as [$below, $src]) {
            $expected = $this->copy_part($below, $src, $expected);
        }
        $this->files = self::files($this->new);
        $problem     = self::difference($expected, $this->files);
        foreach ($parts as [$below]) {
            $problem ??= self::problem($this->new . $below, $this->dest . $below);
        }
        if ($problem !== null) {
            throw new Exception("The staged copy was refused: {$problem}");
        }
    }

    /**
     * @param array<string, int> $expected files the copy must hold so far
     * @return array<string, int> the same with the files of this part
     */
    private function copy_part(string $below, string $src, array $expected): array {
        global $wp_filesystem;
        $target = $this->new . $below;
        $prefix = $below === '' ? '' : substr($below, 1) . '/';
        if ($below !== '' && file_exists($target)) {
            $wp_filesystem->delete($target, true);
            $expected = array_filter($expected, static fn($path) => !str_starts_with((string) $path, $prefix), ARRAY_FILTER_USE_KEY);
        }
        if (!wp_mkdir_p($target)) {
            throw new Exception("Could not create the staging folder {$target} (disk full?).");
        }
        $result = copy_dir($src, $target);
        if (is_wp_error($result)) {
            throw new Exception('The copy to the staging folder failed: ' . $result->get_error_message());
        }
        foreach (self::files($src) as $path => $size) {
            $expected[$prefix . $path] = $size;
        }
        return $expected;
    }

    /**
     * All checks that need no copy, so that a bad version is refused before anything is written.
     *
     * @throws Exception When this version must not go live.
     */
    public static function check_source(string $src, string $dest): void {
        $problem = self::problem($src, $dest) ?? self::broken_code($src, $dest);
        if ($problem !== null) {
            throw new Exception("The new version was refused: {$problem}");
        }
    }

    /** Parse every PHP file that is new or differs from the live one. */
    private static function broken_code(string $src, string $dest): ?string {
        foreach (self::files($src) as $path => $size) {
            $path = (string) $path;
            if (!preg_match('/\.php$/i', $path) || preg_match(self::NOT_PARSED, $path)) {
                continue;
            }
            $live = "{$dest}/{$path}";
            if (is_file($live) && filesize($live) === $size
                && file_get_contents($live) === file_get_contents("{$src}/{$path}")) {
                continue;
            }
            $error = self::syntax_error("{$src}/{$path}");
            if ($error !== null) {
                return "{$path} is not valid PHP: {$error}";
            }
        }
        return null;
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

    /** The "Version" of the plugin or theme in $dir, which is or will be $dest. Null when it has none. */
    public static function version(string $dir, string $dest): ?string {
        $files = match (true) {
            self::is_plugin_folder($dest) => self::main_files($dir),
            self::same_path(dirname($dest), WP_CONTENT_DIR . '/themes') => ['style.css'],
            default => [],
        };
        foreach ($files as $name) {
            $head = is_file("{$dir}/{$name}") ? str_replace("\r", "\n", (string) file_get_contents("{$dir}/{$name}", false, null, 0, 8192)) : '';
            if (preg_match('/^(?:[ \t]*<\?php)?[ \t\/*#@]*Version:[ \t]*([0-9][\w.+-]*)/mi', $head, $m)) {
                return $m[1];
            }
        }
        return null;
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
        return $files;
    }

    /**
     * Compare the files of the source with the files of a copy.
     *
     * @param array<string, int> $source
     * @param array<string, int> $copy
     */
    public static function difference(array $source, array $copy): ?string {
        $wrong = [];
        foreach ($source + $copy as $path => $size) {
            if (($source[$path] ?? null) !== ($copy[$path] ?? null)) {
                $wrong[] = $path;
            }
        }
        return $wrong === [] ? null : sprintf(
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
        $this->moving   = true;
        $this->had_live = $this->has_live();

        if ($this->had_live && !self::move($this->dest, $this->old)) {
            $reason       = self::last_error();
            $this->moving = false;
            throw new GHPullDeploy_Swap_Not_Possible("the live folder could not be renamed{$reason}");
        }

        $moved = self::move($this->new, $this->dest);
        if ($moved && $this->is_in_place()) {
            self::forget_compiled_code($this->dest, $this->files);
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

    public function has_live(): bool {
        clearstatcache(true);
        return file_exists($this->dest);
    }

    /** Go on, in another process, with a swap that a stopped run may have begun. */
    public function resume(bool $had_live): void {
        $this->moving   = true;
        $this->had_live = $had_live;
    }

    /** Were both renames done? The second one took the staging folder away. */
    public function is_swapped(): bool {
        return $this->has_live() && !file_exists($this->new) && (!$this->had_live || is_dir($this->old));
    }

    /** After restore() said "lost": is there anything left that a later try could put right? */
    public function can_try_again(): bool {
        return is_dir($this->old) || $this->is_swapped();
    }

    /**
     * Undo this swap, wherever it was stopped. Renames only.
     *
     * @return string "nothing" (no rename was done), "restored", or "lost" (the former version
     *                is not live)
     */
    public function restore(): string {
        if (!$this->moving) {
            return 'nothing';
        }
        if ($this->is_swapped() && !self::move($this->dest, $this->new)) {
            return 'lost';
        }
        if (is_dir($this->old)) {
            // A running request may have made a folder in the live place. It is not ours: set it aside.
            if ($this->has_live() && !self::move($this->dest, $this->aside)) {
                return 'lost';
            }
            if (!self::move($this->old, $this->dest)) {
                return 'lost';
            }
            self::forget_compiled_code($this->dest);
        }
        if ($this->had_live && !$this->has_live()) {
            return 'lost';
        }
        $this->moving = false;
        return 'restored';
    }

    /**
     * The whole deploy succeeded: keep the former version as "the release before". One rename.
     *
     * @return string[] lines for the deploy log
     */
    public function finish(): array {
        $this->moving = false;
        if (!file_exists($this->old) || !self::move($this->old, $this->kept)) {
            return [];
        }
        return ['The former version is kept until the next deploy, in ' . substr($this->kept, strlen($this->base) + 1)];
    }

    /**
     * Remove what earlier deploys left, and the release kept until now. Slow, so it runs last.
     *
     * @return string[] lines for the deploy log
     */
    public function clean_up(): array {
        $notes = $this->remove_leftovers('new|old|aside');
        foreach (is_dir($this->kept) ? $this->own_folders('kept') : [] as $path) {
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
        self::close_for_web(dirname($this->work));
        return true;
    }

    public static function close_for_web(string $dir): void {
        $guard = [
            '.htaccess' => "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n"
                . "<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n",
            'index.php' => "<?php\n// Silence is golden.\n",
        ];
        foreach ($guard as $name => $content) {
            if (!file_exists("{$dir}/{$name}")) {
                @file_put_contents("{$dir}/{$name}", $content);
            }
        }
    }

    /**
     * Folders in the work folder that carry one of our names, newest first.
     *
     * @param string $kinds "new", "old", "aside", "kept" or several, separated by |
     * @return string[]
     */
    private function own_folders(string $kinds): array {
        $found = [];
        foreach (is_dir($this->work) ? (array) scandir($this->work, SCANDIR_SORT_DESCENDING) : [] as $name) {
            $path = $this->work . '/' . $name;
            if (preg_match(self::OWN_NAME, (string) $name, $m)
                && in_array($m[1], explode('|', $kinds), true)
                && is_dir($path) && !self::is_link($path)) {
                $found[] = $path;
            }
        }
        return $found;
    }

    /** Seconds since the run that made this folder started. */
    private static function age(string $path): int {
        preg_match(self::OWN_NAME, basename($path), $m);
        return time() - (int) strtotime(($m[2] ?? gmdate('YmdHis')) . ' UTC');
    }

    /** Delete one of our own folders. A link inside it is removed as a link; what it points to stays. */
    private function remove(string $path): bool {
        global $wp_filesystem;
        if (dirname($path) !== $this->work || !preg_match(self::OWN_NAME, basename($path)) || self::is_link($path)) {
            return false;
        }
        if (!self::remove_links($path)) {
            return false;
        }
        $wp_filesystem->delete($path, true);
        clearstatcache(true);
        return !file_exists($path);
    }

    /** Remove the links below a folder, so that deleting it cannot reach what they point to. */
    public static function remove_links(string $dir): bool {
        try {
            $links = self::links_in($dir);
        } catch (Throwable $e) { // A folder that cannot be read may hold a link: leave it alone.
            return false;
        }
        foreach ($links as $link) {
            if (!@unlink($link) && !@rmdir($link)) {
                return false;
            }
        }
        return true;
    }

    /** @return string[] */
    private static function links_in(string $dir): array {
        $links = [];
        foreach (new FilesystemIterator($dir, FilesystemIterator::SKIP_DOTS) as $item) {
            if (self::is_link($item->getPathname())) {
                $links[] = $item->getPathname();
            } elseif ($item->isDir()) {
                array_push($links, ...self::links_in($item->getPathname()));
            }
        }
        return $links;
    }

    /** PHP does not call a Windows junction a link, but its real path is another one. */
    private static function is_link(string $path): bool {
        if (is_link($path) || PHP_OS_FAMILY !== 'Windows') {
            return is_link($path);
        }
        // No is_dir() here: is_link() has just cached that a junction is "nothing".
        $real = realpath($path);
        return $real !== false && strcasecmp($real, realpath(dirname($path)) . '\\' . basename($path)) !== 0;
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
            clearstatcache(true);
            // Some file systems report a failure although the rename was done.
            if ($done || (!file_exists($from) && file_exists($to))) {
                return true;
            }
        }
        return false;
    }

    private static function last_error(): string {
        $error = error_get_last();
        return $error ? ' (' . $error['message'] . ')' : '';
    }

    /**
     * The server may still run the compiled code of the files that were at this path before.
     * The main plugin file comes last, so that new code never starts with old parts.
     *
     * @param array<string, int>|null $files the files, when they are known already
     */
    private static function forget_compiled_code(string $dir, ?array $files = null): void {
        $forget = function_exists('wp_opcache_invalidate') ? 'wp_opcache_invalidate' : 'opcache_invalidate';
        if (!function_exists($forget)) {
            return;
        }
        try {
            $php  = preg_grep('/\.php$/i', array_map('strval', array_keys($files ?? self::files($dir))));
            $main = array_intersect($php, self::main_files($dir));
            foreach ([...array_diff($php, $main), ...$main] as $path) {
                @$forget("{$dir}/{$path}", true);
            }
        } catch (Throwable $e) { // The swap itself is done; the server notices the new files a little later.
            return;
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
