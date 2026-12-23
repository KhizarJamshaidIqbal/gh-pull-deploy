<?php
/**
 * Plugin Name:       GH Pull Deploy
 * Plugin URI:        https://github.com/KhizarJamshaidIqbal/niagara-blog-custom
 * Description:       Pulls one or more GitHub repositories on push (via webhook) or on demand, and syncs configurable folder mappings into wp-content. Generic — works for any WP site that wants GitOps-style auto-deploy.
 * Version:           0.8.0
 * Requires at least: 6.5
 * Requires PHP:      8.1
 * Author:            Dreamland Adventure Tourism
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       gh-pull-deploy
 *
 * @package gh-pull-deploy
 */

if (!defined('ABSPATH')) {
    exit;
}

define('GHPD_VERSION', '0.8.0');
define('GHPD_FILE', __FILE__);
define('GHPD_DIR', plugin_dir_path(__FILE__));
define('GHPD_URL', plugin_dir_url(__FILE__));

define('GHPD_SOURCES_KEY',       'ghpd_sources');
define('GHPD_LOG_KEY',           'ghpd_log');
define('GHPD_DEPLOY_LOCK_KEY',   'ghpd_running');
define('GHPD_MIGRATED_V2_KEY',   'ghpd_migrated_v2');
define('GHPD_SWAP_KEY',          'ghpd_swap_watch');

// Legacy keys (read during migration only).
define('GHPD_OPTION_KEY',         'ghpd_settings');
define('GHPD_WEBHOOK_SECRET_KEY', 'ghpd_webhook_secret');
define('GHPD_MIGRATED_FLAG_KEY',  'ghpd_migrated_from_niagara');

require_once GHPD_DIR . 'includes/class-swap.php';
require_once GHPD_DIR . 'includes/class-watch.php';
require_once GHPD_DIR . 'includes/class-deployer.php';
require_once GHPD_DIR . 'includes/class-admin.php';
require_once GHPD_DIR . 'includes/class-webhook.php';
require_once GHPD_DIR . 'includes/class-central.php';

add_action('plugins_loaded', function () {
    GHPullDeploy_Watch::heal_after_stop();
    GHPullDeploy_Migration::maybe_run();
    GHPullDeploy_Migration::maybe_migrate_v2();
    if (is_admin()) {
        new GHPullDeploy_Admin();
    }
    GHPullDeploy_Webhook::register();
});

add_action('ghpd_run_webhook_deploy', function (string $source_id = '', bool $is_second_try = false) {
    GHPullDeploy_Webhook::run_async_deploy($source_id, $is_second_try);
}, 10, 2);
add_action(GHPullDeploy_Central::JOB, [GHPullDeploy_Central::class, 'run_job'], 10, 2);

register_activation_hook(__FILE__, function () {
    if (version_compare(PHP_VERSION, '8.1', '<')) {
        deactivate_plugins(plugin_basename(__FILE__));
        wp_die(
            esc_html__('GH Pull Deploy requires PHP 8.1 or higher.', 'gh-pull-deploy'),
            esc_html__('Plugin activation failed', 'gh-pull-deploy'),
            ['back_link' => true]
        );
    }
    GHPullDeploy_Migration::maybe_run();
    GHPullDeploy_Migration::maybe_migrate_v2();
});

/**
 * Migration helper: niagara-deployer → v1 single-source, then v1 → v2 multi-source.
 */
class GHPullDeploy_Migration {

    /** Niagara → v1 (unchanged from before). */
    public static function maybe_run(): void {
        if (get_option(GHPD_MIGRATED_FLAG_KEY)) {
            return;
        }
        $old_settings = get_option('niagara_deployer_settings');
        $old_secret   = get_option('niagara_deployer_webhook_secret');
        $old_log      = get_option('niagara_deployer_log');
        if (!$old_settings && !$old_secret && !$old_log) {
            update_option(GHPD_MIGRATED_FLAG_KEY, time(), false);
            return;
        }
        if (is_array($old_settings) && !get_option(GHPD_OPTION_KEY)) {
            update_option(GHPD_OPTION_KEY, [
                'repo'     => (string) ($old_settings['repo']   ?? ''),
                'branch'   => (string) ($old_settings['branch'] ?? 'main'),
                'token'    => (string) ($old_settings['token']  ?? ''),
                'mappings' => [
                    ['repo_path' => 'child-theme/niagara-child', 'wp_path' => 'themes/niagara-child', 'required' => true],
                ],
            ], false);
        }
        if ($old_secret && !get_option(GHPD_WEBHOOK_SECRET_KEY)) {
            update_option(GHPD_WEBHOOK_SECRET_KEY, $old_secret, false);
        }
        if (is_array($old_log) && !get_option(GHPD_LOG_KEY)) {
            update_option(GHPD_LOG_KEY, $old_log, false);
        }
        update_option(GHPD_MIGRATED_FLAG_KEY, time(), false);
    }

    /** v1 single-source → v2 multi-source. */
    public static function maybe_migrate_v2(): void {
        if (get_option(GHPD_MIGRATED_V2_KEY)) {
            return;
        }
        $sources = get_option(GHPD_SOURCES_KEY);
        if (is_array($sources) && !empty($sources)) {
            update_option(GHPD_MIGRATED_V2_KEY, time(), false);
            return;
        }
        $v1 = get_option(GHPD_OPTION_KEY);
        if (!is_array($v1) || empty($v1['repo'])) {
            update_option(GHPD_MIGRATED_V2_KEY, time(), false);
            return;
        }
        $secret = (string) get_option(GHPD_WEBHOOK_SECRET_KEY, '');
        if ($secret === '') {
            $secret = bin2hex(random_bytes(24));
        }
        $source = [
            'id'             => wp_generate_password(8, false),
            'label'          => (string) ($v1['repo'] ?? ''),
            'repo'           => (string) ($v1['repo'] ?? ''),
            'branch'         => (string) ($v1['branch'] ?? 'main'),
            'token'          => (string) ($v1['token'] ?? ''),
            'mappings'       => (array) ($v1['mappings'] ?? []),
            'webhook_secret' => $secret,
        ];
        update_option(GHPD_SOURCES_KEY, [$source], false);
        update_option(GHPD_MIGRATED_V2_KEY, time(), false);
    }
}
