<?php
/**
 * GH Pull Deploy — admin UI.
 *
 * Settings page: repo, branch, token (AJAX), mappings table, deploy now,
 * recent deploys log, GitHub webhook configuration display.
 *
 * @package gh-pull-deploy
 */

if (!defined('ABSPATH')) {
    exit;
}

class GHPullDeploy_Admin {

    public function __construct() {
        add_action('admin_menu', [$this, 'register_menu']);
        add_action('admin_init', [$this, 'register_settings']);
        add_action('admin_post_ghpd_deploy',          [$this, 'handle_deploy']);
        add_action('admin_post_ghpd_regen_secret',    [$this, 'handle_regen_secret']);
        add_action('wp_ajax_ghpd_save_token',         [$this, 'ajax_save_token']);
    }

    public function register_menu(): void {
        add_management_page(
            __('GH Pull Deploy', 'gh-pull-deploy'),
            __('GH Pull Deploy', 'gh-pull-deploy'),
            'manage_options',
            'gh-pull-deploy',
            [$this, 'render_page']
        );
    }

    public function register_settings(): void {
        register_setting(
            'ghpd',
            GHPD_OPTION_KEY,
            [
                'type'              => 'array',
                'sanitize_callback' => [$this, 'sanitize_settings'],
                'default'           => $this->defaults(),
            ]
        );
    }

    private function defaults(): array {
        return [
            'repo'     => '',
            'branch'   => 'main',
            'token'    => '',
            'mappings' => [],
        ];
    }

    public function sanitize_settings(array $input): array {
        $existing = (array) get_option(GHPD_OPTION_KEY, $this->defaults());
        $clean = $this->defaults();
        $clean['token'] = $existing['token'] ?? '';

        if (!empty($input['repo']) && preg_match('#^[\w.-]+/[\w.-]+$#', $input['repo'])) {
            $clean['repo'] = $input['repo'];
        } else {
            $clean['repo'] = $existing['repo'] ?? '';
        }
        if (!empty($input['branch']) && preg_match('#^[\w./-]+$#', $input['branch'])) {
            $clean['branch'] = $input['branch'];
        } else {
            $clean['branch'] = $existing['branch'] ?? 'main';
        }

        $clean['mappings'] = [];
        if (!empty($input['mappings']) && is_array($input['mappings'])) {
            foreach ($input['mappings'] as $row) {
                if (!is_array($row)) continue;
                $rp = trim((string) ($row['repo_path'] ?? ''), "/ \t\n\r\0\x0B");
                $wp = trim((string) ($row['wp_path']   ?? ''), "/ \t\n\r\0\x0B");
                if ($rp === '' || $wp === '') continue;
                if (str_contains($rp, '..') || str_contains($wp, '..')) continue;
                $clean['mappings'][] = [
                    'repo_path' => $rp,
                    'wp_path'   => $wp,
                    'required'  => !empty($row['required']),
                ];
            }
        }

        return $clean;
    }

    public function ajax_save_token(): void {
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Unauthorized'], 403);
        }
        check_ajax_referer('ghpd_save_token', 'nonce');

        $raw  = file_get_contents('php://input');
        $body = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($body)) {
            wp_send_json_error(['message' => 'Invalid JSON body'], 400);
        }

        $token = trim((string) ($body['token'] ?? ''), " \t\n\r\0\x0B\"'`");
        if (!preg_match('#(ghp_|github_pat_|gho_)[A-Za-z0-9_]{20,255}#', $token, $m)) {
            wp_send_json_error([
                'message'         => 'No valid GitHub PAT found in request body.',
                'received_length' => strlen($token),
            ], 422);
        }

        $opt = (array) get_option(GHPD_OPTION_KEY, $this->defaults());
        $opt['token'] = $this->encrypt($m[0]);
        update_option(GHPD_OPTION_KEY, $opt, false);

        wp_send_json_success([
            'message' => 'Token saved (encrypted in DB).',
            'length'  => strlen($m[0]),
        ]);
    }

    public function handle_regen_secret(): void {
        if (!current_user_can('manage_options')) wp_die('Unauthorized');
        check_admin_referer('ghpd_regen_secret');
        update_option(GHPD_WEBHOOK_SECRET_KEY, bin2hex(random_bytes(24)), false);
        wp_safe_redirect(add_query_arg(['page' => 'gh-pull-deploy', 'secret_regen' => '1'], admin_url('tools.php')));
        exit;
    }

    public function handle_deploy(): void {
        if (!current_user_can('manage_options')) wp_die('Unauthorized');
        check_admin_referer('ghpd_deploy');

        $settings = (array) get_option(GHPD_OPTION_KEY, $this->defaults());
        $token = $this->decrypt((string) ($settings['token'] ?? ''));
        $mappings = (array) ($settings['mappings'] ?? []);

        if (empty($token) || empty($settings['repo']) || empty($mappings)) {
            wp_safe_redirect(add_query_arg(
                ['page' => 'gh-pull-deploy', 'deploy_error' => 'incomplete_config'],
                admin_url('tools.php')
            ));
            exit;
        }

        $deployer = new GHPullDeploy_Deployer();
        $result   = $deployer->deploy(
            (string) $settings['repo'],
            (string) ($settings['branch'] ?? 'main'),
            $token,
            $mappings
        );

        $log = (array) get_option(GHPD_LOG_KEY, []);
        $log[] = [
            'time'    => current_time('mysql'),
            'success' => (bool) $result['success'],
            'message' => 'manual: ' . (string) $result['message'],
            'commit'  => $result['commit_sha'] ?? null,
            'log'     => $result['log'] ?? [],
        ];
        update_option(GHPD_LOG_KEY, array_slice($log, -50), false);

        wp_safe_redirect(add_query_arg(
            ['page' => 'gh-pull-deploy', 'deploy_success' => $result['success'] ? '1' : '0'],
            admin_url('tools.php')
        ));
        exit;
    }

    public function render_page(): void {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Insufficient permissions.', 'gh-pull-deploy'));
        }

        $settings  = (array) get_option(GHPD_OPTION_KEY, $this->defaults());
        $log       = (array) get_option(GHPD_LOG_KEY, []);
        $token_set = !empty($settings['token']);
        $mappings  = (array) ($settings['mappings'] ?? []);

        $webhook_secret = (string) get_option(GHPD_WEBHOOK_SECRET_KEY, '');
        if ($webhook_secret === '') {
            $webhook_secret = bin2hex(random_bytes(24));
            update_option(GHPD_WEBHOOK_SECRET_KEY, $webhook_secret, false);
        }
        $webhook_url = home_url('/?ghpd=webhook');

        ?>
        <div class="wrap">
            <h1><?php echo esc_html__('GH Pull Deploy', 'gh-pull-deploy'); ?></h1>
            <p><?php echo esc_html__('Pull a GitHub repository on push (via webhook) or on demand, and sync configurable folder mappings into wp-content. See AI_GUIDE.md inside the plugin folder for setup help.', 'gh-pull-deploy'); ?></p>

            <?php settings_errors(GHPD_OPTION_KEY); ?>

            <h2><?php echo esc_html__('Repository', 'gh-pull-deploy'); ?></h2>
            <form method="post" action="options.php" autocomplete="off">
                <?php settings_fields('ghpd'); ?>
                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row"><label for="ghpd_repo"><?php echo esc_html__('GitHub repo', 'gh-pull-deploy'); ?></label></th>
                        <td>
                            <input type="text" id="ghpd_repo" name="<?php echo esc_attr(GHPD_OPTION_KEY); ?>[repo]" value="<?php echo esc_attr($settings['repo']); ?>" class="regular-text" required pattern="^[\w.-]+/[\w.-]+$"/>
                            <p class="description"><?php echo esc_html__('Format: owner/repo-name', 'gh-pull-deploy'); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="ghpd_branch"><?php echo esc_html__('Branch', 'gh-pull-deploy'); ?></label></th>
                        <td><input type="text" id="ghpd_branch" name="<?php echo esc_attr(GHPD_OPTION_KEY); ?>[branch]" value="<?php echo esc_attr($settings['branch']); ?>" class="regular-text" required/></td>
                    </tr>
                    <tr>
                        <th scope="row"><?php echo esc_html__('GitHub token', 'gh-pull-deploy'); ?></th>
                        <td>
                            <button type="button" id="ghpd-set-token-btn" class="button button-secondary"><?php echo esc_html($token_set ? __('Replace GitHub token', 'gh-pull-deploy') : __('Set GitHub token', 'gh-pull-deploy')); ?></button>
                            <span id="ghpd-token-status" style="margin-left: 12px; font-style: italic; color: #646970;"><?php echo $token_set ? esc_html__('Token: saved (encrypted in DB).', 'gh-pull-deploy') : esc_html__('Token: not yet set.', 'gh-pull-deploy'); ?></span>
                            <p class="description"><?php echo esc_html__('Click to paste a fine-grained PAT via dialog. Saved via AJAX (no form, bypasses browser autofill).', 'gh-pull-deploy'); ?></p>
                            <script>
                                (function () {
                                    var btn    = document.getElementById('ghpd-set-token-btn');
                                    var status = document.getElementById('ghpd-token-status');
                                    if (!btn || !status) return;
                                    var ajaxUrl = <?php echo wp_json_encode(admin_url('admin-ajax.php')); ?>;
                                    var nonce   = <?php echo wp_json_encode(wp_create_nonce('ghpd_save_token')); ?>;
                                    var pat = /(ghp_|github_pat_|gho_)[A-Za-z0-9_]{20,255}/;
                                    btn.addEventListener('click', async function () {
                                        var entered = window.prompt('Paste your GitHub Personal Access Token (PAT).');
                                        if (entered === null) return;
                                        entered = String(entered).trim();
                                        var m = entered.match(pat);
                                        if (!m) { window.alert('No valid PAT pattern found.'); return; }
                                        status.textContent = 'Saving…';
                                        status.style.color = '#646970';
                                        try {
                                            var resp = await fetch(ajaxUrl + '?action=ghpd_save_token&nonce=' + encodeURIComponent(nonce), {
                                                method: 'POST',
                                                credentials: 'same-origin',
                                                headers: { 'Content-Type': 'application/json' },
                                                body: JSON.stringify({ token: m[0] })
                                            });
                                            var data = await resp.json();
                                            if (data && data.success) {
                                                status.textContent = '✓ Token saved (' + (data.data && data.data.length) + ' chars). Reload to enable Deploy now.';
                                                status.style.color = '#1a7f37';
                                                btn.textContent = <?php echo wp_json_encode(__('Replace GitHub token', 'gh-pull-deploy')); ?>;
                                            } else {
                                                status.textContent = '✗ ' + (data && data.data && data.data.message ? data.data.message : 'Unknown error');
                                                status.style.color = '#cf222e';
                                            }
                                        } catch (e) {
                                            status.textContent = '✗ Network error: ' + e.message;
                                            status.style.color = '#cf222e';
                                        }
                                    });
                                })();
                            </script>
                        </td>
                    </tr>
                </table>

                <h2><?php echo esc_html__('Mappings', 'gh-pull-deploy'); ?></h2>
                <p class="description"><?php echo esc_html__('Each row says: copy <repo_path> from the repo into wp-content/<wp_path>/. Tick "Required" to fail the deploy if source is missing; otherwise the mapping is skipped. Path traversal (..) is rejected.', 'gh-pull-deploy'); ?></p>
                <table class="widefat striped" id="ghpd-mappings-table">
                    <thead><tr>
                        <th><?php echo esc_html__('Repo path', 'gh-pull-deploy'); ?></th>
                        <th><?php echo esc_html__('wp-content path', 'gh-pull-deploy'); ?></th>
                        <th style="width: 90px;"><?php echo esc_html__('Required', 'gh-pull-deploy'); ?></th>
                        <th style="width: 90px;"><?php echo esc_html__('Action', 'gh-pull-deploy'); ?></th>
                    </tr></thead>
                    <tbody id="ghpd-mappings-body">
                        <?php
                        $rows = $mappings;
                        if (empty($rows)) $rows = [['repo_path' => '', 'wp_path' => '', 'required' => true]];
                        foreach ($rows as $i => $row) :
                            $rp  = esc_attr($row['repo_path'] ?? '');
                            $wp  = esc_attr($row['wp_path']   ?? '');
                            $req = !empty($row['required']);
                            $ns  = esc_attr(GHPD_OPTION_KEY);
                        ?>
                        <tr class="ghpd-mapping-row">
                            <td><input type="text" name="<?php echo $ns; ?>[mappings][<?php echo (int)$i; ?>][repo_path]" value="<?php echo $rp; ?>" placeholder="child-theme/my-theme" class="regular-text" style="width: 100%;"/></td>
                            <td><input type="text" name="<?php echo $ns; ?>[mappings][<?php echo (int)$i; ?>][wp_path]" value="<?php echo $wp; ?>" placeholder="themes/my-theme" class="regular-text" style="width: 100%;"/></td>
                            <td style="text-align: center;"><input type="checkbox" name="<?php echo $ns; ?>[mappings][<?php echo (int)$i; ?>][required]" value="1" <?php checked($req); ?>/></td>
                            <td><button type="button" class="button-link ghpd-remove-row" style="color:#cf222e;"><?php echo esc_html__('Remove', 'gh-pull-deploy'); ?></button></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
                <p><button type="button" id="ghpd-add-row" class="button button-secondary">+ <?php echo esc_html__('Add mapping', 'gh-pull-deploy'); ?></button></p>
                <script>
                (function () {
                    var body = document.getElementById('ghpd-mappings-body');
                    var ns = <?php echo wp_json_encode(GHPD_OPTION_KEY); ?>;
                    function bindRemove(row) {
                        var btn = row.querySelector('.ghpd-remove-row');
                        if (btn) btn.addEventListener('click', function () { row.remove(); });
                    }
                    document.querySelectorAll('.ghpd-mapping-row').forEach(bindRemove);
                    document.getElementById('ghpd-add-row').addEventListener('click', function () {
                        var i = body.querySelectorAll('tr').length;
                        var tr = document.createElement('tr');
                        tr.className = 'ghpd-mapping-row';
                        tr.innerHTML =
                            '<td><input type="text" name="' + ns + '[mappings][' + i + '][repo_path]" value="" placeholder="folder/in/repo" class="regular-text" style="width:100%;"/></td>' +
                            '<td><input type="text" name="' + ns + '[mappings][' + i + '][wp_path]"   value="" placeholder="themes/my-theme or plugins/my-plugin" class="regular-text" style="width:100%;"/></td>' +
                            '<td style="text-align:center;"><input type="checkbox" name="' + ns + '[mappings][' + i + '][required]" value="1"/></td>' +
                            '<td><button type="button" class="button-link ghpd-remove-row" style="color:#cf222e;">Remove</button></td>';
                        body.appendChild(tr);
                        bindRemove(tr);
                    });
                })();
                </script>

                <?php submit_button(__('Save settings', 'gh-pull-deploy')); ?>
            </form>

            <hr/>

            <h2><?php echo esc_html__('Deploy', 'gh-pull-deploy'); ?></h2>
            <?php if (!$token_set || empty($settings['repo']) || empty($mappings)) : ?>
                <div class="notice notice-warning inline"><p><?php echo esc_html__('Set repo, token, and at least one mapping before deploying.', 'gh-pull-deploy'); ?></p></div>
            <?php else : ?>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                    <input type="hidden" name="action" value="ghpd_deploy"/>
                    <?php wp_nonce_field('ghpd_deploy'); ?>
                    <p>
                        <?php
                        printf(
                            esc_html__('Pull latest from %1$s @ %2$s and sync %3$d mapping(s)?', 'gh-pull-deploy'),
                            '<code>' . esc_html($settings['repo']) . '</code>',
                            '<code>' . esc_html($settings['branch']) . '</code>',
                            count($mappings)
                        );
                        ?>
                    </p>
                    <?php submit_button(__('Deploy now', 'gh-pull-deploy'), 'primary large', 'submit', false); ?>
                </form>
            <?php endif; ?>

            <hr/>

            <h2><?php echo esc_html__('Recent deploys', 'gh-pull-deploy'); ?></h2>
            <?php if (empty($log)) : ?>
                <p><em><?php echo esc_html__('No deploys yet.', 'gh-pull-deploy'); ?></em></p>
            <?php else :
                $latest        = end($log);
                $latest_failed = empty($latest['success']);
                $count         = count($log);
                $shown         = min($count, 20);
                $latest_label  = $latest_failed
                    ? __('latest FAILED', 'gh-pull-deploy')
                    : __('latest OK', 'gh-pull-deploy');
                ?>
                <details<?php echo $latest_failed ? ' open' : ''; ?> style="margin-top:12px;">
                    <summary style="cursor:pointer;font-weight:600;padding:6px 0;color:<?php echo $latest_failed ? '#cf222e' : '#1a7f37'; ?>;">
                        <?php
                        printf(
                            /* translators: 1: shown count, 2: total count, 3: latest status label */
                            esc_html__('Show last %1$d of %2$d deploys (%3$s)', 'gh-pull-deploy'),
                            (int) $shown,
                            (int) $count,
                            esc_html($latest_label)
                        );
                        ?>
                    </summary>
                    <table class="widefat striped" style="margin-top:8px;">
                        <thead><tr>
                            <th style="width: 160px;"><?php echo esc_html__('Time', 'gh-pull-deploy'); ?></th>
                            <th style="width: 80px;"><?php echo esc_html__('Status', 'gh-pull-deploy'); ?></th>
                            <th style="width: 110px;"><?php echo esc_html__('Commit', 'gh-pull-deploy'); ?></th>
                            <th><?php echo esc_html__('Message / Log', 'gh-pull-deploy'); ?></th>
                        </tr></thead>
                        <tbody>
                        <?php foreach (array_slice(array_reverse($log), 0, 20) as $row) : ?>
                            <tr>
                                <td><?php echo esc_html($row['time'] ?? ''); ?></td>
                                <td>
                                    <?php $ok = !empty($row['success']); ?>
                                    <span style="color:<?php echo $ok ? '#1a7f37' : '#cf222e'; ?>;font-weight:600;"><?php echo $ok ? 'OK' : 'FAIL'; ?></span>
                                </td>
                                <td><code><?php echo esc_html(substr((string)($row['commit'] ?? ''), 0, 8)); ?></code></td>
                                <td>
                                    <?php echo esc_html((string)($row['message'] ?? '')); ?>
                                    <?php if (!empty($row['log']) && is_array($row['log'])) : ?>
                                        <details><summary style="cursor:pointer;color:#646970;"><?php echo esc_html__('Show log', 'gh-pull-deploy'); ?></summary>
                                            <pre style="white-space:pre-wrap;background:#f6f7f7;padding:8px;font-size:11px;"><?php echo esc_html(implode("\n", $row['log'])); ?></pre>
                                        </details>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </details>
            <?php endif; ?>

            <hr/>

            <h2><?php echo esc_html__('Auto-deploy via GitHub webhook', 'gh-pull-deploy'); ?></h2>
            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><?php echo esc_html__('Payload URL', 'gh-pull-deploy'); ?></th>
                    <td><input type="text" readonly class="regular-text code" value="<?php echo esc_attr($webhook_url); ?>" onclick="this.select();" style="width: 100%; max-width: 700px;"/></td>
                </tr>
                <tr>
                    <th scope="row"><?php echo esc_html__('Secret', 'gh-pull-deploy'); ?></th>
                    <td>
                        <input type="text" readonly class="regular-text code" value="<?php echo esc_attr($webhook_secret); ?>" onclick="this.select();" style="width: 100%; max-width: 700px; font-family: ui-monospace, monospace;"/>
                        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="display:inline-block; margin-left:10px;">
                            <input type="hidden" name="action" value="ghpd_regen_secret"/>
                            <?php wp_nonce_field('ghpd_regen_secret'); ?>
                            <button type="submit" class="button button-link" onclick="return confirm('Regenerate secret? You must update GitHub repo webhook with the new value.');"><?php echo esc_html__('Regenerate', 'gh-pull-deploy'); ?></button>
                        </form>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><?php echo esc_html__('Content type', 'gh-pull-deploy'); ?></th>
                    <td><code>application/json</code></td>
                </tr>
                <tr>
                    <th scope="row"><?php echo esc_html__('Events', 'gh-pull-deploy'); ?></th>
                    <td><?php echo esc_html__('Just the push event', 'gh-pull-deploy'); ?></td>
                </tr>
            </table>
            <p>
                <strong><?php echo esc_html__('Configure on GitHub:', 'gh-pull-deploy'); ?></strong>
                <code>https://github.com/<?php echo esc_html($settings['repo'] ?: 'OWNER/REPO'); ?>/settings/hooks/new</code>
            </p>
            <p class="description"><?php echo esc_html__('Pushes to the watched branch trigger an async deploy. The legacy ?nd_webhook=1 URL is also accepted for sites migrated from niagara-deployer.', 'gh-pull-deploy'); ?></p>
        </div>
        <?php
    }

    private function encrypt(string $plain): string {
        if (!function_exists('openssl_encrypt')) return base64_encode($plain);
        $key = hash('sha256', wp_salt('auth'), true);
        $iv  = random_bytes(16);
        $ct  = openssl_encrypt($plain, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv);
        if ($ct === false) return base64_encode($plain);
        return 'enc:' . base64_encode($iv . $ct);
    }

    private function decrypt(string $stored): string {
        if (empty($stored)) return '';
        if (strpos($stored, 'enc:') !== 0) return (string) base64_decode($stored, true);
        if (!function_exists('openssl_decrypt')) return '';
        $raw = base64_decode(substr($stored, 4), true);
        if ($raw === false || strlen($raw) < 17) return '';
        $iv  = substr($raw, 0, 16);
        $ct  = substr($raw, 16);
        $key = hash('sha256', wp_salt('auth'), true);
        $pt  = openssl_decrypt($ct, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv);
        if ($pt === false) return '';
        return $pt;
    }
}
