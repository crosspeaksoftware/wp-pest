<?php

declare(strict_types=1);

namespace CrossPeak\WpPest\Sandbox;

use CrossPeak\WpPest\Config\Config;
use CrossPeak\WpPest\Config\ValidationException;
use CrossPeak\WpPest\Matrix\MatrixCombination;
use CrossPeak\WpPest\Runtime\Constants;
use CrossPeak\WpPest\Support\Process;
use CrossPeak\WpPest\Support\ProcessRunner;
use CrossPeak\WpPest\Support\Progress;
use RuntimeException;

/**
 * Runs a browser sandbox directly in the current PHP process environment.
 *
 * The sandbox copies the fixture prepared by PluginFixture, serves it with PHP's
 * built-in server, and uses the configured database driver: SQLite by default,
 * or a MySQL/MariaDB server (for example a CI service) with its own table prefix.
 * The Docker driver remains responsible for testing alternate PHP versions.
 */
final class LocalSandboxManager
{
    /** @var array<string, resource> */
    private array $servers = [];

    /** @var array<string, string> */
    private array $wordpressPaths = [];

    public function __construct(
        private readonly Config $config,
        private readonly string $workingDirectory,
        private readonly ProcessRunner $process = new Process,
    ) {}

    public function writeCompose(string $name): string
    {
        $directory = $this->sandboxDirectory($name);
        if (! is_dir($directory)) {
            mkdir($directory, 0775, true);
        }

        $path = $directory.DIRECTORY_SEPARATOR.'local.json';
        file_put_contents($path, json_encode([
            'driver' => 'local',
            'matrix' => $name,
            'php' => PHP_VERSION,
            'database' => $this->config->databaseDriver(),
        ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR).PHP_EOL);

        return $path;
    }

    public function start(string $name, bool $fresh = false): int
    {
        $entry = $this->entry($name);
        $fixture = $this->fixture()->ensure();
        $started = Progress::step("Starting the local browser sandbox {$name}");
        $wordpress = $this->runtimeWordpress($name, $fixture);
        $this->wordpressPaths[$name] = $wordpress;
        $this->configureRuntime($name, $entry, $wordpress, $fresh);

        if (! $this->isInstalled($wordpress)) {
            Progress::step('Installing WordPress in the browser sandbox');
            $url = $this->url($name);
            $exitCode = $this->process->run([
                ...$this->wpCliCommand(),
                '--path='.$wordpress,
                'core',
                'install',
                '--url='.$url,
                '--title=WP Pest',
                '--admin_user=admin',
                '--admin_password=password',
                '--admin_email=admin@example.test',
                '--skip-email',
            ], $this->workingDirectory, true);
            if ($exitCode !== 0) {
                throw $this->stepFailed($name, 'install WordPress', $exitCode);
            }
        }

        $slugs = [];
        foreach ($entry->plugins() as $index => $dependency) {
            if ($dependency->isLocalPath()) {
                $this->copyPlugin(
                    $wordpress.DIRECTORY_SEPARATOR.'wp-content/plugins/dependency-'.$index,
                    $this->absolutePath($dependency->source()),
                );
                $slugs[] = 'dependency-'.$index;
            } else {
                $slugs[] = $dependency->slug();
            }
        }
        $slugs[] = 'plugin-under-test';

        // Activate everything in one WP-CLI process. WP-CLI runs plugin commands
        // in the admin context, so a separate call would fire admin-only
        // post-activation redirects (such as WooCommerce's setup wizard), and
        // WP-CLI exits silently with status 0 when a redirect happens.
        Progress::step('Activating '.implode(', ', $slugs));
        $exitCode = $this->process->run([
            ...$this->wpCliCommand(),
            '--path='.$wordpress,
            'plugin',
            'activate',
            ...$slugs,
        ], $this->workingDirectory, true);
        if ($exitCode !== 0) {
            throw $this->stepFailed($name, 'activate '.implode(', ', $slugs), $exitCode);
        }

        // PHP's built-in server routes every non-file request through the router
        // to index.php, so pretty permalinks need no rewrite configuration.
        $exitCode = $this->process->run([
            ...$this->wpCliCommand(),
            '--path='.$wordpress,
            'rewrite',
            'structure',
            $this->config->permalinkStructure(),
        ], $this->workingDirectory);
        if ($exitCode !== 0) {
            throw $this->stepFailed($name, 'set the permalink structure', $exitCode);
        }

        $port = $this->port($entry);
        $router = $this->writeRouter($name, $wordpress);
        $log = $this->sandboxDirectory($name).DIRECTORY_SEPARATOR.'server.log';
        $command = [
            PHP_BINARY,
            '-S',
            '127.0.0.1:'.$port,
            '-t',
            $wordpress,
            $router,
        ];
        $server = proc_open(
            $command,
            [
                0 => ['file', '/dev/null', 'r'],
                1 => ['file', $log, 'a'],
                2 => ['file', $log, 'a'],
            ],
            $pipes,
            $wordpress,
        );

        if (! is_resource($server)) {
            throw new RuntimeException('Unable to start the local WordPress server.');
        }

        $this->servers[$name] = $server;
        if (! $this->waitForServer($port)) {
            $this->stop($name);
            throw new RuntimeException("The local WordPress server did not start; see {$log}.");
        }

        Progress::done("Browser sandbox {$name} is ready at ".$this->url($name), $started);

        return 0;
    }

    public function stop(string $name): int
    {
        $server = $this->servers[$name] ?? null;
        if (is_resource($server)) {
            proc_terminate($server);
            proc_close($server);
            unset($this->servers[$name]);
        }

        return 0;
    }

    public function reset(string $name): int
    {
        $this->stop($name);

        return $this->start($name, fresh: true);
    }

    public function destroy(string $name): int
    {
        $this->stop($name);

        return 0;
    }

    public function url(string $name): string
    {
        return 'http://127.0.0.1:'.$this->port($this->entry($name));
    }

    /** @param list<string> $arguments */
    public function wpCli(string $name, array $arguments): string
    {
        $wordpress = $this->wordpressPaths[$name] ?? $this->runtimeWordpress($name, $this->fixture()->pathFor($name));

        return $this->process->capture([
            ...$this->wpCliCommand(),
            '--path='.$wordpress,
            ...$arguments,
        ], $this->workingDirectory);
    }

    private function configureRuntime(string $name, MatrixCombination $entry, string $wordpress, bool $fresh): void
    {
        $directory = $this->sandboxDirectory($name);
        if (! is_dir($directory)) {
            mkdir($directory, 0775, true);
        }

        $pluginPath = $this->config->pluginPath();
        if ($pluginPath !== null) {
            $this->copyPlugin(
                $wordpress.DIRECTORY_SEPARATOR.'wp-content/plugins/plugin-under-test',
                $this->absolutePath($pluginPath),
            );
        }

        if (! $this->usesMysql()) {
            $this->writeSqliteCompatibility($wordpress);
        }

        if ($fresh) {
            $this->resetDatabase($name, $wordpress);

            $uploads = $wordpress.DIRECTORY_SEPARATOR.'wp-content'.DIRECTORY_SEPARATOR.'uploads';
            if (is_dir($uploads)) {
                $this->removeDirectory($uploads);
            }
        }

        $this->configureUrl($name, $wordpress, $this->url($name), $entry->env());
    }

    private function isInstalled(string $wordpress): bool
    {
        try {
            $this->process->capture([...$this->wpCliCommand(), '--path='.$wordpress, 'core', 'is-installed'], $this->workingDirectory);

            return true;
        } catch (RuntimeException) {
            return false;
        }
    }

    /** @param array<string, string> $environment */
    private function configureUrl(string $name, string $wordpress, string $url, array $environment = []): void
    {
        $config = $wordpress.DIRECTORY_SEPARATOR.'wp-config.php';
        if (file_exists($config) || is_link($config)) {
            unlink($config);
        }

        $define = static fn (string $constant, string $value): string => "define('{$constant}', ".var_export($value, true).');';
        if ($this->usesMysql()) {
            $database = $this->mysqlSettings();
            $databaseLines = [
                $define('DB_NAME', $database['name']),
                $define('DB_USER', $database['user']),
                $define('DB_PASSWORD', $database['password']),
                $define('DB_HOST', $database['host']),
                $define('DB_CHARSET', $database['charset']),
                $define('DB_COLLATE', $database['collate']),
            ];
            $prefix = $database['prefix'];
        } else {
            $databaseLines = [
                "define('DB_NAME', 'wp_pest');",
                "define('DB_USER', 'wp_pest');",
                "define('DB_PASSWORD', 'wp_pest');",
                "define('DB_HOST', 'localhost');",
                "define('DB_CHARSET', 'utf8');",
                "define('DB_COLLATE', '');",
                $define('DB_DIR', $wordpress.DIRECTORY_SEPARATOR.'.wp-pest'),
                "define('DB_FILE', 'wordpress.sqlite');",
            ];
            $prefix = 'wp_';
        }

        $lines = [
            '<?php',
            '',
            ...$databaseLines,
            $define('WP_HOME', $url),
            $define('WP_SITEURL', $url),
            "define('WP_DEFAULT_THEME', 'twentytwentyfive');",
            "define('WP_DEBUG', true);",
            Constants::code($this->config->wordpressConstants()),
            $environment['WORDPRESS_CONFIG_EXTRA'] ?? '',
            // Notices must not reach WP-CLI or page output: WordPress refuses plugin
            // activations that print anything. Log them next to the server log instead.
            "if (! defined('WP_DEBUG_DISPLAY')) { define('WP_DEBUG_DISPLAY', false); }",
            "if (! defined('WP_DEBUG_LOG')) { ".$define('WP_DEBUG_LOG', $this->sandboxDirectory($name).DIRECTORY_SEPARATOR.'debug.log').' }',
            '',
            '$table_prefix = '.var_export($prefix, true).';',
            "if (! defined('ABSPATH')) { define('ABSPATH', __DIR__.DIRECTORY_SEPARATOR); }",
            "require_once ABSPATH.'wp-settings.php';",
        ];
        file_put_contents($config, implode("\n", $lines)."\n");
    }

    private function usesMysql(): bool
    {
        return $this->config->databaseDriver() === 'mysql';
    }

    private function fixture(): PluginFixture
    {
        return new PluginFixture($this->config, $this->workingDirectory, $this->process, $this->config->databaseDriver());
    }

    /**
     * MySQL settings for the sandbox. Its tables use their own prefix so they never
     * collide with the Code fixture installed in the same database, and so the
     * fixture's prefix-based reset leaves them alone.
     *
     * @return array{host: string, name: string, user: string, password: string, prefix: string, charset: string, collate: string}
     */
    private function mysqlSettings(): array
    {
        $database = $this->config->mysqlDatabase();
        $database['prefix'] = 'sandbox_'.$database['prefix'];

        return $database;
    }

    private function resetDatabase(string $name, string $wordpress): void
    {
        if ($this->usesMysql()) {
            $script = MysqlDatabase::writeScript($this->sandboxDirectory($name).DIRECTORY_SEPARATOR.'database.php', $this->mysqlSettings());
            if ($this->process->run([PHP_BINARY, $script, 'reset'], $this->workingDirectory, true) !== 0) {
                throw new RuntimeException('Could not reset the MySQL database configured in database.mysql.');
            }

            return;
        }

        $database = $wordpress.DIRECTORY_SEPARATOR.'.wp-pest'.DIRECTORY_SEPARATOR.'wordpress.sqlite';
        if (is_file($database)) {
            unlink($database);
        }
    }

    private function stepFailed(string $name, string $step, int $exitCode): ValidationException
    {
        return new ValidationException([sprintf(
            'The local browser sandbox %s could not %s (WP-CLI exit code %d). WP-CLI output is shown above; PHP errors are logged to %s.',
            $name,
            $step,
            $exitCode,
            $this->sandboxDirectory($name).DIRECTORY_SEPARATOR.'debug.log',
        )]);
    }

    /**
     * Prefer the project's own WP-CLI (`composer require --dev wp-cli/wp-cli-bundle`)
     * so CI images need no global install, and run it with the PHP running Pest.
     *
     * @return list<string>
     */
    private function wpCliCommand(): array
    {
        // vendor/bin/wp is a shell proxy; boot-fs.php is WP-CLI's PHP entry point.
        $local = $this->workingDirectory.'/vendor/wp-cli/wp-cli/php/boot-fs.php';
        $command = is_file($local) ? [PHP_BINARY, $local] : ['wp'];
        $command[] = '--no-color';

        // CI containers commonly run as root, which WP-CLI refuses without this flag.
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $command[] = '--allow-root';
        }

        return $command;
    }

    private function writeSqliteCompatibility(string $wordpress): void
    {
        $directory = $wordpress.DIRECTORY_SEPARATOR.'wp-content'.DIRECTORY_SEPARATOR.'mu-plugins';
        if (! is_dir($directory)) {
            mkdir($directory, 0775, true);
        }

        $path = $directory.DIRECTORY_SEPARATOR.'wp-pest-sqlite-compat.php';
        $contents = <<<'PHP'
<?php

// Gravity Forms uses MySQL's upsert syntax for entry metadata. SQLite's
// translator exposes this filter so the local browser sandbox can translate
// that operation without changing the plugin under test.
add_filter('pre_query_sqlite_db', static function ($result, $translator, $statement) {
    if (! is_string($statement) || ! str_contains(strtolower($statement), 'on duplicate key update') || ! str_contains(strtolower($statement), 'gf_entry_meta')) {
        return $result;
    }

    $statement = (string) preg_replace(
        '/on duplicate key update\s+meta_value\s*=\s*values\s*\(meta_value\)\s*;?\s*$/i',
        'ON CONFLICT(id) DO UPDATE SET meta_value=excluded.meta_value',
        trim($statement),
    );
    $statement = (string) preg_replace('/(INSERT INTO\s+[^\s]+\s*\([^)]*\bid\b[^)]*\)\s*VALUES\s*)\(\s*\'\'\s*,/i', '$1(NULL,', $statement);

    return $translator->execute_sqlite_query($statement);
}, 10, 5);
PHP;
        file_put_contents($path, $contents.PHP_EOL);
    }

    private function copyPlugin(string $destination, string $source): void
    {
        if (! is_dir($source)) {
            throw new ValidationException(["Plugin path does not exist: {$source}."]);
        }

        if (is_link($destination) || is_file($destination)) {
            unlink($destination);
        } elseif (is_dir($destination)) {
            $this->removeDirectory($destination);
        }

        mkdir($destination, 0775, true);
        $this->copyDirectory($source, $destination, skipConfig: false);
    }

    private function writeRouter(string $name, string $wordpress): string
    {
        $path = $this->sandboxDirectory($name).DIRECTORY_SEPARATOR.'router.php';
        $documentRoot = var_export($wordpress, true);
        file_put_contents($path, "<?php\n\n\$documentRoot = {$documentRoot};\n\$path = parse_url(\$_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);\n\$file = rtrim(\$documentRoot, DIRECTORY_SEPARATOR).\$path;\nif (\$path !== '/' && is_file(\$file)) { return false; }\nif (is_dir(\$file) && is_file(rtrim(\$file, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'index.php')) { require rtrim(\$file, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'index.php'; return; }\nrequire rtrim(\$documentRoot, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.'index.php';\n");

        return $path;
    }

    private function waitForServer(int $port): bool
    {
        for ($attempt = 0; $attempt < 50; $attempt++) {
            // Test runners report even @-suppressed warnings; a refused connection
            // is expected until the server is listening.
            set_error_handler(static fn (): bool => true);
            try {
                $socket = fsockopen('127.0.0.1', $port, $error, $message, 0.1);
            } finally {
                restore_error_handler();
            }
            if (is_resource($socket)) {
                fclose($socket);

                return true;
            }
            usleep(100_000);
        }

        return false;
    }

    private function entry(string $name): MatrixCombination
    {
        foreach ($this->config->matrixCombinations() as $entry) {
            if ($entry->name() === $name) {
                return $entry;
            }
        }

        throw new ValidationException(["Unknown matrix combination: {$name}."]);
    }

    private function port(MatrixCombination $entry): int
    {
        $port = $entry->port();

        return $port > 0 ? $port : 8080 + abs(crc32($entry->name())) % 1000;
    }

    private function sandboxDirectory(string $name): string
    {
        $base = (string) $this->config->get('sandbox.path', '.wp-pest/sandboxes');

        return $this->workingDirectory.DIRECTORY_SEPARATOR.trim($base, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.$name;
    }

    private function absolutePath(string $path): string
    {
        return str_starts_with($path, DIRECTORY_SEPARATOR)
            ? $path
            : $this->workingDirectory.DIRECTORY_SEPARATOR.$path;
    }

    private function removeDirectory(string $directory): void
    {
        foreach (scandir($directory) ?: [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }

            $path = $directory.DIRECTORY_SEPARATOR.$item;
            is_dir($path) && ! is_link($path) ? $this->removeDirectory($path) : unlink($path);
        }

        rmdir($directory);
    }

    /**
     * Copy the prepared fixture into the sandbox, and copy it again whenever the
     * fixture changes (WordPress or plugin versions, options, constants), so the
     * sandbox never runs against a stale copy.
     */
    private function runtimeWordpress(string $name, string $fixture): string
    {
        $source = $fixture.DIRECTORY_SEPARATOR.'wordpress';
        $suffix = $this->usesMysql() ? '-mysql' : '';
        $runtime = $this->sandboxDirectory($name).DIRECTORY_SEPARATOR.'wordpress'.$suffix;
        $stateFile = $this->sandboxDirectory($name).DIRECTORY_SEPARATOR.'fixture-state'.$suffix;
        $state = hash('sha256', implode("\n", array_map(
            static fn (string $file): string => is_file($fixture.DIRECTORY_SEPARATOR.$file) ? (string) file_get_contents($fixture.DIRECTORY_SEPARATOR.$file) : '',
            ['.prepared', '.prepared-plugins', 'composer.lock'],
        )));

        if (is_dir($runtime) && is_file($stateFile) && trim((string) file_get_contents($stateFile)) === $state) {
            return $runtime;
        }

        if (! is_dir($source)) {
            throw new ValidationException(["WordPress fixture does not exist: {$source}."]);
        }

        if (is_dir($runtime)) {
            $this->removeDirectory($runtime);
        }

        mkdir($runtime, 0775, true);
        Progress::step("Copying the WordPress fixture to {$runtime}");
        $this->copyDirectory($source, $runtime);
        file_put_contents($stateFile, $state.PHP_EOL);

        return $runtime;
    }

    private function copyDirectory(string $source, string $destination, bool $skipConfig = true): void
    {
        foreach (scandir($source) ?: [] as $item) {
            if ($item === '.' || $item === '..' || ($skipConfig && $item === 'wp-config.php') || (! $skipConfig && $item === '.wp-pest')) {
                continue;
            }

            $sourcePath = $source.DIRECTORY_SEPARATOR.$item;
            $destinationPath = $destination.DIRECTORY_SEPARATOR.$item;

            if (is_link($sourcePath)) {
                symlink((string) readlink($sourcePath), $destinationPath);
            } elseif (is_dir($sourcePath)) {
                mkdir($destinationPath, 0775, true);
                $this->copyDirectory($sourcePath, $destinationPath);
            } else {
                copy($sourcePath, $destinationPath);
            }
        }
    }
}
