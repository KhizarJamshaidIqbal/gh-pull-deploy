<?php
/**
 * GH Pull Deploy — the record of a deploy that is running, and the repair when it was stopped.
 *
 * One entry per run in the option GHPD_SWAP_KEY, only while that run is not finished:
 *
 *   <run> => [state, repo, label, source_id, queue_again, hook, commit, folders => [path => [outer, live]]]
 *
 * "live" is null for a folder the run did not swap; else it says whether a former version was live.
 * The option is empty at all other times and autoloaded, so a normal page request pays no query.
 *
 * @package gh-pull-deploy
 */

if (!defined('ABSPATH')) {
    exit;
}

final class GHPullDeploy_Watch {

    /** Nothing live was changed yet. */
    public const COPY = 'copy';
    /** The renames run. When every folder has its new version, the deploy counts as done. */
    public const SWAP = 'swap';
    /** A folder is being replaced the old way: after a stop here the deploy never counts as done. */
    public const DELETE_FIRST = 'delete-first';
    /** Everything is live; only the clean-up is left. */
    public const DONE = 'done';
    /** The deploy failed, was logged, and could not put a former version back. */
    public const LOST = 'lost';

    private string $run;

    /** @var array<string, mixed> */
    private array $record;

    public function __construct(string $run, string $repo, string $source_id, bool $queue_again, string $hook) {
        $this->run    = $run;
        $this->record = [
            'state'       => self::COPY,
            'repo'        => $repo,
            'source_id'   => $source_id,
            'queue_again' => $queue_again,
            'hook'        => $hook,
            'commit'      => null,
            'folders'     => [],
        ];
    }

    /** @param string|null $live see the top of this file; paths are relative to wp-content */
    public function add(string $path, string $outer, ?bool $live = null): void {
        $this->record['folders'][$path] = [$outer, $live];
    }

    public function set_commit(?string $commit): void {
        $this->record['commit'] = $commit;
    }

    /** @param string[]|null $only keep only these folders */
    public function save(string $state, ?array $only = null): void {
        $this->record['state'] = $state;
        if ($only !== null) {
            $this->record['folders'] = array_intersect_key($this->record['folders'], array_flip($only));
        }
        $all = self::all();
        if ($state === self::SWAP) {
            // This run replaces these folders now: an older record must not touch them any more.
            foreach ($all as $run => $record) {
                if ($run !== $this->run && is_array($record['folders'] ?? null)) {
                    $all[$run]['folders'] = array_diff_key($record['folders'], $this->record['folders']);
                }
            }
            $all = array_filter($all, static fn($record) => !empty($record['folders']));
        }
        self::store([$this->run => $this->record] + $all);
    }

    public function remove(): void {
        self::forget($this->run);
    }

    /**
     * The process ended by itself (time or memory limit) and could still clean up.
     *
     * @param string[] $log
     */
    public function log_stop(bool $is_done, array $log): void {
        self::log_row($this->record, $is_done, $is_done
            ? 'PHP stopped during the clean-up (time or memory limit?). The new version is live.'
            : 'PHP stopped during the deploy (time or memory limit?)', $log);
        if (!$is_done) {
            self::queue_again($this->record);
        }
    }

    /**
     * Runs on every request, but does nothing unless a deploy did not finish. When its process is
     * gone, the folders of that run get one state again: all new when every one was swapped, else
     * all former. Renames only.
     *
     * @param string $now_deployed The source a new deploy is about to bring: not queued again.
     */
    public static function heal_after_stop(string $now_deployed = ''): void {
        $pending = get_option(GHPD_SWAP_KEY);
        foreach (is_array($pending) ? $pending : [] as $run => $record) {
            self::heal((string) $run, $record, $now_deployed);
        }
    }

    private static function heal(string $run, mixed $record, string $now_deployed): void {
        $swaps = self::swaps($run, $record);
        if ($swaps === []) {
            self::forget($run);
            return;
        }
        $locked = [];
        foreach ($swaps as $swap) {
            $state = $swap->lock();
            if ($state === 'held') {
                $locked[] = $swap;
            } elseif ($state === 'busy' || !GHPullDeploy_Swap::is_old_run($run)) {
                foreach ($locked as $held) {
                    $held->unlock();
                }
                return; // The deploy is running (or may be) and looks after its own folders.
            }
        }
        // Another request may have done all this while this one waited for its turn.
        $now = self::all()[$run] ?? null;
        if ($now === $record) {
            self::settle($run, $record, $swaps, $now_deployed);
        }
        foreach ($locked as $swap) {
            $swap->unlock();
        }
    }

    /** @param array<string, GHPullDeploy_Swap> $swaps */
    private static function settle(string $run, array $record, array $swaps, string $now_deployed): void {
        $mine = [];
        foreach ($swaps as $path => $swap) {
            if (is_bool($record['folders'][$path][1])) {
                $swap->resume($record['folders'][$path][1]);
                $mine[$path] = $swap;
            }
        }
        $state   = $record['state'];
        $is_done = $state === self::DONE
            || ($state === self::SWAP && count($mine) === count(array_filter($mine, static fn($swap) => $swap->is_swapped())));

        $lost = [];
        foreach (array_reverse($mine) as $path => $swap) {
            if ($is_done) {
                $swap->finish();
            } elseif ($swap->restore() === 'lost' && $swap->can_try_again()) {
                $lost[$path] = true;
            }
        }
        foreach ($swaps as $path => $swap) {
            $swap->put_back_after_stop();
            if ($swap->is_broken()) {
                $lost[$path] = true;
            }
        }

        if ($lost !== []) {
            $left = ['state' => self::LOST, 'folders' => array_intersect_key($record['folders'], $lost)] + $record;
            if ($left !== $record) {
                self::store([$run => $left] + self::all());
            }
        } else {
            self::forget($run);
        }
        if ($state === self::LOST) {
            if ($lost === []) {
                self::log_row($record, false, 'Repaired after a failed deploy: the former version is live again.');
            }
            return;
        }
        self::log_row($record, $is_done, match (true) {
            $is_done               => 'The deploy was stopped after the new version went live. The new version stays.',
            $lost !== []           => 'The deploy was stopped, and a former version could not be put back yet. Every page request tries again.',
            $state === self::COPY  => 'The deploy was stopped before any live folder changed.',
            $state === self::DELETE_FIRST => 'The deploy was stopped while it replaced a folder the old way ("Delete first"). That folder may be incomplete: deploy again.',
            default                => 'The deploy was stopped during the swap. The former version was put back.',
        });
        if (!$is_done && ($now_deployed === '' || $now_deployed !== ($record['source_id'] ?? ''))) {
            self::queue_again($record);
        }
    }

    /**
     * The folders of a record. Empty when the record is not one of ours.
     *
     * @return array<string, GHPullDeploy_Swap>
     */
    private static function swaps(string $run, mixed $record): array {
        if (!GHPullDeploy_Swap::is_run($run) || !is_array($record) || !is_string($record['state'] ?? null)
            || !is_array($record['folders'] ?? null)) {
            return [];
        }
        $swaps = [];
        foreach ($record['folders'] as $path => $folder) {
            if (!is_array($folder) || !is_string($folder[0] ?? null) || str_contains($path . $folder[0], '..')
                || !(is_bool($folder[1] ?? null) || ($folder[1] ?? null) === null)) {
                return [];
            }
            $swap = new GHPullDeploy_Swap(WP_CONTENT_DIR . '/' . $path, WP_CONTENT_DIR . '/' . $folder[0], $run);
            if ($swap->has_work_dir()) {
                $swaps[$path] = $swap;
            }
        }
        return $swaps;
    }

    /** One more try for a webhook deploy, and only one: a host that always stops it would never end. */
    private static function queue_again(array $record): void {
        $args = [(string) ($record['source_id'] ?? ''), true];
        // A record of 0.7.0 has no hook.
        $hook = ($record['hook'] ?? '') === GHPullDeploy_Central::JOB ? GHPullDeploy_Central::JOB : 'ghpd_run_webhook_deploy';
        if (!empty($record['queue_again']) && !wp_next_scheduled($hook, $args)) {
            wp_schedule_single_event(time(), $hook, $args);
        }
    }

    /** @param string[] $lines */
    private static function log_row(array $record, bool $success, string $message, array $lines = []): void {
        $log   = (array) get_option(GHPD_LOG_KEY, []);
        $log[] = [
            'time'      => current_time('mysql'),
            'success'   => $success,
            'message'   => $message,
            'commit'    => $record['commit'] ?? null,
            'repo'      => (string) ($record['repo'] ?? ''),
            'label'     => (string) ($record['repo'] ?? ''),
            'source_id' => (string) ($record['source_id'] ?? ''),
            'log'       => $lines !== [] ? $lines : ['[' . current_time('mysql') . '] ' . $message],
        ];
        update_option(GHPD_LOG_KEY, array_slice($log, -100), false);
    }

    private static function forget(string $run): void {
        self::store(array_diff_key(self::all(), [$run => true]));
    }

    /** The list as it is now: a deploy of another folder may have changed it since this process read it. */
    private static function all(): array {
        foreach (['alloptions', 'notoptions', GHPD_SWAP_KEY] as $key) {
            wp_cache_delete($key, 'options');
        }
        $list = get_option(GHPD_SWAP_KEY, []);
        return is_array($list) ? $list : [];
    }

    private static function store(array $list): void {
        update_option(GHPD_SWAP_KEY, $list, true);
    }
}
