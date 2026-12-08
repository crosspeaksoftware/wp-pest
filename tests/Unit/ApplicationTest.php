<?php

declare(strict_types=1);

use CrossPeak\WpPest\Cli\Application;
use CrossPeak\WpPest\Config\ConfigLoader;
use CrossPeak\WpPest\Support\Process;
use CrossPeak\WpPest\Support\ProcessRunner;

it('initializes site mode by default', function (): void {
    rmdir($this->workspace.'/tests');
    file_put_contents($this->workspace.'/.gitignore', 'dist/');
    $previous = getcwd();
    chdir($this->workspace);
    ob_start();

    try {
        $exitCode = (new Application)->run(['wp-pest', 'init']);
    } finally {
        ob_end_clean();
        chdir($previous);
    }

    $config = require $this->workspace.'/tests/wp-pest.php';

    expect($exitCode)->toBe(0)
        ->and($this->workspace.'/wp-pest.php')->not->toBeFile()
        ->and($config['target'])->toBe('site')
        ->and($config)->not->toHaveKeys(['plugin', 'plugins', 'sandbox', 'wordpress'])
        ->and($this->workspace.'/tests/Pest.php')->toBeFile()
        ->and(file_get_contents($this->workspace.'/tests/Pest.php'))->toContain('bootstrapWordPress')
        ->and(file_get_contents($this->workspace.'/tests/Pest.php'))->toContain('->timeout(60_000)')
        ->and(file_get_contents($this->workspace.'/tests/Pest.php'))->not->toContain('WpPestHttpServer')
        ->and($this->workspace.'/phpunit.xml.dist')->toBeFile()
        ->and(file_get_contents($this->workspace.'/phpunit.xml.dist'))->toContain('<testsuite name="Code">')
        ->and(file_get_contents($this->workspace.'/phpunit.xml.dist'))->toContain('<testsuite name="Browser">')
        ->and($this->workspace.'/tests/Code/SiteTest.php')->toBeFile()
        ->and($this->workspace.'/tests/Browser/SiteTest.php')->toBeFile()
        ->and(file_get_contents($this->workspace.'/.gitignore'))->toStartWith("dist/\n.wp-pest/\n")
        ->and(file_get_contents($this->workspace.'/.gitignore'))->toContain('.wp-pest/')
        ->and(file_get_contents($this->workspace.'/.gitignore'))->toContain('.phpunit.cache/')
        ->and(file_get_contents($this->workspace.'/.gitignore'))->toContain('tests/Browser/Screenshots/');
});

it('preserves an existing tests configuration during initialization', function (): void {
    $contents = "<?php\nreturn ['target' => 'plugin', 'tests' => ['code']];\n";
    file_put_contents($this->workspace.'/tests/wp-pest.php', $contents);
    $previous = getcwd();
    chdir($this->workspace);
    ob_start();

    try {
        $exitCode = (new Application)->run(['wp-pest', 'init']);
    } finally {
        ob_end_clean();
        chdir($previous);
    }

    expect($exitCode)->toBe(0)
        ->and(file_get_contents($this->workspace.'/tests/wp-pest.php'))->toBe($contents)
        ->and($this->workspace.'/wp-pest.php')->not->toBeFile();
});

it('initializes plugin mode when requested', function (): void {
    $previous = getcwd();
    chdir($this->workspace);
    ob_start();

    try {
        $exitCode = (new Application)->run(['wp-pest', 'init', '--target=plugin']);
    } finally {
        ob_end_clean();
        chdir($previous);
    }

    $config = require $this->workspace.'/tests/wp-pest.php';

    expect($exitCode)->toBe(0)
        ->and($config['target'])->toBe('plugin')
        ->and($config)->not->toHaveKeys(['plugin', 'matrix', 'site', 'sandbox'])
        ->and($config['tests'])->toBe(['code', 'browser'])
        ->and($config['plugins']['dependencies'])->toBe([])
        ->and($this->workspace.'/tests/Code/PluginTest.php')->toBeFile()
        ->and($this->workspace.'/tests/Browser/PluginTest.php')->toBeFile();
});

it('initializes a code-only plugin with a dependency', function (): void {
    $previous = getcwd();
    chdir($this->workspace);
    ob_start();

    try {
        $exitCode = (new Application)->run([
            'wp-pest',
            'init',
            '--target=plugin',
            '--tests=code',
            '--dependency=woocommerce',
        ]);
    } finally {
        ob_end_clean();
        chdir($previous);
    }

    $config = require $this->workspace.'/tests/wp-pest.php';

    expect($exitCode)->toBe(0)
        ->and($config['tests'])->toBe(['code'])
        ->and($config['plugins']['dependencies'])->toBe(['woocommerce'])
        ->and($config)->not->toHaveKey('matrix')
        ->and($this->workspace.'/tests/Code/PluginTest.php')->toBeFile()
        ->and($this->workspace.'/tests/Browser/PluginTest.php')->not->toBeFile()
        ->and(file_get_contents($this->workspace.'/phpunit.xml.dist'))->toContain('<testsuite name="Code">')
        ->not->toContain('<testsuite name="Browser">')
        ->and(file_get_contents($this->workspace.'/.gitignore'))->not->toContain('tests/Browser/Screenshots/');
});

it('rejects invalid init targets', function (): void {
    $previous = getcwd();
    chdir($this->workspace);
    ob_start();

    try {
        $exitCode = (new Application)->run(['wp-pest', 'init', '--target=other']);
    } finally {
        ob_end_clean();
        chdir($previous);
    }

    expect($exitCode)->toBe(1)
        ->and($this->workspace.'/tests/wp-pest.php')->not->toBeFile();
});

it('runs only code tests when requested', function (): void {
    prepareRunWorkspace($this->workspace);
    $process = new RecordingProcess;
    $previous = getcwd();
    chdir($this->workspace);

    try {
        $exitCode = (new Application($process))->run(['wp-pest', 'run', '--tests=code']);
    } finally {
        chdir($previous);
    }

    expect($exitCode)->toBe(0)
        ->and($process->commands[0])->toBe([PHP_BINARY, $this->workspace.'/vendor/bin/pest', 'tests/Code']);
});

it('runs only browser tests when requested', function (): void {
    prepareRunWorkspace($this->workspace);
    $process = new RecordingProcess;
    $previous = getcwd();
    chdir($this->workspace);

    try {
        $exitCode = (new Application($process))->run(['wp-pest', 'run', '--tests=browser']);
    } finally {
        chdir($previous);
    }

    expect($exitCode)->toBe(0)
        ->and($process->commands[0])->toBe([PHP_BINARY, $this->workspace.'/vendor/bin/pest', 'tests/Browser']);
});

it('translates the browser testsuite into an explicit test path', function (): void {
    prepareRunWorkspace($this->workspace);
    $process = new RecordingProcess;
    $previous = getcwd();
    chdir($this->workspace);

    try {
        $exitCode = (new Application($process))->run(['wp-pest', 'run', '--testsuite=Browser']);
    } finally {
        chdir($previous);
    }

    expect($exitCode)->toBe(0)
        ->and($process->commands[0])->toBe([PHP_BINARY, $this->workspace.'/vendor/bin/pest', 'tests/Browser']);
});

it('does not forward wp-pest options to pest', function (): void {
    prepareRunWorkspace($this->workspace);
    $process = new RecordingProcess;
    $previous = getcwd();
    chdir($this->workspace);

    try {
        $exitCode = (new Application($process))->run(['wp-pest', 'run', '--target=site', '--tests=code', '--filter=home']);
    } finally {
        chdir($previous);
    }

    expect($exitCode)->toBe(0)
        ->and($process->commands[0])->toBe([PHP_BINARY, $this->workspace.'/vendor/bin/pest', 'tests/Code', '--filter=home']);
});

it('explains that socket_create_listen() is required before browser tests start', function (): void {
    file_put_contents($this->workspace.'/tests/wp-pest.php', <<<'PHP'
<?php

return [
    'target' => 'site',
    'tests' => ['browser'],
    'site' => ['url' => 'https://example.test'],
];
PHP);

    $workspace = $this->workspace;
    $runWithoutSockets = static function (array $arguments) use ($workspace): array {
        $autoload = dirname(__DIR__, 2).'/vendor/autoload.php';
        $script = 'require '.var_export($autoload, true).'; chdir('.var_export($workspace, true).'); exit((new \\CrossPeak\\WpPest\\Cli\\Application)->run('.var_export(['wp-pest', ...$arguments], true).'));';
        exec(escapeshellarg(PHP_BINARY).' -n -d disable_functions=socket_create_listen -r '.escapeshellarg($script).' 2>&1', $output, $exitCode);

        return [$exitCode, implode("\n", $output)];
    };

    [$doctorExitCode, $doctorOutput] = $runWithoutSockets(['doctor']);
    [$runExitCode, $runOutput] = $runWithoutSockets(['run', '--tests=browser']);

    expect($doctorExitCode)->toBe(1)
        ->and($doctorOutput)->toContain('socket_create_listen()', 'Code-only tests do not require it')
        ->and($runExitCode)->toBe(1)
        ->and($runOutput)->toContain('socket_create_listen()', 'Code-only tests do not require it');
});

it('allows Code-only runs without socket functions', function (): void {
    file_put_contents($this->workspace.'/tests/wp-pest.php', <<<'PHP'
<?php

return [
    'target' => 'site',
    'tests' => ['code', 'browser'],
    'site' => ['url' => 'https://example.test'],
];
PHP);
    mkdir($this->workspace.'/vendor/bin', 0775, true);
    file_put_contents($this->workspace.'/vendor/bin/pest', "<?php\nexit(0);\n");

    $autoload = dirname(__DIR__, 2).'/vendor/autoload.php';
    $script = 'require '.var_export($autoload, true).'; chdir('.var_export($this->workspace, true).'); exit((new \\CrossPeak\\WpPest\\Cli\\Application)->run(["wp-pest", "run", "--tests=code"]));';
    exec(escapeshellarg(PHP_BINARY).' -n -d disable_functions=socket_create_listen -r '.escapeshellarg($script).' 2>&1', $output, $exitCode);

    expect($exitCode)->toBe(0)
        ->and(implode("\n", $output))->not->toContain('socket_create_listen()');
});

function prepareRunWorkspace(string $workspace): void
{
    mkdir($workspace.'/tests/Code', 0775, true);
    mkdir($workspace.'/tests/Browser', 0775, true);
    mkdir($workspace.'/vendor/bin', 0775, true);
    file_put_contents($workspace.'/wp-load.php', '<?php');
    file_put_contents($workspace.'/vendor/bin/pest', '');
    file_put_contents($workspace.'/tests/wp-pest.php', <<<'PHP'
<?php

return [
    'target' => 'site',
    'tests' => ['code', 'browser'],
    'site' => ['url' => 'https://example.test'],
];
PHP);
}

final class RecordingProcess implements ProcessRunner
{
    /**
     * @var list<list<string>>
     */
    public array $commands = [];

    public function run(array $command, ?string $cwd = null, bool $passthru = false): int
    {
        $this->commands[] = $command;

        return 0;
    }

    public function capture(array $command, ?string $cwd = null): string
    {
        $this->commands[] = $command;

        return '';
    }
}

it('generates a plugin configuration that runs against a single environment', function (): void {
    $previous = getcwd();
    chdir($this->workspace);
    ob_start();

    try {
        (new Application)->run(['wp-pest', 'init', '--target=plugin', '--dependency=woocommerce']);
        $config = (new ConfigLoader)->load($this->workspace);
    } finally {
        ob_end_clean();
        chdir($previous);
    }

    // A fresh setup must not inherit demo matrix axes, which could pair a
    // dependency with a WordPress version it does not support.
    expect($config->matrixCombinations())->toHaveCount(1)
        ->and($config->dependencyPlugins())->toHaveCount(1)
        ->and($config->dependencyPlugins()[0]->slug())->toBe('woocommerce');
});

/** @return array{int, string} */
function runDoctor(string $workspace, ProcessRunner $process): array
{
    $previous = getcwd();
    chdir($workspace);
    ob_start();

    try {
        $exitCode = (new Application($process))->run(['wp-pest', 'doctor']);
    } finally {
        $output = (string) ob_get_clean();
        chdir($previous);
    }

    return [$exitCode, $output];
}

it('does not require Docker when browser tests use the local sandbox', function (): void {
    file_put_contents($this->workspace.'/tests/wp-pest.php', "<?php return ['target' => 'plugin', 'tests' => ['browser'], 'sandbox' => ['driver' => 'local']];");
    mkdir($this->workspace.'/node_modules/.bin', 0775, true);
    file_put_contents($this->workspace.'/node_modules/.bin/playwright', '');
    mkdir($this->workspace.'/vendor/wp-cli/wp-cli/php', 0775, true);
    file_put_contents($this->workspace.'/vendor/wp-cli/wp-cli/php/boot-fs.php', '<?php');
    $process = new RecordingProcess;

    [, $output] = runDoctor($this->workspace, $process);

    expect($process->commands)->not->toContain(['docker', 'compose', 'version'])
        ->and($output)->toContain('[ok] Playwright is installed.', '[ok] WP-CLI is available for the local browser sandbox.');
});

it('checks Docker Compose for Docker browser sandboxes', function (): void {
    file_put_contents($this->workspace.'/tests/wp-pest.php', "<?php return ['target' => 'plugin', 'tests' => ['browser'], 'sandbox' => ['driver' => 'docker']];");
    $process = new RecordingProcess;

    [$exitCode, $output] = runDoctor($this->workspace, $process);

    expect($exitCode)->toBe(1)
        ->and($process->commands)->toContain(['docker', 'compose', 'version'])
        ->and($output)->not->toContain('WP-CLI');
});

it('reports a missing executable without PHP warnings', function (): void {
    expect(fn () => (new Process)->capture(['wp-pest-command-that-does-not-exist']))
        ->toThrow(RuntimeException::class);
});
