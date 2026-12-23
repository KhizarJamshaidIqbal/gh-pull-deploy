<?php
/**
 * GH Pull Deploy — admin UI (multi-source, v0.3.0).
 *
 * Modern GitHub/Vercel-inspired dashboard. Each "source" is a GitHub repo
 * with its own branch, token, mappings, and webhook secret.
 *
 * @package gh-pull-deploy
 */

if (!defined('ABSPATH')) {
    exit;
}

final class GHPullDeploy_Admin {

    /** @var array<string, string> source ID => a new webhook secret, to be let through by sanitize_sources() */
    private array $new_secrets = [];

    public function __construct() {
        add_action('admin_menu', [$this, 'register_menu']);
        add_action('admin_init', [$this, 'register_settings']);
        add_action('admin_post_ghpd_deploy',       [$this, 'handle_deploy']);
        add_action('admin_post_ghpd_redeploy',     [$this, 'handle_redeploy']);
        add_action('admin_post_ghpd_add_source',   [$this, 'handle_add_source']);
        add_action('admin_post_ghpd_delete_source', [$this, 'handle_delete_source']);
        add_action('admin_post_ghpd_new_secret',   [$this, 'handle_new_secret']);
        add_action('wp_ajax_ghpd_list_commits',    [$this, 'handle_list_commits']);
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

    /* ═══════════════════ Sanitize ═══════════════════ */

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

            $s['webhook_secret'] = $this->new_secrets[$id] ?? $old['webhook_secret'];
            if (empty($s['webhook_secret'])) {
                $s['webhook_secret'] = bin2hex(random_bytes(24));
            }

            $s['allow_delete_first'] = !empty($raw['allow_delete_first']);

            $s['mappings'] = [];
            if (!empty($raw['mappings']) && is_array($raw['mappings'])) {
                foreach ($raw['mappings'] as $row) {
                    if (!is_array($row)) continue;
                    $rp = trim((string) ($row['repo_path'] ?? ''), "/ \t\n\r\0\x0B");
                    $wp = trim((string) ($row['wp_path']   ?? ''), "/ \t\n\r\0\x0B");
                    if ($rp === '' || $wp === '') continue;
                    if (str_contains($rp, '..') || str_contains($wp, '..')) continue;
                    $s['mappings'][] = ['repo_path' => $rp, 'wp_path' => $wp, 'required' => !empty($row['required'])];
                }
            }

            $clean[] = $s;
        }
        return $clean;
    }

    /* ═══════════════════ Action Handlers ═══════════════════ */

    public function handle_add_source(): void {
        if (!current_user_can('manage_options')) wp_die('Unauthorized');
        check_admin_referer('ghpd_add_source');
        $sources = $this->get_sources();
        $id      = wp_generate_password(8, false);
        $sources[] = [
            'id' => $id, 'label' => '', 'repo' => '', 'branch' => 'main',
            'token' => '', 'mappings' => [['repo_path' => '', 'wp_path' => '', 'required' => true]],
            'webhook_secret' => bin2hex(random_bytes(24)),
        ];
        update_option(GHPD_SOURCES_KEY, $sources, false);
        $this->show_secret_once($id);
        wp_safe_redirect(add_query_arg(['page' => 'gh-pull-deploy', 'added' => '1'], admin_url('tools.php')));
        exit;
    }

    public function handle_delete_source(): void {
        if (!current_user_can('manage_options')) wp_die('Unauthorized');
        check_admin_referer('ghpd_delete_source');
        $del_id = sanitize_text_field($_POST['source_id'] ?? '');
        if ($del_id === '') wp_die('Missing source_id');
        $sources = array_values(array_filter($this->get_sources(), fn($s) => ($s['id'] ?? '') !== $del_id));
        update_option(GHPD_SOURCES_KEY, $sources, false);
        GHPullDeploy_Central::forget_source($del_id);
        wp_safe_redirect(add_query_arg(['page' => 'gh-pull-deploy', 'deleted' => '1'], admin_url('tools.php')));
        exit;
    }

    public function handle_new_secret(): void {
        if (!current_user_can('manage_options')) wp_die('Unauthorized');
        check_admin_referer('ghpd_new_secret');
        $is_made = $this->replace_secret(sanitize_text_field($_POST['source_id'] ?? ''));
        wp_safe_redirect(add_query_arg(['page' => 'gh-pull-deploy'] + ($is_made ? ['new_secret' => '1'] : ['deploy_error' => 'source_not_found']), admin_url('tools.php')));
        exit;
    }

    /**
     * From now on only the new secret opens the webhook of this source. The counter starts again, and a
     * deploy of CSM Central that still waits is dropped: somebody else may have sent it with the old secret.
     */
    public function replace_secret(string $source_id): bool {
        if ($this->find_source($source_id) === null) {
            return false;
        }
        $this->new_secrets = [$source_id => bin2hex(random_bytes(24))];
        $sources = array_map(
            fn(array $s) => ($s['id'] ?? '') === $source_id ? ['webhook_secret' => $this->new_secrets[$source_id]] + $s : $s,
            $this->get_sources()
        );
        if (update_option(GHPD_SOURCES_KEY, $sources, false)) {
            GHPullDeploy_Central::forget_source($source_id); // Not while the old secret still works.
        }
        $this->new_secrets = [];
        $this->show_secret_once($source_id);
        return true;
    }

    /** Only the source ID is noted, not the secret. */
    private function show_secret_once(string $source_id): void {
        set_transient('ghpd_show_secret_' . get_current_user_id(), $source_id, 5 * MINUTE_IN_SECONDS);
    }

    /** The source whose new secret this user has not seen yet, or ''. */
    private function take_secret_to_show(): string {
        $key = 'ghpd_show_secret_' . get_current_user_id();
        $id  = (string) get_transient($key);
        if ($id !== '') {
            delete_transient($key);
        }
        return $id;
    }

    public function handle_deploy(): void {
        if (!current_user_can('manage_options')) wp_die('Unauthorized');
        check_admin_referer('ghpd_deploy');
        $source_id = sanitize_text_field($_POST['source_id'] ?? '');
        $source = $this->find_source($source_id);
        if (!$source) {
            wp_safe_redirect(add_query_arg(['page' => 'gh-pull-deploy', 'deploy_error' => 'source_not_found'], admin_url('tools.php')));
            exit;
        }
        $token = $this->decrypt((string) ($source['token'] ?? ''));
        $mappings = (array) ($source['mappings'] ?? []);
        if (empty($token) || empty($source['repo']) || empty($mappings)) {
            wp_safe_redirect(add_query_arg(['page' => 'gh-pull-deploy', 'deploy_error' => 'incomplete_config'], admin_url('tools.php')));
            exit;
        }
        $deployer = new GHPullDeploy_Deployer();
        $result = $deployer->deploy((string) $source['repo'], (string) ($source['branch'] ?? 'main'), $token, $mappings, '', !empty($source['allow_delete_first']), $source_id);
        $log = (array) get_option(GHPD_LOG_KEY, []);
        $log[] = [
            'time' => current_time('mysql'), 'success' => (bool) $result['success'],
            'message' => 'manual: ' . (string) $result['message'], 'commit' => $result['commit_sha'] ?? null,
            'commit_message' => $result['commit_message'] ?? null, 'commit_author' => $result['commit_author'] ?? null,
            'repo' => (string) ($source['repo'] ?? ''),
            'log' => $result['log'] ?? [], 'source_id' => $source_id, 'label' => (string) ($source['label'] ?? $source['repo']),
        ];
        update_option(GHPD_LOG_KEY, array_slice($log, -100), false);
        wp_safe_redirect(add_query_arg(['page' => 'gh-pull-deploy', 'deploy_success' => $result['success'] ? '1' : '0'], admin_url('tools.php')));
        exit;
    }

    /**
     * Redeploy a specific past commit (rollback / roll-forward).
     *
     * Pulls that exact commit's code into wp-content. Non-destructive to GitHub —
     * the repo and its branch are untouched; this only changes what is live, and is
     * fully reversible by deploying the branch HEAD again. Separate from handle_deploy()
     * so the normal "deploy latest" path is unaffected.
     */
    public function handle_redeploy(): void {
        if (!current_user_can('manage_options')) wp_die('Unauthorized');
        check_admin_referer('ghpd_redeploy');

        $source_id = sanitize_text_field($_POST['source_id'] ?? '');
        $commit    = strtolower(trim((string) ($_POST['commit'] ?? '')));

        if (!preg_match('#^[0-9a-f]{7,40}$#', $commit)) {
            wp_safe_redirect(add_query_arg(['page' => 'gh-pull-deploy', 'deploy_error' => 'bad_commit'], admin_url('tools.php')));
            exit;
        }

        $source = $this->find_source($source_id);
        if (!$source) {
            wp_safe_redirect(add_query_arg(['page' => 'gh-pull-deploy', 'deploy_error' => 'source_not_found'], admin_url('tools.php')));
            exit;
        }

        $token    = $this->decrypt((string) ($source['token'] ?? ''));
        $mappings = (array) ($source['mappings'] ?? []);
        if (empty($token) || empty($source['repo']) || empty($mappings)) {
            wp_safe_redirect(add_query_arg(['page' => 'gh-pull-deploy', 'deploy_error' => 'incomplete_config'], admin_url('tools.php')));
            exit;
        }

        $deployer = new GHPullDeploy_Deployer();
        $result   = $deployer->deploy((string) $source['repo'], (string) ($source['branch'] ?? 'main'), $token, $mappings, $commit, !empty($source['allow_delete_first']), $source_id);

        $log = (array) get_option(GHPD_LOG_KEY, []);
        $log[] = [
            'time' => current_time('mysql'), 'success' => (bool) $result['success'],
            'message' => 'redeploy ' . substr($commit, 0, 8) . ': ' . (string) $result['message'],
            'commit' => $result['commit_sha'] ?? $commit,
            'commit_message' => $result['commit_message'] ?? null, 'commit_author' => $result['commit_author'] ?? null,
            'repo' => (string) ($source['repo'] ?? ''),
            'log' => $result['log'] ?? [], 'source_id' => $source_id, 'label' => (string) ($source['label'] ?? $source['repo']),
        ];
        update_option(GHPD_LOG_KEY, array_slice($log, -100), false);

        wp_safe_redirect(add_query_arg(['page' => 'gh-pull-deploy', 'deploy_success' => $result['success'] ? '1' : '0'], admin_url('tools.php')));
        exit;
    }

    /**
     * AJAX: list recent commits for a source so the "Browse commits" picker can
     * show them. Read-only — fetches from GitHub and returns JSON; performs no
     * deploy and no writes. The actual deploy still goes through ghpd_redeploy.
     */
    public function handle_list_commits(): void {
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Unauthorized'], 403);
        }
        check_ajax_referer('ghpd_list_commits', 'nonce');

        $source_id = sanitize_text_field($_REQUEST['source_id'] ?? '');
        $source    = $this->find_source($source_id);
        if (!$source) {
            wp_send_json_error(['message' => __('Source not found.', 'gh-pull-deploy')], 404);
        }

        $token  = $this->decrypt((string) ($source['token'] ?? ''));
        $repo   = (string) ($source['repo'] ?? '');
        $branch = (string) ($source['branch'] ?? 'main');
        if ($token === '' || $repo === '') {
            wp_send_json_error(['message' => __('Source is missing a repo or token.', 'gh-pull-deploy')], 400);
        }

        $deployer = new GHPullDeploy_Deployer();
        $commits  = $deployer->list_commits($repo, $branch, $token, 20);
        if (empty($commits)) {
            wp_send_json_error(['message' => __('Could not fetch commits (check token access, repo, or rate limit).', 'gh-pull-deploy')], 502);
        }

        wp_send_json_success(['repo' => $repo, 'branch' => $branch, 'commits' => $commits]);
    }

    /* ═══════════════════ Render ═══════════════════ */

    public function render_page(): void {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Insufficient permissions.', 'gh-pull-deploy'));
        }
        $sources     = $this->get_sources();
        $log         = (array) get_option(GHPD_LOG_KEY, []);
        $webhook_url = home_url('/?ghpd=webhook');
        $admin_post  = esc_url(admin_url('admin-post.php'));
        $show_secret = $this->take_secret_to_show();
        ?>
        <div class="wrap ghpd-wrap">
        <?php $this->render_styles(); ?>
        <?php settings_errors(GHPD_SOURCES_KEY); ?>

        <!-- Page Header -->
        <div class="ghpd-page-header">
            <span class="dashicons dashicons-cloud-upload"></span>
            <div>
                <h1><?php esc_html_e('GH Pull Deploy', 'gh-pull-deploy'); ?></h1>
                <p><?php esc_html_e('GitOps-style deploy from GitHub into wp-content. Webhook or manual.', 'gh-pull-deploy'); ?></p>
            </div>
            <span class="ghpd-version">v<?php echo esc_html(GHPD_VERSION); ?></span>
        </div>

        <?php $this->render_notices($log); ?>

        <?php if (empty($sources)) : ?>
            <div class="ghpd-empty-state">
                <span class="dashicons dashicons-cloud-upload"></span>
                <h2><?php esc_html_e('No sources configured', 'gh-pull-deploy'); ?></h2>
                <p><?php esc_html_e('Connect your first GitHub repository to start deploying.', 'gh-pull-deploy'); ?></p>
            </div>
        <?php else : ?>

        <form method="post" action="options.php" autocomplete="off">
            <?php settings_fields('ghpd'); ?>

            <?php foreach ($sources as $idx => $source) :
                $sid       = esc_attr($source['id']);
                $ns        = esc_attr(GHPD_SOURCES_KEY) . '[' . $idx . ']';
                $token_set = !empty($source['token']);
                $mappings  = (array) ($source['mappings'] ?? []);
                $secret    = $show_secret === (string) $source['id'] ? (string) ($source['webhook_secret'] ?? '') : '';
                $is_ready  = $token_set && !empty($source['repo']) && !empty($mappings);
                $status    = $is_ready ? 'ok' : ($token_set ? 'warn' : 'err');
                $is_new    = empty($source['repo']);
            ?>
            <details class="ghpd-source-card" data-status="<?php echo $status; ?>" <?php echo ($is_new || isset($_GET['added'])) ? 'open' : 'open'; ?>>
                <summary class="ghpd-card-header">
                    <span class="dashicons dashicons-code-standards ghpd-card-icon"></span>
                    <span class="ghpd-card-title"><?php echo esc_html($source['label'] ?: $source['repo'] ?: __('New source', 'gh-pull-deploy')); ?></span>
                    <?php if ($source['repo']) : ?>
                        <span class="ghpd-card-meta"><?php echo esc_html($source['repo']); ?> @ <?php echo esc_html($source['branch']); ?></span>
                    <?php endif; ?>
                    <?php if ($is_ready) : ?>
                        <span class="ghpd-badge ghpd-badge--ok"><span class="dashicons dashicons-yes"></span> <?php esc_html_e('Ready', 'gh-pull-deploy'); ?></span>
                    <?php elseif (!$token_set) : ?>
                        <span class="ghpd-badge ghpd-badge--err"><span class="dashicons dashicons-warning"></span> <?php esc_html_e('No token', 'gh-pull-deploy'); ?></span>
                    <?php else : ?>
                        <span class="ghpd-badge ghpd-badge--warn"><span class="dashicons dashicons-warning"></span> <?php esc_html_e('Incomplete', 'gh-pull-deploy'); ?></span>
                    <?php endif; ?>
                    <span class="dashicons dashicons-arrow-down-alt2 ghpd-card-chevron"></span>
                </summary>

                <div class="ghpd-card-body">
                    <input type="hidden" name="<?php echo $ns; ?>[id]" value="<?php echo $sid; ?>"/>

                    <div class="ghpd-field-grid">
                        <span class="ghpd-field-label"><?php esc_html_e('Label', 'gh-pull-deploy'); ?></span>
                        <div class="ghpd-field-value"><input type="text" name="<?php echo $ns; ?>[label]" value="<?php echo esc_attr($source['label']); ?>" placeholder="<?php esc_attr_e('My Plugin', 'gh-pull-deploy'); ?>"/></div>

                        <span class="ghpd-field-label"><?php esc_html_e('GitHub repo', 'gh-pull-deploy'); ?></span>
                        <div class="ghpd-field-value ghpd-mono"><input type="text" name="<?php echo $ns; ?>[repo]" value="<?php echo esc_attr($source['repo']); ?>" required pattern="^[\w.-]+/[\w.-]+$" placeholder="owner/repo-name"/></div>

                        <span class="ghpd-field-label"><?php esc_html_e('Branch', 'gh-pull-deploy'); ?></span>
                        <div class="ghpd-field-value ghpd-mono"><input type="text" name="<?php echo $ns; ?>[branch]" value="<?php echo esc_attr($source['branch']); ?>" required placeholder="main"/></div>

                        <span class="ghpd-field-label"><?php esc_html_e('Token (PAT)', 'gh-pull-deploy'); ?></span>
                        <div class="ghpd-field-value ghpd-mono">
                            <input type="text" name="<?php echo $ns; ?>[token]" value="" autocomplete="off" spellcheck="false" placeholder="<?php echo esc_attr($token_set ? __('(leave blank to keep current)', 'gh-pull-deploy') : 'ghp_... or github_pat_...'); ?>"/>
                            <div class="ghpd-token-status <?php echo $token_set ? 'ghpd-token-status--set' : 'ghpd-token-status--unset'; ?>">
                                <span class="dashicons <?php echo $token_set ? 'dashicons-lock' : 'dashicons-unlock'; ?>"></span>
                                <?php echo $token_set ? esc_html__('Encrypted token saved', 'gh-pull-deploy') : esc_html__('No token set', 'gh-pull-deploy'); ?>
                            </div>
                        </div>

                        <span class="ghpd-field-label"><?php esc_html_e('Delete first', 'gh-pull-deploy'); ?></span>
                        <div class="ghpd-field-value">
                            <label style="display:block;max-width:460px;padding-top:6px;font-size:12px;"><input type="checkbox" name="<?php echo $ns; ?>[allow_delete_first]" value="1" <?php checked(!empty($source['allow_delete_first'])); ?>/> <?php esc_html_e('Only when this host cannot rename folders: delete the live folder, then copy the new one. The site runs without that folder until the copy ends. Leave this off unless a failed deploy tells you to use it.', 'gh-pull-deploy'); ?></label>
                        </div>
                    </div>

                    <p class="ghpd-section-label"><span class="dashicons dashicons-randomize"></span> <?php esc_html_e('Path mappings', 'gh-pull-deploy'); ?></p>
                    <table class="ghpd-mappings-table">
                        <thead><tr>
                            <th><?php esc_html_e('Repo path', 'gh-pull-deploy'); ?></th>
                            <th><?php esc_html_e('wp-content path', 'gh-pull-deploy'); ?></th>
                            <th style="width:70px;text-align:center;"><?php esc_html_e('Required', 'gh-pull-deploy'); ?></th>
                            <th style="width:40px;"></th>
                        </tr></thead>
                        <tbody class="ghpd-mappings-body" data-ns="<?php echo esc_attr($ns); ?>">
                            <?php
                            $rows = $mappings ?: [['repo_path' => '', 'wp_path' => '', 'required' => true]];
                            foreach ($rows as $mi => $row) : ?>
                            <tr class="ghpd-mapping-row">
                                <td><input type="text" name="<?php echo $ns; ?>[mappings][<?php echo (int)$mi; ?>][repo_path]" value="<?php echo esc_attr($row['repo_path'] ?? ''); ?>" placeholder="folder/in/repo"/></td>
                                <td><input type="text" name="<?php echo $ns; ?>[mappings][<?php echo (int)$mi; ?>][wp_path]" value="<?php echo esc_attr($row['wp_path'] ?? ''); ?>" placeholder="plugins/my-plugin"/></td>
                                <td style="text-align:center;"><input type="checkbox" name="<?php echo $ns; ?>[mappings][<?php echo (int)$mi; ?>][required]" value="1" <?php checked(!empty($row['required'])); ?>/></td>
                                <td><button type="button" class="ghpd-btn-remove ghpd-remove-row" title="Remove"><span class="dashicons dashicons-trash"></span></button></td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                    <button type="button" class="ghpd-btn-add-mapping ghpd-add-mapping-btn" data-ns="<?php echo esc_attr($ns); ?>"><span class="dashicons dashicons-plus-alt2"></span> <?php esc_html_e('Add mapping', 'gh-pull-deploy'); ?></button>

                    <details class="ghpd-webhook-panel"<?php echo $secret !== '' ? ' open' : ''; ?>>
                        <summary class="ghpd-webhook-summary"><span class="dashicons dashicons-admin-links"></span> <?php esc_html_e('Webhook setup', 'gh-pull-deploy'); ?> <span class="dashicons dashicons-arrow-down-alt2 ghpd-wh-chevron"></span></summary>
                        <div class="ghpd-webhook-body">
                            <div class="ghpd-copy-row">
                                <label><?php esc_html_e('Payload URL', 'gh-pull-deploy'); ?></label>
                                <input type="text" readonly value="<?php echo esc_attr($webhook_url); ?>" onclick="this.select();"/>
                                <button type="button" class="ghpd-btn-copy" data-copy="<?php echo esc_attr($webhook_url); ?>"><span class="dashicons dashicons-clipboard"></span> <span>Copy</span></button>
                            </div>
                            <div class="ghpd-copy-row">
                                <label><?php esc_html_e('Secret', 'gh-pull-deploy'); ?></label>
                                <?php if ($secret !== '') : ?>
                                <input type="text" readonly value="<?php echo esc_attr($secret); ?>" onclick="this.select();"/>
                                <button type="button" class="ghpd-btn-copy" data-copy="<?php echo esc_attr($secret); ?>"><span class="dashicons dashicons-clipboard"></span> <span>Copy</span></button>
                                <?php else : ?>
                                <span><?php esc_html_e('Saved, not shown', 'gh-pull-deploy'); ?></span>
                                <button type="submit" form="ghpd-secret-<?php echo $sid; ?>" class="ghpd-btn-copy"><span class="dashicons dashicons-update"></span> <span><?php esc_html_e('Make a new secret', 'gh-pull-deploy'); ?></span></button>
                                <?php endif; ?>
                            </div>
                            <?php if ($secret !== '') : ?>
                            <p class="ghpd-webhook-hint"><?php esc_html_e('Copy the secret now. It is shown only this once.', 'gh-pull-deploy'); ?></p>
                            <?php endif; ?>
                            <p class="ghpd-webhook-hint"><code>application/json</code> &mdash; Just the push event &mdash; <a href="https://github.com/<?php echo esc_attr($source['repo'] ?: 'OWNER/REPO'); ?>/settings/hooks/new" target="_blank" rel="noreferrer"><?php esc_html_e('Open GitHub', 'gh-pull-deploy'); ?> <span class="dashicons dashicons-external"></span></a></p>
                        </div>
                    </details>

                    <?php if ($is_ready) : ?>
                    <details class="ghpd-commits-panel" data-source="<?php echo $sid; ?>">
                        <summary class="ghpd-webhook-summary"><span class="dashicons dashicons-backup"></span> <?php esc_html_e('Browse commits', 'gh-pull-deploy'); ?> <span class="dashicons dashicons-arrow-down-alt2 ghpd-wh-chevron"></span></summary>
                        <div class="ghpd-commits-body">
                            <p class="ghpd-commits-hint"><?php esc_html_e('Pick any recent commit and deploy it to the live site. GitHub is not changed — this only sets which version is live.', 'gh-pull-deploy'); ?></p>
                            <div class="ghpd-commits-list" data-loaded="0"></div>
                        </div>
                    </details>
                    <?php endif; ?>
                </div>

                <div class="ghpd-card-footer">
                    <?php if ($is_ready) : ?>
                    <button type="submit" form="ghpd-deploy-<?php echo $sid; ?>" class="ghpd-btn-deploy"><span class="dashicons dashicons-update"></span> <?php printf(esc_html__('Deploy %s', 'gh-pull-deploy'), esc_html($source['label'] ?: $source['repo'])); ?></button>
                    <?php else : ?>
                    <button class="ghpd-btn-deploy" disabled><span class="dashicons dashicons-update"></span> <?php esc_html_e('Deploy (incomplete)', 'gh-pull-deploy'); ?></button>
                    <?php endif; ?>
                    <?php if (count($sources) > 1) : ?>
                    <button type="submit" form="ghpd-delete-<?php echo $sid; ?>" class="ghpd-btn-delete"><span class="dashicons dashicons-trash"></span> <?php esc_html_e('Delete', 'gh-pull-deploy'); ?></button>
                    <?php endif; ?>
                </div>
            </details>
            <?php endforeach; ?>

            <div class="ghpd-save-bar">
                <button type="submit" class="ghpd-btn-save"><span class="dashicons dashicons-saved"></span> <?php esc_html_e('Save all settings', 'gh-pull-deploy'); ?></button>
                <span class="ghpd-save-meta"><?php printf(esc_html__('%d source(s) configured', 'gh-pull-deploy'), count($sources)); ?></span>
            </div>
        </form>

        <?php // Deploy / Delete forms live OUTSIDE the settings <form> (HTML forbids nested forms).
        foreach ($sources as $source) :
            $sid_ext   = esc_attr($source['id']);
            $ready_ext = !empty($source['token']) && !empty($source['repo']) && !empty($source['mappings']);
            if ($ready_ext) : ?>
            <form id="ghpd-deploy-<?php echo $sid_ext; ?>" method="post" action="<?php echo $admin_post; ?>" class="ghpd-deploy-form" style="display:none;">
                <input type="hidden" name="action" value="ghpd_deploy"/>
                <input type="hidden" name="source_id" value="<?php echo $sid_ext; ?>"/>
                <?php wp_nonce_field('ghpd_deploy'); ?>
            </form>
            <?php endif; ?>
            <form id="ghpd-secret-<?php echo $sid_ext; ?>" method="post" action="<?php echo $admin_post; ?>" class="ghpd-secret-form" style="display:none;">
                <input type="hidden" name="action" value="ghpd_new_secret"/>
                <input type="hidden" name="source_id" value="<?php echo $sid_ext; ?>"/>
                <?php wp_nonce_field('ghpd_new_secret'); ?>
            </form>
            <?php if (count($sources) > 1) : ?>
            <form id="ghpd-delete-<?php echo $sid_ext; ?>" method="post" action="<?php echo $admin_post; ?>" class="ghpd-delete-form" style="display:none;">
                <input type="hidden" name="action" value="ghpd_delete_source"/>
                <input type="hidden" name="source_id" value="<?php echo $sid_ext; ?>"/>
                <?php wp_nonce_field('ghpd_delete_source'); ?>
            </form>
            <?php endif;
        endforeach; ?>

        <?php // Shared redeploy form (outside the settings form). The "Browse commits"
              // picker fills source_id + commit via JS, then submits this. ?>
        <form id="ghpd-redeploy-shared" method="post" action="<?php echo $admin_post; ?>" style="display:none;">
            <input type="hidden" name="action" value="ghpd_redeploy"/>
            <input type="hidden" name="source_id" value=""/>
            <input type="hidden" name="commit" value=""/>
            <?php wp_nonce_field('ghpd_redeploy'); ?>
        </form>
        <?php endif; ?>

        <div class="ghpd-add-source-bar">
            <form method="post" action="<?php echo $admin_post; ?>">
                <input type="hidden" name="action" value="ghpd_add_source"/>
                <?php wp_nonce_field('ghpd_add_source'); ?>
                <button type="submit" class="ghpd-btn-add-source"><span class="dashicons dashicons-plus-alt"></span> <?php esc_html_e('Add new source', 'gh-pull-deploy'); ?></button>
            </form>
        </div>

        <h2 class="ghpd-log-heading"><span class="dashicons dashicons-list-view"></span> <?php esc_html_e('Recent deploys', 'gh-pull-deploy'); ?></h2>
        <?php $this->render_log($log); ?>

        </div>
        <?php $this->render_scripts(); ?>
        <?php
    }

    private function render_log(array $log): void {
        if (empty($log)) {
            echo '<p class="ghpd-log-empty">' . esc_html__('No deploys yet.', 'gh-pull-deploy') . '</p>';
            return;
        }
        $latest_failed = empty(end($log)['success']);
        $count = count($log);
        $shown = min($count, 30);
        ?>
        <details class="ghpd-log-details" <?php echo $latest_failed ? 'open' : ''; ?>>
            <summary>
                <span class="dashicons <?php echo $latest_failed ? 'dashicons-warning ghpd-c-err' : 'dashicons-yes-alt ghpd-c-ok'; ?>"></span>
                <?php printf(esc_html__('Last %1$d of %2$d deploys', 'gh-pull-deploy'), $shown, $count); ?>
                <span class="dashicons dashicons-arrow-down-alt2 ghpd-log-chevron"></span>
            </summary>
            <table class="ghpd-log-table">
                <thead><tr>
                    <th style="width:160px;"><?php esc_html_e('Time', 'gh-pull-deploy'); ?></th>
                    <th style="width:140px;"><?php esc_html_e('Source', 'gh-pull-deploy'); ?></th>
                    <th style="width:70px;"><?php esc_html_e('Status', 'gh-pull-deploy'); ?></th>
                    <th style="width:90px;"><?php esc_html_e('Commit', 'gh-pull-deploy'); ?></th>
                    <th><?php esc_html_e('Message', 'gh-pull-deploy'); ?></th>
                    <th style="width:90px;"><?php esc_html_e('Action', 'gh-pull-deploy'); ?></th>
                </tr></thead>
                <tbody>
                <?php foreach (array_slice(array_reverse($log), 0, 30) as $row) : $ok = !empty($row['success']); ?>
                    <tr>
                        <td class="ghpd-mono-cell"><?php echo esc_html($row['time'] ?? ''); ?></td>
                        <td><?php echo esc_html($row['label'] ?? $row['source_id'] ?? '—'); ?></td>
                        <td><span class="ghpd-badge <?php echo $ok ? 'ghpd-badge--ok' : 'ghpd-badge--err'; ?>"><span class="dashicons <?php echo $ok ? 'dashicons-yes' : 'dashicons-no'; ?>"></span> <?php echo $ok ? 'OK' : 'FAIL'; ?></span></td>
                        <td>
                            <?php
                            $sha   = (string) ($row['commit'] ?? '');
                            $crepo = (string) ($row['repo'] ?? '');
                            $short = ($sha !== '' && strtolower($sha) !== 'unknown') ? substr($sha, 0, 8) : '';
                            if ($short !== '' && preg_match('#^[\w.-]+/[\w.-]+$#', $crepo)) {
                                printf(
                                    '<a class="ghpd-commit" href="%s" target="_blank" rel="noreferrer" title="%s">%s</a>',
                                    esc_url('https://github.com/' . $crepo . '/commit/' . $sha),
                                    esc_attr($sha),
                                    esc_html($short)
                                );
                            } elseif ($short !== '') {
                                printf('<span class="ghpd-commit" title="%s">%s</span>', esc_attr($sha), esc_html($short));
                            } else {
                                echo '<span class="ghpd-commit ghpd-commit--unknown">&mdash;</span>';
                            }
                            ?>
                        </td>
                        <td class="ghpd-msg-cell">
                            <?php
                            $cmsg    = trim((string) ($row['commit_message'] ?? ''));
                            $cauthor = trim((string) ($row['commit_author'] ?? ''));
                            if ($cmsg !== '') {
                                $first = strtok($cmsg, "\n");
                                echo '<span class="ghpd-commit-msg" title="' . esc_attr($cmsg) . '">' . esc_html($first === false ? '' : $first) . '</span>';
                                if ($cauthor !== '') {
                                    echo ' <span class="ghpd-commit-author">&mdash; ' . esc_html($cauthor) . '</span>';
                                }
                                echo '<br/>';
                            }
                            echo '<span class="ghpd-deploy-result">' . esc_html((string) ($row['message'] ?? '')) . '</span>';
                            ?>
                        </td>
                        <td>
                            <?php
                            $is_hex_sha = (bool) preg_match('#^[0-9a-f]{7,40}$#', strtolower($sha));
                            $rsid       = (string) ($row['source_id'] ?? '');
                            if ($is_hex_sha && $rsid !== '') :
                            ?>
                            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="ghpd-redeploy-form" data-sha="<?php echo esc_attr($short); ?>">
                                <input type="hidden" name="action" value="ghpd_redeploy"/>
                                <input type="hidden" name="source_id" value="<?php echo esc_attr($rsid); ?>"/>
                                <input type="hidden" name="commit" value="<?php echo esc_attr(strtolower($sha)); ?>"/>
                                <?php wp_nonce_field('ghpd_redeploy'); ?>
                                <button type="submit" class="ghpd-btn-redeploy" title="<?php esc_attr_e('Deploy this commit to live (rollback / redeploy). GitHub is not changed.', 'gh-pull-deploy'); ?>"><span class="dashicons dashicons-backup"></span> <?php esc_html_e('Redeploy', 'gh-pull-deploy'); ?></button>
                            </form>
                            <?php else : ?>
                            <span class="ghpd-redeploy-na">&mdash;</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </details>
        <?php
    }

    private function render_notices(array $log): void {
        if (isset($_GET['deploy_success'])) {
            if ((string) $_GET['deploy_success'] === '1') {
                echo '<div class="notice notice-success is-dismissible"><p><strong>' . esc_html__('Deploy complete.', 'gh-pull-deploy') . '</strong> ' . esc_html__('See "Recent deploys" below for the full log.', 'gh-pull-deploy') . '</p></div>';
            } else {
                $last = end($log);
                $err  = is_array($last) ? (string) ($last['message'] ?? '') : '';
                echo '<div class="notice notice-error is-dismissible"><p><strong>' . esc_html__('Deploy failed.', 'gh-pull-deploy') . '</strong> ' . esc_html($err) . '</p></div>';
            }
        }
        if (isset($_GET['deploy_error'])) {
            $code = sanitize_key((string) $_GET['deploy_error']);
            $map  = [
                'source_not_found'  => __('Source not found.', 'gh-pull-deploy'),
                'incomplete_config' => __('Set repo, token, and at least one mapping before deploying.', 'gh-pull-deploy'),
                'bad_commit'        => __('Invalid commit SHA for redeploy.', 'gh-pull-deploy'),
            ];
            echo '<div class="notice notice-error is-dismissible"><p><strong>' . esc_html__('Cannot deploy:', 'gh-pull-deploy') . '</strong> ' . esc_html($map[$code] ?? $code) . '</p></div>';
        }
        if (isset($_GET['added'])) {
            echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__('Source added.', 'gh-pull-deploy') . '</p></div>';
        }
        if (isset($_GET['new_secret'])) {
            echo '<div class="notice notice-warning is-dismissible"><p><strong>' . esc_html__('New webhook secret made.', 'gh-pull-deploy') . '</strong> ' . esc_html__('Put it in the webhook on GitHub (and in CSM Central) now. Until then pushes are refused here.', 'gh-pull-deploy') . '</p></div>';
        }
        if (isset($_GET['deleted'])) {
            echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__('Source deleted.', 'gh-pull-deploy') . '</p></div>';
        }
    }

    private function render_styles(): void { ?>
<style>
.ghpd-wrap{--ghpd-ink:#0d1117;--ghpd-ink-muted:#57606a;--ghpd-ink-subtle:#8c959f;--ghpd-surface:#fff;--ghpd-surface-alt:#f6f8fa;--ghpd-border:#d0d7de;--ghpd-border-muted:#eaecef;--ghpd-ok:#1a7f37;--ghpd-ok-bg:#dafbe1;--ghpd-warn:#9a6700;--ghpd-warn-bg:#fff8c5;--ghpd-err:#cf222e;--ghpd-err-bg:#ffebe9;--ghpd-accent:#24292f;--ghpd-accent-fg:#fff;--ghpd-accent-hover:#32383f;--ghpd-blue:#0969da;--ghpd-blue-hover:#0550ae;--ghpd-blue-fg:#fff;--ghpd-radius:6px;--ghpd-radius-lg:8px;--ghpd-font-mono:'SFMono-Regular',Consolas,'Liberation Mono',Menlo,monospace;--ghpd-shadow:0 1px 2px rgba(0,0,0,.06);--ghpd-shadow-md:0 1px 4px rgba(0,0,0,.10),0 0 0 1px rgba(0,0,0,.04);--ghpd-tr:150ms ease;font-size:13px;color:var(--ghpd-ink)}
.ghpd-page-header{background:var(--ghpd-accent);color:var(--ghpd-accent-fg);border-radius:var(--ghpd-radius-lg);padding:20px 24px;margin:0 0 24px;display:flex;align-items:center;gap:16px}
.ghpd-page-header .dashicons{font-size:28px;width:28px;height:28px;opacity:.85}
.ghpd-page-header h1{color:var(--ghpd-accent-fg)!important;font-size:20px!important;margin:0!important;padding:0!important}
.ghpd-page-header p{color:rgba(255,255,255,.6);font-size:12px;margin:4px 0 0}
.ghpd-version{margin-left:auto;font-size:11px;opacity:.4;font-family:var(--ghpd-font-mono)}
.ghpd-empty-state{text-align:center;padding:60px 24px;color:var(--ghpd-ink-muted)}
.ghpd-empty-state .dashicons{font-size:48px;width:48px;height:48px;opacity:.3;display:block;margin:0 auto 12px}
.ghpd-empty-state h2{font-size:18px;margin:0 0 8px;color:var(--ghpd-ink)}
.ghpd-empty-state p{font-size:13px}
.ghpd-badge{display:inline-flex;align-items:center;gap:2px;padding:2px 8px;border-radius:20px;font-size:11px;font-weight:600;letter-spacing:.02em;line-height:1.8;white-space:nowrap}
.ghpd-badge .dashicons{font-size:12px;width:12px;height:12px}
.ghpd-badge--ok{background:var(--ghpd-ok-bg);color:var(--ghpd-ok)}
.ghpd-badge--warn{background:var(--ghpd-warn-bg);color:var(--ghpd-warn)}
.ghpd-badge--err{background:var(--ghpd-err-bg);color:var(--ghpd-err)}
.ghpd-source-card{background:var(--ghpd-surface);border:1px solid var(--ghpd-border);border-radius:var(--ghpd-radius-lg);box-shadow:var(--ghpd-shadow);margin-bottom:16px;overflow:hidden;transition:box-shadow var(--ghpd-tr)}
.ghpd-source-card:focus-within{box-shadow:var(--ghpd-shadow-md)}
.ghpd-source-card[data-status="ok"]{border-left:4px solid var(--ghpd-ok)}
.ghpd-source-card[data-status="warn"]{border-left:4px solid var(--ghpd-warn)}
.ghpd-source-card[data-status="err"]{border-left:4px solid var(--ghpd-err)}
.ghpd-card-header{display:flex;align-items:center;gap:12px;padding:14px 20px;cursor:pointer;user-select:none;list-style:none;background:var(--ghpd-surface)}
.ghpd-card-header::-webkit-details-marker{display:none}
.ghpd-card-icon{color:var(--ghpd-ink-muted);font-size:18px;width:18px;height:18px}
.ghpd-card-title{flex:1;font-size:15px;font-weight:600;color:var(--ghpd-ink)}
.ghpd-card-meta{font-size:12px;color:var(--ghpd-ink-subtle);font-family:var(--ghpd-font-mono)}
.ghpd-card-chevron{transition:transform var(--ghpd-tr);color:var(--ghpd-ink-subtle);font-size:16px;width:16px;height:16px}
details[open]>.ghpd-card-header .ghpd-card-chevron{transform:rotate(180deg)}
.ghpd-card-body{padding:0 20px 20px;border-top:1px solid var(--ghpd-border-muted)}
.ghpd-field-grid{display:grid;grid-template-columns:130px 1fr;gap:10px 16px;align-items:start;padding:16px 0}
.ghpd-field-label{font-size:12px;font-weight:600;color:var(--ghpd-ink-muted);text-align:right;padding-top:7px}
.ghpd-field-value input[type="text"]{width:100%;max-width:460px;border:1px solid var(--ghpd-border);border-radius:var(--ghpd-radius);padding:7px 10px;font-size:13px;transition:border-color var(--ghpd-tr),box-shadow var(--ghpd-tr);background:var(--ghpd-surface);color:var(--ghpd-ink)}
.ghpd-field-value input:focus{border-color:var(--ghpd-blue);box-shadow:0 0 0 3px rgba(9,105,218,.12);outline:none}
.ghpd-mono input{font-family:var(--ghpd-font-mono)}
.ghpd-token-status{display:flex;align-items:center;gap:4px;font-size:11px;margin-top:4px}
.ghpd-token-status .dashicons{font-size:13px;width:13px;height:13px}
.ghpd-token-status--set{color:var(--ghpd-ok)}
.ghpd-token-status--unset{color:var(--ghpd-err)}
.ghpd-section-label{font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.06em;color:var(--ghpd-ink-muted);margin:16px 0 8px;display:flex;align-items:center;gap:6px}
.ghpd-section-label .dashicons{font-size:14px;width:14px;height:14px}
.ghpd-mappings-table{border-collapse:collapse;width:100%;border:1px solid var(--ghpd-border);border-radius:var(--ghpd-radius);overflow:hidden;font-size:12px}
.ghpd-mappings-table thead th{background:var(--ghpd-surface-alt);color:var(--ghpd-ink-muted);font-weight:600;text-transform:uppercase;letter-spacing:.05em;font-size:10px;padding:6px 10px;border-bottom:1px solid var(--ghpd-border);text-align:left}
.ghpd-mappings-table tbody td{padding:6px 10px;border-bottom:1px solid var(--ghpd-border-muted);vertical-align:middle}
.ghpd-mappings-table tbody tr:last-child td{border-bottom:none}
.ghpd-mappings-table input[type="text"]{width:100%;border:1px solid var(--ghpd-border-muted);border-radius:4px;padding:5px 8px;font-family:var(--ghpd-font-mono);font-size:12px;background:var(--ghpd-surface)}
.ghpd-mappings-table input[type="text"]:focus{border-color:var(--ghpd-blue);box-shadow:0 0 0 2px rgba(9,105,218,.10);outline:none}
.ghpd-btn-remove{background:none;border:none;padding:2px;cursor:pointer;color:var(--ghpd-err);opacity:.5;transition:opacity var(--ghpd-tr)}
.ghpd-btn-remove:hover{opacity:1}
.ghpd-btn-remove .dashicons{font-size:14px;width:14px;height:14px}
.ghpd-btn-add-mapping{display:inline-flex;align-items:center;gap:4px;margin-top:8px;font-size:12px;color:var(--ghpd-blue);background:none;border:1px dashed var(--ghpd-blue);border-radius:var(--ghpd-radius);padding:4px 12px;cursor:pointer;transition:background var(--ghpd-tr)}
.ghpd-btn-add-mapping:hover{background:rgba(9,105,218,.06)}
.ghpd-btn-add-mapping .dashicons{font-size:14px;width:14px;height:14px}
.ghpd-webhook-panel{margin-top:16px;border:1px solid var(--ghpd-border-muted);border-radius:var(--ghpd-radius);overflow:hidden}
.ghpd-webhook-summary{display:flex;align-items:center;gap:6px;padding:8px 14px;background:var(--ghpd-surface-alt);cursor:pointer;font-size:12px;color:var(--ghpd-ink-muted);font-weight:600;list-style:none}
.ghpd-webhook-summary::-webkit-details-marker{display:none}
.ghpd-webhook-summary .dashicons{font-size:14px;width:14px;height:14px}
.ghpd-wh-chevron{margin-left:auto;transition:transform var(--ghpd-tr);font-size:12px!important;width:12px!important;height:12px!important}
details[open]>.ghpd-webhook-summary .ghpd-wh-chevron{transform:rotate(180deg)}
.ghpd-webhook-body{padding:14px}
.ghpd-copy-row{display:flex;align-items:center;gap:8px;margin-bottom:10px}
.ghpd-copy-row label{width:100px;font-size:10px;font-weight:700;text-transform:uppercase;letter-spacing:.05em;color:var(--ghpd-ink-muted);flex-shrink:0}
.ghpd-copy-row input[type="text"]{flex:1;max-width:400px;font-family:var(--ghpd-font-mono);font-size:11px;border:1px solid var(--ghpd-border-muted);border-radius:4px;padding:5px 8px;background:var(--ghpd-surface-alt);color:var(--ghpd-ink)}
.ghpd-btn-copy{background:none;border:1px solid var(--ghpd-border);border-radius:4px;padding:4px 8px;cursor:pointer;font-size:11px;color:var(--ghpd-ink-muted);display:inline-flex;align-items:center;gap:4px;transition:all var(--ghpd-tr);white-space:nowrap}
.ghpd-btn-copy:hover{background:var(--ghpd-surface-alt);color:var(--ghpd-ink)}
.ghpd-btn-copy.copied{color:var(--ghpd-ok);border-color:var(--ghpd-ok)}
.ghpd-btn-copy .dashicons{font-size:12px;width:12px;height:12px}
.ghpd-webhook-hint{font-size:11px;color:var(--ghpd-ink-subtle);margin:4px 0 0}
.ghpd-webhook-hint code{font-size:10px;background:var(--ghpd-surface-alt);padding:1px 4px;border-radius:3px}
.ghpd-webhook-hint a{color:var(--ghpd-blue);text-decoration:none}
.ghpd-webhook-hint .dashicons{font-size:11px;width:11px;height:11px;vertical-align:middle}
.ghpd-card-footer{display:flex;align-items:center;gap:16px;padding:10px 20px;border-top:1px solid var(--ghpd-border-muted);background:var(--ghpd-surface-alt)}
.ghpd-deploy-form,.ghpd-delete-form{margin:0}
.ghpd-btn-deploy{display:inline-flex;align-items:center;gap:6px;background:var(--ghpd-accent);color:var(--ghpd-accent-fg);border:none;border-radius:var(--ghpd-radius);padding:7px 16px;font-size:12px;font-weight:600;cursor:pointer;transition:background var(--ghpd-tr)}
.ghpd-btn-deploy:hover:not(:disabled){background:var(--ghpd-accent-hover)}
.ghpd-btn-deploy:disabled{background:var(--ghpd-border);color:var(--ghpd-ink-subtle);cursor:not-allowed}
.ghpd-btn-deploy .dashicons{font-size:14px;width:14px;height:14px}
.ghpd-btn-deploy.deploying .dashicons{animation:ghpd-spin .8s linear infinite}
@keyframes ghpd-spin{to{transform:rotate(360deg)}}
.ghpd-btn-delete{background:none;border:none;color:var(--ghpd-err);font-size:12px;cursor:pointer;padding:0;display:inline-flex;align-items:center;gap:4px;opacity:.6;transition:opacity var(--ghpd-tr);margin-left:auto}
.ghpd-btn-delete:hover{opacity:1}
.ghpd-btn-delete .dashicons{font-size:14px;width:14px;height:14px}
.ghpd-save-bar{position:sticky;bottom:0;background:var(--ghpd-surface);border-top:1px solid var(--ghpd-border);padding:12px 20px;display:flex;align-items:center;gap:16px;z-index:100;box-shadow:0 -2px 8px rgba(0,0,0,.06);border-radius:0 0 var(--ghpd-radius-lg) var(--ghpd-radius-lg);margin-top:8px}
.ghpd-btn-save{background:var(--ghpd-blue);color:var(--ghpd-blue-fg);border:none;border-radius:var(--ghpd-radius);padding:9px 22px;font-size:13px;font-weight:600;cursor:pointer;display:inline-flex;align-items:center;gap:8px;transition:background var(--ghpd-tr)}
.ghpd-btn-save:hover{background:var(--ghpd-blue-hover)}
.ghpd-btn-save .dashicons{font-size:16px;width:16px;height:16px}
.ghpd-save-meta{font-size:12px;color:var(--ghpd-ink-muted)}
.ghpd-add-source-bar{margin:8px 0 28px}
.ghpd-add-source-bar form{margin:0}
.ghpd-btn-add-source{display:flex;align-items:center;gap:8px;border:2px dashed var(--ghpd-border);border-radius:var(--ghpd-radius-lg);padding:14px;color:var(--ghpd-ink-muted);background:transparent;font-size:13px;font-weight:600;cursor:pointer;width:100%;justify-content:center;transition:all var(--ghpd-tr)}
.ghpd-btn-add-source:hover{border-color:var(--ghpd-blue);color:var(--ghpd-blue);background:rgba(9,105,218,.03)}
.ghpd-btn-add-source .dashicons{font-size:18px;width:18px;height:18px}
.ghpd-log-heading{font-size:15px;font-weight:700;color:var(--ghpd-ink);margin:28px 0 12px;display:flex;align-items:center;gap:8px}
.ghpd-log-heading .dashicons{font-size:16px;width:16px;height:16px}
.ghpd-log-empty{color:var(--ghpd-ink-subtle);font-style:italic;font-size:13px}
.ghpd-log-details summary{display:flex;align-items:center;gap:8px;padding:10px 14px;border:1px solid var(--ghpd-border);border-radius:var(--ghpd-radius);cursor:pointer;font-weight:600;font-size:12px;background:var(--ghpd-surface-alt);user-select:none;list-style:none}
.ghpd-log-details summary::-webkit-details-marker{display:none}
.ghpd-log-details summary .dashicons{font-size:14px;width:14px;height:14px}
.ghpd-c-ok{color:var(--ghpd-ok)}
.ghpd-c-err{color:var(--ghpd-err)}
.ghpd-log-chevron{margin-left:auto;font-size:12px!important;width:12px!important;height:12px!important;color:var(--ghpd-ink-muted);transition:transform var(--ghpd-tr)}
.ghpd-log-details[open] .ghpd-log-chevron{transform:rotate(180deg)}
.ghpd-log-details[open] summary{border-bottom-left-radius:0;border-bottom-right-radius:0;border-bottom:none}
.ghpd-log-table{width:100%;border-collapse:collapse;border:1px solid var(--ghpd-border);border-top:none;border-radius:0 0 var(--ghpd-radius) var(--ghpd-radius);overflow:hidden;font-size:12px}
.ghpd-log-table thead th{background:var(--ghpd-surface-alt);font-size:10px;font-weight:700;text-transform:uppercase;letter-spacing:.05em;color:var(--ghpd-ink-muted);padding:6px 10px;text-align:left;border-bottom:1px solid var(--ghpd-border)}
.ghpd-log-table tbody td{padding:8px 10px;border-bottom:1px solid var(--ghpd-border-muted);vertical-align:middle;color:var(--ghpd-ink)}
.ghpd-log-table tbody tr:last-child td{border-bottom:none}
.ghpd-log-table tbody tr:hover{background:var(--ghpd-surface-alt)}
.ghpd-mono-cell{font-family:var(--ghpd-font-mono);font-size:11px}
.ghpd-msg-cell{font-size:11px;color:var(--ghpd-ink-muted)}
.ghpd-commit{font-family:var(--ghpd-font-mono);font-size:11px;background:var(--ghpd-surface-alt);border:1px solid var(--ghpd-border-muted);border-radius:3px;padding:1px 5px;color:var(--ghpd-ink-muted);text-decoration:none;display:inline-block}
a.ghpd-commit:hover{color:var(--ghpd-blue);border-color:var(--ghpd-blue)}
.ghpd-commit--unknown{color:var(--ghpd-ink-subtle);background:none;border-color:transparent}
.ghpd-commit-msg{color:var(--ghpd-ink);font-weight:600}
.ghpd-commit-author{color:var(--ghpd-ink-subtle);font-size:11px}
.ghpd-deploy-result{color:var(--ghpd-ink-subtle);font-size:11px}
.ghpd-redeploy-form{margin:0}
.ghpd-btn-redeploy{display:inline-flex;align-items:center;gap:4px;background:var(--ghpd-surface);border:1px solid var(--ghpd-border);border-radius:var(--ghpd-radius);padding:4px 10px;font-size:11px;font-weight:600;color:var(--ghpd-ink-muted);cursor:pointer;transition:all var(--ghpd-tr);white-space:nowrap}
.ghpd-btn-redeploy:hover{border-color:var(--ghpd-blue);color:var(--ghpd-blue);background:rgba(9,105,218,.04)}
.ghpd-btn-redeploy .dashicons{font-size:13px;width:13px;height:13px}
.ghpd-btn-redeploy.deploying .dashicons{animation:ghpd-spin .8s linear infinite}
.ghpd-redeploy-na{color:var(--ghpd-ink-subtle)}
.ghpd-commits-panel{margin-top:12px;border:1px solid var(--ghpd-border-muted);border-radius:var(--ghpd-radius);overflow:hidden}
.ghpd-commits-body{padding:12px 14px}
.ghpd-commits-hint{font-size:11px;color:var(--ghpd-ink-subtle);margin:0 0 8px}
.ghpd-commits-err{color:var(--ghpd-err)}
.ghpd-commit-row{display:flex;align-items:center;gap:10px;padding:7px 0;border-bottom:1px solid var(--ghpd-border-muted)}
.ghpd-commit-row:last-child{border-bottom:none}
.ghpd-commit-info{flex:1;min-width:0}
.ghpd-commit-row .ghpd-commit-msg{font-size:12px;font-weight:600;color:var(--ghpd-ink);white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.ghpd-commit-meta{font-size:11px;color:var(--ghpd-ink-subtle)}
</style>
    <?php }

    private function render_scripts(): void { ?>
<script>
(function(){
    var GHPD_LIST_NONCE = <?php echo wp_json_encode(wp_create_nonce('ghpd_list_commits')); ?>;
    var GHPD_AJAX       = <?php echo wp_json_encode(admin_url('admin-ajax.php')); ?>;

    // ---- Browse commits picker (Phase 2): lazy-load on open, deploy via shared form ----
    function ghpdDeployCommit(sourceId, sha){
        var f=document.getElementById('ghpd-redeploy-shared');
        if(!f||!/^[0-9a-f]{7,40}$/.test(sha))return;
        if(!window.confirm('Deploy commit '+sha.substring(0,8)+' to the live site?\n\nThis overwrites the current files for this source’s mapped paths with that commit’s version. GitHub is not changed, and you can deploy the latest again anytime.'))return;
        f.querySelector('input[name="source_id"]').value=sourceId;
        f.querySelector('input[name="commit"]').value=sha;
        f.submit();
    }
    function ghpdHint(text,cls){var p=document.createElement('p');p.className='ghpd-commits-hint'+(cls?' '+cls:'');p.textContent=text;return p;}
    function ghpdRenderCommits(listEl, sourceId, commits){
        listEl.textContent='';
        if(!commits||!commits.length){listEl.appendChild(ghpdHint('No commits found.'));return;}
        commits.forEach(function(c){
            var row=document.createElement('div');row.className='ghpd-commit-row';
            var sha=document.createElement('span');sha.className='ghpd-commit';sha.textContent=c.short||'';sha.title=c.sha||'';
            var info=document.createElement('div');info.className='ghpd-commit-info';
            var msg=document.createElement('div');msg.className='ghpd-commit-msg';msg.textContent=c.message||'(no message)';
            var meta=document.createElement('div');meta.className='ghpd-commit-meta';
            meta.textContent=(c.author||'')+(c.date?(' · '+String(c.date).substring(0,10)):'');
            info.appendChild(msg);info.appendChild(meta);
            var btn=document.createElement('button');btn.type='button';btn.className='ghpd-btn-redeploy';
            var ic=document.createElement('span');ic.className='dashicons dashicons-backup';
            btn.appendChild(ic);btn.appendChild(document.createTextNode(' Deploy'));
            (function(s){btn.addEventListener('click',function(){ghpdDeployCommit(sourceId,s);});})(String(c.sha||''));
            row.appendChild(sha);row.appendChild(info);row.appendChild(btn);
            listEl.appendChild(row);
        });
    }
    function ghpdLoadCommits(panel){
        var sourceId=panel.dataset.source;
        var listEl=panel.querySelector('.ghpd-commits-list');
        if(!listEl||listEl.dataset.loaded==='1'||listEl.dataset.loaded==='loading')return;
        listEl.dataset.loaded='loading';
        listEl.textContent='';listEl.appendChild(ghpdHint('Loading commits…'));
        var body='action=ghpd_list_commits&nonce='+encodeURIComponent(GHPD_LIST_NONCE)+'&source_id='+encodeURIComponent(sourceId);
        fetch(GHPD_AJAX,{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:body})
            .then(function(r){return r.json();})
            .then(function(d){
                if(d&&d.success&&d.data&&d.data.commits){listEl.dataset.loaded='1';ghpdRenderCommits(listEl,sourceId,d.data.commits);}
                else{listEl.dataset.loaded='0';listEl.textContent='';listEl.appendChild(ghpdHint((d&&d.data&&d.data.message)?d.data.message:'Could not load commits.','ghpd-commits-err'));}
            })
            .catch(function(err){listEl.dataset.loaded='0';listEl.textContent='';listEl.appendChild(ghpdHint('Network error: '+err.message,'ghpd-commits-err'));});
    }
    document.querySelectorAll('.ghpd-commits-panel').forEach(function(panel){
        panel.addEventListener('toggle',function(){if(panel.open)ghpdLoadCommits(panel);});
    });

    function mkInput(type,name,val,ph,css){var e=document.createElement('input');e.type=type;e.name=name;e.value=val||'';if(ph)e.placeholder=ph;if(css)e.style.cssText=css;return e;}
    function mkTrash(){var b=document.createElement('button');b.type='button';b.className='ghpd-btn-remove ghpd-remove-row';b.title='Remove';var i=document.createElement('span');i.className='dashicons dashicons-trash';b.appendChild(i);b.addEventListener('click',function(){b.closest('tr').remove();});return b;}
    document.querySelectorAll('.ghpd-remove-row').forEach(function(b){b.addEventListener('click',function(){b.closest('tr').remove();});});
    document.querySelectorAll('.ghpd-add-mapping-btn').forEach(function(b){b.addEventListener('click',function(){
        var ns=b.dataset.ns,body=b.closest('.ghpd-source-card').querySelector('.ghpd-mappings-body'),i=body.querySelectorAll('tr').length,tr=document.createElement('tr');
        tr.className='ghpd-mapping-row';
        var t1=document.createElement('td');t1.appendChild(mkInput('text',ns+'[mappings]['+i+'][repo_path]','','folder/in/repo','width:100%'));
        var t2=document.createElement('td');t2.appendChild(mkInput('text',ns+'[mappings]['+i+'][wp_path]','','plugins/my-plugin','width:100%'));
        var t3=document.createElement('td');t3.style.textAlign='center';t3.appendChild(mkInput('checkbox',ns+'[mappings]['+i+'][required]','1',null,null));
        var t4=document.createElement('td');t4.appendChild(mkTrash());
        tr.appendChild(t1);tr.appendChild(t2);tr.appendChild(t3);tr.appendChild(t4);body.appendChild(tr);
    });});
    document.querySelectorAll('.ghpd-btn-copy').forEach(function(b){b.addEventListener('click',function(){
        var t=b.dataset.copy;if(!t||!navigator.clipboard)return;
        navigator.clipboard.writeText(t).then(function(){
            var ic=b.querySelector('.dashicons'),sp=b.querySelector('span:last-child');
            b.classList.add('copied');if(ic)ic.className='dashicons dashicons-yes';if(sp)sp.textContent='Copied';
            setTimeout(function(){b.classList.remove('copied');if(ic)ic.className='dashicons dashicons-clipboard';if(sp)sp.textContent='Copy';},2000);
        });
    });});
    document.querySelectorAll('.ghpd-deploy-form').forEach(function(f){f.addEventListener('submit',function(){var b=document.querySelector('.ghpd-btn-deploy[form="'+f.id+'"]');if(b)b.classList.add('deploying');});});
    document.querySelectorAll('.ghpd-delete-form').forEach(function(f){f.addEventListener('submit',function(e){if(!window.confirm('Delete this source? Cannot be undone.'))e.preventDefault();});});
    document.querySelectorAll('.ghpd-secret-form').forEach(function(f){f.addEventListener('submit',function(e){if(!window.confirm('Make a new webhook secret?\n\nThe old one stops working at once. Pushes are refused until the new one is saved in the webhook on GitHub.'))e.preventDefault();});});
    document.querySelectorAll('.ghpd-redeploy-form').forEach(function(f){f.addEventListener('submit',function(e){
        var sha=f.dataset.sha||'this commit';
        if(!window.confirm('Deploy commit '+sha+' to the live site?\n\nThis overwrites the current files for this source’s mapped paths with that commit’s version. GitHub is not changed, and you can deploy the latest again anytime.')){e.preventDefault();return;}
        var b=f.querySelector('.ghpd-btn-redeploy');if(b)b.classList.add('deploying');
    });});
})();
</script>
    <?php }

    /* ═══════════════════ Helpers ═══════════════════ */

    private function get_sources(): array {
        $s = get_option(GHPD_SOURCES_KEY);
        return is_array($s) ? $s : [];
    }

    private function find_source(string $id): ?array {
        foreach ($this->get_sources() as $s) { if (($s['id'] ?? '') === $id) return $s; }
        return null;
    }

    private function source_defaults(): array {
        return ['id'=>'','label'=>'','repo'=>'','branch'=>'main','token'=>'','mappings'=>[],'webhook_secret'=>'','allow_delete_first'=>false];
    }

    private function encrypt(string $plain): string {
        if (!function_exists('openssl_encrypt')) return base64_encode($plain);
        $key = hash('sha256', wp_salt('auth'), true);
        $iv = random_bytes(16);
        $ct = openssl_encrypt($plain, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv);
        return $ct === false ? base64_encode($plain) : 'enc:' . base64_encode($iv . $ct);
    }

    private function decrypt(string $stored): string {
        if (empty($stored)) return '';
        if (strpos($stored, 'enc:') !== 0) return (string) base64_decode($stored, true);
        if (!function_exists('openssl_decrypt')) return '';
        $raw = base64_decode(substr($stored, 4), true);
        if ($raw === false || strlen($raw) < 17) return '';
        $pt = openssl_decrypt(substr($raw, 16), 'aes-256-cbc', hash('sha256', wp_salt('auth'), true), OPENSSL_RAW_DATA, substr($raw, 0, 16));
        return $pt === false ? '' : $pt;
    }
}
