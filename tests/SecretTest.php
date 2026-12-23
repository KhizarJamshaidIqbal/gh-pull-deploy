<?php
declare(strict_types=1);

/** The webhook secret is shown once, when it is made, and never again. */
final class SecretTest extends GHPD_Deploy_Test_Case {

    private GHPullDeploy_Admin $admin;

    protected function setUp(): void {
        parent::setUp();
        $row = ['label' => 'Store', 'repo' => 'owner/repo', 'branch' => 'main', 'token' => '', 'mappings' => [self::MAPPING], 'allow_delete_first' => false];
        update_option(GHPD_SOURCES_KEY, [
            ['id' => 'one', 'webhook_secret' => 'first-secret'] + $row,
            ['id' => 'two', 'webhook_secret' => 'second-secret'] + $row,
        ]);
        $this->admin = new GHPullDeploy_Admin();
        $this->admin->register_settings(); // From here on every write goes through sanitize_sources(), as in wp-admin.
    }

    private function page(): string {
        ob_start();
        $this->admin->render_page();
        return (string) ob_get_clean();
    }

    public function test_the_page_does_not_hold_a_stored_secret(): void {
        $page = $this->page();
        self::assertStringNotContainsString('first-secret', $page);
        self::assertStringNotContainsString('second-secret', $page);
        self::assertStringContainsString('Saved, not shown', $page);
        self::assertStringContainsString('form="ghpd-secret-one"', $page);
        self::assertStringContainsString('id="ghpd-secret-one"', $page);
        self::assertStringNotContainsString('data-copy=""', $page);
    }

    public function test_a_new_secret_replaces_one_source_only_and_is_shown_once(): void {
        self::assertTrue($this->admin->replace_secret('one'));

        [$one, $two] = get_option(GHPD_SOURCES_KEY);
        self::assertMatchesRegularExpression('/^[0-9a-f]{48}$/', $one['webhook_secret']);
        self::assertSame('second-secret', $two['webhook_secret']);
        self::assertSame(['owner/repo', [self::MAPPING]], [$one['repo'], $one['mappings']]);
        self::assertStringContainsString($one['webhook_secret'], $this->page());
        self::assertStringNotContainsString($one['webhook_secret'], $this->page());
    }

    public function test_an_unknown_source_changes_nothing(): void {
        $before = get_option(GHPD_SOURCES_KEY);
        self::assertFalse($this->admin->replace_secret('three'));
        self::assertSame($before, get_option(GHPD_SOURCES_KEY));
    }
}
