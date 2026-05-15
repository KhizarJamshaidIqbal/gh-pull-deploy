<?php
/**
 * GH Pull Deploy — admin UI (multi-source).
 *
 * Each "source" is a GitHub repo with its own branch, token, mappings,
 * and webhook secret. Users can add/remove sources. Deploy per-source.
 *
 * @package gh-pull-deploy
 */

if (!defined('ABSPATH')) {
    exit;
}

final class GHPullDeploy_Admin {

    public function __construct() {
        add_action('admin_menu', [$this, 'register_menu']);
        add_action('admin_init', [$this, 'register_settings']);
        add_action('admin_post_ghpd_deploy',       [$this, 'handle_deploy']);
        add_action('admin_post_ghpd_add_source',   [$this, 'handle_add_source']);
        add_action('admin_post_ghpd_delete_source', [$this, 'handle_delete_source']);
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
        register_setting('ghpd', GHPD_SOURCES_KEY, [
            'type'              => 'array',
            'sanitize_callback' => [$this, 'sanitize_sources'],
            'default'           => [],
        ]);
    }

    public function sanitize_sources(array $input): array {
        $existing = $this->get_sources();
        $existing_map = [];
        foreach ($existing as $s) {
            $existing_map[(string) $s['id']] = $s;
        }

        $clean = [];
        foreach ($input as $raw) {
            if (!is_array($raw)) continue;

            $id = trim((string) ($raw['id'] ?? ''));
            if ($id === '') continue;

            $old = $existing_map[$id] ?? $this->source_defaults();

            $s = $this->source_defaults();
            $s['id'] = $id;
            $s['label'] = sanitize_text_field((string) ($raw['label'] ?? $old['label']));

            if (!empty($raw['repo']) && preg_match('#^[\w.-]+/[\w.-]+$#', $raw['repo'])) {
                $s['repo'] = $raw['repo'];
            } else {
                $s['repo'] = $old['repo'];
            }

            if (!empty($raw['branch']) && preg_match('#^[\w./-]+$#', $raw['branch'])) {
                $s['branch'] = $raw['branch'];
            } else {
                $s['branch'] = $old['branch'];
            }

            $raw_token = trim((string) ($raw['token'] ?? ''), " \t\n\r\0\x0B\"'`");
            if ($raw_token !== '' && preg_match('#(ghp_|github_pat_|gho_)[A-Za-z0-9_]{20,255}#', $raw_token, $m)) {
                $s['token'] = $this->encrypt($m[0]);
            } else {
                $s['token'] = $old['token'];
            }

            $s['webhook_secret'] = $old['webhook_secret'];
            if (empty($s['webhook_secret'])) {
                $s['webhook_secret'] = bin2hex(random_bytes(24));
            }

            $s['mappings'] = [];
            if (!empty($raw['mappings']) && is_array($raw['mappings'])) {
                foreach ($raw['mappings'] as $row) {
                    if (!is_array($row)) continue;
                    $rp = trim((string) ($row['repo_path'] ?? ''), "/ \t\n\r\0\x0B");
                    $wp = trim((string) ($row['wp_path']   ?? ''), "/ \t\n\r\0\x0B");
                    if ($rp === '' || $wp === '') continue;
                    if (str_contains($rp, '..') || str_contains($wp, '..')) continue;
                    $s['mappings'][] = [
                        'repo_path' => $rp,
                        'wp_path'   => $wp,
                        'required'  => !empty($row['required']),
                    ];
                }
            }

            $clean[] = $s;
        }

        return $clean;
    }

    public function handle_add_source(): void {
        if (!current_user_can('manage_options')) wp_die('Unauthorized');
        check_admin_referer('ghpd_add_source');

        $sources = $this->get_sources();
        $sources[] = [
            'id'             => wp_generate_password(8, false),
            'label'          => __('New source', 'gh-pull-deploy'),
            'repo'           => '',
            'branch'         => 'main',
            'token'          => '',
            'mappings'       => [['repo_path' => '', 'wp_path' => '', 'required' => true]],
            'webhook_secret' => bin2hex(random_bytes(24)),
        ];
        update_option(GHPD_SOURCES_KEY, $sources, false);

        wp_safe_redirect(add_query_arg(['page' => 'gh-pull-deploy', 'added' => '1'], admin_url('tools.php')));
        exit;
    }

    public function handle_delete_source(): void {
        if (!current_user_can('manage_options')) wp_die('Unauthorized');
        check_admin_referer('ghpd_delete_source');

        $del_id = sanitize_text_field($_POST['source_id'] ?? '');
        if ($del_id === '') wp_die('Missing source_id');

        $sources = $this->get_sources();
        $sources = array_values(array_filter($sources, fn($s) => ($s['id'] ?? '') !== $del_id));
        update_option(GHPD_SOURCES_KEY, $sources, false);

        wp_safe_redirect(add_query_arg(['page' => 'gh-pull-deploy', 'deleted' => '1'], admin_url('tools.php')));
        exit;
    }

    public function handle_deploy(): void {
        if (!current_user_can('manage_options')) wp_die('Unauthorized');
        check_admin_referer('ghpd_deploy');

        $source_id = sanitize_text_field($_POST['source_id'] ?? '');
        $source = $this->find_source($source_id);

        if (!$source) {
            wp_safe_redirect(add_query_arg(
                ['page' => 'gh-pull-deploy', 'deploy_error' => 'source_not_found'],
                admin_url('tools.php')
            ));
            exit;
        }

        $token = $this->decrypt((string) ($source['token'] ?? ''));
        $mappings = (array) ($source['mappings'] ?? []);

        if (empty($token) || empty($source['repo']) || empty($mappings)) {
            wp_safe_redirect(add_query_arg(
                ['page' => 'gh-pull-deploy', 'deploy_error' => 'incomplete_config'],
                admin_url('tools.php')
            ));
            exit;
        }

        $deployer = new GHPullDeploy_Deployer();
        $result   = $deployer->deploy(
            (string) $source['repo'],
            (string) ($source['branch'] ?? 'main'),
            $token,
            $mappings
        );

        $log = (array) get_option(GHPD_LOG_KEY, []);
        $log[] = [
            'time'      => current_time('mysql'),
            'success'   => (bool) $result['success'],
            'message'   => 'manual: ' . (string) $result['message'],
            'commit'    => $result['commit_sha'] ?? null,
            'log'       => $result['log'] ?? [],
            'source_id' => $source_id,
            'label'     => (string) ($source['label'] ?? $source['repo']),
        ];
        update_option(GHPD_LOG_KEY, array_slice($log, -100), false);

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

        $sources     = $this->get_sources();
        $log         = (array) get_option(GHPD_LOG_KEY, []);
        $webhook_url = home_url('/?ghpd=webhook');
        $admin_post  = esc_url(admin_url('admin-post.php'));

        ?>
        <div class="wrap">
            <h1><?php esc_html_e('GH Pull Deploy', 'gh-pull-deploy'); ?></h1>
            <p><?php esc_html_e('Connect multiple GitHub repositories. Each source can auto-deploy via webhook or manual trigger.', 'gh-pull-deploy'); ?></p>

            <?php settings_errors(GHPD_SOURCES_KEY); ?>

            <?php if (empty($sources)) : ?>
                <div class="notice notice-info inline"><p><?php esc_html_e('No sources configured yet. Add your first source below.', 'gh-pull-deploy'); ?></p></div>
            <?php else : ?>

            <form method="post" action="options.php" autocomplete="off">
                <?php settings_fields('ghpd'); ?>

                <?php foreach ($sources as $idx => $source) :
                    $sid       = esc_attr($source['id']);
                    $ns        = esc_attr(GHPD_SOURCES_KEY) . '[' . $idx . ']';
                    $token_set = !empty($source['token']);
                    $mappings  = (array) ($source['mappings'] ?? []);
                    $secret    = (string) ($source['webhook_secret'] ?? '');
                    $is_ready  = $token_set && !empty($source['repo']) && !empty($mappings);
                    $border    = $is_ready ? '#00a32a' : '#dba617';
                ?>

                <div class="ghpd-source-card" style="background:#fff;border:1px solid #c3c4c7;border-left:4px solid <?php echo $border; ?>;padding:16px 20px;margin:16px 0;box-shadow:0 1px 1px rgba(0,0,0,.04);">
                    <input type="hidden" name="<?php echo $ns; ?>[id]" value="<?php echo $sid; ?>"/>

                    <h2 style="margin:0 0 12px;font-size:16px;">
                        <?php echo esc_html($source['label'] ?: $source['repo'] ?: __('New source', 'gh-pull-deploy')); ?>
                        <?php if ($is_ready) : ?>
                            <span style="color:#00a32a;font-size:12px;font-weight:normal;margin-left:8px;">&#x2713; <?php esc_html_e('Ready', 'gh-pull-deploy'); ?></span>
                        <?php else : ?>
                            <span style="color:#dba617;font-size:12px;font-weight:normal;margin-left:8px;"><?php esc_html_e('Incomplete', 'gh-pull-deploy'); ?></span>
                        <?php endif; ?>
                    </h2>

                    <table class="form-table" role="presentation" style="margin:0;">
                        <tr>
                            <th scope="row" style="width:140px;"><label><?php esc_html_e('Label', 'gh-pull-deploy'); ?></label></th>
                            <td><input type="text" name="<?php echo $ns; ?>[label]" value="<?php echo esc_attr($source['label']); ?>" class="regular-text" placeholder="My Plugin"/></td>
                        </tr>
                        <tr>
                            <th scope="row"><label><?php esc_html_e('GitHub repo', 'gh-pull-deploy'); ?></label></th>
                            <td><input type="text" name="<?php echo $ns; ?>[repo]" value="<?php echo esc_attr($source['repo']); ?>" class="regular-text" required pattern="^[\w.-]+/[\w.-]+$" placeholder="owner/repo-name"/></td>
                        </tr>
                        <tr>
                            <th scope="row"><label><?php esc_html_e('Branch', 'gh-pull-deploy'); ?></label></th>
                            <td><input type="text" name="<?php echo $ns; ?>[branch]" value="<?php echo esc_attr($source['branch']); ?>" class="regular-text" required placeholder="main"/></td>
                        </tr>
                        <tr>
                            <th scope="row"><label><?php esc_html_e('GitHub token', 'gh-pull-deploy'); ?></label></th>
                            <td>
                                <input type="password" name="<?php echo $ns; ?>[token]" value="" class="regular-text" autocomplete="off" placeholder="<?php echo esc_attr($token_set ? '••••  (leave blank to keep current)' : 'ghp_... or github_pat_...'); ?>"/>
                                <span style="margin-left:8px;font-style:italic;color:<?php echo $token_set ? '#1a7f37' : '#cf222e'; ?>;">
                                    <?php echo $token_set ? esc_html__('Token saved (encrypted).', 'gh-pull-deploy') : esc_html__('Not set.', 'gh-pull-deploy'); ?>
                                </span>
                            </td>
                        </tr>
                    </table>

                    <h3 style="font-size:14px;margin:16px 0 8px;"><?php esc_html_e('Mappings', 'gh-pull-deploy'); ?></h3>
                    <table class="widefat striped ghpd-mappings-table">
                        <thead><tr>
                            <th><?php esc_html_e('Repo path', 'gh-pull-deploy'); ?></th>
                            <th><?php esc_html_e('wp-content path', 'gh-pull-deploy'); ?></th>
                            <th style="width:70px;"><?php esc_html_e('Required', 'gh-pull-deploy'); ?></th>
                            <th style="width:70px;"><?php esc_html_e('Action', 'gh-pull-deploy'); ?></th>
                        </tr></thead>
                        <tbody class="ghpd-mappings-body" data-ns="<?php echo esc_attr($ns); ?>">
                            <?php
                            $rows = $mappings ?: [['repo_path' => '', 'wp_path' => '', 'required' => true]];
                            foreach ($rows as $mi => $row) :
                            ?>
                            <tr class="ghpd-mapping-row">
                                <td><input type="text" name="<?php echo $ns; ?>[mappings][<?php echo (int)$mi; ?>][repo_path]" value="<?php echo esc_attr($row['repo_path'] ?? ''); ?>" placeholder="folder/in/repo" style="width:100%;"/></td>
                                <td><input type="text" name="<?php echo $ns; ?>[mappings][<?php echo (int)$mi; ?>][wp_path]" value="<?php echo esc_attr($row['wp_path'] ?? ''); ?>" placeholder="plugins/my-plugin" style="width:100%;"/></td>
                                <td style="text-align:center;"><input type="checkbox" name="<?php echo $ns; ?>[mappings][<?php echo (int)$mi; ?>][required]" value="1" <?php checked(!empty($row['required'])); ?>/></td>
                                <td><button type="button" class="button-link ghpd-remove-row" style="color:#cf222e;">Remove</button></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                    <p><button type="button" class="button button-secondary ghpd-add-mapping-btn" data-ns="<?php echo esc_attr($ns); ?>">+ <?php esc_html_e('Add mapping', 'gh-pull-deploy'); ?></button></p>

                    <div style="display:flex;gap:16px;align-items:center;margin-top:12px;padding-top:12px;border-top:1px solid #f0f0f1;">
                        <details style="flex:1;">
                            <summary style="cursor:pointer;color:#646970;font-size:13px;"><?php esc_html_e('Webhook setup for this source', 'gh-pull-deploy'); ?></summary>
                            <table class="form-table" role="presentation" style="margin-top:8px;">
                                <tr><th style="width:120px;"><?php esc_html_e('Payload URL', 'gh-pull-deploy'); ?></th><td><input type="text" readonly class="regular-text code" value="<?php echo esc_attr($webhook_url); ?>" onclick="this.select();" style="width:100%;max-width:500px;"/></td></tr>
                                <tr><th><?php esc_html_e('Secret', 'gh-pull-deploy'); ?></th><td><input type="text" readonly class="regular-text code" value="<?php echo esc_attr($secret); ?>" onclick="this.select();" style="width:100%;max-width:500px;font-family:monospace;"/></td></tr>
                                <tr><th><?php esc_html_e('Content type', 'gh-pull-deploy'); ?></th><td><code>application/json</code></td></tr>
                                <tr><th><?php esc_html_e('Events', 'gh-pull-deploy'); ?></th><td><?php esc_html_e('Just the push event', 'gh-pull-deploy'); ?></td></tr>
                            </table>
                            <p class="description"><strong><?php esc_html_e('Configure on GitHub:', 'gh-pull-deploy'); ?></strong> <code>https://github.com/<?php echo esc_html($source['repo'] ?: 'OWNER/REPO'); ?>/settings/hooks/new</code></p>
                        </details>
                        <?php if (count($sources) > 1) : ?>
                        <form method="post" action="<?php echo $admin_post; ?>" style="margin:0;" onsubmit="return confirm('Delete this source?');">
                            <input type="hidden" name="action" value="ghpd_delete_source"/>
                            <input type="hidden" name="source_id" value="<?php echo $sid; ?>"/>
                            <?php wp_nonce_field('ghpd_delete_source'); ?>
                            <button type="submit" class="button-link" style="color:#cf222e;font-size:13px;"><?php esc_html_e('Delete source', 'gh-pull-deploy'); ?></button>
                        </form>
                        <?php endif; ?>
                    </div>
                </div>
                <?php endforeach; ?>

                <?php submit_button(__('Save all settings', 'gh-pull-deploy')); ?>
            </form>
            <?php endif; ?>

            <form method="post" action="<?php echo $admin_post; ?>" style="margin:8px 0 24px;">
                <input type="hidden" name="action" value="ghpd_add_source"/>
                <?php wp_nonce_field('ghpd_add_source'); ?>
                <button type="submit" class="button button-secondary"><?php esc_html_e('+ Add new source', 'gh-pull-deploy'); ?></button>
            </form>

            <hr/>
            <h2><?php esc_html_e('Deploy', 'gh-pull-deploy'); ?></h2>
            <?php if (empty($sources)) : ?>
                <p><em><?php esc_html_e('Add a source first.', 'gh-pull-deploy'); ?></em></p>
            <?php else : ?>
                <div style="display:flex;flex-wrap:wrap;gap:12px;">
                <?php foreach ($sources as $source) :
                    $is_ready = !empty($source['token']) && !empty($source['repo']) && !empty($source['mappings']);
                    $label    = esc_html($source['label'] ?: $source['repo'] ?: 'unnamed');
                ?>
                    <?php if ($is_ready) : ?>
                    <form method="post" action="<?php echo $admin_post; ?>">
                        <input type="hidden" name="action" value="ghpd_deploy"/>
                        <input type="hidden" name="source_id" value="<?php echo esc_attr($source['id']); ?>"/>
                        <?php wp_nonce_field('ghpd_deploy'); ?>
                        <?php submit_button(sprintf(__('Deploy %s', 'gh-pull-deploy'), $label), 'primary', 'submit', false); ?>
                    </form>
                    <?php else : ?>
                    <button class="button" disabled><?php printf(esc_html__('Deploy %s (incomplete)', 'gh-pull-deploy'), $label); ?></button>
                    <?php endif; ?>
                <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <hr/>
            <h2><?php esc_html_e('Recent deploys', 'gh-pull-deploy'); ?></h2>
            <?php $this->render_log($log); ?>
        </div>
        <?php $this->render_scripts(); ?>
        <?php
    }

    private function render_log(array $log): void {
        if (empty($log)) {
            echo '<p><em>' . esc_html__('No deploys yet.', 'gh-pull-deploy') . '</em></p>';
            return;
        }
        $latest_failed = empty(end($log)['success']);
        $count = count($log);
        $shown = min($count, 30);
        ?>
        <details<?php echo $latest_failed ? ' open' : ''; ?> style="margin-top:12px;">
            <summary style="cursor:pointer;font-weight:600;padding:6px 0;color:<?php echo $latest_failed ? '#cf222e' : '#1a7f37'; ?>;">
                <?php printf(esc_html__('Show last %1$d of %2$d deploys', 'gh-pull-deploy'), $shown, $count); ?>
            </summary>
            <table class="widefat striped" style="margin-top:8px;">
                <thead><tr>
                    <th style="width:150px;"><?php esc_html_e('Time', 'gh-pull-deploy'); ?></th>
                    <th style="width:130px;"><?php esc_html_e('Source', 'gh-pull-deploy'); ?></th>
                    <th style="width:60px;"><?php esc_html_e('Status', 'gh-pull-deploy'); ?></th>
                    <th style="width:90px;"><?php esc_html_e('Commit', 'gh-pull-deploy'); ?></th>
                    <th><?php esc_html_e('Message', 'gh-pull-deploy'); ?></th>
                </tr></thead>
                <tbody>
                <?php foreach (array_slice(array_reverse($log), 0, 30) as $row) :
                    $ok = !empty($row['success']);
                ?>
                    <tr>
                        <td><?php echo esc_html($row['time'] ?? ''); ?></td>
                        <td><?php echo esc_html($row['label'] ?? $row['source_id'] ?? '—'); ?></td>
                        <td><span style="color:<?php echo $ok ? '#1a7f37' : '#cf222e'; ?>;font-weight:600;"><?php echo $ok ? 'OK' : 'FAIL'; ?></span></td>
                        <td><code><?php echo esc_html(substr((string)($row['commit'] ?? ''), 0, 8)); ?></code></td>
                        <td><?php echo esc_html((string)($row['message'] ?? '')); ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </details>
        <?php
    }

    private function render_scripts(): void {
        ?>
        <script>
        (function () {
            function createInput(type, name, value, placeholder, style) {
                var el = document.createElement('input');
                el.type = type;
                el.name = name;
                el.value = value || '';
                if (placeholder) el.placeholder = placeholder;
                if (style) el.style.cssText = style;
                return el;
            }
            function createRemoveBtn() {
                var btn = document.createElement('button');
                btn.type = 'button';
                btn.className = 'button-link ghpd-remove-row';
                btn.style.color = '#cf222e';
                btn.textContent = 'Remove';
                btn.addEventListener('click', function () { btn.closest('tr').remove(); });
                return btn;
            }
            document.querySelectorAll('.ghpd-remove-row').forEach(function (btn) {
                btn.addEventListener('click', function () { btn.closest('tr').remove(); });
            });
            document.querySelectorAll('.ghpd-add-mapping-btn').forEach(function (btn) {
                btn.addEventListener('click', function () {
                    var ns   = btn.dataset.ns;
                    var body = btn.closest('.ghpd-source-card').querySelector('.ghpd-mappings-body');
                    var i    = body.querySelectorAll('tr').length;
                    var tr   = document.createElement('tr');
                    tr.className = 'ghpd-mapping-row';
                    var td1 = document.createElement('td');
                    td1.appendChild(createInput('text', ns + '[mappings][' + i + '][repo_path]', '', 'folder/in/repo', 'width:100%'));
                    var td2 = document.createElement('td');
                    td2.appendChild(createInput('text', ns + '[mappings][' + i + '][wp_path]', '', 'plugins/my-plugin', 'width:100%'));
                    var td3 = document.createElement('td');
                    td3.style.textAlign = 'center';
                    td3.appendChild(createInput('checkbox', ns + '[mappings][' + i + '][required]', '1', null, null));
                    var td4 = document.createElement('td');
                    td4.appendChild(createRemoveBtn());
                    tr.appendChild(td1);
                    tr.appendChild(td2);
                    tr.appendChild(td3);
                    tr.appendChild(td4);
                    body.appendChild(tr);
                });
            });
        })();
        </script>
        <?php
    }

    private function get_sources(): array {
        $sources = get_option(GHPD_SOURCES_KEY);
        return is_array($sources) ? $sources : [];
    }

    private function find_source(string $id): ?array {
        foreach ($this->get_sources() as $s) {
            if (($s['id'] ?? '') === $id) return $s;
        }
        return null;
    }

    private function source_defaults(): array {
        return ['id' => '', 'label' => '', 'repo' => '', 'branch' => 'main', 'token' => '', 'mappings' => [], 'webhook_secret' => ''];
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
        return $pt === false ? '' : $pt;
    }
}
