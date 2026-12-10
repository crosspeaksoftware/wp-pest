<?php

declare(strict_types=1);

namespace CrossPeak\WpPest\Cli;

use CrossPeak\WpPest\Config\Config;
use CrossPeak\WpPest\Config\ConfigLoader;
use CrossPeak\WpPest\Config\ValidationException;
use CrossPeak\WpPest\Matrix\MatrixCombination;
use CrossPeak\WpPest\Sandbox\DockerCompose;
use CrossPeak\WpPest\Sandbox\MysqlDatabase;
use CrossPeak\WpPest\Sandbox\PluginFixture;
use CrossPeak\WpPest\Sandbox\SandboxManager;
use CrossPeak\WpPest\Support\Process;
use CrossPeak\WpPest\Support\ProcessRunner;
use CrossPeak\WpPest\Support\SiteDetector;

final class Application
{
    public function __construct(private readonly ProcessRunner $process = new Process) {}

    public function run(array $argv): int
    {
        $command = $argv[1] ?? 'help';
        $workingDirectory = getcwd() ?: '.';

        try {
            return match ($command) {
                'init' => $this->init($workingDirectory, array_slice($argv, 2)),
                'doctor' => $this->doctor($workingDirectory),
                'run' => $this->runPest($workingDirectory, array_slice($argv, 2)),
                'matrix:list' => $this->matrixList($workingDirectory),
                'sandbox:start' => $this->sandbox($workingDirectory, 'start', $argv[2] ?? getenv('WP_PEST_MATRIX') ?: null),
                'sandbox:stop' => $this->sandbox($workingDirectory, 'stop', $argv[2] ?? getenv('WP_PEST_MATRIX') ?: null),
                'sandbox:reset' => $this->sandbox($workingDirectory, 'reset', $argv[2] ?? getenv('WP_PEST_MATRIX') ?: null),
                'sandbox:destroy' => $this->sandbox($workingDirectory, 'destroy', $argv[2] ?? getenv('WP_PEST_MATRIX') ?: null),
                default => $this->help(),
            };
        } catch (ValidationException $exception) {
            fwrite(STDERR, $exception->getMessage().PHP_EOL);

            return 1;
        }
    }

    /**
     * @param  list<string>  $arguments
     */
    private function init(string $workingDirectory, array $arguments): int
    {
        $target = $this->option($arguments, 'target') ?? 'site';
        $tests = $this->initTests($this->option($arguments, 'tests'));
        $dependency = $this->option($arguments, 'dependency');

        if (! in_array($target, ['site', 'plugin'], true)) {
            throw new ValidationException(['init --target must be either "site" or "plugin".']);
        }

        if ($dependency !== null && $target !== 'plugin') {
            throw new ValidationException(['init --dependency may only be used with --target=plugin.']);
        }

        $config = $workingDirectory.DIRECTORY_SEPARATOR.'tests'.DIRECTORY_SEPARATOR.'wp-pest.php';
        $pest = $workingDirectory.DIRECTORY_SEPARATOR.'tests'.DIRECTORY_SEPARATOR.'Pest.php';
        $phpunit = $workingDirectory.DIRECTORY_SEPARATOR.'phpunit.xml.dist';
        $gitignore = $workingDirectory.DIRECTORY_SEPARATOR.'.gitignore';

        if (! is_dir(dirname($pest))) {
            mkdir(dirname($pest), 0775, true);
        }

        if (! is_file($config)) {
            file_put_contents($config, $this->initTemplate($target, $tests, $dependency));
            echo "Created tests/wp-pest.php\n";
        }

        if (! is_file($pest)) {
            file_put_contents($pest, file_get_contents(__DIR__.'/../../examples/tests/Pest.php'));
            echo "Created tests/Pest.php\n";
        }

        if (! is_file($phpunit) && ! is_file($workingDirectory.DIRECTORY_SEPARATOR.'phpunit.xml')) {
            file_put_contents($phpunit, $this->phpunitTemplate($tests));
            echo "Created phpunit.xml.dist\n";
        }

        $this->copyExampleTests($workingDirectory, $target, $tests);
        $gitignoreEntries = [".wp-pest/\n", ".phpunit.cache/\n"];
        if (in_array('browser', $tests, true)) {
            $gitignoreEntries[] = "tests/Browser/Screenshots/\n";
        }
        $this->appendGitignore($gitignore, $gitignoreEntries);

        return 0;
    }

    private function doctor(string $workingDirectory): int
    {
        $config = (new ConfigLoader)->load($workingDirectory);
        $errors = [];
        $passed = ['Configuration in tests/wp-pest.php is valid.'];

        if ($config->target() === 'site' && $config->hasCodeTests() && (new SiteDetector)->detect($config->sitePath() ?? $workingDirectory) === null) {
            $errors[] = 'Unable to locate wp-load.php for site code tests.';
        }

        if ($config->target() === 'plugin' && $config->pluginPath() !== null && ! is_dir($this->absolutePath($workingDirectory, $config->pluginPath()))) {
            $errors[] = 'plugin.path does not exist or is not a directory.';
        }

        $browserEntries = [];
        $hasBrowserTests = $config->hasBrowserTests();
        if ($config->target() === 'plugin') {
            $browserEntries = array_values(array_filter(
                $config->matrixCombinations(),
                static fn (MatrixCombination $combination): bool => in_array('browser', $combination->tests(), true),
            ));
            $hasBrowserTests = $browserEntries !== [];
        }

        if ($hasBrowserTests) {
            if (! $this->commandExists('node')) {
                $errors[] = 'node is required for Pest browser testing.';
            }

            if (! function_exists('socket_create_listen')) {
                $errors[] = $this->socketsExtensionMessage();
            }

            if (is_file($workingDirectory.'/node_modules/.bin/playwright')) {
                $passed[] = 'Playwright is installed.';
            } else {
                $errors[] = 'Playwright is not installed. Run `npm install --save-dev playwright && npx playwright install chromium`.';
            }
        }

        // Only check the tools of the sandbox drivers that will actually run.
        $manager = new SandboxManager($config, $workingDirectory, $this->process);
        $drivers = array_values(array_unique(array_map(
            static fn (MatrixCombination $combination): string => $manager->driver($combination->name()),
            $browserEntries,
        )));

        if (in_array('docker', $drivers, true)) {
            try {
                DockerCompose::command($this->process);
                $passed[] = 'Docker Compose is available for Docker browser sandboxes.';
            } catch (ValidationException $exception) {
                $errors = [...$errors, ...$exception->errors()];
            }
        }

        if (in_array('local', $drivers, true)) {
            if (is_file($workingDirectory.'/vendor/wp-cli/wp-cli/php/boot-fs.php') || $this->commandExists('wp')) {
                $passed[] = 'WP-CLI is available for the local browser sandbox.';
            } else {
                $errors[] = 'WP-CLI is required for the local browser sandbox. Run `composer require --dev wp-cli/wp-cli-bundle` or install `wp` globally.';
            }
        }

        if ($config->target() === 'plugin' && $config->databaseDriver() === 'mysql') {
            $database = $config->mysqlDatabase();
            if (! extension_loaded('mysqli')) {
                $errors[] = 'The mysqli extension is required for database.driver mysql.';
            } else {
                $script = tempnam(sys_get_temp_dir(), 'wp-pest-doctor-');
                $exitCode = $this->process->run([PHP_BINARY, MysqlDatabase::writeScript((string) $script, $database), 'check'], $workingDirectory);
                @unlink((string) $script);
                if ($exitCode === 0 || $exitCode === 3) {
                    $passed[] = "MySQL database {$database['name']} on {$database['host']} is reachable.";
                } else {
                    $errors[] = "Could not connect to MySQL database {$database['name']} on {$database['host']} as {$database['user']} (database.mysql / WP_PEST_DB_*).";
                }
            }
        }

        foreach ($passed as $message) {
            echo "[ok] {$message}\n";
        }

        foreach ($errors as $error) {
            fwrite(STDERR, "[fail] {$error}\n");
        }

        return $errors === [] ? 0 : 1;
    }

    /**
     * @param  list<string>  $arguments
     */
    private function runPest(string $workingDirectory, array $arguments): int
    {
        $environment = $this->captureEnvironment([
            'WP_PEST_WORDPRESS_PATH',
            'WP_PEST_MATRIX',
            'WP_PEST_ACTIVE_URL',
            'WP_PEST_RESOLVED_WORDPRESS_VERSION',
        ]);

        try {
            return $this->runPestWithEnvironment($workingDirectory, $arguments);
        } finally {
            $this->restoreEnvironment($environment);
        }
    }

    /**
     * @param  list<string>  $arguments
     */
    /**
     * Reject options that `run` used to accept, naming what replaces them.
     *
     * @param  list<string>  $arguments
     */
    public function validateRunArguments(array $arguments): void
    {
        $removed = [
            'tests' => 'wp-pest run no longer accepts --tests. Select test types the way Pest does: --testsuite=Code, --testsuite=Browser, or tests/Code and tests/Browser paths.',
            'target' => 'wp-pest run no longer accepts --target. Set target in tests/wp-pest.php, or WP_PEST_TARGET for a one-off override.',
        ];
        foreach ($removed as $option => $message) {
            if ($this->option($arguments, $option) !== null || in_array("--{$option}", $arguments, true)) {
                throw new ValidationException([$message]);
            }
        }
    }

    private function runPestWithEnvironment(string $workingDirectory, array $arguments): int
    {
        $this->validateRunArguments($arguments);
        // --matrix is the only wp-pest option; everything else is Pest's. Test
        // types are selected the same way as with plain Pest: --testsuite or paths.
        $matrix = $this->option($arguments, 'matrix') ?? (getenv('WP_PEST_MATRIX') ?: null);
        $arguments = $this->withoutOption($arguments, 'matrix');
        [$requested, $fromPaths] = $this->requestedTests($arguments);

        $config = (new ConfigLoader)->load($workingDirectory);

        if ($config->target() !== 'plugin') {
            $this->assertBrowserRequirements($this->selectedTests($config->tests(), $requested));

            return $this->process->run(array_merge([PHP_BINARY, $this->pestBinary($workingDirectory)], $arguments), $workingDirectory, true);
        }

        $manager = new SandboxManager($config, $workingDirectory);
        $matrixNames = $manager->matrixNames($matrix);

        foreach ($matrixNames as $name) {
            $this->assertBrowserRequirements($this->selectedTests($this->matrixEntry($config, $name)->tests(), $requested));
        }

        $exitCode = 0;

        foreach ($matrixNames as $name) {
            $entry = $this->matrixEntry($config, $name);
            $entryTests = $this->selectedTests($entry->tests(), $requested);
            if ($entryTests === []) {
                continue;
            }

            fwrite(STDOUT, PHP_EOL.'wp-pest matrix: '.$name.' (tests: '.implode(', ', $entryTests).')'.PHP_EOL);

            putenv("WP_PEST_MATRIX={$name}");
            putenv('WP_PEST_ACTIVE_URL');

            $fixtureManager = new PluginFixture($config, $workingDirectory);
            $fixture = $fixtureManager->ensure();
            putenv("WP_PEST_WORDPRESS_PATH={$fixture}/wordpress");
            $resolved = $fixtureManager->resolvedWordpressVersion();
            putenv($resolved === null ? 'WP_PEST_RESOLVED_WORDPRESS_VERSION' : "WP_PEST_RESOLVED_WORDPRESS_VERSION={$resolved}");

            $browser = in_array('browser', $entryTests, true);
            if ($browser) {
                $start = $manager->start($name, fresh: true);
                if ($start !== 0) {
                    return $start;
                }

                putenv('WP_PEST_ACTIVE_URL='.$manager->url($name));
            }

            // Explicit paths are passed through; otherwise run the directories
            // of the test types this matrix entry includes.
            $entryArguments = $fromPaths ? $arguments : $this->entryArguments($workingDirectory, $arguments, $entryTests);
            if ($entry->groups() !== []) {
                $entryArguments[] = '--group='.implode(',', $entry->groups());
            }

            try {
                $exitCode = $this->process->run(array_merge([PHP_BINARY, $this->pestBinary($workingDirectory)], $entryArguments), $workingDirectory, true);
            } finally {
                if ($browser) {
                    $manager->stop($name);
                }
            }

            if ($exitCode !== 0) {
                return $exitCode;
            }
        }

        return $exitCode;
    }

    /**
     * The test types requested with --testsuite or with tests/Code and tests/Browser paths.
     *
     * @param  list<string>  $arguments
     * @return array{list<string>|null, bool} The requested types (null for all) and whether they came from paths.
     */
    private function requestedTests(array $arguments): array
    {
        $suite = $this->option($arguments, 'testsuite');
        if ($suite !== null) {
            $suites = array_map('strtolower', array_map('trim', explode(',', $suite)));
            if (array_diff($suites, ['code', 'browser']) === []) {
                return [array_values(array_unique($suites)), false];
            }
        }

        $tests = [];
        foreach ($arguments as $argument) {
            $path = str_replace('\\', '/', strtolower($argument));
            if (str_contains($path, 'tests/code')) {
                $tests[] = 'code';
            }
            if (str_contains($path, 'tests/browser')) {
                $tests[] = 'browser';
            }
        }

        return $tests === [] ? [null, false] : [array_values(array_unique($tests)), true];
    }

    /**
     * @param  list<string>  $configuredTests
     * @param  list<string>|null  $requestedTests
     * @return list<string>
     */
    private function selectedTests(array $configuredTests, ?array $requestedTests): array
    {
        return $requestedTests === null ? $configuredTests : array_values(array_intersect($configuredTests, $requestedTests));
    }

    /**
     * @param  list<string>  $tests
     */
    private function assertBrowserRequirements(array $tests): void
    {
        if (in_array('browser', $tests, true) && ! function_exists('socket_create_listen')) {
            throw new ValidationException([$this->socketsExtensionMessage()]);
        }
    }

    private function socketsExtensionMessage(): string
    {
        $disabledFunctions = array_map('trim', explode(',', (string) ini_get('disable_functions')));
        $disabledNotice = in_array('socket_create_listen', $disabledFunctions, true)
            ? ' It is listed in disable_functions.'
            : '';
        $loadedIni = php_ini_loaded_file() ?: '(none)';
        $scannedIni = trim((string) php_ini_scanned_files()) ?: '(none)';
        $scannedIni = str_replace("\n", ', ', $scannedIni);

        return sprintf(
            'The PHP function socket_create_listen() required by Pest Browser is unavailable in %s (PHP %s).%s Check that php has the sockets extension enabled. Loaded INI: %s; scanned INI files: %s. Code-only tests do not require it.',
            PHP_BINARY,
            PHP_VERSION,
            $disabledNotice,
            $loadedIni,
            $scannedIni,
        );
    }

    private function matrixList(string $workingDirectory): int
    {
        $config = (new ConfigLoader)->load($workingDirectory);

        foreach ($config->matrixCombinations() as $entry) {
            $plugins = [];
            foreach ($entry->pluginVersions() as $slug => $version) {
                $plugins[] = "{$slug}:{$version}";
            }

            echo $entry->name().' | WP '.$entry->wordpress().' | '.implode(',', $entry->tests());
            echo $plugins === [] ? '' : ' | '.implode(',', $plugins);
            echo $entry->groups() === [] ? '' : ' | groups='.implode(',', $entry->groups());
            echo PHP_EOL;
        }

        return 0;
    }

    private function matrixEntry(Config $config, string $name): MatrixCombination
    {
        foreach ($config->matrixCombinations() as $entry) {
            if ($entry->name() === $name) {
                return $entry;
            }
        }

        throw new ValidationException(["Unknown matrix combination: {$name}."]);
    }

    private function sandbox(string $workingDirectory, string $action, ?string $selection): int
    {
        $config = (new ConfigLoader)->load($workingDirectory);
        $manager = new SandboxManager($config, $workingDirectory);
        $exitCode = 0;
        $environment = $this->captureEnvironment([
            'WP_PEST_MATRIX',
            'WP_PEST_WORDPRESS_PATH',
            'WP_PEST_RESOLVED_WORDPRESS_VERSION',
        ]);

        try {
            foreach ($manager->matrixNames($selection) as $name) {
                putenv("WP_PEST_MATRIX={$name}");

                if (in_array($action, ['start', 'reset'], true)) {
                    $fixtureManager = new PluginFixture($config, $workingDirectory);
                    $fixture = $fixtureManager->ensure();
                    putenv("WP_PEST_WORDPRESS_PATH={$fixture}/wordpress");
                    $resolved = $fixtureManager->resolvedWordpressVersion();
                    putenv($resolved === null ? 'WP_PEST_RESOLVED_WORDPRESS_VERSION' : "WP_PEST_RESOLVED_WORDPRESS_VERSION={$resolved}");
                }

                $exitCode = $manager->{$action}($name);

                if ($exitCode !== 0) {
                    return $exitCode;
                }
            }
        } finally {
            $this->restoreEnvironment($environment);
        }

        return $exitCode;
    }

    private function help(): int
    {
        echo "Usage: wp-pest <command>\n";
        echo "Commands: init [--target=plugin|site] [--tests=code|browser|code,browser] [--dependency=slug], doctor, run [--matrix=<name>|all] [pest arguments], matrix:list, sandbox:start, sandbox:stop, sandbox:reset, sandbox:destroy\n";

        return 0;
    }

    private function commandExists(string $command): bool
    {
        exec('command -v '.escapeshellarg($command), $output, $exitCode);

        return $exitCode === 0;
    }

    private function pestBinary(string $workingDirectory): string
    {
        return $workingDirectory.DIRECTORY_SEPARATOR.'vendor'.DIRECTORY_SEPARATOR.'bin'.DIRECTORY_SEPARATOR.'pest';
    }

    private function absolutePath(string $workingDirectory, string $path): string
    {
        return str_starts_with($path, DIRECTORY_SEPARATOR) ? $path : $workingDirectory.DIRECTORY_SEPARATOR.$path;
    }

    /** @param list<string> $tests */
    private function initTemplate(string $target, array $tests, ?string $dependency): string
    {
        $contents = (string) file_get_contents(__DIR__."/../../examples/tests/wp-pest.{$target}.php");
        $testList = '['.implode(', ', array_map(static fn (string $test): string => "'{$test}'", $tests)).']';
        $contents = str_replace("['code', 'browser']", $testList, $contents);

        if ($dependency !== null) {
            $contents = str_replace("'dependencies' => []", "'dependencies' => ['".addslashes($dependency)."']", $contents);
        }

        return $contents;
    }

    /** @param list<string> $tests */
    private function copyExampleTests(string $workingDirectory, string $target, array $tests): void
    {
        $examples = [
            'code' => [
                __DIR__."/../../examples/tests/{$target}/CodeTest.php",
                $workingDirectory.DIRECTORY_SEPARATOR.'tests'.DIRECTORY_SEPARATOR.'Code'.DIRECTORY_SEPARATOR.ucfirst($target).'Test.php',
            ],
            'browser' => [
                __DIR__."/../../examples/tests/{$target}/BrowserTest.php",
                $workingDirectory.DIRECTORY_SEPARATOR.'tests'.DIRECTORY_SEPARATOR.'Browser'.DIRECTORY_SEPARATOR.ucfirst($target).'Test.php',
            ],
        ];

        foreach ($examples as [$source, $destination]) {
            $type = str_contains($destination, DIRECTORY_SEPARATOR.'Browser'.DIRECTORY_SEPARATOR) ? 'browser' : 'code';
            if (! in_array($type, $tests, true)) {
                continue;
            }
            if (is_file($destination)) {
                continue;
            }

            if (! is_dir(dirname($destination))) {
                mkdir(dirname($destination), 0775, true);
            }

            copy($source, $destination);
            echo 'Created '.str_replace($workingDirectory.DIRECTORY_SEPARATOR, '', $destination).PHP_EOL;
        }
    }

    /** @return list<string> */
    private function initTests(?string $tests): array
    {
        $selected = $tests === null ? ['code', 'browser'] : array_values(array_unique(array_map('strtolower', array_map('trim', explode(',', $tests)))));
        if (array_diff($selected, ['code', 'browser']) !== []) {
            throw new ValidationException(['init --tests must contain code, browser, or both.']);
        }

        return $selected;
    }

    /** @param list<string> $tests */
    private function phpunitTemplate(array $tests): string
    {
        $contents = (string) file_get_contents(__DIR__.'/../../examples/phpunit.xml.dist');
        foreach (['Code' => 'code', 'Browser' => 'browser'] as $suite => $type) {
            if (! in_array($type, $tests, true)) {
                $contents = (string) preg_replace("/\s*<testsuite name=\"{$suite}\">.*?<\/testsuite>/s", '', $contents);
            }
        }

        return $contents;
    }

    /**
     * @param  list<string>  $entries
     */
    private function appendGitignore(string $gitignore, array $entries): void
    {
        $contents = is_file($gitignore) ? (string) file_get_contents($gitignore) : '';
        $updated = false;

        foreach ($entries as $entry) {
            if (str_contains($contents, $entry)) {
                continue;
            }

            if (! $updated && $contents !== '' && ! str_ends_with($contents, "\n")) {
                $contents .= "\n";
            }

            $contents .= $entry;
            $updated = true;
        }

        if ($updated) {
            file_put_contents($gitignore, $contents);
            echo "Updated .gitignore\n";
        }
    }

    /**
     * @param  list<string>  $arguments
     */
    private function option(array $arguments, string $name): ?string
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

    /**
     * Replace a --testsuite selection with the directories of the given test types.
     *
     * @param  list<string>  $arguments
     * @param  list<string>  $tests
     * @return list<string>
     */
    private function entryArguments(string $workingDirectory, array $arguments, array $tests): array
    {
        $paths = [];
        foreach (['code' => 'tests/Code', 'browser' => 'tests/Browser'] as $test => $path) {
            if (in_array($test, $tests, true) && is_dir($workingDirectory.DIRECTORY_SEPARATOR.$path)) {
                $paths[] = $path;
            }
        }

        return array_merge($paths, $this->withoutOption($arguments, 'testsuite'));
    }

    /**
     * @param  list<string>  $arguments
     * @return list<string>
     */
    private function withoutOption(array $arguments, string $name): array
    {
        $filtered = [];
        $skipNext = false;
        foreach ($arguments as $argument) {
            if ($skipNext) {
                $skipNext = false;

                continue;
            }
            if ($argument === "--{$name}") {
                $skipNext = true;

                continue;
            }
            if (! str_starts_with($argument, "--{$name}=")) {
                $filtered[] = $argument;
            }
        }

        return $filtered;
    }

    /**
     * @param  list<string>  $names
     * @return array<string, string|false>
     */
    private function captureEnvironment(array $names): array
    {
        $environment = [];

        foreach ($names as $name) {
            $environment[$name] = getenv($name);
        }

        return $environment;
    }

    /**
     * @param  array<string, string|false>  $environment
     */
    private function restoreEnvironment(array $environment): void
    {
        foreach ($environment as $name => $value) {
            putenv($value === false ? $name : "{$name}={$value}");
        }
    }
}
