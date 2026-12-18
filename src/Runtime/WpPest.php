<?php

declare(strict_types=1);

namespace CrossPeak\WpPest\Runtime;

use Closure;
use CrossPeak\WpPest\Browser\BrowserLogin;
use CrossPeak\WpPest\Browser\BrowserSession;
use CrossPeak\WpPest\Browser\WpPage;
use CrossPeak\WpPest\Config\Config;
use CrossPeak\WpPest\Config\ConfigLoader;
use CrossPeak\WpPest\Environment;
use CrossPeak\WpPest\Sandbox\PluginFixture;
use CrossPeak\WpPest\Sandbox\SandboxManager;
use CrossPeak\WpPest\Support\SiteDetector;
use PDO;
use Pest\Browser\Configuration;
use RuntimeException;

final class WpPest
{
    private const BROWSER_TIMEOUT_MILLISECONDS = 60_000;

    private static ?self $instance = null;

    private ?string $managedBrowserUrl = null;

    private ?Factory $factory = null;

    private bool $databaseTransactionActive = false;

    private bool $sqliteTransaction = false;

    public function __construct(
        private readonly Config $config,
        private readonly string $workingDirectory,
        private readonly ?Closure $environmentProbe = null,
    ) {}

    public static function fromCurrentWorkingDirectory(): self
    {
        return self::$instance ??= new self(
            (new ConfigLoader)->load(getcwd() ?: '.'),
            getcwd() ?: '.',
        );
    }

    public function config(): Config
    {
        return $this->config;
    }

    public function target(): string
    {
        return $this->config->target();
    }

    public function hasCodeTests(): bool
    {
        return $this->config->hasCodeTests();
    }

    public function hasBrowserTests(): bool
    {
        return $this->config->hasBrowserTests();
    }

    public function factory(): Factory
    {
        return $this->factory ??= new Factory;
    }

    /**
     * Act as an existing user, in whichever context the calling test runs.
     *
     * Code tests set the current user in this process and return the user ID.
     * Browser tests create a WordPress session and return the home page in a
     * fresh browser context. Accepts a user ID, login, WP_User, or the array
     * returned by wpCreateUser(); no password is required.
     *
     * @param  int|string|object|array{id?: int, login?: string, password?: string}  $user
     */
    public function actingAs(int|string|object|array $user): int|WpPage
    {
        if ($this->executionContext() === 'browser') {
            return BrowserSession::as($this, $this->sandboxLogin($user));
        }

        if (! function_exists('get_user_by') || ! function_exists('wp_set_current_user')) {
            throw new RuntimeException('WordPress must be bootstrapped before authenticating users in a code test.');
        }
        if (is_object($user) && ! is_a($user, 'WP_User')) {
            throw new \InvalidArgumentException('actingAs() expects a user ID, login, WP_User, or wpCreateUser() result.');
        }
        $found = match (true) {
            is_int($user) => get_user_by('id', $user),
            is_string($user) => get_user_by('login', $user),
            is_array($user) => isset($user['id']) ? get_user_by('id', $user['id']) : get_user_by('login', $user['login'] ?? ''),
            default => $user,
        };
        $id = is_object($found) ? (int) (get_object_vars($found)['ID'] ?? 0) : 0;
        if ($id <= 0) {
            throw new \InvalidArgumentException('The requested WordPress user does not exist.');
        }
        wp_set_current_user($id);

        return $id;
    }

    /** Create a user with an installed role and act as it (see actingAs()). */
    public function actingAsRole(string $role): int|WpPage
    {
        if ($this->executionContext() === 'browser') {
            return $this->actingAs(\CrossPeak\WpPest\wpCreateUser($role));
        }

        if (! function_exists('get_role')) {
            throw new RuntimeException('WordPress must be bootstrapped before authenticating users in a code test.');
        }
        if (get_role($role) === null) {
            throw new \InvalidArgumentException('Unknown WordPress role: '.$role);
        }

        return $this->actingAs($this->factory()->user->create(['role' => $role]));
    }

    /**
     * Act as an administrator (see actingAs()).
     *
     * Code tests reuse the seeded "admin" account when it still has the
     * administrator role and otherwise create one. Browser tests authenticate
     * with session cookies and check that the dashboard loaded.
     */
    public function actingAsAdmin(): int|WpPage
    {
        if ($this->executionContext() === 'browser') {
            $login = (new SandboxEvaluator($this->wpCli(...)))->evaluate(
                '$user = get_user_by("login", "admin"); return $user && in_array("administrator", $user->roles, true) ? $user->user_login : null;',
            );
            if (! is_string($login)) {
                $login = \CrossPeak\WpPest\wpCreateUser('administrator')['login'];
            }

            return BrowserSession::as($this, $login, '/wp-admin/')
                ->assertPathBeginsWith('/wp-admin')
                ->assertSee('Dashboard');
        }

        if (! function_exists('get_user_by')) {
            throw new RuntimeException('WordPress must be bootstrapped before authenticating users in a code test.');
        }
        $administrator = get_user_by('login', 'admin');
        if (is_object($administrator) && in_array('administrator', $administrator->roles, true)) {
            return $this->actingAs($administrator);
        }

        return $this->actingAsRole('administrator');
    }

    /**
     * Act as a visitor who is not logged in. Code tests clear the current user
     * and return 0; browser tests return the home page in a new session.
     */
    public function actingAsGuest(): int|WpPage
    {
        if ($this->executionContext() === 'browser') {
            return BrowserLogin::guest($this);
        }

        if (! function_exists('wp_set_current_user')) {
            throw new RuntimeException('WordPress must be bootstrapped before authenticating users in a code test.');
        }
        wp_set_current_user(0);

        return 0;
    }

    /** Submit the WordPress login form with credentials in a browser test. */
    public function loginAs(string $login, string $password = 'password'): WpPage
    {
        if ($this->executionContext() !== 'browser') {
            throw new \LogicException('loginAs() requires a browser test. Use actingAs() in Code tests.');
        }

        return BrowserLogin::as($this, $login, $password);
    }

    /** @param  int|string|object|array{id?: int, login?: string}  $user */
    private function sandboxLogin(int|string|object|array $user): string
    {
        $login = match (true) {
            is_string($user) => $user,
            is_array($user) && isset($user['login']) => $user['login'],
            is_object($user) => (string) ($user->user_login ?? ''),
            default => null,
        };
        if ($login !== null && $login !== '') {
            return $login;
        }

        $id = is_int($user) ? $user : (int) (is_array($user) ? ($user['id'] ?? 0) : 0);
        $login = (new SandboxEvaluator($this->wpCli(...)))->evaluate(
            '$user = get_userdata($args["id"]); return $user ? $user->user_login : null;',
            ['id' => $id],
        );
        if (! is_string($login)) {
            throw new \InvalidArgumentException('The requested WordPress user does not exist in the browser sandbox.');
        }

        return $login;
    }

    public function shouldBootstrapWordPress(): bool
    {
        $arguments = array_values(array_map('strval', $_SERVER['argv'] ?? []));
        $suite = $this->commandLineOption($arguments, 'testsuite');
        if ($suite !== null) {
            return in_array('code', array_map('strtolower', explode(',', $suite)), true);
        }

        $hasCodePath = false;
        $hasBrowserPath = false;
        foreach ($arguments as $argument) {
            $path = str_replace('\\', '/', strtolower($argument));
            $hasCodePath = $hasCodePath || str_contains($path, 'tests/code');
            $hasBrowserPath = $hasBrowserPath || str_contains($path, 'tests/browser');
        }
        if ($hasCodePath || $hasBrowserPath) {
            return $hasCodePath;
        }

        return $this->hasCodeTests();
    }

    public function url(): ?string
    {
        $activeUrl = getenv('WP_PEST_ACTIVE_URL');

        if (is_string($activeUrl) && $activeUrl !== '') {
            return $activeUrl;
        }

        $matrix = $this->config->activeMatrix();
        if ($this->target() === 'plugin' && $matrix !== null) {
            $selectedMatrix = getenv('WP_PEST_MATRIX');
            if (! is_string($selectedMatrix) || $selectedMatrix === '') {
                return $this->startManagedBrowserSandbox($matrix->name());
            }

            return (new SandboxManager($this->config, $this->workingDirectory))->url($matrix->name());
        }

        return $this->config->siteUrl();
    }

    /**
     * Resolve a WordPress-relative path against the active site's URL.
     */
    public function urlFor(string $path = '/'): string
    {
        if (preg_match('~^https?://~i', $path) === 1) {
            return $path;
        }

        $url = $this->url();
        if ($url === null || $url === '') {
            throw new RuntimeException('A WordPress browser URL is required to resolve a relative path.');
        }

        return rtrim($url, '/').'/'.ltrim($path, '/');
    }

    private function startManagedBrowserSandbox(string $name): string
    {
        if ($this->managedBrowserUrl !== null) {
            return $this->managedBrowserUrl;
        }

        putenv("WP_PEST_MATRIX={$name}");

        $fixtureManager = new PluginFixture($this->config, $this->workingDirectory);
        $fixture = $fixtureManager->ensure();
        putenv("WP_PEST_WORDPRESS_PATH={$fixture}/wordpress");
        $resolved = $fixtureManager->resolvedWordpressVersion();
        putenv($resolved === null ? 'WP_PEST_RESOLVED_WORDPRESS_VERSION' : "WP_PEST_RESOLVED_WORDPRESS_VERSION={$resolved}");

        $manager = new SandboxManager($this->config, $this->workingDirectory);
        if ($manager->start($name, fresh: true) !== 0) {
            throw new RuntimeException("Unable to start browser sandbox {$name}.");
        }

        $this->managedBrowserUrl = $manager->url($name);
        putenv("WP_PEST_ACTIVE_URL={$this->managedBrowserUrl}");

        register_shutdown_function(static function () use ($manager, $name): void {
            $manager->stop($name);
        });

        return $this->managedBrowserUrl;
    }

    public function wordpressPath(): ?string
    {
        if ($this->target() === 'site') {
            return $this->config->sitePath()
                ? $this->absolutePath($this->config->sitePath())
                : (new SiteDetector)->detect($this->workingDirectory);
        }

        $fixture = getenv('WP_PEST_WORDPRESS_PATH');

        return is_string($fixture) && $fixture !== '' ? $fixture : null;
    }

    public function pluginPath(): ?string
    {
        $path = $this->config->pluginPath();

        return $path === null ? null : $this->absolutePath($path);
    }

    public function matrixName(): ?string
    {
        $name = getenv('WP_PEST_MATRIX');

        return is_string($name) && $name !== '' ? $name : $this->config->activeMatrix()?->name();
    }

    public function sandboxDriver(): string
    {
        $name = $this->matrixName();
        if ($name === null) {
            throw new RuntimeException('No active matrix sandbox is available.');
        }

        return (new SandboxManager($this->config, $this->workingDirectory))->driver($name);
    }

    /**
     * Run WP-CLI inside the active plugin browser sandbox.
     *
     * @param  list<string>  $arguments
     */
    public function wpCli(array $arguments): string
    {
        if ($this->target() !== 'plugin') {
            throw new RuntimeException('WP-CLI sandbox commands are only available for plugin targets.');
        }

        $this->url();
        $name = $this->matrixName();
        if ($name === null) {
            throw new RuntimeException('No active matrix sandbox is available.');
        }

        return (new SandboxManager($this->config, $this->workingDirectory))->wpCli($name, $arguments);
    }

    /** @return array<string, mixed>|null */
    public function matrix(): ?array
    {
        return $this->config->activeMatrix()?->all();
    }

    /** Resolve the conventional Code/Browser test directory, with an explicit override for custom layouts. */
    public function executionContext(string $context = 'auto'): string
    {
        if (! in_array($context, ['auto', 'code', 'browser'], true)) {
            throw new \InvalidArgumentException('Environment context must be auto, code, or browser.');
        }
        if ($context !== 'auto') {
            return $context;
        }
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            $file = str_replace('\\', '/', $frame['file'] ?? '');
            if (preg_match('~/tests/(Code|Browser)/~i', $file, $matches) === 1) {
                return strtolower($matches[1]);
            }
        }

        return $this->shouldBootstrapWordPress() ? 'code' : 'browser';
    }

    /** Read the running instance every time; activation state may change during a test. */
    public function environment(string $context = 'auto'): Environment
    {
        $context = $this->executionContext($context);
        if ($this->environmentProbe !== null) {
            $data = ($this->environmentProbe)($context);
        } elseif ($context === 'code') {
            $data = require __DIR__.'/environment.php';
        } else {
            if ($this->target() !== 'plugin') {
                throw new RuntimeException('Remote site runtime inspection requires a plugin sandbox. Use code context for a locally bootstrapped site.');
            }
            $source = file_get_contents(__DIR__.'/environment.php');
            if ($source === false) {
                throw new RuntimeException('Unable to load the WordPress environment probe.');
            }
            $data = (new SandboxEvaluator($this->wpCli(...)))->evaluate(substr($source, 5));
        }
        $plugins = $data['plugins'];
        foreach ($this->config->dependencyPlugins() as $index => $dependency) {
            $directory = $context === 'browser' && $dependency->isLocalPath() ? 'dependency-'.$index : $dependency->slug();
            if (isset($plugins[$directory])) {
                $plugins[$dependency->slug()] = $plugins[$directory];
            }
        }
        if ($this->pluginPath() !== null && isset($plugins['plugin-under-test'])) {
            $plugins[basename(realpath($this->pluginPath()) ?: $this->pluginPath())] = $plugins['plugin-under-test'];
        }

        return new Environment($data['php'], $data['wordpress'], $data['database'], $data['database_version'], $plugins);
    }

    public function phpVersion(string $context = 'auto'): string
    {
        return $this->executionContext($context) === 'code' ? PHP_VERSION : $this->environment('browser')->php;
    }

    public function phpVersionIs(string $constraint): bool
    {
        return $this->versionIs($this->phpVersion(), $constraint);
    }

    public function wordpressVersion(): ?string
    {
        if ($this->executionContext() === 'code' && $this->environmentProbe === null && ! function_exists('get_option')) {
            return null;
        }

        return $this->environment()->wordpress;
    }

    public function wordpressVersionIs(string $constraint): bool
    {
        $version = $this->wordpressVersion();

        return $version !== null && $this->versionIs($version, $constraint);
    }

    public function hasPlugin(string $slug): bool
    {
        return $this->environment()->hasPlugin($this->normalizeSlug($slug));
    }

    public function pluginVersion(string $slug): ?string
    {
        return $this->environment()->pluginVersion($this->normalizeSlug($slug));
    }

    public function databaseType(string $context = 'auto'): string
    {
        return $this->environment($context)->database;
    }

    public function expectsPlugin(string $slug): bool
    {
        return $this->configuredPluginVersion($slug) !== null;
    }

    public function configuredPluginVersion(string $slug): ?string
    {
        $slug = $this->normalizeSlug($slug);
        foreach ($this->config->dependencyPlugins() as $plugin) {
            if ($plugin->slug() === $slug) {
                return $plugin->version();
            }
        }

        return null;
    }

    public function assertExpectedPlugins(Environment $environment): void
    {
        foreach ($this->config->dependencyPlugins() as $dependency) {
            if (! $environment->hasPlugin($dependency->slug())) {
                throw new RuntimeException('Configured dependency is missing or inactive in the running WordPress instance: '.$dependency->slug());
            }
        }
    }

    public function pluginVersionIs(string $slug, string $constraint): bool
    {
        $version = $this->pluginVersion($slug);

        return $version !== null && $this->versionIs($version, $constraint);
    }

    /**
     * Prepare the current Pest process; call it once from tests/Pest.php.
     *
     * Loads WordPress when Code tests are selected (Browser-only runs skip it)
     * and gives Pest Browser a timeout that suits WordPress page loads. Call
     * pest()->browser()->timeout() afterwards to choose a different timeout.
     *
     * @throws RuntimeException When Code tests are selected but WordPress cannot be loaded.
     */
    public function boot(): void
    {
        if ($this->hasBrowserTests() && function_exists('pest') && class_exists(Configuration::class)) {
            \pest()->browser()->timeout(self::BROWSER_TIMEOUT_MILLISECONDS);
        }

        if (! $this->shouldBootstrapWordPress() || $this->bootstrapWordPress()) {
            return;
        }

        $path = $this->wordpressPath();
        throw new RuntimeException($path === null
            ? 'wp-pest could not find WordPress for Code tests. Set site.path in tests/wp-pest.php or run Pest from the WordPress root.'
            : "wp-pest could not load WordPress for Code tests: {$path}/wp-load.php does not exist.");
    }

    public function bootstrapWordPress(): bool
    {
        $path = $this->wordpressPath();

        if ($path === null && $this->target() === 'plugin') {
            $fixture = (new PluginFixture($this->config, $this->workingDirectory))->ensure();
            $path = $fixture.DIRECTORY_SEPARATOR.'wordpress';
        }

        if ($path === null) {
            return false;
        }

        $wpLoad = rtrim($path, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'wp-load.php';

        if (! is_file($wpLoad)) {
            return false;
        }

        if ($this->config->wordpressContext() === 'admin') {
            if ((defined('WP_ADMIN') && ! WP_ADMIN)
                || (! defined('WP_ADMIN') && function_exists('wp_set_current_user'))) {
                throw new RuntimeException('Admin context must be selected before WordPress is bootstrapped.');
            }
            if (! defined('WP_ADMIN')) {
                define('WP_ADMIN', true);
            }
        }

        Constants::apply($this->config->wordpressConstants());
        require_once $wpLoad;

        // Load once before per-test state snapshots, so admin API hooks stay
        // available after teardown restores the initial WordPress hook registry.
        AdminScreen::load();

        $this->configureSqlite();
        $this->applyWordpressOptions();
        $this->assertExpectedPlugins($this->environment('code'));

        return true;
    }

    public function beginDatabaseTransaction(): void
    {
        $this->applyWordpressOptions();

        if (! $this->config->useDatabaseTransactions() || $this->databaseTransactionActive) {
            return;
        }

        // SQLite's WordPress adapter tracks transaction nesting itself. Going
        // directly through PDO makes its next query try to start a second one.
        $database = $GLOBALS['wpdb'] ?? null;
        if (is_object($database) && method_exists($database, 'query')) {
            if ($database->query('START TRANSACTION') === false) {
                throw new RuntimeException('Unable to start the WordPress test transaction.');
            }
            $this->databaseTransactionActive = true;

            return;
        }

        $pdo = $GLOBALS['@pdo'] ?? null;
        if ($pdo instanceof PDO) {
            if ($pdo->inTransaction()) {
                throw new RuntimeException('A database transaction is already active before the WordPress test.');
            }

            $pdo->beginTransaction();
            $this->sqliteTransaction = true;
            $this->databaseTransactionActive = true;

            return;
        }
    }

    public function rollbackDatabaseTransaction(): void
    {
        if (! $this->databaseTransactionActive) {
            return;
        }

        try {
            $pdo = $GLOBALS['@pdo'] ?? null;
            if ($this->sqliteTransaction && $pdo instanceof PDO && $pdo->inTransaction()) {
                $pdo->rollBack();
            } else {
                $database = $GLOBALS['wpdb'] ?? null;
                if (is_object($database) && method_exists($database, 'query') && $database->query('ROLLBACK') === false) {
                    throw new RuntimeException('Unable to roll back the WordPress test transaction.');
                }
            }
        } finally {
            $this->databaseTransactionActive = false;
            $this->sqliteTransaction = false;
        }

        if (function_exists('wp_set_current_user')) {
            wp_set_current_user(0);
        }
        if (function_exists('wp_cache_flush')) {
            wp_cache_flush();
        }
    }

    private function configureSqlite(): void
    {
        $pdo = $GLOBALS['@pdo'] ?? null;
        if (! $pdo instanceof PDO) {
            return;
        }

        $pdo->exec('PRAGMA journal_mode = '.$this->config->sqliteJournalMode());
        $pdo->exec('PRAGMA synchronous = '.$this->config->sqliteSynchronous());
    }

    private function applyWordpressOptions(): void
    {
        if (! function_exists('update_option')) {
            return;
        }

        $filters = $GLOBALS['wp_pest_option_filters'] ?? [];

        foreach ($filters as $option => $filter) {
            if (function_exists('remove_filter') && is_string($option) && is_callable($filter)) {
                remove_filter('pre_option_'.$option, $filter);
            }
        }

        foreach ($this->config->wordpressOptions() as $option => $value) {
            if (function_exists('wp_cache_delete')) {
                wp_cache_delete($option, 'options');
            }

            update_option($option, $value);
        }

        if (function_exists('wp_cache_flush')) {
            wp_cache_flush();
        }
    }

    private function versionIs(string $version, string $constraint): bool
    {
        return VersionConstraint::matches($version, $constraint);
    }

    private function normalizeSlug(string $slug): string
    {
        $slug = str_starts_with($slug, 'wpackagist-plugin/') ? substr($slug, strlen('wpackagist-plugin/')) : $slug;

        return trim((string) preg_replace('/[^a-z0-9_-]+/i', '-', strtolower($slug)), '-');
    }

    private function absolutePath(string $path): string
    {
        if (str_starts_with($path, DIRECTORY_SEPARATOR)) {
            return $path;
        }

        return $this->workingDirectory.DIRECTORY_SEPARATOR.$path;
    }

    /** @param list<string> $arguments */
    private function commandLineOption(array $arguments, string $name): ?string
    {
        foreach ($arguments as $index => $argument) {
            if (str_starts_with($argument, "--{$name}=")) {
                return substr($argument, strlen($name) + 3);
            }
            if ($argument === "--{$name}" && isset($arguments[$index + 1])) {
                return $arguments[$index + 1];
            }
        }

        return null;
    }
}
