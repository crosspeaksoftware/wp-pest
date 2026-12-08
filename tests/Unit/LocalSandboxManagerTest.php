<?php

declare(strict_types=1);

use CrossPeak\WpPest\Config\ConfigLoader;
use CrossPeak\WpPest\Config\ValidationException;
use CrossPeak\WpPest\Sandbox\LocalSandboxManager;
use CrossPeak\WpPest\Sandbox\PluginFixture;
use CrossPeak\WpPest\Support\ProcessRunner;

/**
 * Write a sandbox config and a fake prepared fixture so start() needs neither
 * Composer nor a database: every WP-CLI and helper command is recorded.
 *
 * @param  array<string, mixed>  $database
 */
function localSandboxWorkspace(string $workspace, array $database = []): string
{
    $config = [
        'target' => 'plugin',
        'tests' => ['browser'],
        'sandbox' => ['driver' => 'local'],
        'plugins' => ['dependencies' => ['akismet']],
        'matrix' => ['browser' => ['port' => 18000 + random_int(0, 999)]],
    ];
    if ($database !== []) {
        $config['database'] = $database;
    }
    file_put_contents($workspace.'/tests/wp-pest.php', '<?php return '.var_export($config, true).';');
    file_put_contents($workspace.'/plugin.php', "<?php\n/* Plugin Name: Under Test */");

    $fixture = (new PluginFixture((new ConfigLoader)->load($workspace), $workspace))->path();
    $content = $fixture.'/wordpress/wp-content';
    foreach (['plugins/akismet', 'plugins/sqlite-database-integration'] as $directory) {
        mkdir($content.'/'.$directory, 0775, true);
    }
    file_put_contents($fixture.'/wordpress/wp-load.php', '<?php');
    file_put_contents($fixture.'/wordpress/index.php', '<?php echo "ok";');
    file_put_contents($content.'/plugins/akismet/akismet.php', "<?php\n/* Plugin Name: Akismet */");
    file_put_contents($content.'/plugins/sqlite-database-integration/db.copy', '<?php');

    return $fixture;
}

function startLocalSandbox(string $workspace, LocalSandboxRecordingProcess $process, bool $fresh = true): string
{
    $config = (new ConfigLoader)->load($workspace);
    $name = $config->matrixCombinations()[0]->name();
    $manager = new LocalSandboxManager($config, $workspace, $process);

    try {
        expect($manager->start($name, fresh: $fresh))->toBe(0);
    } finally {
        $manager->stop($name);
    }

    return $workspace.'/.wp-pest/sandboxes/'.$name;
}

it('names the failed step and the PHP error log when activation fails', function (): void {
    localSandboxWorkspace($this->workspace);
    $config = (new ConfigLoader)->load($this->workspace);
    $name = $config->matrixCombinations()[0]->name();
    $manager = new LocalSandboxManager($config, $this->workspace, new LocalSandboxRecordingProcess(failOn: 'activate'));

    try {
        expect(fn () => $manager->start($name, fresh: true))->toThrow(
            ValidationException::class,
            "could not activate akismet, plugin-under-test (WP-CLI exit code 1). WP-CLI output is shown above; PHP errors are logged to {$this->workspace}/.wp-pest/sandboxes/{$name}/debug.log.",
        );
    } finally {
        $manager->stop($name);
    }
});

it('sets pretty permalinks after activating plugins', function (): void {
    localSandboxWorkspace($this->workspace);
    $process = new LocalSandboxRecordingProcess;
    startLocalSandbox($this->workspace, $process);

    $commands = array_map(static fn (array $command): string => implode(' ', array_slice($command, -3)), $process->commands);
    $activation = array_search('activate akismet plugin-under-test', $commands, true);
    $rewrite = array_search('rewrite structure /%postname%/', $commands, true);

    expect($activation)->toBeInt()
        ->and($rewrite)->toBe($activation + 1);
});

it('activates dependencies and the plugin under test in one WP-CLI call', function (): void {
    localSandboxWorkspace($this->workspace);
    $process = new LocalSandboxRecordingProcess;
    $sandbox = startLocalSandbox($this->workspace, $process);

    $activations = array_values(array_filter($process->commands, static fn (array $command): bool => in_array('activate', $command, true)));

    expect($activations)->toHaveCount(1)
        ->and(array_slice($activations[0], -4))->toBe(['plugin', 'activate', 'akismet', 'plugin-under-test'])
        ->and($activations[0])->toContain('--path='.$sandbox.'/wordpress');
});

it('logs instead of displaying notices in the sqlite sandbox', function (): void {
    localSandboxWorkspace($this->workspace);
    $sandbox = startLocalSandbox($this->workspace, new LocalSandboxRecordingProcess);
    $config = (string) file_get_contents($sandbox.'/wordpress/wp-config.php');

    expect($config)->toContain(
        "define('DB_FILE', 'wordpress.sqlite');",
        "define('WP_DEBUG_DISPLAY', false);",
        "define('WP_DEBUG_LOG', '{$sandbox}/debug.log');",
        "\$table_prefix = 'wp_';",
    )
        ->and($sandbox.'/wordpress/wp-content/db.php')->toBeFile()
        ->and(json_decode((string) file_get_contents((new LocalSandboxManager((new ConfigLoader)->load($this->workspace), $this->workspace))->writeCompose('x')), true)['database'])->toBe('sqlite');
});

it('runs the sandbox on mysql with its own table prefix', function (): void {
    localSandboxWorkspace($this->workspace, [
        'driver' => 'mysql',
        'mysql' => ['host' => 'mariadb', 'name' => 'wordpress', 'user' => 'wordpress', 'password' => 'secret', 'prefix' => 'ci_'],
    ]);
    $process = new LocalSandboxRecordingProcess;
    $sandbox = startLocalSandbox($this->workspace, $process);
    $config = (string) file_get_contents($sandbox.'/wordpress-mysql/wp-config.php');

    expect($config)->toContain(
        "define('DB_HOST', 'mariadb');",
        "define('DB_NAME', 'wordpress');",
        "define('DB_PASSWORD', 'secret');",
        "\$table_prefix = 'sandbox_ci_';",
        "define('WP_DEBUG_DISPLAY', false);",
    )
        ->and($config)->not->toContain('DB_FILE')
        ->and($sandbox.'/wordpress-mysql/wp-content/db.php')->not->toBeFile()
        ->and($sandbox.'/wordpress-mysql/wp-content/mu-plugins/wp-pest-sqlite-compat.php')->not->toBeFile()
        ->and($process->commands)->toContain([PHP_BINARY, $sandbox.'/database.php', 'reset'])
        ->and(file_get_contents($sandbox.'/database.php'))->toContain("'prefix' => 'sandbox_ci_'");

    // Without a fresh start the sandbox keeps its tables.
    $process = new LocalSandboxRecordingProcess;
    startLocalSandbox($this->workspace, $process, fresh: false);
    expect($process->commands)->not->toContain([PHP_BINARY, $sandbox.'/database.php', 'reset']);
});

it('copies the fixture again when it changes', function (): void {
    $fixture = localSandboxWorkspace($this->workspace);
    $sandbox = startLocalSandbox($this->workspace, new LocalSandboxRecordingProcess);
    expect($sandbox.'/wordpress/wp-content/mu-plugins/wp-pest-options.php')->toBeFile();

    // Same fixture: the copy is reused (a file added only to the copy survives).
    file_put_contents($sandbox.'/wordpress/marker.txt', 'kept');
    startLocalSandbox($this->workspace, new LocalSandboxRecordingProcess);
    expect($sandbox.'/wordpress/marker.txt')->toBeFile();

    // Changed options re-prepare the fixture, so the copy is replaced.
    $config = (string) file_get_contents($this->workspace.'/tests/wp-pest.php');
    file_put_contents($this->workspace.'/tests/wp-pest.php', str_replace("'tests' =>", "'wordpress' => ['options' => ['sample' => 'changed']], 'tests' =>", $config));
    startLocalSandbox($this->workspace, new LocalSandboxRecordingProcess);

    expect($sandbox.'/wordpress/marker.txt')->not->toBeFile()
        ->and(file_get_contents($sandbox.'/wordpress/wp-content/mu-plugins/wp-pest-options.php'))->toContain("'sample' => 'changed'")
        ->and(is_dir($fixture.'/wordpress'))->toBeTrue();
});

it('prefers the project WP-CLI and runs it with the current PHP', function (): void {
    localSandboxWorkspace($this->workspace);
    mkdir($this->workspace.'/vendor/wp-cli/wp-cli/php', 0775, true);
    file_put_contents($this->workspace.'/vendor/wp-cli/wp-cli/php/boot-fs.php', '<?php');
    $process = new LocalSandboxRecordingProcess;
    startLocalSandbox($this->workspace, $process);

    $activation = array_values(array_filter($process->commands, static fn (array $command): bool => in_array('activate', $command, true)))[0];

    expect(array_slice($activation, 0, 3))->toBe([PHP_BINARY, $this->workspace.'/vendor/wp-cli/wp-cli/php/boot-fs.php', '--no-color']);
});

final class LocalSandboxRecordingProcess implements ProcessRunner
{
    /** @var list<list<string>> */
    public array $commands = [];

    /** @param  string|null  $failOn  Fail the first command containing this argument. */
    public function __construct(private readonly ?string $failOn = null) {}

    public function run(array $command, ?string $cwd = null, bool $passthru = false): int
    {
        $this->commands[] = $command;

        return $this->failOn !== null && in_array($this->failOn, $command, true) ? 1 : 0;
    }

    public function capture(array $command, ?string $cwd = null): string
    {
        $this->commands[] = $command;

        return '';
    }
}
