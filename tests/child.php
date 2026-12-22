<?php
/**
 * Not a test: one deploy in a process of its own, that stops at a given point.
 *
 * GHPD_STOP_AT: copying | copying-second | between-renames | after-swap | after-last-swap | cleaning
 * (each also with "exit-" in front). GHPD_MAPPINGS: the mappings as JSON.
 * The "exit-" points end PHP the normal way; at the others the test kills the process.
 */

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

$stop_at = (string) getenv('GHPD_STOP_AT');

$GLOBALS['wp_filesystem']         = new Fake_Filesystem();
$GLOBALS['wp_filesystem']->before = static function (string $did, string ...$paths) use ($stop_at): ?bool {
    $here = match (str_replace('exit-', '', $stop_at)) {
        'copying'                  => $did === 'copy' && str_ends_with($paths[0], 'orders.php'),
        'copying-second'           => $did === 'copy' && preg_match('#-abc1234/(extra|build)/#', $paths[0]) === 1,
        'after-last-swap'          => $did === 'moved' && preg_match('#/.ghpd/extra/new-#', $paths[0]) === 1,
        'cleaning'                 => $did === 'unlink' && str_contains($paths[0], '/.ghpd/store/kept-'),
        'between-renames'          => $did === 'moved' && str_contains($paths[1], '/old-'),
        'after-swap'               => $did === 'moved' && str_contains($paths[0], '/new-'),
    };
    if ($here) {
        file_put_contents(GHPD_TEST_ROOT . '/child-stopped', '1');
        if (str_starts_with($stop_at, 'exit-')) {
            exit(1);
        }
        sleep(120);
    }
    return null;
};

$token = 'ghp' . '_' . str_repeat('x', 30);
echo json_encode((new GHPullDeploy_Deployer())->deploy('owner/repo', 'main', $token, json_decode((string) getenv('GHPD_MAPPINGS'), true), '', false, 'abc', true));
