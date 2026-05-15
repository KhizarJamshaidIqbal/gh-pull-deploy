<?php
/**
 * Plugin Name:       GH Pull Deploy
 * Plugin URI:        https://github.com/KhizarJamshaidIqbal/niagara-blog-custom
 * Description:       Pulls a GitHub repository on push (via webhook) or on demand, and syncs configurable folder mappings into wp-content. Generic — works for any WP site that wants GitOps-style auto-deploy.
 * Version:           0.2.1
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

define('GHPD_VERSION', '0.2.1');
define('GHPD_FILE', __FILE__);
define('GHPD_DIR', plugin_dir_path(__FILE__));
define('GHPD_URL', plugin_dir_url(__FILE__));

define('GHPD_OPTION_KEY',         'ghpd_settings');
define('GHPD_LOG_KEY',            'ghpd_log');
define('GHPD_WEBHOOK_SECRET_KEY', 'ghpd_webhook_secret');
define('GHPD_DEPLOY_LOCK_KEY',    'ghpd_running');
define('GHPD_MIGRATED_FLAG_KEY',  'ghpd_migrated_from_niagara');

require_once GHPD_DIR . 'includes/class-deployer.php';
require_once GHPD_DIR . 'includes/class-admin.php';
require_once GHPD_DIR . 'includes/class-webhook.php';

/**
 * Bootstrap admin UI + register webhook listener + run lazy migration.
 */
add_action('plugins_loaded', function () {
    GHPullDeploy_Migration::maybe_run();
    if (is_admin()) {
        new GHPullDeploy_Admin();
    }
    GHPullDeploy_Webhook::register();
});

/**
 * Cron callback for async webhook-triggered deploys.
 */
add_action('ghpd_run_webhook_deploy', function () {
    GHPullDeploy_Webhook::run_async_deploy();
});

/**
 * Activation: enforce PHP 8.1+, seed webhook secret, run migration.
 */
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

    if (empty(get_option(GHPD_WEBHOOK_SECRET_KEY))) {
        update_option(GHPD_WEBHOOK_SECRET_KEY, bin2hex(random_bytes(24)), false);
    }
});

/**
 * One-shot migration from the predecessor `niagara-deployer` plugin.
 * Copies token, webhook secret, deploy log; seeds a single default mapping
 * for the niagara-child theme so the existing auto-sync keeps working.
 *
 * Idempotent: short-circuits via the `ghpd_migrated_from_niagara` flag.
 */
class GHPullDeploy_Migration {

    public static function maybe_run(): void {
        if (get_option(GHPD_MIGRATED_FLAG_KEY)) {
            return;
        }

        $old_settings = get_option('niagara_deployer_settings');
        $old_secret   = get_option('niagara_deployer_webhook_secret');
        $old_log      = get_option('niagara_deployer_log');

        // Nothing to migrate.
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
                    [
                        'repo_path' => 'child-theme/niagara-child',
                        'wp_path'   => 'themes/niagara-child',
                        'required'  => true,
                    ],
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
}
